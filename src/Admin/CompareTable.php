<?php
/**
 * Two runs of one address side by side as a native list table (SPEC §9 #12, F4, CORE C3).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder\Admin;

use WP_List_Table;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Shows the rows Comparer::compare() returns: before, after and the signed difference per column.
 * Sorting is done here on the stored figures: no query.
 */
final class CompareTable extends WP_List_Table {

	private const COLUMNS = array( 'queries', 'query_ms', 'load_ms', 'scripts', 'styles', 'autoload_bytes' );

	/**
	 * Millisecond columns, shown with three decimals and a unit.
	 */
	private const MS = array( 'query_ms', 'load_ms' );

	/**
	 * Rows of the comparison.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $rows;

	/**
	 * Column whose difference sorts.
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
	 * @param array<int, array<string, mixed>> $rows    Rows of Comparer::compare().
	 * @param string                           $orderby Column; unknown ones fall back to queries.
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
		$this->orderby = in_array( $orderby, self::COLUMNS, true ) ? $orderby : 'queries';
		$this->order   = 'asc' === $order ? 'asc' : 'desc';
	}

	/**
	 * The report's columns.
	 *
	 * @return array<string, string>
	 */
	public function get_columns() {
		return array(
			'plugin'         => __( 'Plugin', 'performant-slow-plugin-finder' ),
			'queries'        => __( 'Queries', 'performant-slow-plugin-finder' ),
			'query_ms'       => __( 'Query time', 'performant-slow-plugin-finder' ),
			'load_ms'        => __( 'Load time', 'performant-slow-plugin-finder' ),
			'scripts'        => __( 'Scripts', 'performant-slow-plugin-finder' ),
			'styles'         => __( 'Styles', 'performant-slow-plugin-finder' ),
			'autoload_bytes' => __( 'Autoloaded (bytes)', 'performant-slow-plugin-finder' ),
		);
	}

	/**
	 * Each figure column sorts by its difference.
	 *
	 * @return array<string, array{0: string, 1: bool}>
	 */
	protected function get_sortable_columns() {
		$columns = array();
		foreach ( self::COLUMNS as $key ) {
			$columns[ $key ] = array( $key, $key === $this->orderby ? 'desc' === $this->order : true );
		}
		return $columns;
	}

	/**
	 * Sort by the difference of the chosen column, then name ascending. No difference sorts lowest.
	 */
	public function prepare_items(): void {
		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns(), 'plugin' );

		$rows = $this->rows;
		usort(
			$rows,
			function ( array $a, array $b ): int {
				$by = $this->diff( $a ) <=> $this->diff( $b );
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
		esc_html_e( 'Neither run has any rows.', 'performant-slow-plugin-finder' );
	}

	/**
	 * Plugin name.
	 *
	 * @param array<string, mixed> $item Row.
	 * @return string
	 */
	protected function column_plugin( $item ) {
		return esc_html( $this->name( $item ) );
	}

	/**
	 * Before, after and difference of one column; "not active" for a side without the plugin.
	 *
	 * @param array<string, mixed> $item        Row.
	 * @param string               $column_name Column.
	 * @return string
	 */
	protected function column_default( $item, $column_name ) {
		$pair   = is_array( $item[ $column_name ] ?? null ) ? $item[ $column_name ] : array();
		$absent = (string) ( $item['not_active'] ?? '' );
		$before = 'before' === $absent ? $this->not_active() : $this->figure( $pair['before'] ?? null, $column_name );
		$after  = 'after' === $absent ? $this->not_active() : $this->figure( $pair['after'] ?? null, $column_name );
		$out    = $before . ' → ' . $after;

		$diff = $pair['diff'] ?? null;
		if ( null !== $diff && '' === $absent ) {
			$sign = $diff > 0 ? '+' : ( $diff < 0 ? '−' : '' );
			$out .= ' <strong>' . esc_html( $sign . $this->format( abs( (float) $diff ), $column_name ) ) . '</strong>';
		}
		return $out;
	}

	/**
	 * One side's value.
	 *
	 * @param mixed  $value  Value, or null when not measured.
	 * @param string $column Column.
	 * @return string
	 */
	private function figure( $value, string $column ): string {
		return null === $value ? esc_html__( 'n/a', 'performant-slow-plugin-finder' ) : esc_html( $this->format( (float) $value, $column ) );
	}

	/**
	 * A number as the column shows it.
	 *
	 * @param float  $value  Number.
	 * @param string $column Column.
	 * @return string
	 */
	private function format( float $value, string $column ): string {
		return in_array( $column, self::MS, true )
			? number_format( $value, 3, '.', '' ) . ' ms'
			: (string) (int) $value;
	}

	/**
	 * The label for a plugin missing from a run (never 0).
	 *
	 * @return string
	 */
	private function not_active(): string {
		return '<em>' . esc_html__( 'not active', 'performant-slow-plugin-finder' ) . '</em>';
	}

	/**
	 * Difference of the sort column; none sorts lowest.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return float
	 */
	private function diff( array $row ): float {
		$diff = is_array( $row[ $this->orderby ] ?? null ) ? ( $row[ $this->orderby ]['diff'] ?? null ) : null;
		return null === $diff ? -PHP_FLOAT_MAX : (float) $diff;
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
}
