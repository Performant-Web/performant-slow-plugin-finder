<?php
/**
 * Checks that the readme holds the exact messages people search for, and that External services says None (SPEC §1, §5, §13).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder\Tests;

use Performant\SlowPluginFinder\Attribute\Labeler;
use WP_UnitTestCase;

/**
 * Keeps readme.txt in step with the messages the code shows.
 */
class ReadmeTest extends WP_UnitTestCase {

	private const NO_RESULT = 'No result arrived within 30 seconds.';

	private const PAGE_CACHE_CAUSE = 'A page cache served this page without running WordPress. Fix: exclude addresses containing `perfslow_run` from the page cache, or clear it and measure again.';

	private const NOT_MEASURED = 'not measured: install the early loader';

	private function readme(): string {
		$text = file_get_contents( dirname( __DIR__, 2 ) . '/readme.txt' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file in the repo.
		$this->assertIsString( $text );
		return $text;
	}

	public function test_every_flag_text_appears_verbatim() {
		$readme = $this->readme();
		foreach ( Labeler::flag_texts() as $key => $text ) {
			$this->assertStringContainsString( $text, $readme, "Flag text '$key' is missing from readme.txt." );
		}
	}

	public function test_no_result_message_and_page_cache_cause_appear_verbatim() {
		$readme = $this->readme();
		$this->assertStringContainsString( self::NO_RESULT, $readme );
		$this->assertStringContainsString( self::PAGE_CACHE_CAUSE, $readme );
	}

	public function test_not_measured_label_appears_verbatim() {
		$this->assertStringContainsString( self::NOT_MEASURED, $this->readme() );
	}

	public function test_external_services_says_none() {
		$this->assertMatchesRegularExpression( '/^== External services ==\n+None\./m', $this->readme() );
	}

	public function test_has_description_faq_and_privacy_sections() {
		$readme = $this->readme();
		foreach ( array( '== Description ==', '== Frequently Asked Questions ==', '== Privacy ==' ) as $heading ) {
			$this->assertStringContainsString( $heading, $readme );
		}
		$this->assertStringNotContainsString( 'in development and not yet released', $readme );
	}
}
