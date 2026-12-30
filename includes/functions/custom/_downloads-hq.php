<?php
/**
 * Downloads HQ (fcn_download CPT)
 *
 * Provides a standalone `fcn_download` custom post type with cover image
 * (Featured Image), book/resource metadata, download links repeater,
 * Copy Shortcode sidebar/column UI, `[fictioneer_download]` shortcode,
 * and singular auto-append card rendering.
 *
 * @package WordPress
 * @subpackage Fictioneer
 * @since 5.35.5
 */

defined( 'ABSPATH' ) OR exit;

// =============================================================================
// CONSTANTS & HELPERS
// =============================================================================

if ( ! defined( 'FICTIONEER_DOWNLOAD_MAX_LINKS' ) ) {
  define( 'FICTIONEER_DOWNLOAD_MAX_LINKS', 10 );
}

/**
 * Return asset version using filemtime() with theme version fallback.
 *
 * @param string $relative_path  Path relative to theme directory.
 *
 * @return string|int Modification timestamp or theme version string.
 */

function fictioneer_downloads_hq_asset_version( $relative_path ) {
  $file = FICTIONEER_THEME_DIR . ltrim( $relative_path, '/' );

  if ( file_exists( $file ) ) {
    return (int) filemtime( $file );
  }

  return FICTIONEER_VERSION;
}

/**
 * Return default `fictioneer_download_data` meta structure.
 *
 * @return array Default meta array.
 */

function fictioneer_downloads_hq_defaults() : array {
  return array(
    'sync_uid' => '',
    'version_code' => '1.0.0',
    'author' => '',
    'edition' => '',
    'isbn' => '',
    'publisher' => '',
    'pub_date' => '',
    'language' => '',
    'length' => '',
    'format' => '',
    'file_size' => '',
    'note' => '',
    'downloads' => []
  );
}

/**
 * Retrieve normalized download item data for an `fcn_download` post.
 *
 * @param int $post_id  Post ID.
 *
 * @return array Normalized data array.
 */

function fictioneer_downloads_hq_get_data( $post_id ) : array {
  $defaults = fictioneer_downloads_hq_defaults();
  $stored = get_post_meta( $post_id, 'fictioneer_download_data', true );
  $mirrored_uid = fictioneer_hub_sync_sanitize_uid( get_post_meta( $post_id, '_fcn_sync_uid', true ) );
  $raw_mirrored_version = get_post_meta( $post_id, '_fcn_version_code', true );

  if ( ! is_array( $stored ) ) {
    $defaults['sync_uid'] = $mirrored_uid;
    $defaults['version_code'] = fictioneer_hub_sync_normalize_version( $raw_mirrored_version );
    return $defaults;
  }

  $data = array_merge( $defaults, array_intersect_key( $stored, $defaults ) );
  $text_keys = ['author', 'edition', 'isbn', 'publisher', 'pub_date', 'language', 'length', 'format', 'file_size', 'note'];

  foreach ( $text_keys as $key ) {
    $data[ $key ] = is_string( $data[ $key ] ) ? $data[ $key ] : '';
  }

  $stored_uid = fictioneer_hub_sync_sanitize_uid( $data['sync_uid'] );
  $data['sync_uid'] = $mirrored_uid !== '' ? $mirrored_uid : $stored_uid;

  $version_source = ( is_string( $raw_mirrored_version ) && trim( $raw_mirrored_version ) !== '' )
    ? $raw_mirrored_version
    : ( is_string( $data['version_code'] ) ? $data['version_code'] : '' );
  $data['version_code'] = fictioneer_hub_sync_normalize_version( $version_source );

  $downloads = [];

  if ( is_array( $data['downloads'] ) ) {
    foreach ( $data['downloads'] as $row ) {
      if ( count( $downloads ) >= FICTIONEER_DOWNLOAD_MAX_LINKS ) {
        break;
      }

      if ( ! is_array( $row ) ) {
        continue;
      }

      $url = fictioneer_resource_card_validate_url( $row['url'] ?? '' );

      if ( $url === '' ) {
        continue;
      }

      $downloads[] = array(
        'label' => is_string( $row['label'] ?? null ) ? $row['label'] : '',
        'url' => $url,
        'format' => is_string( $row['format'] ?? null ) ? $row['format'] : '',
        'size' => is_string( $row['size'] ?? null ) ? $row['size'] : '',
        'new_tab' => ! empty( $row['new_tab'] )
      );
    }
  }

  $data['downloads'] = $downloads;

  return $data;
}

/**
 * Track which `fcn_download` IDs have already rendered in the current request.
 *
 * @param int|null $post_id  Post ID to query or mark rendered.
 * @param bool     $mark     Whether to record the post ID as rendered.
 *
 * @return bool True if the given post ID has already been rendered.
 */

function fictioneer_downloads_hq_rendered_tracker( $post_id = null, $mark = false ) : bool {
  static $rendered = [];

  if ( $post_id === null ) {
    return false;
  }

  $post_id = absint( $post_id );

  if ( $post_id < 1 ) {
    return false;
  }

  if ( $mark ) {
    $rendered[ $post_id ] = true;
  }

  return ! empty( $rendered[ $post_id ] );
}

// =============================================================================
// CUSTOM POST TYPE: FCN_DOWNLOAD
// =============================================================================

/**
 * Register custom post type `fcn_download` (Downloads HQ).
 */

function fictioneer_fcn_download_post_type() {
  $labels = array(
    'name'                  => __( 'Downloads', 'fictioneer' ),
    'singular_name'         => __( 'Download', 'fictioneer' ),
    'menu_name'             => __( 'Downloads', 'fictioneer' ),
    'archives'              => __( 'Download Archives', 'fictioneer' ),
    'attributes'            => __( 'Download Attributes', 'fictioneer' ),
    'all_items'             => __( 'All Downloads', 'fictioneer' ),
    'add_new_item'          => __( 'Add New Download', 'fictioneer' ),
    'new_item'              => __( 'New Download', 'fictioneer' ),
    'edit_item'             => __( 'Edit Download', 'fictioneer' ),
    'update_item'           => __( 'Update Download', 'fictioneer' ),
    'view_item'             => __( 'View Download', 'fictioneer' ),
    'view_items'            => __( 'View Downloads', 'fictioneer' ),
    'search_items'          => __( 'Search Downloads', 'fictioneer' ),
    'not_found'             => __( 'No downloads found', 'fictioneer' ),
    'not_found_in_trash'    => __( 'No downloads found in Trash', 'fictioneer' ),
    'featured_image'        => __( 'Cover Image', 'fictioneer' ),
    'set_featured_image'    => __( 'Set cover image', 'fictioneer' ),
    'remove_featured_image' => __( 'Remove cover image', 'fictioneer' ),
    'use_featured_image'    => __( 'Use as cover image', 'fictioneer' ),
    'insert_into_item'      => __( 'Insert into download', 'fictioneer' ),
    'uploaded_to_this_item' => __( 'Uploaded to this download', 'fictioneer' ),
    'items_list'            => __( 'Downloads list', 'fictioneer' ),
    'items_list_navigation' => __( 'Downloads list navigation', 'fictioneer' ),
    'filter_items_list'     => __( 'Filter downloads list', 'fictioneer' )
  );

  $args = array(
    'label'               => __( 'Download', 'fictioneer' ),
    'labels'              => $labels,
    'menu_icon'           => 'dashicons-download',
    'supports'            => ['title', 'author', 'editor', 'excerpt', 'thumbnail'],
    'taxonomies'          => ['category', 'post_tag', 'fcn_genre'],
    'hierarchical'        => false,
    'public'              => true,
    'rewrite'             => array( 'slug' => 'download', 'with_front' => false ),
    'show_in_rest'        => true,
    'show_ui'             => true,
    'show_in_menu'        => true,
    'menu_position'       => 9,
    'show_in_admin_bar'   => true,
    'show_in_nav_menus'   => true,
    'can_export'          => true,
    'has_archive'         => false,
    'exclude_from_search' => false,
    'publicly_queryable'  => true,
    'capability_type'     => 'post',
    'map_meta_cap'        => true
  );

  register_post_type( 'fcn_download', $args );
}
add_action( 'init', 'fictioneer_fcn_download_post_type', 0 );

// =============================================================================
// ADMIN LIST TABLE COLUMN
// =============================================================================

/**
 * Add Shortcode column to `Downloads → All Downloads`.
 *
 * @param array $columns  Existing column headers.
 *
 * @return array Updated column headers.
 */

function fictioneer_downloads_hq_add_shortcode_column( array $columns ) : array {
  $updated = [];

  foreach ( $columns as $key => $label ) {
    if ( $key === 'date' ) {
      $updated['fictioneer_download_version'] = __( 'Version', 'fictioneer' );
      $updated['fictioneer_download_shortcode'] = __( 'Shortcode', 'fictioneer' );
    }

    $updated[ $key ] = $label;
  }

  if ( ! isset( $updated['fictioneer_download_version'] ) ) {
    $updated['fictioneer_download_version'] = __( 'Version', 'fictioneer' );
  }

  if ( ! isset( $updated['fictioneer_download_shortcode'] ) ) {
    $updated['fictioneer_download_shortcode'] = __( 'Shortcode', 'fictioneer' );
  }

  return $updated;
}
add_filter( 'manage_fcn_download_posts_columns', 'fictioneer_downloads_hq_add_shortcode_column' );

/**
 * Render Version and Shortcode columns on `Downloads → All Downloads`.
 *
 * @param string $column   Column key.
 * @param int    $post_id  Post ID.
 */

function fictioneer_downloads_hq_render_shortcode_column( $column, $post_id ) {
  $post_id = absint( $post_id );

  if ( $column === 'fictioneer_download_version' ) {
    $data = fictioneer_downloads_hq_get_data( $post_id );
    $uid = (string) $data['sync_uid'];
    $short_uid = strlen( $uid ) > 14 ? substr( $uid, 0, 14 ) . '…' : $uid;
    ?>
    <span class="fcn-dl-version-col__badge"><?php echo esc_html( $data['version_code'] ); ?></span>
    <?php if ( $uid !== '' ) : ?>
      <span class="fcn-dl-version-col__uid" title="<?php echo esc_attr( $uid ); ?>"><?php echo esc_html( $short_uid ); ?></span>
    <?php endif; ?>
    <?php
    return;
  }

  if ( $column !== 'fictioneer_download_shortcode' ) {
    return;
  }

  $shortcode = sprintf( '[fictioneer_download id="%d"]', $post_id );
  ?>
  <div class="fcn-dl-shortcode fcn-dl-shortcode--column" data-fcn-dl-copy-wrap>
    <input
      type="text"
      class="fcn-dl-shortcode__input"
      value="<?php echo esc_attr( $shortcode ); ?>"
      readonly
      aria-label="<?php esc_attr_e( 'Download shortcode', 'fictioneer' ); ?>"
      data-fcn-dl-copy-source
    >
    <button type="button" class="button button-small fcn-dl-shortcode__button" data-fcn-dl-copy>
      <?php esc_html_e( 'Copy', 'fictioneer' ); ?>
    </button>
    <span class="fcn-dl-shortcode__status" aria-live="polite" data-fcn-dl-copy-status></span>
  </div>
  <?php
}
add_action( 'manage_fcn_download_posts_custom_column', 'fictioneer_downloads_hq_render_shortcode_column', 10, 2 );

// =============================================================================
// ADMIN ASSETS & META BOXES
// =============================================================================

/**
 * Enqueue admin CSS, JS, and media picker only on `fcn_download` screens.
 *
 * Reuses `resource-card-admin.css` and `resource-card-admin.js` on edit screens
 * because their `data-fcn-rc-*` selectors and `#fcn-rc-row-template` are generic.
 *
 * @param string $hook  Current admin page hook suffix.
 */

function fictioneer_downloads_hq_admin_assets( $hook ) {
  if ( $hook !== 'post.php' && $hook !== 'post-new.php' && $hook !== 'edit.php' ) {
    return;
  }

  $screen = get_current_screen();

  if ( ! $screen || $screen->post_type !== 'fcn_download' ) {
    return;
  }

  wp_enqueue_style(
    'fictioneer-downloads-hq-admin',
    get_template_directory_uri() . '/assets/css/downloads-hq.css',
    [],
    fictioneer_downloads_hq_asset_version( 'assets/css/downloads-hq.css' )
  );

  wp_enqueue_script(
    'fictioneer-downloads-hq-admin',
    get_template_directory_uri() . '/assets/js/downloads-hq-admin.js',
    [],
    fictioneer_downloads_hq_asset_version( 'assets/js/downloads-hq-admin.js' ),
    true
  );

  wp_localize_script(
    'fictioneer-downloads-hq-admin',
    'fcnDownloadsHqAdmin',
    array(
      'copiedText' => __( 'Copied!', 'fictioneer' ),
      'copyFailedText' => __( 'Press Ctrl+C to copy', 'fictioneer' )
    )
  );

  if ( $hook === 'post.php' || $hook === 'post-new.php' ) {
    wp_enqueue_media();

    wp_enqueue_style(
      'fictioneer-resource-card-admin',
      get_template_directory_uri() . '/assets/css/resource-card-admin.css',
      [],
      fictioneer_downloads_hq_asset_version( 'assets/css/resource-card-admin.css' )
    );

    wp_enqueue_script(
      'fictioneer-resource-card-admin',
      get_template_directory_uri() . '/assets/js/resource-card-admin.js',
      [],
      fictioneer_downloads_hq_asset_version( 'assets/js/resource-card-admin.js' ),
      true
    );

    wp_localize_script(
      'fictioneer-resource-card-admin',
      'fcnResourceCardAdmin',
      array(
        'maxRows' => FICTIONEER_DOWNLOAD_MAX_LINKS,
        'mediaTitle' => __( 'Select Download File', 'fictioneer' ),
        'mediaButton' => __( 'Use File', 'fictioneer' )
      )
    );

    wp_enqueue_script(
      'fictioneer-hub-sync-admin',
      get_template_directory_uri() . '/assets/js/hub-sync-admin.js',
      [],
      fictioneer_downloads_hq_asset_version( 'assets/js/hub-sync-admin.js' ),
      true
    );
  }
}
add_action( 'admin_enqueue_scripts', 'fictioneer_downloads_hq_admin_assets' );

/**
 * Register meta boxes for `fcn_download`.
 */

function fictioneer_register_downloads_hq_metaboxes() {
  add_meta_box(
    'fictioneer-download-details',
    __( 'Download Details & Files', 'fictioneer' ),
    'fictioneer_render_download_details_metabox',
    'fcn_download',
    'normal',
    'default'
  );

  add_meta_box(
    'fictioneer-download-shortcode',
    __( 'Shortcode & ID', 'fictioneer' ),
    'fictioneer_render_download_shortcode_metabox',
    'fcn_download',
    'side',
    'high'
  );
}
add_action( 'add_meta_boxes', 'fictioneer_register_downloads_hq_metaboxes' );

/**
 * Render one download row inside the `fcn_download` repeater.
 *
 * Uses `data-fcn-rc-*` attributes so `resource-card-admin.js` drives add/remove
 * and the WordPress media picker without duplicating repeater code.
 *
 * @param int|string $index  Row index or `__INDEX__` template token.
 * @param array      $row    Row field values.
 */

function fictioneer_render_download_item_row( $index, array $row = [] ) {
  $label = (string) ( $row['label'] ?? '' );
  $url = (string) ( $row['url'] ?? '' );
  $format = (string) ( $row['format'] ?? '' );
  $size = (string) ( $row['size'] ?? '' );
  $new_tab = ! empty( $row['new_tab'] );
  $idx_attr = esc_attr( (string) $index );
  ?>
  <div class="fcn-rc-admin__row" data-fcn-rc-row>
    <div class="fcn-rc-admin__row-grid">
      <div class="fcn-rc-admin__field">
        <label class="fcn-rc-admin__label" for="fcn-dl-row-label-<?php echo $idx_attr; ?>">
          <?php esc_html_e( 'Label', 'fictioneer' ); ?>
        </label>
        <input
          type="text"
          id="fcn-dl-row-label-<?php echo $idx_attr; ?>"
          name="fictioneer_download_data[downloads][<?php echo $idx_attr; ?>][label]"
          value="<?php echo esc_attr( $label ); ?>"
          placeholder="<?php esc_attr_e( 'e.g. EPUB or Download EPUB', 'fictioneer' ); ?>"
          class="widefat"
          data-fcn-rc-field="label"
        >
      </div>
      <div class="fcn-rc-admin__field fcn-rc-admin__field--url">
        <label class="fcn-rc-admin__label" for="fcn-dl-row-url-<?php echo $idx_attr; ?>">
          <?php esc_html_e( 'URL (http/https)', 'fictioneer' ); ?>
        </label>
        <div class="fcn-rc-admin__url-wrap">
          <input
            type="url"
            id="fcn-dl-row-url-<?php echo $idx_attr; ?>"
            name="fictioneer_download_data[downloads][<?php echo $idx_attr; ?>][url]"
            value="<?php echo esc_attr( $url ); ?>"
            placeholder="https://..."
            class="widefat"
            data-fcn-rc-field="url"
          >
          <button type="button" class="button" data-fcn-rc-media>
            <?php esc_html_e( 'Media', 'fictioneer' ); ?>
          </button>
        </div>
      </div>
      <div class="fcn-rc-admin__field">
        <label class="fcn-rc-admin__label" for="fcn-dl-row-format-<?php echo $idx_attr; ?>">
          <?php esc_html_e( 'Format', 'fictioneer' ); ?>
        </label>
        <input
          type="text"
          id="fcn-dl-row-format-<?php echo $idx_attr; ?>"
          name="fictioneer_download_data[downloads][<?php echo $idx_attr; ?>][format]"
          value="<?php echo esc_attr( $format ); ?>"
          placeholder="<?php esc_attr_e( 'EPUB, PDF', 'fictioneer' ); ?>"
          class="widefat"
          data-fcn-rc-field="format"
        >
      </div>
      <div class="fcn-rc-admin__field">
        <label class="fcn-rc-admin__label" for="fcn-dl-row-size-<?php echo $idx_attr; ?>">
          <?php esc_html_e( 'Size', 'fictioneer' ); ?>
        </label>
        <input
          type="text"
          id="fcn-dl-row-size-<?php echo $idx_attr; ?>"
          name="fictioneer_download_data[downloads][<?php echo $idx_attr; ?>][size]"
          value="<?php echo esc_attr( $size ); ?>"
          placeholder="<?php esc_attr_e( 'e.g. 1.4 MB', 'fictioneer' ); ?>"
          class="widefat"
          data-fcn-rc-field="size"
        >
      </div>
    </div>
    <div class="fcn-rc-admin__row-actions">
      <label class="fcn-rc-admin__checkbox">
        <input
          type="checkbox"
          name="fictioneer_download_data[downloads][<?php echo $idx_attr; ?>][new_tab]"
          value="1"
          <?php checked( $new_tab ); ?>
        >
        <span><?php esc_html_e( 'Open in new tab', 'fictioneer' ); ?></span>
      </label>
      <button type="button" class="button button-link-delete" data-fcn-rc-remove>
        <?php esc_html_e( 'Remove', 'fictioneer' ); ?>
      </button>
    </div>
  </div>
  <?php
}

/**
 * Render the main "Download Details & Files" meta box.
 *
 * @param WP_Post $post  Current post object.
 */

function fictioneer_render_download_details_metabox( $post ) {
  $data = fictioneer_downloads_hq_get_data( $post->ID );

  wp_nonce_field( "fcn_download_{$post->ID}", 'fictioneer_download_nonce' );

  $text_fields = array(
    'author' => __( 'Author', 'fictioneer' ),
    'edition' => __( 'Edition', 'fictioneer' ),
    'isbn' => __( 'ISBN', 'fictioneer' ),
    'publisher' => __( 'Publisher', 'fictioneer' ),
    'pub_date' => __( 'Publication Date', 'fictioneer' ),
    'language' => __( 'Language', 'fictioneer' ),
    'length' => __( 'Length / Pages / Words', 'fictioneer' ),
    'format' => __( 'Format', 'fictioneer' ),
    'file_size' => __( 'File Size', 'fictioneer' )
  );
  ?>
  <div class="fcn-rc-admin" data-fcn-rc-container data-max-rows="<?php echo esc_attr( (string) FICTIONEER_DOWNLOAD_MAX_LINKS ); ?>">
    <p class="description">
      <?php esc_html_e( 'Set the Cover Image using the Featured Image panel in the sidebar.', 'fictioneer' ); ?>
    </p>

    <div class="fcn-dl-sync-fields">
      <div class="fcn-rc-admin__field" data-fcn-dl-uid-wrap>
        <label class="fcn-rc-admin__label" for="fcn-dl-sync-uid">
          <?php esc_html_e( 'Unique Sync ID', 'fictioneer' ); ?>
        </label>
        <input
          type="text"
          id="fcn-dl-sync-uid"
          name="fictioneer_download_data[sync_uid]"
          value="<?php echo esc_attr( $data['sync_uid'] !== '' ? $data['sync_uid'] : '' ); ?>"
          placeholder="<?php esc_attr_e( 'Auto-generated on save (dl-...)', 'fictioneer' ); ?>"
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
            <input type="checkbox" name="fictioneer_download_data[regenerate_sync_uid]" value="1">
            <span><?php esc_html_e( 'Regenerate new ID on save', 'fictioneer' ); ?></span>
          </label>
        </div>
      </div>

      <div class="fcn-rc-admin__field">
        <label class="fcn-rc-admin__label" for="fcn-dl-version-code">
          <?php esc_html_e( 'Version Code', 'fictioneer' ); ?>
        </label>
        <input
          type="text"
          id="fcn-dl-version-code"
          name="fictioneer_download_data[version_code]"
          value="<?php echo esc_attr( $data['version_code'] ); ?>"
          placeholder="1.0.0"
          maxlength="64"
          class="widefat code"
        >
      </div>
    </div>

    <div class="fcn-rc-admin__grid">
      <?php foreach ( $text_fields as $key => $label ) : ?>
        <div class="fcn-rc-admin__field">
          <label class="fcn-rc-admin__label" for="fcn-dl-<?php echo esc_attr( $key ); ?>">
            <?php echo esc_html( $label ); ?>
          </label>
          <input
            type="text"
            id="fcn-dl-<?php echo esc_attr( $key ); ?>"
            name="fictioneer_download_data[<?php echo esc_attr( $key ); ?>]"
            value="<?php echo esc_attr( $data[ $key ] ); ?>"
            class="widefat"
          >
        </div>
      <?php endforeach; ?>
    </div>

    <div class="fcn-rc-admin__field fcn-rc-admin__field--note">
      <label class="fcn-rc-admin__label" for="fcn-dl-note">
        <?php esc_html_e( 'Note / Short Summary', 'fictioneer' ); ?>
      </label>
      <textarea
        id="fcn-dl-note"
        name="fictioneer_download_data[note]"
        rows="3"
        class="widefat"
      ><?php echo esc_textarea( $data['note'] ); ?></textarea>
    </div>

    <div class="fcn-rc-admin__downloads">
      <div class="fcn-rc-admin__downloads-header">
        <strong><?php esc_html_e( 'Downloads', 'fictioneer' ); ?></strong>
        <button type="button" class="button button-secondary" data-fcn-rc-add>
          <?php esc_html_e( 'Add Download', 'fictioneer' ); ?>
        </button>
      </div>

      <div class="fcn-rc-admin__rows" data-fcn-rc-rows>
        <?php
          foreach ( $data['downloads'] as $index => $row ) {
            fictioneer_render_download_item_row( $index, $row );
          }
        ?>
      </div>
    </div>

    <template id="fcn-rc-row-template">
      <?php fictioneer_render_download_item_row( '__INDEX__', [] ); ?>
    </template>
  </div>
  <?php
}

/**
 * Render the sidebar "Shortcode & ID" meta box.
 *
 * @param WP_Post $post  Current post object.
 */

function fictioneer_render_download_shortcode_metabox( $post ) {
  $post_id = absint( $post->ID );
  $shortcode = sprintf( '[fictioneer_download id="%d"]', $post_id );
  ?>
  <div class="fcn-dl-shortcode" data-fcn-dl-copy-wrap>
    <p class="fcn-dl-shortcode__id">
      <span class="fcn-dl-shortcode__meta-label"><?php esc_html_e( 'Post ID:', 'fictioneer' ); ?></span>
      <code><?php echo esc_html( (string) $post_id ); ?></code>
    </p>
    <label class="fcn-dl-shortcode__label" for="fcn-dl-shortcode-field">
      <?php esc_html_e( 'Shortcode', 'fictioneer' ); ?>
    </label>
    <input
      type="text"
      id="fcn-dl-shortcode-field"
      class="widefat fcn-dl-shortcode__input"
      value="<?php echo esc_attr( $shortcode ); ?>"
      readonly
      data-fcn-dl-copy-source
    >
    <div class="fcn-dl-shortcode__actions">
      <button type="button" class="button button-secondary fcn-dl-shortcode__button" data-fcn-dl-copy>
        <?php esc_html_e( 'Copy Shortcode', 'fictioneer' ); ?>
      </button>
      <span class="fcn-dl-shortcode__status" aria-live="polite" data-fcn-dl-copy-status></span>
    </div>
  </div>
  <?php
}

/**
 * Save `fcn_download` meta box data.
 *
 * @param int $post_id  Post ID being saved.
 */

function fictioneer_save_download_metabox( $post_id ) {
  $nonce = isset( $_POST['fictioneer_download_nonce'] )
    ? sanitize_text_field( wp_unslash( $_POST['fictioneer_download_nonce'] ) )
    : '';

  if ( ! wp_verify_nonce( $nonce, "fcn_download_{$post_id}" ) ) {
    return;
  }

  if ( fictioneer_save_guard( $post_id ) ) {
    return;
  }

  if ( get_post_type( $post_id ) !== 'fcn_download' ) {
    return;
  }

  if ( function_exists( 'fictioneer_validate_save_action_user' ) ) {
    if ( ! fictioneer_validate_save_action_user( $post_id, 'post' ) ) {
      return;
    }
  } elseif ( ! current_user_can( 'edit_post', $post_id ) ) {
    return;
  }

  $raw = isset( $_POST['fictioneer_download_data'] ) && is_array( $_POST['fictioneer_download_data'] )
    ? wp_unslash( $_POST['fictioneer_download_data'] )
    : [];

  $data = fictioneer_downloads_hq_defaults();
  $existing_uid = fictioneer_hub_sync_sanitize_uid( get_post_meta( $post_id, '_fcn_sync_uid', true ) );
  $regenerate = ! empty( $raw['regenerate_sync_uid'] );

  if ( $regenerate ) {
    $sync_uid = fictioneer_hub_sync_generate_uid( 'dl' );
  } else {
    $submitted_uid = isset( $raw['sync_uid'] ) ? fictioneer_hub_sync_sanitize_uid( $raw['sync_uid'] ) : '';
    $sync_uid = $submitted_uid !== ''
      ? $submitted_uid
      : ( $existing_uid !== '' ? $existing_uid : fictioneer_hub_sync_generate_uid( 'dl' ) );
  }

  $version_code = fictioneer_hub_sync_normalize_version( $raw['version_code'] ?? '' );
  $data['sync_uid'] = $sync_uid;
  $data['version_code'] = $version_code;

  $text_keys = ['author', 'edition', 'isbn', 'publisher', 'pub_date', 'language', 'length', 'format', 'file_size'];
  $has_content = false;

  foreach ( $text_keys as $key ) {
    $value = isset( $raw[ $key ] ) && is_string( $raw[ $key ] ) ? sanitize_text_field( $raw[ $key ] ) : '';
    $data[ $key ] = $value;

    if ( $value !== '' ) {
      $has_content = true;
    }
  }

  $note = isset( $raw['note'] ) && is_string( $raw['note'] ) ? sanitize_textarea_field( $raw['note'] ) : '';
  $data['note'] = $note;

  if ( $note !== '' ) {
    $has_content = true;
  }

  if ( isset( $raw['downloads'] ) && is_array( $raw['downloads'] ) ) {
    foreach ( $raw['downloads'] as $row ) {
      if ( count( $data['downloads'] ) >= FICTIONEER_DOWNLOAD_MAX_LINKS ) {
        break;
      }

      if ( ! is_array( $row ) ) {
        continue;
      }

      $url = fictioneer_resource_card_validate_url( $row['url'] ?? '' );

      if ( $url === '' ) {
        continue;
      }

      $label = isset( $row['label'] ) && is_string( $row['label'] ) ? sanitize_text_field( $row['label'] ) : '';
      $format = isset( $row['format'] ) && is_string( $row['format'] ) ? sanitize_text_field( $row['format'] ) : '';
      $size = isset( $row['size'] ) && is_string( $row['size'] ) ? sanitize_text_field( $row['size'] ) : '';

      $data['downloads'][] = array(
        'label' => $label,
        'url' => $url,
        'format' => $format,
        'size' => $size,
        'new_tab' => ! empty( $row['new_tab'] )
      );

      $has_content = true;
    }
  }

  // Always mirror indexed sync keys
  update_post_meta( $post_id, '_fcn_sync_uid', wp_slash( $sync_uid ) );
  update_post_meta( $post_id, '_fcn_version_code', wp_slash( $version_code ) );

  if ( ! $has_content ) {
    update_post_meta(
      $post_id,
      'fictioneer_download_data',
      wp_slash(
        array(
          'sync_uid' => $sync_uid,
          'version_code' => $version_code
        )
      )
    );
  } else {
    update_post_meta( $post_id, 'fictioneer_download_data', wp_slash( $data ) );
  }

  // Warn (never overwrite) if another non-trashed download shares this ID + Version
  $module = fictioneer_hub_sync_get_module( 'downloads' );

  if ( is_array( $module ) ) {
    $matches = fictioneer_hub_sync_find_matches( $module, $sync_uid, $version_code, '', $post_id );

    if ( ! empty( $matches['by_uid_version'] ) ) {
      $user_id = get_current_user_id();
      set_transient(
        "fcn_dl_dup_warn_{$user_id}",
        array(
          'sync_uid' => $sync_uid,
          'version_code' => $version_code,
          'conflict_ids' => array_slice( $matches['by_uid_version'], 0, 5 )
        ),
        60
      );
    }
  }
}
add_action( 'save_post', 'fictioneer_save_download_metabox' );

/**
 * Show admin warning notice if a saved download duplicates another item's Sync ID + Version.
 */

function fictioneer_downloads_hq_duplicate_notice() {
  $screen = get_current_screen();

  if ( ! $screen || $screen->post_type !== 'fcn_download' ) {
    return;
  }

  $user_id = get_current_user_id();
  $key = "fcn_dl_dup_warn_{$user_id}";
  $warning = get_transient( $key );

  if ( ! is_array( $warning ) || empty( $warning['conflict_ids'] ) ) {
    return;
  }

  delete_transient( $key );

  $ids = array_map( 'absint', (array) $warning['conflict_ids'] );
  ?>
  <div class="notice notice-warning is-dismissible">
    <p>
      <?php
        echo esc_html(
          sprintf(
            __( 'Warning: Sync ID "%1$s" with Version "%2$s" is already used by Download post ID(s): %3$s. Both posts were kept — consider incrementing the Version Code or regenerating the Sync ID.', 'fictioneer' ),
            (string) ( $warning['sync_uid'] ?? '' ),
            (string) ( $warning['version_code'] ?? '' ),
            implode( ', ', $ids )
          )
        );
      ?>
    </p>
  </div>
  <?php
}
add_action( 'admin_notices', 'fictioneer_downloads_hq_duplicate_notice' );

// =============================================================================
// FRONTEND ASSETS & RENDERING
// =============================================================================

/**
 * Register frontend stylesheet and enqueue early on singular `fcn_download`.
 */

function fictioneer_downloads_hq_register_styles() {
  wp_register_style(
    'fictioneer-downloads-hq',
    get_template_directory_uri() . '/assets/css/downloads-hq.css',
    ['fictioneer-application'],
    fictioneer_downloads_hq_asset_version( 'assets/css/downloads-hq.css' )
  );

  if ( is_singular( 'fcn_download' ) || is_page_template( 'downloads.php' ) ) {
    $post_id = get_queried_object_id();

    if ( $post_id > 0 && ! post_password_required( $post_id ) ) {
      wp_enqueue_style( 'fictioneer-downloads-hq' );
    }
  }
}
add_action( 'wp_enqueue_scripts', 'fictioneer_downloads_hq_register_styles', 20 );

/**
 * Build HTML for an `fcn_download` cover, metadata, and downloads card.
 *
 * @param int  $post_id     Post ID to render.
 * @param bool $mark_shown  Whether to record the post ID as rendered.
 *
 * @return string Card HTML or empty string.
 */

function fictioneer_render_download_card_html( $post_id, $mark_shown = true ) : string {
  $post_id = absint( $post_id );

  if ( $post_id < 1 ) {
    return '';
  }

  if ( get_post_type( $post_id ) !== 'fcn_download' ) {
    return '';
  }

  if ( get_post_status( $post_id ) !== 'publish' && ! current_user_can( 'read_post', $post_id ) ) {
    return '';
  }

  if ( post_password_required( $post_id ) ) {
    return '';
  }

  $data = fictioneer_downloads_hq_get_data( $post_id );
  $has_cover = has_post_thumbnail( $post_id );
  $title = trim( (string) get_the_title( $post_id ) );

  $meta_labels = array(
    'author' => __( 'Author', 'fictioneer' ),
    'edition' => __( 'Edition', 'fictioneer' ),
    'isbn' => __( 'ISBN', 'fictioneer' ),
    'publisher' => __( 'Publisher', 'fictioneer' ),
    'pub_date' => __( 'Published', 'fictioneer' ),
    'language' => __( 'Language', 'fictioneer' ),
    'length' => __( 'Length', 'fictioneer' ),
    'format' => __( 'Format', 'fictioneer' ),
    'file_size' => __( 'File Size', 'fictioneer' )
  );

  $meta_items = [];

  foreach ( $meta_labels as $key => $label ) {
    if ( $data[ $key ] !== '' ) {
      $meta_items[] = array(
        'label' => $label,
        'value' => $data[ $key ]
      );
    }
  }

  $downloads = [];

  foreach ( $data['downloads'] as $row ) {
    $url = fictioneer_resource_card_validate_url( $row['url'] ?? '' );

    if ( $url === '' ) {
      continue;
    }

    $downloads[] = array(
      'label' => $row['label'],
      'url' => $url,
      'format' => $row['format'],
      'size' => $row['size'],
      'new_tab' => ! empty( $row['new_tab'] )
    );
  }

  if ( ! $has_cover && $data['note'] === '' && empty( $meta_items ) && empty( $downloads ) ) {
    return '';
  }

  wp_enqueue_style( 'fictioneer-downloads-hq' );

  if ( $mark_shown ) {
    fictioneer_downloads_hq_rendered_tracker( $post_id, true );
  }

  $is_self = is_singular( 'fcn_download' ) && get_queried_object_id() === $post_id;
  $card_classes = $has_cover ? 'fcn-download-card fcn-download-card--has-cover' : 'fcn-download-card';
  $aria_label = $title !== '' ? $title : __( 'Download Details & Files', 'fictioneer' );

  ob_start();
  ?>
  <section class="<?php echo esc_attr( $card_classes ); ?>" aria-label="<?php echo esc_attr( $aria_label ); ?>">
    <div class="fcn-download-card__body">
      <?php if ( $has_cover ) : ?>
        <div class="fcn-download-card__cover">
          <?php if ( ! $is_self ) : ?>
            <a href="<?php echo esc_url( (string) get_permalink( $post_id ) ); ?>">
              <?php echo get_the_post_thumbnail( $post_id, 'medium', array( 'class' => 'fcn-download-card__cover-img', 'loading' => 'lazy' ) ); ?>
            </a>
          <?php else : ?>
            <?php echo get_the_post_thumbnail( $post_id, 'medium', array( 'class' => 'fcn-download-card__cover-img', 'loading' => 'lazy' ) ); ?>
          <?php endif; ?>
        </div>
      <?php endif; ?>

      <div class="fcn-download-card__main">
        <?php if ( $title !== '' || $data['note'] !== '' ) : ?>
          <div class="fcn-download-card__header">
            <?php if ( $title !== '' || $data['version_code'] !== '' ) : ?>
              <div class="fcn-download-card__title-row">
                <?php if ( $title !== '' ) : ?>
                  <h3 class="fcn-download-card__title">
                    <?php if ( ! $is_self ) : ?>
                      <a href="<?php echo esc_url( (string) get_permalink( $post_id ) ); ?>"><?php echo esc_html( $title ); ?></a>
                    <?php else : ?>
                      <?php echo esc_html( $title ); ?>
                    <?php endif; ?>
                  </h3>
                <?php endif; ?>
                <?php if ( $data['version_code'] !== '' ) : ?>
                  <span class="fcn-download-version-badge"><?php echo esc_html( $data['version_code'] ); ?></span>
                <?php endif; ?>
              </div>
            <?php endif; ?>
            <?php if ( $data['note'] !== '' ) : ?>
              <p class="fcn-download-card__note"><?php echo nl2br( esc_html( $data['note'] ) ); ?></p>
            <?php endif; ?>
          </div>
        <?php endif; ?>

        <?php if ( ! empty( $meta_items ) ) : ?>
          <dl class="fcn-download-card__meta">
            <?php foreach ( $meta_items as $item ) : ?>
              <div class="fcn-download-card__meta-item">
                <dt class="fcn-download-card__meta-label"><?php echo esc_html( $item['label'] ); ?></dt>
                <dd class="fcn-download-card__meta-value"><?php echo esc_html( $item['value'] ); ?></dd>
              </div>
            <?php endforeach; ?>
          </dl>
        <?php endif; ?>
      </div>
    </div>

    <?php if ( ! empty( $downloads ) ) : ?>
      <div class="fcn-download-card__downloads">
        <div class="fcn-download-card__downloads-title"><?php esc_html_e( 'Downloads', 'fictioneer' ); ?></div>
        <ul class="fcn-download-card__download-list">
          <?php foreach ( $downloads as $index => $download ) : ?>
            <?php
              $button_class = $index === 0
                ? 'fcn-download-card__button fcn-download-card__button--primary'
                : 'fcn-download-card__button fcn-download-card__button--secondary';
              $format = trim( (string) $download['format'] );
              $size = trim( (string) $download['size'] );
              $label = trim( (string) $download['label'] );

              if ( $label === '' ) {
                $label = $format !== '' ? sprintf( __( 'Download %s', 'fictioneer' ), $format ) : __( 'Download', 'fictioneer' );
              }

              $details = [];

              if ( $format !== '' && strcasecmp( $label, $format ) !== 0 ) {
                $details[] = $format;
              }

              if ( $size !== '' ) {
                $details[] = $size;
              }
            ?>
            <li class="fcn-download-card__download-item">
              <a
                class="<?php echo esc_attr( $button_class ); ?>"
                href="<?php echo esc_url( $download['url'] ); ?>"
                <?php if ( ! empty( $download['new_tab'] ) ) : ?>
                  target="_blank"
                  rel="noopener noreferrer"
                <?php endif; ?>
              >
                <span class="fcn-download-card__button-label"><?php echo esc_html( $label ); ?></span>
                <?php if ( ! empty( $details ) ) : ?>
                  <span class="fcn-download-card__button-meta"><?php echo esc_html( implode( ' · ', $details ) ); ?></span>
                <?php endif; ?>
              </a>
            </li>
          <?php endforeach; ?>
        </ul>
      </div>
    <?php endif; ?>
  </section>
  <?php

  return trim( (string) ob_get_clean() );
}

/**
 * Shortcode callback for `[fictioneer_download]`.
 *
 * @param array $atts  Shortcode attributes.
 *
 * @return string Rendered card HTML or empty string.
 */

function fictioneer_shortcode_download( $atts = [] ) : string {
  $atts = shortcode_atts(
    array(
      'id' => 0
    ),
    (array) $atts,
    'fictioneer_download'
  );

  $post_id = absint( $atts['id'] );

  if ( $post_id < 1 ) {
    $post_id = get_the_ID() ?: 0;
  }

  return fictioneer_render_download_card_html( $post_id, true );
}
add_shortcode( 'fictioneer_download', 'fictioneer_shortcode_download' );

/**
 * Auto-append download card on singular `fcn_download` pages.
 *
 * Runs at priority 20 (after `do_shortcode()`) so manual shortcode placement
 * suppresses duplicate rendering for the same post ID.
 *
 * @param string $content  Post content HTML.
 *
 * @return string Content HTML with optional card appended.
 */

function fictioneer_downloads_hq_auto_append( $content ) : string {
  if ( ! is_singular( 'fcn_download' ) || ! in_the_loop() || ! is_main_query() ) {
    return $content;
  }

  $post_id = get_the_ID();

  if ( ! $post_id || post_password_required( $post_id ) ) {
    return $content;
  }

  if ( fictioneer_downloads_hq_rendered_tracker( $post_id ) ) {
    return $content;
  }

  $card_html = fictioneer_render_download_card_html( $post_id, true );

  if ( $card_html === '' ) {
    return $content;
  }

  return $content . "\n" . $card_html;
}
add_filter( 'the_content', 'fictioneer_downloads_hq_auto_append', 20 );

// =============================================================================
// DOWNLOADS PAGE LISTING GRID
// =============================================================================

/**
 * Output the paginated card grid for published `fcn_download` items.
 *
 * @see downloads.php
 *
 * @param array $args  Optional hook arguments (`downloads` WP_Query, `current_page`).
 */

function fictioneer_downloads_list( $args = [] ) {
  $args = is_array( $args ) ? $args : [];
  $current_page = isset( $args['current_page'] )
    ? max( 1, absint( $args['current_page'] ) )
    : max( 1, absint( get_query_var( 'paged' ) ), absint( get_query_var( 'page' ) ) );

  if ( isset( $args['downloads'] ) && $args['downloads'] instanceof WP_Query ) {
    $downloads_query = $args['downloads'];
  } else {
    $downloads_query = new WP_Query(
      array(
        'fictioneer_query_name' => 'downloads_list',
        'post_type' => 'fcn_download',
        'post_status' => 'publish',
        'orderby' => 'date',
        'order' => 'DESC',
        'paged' => $current_page,
        'posts_per_page' => absint( get_option( 'posts_per_page', 8 ) ) ?: 8
      )
    );
  }

  wp_enqueue_style( 'fictioneer-downloads-hq' );
  ?>
  <section class="downloads__list spacing-top container-inline-size">
    <ul id="list-of-downloads" class="scroll-margin-top card-list">
      <?php if ( $downloads_query->have_posts() ) : ?>
        <?php while ( $downloads_query->have_posts() ) : $downloads_query->the_post(); ?>
          <?php
            $item_id = get_the_ID();
            $item_url = (string) get_permalink( $item_id );
            $item_title = trim( (string) get_the_title( $item_id ) );
            $display_title = $item_title !== '' ? $item_title : __( 'Untitled Download', 'fictioneer' );
            $is_item_protected = post_password_required( $item_id );
          ?>
          <li id="download-item-<?php echo esc_attr( (string) $item_id ); ?>" class="fcn-download-grid-item">
            <?php if ( $is_item_protected ) : ?>
              <article class="fcn-download-grid-card fcn-download-grid-card--protected">
                <div class="fcn-download-grid-card__body">
                  <div class="fcn-download-grid-card__main">
                    <h3 class="fcn-download-grid-card__title">
                      <a href="<?php echo esc_url( $item_url ); ?>"><?php echo esc_html( $display_title ); ?></a>
                    </h3>
                    <p class="fcn-download-grid-card__protected"><?php esc_html_e( 'Password protected', 'fictioneer' ); ?></p>
                  </div>
                </div>
              </article>
            <?php else : ?>
              <?php
                $data = fictioneer_downloads_hq_get_data( $item_id );
                $has_cover = has_post_thumbnail( $item_id );
                $card_classes = $has_cover
                  ? 'fcn-download-grid-card fcn-download-grid-card--has-cover'
                  : 'fcn-download-grid-card';

                $brief_meta = array_filter( [ $data['author'], $data['format'], $data['file_size'] ], 'strlen' );

                $summary_source = has_excerpt( $item_id ) ? (string) get_the_excerpt( $item_id ) : $data['note'];
                $summary = $summary_source !== ''
                  ? wp_trim_words( wp_strip_all_tags( $summary_source ), 28, '…' )
                  : '';

                $first_download = null;

                foreach ( $data['downloads'] as $row ) {
                  $valid_url = fictioneer_resource_card_validate_url( $row['url'] ?? '' );

                  if ( $valid_url === '' ) {
                    continue;
                  }

                  $dl_format = trim( (string) ( $row['format'] ?? '' ) );
                  $dl_size = trim( (string) ( $row['size'] ?? '' ) );
                  $dl_label = trim( (string) ( $row['label'] ?? '' ) );

                  if ( $dl_label === '' ) {
                    $dl_label = $dl_format !== ''
                      ? sprintf( __( 'Download %s', 'fictioneer' ), $dl_format )
                      : __( 'Download', 'fictioneer' );
                  }

                  $dl_details = [];

                  if ( $dl_format !== '' && strcasecmp( $dl_label, $dl_format ) !== 0 ) {
                    $dl_details[] = $dl_format;
                  }

                  if ( $dl_size !== '' ) {
                    $dl_details[] = $dl_size;
                  }

                  $first_download = array(
                    'label' => $dl_label,
                    'url' => $valid_url,
                    'details' => implode( ' · ', $dl_details ),
                    'new_tab' => ! empty( $row['new_tab'] )
                  );

                  break;
                }
              ?>
              <article class="<?php echo esc_attr( $card_classes ); ?>">
                <div class="fcn-download-grid-card__body">
                  <?php if ( $has_cover ) : ?>
                    <div class="fcn-download-grid-card__cover">
                      <a href="<?php echo esc_url( $item_url ); ?>">
                        <?php echo get_the_post_thumbnail( $item_id, 'medium', array( 'class' => 'fcn-download-grid-card__cover-img', 'loading' => 'lazy' ) ); ?>
                      </a>
                    </div>
                  <?php endif; ?>

                  <div class="fcn-download-grid-card__main">
                    <div class="fcn-download-grid-card__title-row">
                      <h3 class="fcn-download-grid-card__title">
                        <a href="<?php echo esc_url( $item_url ); ?>"><?php echo esc_html( $display_title ); ?></a>
                      </h3>
                      <?php if ( $data['version_code'] !== '' ) : ?>
                        <span class="fcn-download-version-badge"><?php echo esc_html( $data['version_code'] ); ?></span>
                      <?php endif; ?>
                    </div>

                    <?php if ( ! empty( $brief_meta ) ) : ?>
                      <p class="fcn-download-grid-card__meta"><?php echo esc_html( implode( ' · ', $brief_meta ) ); ?></p>
                    <?php endif; ?>

                    <?php if ( $summary !== '' ) : ?>
                      <p class="fcn-download-grid-card__excerpt"><?php echo esc_html( $summary ); ?></p>
                    <?php endif; ?>
                  </div>
                </div>

                <?php if ( $first_download !== null ) : ?>
                  <div class="fcn-download-grid-card__footer">
                    <a
                      class="fcn-download-grid-card__button"
                      href="<?php echo esc_url( $first_download['url'] ); ?>"
                      <?php if ( $first_download['new_tab'] ) : ?>
                        target="_blank"
                        rel="noopener noreferrer"
                      <?php endif; ?>
                    >
                      <span class="fcn-download-grid-card__button-label"><?php echo esc_html( $first_download['label'] ); ?></span>
                      <?php if ( $first_download['details'] !== '' ) : ?>
                        <span class="fcn-download-grid-card__button-meta"><?php echo esc_html( $first_download['details'] ); ?></span>
                      <?php endif; ?>
                    </a>
                  </div>
                <?php endif; ?>
              </article>
            <?php endif; ?>
          </li>
        <?php endwhile; ?>
      <?php else : ?>
        <li class="no-results">
          <span><?php esc_html_e( 'No downloads found.', 'fictioneer' ); ?></span>
        </li>
      <?php endif; wp_reset_postdata(); ?>

      <?php if ( $downloads_query->max_num_pages > 1 ) : ?>
        <?php
          $pag_args = array(
            'current' => $current_page,
            'total' => $downloads_query->max_num_pages,
            'prev_text' => fcntr( 'previous' ),
            'next_text' => fcntr( 'next' ),
            'add_fragment' => '#list-of-downloads'
          );
        ?>
        <li class="pagination"><?php echo fictioneer_paginate_links( $pag_args ); ?></li>
      <?php endif; ?>
    </ul>
  </section>
  <?php
}
add_action( 'fictioneer_downloads_after_content', 'fictioneer_downloads_list', 30 );

// =============================================================================
// HUB SYNC MODULE REGISTRATION (`downloads`)
// =============================================================================

/**
 * Build canonical export item for a single `fcn_download` post.
 *
 * @param WP_Post $post    Post object.
 * @param array   $module  Module configuration.
 *
 * @return array Canonical export item (without local IDs or timestamps).
 */

function fictioneer_downloads_hub_export_item( WP_Post $post, array $module ) : array {
  $data = fictioneer_downloads_hq_get_data( $post->ID );
  $uid = fictioneer_hub_sync_sanitize_uid( $data['sync_uid'] );
  $version = fictioneer_hub_sync_normalize_version( $data['version_code'] );

  $taxonomies = [];

  foreach ( ['category', 'post_tag', 'fcn_genre'] as $tax ) {
    $terms = get_the_terms( $post->ID, $tax );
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
        function( $a, $b ) {
          return strcmp( $a['slug'], $b['slug'] );
        }
      );
    }

    $taxonomies[ $tax ] = $list;
  }

  $downloads = [];

  foreach ( $data['downloads'] as $row ) {
    $url = fictioneer_resource_card_validate_url( $row['url'] ?? '' );

    if ( $url === '' ) {
      continue;
    }

    $downloads[] = array(
      'label' => (string) ( $row['label'] ?? '' ),
      'url' => $url,
      'format' => (string) ( $row['format'] ?? '' ),
      'size' => (string) ( $row['size'] ?? '' ),
      'new_tab' => ! empty( $row['new_tab'] )
    );
  }

  return array(
    'sync_uid' => $uid,
    'version_code' => $version,
    'title' => (string) $post->post_title,
    'excerpt' => (string) $post->post_excerpt,
    'content' => (string) $post->post_content,
    'meta' => array(
      'author' => $data['author'],
      'edition' => $data['edition'],
      'isbn' => $data['isbn'],
      'publisher' => $data['publisher'],
      'pub_date' => $data['pub_date'],
      'language' => $data['language'],
      'length' => $data['length'],
      'format' => $data['format'],
      'file_size' => $data['file_size'],
      'note' => $data['note']
    ),
    'downloads' => $downloads,
    'taxonomies' => $taxonomies
  );
}

/**
 * Sanitize and allowlist an imported JSON item for `downloads`.
 *
 * @param array $raw     Raw decoded JSON item object.
 * @param array $module  Module configuration.
 *
 * @return array Sanitized canonical item.
 */

function fictioneer_downloads_hub_sanitize_item( array $raw, array $module ) : array {
  $title = isset( $raw['title'] ) && is_string( $raw['title'] ) ? sanitize_text_field( $raw['title'] ) : '';
  $excerpt = isset( $raw['excerpt'] ) && is_string( $raw['excerpt'] ) ? sanitize_textarea_field( $raw['excerpt'] ) : '';
  $content = isset( $raw['content'] ) && is_string( $raw['content'] ) ? wp_kses_post( $raw['content'] ) : '';

  $sync_uid = fictioneer_hub_sync_sanitize_uid( $raw['sync_uid'] ?? '' );
  $version_code = fictioneer_hub_sync_normalize_version( $raw['version_code'] ?? '' );

  $raw_meta = is_array( $raw['meta'] ?? null ) ? $raw['meta'] : [];
  $meta = [];

  foreach ( ['author', 'edition', 'isbn', 'publisher', 'pub_date', 'language', 'length', 'format', 'file_size'] as $key ) {
    $meta[ $key ] = isset( $raw_meta[ $key ] ) && is_string( $raw_meta[ $key ] )
      ? sanitize_text_field( $raw_meta[ $key ] )
      : '';
  }

  $meta['note'] = isset( $raw_meta['note'] ) && is_string( $raw_meta['note'] )
    ? sanitize_textarea_field( $raw_meta['note'] )
    : '';

  $downloads = [];

  if ( isset( $raw['downloads'] ) && is_array( $raw['downloads'] ) ) {
    foreach ( $raw['downloads'] as $dl_row ) {
      if ( count( $downloads ) >= FICTIONEER_DOWNLOAD_MAX_LINKS ) {
        break;
      }

      if ( ! is_array( $dl_row ) ) {
        continue;
      }

      $url = fictioneer_resource_card_validate_url( $dl_row['url'] ?? '' );

      if ( $url === '' ) {
        continue;
      }

      $downloads[] = array(
        'label' => isset( $dl_row['label'] ) && is_string( $dl_row['label'] ) ? sanitize_text_field( $dl_row['label'] ) : '',
        'url' => $url,
        'format' => isset( $dl_row['format'] ) && is_string( $dl_row['format'] ) ? sanitize_text_field( $dl_row['format'] ) : '',
        'size' => isset( $dl_row['size'] ) && is_string( $dl_row['size'] ) ? sanitize_text_field( $dl_row['size'] ) : '',
        'new_tab' => ! empty( $dl_row['new_tab'] )
      );
    }
  }

  $raw_tax = is_array( $raw['taxonomies'] ?? null ) ? $raw['taxonomies'] : [];
  $taxonomies = [];

  foreach ( ['category', 'post_tag', 'fcn_genre'] as $tax ) {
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
        function( $a, $b ) {
          return strcmp( $a['slug'], $b['slug'] );
        }
      );
    }

    $taxonomies[ $tax ] = $list;
  }

  return array(
    'sync_uid' => $sync_uid,
    'version_code' => $version_code,
    'title' => $title,
    'excerpt' => $excerpt,
    'content' => $content,
    'meta' => $meta,
    'downloads' => $downloads,
    'taxonomies' => $taxonomies
  );
}

/**
 * Apply a verified preview row to create or update an `fcn_download` post.
 *
 * Cover images are never sideloaded from remote URLs.
 *
 * @param array  $row            Verified preview row.
 * @param string $target_status  Status for newly created posts (`draft` or `publish`).
 * @param array  $module         Module configuration.
 *
 * @return int|WP_Error Saved post ID or WP_Error.
 */

function fictioneer_downloads_hub_apply_item( array $row, $target_status, array $module ) {
  $item = is_array( $row['item'] ?? null ) ? $row['item'] : [];
  $row_status = (string) ( $row['status'] ?? 'invalid' );
  $post_status = ( $target_status === 'publish' ) ? 'publish' : 'draft';

  $sync_uid = fictioneer_hub_sync_sanitize_uid( $item['sync_uid'] ?? '' );

  if ( $sync_uid === '' ) {
    $sync_uid = fictioneer_hub_sync_generate_uid( 'dl' );
  }

  $version_code = fictioneer_hub_sync_normalize_version( $item['version_code'] ?? '' );

  $postarr = array(
    'post_type' => 'fcn_download',
    'post_title' => (string) ( $item['title'] ?? '' ),
    'post_excerpt' => (string) ( $item['excerpt'] ?? '' ),
    'post_content' => (string) ( $item['content'] ?? '' )
  );

  if ( $row_status === 'update' ) {
    $target_id = absint( $row['target_post_id'] ?? 0 );
    $postarr['ID'] = $target_id;
    $post_id = wp_update_post( wp_slash( $postarr ), true );
  } else {
    $postarr['post_status'] = $post_status;
    $postarr['post_author'] = get_current_user_id() ?: 1;
    $post_id = wp_insert_post( wp_slash( $postarr ), true );
  }

  if ( is_wp_error( $post_id ) || ! $post_id ) {
    return is_wp_error( $post_id ) ? $post_id : new WP_Error( 'fcn_hub_save_failed', __( 'Could not save download item.', 'fictioneer' ) );
  }

  $meta = is_array( $item['meta'] ?? null ) ? $item['meta'] : [];
  $download_data = array(
    'sync_uid' => $sync_uid,
    'version_code' => $version_code,
    'author' => (string) ( $meta['author'] ?? '' ),
    'edition' => (string) ( $meta['edition'] ?? '' ),
    'isbn' => (string) ( $meta['isbn'] ?? '' ),
    'publisher' => (string) ( $meta['publisher'] ?? '' ),
    'pub_date' => (string) ( $meta['pub_date'] ?? '' ),
    'language' => (string) ( $meta['language'] ?? '' ),
    'length' => (string) ( $meta['length'] ?? '' ),
    'format' => (string) ( $meta['format'] ?? '' ),
    'file_size' => (string) ( $meta['file_size'] ?? '' ),
    'note' => (string) ( $meta['note'] ?? '' ),
    'downloads' => is_array( $item['downloads'] ?? null ) ? $item['downloads'] : []
  );

  update_post_meta( $post_id, '_fcn_sync_uid', wp_slash( $sync_uid ) );
  update_post_meta( $post_id, '_fcn_version_code', wp_slash( $version_code ) );
  update_post_meta( $post_id, 'fictioneer_download_data', wp_slash( $download_data ) );

  // Map allowlisted taxonomies safely via term_exists()
  $taxonomies = is_array( $item['taxonomies'] ?? null ) ? $item['taxonomies'] : [];

  foreach ( ['category', 'post_tag', 'fcn_genre'] as $tax ) {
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

  return $post_id;
}

/**
 * Register the `downloads` module with the shared Hub Sync engine.
 */

function fictioneer_downloads_hub_register() {
  fictioneer_hub_sync_register_module(
    'downloads',
    array(
      'post_type' => 'fcn_download',
      'menu_parent' => 'edit.php?post_type=fcn_download',
      'label' => __( 'Downloads', 'fictioneer' ),
      'meta_key' => 'fictioneer_download_data',
      'uid_meta' => '_fcn_sync_uid',
      'version_meta' => '_fcn_version_code',
      'uid_prefix' => 'dl',
      'taxonomies' => ['category', 'post_tag', 'fcn_genre'],
      'sanitize_callback' => 'fictioneer_downloads_hub_sanitize_item',
      'export_callback' => 'fictioneer_downloads_hub_export_item',
      'apply_callback' => 'fictioneer_downloads_hub_apply_item',
      'hash_callback' => 'fictioneer_hub_sync_compute_hash'
    )
  );
}
add_action( 'init', 'fictioneer_downloads_hub_register', 10 );
