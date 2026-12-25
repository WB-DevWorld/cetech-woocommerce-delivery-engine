<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Translation;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Checks each translation the plugin ships. A text without a translation is allowed: it shows in English.
 */
final class TranslationFilesTest extends TestCase {

	/** @return array<string, array{string}> */
	public static function translations(): array {
		$found = [];
		foreach ( glob( dirname( __DIR__, 3 ) . '/languages/*.po' ) ?: [] as $file ) {
			$found[ basename( $file, '.po' ) ] = [ $file ];
		}

		return $found;
	}

	#[DataProvider( 'translations' )]
	public function test_placeholders_and_tags_survive_the_translation( string $file ): void {
		$wrong = [];
		foreach ( self::read_po( $file ) as $entry ) {
			foreach ( $entry['translations'] as $index => $translation ) {
				$source = 0 === $index ? $entry['id'] : ( $entry['plural'] ?? $entry['id'] );
				if ( '' !== $translation && self::markers( $source ) !== self::markers( $translation ) ) {
					$wrong[] = $source . ' => ' . $translation;
				}
			}
		}

		self::assertSame( [], $wrong );
	}

	#[DataProvider( 'translations' )]
	public function test_the_compiled_files_were_made_from_this_translation( string $file ): void {
		$expected = [];
		foreach ( self::read_po( $file ) as $entry ) {
			if ( '' === $entry['translations'][0] ) {
				continue;
			}
			$id              = ( null === $entry['context'] ? '' : $entry['context'] . "\4" ) . $entry['id'];
			$expected[ $id ] = $entry['translations'];
		}
		// Texts that only the block editor uses are in a .json file and not in the .mo file.
		$compiled = self::read_mo( substr( $file, 0, -2 ) . 'mo' );
		foreach ( glob( substr( $file, 0, -3 ) . '-*.json' ) ?: [] as $script ) {
			$compiled += json_decode( (string) file_get_contents( $script ), true, 8, JSON_THROW_ON_ERROR )['locale_data']['messages'];
		}
		unset( $compiled[''] );
		ksort( $expected );
		ksort( $compiled );

		self::assertNotSame( [], $expected );
		self::assertSame( $expected, $compiled, 'Run "wp i18n make-mo languages" and "wp i18n make-json languages --no-purge".' );
	}

	/**
	 * Numbered placeholders may change places. Plain ones may not, because PHP fills them in order.
	 *
	 * @return list<string>
	 */
	private static function markers( string $text ): array {
		preg_match_all( '/%[sdf]/', $text, $in_order );
		preg_match_all( '/%\d+\$[sdf]|\{\w+\}|<\/?\w+/', $text, $anywhere );
		$anywhere = array_unique( $anywhere[0] );
		sort( $anywhere );

		return [ ...$in_order[0], ...$anywhere ];
	}

	/** @return list<array{context: ?string, id: string, plural: ?string, translations: list<string>}> */
	private static function read_po( string $file ): array {
		$entries = [];
		foreach ( preg_split( '/\R{2,}/', trim( (string) file_get_contents( $file ) ) ) ?: [] as $block ) {
			$fields = [];
			$name   = '';
			foreach ( preg_split( '/\R/', $block ) ?: [] as $line ) {
				if ( ! preg_match( '/^(?:(msg\w+)(?:\[\d+\])?\s+)?(".*")$/', $line, $match ) ) {
					continue;
				}
				$text = (string) json_decode( $match[2], false, 2, JSON_THROW_ON_ERROR );
				if ( '' !== $match[1] ) {
					$name              = $match[1];
					$fields[ $name ][] = $text;
				} else {
					$fields[ $name ][ count( $fields[ $name ] ) - 1 ] .= $text;
				}
			}
			if ( '' !== ( $fields['msgid'][0] ?? '' ) ) {
				$entries[] = [
					'context'      => $fields['msgctxt'][0] ?? null,
					'id'           => $fields['msgid'][0],
					'plural'       => $fields['msgid_plural'][0] ?? null,
					'translations' => $fields['msgstr'],
				];
			}
		}

		return $entries;
	}

	/** @return array<string, list<string>> */
	private static function read_mo( string $file ): array {
		$data = (string) file_get_contents( $file );
		$head = unpack( 'Vmagic/Vrevision/Vcount/Vids/Vtexts', $data );
		self::assertIsArray( $head );
		self::assertSame( 0x950412de, $head['magic'] );

		$texts = [];
		for ( $i = 0; $i < $head['count']; ++$i ) {
			$id   = unpack( 'Vlength/Vstart', $data, $head['ids'] + 8 * $i );
			$text = unpack( 'Vlength/Vstart', $data, $head['texts'] + 8 * $i );
			$key  = explode( "\0", substr( $data, $id['start'], $id['length'] ) )[0];

			$texts[ $key ] = explode( "\0", substr( $data, $text['start'], $text['length'] ) );
		}

		return $texts;
	}
}
