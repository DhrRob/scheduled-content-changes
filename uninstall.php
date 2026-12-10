<?php
/**
 * Removes pending content and scheduled jobs when the plugin is deleted.
 *
 * @package ScheduledContentChanges
 */

namespace RobMigchels\ScheduledContentChanges;

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/includes/class-changes.php';

/**
 * Removes the plugin's data on the current site.
 *
 * @since 1.0.0
 */
function uninstall_site(): void {
	wp_unschedule_hook( Changes::HOOK );
	delete_post_meta_by_key( Changes::META );
}

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $robmigchels_site_id ) {
		switch_to_blog( $robmigchels_site_id );
		uninstall_site();
		restore_current_blog();
	}
} else {
	uninstall_site();
}
