<?php
/**
 * Offline check of includes/access.php: deploy passes and one-time sign-in links, with WordPress stubbed in memory.
 *
 *   php tests/access-offline.php
 */
if ( PHP_SAPI !== 'cli' ) exit( 1 );
define( 'ABSPATH', __DIR__ . '/' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'LIVECRAFTS_DEPLOY_PASSWORD', 'livecrafts_deploy_password' );

class WP_Error { public $c; public $m; public $d; function __construct( $c = '', $m = '', $d = null ) { $this->c = $c; $this->m = $m; $this->d = $d; } }
function is_wp_error( $x ) { return $x instanceof WP_Error; }
class WP_REST_Request implements ArrayAccess {
	public $p; function __construct( $p = array() ) { $this->p = $p; }
	function get_param( $k ) { return isset( $this->p[ $k ] ) ? $this->p[ $k ] : null; }
	// No return types: the CI runs PHP 7.4 and 8.3.
	#[\ReturnTypeWillChange]
	function offsetExists( $k ) { return isset( $this->p[ $k ] ); }
	#[\ReturnTypeWillChange]
	function offsetGet( $k ) { return $this->p[ $k ]; }
	#[\ReturnTypeWillChange]
	function offsetSet( $k, $v ) { $this->p[ $k ] = $v; }
	#[\ReturnTypeWillChange]
	function offsetUnset( $k ) { unset( $this->p[ $k ] ); }
}
$GLOBALS['opts'] = array(); $GLOBALS['trans'] = array(); $GLOBALS['me'] = 7; $GLOBALS['cookie'] = 0;
$GLOBALS['opts']['livecrafts_wpadmin_links'] = '1';
$GLOBALS['users'] = array( 7 => (object) array( 'ID' => 7, 'display_name' => 'Sam', 'user_pass' => 'hash-one' ), 8 => (object) array( 'ID' => 8, 'display_name' => 'Ann', 'user_pass' => 'hash-x' ) );
function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['opts'] ) ? $GLOBALS['opts'][ $k ] : $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['opts'][ $k ] = $v; return true; }
function get_transient( $k ) { return isset( $GLOBALS['trans'][ $k ] ) ? $GLOBALS['trans'][ $k ] : false; }
function set_transient( $k, $v, $t ) { $GLOBALS['trans'][ $k ] = $v; return true; }
function delete_transient( $k ) { unset( $GLOBALS['trans'][ $k ] ); return true; }
function get_userdata( $id ) { return isset( $GLOBALS['users'][ $id ] ) ? $GLOBALS['users'][ $id ] : false; }
function get_current_user_id() { return $GLOBALS['me']; }
function wp_set_current_user( $id ) { $GLOBALS['me'] = $id; }
function wp_set_auth_cookie( $id ) { $GLOBALS['cookie'] = $id; }
function is_ssl() { return true; }
function admin_url() { return 'https://site.test/wp-admin/'; }
function wp_login_url() { return 'https://site.test/wp-login.php'; }
function add_query_arg( $k, $v, $u ) { return $u . '?' . $k . '=' . $v; }
function add_action() {}
if ( ! function_exists( 'mb_substr' ) ) { function mb_substr( $s, $a, $l = null ) { return substr( $s, $a, $l ); } } // WordPress provides it when mbstring is missing
function sanitize_text_field( $s ) { return trim( (string) $s ); }
function livecrafts_check_deploy_password( $user, $pw ) { return $pw === 'right' ? true : new WP_Error( 'livecrafts_bad_password', 'Wrong password.' ); }
function livecrafts_can_deploy() { return true; }
require __DIR__ . '/../livecrafts/includes/access.php';

$fails = 0;
function ok( $cond, $what ) { global $fails; echo ( $cond ? 'ok   ' : 'FAIL ' ) . $what . "\n"; if ( ! $cond ) $fails++; }

// A pass needs the password.
$r = livecrafts_rest_pass_create( new WP_REST_Request( array( 'password' => 'wrong', 'until' => 'week' ) ) );
ok( is_wp_error( $r ), 'wrong password: no pass' );
$r = livecrafts_rest_pass_create( new WP_REST_Request( array( 'password' => 'right', 'until' => 'week', 'by' => 'Livecrafts app' ) ) );
ok( ! is_wp_error( $r ) && strpos( $r['token'], 'lcdp_' ) === 0, 'right password: a pass token' );
$token = $r['token'];
$stored = json_encode( get_option( LIVECRAFTS_PASSES ) );
ok( strpos( $stored, $token ) === false, 'the token itself is not stored' );
ok( $r['pass']['state'] === 'active' && $r['pass']['user'] === 'Sam', 'the pass is active and belongs to Sam' );
ok( ! isset( $r['pass']['hash'] ) && ! isset( $r['pass']['fp'] ), 'the public view has no hash or fingerprint' );

// Deploy with it.
$a = livecrafts_deploy_auth( new WP_REST_Request( array( 'pass' => $token ) ), 'deploy' );
ok( ! is_wp_error( $a ) && $a['pass'] === 1, 'deploy with the pass works' );
ok( get_option( LIVECRAFTS_PASSES )[0]['uses'] === 1, 'the use is counted' );
ok( is_wp_error( livecrafts_deploy_auth( new WP_REST_Request( array( 'pass' => 'lcdp_' . str_repeat( 'a', 48 ) ) ), 'deploy' ) ), 'a made-up pass is refused' );
ok( is_wp_error( livecrafts_deploy_auth( new WP_REST_Request( array() ), 'deploy' ) ), 'no pass and no password is refused' );
ok( ! is_wp_error( livecrafts_deploy_auth( new WP_REST_Request( array( 'password' => 'right' ) ), 'deploy' ) ), 'the password still works on its own' );

// Another user cannot use Sam's pass.
$GLOBALS['me'] = 8;
ok( is_wp_error( livecrafts_deploy_auth( new WP_REST_Request( array( 'pass' => $token ) ), 'deploy' ) ), "another user cannot use Sam's pass" );
$GLOBALS['me'] = 7;

// A password change ends it.
$GLOBALS['users'][7]->user_pass = 'hash-two';
ok( is_wp_error( livecrafts_pass_check( 7, $token ) ), 'a new password ends the pass' );
ok( livecrafts_rest_passes()['passes'][0]['state'] === 'password_changed', 'and the list says why' );
$GLOBALS['users'][7]->user_pass = 'hash-one';

// Revoke.
livecrafts_rest_pass_revoke( new WP_REST_Request( array( 'id' => 1 ) ) );
ok( is_wp_error( livecrafts_pass_check( 7, $token ) ), 'a revoked pass is refused' );

// Expiry: "today" ends at the end of the day.
$t = livecrafts_pass_create( 7, 'today' );
ok( $t['pass']['until'] === 'today' && strtotime( $t['pass']['expires'] ) <= time() + DAY_IN_SECONDS, 'a today pass ends within a day' );
$all = get_option( LIVECRAFTS_PASSES ); $all[1]['expires'] = time() - 5; update_option( LIVECRAFTS_PASSES, $all );
ok( is_wp_error( livecrafts_pass_check( 7, $t['token'] ) ), 'an ended pass is refused' );
ok( is_wp_error( livecrafts_pass_create( 7, 'forever' ) ), 'only today or a week' );

// One-time sign-in link.
$l = livecrafts_login_link_create( 7, 'https://site.test/wp-admin/post-new.php?post_type=page' );
parse_str( parse_url( $l['url'], PHP_URL_QUERY ), $q );
ok( strpos( $l['url'], 'https://site.test/wp-login.php?lc_login=lcl_' ) === 0 && $l['expires_in'] === 60, 'a link to wp-login, 60 seconds' );
$GLOBALS['me'] = 0;
$to = livecrafts_login_link_open( $q['lc_login'] );
ok( $to === 'https://site.test/wp-admin/post-new.php?post_type=page' && $GLOBALS['cookie'] === 7, 'opening it signs in as the same user, into wp-admin' );
ok( livecrafts_login_link_open( $q['lc_login'] ) === false, 'the link works once' );
$l2 = livecrafts_login_link_create( 7, 'https://evil.test/' );
parse_str( parse_url( $l2['url'], PHP_URL_QUERY ), $q2 );
ok( livecrafts_login_link_open( $q2['lc_login'] ) === 'https://site.test/wp-admin/', 'it never leads outside wp-admin' );
ok( livecrafts_login_link_open( 'lcl_made_up' ) === false, 'a made-up link does nothing' );

$l3 = livecrafts_rest_login_link( new WP_REST_Request( array( 'redirect' => '/wp-admin/edit.php?post_type=page', 'actor' => 'sam', 'job' => 'job_1' ) ) );
parse_str( parse_url( $l3['url'], PHP_URL_QUERY ), $q3 );
ok( livecrafts_login_link_open( $q3['lc_login'] ) === 'https://site.test/wp-admin/edit.php?post_type=page', 'the backend\'s /wp-admin/ path works (admin-login route)' );
$l4 = livecrafts_login_link_create( 7, '/wp-admin/../wp-config.php' );
parse_str( parse_url( $l4['url'], PHP_URL_QUERY ), $q4 );
ok( livecrafts_login_link_open( $q4['lc_login'] ) === 'https://site.test/wp-admin/', 'no climbing out of wp-admin' );
update_option( 'livecrafts_wpadmin_links', '0' );
$off = livecrafts_login_link_create( 7, '' );
ok( is_wp_error( $off ) && $off->c === 'livecrafts_wpadmin_off', 'turned off: the code the backend knows' );
update_option( 'livecrafts_wpadmin_links', '1' );

$log = livecrafts_rest_access_log()['entries'];
$kinds = array_column( $log, 'kind' );
ok( in_array( 'pass_created', $kinds, true ) && in_array( 'pass_used', $kinds, true ) && in_array( 'pass_revoked', $kinds, true ) && in_array( 'login_link', $kinds, true ), 'everything is in the access log' );
ok( strpos( json_encode( $log ), 'lcdp_' ) === false && strpos( json_encode( $log ), 'lcl_' ) === false, 'the log holds no tokens' );

echo $fails ? "$fails failed\n" : "All access checks passed\n";
exit( $fails ? 1 : 0 );
