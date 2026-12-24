<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Embeds;

use CetechDeliveryEngine\Presentation\Embeds\EmbedNames;
use PHPUnit\Framework\TestCase;

/**
 * Machine names keep the existing `cetech_de` / `cetech-de` prefix and live in one class, so a
 * later rename can add aliases without touching the components.
 */
final class EmbedNamesTest extends TestCase {

	public function test_every_machine_name_keeps_the_existing_prefix(): void {
		foreach ( array_keys( EmbedNames::shortcodes() ) as $tag ) {
			self::assertMatchesRegularExpression( '/\Acetech_de_[a-z_]+\z/', $tag );
		}
		foreach ( array_keys( EmbedNames::blocks() ) as $name ) {
			self::assertMatchesRegularExpression( '/\Acetech-de\/[a-z-]+\z/', $name );
			self::assertSame( str_replace( 'cetech-de/', '', $name ), EmbedNames::block_folder( $name ) );
		}
		foreach ( [ EmbedNames::OPTIONS_ACTION, EmbedNames::DESTINATION_ACTION, EmbedNames::DESTINATION_SESSION_KEY, EmbedNames::DESTINATION_USER_META_KEY ] as $name ) {
			self::assertStringStartsWith( 'cetech_de_', $name );
		}
		foreach ( [ EmbedNames::SCRIPT_HANDLE, EmbedNames::STYLE_HANDLE, EmbedNames::EDITOR_SCRIPT_HANDLE ] as $handle ) {
			self::assertStringStartsWith( 'cetech-de-', $handle );
		}
	}

	public function test_shortcodes_and_blocks_cover_the_same_three_components(): void {
		$components = [ EmbedNames::COMPONENT_SELECTOR, EmbedNames::COMPONENT_INFO, EmbedNames::COMPONENT_DESTINATION ];

		self::assertSame( $components, array_values( EmbedNames::shortcodes() ) );
		self::assertSame( $components, array_values( EmbedNames::blocks() ) );
		self::assertNotSame( EmbedNames::SCRIPT_HANDLE, EmbedNames::EDITOR_SCRIPT_HANDLE );
	}

	public function test_destination_fields_never_reuse_the_add_to_cart_matching_names(): void {
		self::assertStringStartsNotWith( 'cetech_de_matching_', EmbedNames::DESTINATION_FIELD_PREFIX );
	}

	public function test_layout_hint_falls_back_to_default(): void {
		self::assertSame( 'compact', EmbedNames::layout( 'compact' ) );
		self::assertSame( 'default', EmbedNames::layout( 'wide-mobile' ) );
		self::assertSame( 'default', EmbedNames::layout( [ 'compact' ] ) );
		self::assertSame( 'default', EmbedNames::layout( null ) );
	}
}
