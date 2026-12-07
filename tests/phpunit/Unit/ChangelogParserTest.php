<?php
/**
 * Tests for Changelog_Parser.
 *
 * @package MT8\Monomi
 */

use PHPUnit\Framework\TestCase;
use MT8\Monomi\Changelog_Parser;

class ChangelogParserTest extends TestCase {

	private $parser;

	protected function setUp(): void {
		$this->parser = new Changelog_Parser();
	}

	public function test_parses_wporg_html_sections() {
		$html    = '<h4>2.0.0</h4><ul><li>Breaking: removed legacy shortcode.</li></ul>'
			. '<h4>1.9.1</h4><ul><li>Fix: typo &amp; spacing.</li></ul>'
			. '<h4>1.9.0</h4><ul><li>New: blocks.</li></ul>';
		$entries = $this->parser->parse( $html );
		$this->assertSame( array( '2.0.0', '1.9.1', '1.9.0' ), array_column( $entries, 'version' ) );
		$this->assertSame( '- Fix: typo & spacing.', $entries[1]['text'] );
	}

	public function test_parses_readme_and_markdown_headings() {
		$text = "== Changelog ==\n= 3.1 =\n* Fix A\n\n= 3.0 =\n* Fix B\n";
		$this->assertSame( array( '3.1', '3.0' ), array_column( $this->parser->parse( $text ), 'version' ) );

		$md = "## [v4.2.0] - 2026-11-01\n- x\n### 4.1.9 (2026-10-01)\n- y\n**Version 4.1.8**\n- z";
		$this->assertSame( array( '4.2.0', '4.1.9', '4.1.8' ), array_column( $this->parser->parse( $md ), 'version' ) );
	}

	public function test_ignores_bullets_and_long_lines_that_start_with_numbers() {
		$text = "= 1.1 =\n* 2.5x faster queries\n1.2.3 is the version where we changed a lot of things that matter\n";
		$entries = $this->parser->parse( $text );
		$this->assertCount( 1, $entries );
		$this->assertStringContainsString( '2.5x faster', $entries[0]['text'] );
	}

	public function test_bare_version_lines() {
		$p = $this->parser;
		$this->assertSame( '1.2.3', $p->header_version( '1.2.3 - 2024-01-01' ) );
		$this->assertSame( '1.2.3', $p->header_version( '1.2.3' ) );
		$this->assertSame( '1.2.3', $p->header_version( '1.2.3 (2024/01/01)' ) );
		$this->assertNull( $p->header_version( '2.5x faster' ) );
		$this->assertNull( $p->header_version( '- 1.2.3 fixed' ) );
	}

	public function test_extracts_only_the_update_range() {
		$text   = "= 2.1 =\n* c\n= 2.0 =\n* b\n= 1.5 =\n* a\n= 1.4 =\n* old\n";
		$result = $this->parser->extract( $text, '1.4', '2.0' );
		$this->assertTrue( $result['available'] );
		$this->assertSame( 2, $result['versions_in_range'] );
		$this->assertSame( array( '2.0', '1.5' ), array_column( $result['entries'], 'version' ) );
		$this->assertStringNotContainsString( 'old', $result['text'] );
		$this->assertStringNotContainsString( '= 2.1 =', $result['text'] );
	}

	public function test_no_changelog_is_not_available() {
		$result = $this->parser->extract( 'Bug fixes.', '1.0', '1.1' );
		$this->assertFalse( $result['available'] );
		$this->assertSame( 0, $result['versions_in_range'] );
	}

	public function test_truncates_long_text() {
		$text   = "= 1.1 =\n" . str_repeat( 'あ', 500 );
		$result = $this->parser->extract( $text, '1.0', '1.1', 100 );
		$this->assertTrue( $result['truncated'] );
		$this->assertLessThanOrEqual( 110, mb_strlen( $result['text'] ) );
	}

	public function test_detects_security_fixes() {
		$this->assertTrue( $this->parser->extract( "= 1.1 =\n* Fixed a reflected XSS.", '1.0', '1.1' )['security'] );
		$this->assertTrue( $this->parser->mentions_security( '脆弱性を修正しました' ) );
		$this->assertFalse( $this->parser->extract( "= 1.1 =\n* Tweaks.", '1.0', '1.1' )['security'] );
	}

	public function test_strips_scripts_from_html() {
		$entries = $this->parser->parse( '<h4>1.0</h4><script>alert(1)</script><p>ok</p>' );
		$this->assertSame( 'ok', $entries[0]['text'] );
	}

	public function test_breaking_upgrade_notice() {
		$this->assertTrue( $this->parser->mentions_breaking( 'This release includes a breaking change.' ) );
		$this->assertTrue( $this->parser->mentions_breaking( 'Incompatible with the previous checkout template.' ) );
		$this->assertTrue( $this->parser->mentions_breaking( 'A database update runs on activation.' ) );
		$this->assertTrue( $this->parser->mentions_breaking( '手動で更新してください。' ) );
		$this->assertTrue( $this->parser->mentions_breaking( '旧バージョンのアドオンとは互換性がありません。' ) );
		$this->assertFalse( $this->parser->mentions_breaking( 'Please backup your database before updating.' ), 'A request to back up is not a breaking change.' );
		$this->assertFalse( $this->parser->mentions_breaking( 'Compatible with WordPress 7.1.' ) );
		$this->assertFalse( $this->parser->mentions_breaking( 'WordPress 7.1 との互換性を確認しました。' ) );
		$this->assertFalse( $this->parser->mentions_breaking( '' ) );
	}
}
