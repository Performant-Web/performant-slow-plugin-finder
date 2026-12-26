<?php
/**
 * REST routes the screen calls: measure, list runs, delete runs (SPEC §9 REST, F1, F5, §6.5, §13).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder\Rest;

use Performant\SlowPluginFinder\Diagnostics;
use Performant\SlowPluginFinder\Report\RunStore;
use Performant\SlowPluginFinder\Request\TokenGuard;
use Performant\SlowPluginFinder\Token\Store;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Registered on rest_api_init only, so other requests do no work. Every route needs the same permission as TokenGuard.
 */
final class Routes {

	public const NAMESPACE = 'performant-slow-plugin-finder/v1';

	/**
	 * Hook the registration.
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'register_routes' ) );
	}

	/**
	 * Register the routes.
	 */
	public static function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/measure',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'measure' ),
				'permission_callback' => array( self::class, 'permission' ),
				'args'                => array(
					'url' => array(
						'type'      => 'string',
						'required'  => true,
						'maxLength' => 2000,
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/runs',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( self::class, 'list_runs' ),
					'permission_callback' => array( self::class, 'permission' ),
					'args'                => array(
						'path'  => array( 'type' => 'string' ),
						'since' => array(
							'type'    => 'integer',
							'minimum' => 0,
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( self::class, 'delete_runs' ),
					'permission_callback' => array( self::class, 'permission' ),
					'args'                => array(
						'path' => array( 'type' => 'string' ),
						'all'  => array( 'type' => 'boolean' ),
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/diagnostics',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'diagnostics' ),
				'permission_callback' => array( self::class, 'permission' ),
			)
		);
	}

	/**
	 * GET /diagnostics: the support block as text.
	 *
	 * @return WP_REST_Response
	 */
	public static function diagnostics(): WP_REST_Response {
		return new WP_REST_Response( array( 'text' => Diagnostics::text() ) );
	}

	/**
	 * Same rule as TokenGuard: super admin on multisite, manage_options otherwise. Core checks the nonce.
	 *
	 * @return true|WP_Error
	 */
	public static function permission() {
		$allowed = is_user_logged_in() && ( is_multisite() ? is_super_admin() : current_user_can( 'manage_options' ) );
		if ( $allowed ) {
			return true;
		}
		return new WP_Error(
			'rest_forbidden',
			__( 'Sorry, you are not allowed to do that.', 'performant-slow-plugin-finder' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * POST /measure: check the address, create one token, return the address to load.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function measure( WP_REST_Request $request ) {
		$address = self::check_address( (string) $request->get_param( 'url' ) );
		if ( is_wp_error( $address ) ) {
			return $address;
		}

		$token = ( new Store() )->create( get_current_user_id() );

		return new WP_REST_Response(
			array(
				'url'     => add_query_arg( TokenGuard::PARAM, $token, $address['url'] ),
				'path'    => $address['path'],
				'expires' => time() + Store::TTL,
			),
			201
		);
	}

	/**
	 * Accept an absolute URL or a path on this site's front end only (F1, SPEC §7).
	 *
	 * @param string $url Address from the user.
	 * @return array{url: string, path: string}|WP_Error The address without fragment, and its stored path.
	 */
	public static function check_address( string $url ) {
		$home  = wp_parse_url( home_url() );
		$parts = wp_parse_url( trim( $url ) );
		if ( ! is_array( $parts ) || ! is_array( $home ) || ! self::is_this_site( $parts, $home ) ) {
			return self::error( 'perfslow_not_this_site', __( 'That address is not on this site.', 'performant-slow-plugin-finder' ) );
		}

		$path = self::normalize_path( (string) ( $parts['path'] ?? '/' ) );
		$base = rtrim( (string) ( $home['path'] ?? '' ), '/' );
		if ( $path !== $base && 0 !== strpos( $path, $base . '/' ) ) {
			return self::error( 'perfslow_not_this_site', __( 'That address is not on this site.', 'performant-slow-plugin-finder' ) );
		}
		if ( self::is_back_end( substr( $path, strlen( $base ) ) ) ) {
			return self::error( 'perfslow_not_front_end', __( 'Only front-end pages can be measured.', 'performant-slow-plugin-finder' ) );
		}

		$full = self::origin( isset( $parts['host'] ) ? $parts : $home ) . ( $parts['path'] ?? '/' )
			. ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );

		// The stored path is what RunStore keeps of the address it is given: its raw path.
		return array(
			'url'  => $full,
			'path' => (string) ( $parts['path'] ?? '/' ),
		);
	}

	/**
	 * Scheme, host and port of a parsed URL.
	 *
	 * @param array<string, mixed> $parts Parsed URL.
	 * @return string
	 */
	private static function origin( array $parts ): string {
		return ( $parts['scheme'] ?? 'http' ) . '://' . ( $parts['host'] ?? '' ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
	}

	/**
	 * GET /runs.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response
	 */
	public static function list_runs( WP_REST_Request $request ) {
		$store = new RunStore();
		$path  = (string) $request->get_param( 'path' );
		if ( '' === $path ) {
			return new WP_REST_Response( $store->paths(), 200 );
		}

		$since = $request->get_param( 'since' );
		$out   = array();
		foreach ( $store->runs( $path ) as $run ) {
			if ( null !== $since && (int) $run['time'] < (int) $since ) {
				continue;
			}
			$out[] = array_intersect_key( $run, array_flip( array( 'id', 'time', 'wp', 'version', 'flags', 'report' ) ) );
		}
		return new WP_REST_Response( $out, 200 );
	}

	/**
	 * DELETE /runs: one address or all (F5).
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function delete_runs( WP_REST_Request $request ) {
		$store = new RunStore();
		$path  = (string) $request->get_param( 'path' );

		if ( true === $request->get_param( 'all' ) ) {
			return new WP_REST_Response( array( 'deleted' => $store->delete_all() ), 200 );
		}
		if ( '' === $path ) {
			return new WP_Error(
				'perfslow_delete_what',
				__( 'Say which address to delete, or delete all.', 'performant-slow-plugin-finder' ),
				array( 'status' => 400 )
			);
		}
		$deleted = $store->delete( $path );
		if ( 0 === $deleted ) {
			return new WP_Error(
				'perfslow_path_not_found',
				__( 'No results are stored for that address.', 'performant-slow-plugin-finder' ),
				array( 'status' => 404 )
			);
		}
		return new WP_REST_Response( array( 'deleted' => $deleted ), 200 );
	}

	/**
	 * Whether the parsed address has this site's host and port (a path has none and counts as this site's).
	 *
	 * @param array<string, mixed> $parts Parsed address.
	 * @param array<string, mixed> $home  Parsed home URL.
	 * @return bool
	 */
	private static function is_this_site( array $parts, array $home ): bool {
		if ( ! isset( $parts['host'] ) ) {
			// A path only: no scheme, user or "//host".
			return ! isset( $parts['scheme'], $parts['user'] ) && isset( $parts['path'] ) && 0 === strpos( $parts['path'], '/' )
				&& 0 !== strpos( $parts['path'], '//' );
		}
		if ( isset( $parts['user'] ) || ! in_array( $parts['scheme'] ?? '', array( 'http', 'https' ), true ) ) {
			return false;
		}
		return strtolower( $parts['host'] ) === strtolower( (string) $home['host'] )
			&& self::port( $parts ) === self::port( $home );
	}

	/**
	 * Effective port, with the scheme's default when none is given.
	 *
	 * @param array<string, mixed> $parts Parsed URL.
	 * @return int
	 */
	private static function port( array $parts ): int {
		return (int) ( $parts['port'] ?? ( 'https' === ( $parts['scheme'] ?? '' ) ? 443 : 80 ) );
	}

	/**
	 * Decode and resolve dot segments, so a disguised back-end path is seen for what it is.
	 *
	 * @param string $path Raw path.
	 * @return string Path starting with a slash.
	 */
	private static function normalize_path( string $path ): string {
		$out = array();
		foreach ( explode( '/', str_replace( '\\', '/', rawurldecode( $path ) ) ) as $segment ) {
			if ( '..' === $segment ) {
				array_pop( $out );
			} elseif ( '' !== $segment && '.' !== $segment ) {
				$out[] = $segment;
			}
		}
		$clean = '/' . implode( '/', $out );
		return ( '/' !== substr( $path, -1 ) || '/' === $clean ) ? $clean : $clean . '/';
	}

	/**
	 * Whether a path (under the home path) is admin, REST, login, cron or XML-RPC.
	 *
	 * @param string $relative Path under the home path.
	 * @return bool
	 */
	private static function is_back_end( string $relative ): bool {
		$first = strtolower( explode( '/', ltrim( $relative, '/' ) )[0] );
		return in_array( $first, array( 'wp-admin', rest_get_url_prefix(), 'wp-login.php', 'wp-cron.php', 'xmlrpc.php' ), true );
	}

	/**
	 * A 400 error.
	 *
	 * @param string $code    Error code.
	 * @param string $message Translated message.
	 * @return WP_Error
	 */
	private static function error( string $code, string $message ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => 400 ) );
	}
}
