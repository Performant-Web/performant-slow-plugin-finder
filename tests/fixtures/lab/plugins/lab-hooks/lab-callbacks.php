<?php
/**
 * Test-only fixture: the callbacks of lab-hooks, in their own file so it can be required again.
 *
 * @package Performant\SlowPluginFinder
 */

/**
 * A named function callback.
 */
function lab_hooks_named() {}

/**
 * Static and object method callbacks.
 */
class Lab_Hooks_Callbacks {

	/**
	 * Static method callback.
	 */
	public static function static_method() {}

	/**
	 * Object method callback.
	 */
	public function object_method() {}
}
