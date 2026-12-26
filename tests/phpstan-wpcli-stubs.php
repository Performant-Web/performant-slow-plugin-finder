<?php
/**
 * The few WP-CLI calls we make, so PHPStan knows them. Never loaded at runtime.
 *
 * @package Performant\SlowPluginFinder
 */

namespace {
	class WP_CLI {
		/**
		 * @param string $name Command name.
		 * @param mixed  $callable Class name or callable.
		 */
		public static function add_command( $name, $callable ): bool {
			return true;
		}

		/**
		 * @param string $message Line to print.
		 */
		public static function line( $message = '' ): void {}

		/**
		 * @param string $message Error message.
		 */
		public static function error( $message ): void {}
	}
}

namespace WP_CLI\Utils {
	/**
	 * @param string                           $format Output format.
	 * @param array<int, array<string, mixed>> $items  Rows.
	 * @param string[]                         $fields Field names.
	 */
	function format_items( $format, $items, $fields ): void {}
}
