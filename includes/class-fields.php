<?php
/**
 * Core REST field mapping and validation.
 *
 * @package ScheduledContentChanges
 */

namespace RobMigchels\ScheduledContentChanges;

use WP_Error;
use WP_Post;
use WP_REST_Posts_Controller;
use WP_REST_Request;

/**
 * Reads, validates, and maps the editor fields supported by a pending change.
 *
 * @since 0.1.0
 */
final class Fields {

	/**
	 * Gets the editable field definitions for a post.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post $post Post being edited.
	 * @return array Field definitions keyed by their editor attribute paths.
	 */
	public static function definitions( WP_Post $post ): array {
		$labels = array(
			'title'          => __( 'Title', 'scheduled-content-changes' ),
			'content'        => __( 'Content', 'scheduled-content-changes' ),
			'excerpt'        => __( 'Excerpt', 'scheduled-content-changes' ),
			'featured_media' => __( 'Featured image', 'scheduled-content-changes' ),
			'slug'           => __( 'Slug', 'scheduled-content-changes' ),
			'author'         => __( 'Author', 'scheduled-content-changes' ),
			'template'       => __( 'Template', 'scheduled-content-changes' ),
			'comment_status' => __( 'Comments', 'scheduled-content-changes' ),
			'ping_status'    => __( 'Pingbacks', 'scheduled-content-changes' ),
			'meta.footnotes' => __( 'Footnotes', 'scheduled-content-changes' ),
		);

		if ( 'post' === $post->post_type ) {
			$labels += array(
				'categories' => __( 'Categories', 'scheduled-content-changes' ),
				'tags'       => __( 'Tags', 'scheduled-content-changes' ),
				'format'     => __( 'Post format', 'scheduled-content-changes' ),
				'sticky'     => __( 'Sticky post', 'scheduled-content-changes' ),
			);
		} else {
			$labels += array(
				'parent'     => __( 'Parent page', 'scheduled-content-changes' ),
				'menu_order' => __( 'Order', 'scheduled-content-changes' ),
			);
		}

		$controller = self::controller( $post );
		$schema     = $controller->get_item_schema();
		$text       = array( 'title', 'content', 'excerpt' );
		$fields     = array();

		foreach ( $labels as $key => $label ) {
			$path     = explode( '.', $key );
			$property = $schema['properties'][ $path[0] ] ?? null;

			if ( isset( $path[1] ) ) {
				$property = $property['properties'][ $path[1] ] ?? null;
			}

			if ( ! $property ) {
				continue;
			}

			$raw            = in_array( $key, $text, true );
			$fields[ $key ] = array(
				'label'  => $label,
				'read'   => $raw ? $key . '.raw' : $key,
				'schema' => $raw ? array( 'type' => 'string' ) : $property,
			);
		}

		/**
		 * Filters the writable post fields that can be staged.
		 *
		 * Field keys are dot-separated paths in the editor and core REST update request.
		 * Extensions should register their writable REST field before adding it here.
		 *
		 * @since 0.1.0
		 *
		 * @param array $fields Field definitions keyed by field path. Each definition supports:
		 *                      - label (string) Translated label shown in the editor.
		 *                      - read (string) Dot-separated path in the edit-context REST response.
		 *                      - schema (array) JSON schema used to validate and sanitize the value.
		 *                      - sanitize (callable) Optional normalization of a value and post ID.
		 *                        Returns the normalized value or a WP_Error.
		 *                      - authorize (callable) Optional capability check receiving a post ID
		 *                        and value. Required for fields outside the core set.
		 * @param WP_Post $post Post being edited.
		 */
		$filtered = apply_filters( 'robmigchels_scheduled_content_changes_fields', $fields, $post );

		foreach ( $filtered as $key => $field ) {
			$root = explode( '.', $key )[0];
			if (
				! preg_match( '/^[a-zA-Z_][a-zA-Z0-9_]*(?:\.[a-zA-Z_][a-zA-Z0-9_]*)*$/D', $key ) ||
				in_array( $root, array( 'id', 'type', 'status', 'date', 'date_gmt', 'password' ), true ) ||
				! isset( $field['label'], $field['read'], $field['schema']['type'] ) ||
				( ! isset( $fields[ $key ] ) && ! is_callable( $field['authorize'] ?? null ) )
			) {
				unset( $filtered[ $key ] );
			}
		}

		return $filtered;
	}

	/**
	 * Gets the live values through the normal edit-context REST response.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post $post   Post being edited.
	 * @param array   $fields Field definitions.
	 * @return array Live values keyed by field path.
	 */
	public static function read( WP_Post $post, array $fields ): array {
		$request = new WP_REST_Request( 'GET' );
		$request->set_param( 'context', 'edit' );
		$request->set_param( '_fields', implode( ',', array_column( $fields, 'read' ) ) );

		$data   = self::controller( $post )->prepare_item_for_response( $post, $request )->get_data();
		$values = array();

		foreach ( $fields as $key => $field ) {
			$value = $data;

			foreach ( explode( '.', $field['read'] ) as $part ) {
				if ( ! is_array( $value ) || ! array_key_exists( $part, $value ) ) {
					continue 2;
				}

				$value = $value[ $part ];
			}

			$values[ $key ] = self::comparable( $key, $value );
		}

		return $values;
	}

	/**
	 * Makes a field value suitable for comparing live and pending versions.
	 *
	 * @since 0.1.0
	 *
	 * @param string $key   Field path.
	 * @param mixed  $value Field value.
	 * @return mixed Comparable value.
	 */
	public static function comparable( string $key, mixed $value ): mixed {
		if ( is_array( $value ) && in_array( $key, array( 'categories', 'tags' ), true ) ) {
			$value = array_values( array_unique( $value ) );
			sort( $value, SORT_NUMERIC );
		} elseif ( is_array( $value ) && ! array_is_list( $value ) ) {
			ksort( $value );
		}

		return $value;
	}

	/**
	 * Validates requested changes and builds the native REST update request.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post $post    Post being edited.
	 * @param array   $changes Requested field values.
	 * @param array   $fields  Field definitions.
	 * @return array|WP_Error Sanitized values and native REST request, or an error.
	 */
	public static function prepare( WP_Post $post, array $changes, array $fields ): array|WP_Error {
		$body = array();

		foreach ( $changes as $key => $value ) {
			if ( ! isset( $fields[ $key ] ) ) {
				return self::invalid( $key );
			}

			$field  = $fields[ $key ];
			$schema = $field['schema'];
			$valid  = rest_validate_value_from_schema( $value, $schema, $key );

			if ( is_wp_error( $valid ) ) {
				return $valid;
			}

			$value = rest_sanitize_value_from_schema( $value, $schema, $key );
			if ( is_wp_error( $value ) ) {
				return $value;
			}

			if ( isset( $field['authorize'] ) && ! call_user_func( $field['authorize'], $post->ID, $value ) ) {
				return new WP_Error( 'scc_field_forbidden', __( 'You cannot change one of these fields.', 'scheduled-content-changes' ), array( 'status' => 403 ) );
			}

			if ( 'meta.' === substr( $key, 0, 5 ) && ! current_user_can( 'edit_post_meta', $post->ID, substr( $key, 5 ) ) ) {
				return new WP_Error( 'scc_meta_forbidden', __( 'You cannot change this custom field.', 'scheduled-content-changes' ), array( 'status' => 403 ) );
			}

			$value = self::sanitize( $post, $key, $value, $field );
			if ( is_wp_error( $value ) ) {
				return $value;
			}

			$value           = self::comparable( $key, $value );
			$changes[ $key ] = $value;
			$path            = explode( '.', $key );
			$slot            = &$body;
			foreach ( $path as $part ) {
				$slot = &$slot[ $part ];
			}
			$slot = $value;
			unset( $slot );
		}

		$type    = get_post_type_object( $post->post_type );
		$route   = sprintf( '/%s/%s/%d', $type->rest_namespace, $type->rest_base, $post->ID );
		$request = new WP_REST_Request( 'POST', $route );
		$request->set_url_params( array( 'id' => $post->ID ) );
		$request->set_body_params( $body );

		$permission = self::controller( $post )->update_item_permissions_check( $request );
		if ( is_wp_error( $permission ) ) {
			return $permission;
		}

		if ( isset( $changes['template'] ) ) {
			$valid = self::controller( $post )->check_template( $changes['template'], $request );
			if ( is_wp_error( $valid ) ) {
				return $valid;
			}
		}

		return array( $changes, $request );
	}

	/**
	 * Normalizes values and checks references that could change before a job runs.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post $post  Post being edited.
	 * @param string  $key   Field path.
	 * @param mixed   $value Validated REST value.
	 * @param array   $field Field definition.
	 * @return mixed Normalized value or a WP_Error.
	 */
	private static function sanitize( WP_Post $post, string $key, mixed $value, array $field ): mixed {
		if ( isset( $field['sanitize'] ) ) {
			return call_user_func( $field['sanitize'], $value, $post->ID );
		}

		switch ( $key ) {
			case 'title':
			case 'content':
			case 'excerpt':
				if ( ! current_user_can( 'unfiltered_html' ) ) {
					return 'title' === $key ? wp_kses_data( $value ) : wp_kses_post( $value );
				}
				break;
			case 'slug':
				return sanitize_title( $value );
			case 'featured_media':
				if ( $value && ! wp_get_attachment_image( $value, 'thumbnail' ) ) {
					return self::invalid( $key );
				}
				break;
			case 'parent':
				if ( $value ) {
					$parent = get_post( $value );
					if ( ! $parent || 'page' !== $parent->post_type || 'trash' === $parent->post_status || $post->ID === $value || in_array( $post->ID, get_post_ancestors( $parent ), true ) ) {
						return self::invalid( $key );
					}
				}
				break;
			case 'author':
				if ( ! $value || ! get_userdata( $value ) ) {
					return self::invalid( $key );
				}
				break;
			case 'categories':
			case 'tags':
				$taxonomy = 'categories' === $key ? 'category' : 'post_tag';
				foreach ( $value as $term ) {
					if ( ! term_exists( (int) $term, $taxonomy ) ) {
						return self::invalid( $key );
					}
				}
				break;
		}

		return $value;
	}

	/**
	 * Gets the core REST controller for a post.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post $post Post being edited.
	 * @return WP_REST_Posts_Controller Post type REST controller.
	 */
	private static function controller( WP_Post $post ): WP_REST_Posts_Controller {
		return get_post_type_object( $post->post_type )->get_rest_controller();
	}

	/**
	 * Builds a field validation error.
	 *
	 * @since 0.1.0
	 *
	 * @param string $key Field path.
	 * @return WP_Error Field validation error.
	 */
	private static function invalid( string $key ): WP_Error {
		return new WP_Error(
			'scc_invalid_field',
			sprintf(
				/* translators: %s: The field key. */
				__( 'The value for “%s” cannot be saved with these changes.', 'scheduled-content-changes' ),
				$key
			),
			array( 'status' => 400 )
		);
	}
}
