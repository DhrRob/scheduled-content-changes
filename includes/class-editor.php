<?php
/**
 * Block editor assets.
 *
 * @package ScheduledContentChanges
 */

namespace RobMigchels\ScheduledContentChanges;

use WP_Post;

/**
 * Registers the editor integration with WordPress.
 *
 * @since 1.0.0
 */
final class Editor {

	/**
	 * Enqueues the script only in block editor screens that edit posts or pages.
	 *
	 * @since 1.0.0
	 */
	public static function enqueue(): void {
		$screen = get_current_screen();

		if (
			! $screen ||
			( 'site-editor' !== $screen->base && ( 'post' !== $screen->base || ! in_array( $screen->post_type, array( 'post', 'page' ), true ) ) )
		) {
			return;
		}

		$plugin = dirname( __DIR__ ) . '/scheduled-content-changes.php';

		wp_enqueue_script(
			'scheduled-content-changes',
			plugins_url( 'assets/editor.js', $plugin ),
			array( 'wp-api-fetch', 'wp-components', 'wp-core-data', 'wp-data', 'wp-date', 'wp-editor', 'wp-element', 'wp-hooks', 'wp-i18n', 'wp-notices', 'wp-plugins' ),
			'1.0.5',
			true
		);

		wp_set_script_translations( 'scheduled-content-changes', 'scheduled-content-changes' );
		add_action( 'admin_footer', array( self::class, 'print_icons' ) );

		// WordPress normalizes the editor URL before the plugin's editor component mounts.
		$post = get_post();
		$mode = filter_input( INPUT_GET, 'scheduled-content-changes' );
		if ( $post && in_array( $mode, array( 'concept', 'new-concept' ), true ) && current_user_can( 'edit_post', $post->ID ) ) {
			wp_add_inline_script(
				'scheduled-content-changes',
				'window.scheduledContentChangesConcept = ' . wp_json_encode(
					array(
						'id'   => $post->ID,
						'mode' => $mode,
					)
				) . ';',
				'before'
			);
		}
	}

	/**
	 * Adds an action to create or open a concept from the Posts or Pages list.
	 *
	 * @since 1.0.4
	 *
	 * @param string[] $actions Existing row action links.
	 * @param WP_Post  $post    Item in the list table.
	 * @return string[] Row action links.
	 */
	public static function add_concept_row_action( array $actions, WP_Post $post ): array {
		if ( ! in_array( $post->post_type, array( 'post', 'page' ), true ) || 'publish' !== $post->post_status ) {
			return $actions;
		}

		$pending = Changes::get( $post->ID );
		if ( ! empty( $pending['scheduled_at'] ) || ! use_block_editor_for_post( $post ) ) {
			return $actions;
		}

		$edit_link = get_edit_post_link( $post, 'raw' );
		if ( ! $edit_link ) {
			return $actions;
		}

		$label      = $pending ? __( 'Edit concept', 'scheduled-content-changes' ) : __( 'New concept', 'scheduled-content-changes' );
		$accessible = $pending
			/* translators: %s: Post or page title. */
			? __( 'Edit concept for “%s”', 'scheduled-content-changes' )
			/* translators: %s: Post or page title. */
			: __( 'New concept for “%s”', 'scheduled-content-changes' );
		$action_key     = $pending ? 'scheduled_content_changes_edit_concept' : 'scheduled_content_changes_new_concept';
		$mode           = $pending ? 'concept' : 'new-concept';
		$concept_action = array(
			$action_key => sprintf(
				'<a href="%1$s" aria-label="%2$s">%3$s</a>',
				esc_url( add_query_arg( 'scheduled-content-changes', $mode, $edit_link ) ),
				esc_attr( sprintf( $accessible, get_the_title( $post ) ) ),
				esc_html( $label )
			),
		);
		$edit_position  = array_search( 'edit', array_keys( $actions ), true );
		if ( false === $edit_position ) {
			return $actions + $concept_action;
		}

		return array_slice( $actions, 0, $edit_position + 1, true ) + $concept_action + array_slice( $actions, $edit_position + 1, null, true );
	}

	/**
	 * Prints the bundled Gutenberg SVG symbols in the editor document.
	 *
	 * @since 1.0.3
	 */
	public static function print_icons(): void {
		require dirname( __DIR__ ) . '/assets/editor-icons.svg';
	}
}
