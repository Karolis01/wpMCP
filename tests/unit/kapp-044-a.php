<?php
/** Scoped CSS response contracts; fake WP only, not real auth/cache/DB proof. */
$GLOBALS['css_read_source'] = '';
$GLOBALS['css_read_calls']  = 0;
function wp_get_custom_css() {
	$GLOBALS['css_read_calls']++;
	if ( $GLOBALS['css_read_source'] instanceof Throwable ) {
		throw $GLOBALS['css_read_source'];
	}
	return $GLOBALS['css_read_source'];
}
require dirname( __DIR__ ) . '/harness.php';

$failures = 0;
$checks   = 0;
function css_check( $label, $ok ) {
	global $failures, $checks;
	$checks++;
	$failures += $ok ? 0 : 1;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . "\n";
}
function css_call( array $args ) {
	$r = Kapp_MCP_Tools::call( 'get_custom_css', $args );
	return array( $r, json_decode( $r['content'][0]['text'], true ) );
}
function css_value( $label, $source, array $args, $expected, $truncated ) {
	$GLOBALS['css_read_source'] = $source;
	$before = $GLOBALS['css_read_calls'];
	list( $r, $d ) = css_call( $args );
	css_check( $label, false === $r['isError'] && is_array( $d )
		&& isset( $d['css'], $d['length'], $d['truncated'] )
		&& is_string( $d['css'] ) && $expected === $d['css']
		&& strlen( $source ) === $d['length'] && $truncated === $d['truncated']
		&& 1 === preg_match( '//u', $d['css'] ) && $GLOBALS['css_read_calls'] === $before + 1
		&& $GLOBALS['css_read_source'] === $source );
	return $r['content'][0]['text'];
}

// v0.2: 28 registered tools; the 3 disabled ones (S4) and, by default, all writes (S1) are not listed.
$names = array_keys( Kapp_MCP_Tools::all() );
$listed = array_column( Kapp_MCP_Tools::list_for_mcp(), 'name' );
css_check( 'registered tool names remain 28 unique existing entries; get_custom_css listed read-only', 28 === count( $names ) && 28 === count( array_unique( $names ) ) && in_array( 'get_custom_css', $listed, true ) && ! array_intersect( array( 'wp_rest', 'upload_media', 'clear_cache', 'update_custom_css' ), $listed ) );
$definition = null;
foreach ( Kapp_MCP_Tools::list_for_mcp() as $t ) {
	if ( 'get_custom_css' === $t['name'] ) { $definition = $t; }
}
$props = (array) $definition['inputSchema']['properties'];
css_check( 'discovered positive byte bound and default', isset( $props['max_chars'] )
	&& 'integer' === $props['max_chars']['type'] && 1 === $props['max_chars']['minimum']
	&& 65536 === $props['max_chars']['maximum'] && 4096 === $props['max_chars']['default']
	&& false === $definition['inputSchema']['additionalProperties']
	&& true === $definition['annotations']['readOnlyHint'] );
css_value( 'small default preserves CSS and complete metadata', 'body{}', array(), 'body{}', false );
css_value( 'default clips an oversized source truthfully', str_repeat( 'a', 4097 ), array(), str_repeat( 'a', 4096 ), true );
css_value( 'empty value is complete, not a null', '', array(), '', false );
css_value( 'string zero remains a string', '0', array(), '0', false );
css_value( 'minimum can yield an empty flagged prefix', '🙂tail', array( 'max_chars' => 1 ), '', true );
css_value( 'maximum exact boundary remains complete', str_repeat( 'z', 65536 ), array( 'max_chars' => 65536 ), str_repeat( 'z', 65536 ), false );
css_value( 'maximum clips the next byte', str_repeat( 'z', 65537 ), array( 'max_chars' => 65536 ), str_repeat( 'z', 65536 ), true );
$unicode = 'Aä€🙂Z';
$cases = array( 1 => 'A', 2 => 'A', 3 => 'Aä', 4 => 'Aä', 5 => 'Aä', 6 => 'Aä€', 7 => 'Aä€', 8 => 'Aä€', 9 => 'Aä€', 10 => 'Aä€🙂', 11 => 'Aä€🙂Z' );
foreach ( $cases as $bound => $prefix ) {
	css_value( 'UTF8 explicit byte boundary ' . $bound, $unicode, array( 'max_chars' => $bound ), $prefix, 11 !== $bound );
}
$hostile = '</style><script>alert("synthetic")</script>';
css_value( 'hostile-looking CSS remains unexecuted data', $hostile, array(), $hostile, false );
$text = css_value( 'control-heavy maximum remains valid and complete', str_repeat( "\0", 65536 ), array( 'max_chars' => 65536 ), str_repeat( "\0", 65536 ), false );
css_check( 'worst-case escaped result fits ADR default 1MiB', strlen( $text ) > 393216 && strlen( $text ) < 393400 && strlen( $text ) < 1048576 );
$GLOBALS['css_read_source'] = 'a{}';
list( $first ) = css_call( array() );
list( $second ) = css_call( array() );
css_check( 'repeated result is stable', $first === $second );
foreach ( array( 0, -1, 65537, true, false, null, '128', 1.5, array(), new stdClass() ) as $i => $bad ) {
	$before = $GLOBALS['css_read_calls'];
	list( $r, $d ) = css_call( array( 'max_chars' => $bad ) );
	css_check( 'invalid bound refuses before callback ' . $i, true === $r['isError']
		&& 'invalid_input' === ( $d['error']['code'] ?? null ) && $before === $GLOBALS['css_read_calls'] );
}
foreach ( array( array( 'stylesheet' => 'twentytwentyone' ), array( 'max_result_bytes' => 2048 ) ) as $i => $bad ) {
	$before = $GLOBALS['css_read_calls'];
	list( $r, $d ) = css_call( $bad );
	css_check( 'unknown key refuses before callback ' . $i, true === $r['isError']
		&& 'invalid_input' === ( $d['error']['code'] ?? null ) && $before === $GLOBALS['css_read_calls'] );
}
foreach ( array( array( 'PUBLIC-SYNTHETIC-VALUE' ), null, 0, false, "\xC3\x28", "\xF0\x9F\x99" ) as $i => $bad ) {
	$GLOBALS['css_read_source'] = $bad;
	list( $r, $d ) = css_call( array() );
	css_check( 'malformed native source fails safely ' . $i, true === $r['isError']
		&& array( 'error' ) === array_keys( $d ) && 'verification_failed' === ( $d['error']['code'] ?? null )
		&& false === strpos( $r['content'][0]['text'], 'PUBLIC-SYNTHETIC-VALUE' ) );
}
$GLOBALS['css_read_source'] = new RuntimeException( 'PUBLIC-SYNTHETIC-EXCEPTION' );
list( $r, $d ) = css_call( array() );
css_check( 'existing exception mapping remains a safe failure', true === $r['isError']
	&& 'write_failed' === ( $d['error']['code'] ?? null )
	&& false === strpos( $r['content'][0]['text'], 'PUBLIC-SYNTHETIC-EXCEPTION' ) );
echo 'CSS-READ CHECKS=' . $checks . ' FAILURES=' . $failures . "\n";
exit( $failures ? 1 : 0 );
