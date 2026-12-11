<?php
/**
 * Motion layer: scroll reveals and scroll effects by CSS class, in any theme or page builder (Elementor's "CSS Classes"
 * field, the block editor's "Additional CSS class(es)", or theme markup):
 *   lc-reveal (data-lc-from up|down|left|right|zoom|fade, data-lc-delay), lc-stagger, lc-split-text, lc-image-reveal,
 *   lc-parallax (data-lc-speed), lc-scrub / lc-scrub-scale / lc-scrub-x / lc-scrub-fade (--lc-p 0..1),
 *   lc-pin > lc-pin-inner (> lc-pin-x), lc-marquee (data-lc-speed seconds), lc-counter.
 * About 4 KB gzipped, transform and opacity only, nothing hidden without JavaScript, prefers-reduced-motion respected.
 * Smooth scrolling (Lenis, MIT) loads only when switched on.
 *
 *   GET  /livecrafts/v1/motion   {enabled, level, smooth}
 *   POST /livecrafts/v1/motion   same fields (administrators)
 */

if ( ! defined( 'ABSPATH' ) ) exit;

const LIVECRAFTS_MOTION_OPTION = 'livecrafts_motion';
const LIVECRAFTS_MOTION_LEVELS = array( 'subtle', 'standard', 'expressive' );

function livecrafts_motion_settings() {
	$s = get_option( LIVECRAFTS_MOTION_OPTION, array() );
	if ( ! is_array( $s ) ) $s = array();
	$level = isset( $s['level'] ) ? (string) $s['level'] : '';
	return array(
		'enabled' => ! empty( $s['enabled'] ),
		'level'   => in_array( $level, LIVECRAFTS_MOTION_LEVELS, true ) ? $level : 'standard',
		'smooth'  => ! empty( $s['smooth'] ),
	);
}

function livecrafts_motion_save( $patch ) {
	$cur = livecrafts_motion_settings();
	if ( array_key_exists( 'enabled', $patch ) ) $cur['enabled'] = (bool) $patch['enabled'];
	if ( isset( $patch['level'] ) && in_array( (string) $patch['level'], LIVECRAFTS_MOTION_LEVELS, true ) ) $cur['level'] = (string) $patch['level'];
	if ( array_key_exists( 'smooth', $patch ) ) $cur['smooth'] = (bool) $patch['smooth'];
	update_option( LIVECRAFTS_MOTION_OPTION, $cur, true );
	return $cur;
}

/** Page builders' own editing screens show everything in place (nothing waits for a scroll there). */
function livecrafts_motion_in_editor() {
	foreach ( array( 'elementor-preview', 'et_fb', 'fl_builder', 'bricks', 'ct_builder', 'vc_editable' ) as $k ) {
		if ( isset( $_GET[ $k ] ) ) return true; // phpcs:ignore WordPress.Security.NonceVerification
	}
	return function_exists( 'is_customize_preview' ) && is_customize_preview();
}

function livecrafts_motion_active() {
	$s = livecrafts_motion_settings();
	return $s['enabled'] && ! is_admin() && ! livecrafts_motion_in_editor() && ! wp_doing_ajax();
}

add_action( 'wp_enqueue_scripts', function () {
	if ( ! livecrafts_motion_active() ) return;
	$s    = livecrafts_motion_settings();
	$deps = array();
	if ( $s['smooth'] ) {
		wp_enqueue_style( 'livecrafts-lenis', LIVECRAFTS_URL . 'assets/vendor/lenis.css', array(), '1.3.30' );
		wp_register_script( 'livecrafts-lenis', LIVECRAFTS_URL . 'assets/vendor/lenis.min.js', array(), '1.3.30', array( 'in_footer' => true, 'strategy' => 'defer' ) );
		$deps[] = 'livecrafts-lenis';
	}
	wp_enqueue_style( 'livecrafts-motion', LIVECRAFTS_URL . 'assets/motion.css', array(), LIVECRAFTS_VERSION );
	wp_enqueue_script( 'livecrafts-motion', LIVECRAFTS_URL . 'assets/motion.js', $deps, LIVECRAFTS_VERSION, array( 'in_footer' => true, 'strategy' => 'defer' ) );
	wp_add_inline_script( 'livecrafts-motion', 'window.lcMotionConfig=' . wp_json_encode( array( 'level' => $s['level'], 'smooth' => $s['smooth'] ) ) . ';', 'before' );
} );

/**
 * As early as possible in <head>: mark the page so motion.css may hide what will animate in. If motion.js has not run
 * after 3 seconds (blocked, failed, very slow), the mark comes off and everything shows.
 */
add_action( 'wp_head', function () {
	if ( ! livecrafts_motion_active() ) return;
	$level = livecrafts_motion_settings()['level'];
	$js    = "(function(h){h.classList.add('lc-motion','lc-motion-" . esc_js( $level ) . "');setTimeout(function(){if(!window.lcMotion)h.classList.remove('lc-motion')},3000)})(document.documentElement);";
	if ( function_exists( 'wp_print_inline_script_tag' ) ) wp_print_inline_script_tag( $js, array( 'id' => 'livecrafts-motion-mark' ) );
	else echo '<script id="livecrafts-motion-mark">' . $js . "</script>\n"; // phpcs:ignore WordPress.Security.EscapeOutput
}, 1 );

add_action( 'rest_api_init', function () {
	register_rest_route( 'livecrafts/v1', '/motion', array(
		array( 'methods' => 'GET', 'callback' => function () { return array( 'ok' => true ) + livecrafts_motion_settings(); }, 'permission_callback' => 'livecrafts_rest_permission' ),
		array( 'methods' => 'POST', 'callback' => function ( WP_REST_Request $req ) {
			$patch = array();
			foreach ( array( 'enabled', 'level', 'smooth' ) as $k ) if ( $req->has_param( $k ) ) $patch[ $k ] = $req->get_param( $k );
			if ( isset( $patch['enabled'] ) ) $patch['enabled'] = rest_sanitize_boolean( $patch['enabled'] );
			if ( isset( $patch['smooth'] ) ) $patch['smooth'] = rest_sanitize_boolean( $patch['smooth'] );
			return array( 'ok' => true ) + livecrafts_motion_save( $patch );
		}, 'permission_callback' => 'livecrafts_admin_permission' ),
	) );
} );
