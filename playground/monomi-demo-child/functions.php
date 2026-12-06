<?php
/**
 * Monomi Demo Child: code that the pending Contact Form 7 update breaks.
 *
 * Contact Form 7 5.9 is installed and 6.x is pending. 6.x removes the legacy
 * shortcode API, a hook and a few functions, and adds required arguments to
 * the tag generators. Monomi's code diff finds the usages below.
 *
 * Nothing here runs except the add_action() calls: the functions exist only
 * to be found by Monomi's static analysis.
 *
 * @package MonomiDemoChild
 */

defined( 'ABSPATH' ) || exit;

add_action( 'wp_enqueue_scripts', 'monomi_demo_child_styles' );

/**
 * Loads the parent theme's stylesheet.
 *
 * @return void
 */
function monomi_demo_child_styles() {
	wp_enqueue_style( 'storefront-style', get_template_directory_uri() . '/style.css', array(), wp_get_theme( 'storefront' )->get( 'Version' ) );
}

/**
 * Registers a form tag with the legacy API (removed in Contact Form 7 6.x: fatal error when called).
 *
 * @return void
 */
function monomi_demo_child_legacy_form_tag() {
	wpcf7_add_shortcode( 'monomi_demo', 'monomi_demo_child_form_tag_html' );
}

/**
 * Renders the legacy form tag.
 *
 * @param array $tag Form tag.
 * @return string
 */
function monomi_demo_child_form_tag_html( $tag ) {
	$tags = wpcf7_scan_shortcode( array( 'type' => 'text' ) );
	return '<span class="monomi-demo">' . count( $tags ) . '</span>';
}

/**
 * Calls a tag generator with one argument (6.x requires more).
 *
 * @param WPCF7_ContactForm $contact_form Contact form.
 * @return void
 */
function monomi_demo_child_tag_generator( $contact_form ) {
	wpcf7_tag_generator_text( $contact_form );
}

/**
 * Shows the welcome panel when it exists (guarded: the panel silently goes away).
 *
 * @return void
 */
function monomi_demo_child_welcome() {
	if ( function_exists( 'wpcf7_welcome_panel' ) ) {
		wpcf7_welcome_panel();
	}
}

// A hook that 6.x no longer fires: this output silently disappears.
add_action( 'wpcf7_post_edit_form_tag', 'monomi_demo_child_form_note' );

/**
 * Prints a note on the contact form edit screen.
 *
 * @return void
 */
function monomi_demo_child_form_note() {
	echo '<p class="description">Monomi demo: added by the child theme.</p>';
}
