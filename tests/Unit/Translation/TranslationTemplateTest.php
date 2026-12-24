<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Translation;

use PHPUnit\Framework\TestCase;

/** The template itself is not compared with the code here, so that a new text never fails somebody's pull request. */
final class TranslationTemplateTest extends TestCase {

	public static function setUpBeforeClass(): void {
		require_once dirname( __DIR__, 3 ) . '/scripts/make-translation-template.php';
	}

	public function test_line_numbers_are_removed_and_files_are_named_once(): void {
		self::assertSame(
			"#: src/A.php\n#: src/B.php\nmsgid \"Ends in:5\"\nmsgstr \"\"\n",
			pot_without_line_numbers( "#: src/A.php:3\r\n#: src/A.php:90\r\n#: src/B.php:1\r\nmsgid \"Ends in:5\"\r\nmsgstr \"\"\r\n" )
		);
	}

	public function test_only_a_change_of_texts_counts_as_a_difference(): void {
		$header = "# Copyright\nmsgid \"\"\nmsgstr \"\"\n\"Content-Type: text/plain\\n\"\n\"POT-Creation-Date: %s\\n\"\n\"X-Domain: x\\n\"\n";
		$old    = sprintf( $header, '2026' ) . "\n#: src/A.php\nmsgid \"One\"\nmsgstr \"\"\n\n#. Note\nmsgctxt \"verb\"\nmsgid \"Order\"\nmsgstr \"\"\n";
		$new    = sprintf( $header, '2027' ) . "\n#: src/B.php\nmsgid \"One\"\nmsgstr \"\"\n\nmsgctxt \"verb\"\nmsgid \"Order\"\nmsgstr \"\"\n";

		self::assertSame( [ 'msgid "One"', "msgctxt \"verb\"\nmsgid \"Order\"" ], pot_texts( $old ) );
		self::assertSame( pot_texts( $old ), pot_texts( $new ) );
	}

	public function test_texts_given_to_a_wrapper_method_are_found_and_codes_are_not(): void {
		$source = <<<'PHP'
<?php
class A {
	function show() {
		$this->field( 'site_key', 'Policy key', $this->value( 'site_key' ) );
		$this->field( 'mode', 'It\'s "on"', 'x' );
		self::tr( match ( $c ) { 'Not This' => 'First text.', default => 'Second text.' } );
		$this->other( 'Not a wrapper' );
		$this->field( 'a', ucfirst( $verb ) . ' joined text', '' );
	}
	function field( string $key, string $label ) { echo esc_html__( $label, 'd' ); }
	static function tr( string $text ) { return __( $text, 'd' ); }
	function other( string $text ) { $label = 'x'; return __( $label, 'd' ); }
}
PHP;
		self::assertSame( [ 'Policy key', 'It\'s "on"', 'First text.', 'Second text.' ], pot_wrapped_texts( $source ) );
	}

	public function test_extra_texts_are_written_as_valid_entries(): void {
		self::assertSame(
			[ 'msgid "Say \\"yes\\" to %s"', "msgid \"day\"\nmsgid_plural \"days\"" ],
			array_slice( pot_texts( pot_from_texts( [ 'src/A.php' => [ 'Say "yes" to %s', [ 'day', 'days' ] ] ] ) ), -2 )
		);
	}

	public function test_the_script_finds_the_texts_that_shoppers_see(): void {
		$extra = pot_extra_texts( dirname( __DIR__, 3 ) );

		self::assertContains( 'Refresh delivery', $extra['src/Presentation/Frontend/QuoteReviewRenderer.php'] );
		self::assertContains( 'Delivery window', $extra['src/Application/ServicePromise/Presentation/PublicPromiseFormatter.php'] );
	}

	public function test_the_plugin_loads_its_languages_folder(): void {
		$main = (string) file_get_contents( dirname( __DIR__, 3 ) . '/cetech-woocommerce-delivery-engine.php' );

		self::assertStringContainsString( "add_action( 'init', static fn (): bool => load_plugin_textdomain( 'cetech-woocommerce-delivery-engine', false, dirname( CETECH_DE_BASENAME ) . '/languages' ), 0 );", $main );
		self::assertMatchesRegularExpression( '#Domain Path:\s+/languages\s#', $main );
	}
}
