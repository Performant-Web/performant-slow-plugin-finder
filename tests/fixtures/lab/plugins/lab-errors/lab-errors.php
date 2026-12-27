<?php
/**
 * Plugin Name: Lab Errors
 * Description: Test-only fixture: raises one E_USER_WARNING and one E_USER_DEPRECATED when lab_errors_run() is called.
 * Version: 1.0.0
 *
 * @package Performant\SlowPluginFinder
 */

if ( ! function_exists( 'lab_errors_run' ) ) {
	/**
	 * Raise the two errors.
	 *
	 * @return void
	 */
	function lab_errors_run() {
		trigger_error( 'lab-secret-warning', E_USER_WARNING ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error,WordPress.Security.EscapeOutput.OutputNotEscaped -- Test fixture.
		trigger_error( 'lab-secret-deprecated', E_USER_DEPRECATED ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error,WordPress.Security.EscapeOutput.OutputNotEscaped -- Test fixture.
	}
}
