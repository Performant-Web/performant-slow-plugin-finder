<?php
/**
 * Cli\Command: list and compare print what the screen shows (SPEC §9 #14, F9).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder\Tests;

use Performant\SlowPluginFinder\Attribute\Labeler;
use Performant\SlowPluginFinder\Cli\Command;
use Performant\SlowPluginFinder\Report\RunStore;
use RuntimeException;
use WP_UnitTestCase;

/**
 * Covers src/Cli/Command.php with captured output.
 */
class CliCommandTest extends WP_UnitTestCase {

	/**
	 * Printed items: format, fields, rows.
	 *
	 * @var array
	 */
	private $printed = array();

	/**
	 * Printed lines.
	 *
	 * @var string[]
	 */
	private $lines = array();

	/**
	 * Notes sent to STDERR.
	 *
	 * @var string[]
	 */
	private $notes = array();

	/**
	 * Recorded loopback requests: url, args.
	 *
	 * @var array
	 */
	private $requests = array();

	private function command(): Command {
		return new Command(
			new RunStore(),
			function ( $format, $fields, $rows ) {
				$this->printed[] = array( $format, $fields, $rows );
			},
			function ( $line ) {
				$this->lines[] = $line;
			},
			function ( $message ) {
				throw new RuntimeException( esc_html( $message ) ); // Stands in for WP_CLI::error() and its exit 1.
			},
			0,
			function ( $text ) {
				$this->notes[] = $text;
			}
		);
	}

	private function row( string $kind, string $slug, int $queries, string $name = '' ): array {
		return array(
			'kind'    => $kind,
			'slug'    => $slug,
			'name'    => $name,
			'queries' => $queries,
		);
	}

	private function run_of( string $path, int $time, int $queries, array $extra = array() ): int {
		$rows = array_merge(
			array(
				array(
					'kind'    => 'plugin',
					'slug'    => 'lab-queries',
					'name'    => 'Lab Queries',
					'queries' => $queries,
				),
			),
			$extra
		);
		return ( new RunStore() )->save(
			array(
				'path'    => $path,
				'time'    => $time,
				'wp'      => '6.9',
				'version' => '0.1.0',
				'report'  => array(
					'rows'    => $rows,
					'methods' => Labeler::METHODS,
				),
			)
		);
	}

	public function test_list_prints_paths_by_last_measured_descending() {
		$this->run_of( '/old', 1000, 1 );
		$this->run_of( '/new', 2000, 1 );
		$this->run_of( '/new', 3000, 1 );
		$this->command()->list_( array(), array() );

		$this->assertSame( 'table', $this->printed[0][0] );
		$this->assertSame( array( '/new', '/old' ), wp_list_pluck( $this->printed[0][2], 'path' ) );
		$this->assertSame( 2, $this->printed[0][2][0]['runs'] );
		$this->assertSame( wp_date( 'Y-m-d H:i:s', 3000 ), $this->printed[0][2][0]['last'] );
	}

	public function test_list_with_address_json_gives_runs_newest_first_with_report_keys() {
		$first  = $this->run_of( '/', 1000, 1 );
		$second = $this->run_of( '/', 2000, 1 );
		$this->command()->list_(
			array(),
			array(
				'address' => '/',
				'format'  => 'json',
			)
		);

		$this->assertSame( 'json', $this->printed[0][0] );
		$this->assertSame( array( $second, $first ), wp_list_pluck( $this->printed[0][2], 'id' ) );
		$this->assertArrayHasKey( 'rows', $this->printed[0][2][0]['report'] );
		$this->assertSame( Labeler::METHODS, $this->printed[0][2][0]['report']['methods'] );
	}

	public function test_list_with_address_table_prints_latest_report_and_method_lines() {
		$this->run_of( '/', 1000, 5, array( $this->row( 'core', 'core', 2 ) ) );
		$this->command()->list_( array(), array( 'address' => '/' ) );

		$this->assertCount( 2, $this->printed );
		$this->assertContains( 'WordPress core', wp_list_pluck( $this->printed[1][2], 'Plugin' ) );
		$this->assertContains( 'n/a', wp_list_pluck( $this->printed[1][2], 'Load time (ms)' ) );
		$this->assertContains( 'not measured: install the early loader', wp_list_pluck( $this->printed[1][2], 'Load time (ms)' ) );
		foreach ( Labeler::METHODS as $key ) {
			$this->assertContains( Labeler::method_text( $key ), $this->lines );
		}
	}

	public function test_empty_list_in_json_is_an_empty_array() {
		$this->command()->list_( array(), array( 'format' => 'json' ) );
		$this->assertSame( array( array( 'json', array(), array() ) ), $this->printed );
	}

	public function test_compare_prints_before_after_difference_and_not_active() {
		$one = $this->run_of( '/', 1000, 7 );
		$two = $this->run_of( '/', 2000, 9, array( $this->row( 'plugin', 'new-one', 3, 'New One' ) ) );
		$this->command()->compare( array( (string) $one, (string) $two ), array() );

		$rows = array_column( $this->printed[0][2], null, 'Plugin' );
		$this->assertSame( '7 → 9 +2', $rows['Lab Queries']['Queries'] );
		$this->assertSame( 'not active → 3', $rows['New One']['Queries'] );
		$this->assertSame( array( 'Plugin', 'Queries', 'Query time (ms)', 'Load time (ms)', 'Scripts', 'Styles', 'Autoloaded (bytes)' ), $this->printed[0][1] );
		$this->assertContains( Labeler::method_text( 'call_stack' ), $this->lines );
	}

	public function test_compare_json_keeps_the_comparers_keys() {
		$one = $this->run_of( '/', 1000, 7 );
		$two = $this->run_of( '/', 2000, 9 );
		$this->command()->compare( array( $one, $two ), array( 'format' => 'json' ) );

		$result = $this->printed[0][2][0];
		$this->assertSame( 7, $result['rows'][0]['queries']['before'] );
		$this->assertSame( 2, $result['rows'][0]['queries']['diff'] );
		$this->assertSame( Labeler::METHODS, $result['methods'] );
	}

	public function test_unknown_run_is_an_error() {
		$one = $this->run_of( '/', 1000, 7 );
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'Run 4242 not found.' );
		$this->command()->compare( array( $one, 4242 ), array() );
	}

	public function test_runs_of_two_addresses_are_an_error() {
		$one = $this->run_of( '/a', 1000, 7 );
		$two = $this->run_of( '/b', 2000, 9 );
		$this->expectException( RuntimeException::class );
		$this->command()->compare( array( $one, $two ), array() );
	}

	public function test_bad_format_is_an_error() {
		$this->expectException( RuntimeException::class );
		$this->command()->list_( array(), array( 'format' => 'yaml' ) );
	}

	/**
	 * Answers the loopback, recording it; stores a run when asked, as the measured request would.
	 *
	 * @param bool $store Whether the "page" stores a run.
	 */
	private function fake_loopback( bool $store ): void {
		$this->requests = array();
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( $store ) {
				$this->requests[] = array( $url, $args );
				if ( $store ) {
					$this->run_of( '/', time(), 7 );
				}
				return array(
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'body'     => '',
					'headers'  => array(),
					'cookies'  => array(),
				);
			},
			10,
			3
		);
	}

	private function admin_id(): int {
		$id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $id );
		}
		return $id;
	}

	public function test_measure_stores_one_run_and_prints_its_table(): void {
		$this->fake_loopback( true );
		$user = get_user_by( 'id', $this->admin_id() );
		$this->command()->measure( array( home_url( '/' ) ), array( 'user' => $user->user_login ) );

		$this->assertCount( 1, $this->requests );
		$this->assertCount( 1, ( new RunStore() )->runs( '/' ) );
		$this->assertSame( 'table', $this->printed[0][0] );
		$this->assertSame( 'Lab Queries', $this->printed[0][2][0]['Plugin'] );
	}

	public function test_measure_json_prints_the_reports_keys(): void {
		$this->fake_loopback( true );
		$assoc = array(
			'user'   => (string) $this->admin_id(),
			'format' => 'json',
		);
		$this->command()->measure( array( home_url( '/' ) ), $assoc );

		$this->assertSame( 'json', $this->printed[0][0] );
		$this->assertSame( array( 'rows', 'methods' ), $this->printed[0][1] );
	}

	public function test_measure_refuses_no_user_and_editors_without_a_token(): void {
		$this->fake_loopback( true );
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		foreach ( array( array(), array( 'user' => (string) $editor ) ) as $assoc ) {
			try {
				$this->command()->measure( array( home_url( '/' ) ), $assoc );
				$this->fail( 'Expected an error.' );
			} catch ( RuntimeException $e ) {
				$this->assertSame( 'Run this as an administrator: --user=&lt;login&gt;.', $e->getMessage() );
			}
		}
		$this->assertSame( array(), $this->requests );
		global $wpdb;
		$this->assertSame( '0', (string) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_perfslow\\_token\\_%'" ) ); // phpcs:ignore WordPress.DB
	}

	public function test_measure_refuses_another_site_without_a_request(): void {
		$this->fake_loopback( true );
		$this->expectException( RuntimeException::class );
		try {
			$this->command()->measure( array( 'https://example.org/' ), array( 'user' => (string) $this->admin_id() ) );
		} finally {
			$this->assertSame( array(), $this->requests );
		}
	}

	public function test_measure_without_a_run_names_the_cache_cause_and_fix(): void {
		$this->fake_loopback( false );
		try {
			$this->command()->measure( array( home_url( '/' ) ), array( 'user' => (string) $this->admin_id() ) );
			$this->fail( 'Expected an error.' );
		} catch ( RuntimeException $e ) {
			$this->assertStringContainsString( 'page cache', $e->getMessage() );
			$this->assertStringContainsString( 'Fix:', $e->getMessage() );
		}
	}

	public function test_measure_goes_only_to_this_host_and_never_outputs_the_cookie(): void {
		$this->fake_loopback( true );
		$this->command()->measure( array( home_url( '/' ) ), array( 'user' => (string) $this->admin_id() ) );

		list( $url, $args ) = $this->requests[0];
		$this->assertSame( wp_parse_url( home_url(), PHP_URL_HOST ), wp_parse_url( $url, PHP_URL_HOST ) );
		$this->assertSame( 0, $args['redirection'] );
		$cookie = $args['cookies'][ LOGGED_IN_COOKIE ];
		$this->assertNotSame( '', $cookie );
		$this->assertStringNotContainsString( $cookie, wp_json_encode( array( $this->printed, $this->lines ) ) );
		$this->assertStringNotContainsString( $cookie, wp_json_encode( wp_load_alloptions() ) );
	}

	public function test_list_with_only_path_lists_every_address(): void {
		$this->run_of( '/a', 1000, 1 );
		$this->run_of( '/b', 2000, 1 );
		$this->command()->list_(
			array(),
			array(
				'path'   => '/a',
				'format' => 'json',
			)
		);

		$this->assertSame( array( '/b', '/a' ), wp_list_pluck( $this->printed[0][2], 'path' ) );
	}

	public function test_measure_refuses_csv_before_any_request(): void {
		$requests = 0;
		add_filter(
			'pre_http_request',
			function () use ( &$requests ) {
				++$requests;
				return new \WP_Error( 'blocked', 'blocked' );
			}
		);
		wp_set_current_user( $this->admin_id() );
		try {
			$this->command()->measure( array( home_url( '/' ) ), array( 'format' => 'csv' ) );
			$this->fail( 'Expected the fail callback.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'Format must be table or json.', $e->getMessage() );
		}
		$this->assertSame( 0, $requests );
	}

	public function test_command_has_only_the_three_public_subcommands(): void {
		$names = array();
		foreach ( ( new \ReflectionClass( Command::class ) )->getMethods( \ReflectionMethod::IS_PUBLIC ) as $method ) {
			if ( 0 !== strpos( $method->getName(), '__' ) ) {
				$names[] = $method->getName();
			}
		}
		sort( $names );
		$this->assertSame( array( 'compare', 'list_', 'measure' ), $names );
	}

	public function test_empty_list_in_table_format_sends_the_note_and_prints_nothing(): void {
		$this->command()->list_( array(), array() );

		$this->assertSame( array( 'No measurements yet.' ), $this->notes );
		$this->assertSame( array(), $this->printed );
	}
}
