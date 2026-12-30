# Downloads HQ (`fcn_download`)

Provides a standalone **Downloads** catalog with cover cards, copyable shortcodes, a paginated listing template, version tracking, and Hub Sync integration.

- **Sources:** `includes/functions/custom/_downloads-hq.php`, `downloads.php`
- **Assets:** `assets/css/downloads-hq.css`, `assets/js/downloads-hq-admin.js` (plus reuses `assets/css/resource-card-admin.css`, `assets/js/resource-card-admin.js`, and `assets/js/hub-sync-admin.js` in wp-admin)
- **Settings wiring:** `includes/functions/settings/_register_settings.php`, `includes/functions/settings/_settings_page_general.php`, `includes/functions/settings/_settings_actions.php`, `includes/functions/_setup-admin.php`

## Custom Post Type & Permalinks

- **Post type:** `fcn_download` (registered on `init`, priority `0`).
- **Admin menu:** **Downloads** (`menu_position => 9`, `dashicons-download`).
- **Supports:** `title`, `author`, `editor`, `excerpt`, `thumbnail` (Featured Image is the cover image).
- **Taxonomies:** `category`, `post_tag`, `fcn_genre`.
- **Rewrite / Archive:** `rewrite => ['slug' => 'download', 'with_front' => false]` (`/download/<slug>/`), `has_archive => false` (avoids colliding with the `/downloads/` page).
- **Capabilities:** `capability_type => 'post'`, `map_meta_cap => true`.
- **REST & Search:** `public => true`, `show_in_rest => true`, `exclude_from_search => false`.
- **Rewrite flush:** Not called on `init`; upgrading the theme triggers Fictioneer's automatic `flush_rewrite_rules()` in `fictioneer_theme_setup()` (`includes/functions/_setup-theme.php`).

## Shortcode & Singular Card

- **Shortcode:** `[fictioneer_download id="123"]` (omitting `id` defaults to the current post ID).
- **Visibility checks:** Requires `get_post_type( $id ) === 'fcn_download'`, `publish` status unless `current_user_can( 'read_post', $id )`, and returns empty string if `post_password_required( $id )`.
- **Card contents:** Cover image (Featured Image), title (linked when embedded in another post), optional `version_code` badge, note, metadata grid (`author`, `edition`, `isbn`, `publisher`, `pub_date`, `language`, `length`, `format`, `file_size`), and download buttons (up to `10` rows via `FICTIONEER_DOWNLOAD_MAX_LINKS`).
- **Duplicate badge suppression:** Omits the format suffix on a download button when `strcasecmp( trim( $label ), trim( $format ) ) === 0`.
- **Auto-append:** Runs on `the_content` at priority `20` on singular `fcn_download` main-query loops; skips if the same post ID already rendered via shortcode in that request.
- **URL validation & links:** Reuses `fictioneer_resource_card_validate_url()` (`http`/`https` only) and adds `target="_blank" rel="noopener noreferrer"` when `new_tab` is enabled.

## `Downloads` Page Template & General Settings

- **Template:** `downloads.php` (`Template Name: Downloads`).
- **Option key:** `fictioneer_downloads_page` (default `-1`, sanitized via `Sanitizer_Admin::sanitize_page_id`), registered in `fictioneer-settings-general-group`, tracked in `FICTIONEER_PAGE_ASSIGNMENTS`, and synced to `fictioneer_downloads_page_link`.
- **Setup:** Assign an existing page under **Fictioneer → General → Page Assignments → Downloads page (Template: Downloads)**, or click **Create Default Pages** (`fictioneer_setup_default_pages()` creates a **Downloads** page using `downloads.php`).
- **Listing behavior:** `fictioneer_downloads_list()` hooks `fictioneer_downloads_after_content` (priority `30`), queries published `fcn_download` posts ordered by `date` `DESC`, handles both `paged` and `page` query vars (`Utils::get_global_page()`), and paginates with `fictioneer_paginate_links()` inside `<section class="downloads__list ..."><ul id="list-of-downloads" class="scroll-margin-top card-list">`.
- **Password protection:** If the `Downloads` page itself is password-protected, the query and listing are skipped and only the password form renders. If an individual `fcn_download` item is password-protected, its grid card shows only the linked title and `Password protected`.

## Meta Boxes, Version Tracking & List Columns

- **Meta box `fictioneer-download-details`** (normal): Cover Image hint, **Unique Sync ID** (`readonly` by default with **Allow editing Sync ID** and **Regenerate new ID on save** checkboxes), **Version Code** (default `1.0.0`, max 64 chars), 9 metadata fields, `note` textarea, and the `downloads` repeater (reuses `resource-card-admin.js` / `.css` and `wp.media`).
- **Meta box `fictioneer-download-shortcode`** (side, high): Displays post ID, readonly `[fictioneer_download id="<ID>"]` input, and **Copy Shortcode** button wired via `assets/js/downloads-hq-admin.js` (`navigator.clipboard.writeText()` with off-screen `.fcn-dl-copy-buffer` textarea fallback).
- **Meta keys:**
  - `fictioneer_download_data`: Array storing `sync_uid`, `version_code`, metadata fields, `note`, and validated `downloads`.
  - `_fcn_sync_uid` and `_fcn_version_code`: Indexed post meta mirrored on save and used by Hub Sync matching.
- **Duplicate warning:** Saving a post whose `(_fcn_sync_uid, _fcn_version_code)` matches another non-trashed `fcn_download` (case-insensitive version) keeps both posts safely and displays an `admin_notices` warning (`fcn_dl_dup_warn_{$user_id}` transient) listing the conflicting post IDs.
- **List table columns (`Downloads → All Downloads`):**
  - `Version` (`fictioneer_download_version`): `version_code` badge + shortened `sync_uid` sub-label (full UID in `title`).
  - `Shortcode` (`fictioneer_download_shortcode`): Selectable `[fictioneer_download id="<ID>"]` input + **Copy** button.

## Capability & `wp_slash()` Notes

- **Save capability check:** Because `fcn_download` uses `capability_type => 'post'`, `fictioneer_save_download_metabox()` calls `fictioneer_validate_save_action_user( $post_id, 'post' )` (with `current_user_can( 'edit_post', $post_id )` fallback) after checking nonce `fictioneer_download_nonce` (`fcn_download_{$post_id}`), `fictioneer_save_guard( $post_id )`, and `get_post_type( $post_id ) === 'fcn_download'`. Passing `'fcn_download'` would fail because WordPress does not map `*_fcn_downloads` capabilities.
- **`wp_slash()`:** Both `fictioneer_save_download_metabox()` and `fictioneer_downloads_hub_apply_item()` wrap `_fcn_sync_uid`, `_fcn_version_code`, and `fictioneer_download_data` writes in `wp_slash()` so WordPress's internal `wp_unslash()` inside `update_post_meta()` does not strip literal backslashes.
