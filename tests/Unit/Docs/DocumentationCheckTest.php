<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Docs;

use PHPUnit\Framework\TestCase;

final class DocumentationCheckTest extends TestCase {

	private string $root;

	public static function setUpBeforeClass(): void {
		require_once dirname( __DIR__, 3 ) . '/scripts/verify-docs.php';
	}

	protected function setUp(): void {
		$this->root = sys_get_temp_dir() . '/cetech-docs-' . bin2hex( random_bytes( 6 ) );
		mkdir( $this->root );
	}

	protected function tearDown(): void {
		array_map( 'unlink', glob( $this->root . '/*' ) ?: [] );
		rmdir( $this->root );
	}

	public function test_missing_files_and_headings_are_reported_with_their_line(): void {
		$this->write( 'b.md', "# First part\n\n## Same\n\n## Same\n" );
		$this->write( 'a.md', "[ok](b.md#first-part) [ok](b.md#same-1) [web](https://example.com/x)\n[gone](c.md)\n[gone](b.md#other)\n" );

		self::assertSame(
			[ 'a.md:2 links to a missing file: c.md', 'a.md:3 links to a missing heading: b.md#other' ],
			docs_broken_links( $this->root, [ 'a.md', 'b.md' ] )
		);
	}

	public function test_links_inside_code_are_ignored(): void {
		self::assertSame( [ [ 1, 'x.md' ] ], docs_links( "[`x`](x.md) `[y](y.md)`\n```\n[z](z.md)\n```\n" ) );
	}

	public function test_private_text_is_reported_without_the_value(): void {
		$token = 'ghp_' . str_repeat( 'a', 36 );
		$this->write( 'a.md', "Key $token\nLogin someone@" . "81.2.69.160\nPath /home/" . "shopuser/site\n" );

		$problems = docs_private_text( $this->root, [ 'a.md' ] );

		self::assertContains( 'a.md:1 looks like it holds a GitHub token.', $problems );
		self::assertContains( 'a.md:2 looks like it holds a login at a server address.', $problems );
		self::assertContains( 'a.md:2 looks like it holds a public internet address.', $problems );
		self::assertContains( 'a.md:3 looks like it holds a server home folder.', $problems );
		self::assertStringNotContainsString( $token, implode( "\n", $problems ) );
	}

	public function test_versions_and_private_addresses_are_not_reported(): void {
		$this->write( 'a.md', "WP Rocket 3.23.5.1, 127.0.0.1, 192.168.1.10, 203.0.113.9\n" );

		self::assertSame( [], docs_private_text( $this->root, [ 'a.md' ] ) );
	}

	public function test_a_page_missing_from_the_index_is_reported(): void {
		$this->write( DOCS_INDEX, "[One](docs/knowledge/ONE.md)\n" );

		self::assertSame(
			[ 'docs/knowledge/TWO.md is not linked from ' . DOCS_INDEX . '.' ],
			docs_unlisted_files( $this->root, [ 'docs/knowledge/ONE.md', 'docs/knowledge/TWO.md', 'docs/other/THREE.md' ] )
		);
	}

	private function write( string $file, string $text ): void {
		file_put_contents( $this->root . '/' . $file, $text );
	}
}
