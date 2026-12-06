<?php
/**
 * Offline check of includes/universal.php (meta.set, meta.patch, content.replace, JSON Patch) and the open CSS
 * property rule - pure PHP, no WordPress.
 *
 *   php tests/universal-offline.php
 */

define( 'ABSPATH', __DIR__ );
class WP_Error { public $c; public $m; function __construct( $c = '', $m = '', $d = null ) { $this->c = $c; $this->m = $m; } function get_error_message() { return $this->m; } function get_error_code() { return $this->c; } }
function is_wp_error( $x ) { return $x instanceof WP_Error; }
function add_action() {} function add_filter() {} function apply_filters( $h, $v ) { return $v; }
function wp_json_encode( $v ) { return json_encode( $v ); }
function wp_strip_all_tags( $s ) { return strip_tags( (string) $s ); }
function current_user_can() { return true; }
function livecrafts_bad_value( $m ) { return new WP_Error( 'bad', $m ); }
function livecrafts_quote( $v ) { return '"' . $v . '"'; }
function livecrafts_sanitize_post_field( $f, $v ) { return $v; }
require dirname( __DIR__ ) . '/livecrafts/includes/snapshots.php';
require dirname( __DIR__ ) . '/livecrafts/includes/universal.php';
require dirname( __DIR__ ) . '/livecrafts/includes/css.php';

$fails = 0;
function check( $label, $ok, $got = null ) { global $fails; echo ( $ok ? '  ok   ' : '  FAIL ' ) . $label . "\n"; if ( ! $ok ) { $fails++; print_r( $got ); echo "\n"; } }

// an Elementor-shaped tree, stored as JSON text like _elementor_data
$tree = array( array( 'id' => 'c1', 'elType' => 'container', 'settings' => array(), 'elements' => array(
	array( 'id' => 'h1', 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => array( 'title' => 'Old', 'title_color' => '#000' ), 'elements' => array() ),
	array( 'id' => 'g1', 'elType' => 'widget', 'widgetType' => 'image-gallery', 'settings' => array( 'wp_gallery' => array( array( 'id' => 1 ), array( 'id' => 2 ) ) ), 'elements' => array() ),
) ) );
$draft = array( 'fields' => array( 'content' => '[et_pb_text]Hello world[/et_pb_text] [et_pb_text]Second[/et_pb_text]' ), 'meta' => array( '_elementor_data' => json_encode( $tree ), 'price' => '10', 'list' => array( 'a', 'b' ) ) );

$p = livecrafts_kind_meta_patch_prepare( 5, '_elementor_data', array(
	array( 'op' => 'test', 'path' => '/0/elements/0/settings/title', 'value' => 'Old' ),
	array( 'op' => 'replace', 'path' => '/0/elements/0/settings/title', 'value' => 'New title' ),
	array( 'op' => 'add', 'path' => '/0/elements/1/settings/wp_gallery/-', 'value' => array( 'id' => 3 ) ),
	array( 'op' => 'remove', 'path' => '/0/elements/1/settings/wp_gallery/0' ),
	array( 'op' => 'add', 'path' => '/0/elements/0/settings/align', 'value' => 'center' ),
), $draft );
$doc = is_array( $p ) ? json_decode( $p['after'], true ) : null;
check( 'meta.patch edits one Elementor setting deep in the JSON tree', $doc && $doc[0]['elements'][0]['settings']['title'] === 'New title' && $doc[0]['elements'][0]['settings']['title_color'] === '#000', $p );
check( 'meta.patch: add to the end of a list, remove from a list (gallery images)', $doc && array_column( $doc[0]['elements'][1]['settings']['wp_gallery'], 'id' ) === array( 2, 3 ), $doc[0]['elements'][1]['settings']['wp_gallery'] ?? null );
check( 'meta.patch: add a new key to an object', $doc && $doc[0]['elements'][0]['settings']['align'] === 'center' );
check( 'meta.patch keeps the value JSON text when it was JSON text', is_array( $p ) && is_string( $p['after'] ) );
$t = livecrafts_kind_meta_patch_prepare( 5, '_elementor_data', array( array( 'op' => 'test', 'path' => '/0/elements/0/settings/title', 'value' => 'Changed meanwhile' ) ), $draft );
check( 'a failing "test" stops the whole patch', is_wp_error( $t ) );
check( 'a missing path is refused, nothing half-done', is_wp_error( livecrafts_kind_meta_patch_prepare( 5, '_elementor_data', array( array( 'op' => 'replace', 'path' => '/9/x', 'value' => 1 ) ), $draft ) ) );
$m = livecrafts_kind_meta_patch_prepare( 5, '_elementor_data', array( array( 'op' => 'move', 'from' => '/0/elements/1', 'path' => '/0/elements/0' ) ), $draft );
check( 'move reorders elements', is_array( $m ) && json_decode( $m['after'], true )[0]['elements'][0]['id'] === 'g1', $m );
check( 'patching a non-JSON meta value is refused with the way out', is_wp_error( $e = livecrafts_kind_meta_patch_prepare( 5, 'price', array( array( 'op' => 'replace', 'path' => '', 'value' => 1 ) ), $draft ) ) && strpos( $e->get_error_message(), 'meta.set' ) !== false );
$arr = livecrafts_kind_meta_patch_prepare( 5, 'list', array( array( 'op' => 'add', 'path' => '/1', 'value' => 'x' ) ), $draft );
check( 'a stored PHP array stays an array', is_array( $arr ) && $arr['after'] === array( 'a', 'x', 'b' ), $arr );

$s = livecrafts_kind_meta_set_prepare( 5, 'price', '12', $draft );
check( 'meta.set any custom key', is_array( $s ) && $s['after'] === '12' );
$n = livecrafts_kind_meta_set_prepare( 5, 'new_key', array( 'a' => 1 ), $draft );
check( 'meta.set a new key with an object value', is_array( $n ) && $n['after'] === array( 'a' => 1 ) );
check( 'meta.set: null deletes (summary shows none)', is_array( $d = livecrafts_kind_meta_set_prepare( 5, 'price', null, $draft ) ) && $d['after'] === null );
check( 'meta.set: same value = unchanged', ! empty( livecrafts_kind_meta_set_prepare( 5, 'price', '10', $draft )['unchanged'] ) );
foreach ( array( '_edit_lock', '_elementor_css', '_livecrafts_notes', '_wp_attached_file' ) as $k ) check( "protected meta refused: $k", is_wp_error( livecrafts_kind_meta_set_prepare( 5, $k, 'x', $draft ) ) );

$r = livecrafts_kind_content_replace_prepare( 5, 'content', array( 'find' => 'Hello world', 'replace' => 'Hi there' ), $draft );
check( 'content.replace: text inside a Divi shortcode', is_array( $r ) && $r['after'] === '[et_pb_text]Hi there[/et_pb_text] [et_pb_text]Second[/et_pb_text]', $r );
check( 'content.replace: not found = clear error', is_wp_error( livecrafts_kind_content_replace_prepare( 5, 'content', array( 'find' => 'nope', 'replace' => 'x' ), $draft ) ) );
check( 'content.replace: ambiguous text refused unless all', is_wp_error( livecrafts_kind_content_replace_prepare( 5, 'content', array( 'find' => '[et_pb_text]', 'replace' => '[et_pb_text x]' ), $draft ) ) );
$all = livecrafts_kind_content_replace_prepare( 5, 'content', array( 'find' => '[et_pb_text]', 'replace' => '[et_pb_text x]', 'all' => true ), $draft );
check( 'content.replace: all = every occurrence', is_array( $all ) && substr_count( $all['after'], '[et_pb_text x]' ) === 2 );

foreach ( array( 'overflow-x', 'flex', 'grid-template-areas', 'position', 'transform', '--brand-color', 'aspect-ratio' ) as $prop ) check( "CSS property allowed: $prop", livecrafts_css_prop_ok( $prop ) );
foreach ( array( 'behavior', '-moz-binding', 'color;x', 'Color' ) as $prop ) check( "CSS property refused: $prop", ! livecrafts_css_prop_ok( $prop ) );
check( 'url() allowed in any property with a safe address', livecrafts_css_value_clean( 'mask-image', 'url(https://x.test/a.svg)' ) === 'url(https://x.test/a.svg)' );
check( 'url() with javascript: refused', is_wp_error( livecrafts_css_value_clean( 'background', 'url(javascript:alert(1))' ) ) );
check( 'url() with a data: address refused', is_wp_error( livecrafts_css_value_clean( 'background', 'url(data:text/html,x)' ) ) );
check( '!important still refused', is_wp_error( livecrafts_css_value_clean( 'flex', '1 !important' ) ) );

echo $fails ? "$fails failed\n" : "all passed\n";
exit( $fails ? 1 : 0 );
