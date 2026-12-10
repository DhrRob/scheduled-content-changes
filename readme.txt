=== Scheduled Content Changes ===
Contributors: dhrrob
Tags: editorial workflow, scheduling, block editor, posts, pages
Requires at least: 7.2
Tested up to: 7.2
Requires PHP: 8.3
Stable tag: 1.0.5
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html

Save a private concept or schedule an update to a published post or page from the block editor.

== Description ==

Edit a published post or page and find **Changes** in the document settings. Save your edits as a concept to finish later, or schedule them for a date and time in your site's timezone. The current version stays public until the update is applied.

Each post or page can have one pending version. Use **New concept** in the Posts or Pages list to start editing a concept, or **Edit concept** to reopen an existing one. Editors can also manage pending changes under **Changes** in the document settings.

== Known limitations ==

* WP-Cron applies updates when its event runs, which can be later than the selected time.
* Each post or page has one pending version. Block content is compared as a single field.
* ACF, Yoast, and other plugin-specific fields need an integration. Separate entities such as synced patterns use their own save workflow.
* Times skipped or repeated during daylight-saving transitions are rejected.
* If the scheduling user loses publishing access, the update returns to concept.

== Installation ==

1. Install and activate Scheduled Content Changes.
2. Open a published post or page in the block editor.
3. Edit the post, then choose **Save as concept** or **Schedule changes** under **Changes** in the document settings.

== Frequently Asked Questions ==

= When will a scheduled update go live? =

WordPress applies scheduled updates when WP-Cron runs on or after the selected time. The site timezone is shown in the date picker. The original publication date stays the same.

= What happens if the live post changes in the meantime? =

Changes to separate fields are preserved. When the live version and the pending version change the same field to different values, the pending update returns to concept for review. Block content is treated as one field.

= Which fields are supported? =

The plugin supports core post and page fields such as title, block content, excerpt, featured image, slug, author, template, discussion settings, core footnotes, post terms, format, sticky status, and page parent and order where available. Visibility and the original publication date use the usual WordPress controls. Edits to separate entities such as synced patterns are saved through their own WordPress workflow.

= Can another plugin add fields? =

Yes. Use the `robmigchels_scheduled_content_changes_fields` filter documented in `includes/class-fields.php`. Register the writable post REST field first. Add a field definition keyed by its dot-separated editor attribute path, with a translated `label`, an edit-context REST response path as `read`, a JSON `schema`, and an `authorize` callback. Use `sanitize` for field-specific normalization when needed. WordPress calls the field's normal REST update callback when applying changes.

= What happens when I deactivate or delete the plugin? =

Deactivation returns scheduled updates to concept. Deleting the plugin through WordPress removes its stored concepts. Changes that already went live stay published.

== Changelog ==

= 1.0.5 =
* Adds a **New concept** action to published posts and pages with no pending version.

= 1.0.4 =
* Shows change actions directly in Post and Page settings and adds **Edit concept** to the Posts and Pages list tables.

= 1.0.3 =
* Uses SVG icons from the Gutenberg icon library for editor controls.

= 1.0.2 =
* Shows a notice with an edit shortcut when a post or page already has a saved concept.

= 1.0.1 =
* Moves change actions into a native editor toolbar panel and adds WordPress icons.

= 1.0.0 =
* Adds concepts and scheduled updates for published posts and pages.
