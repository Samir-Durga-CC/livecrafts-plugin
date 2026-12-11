<?php
/**
 * Offline check of includes/build.php (build mode, theme create/activate) and includes/motion.php (settings, loading),
 * with WordPress stubbed in memory and themes written to a temporary folder.
 *
 *   php tests/build-offline.php
 */
if ( PHP_SAPI !== 'cli' ) exit( 1 );
define( 'ABSPATH', __DIR__ . '/' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'LIVECRAFTS_VERSION', '1.5.0' );
define( 'LIVECRAFTS_URL', 'https://site.test/wp-content/plugins/livecrafts/' );

class WP_Error { public $c; public $m; public $d; function __construct( $c = '', $m = '', $d = null ) { $this->c = $c; $this->m = $m; $this->d = $d; } function get_error_message() { return $this->m; } }
function is_wp_error( $x ) { return $x instanceof WP_Error; }
class WP_REST_Request {
	public $p; function __construct( $p = array() ) { $this->p = $p; }
	function get_param( $k ) { return isset( $this->p[ $k ] ) ? $this->p[ $k ] : null; }
	function has_param( $k ) { return array_key_exists( $k, $this->p ); }
}
$GLOBALS['opts'] = array(); $GLOBALS['log'] = array(); $GLOBALS['active'] = 'twentytwentyfive'; $GLOBALS['enq'] = array(); $GLOBALS['heads'] = array();
$GLOBALS['root'] = sys_get_temp_dir() . '/lc-themes-' . getmypid();
@mkdir( $GLOBALS['root'] . '/twentytwentyfive', 0777, true );
file_put_contents( $GLOBALS['root'] . '/twentytwentyfive/style.css', "/*\nTheme Name: Twenty Twenty-Five\n*/" );
@mkdir( $GLOBALS['root'] . '/twentytwentyfive/templates' );
file_put_contents( $GLOBALS['root'] . '/twentytwentyfive/templates/index.html', '<!-- wp:post-content /-->' );
function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['opts'] ) ? $GLOBALS['opts'][ $k ] : $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['opts'][ $k ] = $v; return true; }
function delete_option( $k ) { unset( $GLOBALS['opts'][ $k ] ); return true; }
function get_current_user_id() { return 7; }
function gmdate_c( $t ) { return gmdate( 'c', $t ); }
function wp_normalize_path( $p ) { return str_replace( '\\', '/', $p ); }
function trailingslashit( $p ) { return rtrim( $p, '/' ) . '/'; }
function get_theme_root() { return $GLOBALS['root']; }
function wp_mkdir_p( $d ) { return is_dir( $d ) || mkdir( $d, 0777, true ); }
function wp_json_encode( $v ) { return json_encode( $v ); }
function rest_sanitize_boolean( $v ) { return in_array( $v, array( true, 1, '1', 'true' ), true ); }
function get_stylesheet() { return $GLOBALS['active']; }
function switch_theme( $s ) { $GLOBALS['active'] = $s; }
function wp_clean_themes_cache() {}
function livecrafts_rel_path( $p ) { return $p; }
function livecrafts_access_log( $k, $u, $d ) { $GLOBALS['log'][] = $k . ':' . $d; }
function livecrafts_php_syntax_error( $code ) { return strpos( $code, 'SYNTAX(' ) !== false ? 'Parse error on line 1' : ''; }
function livecrafts_check_deploy_password( $u, $pw ) { return $pw === 'right' ? true : new WP_Error( 'livecrafts_bad_password', 'Wrong password.' ); }
class Theme {
	public $slug; function __construct( $s ) { $this->slug = $s; }
	function dir() { return $GLOBALS['root'] . '/' . $this->slug; }
	function exists() { return is_file( $this->dir() . '/style.css' ); }
	function errors() {
		if ( ! $this->exists() ) return new WP_Error( 'theme_not_found', 'The theme directory does not exist.' );
		if ( ! is_file( $this->dir() . '/index.php' ) && ! is_file( $this->dir() . '/templates/index.html' ) ) return new WP_Error( 'theme_no_index', 'Template is missing.' );
		return false;
	}
	function get( $k ) { preg_match( '/Theme Name:\s*(.+)/', (string) @file_get_contents( $this->dir() . '/style.css' ), $m ); return $m ? trim( $m[1] ) : ''; }
	function is_block_theme() { return is_file( $this->dir() . '/templates/index.html' ); }
}
function wp_get_theme( $s ) { return new Theme( $s ); }
// motion.php
$GLOBALS['admin'] = false; $GLOBALS['get'] = array();
function is_admin() { return $GLOBALS['admin']; }
function wp_doing_ajax() { return false; }
function is_customize_preview() { return false; }
function esc_js( $s ) { return addslashes( $s ); }
function wp_enqueue_style( $h ) { $GLOBALS['enq'][] = 'css:' . $h; }
function wp_enqueue_script( $h, $src = '', $deps = array() ) { $GLOBALS['enq'][] = 'js:' . $h . '<' . implode( ',', $deps ); }
function wp_register_script( $h ) { $GLOBALS['enq'][] = 'reg:' . $h; }
function wp_add_inline_script( $h, $js ) { $GLOBALS['enq'][] = 'inline:' . $js; }
function wp_print_inline_script_tag( $js ) { echo '<script>' . $js . '</script>'; }
$GLOBALS['actions'] = array();
function add_action( $hook, $fn ) { $GLOBALS['actions'][ $hook ][] = $fn; }
function run_action( $hook ) { ob_start(); foreach ( $GLOBALS['actions'][ $hook ] ?? array() as $fn ) $fn(); return ob_get_clean(); }

require __DIR__ . '/../livecrafts/includes/build.php';
require __DIR__ . '/../livecrafts/includes/motion.php';

$fails = 0;
function ok( $cond, $what ) { global $fails; echo ( $cond ? 'ok   ' : 'FAIL ' ) . $what . "\n"; if ( ! $cond ) $fails++; }
$block = array(
	'style.css'            => "/*\nTheme Name: Stay Clone\n*/\nbody{margin:0}",
	'theme.json'           => '{"version":3,"settings":{"color":{"palette":[{"slug":"accent","color":"#ef4b25","name":"Accent"}]}}}',
	'templates/index.html' => '<!-- wp:post-content /-->',
	'parts/header.html'    => '<!-- wp:site-title /-->',
	'functions.php'        => "<?php\nadd_action('wp_enqueue_scripts', function(){});",
);

// ---- build mode
$r = livecrafts_rest_theme_create( new WP_REST_Request( array( 'slug' => 'stay-clone', 'files' => $block ) ) );
ok( is_wp_error( $r ) && $r->c === 'livecrafts_build_off', 'build mode off: no theme is created' );
ok( ! is_dir( $GLOBALS['root'] . '/stay-clone' ), 'and nothing is written' );
ok( ! livecrafts_build_mode_on(), 'build mode starts off' );
livecrafts_build_set( 5000, 7 );
$st = livecrafts_build_state();
ok( $st['on'] && strtotime( $st['until'] ) <= time() + 720 * 3600 + 5, 'on, for at most 30 days' );
livecrafts_build_off( 7 );
ok( ! livecrafts_build_mode_on(), 'off again' );
livecrafts_build_set( 24, 7 );

// ---- checks before writing
$bad = array( '../evil.php' => '<?php', 'a/../../x.css' => '', 'x.phtml' => '', '.htaccess' => '' );
foreach ( $bad as $p => $c ) {
	$r = livecrafts_rest_theme_create( new WP_REST_Request( array( 'slug' => 'stay-clone', 'files' => array( $p => $c ) + $block ) ) );
	ok( is_wp_error( $r ) && $r->c === 'livecrafts_bad_path', 'refused path ' . $p );
}
foreach ( array( 'Bad Slug', '../x', 'a', 'twentytwentyfive/..' ) as $slug ) {
	$r = livecrafts_rest_theme_create( new WP_REST_Request( array( 'slug' => $slug, 'files' => $block ) ) );
	ok( is_wp_error( $r ) && $r->c === 'livecrafts_bad_slug', 'refused slug ' . $slug );
}
$r = livecrafts_rest_theme_create( new WP_REST_Request( array( 'slug' => 'stay-clone', 'files' => array( 'functions.php' => '<?php SYNTAX(' ) + $block ) ) );
ok( is_wp_error( $r ) && $r->c === 'livecrafts_php_syntax' && ! is_dir( $GLOBALS['root'] . '/stay-clone' ), 'a PHP syntax error writes nothing' );
$r = livecrafts_rest_theme_create( new WP_REST_Request( array( 'slug' => 'stay-clone', 'files' => array( 'theme.json' => '{"version":' ) + $block ) ) );
ok( is_wp_error( $r ) && $r->c === 'livecrafts_bad_json', 'broken theme.json writes nothing' );
$r = livecrafts_rest_theme_create( new WP_REST_Request( array( 'slug' => 'stay-clone', 'files' => array( 'style.css' => 'body{}' ) ) ) );
ok( is_wp_error( $r ) && $r->c === 'livecrafts_no_index', 'a new theme needs an index template' );

// ---- create + activate
$r = livecrafts_rest_theme_create( new WP_REST_Request( array( 'slug' => 'stay-clone', 'files' => $block, 'activate' => true ) ) );
ok( ! is_wp_error( $r ) && $r['created'] && $r['blockTheme'] && $r['active'] && $r['previous'] === 'twentytwentyfive', 'creates a block theme and switches to it' );
ok( is_file( $GLOBALS['root'] . '/stay-clone/.livecrafts' ) && is_file( $GLOBALS['root'] . '/stay-clone/parts/header.html' ), 'files and the Livecrafts marker are written' );
ok( $r['name'] === 'Stay Clone', 'the theme name comes from style.css' );
$r = livecrafts_rest_theme_create( new WP_REST_Request( array( 'slug' => 'stay-clone', 'files' => $block ) ) );
ok( is_wp_error( $r ) && $r->c === 'livecrafts_theme_exists', 'an existing theme is not overwritten by accident' );
$r = livecrafts_rest_theme_create( new WP_REST_Request( array( 'slug' => 'stay-clone', 'files' => array( 'parts/footer.html' => '<!-- wp:paragraph /-->' ), 'replace' => true ) ) );
ok( ! is_wp_error( $r ) && ! $r['created'] && $r['files'] === array( 'parts/footer.html' ), 'replace: true adds files to its own theme' );
$r = livecrafts_rest_theme_create( new WP_REST_Request( array( 'slug' => 'twentytwentyfive', 'files' => $block, 'replace' => true ) ) );
ok( is_wp_error( $r ) && $r->c === 'livecrafts_not_ours', 'never writes into a theme it did not make' );
$r = livecrafts_rest_theme_create( new WP_REST_Request( array( 'slug' => 'no-header', 'files' => array( 'templates/index.html' => '<!-- wp:post-content /-->' ), 'name' => 'No Header */ evil' ) ) );
ok( ! is_wp_error( $r ) && strpos( file_get_contents( $GLOBALS['root'] . '/no-header/style.css' ), 'Theme Name: No Header  evil' ) !== false, 'a missing style.css header is written (without closing the comment)' );

$r = livecrafts_rest_theme_activate( new WP_REST_Request( array( 'slug' => 'twentytwentyfive' ) ) );
ok( ! is_wp_error( $r ) && $r['active'] === 'twentytwentyfive' && $r['previous'] === 'stay-clone', 'switch back, with the previous theme for undo' );
$r = livecrafts_rest_theme_activate( new WP_REST_Request( array( 'slug' => 'missing-theme' ) ) );
ok( is_wp_error( $r ) && $r->c === 'livecrafts_not_found', 'an unknown theme is not activated' );
livecrafts_build_off( 7 );
$r = livecrafts_rest_theme_activate( new WP_REST_Request( array( 'slug' => 'stay-clone' ) ) );
ok( is_wp_error( $r ) && $r->c === 'livecrafts_build_off' && get_stylesheet() === 'twentytwentyfive', 'switching themes needs build mode too' );
ok( count( array_filter( $GLOBALS['log'], function ( $l ) { return strpos( $l, 'theme_' ) === 0; } ) ) === 4, 'every theme write and switch is in the access log' );

// ---- motion
ok( livecrafts_motion_settings() === array( 'enabled' => false, 'level' => 'standard', 'smooth' => false ), 'motion is off by default' );
ok( run_action( 'wp_head' ) === '' && ( run_action( 'wp_enqueue_scripts' ) || true ) && ! $GLOBALS['enq'], 'off: nothing is printed or loaded' );
livecrafts_motion_save( array( 'enabled' => true, 'level' => 'loud' ) );
ok( livecrafts_motion_settings()['level'] === 'standard', 'an unknown level is ignored' );
livecrafts_motion_save( array( 'level' => 'expressive' ) );
$head = run_action( 'wp_head' );
ok( strpos( $head, "lc-motion-expressive" ) !== false && strpos( $head, 'setTimeout' ) !== false, 'on: the head mark carries the level and the 3-second failsafe' );
run_action( 'wp_enqueue_scripts' );
ok( in_array( 'css:livecrafts-motion', $GLOBALS['enq'], true ) && in_array( 'js:livecrafts-motion<', $GLOBALS['enq'], true ) && ! in_array( 'reg:livecrafts-lenis', $GLOBALS['enq'], true ), 'loads motion.css and motion.js, no Lenis' );
$GLOBALS['enq'] = array();
livecrafts_motion_save( array( 'smooth' => true ) );
run_action( 'wp_enqueue_scripts' );
ok( in_array( 'js:livecrafts-motion<livecrafts-lenis', $GLOBALS['enq'], true ), 'smooth scrolling loads Lenis first' );
$_GET['elementor-preview'] = '12';
ok( run_action( 'wp_head' ) === '', 'not inside a page builder editor' );
unset( $_GET['elementor-preview'] );

if ( ! $fails ) exec( 'rm -rf ' . escapeshellarg( $GLOBALS['root'] ) );
echo $fails ? "\n$fails FAILED\n" : "\nall build/motion checks passed\n";
exit( $fails ? 1 : 0 );
