<?php
declare(strict_types=1);

/**
 * Keeps the project documentation in step with the repository. No Composer packages needed.
 *
 *   php scripts/verify-docs.php            check, exit 1 when something is wrong
 *   php scripts/verify-docs.php --write    rebuild docs/reference/CODE_REFERENCE.md first, then check
 *
 * What it checks, and what to do when it fails, is in DOCUMENTATION_MAINTENANCE.md.
 */

use CetechDeliveryEngine\Bootstrap\DataLifecycleManifest;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Core\Versioning\SchemaVersion;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Presentation\Admin\FeatureFlagLabels;

const DOCS_INDEX     = 'PROJECT_KNOWLEDGE_INDEX.md';
const DOCS_REFERENCE = 'docs/reference/CODE_REFERENCE.md';

/** Files that must exist and must be linked from the index. */
const DOCS_REQUIRED = [
	'DOCUMENTATION_MAINTENANCE.md',
	'LESSONS_LEARNED.md',
	'README.md',
	'CHANGELOG.md',
	'AGENTS.md',
	'CONTRIBUTING.md',
	'SECURITY.md',
	'docs/AUTHORITY.md',
	'docs/STATUS_CURRENT.md',
	'docs/m3-m8/RUN-STATE.md',
];

/** Every Markdown file in these folders must be linked from the index. */
const DOCS_INDEXED_FOLDERS = [ 'docs/architecture', 'docs/engineering', 'docs/knowledge', 'docs/operations', 'docs/reference' ];

/** Text that must not appear in a tracked Markdown file. The value itself is never printed. */
const DOCS_PRIVATE_PATTERNS = [
	'private key'                 => '/-----BEGIN [A-Z ]*PRIVATE KEY-----/',
	'GitHub token'                => '/\b(?:gh[pousr]_[A-Za-z0-9]{30,}|github_pat_[A-Za-z0-9_]{40,})\b/',
	'cloud or payment key'        => '/\b(?:AKIA[0-9A-Z]{16}|sk_live_[A-Za-z0-9]{16,}|pk_live_[A-Za-z0-9]{16,}|xox[baprs]-[A-Za-z0-9-]{20,})\b/',
	'server home folder'          => '#/home/(?!runner/|user/|<)[a-z0-9_-]+/#',
	'login at a server address'   => '/\b[A-Za-z0-9._-]+@(?:\d{1,3}\.){3}\d{1,3}\b/',
	// One-digit first parts are left out: they are nearly always version numbers such as 3.23.5.1.
	'public internet address'     => '/(?<![\d.\w-])(?!(?:0|10|127|169\.254|172\.(?:1[6-9]|2\d|3[01])|192\.168|192\.0\.2|198\.51\.100|203\.0\.113|255)\.)(?:[1-9]\d|1\d\d|2[01]\d|22[0-3])(?:\.(?:25[0-5]|2[0-4]\d|1?\d?\d)){3}(?![\d.]|-\w)/',
];

if ( PHP_SAPI === 'cli' && isset( $argv[0] ) && realpath( $argv[0] ) === __FILE__ ) {
	exit( docs_main( dirname( __DIR__ ), in_array( '--write', $argv, true ) ) );
}

function docs_main( string $root, bool $write ): int {
	docs_load_plugin_classes( $root );
	$reference = docs_code_reference( $root );
	if ( $write ) {
		if ( ! is_dir( dirname( "$root/" . DOCS_REFERENCE ) ) ) {
			mkdir( dirname( "$root/" . DOCS_REFERENCE ), 0777, true );
		}
		file_put_contents( "$root/" . DOCS_REFERENCE, $reference );
	}

	$files    = docs_markdown_files( $root );
	$problems = [
		...docs_missing_files( $root ),
		...docs_stale_reference( $root, $reference ),
		...docs_unlisted_files( $root, $files ),
		...docs_broken_links( $root, $files ),
		...docs_private_text( $root, $files ),
	];
	if ( [] !== $problems ) {
		fwrite( STDERR, "Documentation check failed (see DOCUMENTATION_MAINTENANCE.md):\n- " . implode( "\n- ", $problems ) . "\n" );
		return 1;
	}

	echo 'Documentation: OK (' . count( $files ) . " Markdown files)\n";
	return 0;
}

/** Loads the plugin's own classes without Composer or WordPress. */
function docs_load_plugin_classes( string $root ): void {
	defined( 'ABSPATH' ) || define( 'ABSPATH', $root . '/' );
	if ( ! function_exists( '__' ) ) {
		/** The reference is written in English, so texts are used as they stand in the code. */
		function __( string $text, string $domain = 'default' ): string {
			return $text;
		}
	}
	spl_autoload_register(
		static function ( string $class ) use ( $root ): void {
			$prefix = 'CetechDeliveryEngine\\';
			$file   = $root . '/src/' . strtr( substr( $class, strlen( $prefix ) ), '\\', '/' ) . '.php';
			if ( str_starts_with( $class, $prefix ) && is_file( $file ) ) {
				require_once $file;
			}
		}
	);
}

/** @return list<string> Tracked and new Markdown files, relative to the root, without ignored ones. */
function docs_markdown_files( string $root ): array {
	exec( 'git -C ' . escapeshellarg( $root ) . ' ls-files --cached --others --exclude-standard -- "*.md"', $lines, $code );
	if ( 0 !== $code || [] === $lines ) {
		throw new RuntimeException( 'git ls-files found no Markdown files.' );
	}
	$files = array_values( array_filter( array_unique( $lines ), static fn( string $file ): bool => is_file( "$root/$file" ) ) );
	sort( $files );

	return $files;
}

/** @return list<string> */
function docs_missing_files( string $root ): array {
	$problems = [];
	foreach ( [ DOCS_INDEX, ...DOCS_REQUIRED ] as $file ) {
		if ( ! is_file( "$root/$file" ) ) {
			$problems[] = "$file is missing.";
		}
	}

	return $problems;
}

/** @return list<string> */
function docs_stale_reference( string $root, string $expected ): array {
	$path    = "$root/" . DOCS_REFERENCE;
	$current = is_file( $path ) ? str_replace( "\r\n", "\n", (string) file_get_contents( $path ) ) : '';

	return $current === $expected ? [] : [ DOCS_REFERENCE . ' does not match the code. Run: php scripts/verify-docs.php --write' ];
}

/**
 * @param list<string> $files
 * @return list<string>
 */
function docs_unlisted_files( string $root, array $files ): array {
	if ( ! is_file( "$root/" . DOCS_INDEX ) ) {
		return [];
	}
	$linked   = array_map( static fn( array $link ): string => explode( '#', $link[1] )[0], docs_links( (string) file_get_contents( "$root/" . DOCS_INDEX ) ) );
	$problems = [];
	foreach ( $files as $file ) {
		$expected = in_array( $file, DOCS_REQUIRED, true );
		foreach ( DOCS_INDEXED_FOLDERS as $folder ) {
			$expected = $expected || str_starts_with( $file, "$folder/" );
		}
		if ( $expected && ! in_array( $file, $linked, true ) ) {
			$problems[] = "$file is not linked from " . DOCS_INDEX . '.';
		}
	}

	return $problems;
}

/** @return list<array{int, string}> Line number and target of each inline link, outside code. */
function docs_links( string $markdown ): array {
	$links = [];
	$fence = false;
	foreach ( explode( "\n", $markdown ) as $index => $line ) {
		if ( preg_match( '/^\s*(?:```|~~~)/', $line ) ) {
			$fence = ! $fence;
			continue;
		}
		if ( $fence ) {
			continue;
		}
		$line = (string) preg_replace( '/(?<!`)(`+)(?!`).*?(?<!`)\1(?!`)/', '', $line );
		// The label may itself be `code`, which the line above has emptied.
		if ( preg_match_all( '/\]\(\s*<?([^)\s>]+)>?(?:\s+"[^"]*")?\s*\)/', $line, $found ) ) {
			foreach ( $found[1] as $target ) {
				$links[] = [ $index + 1, $target ];
			}
		}
	}

	return $links;
}

/**
 * @param list<string> $files
 * @return list<string>
 */
function docs_broken_links( string $root, array $files ): array {
	$problems = [];
	$anchors  = [];
	foreach ( $files as $file ) {
		foreach ( docs_links( (string) file_get_contents( "$root/$file" ) ) as [ $line, $target ] ) {
			if ( preg_match( '#^(?:[a-z][a-z0-9+.-]*:|//)#i', $target ) ) {
				continue;
			}
			[ $path, $anchor ] = array_pad( explode( '#', rawurldecode( $target ), 2 ), 2, '' );
			$resolved          = '' === $path ? "$root/$file" : ( str_starts_with( $path, '/' ) ? $root . $path : dirname( "$root/$file" ) . "/$path" );
			if ( ! file_exists( $resolved ) ) {
				$problems[] = "$file:$line links to a missing file: $target";
				continue;
			}
			if ( '' === $anchor || ! is_file( $resolved ) || ! str_ends_with( $resolved, '.md' ) ) {
				continue;
			}
			$anchors[ $resolved ] ??= docs_anchors( (string) file_get_contents( $resolved ) );
			if ( ! in_array( strtolower( $anchor ), $anchors[ $resolved ], true ) ) {
				$problems[] = "$file:$line links to a missing heading: $target";
			}
		}
	}

	return $problems;
}

/** @return list<string> Heading anchors as GitHub writes them, plus explicit ids. */
function docs_anchors( string $markdown ): array {
	$anchors = [];
	$seen    = [];
	$fence   = false;
	foreach ( explode( "\n", $markdown ) as $line ) {
		if ( preg_match( '/^\s*(?:```|~~~)/', $line ) ) {
			$fence = ! $fence;
		} elseif ( ! $fence && preg_match( '/^#{1,6}\s+(.+?)\s*#*\s*$/', $line, $match ) ) {
			$text = (string) preg_replace( '/\[([^\]]*)\]\([^)]*\)/', '$1', $match[1] );
			$slug = strtolower( (string) preg_replace( '/[^\p{L}\p{N}\s_-]/u', '', $text ) );
			$slug = str_replace( ' ', '-', trim( $slug ) );
			$seen[ $slug ] = ( $seen[ $slug ] ?? -1 ) + 1;
			$anchors[]     = 0 === $seen[ $slug ] ? $slug : $slug . '-' . $seen[ $slug ];
		}
		if ( preg_match_all( '/<a\s+(?:id|name)="([^"]+)"/i', $line, $found ) ) {
			array_push( $anchors, ...array_map( 'strtolower', $found[1] ) );
		}
	}

	return $anchors;
}

/**
 * @param list<string> $files
 * @return list<string>
 */
function docs_private_text( string $root, array $files ): array {
	$problems = [];
	foreach ( $files as $file ) {
		foreach ( explode( "\n", (string) file_get_contents( "$root/$file" ) ) as $index => $line ) {
			foreach ( DOCS_PRIVATE_PATTERNS as $name => $pattern ) {
				if ( preg_match( $pattern, $line ) ) {
					$problems[] = $file . ':' . ( $index + 1 ) . " looks like it holds a $name.";
				}
			}
		}
	}

	return $problems;
}

/** Builds the reference page from the code. The output depends on the source alone. */
function docs_code_reference( string $root ): string {
	$main = (string) file_get_contents( "$root/cetech-woocommerce-delivery-engine.php" );
	$head = static function ( string $field ) use ( $main ): string {
		return preg_match( '/^\s*\*?\s*' . preg_quote( $field, '/' ) . ':\s*(.+?)\s*$/mi', $main, $match ) ? $match[1] : 'not stated';
	};

	$out   = [];
	$out[] = '# Code reference';
	$out[] = '';
	$out[] = '<!-- Generated by scripts/verify-docs.php. Do not edit by hand. -->';
	$out[] = '';
	$out[] = 'Built from the source by `php scripts/verify-docs.php --write`. CI fails when this page and the code disagree, so everything here is **VERIFIED** against the commit you are reading. Explanations are in [ARCHITECTURE.md](../architecture/ARCHITECTURE.md) and [DATABASE_DESIGN.md](../architecture/DATABASE_DESIGN.md).';
	$out[] = '';
	$out[] = '## Identity';
	$out[] = '';
	array_push(
		$out,
		...docs_table(
			[ 'Item', 'Value' ],
			[
				[ 'Plugin version', '`' . $head( 'Version' ) . '`' ],
				[ 'Database (schema) version', '`' . SchemaVersion::TARGET . '`' ],
				[ 'WordPress, at least', $head( 'Requires at least' ) ],
				[ 'PHP, at least', $head( 'Requires PHP' ) ],
				[ 'WooCommerce, at least', $head( 'WC requires at least' ) ],
				[ 'Text domain', '`' . $head( 'Text Domain' ) . '`' ],
			]
		)
	);

	$rows = [];
	foreach ( ( new FeatureFlags() )->defaults() as $flag => $default ) {
		$text   = FeatureFlagLabels::describe( $flag );
		$rows[] = [ "`$flag`", $default ? '**on**' : 'off', $text['label'], $text['description'] . ( isset( $text['caution'] ) ? ' ' . $text['caution'] : '' ) ];
	}
	$out[] = '## Feature switches (' . count( $rows ) . ')';
	$out[] = '';
	$out[] = 'Each switch is a WordPress option named `' . FeatureFlags::OPTION_PREFIX . '` plus the name below. The texts are the ones staff see.';
	$out[] = '';
	array_push( $out, ...docs_table( [ 'Switch', 'Default', 'Label', 'What staff are told' ], $rows ) );

	$rows = [];
	foreach ( glob( "$root/database/migrations/*.php" ) ?: [] as $file ) {
		$rows[] = [ ( require $file )->get_version(), '`' . basename( $file, '.php' ) . '`' ];
	}
	usort( $rows, static fn( array $a, array $b ): int => (int) $a[0] <=> (int) $b[0] );
	$out[] = '## Migrations (' . count( $rows ) . ')';
	$out[] = '';
	array_push( $out, ...docs_table( [ 'Database version', 'Migration' ], $rows ) );

	$groups = [];
	foreach ( DataLifecycleManifest::definitions() as $entry ) {
		$groups[ $entry['storage_adapter'] ][] = $entry;
	}
	$tables = [];
	foreach ( $groups['plugin_table'] ?? [] as $entry ) {
		$tables[ $entry['owner'] ][] = '`' . $entry['storage_key'] . '`';
	}
	unset( $groups['plugin_table'] );
	$rows = [];
	foreach ( $tables as $owner => $names ) {
		$rows[] = [ $owner, (string) count( $names ), implode( ', ', $names ) ];
	}
	$out[] = '## Database tables (' . array_sum( array_map( 'count', $tables ) ) . ')';
	$out[] = '';
	$out[] = 'Full names are the WordPress table prefix, then `delivery_engine_`, then the name below.';
	$out[] = '';
	array_push( $out, ...docs_table( [ 'Owner', 'Tables', 'Names' ], $rows ) );

	$out[] = '## Other stored data and scheduled work';
	$out[] = '';
	$out[] = 'From the data inventory in `src/Bootstrap/DataLifecycleManifest.php`. "Lives for" is the plugin\'s own expiry, where it has one. `shared_*` entries belong to WordPress, WooCommerce or another system: the plugin only names them so that it never deletes them.';
	$out[] = '';
	$rows = [];
	foreach ( $groups as $adapter => $entries ) {
		foreach ( $entries as $entry ) {
			if ( in_array( $entry['storage_key'], DataLifecycleManifest::FEATURE_FLAG_OPTIONS, true ) ) {
				continue;
			}
			$ttl    = $entry['expires_after_seconds'];
			$rows[] = [ $adapter, '`' . $entry['storage_key'] . '`', $entry['owner'], null === $ttl ? '' : number_format( (float) $ttl ) . ' s' ];
		}
	}
	array_push( $out, ...docs_table( [ 'Kind', 'Name', 'Owner', 'Lives for' ], $rows ) );

	$out[] = '## Capabilities (' . count( DataLifecycleManifest::CAPABILITIES ) . ')';
	$out[] = '';
	foreach ( DataLifecycleManifest::CAPABILITIES as $capability ) {
		$out[] = "- `$capability`";
	}
	$out[] = '';

	$statuses = array_map( static fn( ShipmentStatus $status ): string => $status->value, ShipmentStatus::cases() );
	$out[]    = '## Shipment statuses (' . count( $statuses ) . ')';
	$out[]    = '';
	$out[]    = '`' . implode( '`, `', $statuses ) . '`';
	$out[]    = '';

	$api  = docs_json( "$root/docs/api/cetech-de-v1.openapi.json" );
	$rows = [];
	foreach ( $api['paths'] as $path => $methods ) {
		foreach ( array_intersect_key( $methods, array_flip( [ 'get', 'post', 'put', 'patch', 'delete' ] ) ) as $method => $operation ) {
			$rows[] = [ '`' . strtoupper( $method ) . ' /wp-json/cetech-de/v1' . $path . '`', $operation['summary'] ?? '' ];
		}
	}
	$out[] = '## REST routes (' . count( $rows ) . ')';
	$out[] = '';
	array_push( $out, ...docs_table( [ 'Route', 'Purpose' ], $rows ) );

	$events = docs_json( "$root/docs/api/cetech-de-events-v1.asyncapi.json" )['components']['messages'];
	$rows   = [];
	foreach ( $events as $name => $message ) {
		$rows[] = [ "`$name`", $message['summary'] ?? '' ];
	}
	$out[] = '## Events and webhooks (' . count( $rows ) . ')';
	$out[] = '';
	array_push( $out, ...docs_table( [ 'Event', 'Meaning' ], $rows ) );

	$hooks = [];
	foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( "$root/src", FilesystemIterator::SKIP_DOTS ) ) as $file ) {
		if ( 'php' === $file->getExtension() && preg_match_all( "/\b(apply_filters|do_action)\(\s*'(cetech_de_[a-z0-9_]+)'/", (string) file_get_contents( $file->getPathname() ), $found, PREG_SET_ORDER ) ) {
			foreach ( $found as [ , $kind, $name ] ) {
				$path                          = strtr( substr( $file->getPathname(), strlen( $root ) + 1 ), '\\', '/' );
				$hooks[ $name ]['kind']        = 'do_action' === $kind ? 'action' : 'filter';
				$hooks[ $name ]['in'][ $path ] = "`$path`";
			}
		}
	}
	ksort( $hooks );
	$rows = [];
	foreach ( $hooks as $name => $hook ) {
		ksort( $hook['in'] );
		$rows[] = [ "`$name`", $hook['kind'], implode( ', ', $hook['in'] ) ];
	}
	$out[] = '## Extension points for PHP code (' . count( $rows ) . ')';
	$out[] = '';
	array_push( $out, ...docs_table( [ 'Hook', 'Kind', 'Called in' ], $rows ) );

	return rtrim( implode( "\n", $out ) ) . "\n";
}

/** @return array<string, mixed> */
function docs_json( string $path ): array {
	return json_decode( (string) file_get_contents( $path ), true, 512, JSON_THROW_ON_ERROR );
}

/**
 * @param list<string>       $head
 * @param list<list<string>> $rows
 * @return list<string>
 */
function docs_table( array $head, array $rows ): array {
	$line = static fn( array $cells ): string => '| ' . implode( ' | ', array_map( static fn( string $cell ): string => str_replace( [ '|', "\n" ], [ '\|', ' ' ], $cell ), $cells ) ) . ' |';

	return [ $line( $head ), '|' . str_repeat( ' --- |', count( $head ) ), ...array_map( $line, $rows ), '' ];
}
