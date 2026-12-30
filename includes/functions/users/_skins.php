<?php

use Fictioneer\Sanitizer;
use Fictioneer\Utils;

// =============================================================================
// AJAX: SAVE SKINS FOR USERS
// =============================================================================

/**
 * AJAX: Save skins JSON.
 *
 * Note: Skins are not evaluated server-side, only stored as JSON string.
 * Everything else happens client-side.
 *
 * @since 5.26.0
 */

function fictioneer_ajax_save_skins() {
  if ( ! get_option( 'fictioneer_enable_css_skins' ) ) {
    wp_send_json_error( null, 403 );
  }

  \Fictioneer\Utils_Admin::check_rate_limit( 'fictioneer_ajax_save_skins', 5 );

  $user = \Fictioneer\Utils_Admin::get_validated_ajax_user();

  if ( ! $user ) {
    wp_send_json_error( array( 'error' => 'Request did not pass validation.' ) );
  }

  $skins = $_POST['skins'] ?? '';

  if ( ! is_string( $skins ) || $skins === '' ) {
    wp_send_json_error( array( 'error' => 'Missing arguments.' ) );
  }

  if ( strlen( $skins ) > 65536 ) {
    wp_send_json_error( array( 'error' => 'Payload too large (SKIN-008).' ) );
  }

  $skins = wp_check_invalid_utf8( $skins, true );

  if ( $skins === '' ) {
    wp_send_json_error( array( 'error' => 'Invalid encoding.' ) );
  }

  $raw_json = wp_unslash( $skins );

  if ( $raw_json && Utils::json_validate( $raw_json ) ) {
    $decoded = json_decode( $raw_json, true );
    $fingerprint = Utils::get_user_fingerprint( $user->ID );

    if ( ! is_array( $decoded ) || ! isset( $decoded['data'] ) || ! is_array( $decoded['data'] ) ) {
      wp_send_json_error( array( 'error' => 'Invalid JSON (SKIN-001).' ) );
    }

    if ( ( $decoded['fingerprint'] ?? 0 ) !== $fingerprint ) {
      wp_send_json_error( array( 'error' => 'Invalid JSON (SKIN-002).' ) );
    }

    if ( count( $decoded ) > 3 ) {
      wp_send_json_error( array( 'error' => 'Invalid JSON (SKIN-003).' ) );
    }

    $allowed_keys = ['name', 'author', 'version', 'css'];

    foreach ( $decoded['data'] as $skin_key => $sub_array ) {
      if ( ! is_array( $sub_array ) ) {
        wp_send_json_error( array( 'error' => 'Invalid JSON (SKIN-004).' ) );
      }

      if ( count( $sub_array ) > 4 ) {
        wp_send_json_error( array( 'error' => 'Invalid JSON (SKIN-005).' ) );
      }

      foreach ( $sub_array as $sub_key => $value ) {
        if ( ! in_array( $sub_key, $allowed_keys, true ) ) {
          wp_send_json_error( array( 'error' => 'Invalid JSON (SKIN-006).' ) );
        }

        if ( $sub_key === 'css' ) {
          if ( ! is_string( $value ) ) {
            wp_send_json_error( array( 'error' => 'Invalid CSS (SKIN-007).' ) );
          }

          $sanitized_css = Sanitizer::sanitize_css( $value, true, false );

          if ( $sanitized_css === '' ) {
            wp_send_json_error( array( 'error' => 'Invalid CSS (SKIN-007).' ) );
          }

          $decoded['data'][ $skin_key ]['css'] = $sanitized_css;
        } elseif ( $value !== null && ! is_string( $value ) ) {
          wp_send_json_error( array( 'error' => 'Invalid JSON (SKIN-006).' ) );
        } elseif ( is_string( $value ) ) {
          $decoded['data'][ $skin_key ][ $sub_key ] = sanitize_text_field( $value );
        }
      }
    }

    $clean_skins = wp_json_encode( $decoded );

    if ( ! is_string( $clean_skins ) || $clean_skins === '' ) {
      wp_send_json_error( array( 'error' => 'Skins could not be uploaded.' ) );
    }

    delete_user_meta( $user->ID, 'fictioneer_skins' ); // Just easier this way

    if ( update_user_meta( $user->ID, 'fictioneer_skins', wp_slash( $clean_skins ) ) ) {
      wp_send_json_success( array( 'message' => __( 'Skins uploaded successfully.', 'fictioneer' ) ) );
    } else {
      wp_send_json_error( array( 'error' => 'Skins could not be uploaded.' ) );
    }
  }

  wp_send_json_error( array( 'error' => 'An unknown error occurred.' ) );
}

if ( get_option( 'fictioneer_enable_css_skins' ) ) {
  add_action( 'wp_ajax_fictioneer_ajax_save_skins', 'fictioneer_ajax_save_skins' );
}

/**
 * AJAX: Sends skins JSON
 *
 * @since 5.26.0
 */

function fictioneer_ajax_get_skins() {
  // Enabled?
  if ( ! get_option( 'fictioneer_enable_css_skins' ) ) {
    wp_send_json_error( null, 403 );
  }

  // Rate limit
  \Fictioneer\Utils_Admin::check_rate_limit( 'fictioneer_ajax_get_skins', 5 );

  // Setup and validations
  $user = \Fictioneer\Utils_Admin::get_validated_ajax_user();

  if ( ! $user ) {
    wp_send_json_error( array( 'error' => 'Request did not pass validation.' ) );
  }

  // Look for saved skins on user...
  $skins = get_user_meta( $user->ID, 'fictioneer_skins', true );

  // Response
  if ( $skins ) {
    wp_send_json_success(
      array(
        'skins' => $skins,
        'message' => __( 'Skins downloaded and applied successfully.', 'fictioneer' )
      )
    );
  }

  wp_send_json_error();
}

if ( get_option( 'fictioneer_enable_css_skins' ) ) {
  add_action( 'wp_ajax_fictioneer_ajax_get_skins', 'fictioneer_ajax_get_skins' );
}
