<?php
/**
 * Book/Blog Metadata & Download Card
 *
 * Provides a standalone metadata and downloads card for `post` and `fcn_story`
 * via a dedicated meta box, `[fictioneer_resource_card]` shortcode, and
 * optional `the_content` auto-append.
 *
 * @package WordPress
 * @subpackage Fictioneer
 * @since 5.35.5
 */

defined( 'ABSPATH' ) OR exit;

// =============================================================================
// HELPERS
// =============================================================================

/**
 * Maximum number of manual download rows per resource card.
 */
define( 'FICTIONEER_RESOURCE_CARD_MAX_DOWNLOADS', 10 );

/**
 * Validate a download URL strictly to http/https schemes.
 *
 * Rejects empty values, null bytes, protocol-relative URLs, and non-http/https schemes.
 *
 * @param mixed $url  Raw URL value.
 *
 * @return string Sanitized URL or empty string if invalid.
 */

function fictioneer_resource_card_validate_url( $url ) : string {
  if ( ! is_string( $url ) ) {
    return '';
  }

  $url = trim( $url );

  if ( $url === '' || strpos( $url, "\0" ) !== false || strpos( $url, '//' ) === 0 ) {
    return '';
  }

  $sanitized = esc_url_raw( $url, ['http', 'https'] );

  if ( ! $sanitized ) {
    return '';
  }

  $scheme = strtolower( (string) wp_parse_url( $sanitized, PHP_URL_SCHEME ) );

  if ( $scheme !== 'http' && $scheme !== 'https' ) {
    return '';
  }

  return $sanitized;
}

/**
 * Return asset version using filemtime() with theme version fallback.
 *
 * @param string $relative_path  Path relative to theme directory.
 *
 * @return string|int Version string or modification timestamp.
 */

function fictioneer_resource_card_asset_version( $relative_path ) {
  $file = FICTIONEER_THEME_DIR . ltrim( $relative_path, '/' );

  if ( file_exists( $file ) ) {
    return (int) filemtime( $file );
  }

  return FICTIONEER_VERSION;
}

/**
 * Return default resource card data structure.
 *
 * @return array Default meta array.
 */

function fictioneer_resource_card_defaults() : array {
  return array(
    'enabled' => false,
    'auto_append' => false,
    'include_story_ebook' => false,
    'heading' => '',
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
 * Retrieve normalized resource card data for a post.
 *
 * @param int $post_id  Post ID.
 *
 * @return array Normalized data array.
 */

function fictioneer_resource_card_get_data( $post_id ) : array {
  $defaults = fictioneer_resource_card_defaults();
  $stored = get_post_meta( $post_id, 'fictioneer_resource_card', true );

  if ( ! is_array( $stored ) ) {
    return $defaults;
  }

  $data = array_merge( $defaults, array_intersect_key( $stored, $defaults ) );
  $data['enabled'] = ! empty( $data['enabled'] );
  $data['auto_append'] = ! empty( $data['auto_append'] );
  $data['include_story_ebook'] = ! empty( $data['include_story_ebook'] );

  $text_keys = ['heading', 'author', 'edition', 'isbn', 'publisher', 'pub_date', 'language', 'length', 'format', 'file_size', 'note'];

  foreach ( $text_keys as $key ) {
    $data[ $key ] = is_string( $data[ $key ] ) ? $data[ $key ] : '';
  }

  $downloads = [];

  if ( is_array( $data['downloads'] ) ) {
    foreach ( $data['downloads'] as $row ) {
      if ( count( $downloads ) >= FICTIONEER_RESOURCE_CARD_MAX_DOWNLOADS ) {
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
 * Resolve story uploaded ebook attachment as a download entry.
 *
 * @param int $post_id  Story post ID.
 *
 * @return array|null Download entry array or null if unavailable/invalid.
 */

function fictioneer_resource_card_get_story_ebook_download( $post_id ) {
  if ( get_post_type( $post_id ) !== 'fcn_story' ) {
    return null;
  }

  $attachment_id = absint( get_post_meta( $post_id, 'fictioneer_story_ebook_upload_one', true ) );

  if ( $attachment_id < 1 || get_post_type( $attachment_id ) !== 'attachment' ) {
    return null;
  }

  $url = fictioneer_resource_card_validate_url( (string) wp_get_attachment_url( $attachment_id ) );

  if ( $url === '' ) {
    return null;
  }

  $file_path = get_attached_file( $attachment_id );
  $extension = '';

  if ( is_string( $file_path ) && $file_path !== '' ) {
    $extension = strtoupper( (string) pathinfo( $file_path, PATHINFO_EXTENSION ) );
  }

  if ( $extension === '' ) {
    $url_path = (string) wp_parse_url( $url, PHP_URL_PATH );
    $extension = strtoupper( (string) pathinfo( $url_path, PATHINFO_EXTENSION ) );
  }

  $size = '';

  if ( is_string( $file_path ) && $file_path !== '' && is_file( $file_path ) && is_readable( $file_path ) ) {
    $bytes = filesize( $file_path );

    if ( is_int( $bytes ) && $bytes > 0 ) {
      $size = (string) size_format( $bytes, 2 );
    }
  }

  $title = get_the_title( $attachment_id );
  $label = is_string( $title ) && trim( $title ) !== ''
    ? trim( $title )
    : ( $extension !== '' ? sprintf( __( 'Download %s', 'fictioneer' ), $extension ) : __( 'Download eBook', 'fictioneer' ) );

  return array(
    'label' => $label,
    'url' => $url,
    'format' => $extension,
    'size' => $size,
    'new_tab' => false
  );
}

/**
 * Track which post IDs have already rendered a resource card in the current request.
 *
 * @param int|null $post_id  Post ID to mark rendered, or null to query.
 * @param bool     $mark     Whether to record the post ID as rendered.
 *
 * @return bool True if already rendered in this request.
 */

function fictioneer_resource_card_rendered_tracker( $post_id = null, $mark = false ) : bool {
  static $rendered = [];

  if ( $post_id === null ) {
    return false;
  }

  $post_id = absint( $post_id );

  if ( $mark && $post_id > 0 ) {
    $rendered[ $post_id ] = true;
  }

  return ! empty( $rendered[ $post_id ] );
}

// =============================================================================
// ADMIN META BOX
// =============================================================================

/**
 * Register the Book / Resource Card meta box for posts and stories.
 */

function fictioneer_register_resource_card_metabox() {
  add_meta_box(
    'fictioneer-resource-card',
    __( 'Book / Resource Card & Downloads', 'fictioneer' ),
    'fictioneer_render_resource_card_metabox',
    ['post', 'fcn_story'],
    'normal',
    'default'
  );
}
add_action( 'add_meta_boxes', 'fictioneer_register_resource_card_metabox' );

/**
 * Enqueue admin CSS, JS, and media picker only on post/fcn_story edit screens.
 *
 * @param string $hook  Current admin page hook suffix.
 */

function fictioneer_resource_card_admin_assets( $hook ) {
  if ( $hook !== 'post.php' && $hook !== 'post-new.php' ) {
    return;
  }

  $screen = get_current_screen();

  if ( ! $screen || ! in_array( $screen->post_type, ['post', 'fcn_story'], true ) ) {
    return;
  }

  wp_enqueue_media();

  wp_enqueue_style(
    'fictioneer-resource-card-admin',
    get_template_directory_uri() . '/assets/css/resource-card-admin.css',
    [],
    fictioneer_resource_card_asset_version( 'assets/css/resource-card-admin.css' )
  );

  wp_enqueue_script(
    'fictioneer-resource-card-admin',
    get_template_directory_uri() . '/assets/js/resource-card-admin.js',
    [],
    fictioneer_resource_card_asset_version( 'assets/js/resource-card-admin.js' ),
    true
  );

  wp_localize_script(
    'fictioneer-resource-card-admin',
    'fcnResourceCardAdmin',
    array(
      'maxRows' => FICTIONEER_RESOURCE_CARD_MAX_DOWNLOADS,
      'mediaTitle' => __( 'Select Download File', 'fictioneer' ),
      'mediaButton' => __( 'Use File', 'fictioneer' )
    )
  );
}
add_action( 'admin_enqueue_scripts', 'fictioneer_resource_card_admin_assets' );

/**
 * Render one download row inside the meta box.
 *
 * @param int|string $index  Row index or template token.
 * @param array      $row    Row field values.
 */

function fictioneer_render_resource_card_download_row( $index, array $row = [] ) {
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
        <label class="fcn-rc-admin__label" for="fcn-rc-dl-label-<?php echo $idx_attr; ?>">
          <?php esc_html_e( 'Label', 'fictioneer' ); ?>
        </label>
        <input
          type="text"
          id="fcn-rc-dl-label-<?php echo $idx_attr; ?>"
          name="fictioneer_resource_card[downloads][<?php echo $idx_attr; ?>][label]"
          value="<?php echo esc_attr( $label ); ?>"
          placeholder="<?php esc_attr_e( 'e.g. Download EPUB', 'fictioneer' ); ?>"
          class="widefat"
          data-fcn-rc-field="label"
        >
      </div>
      <div class="fcn-rc-admin__field fcn-rc-admin__field--url">
        <label class="fcn-rc-admin__label" for="fcn-rc-dl-url-<?php echo $idx_attr; ?>">
          <?php esc_html_e( 'URL (http/https)', 'fictioneer' ); ?>
        </label>
        <div class="fcn-rc-admin__url-wrap">
          <input
            type="url"
            id="fcn-rc-dl-url-<?php echo $idx_attr; ?>"
            name="fictioneer_resource_card[downloads][<?php echo $idx_attr; ?>][url]"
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
        <label class="fcn-rc-admin__label" for="fcn-rc-dl-format-<?php echo $idx_attr; ?>">
          <?php esc_html_e( 'Format', 'fictioneer' ); ?>
        </label>
        <input
          type="text"
          id="fcn-rc-dl-format-<?php echo $idx_attr; ?>"
          name="fictioneer_resource_card[downloads][<?php echo $idx_attr; ?>][format]"
          value="<?php echo esc_attr( $format ); ?>"
          placeholder="<?php esc_attr_e( 'EPUB, PDF', 'fictioneer' ); ?>"
          class="widefat"
          data-fcn-rc-field="format"
        >
      </div>
      <div class="fcn-rc-admin__field">
        <label class="fcn-rc-admin__label" for="fcn-rc-dl-size-<?php echo $idx_attr; ?>">
          <?php esc_html_e( 'Size', 'fictioneer' ); ?>
        </label>
        <input
          type="text"
          id="fcn-rc-dl-size-<?php echo $idx_attr; ?>"
          name="fictioneer_resource_card[downloads][<?php echo $idx_attr; ?>][size]"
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
          name="fictioneer_resource_card[downloads][<?php echo $idx_attr; ?>][new_tab]"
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
 * Render the Book / Resource Card meta box.
 *
 * @param WP_Post $post  Current post object.
 */

function fictioneer_render_resource_card_metabox( $post ) {
  $data = fictioneer_resource_card_get_data( $post->ID );
  $has_story_ebook = $post->post_type === 'fcn_story' && absint( get_post_meta( $post->ID, 'fictioneer_story_ebook_upload_one', true ) ) > 0;

  wp_nonce_field( "fcn_resource_card_{$post->ID}", 'fictioneer_resource_card_nonce' );

  $text_fields = array(
    'heading' => __( 'Card Heading (optional)', 'fictioneer' ),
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
  <div class="fcn-rc-admin" data-fcn-rc-container data-max-rows="<?php echo esc_attr( (string) FICTIONEER_RESOURCE_CARD_MAX_DOWNLOADS ); ?>">
    <div class="fcn-rc-admin__toggles">
      <label class="fcn-rc-admin__checkbox">
        <input type="checkbox" name="fictioneer_resource_card[enabled]" value="1" <?php checked( $data['enabled'] ); ?>>
        <span><?php esc_html_e( 'Enable Resource Card', 'fictioneer' ); ?></span>
      </label>
      <label class="fcn-rc-admin__checkbox">
        <input type="checkbox" name="fictioneer_resource_card[auto_append]" value="1" <?php checked( $data['auto_append'] ); ?>>
        <span><?php esc_html_e( 'Auto-append below content', 'fictioneer' ); ?></span>
      </label>
      <?php if ( $has_story_ebook ) : ?>
        <label class="fcn-rc-admin__checkbox">
          <input type="checkbox" name="fictioneer_resource_card[include_story_ebook]" value="1" <?php checked( $data['include_story_ebook'] ); ?>>
          <span><?php esc_html_e( 'Include uploaded story eBook', 'fictioneer' ); ?></span>
        </label>
      <?php endif; ?>
    </div>

    <p class="description">
      <?php esc_html_e( 'Use [fictioneer_resource_card] to place this card manually anywhere inside the post or story.', 'fictioneer' ); ?>
    </p>

    <div class="fcn-rc-admin__grid">
      <?php foreach ( $text_fields as $key => $label ) : ?>
        <div class="fcn-rc-admin__field">
          <label class="fcn-rc-admin__label" for="fcn-rc-<?php echo esc_attr( $key ); ?>">
            <?php echo esc_html( $label ); ?>
          </label>
          <input
            type="text"
            id="fcn-rc-<?php echo esc_attr( $key ); ?>"
            name="fictioneer_resource_card[<?php echo esc_attr( $key ); ?>]"
            value="<?php echo esc_attr( $data[ $key ] ); ?>"
            class="widefat"
          >
        </div>
      <?php endforeach; ?>
    </div>

    <div class="fcn-rc-admin__field fcn-rc-admin__field--note">
      <label class="fcn-rc-admin__label" for="fcn-rc-note">
        <?php esc_html_e( 'Note / Short Summary', 'fictioneer' ); ?>
      </label>
      <textarea
        id="fcn-rc-note"
        name="fictioneer_resource_card[note]"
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
            fictioneer_render_resource_card_download_row( $index, $row );
          }
        ?>
      </div>
    </div>

    <template id="fcn-rc-row-template">
      <?php fictioneer_render_resource_card_download_row( '__INDEX__', [] ); ?>
    </template>
  </div>
  <?php
}

/**
 * Save Book / Resource Card meta box data.
 *
 * @param int $post_id  Post ID being saved.
 */

function fictioneer_save_resource_card_metabox( $post_id ) {
  $nonce = isset( $_POST['fictioneer_resource_card_nonce'] )
    ? sanitize_text_field( wp_unslash( $_POST['fictioneer_resource_card_nonce'] ) )
    : '';

  if ( ! wp_verify_nonce( $nonce, "fcn_resource_card_{$post_id}" ) ) {
    return;
  }

  if ( fictioneer_save_guard( $post_id ) ) {
    return;
  }

  $post_type = get_post_type( $post_id );

  if ( $post_type !== 'post' && $post_type !== 'fcn_story' ) {
    return;
  }

  if ( function_exists( 'fictioneer_validate_save_action_user' ) ) {
    if ( ! fictioneer_validate_save_action_user( $post_id, $post_type ) ) {
      return;
    }
  } elseif ( ! current_user_can( 'edit_post', $post_id ) ) {
    return;
  }

  $raw = isset( $_POST['fictioneer_resource_card'] ) && is_array( $_POST['fictioneer_resource_card'] )
    ? wp_unslash( $_POST['fictioneer_resource_card'] )
    : [];

  $enabled = ! empty( $raw['enabled'] );

  if ( ! $enabled ) {
    delete_post_meta( $post_id, 'fictioneer_resource_card' );
    return;
  }

  $data = array(
    'enabled' => true,
    'auto_append' => ! empty( $raw['auto_append'] ),
    'include_story_ebook' => $post_type === 'fcn_story' && ! empty( $raw['include_story_ebook'] ),
    'heading' => '',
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

  $text_keys = ['heading', 'author', 'edition', 'isbn', 'publisher', 'pub_date', 'language', 'length', 'format', 'file_size'];
  $has_content = $data['include_story_ebook'];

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
      if ( count( $data['downloads'] ) >= FICTIONEER_RESOURCE_CARD_MAX_DOWNLOADS ) {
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

  if ( ! $has_content ) {
    delete_post_meta( $post_id, 'fictioneer_resource_card' );
    return;
  }

  update_post_meta( $post_id, 'fictioneer_resource_card', $data );
}
add_action( 'save_post', 'fictioneer_save_resource_card_metabox' );

// =============================================================================
// FRONTEND ASSETS & RENDERING
// =============================================================================

/**
 * Register frontend CSS and enqueue conditionally on singular posts/stories.
 */

function fictioneer_resource_card_register_styles() {
  wp_register_style(
    'fictioneer-resource-card',
    get_template_directory_uri() . '/assets/css/resource-card.css',
    ['fictioneer-application'],
    fictioneer_resource_card_asset_version( 'assets/css/resource-card.css' )
  );

  if ( is_singular( ['post', 'fcn_story'] ) ) {
    $post_id = get_queried_object_id();

    if ( $post_id > 0 && ! post_password_required( $post_id ) ) {
      $data = fictioneer_resource_card_get_data( $post_id );

      if ( $data['enabled'] ) {
        wp_enqueue_style( 'fictioneer-resource-card' );
      }
    }
  }
}
add_action( 'wp_enqueue_scripts', 'fictioneer_resource_card_register_styles', 20 );

/**
 * Build HTML for a post's resource card.
 *
 * @param int  $post_id     Post ID to render.
 * @param bool $mark_shown  Whether to record the post ID as rendered.
 *
 * @return string Card HTML or empty string.
 */

function fictioneer_render_resource_card_html( $post_id, $mark_shown = true ) : string {
  $post_id = absint( $post_id );

  if ( $post_id < 1 ) {
    return '';
  }

  $post = get_post( $post_id );

  if ( ! $post || ! in_array( $post->post_type, ['post', 'fcn_story'], true ) ) {
    return '';
  }

  if ( get_post_status( $post_id ) !== 'publish' && ! current_user_can( 'read_post', $post_id ) ) {
    return '';
  }

  if ( post_password_required( $post_id ) ) {
    return '';
  }

  $data = fictioneer_resource_card_get_data( $post_id );

  if ( ! $data['enabled'] ) {
    return '';
  }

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

  if ( $data['include_story_ebook'] && $post->post_type === 'fcn_story' ) {
    $ebook = fictioneer_resource_card_get_story_ebook_download( $post_id );

    if ( $ebook !== null ) {
      $downloads[] = $ebook;
    }
  }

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

  if ( $data['heading'] === '' && $data['note'] === '' && empty( $meta_items ) && empty( $downloads ) ) {
    return '';
  }

  wp_enqueue_style( 'fictioneer-resource-card' );

  if ( $mark_shown ) {
    fictioneer_resource_card_rendered_tracker( $post_id, true );
  }

  ob_start();
  ?>
  <section class="fcn-resource-card" aria-label="<?php echo esc_attr( $data['heading'] !== '' ? $data['heading'] : __( 'Resource Details & Downloads', 'fictioneer' ) ); ?>">
    <?php if ( $data['heading'] !== '' || $data['note'] !== '' ) : ?>
      <div class="fcn-resource-card__header">
        <?php if ( $data['heading'] !== '' ) : ?>
          <h3 class="fcn-resource-card__title"><?php echo esc_html( $data['heading'] ); ?></h3>
        <?php endif; ?>
        <?php if ( $data['note'] !== '' ) : ?>
          <p class="fcn-resource-card__note"><?php echo nl2br( esc_html( $data['note'] ) ); ?></p>
        <?php endif; ?>
      </div>
    <?php endif; ?>

    <?php if ( ! empty( $meta_items ) ) : ?>
      <dl class="fcn-resource-card__meta">
        <?php foreach ( $meta_items as $item ) : ?>
          <div class="fcn-resource-card__meta-item">
            <dt class="fcn-resource-card__meta-label"><?php echo esc_html( $item['label'] ); ?></dt>
            <dd class="fcn-resource-card__meta-value"><?php echo esc_html( $item['value'] ); ?></dd>
          </div>
        <?php endforeach; ?>
      </dl>
    <?php endif; ?>

    <?php if ( ! empty( $downloads ) ) : ?>
      <div class="fcn-resource-card__downloads">
        <div class="fcn-resource-card__downloads-title"><?php esc_html_e( 'Downloads', 'fictioneer' ); ?></div>
        <ul class="fcn-resource-card__download-list">
          <?php foreach ( $downloads as $index => $download ) : ?>
            <?php
              $button_class = $index === 0 ? 'fcn-resource-card__button fcn-resource-card__button--primary' : 'fcn-resource-card__button fcn-resource-card__button--secondary';
              $label = $download['label'] !== ''
                ? $download['label']
                : ( $download['format'] !== '' ? sprintf( __( 'Download %s', 'fictioneer' ), $download['format'] ) : __( 'Download', 'fictioneer' ) );
              $details = array_filter( [ $download['format'], $download['size'] ] );
            ?>
            <li class="fcn-resource-card__download-item">
              <a
                class="<?php echo esc_attr( $button_class ); ?>"
                href="<?php echo esc_url( $download['url'] ); ?>"
                <?php if ( ! empty( $download['new_tab'] ) ) : ?>
                  target="_blank"
                  rel="noopener noreferrer"
                <?php endif; ?>
              >
                <span class="fcn-resource-card__button-label"><?php echo esc_html( $label ); ?></span>
                <?php if ( ! empty( $details ) ) : ?>
                  <span class="fcn-resource-card__button-meta"><?php echo esc_html( implode( ' · ', $details ) ); ?></span>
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
 * Shortcode callback for [fictioneer_resource_card].
 *
 * @param array $atts  Shortcode attributes.
 *
 * @return string Rendered card HTML or empty string.
 */

function fictioneer_shortcode_resource_card( $atts = [] ) : string {
  $atts = shortcode_atts(
    array(
      'id' => 0
    ),
    (array) $atts,
    'fictioneer_resource_card'
  );

  $post_id = absint( $atts['id'] );

  if ( $post_id < 1 ) {
    $post_id = get_the_ID() ?: 0;
  }

  return fictioneer_render_resource_card_html( $post_id, true );
}
add_shortcode( 'fictioneer_resource_card', 'fictioneer_shortcode_resource_card' );

/**
 * Auto-append resource card to singular post/fcn_story content when enabled.
 *
 * Runs after do_shortcode() (priority 20) so manual shortcode placement
 * suppresses duplicate auto-appending.
 *
 * @param string $content  Post content HTML.
 *
 * @return string Content HTML with optional card appended.
 */

function fictioneer_resource_card_auto_append( $content ) : string {
  if ( ! is_singular( ['post', 'fcn_story'] ) || ! in_the_loop() || ! is_main_query() ) {
    return $content;
  }

  $post_id = get_the_ID();

  if ( ! $post_id || post_password_required( $post_id ) ) {
    return $content;
  }

  if ( fictioneer_resource_card_rendered_tracker( $post_id ) ) {
    return $content;
  }

  $data = fictioneer_resource_card_get_data( $post_id );

  if ( ! $data['enabled'] || ! $data['auto_append'] ) {
    return $content;
  }

  $card_html = fictioneer_render_resource_card_html( $post_id, true );

  if ( $card_html === '' ) {
    return $content;
  }

  return $content . "\n" . $card_html;
}
add_filter( 'the_content', 'fictioneer_resource_card_auto_append', 20 );
