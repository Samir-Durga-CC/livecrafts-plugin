<?php
/**
 * Universal WordPress Admin Tools (owner/admin only):
 *   GET/POST /livecrafts/v1/option   read or update safe wp_options entries
 *   POST     /livecrafts/v1/wp-rest  internal WP REST API dispatcher (WooCommerce, Elementor, Yoast, ACF, core ...)
 *   POST     /livecrafts/v1/wp-cli   run WP-CLI commands when proc_open + `wp` are available on the server
 *
 * Requires livecrafts_edit + manage_options (and widget actor must also hold manage_options).
 */

if ( ! defined( 'ABSPATH' ) ) exit;

add_action( 'rest_api_init', function () {
	$r = function ( $path, $methods, $cb ) {
		register_rest_route( 'livecrafts/v1', $path, array(
			'methods' => $methods, 'callback' => $cb, 'permission_callback' => 'livecrafts_admin_permission',
		) );
	};
	$r( '/option', 'GET', 'livecrafts_rest_option_get' );
	$r( '/option', 'POST', 'livecrafts_rest_option_set' );
	$r( '/wp-rest', 'POST', 'livecrafts_rest_wp_proxy' );
	$r( '/wp-cli', 'POST', 'livecrafts_rest_wp_cli' );
} );

function livecrafts_admin_permission( $request = null ) {
	if ( ! ( livecrafts_can_edit() && current_user_can( 'manage_options' ) ) ) return false;
	$token = $request instanceof WP_REST_Request ? $request->get_header( 'x-livecrafts-actor' ) : '';
	if ( $token ) {
		$p = livecrafts_verify_token( $token );
		if ( ! $p || ! user_can( (int) $p['uid'], 'manage_options' ) ) {
			return new WP_Error( 'lc_actor', 'Only WordPress administrators (manage_options) can perform this action.', array( 'status' => 403 ) );
		}
	}
	return true;
}

function livecrafts_option_blocked_read( $name ) {
	return in_array( $name, array( 'livecrafts_secret', 'mailserver_pass', 'db_password' ), true ) || 0 === strpos( $name, 'livecrafts_' ) && false !== strpos( $name, 'secret' );
}

function livecrafts_option_blocked_write( $name ) {
	$protected = array(
		'siteurl', 'home', 'active_plugins', 'active_sitewide_plugins',
		'users_can_register', 'default_role', 'admin_email',
		'mailserver_pass', 'db_version', 'rewrite_rules',
	);
	return '' === $name || strlen( $name ) > 191 || in_array( $name, $protected, true ) || 0 === strpos( $name, 'livecrafts_' );
}

function livecrafts_rest_option_get( WP_REST_Request $req ) {
	$name = trim( (string) $req->get_param( 'name' ) );
	if ( '' === $name ) return new WP_Error( 'lc_option', 'Provide ?name=<option_name>.', array( 'status' => 400 ) );
	if ( livecrafts_option_blocked_read( $name ) ) return new WP_Error( 'lc_protected', 'That option cannot be read here.', array( 'status' => 403 ) );
	$missing = new stdClass();
	$val = get_option( $name, $missing );
	return array( 'ok' => true, 'name' => $name, 'exists' => $val !== $missing, 'value' => $val === $missing ? null : $val );
}

function livecrafts_rest_option_set( WP_REST_Request $req ) {
	$name = trim( (string) $req->get_param( 'name' ) );
	if ( livecrafts_option_blocked_write( $name ) ) {
		return new WP_Error( 'lc_protected', 'Option "' . $name . '" is protected and cannot be changed via this endpoint.', array( 'status' => 403 ) );
	}
	$before = get_option( $name, null );
	$value  = $req->get_param( 'value' );
	if ( null === $value ) {
		delete_option( $name );
		return array( 'ok' => true, 'name' => $name, 'deleted' => true, 'before' => $before, 'after' => null );
	}
	$autoload = $req->get_param( 'autoload' );
	update_option( $name, $value, null === $autoload ? null : (bool) $autoload );
	return array( 'ok' => true, 'name' => $name, 'before' => $before, 'after' => get_option( $name, null ) );
}

function livecrafts_rest_wp_proxy( WP_REST_Request $req ) {
	$method = strtoupper( trim( (string) ( $req->get_param( 'method' ) ?: 'GET' ) ) );
	if ( ! in_array( $method, array( 'GET', 'POST', 'PUT', 'PATCH', 'DELETE' ), true ) ) {
		return new WP_Error( 'lc_method', 'Unsupported HTTP method.', array( 'status' => 400 ) );
	}
	$route = '/' . ltrim( trim( (string) $req->get_param( 'route' ) ), '/' );
	if ( '/' === $route || false !== strpos( $route, '..' ) ) {
		return new WP_Error( 'lc_route', 'Provide a valid REST route (e.g. /wp/v2/settings or /wc/v3/products).', array( 'status' => 400 ) );
	}
	if ( 0 === strpos( $route, '/livecrafts/v1/connect' ) || 0 === strpos( $route, '/livecrafts/v1/wp-cli' ) ) {
		return new WP_Error( 'lc_blocked', 'That internal route cannot be called through wp-rest.', array( 'status' => 403 ) );
	}
	$r = new WP_REST_Request( $method, $route );
	$query = $req->get_param( 'query' );
	if ( is_array( $query ) ) $r->set_query_params( $query );
	$body = $req->get_param( 'body' );
	if ( is_array( $body ) ) $r->set_body_params( $body );

	$res = rest_do_request( $r );
	$server = rest_get_server();
	$data = $server->response_to_data( $res, false );
	$status = $res->get_status();
	return array( 'ok' => $status >= 200 && $status < 300, 'status' => $status, 'route' => $route, 'method' => $method, 'data' => $data );
}

/** Split a command string into argv tokens without passing it through a shell. */
function livecrafts_split_cli_args( $cmd ) {
	if ( preg_match( '/[;&|`$><\r\n]/', $cmd ) ) return new WP_Error( 'lc_cli_chars', 'Shell operators (;, |, &, $, `, >, <) are not allowed.' );
	preg_match_all( '/"([^"\\\\]*(?:\\\\.[^"\\\\]*)*)"|\'([^\']*)\'|(\S+)/', $cmd, $m, PREG_SET_ORDER );
	$args = array();
	foreach ( $m as $tok ) {
		if ( isset( $tok[1] ) && $tok[1] !== '' || ( isset( $tok[0] ) && $tok[0][0] === '"' ) ) $args[] = stripcslashes( $tok[1] );
		elseif ( isset( $tok[2] ) && ( $tok[2] !== '' || $tok[0][0] === "'" ) ) $args[] = $tok[2];
		else $args[] = $tok[3];
	}
	return $args;
}

function livecrafts_find_wp_cli() {
	foreach ( array( 'wp', '/usr/local/bin/wp', '/usr/bin/wp', WP_CONTENT_DIR . '/wp-cli.phar' ) as $cand ) {
		if ( false !== strpos( $cand, '/' ) ) {
			if ( file_exists( $cand ) && is_executable( $cand ) ) return array( $cand );
		} else {
			$which = @exec( 'command -v wp 2>/dev/null' );
			if ( $which ) return array( trim( $which ) );
		}
	}
	return null;
}

function livecrafts_rest_wp_cli( WP_REST_Request $req ) {
	if ( ! function_exists( 'proc_open' ) ) {
		return new WP_Error( 'lc_no_proc', 'This server disables proc_open; use wp_rest or wp_option instead.', array( 'status' => 501 ) );
	}
	$bin = livecrafts_find_wp_cli();
	if ( ! $bin ) {
		return new WP_Error( 'lc_no_wpcli', 'WP-CLI (`wp`) is not installed on this server; use wp_rest or wp_option instead.', array( 'status' => 501 ) );
	}
	$raw = trim( (string) $req->get_param( 'command' ) );
	if ( 0 === strpos( $raw, 'wp ' ) ) $raw = trim( substr( $raw, 3 ) );
	if ( '' === $raw ) return new WP_Error( 'lc_cli_empty', 'Provide a WP-CLI subcommand (e.g. "cache flush" or "plugin list --format=json").', array( 'status' => 400 ) );
	$args = livecrafts_split_cli_args( $raw );
	if ( is_wp_error( $args ) ) return $args;

	$blocked = array( 'db', 'eval', 'eval-file', 'shell', 'config' );
	if ( in_array( strtolower( $args[0] ?? '' ), $blocked, true ) ) {
		return new WP_Error( 'lc_cli_blocked', 'The "' . $args[0] . '" WP-CLI subcommand is disabled here for safety.', array( 'status' => 403 ) );
	}

	$cmd = array_merge( $bin, $args, array( '--path=' . ABSPATH ) );
	$spec = array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) );
	$proc = @proc_open( $cmd, $spec, $pipes, ABSPATH );
	if ( ! is_resource( $proc ) ) {
		return new WP_Error( 'lc_cli_spawn', 'Could not start WP-CLI process.', array( 'status' => 500 ) );
	}
	fclose( $pipes[0] );
	$stdout = stream_get_contents( $pipes[1] );
	$stderr = stream_get_contents( $pipes[2] );
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	$code = proc_close( $proc );
	return array( 'ok' => 0 === $code, 'exitCode' => $code, 'stdout' => substr( (string) $stdout, 0, 50000 ), 'stderr' => substr( (string) $stderr, 0, 10000 ) );
}
