<?php
/**
 * Library Hub Sync (`stories` & `chapters`)
 *
 * Registers `fcn_story` and `fcn_chapter` with the shared Hub Sync engine,
 * adds Sync ID / Version Code / Chapter Order meta box and list columns, and
 * preserves Fictioneer's exact Story <-> Chapter linkage and caches.
 *
 * @package WordPress
 * @subpackage Fictioneer
 * @since 5.35.5
 */

defined( 'ABSPATH' ) OR exit;

use Fictioneer\Sanitizer_Admin;

// =============================================================================
// CONSTANTS & PURE HELPERS
// =============================================================================

if ( ! defined( 'FICTIONEER_LIBRARY_MAX_SOURCE_LINKS' ) ) {
  define( 'FICTIONEER_LIBRARY_MAX_SOURCE_LINKS', 20 );
}

/**
 * Return allowlisted taxonomies shared by `fcn_story` and `fcn_chapter`.
 *
 * @return string[] Taxonomy slugs.
 */

function fictioneer_library_hub_taxonomies() : array {
  return ['category', 'post_tag', 'fcn_fandom', 'fcn_character', 'fcn_genre', 'fcn_content_warning'];
}

/**
 * Return allowlisted Fictioneer story statuses.
 *
 * @return string[] Status strings.
 */

function fictioneer_library_hub_story_statuses() : array {
  return ['Ongoing', 'Completed', 'Oneshot', 'Hiatus', 'Canceled'];
}

/**
 * Return allowlisted Fictioneer age ratings.
 *
 * @return string[] Rating strings.
 */

function fictioneer_library_hub_ratings() : array {
  return ['Everyone', 'Teen', 'Mature', 'Adult'];
}

/**
 * Return asset version using filemtime() with theme version fallback.
 *
 * @param string $relative_path  Path relative to theme directory.
 *
 * @return string|int Modification timestamp or theme version string.
 */

function fictioneer_library_hub_asset_version( $relative_path ) {
  $file = FICTIONEER_THEME_DIR . ltrim( $relative_path, '/' );

  if ( file_exists( $file ) ) {
    return (int) filemtime( $file );
  }

  return FICTIONEER_VERSION;
}

/**
 * Sanitize an optional non-negative integer chapter order.
 *
 * Returns `null` when empty/unset so ordered chapters sort before unordered ones.
 *
 * @param mixed $raw  Raw order value.
 *
 * @return int|null Non-negative integer or null if unset/invalid.
 */

function fictioneer_library_hub_sanitize_chapter_order( $raw ) {
  if ( $raw === null || $raw === '' || is_bool( $raw ) || is_array( $raw ) ) {
    return null;
  }

  if ( is_int( $raw ) ) {
    return $raw >= 0 ? $raw : null;
  }

  if ( is_string( $raw ) ) {
    $trimmed = trim( $raw );

    if ( $trimmed === '' || preg_match( '/^\d+$/', $trimmed ) !== 1 ) {
      return null;
    }

    return (int) $trimmed;
  }

  return null;
}

/**
 * Stably sort chapter IDs by integer `_fcn_chapter_order` ASC, keeping unordered chapters last.
 *
 * Preserves existing relative order for ties and unordered chapters.
 *
 * @param array $chapter_ids  Ordered list of chapter IDs (int or numeric string).
 * @param array $order_map    Map of chapter_id (int|string) => int|null order.
 *
 * @return string[] Indexed array of string chapter IDs.
 */

function fictioneer_library_hub_stable_sort_chapters( array $chapter_ids, array $order_map ) : array {
  $entries = [];
  $seen = [];
  $position = 0;

  foreach ( $chapter_ids as $raw_id ) {
    $id = absint( $raw_id );

    if ( $id < 1 || isset( $seen[ $id ] ) ) {
      continue;
    }

    $seen[ $id ] = true;
    $raw_order = $order_map[ $id ] ?? ( $order_map[ (string) $id ] ?? null );
    $order = is_int( $raw_order ) && $raw_order >= 0 ? $raw_order : null;

    $entries[] = array(
      'id' => $id,
      'order' => $order,
      'pos' => $position
    );

    $position++;
  }

  usort(
    $entries,
    function( array $a, array $b ) : int {
      $a_has = $a['order'] !== null;
      $b_has = $b['order'] !== null;

      if ( $a_has && $b_has ) {
        if ( $a['order'] !== $b['order'] ) {
          return $a['order'] <=> $b['order'];
        }

        return $a['pos'] <=> $b['pos'];
      }

      if ( $a_has !== $b_has ) {
        return $a_has ? -1 : 1;
      }

      return $a['pos'] <=> $b['pos'];
    }
  );

  $sorted = [];

  foreach ( $entries as $entry ) {
    $sorted[] = strval( $entry['id'] );
  }

  return array_values( $sorted );
}

/**
 * Truncate a UTF-8 string safely without breaking multibyte characters.
 *
 * @param string $text   Input text.
 * @param int    $limit  Maximum character length.
 *
 * @return string Truncated text.
 */

function fictioneer_library_hub_truncate( string $text, int $limit ) : string {
  if ( $limit < 1 || $text === '' ) {
    return '';
  }

  if ( function_exists( 'mb_substr' ) ) {
    return mb_substr( $text, 0, $limit, 'UTF-8' );
  }

  return substr( $text, 0, $limit );
}

// =============================================================================
// TAXONOMY & SOURCE META HELPERS
// =============================================================================

/**
 * Export allowlisted taxonomies deterministically sorted by slug.
 *
 * @param int $post_id  Post ID.
 *
 * @return array Map of taxonomy => array of `{ slug, name }`.
 */

function fictioneer_library_hub_export_taxonomies( int $post_id ) : array {
  $taxonomies = [];

  foreach ( fictioneer_library_hub_taxonomies() as $tax ) {
    $terms = taxonomy_exists( $tax ) ? get_the_terms( $post_id, $tax ) : [];
    $list = [];

    if ( is_array( $terms ) ) {
      foreach ( $terms as $term ) {
        if ( $term instanceof WP_Term ) {
          $list[] = array(
            'slug' => (string) $term->slug,
            'name' => (string) $term->name
          );
        }
      }

      usort(
        $list,
        function( array $a, array $b ) : int {
          return strcmp( $a['slug'], $b['slug'] );
        }
      );
    }

    $taxonomies[ $tax ] = $list;
  }

  return $taxonomies;
}

/**
 * Sanitize allowlisted taxonomies deterministically sorted by slug.
 *
 * @param mixed $raw_tax  Raw taxonomy map from JSON.
 *
 * @return array Map of taxonomy => array of `{ slug, name }`.
 */

function fictioneer_library_hub_sanitize_taxonomies( $raw_tax ) : array {
  $raw_tax = is_array( $raw_tax ) ? $raw_tax : [];
  $taxonomies = [];

  foreach ( fictioneer_library_hub_taxonomies() as $tax ) {
    $list = [];

    if ( isset( $raw_tax[ $tax ] ) && is_array( $raw_tax[ $tax ] ) ) {
      $seen = [];

      foreach ( $raw_tax[ $tax ] as $term_item ) {
        if ( is_string( $term_item ) ) {
          $name = sanitize_text_field( $term_item );
          $slug = sanitize_title( $name );
        } elseif ( is_array( $term_item ) ) {
          $name = isset( $term_item['name'] ) && is_string( $term_item['name'] ) ? sanitize_text_field( $term_item['name'] ) : '';
          $slug = isset( $term_item['slug'] ) && is_string( $term_item['slug'] ) ? sanitize_title( $term_item['slug'] ) : sanitize_title( $name );
        } else {
          continue;
        }

        if ( $slug === '' && $name === '' ) {
          continue;
        }

        if ( $name === '' ) {
          $name = $slug;
        }

        if ( $slug === '' ) {
          $slug = sanitize_title( $name );
        }

        if ( isset( $seen[ $slug ] ) ) {
          continue;
        }

        $seen[ $slug ] = true;
        $list[] = array(
          'slug' => $slug,
          'name' => $name
        );
      }

      usort(
        $list,
        function( array $a, array $b ) : int {
          return strcmp( $a['slug'], $b['slug'] );
        }
      );
    }

    $taxonomies[ $tax ] = $list;
  }

  return $taxonomies;
}

/**
 * Apply allowlisted taxonomy terms to a post using `term_exists()` / `wp_insert_term()`.
 *
 * @param int   $post_id     Target post ID.
 * @param array $taxonomies  Sanitized taxonomy map.
 */

function fictioneer_library_hub_apply_taxonomies( int $post_id, array $taxonomies ) : void {
  foreach ( fictioneer_library_hub_taxonomies() as $tax ) {
    if ( ! taxonomy_exists( $tax ) || ! isset( $taxonomies[ $tax ] ) || ! is_array( $taxonomies[ $tax ] ) ) {
      continue;
    }

    $term_ids = [];

    foreach ( $taxonomies[ $tax ] as $term_data ) {
      if ( ! is_array( $term_data ) ) {
        continue;
      }

      $slug = sanitize_title( (string) ( $term_data['slug'] ?? '' ) );
      $name = sanitize_text_field( (string) ( $term_data['name'] ?? '' ) );

      if ( $slug === '' && $name === '' ) {
        continue;
      }

      $existing = $slug !== '' ? term_exists( $slug, $tax ) : null;

      if ( ! $existing && $name !== '' ) {
        $existing = term_exists( $name, $tax );
      }

      if ( is_array( $existing ) && isset( $existing['term_id'] ) ) {
        $term_ids[] = (int) $existing['term_id'];
      } elseif ( is_numeric( $existing ) ) {
        $term_ids[] = (int) $existing;
      } elseif ( $name !== '' ) {
        $inserted = wp_insert_term( $name, $tax, $slug !== '' ? array( 'slug' => $slug ) : [] );

        if ( ! is_wp_error( $inserted ) && isset( $inserted['term_id'] ) ) {
          $term_ids[] = (int) $inserted['term_id'];
        }
      }
    }

    wp_set_object_terms( $post_id, array_values( array_unique( $term_ids ) ), $tax, false );
  }
}

/**
 * Sanitize an array of cross-link items (`read_links`, `listen_links`, `watch_links`).
 *
 * Accepts string URLs or `{ label, url }` objects; enforces `http`/`https` via
 * `fictioneer_resource_card_validate_url()` and returns canonical `{ label, url }` entries.
 *
 * @param mixed $raw_links  Raw link array.
 *
 * @return array Canonical link entries.
 */

function fictioneer_library_hub_sanitize_links( $raw_links ) : array {
  if ( ! is_array( $raw_links ) ) {
    return [];
  }

  $links = [];

  foreach ( $raw_links as $entry ) {
    if ( count( $links ) >= FICTIONEER_LIBRARY_MAX_SOURCE_LINKS ) {
      break;
    }

    if ( is_string( $entry ) ) {
      $url = fictioneer_resource_card_validate_url( $entry );
      $label = '';
    } elseif ( is_array( $entry ) ) {
      $url = fictioneer_resource_card_validate_url( $entry['url'] ?? '' );
      $label = isset( $entry['label'] ) && is_string( $entry['label'] )
        ? sanitize_text_field( $entry['label'] )
        : '';
    } else {
      continue;
    }

    if ( $url === '' ) {
      continue;
    }

    $links[] = array(
      'label' => $label,
      'url' => $url
    );
  }

  return $links;
}

/**
 * Sanitize optional story `source_meta` payload for cross-hub linking.
 *
 * @param mixed $raw_source  Raw `source_meta` array.
 *
 * @return array Canonical `source_meta` array.
 */

function fictioneer_library_hub_sanitize_source_meta( $raw_source ) : array {
  $raw_source = is_array( $raw_source ) ? $raw_source : [];

  $authors = [];

  if ( isset( $raw_source['authors'] ) && is_array( $raw_source['authors'] ) ) {
    foreach ( $raw_source['authors'] as $author ) {
      if ( count( $authors ) >= 25 || ! is_string( $author ) ) {
        continue;
      }

      $clean = sanitize_text_field( $author );

      if ( $clean !== '' ) {
        $authors[] = $clean;
      }
    }
  }

  return array(
    'source' => isset( $raw_source['source'] ) && is_string( $raw_source['source'] ) ? sanitize_text_field( $raw_source['source'] ) : '',
    'source_id' => isset( $raw_source['source_id'] ) && ( is_string( $raw_source['source_id'] ) || is_numeric( $raw_source['source_id'] ) ) ? sanitize_text_field( (string) $raw_source['source_id'] ) : '',
    'language' => isset( $raw_source['language'] ) && is_string( $raw_source['language'] ) ? sanitize_text_field( $raw_source['language'] ) : '',
    'copyright' => isset( $raw_source['copyright'] ) && is_string( $raw_source['copyright'] ) ? sanitize_text_field( $raw_source['copyright'] ) : '',
    'authors' => array_values( $authors ),
    'read_links' => fictioneer_library_hub_sanitize_links( $raw_source['read_links'] ?? [] ),
    'listen_links' => fictioneer_library_hub_sanitize_links( $raw_source['listen_links'] ?? [] ),
    'watch_links' => fictioneer_library_hub_sanitize_links( $raw_source['watch_links'] ?? [] )
  );
}

/**
 * Resolve non-trashed `fcn_story` post IDs matching a `_fcn_sync_uid`.
 *
 * @param string $story_sync_uid  Parent story sync UID.
 *
 * @return int[] Matching story post IDs.
 */

function fictioneer_library_hub_find_stories_by_uid( string $story_sync_uid ) : array {
  $story_sync_uid = fictioneer_hub_sync_sanitize_uid( $story_sync_uid );

  if ( $story_sync_uid === '' ) {
    return [];
  }

  $ids = get_posts(
    array(
      'post_type' => 'fcn_story',
      'post_status' => ['publish', 'draft', 'pending', 'private'],
      'posts_per_page' => -1,
      'fields' => 'ids',
      'no_found_rows' => true,
      'meta_query' => array(
        array(
          'key' => '_fcn_sync_uid',
          'value' => $story_sync_uid,
          'compare' => '='
        )
      )
    )
  );

  return array_values( array_map( 'absint', $ids ) );
}

// =============================================================================
// ADMIN META BOX, LIST COLUMNS & ASSETS (`fcn_story` & `fcn_chapter`)
// =============================================================================

/**
 * Enqueue Hub Sync admin CSS/JS on `fcn_story` and `fcn_chapter` edit screens.
 *
 * @param string $hook  Current admin page hook suffix.
 */

function fictioneer_library_hub_admin_assets( $hook ) {
  if ( $hook !== 'post.php' && $hook !== 'post-new.php' && $hook !== 'edit.php' ) {
    return;
  }

  $screen = get_current_screen();

  if ( ! $screen || ! in_array( $screen->post_type, ['fcn_story', 'fcn_chapter'], true ) ) {
    return;
  }

  wp_enqueue_style(
    'fictioneer-hub-sync-admin',
    get_template_directory_uri() . '/assets/css/downloads-hq.css',
    [],
    fictioneer_library_hub_asset_version( 'assets/css/downloads-hq.css' )
  );

  if ( $hook === 'post.php' || $hook === 'post-new.php' ) {
    wp_enqueue_script(
      'fictioneer-hub-sync-admin',
      get_template_directory_uri() . '/assets/js/hub-sync-admin.js',
      [],
      fictioneer_library_hub_asset_version( 'assets/js/hub-sync-admin.js' ),
      true
    );
  }
}
add_action( 'admin_enqueue_scripts', 'fictioneer_library_hub_admin_assets' );

/**
 * Register the side "Sync ID & Version" meta box on `fcn_story` and `fcn_chapter`.
 */

function fictioneer_library_hub_register_metabox() {
  add_meta_box(
    'fictioneer-library-sync',
    __( 'Sync ID & Version', 'fictioneer' ),
    'fictioneer_library_hub_render_metabox',
    ['fcn_story', 'fcn_chapter'],
    'side',
    'default'
  );
}
add_action( 'add_meta_boxes', 'fictioneer_library_hub_register_metabox' );

/**
 * Render the "Sync ID & Version" sidebar meta box.
 *
 * @param WP_Post $post  Current post object.
 */

function fictioneer_library_hub_render_metabox( $post ) {
  $post_id = absint( $post->ID );
  $post_type = $post->post_type;
  $uid = fictioneer_hub_sync_sanitize_uid( get_post_meta( $post_id, '_fcn_sync_uid', true ) );
  $version = fictioneer_hub_sync_normalize_version( get_post_meta( $post_id, '_fcn_version_code', true ) );
  $prefix = $post_type === 'fcn_story' ? 'st' : 'ch';
  $chapter_order = $post_type === 'fcn_chapter'
    ? fictioneer_library_hub_sanitize_chapter_order( get_post_meta( $post_id, '_fcn_chapter_order', true ) )
    : null;

  wp_nonce_field( "fcn_library_sync_{$post_id}", 'fictioneer_library_sync_nonce' );
  ?>
  <div class="fcn-dl-shortcode" data-fcn-dl-uid-wrap>
    <label class="fcn-dl-shortcode__label" for="fcn-lib-sync-uid">
      <?php esc_html_e( 'Unique Sync ID', 'fictioneer' ); ?>
    </label>
    <input
      type="text"
      id="fcn-lib-sync-uid"
      name="fictioneer_library_sync[sync_uid]"
      value="<?php echo esc_attr( $uid ); ?>"
      placeholder="<?php echo esc_attr( sprintf( __( 'Auto-generated on save (%s-...)', 'fictioneer' ), $prefix ) ); ?>"
      maxlength="80"
      class="widefat code"
      readonly
      data-fcn-dl-uid-input
    >
    <div class="fcn-dl-uid-controls">
      <label class="fcn-rc-admin__checkbox">
        <input type="checkbox" value="1" data-fcn-dl-uid-unlock>
        <span><?php esc_html_e( 'Allow editing Sync ID', 'fictioneer' ); ?></span>
      </label>
      <label class="fcn-rc-admin__checkbox">
        <input type="checkbox" name="fictioneer_library_sync[regenerate_sync_uid]" value="1">
        <span><?php esc_html_e( 'Regenerate new ID on save', 'fictioneer' ); ?></span>
      </label>
    </div>

    <label class="fcn-dl-shortcode__label" for="fcn-lib-version-code">
      <?php esc_html_e( 'Version Code', 'fictioneer' ); ?>
    </label>
    <input
      type="text"
      id="fcn-lib-version-code"
      name="fictioneer_library_sync[version_code]"
      value="<?php echo esc_attr( $version ); ?>"
      placeholder="1.0.0"
      maxlength="64"
      class="widefat code"
    >

    <?php if ( $post_type === 'fcn_chapter' ) : ?>
      <label class="fcn-dl-shortcode__label" for="fcn-lib-chapter-order">
        <?php esc_html_e( 'Chapter Order (optional)', 'fictioneer' ); ?>
      </label>
      <input
        type="number"
        id="fcn-lib-chapter-order"
        name="fictioneer_library_sync[chapter_order]"
        value="<?php echo esc_attr( $chapter_order !== null ? (string) $chapter_order : '' ); ?>"
        min="0"
        step="1"
        placeholder="<?php esc_attr_e( 'Leave blank to keep existing order', 'fictioneer' ); ?>"
        class="widefat code"
      >
    <?php endif; ?>
  </div>
  <?php
}

/**
 * Save Sync ID, Version Code, and optional Chapter Order on `fcn_story` / `fcn_chapter`.
 *
 * @param int $post_id  Post ID being saved.
 */

function fictioneer_library_hub_save_metabox( $post_id ) {
  $nonce = isset( $_POST['fictioneer_library_sync_nonce'] )
    ? sanitize_text_field( wp_unslash( $_POST['fictioneer_library_sync_nonce'] ) )
    : '';

  if ( ! wp_verify_nonce( $nonce, "fcn_library_sync_{$post_id}" ) ) {
    return;
  }

  if ( fictioneer_save_guard( $post_id ) ) {
    return;
  }

  $post_type = get_post_type( $post_id );

  if ( $post_type !== 'fcn_story' && $post_type !== 'fcn_chapter' ) {
    return;
  }

  if ( function_exists( 'fictioneer_validate_save_action_user' ) ) {
    if ( ! fictioneer_validate_save_action_user( $post_id, $post_type ) ) {
      return;
    }
  } elseif ( ! current_user_can( 'edit_post', $post_id ) ) {
    return;
  }

  $raw = isset( $_POST['fictioneer_library_sync'] ) && is_array( $_POST['fictioneer_library_sync'] )
    ? wp_unslash( $_POST['fictioneer_library_sync'] )
    : [];

  $prefix = $post_type === 'fcn_story' ? 'st' : 'ch';
  $existing_uid = fictioneer_hub_sync_sanitize_uid( get_post_meta( $post_id, '_fcn_sync_uid', true ) );

  if ( ! empty( $raw['regenerate_sync_uid'] ) ) {
    $sync_uid = fictioneer_hub_sync_generate_uid( $prefix );
  } else {
    $submitted_uid = isset( $raw['sync_uid'] ) ? fictioneer_hub_sync_sanitize_uid( $raw['sync_uid'] ) : '';
    $sync_uid = $submitted_uid !== ''
      ? $submitted_uid
      : ( $existing_uid !== '' ? $existing_uid : fictioneer_hub_sync_generate_uid( $prefix ) );
  }

  $version_code = fictioneer_hub_sync_normalize_version( $raw['version_code'] ?? '' );

  update_post_meta( $post_id, '_fcn_sync_uid', wp_slash( $sync_uid ) );
  update_post_meta( $post_id, '_fcn_version_code', wp_slash( $version_code ) );

  if ( $post_type === 'fcn_chapter' && array_key_exists( 'chapter_order', $raw ) ) {
    $old_order = fictioneer_library_hub_sanitize_chapter_order( get_post_meta( $post_id, '_fcn_chapter_order', true ) );
    $order = fictioneer_library_hub_sanitize_chapter_order( $raw['chapter_order'] );

    if ( $order === null ) {
      delete_post_meta( $post_id, '_fcn_chapter_order' );
    } else {
      update_post_meta( $post_id, '_fcn_chapter_order', $order );
    }

    // Handle full-editor _fcn_chapter_order edits made in the same save as publishing (save_post runs after transition_post_status)
    if ( $old_order !== $order && in_array( get_post_status( $post_id ), [ 'publish', 'private' ], true ) ) {
      $story_id = absint( get_post_meta( $post_id, 'fictioneer_chapter_story', true ) );
      $story_status = $story_id > 0 ? get_post_status( $story_id ) : false;

      if (
        $story_id > 0 &&
        get_post_type( $story_id ) === 'fcn_story' &&
        is_string( $story_status ) &&
        ! in_array( $story_status, [ 'trash', 'auto-draft' ], true )
      ) {
        fictioneer_chapters_hub_rebuild_story( $story_id, [ absint( $post_id ) ], true );
      }
    }
  }

  // Warn (never overwrite) on duplicate (_fcn_sync_uid, _fcn_version_code) pair
  $slug = $post_type === 'fcn_story' ? 'stories' : 'chapters';
  $module = fictioneer_hub_sync_get_module( $slug );

  if ( is_array( $module ) ) {
    $matches = fictioneer_hub_sync_find_matches( $module, $sync_uid, $version_code, '', $post_id );

    if ( ! empty( $matches['by_uid_version'] ) ) {
      $user_id = get_current_user_id();
      set_transient(
        "fcn_lib_dup_warn_{$user_id}",
        array(
          'post_type' => $post_type,
          'sync_uid' => $sync_uid,
          'version_code' => $version_code,
          'conflict_ids' => array_slice( $matches['by_uid_version'], 0, 5 )
        ),
        60
      );
    }
  }
}
add_action( 'save_post', 'fictioneer_library_hub_save_metabox' );

/**
 * Display warning notice if a saved Story or Chapter duplicates another item's Sync ID + Version.
 */

function fictioneer_library_hub_duplicate_notice() {
  $screen = get_current_screen();

  if ( ! $screen || ! in_array( $screen->post_type, ['fcn_story', 'fcn_chapter'], true ) ) {
    return;
  }

  $user_id = get_current_user_id();
  $key = "fcn_lib_dup_warn_{$user_id}";
  $warning = get_transient( $key );

  if ( ! is_array( $warning ) || empty( $warning['conflict_ids'] ) ) {
    return;
  }

  if ( ( $warning['post_type'] ?? '' ) !== $screen->post_type ) {
    return;
  }

  delete_transient( $key );

  $ids = array_map( 'absint', (array) $warning['conflict_ids'] );
  $label = $screen->post_type === 'fcn_story' ? __( 'Story', 'fictioneer' ) : __( 'Chapter', 'fictioneer' );
  ?>
  <div class="notice notice-warning is-dismissible">
    <p>
      <?php
        echo esc_html(
          sprintf(
            __( 'Warning: Sync ID "%1$s" with Version "%2$s" is already used by %3$s post ID(s): %4$s. Both posts were kept — consider incrementing the Version Code or regenerating the Sync ID.', 'fictioneer' ),
            (string) ( $warning['sync_uid'] ?? '' ),
            (string) ( $warning['version_code'] ?? '' ),
            $label,
            implode( ', ', $ids )
          )
        );
      ?>
    </p>
  </div>
  <?php
}
add_action( 'admin_notices', 'fictioneer_library_hub_duplicate_notice' );

/**
 * Add Version column to `fcn_story` and `fcn_chapter` admin list tables.
 *
 * @param array $columns  Existing columns.
 *
 * @return array Updated columns.
 */

function fictioneer_library_hub_add_version_column( array $columns ) : array {
  $updated = [];

  foreach ( $columns as $key => $label ) {
    if ( $key === 'date' ) {
      $updated['fictioneer_library_version'] = __( 'Version', 'fictioneer' );
    }

    $updated[ $key ] = $label;
  }

  if ( ! isset( $updated['fictioneer_library_version'] ) ) {
    $updated['fictioneer_library_version'] = __( 'Version', 'fictioneer' );
  }

  return $updated;
}
add_filter( 'manage_fcn_story_posts_columns', 'fictioneer_library_hub_add_version_column' );
add_filter( 'manage_fcn_chapter_posts_columns', 'fictioneer_library_hub_add_version_column' );

/**
 * Render Version column value on `fcn_story` and `fcn_chapter` list tables.
 *
 * @param string $column   Column key.
 * @param int    $post_id  Post ID.
 */

function fictioneer_library_hub_render_version_column( $column, $post_id ) {
  if ( $column !== 'fictioneer_library_version' ) {
    return;
  }

  $post_id = absint( $post_id );
  $uid = fictioneer_hub_sync_sanitize_uid( get_post_meta( $post_id, '_fcn_sync_uid', true ) );
  $version = fictioneer_hub_sync_normalize_version( get_post_meta( $post_id, '_fcn_version_code', true ) );
  $short_uid = strlen( $uid ) > 18 ? substr( $uid, 0, 18 ) . '…' : $uid;
  $order = get_post_type( $post_id ) === 'fcn_chapter'
    ? fictioneer_library_hub_sanitize_chapter_order( get_post_meta( $post_id, '_fcn_chapter_order', true ) )
    : null;
  ?>
  <span class="fcn-dl-version-col__badge"><?php echo esc_html( $version ); ?></span>
  <?php if ( $order !== null ) : ?>
    <span class="fcn-dl-version-col__uid"><?php echo esc_html( sprintf( __( 'Order: %d', 'fictioneer' ), $order ) ); ?></span>
  <?php endif; ?>
  <?php if ( $uid !== '' ) : ?>
    <span class="fcn-dl-version-col__uid" title="<?php echo esc_attr( $uid ); ?>"><?php echo esc_html( $short_uid ); ?></span>
  <?php endif; ?>
  <?php
}
add_action( 'manage_fcn_story_posts_custom_column', 'fictioneer_library_hub_render_version_column', 10, 2 );
add_action( 'manage_fcn_chapter_posts_custom_column', 'fictioneer_library_hub_render_version_column', 10, 2 );

// =============================================================================
// STORIES MODULE (`fcn_story`)
// =============================================================================

/**
 * Build canonical export item for a single `fcn_story` post.
 *
 * @param WP_Post $post    Post object.
 * @param array   $module  Module configuration.
 *
 * @return array Canonical export item.
 */

function fictioneer_stories_hub_export_item( WP_Post $post, array $module ) : array {
  $uid = fictioneer_hub_sync_sanitize_uid( get_post_meta( $post->ID, '_fcn_sync_uid', true ) );
  $version = fictioneer_hub_sync_normalize_version( get_post_meta( $post->ID, '_fcn_version_code', true ) );

  $status_raw = get_post_meta( $post->ID, 'fictioneer_story_status', true );
  $status = in_array( $status_raw, fictioneer_library_hub_story_statuses(), true ) ? (string) $status_raw : 'Ongoing';

  $rating_raw = get_post_meta( $post->ID, 'fictioneer_story_rating', true );
  $rating = in_array( $rating_raw, fictioneer_library_hub_ratings(), true ) ? (string) $rating_raw : 'Everyone';

  $source_meta = fictioneer_library_hub_sanitize_source_meta( get_post_meta( $post->ID, '_fcn_hub_source_meta', true ) );

  return array(
    'sync_uid' => $uid,
    'version_code' => $version,
    'title' => (string) $post->post_title,
    'excerpt' => (string) $post->post_excerpt,
    'content' => (string) $post->post_content,
    'meta' => array(
      'status' => $status,
      'rating' => $rating,
      'short_description' => (string) get_post_meta( $post->ID, 'fictioneer_story_short_description', true ),
      'copyright_notice' => (string) get_post_meta( $post->ID, 'fictioneer_story_copyright_notice', true ),
      'global_note' => (string) get_post_meta( $post->ID, 'fictioneer_story_global_note', true ),
      'password_note' => (string) get_post_meta( $post->ID, 'fictioneer_story_password_note', true )
    ),
    'source_meta' => $source_meta,
    'taxonomies' => fictioneer_library_hub_export_taxonomies( $post->ID )
  );
}

/**
 * Sanitize an imported JSON item for `stories`.
 *
 * @param array $raw     Raw decoded JSON item.
 * @param array $module  Module configuration.
 *
 * @return array Sanitized canonical item.
 */

function fictioneer_stories_hub_sanitize_item( array $raw, array $module ) : array {
  $title = isset( $raw['title'] ) && is_string( $raw['title'] ) ? sanitize_text_field( $raw['title'] ) : '';
  $excerpt = isset( $raw['excerpt'] ) && is_string( $raw['excerpt'] ) ? sanitize_textarea_field( $raw['excerpt'] ) : '';
  $content = isset( $raw['content'] ) && is_string( $raw['content'] ) ? wp_kses_post( $raw['content'] ) : '';

  $sync_uid = fictioneer_hub_sync_sanitize_uid( $raw['sync_uid'] ?? '' );
  $version_code = fictioneer_hub_sync_normalize_version( $raw['version_code'] ?? '' );

  $raw_meta = is_array( $raw['meta'] ?? null ) ? $raw['meta'] : [];

  $status_raw = isset( $raw_meta['status'] ) && is_string( $raw_meta['status'] ) ? sanitize_text_field( $raw_meta['status'] ) : '';
  $status = in_array( $status_raw, fictioneer_library_hub_story_statuses(), true ) ? $status_raw : 'Ongoing';

  $rating_raw = isset( $raw_meta['rating'] ) && is_string( $raw_meta['rating'] ) ? sanitize_text_field( $raw_meta['rating'] ) : '';
  $rating = in_array( $rating_raw, fictioneer_library_hub_ratings(), true ) ? $rating_raw : 'Everyone';

  $meta = array(
    'status' => $status,
    'rating' => $rating,
    'short_description' => isset( $raw_meta['short_description'] ) && is_string( $raw_meta['short_description'] ) ? wp_kses_post( $raw_meta['short_description'] ) : '',
    'copyright_notice' => isset( $raw_meta['copyright_notice'] ) && is_string( $raw_meta['copyright_notice'] ) ? sanitize_text_field( $raw_meta['copyright_notice'] ) : '',
    'global_note' => isset( $raw_meta['global_note'] ) && is_string( $raw_meta['global_note'] ) ? wp_kses_post( $raw_meta['global_note'] ) : '',
    'password_note' => isset( $raw_meta['password_note'] ) && is_string( $raw_meta['password_note'] ) ? wp_kses_post( $raw_meta['password_note'] ) : ''
  );

  return array(
    'sync_uid' => $sync_uid,
    'version_code' => $version_code,
    'title' => $title,
    'excerpt' => $excerpt,
    'content' => $content,
    'meta' => $meta,
    'source_meta' => fictioneer_library_hub_sanitize_source_meta( $raw['source_meta'] ?? [] ),
    'taxonomies' => fictioneer_library_hub_sanitize_taxonomies( $raw['taxonomies'] ?? [] )
  );
}

/**
 * Apply a verified preview row to create or update an `fcn_story` post.
 *
 * @param array  $row            Verified preview row.
 * @param string $target_status  Status for newly created posts (`draft` or `publish`).
 * @param array  $module         Module configuration.
 *
 * @return int|WP_Error Saved post ID or WP_Error.
 */

function fictioneer_stories_hub_apply_item( array $row, $target_status, array $module ) {
  $item = is_array( $row['item'] ?? null ) ? $row['item'] : [];
  $row_status = (string) ( $row['status'] ?? 'invalid' );
  $post_status = ( $target_status === 'publish' ) ? 'publish' : 'draft';

  $sync_uid = fictioneer_hub_sync_sanitize_uid( $item['sync_uid'] ?? '' );

  if ( $sync_uid === '' ) {
    $sync_uid = fictioneer_hub_sync_generate_uid( 'st' );
  }

  $version_code = fictioneer_hub_sync_normalize_version( $item['version_code'] ?? '' );

  $postarr = array(
    'post_type' => 'fcn_story',
    'post_title' => (string) ( $item['title'] ?? '' ),
    'post_excerpt' => (string) ( $item['excerpt'] ?? '' ),
    'post_content' => (string) ( $item['content'] ?? '' )
  );

  if ( $row_status === 'update' ) {
    $postarr['ID'] = absint( $row['target_post_id'] ?? 0 );
    $post_id = wp_update_post( wp_slash( $postarr ), true );
  } else {
    $postarr['post_status'] = $post_status;
    $postarr['post_author'] = get_current_user_id() ?: 1;
    $post_id = wp_insert_post( wp_slash( $postarr ), true );
  }

  if ( is_wp_error( $post_id ) || ! $post_id ) {
    return is_wp_error( $post_id ) ? $post_id : new WP_Error( 'fcn_hub_story_save_failed', __( 'Could not save story item.', 'fictioneer' ) );
  }

  $meta = is_array( $item['meta'] ?? null ) ? $item['meta'] : [];

  update_post_meta( $post_id, '_fcn_sync_uid', wp_slash( $sync_uid ) );
  update_post_meta( $post_id, '_fcn_version_code', wp_slash( $version_code ) );
  update_post_meta( $post_id, 'fictioneer_story_status', wp_slash( (string) ( $meta['status'] ?? 'Ongoing' ) ) );
  update_post_meta( $post_id, 'fictioneer_story_rating', wp_slash( (string) ( $meta['rating'] ?? 'Everyone' ) ) );
  update_post_meta( $post_id, 'fictioneer_story_short_description', wp_slash( (string) ( $meta['short_description'] ?? '' ) ) );
  update_post_meta( $post_id, 'fictioneer_story_copyright_notice', wp_slash( (string) ( $meta['copyright_notice'] ?? '' ) ) );
  update_post_meta( $post_id, 'fictioneer_story_global_note', wp_slash( (string) ( $meta['global_note'] ?? '' ) ) );
  update_post_meta( $post_id, 'fictioneer_story_password_note', wp_slash( (string) ( $meta['password_note'] ?? '' ) ) );

  $source_meta = fictioneer_library_hub_sanitize_source_meta( $item['source_meta'] ?? [] );
  update_post_meta( $post_id, '_fcn_hub_source_meta', wp_slash( $source_meta ) );

  fictioneer_library_hub_apply_taxonomies( $post_id, is_array( $item['taxonomies'] ?? null ) ? $item['taxonomies'] : [] );

  return $post_id;
}

/**
 * Refresh caches once per affected story after a `stories` import batch.
 *
 * @param array $results  Step B apply summary including `applied` entries.
 * @param array $context  Context metadata.
 */

function fictioneer_stories_hub_after_apply( array $results, array $context ) : void {
  $story_ids = [];

  foreach ( (array) ( $results['applied'] ?? [] ) as $entry ) {
    $story_id = absint( $entry['post_id'] ?? 0 );

    if ( $story_id > 0 ) {
      $story_ids[ $story_id ] = true;
    }
  }

  foreach ( array_keys( $story_ids ) as $story_id ) {
    if ( function_exists( 'fictioneer_track_chapter_and_story_updates' ) ) {
      fictioneer_track_chapter_and_story_updates( $story_id );
    }

    delete_post_meta( $story_id, 'fictioneer_story_data_collection' );
    delete_post_meta( $story_id, 'fictioneer_story_chapter_index_html' );

    if ( function_exists( 'fictioneer_delete_cached_story_card' ) ) {
      fictioneer_delete_cached_story_card( $story_id );
    }
  }
}

// =============================================================================
// CHAPTERS MODULE (`fcn_chapter`)
// =============================================================================

/**
 * Build canonical export item for a single `fcn_chapter` post.
 *
 * Backfills `_fcn_sync_uid` on the linked parent story only if empty.
 *
 * @param WP_Post $post    Post object.
 * @param array   $module  Module configuration.
 *
 * @return array Canonical export item.
 */

function fictioneer_chapters_hub_export_item( WP_Post $post, array $module ) : array {
  $uid = fictioneer_hub_sync_sanitize_uid( get_post_meta( $post->ID, '_fcn_sync_uid', true ) );
  $version = fictioneer_hub_sync_normalize_version( get_post_meta( $post->ID, '_fcn_version_code', true ) );

  $story_id = function_exists( 'fictioneer_get_chapter_story_id' )
    ? absint( fictioneer_get_chapter_story_id( $post->ID ) )
    : absint( get_post_meta( $post->ID, 'fictioneer_chapter_story', true ) );

  $story_sync_uid = '';
  $chapter_order = fictioneer_library_hub_sanitize_chapter_order( get_post_meta( $post->ID, '_fcn_chapter_order', true ) );

  if ( $story_id > 0 && get_post_type( $story_id ) === 'fcn_story' ) {
    $story_sync_uid = fictioneer_hub_sync_sanitize_uid( get_post_meta( $story_id, '_fcn_sync_uid', true ) );

    if ( $story_sync_uid === '' ) {
      $story_sync_uid = fictioneer_hub_sync_generate_uid( 'st' );
      update_post_meta( $story_id, '_fcn_sync_uid', wp_slash( $story_sync_uid ) );
    }

    if ( $chapter_order === null ) {
      $story_chapters = get_post_meta( $story_id, 'fictioneer_story_chapters', true );

      if ( is_array( $story_chapters ) ) {
        $pos = array_search( strval( $post->ID ), array_map( 'strval', array_values( $story_chapters ) ), true );

        if ( $pos !== false ) {
          $chapter_order = (int) $pos;
        }
      }
    }
  }

  $rating_raw = (string) get_post_meta( $post->ID, 'fictioneer_chapter_rating', true );
  $rating = in_array( $rating_raw, fictioneer_library_hub_ratings(), true ) ? $rating_raw : '0';

  return array(
    'sync_uid' => $uid,
    'story_sync_uid' => $story_sync_uid,
    'chapter_order' => $chapter_order,
    'version_code' => $version,
    'title' => (string) $post->post_title,
    'excerpt' => (string) $post->post_excerpt,
    'content' => (string) $post->post_content,
    'meta' => array(
      'group' => (string) get_post_meta( $post->ID, 'fictioneer_chapter_group', true ),
      'prefix' => (string) get_post_meta( $post->ID, 'fictioneer_chapter_prefix', true ),
      'short_title' => (string) get_post_meta( $post->ID, 'fictioneer_chapter_short_title', true ),
      'list_title' => (string) get_post_meta( $post->ID, 'fictioneer_chapter_list_title', true ),
      'icon' => (string) get_post_meta( $post->ID, 'fictioneer_chapter_icon', true ),
      'text_icon' => fictioneer_library_hub_truncate( (string) get_post_meta( $post->ID, 'fictioneer_chapter_text_icon', true ), 10 ),
      'rating' => $rating,
      'warning' => fictioneer_library_hub_truncate( (string) get_post_meta( $post->ID, 'fictioneer_chapter_warning', true ), 48 ),
      'warning_notes' => (string) get_post_meta( $post->ID, 'fictioneer_chapter_warning_notes', true ),
      'foreword' => (string) get_post_meta( $post->ID, 'fictioneer_chapter_foreword', true ),
      'afterword' => (string) get_post_meta( $post->ID, 'fictioneer_chapter_afterword', true ),
      'password_note' => (string) get_post_meta( $post->ID, 'fictioneer_chapter_password_note', true )
    ),
    'taxonomies' => fictioneer_library_hub_export_taxonomies( $post->ID )
  );
}

/**
 * Sanitize an imported JSON item for `chapters`.
 *
 * @param array $raw     Raw decoded JSON item.
 * @param array $module  Module configuration.
 *
 * @return array Sanitized canonical item.
 */

function fictioneer_chapters_hub_sanitize_item( array $raw, array $module ) : array {
  $title = isset( $raw['title'] ) && is_string( $raw['title'] ) ? sanitize_text_field( $raw['title'] ) : '';
  $excerpt = isset( $raw['excerpt'] ) && is_string( $raw['excerpt'] ) ? sanitize_textarea_field( $raw['excerpt'] ) : '';
  $content = isset( $raw['content'] ) && is_string( $raw['content'] ) ? wp_kses_post( $raw['content'] ) : '';

  $sync_uid = fictioneer_hub_sync_sanitize_uid( $raw['sync_uid'] ?? '' );
  $story_sync_uid = fictioneer_hub_sync_sanitize_uid( $raw['story_sync_uid'] ?? '' );
  $chapter_order = fictioneer_library_hub_sanitize_chapter_order( $raw['chapter_order'] ?? null );
  $version_code = fictioneer_hub_sync_normalize_version( $raw['version_code'] ?? '' );

  $raw_meta = is_array( $raw['meta'] ?? null ) ? $raw['meta'] : [];

  $rating_raw = isset( $raw_meta['rating'] ) && is_string( $raw_meta['rating'] ) ? sanitize_text_field( $raw_meta['rating'] ) : '0';
  $rating = in_array( $rating_raw, fictioneer_library_hub_ratings(), true ) ? $rating_raw : '0';

  $text_icon = isset( $raw_meta['text_icon'] ) && is_string( $raw_meta['text_icon'] )
    ? fictioneer_library_hub_truncate( sanitize_text_field( $raw_meta['text_icon'] ), 10 )
    : '';

  $warning = isset( $raw_meta['warning'] ) && is_string( $raw_meta['warning'] )
    ? fictioneer_library_hub_truncate( sanitize_text_field( $raw_meta['warning'] ), 48 )
    : '';

  $meta = array(
    'group' => isset( $raw_meta['group'] ) && is_string( $raw_meta['group'] ) ? sanitize_text_field( $raw_meta['group'] ) : '',
    'prefix' => isset( $raw_meta['prefix'] ) && is_string( $raw_meta['prefix'] ) ? sanitize_text_field( $raw_meta['prefix'] ) : '',
    'short_title' => isset( $raw_meta['short_title'] ) && is_string( $raw_meta['short_title'] ) ? sanitize_text_field( $raw_meta['short_title'] ) : '',
    'list_title' => isset( $raw_meta['list_title'] ) && is_string( $raw_meta['list_title'] ) ? sanitize_text_field( $raw_meta['list_title'] ) : '',
    'icon' => isset( $raw_meta['icon'] ) && is_string( $raw_meta['icon'] ) ? sanitize_text_field( $raw_meta['icon'] ) : '',
    'text_icon' => $text_icon,
    'rating' => $rating,
    'warning' => $warning,
    'warning_notes' => isset( $raw_meta['warning_notes'] ) && is_string( $raw_meta['warning_notes'] ) ? sanitize_textarea_field( $raw_meta['warning_notes'] ) : '',
    'foreword' => isset( $raw_meta['foreword'] ) && is_string( $raw_meta['foreword'] ) ? wp_kses_post( $raw_meta['foreword'] ) : '',
    'afterword' => isset( $raw_meta['afterword'] ) && is_string( $raw_meta['afterword'] ) ? wp_kses_post( $raw_meta['afterword'] ) : '',
    'password_note' => isset( $raw_meta['password_note'] ) && is_string( $raw_meta['password_note'] ) ? wp_kses_post( $raw_meta['password_note'] ) : ''
  );

  return array(
    'sync_uid' => $sync_uid,
    'story_sync_uid' => $story_sync_uid,
    'chapter_order' => $chapter_order,
    'version_code' => $version_code,
    'title' => $title,
    'excerpt' => $excerpt,
    'content' => $content,
    'meta' => $meta,
    'taxonomies' => fictioneer_library_hub_sanitize_taxonomies( $raw['taxonomies'] ?? [] )
  );
}

/**
 * Validate `story_sync_uid` during Step A chapter import preview.
 *
 * @param array $row_preview    Preview row built by the core engine.
 * @param array $item           Sanitized incoming item.
 * @param array $matched_posts  Core match results.
 * @param array $context        Hook context.
 *
 * @return array Validation override/resolved metadata.
 */

function fictioneer_chapters_hub_validate_row( array $row_preview, array $item, array $matched_posts, array $context ) : array {
  $story_sync_uid = fictioneer_hub_sync_sanitize_uid( $item['story_sync_uid'] ?? '' );

  if ( $story_sync_uid === '' ) {
    return array(
      'status' => 'conflict',
      'reason' => __( 'Missing or invalid story_sync_uid (parent story required).', 'fictioneer' )
    );
  }

  $story_ids = fictioneer_library_hub_find_stories_by_uid( $story_sync_uid );

  if ( count( $story_ids ) === 0 ) {
    return array(
      'status' => 'conflict',
      'reason' => sprintf( __( 'No non-trashed Story found with sync_uid "%s". Import the Story first.', 'fictioneer' ), $story_sync_uid )
    );
  }

  if ( count( $story_ids ) > 1 ) {
    return array(
      'status' => 'conflict',
      'reason' => sprintf(
        __( 'Ambiguous story_sync_uid "%1$s": multiple Stories match (%2$s).', 'fictioneer' ),
        $story_sync_uid,
        implode( ', ', $story_ids )
      )
    );
  }

  $story_id = $story_ids[0];
  $story_title = (string) get_the_title( $story_id );

  return array(
    'reason' => sprintf( __( 'Story: %1$s (#%2$d)', 'fictioneer' ), $story_title, $story_id ),
    'resolved' => array(
      'story_id' => $story_id,
      'story_title' => $story_title,
      'story_sync_uid' => $story_sync_uid
    )
  );
}

/**
 * Apply a verified preview row to create or update an `fcn_chapter` post.
 *
 * Story <-> Chapter list rebuilding and cache refreshes run once in
 * `fictioneer_chapters_hub_after_apply()`.
 *
 * @param array  $row            Verified preview row.
 * @param string $target_status  Status for newly created posts (`draft` or `publish`).
 * @param array  $module         Module configuration.
 *
 * @return array|WP_Error Result array with post/story linkage info, or WP_Error.
 */

function fictioneer_chapters_hub_apply_item( array $row, $target_status, array $module ) {
  $item = is_array( $row['item'] ?? null ) ? $row['item'] : [];
  $row_status = (string) ( $row['status'] ?? 'invalid' );
  $post_status = ( $target_status === 'publish' ) ? 'publish' : 'draft';

  $story_sync_uid = fictioneer_hub_sync_sanitize_uid( $item['story_sync_uid'] ?? '' );
  $story_matches = fictioneer_library_hub_find_stories_by_uid( $story_sync_uid );

  if ( count( $story_matches ) !== 1 ) {
    return new WP_Error(
      'fcn_hub_story_unresolved',
      sprintf( __( 'Could not resolve unique parent Story for story_sync_uid "%s".', 'fictioneer' ), $story_sync_uid )
    );
  }

  $story_id = $story_matches[0];
  $old_story_id = 0;

  $sync_uid = fictioneer_hub_sync_sanitize_uid( $item['sync_uid'] ?? '' );

  if ( $sync_uid === '' ) {
    $sync_uid = fictioneer_hub_sync_generate_uid( 'ch' );
  }

  $version_code = fictioneer_hub_sync_normalize_version( $item['version_code'] ?? '' );
  $chapter_order = fictioneer_library_hub_sanitize_chapter_order( $item['chapter_order'] ?? null );

  $postarr = array(
    'post_type' => 'fcn_chapter',
    'post_title' => (string) ( $item['title'] ?? '' ),
    'post_excerpt' => (string) ( $item['excerpt'] ?? '' ),
    'post_content' => (string) ( $item['content'] ?? '' )
  );

  fictioneer_chapters_hub_sync_in_progress( true );

  try {
    if ( $row_status === 'update' ) {
      $target_id = absint( $row['target_post_id'] ?? 0 );
      $old_story_id = function_exists( 'fictioneer_get_chapter_story_id' )
        ? absint( fictioneer_get_chapter_story_id( $target_id ) )
        : absint( get_post_meta( $target_id, 'fictioneer_chapter_story', true ) );
      $postarr['ID'] = $target_id;
      $post_id = wp_update_post( wp_slash( $postarr ), true );
    } else {
      $postarr['post_status'] = $post_status;
      $postarr['post_author'] = get_current_user_id() ?: 1;
      $post_id = wp_insert_post( wp_slash( $postarr ), true );
    }
  } finally {
    fictioneer_chapters_hub_sync_in_progress( false );
  }

  if ( is_wp_error( $post_id ) || ! $post_id ) {
    return is_wp_error( $post_id ) ? $post_id : new WP_Error( 'fcn_hub_chapter_save_failed', __( 'Could not save chapter item.', 'fictioneer' ) );
  }

  $meta = is_array( $item['meta'] ?? null ) ? $item['meta'] : [];

  update_post_meta( $post_id, '_fcn_sync_uid', wp_slash( $sync_uid ) );
  update_post_meta( $post_id, '_fcn_version_code', wp_slash( $version_code ) );

  if ( $chapter_order === null ) {
    delete_post_meta( $post_id, '_fcn_chapter_order' );
  } else {
    update_post_meta( $post_id, '_fcn_chapter_order', $chapter_order );
  }

  update_post_meta( $post_id, 'fictioneer_chapter_group', wp_slash( (string) ( $meta['group'] ?? '' ) ) );
  update_post_meta( $post_id, 'fictioneer_chapter_prefix', wp_slash( (string) ( $meta['prefix'] ?? '' ) ) );
  update_post_meta( $post_id, 'fictioneer_chapter_short_title', wp_slash( (string) ( $meta['short_title'] ?? '' ) ) );
  update_post_meta( $post_id, 'fictioneer_chapter_list_title', wp_slash( (string) ( $meta['list_title'] ?? '' ) ) );
  update_post_meta( $post_id, 'fictioneer_chapter_icon', wp_slash( (string) ( $meta['icon'] ?? '' ) ) );
  update_post_meta( $post_id, 'fictioneer_chapter_text_icon', wp_slash( (string) ( $meta['text_icon'] ?? '' ) ) );
  update_post_meta( $post_id, 'fictioneer_chapter_rating', wp_slash( (string) ( $meta['rating'] ?? '0' ) ) );
  update_post_meta( $post_id, 'fictioneer_chapter_warning', wp_slash( (string) ( $meta['warning'] ?? '' ) ) );
  update_post_meta( $post_id, 'fictioneer_chapter_warning_notes', wp_slash( (string) ( $meta['warning_notes'] ?? '' ) ) );
  update_post_meta( $post_id, 'fictioneer_chapter_foreword', wp_slash( (string) ( $meta['foreword'] ?? '' ) ) );
  update_post_meta( $post_id, 'fictioneer_chapter_afterword', wp_slash( (string) ( $meta['afterword'] ?? '' ) ) );
  update_post_meta( $post_id, 'fictioneer_chapter_password_note', wp_slash( (string) ( $meta['password_note'] ?? '' ) ) );

  fictioneer_library_hub_apply_taxonomies( $post_id, is_array( $item['taxonomies'] ?? null ) ? $item['taxonomies'] : [] );

  return array(
    'post_id' => $post_id,
    'story_id' => $story_id,
    'old_story_id' => $old_story_id,
    'chapter_order' => $chapter_order
  );
}

/**
 * Re-entrancy guard tracking whether a Hub Sync chapter batch apply is active.
 *
 * @param bool|null $set  Optional flag value to set.
 *
 * @return bool True while batch apply / rebuild is running.
 */

function fictioneer_chapters_hub_sync_in_progress( ?bool $set = null ) : bool {
  static $active = false;

  if ( $set !== null ) {
    $active = $set;
  }

  return $active;
}

/**
 * Rebuild, filter, stably sort `fictioneer_story_chapters`, and purge story caches.
 *
 * @param int   $story_id           Parent `fcn_story` post ID.
 * @param array $chapter_additions  Optional chapter IDs to merge into the list.
 * @param bool  $only_if_changed    Skip meta writes and cache purges when unchanged.
 *
 * @return bool True if the story chapter list was updated and caches purged.
 */

function fictioneer_chapters_hub_rebuild_story( int $story_id, array $chapter_additions = [], bool $only_if_changed = false ) : bool {
  if ( $story_id < 1 || get_post_type( $story_id ) !== 'fcn_story' ) {
    return false;
  }

  $existing = function_exists( 'fictioneer_get_story_chapter_ids' )
    ? fictioneer_get_story_chapter_ids( $story_id )
    : get_post_meta( $story_id, 'fictioneer_story_chapters', true );

  if ( ! is_array( $existing ) ) {
    $existing = [];
  }

  $current_list = array_values( array_map( 'strval', array_filter( array_map( 'absint', $existing ) ) ) );
  $merged = array_merge( $existing, $chapter_additions );
  $valid_ids = Sanitizer_Admin::filter_valid_chapter_ids( $story_id, $merged );

  $order_map = [];

  foreach ( $valid_ids as $cid ) {
    $cid = absint( $cid );
    $order_map[ $cid ] = fictioneer_library_hub_sanitize_chapter_order( get_post_meta( $cid, '_fcn_chapter_order', true ) );
  }

  $sorted_chapters = fictioneer_library_hub_stable_sort_chapters( $valid_ids, $order_map );

  if ( $only_if_changed && $current_list === $sorted_chapters ) {
    return false;
  }

  if ( empty( $sorted_chapters ) ) {
    delete_post_meta( $story_id, 'fictioneer_story_chapters' );
  } else {
    update_post_meta( $story_id, 'fictioneer_story_chapters', $sorted_chapters );
    update_post_meta( $story_id, 'fictioneer_chapters_modified', current_time( 'mysql', true ) );
  }

  if ( function_exists( 'fictioneer_track_chapter_and_story_updates' ) ) {
    fictioneer_track_chapter_and_story_updates( $story_id );
  }

  delete_post_meta( $story_id, 'fictioneer_story_data_collection' );
  delete_post_meta( $story_id, 'fictioneer_story_chapter_index_html' );

  if ( function_exists( 'fictioneer_delete_cached_story_card' ) ) {
    fictioneer_delete_cached_story_card( $story_id );
  }

  return true;
}

/**
 * Rebuild Story <-> Chapter links, sort by `_fcn_chapter_order`, and refresh caches once per story.
 *
 * @param array $results  Step B apply summary including `applied` entries.
 * @param array $context  Context metadata.
 */

function fictioneer_chapters_hub_after_apply( array $results, array $context ) : void {
  $affected_stories = [];
  $story_additions = [];

  fictioneer_chapters_hub_sync_in_progress( true );

  try {
    foreach ( (array) ( $results['applied'] ?? [] ) as $entry ) {
      $res = is_array( $entry['result'] ?? null ) ? $entry['result'] : [];
      $chapter_id = absint( $res['post_id'] ?? ( $entry['post_id'] ?? 0 ) );
      $story_id = absint( $res['story_id'] ?? 0 );
      $old_story_id = absint( $res['old_story_id'] ?? 0 );

      if ( $chapter_id < 1 || $story_id < 1 ) {
        continue;
      }

      // If chapter moved from another story, detach from the old story first
      if ( $old_story_id > 0 && $old_story_id !== $story_id ) {
        if ( function_exists( 'fictioneer_remove_chapter_from_story' ) ) {
          fictioneer_remove_chapter_from_story( $chapter_id );
        }

        $affected_stories[ $old_story_id ] = true;
      }

      // Link chapter to its resolved parent story before filtering story chapters
      update_post_meta( $chapter_id, 'fictioneer_chapter_story', strval( $story_id ) );

      if ( function_exists( 'fictioneer_set_chapter_story_parent' ) ) {
        fictioneer_set_chapter_story_parent( $chapter_id, $story_id );
      }

      $affected_stories[ $story_id ] = true;
      $story_additions[ $story_id ][] = $chapter_id;
    }

    foreach ( array_keys( $affected_stories ) as $story_id ) {
      fictioneer_chapters_hub_rebuild_story( $story_id, $story_additions[ $story_id ] ?? [], false );
    }
  } finally {
    fictioneer_chapters_hub_sync_in_progress( false );
  }
}

/**
 * Link and sort a Hub-synced chapter into its parent story when published or made private.
 *
 * Covers full editor publishes, Quick Edit, and Bulk Edit without altering manual non-Hub chapters.
 *
 * @param string  $new_status  New post status.
 * @param string  $old_status  Previous post status.
 * @param WP_Post $post        Post object.
 */

function fictioneer_chapters_hub_transition_post_status( $new_status, $old_status, $post ) : void {
  if ( fictioneer_chapters_hub_sync_in_progress() ) {
    return;
  }

  if ( ! ( $post instanceof WP_Post ) || $post->post_type !== 'fcn_chapter' ) {
    return;
  }

  if (
    wp_is_post_revision( $post->ID ) ||
    wp_is_post_autosave( $post->ID ) ||
    ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE )
  ) {
    return;
  }

  if ( $new_status === $old_status || ! in_array( $new_status, [ 'publish', 'private' ], true ) ) {
    return;
  }

  $sync_uid = get_post_meta( $post->ID, '_fcn_sync_uid', true );
  $chapter_order = get_post_meta( $post->ID, '_fcn_chapter_order', true );
  $has_uid = is_scalar( $sync_uid ) && trim( (string) $sync_uid ) !== '';
  $has_order = is_scalar( $chapter_order ) && trim( (string) $chapter_order ) !== '';

  if ( ! $has_uid && ! $has_order ) {
    return;
  }

  $story_id = absint( get_post_meta( $post->ID, 'fictioneer_chapter_story', true ) );
  $story_status = $story_id > 0 ? get_post_status( $story_id ) : false;

  if (
    $story_id < 1 ||
    get_post_type( $story_id ) !== 'fcn_story' ||
    ! is_string( $story_status ) ||
    in_array( $story_status, [ 'trash', 'auto-draft' ], true )
  ) {
    return;
  }

  fictioneer_chapters_hub_sync_in_progress( true );

  try {
    fictioneer_chapters_hub_rebuild_story( $story_id, [ absint( $post->ID ) ], true );
  } finally {
    fictioneer_chapters_hub_sync_in_progress( false );
  }
}
add_action( 'transition_post_status', 'fictioneer_chapters_hub_transition_post_status', 20, 3 );

// =============================================================================
// MODULE REGISTRATION
// =============================================================================

/**
 * Register `stories` and `chapters` modules with the shared Hub Sync engine.
 */

function fictioneer_library_hub_register_modules() {
  fictioneer_hub_sync_register_module(
    'stories',
    array(
      'post_type' => 'fcn_story',
      'menu_parent' => 'edit.php?post_type=fcn_story',
      'label' => __( 'Stories', 'fictioneer' ),
      'meta_key' => '',
      'uid_meta' => '_fcn_sync_uid',
      'version_meta' => '_fcn_version_code',
      'uid_prefix' => 'st',
      'taxonomies' => fictioneer_library_hub_taxonomies(),
      'sanitize_callback' => 'fictioneer_stories_hub_sanitize_item',
      'export_callback' => 'fictioneer_stories_hub_export_item',
      'apply_callback' => 'fictioneer_stories_hub_apply_item',
      'hash_callback' => 'fictioneer_hub_sync_compute_hash',
      'after_apply_callback' => 'fictioneer_stories_hub_after_apply'
    )
  );

  fictioneer_hub_sync_register_module(
    'chapters',
    array(
      'post_type' => 'fcn_chapter',
      'menu_parent' => 'edit.php?post_type=fcn_chapter',
      'label' => __( 'Chapters', 'fictioneer' ),
      'meta_key' => '',
      'uid_meta' => '_fcn_sync_uid',
      'version_meta' => '_fcn_version_code',
      'uid_prefix' => 'ch',
      'taxonomies' => fictioneer_library_hub_taxonomies(),
      'sanitize_callback' => 'fictioneer_chapters_hub_sanitize_item',
      'export_callback' => 'fictioneer_chapters_hub_export_item',
      'apply_callback' => 'fictioneer_chapters_hub_apply_item',
      'hash_callback' => 'fictioneer_hub_sync_compute_hash',
      'validate_row_callback' => 'fictioneer_chapters_hub_validate_row',
      'after_apply_callback' => 'fictioneer_chapters_hub_after_apply'
    )
  );
}
add_action( 'init', 'fictioneer_library_hub_register_modules', 10 );
