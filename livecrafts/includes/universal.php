<?php
/**
 * General change kinds: they reach where WordPress really stores things, so the assistant can change content that no
 * builder-specific kind knows about - any builder (Elementor, Divi, Bricks, Oxygen ...), any field plugin, any custom
 * post type - without new code here. Like every kind they are drafts: previewed by editors, deployed by a person,
 * revertable, recorded in the history.
 *
 *   meta.set         target = meta key        value = the new value (text, number, or JSON array/object); null deletes it
 *   meta.patch       target = meta key        value = JSON Patch operations (RFC 6902: add, remove, replace, move, copy,
 *                                             test) on a JSON meta value, e.g. one Elementor setting deep in _elementor_data
 *   content.replace  target = "content"       value = {find, replace, all?} - exact text in post_content (Divi 4
 *                                             shortcodes, classic editor, WPBakery ...); find must be unique unless all
 *
 * Safety is a short list of what must never change (livecrafts_meta_protected), not a list of what may.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

/** Meta that must not be set by hand: caches and bookkeeping (not content), attachment internals, Livecrafts' own. */
function livecrafts_meta_protected( $key ) {
	$key = (string) $key;
	if ( $key === '' || strlen( $key ) > 255 ) return 'That is not a valid meta key.';
	if ( ! livecrafts_meta_tracked( $key ) ) return 'The meta "' . $key . '" is a cache or bookkeeping value WordPress or a plugin writes itself, not content.';
	if ( in_array( $key, array( '_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_backup_sizes' ), true ) ) return 'Attachment file records are managed by the Media Library.';
	return '';
}

/* ------------------------------------------------------------------ JSON Patch (RFC 6902) on PHP arrays */

/** "/elements/0/settings/title" -> array( 'elements', '0', 'settings', 'title' ). */
function livecrafts_pointer( $pointer ) {
	$pointer = (string) $pointer;
	if ( $pointer === '' ) return array();
	if ( $pointer[0] !== '/' ) return new WP_Error( 'livecrafts_bad_pointer', 'A JSON pointer starts with "/", e.g. /0/settings/title.' );
	return array_map( function ( $p ) { return str_replace( array( '~1', '~0' ), array( '/', '~' ), $p ); }, explode( '/', substr( $pointer, 1 ) ) );
}

/** Walk to the parent of the last token: array( &$parent, $last token ) or WP_Error. */
function livecrafts_patch_parent( array &$doc, array $tokens, $create = false ) {
	$last = array_pop( $tokens );
	$node = &$doc;
	foreach ( $tokens as $t ) {
		if ( ! is_array( $node ) || ! array_key_exists( $t, $node ) ) return new WP_Error( 'livecrafts_patch_path', 'No value at /' . implode( '/', $tokens ) . '.' );
		$node = &$node[ $t ];
	}
	if ( ! is_array( $node ) ) return new WP_Error( 'livecrafts_patch_path', 'The parent of "' . $last . '" is not an object or list.' );
	return array( &$node, $last );
}

function livecrafts_is_list( array $a ) {
	return $a === array() || array_keys( $a ) === range( 0, count( $a ) - 1 );
}

/** Apply RFC 6902 operations to a decoded JSON document. Returns the new document or WP_Error (nothing half-done). */
function livecrafts_json_patch( $doc, array $ops ) {
	foreach ( $ops as $n => $op ) {
		$at = 'Operation ' . ( $n + 1 ) . ': ';
		if ( ! is_array( $op ) || empty( $op['op'] ) || ! isset( $op['path'] ) ) return new WP_Error( 'livecrafts_patch', $at . 'each operation needs "op" and "path".' );
		$path = livecrafts_pointer( $op['path'] );
		if ( is_wp_error( $path ) ) return $path;
		$get = function ( array $tokens ) use ( &$doc ) {
			$node = $doc;
			foreach ( $tokens as $t ) {
				if ( ! is_array( $node ) || ! array_key_exists( $t, $node ) ) return new WP_Error( 'livecrafts_patch_path', 'No value at /' . implode( '/', $tokens ) . '.' );
				$node = $node[ $t ];
			}
			return $node;
		};
		switch ( $op['op'] ) {
			case 'test':
				$cur = $get( $path );
				if ( is_wp_error( $cur ) || ! livecrafts_same( $cur, isset( $op['value'] ) ? $op['value'] : null ) ) return new WP_Error( 'livecrafts_patch_test', $at . 'the value at ' . $op['path'] . ' is not what the patch expects (it changed).' );
				break;
			case 'remove':
			case 'replace':
			case 'add':
				if ( ! $path ) { // the whole document
					if ( $op['op'] === 'remove' ) return new WP_Error( 'livecrafts_patch', $at . 'the whole value cannot be removed; use meta.set with null.' );
					$doc = isset( $op['value'] ) ? $op['value'] : null;
					break;
				}
				if ( ! is_array( $doc ) ) return new WP_Error( 'livecrafts_patch', $at . 'the value is not a JSON object or list.' );
				$p = livecrafts_patch_parent( $doc, $path );
				if ( is_wp_error( $p ) ) return new WP_Error( $p->get_error_code(), $at . $p->get_error_message() );
				$parent = &$p[0];
				$key    = $p[1];
				$list   = livecrafts_is_list( $parent );
				if ( $op['op'] === 'add' ) {
					if ( ! array_key_exists( 'value', $op ) ) return new WP_Error( 'livecrafts_patch', $at . '"add" needs a value.' );
					if ( $list && ( $key === '-' || ctype_digit( (string) $key ) ) ) {
						$i = $key === '-' ? count( $parent ) : (int) $key;
						if ( $i > count( $parent ) ) return new WP_Error( 'livecrafts_patch_path', $at . 'index ' . $i . ' is past the end of the list.' );
						array_splice( $parent, $i, 0, array( $op['value'] ) );
					} else {
						$parent[ $key ] = $op['value'];
					}
				} else {
					if ( ! array_key_exists( $list ? (int) $key : $key, $parent ) ) return new WP_Error( 'livecrafts_patch_path', $at . 'there is nothing at ' . $op['path'] . '.' );
					if ( $op['op'] === 'replace' ) {
						if ( ! array_key_exists( 'value', $op ) ) return new WP_Error( 'livecrafts_patch', $at . '"replace" needs a value.' );
						$parent[ $list ? (int) $key : $key ] = $op['value'];
					} elseif ( $list ) {
						array_splice( $parent, (int) $key, 1 );
					} else {
						unset( $parent[ $key ] );
					}
				}
				unset( $parent );
				break;
			case 'move':
			case 'copy':
				if ( ! isset( $op['from'] ) ) return new WP_Error( 'livecrafts_patch', $at . '"' . $op['op'] . '" needs "from".' );
				$from = livecrafts_pointer( $op['from'] );
				if ( is_wp_error( $from ) ) return $from;
				$value = $get( $from );
				if ( is_wp_error( $value ) ) return new WP_Error( $value->get_error_code(), $at . $value->get_error_message() );
				$steps = $op['op'] === 'move' ? array( array( 'op' => 'remove', 'path' => $op['from'] ), array( 'op' => 'add', 'path' => $op['path'], 'value' => $value ) )
					: array( array( 'op' => 'add', 'path' => $op['path'], 'value' => $value ) );
				$doc = livecrafts_json_patch( $doc, $steps );
				if ( is_wp_error( $doc ) ) return $doc;
				break;
			default:
				return new WP_Error( 'livecrafts_patch', $at . 'unknown op "' . $op['op'] . '" (add, remove, replace, move, copy, test).' );
		}
	}
	return $doc;
}

/** A meta value as a JSON document: array( decoded, 'json' | 'array' ) or WP_Error when it holds no JSON. */
function livecrafts_meta_document( $value ) {
	if ( is_array( $value ) ) return array( $value, 'array' );
	if ( is_string( $value ) && $value !== '' ) {
		$d = json_decode( $value, true );
		if ( is_array( $d ) ) return array( $d, 'json' );
	}
	return new WP_Error( 'livecrafts_not_json', 'That meta value is not JSON (or a stored array): use meta.set to replace it.' );
}

/* ------------------------------------------------------------------ the kinds */

function livecrafts_universal_kinds() {
	$meta_read = function ( $data, $target ) { return array_key_exists( $target, $data['meta'] ) ? $data['meta'][ $target ] : null; };
	return array(
		'meta.set' => array(
			'object'  => 'post',
			'group'   => function ( $target ) { return 'meta:' . $target; },
			'prepare' => 'livecrafts_kind_meta_set_prepare',
			'read'    => $meta_read,
			'apply'   => function ( &$data, $target, $after ) {
				if ( $after === null ) unset( $data['meta'][ $target ] ); else $data['meta'][ $target ] = $after;
				return true;
			},
		),
		'meta.patch' => array(
			'object'  => 'post',
			'group'   => function ( $target ) { return 'meta:' . $target; },
			'prepare' => 'livecrafts_kind_meta_patch_prepare',
			'read'    => $meta_read,
			'apply'   => function ( &$data, $target, $after ) { $data['meta'][ $target ] = $after; return true; },
			'revert'  => function ( $c ) { return array( 'meta.set', $c['target'], $c['payload']['before'], array() ); },
		),
		'content.replace' => array(
			'object'  => 'post',
			'group'   => 'content',
			'prepare' => 'livecrafts_kind_content_replace_prepare',
			'read'    => function ( $data ) { return $data['fields']['content']; },
			'apply'   => function ( &$data, $target, $after ) { $data['fields']['content'] = (string) $after; return true; },
			'revert'  => function ( $c ) { return array( 'post.field', 'content', $c['payload']['before'], array() ); },
		),
	);
}

function livecrafts_kind_meta_set_prepare( $post_id, $target, $value, array $draft ) {
	$why = livecrafts_meta_protected( $target );
	if ( $why ) return livecrafts_bad_value( $why );
	if ( is_string( $value ) && $value !== '' && preg_match( '/^\s*[\[{]/', $value ) && is_array( $draft['meta'][ $target ] ?? null ) ) {
		$decoded = json_decode( $value, true ); // a stored array given back as JSON text: keep it an array
		if ( is_array( $decoded ) ) $value = $decoded;
	}
	if ( $value !== null && ! is_scalar( $value ) && ! is_array( $value ) ) return livecrafts_bad_value( 'A meta value is text, a number, a list or an object.' );
	if ( is_string( $value ) && strlen( $value ) > 2000000 ) return livecrafts_bad_value( 'That value is too large.' );
	if ( is_string( $value ) && ! current_user_can( 'unfiltered_html' ) ) $value = wp_kses_post( $value );
	$old = array_key_exists( $target, $draft['meta'] ) ? $draft['meta'][ $target ] : null;
	if ( livecrafts_same( $old, $value ) ) return array( 'unchanged' => true, 'target' => $target, 'after' => $value, 'payload' => array(), 'summary' => '' );
	$show = function ( $v ) { return $v === null ? '(none)' : livecrafts_quote( is_scalar( $v ) ? $v : wp_json_encode( $v ) ); };
	return array( 'target' => $target, 'after' => $value, 'payload' => array(), 'summary' => 'Meta ' . $target . ': ' . $show( $old ) . ' → ' . $show( $value ) );
}

function livecrafts_kind_meta_patch_prepare( $post_id, $target, $value, array $draft ) {
	$why = livecrafts_meta_protected( $target );
	if ( $why ) return livecrafts_bad_value( $why );
	if ( ! array_key_exists( $target, $draft['meta'] ) ) return new WP_Error( 'livecrafts_no_meta', 'This item has no meta "' . $target . '". Use meta.set to create it.', array( 'status' => 404 ) );
	$ops = is_array( $value ) && isset( $value['ops'] ) ? $value['ops'] : $value;
	if ( ! is_array( $ops ) || ! $ops || ! livecrafts_is_list( $ops ) ) return livecrafts_bad_value( 'Give JSON Patch operations, e.g. [{"op":"replace","path":"/0/settings/title","value":"Hello"}].' );
	if ( count( $ops ) > 200 ) return livecrafts_bad_value( 'At most 200 operations per change.' );
	$doc = livecrafts_meta_document( $draft['meta'][ $target ] );
	if ( is_wp_error( $doc ) ) return $doc;
	$new = livecrafts_json_patch( $doc[0], $ops );
	if ( is_wp_error( $new ) ) return $new;
	$after = $doc[1] === 'json' ? wp_json_encode( $new ) : $new;
	if ( $after === false ) return livecrafts_bad_value( 'The patched value is not valid JSON.' );
	if ( livecrafts_same( $draft['meta'][ $target ], $after ) ) return array( 'unchanged' => true, 'target' => $target, 'after' => $after, 'payload' => array(), 'summary' => '' );
	$paths = implode( ', ', array_slice( array_unique( array_map( function ( $o ) { return $o['op'] . ' ' . $o['path']; }, $ops ) ), 0, 4 ) );
	return array( 'target' => $target, 'after' => $after, 'payload' => array( 'ops' => $ops ), 'summary' => 'Meta ' . $target . ': ' . $paths . ( count( $ops ) > 4 ? ' …' : '' ) );
}

function livecrafts_substr( $s, $start, $len ) {
	return function_exists( 'mb_substr' ) ? mb_substr( $s, $start, $len, 'UTF-8' ) : substr( $s, $start, $len );
}

function livecrafts_kind_content_replace_prepare( $post_id, $target, $value, array $draft ) {
	if ( ! is_array( $value ) || ! isset( $value['find'] ) || ! array_key_exists( 'replace', $value ) ) return livecrafts_bad_value( 'Give {"find": "exact old text", "replace": "new text"} (add "all": true to change every occurrence).' );
	$find    = (string) $value['find'];
	$replace = (string) $value['replace'];
	$content = (string) $draft['fields']['content'];
	if ( $find === '' ) return livecrafts_bad_value( '"find" is empty.' );
	$count = substr_count( $content, $find );
	if ( ! $count ) return new WP_Error( 'livecrafts_not_found', 'That exact text is not in this page\'s content. Copy it exactly from read_post (shortcodes and HTML included).', array( 'status' => 404 ) );
	if ( $count > 1 && empty( $value['all'] ) ) return livecrafts_bad_value( 'That text appears ' . $count . ' times. Include more of the text around it so it is unique, or set "all": true.' );
	$new   = empty( $value['all'] ) ? substr_replace( $content, $replace, strpos( $content, $find ), strlen( $find ) ) : str_replace( $find, $replace, $content );
	$clean = livecrafts_sanitize_post_field( 'post_content', $new, $post_id );
	if ( $clean === $content ) return array( 'unchanged' => true, 'target' => 'content', 'after' => $clean, 'payload' => array(), 'summary' => '' );
	return array( 'target' => 'content', 'after' => $clean, 'payload' => array( 'find' => livecrafts_substr( $find, 0, 300 ), 'replace' => livecrafts_substr( $replace, 0, 300 ), 'count' => empty( $value['all'] ) ? 1 : $count ),
		'summary' => 'Content: ' . livecrafts_quote( wp_strip_all_tags( $find ) ) . ' → ' . livecrafts_quote( wp_strip_all_tags( $replace ) ) . ( ! empty( $value['all'] ) && $count > 1 ? ' (' . $count . ' times)' : '' ) );
}

/* ------------------------------------------------------------------ reading: GET /livecrafts/v1/meta */

add_action( 'rest_api_init', function () {
	register_rest_route( 'livecrafts/v1', '/meta', array( 'methods' => 'GET', 'callback' => 'livecrafts_rest_meta', 'permission_callback' => 'livecrafts_rest_permission' ) );
} );

/**
 * The content meta of a post as editors see it (draft, default) or visitors do (live) - what meta.set / meta.patch
 * change. ?key= returns one value in full (JSON values decoded, so paths for meta.patch can be read off it);
 * without it, every key with a short preview of its value.
 */
function livecrafts_rest_meta( WP_REST_Request $req ) {
	$id   = (int) $req->get_param( 'post' );
	$view = $req->get_param( 'view' ) === 'live' ? 'live' : 'draft';
	if ( ! $id || ! get_post( $id ) || ! current_user_can( 'edit_post', $id ) ) return new WP_Error( 'livecrafts_no_page', 'Unknown item, or you cannot edit it.', array( 'status' => 404 ) );
	$data = $view === 'live' ? livecrafts_post_data( $id ) : livecrafts_draft_data( 'post', $id );
	if ( is_wp_error( $data ) ) return $data;
	$key = (string) $req->get_param( 'key' );
	if ( $key !== '' ) {
		if ( ! array_key_exists( $key, $data['meta'] ) ) return new WP_Error( 'livecrafts_no_meta', 'No meta "' . $key . '" on this item.', array( 'status' => 404 ) );
		$v   = $data['meta'][ $key ];
		$doc = livecrafts_meta_document( $v );
		return array( 'ok' => true, 'post' => $id, 'view' => $view, 'key' => $key, 'type' => is_wp_error( $doc ) ? gettype( $v ) : $doc[1], 'value' => is_wp_error( $doc ) ? $v : $doc[0], 'protected' => livecrafts_meta_protected( $key ) ?: null );
	}
	$list = array();
	foreach ( $data['meta'] as $k => $v ) {
		$text   = is_scalar( $v ) ? (string) $v : wp_json_encode( $v );
		$list[] = array( 'key' => $k, 'json' => ! is_wp_error( livecrafts_meta_document( $v ) ), 'bytes' => strlen( (string) $text ), 'preview' => livecrafts_substr( (string) $text, 0, 160 ) );
	}
	return array( 'ok' => true, 'post' => $id, 'view' => $view, 'type' => get_post_type( $id ), 'meta' => $list );
}
