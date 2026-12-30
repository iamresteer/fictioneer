<?php
/**
 * Template Name: Downloads
 *
 * Shows a paginated list of all published `fcn_download` items with hooks for
 * customization. Uses the "Blog pages show at most" (posts_per_page) option
 * under Settings > Reading.
 *
 * @package WordPress
 * @subpackage Fictioneer
 * @since 5.35.5
 */


use Fictioneer\Utils;

// Setup
$post_id = get_the_ID();
$page = Utils::get_global_page(); // Handles both `paged` and `page` query vars
$is_protected = post_password_required( $post_id );
$list_of_downloads = null;
$query_args = [];

if ( ! $is_protected ) {
  // Prepare query
  $query_args = array(
    'fictioneer_query_name' => 'downloads_list',
    'post_type' => 'fcn_download',
    'post_status' => 'publish',
    'orderby' => 'date',
    'order' => 'DESC',
    'paged' => $page,
    'posts_per_page' => absint( get_option( 'posts_per_page', 8 ) ) ?: 8
  );

  // Filter query arguments
  $query_args = apply_filters( 'fictioneer_filter_downloads_query_args', $query_args, $post_id );

  // Query downloads
  $list_of_downloads = new WP_Query( $query_args );

  // Prime thumbnail cache
  if ( function_exists( 'update_post_thumbnail_cache' ) ) {
    update_post_thumbnail_cache( $list_of_downloads );
  }

  // Prime author cache
  if ( function_exists( 'update_post_author_caches' ) ) {
    update_post_author_caches( $list_of_downloads->posts );
  }
}

// Header
get_header();

?>

<main id="main" class="main singular downloads">

  <?php do_action( 'fictioneer_main', 'downloads' ); ?>

  <div class="main__wrapper">

    <?php do_action( 'fictioneer_main_wrapper' ); ?>

    <?php while ( have_posts() ) : the_post(); ?>

      <?php
        // Setup
        $title = trim( get_the_title() );
        $breadcrumb_name = empty( $title ) ? __( 'Downloads', 'fictioneer' ) : $title;
        $this_breadcrumb = [ $breadcrumb_name, get_the_permalink() ];

        // Arguments for hooks and templates
        $hook_args = array(
          'current_page' => $page,
          'post_id' => $post_id,
          'downloads' => $list_of_downloads,
          'queried_type' => 'fcn_download',
          'query_args' => $query_args
        );
      ?>

      <article id="singular-<?php echo esc_attr( (string) $post_id ); ?>" class="singular__article downloads__article">

        <?php if ( ! empty( $title ) ) : ?>
          <header class="singular__header downloads__header">
            <h1 class="singular__title downloads__title"><?php echo esc_html( $title ); ?></h1>
          </header>
        <?php endif; ?>

        <?php if ( $is_protected || get_the_content() ) : ?>
          <section class="singular__content downloads__content content-section">
            <?php the_content(); ?>
          </section>
        <?php endif; ?>

        <?php if ( ! $is_protected ) : ?>
          <?php do_action( 'fictioneer_downloads_after_content', $hook_args ); ?>
        <?php endif; ?>

      </article>

    <?php endwhile; ?>

  </div>

  <?php do_action( 'fictioneer_main_end', 'downloads' ); ?>

</main>

<?php
  // Footer arguments
  $footer_args = array(
    'post_type' => 'page',
    'post_id' => $post_id,
    'current_page' => $page,
    'downloads' => $list_of_downloads,
    'breadcrumbs' => array(
      [fcntr( 'frontpage' ), get_home_url()]
    )
  );

  // Add current breadcrumb
  $footer_args['breadcrumbs'][] = $this_breadcrumb;

  // Get footer with breadcrumbs
  get_footer( null, $footer_args );
?>
