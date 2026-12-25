#!/usr/bin/env bash
# CETECH Delivery Engine — training-site operations, server side.
#
# Executed ON the training server by .github/workflows/training-ops.yml as the
# site user (sudo -n -u "$TRAINING_SITE_USER"), never by hand on production.
# Every WordPress command therefore already runs as the site user with
# `wp --path="$WP_PATH"`.
#
# Usage:
#   remote.sh inspect  <wp_path> <deploy_root> <plugin_slug>
#   remote.sh backup   <wp_path> <deploy_root> <plugin_slug>
#   remote.sh install  <wp_path> <deploy_root> <plugin_slug> <zip under deploy_root/packages>
#   remote.sh rollback <wp_path> <deploy_root> <plugin_slug> <backup_id> <restore_db true|false>
#
# Output discipline: the repository is public and Actions logs are readable by
# anyone, so this script prints versions, names, sizes and hashes only. It never
# prints option values, wp-config values, dumps or customer data.

set -euo pipefail
umask 007

OPERATION="${1:?operation}"
WP_PATH="${2:?wp path}"
DEPLOY_ROOT="${3:?deploy root}"
PLUGIN_SLUG="${4:?plugin slug}"
ARG5="${5:-}"
ARG6="${6:-}"

PLUGINS_DIR="$WP_PATH/wp-content/plugins"
PLUGIN_DIR="$PLUGINS_DIR/$PLUGIN_SLUG"
MAIN_FILE="$PLUGIN_DIR/$PLUGIN_SLUG.php"
BACKUPS_DIR="$DEPLOY_ROOT/backups"
PACKAGES_DIR="$DEPLOY_ROOT/packages"
RESTORE_DIR="$DEPLOY_ROOT/restore"
SCHEMA_OPTION="cetech_de_db_version"
LOCATION_FILES="cetech-delivery-engine"

die() { echo "::error::$*" >&2; exit 1; }
section() { printf '\n== %s ==\n' "$1"; }
wp_site() { wp --path="$WP_PATH" "$@"; }

[[ -d "$WP_PATH" ]] || die "WordPress path not found: $WP_PATH"
[[ -d "$DEPLOY_ROOT" && -w "$DEPLOY_ROOT" ]] || die "deploy root missing or not writable: $DEPLOY_ROOT"
# The SSH user's home is not readable by the site user; work from the deploy root.
cd "$DEPLOY_ROOT"
command -v wp >/dev/null || die "wp-cli not found on PATH"

plugin_version() { wp_site plugin get "$PLUGIN_SLUG" --field=version 2>/dev/null || echo "not-installed"; }
plugin_status() { wp_site plugin get "$PLUGIN_SLUG" --field=status 2>/dev/null || echo "not-installed"; }
schema_version() { wp_site option get "$SCHEMA_OPTION" 2>/dev/null || echo "unset"; }
# Where the plugin keeps downloaded location packs. Empty when the site cannot say.
uploads_dir() { wp_site eval 'echo wp_upload_dir( null, false )["basedir"];' 2>/dev/null || true; }
main_file_sha() { if [[ -f "$MAIN_FILE" ]]; then sha256sum "$MAIN_FILE" | awk '{print $1}'; else echo "missing"; fi; }

print_identity() {
	echo "plugin=$PLUGIN_SLUG version=$(plugin_version) status=$(plugin_status) ${SCHEMA_OPTION}=$(schema_version)"
	echo "main_file_sha256=$(main_file_sha)"
}

ensure_active() {
	if wp_site plugin is-active "$PLUGIN_SLUG" 2>/dev/null; then
		echo "plugin_active=yes"
	else
		echo "plugin_active=no; activating"
		wp_site plugin activate "$PLUGIN_SLUG"
		wp_site plugin is-active "$PLUGIN_SLUG" || die "plugin is still inactive after activation"
		echo "plugin_active=yes"
	fi
}

# After the plugin folder changes (install or rollback), nothing cached may keep serving the
# previous build: the Redis object cache (options, transients) and WP Rocket's page cache and
# minified CSS/JS copies. The 1.0.0-m2.1 install on 2026-10-29 left WP Rocket serving the old
# minified product-delivery-selector.js until the cache was purged. The installed WP Rocket
# registers no `wp rocket clean` command (its CLI offers only abilities-catalog), so its purge
# functions are called directly through `wp eval`, guarded so a site without WP Rocket just
# reports it. A failed purge is a warning, not an install failure: the identity lines that
# follow are the truth about what is installed.
purge_caches() {
	section "Purge caches"
	if wp_site cache flush >/dev/null 2>&1; then
		echo "object_cache_flushed=yes"
	else
		echo "::warning::wp cache flush failed"
		echo "object_cache_flushed=no"
	fi
	wp_site eval '
		if ( ! function_exists( "rocket_clean_domain" ) ) { echo "wp_rocket=absent\n"; return; }
		rocket_clean_domain();
		if ( function_exists( "rocket_clean_minify" ) ) { rocket_clean_minify(); }
		if ( function_exists( "rocket_clean_cache_busting" ) ) { rocket_clean_cache_busting(); }
		echo "wp_rocket=purged version=" . ( defined( "WP_ROCKET_VERSION" ) ? WP_ROCKET_VERSION : "unknown" ) . "\n";
	' || { echo "::warning::WP Rocket purge failed"; echo "wp_rocket=purge-failed"; }
}

do_inspect() {
	section "Platform"
	echo "wordpress=$(wp_site core version)"
	echo "woocommerce=$(wp_site plugin get woocommerce --field=version 2>/dev/null || echo not-installed)"
	echo "php_cli=$(wp_site eval 'echo PHP_VERSION;')"
	echo "database=$(wp_site db query 'SELECT VERSION()' --skip-column-names)"

	section "Plugins (name, version, status)"
	# wp-cli warns about must-use plugins without a Requires header; that noise is not a finding.
	wp_site plugin list --fields=name,version,status 2> >(grep -v 'Undefined property: stdClass::\$requires' >&2 || true)

	section "Active theme"
	wp_site theme list --status=active --fields=name,version

	section "Delivery engine schema"
	echo "${SCHEMA_OPTION}=$(schema_version)"
	local prefix
	prefix="$(wp_site db prefix)"
	wp_site db query "SELECT TABLE_NAME, TABLE_COLLATION, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE '${prefix}delivery\_engine\_%' ORDER BY TABLE_NAME"

	section "Runtime"
	echo "hpos_enabled=$(wp_site option get woocommerce_custom_orders_table_enabled 2>/dev/null || echo unset)"
	if [[ -f "$WP_PATH/wp-content/object-cache.php" ]]; then
		echo "object_cache_dropin=present"
	else
		echo "object_cache_dropin=absent"
	fi

	section "Disk"
	df -h "$WP_PATH" "$DEPLOY_ROOT"

	section "Deploy folder ($DEPLOY_ROOT)"
	find "$DEPLOY_ROOT" -mindepth 1 -maxdepth 3 -printf '%M %u:%g %10s %TY-%Tm-%TdT%TH:%TMZ %p\n' | sort -k5 || true

	section "Installed plugin"
	print_identity
}

LAST_BACKUP_ID=""
do_backup() {
	local id dir uploads files=(db.sql.gz plugin.tar.gz manifest.txt)
	id="$(date -u +%Y%m%dT%H%M%SZ)"
	dir="$BACKUPS_DIR/$id"
	[[ ! -e "$dir" ]] || die "backup folder already exists: $dir"
	mkdir -p "$dir"
	[[ -d "$PLUGIN_DIR" ]] || die "plugin folder not found: $PLUGIN_DIR"

	wp_site db export "$dir/db.sql" >/dev/null
	gzip -9 "$dir/db.sql"
	tar -C "$PLUGINS_DIR" -czf "$dir/plugin.tar.gz" "$PLUGIN_SLUG"
	uploads="$(uploads_dir)"
	if [[ -n "$uploads" && -d "$uploads/$LOCATION_FILES" ]]; then
		tar -C "$uploads" -czf "$dir/packs.tar.gz" "$LOCATION_FILES"
		files+=(packs.tar.gz)
	fi
	{
		echo "backup_id=$id"
		echo "site_path=$WP_PATH"
		echo "plugin=$PLUGIN_SLUG"
		echo "plugin_version=$(plugin_version)"
		echo "${SCHEMA_OPTION}=$(schema_version)"
		echo "main_file_sha256=$(main_file_sha)"
		echo "wordpress=$(wp_site core version)"
		echo "woocommerce=$(wp_site plugin get woocommerce --field=version 2>/dev/null || echo not-installed)"
	} > "$dir/manifest.txt"
	( cd "$dir" && sha256sum "${files[@]}" > SHA256SUMS )

	echo "backup_id=$id"
	echo "backup_dir=$dir"
	( cd "$dir" && stat -c '%s %n' "${files[@]}" | awk '{printf "%s bytes  %s\n", $1, $2}' )
	cat "$dir/SHA256SUMS"
	LAST_BACKUP_ID="$id"
}

do_install() {
	local zip="$ARG5"
	[[ -n "$zip" ]] || die "install needs the server-side package path"
	[[ "$zip" == "$PACKAGES_DIR"/*.zip ]] || die "package must live under $PACKAGES_DIR: $zip"
	[[ -f "$zip" && -f "$zip.sha256" ]] || die "package or its .sha256 is missing: $zip"

	section "Package"
	( cd "$(dirname "$zip")" && sha256sum -c "$(basename "$zip").sha256" )
	echo "package_bytes=$(stat -c '%s' "$zip")"

	section "Pre-install state"
	print_identity

	section "Backup before install"
	do_backup

	section "Install"
	wp_site plugin install "$zip" --force
	ensure_active
	purge_caches

	section "Post-install state"
	print_identity
}

# Checks a database backup before anything on the site is changed.
check_dump() {
	local dump="$1" prefix
	prefix="$(wp_site config get table_prefix)"
	# grep reads to the end, so that gunzip is not cut off (pipefail).
	gunzip -c "$dump" | grep -c "^CREATE TABLE \`${prefix}options\`" >/dev/null || die "the backup does not hold this site's tables; nothing was changed"
	gunzip -c "$dump" | tail -n 3 | grep -c -- "-- Dump completed" >/dev/null || die "the database backup is not complete; nothing was changed"
}

# Like `wp db clean`, which cannot run once WordPress has lost its own tables.
drop_site_tables() {
	local prefix like tables
	prefix="$(wp_site config get table_prefix)" || return 1
	[[ "$prefix" =~ ^[A-Za-z0-9_]+$ ]] || return 1
	like="${prefix//_/\\_}"
	tables="$(wp_site db query "SELECT CONCAT('DROP TABLE \`', TABLE_NAME, '\`;') FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' AND TABLE_NAME LIKE '${like}%'" --skip-column-names)" || return 1
	{ echo "SET foreign_key_checks = 0;"; echo "$tables"; } | wp_site db query >/dev/null
}

# An import leaves tables that are not in the backup as they were, and after the next upgrade the
# plugin would use their old rows. So this site's tables are removed first.
# `wp db import` reports success when the SQL fails halfway, so the file goes through `wp db query`.
# On an error the database client prints the failing rows: its output stays on the server.
load_dump() {
	local dump="$1" log="$RESTORE_DIR/${2:-last-import}.log"
	mkdir -p "$RESTORE_DIR"
	gunzip -c "$dump" > "$RESTORE_DIR/restore.sql"
	if drop_site_tables && wp_site db query < "$RESTORE_DIR/restore.sql" > "$log" 2>&1 && ! grep -q '^ERROR ' "$log"; then
		rm -f "$RESTORE_DIR/restore.sql" "$log"
		return 0
	fi
	rm -f "$RESTORE_DIR/restore.sql"
	return 1
}

restore_plugin_folder() {
	local archive="$1" stage
	stage="$RESTORE_DIR/plugin-$(date -u +%Y%m%dT%H%M%SZ)-$$"
	mkdir -p "$stage"
	tar -C "$stage" -xzf "$archive"
	[[ -f "$stage/$PLUGIN_SLUG/$PLUGIN_SLUG.php" ]] || die "backup archive does not contain $PLUGIN_SLUG/$PLUGIN_SLUG.php"
	rm -rf "$PLUGIN_DIR"
	mv "$stage/$PLUGIN_SLUG" "$PLUGIN_DIR"
	rmdir "$stage"
}

do_rollback() {
	local id="$ARG5" restore_db="$ARG6" dir safety uploads
	[[ "$id" =~ ^[0-9]{8}T[0-9]{6}Z$ ]] || die "backup_id must look like 20261028T143000Z"
	dir="$BACKUPS_DIR/$id"
	[[ -d "$dir" ]] || die "backup not found: $dir"
	[[ "$restore_db" == "true" || "$restore_db" == "false" ]] || die "restore_db must be true or false"

	section "Backup integrity ($id)"
	( cd "$dir" && sha256sum -c SHA256SUMS )
	cat "$dir/manifest.txt"
	if [[ "$restore_db" == "true" ]]; then check_dump "$dir/db.sql.gz"; fi

	section "Pre-rollback state"
	print_identity

	section "Safety backup before rollback"
	do_backup

	# Asked for while the site is still whole.
	uploads="$(uploads_dir)"

	section "Restore plugin folder"
	restore_plugin_folder "$dir/plugin.tar.gz"
	echo "plugin_folder_restored_from=$id"

	if [[ "$restore_db" == "true" ]]; then
		section "Restore database"
		if ! load_dump "$dir/db.sql.gz"; then
			echo "::error::restoring the database failed; putting back the state from before the rollback"
			safety="$BACKUPS_DIR/$LAST_BACKUP_ID"
			restore_plugin_folder "$safety/plugin.tar.gz"
			load_dump "$safety/db.sql.gz" last-import-way-back || die "that failed too: import $safety/db.sql.gz by hand"
			wp_site cache flush >/dev/null || true
			die "rollback not done; the site is as it was before. Details: $RESTORE_DIR/last-import.log on the server"
		fi
		wp_site cache flush || true
		echo "database_restored_from=$id"

		if [[ ! -f "$dir/packs.tar.gz" ]]; then
			echo "location_files_restored=no (not in this backup)"
		elif [[ -z "$uploads" || ! -d "$uploads" ]]; then
			echo "::warning::uploads folder not found; location files were not restored"
			echo "location_files_restored=no"
		else
			rm -rf "${uploads:?}/$LOCATION_FILES"
			tar -C "$uploads" -xzf "$dir/packs.tar.gz"
			echo "location_files_restored_from=$id"
		fi
	else
		echo "database_restored=no (restore_db=false)"
	fi

	ensure_active
	purge_caches

	section "Post-rollback state"
	print_identity
}

case "$OPERATION" in
	inspect) do_inspect ;;
	backup) section "Backup"; do_backup ;;
	install) do_install ;;
	rollback) do_rollback ;;
	*) die "unknown operation: $OPERATION" ;;
esac

echo
echo "training_ops_result=OK operation=$OPERATION${LAST_BACKUP_ID:+ backup_id=$LAST_BACKUP_ID}"
