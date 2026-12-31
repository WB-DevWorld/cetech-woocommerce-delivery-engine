#!/usr/bin/env bash
# Where does a shop's time go, and does it hold with several visitors? For a STAGING shop. Read README.md first.
#   bash speed.sh <folder with settings.env> look      one guest walks through, nothing is put in place
#   bash speed.sh <folder with settings.env> measure   puts the time measurement in place, walks, takes it away again
#   bash speed.sh <folder with settings.env> visitors  three, then five guests at once. Only when it was announced
#   bash speed.sh <folder with settings.env> remove    takes the time measurement away, should a run have been cut off
# Exit codes: 0 good, 10 measured and a limit missed, 20 stopped, 30 THE MEASUREMENT IS STILL IN PLACE, 50 refused.
set -uo pipefail
umask 022
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
RUN="$(cd "${1:-/nowhere}" 2>/dev/null && pwd)" || { echo "REFUSED: give the folder with settings.env"; exit 50; }
STEP="${2:-}"
refuse() { echo "REFUSED: $1"; exit 50; }
[[ "$STEP" =~ ^(look|measure|visitors|remove)$ ]] || refuse "use look, measure, visitors or remove"
# shellcheck disable=SC1091
source "$RUN/settings.env" || refuse "settings.env can't be read"
[[ "${TRIAL:-}" == yes ]] || refuse "TRIAL isn't yes, so this is no staging shop"
[[ -n "${BASE:-}" && -n "${WP_DIR:-}" && "${TEST_PRODUCT_URL:-}" == "$BASE"/* ]] || refuse "BASE, WP_DIR or TEST_PRODUCT_URL isn't right"
[[ ! -f "$HERE/SHA256SUMS" ]] || (cd "$HERE" && sha256sum -c --quiet SHA256SUMS) || refuse "a file isn't the expected one"
[[ "$(date -u +%H)" != 03 && "$(date -u +%H)" != 04 ]] || refuse "not between 03:00 and 05:00 UTC"
exec 9>"$RUN/speed.lock"; flock -n 9 || refuse "a run is going on"
if [[ "$(id -un)" == "$SITE_USER" ]]; then AS=(); else AS=(sudo -n -u "$SITE_USER"); fi
as() { "${AS[@]+"${AS[@]}"}" "$@"; }
say() { printf '%s  %s\n' "$(date -u +%H:%M:%S)" "$1"; }
# The login user often can't enter the shop's home, so every look at a path of the shop goes through "as".
# "Can't be read" is a fault of its own and never counts as "nothing there".
as true 2>/dev/null || refuse "commands can't run as $SITE_USER"
as ls "$WP_DIR/" >/dev/null 2>&1 || refuse "$SITE_USER can't read WP_DIR, or it doesn't exist"
as test -f "$WP_DIR/wp-config.php" || refuse "WP_DIR holds no wp-config.php"
PLACE="$WP_DIR/wp-content/mu-plugins"
MADE=no
RESULTS="$RUN/state/speed-$(date -u +%Y%m%d-%H%M%S).jsonl"
KEY=""
walk() { # guests rounds pause
	local password=""
	[[ -z "${PAGE_PASSWORD_FILE:-}" ]] || password="$(head -n 1 "$PAGE_PASSWORD_FILE" | tr -d '\r')"
	RESOLVE="${RESOLVE:-}" PAGE_PASSWORD="$password" SPLIT_KEY="$KEY" "$PHP_CMD" "$HERE/visitors.php" "$BASE" "${TEST_PRODUCT_URL#"$BASE"}" "$TEST_PRODUCT_ID" "$1" "$2" "pause=$3" stop=12 </dev/null | sed 's/^/          /'
	return "${PIPESTATUS[0]}"
}
CORES="$(nproc)"
load() { cut -d' ' -f1 /proc/loadavg; }
over() { awk -v l="$1" -v c="$CORES" -v f="$2" 'BEGIN{exit !(l>c*f)}'; } # Is the load above f times the processors?
calm() { # strict for several guests; one guest only stops when the server is badly overloaded
	local now limit=3; now="$(load)"; [[ "$STEP" != visitors ]] || limit=0.7
	say "     server load $now with $CORES processors"
	over "$now" "$limit" || return 0
	say "BAD  that is too much, so nothing more is tried now"; return 1
}
loaded() { # A time measured on a busy server must say so. $1: the load at the start
	local now; now="$(load)"
	say "     server load at the start $1, at the end $now, with $CORES processors"
	if over "$1" 0.7 || over "$now" 0.7; then say "LOOK MEASURED UNDER LOAD: the server was busy, so these times are longer than on a calm server"; fi
}
take_away() {
	local left
	if as test -d "$PLACE"; then
		as find "$PLACE" -maxdepth 1 -name 'cetech-time-split-*' -delete 2>/dev/null
		left="$(as find "$PLACE" -maxdepth 1 -name 'cetech-time-split-*' 2>/dev/null)" || { say "BAD  $PLACE CAN'T BE READ, so the measurement may still be in place. Look by hand"; return 1; }
		[[ -z "$left" ]] || { say "BAD  THE MEASUREMENT IS STILL IN PLACE. Delete $PLACE/cetech-time-split-* by hand"; return 1; }
		[[ "$MADE" == no ]] || as rmdir "$PLACE" 2>/dev/null
	elif ! as ls "$WP_DIR/wp-content/" >/dev/null 2>&1; then
		say "BAD  wp-content CAN'T BE READ, so the measurement may still be in place. Look by hand"; return 1
	fi
	say "OK   no time measurement is in place"
}
[[ "$STEP" != remove ]] || { take_away && exit 0; exit 30; }
FIRST="$(load)"
calm || exit 20
case "$STEP" in
look)
	walk 1 1 0.5; seen=$?
	loaded "$FIRST"
	where="$PLACE"; as test -d "$PLACE" || { where="$WP_DIR/wp-content"; say "     there is no mu-plugins folder. measure makes one and takes it away again"; }
	for folder in "$where" "$RUN/state"; do
		as test -w "$folder" && say "OK   $SITE_USER can write to $folder" || { say "BAD  $SITE_USER can't write to $folder"; seen=1; }
	done
	[[ $seen -ne 1 ]] || { say "NOT READY. Nothing was changed"; exit 20; }
	say "READY. Nothing was changed"; exit "$seen" ;;
visitors)
	[[ "${ANNOUNCED:-}" == yes ]] || refuse "tell the other teams first, then start with ANNOUNCED=yes"
	worst=0
	for guests in 1 3 5; do
		calm || exit 20
		say "$guests at once"
		walk "$guests" 3 3; seen=$?
		[[ $seen -ne 1 ]] || { say "STOPPED at $guests. No more guests are sent"; exit 20; }
		[[ $seen -eq 0 ]] || worst=10
		sleep 10
	done
	loaded "$FIRST"; say "DONE"; exit $worst ;;
esac
# measure
trap 'code=$?; trap - EXIT; take_away || code=30; exit $code' EXIT
trap 'exit 20' HUP INT TERM
say "as customers see it"
walk 1 3 0.5; seen=$?
[[ $seen -ne 1 ]] || { say "STOPPED. Nothing was put in place"; exit 20; }
KEY="$(head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n')"
FILE="$PLACE/cetech-time-split-${KEY:0:8}.php"
as test -d "$PLACE" || { as mkdir "$PLACE" && MADE=yes; } || { say "BAD  the mu-plugins folder can't be made"; exit 20; }
filled="$(sed -e "s/FILL-KEY/$KEY/" -e "s/'until' => 0/'until' => $(($(date +%s) + 900))/" -e "s#FILL-OUT#$RESULTS#" "$HERE/time-split.php")"
as "${SITE_PHP:-$PHP_CMD}" -l <<<"$filled" >/dev/null || { say "BAD  the file can't be read by this PHP. Nothing was put in place"; exit 20; }
as tee "$FILE.new" <<<"$filled" >/dev/null && as mv "$FILE.new" "$FILE" || { as rm -f "$FILE.new"; say "BAD  the file can't be put in place"; exit 20; }
sleep 3
say "the same with the measurement (a little slower)"
walk 1 3 0.5; seen2=$?
as rm -f "$FILE"
[[ $seen2 -ne 1 ]] || { say "STOPPED"; exit 20; }
as cat "$RESULTS" >"$RUN/speed-last.jsonl" 2>/dev/null || { say "BAD  the results can't be read"; exit 20; }
"$PHP_CMD" "$HERE/where-time-goes.php" "$RUN/speed-last.jsonl"
loaded "$FIRST"
say "DONE. The time between what a customer waits and \"inside PHP\" is network, web server and waiting for a free PHP"
exit "$seen"
