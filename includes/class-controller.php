<?php
/**
 * Editor REST endpoints.
 *
 * @package ScheduledContentChanges
 */

namespace RobMigchels\ScheduledContentChanges;

use WP_Error;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Connects the block editor to pending changes.
 *
 * @since 1.0.0
 */
final class Controller {

	/**
	 * Registers the pending changes resource.
	 *
	 * @since 1.0.0
	 */
	public static function register(): void {
		register_rest_route(
			'scheduled-content-changes/v1',
			'/posts/(?P<id>[\d]+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'permission_callback' => array( self::class, 'permissions' ),
					'callback'            => array( self::class, 'read' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'permission_callback' => array( self::class, 'permissions' ),
					'callback'            => array( self::class, 'update' ),
					'args'                => array(
						'action'   => array(
							'type'     => 'string',
							'enum'     => array( 'concept', 'schedule', 'unschedule', 'publish', 'discard' ),
							'required' => true,
						),
						'version'  => array(
							'type'      => 'string',
							'maxLength' => 36,
							'required'  => true,
						),
						'changes'  => array(
							'type'                 => 'object',
							'additionalProperties' => true,
							'default'              => array(),
						),
						'base'     => array(
							'type'                 => 'object',
							'additionalProperties' => true,
							'default'              => array(),
						),
						'date'     => array(
							'type'      => 'string',
							'maxLength' => 16,
							'default'   => '',
						),
						'reviewed' => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
				'args' => array(
					'id' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
			)
		);
	}

	/**
	 * Verifies access to an item on the pending changes route.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_REST_Request $request Incoming REST request.
	 * @return true|WP_Error Whether access was granted.
	 */
	public static function permissions( WP_REST_Request $request ): true|WP_Error {
		$post = self::editable_post( (int) $request['id'] );
		return is_wp_error( $post ) ? $post : true;
	}

	/**
	 * Finds a published post or page that the current user can edit in the block editor.
	 *
	 * @since 1.0.0
	 *
	 * @param int $post_id Post ID.
	 * @return WP_Post|WP_Error Editable post or an error.
	 */
	public static function editable_post( int $post_id ): WP_Post|WP_Error {
		$post = get_post( $post_id );

		if ( ! $post || ! in_array( $post->post_type, array( 'post', 'page' ), true ) || 'publish' !== $post->post_status ) {
			return new WP_Error( 'scc_post_unavailable', __( 'Pending changes are available for published posts and pages.', 'scheduled-content-changes' ), array( 'status' => 404 ) );
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return new WP_Error( 'scc_edit_forbidden', __( 'You cannot edit this post.', 'scheduled-content-changes' ), array( 'status' => rest_authorization_required_code() ) );
		}

		if ( ! use_block_editor_for_post( $post ) ) {
			return new WP_Error( 'scc_editor_unavailable', __( 'Open this post in the block editor to manage pending changes.', 'scheduled-content-changes' ), array( 'status' => 400 ) );
		}

		return $post;
	}

	/**
	 * Checks whether the current user may publish changes.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_Post $post Post being edited.
	 * @return bool Whether publication is allowed.
	 */
	public static function can_publish( WP_Post $post ): bool {
		$type = get_post_type_object( $post->post_type );
		return current_user_can( $type->cap->publish_posts ) && current_user_can( 'edit_post', $post->ID );
	}

	/**
	 * Returns pending changes and the values currently on the live post.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_REST_Request $request Incoming REST request.
	 * @return WP_REST_Response|WP_Error Editor state or an error.
	 */
	public static function read( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$post = self::editable_post( (int) $request['id'] );

		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$fields  = Fields::definitions( $post );
		$live    = Fields::read( $post, $fields );
		$pending = Changes::get( $post->ID );
		$version = null;

		if ( $pending ) {
			$version = array(
				'version'     => $pending['version'],
				'changes'     => (object) $pending['changes'],
				'conflicts'   => Changes::conflicts( $pending, $live ),
				'scheduledAt' => $pending['scheduled_at'] ? gmdate( DATE_ATOM, $pending['scheduled_at'] ) : null,
				'issue'       => $pending['issue'],
			);
		}

		$editor_fields = array();
		foreach ( array_keys( $live ) as $key ) {
			$editor_fields[ $key ] = array(
				'label' => $fields[ $key ]['label'],
				'read'  => $fields[ $key ]['read'],
			);
		}

		return new WP_REST_Response(
			array(
				'pending'    => $version,
				'live'       => (object) $live,
				'fields'     => (object) $editor_fields,
				'canPublish' => self::can_publish( $post ),
				'timezone'   => wp_timezone_string(),
			),
			200,
			array( 'Cache-Control' => 'private, no-store' )
		);
	}

	/**
	 * Handles an editor action and returns the resulting state.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_REST_Request $request Incoming REST request.
	 * @return WP_REST_Response|WP_Error Editor state or an error.
	 */
	public static function update( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$post_id = (int) $request['id'];
		return Changes::locked(
			$post_id,
			static function () use ( $post_id, $request ) {
				$result = Changes::update( $post_id, $request );
				return is_wp_error( $result ) ? $result : self::read( $request );
			}
		);
	}

	/**
	 * Coordinates normal REST saves with scheduled updates for the same post.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed           $result  Existing dispatch override, if provided.
	 * @param WP_REST_Request $request Incoming REST request.
	 * @param string          $route   Matched REST route expression.
	 * @param array           $handler Matched REST handler after permission checks.
	 * @return mixed REST handler response or the existing override.
	 */
	public static function lock_live_update( mixed $result, WP_REST_Request $request, string $route, array $handler ): mixed {
		if (
			null !== $result ||
			! in_array( $request->get_method(), array( 'POST', 'PUT', 'PATCH', 'DELETE' ), true ) ||
			! preg_match( '#^/wp/v2/(?:posts|pages)/\d+$#D', $request->get_route() )
		) {
			return $result;
		}

		$post = get_post( (int) $request['id'] );
		if ( ! $post || 'publish' !== $post->post_status ) {
			return $result;
		}

		return Changes::locked( $post->ID, static fn () => call_user_func( $handler['callback'], $request ) );
	}
}
