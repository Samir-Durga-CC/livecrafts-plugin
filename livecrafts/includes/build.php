<?php
/**
 * Build mode: the assistant may create a whole theme and switch to it (a new site built from scratch, or a full redesign).
 * Off by default. An administrator turns it on for a while with their WordPress password (the same check as a deploy),
 * or from wp-admin (Livecrafts settings); sites the platform made for building may define LIVECRAFTS_BUILD_MODE.
 * Themes it creates carry a .livecrafts marker: it never writes into a theme it did not make.
 *
 *   GET  /livecrafts/v1/build-mode                   {on, until, constant}
 *   POST /livecrafts/v1/build-mode                   {password, hours 1-720} on | {off: true} off
 *   POST /livecrafts/v1/theme/create                 {slug, name, description, files: {path: content}, activate, replace}
 *   POST /livecrafts/v1/theme/activate               {slug}
 */

if ( ! defined( 'ABSPATH' ) ) exit;

const LIVECRAFTS_BUILD_OPTION = 'livecrafts_build_mode';
const LIVECRAFTS_THEME_MARKER = '.livecrafts';
const LIVECRAFTS_THEME_FILE   = '/^[A-Za-z0-9_-]+(\/[A-Za-z0-9_.-]+)*\.(php|css|js|json|html|txt|svg)$/';

function livecrafts_build_state() {
	if ( defined( 'LIVECRAFTS_BUILD_MODE' ) && LIVECRAFTS_BUILD_MODE ) return array( 'on' => true, 'until' => null, 'constant' => true );
	$s     = get_option( LIVECRAFTS_BUILD_OPTION, array() );
	$until = is_array( $s ) && isset( $s['until'] ) ? (int) $s['until'] : 0;
	return array( 'on' => $until > time(), 'until' => $until > time() ? gmdate( 'c', $until ) : null, 'constant' => false );
}

function livecrafts_build_mode_on() { return livecrafts_build_state()['on']; }

function livecrafts_build_set( $hours, $user_id ) {
	$hours = max( 1, min( 720, (int) $hours ) );
	update_option( LIVECRAFTS_BUILD_OPTION, array( 'until' => time() + $hours * HOUR_IN_SECONDS, 'by' => (int) $user_id ), false );
	livecrafts_access_log( 'build_mode_on', $user_id, 'for ' . $hours . ' h' );
}

function livecrafts_build_off( $user_id ) {
	delete_option( LIVECRAFTS_BUILD_OPTION );
	livecrafts_access_log( 'build_mode_off', $user_id, '' );
}

function livecrafts_build_required() {
	if ( livecrafts_build_mode_on() ) return true;
	return new WP_Error( 'livecrafts_build_off', 'Build mode is off on this site. An administrator turns it on (Livecrafts settings in wp-admin, or the Build dialog in the app with their password).', array( 'status' => 403 ) );
}

/** The theme folder for a slug (it may not exist yet), or WP_Error. */
function livecrafts_build_theme_dir( $slug ) {
	$slug = (string) $slug;
	if ( ! preg_match( '/^[a-z0-9][a-z0-9-]{1,40}$/', $slug ) ) {
		return new WP_Error( 'livecrafts_bad_slug', 'The theme slug must be 2-41 lowercase letters, digits and dashes.', array( 'status' => 400 ) );
	}
	return trailingslashit( wp_normalize_path( get_theme_root() ) ) . $slug;
}

/** Check every file before anything is written: paths, sizes, PHP syntax, JSON. Returns the clean list or WP_Error. */
function livecrafts_build_check_files( $files ) {
	if ( ! is_array( $files ) || ! $files ) return new WP_Error( 'livecrafts_no_files', 'Give the theme files as {path: content}.', array( 'status' => 400 ) );
	if ( count( $files ) > 120 ) return new WP_Error( 'livecrafts_too_many', 'At most 120 files at once.', array( 'status' => 400 ) );
	$out = array();
	$total = 0;
	foreach ( $files as $rel => $content ) {
		$rel = ltrim( str_replace( '\\', '/', (string) $rel ), '/' );
		if ( ! preg_match( LIVECRAFTS_THEME_FILE, $rel ) || strpos( $rel, '..' ) !== false ) {
			return new WP_Error( 'livecrafts_bad_path', 'Not allowed in a theme: ' . $rel . ' (php, css, js, json, html, txt, svg; letters, digits, dashes).', array( 'status' => 400 ) );
		}
		if ( ! is_string( $content ) ) return new WP_Error( 'livecrafts_bad_file', $rel . ' must be text.', array( 'status' => 400 ) );
		if ( strlen( $content ) > 400000 ) return new WP_Error( 'livecrafts_too_big', $rel . ' is larger than 400 KB.', array( 'status' => 400 ) );
		$total += strlen( $content );
		if ( preg_match( '/\.php$/i', $rel ) ) {
			$err = livecrafts_php_syntax_error( $content );
			if ( $err ) return new WP_Error( 'livecrafts_php_syntax', $rel . ': ' . $err . ' - nothing was written.', array( 'status' => 400 ) );
		}
		if ( preg_match( '/\.json$/i', $rel ) && null === json_decode( $content ) && strtolower( trim( $content ) ) !== 'null' ) {
			return new WP_Error( 'livecrafts_bad_json', $rel . ' is not valid JSON - nothing was written.', array( 'status' => 400 ) );
		}
		$out[ $rel ] = $content;
	}
	if ( $total > 3000000 ) return new WP_Error( 'livecrafts_too_big', 'The theme is larger than 3 MB in one call; send it in parts (replace: true).', array( 'status' => 400 ) );
	return $out;
}

function livecrafts_rest_theme_create( WP_REST_Request $req ) {
	$ok = livecrafts_build_required();
	if ( is_wp_error( $ok ) ) return $ok;
	$slug = (string) $req->get_param( 'slug' );
	$dir  = livecrafts_build_theme_dir( $slug );
	if ( is_wp_error( $dir ) ) return $dir;
	$files = livecrafts_build_check_files( $req->get_param( 'files' ) );
	if ( is_wp_error( $files ) ) return $files;
	$replace = rest_sanitize_boolean( $req->get_param( 'replace' ) );
	$exists  = is_dir( $dir );
	if ( $exists && ! file_exists( $dir . '/' . LIVECRAFTS_THEME_MARKER ) ) {
		return new WP_Error( 'livecrafts_not_ours', 'A theme "' . $slug . '" already exists and was not made by Livecrafts. Choose another slug.', array( 'status' => 409 ) );
	}
	if ( $exists && ! $replace ) {
		return new WP_Error( 'livecrafts_theme_exists', 'The theme "' . $slug . '" exists. Send replace: true to write these files into it, or edit single files.', array( 'status' => 409 ) );
	}
	$name = trim( (string) $req->get_param( 'name' ) );
	if ( ! $exists ) {
		// A new theme needs a stylesheet header and an entry template; write the header when it is missing.
		if ( ! isset( $files['style.css'] ) || ! preg_match( '/Theme Name\s*:/i', $files['style.css'] ) ) {
			$header = "/*\nTheme Name: " . ( $name !== '' ? str_replace( '*/', '', $name ) : $slug ) . "\nDescription: " . str_replace( '*/', '', (string) $req->get_param( 'description' ) )
				. "\nVersion: 1.0.0\nRequires at least: 6.4\nText Domain: " . $slug . "\nAuthor: Livecrafts\n*/\n";
			$files['style.css'] = $header . ( isset( $files['style.css'] ) ? $files['style.css'] : '' );
		}
		if ( ! isset( $files['templates/index.html'] ) && ! isset( $files['index.php'] ) ) {
			return new WP_Error( 'livecrafts_no_index', 'A new theme needs templates/index.html (block theme) or index.php (classic theme).', array( 'status' => 400 ) );
		}
	}
	if ( ! wp_mkdir_p( $dir ) || ! is_writable( $dir ) ) {
		return new WP_Error( 'livecrafts_not_writable', 'The server does not allow creating ' . livecrafts_rel_path( $dir ) . ' (file permissions).', array( 'status' => 500 ) );
	}
	$written = array();
	foreach ( $files as $rel => $content ) {
		$abs = $dir . '/' . $rel;
		if ( ! wp_mkdir_p( dirname( $abs ) ) || false === file_put_contents( $abs, $content, LOCK_EX ) ) {
			return new WP_Error( 'livecrafts_write_failed', 'Could not write ' . $rel . ' (' . count( $written ) . ' files were written before it).', array( 'status' => 500 ) );
		}
		if ( function_exists( 'opcache_invalidate' ) ) @opcache_invalidate( $abs, true );
		$written[] = $rel;
	}
	if ( ! $exists ) file_put_contents( $dir . '/' . LIVECRAFTS_THEME_MARKER, wp_json_encode( array( 'created' => gmdate( 'c' ), 'by' => get_current_user_id(), 'plugin' => LIVECRAFTS_VERSION ) ) );
	if ( function_exists( 'wp_clean_themes_cache' ) ) wp_clean_themes_cache();
	$theme = wp_get_theme( $slug );
	if ( $theme->errors() ) {
		return new WP_Error( 'livecrafts_theme_broken', 'The files were written but WordPress does not accept the theme: ' . $theme->errors()->get_error_message(), array( 'status' => 400 ) );
	}
	livecrafts_access_log( $exists ? 'theme_update' : 'theme_create', get_current_user_id(), $slug . ' (' . count( $written ) . ' files)' );
	$out = array( 'ok' => true, 'slug' => $slug, 'name' => $theme->get( 'Name' ), 'created' => ! $exists, 'files' => $written, 'blockTheme' => $theme->is_block_theme(), 'active' => get_stylesheet() === $slug );
	if ( rest_sanitize_boolean( $req->get_param( 'activate' ) ) && get_stylesheet() !== $slug ) {
		$out['previous'] = get_stylesheet();
		switch_theme( $slug );
		$out['active'] = get_stylesheet() === $slug;
	}
	return $out;
}

function livecrafts_rest_theme_activate( WP_REST_Request $req ) {
	$ok = livecrafts_build_required();
	if ( is_wp_error( $ok ) ) return $ok;
	$slug = (string) $req->get_param( 'slug' );
	if ( ! preg_match( '/^[a-z0-9][a-z0-9_-]{1,60}$/i', $slug ) ) return new WP_Error( 'livecrafts_bad_slug', 'Unknown theme.', array( 'status' => 400 ) );
	$theme = wp_get_theme( $slug );
	if ( ! $theme->exists() ) return new WP_Error( 'livecrafts_not_found', 'No theme "' . $slug . '" is installed.', array( 'status' => 404 ) );
	if ( $theme->errors() ) return new WP_Error( 'livecrafts_theme_broken', $theme->errors()->get_error_message(), array( 'status' => 400 ) );
	$previous = get_stylesheet();
	if ( $previous !== $slug ) switch_theme( $slug );
	livecrafts_access_log( 'theme_activate', get_current_user_id(), $previous . ' -> ' . $slug );
	return array( 'ok' => true, 'active' => get_stylesheet(), 'previous' => $previous );
}

add_action( 'rest_api_init', function () {
	$ns = 'livecrafts/v1';
	register_rest_route( $ns, '/build-mode', array(
		array( 'methods' => 'GET', 'callback' => function () { return array( 'ok' => true ) + livecrafts_build_state(); }, 'permission_callback' => 'livecrafts_admin_permission' ),
		array( 'methods' => 'POST', 'callback' => function ( WP_REST_Request $req ) {
			$user = get_current_user_id();
			if ( rest_sanitize_boolean( $req->get_param( 'off' ) ) ) { livecrafts_build_off( $user ); return array( 'ok' => true ) + livecrafts_build_state(); }
			$ok = livecrafts_check_deploy_password( $user, $req->get_param( 'password' ) );
			if ( is_wp_error( $ok ) ) return $ok;
			livecrafts_build_set( $req->get_param( 'hours' ) ? $req->get_param( 'hours' ) : 24, $user );
			return array( 'ok' => true ) + livecrafts_build_state();
		}, 'permission_callback' => 'livecrafts_admin_permission' ),
	) );
	register_rest_route( $ns, '/theme/create', array( 'methods' => 'POST', 'callback' => 'livecrafts_rest_theme_create', 'permission_callback' => 'livecrafts_admin_permission' ) );
	register_rest_route( $ns, '/theme/activate', array( 'methods' => 'POST', 'callback' => 'livecrafts_rest_theme_activate', 'permission_callback' => 'livecrafts_admin_permission' ) );
} );
