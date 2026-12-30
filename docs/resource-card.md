# Book / Resource Card

Adds a standalone metadata and download-links card for blog posts and stories.

- **Source:** `includes/functions/custom/_resource-card.php`
- **Assets:** `assets/css/resource-card.css`, `assets/css/resource-card-admin.css`, `assets/js/resource-card-admin.js`
- **Loaded from:** `functions.php` via `require_once FICTIONEER_THEME_DIR . 'includes/functions/custom/_resource-card.php';`

## Supported Post Types & Meta Key

- Registered on `post` and `fcn_story` via meta box `fictioneer-resource-card` (**Book / Resource Card & Downloads**).
- Stored in a single post meta key: `fictioneer_resource_card`.
- When disabled or saved with no content, the meta key is deleted.

### Fields Stored in `fictioneer_resource_card`

| Key | Purpose |
| --- | --- |
| `enabled` | Master toggle (`bool`). Must be checked for the card to render. |
| `auto_append` | Appends the card below the post/story content automatically. |
| `include_story_ebook` | Shown on `fcn_story` only when `fictioneer_story_ebook_upload_one` points to an attachment. Resolves the file URL, extension badge, and human-readable file size (`size_format()`). |
| `heading` | Optional card title (plain text). |
| `author`, `edition`, `isbn`, `publisher`, `pub_date`, `language`, `length`, `format`, `file_size` | Optional metadata rows (plain text). |
| `note` | Optional short summary (textarea, rendered with `nl2br( esc_html() )`). |
| `downloads` | Repeater of up to `10` rows (`FICTIONEER_RESOURCE_CARD_MAX_DOWNLOADS`): `label`, `url`, `format`, `size`, `new_tab`. |

The admin repeater includes a WordPress Media picker button (`wp.media`) that fills empty label, format extension, and file size fields automatically.

## Shortcode & Auto-Append

- **Shortcode:** `[fictioneer_resource_card]` (uses current post ID) or `[fictioneer_resource_card id="123"]`.
- **Cross-post checks:** Only renders `post` and `fcn_story` items; non-`publish` posts require `current_user_can( 'read_post', $id )`; password-protected posts return an empty string.
- **Auto-append:** Hooked on `the_content` at priority `20` (after `do_shortcode()`). Runs only when `is_singular( ['post', 'fcn_story'] ) && in_the_loop() && is_main_query()`, skips password-protected posts, and skips if the same post ID already rendered a card in the current request (tracked per post ID in `fictioneer_resource_card_rendered_tracker()`).

## Styling & Dark/Light Mode

The frontend stylesheet (`fictioneer-resource-card`) depends on `fictioneer-application`, registers on `wp_enqueue_scripts` (priority `20`), and enqueues conditionally on singular posts/stories with an enabled card (plus as a fallback inside the renderer for cross-post shortcodes).

It uses only Fictioneer theme CSS variables so dark mode and `:root[data-mode=light]` update automatically:

- `--card-bg-color`, `--card-footer-bg-color`, `--card-frame-border-color`
- `--fg-400`, `--fg-500`, `--fg-600`, `--fg-700`
- `--primary-400`, `--primary-500`
- `--button-primary-background`, `--button-primary-background-hover`, `--button-primary-color`
- `--button-secondary-color`, `--button-secondary-border`
- `--layout-border-radius-large`, `--layout-border-radius-small`

## URL Validation & Security

All download URLs (and resolved `fictioneer_story_ebook_upload_one` URLs) pass through `fictioneer_resource_card_validate_url()`:

- Rejects non-strings, empty strings, null bytes (`\0`), and protocol-relative URLs starting with `//`.
- Sanitizes with `esc_url_raw( $url, ['http', 'https'] )` and enforces `wp_parse_url( ..., PHP_URL_SCHEME )` is strictly `http` or `https`.
- Story eBook attachment lookups also verify `get_post_type( $attachment_id ) === 'attachment'` and check `is_file()` / `is_readable()` before reading file size.
- External links with `new_tab` enabled output `target="_blank" rel="noopener noreferrer"`.
- Save handler verifies nonce `fictioneer_resource_card_nonce` (`fcn_resource_card_{$post_id}`), calls `fictioneer_save_guard( $post_id )`, enforces `post`/`fcn_story`, and checks `fictioneer_validate_save_action_user( $post_id, $post_type )` (with `current_user_can( 'edit_post', $post_id )` fallback).
