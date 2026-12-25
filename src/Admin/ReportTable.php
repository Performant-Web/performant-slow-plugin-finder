<?php
/**
 * The per-plugin report as a native list table (SPEC §9 #12, F2, F3, F6, CORE C3).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder\Admin;

use Performant\SlowPluginFinder\Attribute\Labeler;
use WP_List_Table;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Shows the rows of one run. Sorting is done here on the stored rows: no query.
 */
final class ReportTable extends WP_List_Table {

	private const NUMERIC = array( 'queries', 'query_ms', 'load_ms', 'scripts', 'styles', 'autoload_bytes' );

	/**
	 * Rows of the run's report.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $rows;

	/**
	 * Column to sort by.
	 *
	 * @var string
	 */
	private string $orderby;

	/**
	 * Sort direction.
	 *
	 * @var string
	 */
	private string $order;

	/**
	 * Set up the table.
	 *
	 * @param array<int, array<string, mixed>> $rows    Report rows.
	 * @param string                           $orderby Requested column; unknown ones fall back to queries.
	 * @param string                           $order   asc or desc; desc when not asc.
	 */
	public function __construct( array $rows, string $orderby = 'queries', string $order = 'desc' ) {
		parent::__construct(
			array(
				'singular' => 'plugin',
				'plural'   => 'plugins',
				'ajax'     => false,
			)
		);
		$this->rows    = $rows;
		$this->orderby = ( 'plugin' === $orderby || in_array( $orderby, self::NUMERIC, true ) ) ? $orderby : 'queries';
		$this->order   = 'asc' === $order ? 'asc' : 'desc';
	}

	/**
	 * Columns (F2).
	 *
	 * @return array<string, string>
	 */
	public function get_columns() {
		return array(
			'plugin'         => __( 'Plugin', 'performant-slow-plugin-finder' ),
			'queries'        => __( 'Queries', 'performant-slow-plugin-finder' ),
			'query_ms'       => __( 'Query time (ms)', 'performant-slow-plugin-finder' ),
			'load_ms'        => __( 'Load time (ms)', 'performant-slow-plugin-finder' ),
			'scripts'        => __( 'Scripts', 'performant-slow-plugin-finder' ),
			'styles'         => __( 'Styles', 'performant-slow-plugin-finder' ),
			'autoload_bytes' => __( 'Autoloaded (bytes)', 'performant-slow-plugin-finder' ),
		);
	}

	/**
	 * Every column sorts.
	 *
	 * @return array<string, array{0: string, 1: bool}>
	 */
	protected function get_sortable_columns() {
		$columns = array();
		foreach ( array_keys( $this->get_columns() ) as $key ) {
			$columns[ $key ] = array( $key, $key === $this->orderby ? 'desc' === $this->order : 'plugin' !== $key );
		}
		return $columns;
	}

	/**
	 * Sort the rows: the chosen column, then name ascending.
	 */
	public function prepare_items(): void {
		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns(), 'plugin' );

		$rows = $this->rows;
		usort(
			$rows,
			function ( array $a, array $b ): int {
				$by = 'plugin' === $this->orderby
					? strcasecmp( $this->name( $a ), $this->name( $b ) )
					: $this->number( $a, $this->orderby ) <=> $this->number( $b, $this->orderby );
				if ( 'desc' === $this->order ) {
					$by = -$by;
				}
				return 0 !== $by ? $by : strcasecmp( $this->name( $a ), $this->name( $b ) );
			}
		);
		$this->items = $rows;
	}

	/**
	 * The empty state.
	 */
	public function no_items(): void {
		esc_html_e( 'No measurements yet. Enter an address on this site and press Measure.', 'performant-slow-plugin-finder' );
	}

	/**
	 * Plugin name, with the theme, core and unattributed rows named as the report names them.
	 *
	 * @param array<string, mixed> $item Row.
	 * @return string
	 */
	protected function column_plugin( $item ) {
		return esc_html( $this->name( $item ) );
	}

	/**
	 * Queries, with the shared-stack note (F3).
	 *
	 * @param array<string, mixed> $item Row.
	 * @return string
	 */
	protected function column_queries( $item ) {
		$out    = (string) (int) ( $item['queries'] ?? 0 );
		$shared = (int) ( $item['shared_stack'] ?? 0 );
		if ( $shared > 0 ) {
			/* translators: 1: number of queries, 2: the method, "first plugin in the call stack". */
			$note = sprintf( __( '%1$d by %2$s', 'performant-slow-plugin-finder' ), $shared, Labeler::shared_text() );
			$out .= '<br><small>' . esc_html( $note ) . '</small>';
		}
		return $out;
	}

	/**
	 * Load time: a figure, or why there is none (F6).
	 *
	 * @param array<string, mixed> $item Row.
	 * @return string
	 */
	protected function column_load_ms( $item ) {
		if ( isset( $item['load_ms'] ) ) {
			return esc_html( (string) round( (float) $item['load_ms'], 1 ) );
		}
		$kind = (string) ( $item['kind'] ?? '' );
		if ( in_array( $kind, array( 'plugin', 'mu-plugin' ), true ) ) {
			return esc_html__( 'not measured: install the early loader', 'performant-slow-plugin-finder' );
		}
		return esc_html__( 'n/a', 'performant-slow-plugin-finder' );
	}

	/**
	 * Other columns: a number, 0 when there is none (F2).
	 *
	 * @param array<string, mixed> $item        Row.
	 * @param string               $column_name Column.
	 * @return string
	 */
	protected function column_default( $item, $column_name ) {
		$value = $this->number( $item, $column_name );
		return esc_html( 'query_ms' === $column_name ? (string) round( $value, 1 ) : (string) (int) $value );
	}

	/**
	 * Display name of a row.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return string
	 */
	private function name( array $row ): string {
		switch ( $row['kind'] ?? '' ) {
			case 'core':
				return __( 'WordPress core', 'performant-slow-plugin-finder' );
			case 'unattributed':
				return __( 'Unattributed', 'performant-slow-plugin-finder' );
		}
		$name = (string) ( $row['name'] ?? '' );
		return '' !== $name ? $name : (string) ( $row['slug'] ?? '' );
	}

	/**
	 * A figure of a row; a missing one is 0 and a not-measured load time sorts lowest.
	 *
	 * @param array<string, mixed> $row    Row.
	 * @param string               $column Column.
	 * @return float
	 */
	private function number( array $row, string $column ): float {
		if ( 'load_ms' === $column && array_key_exists( 'load_ms', $row ) && null === $row['load_ms'] ) {
			return -1.0;
		}
		return (float) ( $row[ $column ] ?? 0 );
	}
}
