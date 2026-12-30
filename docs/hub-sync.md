# Hub Sync Engine & Library Sync

Shared JSON export and two-step verified import engine for **Downloads**, **Stories**, and **Chapters** (and future media hubs). Raw Gutendex/external API conversion intentionally stays outside the theme — prepare schema v1 JSON externally, then verify and import it here.

- **Shared engine:** `includes/functions/custom/_hub-sync.php`
- **Stories & Chapters modules:** `includes/functions/custom/_hub-sync-library.php`
- **Downloads module:** `includes/functions/custom/_downloads-hq.php`
- **Admin UI assets:** `assets/js/hub-sync-admin.js`, `assets/css/downloads-hq.css`

## Registered Modules & Submenu Paths

| Module Slug | Post Type | UID Prefix | Admin Submenu | Page URL |
| --- | --- | --- | --- | --- |
| `downloads` | `fcn_download` | `dl` | **Downloads → Import / Export** | `edit.php?post_type=fcn_download&page=fcn-downloads-sync` |
| `stories` | `fcn_story` | `st` | **Stories → Import / Export** | `edit.php?post_type=fcn_story&page=fcn-stories-sync` |
| `chapters` | `fcn_chapter` | `ch` | **Chapters → Import / Export** | `edit.php?post_type=fcn_chapter&page=fcn-chapters-sync` |

Every module uses `_fcn_sync_uid` and `_fcn_version_code` as its indexed match keys.

## Envelope, Limits & Hashing

- **Schema:** `FICTIONEER_HUB_SYNC_SCHEMA` = `'fictioneer-hub-export'`
- **Schema version:** `FICTIONEER_HUB_SYNC_SCHEMA_VERSION` = `1` (strict integer check)
- **Max payload size:** `FICTIONEER_HUB_SYNC_MAX_BYTES` = `2097152` bytes (2 MB)
- **Max items per import:** `FICTIONEER_HUB_SYNC_MAX_ITEMS` = `500`
- **JSON decode depth:** `32` (`json_decode( $raw_json, true, 32 )` + `json_last_error()` check)
- **Preview TTL:** `FICTIONEER_HUB_SYNC_PREVIEW_TTL` = `15 * MINUTE_IN_SECONDS`
- **`sync_uid` validation (`fictioneer_hub_sync_sanitize_uid()`):** Trims, strips control chars, and strictly requires `/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,79}$/` (accepts deterministic IDs like `pg-2701`, `pg-2701-ch-001`, and UUID4 IDs like `dl-<uuid4>`). Invalid values return `''`.
- **`version_code` normalization:** Trims, strips control chars, caps at 64 chars, defaults empty values to `'1.0.0'`. Compared case-insensitively.
- **Content hash (`fictioneer_hub_sync_compute_hash()`):** Recursive key-sorted SHA-256 over canonical item JSON, excluding local-only keys (`id`, `post_id`, `content_hash`, `exported_at`, `modified`, `created`, `status`). Taxonomy lists are sorted by `slug`.

## Export & Two-Step Verified Import Flow

1. **Export (`admin_post_fictioneer_hub_export`):**
   - Streams all non-trashed `publish`, `draft`, `pending`, and `private` posts as `fictioneer-<module>-YYYY-MM-DD.json` with `Content-Type: application/json; charset=utf-8`, `Content-Disposition: attachment`, `X-Content-Type-Options: nosniff`, and `nocache_headers()`.
   - Backfills missing `_fcn_sync_uid` / `_fcn_version_code` only when empty (never overwrites existing values).
2. **Step 1 — Upload / Verify (`admin_post_fictioneer_hub_import_preview`):**
   - Accepts a `.json` file upload (verified via `is_uploaded_file()` and `.json` extension) or pasted JSON (passed through `wp_unslash()`).
   - Strictly rejects wrong `schema`, `schema_version !== 1`, or mismatched `module`.
   - Classifies each row (duplicates inside the same JSON file are flagged `conflict`):
     - `create` (checked by default) — no existing match.
     - `new_version` (checked by default) — same `sync_uid`, different `version_code`; creates a new post keeping older versions.
     - `update` (unchecked by default — Safe mode) — unique `(sync_uid, version_code)` match with different `content_hash`; lists changed field names.
     - `unchanged` (unchecked, skipped) — unique match with identical `content_hash`.
     - `conflict` (unchecked, blocked) — duplicate `(sync_uid, version_code)` in upload, multiple existing posts with same `(sync_uid, version_code)`, matching normalized `title` + `version_code` with no UID match, or module `validate_row_callback` escalation (e.g., unresolved `story_sync_uid`).
     - `invalid` (unchecked, blocked) — missing required fields/title or non-object item.
   - Saves preview rows in user-scoped transient `fcn_hub_import_{$user_id}_{$token}` (15-min TTL).
3. **Step 2 — Review & Apply (`admin_post_fictioneer_hub_import_apply`):**
   - Deletes the preview transient immediately before applying to block double-submit/replay.
   - Applies only checked rows in `['create', 'new_version', 'update']`.
   - Newly created items default to **`draft`** (`publish` selectable).
   - Re-verifies target post type, UID, and version on `update` rows before saving.
   - Runs optional `after_apply_callback` once after the batch finishes.

## Security Guards

- All export, preview, apply, and submenu endpoints require `current_user_can( 'manage_options' )` plus dedicated nonces (`fcn_hub_export_<slug>`, `fcn_hub_import_preview_<slug>`, `fcn_hub_import_apply_<slug>`).
- **No remote image sideloading** (`download_url()` / `media_sideload_image()` are never called); cover images stay local-only.
- No `unserialize()`, no `eval()`, no arbitrary meta keys, and no inline CSS/JS.
- Text/HTML fields are sanitized (`sanitize_text_field()`, `sanitize_textarea_field()`, `wp_kses_post()`) and written with `wp_slash()`. Download/cross-link URLs are validated with `fictioneer_resource_card_validate_url()` (`http`/`https` only).

## Stories & Chapters Details (`_hub-sync-library.php`)

- **Admin UI:** Adds a **Sync ID & Version** side meta box (`fictioneer-library-sync`) and **Version** list column (`fictioneer_library_version`) on `fcn_story` and `fcn_chapter`. Meta box saves check nonce `fictioneer_library_sync_nonce`, `fictioneer_save_guard()`, exact post type, and `fictioneer_validate_save_action_user( $post_id, $post_type )` (`fcn_story` → `fcn_stories`, `fcn_chapter` → `fcn_chapters`). Duplicate `(_fcn_sync_uid, _fcn_version_code)` saves safely and shows an `admin_notices` warning (`fcn_lib_dup_warn_{$user_id}`).
- **Taxonomies (both modules):** `category`, `post_tag`, `fcn_fandom`, `fcn_character`, `fcn_genre`, `fcn_content_warning` (mapped via `term_exists()`, creating missing terms via `wp_insert_term()`).
- **Story `source_meta` (stored in `_fcn_hub_source_meta`):** `source`, `source_id`, `language`, `copyright`, `authors` (up to 25), `read_links`, `listen_links`, and `watch_links` (up to `20` links per list via `FICTIONEER_LIBRARY_MAX_SOURCE_LINKS`, normalized to `{ label, url }`).
- **Chapter `story_sync_uid` linking:** `fictioneer_chapters_hub_validate_row()` resolves `story_sync_uid` against non-trashed `fcn_story` posts (`publish`, `draft`, `pending`, `private`). Zero matches or multiple matches escalate the row to `conflict`. Export backfills `_fcn_sync_uid` on the parent story only if empty.
- **Chapter ordering (`_fcn_chapter_order`):** Optional non-negative integer (`0`, `1`, `2`, ...; blank/unset is `null`). `fictioneer_library_hub_stable_sort_chapters()` sorts ordered chapters ascending (preserving relative order on ties) and keeps unordered chapters last in existing order, saving `fictioneer_story_chapters` as an indexed array of string IDs.
- **Chapter rebuild & `transition_post_status` hook:**
  - `fictioneer_chapters_hub_after_apply()` detaches moved chapters via `fictioneer_remove_chapter_from_story()`, sets `fictioneer_chapter_story` and `fictioneer_set_chapter_story_parent()`, then calls `fictioneer_chapters_hub_rebuild_story()` once per affected story.
  - Because `Sanitizer_Admin::filter_valid_chapter_ids()` excludes `draft` chapters, `fictioneer_chapters_hub_transition_post_status()` hooks `transition_post_status` (priority `20`, `3` args) to insert and sort Hub-synced chapters (those with non-empty `_fcn_sync_uid` or `_fcn_chapter_order`) when transitioned to `publish` or `private` — covering full editor, Quick Edit, and Bulk Edit. A static re-entrancy guard (`fictioneer_chapters_hub_sync_in_progress()`) prevents duplicate rebuilds during batch imports, and full-editor `_fcn_chapter_order` edits made in the same save as publishing also trigger a re-sort inside `fictioneer_library_hub_save_metabox()`.
- **Cache invalidation helpers & keys:** `fictioneer_track_chapter_and_story_updates( $story_id )`, `delete_post_meta()` on `fictioneer_story_data_collection` and `fictioneer_story_chapter_index_html`, and `fictioneer_delete_cached_story_card( $story_id )` (persisted on `shutdown` by `fictioneer_save_story_card_cache()`).

## Minimal Verified JSON Examples

### `downloads`
```json
{
  "schema": "fictioneer-hub-export",
  "schema_version": 1,
  "module": "downloads",
  "exported_at": "2026-12-30T21:00:00Z",
  "item_count": 1,
  "items": [
    {
      "sync_uid": "dl-example-001",
      "version_code": "1.0.0",
      "title": "Sample Ebook",
      "excerpt": "Short summary.",
      "content": "<p>Description.</p>",
      "meta": {
        "author": "Author Name",
        "edition": "First Edition",
        "isbn": "",
        "publisher": "",
        "pub_date": "2026-12-30",
        "language": "en",
        "length": "",
        "format": "EPUB",
        "file_size": "1.2 MB",
        "note": ""
      },
      "downloads": [
        {
          "label": "Download EPUB",
          "url": "https://example.com/sample.epub",
          "format": "EPUB",
          "size": "1.2 MB",
          "new_tab": false
        }
      ],
      "taxonomies": {
        "category": [],
        "post_tag": [],
        "fcn_genre": []
      }
    }
  ]
}
```

### `stories`
```json
{
  "schema": "fictioneer-hub-export",
  "schema_version": 1,
  "module": "stories",
  "exported_at": "2026-12-30T21:00:00Z",
  "item_count": 1,
  "items": [
    {
      "sync_uid": "pg-2701",
      "version_code": "1.0.0",
      "title": "Moby-Dick; or, The Whale",
      "excerpt": "Voyage of the Pequod.",
      "content": "<p>Classic sea novel.</p>",
      "meta": {
        "status": "Completed",
        "rating": "Everyone",
        "short_description": "Call me Ishmael.",
        "copyright_notice": "Public Domain",
        "global_note": "",
        "password_note": ""
      },
      "source_meta": {
        "source": "gutenberg",
        "source_id": "2701",
        "language": "en",
        "copyright": "Public Domain",
        "authors": ["Herman Melville"],
        "read_links": [
          { "label": "Project Gutenberg", "url": "https://www.gutenberg.org/ebooks/2701" }
        ],
        "listen_links": [],
        "watch_links": []
      },
      "taxonomies": {
        "category": [],
        "post_tag": [],
        "fcn_fandom": [],
        "fcn_character": [],
        "fcn_genre": [{ "slug": "adventure", "name": "Adventure" }],
        "fcn_content_warning": []
      }
    }
  ]
}
```

### `chapters` (import matching `stories` item first)
```json
{
  "schema": "fictioneer-hub-export",
  "schema_version": 1,
  "module": "chapters",
  "exported_at": "2026-12-30T21:00:00Z",
  "item_count": 1,
  "items": [
    {
      "sync_uid": "pg-2701-ch-001",
      "story_sync_uid": "pg-2701",
      "chapter_order": 1,
      "version_code": "1.0.0",
      "title": "Chapter 1. Loomings",
      "excerpt": "Ishmael takes to the sea.",
      "content": "<p>Call me Ishmael.</p>",
      "meta": {
        "group": "Book One",
        "prefix": "Ch. 1",
        "short_title": "Loomings",
        "list_title": "Loomings",
        "icon": "",
        "text_icon": "1",
        "rating": "0",
        "warning": "",
        "warning_notes": "",
        "foreword": "",
        "afterword": "",
        "password_note": ""
      },
      "taxonomies": {
        "category": [],
        "post_tag": [],
        "fcn_fandom": [],
        "fcn_character": [],
        "fcn_genre": [],
        "fcn_content_warning": []
      }
    }
  ]
}
```

## Notes on Edge Cases

- **Allowed `meta.status` (`stories`):** `Ongoing`, `Completed`, `Oneshot`, `Hiatus`, `Canceled`.
- **Allowed `meta.rating`:** `Everyone`, `Teen`, `Mature`, `Adult` (chapters also use `'0'` for unset; note Fictioneer's editor save stores unset as `null`, while Hub Sync normalizes unset to `'0'` for hash parity).
- **Raw HTML parity:** Export reads raw `post_title` / `post_excerpt` / `post_content` while import runs sanitization (`wp_kses_post()` etc.), so an unmodified export containing stripped HTML classifies safely as `update` (unchecked).
- **Meta backfill on export:** `fictioneer_hub_sync_handle_export()` writes generated `sync_uid` and `'1.0.0'` without `wp_slash()` (safe because neither contains backslashes).
