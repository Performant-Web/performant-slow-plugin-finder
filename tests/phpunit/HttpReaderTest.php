<?php
/**
 * Capture\HttpReader: HTTP API calls per plugin, host only (SPEC §9 #18, F11).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder\Tests;

use Performant\SlowPluginFinder\Attribute\Labeler;
use Performant\SlowPluginFinder\Capture\HttpReader;
use Performant\SlowPluginFinder\Capture\Session;
use Performant\SlowPluginFinder\Report\RunStore;
use Performant\SlowPluginFinder\Request\TokenGuard;
use Performant\SlowPluginFinder\Token\Store;
use WP_UnitTestCase;

/**
 * Covers src/Capture/HttpReader.php and the HTTP figures in src/Attribute/Labeler.php.
 */
class HttpReaderTest extends WP_UnitTestCase {

	/**
	 * The request URI before the test; the privacy test sets its own, so tear_down puts this back.
	 *
	 * @var string|null
	 */
	private $saved_request_uri;

	public function set_up() {
		parent::set_up();
		$this->saved_request_uri = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Kept only to put back as it was.
		Lab::install( 'lab-http' );
		Lab::load( 'lab-http' );
	}

	public function tear_down() {
		HttpReader::unregister();
		Session::reset();
		remove_action( 'init', array( TokenGuard::class, 'check' ), 0 );
		TokenGuard::read_request( array() );
		// WordPress reads REQUEST_URI after the suite ends, so leave it defined: '/' as MeasuredRequestTest does.
		$_SERVER['REQUEST_URI'] = $this->saved_request_uri ?? '/';
		Lab::remove();
		parent::tear_down();
	}

	/**
	 * Runs a callback with the reader on and returns the stored part.
	 *
	 * @param callable $calls Makes the HTTP calls.
	 * @return array<string, array{count: int, ms: float, hosts: string[]}>
	 */
	private function owners( callable $calls ): array {
		Session::start();
		HttpReader::register();
		$calls();
		HttpReader::read();
		$run = Session::finish( array(), false );
		$this->assertIsArray( $run );
		return $run['parts']['http']['owners'];
	}

	public function test_lab_http_counts_three_calls_and_three_hosts() {
		$owners = $this->owners( 'lab_http_run' );
		$this->assertSame( 3, $owners['plugin|lab-http']['count'] );
		$this->assertSame( array( 'lab-a.example', 'lab-b.example', '127.0.0.1' ), $owners['plugin|lab-http']['hosts'] );
		$this->assertIsFloat( $owners['plugin|lab-http']['ms'] );
	}

	public function test_return_values_are_identical_with_and_without_the_reader() {
		$without = lab_http_run();
		HttpReader::register();
		$with = lab_http_run();
		HttpReader::unregister();
		$this->assertCount( 3, $with );
		$this->assertEquals( $without[0], $with[0] );
		$this->assertEquals( $without[1], $with[1] );
		$this->assertInstanceOf( 'WP_Error', $with[2] );
		$this->assertSame( $without[2]->get_error_code(), $with[2]->get_error_code() );
	}

	public function test_stored_run_has_host_only() {
		$this->verified_session();
		HttpReader::register();
		lab_http_run();
		HttpReader::read();
		Session::shutdown( '' );
		$runs = ( new RunStore() )->runs( '/lab-http/' );
		$this->assertCount( 1, $runs, 'The shutdown must store exactly one run.' );
		$json = wp_json_encode( $runs[0] );
		foreach ( array( '/one', 'secret', '/two', 'token=abc', 'lab-body-secret', 'headers', 'body', 'cookies', 'error' ) as $needle ) {
			$this->assertStringNotContainsString( $needle, $json, $needle );
		}
		$this->assertStringContainsString( 'lab-a.example', $json );
	}

	/**
	 * A verified administrator session, as SessionTest starts one, so that shutdown stores the run.
	 */
	private function verified_session(): void {
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user );
		if ( is_multisite() ) {
			grant_super_admin( $user );
		}
		$token = ( new Store() )->create( get_current_user_id() );
		TokenGuard::read_request( array( TokenGuard::PARAM => $token ) );
		$_SERVER['REQUEST_URI'] = '/lab-http/';
		Session::start();
		TokenGuard::check();
		Session::check();
	}

	public function test_call_from_core_code_only_counts_under_core() {
		$owners = $this->owners(
			function () {
				wp_remote_get( 'https://lab-a.example/core' );
			}
		);
		$this->assertSame( 1, $owners['core|core']['count'] );
		$this->assertArrayNotHasKey( 'plugin|lab-http', $owners );
	}

	public function test_hosts_are_capped_at_twenty_in_call_order() {
		add_filter( 'pre_http_request', '__return_empty_array', 20 );
		$owners = $this->owners(
			function () {
				for ( $i = 1; $i <= 25; $i++ ) {
					wp_remote_get( "https://h{$i}.example/x" );
				}
			}
		);
		remove_filter( 'pre_http_request', '__return_empty_array', 20 );
		$row = reset( $owners );
		$this->assertSame( 25, $row['count'] );
		$this->assertCount( 20, $row['hosts'] );
		$this->assertSame( 'h1.example', $row['hosts'][0] );
		$this->assertSame( 'h20.example', $row['hosts'][19] );
	}

	public function test_no_calls_stores_empty_owners() {
		$this->assertSame( array(), $this->owners( static function () {} ) );
	}

	/**
	 * Labels a run with the given parts.
	 *
	 * @param array<string, mixed> $parts Parts.
	 * @return array<string, mixed>
	 */
	private function label( array $parts ): array {
		return Labeler::label(
			array(
				'path'    => '/',
				'time'    => 1,
				'wp'      => '6',
				'version' => '1',
				'flags'   => array(),
				'parts'   => $parts,
			)
		);
	}

	public function test_labeler_gives_zero_without_calls_and_figures_with_them() {
		update_option( 'active_plugins', array( 'lab-http/lab-http.php' ) );
		$run  = $this->label( array( 'http' => array( 'owners' => array() ) ) );
		$rows = array_column( $run['report']['rows'], null, 'slug' );
		$this->assertSame( 0, $rows['lab-http']['http_calls'] );
		$this->assertSame( 0.0, $rows['lab-http']['http_ms'] );
		$this->assertSame( array(), $rows['lab-http']['http_hosts'] );

		$owner = array(
			'plugin|lab-http' => array(
				'count' => 3,
				'ms'    => 1.5,
				'hosts' => array( 'a.example' ),
			),
		);
		$run   = $this->label( array( 'http' => array( 'owners' => $owner ) ) );
		$rows  = array_column( $run['report']['rows'], null, 'slug' );
		$this->assertSame( 3, $rows['lab-http']['http_calls'] );
		$this->assertSame( 1.5, $rows['lab-http']['http_ms'] );
		$this->assertSame( array( 'a.example' ), $rows['lab-http']['http_hosts'] );
		$this->assertNotContains( 'http_not_observed', $run['flags'] );
	}

	public function test_missing_http_part_is_null_with_flag() {
		$run = $this->label( array() );
		foreach ( $run['report']['rows'] as $row ) {
			$this->assertNull( $row['http_calls'] );
			$this->assertNull( $row['http_ms'] );
			$this->assertNull( $row['http_hosts'] );
		}
		$this->assertContains( 'http_not_observed', $run['flags'] );
		$this->assertSame( 'HTTP calls could not be observed, so the HTTP calls column is not measured. Fix: measure again.', Labeler::flag_texts()['http_not_observed'] );
	}

	public function test_method_text() {
		$this->assertSame( 'HTTP calls: first plugin in the call stack', Labeler::method_text( 'http_stack' ) );
	}
}
