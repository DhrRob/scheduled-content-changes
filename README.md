# Scheduled Content Changes

Scheduled Content Changes lets editors save a concept or schedule changes to a published WordPress post or page. The current version remains public until the changes are applied.

The plugin is authored by [Rob Migchels](https://www.robmigchels.com/) and licensed under GPL-2.0-or-later.

## Requirements

- WordPress 7.2 or later.
- PHP 8.3 or later.
- The WordPress block editor for posts and pages.
- A working WP-Cron setup for scheduled updates.

## Installation and use

Install and activate the plugin in WordPress. In the Posts or Pages list, choose **New concept** on a published item to begin editing a separate version. Choose **Edit concept** to reopen a saved concept.

You can also open a published item in the block editor, make edits and use **Changes** in the document settings to save a concept or schedule an update. The same controls let you reopen, reschedule, publish, or discard pending changes. Each post or page can have one pending version.

Scheduled dates use the site's timezone. WP-Cron runs updates when it processes the due event, which may be after the selected time. The original post ID and publication date are retained. If the live and pending versions change the same field differently, the update returns to concept for review. Block content is compared as one field.

The plugin supports core editorial fields, including title, blocks, excerpt, featured image, slug, author, template, discussion settings, core footnotes, post categories and tags, format and sticky status, and page parent and order where available. Visibility and publication date use WordPress controls. Separate entities, such as synced patterns, use their own save workflow.

Deactivating the plugin returns scheduled updates to concept. Deleting it through WordPress removes its stored concepts and scheduled jobs.

## Known limitations

- Scheduled changes run when WP-Cron processes the event. Low-traffic sites or disabled cron can delay them.
- Only one pending version is available per post or page. A scheduled version occupies that slot.
- Block content is compared as a single field. Independent edits to different blocks can therefore require conflict review.
- ACF, Yoast, other plugin-specific fields, and separate entities such as synced patterns require their own integration or save workflow.
- New concepts start as unsaved editor work. Leaving the editor before saving relies on the editor's unsaved-changes warning.
- Times skipped or repeated during a daylight-saving transition are rejected. Choose an unambiguous time.
- Scheduled updates use the scheduling user's permissions at execution. If access has been removed, the update returns to concept for review.
- Database locking and rollback use MySQL or MariaDB advisory locks and transactions. External side effects triggered by save hooks cannot be rolled back by the database transaction.

## Development

The plugin repository is located at `web/app/plugins/scheduled-content-changes` in the local Bedrock project. The Lando site is configured at `https://pagechanges.lndo.site/`. The project supplies PHP 8.5, Node 22, WP-CLI, and WordPress Coding Standards. Check the installed WordPress version before compatibility testing.

From the Bedrock project root, run:

```sh
lando phpcs --standard=WordPress --extensions=php web/app/plugins/scheduled-content-changes
lando node --check web/app/plugins/scheduled-content-changes/assets/editor.js
```

The editor script is maintained directly in `assets/editor.js` and uses WordPress-provided packages. There is no build step in this repository. For release checks, run WordPress Plugin Check and test the installable package on a supported WordPress version. Keep `readme.txt` as the WordPress.org directory readme.

See [Architecture](docs/ARCHITECTURE.md) for storage, scheduling, and the field extension point. See [AGENTS.md](AGENTS.md) for contributor guidance.
