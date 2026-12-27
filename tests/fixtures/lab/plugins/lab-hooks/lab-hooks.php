<?php
/**
 * Plugin Name: Lab Hooks
 * Description: Test-only fixture: registers 5 known callbacks on one hook (4 attributable, 1 whose function does not exist).
 * Version: 1.0.0
 *
 * @package Performant\SlowPluginFinder
 */

require_once __DIR__ . '/lab-callbacks.php';

add_action( 'lab_hooks_probe', 'lab_hooks_named' );
add_action( 'lab_hooks_probe', static function () {} );
add_action( 'lab_hooks_probe', array( 'Lab_Hooks_Callbacks', 'static_method' ) );
add_action( 'lab_hooks_probe', array( new Lab_Hooks_Callbacks(), 'object_method' ) );
add_action( 'lab_hooks_probe', 'lab_hooks_function_that_does_not_exist' );
