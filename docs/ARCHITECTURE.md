# Architecture

## Components

The plugin bootstrap, `scheduled-content-changes.php`, loads the classes and registers the REST, editor, cron, lifecycle, and list-table hooks.

- `includes/class-editor.php` enqueues editor assets, prints the Gutenberg SVG symbols, and adds **New concept** or **Edit concept** to eligible Posts and Pages rows.
- `assets/editor.js` integrates with the WordPress editor and core data stores. It displays actions in document settings, notices, and dialogs, and keeps concept edits in the editor until the user saves them.
- `includes/class-controller.php` exposes the pending-version REST resource and coordinates published-post REST updates with the plugin's lock.
- `includes/class-fields.php` defines supported fields, reads edit-context values, validates changes, and builds the core REST update request.
- `includes/class-changes.php` stores pending versions, detects conflicts, manages WP-Cron, and applies updates.
- `uninstall.php` clears plugin metadata and scheduled hooks on uninstall, including across sites on multisite.

## Pending versions and editor flow

Each published post or page can have one pending version stored in protected post meta under `_scheduled_content_changes`. The stored array contains `changes`, corresponding live `base` values, a UUID `version`, `scheduled_at` as a UTC Unix timestamp or zero for a concept, the scheduling `user_id`, and an `issue` code.

The editor loads the current live values and pending version from the plugin REST endpoint. When a pending version is opened, its values are overlaid on the editor's record. The plugin locks normal post saving and autosaving while that version is being edited. **New concept** enters the same protected editing mode without storing an empty pending version. Saving or scheduling sends a patch and the live values the editor observed. The server rejects stale version tokens and live values that changed since they were observed.

The list-table links carry a one-time editor intent. The server passes the intent to the editor because WordPress normalizes the editor URL during startup. The normal edit permission and block-editor eligibility checks apply.

## REST and permissions

The editor resource is `/scheduled-content-changes/v1/posts/{id}`. GET returns the live field values, field labels and paths, pending state, conflict paths, publishing capability, and site timezone. POST accepts `concept`, `schedule`, `unschedule`, `publish`, and `discard` actions, together with a version token and the values required for the action.

The resource checks that the item is a published post or page, supports the block editor, and can be edited by the current user. Scheduling and publishing also require the post type's publish capability. Field preparation uses the core post REST controller's permission checks and validation. Browser requests use WordPress REST authentication.

## Scheduling and conflicts

Scheduling converts a future site-local wall time to a UTC timestamp. Invalid, past, ambiguous, and nonexistent daylight-saving times are rejected. The single WP-Cron event `scheduled_content_changes_apply` carries the post ID and pending UUID. Replacing a schedule creates a new version and clears the previous event.

At execution, the handler obtains a database advisory lock for the post, checks that the event still matches the pending version, and runs under the scheduling user's current permissions. A repeated or obsolete event does not apply the version again. Lock or storage errors can cause a retry.

For each changed field, conflict detection compares the saved base, current live value, and proposed value. Changes to other fields survive. A conflicting, invalid, unauthorized, or failed update is returned to concept with an issue for review. The handler applies valid changes through the core REST update path inside a database transaction, verifies the resulting fields, and clears the pending version. The lock also wraps normal REST updates to published posts and pages.

Taking an item out of published status pauses its schedule. Deactivation pauses scheduled updates, and permanent deletion clears the item's event. WP-Cron execution depends on the site's cron configuration and traffic or external scheduler.

## Extending fields

The `robmigchels_scheduled_content_changes_fields` filter receives field definitions and the `WP_Post`. Keys are dot-separated paths in the editor and core REST update request. A definition supplies a translated `label`, an edit-context response path in `read`, and a JSON `schema`. Additional fields require an `authorize` callback accepting the post ID and value. An optional `sanitize` callback accepts the value and post ID and returns a normalized value or `WP_Error`.

Register the writable field with WordPress REST before adding the definition. Its normal REST update callback runs when changes are applied. The core definitions and hook DocBlock in `includes/class-fields.php` are the reference for the contract. ACF and Yoast integrations are not bundled.
