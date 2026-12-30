<?php
/**
 * Shared Hub Sync Engine (Verified JSON Import / Export)
 *
 * Reusable module-based JSON export and two-step verified import engine
 * (Dry-Run Preview -> Apply Selected) for Downloads HQ and future
 * Audios, Videos, and Gallery HQs.
 *
 * @package WordPress
 * @subpackage Fictioneer
 * @since 5.35.5
 */

defined( 'ABSPATH' ) OR exit;

// =============================================================================
// CONSTANTS & MODULE REGISTRY
// =============================================================================

if ( ! defined( 'FICTIONEER_HUB_SYNC_SCHEMA' ) ) {
  define( 'FICTIONEER_HUB_SYNC_SCHEMA', 'fictioneer-hub-export' );
}

if ( ! defined( 'FICTIONEER_HUB_SYNC_SCHEMA_VERSION' ) ) {
  define( 'FICTIONEER_HUB_SYNC_SCHEMA_VERSION', 1 );
}

if ( ! defined( 'FICTIONEER_HUB_SYNC_MAX_BYTES' ) ) {
  define( 'FICTIONEER_HUB_SYNC_MAX_BYTES', 2097152 ); // 2 MB
}

if ( ! defined( 'FICTIONEER_HUB_SYNC_MAX_ITEMS' ) ) {
  define( 'FICTIONEER_HUB_SYNC_MAX_ITEMS', 500 );
}

if ( ! defined( 'FICTIONEER_HUB_SYNC_PREVIEW_TTL' ) ) {
  define( 'FICTIONEER_HUB_SYNC_PREVIEW_TTL', 15 * MINUTE_IN_SECONDS );
}

/**
 * Internal module registry store.
 *
 * @param string|null $slug    Module slug.
 * @param array|null  $config  Optional config to register.
 *
 * @return array Full registry array.
 */

function fictioneer_hub_sync_store( $slug = null, $config = null ) : array {
  static $modules = [];

  if ( is_string( $slug ) && $slug !== '' && is_array( $config ) ) {
    $modules[ $slug ] = $config;
  }

  return $modules;
}

/**
 * Register a Hub Sync module (e.g., `downloads`, `audios`, `videos`, `gallery`).
 *
 * @param string $slug    Unique module slug.
 * @param array  $config  Module configuration array.
 *
 * @return bool True on success, false if required keys are missing.
 */

function fictioneer_hub_sync_register_module( $slug, array $config ) : bool {
  $slug = sanitize_key( (string) $slug );

  if ( $slug === '' ) {
    return false;
  }

  $defaults = array(
    'slug' => $slug,
    'post_type' => '',
    'menu_parent' => '',
    'label' => ucfirst( $slug ),
    'meta_key' => '',
    'uid_meta' => '_fcn_sync_uid',
    'version_meta' => '_fcn_version_code',
    'uid_prefix' => substr( $slug, 0, 4 ),
    'taxonomies' => [],
    'sanitize_callback' => null,
    'export_callback' => null,
    'apply_callback' => null,
    'hash_callback' => null,
    'validate_row_callback' => null,
    'after_apply_callback' => null
  );

  $merged = array_merge( $defaults, array_intersect_key( $config, $defaults ) );
  $merged['slug'] = $slug;

  if (
    ! is_string( $merged['post_type'] ) ||
    $merged['post_type'] === '' ||
    ! is_callable( $merged['sanitize_callback'] ) ||
    ! is_callable( $merged['export_callback'] ) ||
    ! is_callable( $merged['apply_callback'] )
  ) {
    return false;
  }

  fictioneer_hub_sync_store( $slug, $merged );

  return true;
}

/**
 * Retrieve a registered Hub Sync module by slug.
 *
 * @param string $slug  Module slug.
 *
 * @return array|null Module configuration or null if not registered.
 */

function fictioneer_hub_sync_get_module( $slug ) {
  $slug = sanitize_key( (string) $slug );
  $modules = fictioneer_hub_sync_store();

  return $modules[ $slug ] ?? null;
}

/**
 * Return all registered Hub Sync modules.
 *
 * @return array Map of slug => module config.
 */

function fictioneer_hub_sync_get_modules() : array {
  return fictioneer_hub_sync_store();
}

// =============================================================================
// NORMALIZATION & HASH HELPERS
// =============================================================================

/**
 * Generate a unique sync identifier with a module prefix.
 *
 * @param string $prefix  Short prefix (e.g., `dl`, `au`, `vd`).
 *
 * @return string Generated UID (e.g., `dl-<uuid4>`).
 */

function fictioneer_hub_sync_generate_uid( $prefix = 'hub' ) : string {
  $prefix = strtolower( (string) preg_replace( '/[^a-zA-Z0-9_-]/', '', (string) $prefix ) );

  if ( $prefix === '' ) {
    $prefix = 'hub';
  }

  $uuid = function_exists( 'wp_generate_uuid4' )
    ? wp_generate_uuid4()
    : bin2hex( random_bytes( 16 ) );

  return "{$prefix}-{$uuid}";
}

/**
 * Validate and normalize a user- or import-supplied sync UID.
 *
 * Accepts deterministic IDs (e.g., `pg-2701`, `pg-2701-ch-001`) and UUID-based
 * IDs (e.g., `dl-<uuid4>`), enforcing `^[a-zA-Z0-9][a-zA-Z0-9_-]{0,79}$`.
 *
 * @param mixed $raw  Raw UID value.
 *
 * @return string Valid UID or empty string if invalid.
 */

function fictioneer_hub_sync_sanitize_uid( $raw ) : string {
  if ( ! is_string( $raw ) && ! is_numeric( $raw ) ) {
    return '';
  }

  $uid = trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/u', '', (string) $raw ) );

  if ( $uid === '' || preg_match( '/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,79}$/', $uid ) !== 1 ) {
    return '';
  }

  return $uid;
}

/**
 * Normalize a version code (trims, strips control chars, caps at 64 chars, defaults to `1.0.0`).
 *
 * @param mixed $raw  Raw version string.
 *
 * @return string Normalized version code.
 */

function fictioneer_hub_sync_normalize_version( $raw ) : string {
  if ( ! is_string( $raw ) && ! is_numeric( $raw ) ) {
    return '1.0.0';
  }

  $version = (string) preg_replace( '/[\x00-\x1F\x7F]+/u', '', (string) $raw );
  $version = trim( $version );

  if ( $version === '' ) {
    return '1.0.0';
  }

  if ( function_exists( 'mb_substr' ) ) {
    $version = mb_substr( $version, 0, 64, 'UTF-8' );
  } else {
    $version = substr( $version, 0, 64 );
  }

  return $version !== '' ? $version : '1.0.0';
}

/**
 * Return a case-insensitive comparison key for a version code.
 *
 * @param mixed $raw  Raw version code.
 *
 * @return string Lowercased normalized version key.
 */

function fictioneer_hub_sync_version_compare_key( $raw ) : string {
  $normalized = fictioneer_hub_sync_normalize_version( $raw );

  return function_exists( 'mb_strtolower' )
    ? mb_strtolower( $normalized, 'UTF-8' )
    : strtolower( $normalized );
}

/**
 * Return a case-insensitive normalized title key for duplicate detection.
 *
 * @param mixed $raw  Raw title string.
 *
 * @return string Lowercased whitespace-collapsed title.
 */

function fictioneer_hub_sync_title_compare_key( $raw ) : string {
  $title = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) $raw ) ) );

  return function_exists( 'mb_strtolower' )
    ? mb_strtolower( $title, 'UTF-8' )
    : strtolower( $title );
}

/**
 * Recursively sort associative array keys for deterministic hashing.
 *
 * @param mixed $value  Value to canonicalize.
 *
 * @return mixed Canonicalized value.
 */

function fictioneer_hub_sync_canonicalize( $value ) {
  if ( ! is_array( $value ) ) {
    return $value;
  }

  $is_list = array_keys( $value ) === range( 0, count( $value ) - 1 );

  if ( $is_list ) {
    return array_map( 'fictioneer_hub_sync_canonicalize', $value );
  }

  ksort( $value );

  foreach ( $value as $key => $item ) {
    $value[ $key ] = fictioneer_hub_sync_canonicalize( $item );
  }

  return $value;
}

/**
 * Compute deterministic SHA-256 content hash over canonical item data.
 *
 * Excludes local-only fields (`id`, `post_id`, `content_hash`, `exported_at`, `modified`, `created`, `status`).
 *
 * @param array $canonical_item  Canonical item array.
 *
 * @return string Hex SHA-256 hash.
 */

function fictioneer_hub_sync_compute_hash( array $canonical_item ) : string {
  $excluded = ['id', 'post_id', 'content_hash', 'exported_at', 'modified', 'created', 'status'];

  foreach ( $excluded as $key ) {
    unset( $canonical_item[ $key ] );
  }

  if ( isset( $canonical_item['taxonomies'] ) && is_array( $canonical_item['taxonomies'] ) ) {
    foreach ( $canonical_item['taxonomies'] as $tax => $terms ) {
      if ( is_array( $terms ) ) {
        usort(
          $terms,
          function( $a, $b ) {
            $ak = is_array( $a ) ? (string) ( $a['slug'] ?? $a['name'] ?? '' ) : (string) $a;
            $bk = is_array( $b ) ? (string) ( $b['slug'] ?? $b['name'] ?? '' ) : (string) $b;
            return strcmp( $ak, $bk );
          }
        );
        $canonical_item['taxonomies'][ $tax ] = array_values( $terms );
      }
    }
  }

  $canonical = fictioneer_hub_sync_canonicalize( $canonical_item );
  $encoded = wp_json_encode( $canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

  return hash( 'sha256', is_string( $encoded ) ? $encoded : '' );
}

/**
 * Compute changed top-level/meta field names between two canonical items.
 *
 * @param array $existing  Existing canonical item.
 * @param array $incoming  Incoming canonical item.
 *
 * @return array List of changed field labels.
 */

function fictioneer_hub_sync_diff_fields( array $existing, array $incoming ) : array {
  $changed = [];
  $simple_keys = ['title', 'excerpt', 'content', 'sync_uid', 'version_code', 'story_sync_uid', 'chapter_order', 'downloads', 'source_meta', 'taxonomies'];

  foreach ( $simple_keys as $key ) {
    $ev = fictioneer_hub_sync_canonicalize( $existing[ $key ] ?? null );
    $iv = fictioneer_hub_sync_canonicalize( $incoming[ $key ] ?? null );

    if ( wp_json_encode( $ev ) !== wp_json_encode( $iv ) ) {
      $changed[] = $key;
    }
  }

  $existing_meta = is_array( $existing['meta'] ?? null ) ? $existing['meta'] : [];
  $incoming_meta = is_array( $incoming['meta'] ?? null ) ? $incoming['meta'] : [];
  $meta_keys = array_unique( array_merge( array_keys( $existing_meta ), array_keys( $incoming_meta ) ) );

  foreach ( $meta_keys as $mkey ) {
    if ( ( $existing_meta[ $mkey ] ?? '' ) !== ( $incoming_meta[ $mkey ] ?? '' ) ) {
      $changed[] = "meta.{$mkey}";
    }
  }

  return $changed;
}

/**
 * Find non-trashed posts matching `(uid_meta, version_meta)` or `(title, version_meta)`.
 *
 * @param array  $module           Module configuration.
 * @param string $uid              Sync UID.
 * @param string $version_code     Version code.
 * @param string $title            Post title (for fallback duplicate check).
 * @param int    $exclude_post_id  Optional post ID to exclude.
 *
 * @return array { by_uid: int[], by_uid_version: int[], by_title_version: int[] }
 */

function fictioneer_hub_sync_find_matches( array $module, $uid, $version_code, $title = '', $exclude_post_id = 0 ) : array {
  global $wpdb;

  $result = array(
    'by_uid' => [],
    'by_uid_version' => [],
    'by_title_version' => []
  );

  $post_type = (string) $module['post_type'];
  $uid_meta = (string) $module['uid_meta'];
  $version_meta = (string) $module['version_meta'];
  $version_key = fictioneer_hub_sync_version_compare_key( $version_code );
  $exclude_post_id = absint( $exclude_post_id );

  if ( $uid !== '' ) {
    $uid_posts = get_posts(
      array(
        'post_type' => $post_type,
        'post_status' => ['publish', 'draft', 'pending', 'private'],
        'posts_per_page' => -1,
        'fields' => 'ids',
        'exclude' => $exclude_post_id > 0 ? [ $exclude_post_id ] : [],
        'no_found_rows' => true,
        'meta_query' => array(
          array(
            'key' => $uid_meta,
            'value' => $uid,
            'compare' => '='
          )
        )
      )
    );

    foreach ( $uid_posts as $pid ) {
      $pid = absint( $pid );
      $result['by_uid'][] = $pid;
      $existing_version = get_post_meta( $pid, $version_meta, true );

      if ( fictioneer_hub_sync_version_compare_key( $existing_version ) === $version_key ) {
        $result['by_uid_version'][] = $pid;
      }
    }
  }

  if ( empty( $result['by_uid'] ) && trim( (string) $title ) !== '' ) {
    $sql = $wpdb->prepare(
      "SELECT ID FROM {$wpdb->posts}
       WHERE post_type = %s
         AND post_status IN ('publish','draft','pending','private')
         AND LOWER(TRIM(post_title)) = LOWER(TRIM(%s))
         AND ID != %d",
      $post_type,
      (string) $title,
      $exclude_post_id
    );

    $title_ids = $wpdb->get_col( $sql );

    if ( is_array( $title_ids ) ) {
      foreach ( $title_ids as $pid ) {
        $pid = absint( $pid );
        $existing_version = get_post_meta( $pid, $version_meta, true );

        if ( fictioneer_hub_sync_version_compare_key( $existing_version ) === $version_key ) {
          $result['by_title_version'][] = $pid;
        }
      }
    }
  }

  return $result;
}

/**
 * Compute item content hash using module's optional callback or shared default.
 *
 * @param array $module  Module configuration.
 * @param array $item    Canonical item array.
 *
 * @return string SHA-256 hash.
 */

function fictioneer_hub_sync_hash_item( array $module, array $item ) : string {
  if ( is_callable( $module['hash_callback'] ) ) {
    return (string) call_user_func( $module['hash_callback'], $item );
  }

  return fictioneer_hub_sync_compute_hash( $item );
}

/**
 * Build the admin submenu URL for a module's Import / Export page.
 *
 * @param array $module  Module configuration.
 * @param array $args    Optional query args.
 *
 * @return string Admin URL.
 */

function fictioneer_hub_sync_page_url( array $module, array $args = [] ) : string {
  $base = add_query_arg(
    array(
      'post_type' => $module['post_type'],
      'page' => 'fcn-' . $module['slug'] . '-sync'
    ),
    admin_url( 'edit.php' )
  );

  return ! empty( $args ) ? add_query_arg( $args, $base ) : $base;
}

/**
 * Store a short-lived admin flash notice for the current user and module.
 *
 * @param string $slug     Module slug.
 * @param string $type     Notice type (`error`, `warning`, `success`, `info`).
 * @param string $message  Plain-text notice message.
 */

function fictioneer_hub_sync_set_notice( $slug, $type, $message ) {
  $user_id = get_current_user_id();
  set_transient(
    "fcn_hub_notice_{$user_id}_{$slug}",
    array(
      'type' => sanitize_key( (string) $type ),
      'message' => (string) $message
    ),
    5 * MINUTE_IN_SECONDS
  );
}

// =============================================================================
// EXPORT HANDLER
// =============================================================================

/**
 * Stream module items as a downloadable schema v1 JSON file.
 */

function fictioneer_hub_sync_handle_export() {
  if ( ! current_user_can( 'manage_options' ) ) {
    wp_die( esc_html__( 'You do not have permission to export Hub data.', 'fictioneer' ), 403 );
  }

  $slug = isset( $_GET['module'] ) ? sanitize_key( wp_unslash( $_GET['module'] ) ) : '';
  $module = fictioneer_hub_sync_get_module( $slug );

  if ( ! $module ) {
    wp_die( esc_html__( 'Unknown Hub Sync module.', 'fictioneer' ), 400 );
  }

  $nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';

  if ( ! wp_verify_nonce( $nonce, "fcn_hub_export_{$slug}" ) ) {
    wp_die( esc_html__( 'Invalid or expired security token.', 'fictioneer' ), 403 );
  }

  $posts = get_posts(
    array(
      'post_type' => $module['post_type'],
      'post_status' => ['publish', 'draft', 'pending', 'private'],
      'posts_per_page' => -1,
      'orderby' => 'ID',
      'order' => 'ASC',
      'no_found_rows' => true
    )
  );

  $items = [];

  foreach ( $posts as $post ) {
    if ( ! ( $post instanceof WP_Post ) ) {
      continue;
    }

    // Backfill missing sync_uid / version_code only if empty (never overwrite)
    $uid = fictioneer_hub_sync_sanitize_uid( get_post_meta( $post->ID, $module['uid_meta'], true ) );

    if ( $uid === '' ) {
      $uid = fictioneer_hub_sync_generate_uid( $module['uid_prefix'] );
      update_post_meta( $post->ID, $module['uid_meta'], $uid );
    }

    $raw_version = get_post_meta( $post->ID, $module['version_meta'], true );
    $version = fictioneer_hub_sync_normalize_version( $raw_version );

    if ( ! is_string( $raw_version ) || trim( $raw_version ) === '' ) {
      update_post_meta( $post->ID, $module['version_meta'], $version );
    }

    $item = call_user_func( $module['export_callback'], $post, $module );

    if ( ! is_array( $item ) ) {
      continue;
    }

    $item['content_hash'] = fictioneer_hub_sync_hash_item( $module, $item );
    $items[] = $item;
  }

  $envelope = array(
    'schema' => FICTIONEER_HUB_SYNC_SCHEMA,
    'schema_version' => FICTIONEER_HUB_SYNC_SCHEMA_VERSION,
    'module' => $slug,
    'exported_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
    'item_count' => count( $items ),
    'items' => $items
  );

  while ( ob_get_level() > 0 ) {
    ob_end_clean();
  }

  $filename = 'fictioneer-' . sanitize_file_name( $slug ) . '-' . gmdate( 'Y-m-d' ) . '.json';

  nocache_headers();
  header( 'Content-Type: application/json; charset=utf-8' );
  header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
  header( 'X-Content-Type-Options: nosniff' );

  echo wp_json_encode( $envelope, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
  exit;
}
add_action( 'admin_post_fictioneer_hub_export', 'fictioneer_hub_sync_handle_export' );

// =============================================================================
// TWO-STEP IMPORT: STEP A (PREVIEW) & STEP B (APPLY)
// =============================================================================

/**
 * Handle Step A: Upload or pasted JSON verification & dry-run preview generation.
 */

function fictioneer_hub_sync_handle_import_preview() {
  if ( ! current_user_can( 'manage_options' ) ) {
    wp_die( esc_html__( 'You do not have permission to import Hub data.', 'fictioneer' ), 403 );
  }

  $slug = isset( $_POST['module'] ) ? sanitize_key( wp_unslash( $_POST['module'] ) ) : '';
  $module = fictioneer_hub_sync_get_module( $slug );

  if ( ! $module ) {
    wp_die( esc_html__( 'Unknown Hub Sync module.', 'fictioneer' ), 400 );
  }

  $nonce = isset( $_POST['fictioneer_hub_import_nonce'] )
    ? sanitize_text_field( wp_unslash( $_POST['fictioneer_hub_import_nonce'] ) )
    : '';

  if ( ! wp_verify_nonce( $nonce, "fcn_hub_import_preview_{$slug}" ) ) {
    wp_die( esc_html__( 'Invalid or expired security token.', 'fictioneer' ), 403 );
  }

  $raw_json = '';

  if (
    isset( $_FILES['hub_import_file'] ) &&
    is_array( $_FILES['hub_import_file'] ) &&
    isset( $_FILES['hub_import_file']['error'] ) &&
    (int) $_FILES['hub_import_file']['error'] !== UPLOAD_ERR_NO_FILE
  ) {
    $file = $_FILES['hub_import_file'];

    if ( (int) $file['error'] !== UPLOAD_ERR_OK ) {
      fictioneer_hub_sync_set_notice( $slug, 'error', __( 'File upload failed. Please try again.', 'fictioneer' ) );
      wp_safe_redirect( fictioneer_hub_sync_page_url( $module ) );
      exit;
    }

    $size = isset( $file['size'] ) ? (int) $file['size'] : 0;

    if ( $size < 1 || $size > FICTIONEER_HUB_SYNC_MAX_BYTES ) {
      fictioneer_hub_sync_set_notice( $slug, 'error', __( 'JSON file must be non-empty and no larger than 2 MB.', 'fictioneer' ) );
      wp_safe_redirect( fictioneer_hub_sync_page_url( $module ) );
      exit;
    }

    $ext = strtolower( (string) pathinfo( (string) ( $file['name'] ?? '' ), PATHINFO_EXTENSION ) );

    if ( $ext !== 'json' ) {
      fictioneer_hub_sync_set_notice( $slug, 'error', __( 'Only .json files are accepted.', 'fictioneer' ) );
      wp_safe_redirect( fictioneer_hub_sync_page_url( $module ) );
      exit;
    }

    $tmp = (string) ( $file['tmp_name'] ?? '' );

    if ( $tmp === '' || ! is_uploaded_file( $tmp ) ) {
      fictioneer_hub_sync_set_notice( $slug, 'error', __( 'Invalid uploaded file.', 'fictioneer' ) );
      wp_safe_redirect( fictioneer_hub_sync_page_url( $module ) );
      exit;
    }

    $contents = file_get_contents( $tmp );
    $raw_json = is_string( $contents ) ? $contents : '';
  } elseif ( isset( $_POST['hub_import_json'] ) && is_string( $_POST['hub_import_json'] ) ) {
    $raw_json = trim( (string) wp_unslash( $_POST['hub_import_json'] ) );
  }

  if ( $raw_json === '' ) {
    fictioneer_hub_sync_set_notice( $slug, 'error', __( 'Provide a JSON file or paste JSON content to verify.', 'fictioneer' ) );
    wp_safe_redirect( fictioneer_hub_sync_page_url( $module ) );
    exit;
  }

  if ( strlen( $raw_json ) > FICTIONEER_HUB_SYNC_MAX_BYTES ) {
    fictioneer_hub_sync_set_notice( $slug, 'error', __( 'JSON payload exceeds the 2 MB limit.', 'fictioneer' ) );
    wp_safe_redirect( fictioneer_hub_sync_page_url( $module ) );
    exit;
  }

  $decoded = json_decode( $raw_json, true, 32 );

  if ( json_last_error() !== JSON_ERROR_NONE || ! is_array( $decoded ) ) {
    fictioneer_hub_sync_set_notice( $slug, 'error', __( 'Invalid JSON syntax or nesting depth exceeded.', 'fictioneer' ) );
    wp_safe_redirect( fictioneer_hub_sync_page_url( $module ) );
    exit;
  }

  // Strictly validate schema envelope
  if ( ( $decoded['schema'] ?? '' ) !== FICTIONEER_HUB_SYNC_SCHEMA ) {
    fictioneer_hub_sync_set_notice( $slug, 'error', __( 'Invalid export schema identifier.', 'fictioneer' ) );
    wp_safe_redirect( fictioneer_hub_sync_page_url( $module ) );
    exit;
  }

  if ( ( $decoded['schema_version'] ?? null ) !== FICTIONEER_HUB_SYNC_SCHEMA_VERSION ) {
    fictioneer_hub_sync_set_notice( $slug, 'error', __( 'Unsupported schema version. Expected version 1.', 'fictioneer' ) );
    wp_safe_redirect( fictioneer_hub_sync_page_url( $module ) );
    exit;
  }

  if ( ( $decoded['module'] ?? '' ) !== $slug ) {
    fictioneer_hub_sync_set_notice(
      $slug,
      'error',
      sprintf( __( 'Module mismatch: expected "%s".', 'fictioneer' ), $slug )
    );
    wp_safe_redirect( fictioneer_hub_sync_page_url( $module ) );
    exit;
  }

  if ( ! isset( $decoded['items'] ) || ! is_array( $decoded['items'] ) ) {
    fictioneer_hub_sync_set_notice( $slug, 'error', __( 'JSON envelope is missing a valid "items" array.', 'fictioneer' ) );
    wp_safe_redirect( fictioneer_hub_sync_page_url( $module ) );
    exit;
  }

  if ( count( $decoded['items'] ) > FICTIONEER_HUB_SYNC_MAX_ITEMS ) {
    fictioneer_hub_sync_set_notice(
      $slug,
      'error',
      sprintf( __( 'Too many items (%d). Maximum allowed per import is %d.', 'fictioneer' ), count( $decoded['items'] ), FICTIONEER_HUB_SYNC_MAX_ITEMS )
    );
    wp_safe_redirect( fictioneer_hub_sync_page_url( $module ) );
    exit;
  }

  // First pass: sanitize and count (sync_uid, version_code) duplicates inside payload
  $sanitized_items = [];
  $pair_counts = [];

  foreach ( array_values( $decoded['items'] ) as $index => $raw_item ) {
    if ( ! is_array( $raw_item ) ) {
      $sanitized_items[ $index ] = array( 'valid' => false, 'reason' => __( 'Item must be a JSON object.', 'fictioneer' ) );
      continue;
    }

    $sanitized = call_user_func( $module['sanitize_callback'], $raw_item, $module );

    if ( ! is_array( $sanitized ) || empty( $sanitized['title'] ) ) {
      $sanitized_items[ $index ] = array(
        'valid' => false,
        'item' => is_array( $sanitized ) ? $sanitized : [],
        'reason' => __( 'Item is missing a valid title or required fields.', 'fictioneer' )
      );
      continue;
    }

    $uid = fictioneer_hub_sync_sanitize_uid( $sanitized['sync_uid'] ?? '' );
    $version = fictioneer_hub_sync_normalize_version( $sanitized['version_code'] ?? '' );
    $sanitized['sync_uid'] = $uid;
    $sanitized['version_code'] = $version;

    if ( $uid !== '' ) {
      $pair_key = $uid . '|' . fictioneer_hub_sync_version_compare_key( $version );
      $pair_counts[ $pair_key ] = ( $pair_counts[ $pair_key ] ?? 0 ) + 1;
    }

    $sanitized_items[ $index ] = array(
      'valid' => true,
      'item' => $sanitized,
      'reason' => ''
    );
  }

  // Second pass: classify each row against DB & intra-file duplicates
  $rows = [];
  $counts = array(
    'create' => 0,
    'new_version' => 0,
    'update' => 0,
    'unchanged' => 0,
    'conflict' => 0,
    'invalid' => 0
  );

  foreach ( $sanitized_items as $index => $entry ) {
    if ( empty( $entry['valid'] ) ) {
      $item = is_array( $entry['item'] ?? null ) ? $entry['item'] : [];
      $rows[] = array(
        'index' => $index,
        'status' => 'invalid',
        'checked' => false,
        'target_post_id' => 0,
        'title' => (string) ( $item['title'] ?? '' ),
        'sync_uid' => (string) ( $item['sync_uid'] ?? '' ),
        'version_code' => (string) ( $item['version_code'] ?? '' ),
        'diff_summary' => (string) $entry['reason'],
        'item' => []
      );
      $counts['invalid']++;
      continue;
    }

    $item = $entry['item'];
    $uid = $item['sync_uid'];
    $version = $item['version_code'];
    $title = (string) $item['title'];
    $incoming_hash = fictioneer_hub_sync_hash_item( $module, $item );
    $item['content_hash'] = $incoming_hash;

    $row_status = 'create';
    $checked = true;
    $target_post_id = 0;
    $diff_summary = __( 'New item', 'fictioneer' );

    $matches = array(
      'by_uid' => [],
      'by_uid_version' => [],
      'by_title_version' => []
    );

    $pair_key = $uid !== '' ? ( $uid . '|' . fictioneer_hub_sync_version_compare_key( $version ) ) : '';

    if ( $pair_key !== '' && ( $pair_counts[ $pair_key ] ?? 0 ) > 1 ) {
      $row_status = 'conflict';
      $checked = false;
      $diff_summary = __( 'Duplicate sync_uid + version_code in uploaded JSON', 'fictioneer' );
    } else {
      $matches = fictioneer_hub_sync_find_matches( $module, $uid, $version, $title );

      if ( count( $matches['by_uid_version'] ) > 1 ) {
        $row_status = 'conflict';
        $checked = false;
        $diff_summary = sprintf(
          __( 'Multiple existing posts (%s) share this ID + Version', 'fictioneer' ),
          implode( ', ', $matches['by_uid_version'] )
        );
      } elseif ( count( $matches['by_uid_version'] ) === 1 ) {
        $target_post_id = $matches['by_uid_version'][0];
        $existing_post = get_post( $target_post_id );

        if ( $existing_post instanceof WP_Post ) {
          $existing_item = call_user_func( $module['export_callback'], $existing_post, $module );
          $existing_hash = is_array( $existing_item ) ? fictioneer_hub_sync_hash_item( $module, $existing_item ) : '';

          if ( $existing_hash !== '' && hash_equals( $existing_hash, $incoming_hash ) ) {
            $row_status = 'unchanged';
            $checked = false;
            $diff_summary = sprintf( __( 'Identical to post #%d', 'fictioneer' ), $target_post_id );
          } else {
            $changed_fields = is_array( $existing_item ) ? fictioneer_hub_sync_diff_fields( $existing_item, $item ) : [];
            $row_status = 'update';
            $checked = false; // Safe mode: unchecked by default
            $diff_summary = ! empty( $changed_fields )
              ? sprintf( __( 'Post #%1$d changed: %2$s', 'fictioneer' ), $target_post_id, implode( ', ', $changed_fields ) )
              : sprintf( __( 'Differs from post #%d', 'fictioneer' ), $target_post_id );
          }
        }
      } elseif ( ! empty( $matches['by_uid'] ) ) {
        $row_status = 'new_version';
        $checked = true;
        $diff_summary = sprintf(
          __( 'New version of existing ID (posts: %s)', 'fictioneer' ),
          implode( ', ', array_slice( $matches['by_uid'], 0, 5 ) )
        );
      } elseif ( ! empty( $matches['by_title_version'] ) ) {
        $row_status = 'conflict';
        $checked = false;
        $diff_summary = sprintf(
          __( 'Same title + version as post #%s (possible duplicate)', 'fictioneer' ),
          implode( ', ', array_slice( $matches['by_title_version'], 0, 5 ) )
        );
      }
    }

    $row_preview = array(
      'index' => $index,
      'status' => $row_status,
      'checked' => $checked,
      'target_post_id' => $target_post_id,
      'title' => $title,
      'sync_uid' => $uid,
      'version_code' => $version,
      'diff_summary' => $diff_summary,
      'resolved' => [],
      'item' => $item
    );

    if ( is_callable( $module['validate_row_callback'] ) ) {
      $validation = call_user_func(
        $module['validate_row_callback'],
        $row_preview,
        $item,
        $matches,
        array(
          'module' => $module,
          'slug' => $slug,
          'index' => $index,
          'pair_count' => $pair_key !== '' ? ( $pair_counts[ $pair_key ] ?? 0 ) : 0
        )
      );

      if ( is_array( $validation ) ) {
        $val_status = isset( $validation['status'] ) ? (string) $validation['status'] : '';
        $val_reason = isset( $validation['reason'] ) && is_string( $validation['reason'] ) ? trim( $validation['reason'] ) : '';

        // Allow callback to escalate to conflict/invalid (never downgrade an existing conflict/invalid)
        if (
          in_array( $val_status, ['conflict', 'invalid'], true ) &&
          ! in_array( $row_preview['status'], ['conflict', 'invalid'], true )
        ) {
          $row_preview['status'] = $val_status;
          $row_preview['checked'] = false;

          if ( $val_reason !== '' ) {
            $row_preview['diff_summary'] = $val_reason;
          }
        } elseif ( $val_reason !== '' ) {
          $row_preview['diff_summary'] = $row_preview['diff_summary'] . ' — ' . $val_reason;
        }

        if ( isset( $validation['resolved'] ) && is_array( $validation['resolved'] ) ) {
          $row_preview['resolved'] = $validation['resolved'];
        }
      }
    }

    $rows[] = $row_preview;
    $counts[ $row_preview['status'] ]++;
  }

  $user_id = get_current_user_id();
  $token = bin2hex( random_bytes( 16 ) );

  set_transient(
    "fcn_hub_import_{$user_id}_{$token}",
    array(
      'user_id' => $user_id,
      'module' => $slug,
      'created_at' => time(),
      'counts' => $counts,
      'rows' => $rows
    ),
    FICTIONEER_HUB_SYNC_PREVIEW_TTL
  );

  wp_safe_redirect( fictioneer_hub_sync_page_url( $module, array( 'fcn_hub_preview' => $token ) ) );
  exit;
}
add_action( 'admin_post_fictioneer_hub_import_preview', 'fictioneer_hub_sync_handle_import_preview' );

/**
 * Handle Step B: Apply selected verified preview rows.
 */

function fictioneer_hub_sync_handle_import_apply() {
  if ( ! current_user_can( 'manage_options' ) ) {
    wp_die( esc_html__( 'You do not have permission to import Hub data.', 'fictioneer' ), 403 );
  }

  $slug = isset( $_POST['module'] ) ? sanitize_key( wp_unslash( $_POST['module'] ) ) : '';
  $module = fictioneer_hub_sync_get_module( $slug );

  if ( ! $module ) {
    wp_die( esc_html__( 'Unknown Hub Sync module.', 'fictioneer' ), 400 );
  }

  $nonce = isset( $_POST['fictioneer_hub_apply_nonce'] )
    ? sanitize_text_field( wp_unslash( $_POST['fictioneer_hub_apply_nonce'] ) )
    : '';

  if ( ! wp_verify_nonce( $nonce, "fcn_hub_import_apply_{$slug}" ) ) {
    wp_die( esc_html__( 'Invalid or expired security token.', 'fictioneer' ), 403 );
  }

  $token = isset( $_POST['preview_token'] ) ? sanitize_text_field( wp_unslash( $_POST['preview_token'] ) ) : '';

  if ( ! preg_match( '/^[a-f0-9]{32}$/', $token ) ) {
    fictioneer_hub_sync_set_notice( $slug, 'error', __( 'Invalid preview token.', 'fictioneer' ) );
    wp_safe_redirect( fictioneer_hub_sync_page_url( $module ) );
    exit;
  }

  $user_id = get_current_user_id();
  $transient_key = "fcn_hub_import_{$user_id}_{$token}";
  $preview = get_transient( $transient_key );

  // Delete immediately to block replay / double-submit
  delete_transient( $transient_key );

  if (
    ! is_array( $preview ) ||
    (int) ( $preview['user_id'] ?? 0 ) !== $user_id ||
    ( $preview['module'] ?? '' ) !== $slug ||
    ! is_array( $preview['rows'] ?? null )
  ) {
    fictioneer_hub_sync_set_notice( $slug, 'error', __( 'Import preview expired or already applied. Please verify the JSON again.', 'fictioneer' ) );
    wp_safe_redirect( fictioneer_hub_sync_page_url( $module ) );
    exit;
  }

  $raw_selected = isset( $_POST['selected_rows'] ) && is_array( $_POST['selected_rows'] )
    ? wp_unslash( $_POST['selected_rows'] )
    : [];
  $selected_map = [];

  foreach ( $raw_selected as $val ) {
    if ( is_scalar( $val ) && is_numeric( $val ) ) {
      $selected_map[ (int) $val ] = true;
    }
  }

  $target_status = isset( $_POST['target_status'] ) ? sanitize_key( wp_unslash( $_POST['target_status'] ) ) : 'draft';

  if ( $target_status !== 'publish' && $target_status !== 'draft' ) {
    $target_status = 'draft';
  }

  $summary = array(
    'created' => 0,
    'updated' => 0,
    'skipped' => 0,
    'failed' => 0,
    'errors' => []
  );

  $applied_entries = [];
  $applicable_statuses = ['create', 'new_version', 'update'];

  foreach ( $preview['rows'] as $row ) {
    $index = isset( $row['index'] ) ? (int) $row['index'] : -1;
    $status = (string) ( $row['status'] ?? 'invalid' );

    if ( empty( $selected_map[ $index ] ) || ! in_array( $status, $applicable_statuses, true ) ) {
      $summary['skipped']++;
      continue;
    }

    $item = is_array( $row['item'] ?? null ) ? $row['item'] : [];

    if ( empty( $item ) ) {
      $summary['failed']++;
      continue;
    }

    // Re-verify target post for updates
    if ( $status === 'update' ) {
      $target_id = absint( $row['target_post_id'] ?? 0 );

      if ( $target_id < 1 || get_post_type( $target_id ) !== $module['post_type'] ) {
        $summary['failed']++;
        $summary['errors'][] = sprintf( __( 'Target post #%d no longer exists.', 'fictioneer' ), $target_id );
        continue;
      }

      $existing_uid = fictioneer_hub_sync_sanitize_uid( get_post_meta( $target_id, $module['uid_meta'], true ) );
      $existing_ver = fictioneer_hub_sync_version_compare_key( get_post_meta( $target_id, $module['version_meta'], true ) );
      $row_ver = fictioneer_hub_sync_version_compare_key( $item['version_code'] ?? '' );

      if ( $existing_uid !== ( $item['sync_uid'] ?? '' ) || $existing_ver !== $row_ver ) {
        $summary['failed']++;
        $summary['errors'][] = sprintf( __( 'Post #%d changed since preview; skipped for safety.', 'fictioneer' ), $target_id );
        continue;
      }
    }

    $apply_result = call_user_func( $module['apply_callback'], $row, $target_status, $module );

    if ( is_wp_error( $apply_result ) || empty( $apply_result ) ) {
      $summary['failed']++;
      $summary['errors'][] = is_wp_error( $apply_result )
        ? $apply_result->get_error_message()
        : sprintf( __( 'Failed to import "%s".', 'fictioneer' ), (string) ( $row['title'] ?? '' ) );
      continue;
    }

    $applied_post_id = is_array( $apply_result )
      ? absint( $apply_result['post_id'] ?? 0 )
      : absint( $apply_result );

    $applied_entries[] = array(
      'post_id' => $applied_post_id,
      'status' => $status,
      'row' => $row,
      'result' => $apply_result
    );

    if ( $status === 'update' ) {
      $summary['updated']++;
    } else {
      $summary['created']++;
    }
  }

  if ( is_callable( $module['after_apply_callback'] ) ) {
    $after_results = $summary;
    $after_results['applied'] = $applied_entries;

    $after_output = call_user_func(
      $module['after_apply_callback'],
      $after_results,
      array(
        'module' => $module,
        'slug' => $slug,
        'target_status' => $target_status,
        'user_id' => $user_id
      )
    );

    if ( is_wp_error( $after_output ) ) {
      $summary['errors'][] = $after_output->get_error_message();
    } elseif ( is_array( $after_output ) && ! empty( $after_output['errors'] ) && is_array( $after_output['errors'] ) ) {
      foreach ( $after_output['errors'] as $err ) {
        $summary['errors'][] = (string) $err;
      }
    }
  }

  set_transient( "fcn_hub_result_{$user_id}_{$slug}", $summary, 5 * MINUTE_IN_SECONDS );
  wp_safe_redirect( fictioneer_hub_sync_page_url( $module, array( 'fcn_hub_done' => 1 ) ) );
  exit;
}
add_action( 'admin_post_fictioneer_hub_import_apply', 'fictioneer_hub_sync_handle_import_apply' );

// =============================================================================
// ADMIN SUBMENU, ASSETS & UI
// =============================================================================

/**
 * Register Import / Export submenu pages for all registered Hub Sync modules.
 */

function fictioneer_hub_sync_register_menus() {
  foreach ( fictioneer_hub_sync_get_modules() as $slug => $module ) {
    if ( empty( $module['menu_parent'] ) ) {
      continue;
    }

    $page_title = sprintf( __( '%s — Import / Export', 'fictioneer' ), $module['label'] );

    add_submenu_page(
      $module['menu_parent'],
      $page_title,
      __( 'Import / Export', 'fictioneer' ),
      'manage_options',
      "fcn-{$slug}-sync",
      function() use ( $slug ) {
        fictioneer_hub_sync_render_page( $slug );
      }
    );
  }
}
add_action( 'admin_menu', 'fictioneer_hub_sync_register_menus' );

/**
 * Enqueue Hub Sync admin JS/CSS strictly on registered sync submenu screens.
 *
 * @param string $hook  Current admin page hook suffix.
 */

function fictioneer_hub_sync_admin_assets( $hook ) {
  $screen = get_current_screen();

  if ( ! $screen ) {
    return;
  }

  $matched = false;

  foreach ( fictioneer_hub_sync_get_modules() as $slug => $module ) {
    $expected = $module['post_type'] . '_page_fcn-' . $slug . '-sync';

    if ( $screen->id === $expected || strpos( $hook, "fcn-{$slug}-sync" ) !== false ) {
      $matched = true;
      break;
    }
  }

  if ( ! $matched ) {
    return;
  }

  $css_file = FICTIONEER_THEME_DIR . 'assets/css/downloads-hq.css';
  $js_file = FICTIONEER_THEME_DIR . 'assets/js/hub-sync-admin.js';

  wp_enqueue_style(
    'fictioneer-hub-sync-admin',
    get_template_directory_uri() . '/assets/css/downloads-hq.css',
    [],
    file_exists( $css_file ) ? (int) filemtime( $css_file ) : FICTIONEER_VERSION
  );

  wp_enqueue_script(
    'fictioneer-hub-sync-admin',
    get_template_directory_uri() . '/assets/js/hub-sync-admin.js',
    [],
    file_exists( $js_file ) ? (int) filemtime( $js_file ) : FICTIONEER_VERSION,
    true
  );
}
add_action( 'admin_enqueue_scripts', 'fictioneer_hub_sync_admin_assets' );

/**
 * Render the Import / Export admin page for a registered Hub Sync module.
 *
 * @param string $slug  Module slug.
 */

function fictioneer_hub_sync_render_page( $slug ) {
  if ( ! current_user_can( 'manage_options' ) ) {
    wp_die( esc_html__( 'You do not have permission to access this page.', 'fictioneer' ), 403 );
  }

  $module = fictioneer_hub_sync_get_module( $slug );

  if ( ! $module ) {
    return;
  }

  $user_id = get_current_user_id();
  $notice_key = "fcn_hub_notice_{$user_id}_{$slug}";
  $notice = get_transient( $notice_key );

  if ( is_array( $notice ) ) {
    delete_transient( $notice_key );
  }

  $result = null;

  if ( ! empty( $_GET['fcn_hub_done'] ) ) {
    $result_key = "fcn_hub_result_{$user_id}_{$slug}";
    $stored_result = get_transient( $result_key );

    if ( is_array( $stored_result ) ) {
      $result = $stored_result;
      delete_transient( $result_key );
    }
  }

  $preview = null;
  $preview_token = isset( $_GET['fcn_hub_preview'] ) ? sanitize_text_field( wp_unslash( $_GET['fcn_hub_preview'] ) ) : '';

  if ( preg_match( '/^[a-f0-9]{32}$/', $preview_token ) ) {
    $stored_preview = get_transient( "fcn_hub_import_{$user_id}_{$preview_token}" );

    if (
      is_array( $stored_preview ) &&
      (int) ( $stored_preview['user_id'] ?? 0 ) === $user_id &&
      ( $stored_preview['module'] ?? '' ) === $slug
    ) {
      $preview = $stored_preview;
    } else {
      $notice = array(
        'type' => 'warning',
        'message' => __( 'Import preview has expired or was already applied.', 'fictioneer' )
      );
    }
  }

  $export_url = wp_nonce_url(
    add_query_arg(
      array(
        'action' => 'fictioneer_hub_export',
        'module' => $slug
      ),
      admin_url( 'admin-post.php' )
    ),
    "fcn_hub_export_{$slug}"
  );

  $status_labels = array(
    'create' => __( 'Create', 'fictioneer' ),
    'new_version' => __( 'New Version', 'fictioneer' ),
    'update' => __( 'Update', 'fictioneer' ),
    'unchanged' => __( 'Unchanged', 'fictioneer' ),
    'conflict' => __( 'Conflict', 'fictioneer' ),
    'invalid' => __( 'Invalid', 'fictioneer' )
  );
  ?>
  <div class="wrap fcn-hub-sync">
    <h1><?php echo esc_html( sprintf( __( '%s — Import / Export', 'fictioneer' ), $module['label'] ) ); ?></h1>

    <?php if ( is_array( $notice ) && ! empty( $notice['message'] ) ) : ?>
      <?php $notice_type = in_array( $notice['type'] ?? '', ['error', 'warning', 'success', 'info'], true ) ? $notice['type'] : 'info'; ?>
      <div class="notice notice-<?php echo esc_attr( $notice_type ); ?> is-dismissible">
        <p><?php echo esc_html( $notice['message'] ); ?></p>
      </div>
    <?php endif; ?>

    <?php if ( is_array( $result ) ) : ?>
      <div class="notice notice-success is-dismissible">
        <p>
          <strong><?php esc_html_e( 'Import complete:', 'fictioneer' ); ?></strong>
          <?php
            echo esc_html(
              sprintf(
                __( '%1$d created, %2$d updated, %3$d skipped, %4$d failed.', 'fictioneer' ),
                absint( $result['created'] ?? 0 ),
                absint( $result['updated'] ?? 0 ),
                absint( $result['skipped'] ?? 0 ),
                absint( $result['failed'] ?? 0 )
              )
            );
          ?>
        </p>
        <?php if ( ! empty( $result['errors'] ) && is_array( $result['errors'] ) ) : ?>
          <ul>
            <?php foreach ( array_slice( $result['errors'], 0, 10 ) as $err ) : ?>
              <li><?php echo esc_html( (string) $err ); ?></li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </div>
    <?php endif; ?>

    <div class="fcn-hub-sync__grid">
      <section class="fcn-hub-sync__card">
        <h2><?php esc_html_e( 'Export JSON', 'fictioneer' ); ?></h2>
        <p class="description">
          <?php
            echo esc_html(
              sprintf(
                __( 'Download all non-trashed %s items in schema v1 JSON format. Missing Sync IDs and Version Codes are backfilled automatically on export.', 'fictioneer' ),
                $module['label']
              )
            );
          ?>
        </p>
        <p>
          <a href="<?php echo esc_url( $export_url ); ?>" class="button button-primary">
            <?php echo esc_html( sprintf( __( 'Export %s JSON', 'fictioneer' ), $module['label'] ) ); ?>
          </a>
        </p>
      </section>

      <section class="fcn-hub-sync__card">
        <h2><?php esc_html_e( 'Step 1: Upload / Verify JSON', 'fictioneer' ); ?></h2>
        <p class="description">
          <?php esc_html_e( 'Upload a .json file (max 2 MB, max 500 items) or paste JSON below. No changes are saved until you confirm in Step 2. Remote cover images are never sideloaded.', 'fictioneer' ); ?>
        </p>
        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data" class="fcn-hub-sync__form">
          <input type="hidden" name="action" value="fictioneer_hub_import_preview">
          <input type="hidden" name="module" value="<?php echo esc_attr( $slug ); ?>">
          <?php wp_nonce_field( "fcn_hub_import_preview_{$slug}", 'fictioneer_hub_import_nonce' ); ?>

          <div class="fcn-hub-sync__field">
            <label for="fcn-hub-import-file"><?php esc_html_e( 'JSON File', 'fictioneer' ); ?></label>
            <input type="file" id="fcn-hub-import-file" name="hub_import_file" accept=".json,application/json">
          </div>

          <div class="fcn-hub-sync__field">
            <label for="fcn-hub-import-json"><?php esc_html_e( 'Or paste JSON', 'fictioneer' ); ?></label>
            <textarea id="fcn-hub-import-json" name="hub_import_json" rows="6" class="large-text code" placeholder="{ &quot;schema&quot;: &quot;fictioneer-hub-export&quot;, ... }"></textarea>
          </div>

          <p>
            <button type="submit" class="button button-primary">
              <?php esc_html_e( 'Verify & Preview Import', 'fictioneer' ); ?>
            </button>
          </p>
        </form>
      </section>
    </div>

    <?php if ( is_array( $preview ) ) : ?>
      <?php $counts = is_array( $preview['counts'] ?? null ) ? $preview['counts'] : []; ?>
      <section class="fcn-hub-sync__card fcn-hub-sync__card--full" data-fcn-hub-preview>
        <h2><?php esc_html_e( 'Step 2: Review & Apply Import', 'fictioneer' ); ?></h2>
        <div class="fcn-hub-sync__summary">
          <?php foreach ( $status_labels as $skey => $slabel ) : ?>
            <span class="fcn-hub-pill fcn-hub-pill--<?php echo esc_attr( $skey ); ?>">
              <?php echo esc_html( $slabel . ': ' . absint( $counts[ $skey ] ?? 0 ) ); ?>
            </span>
          <?php endforeach; ?>
        </div>

        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="fcn-hub-sync__apply-form">
          <input type="hidden" name="action" value="fictioneer_hub_import_apply">
          <input type="hidden" name="module" value="<?php echo esc_attr( $slug ); ?>">
          <input type="hidden" name="preview_token" value="<?php echo esc_attr( $preview_token ); ?>">
          <?php wp_nonce_field( "fcn_hub_import_apply_{$slug}", 'fictioneer_hub_apply_nonce' ); ?>

          <div class="fcn-hub-sync__toolbar">
            <div class="fcn-hub-sync__toolbar-actions">
              <button type="button" class="button button-small" data-fcn-hub-select-all><?php esc_html_e( 'Select Eligible', 'fictioneer' ); ?></button>
              <button type="button" class="button button-small" data-fcn-hub-select-none><?php esc_html_e( 'Select None', 'fictioneer' ); ?></button>
              <span class="fcn-hub-sync__selected-count" data-fcn-hub-selected-count></span>
            </div>
            <div class="fcn-hub-sync__toolbar-status">
              <label for="fcn-hub-target-status"><?php esc_html_e( 'Status for newly created items:', 'fictioneer' ); ?></label>
              <select id="fcn-hub-target-status" name="target_status">
                <option value="draft" selected><?php esc_html_e( 'Draft (Safe default)', 'fictioneer' ); ?></option>
                <option value="publish"><?php esc_html_e( 'Published', 'fictioneer' ); ?></option>
              </select>
            </div>
          </div>

          <div class="fcn-hub-sync__table-wrap">
            <table class="widefat striped fcn-hub-sync__table">
              <thead>
                <tr>
                  <th class="check-column">
                    <input type="checkbox" aria-label="<?php esc_attr_e( 'Toggle all eligible rows', 'fictioneer' ); ?>" data-fcn-hub-toggle-all>
                  </th>
                  <th><?php esc_html_e( 'Status', 'fictioneer' ); ?></th>
                  <th><?php esc_html_e( 'Title', 'fictioneer' ); ?></th>
                  <th><?php esc_html_e( 'Sync ID', 'fictioneer' ); ?></th>
                  <th><?php esc_html_e( 'Version', 'fictioneer' ); ?></th>
                  <th><?php esc_html_e( 'Details / Diff', 'fictioneer' ); ?></th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ( $preview['rows'] as $row ) : ?>
                  <?php
                    $rstatus = (string) ( $row['status'] ?? 'invalid' );
                    $eligible = in_array( $rstatus, ['create', 'new_version', 'update'], true );
                    $checked = $eligible && ! empty( $row['checked'] );
                    $rindex = absint( $row['index'] ?? 0 );
                  ?>
                  <tr>
                    <th class="check-column">
                      <input
                        type="checkbox"
                        name="selected_rows[]"
                        value="<?php echo esc_attr( (string) $rindex ); ?>"
                        data-fcn-hub-row-check
                        <?php checked( $checked ); ?>
                        <?php disabled( ! $eligible ); ?>
                      >
                    </th>
                    <td>
                      <span class="fcn-hub-pill fcn-hub-pill--<?php echo esc_attr( $rstatus ); ?>">
                        <?php echo esc_html( $status_labels[ $rstatus ] ?? $rstatus ); ?>
                      </span>
                    </td>
                    <td><?php echo esc_html( (string) ( $row['title'] ?? '' ) ); ?></td>
                    <td><code><?php echo esc_html( (string) ( $row['sync_uid'] ?? '—' ) ); ?></code></td>
                    <td><code><?php echo esc_html( (string) ( $row['version_code'] ?? '—' ) ); ?></code></td>
                    <td><?php echo esc_html( (string) ( $row['diff_summary'] ?? '' ) ); ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>

          <p class="fcn-hub-sync__apply-actions">
            <button type="submit" class="button button-primary">
              <?php esc_html_e( 'Apply Selected Items', 'fictioneer' ); ?>
            </button>
            <a href="<?php echo esc_url( fictioneer_hub_sync_page_url( $module ) ); ?>" class="button">
              <?php esc_html_e( 'Cancel', 'fictioneer' ); ?>
            </a>
          </p>
        </form>
      </section>
    <?php endif; ?>
  </div>
  <?php
}
