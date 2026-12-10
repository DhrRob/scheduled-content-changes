<?php
/**
 * Plugin Name: Scheduled Content Changes
 * Description: Save concepts and schedule updates to published posts and pages from the block editor.
 * Version: 1.0.5
 * Requires at least: 7.2
 * Requires PHP: 8.3
 * Author: Rob Migchels
 * Author URI: https://www.robmigchels.com
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 * Text Domain: scheduled-content-changes
 *
 * @package ScheduledContentChanges
 */

namespace RobMigchels\ScheduledContentChanges;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/includes/class-fields.php';
require_once __DIR__ . '/includes/class-changes.php';
require_once __DIR__ . '/includes/class-controller.php';
require_once __DIR__ . '/includes/class-editor.php';

add_action( 'rest_api_init', array( Controller::class, 'register' ) );
add_filter( 'rest_dispatch_request', array( Controller::class, 'lock_live_update' ), 100, 4 );
add_action( 'enqueue_block_editor_assets', array( Editor::class, 'enqueue' ) );
add_filter( 'post_row_actions', array( Editor::class, 'add_concept_row_action' ), 10, 2 );
add_filter( 'page_row_actions', array( Editor::class, 'add_concept_row_action' ), 10, 2 );
add_action( Changes::HOOK, array( Changes::class, 'run' ), 10, 2 );
add_action( 'transition_post_status', array( Changes::class, 'pause_on_unpublish' ), 10, 3 );
add_action( 'before_delete_post', array( Changes::class, 'cancel_on_delete' ) );

register_deactivation_hook( __FILE__, array( Changes::class, 'deactivate' ) );
