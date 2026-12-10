# Contributor guidance

## Project

Scheduled Content Changes is a WordPress plugin for the block editor. It manages a single pending version of a published post or page. The plugin requires WordPress 7.2 and PHP 8.3. Preserve the native WordPress editing experience and use core components and Gutenberg icons.

## Working in this repository

- Keep changes focused and readable. Follow WordPress Coding Standards and the WordPress PHP and JavaScript inline documentation standards.
- Use the existing namespace, REST controller, field definitions, and editor state handling. Translate user-facing text with the `scheduled-content-changes` text domain.
- Preserve the live post while creating or editing a concept. Respect capabilities and field validation on every write.
- Changes to scheduling must account for stale versions, retries, concurrent requests, field conflicts, site timezones, WP-Cron, and post status transitions. See [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md).
- Keep `readme.txt` aligned with user-visible behavior and WordPress.org metadata. The SVG symbols in `assets/editor-icons.svg` come from the Gutenberg icon library and retain their upstream attribution.
- Do not include `.git`, development dependencies, or local site credentials in a release archive.

## Verification

From the enclosing Bedrock project root, use `lando phpcs --standard=WordPress --extensions=php web/app/plugins/scheduled-content-changes` and `lando node --check web/app/plugins/scheduled-content-changes/assets/editor.js`. There is no repository test runner or JavaScript build step.

For behavior changes, test the affected flow on published posts and pages in the block editor and verify the live post before and after application. For scheduling changes, also exercise conflicts, permissions, and a specific WP-Cron event on a development site. Use WordPress Plugin Check for release checks. Keep test data isolated and confirm the target site before running commands that write data.
