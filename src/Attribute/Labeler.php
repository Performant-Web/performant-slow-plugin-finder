<?php
/**
 * Turns one finished run into the per-plugin report with its method labels (SPEC §9 #9, F2, F3, F6).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder\Attribute;

/**
 * Pure: reads the run and what WordPress already has in memory. No storage, no query, no output.
 */
final class Labeler {

	/**
	 * Method keys, in the order the screen prints them.
	 */
	public const METHODS = array( 'call_stack', 'file_include', 'file_path', 'name_prefix', 'hook_path', 'http_stack', 'error_path' );

	/**
	 * Report rows by "kind|slug".
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private $rows = array();

	/**
	 * Row keys whose load time could not be measured.
	 *
	 * @var array<string, bool>
	 */
	private $unmeasured = array();

	/**
	 * Path and URL mapper.
	 *
	 * @var PathMapper
	 */
	private $mapper;

	/**
	 * Label one run.
	 *
	 * @param array<string, mixed> $run What Session::finish() returns.
	 * @return array<string, mixed> The same keys with `parts` replaced by `report`.
	 */
	public static function label( array $run ): array {
		$labeler = new self();
		$parts   = isset( $run['parts'] ) && is_array( $run['parts'] ) ? $run['parts'] : array();
		$flags   = isset( $run['flags'] ) && is_array( $run['flags'] ) ? $run['flags'] : array();
		unset( $run['parts'] );

		$active = $labeler->seed();
		if ( in_array( 'query-monitor', $active, true ) && ! in_array( 'query_monitor_active', $flags, true ) ) {
			$flags[] = 'query_monitor_active';
		}
		if ( ! self::hooks_read( $parts ) && ! in_array( 'hooks_not_read', $flags, true ) ) {
			$flags[] = 'hooks_not_read';
		}
		if ( ! self::http_observed( $parts ) && ! in_array( 'http_not_observed', $flags, true ) ) {
			$flags[] = 'http_not_observed';
		}
		if ( ! self::errors_counted( $parts ) && ! in_array( 'errors_not_counted', $flags, true ) ) {
			$flags[] = 'errors_not_counted';
		}
		$run['flags']  = $flags;
		$run['report'] = $labeler->build( $parts );
		return $run;
	}

	/**
	 * Whether the hooks reader handed over its counts.
	 *
	 * @param array<string, mixed> $parts Reader data by part.
	 * @return bool
	 */
	private static function hooks_read( array $parts ): bool {
		return isset( $parts['hooks']['counts'] ) && is_array( $parts['hooks']['counts'] );
	}

	/**
	 * Whether the HTTP reader handed over its figures.
	 *
	 * @param array<string, mixed> $parts Reader data by part.
	 * @return bool
	 */
	private static function http_observed( array $parts ): bool {
		return isset( $parts['http']['owners'] ) && is_array( $parts['http']['owners'] );
	}

	/**
	 * Whether the error reader handed over its counts.
	 *
	 * @param array<string, mixed> $parts Reader data by part.
	 * @return bool
	 */
	private static function errors_counted( array $parts ): bool {
		return isset( $parts['errors']['owners'] ) && is_array( $parts['errors']['owners'] );
	}

	/**
	 * Text for a method key.
	 *
	 * @param string $key One of METHODS.
	 * @return string
	 */
	public static function method_text( string $key ): string {
		switch ( $key ) {
			case 'call_stack':
				return __( 'queries: call stack', 'performant-slow-plugin-finder' );
			case 'file_include':
				return __( 'load time: plugin file include, not hooks', 'performant-slow-plugin-finder' );
			case 'file_path':
				return __( 'scripts and styles: file path', 'performant-slow-plugin-finder' );
			case 'name_prefix':
				return __( 'autoload: option name prefix', 'performant-slow-plugin-finder' );
			case 'hook_path':
				return __( "hooks: callback's file path; registered, not run time", 'performant-slow-plugin-finder' );
			case 'http_stack':
				return __( 'HTTP calls: first plugin in the call stack', 'performant-slow-plugin-finder' );
			case 'error_path':
				return __( 'errors: file path of the error', 'performant-slow-plugin-finder' );
		}
		return '';
	}

	/**
	 * Cause-and-fix text by flag, shared by the screen and the diagnostics block.
	 *
	 * @return array<string, string>
	 */
	public static function flag_texts(): array {
		return array(
			'queries_not_saved'    => __( 'This site sets SAVEQUERIES to false, so queries could not be read. Fix: remove that line from wp-config.php while measuring.', 'performant-slow-plugin-finder' ),
			'autoload_failed'      => __( 'The autoloaded options could not be read, so the Autoloaded column may be incomplete. Fix: measure again.', 'performant-slow-plugin-finder' ),
			'hooks_not_read'       => __( 'The registered hooks could not be read, so the Hooks column is not measured. Fix: measure again.', 'performant-slow-plugin-finder' ),
			'http_not_observed'    => __( 'HTTP calls could not be observed, so the HTTP calls column is not measured. Fix: measure again.', 'performant-slow-plugin-finder' ),
			'errors_not_counted'   => __( 'PHP errors could not be counted, so the Errors column is not measured. Fix: measure again.', 'performant-slow-plugin-finder' ),
			'query_monitor_active' => __( 'Query Monitor is active; its own work is included in the figures.', 'performant-slow-plugin-finder' ),
		);
	}

	/**
	 * Text for a query whose call stack held more than one plugin.
	 *
	 * @return string
	 */
	public static function shared_text(): string {
		return __( 'first plugin in the call stack', 'performant-slow-plugin-finder' );
	}

	/**
	 * Create the rows for active plugins, the theme, core and unattributed.
	 *
	 * @return string[] Slugs of the active plugins.
	 */
	private function seed(): array {
		$this->mapper = new PathMapper();

		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$installed = get_plugins();
		$files     = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$files = array_merge( $files, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$slugs = array();
		foreach ( $files as $file ) {
			$file = (string) $file;
			$slug = self::plugin_slug( $file );
			$head = $installed[ $file ] ?? array();
			$this->row( 'plugin', $slug, (string) ( $head['Name'] ?? '' ), (string) ( $head['Version'] ?? '' ) );
			$slugs[] = $slug;
		}

		$theme = wp_get_theme();
		$this->row( 'theme', $theme->get_stylesheet(), (string) $theme->get( 'Name' ), (string) $theme->get( 'Version' ) );
		$parent = $theme->parent();
		if ( $parent ) {
			$this->row( 'theme', $parent->get_stylesheet(), (string) $parent->get( 'Name' ), (string) $parent->get( 'Version' ) );
		}
		$this->row( 'core', 'core', 'WordPress' );
		$this->row( 'unattributed', 'unattributed', '' );
		return $slugs;
	}

	/**
	 * Folder name of a plugin, or the file name of a single-file plugin (as the mapper reports it).
	 *
	 * @param string $file Plugin file relative to the plugins folder.
	 * @return string
	 */
	private static function plugin_slug( string $file ): string {
		$dir = dirname( $file );
		return '.' === $dir ? $file : (string) strtok( $file, '/' );
	}

	/**
	 * Get or create a row.
	 *
	 * @param string $kind    Row kind.
	 * @param string $slug    Slug.
	 * @param string $name    Display name; the slug when empty.
	 * @param string $version Version from the header.
	 * @return string The row key.
	 */
	private function row( string $kind, string $slug, string $name = '', string $version = '' ): string {
		$key = $kind . '|' . $slug;
		if ( ! isset( $this->rows[ $key ] ) ) {
			$this->rows[ $key ] = array(
				'kind'            => $kind,
				'slug'            => $slug,
				'name'            => '' === $name && 'unattributed' !== $kind ? $slug : $name,
				'version'         => $version,
				'queries'         => 0,
				'query_ms'        => 0.0,
				'load_ms'         => ( 'plugin' === $kind || 'mu-plugin' === $kind ) ? 0.0 : null,
				'scripts'         => 0,
				'styles'          => 0,
				'autoload_bytes'  => 0,
				'shared_stack'    => 0,
				'hooks'           => 0,
				'http_calls'      => 0,
				'http_ms'         => 0.0,
				'http_hosts'      => array(),
				'errors'          => 0,
				'errors_by_level' => array(
					'notice'     => 0,
					'warning'    => 0,
					'deprecated' => 0,
				),
			);
		}
		return $key;
	}

	/**
	 * Row key for a mapped result; unknown goes to unattributed.
	 *
	 * @param array{kind: string, slug: string} $hit Mapper result.
	 * @return string
	 */
	private function key_for( array $hit ): string {
		switch ( $hit['kind'] ) {
			case 'plugin':
			case 'mu-plugin':
			case 'theme':
				return $this->row( $hit['kind'], $hit['slug'] );
			case 'core':
				return $this->row( 'core', 'core' );
		}
		return $this->row( 'unattributed', 'unattributed' );
	}

	/**
	 * Fill the rows from the parts and shape the report.
	 *
	 * @param array<string, mixed> $parts Reader data by part.
	 * @return array<string, mixed>
	 */
	private function build( array $parts ): array {
		$own = $this->queries( $this->list_of( $parts, 'queries', 'rows' ), (int) ( $parts['queries']['unsaved'] ?? 0 ) );
		$this->load( $parts['load'] ?? array() );
		$this->assets( $this->list_of( $parts, 'assets' ) );
		$unknown = $this->autoload( $this->list_of( $parts, 'autoload' ) );

		$this->hooks( self::hooks_read( $parts ) ? $parts['hooks']['counts'] : null );

		$this->http( self::http_observed( $parts ) ? $parts['http']['owners'] : null );

		$this->errors( self::errors_counted( $parts ) ? $parts['errors']['owners'] : null );

		foreach ( $this->unmeasured as $key => $true ) {
			$this->rows[ $key ]['load_ms'] = null;
		}
		return array(
			'rows'                   => $this->ordered(),
			'own_queries'            => $own,
			'autoload_unknown_bytes' => $unknown,
			'methods'                => self::METHODS,
		);
	}

	/**
	 * Add the registered-callback counts by owner key; null counts mean the reader failed.
	 *
	 * @param array<mixed>|null $counts Counts by "kind|slug", or null.
	 * @return void
	 */
	private function hooks( ?array $counts ): void {
		if ( null === $counts ) {
			foreach ( $this->rows as $key => $row ) {
				$this->rows[ $key ]['hooks'] = null;
			}
			return;
		}
		foreach ( $counts as $owner => $count ) {
			if ( ! isset( $this->rows[ $owner ] ) ) {
				$owner = $this->row( 'unattributed', 'unattributed' );
			}
			$this->rows[ $owner ]['hooks'] += (int) $count;
		}
	}

	/**
	 * Add the HTTP figures by owner key; null means the reader did not hand them over.
	 *
	 * @param array<mixed>|null $owners Figures by "kind|slug", or null.
	 * @return void
	 */
	private function http( ?array $owners ): void {
		if ( null === $owners ) {
			foreach ( $this->rows as $key => $row ) {
				$this->rows[ $key ]['http_calls'] = null;
				$this->rows[ $key ]['http_ms']    = null;
				$this->rows[ $key ]['http_hosts'] = null;
			}
			return;
		}
		foreach ( $owners as $owner => $figures ) {
			if ( ! isset( $this->rows[ $owner ] ) ) {
				$owner = $this->row( 'unattributed', 'unattributed' );
			}
			$figures = is_array( $figures ) ? $figures : array();
			$row     = &$this->rows[ $owner ];
			$hosts   = array_merge( $row['http_hosts'], array_map( 'strval', (array) ( $figures['hosts'] ?? array() ) ) );

			$row['http_calls'] += (int) ( $figures['count'] ?? 0 );
			$row['http_ms']    += (float) ( $figures['ms'] ?? 0 );
			$row['http_hosts']  = array_slice( array_values( array_unique( $hosts ) ), 0, 20 );
			unset( $row );
		}
	}

	/**
	 * Add the error counts by owner key; null means the reader did not hand them over.
	 *
	 * @param array<mixed>|null $owners Counts by "kind|slug", or null.
	 * @return void
	 */
	private function errors( ?array $owners ): void {
		if ( null === $owners ) {
			foreach ( $this->rows as $key => $row ) {
				$this->rows[ $key ]['errors']          = null;
				$this->rows[ $key ]['errors_by_level'] = null;
			}
			return;
		}
		foreach ( $owners as $owner => $levels ) {
			if ( ! isset( $this->rows[ $owner ] ) ) {
				$owner = $this->row( 'unattributed', 'unattributed' );
			}
			$levels = is_array( $levels ) ? $levels : array();
			foreach ( array( 'notice', 'warning', 'deprecated' ) as $level ) {
				$n = (int) ( $levels[ $level ] ?? 0 );
				$this->rows[ $owner ]['errors_by_level'][ $level ] += $n;
				$this->rows[ $owner ]['errors']                    += $n;
			}
		}
	}

	/**
	 * A list inside a part, or an empty one.
	 *
	 * @param array<string, mixed> $parts Parts.
	 * @param string               $part  Part name.
	 * @param string|null          $sub   Key inside the part, when it is not the list itself.
	 * @return array<int, mixed>
	 */
	private function list_of( array $parts, string $part, ?string $sub = null ): array {
		$data = $parts[ $part ] ?? array();
		$data = null === $sub ? $data : ( is_array( $data ) ? ( $data[ $sub ] ?? array() ) : array() );
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Count queries by the first plugin, mu-plugin or theme in the stack.
	 *
	 * @param array<int, mixed> $rows    Query rows.
	 * @param int               $unsaved Queries not saved.
	 * @return int Queries that are ours (left out).
	 */
	private function queries( array $rows, int $unsaved ): int {
		$own = 0;
		foreach ( $rows as $query ) {
			if ( ! is_array( $query ) ) {
				continue;
			}
			if ( ! empty( $query['ours'] ) ) {
				++$own;
				continue;
			}
			$key = $this->query_owner( $query['files'] ?? null );
			++$this->rows[ $key ]['queries'];
			$this->rows[ $key ]['query_ms'] = round( $this->rows[ $key ]['query_ms'] + (float) ( $query['ms'] ?? 0 ), 3 );
		}
		if ( $unsaved > 0 ) {
			$this->rows[ $this->row( 'unattributed', 'unattributed' ) ]['queries'] += $unsaved;
		}
		return $own;
	}

	/**
	 * Row key that owns one query; raises `shared_stack` when several plugins are in the stack.
	 *
	 * @param mixed $files Call-stack files, innermost first, or null.
	 * @return string
	 */
	private function query_owner( $files ): string {
		if ( ! is_array( $files ) || ! $files ) {
			return $this->row( 'unattributed', 'unattributed' );
		}
		$owners = array();
		$kinds  = array();
		foreach ( $files as $file ) {
			$hit     = $this->mapper->map_file( (string) $file );
			$kinds[] = $hit['kind'];
			if ( in_array( $hit['kind'], array( 'plugin', 'mu-plugin', 'theme' ), true ) ) {
				$owners[ $hit['kind'] . '|' . $hit['slug'] ] = $hit;
			}
		}
		if ( $owners ) {
			$first = reset( $owners );
			$key   = $this->key_for( $first );
			if ( count( $owners ) > 1 ) {
				++$this->rows[ $key ]['shared_stack'];
			}
			return $key;
		}
		return array( 'core' ) === array_values( array_unique( $kinds ) ) ? $this->row( 'core', 'core' ) : $this->row( 'unattributed', 'unattributed' );
	}

	/**
	 * Add file include time to plugin rows; mark files that could not be timed.
	 *
	 * @param mixed $load The load part.
	 * @return void
	 */
	private function load( $load ): void {
		$load = is_array( $load ) ? $load : array();
		foreach ( (array) ( $load['timed'] ?? array() ) as $entry ) {
			$hit = $this->mapper->map_file( (string) ( $entry['file'] ?? '' ) );
			if ( 'plugin' === $hit['kind'] || 'mu-plugin' === $hit['kind'] ) {
				$key = $this->key_for( $hit );
				$this->add_load( $key, (float) ( $entry['ms'] ?? 0 ) );
			}
		}
		foreach ( (array) ( $load['not_measured'] ?? array() ) as $file ) {
			$hit = $this->mapper->map_file( (string) $file );
			if ( 'plugin' === $hit['kind'] || 'mu-plugin' === $hit['kind'] ) {
				$this->unmeasured[ $this->key_for( $hit ) ] = true;
			}
		}
	}

	/**
	 * Add milliseconds to a row's load time.
	 *
	 * @param string $key Row key.
	 * @param float  $ms  Milliseconds.
	 * @return void
	 */
	private function add_load( string $key, float $ms ): void {
		$this->rows[ $key ]['load_ms'] = round( (float) $this->rows[ $key ]['load_ms'] + $ms, 3 );
	}

	/**
	 * Count printed scripts and styles by src path.
	 *
	 * @param array<int, mixed> $assets Asset rows.
	 * @return void
	 */
	private function assets( array $assets ): void {
		foreach ( $assets as $asset ) {
			if ( ! is_array( $asset ) ) {
				continue;
			}
			$key   = $this->key_for( $this->mapper->map_url( (string) ( $asset['src'] ?? '' ) ) );
			$field = 'style' === ( $asset['type'] ?? '' ) ? 'styles' : 'scripts';
			++$this->rows[ $key ][ $field ];
		}
	}

	/**
	 * Add autoloaded bytes to the plugin or theme whose slug prefixes the option name.
	 *
	 * @param array<int, mixed> $options Rows of name and bytes.
	 * @return int Bytes matching nobody.
	 */
	private function autoload( array $options ): int {
		$prefixes = array();
		foreach ( $this->rows as $key => $row ) {
			if ( in_array( $row['kind'], array( 'plugin', 'mu-plugin', 'theme' ), true ) ) {
				$prefixes[ $key ] = str_replace( '-', '_', strtolower( (string) preg_replace( '/\.php$/', '', $row['slug'] ) ) );
			}
		}
		$unknown = 0;
		foreach ( $options as $option ) {
			$name  = strtolower( (string) ( $option['name'] ?? '' ) );
			$bytes = (int) ( $option['bytes'] ?? 0 );
			$key   = $this->option_owner( $name, $prefixes );
			if ( null === $key ) {
				$unknown += $bytes;
			} else {
				$this->rows[ $key ]['autoload_bytes'] += $bytes;
			}
		}
		return $unknown;
	}

	/**
	 * Row key for an option name: theme mods first, then the longest slug prefix.
	 *
	 * @param string                $name     Lowercased option name.
	 * @param array<string, string> $prefixes Normalised slug by row key.
	 * @return string|null
	 */
	private function option_owner( string $name, array $prefixes ): ?string {
		$best = null;
		$len  = 0;
		foreach ( $prefixes as $key => $prefix ) {
			if ( 'theme' === $this->rows[ $key ]['kind'] && 'theme_mods_' . strtolower( $this->rows[ $key ]['slug'] ) === $name ) {
				return $key;
			}
			$hit = '' !== $prefix && ( $name === $prefix || 0 === strpos( $name, $prefix . '_' ) );
			if ( $hit && strlen( $prefix ) > $len ) {
				$best = $key;
				$len  = strlen( $prefix );
			}
		}
		return $best;
	}

	/**
	 * Rows in report order: plugins and mu-plugins by slug, themes, core, unattributed.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function ordered(): array {
		$groups = array(
			'code'         => array(),
			'theme'        => array(),
			'core'         => array(),
			'unattributed' => array(),
		);
		foreach ( $this->rows as $row ) {
			$group              = in_array( $row['kind'], array( 'plugin', 'mu-plugin' ), true ) ? 'code' : $row['kind'];
			$groups[ $group ][] = $row;
		}
		usort(
			$groups['code'],
			static function ( array $a, array $b ): int {
				return strcmp( $a['slug'], $b['slug'] );
			}
		);
		return array_merge( ...array_values( $groups ) );
	}
}
