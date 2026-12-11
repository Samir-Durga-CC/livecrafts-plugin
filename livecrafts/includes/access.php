<?php
/**
 * Access the Livecrafts assistant may be given without anyone typing a password each time - always on a person's say-so,
 * time-limited, and written to an access log.
 *
 * DEPLOY PASS
 *   The person types their (deploy or WordPress) password once and picks "until tonight" or "for 7 days". The site makes
 *   a pass for THAT user: only its SHA-256 is stored here, the pass itself goes to the Livecrafts backend, which keeps it
 *   away from the model. A pass can deploy and reset (roll back), nothing else. It ends by itself, can be revoked, and
 *   stops working when the person's password (or the deploy password) changes. Every use is in the release notes and
 *   the access log.
 *
 *   POST   /livecrafts/v1/deploy-pass            {password, until: "today"|"week"}   -> {token, pass}
 *   GET    /livecrafts/v1/deploy-passes                                               -> {passes}
 *   DELETE /livecrafts/v1/deploy-passes/<id>
 *
 * ONE-TIME SIGN-IN LINK
 *   WordPress does not let an application password sign in to wp-admin. The backend (signed in to the REST API with the
 *   site's application password) asks for a link instead; opening it within 60 seconds signs the assistant's browser
 *   in as the same user, once. The link only ever leads into wp-admin. On by default (the connected user already has
 *   an administrator's application password); turn it off in Settings -> Livecrafts ("Let the assistant work in
 *   wp-admin"), or for good with define( 'LIVECRAFTS_NO_LOGIN_LINKS', true ) in wp-config.php.
 *
 *   POST   /livecrafts/v1/admin-login            {redirect?, actor?, job?}            -> {url, expires_in}
 *   (the route the backend's bridge.adminLogin calls; redirect may be "/wp-admin/..." or a full wp-admin address)
 *   GET    /livecrafts/v1/access-log                                                  -> {entries}
 */
if ( ! defined( 'ABSPATH' ) ) exit;

const LIVECRAFTS_PASSES     = 'livecrafts_deploy_passes';
const LIVECRAFTS_ACCESS_LOG = 'livecrafts_access_log';
const LIVECRAFTS_LOGIN_TTL  = 60;

/** What a pass is tied to: the password that made it. A new password makes old passes stop working. */
function livecrafts_pass_fingerprint( $user_id ) {
	$deploy = (string) get_option( LIVECRAFTS_DEPLOY_PASSWORD, '' );
	if ( $deploy !== '' ) return hash( 'sha256', 'deploy|' . $deploy );
	$user = get_userdata( $user_id );
	return hash( 'sha256', 'user|' . ( $user && isset( $user->user_pass ) ? $user->user_pass : '' ) );
}

function livecrafts_passes_all() {
	$all = get_option( LIVECRAFTS_PASSES, array() );
	return is_array( $all ) ? $all : array();
}

function livecrafts_passes_save( array $all ) {
	// Keep ended passes 30 days (the history shows them), then forget them.
	$cut = time() - 30 * DAY_IN_SECONDS;
	$all = array_values( array_filter( $all, function ( $p ) use ( $cut ) { return (int) $p['expires'] > $cut; } ) );
	update_option( LIVECRAFTS_PASSES, $all, false );
}

/** When "today" ends on this site's clock. */
function livecrafts_end_of_today( $now = null ) {
	$now = $now ? (int) $now : time();
	$tz  = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
	$d   = new DateTime( '@' . $now );
	$d->setTimezone( $tz );
	$d->setTime( 23, 59, 59 );
	return $d->getTimestamp();
}

/** A new pass for $user_id. Returns array( token, pass ). The token is shown once and never stored. */
function livecrafts_pass_create( $user_id, $until, $by = '' ) {
	if ( ! in_array( $until, array( 'today', 'week' ), true ) ) return new WP_Error( 'livecrafts_bad_until', 'A pass lasts "today" or a "week".', array( 'status' => 400 ) );
	$all   = livecrafts_passes_all();
	$id    = 1 + array_reduce( $all, function ( $m, $p ) { return max( $m, (int) $p['id'] ); }, 0 );
	$token = 'lcdp_' . bin2hex( random_bytes( 24 ) );
	$pass  = array(
		'id'       => $id,
		'user_id'  => (int) $user_id,
		'hash'     => hash( 'sha256', $token ),
		'fp'       => livecrafts_pass_fingerprint( $user_id ),
		'created'  => time(),
		'expires'  => $until === 'today' ? livecrafts_end_of_today() : time() + 7 * DAY_IN_SECONDS,
		'until'    => $until,
		'revoked'  => 0,
		'uses'     => 0,
		'last_use' => 0,
		'by'       => mb_substr( (string) $by, 0, 80 ),
	);
	$all[] = $pass;
	livecrafts_passes_save( $all );
	livecrafts_access_log( 'pass_created', $user_id, sprintf( 'Deploy pass #%d, until %s', $id, gmdate( 'Y-m-d H:i', $pass['expires'] ) . ' UTC' ) );
	return array( 'token' => $token, 'pass' => livecrafts_pass_public( $pass ) );
}

/** Is $token a live pass of $user_id? Returns the pass or WP_Error. Never says which part was wrong. */
function livecrafts_pass_check( $user_id, $token ) {
	$token = (string) $token;
	$deny  = new WP_Error( 'livecrafts_bad_pass', 'This deploy pass is not valid any more. Deploy with your password, or make a new pass.', array( 'status' => 403 ) );
	if ( strpos( $token, 'lcdp_' ) !== 0 ) return $deny;
	$h = hash( 'sha256', $token );
	foreach ( livecrafts_passes_all() as $p ) {
		if ( ! hash_equals( (string) $p['hash'], $h ) ) continue;
		if ( (int) $p['user_id'] !== (int) $user_id || $p['revoked'] || (int) $p['expires'] < time() ) return $deny;
		if ( ! hash_equals( (string) $p['fp'], livecrafts_pass_fingerprint( $user_id ) ) ) return $deny; // the password changed
		return $p;
	}
	return $deny;
}

function livecrafts_pass_used( $id, $what ) {
	$all = livecrafts_passes_all();
	foreach ( $all as &$p ) {
		if ( (int) $p['id'] === (int) $id ) { $p['uses'] = (int) $p['uses'] + 1; $p['last_use'] = time(); $user = (int) $p['user_id']; }
	}
	unset( $p );
	livecrafts_passes_save( $all );
	livecrafts_access_log( 'pass_used', isset( $user ) ? $user : 0, sprintf( 'Deploy pass #%d: %s', $id, $what ) );
}

function livecrafts_pass_revoke( $id, $by_user ) {
	$all   = livecrafts_passes_all();
	$found = false;
	foreach ( $all as &$p ) if ( (int) $p['id'] === (int) $id ) { $p['revoked'] = time(); $found = true; }
	unset( $p );
	if ( ! $found ) return new WP_Error( 'livecrafts_no_pass', 'No such deploy pass.', array( 'status' => 404 ) );
	livecrafts_passes_save( $all );
	livecrafts_access_log( 'pass_revoked', $by_user, sprintf( 'Deploy pass #%d', $id ) );
	return true;
}

/** A pass as the app shows it: no hash, no fingerprint. */
function livecrafts_pass_public( array $p ) {
	$user  = get_userdata( (int) $p['user_id'] );
	$state = $p['revoked'] ? 'revoked' : ( (int) $p['expires'] < time() ? 'ended' : ( hash_equals( (string) $p['fp'], livecrafts_pass_fingerprint( (int) $p['user_id'] ) ) ? 'active' : 'password_changed' ) );
	return array(
		'id' => (int) $p['id'], 'user' => $user ? $user->display_name : '', 'userId' => (int) $p['user_id'], 'state' => $state, 'until' => $p['until'],
		'created' => gmdate( 'c', (int) $p['created'] ), 'expires' => gmdate( 'c', (int) $p['expires'] ),
		'uses' => (int) $p['uses'], 'lastUse' => $p['last_use'] ? gmdate( 'c', (int) $p['last_use'] ) : null, 'by' => (string) $p['by'],
	);
}

/** Last 200 events: who got in, how, and when. */
function livecrafts_access_log( $kind, $user_id, $detail ) {
	$log = get_option( LIVECRAFTS_ACCESS_LOG, array() );
	if ( ! is_array( $log ) ) $log = array();
	array_unshift( $log, array( 'at' => gmdate( 'c' ), 'kind' => $kind, 'user' => (int) $user_id, 'detail' => mb_substr( (string) $detail, 0, 300 ),
		'ip' => isset( $_SERVER['REMOTE_ADDR'] ) ? substr( (string) $_SERVER['REMOTE_ADDR'], 0, 45 ) : '' ) );
	update_option( LIVECRAFTS_ACCESS_LOG, array_slice( $log, 0, 200 ), false );
}

// ------------------------------------------------------------------------------------------------ one-time sign-in

const LIVECRAFTS_WPADMIN_OPTION = 'livecrafts_wpadmin_links';

function livecrafts_login_links_on() {
	if ( defined( 'LIVECRAFTS_NO_LOGIN_LINKS' ) && LIVECRAFTS_NO_LOGIN_LINKS ) return false;
	return get_option( LIVECRAFTS_WPADMIN_OPTION, '1' ) !== '0';
}

/** Only into this site's wp-admin. */
function livecrafts_login_target( $redirect ) {
	$admin = admin_url();
	$r     = (string) $redirect;
	if ( strpos( $r, '/wp-admin/' ) === 0 ) $r = $admin . substr( $r, strlen( '/wp-admin/' ) ); // the backend sends a path
	return ( $r !== '' && strpos( $r, $admin ) === 0 && strpos( $r, '..' ) === false ) ? $r : $admin;
}

function livecrafts_login_link_create( $user_id, $redirect, $who = '' ) {
	if ( ! livecrafts_login_links_on() ) return new WP_Error( 'livecrafts_wpadmin_off', 'An administrator turned off "Let the assistant work in wp-admin" (Settings -> Livecrafts).', array( 'status' => 403 ) );
	$token = 'lcl_' . bin2hex( random_bytes( 24 ) );
	set_transient( 'livecrafts_login_' . hash( 'sha256', $token ), array( 'user' => (int) $user_id, 'to' => livecrafts_login_target( $redirect ), 'who' => mb_substr( (string) $who, 0, 120 ) ), LIVECRAFTS_LOGIN_TTL );
	return array( 'url' => add_query_arg( 'lc_login', $token, wp_login_url() ), 'expires_in' => LIVECRAFTS_LOGIN_TTL );
}

/** Open the link: sign in once, then the link is gone. A used, late or made-up link is an ordinary login page. */
function livecrafts_login_link_open( $token ) {
	$key  = 'livecrafts_login_' . hash( 'sha256', (string) $token );
	$data = get_transient( $key );
	delete_transient( $key );
	if ( ! is_array( $data ) || empty( $data['user'] ) || ! get_userdata( (int) $data['user'] ) ) return false;
	wp_set_current_user( (int) $data['user'] );
	wp_set_auth_cookie( (int) $data['user'], false, is_ssl() );
	livecrafts_access_log( 'login_link', (int) $data['user'], 'The Livecrafts assistant\'s browser signed in to wp-admin' . ( ! empty( $data['who'] ) ? ' (' . $data['who'] . ')' : '' ) );
	return livecrafts_login_target( $data['to'] );
}

add_action( 'login_init', function () {
	if ( empty( $_GET['lc_login'] ) || ! livecrafts_login_links_on() ) return;
	$to = livecrafts_login_link_open( sanitize_text_field( wp_unslash( $_GET['lc_login'] ) ) );
	if ( $to ) { wp_safe_redirect( $to ); exit; }
} );

// ------------------------------------------------------------------------------------------------ REST

function livecrafts_rest_pass_create( WP_REST_Request $req ) {
	$user = get_current_user_id();
	$ok   = livecrafts_check_deploy_password( $user, $req->get_param( 'password' ) );
	if ( is_wp_error( $ok ) ) return $ok;
	$r = livecrafts_pass_create( $user, (string) $req->get_param( 'until' ), sanitize_text_field( (string) $req->get_param( 'by' ) ) );
	return is_wp_error( $r ) ? $r : array( 'ok' => true ) + $r;
}

function livecrafts_rest_passes() {
	return array( 'ok' => true, 'passes' => array_map( 'livecrafts_pass_public', array_reverse( livecrafts_passes_all() ) ) );
}

function livecrafts_rest_pass_revoke( WP_REST_Request $req ) {
	$r = livecrafts_pass_revoke( (int) $req['id'], get_current_user_id() );
	return is_wp_error( $r ) ? $r : livecrafts_rest_passes();
}

function livecrafts_rest_login_link( WP_REST_Request $req ) {
	$who = trim( sanitize_text_field( (string) $req->get_param( 'actor' ) ) . ' ' . sanitize_text_field( (string) $req->get_param( 'job' ) ) );
	$r   = livecrafts_login_link_create( get_current_user_id(), (string) $req->get_param( 'redirect' ), $who );
	return is_wp_error( $r ) ? $r : array( 'ok' => true ) + $r;
}

function livecrafts_rest_access_log() {
	$log = get_option( LIVECRAFTS_ACCESS_LOG, array() );
	return array( 'ok' => true, 'entries' => is_array( $log ) ? $log : array() );
}

/** Deploy or reset: a pass (the assistant, while one is valid) or the password (a person, as before). */
function livecrafts_deploy_auth( WP_REST_Request $req, $what ) {
	$user = get_current_user_id();
	$pass = (string) $req->get_param( 'pass' );
	if ( $pass !== '' ) {
		$p = livecrafts_pass_check( $user, $pass );
		if ( is_wp_error( $p ) ) return $p;
		livecrafts_pass_used( $p['id'], $what );
		return array( 'pass' => (int) $p['id'] );
	}
	$ok = livecrafts_check_deploy_password( $user, $req->get_param( 'password' ) );
	return is_wp_error( $ok ) ? $ok : array( 'pass' => 0 );
}

add_action( 'rest_api_init', function () {
	$ns = 'livecrafts/v1';
	$deploy = function () { return livecrafts_can_deploy(); };
	register_rest_route( $ns, '/deploy-pass', array( 'methods' => 'POST', 'callback' => 'livecrafts_rest_pass_create', 'permission_callback' => $deploy ) );
	register_rest_route( $ns, '/deploy-passes', array( 'methods' => 'GET', 'callback' => 'livecrafts_rest_passes', 'permission_callback' => $deploy ) );
	register_rest_route( $ns, '/deploy-passes/(?P<id>\d+)', array( 'methods' => 'DELETE', 'callback' => 'livecrafts_rest_pass_revoke', 'permission_callback' => $deploy ) );
	register_rest_route( $ns, '/access-log', array( 'methods' => 'GET', 'callback' => 'livecrafts_rest_access_log', 'permission_callback' => $deploy ) );
	// Signing in to wp-admin is for people who may change the whole site anyway.
	register_rest_route( $ns, '/admin-login', array( 'methods' => 'POST', 'callback' => 'livecrafts_rest_login_link',
		'permission_callback' => function () { return current_user_can( 'manage_options' ) || livecrafts_can_deploy(); } ) );
} );
