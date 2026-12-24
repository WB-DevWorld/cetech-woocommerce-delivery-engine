<?php
declare(strict_types=1);

/**
 * Builds languages/cetech-woocommerce-delivery-engine.pot, the list of texts that can be translated.
 *
 *   php scripts/make-translation-template.php            write the template
 *   php scripts/make-translation-template.php --check    write nothing, exit 1 when the template is out of date
 *
 * Needs WP-CLI: `wp` on the PATH, or WP_CLI_PHAR=/path/to/wp-cli.phar. No WordPress or database is needed.
 * When to run it is in docs/engineering/DEVELOPMENT_GUIDE.md, under "Translations".
 */

const POT_DOMAIN = 'cetech-woocommerce-delivery-engine';
const POT_FILE   = 'languages/' . POT_DOMAIN . '.pot';
const POT_ISSUES = 'https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues';

/** Folders that are not part of the plugin that a shop runs. */
const POT_EXCLUDE = 'docs,scripts,hq,tests,docker,vendor,node_modules,dist,build,training,Design Reference';

const POT_FUNCTIONS = [ '__', '_e', '_x', '_ex', '_n', '_nx', 'esc_html__', 'esc_html_e', 'esc_html_x', 'esc_attr__', 'esc_attr_e', 'esc_attr_x' ];

/**
 * Texts that reach a translation function through a variable in a way that pot_wrapped_texts() cannot follow.
 * A pair is singular and plural. The parts that are put together at run time are named in the comment.
 */
const POT_VARIABLE_TEXTS = [
	'src/Presentation/Frontend/QuoteReviewRenderer.php'                    => [ 'Refresh delivery', 'Confirm delivery price', 'Retry same request' ],
	'src/Application/ServicePromise/Presentation/PublicPromiseFormatter.php' => [
		[ 'minute', 'minutes' ],
		[ 'calendar day', 'calendar days' ],
		[ 'business minute', 'business minutes' ],
		[ 'business day', 'business days' ],
	],
	// ucfirst( $verb ) . ' exact version'.
	'src/Presentation/Admin/PromiseConfigurationPage.php'                  => [ 'Seal exact version', 'Publish exact version', 'Schedule exact version', 'Activate exact version', 'Retire exact version' ],
];

if ( PHP_SAPI === 'cli' && isset( $argv[0] ) && realpath( $argv[0] ) === __FILE__ ) {
	exit( pot_main( dirname( __DIR__ ), in_array( '--check', $argv, true ) ) );
}

function pot_main( string $root, bool $check ): int {
	$fresh = pot_generate( $root );
	if ( null === $fresh ) {
		return 2;
	}
	$path = "$root/" . POT_FILE;
	if ( ! $check ) {
		if ( ! is_dir( dirname( $path ) ) ) {
			mkdir( dirname( $path ), 0777, true );
		}
		file_put_contents( $path, $fresh );
		echo 'Wrote ' . POT_FILE . ' with ' . count( pot_texts( $fresh ) ) . " texts.\n";
		return 0;
	}
	$saved   = is_readable( $path ) ? pot_texts( (string) file_get_contents( $path ) ) : [];
	$current = pot_texts( $fresh );
	$missing = array_diff( $current, $saved );
	$old     = array_diff( $saved, $current );
	if ( [] === $missing && [] === $old ) {
		echo POT_FILE . ' is up to date, ' . count( $current ) . " texts.\n";
		return 0;
	}
	echo POT_FILE . ' is out of date: ' . count( $missing ) . ' new texts, ' . count( $old ) . " no longer used.\n";
	foreach ( [ '+' => $missing, '-' => $old ] as $sign => $texts ) {
		foreach ( array_slice( $texts, 0, 10 ) as $text ) {
			echo "  $sign " . strtok( $text, "\n" ) . "\n";
		}
	}
	echo "Run: php scripts/make-translation-template.php\n";
	return 1;
}

function pot_generate( string $root ): ?string {
	$folder = sys_get_temp_dir() . '/cetech-de-pot-' . bin2hex( random_bytes( 6 ) );
	mkdir( $folder );
	$extra  = "$folder/extra.pot";
	$output = "$folder/output.pot";
	try {
		file_put_contents( $extra, pot_from_texts( pot_extra_texts( $root ) ) );
		$phar    = getenv( 'WP_CLI_PHAR' );
		$command = false !== $phar && '' !== $phar ? [ PHP_BINARY, '-d', 'memory_limit=1G', $phar ] : [ 'wp' ];
		$headers = json_encode( [ 'Report-Msgid-Bugs-To' => POT_ISSUES ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES );
		array_push( $command, 'i18n', 'make-pot', $root, $output, '--slug=' . POT_DOMAIN, '--domain=' . POT_DOMAIN, '--exclude=' . POT_EXCLUDE, "--merge=$extra", "--headers=$headers", '--skip-audit', '--allow-root' );
		// Escaped as one string, so that Windows finds wp.bat as well.
		passthru( implode( ' ', array_map( 'escapeshellarg', $command ) ), $status );
		if ( 0 !== $status || ! is_readable( $output ) ) {
			fwrite( STDERR, "WP-CLI could not build the template. Install WP-CLI, or set WP_CLI_PHAR to wp-cli.phar.\n" );
			return null;
		}
		return pot_without_line_numbers( (string) file_get_contents( $output ) );
	} finally {
		array_map( 'unlink', glob( "$folder/*" ) ?: [] );
		rmdir( $folder );
	}
}

/** Line numbers change with every edit, so the template names files only. */
function pot_without_line_numbers( string $pot ): string {
	$lines = preg_replace( '/^(#: .+?):\d+$/m', '$1', str_replace( "\r\n", "\n", $pot ) );
	return (string) preg_replace( '/^(#: .+\n)\1+/m', '$1', (string) $lines );
}

/**
 * The texts of a template, without header, comments and file names.
 *
 * @return list<string>
 */
function pot_texts( string $pot ): array {
	$texts = [];
	foreach ( explode( "\n\n", str_replace( "\r\n", "\n", trim( $pot ) ) ) as $entry ) {
		$lines = array_filter( explode( "\n", $entry ), static fn ( string $line ): bool => '' !== $line && '#' !== $line[0] && ! str_starts_with( $line, 'msgstr' ) );
		$text  = implode( "\n", $lines );
		if ( str_starts_with( $text, 'msg' ) && ! str_starts_with( $text, "msgid \"\"\n\"Content" ) && ! str_contains( $text, '"X-Domain:' ) ) {
			$texts[] = $text;
		}
	}
	return array_values( array_unique( $texts ) );
}

/**
 * Texts that WP-CLI cannot see, with the file they come from.
 *
 * @return array<string, list<string|array{string, string}>>
 */
function pot_extra_texts( string $root ): array {
	$found = POT_VARIABLE_TEXTS;
	$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( "$root/src", FilesystemIterator::SKIP_DOTS ) );
	foreach ( $files as $file ) {
		if ( 'php' !== $file->getExtension() ) {
			continue;
		}
		$texts = pot_wrapped_texts( (string) file_get_contents( $file->getPathname() ) );
		if ( [] !== $texts ) {
			$name           = str_replace( '\\', '/', substr( $file->getPathname(), strlen( $root ) + 1 ) );
			$found[ $name ] = array_merge( $found[ $name ] ?? [], $texts );
		}
	}
	ksort( $found );
	return $found;
}

/**
 * Finds methods such as tr( $text ) that hand a variable to a translation function, and returns the
 * literal texts that the same file gives them. Codes such as 'site_key' are left out: a text has a
 * space or starts with a capital letter.
 *
 * @return list<string>
 */
function pot_wrapped_texts( string $source ): array {
	$tokens = array_values( array_filter(
		token_get_all( $source ),
		static fn ( $token ): bool => ! is_array( $token ) || ! in_array( $token[0], [ T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ], true )
	) );
	$text     = static fn ( int $i ): string => is_array( $tokens[ $i ] ?? '' ) ? $tokens[ $i ][1] : (string) ( $tokens[ $i ] ?? '' );
	$is       = static fn ( int $i, int $type ): bool => is_array( $tokens[ $i ] ?? null ) && $type === $tokens[ $i ][0];
	$wrappers = [];
	$method   = '';
	foreach ( array_keys( $tokens ) as $i ) {
		if ( $is( $i, T_FUNCTION ) && $is( $i + 1, T_STRING ) ) {
			$method = $text( $i + 1 );
		}
		if ( '' !== $method && in_array( ltrim( $text( $i ), '\\' ), POT_FUNCTIONS, true ) && '(' === $text( $i + 1 ) && $is( $i + 2, T_VARIABLE ) && ! $is( $i - 1, T_OBJECT_OPERATOR ) && pot_takes( $tokens, $method, $text( $i + 2 ) ) ) {
			$wrappers[ $method ] = true;
		}
	}
	$texts = [];
	foreach ( array_keys( $tokens ) as $i ) {
		if ( ! isset( $wrappers[ $text( $i ) ] ) || '(' !== $text( $i + 1 ) || ! ( $is( $i - 1, T_OBJECT_OPERATOR ) || $is( $i - 1, T_DOUBLE_COLON ) ) ) {
			continue;
		}
		for ( $depth = 0, $j = $i + 1; isset( $tokens[ $j ] ); $j++ ) {
			$depth += [ '(' => 1, ')' => -1 ][ $text( $j ) ] ?? 0;
			if ( 0 === $depth ) {
				break;
			}
			if ( ! $is( $j, T_CONSTANT_ENCAPSED_STRING ) || $is( $j + 1, T_DOUBLE_ARROW ) || '.' === $text( $j - 1 ) || '.' === $text( $j + 1 ) ) {
				continue;
			}
			$value = pot_literal( $text( $j ) );
			if ( 1 === preg_match( '/^[A-Z]|\S \S/', $value ) ) {
				$texts[ $value ] = $value;
			}
		}
	}
	return array_values( $texts );
}

/** Whether $variable is a parameter of $method. @param list<array{int, string, int}|string> $tokens */
function pot_takes( array $tokens, string $method, string $variable ): bool {
	foreach ( $tokens as $i => $token ) {
		if ( ! is_array( $token ) || T_FUNCTION !== $token[0] || $method !== ( $tokens[ $i + 1 ][1] ?? '' ) ) {
			continue;
		}
		for ( $j = $i + 2; isset( $tokens[ $j ] ) && ')' !== $tokens[ $j ]; $j++ ) {
			if ( is_array( $tokens[ $j ] ) && $variable === $tokens[ $j ][1] ) {
				return true;
			}
		}
	}
	return false;
}

function pot_literal( string $code ): string {
	$body = substr( $code, 1, -1 );
	return "'" === $code[0] ? strtr( $body, [ "\\'" => "'", '\\\\' => '\\' ] ) : stripcslashes( $body );
}

/** @param array<string, list<string|array{string, string}>> $files */
function pot_from_texts( array $files ): string {
	$quote = static fn ( string $text ): string => '"' . addcslashes( $text, "\"\\\n\t" ) . '"';
	$pot   = "msgid \"\"\nmsgstr \"\"\n\"Content-Type: text/plain; charset=UTF-8\\n\"\n";
	$seen  = [];
	foreach ( $files as $file => $texts ) {
		foreach ( $texts as $text ) {
			$seen[ json_encode( $text, JSON_THROW_ON_ERROR ) ][] = $file;
		}
	}
	foreach ( $seen as $key => $sources ) {
		$text   = json_decode( $key, true, 8, JSON_THROW_ON_ERROR );
		$format = str_contains( is_array( $text ) ? implode( $text ) : $text, '%' ) ? "#, php-format\n" : '';
		$pot   .= "\n#: " . implode( "\n#: ", array_unique( $sources ) ) . "\n$format";
		$pot   .= is_array( $text )
			? 'msgid ' . $quote( $text[0] ) . "\nmsgid_plural " . $quote( $text[1] ) . "\nmsgstr[0] \"\"\nmsgstr[1] \"\"\n"
			: 'msgid ' . $quote( $text ) . "\nmsgstr \"\"\n";
	}
	return $pot;
}
