<?php
/**
 * Plugin Name: Lab HTTP
 * Description: Test-only fixture: makes 3 HTTP API calls, 2 answered locally by a filter and 1 that fails locally.
 * Version: 1.0.0
 *
 * @package Performant\SlowPluginFinder
 */

/**
 * Answer the two lab hosts without any network.
 *
 * @param mixed  $pre  Earlier answer.
 * @param array  $args Request arguments.
 * @param string $url  Request URL.
 * @return mixed
 */
if ( ! function_exists( 'lab_http_answer' ) ) {
function lab_http_answer( $pre, $args, $url ) {
	$host = wp_parse_url( $url, PHP_URL_HOST );
	if ( 'lab-a.example' === $host || 'lab-b.example' === $host ) {
		return array(
			'headers'  => array(),
			'body'     => 'lab-body-secret',
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}
	return $pre;
}
}
add_filter( 'pre_http_request', 'lab_http_answer', 10, 3 );

/**
 * Make the three calls and return what each returned.
 *
 * @return array
 */
if ( ! function_exists( 'lab_http_run' ) ) {
function lab_http_run() {
	return array(
		wp_remote_get( 'https://lab-a.example/one?secret=1' ),
		wp_remote_get( 'https://lab-b.example/two' ),
		wp_remote_get( 'http://127.0.0.1:1/x?token=abc', array( 'timeout' => 2 ) ),
	);
}
}
