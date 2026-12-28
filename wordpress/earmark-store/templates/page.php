<?php
/**
 * Page around the music page, an album, or the list of albums: header and footer of the theme, our
 * content over the whole width in between. Works for block themes and classic themes.
 *
 * @package Earmark_Store
 */

namespace Earmark_Store;

defined( 'ABSPATH' ) || exit;

ob_start();
if ( is_page() ) {
	while ( have_posts() ) {
		the_post();
		Catalogue::$heading = Track::title( get_the_ID() );
		the_content();
		Catalogue::$heading = '';
	}
} elseif ( is_singular() ) {
	the_post();
	echo post_password_required() ? get_the_password_form() : Albums::page_html( get_the_ID() ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped there.
} else {
	echo Albums::archive_html(); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped there.
}
$earmark_store_content = '<main id="earmark-content" class="earmark-page">' . ob_get_clean() . '</main>';

if ( wp_is_block_theme() ) {
	// Rendered before the head, so that styles of the blocks are known there.
	$earmark_store_parts = array();
	foreach ( array( 'header', 'footer' ) as $earmark_store_part ) {
		$earmark_store_parts[] = get_block_template( get_stylesheet() . '//' . $earmark_store_part, 'wp_template_part' )
			? do_blocks( '<!-- wp:template-part {"slug":"' . $earmark_store_part . '","tagName":"' . $earmark_store_part . '"} /-->' ) : '';
	}
	?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<?php if ( ! has_action( 'wp_head', '_block_template_viewport_meta_tag' ) ) : ?>
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<?php endif; ?>
	<?php wp_head(); ?>
</head>
<body <?php body_class(); ?>>
	<?php wp_body_open(); ?>
<div class="wp-site-blocks"><?php echo $earmark_store_parts[0] . $earmark_store_content . $earmark_store_parts[1]; // phpcs:ignore WordPress.Security.EscapeOutput -- rendered blocks. ?></div>
	<?php wp_footer(); ?>
</body>
</html>
	<?php
} else {
	get_header();
	echo $earmark_store_content; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above.
	get_footer();
}
