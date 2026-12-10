<?php
/**
 * Pending change storage and scheduling.
 *
 * @package ScheduledContentChanges
 */

namespace RobMigchels\ScheduledContentChanges;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;
use WP_Error;
use WP_Post;
use WP_REST_Request;

/**
 * Manages one pending version of a published post or page.
 *
 * @since 1.0.0
 */
final class Changes {

	/**
	 * Protected post metadata key.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public const META = '_scheduled_content_changes';

	/**
	 * Single-event cron hook.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public const HOOK = 'scheduled_content_changes_apply';

	/**
	 * Locks held by this request, indexed by database lock name.
	 *
	 * @since 1.0.0
	 * @var array
	 */
	private static array $locks = array();

	/**
	 * Gets the pending version for a post.
	 *
	 * @since 1.0.0
	 *
	 * @param int $post_id Post ID.
	 * @return array|null Pending version, if one exists.
	 */
	public static function get( int $post_id ): ?array {
		$pending = get_post_meta( $post_id, self::META, true );
		return is_array( $pending ) ? $pending : null;
	}

	/**
	 * Serializes changes for one post across web and cron requests.
	 *
	 * @since 1.0.0
	 *
	 * @param int      $post_id  Post ID.
	 * @param callable $callback Operation performed while holding the lock.
	 * @return mixed Operation result or a WP_Error.
	 */
	public static function locked( int $post_id, callable $callback ): mixed {
		global $wpdb;

		$name = 'spc_' . md5( DB_NAME . ':' . $wpdb->posts . ':' . $post_id );

		if ( isset( self::$locks[ $name ] ) ) {
			return $callback();
		}

		// WordPress has no cross-request mutex. The database releases this lock if the connection closes.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Locks are connection-scoped side effects.
		$acquired = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 3)', $name ) );
		if ( 1 !== (int) $acquired ) {
			return new WP_Error( 'scc_busy', __( 'This post is being saved. Try again in a moment.', 'scheduled-content-changes' ), array( 'status' => 409 ) );
		}

		self::$locks[ $name ] = true;

		try {
			// A permission check may have cached the previous version before the lock was acquired.
			wp_cache_delete( $post_id, 'posts' );
			wp_cache_delete( $post_id, 'post_meta' );
			return $callback();
		} finally {
			unset( self::$locks[ $name ] );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Release the lock held by this connection.
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		}
	}

	/**
	 * Finds fields changed independently on the live post.
	 *
	 * @since 1.0.0
	 *
	 * @param array $pending Pending version.
	 * @param array $live    Live field values.
	 * @return string[] Conflicting field paths.
	 */
	public static function conflicts( array $pending, array $live ): array {
		$conflicts = array();

		foreach ( $pending['changes'] as $key => $value ) {
			if ( ! array_key_exists( $key, $live ) || ( $live[ $key ] !== $pending['base'][ $key ] && $live[ $key ] !== $value ) ) {
				$conflicts[] = $key;
			}
		}

		return $conflicts;
	}

	/**
	 * Updates a pending version from the editor.
	 *
	 * @since 1.0.0
	 *
	 * @param int             $post_id Post ID.
	 * @param WP_REST_Request $request Editor request.
	 * @return true|WP_Error Result, if the pending version changed.
	 */
	public static function update( int $post_id, WP_REST_Request $request ): true|WP_Error {
		return self::locked(
			$post_id,
			static function () use ( $post_id, $request ) {
				$post = Controller::editable_post( $post_id );
				if ( is_wp_error( $post ) ) {
					return $post;
				}

				$previous = self::get( $post_id );
				if ( ( $previous['version'] ?? '' ) !== $request['version'] ) {
					return new WP_Error( 'scc_stale', __( 'Someone changed the pending version. Reopen it before trying again.', 'scheduled-content-changes' ), array( 'status' => 409 ) );
				}

				$action = $request['action'];
				if ( 'discard' === $action || 'unschedule' === $action ) {
					if ( ! $previous ) {
						return true;
					}

					return 'discard' === $action
						? self::remove( $post_id, $previous )
						: self::pause( $post_id, $previous );
				}

				if ( in_array( $action, array( 'schedule', 'publish' ), true ) && ! Controller::can_publish( $post ) ) {
					return new WP_Error( 'scc_publish_forbidden', __( 'You cannot publish changes to this post.', 'scheduled-content-changes' ), array( 'status' => 403 ) );
				}

				$fields = Fields::definitions( $post );
				$live   = Fields::read( $post, $fields );
				$patch  = self::prepare_patch( $post, $request, $fields, $live, $previous );
				if ( is_wp_error( $patch ) ) {
					return $patch;
				}

				$scheduled = 'schedule' === $action ? self::timestamp( $request['date'] ) : 0;
				if ( is_wp_error( $scheduled ) ) {
					return $scheduled;
				}

				$pending = $patch + array(
					'version'      => wp_generate_uuid4(),
					'scheduled_at' => $scheduled,
					'user_id'      => get_current_user_id(),
					'issue'        => '',
				);

				$saved = self::save( $post_id, $pending, $previous );
				if ( is_wp_error( $saved ) || 'publish' !== $action ) {
					return $saved;
				}

				return self::apply( $post, $pending );
			}
		);
	}

	/**
	 * Prepares a patch against the live values the editor last saw.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_Post         $post     Post being edited.
	 * @param WP_REST_Request $request  Editor request.
	 * @param array           $fields   Field definitions.
	 * @param array           $live     Live field values.
	 * @param array|null      $previous Previous pending version.
	 * @return array|WP_Error Field changes and base values, or an error.
	 */
	private static function prepare_patch( WP_Post $post, WP_REST_Request $request, array $fields, array $live, ?array $previous ): array|WP_Error {
		$prepared = Fields::prepare( $post, $request['changes'], $fields );
		if ( is_wp_error( $prepared ) ) {
			return $prepared;
		}

		list( $changes ) = $prepared;
		$seen            = $request['base'];
		$base            = array();
		$conflicts       = $previous ? self::conflicts( $previous, $live ) : array();

		foreach ( $changes as $key => $value ) {
			if ( array_key_exists( $key, $live ) && $live[ $key ] === $value ) {
				unset( $changes[ $key ] );
				continue;
			}

			if (
				! array_key_exists( $key, $live ) ||
				! array_key_exists( $key, $seen ) ||
				Fields::comparable( $key, $seen[ $key ] ) !== $live[ $key ] ||
				( in_array( $key, $conflicts, true ) && ! $request['reviewed'] )
			) {
				return new WP_Error( 'scc_live_changed', __( 'The live version changed. Review the current live values before saving these changes.', 'scheduled-content-changes' ), array( 'status' => 409 ) );
			}

			$base[ $key ] = $live[ $key ];
		}

		if ( ! $changes ) {
			return new WP_Error( 'scc_no_changes', __( 'Make a change to the post before saving a concept or scheduling an update.', 'scheduled-content-changes' ), array( 'status' => 400 ) );
		}

		return array(
			'changes' => $changes,
			'base'    => $base,
		);
	}

	/**
	 * Converts an unambiguous future wall time into a Unix timestamp.
	 *
	 * @since 1.0.0
	 *
	 * @param string $wall_time Local date and time in YYYY-MM-DDTHH:MM format.
	 * @return int|WP_Error UTC timestamp or an error.
	 */
	public static function timestamp( string $wall_time ): int|WP_Error {
		$format = 'Y-m-d\TH:i';
		$wall   = DateTimeImmutable::createFromFormat( '!' . $format, $wall_time, new DateTimeZone( 'UTC' ) );

		if ( ! $wall || $wall_time !== $wall->format( $format ) ) {
			return new WP_Error( 'scc_invalid_date', __( 'Choose a valid date and time.', 'scheduled-content-changes' ), array( 'status' => 400 ) );
		}

		$timezone = wp_timezone();
		$epoch    = $wall->getTimestamp();
		$offsets  = array( $timezone->getOffset( $wall ) );

		$transitions = $timezone->getTransitions( $epoch - DAY_IN_SECONDS * 2, $epoch + DAY_IN_SECONDS * 2 );
		if ( is_array( $transitions ) ) {
			$offsets = array_merge( $offsets, array_column( $transitions, 'offset' ) );
		}

		$matches = array();
		foreach ( array_unique( $offsets ) as $offset ) {
			$candidate = $wall->setTimestamp( $epoch - $offset )->setTimezone( $timezone );
			if ( $wall_time === $candidate->format( $format ) ) {
				$matches[] = $candidate->getTimestamp();
			}
		}

		if ( 1 !== count( $matches ) ) {
			return new WP_Error( 'scc_ambiguous_date', __( 'This time occurs twice or is skipped in the site timezone. Choose another time.', 'scheduled-content-changes' ), array( 'status' => 400 ) );
		}

		if ( $matches[0] <= time() ) {
			return new WP_Error( 'scc_past_date', __( 'Choose a date and time in the future.', 'scheduled-content-changes' ), array( 'status' => 400 ) );
		}

		return $matches[0];
	}

	/**
	 * Stores a pending version and replaces its previous cron event.
	 *
	 * @since 1.0.0
	 *
	 * @param int        $post_id  Post ID.
	 * @param array      $pending  New pending version.
	 * @param array|null $previous Previous pending version.
	 * @return true|WP_Error Save result.
	 */
	private static function save( int $post_id, array $pending, ?array $previous ): true|WP_Error {
		$args = array( $post_id, $pending['version'] );
		if ( $pending['scheduled_at'] ) {
			$scheduled = wp_schedule_single_event( $pending['scheduled_at'], self::HOOK, $args, true );
			if ( is_wp_error( $scheduled ) || ! $scheduled ) {
				return new WP_Error( 'scc_schedule_failed', __( 'WordPress could not schedule the changes. Try again.', 'scheduled-content-changes' ), array( 'status' => 500 ) );
			}
		}

		if ( ! update_post_meta( $post_id, self::META, wp_slash( $pending ) ) ) {
			if ( $pending['scheduled_at'] ) {
				wp_clear_scheduled_hook( self::HOOK, $args );
			}

			return self::storage_error();
		}

		if ( $previous && $previous['scheduled_at'] ) {
			wp_clear_scheduled_hook( self::HOOK, array( $post_id, $previous['version'] ) );
		}

		return true;
	}

	/**
	 * Returns a scheduled version to concept.
	 *
	 * @since 1.0.0
	 *
	 * @param int    $post_id Post ID.
	 * @param array  $pending Pending version.
	 * @param string $issue   Reason the schedule was paused.
	 * @return true|WP_Error Save result.
	 */
	private static function pause( int $post_id, array $pending, string $issue = '' ): true|WP_Error {
		$concept                 = $pending;
		$concept['version']      = wp_generate_uuid4();
		$concept['scheduled_at'] = 0;
		$concept['issue']        = $issue;

		return self::save( $post_id, $concept, $pending );
	}

	/**
	 * Removes a pending version and clears any scheduled event.
	 *
	 * @since 1.0.0
	 *
	 * @param int   $post_id Post ID.
	 * @param array $pending Pending version.
	 * @return true|WP_Error Deletion result.
	 */
	private static function remove( int $post_id, array $pending ): true|WP_Error {
		if ( ! delete_post_meta( $post_id, self::META ) ) {
			return self::storage_error();
		}

		wp_clear_scheduled_hook( self::HOOK, array( $post_id, $pending['version'] ) );

		return true;
	}

	/**
	 * Runs a due cron event under the scheduling user's permissions.
	 *
	 * @since 1.0.0
	 *
	 * @param int    $post_id Post ID.
	 * @param string $version Pending version token expected by this event.
	 */
	public static function run( int $post_id, string $version ): void {
		$result = self::locked(
			$post_id,
			static function () use ( $post_id, $version ) {
				$pending = self::get( $post_id );
				if ( ! $pending || $version !== $pending['version'] || ! $pending['scheduled_at'] ) {
					return true;
				}

				if ( $pending['scheduled_at'] > time() ) {
					// WP-CLI can consume a single event before it becomes due.
					return wp_schedule_single_event( $pending['scheduled_at'], self::HOOK, array( $post_id, $version ), true );
				}

				$current_user = get_current_user_id();
				wp_set_current_user( $pending['user_id'] );

				try {
					$post = Controller::editable_post( $post_id );
					if ( is_wp_error( $post ) || ! Controller::can_publish( $post ) ) {
						return self::pause( $post_id, $pending, 'permission' );
					}

					return self::apply( $post, $pending );
				} finally {
					wp_set_current_user( $current_user );
				}
			}
		);

		// Cron removes the original event before calling the worker.
		if ( is_wp_error( $result ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::HOOK, array( $post_id, $version ) );
		}
	}

	/**
	 * Applies a pending version if its changed fields still match their bases.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_Post $post    Post being updated.
	 * @param array   $pending Pending version.
	 * @return true|WP_Error Application result.
	 */
	private static function apply( WP_Post $post, array $pending ): true|WP_Error {
		$fields = Fields::definitions( $post );
		$live   = Fields::read( $post, $fields );

		if ( self::conflicts( $pending, $live ) ) {
			return self::pause( $post->ID, $pending, 'conflict' );
		}

		$changes = array_filter(
			$pending['changes'],
			static fn ( $value, $key ) => $live[ $key ] !== $value,
			ARRAY_FILTER_USE_BOTH
		);

		if ( ! $changes ) {
			return self::remove( $post->ID, $pending );
		}

		$prepared = Fields::prepare( $post, $changes, $fields );
		if ( is_wp_error( $prepared ) ) {
			return self::pause( $post->ID, $pending, 'invalid' );
		}

		list( $patch, $request ) = $prepared;

		if ( ! self::write_live( $post, $request, $patch, $fields ) ) {
			return self::pause( $post->ID, $pending, 'failed' );
		}

		wp_clear_scheduled_hook( self::HOOK, array( $post->ID, $pending['version'] ) );

		return true;
	}

	/**
	 * Writes core post, taxonomy, and meta changes as one transaction.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_Post         $post    Post being updated.
	 * @param WP_REST_Request $request Prepared native REST request.
	 * @param array           $patch   Sanitized field changes.
	 * @param array           $fields  Field definitions.
	 * @return bool Whether the database changes were committed.
	 */
	private static function write_live( WP_Post $post, WP_REST_Request $request, array $patch, array $fields ): bool {
		global $wpdb;

		// Core REST saves the record, terms, and meta separately. Roll back all of them on failure.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction control has no WordPress API.
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			return false;
		}

		$committed = false;

		try {
			$response = rest_do_request( $request );
			$current  = get_post( $post->ID );

			if ( $response->is_error() || 'publish' !== $current?->post_status ) {
				return false;
			}

			$updated = Fields::read( $current, $fields );
			foreach ( $patch as $key => $value ) {
				// Core may adjust the slug to keep it unique.
				if ( 'slug' !== $key && ( ! array_key_exists( $key, $updated ) || $value !== $updated[ $key ] ) ) {
					return false;
				}
			}

			if ( ! delete_post_meta( $post->ID, self::META ) ) {
				return false;
			}

			$committed = false !== $wpdb->query( 'COMMIT' );
			return $committed;
		} catch ( Throwable ) {
			// A save hook can throw after core has written some of the fields.
			return false;
		} finally {
			if ( ! $committed ) {
				$wpdb->query( 'ROLLBACK' );

				if ( array_key_exists( 'sticky', $patch ) ) {
					wp_cache_delete( 'sticky_posts', 'options' );
					wp_cache_delete( 'alloptions', 'options' );
				}
			}

			clean_post_cache( $post->ID );
			wp_cache_delete( $post->ID, 'post_meta' );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Cancels automatic publishing when a post leaves the published state.
	 *
	 * @since 1.0.0
	 *
	 * @param string  $new_status New post status.
	 * @param string  $old_status Previous post status.
	 * @param WP_Post $post       Updated post.
	 */
	public static function pause_on_unpublish( string $new_status, string $old_status, WP_Post $post ): void {
		if ( 'publish' === $old_status && 'publish' !== $new_status && in_array( $post->post_type, array( 'post', 'page' ), true ) ) {
			self::locked(
				$post->ID,
				static function () use ( $post ) {
					$pending = self::get( $post->ID );
					if ( $pending && $pending['scheduled_at'] ) {
						self::pause( $post->ID, $pending, 'unpublished' );
					}
				}
			);
		}
	}

	/**
	 * Clears the scheduled event for a permanently deleted post.
	 *
	 * @since 1.0.0
	 *
	 * @param int $post_id Post ID.
	 */
	public static function cancel_on_delete( int $post_id ): void {
		$pending = self::get( $post_id );
		if ( $pending && $pending['scheduled_at'] ) {
			wp_clear_scheduled_hook( self::HOOK, array( $post_id, $pending['version'] ) );
		}
	}

	/**
	 * Pauses pending jobs when the plugin is deactivated.
	 *
	 * @since 1.0.0
	 *
	 * @param bool $network_wide Whether the plugin is deactivated across the network.
	 */
	public static function deactivate( bool $network_wide ): void {
		if ( $network_wide && is_multisite() ) {
			foreach ( get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			) as $site_id ) {
				switch_to_blog( $site_id );
				self::pause_site();
				restore_current_blog();
			}
		} else {
			self::pause_site();
		}
	}

	/**
	 * Returns scheduled updates to concept on the current site.
	 *
	 * @since 1.0.0
	 */
	private static function pause_site(): void {
		$post_ids = get_posts(
			array(
				'post_type'      => array( 'post', 'page' ),
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_key'       => self::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Only runs on deactivation.
			)
		);

		foreach ( $post_ids as $post_id ) {
			self::locked(
				$post_id,
				static function () use ( $post_id ) {
					$pending = self::get( $post_id );
					if ( $pending && $pending['scheduled_at'] ) {
						self::pause( $post_id, $pending );
					}
				}
			);
		}

		wp_unschedule_hook( self::HOOK );
	}

	/**
	 * Builds an error for a failed metadata write.
	 *
	 * @since 1.0.0
	 *
	 * @return WP_Error Storage error.
	 */
	private static function storage_error(): WP_Error {
		return new WP_Error( 'scc_storage_failed', __( 'WordPress could not save the pending changes. Try again.', 'scheduled-content-changes' ), array( 'status' => 500 ) );
	}
}
