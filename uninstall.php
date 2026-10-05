<?php
/**
 * Runs when the plugin is deleted from the Plugins screen.
 *
 * Removes the settings (tracking ID and server key) and any purchase sends still
 * waiting in Action Scheduler. The visitor and session IDs saved on orders stay,
 * because they are part of each order's record.
 *
 * @package Candler_Analytics
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'candler_analytics' );

if ( function_exists( 'as_unschedule_all_actions' ) ) {
	// By group alone: with a hook and empty args it would only match actions that have no args.
	as_unschedule_all_actions( '', array(), 'candler-analytics' );
}
