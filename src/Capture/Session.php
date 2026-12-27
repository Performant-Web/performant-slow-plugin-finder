<?php
/**
 * Starts, discards and finishes the measurement of one request (SPEC §9 #3, §6.3, §6.7, F1, F7, F8).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder\Capture;

use Performant\SlowPluginFinder\Attribute\Labeler;
use Performant\SlowPluginFinder\Report\RunStore;
use Performant\SlowPluginFinder\Request\TokenGuard;

/**
 * Silent: never outputs, never stores the token or a query string. Inactive unless the guard verified the token.
 */
final class Session {

	/**
	 * Parts the readers may add.
	 */
	public const PARTS = array( 'load', 'queries', 'assets', 'autoload', 'hooks', 'http', 'errors' );

	/**
	 * Error types that make us discard the run.
	 */
	private const FATAL = array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR );

	/**
	 * Whether this request is being measured.
	 *
	 * @var bool
	 */
	private static $active = false;

	/**
	 * Start mark from hrtime( true ).
	 *
	 * @var int
	 */
	private static $started_at = 0;

	/**
	 * Data added by the readers, by part.
	 *
	 * @var array<string, array<mixed>>
	 */
	private static $parts = array();

	/**
	 * Flags for the report.
	 *
	 * @var string[]
	 */
	private static $flags = array();

	/**
	 * Whether a redirect was issued.
	 *
	 * @var bool
	 */
	private static $redirected = false;

	/**
	 * The finished run, kept in memory until the run store takes it.
	 *
	 * @var array<string, mixed>|null
	 */
	private static $run = null;

	/**
	 * Run the guard's format check, and start only when there is a candidate token. Free otherwise (F8).
	 *
	 * @return void
	 */
	public static function maybe_start(): void {
		TokenGuard::read_request();
		if ( null === TokenGuard::candidate() ) {
			return;
		}
		self::start();
	}

	/**
	 * Begin collecting. Readers register their own callbacks from here.
	 *
	 * @return void
	 */
	public static function start(): void {
		self::reset();
		self::$active     = true;
		self::$started_at = (int) hrtime( true );

		$mode = self::query_saving( defined( 'SAVEQUERIES' ), defined( 'SAVEQUERIES' ) ? constant( 'SAVEQUERIES' ) : null );
		if ( 'ours' === $mode ) {
			define( 'SAVEQUERIES', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Core's own constant.
		} elseif ( 'off' === $mode ) {
			self::$flags[] = 'queries_not_saved';
		}

		add_action( 'init', array( self::class, 'check' ), 1 );
		add_filter( 'wp_redirect', array( self::class, 'mark_redirect' ), PHP_INT_MAX );
		add_action( 'shutdown', array( self::class, 'shutdown' ), PHP_INT_MAX );
		LoadTimer::register();
		QueryReader::register();
		AssetReader::register();
		AutoloadReader::register();
	}

	/**
	 * Who saves the queries: ours (not defined), site (defined true) or off (defined false).
	 *
	 * @param bool  $defined Whether SAVEQUERIES is defined.
	 * @param mixed $value   Its value.
	 * @return string
	 */
	public static function query_saving( bool $defined, $value ): string {
		if ( ! $defined ) {
			return 'ours';
		}
		return $value ? 'site' : 'off';
	}

	/**
	 * At init after the guard: discard unless the token was verified.
	 *
	 * @return void
	 */
	public static function check(): void {
		if ( 'verified' !== TokenGuard::state() ) {
			self::discard();
			return;
		}
		HttpReader::register();
		ErrorReader::register();
		HookReader::register(); // Only after the token check (SPEC §9 v0.2 data and hooks).
	}

	/**
	 * Note a redirect without changing it.
	 *
	 * @param mixed $location Redirect target.
	 * @return mixed
	 */
	public static function mark_redirect( $location ) {
		self::$redirected = true;
		return $location;
	}

	/**
	 * Whether this request is being measured.
	 *
	 * @return bool
	 */
	public static function is_active(): bool {
		return self::$active;
	}

	/**
	 * The hrtime mark taken at start.
	 *
	 * @return int
	 */
	public static function started_at(): int {
		return self::$started_at;
	}

	/**
	 * Readers hand over their data.
	 *
	 * @param string       $part One of PARTS.
	 * @param array<mixed> $data The data.
	 * @return void
	 */
	public static function add( string $part, array $data ): void {
		if ( self::$active && in_array( $part, self::PARTS, true ) ) {
			self::$parts[ $part ] = $data;
		}
	}

	/**
	 * Readers note a condition for the report.
	 *
	 * @param string $flag Flag name.
	 * @return void
	 */
	public static function flag( string $flag ): void {
		if ( self::$active && ! in_array( $flag, self::$flags, true ) ) {
			self::$flags[] = $flag;
		}
	}

	/**
	 * The `shutdown` callback: finish, label and store the run.
	 *
	 * @param mixed $last_error Injected for tests; WordPress passes an empty string here, which means none.
	 * @return void
	 */
	public static function shutdown( $last_error = null ): void {
		$run = self::finish( is_array( $last_error ) ? $last_error : null );
		if ( null !== $run ) {
			// A failed save stores nothing and prints nothing (F7).
			( new RunStore() )->save( Labeler::label( $run ) );
		}
	}

	/**
	 * End the session. Null when discarded.
	 *
	 * @param array<string, mixed>|null $last_error Injected for tests; defaults to error_get_last().
	 * @param bool|null                 $rest       Injected for tests; defaults to wp_is_serving_rest_request().
	 * @return array<string, mixed>|null
	 */
	public static function finish( ?array $last_error = null, ?bool $rest = null ): ?array {
		if ( ! self::$active ) {
			return null;
		}
		$last_error = $last_error ?? error_get_last();
		if (
			self::$redirected
			|| ( $rest ?? wp_is_serving_rest_request() )
			|| ( is_array( $last_error ) && in_array( $last_error['type'] ?? 0, self::FATAL, true ) )
		) {
			self::discard();
			return null;
		}

		// Path only: no query string, fragment, host or token.
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Reduced to a path below.
		$path = wp_parse_url( is_string( $uri ) ? $uri : '', PHP_URL_PATH );

		self::$run    = array(
			'path'    => is_string( $path ) ? $path : '/',
			'time'    => time(),
			'wp'      => get_bloginfo( 'version' ),
			'version' => PERFSLOW_VERSION,
			'flags'   => self::$flags,
			'parts'   => self::$parts,
		);
		self::$active = false;
		return self::$run;
	}

	/**
	 * The finished run, if any.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function run(): ?array {
		return self::$run;
	}

	/**
	 * Drop everything collected and stop (callbacks removed at once).
	 *
	 * @return void
	 */
	private static function discard(): void {
		self::reset();
	}

	/**
	 * Back to inactive with nothing kept; also used by tests.
	 *
	 * @return void
	 */
	public static function reset(): void {
		remove_action( 'init', array( self::class, 'check' ), 1 );
		remove_filter( 'wp_redirect', array( self::class, 'mark_redirect' ), PHP_INT_MAX );
		remove_action( 'shutdown', array( self::class, 'shutdown' ), PHP_INT_MAX );
		LoadTimer::unregister();
		QueryReader::unregister();
		AssetReader::unregister();
		AutoloadReader::unregister();
		HookReader::unregister();
		HttpReader::unregister();
		ErrorReader::unregister();
		self::$active     = false;
		self::$started_at = 0;
		self::$parts      = array();
		self::$flags      = array();
		self::$redirected = false;
		self::$run        = null;
	}
}
