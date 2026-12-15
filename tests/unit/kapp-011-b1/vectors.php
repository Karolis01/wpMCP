<?php
/**
 * Grants-store shared vectors. They drive the REAL Kapp_MCP_Grants_Store and
 * Kapp_MCP_Scopes through a storage adapter and compare outcomes with the
 * reference model (model.php in this folder, required by the caller). The
 * same functions run on the unit fake DB.
 *
 * Adapter contract ($A):
 *   reset()                 empty both tables
 *   seed( array $cols )     insert a raw connection row, return its id
 *   raw( $id )              raw row as the DB returns it (strings, NULL)
 *   events( $cid )          audit events of a connection, in id order
 *   fault( $f )             $f( $sql ) => null | 'fail' | 'empty' | array( 'bump', $id ); null clears
 *
 * No UUID literals: identifiers are generated at runtime (b1_uuid()).
 */

function b1_uuid() {
	$b    = random_bytes( 16 );
	$b[6] = chr( ( ord( $b[6] ) & 0x0f ) | 0x40 );
	$b[8] = chr( ( ord( $b[8] ) & 0x3f ) | 0x80 );
	$h    = bin2hex( $b );
	return substr( $h, 0, 8 ) . '-' . substr( $h, 8, 4 ) . '-' . substr( $h, 12, 4 ) . '-' . substr( $h, 16, 4 ) . '-' . substr( $h, 20 );
}

function b1_row( $now, array $over = array() ) {
	return array_merge(
		array(
			'blog_id'           => 1,
			'user_id'           => 7,
			'app_password_uuid' => b1_uuid(),
			'label'             => 'agent',
			'scopes'            => 'read:content,read:shop,read:site',
			'scope_version'     => 1,
			'row_version'       => 2,
			'created_by'        => 1,
			'created_at'        => $now - 50,
			'expires_at'        => $now + 100,
			'last_seen_at'      => null,
			'revoked_at'        => null,
			'revoked_by'        => null,
			'revoke_reason'     => null,
		),
		$over
	);
}

/** Typed authorization view of a raw DB row (null if absent or invalid). */
function b1_typed( $A, $id ) {
	$raw = $A->raw( $id );
	return null === $raw ? null : Kapp_MCP_Grants_Store::normalize_row( $raw );
}

/** Real normalised row restricted to the model's keys equals the model row (key order ignored). */
function b1_same_norm( $model, $real ) {
	if ( null === $model ) {
		return null === $real;
	}
	if ( ! is_array( $real ) ) {
		return false;
	}
	$sub = array_intersect_key( $real, $model );
	ksort( $sub );
	ksort( $model );
	return $sub === $model;
}

function b1_auth_view( $t ) {
	return null === $t ? null : array( $t['scopes'], $t['label'], $t['expires_at'], $t['row_version'], null !== $t['revoked_at'], $t['last_seen_at'] );
}

/* ---------- Scope parser vs model (pure) ---------- */
function b1_vec_parser() {
	$cases = array(
		array( 'read:site' ), array( 'read:divi', 'read:content', 'read:divi' ), array( KAPP_B_LEGACY ), array( KAPP_B_LEGACY, 'read:site' ),
		array( 'read:site', 'write:content' ), array(), 'read:site', array( 1 ), array( null ), array( true ), array( array( 'read:site' ) ),
	);
	foreach ( array( 'write:content', 'READ:SITE', ' read:site', 'read:site ', 'read:*', 'admin:*', 'admin:full', '', 'read:site,read:shop', 'read', 'read:sites', "read:site\0", 'read:sitе' ) as $bad ) {
		$cases[] = array( $bad );
	}
	// Exhaustive: every ordered selection (with repeats) of up to 3 tokens from the set plus two foreign tokens.
	$alpha = array_merge( kapp_b_scopes(), array( 'write:content', 'read:Site' ) );
	foreach ( $alpha as $a ) {
		$cases[] = array( $a );
		foreach ( $alpha as $b ) {
			$cases[] = array( $a, $b );
			foreach ( $alpha as $c ) {
				$cases[] = array( $a, $b, $c );
			}
		}
	}
	$cases[] = kapp_b_scopes();
	$cases[] = array_slice( kapp_b_scopes(), 1 );
	foreach ( $cases as $c ) {
		b1_check( 'canonicalize == model: ' . json_encode( $c ), kapp_b_canonicalize_input( $c ) === Kapp_MCP_Scopes::canonicalize( $c ) );
	}
	$stored = array( 'read:content,read:site', 'read:site,read:content', 'read:site,read:site', 'read:site,', ',read:site', 'read:site ,read:shop', 'admin:legacy-full,read:site', '', str_repeat( 'a', 256 ), "read:content\n", 'Read:content', 'admin:legacy-full', 'read:content,read:divi,read:shop,read:site', null, 1, array( 'read:site' ), true );
	foreach ( $cases as $c ) {
		if ( is_array( $c ) ) {
			$stored[] = implode( ',', array_filter( $c, 'is_string' ) );
		}
	}
	foreach ( $stored as $s ) {
		b1_check( 'parse == model: ' . json_encode( $s ), kapp_b_parse_stored( $s ) === Kapp_MCP_Scopes::parse( $s ) );
	}
	b1_check( 'closed set v1 equals the model set', kapp_b_scopes() === Kapp_MCP_Scopes::all() );
	b1_check( 'legacy constant equals the model', KAPP_B_LEGACY === Kapp_MCP_Scopes::LEGACY && KAPP_B_SCOPE_SET_VERSION === Kapp_MCP_Scopes::VERSION );
}

/* ---------- Normaliser vs model (L-3) ---------- */
function b1_vec_normalise( $now ) {
	$uuid  = b1_uuid();
	$extra = array( 'row_version' => '2', 'created_by' => '1', 'created_at' => (string) ( $now - 50 ), 'label' => 'agent', 'revoked_by' => null, 'revoke_reason' => null );
	$base  = array( 'id' => '3', 'blog_id' => '1', 'user_id' => '7', 'app_password_uuid' => $uuid, 'scopes' => 'read:content', 'scope_version' => '1', 'expires_at' => (string) ( $now + 10 ), 'revoked_at' => null, 'last_seen_at' => null );
	$vec   = array();
	$vec['$wpdb string row']   = $base;
	$vec['int row']            = array( 'id' => 3, 'user_id' => 7, 'blog_id' => 1, 'scope_version' => 1, 'expires_at' => $now + 10 ) + $base;
	$vec['PHP_INT_MAX']        = array( 'expires_at' => (string) PHP_INT_MAX ) + $base;
	$vec['scope_version 2']    = array( 'scope_version' => '2' ) + $base;
	$vec['revoked_at 0']       = array( 'revoked_at' => '0' ) + $base;
	foreach ( array( '', ' 1', '1 ', '01', '1.0', '-1', '0x1', '1e3', '9223372036854775808', '99999999999999999999', true, 1.0, array( 1 ), -1, null, '+1', "1\n" ) as $bad ) {
		$vec[ 'bad user_id ' . json_encode( $bad ) ] = array( 'user_id' => $bad ) + $base;
	}
	foreach ( array( '', '0', 'null', false, '-5', 1.5 ) as $bad ) {
		$vec[ 'revoked_at ' . json_encode( $bad ) ]   = array( 'revoked_at' => $bad ) + $base;
		$vec[ 'last_seen_at ' . json_encode( $bad ) ] = array( 'last_seen_at' => $bad ) + $base;
	}
	foreach ( array_keys( $base ) as $k ) {
		$r = $base;
		unset( $r[ $k ] );
		$vec[ "missing $k" ] = $r;
	}
	$vec['uppercase uuid'] = array( 'app_password_uuid' => strtoupper( $uuid ) ) + $base;
	$vec['short uuid']     = array( 'app_password_uuid' => substr( $uuid, 1 ) ) + $base;
	$vec['scopes int']     = array( 'scopes' => 1 ) + $base;
	$vec['scopes array']   = array( 'scopes' => array( 'read:site' ) ) + $base;
	foreach ( $vec as $label => $raw ) {
		$model = kapp_b_normalize_row( $raw );
		$real  = Kapp_MCP_Grants_Store::normalize_row( $raw + $extra );
		b1_check( "normalise == model: $label", b1_same_norm( $model, $real ) );
	}
	// The real normaliser also requires every B1 column and parses scopes (design 2.2).
	$full = $base + $extra;
	b1_check( 'full row normalises', is_array( Kapp_MCP_Grants_Store::normalize_row( $full ) ) );
	b1_check( 'object row normalises', is_array( Kapp_MCP_Grants_Store::normalize_row( (object) $full ) ) );
	foreach ( array_keys( $extra ) as $k ) {
		$r = $full;
		unset( $r[ $k ] );
		b1_check( "missing B1 column $k rejected", null === Kapp_MCP_Grants_Store::normalize_row( $r ) );
	}
	foreach ( array( 'row_version' => array( '0', '', '01', null ), 'created_by' => array( '', '-1', null ), 'created_at' => array( '1.0', null ), 'revoked_by' => array( '', 'x', false ), 'revoke_reason' => array( '', 'other', 'ADMIN', 1, false ), 'label' => array( null, 1, array() ), 'scopes' => array( 'write:content', 'read:site,read:content', '', 'admin:legacy-full,read:site' ) ) as $k => $bads ) {
		foreach ( $bads as $bad ) {
			b1_check( "bad $k " . json_encode( $bad ) . ' rejected', null === Kapp_MCP_Grants_Store::normalize_row( array( $k => $bad ) + $full ) );
		}
	}
	foreach ( Kapp_MCP_Grants_Store::REVOKE_REASONS as $reason ) {
		b1_check( "revoke_reason $reason accepted", is_array( Kapp_MCP_Grants_Store::normalize_row( array( 'revoke_reason' => $reason, 'revoked_at' => '5', 'revoked_by' => '1' ) + $full ) ) );
	}
	$n = Kapp_MCP_Grants_Store::normalize_row( $full );
	b1_check( 'typed ints and scope list', 3 === $n['id'] && 7 === $n['user_id'] && $now + 10 === $n['expires_at'] && null === $n['revoked_at'] && array( 'read:content' ) === $n['scope_list'] );
	// Random differential fuzz over integer encodings.
	$pool = array( '0', '1', '7', '07', '-0', '', ' ', '18446744073709551615', (string) PHP_INT_MAX, '9223372036854775807 ', 0, 1, -3, null, false, '1_000', '١' );
	for ( $i = 0; $i < 400; $i++ ) {
		$raw = $base;
		foreach ( array( 'id', 'blog_id', 'user_id', 'scope_version', 'expires_at', 'revoked_at', 'last_seen_at' ) as $k ) {
			if ( 0 === mt_rand( 0, 2 ) ) {
				$raw[ $k ] = $pool[ mt_rand( 0, count( $pool ) - 1 ) ];
			}
		}
		$model = kapp_b_normalize_row( $raw );
		$real  = Kapp_MCP_Grants_Store::normalize_row( $raw + $extra );
		b1_check( 'normalise fuzz == model #' . $i, b1_same_norm( $model, $real ) );
	}
}

/* ---------- E-6 widening classification vs model (pure) ---------- */
function b1_vec_widening( $now ) {
	$sets = array();
	foreach ( range( 1, 15 ) as $mask ) {
		$s = array();
		foreach ( array( 'read:content', 'read:divi', 'read:shop', 'read:site' ) as $i => $tok ) {
			if ( $mask & ( 1 << $i ) ) {
				$s[] = $tok;
			}
		}
		$sets[] = implode( ',', $s );
	}
	$sets[] = KAPP_B_LEGACY;
	$sets[] = 'x';
	foreach ( array( 'inert' => $now - 100, 'active' => $now + 1000 ) as $state => $old_exp ) {
		foreach ( $sets as $os ) {
			foreach ( $sets as $ns ) {
				foreach ( array( $now - 100, $now + 500, $now + 1000, $now + 2000 ) as $ne ) {
					$old = array( 'created_at' => $now - 100, 'expires_at' => $old_exp, 'scopes' => $os );
					$new = array( 'expires_at' => $ne, 'scopes' => $ns );
					b1_check( "widening == model ($state $os -> $ns, $ne)", kapp_b_edit_is_widening( $old, $new ) === Kapp_MCP_Grants_Store::edit_is_widening( $old, $new ) );
				}
			}
		}
	}
}

/* ---------- M-3 CAS races vs model: all 720 interleavings ---------- */
function b1_vec_races( $A, $now ) {
	$events = array( 'loadA', 'loadB', 'submitA', 'submitB', 'revoke', 'seen' );
	$perms  = array( array() );
	foreach ( $events as $e ) {
		$next = array();
		foreach ( $perms as $p ) {
			for ( $i = 0; $i <= count( $p ); $i++ ) {
				$q = $p;
				array_splice( $q, $i, 0, array( $e ) );
				$next[] = $q;
			}
		}
		$perms = $next;
	}
	b1_check( '720 interleavings', 720 === count( $perms ) );
	$ok = 0;
	foreach ( $perms as $p ) {
		$A->reset();
		$seed = b1_row( $now );
		$id   = $A->seed( $seed );
		$m    = array( 'revoked_at' => null, 'last_seen_at' => null, 'created_at' => $now - 50, 'expires_at' => $now + 100, 'scopes' => $seed['scopes'], 'label' => 'agent', 'row_version' => 2 );
		$fa   = null;
		$fb   = null;
		$va   = null;
		$vb   = null;
		$bsc  = null;
		$a_ok = false;
		$frz  = null;
		$t    = $now;
		$good = true;
		foreach ( $p as $e ) {
			$t++;
			if ( 'loadA' === $e || 'loadB' === $e ) {
				$g = Kapp_MCP_Grants_Store::get( $id, 1 );
				if ( 'loadA' === $e ) {
					$fa = $g['row'];
					$va = $m['row_version'];
				} else {
					$fb  = $g['row'];
					$vb  = $m['row_version'];
					$bsc = $m['scopes'];
				}
				$good = $good && 'found' === $g['status'];
			} elseif ( 'submitA' === $e ) {
				$r              = null === $fa ? array( 'status' => 'bad_input' ) : Kapp_MCP_Grants_Store::edit( $id, 1, $fa['row_version'], array( 'label' => $fa['label'], 'scopes' => 'read:site', 'expires_at' => $fa['expires_at'] ), 1, $t );
				list( $m, $n ) = kapp_b_apply( $m, 'edit', $t, array( $va, array( 'scopes' => 'read:site' ) ) );
				$a_ok           = $a_ok || 'updated' === $r['status'];
				$good           = $good && ( 1 === $n ) === ( 'updated' === $r['status'] );
			} elseif ( 'submitB' === $e ) {
				$r             = null === $fb ? array( 'status' => 'bad_input' ) : Kapp_MCP_Grants_Store::edit( $id, 1, $fb['row_version'], array( 'label' => 'agent laptop', 'scopes' => $fb['scopes'], 'expires_at' => $fb['expires_at'] ), 1, $t );
				list( $m, $n ) = kapp_b_apply( $m, 'edit', $t, array( $vb, array( 'label' => 'agent laptop', 'scopes' => null === $bsc ? 'x' : $bsc ) ) );
				$good          = $good && ( 1 === $n ) === ( 'updated' === $r['status'] );
			} elseif ( 'revoke' === $e ) {
				$r             = Kapp_MCP_Grants_Store::revoke( $id, 1, 1, 'admin', $t );
				list( $m, $n ) = kapp_b_apply( $m, 'revoke', $t );
				$good          = $good && ( 1 === $n ) === ( 'revoked' === $r['status'] );
				$frz           = $A->raw( $id );
			} else {
				$r             = Kapp_MCP_Grants_Store::touch_last_seen( $id, 1, $t );
				list( $m, $n ) = kapp_b_apply( $m, 'last_seen', $t );
				$good          = $good && ( 1 === $n ) === ( 'written' === $r );
			}
			$real = b1_typed( $A, $id );
			$good = $good && null !== $real && array( $m['scopes'], $m['label'], $m['expires_at'], $m['row_version'], null !== $m['revoked_at'], $m['last_seen_at'] ) === b1_auth_view( $real );
			if ( null !== $frz ) {
				$good = $good && $A->raw( $id ) === $frz;
			}
		}
		$b_stale = array_search( 'loadB', $p, true ) < array_search( 'submitA', $p, true );
		if ( $a_ok && $b_stale ) {
			$good = $good && 'read:site' === b1_typed( $A, $id )['scopes'];
		}
		b1_check( 'race interleaving == model, revoke frozen, stale form never re-widens: ' . implode( '>', $p ), $good );
		$ok += $good ? 1 : 0;
	}
	return $ok;
}

/* ---------- M-4 inert create at every failure point vs model ---------- */
function b1_vec_create( $A, $now ) {
	$names = array( 'insert', 'created audit', 'activate', 'activated audit', 'none' );
	foreach ( array( 0, 1, 2, 3, 4 ) as $k ) {
		$A->reset();
		$uuid  = b1_uuid();
		$audit = 0;
		$A->fault(
			function ( $sql ) use ( $k, &$audit ) {
				if ( 0 === $k && false !== strpos( $sql, 'INSERT INTO' ) && false !== strpos( $sql, 'kapp_mcp_connections (' ) ) {
					return 'fail';
				}
				if ( false !== strpos( $sql, 'kapp_mcp_connection_audit (' ) ) {
					$audit++;
					if ( ( 1 === $k && 1 === $audit ) || ( 3 === $k && false !== strpos( $sql, "'activated'" ) ) ) {
						return 'fail';
					}
				}
				if ( 2 === $k && false !== strpos( $sql, 'expires_at = created_at AND row_version = 1' ) ) {
					return 'fail';
				}
				return null;
			}
		);
		$res = Kapp_MCP_Grants_Store::create( array( 'blog_id' => 1, 'user_id' => 7, 'uuid' => $uuid, 'label' => 'Claude laptop', 'scopes' => 'read:site', 'created_by' => 1, 'now' => $now, 'expires_at' => $now + 86400 ) );
		$A->fault( null );
		$f      = Kapp_MCP_Grants_Store::find( 1, $uuid );
		$row    = 'found' === $f['status'] ? $f['row'] : null;
		$usable = null !== $row && null === $row['revoked_at'] && $now < $row['expires_at'] && 1 === $row['scope_version'];
		$events = null === $row ? array() : $A->events( $row['id'] );
		list( $mr, $maud ) = kapp_b_create_sequence( $k, $now, $now + 86400 );
		$mreq    = array( 'storage_ok' => true, 'kind' => 'application_password', 'actor' => 7, 'blog' => 1, 'uuid' => null === $mr ? null : $mr['app_password_uuid'] );
		$musable = null !== $mr && kapp_b_connection_decision( $mreq, array( 'id' => 1 ) + $mr, $now )['allow'];
		$mevents = array_map(
			function ( $e ) {
				return rtrim( $e, '?' );
			},
			$maud
		);
		$label   = "create failure at {$names[$k]}";
		b1_check( "$label: usable == model", $usable === $musable );
		b1_check( "$label: never usable without a created audit", ! $usable || in_array( 'created', $events, true ) );
		b1_check( "$label: row exists (UUID bound) iff the insert ran", ( null !== $row ) === ( null !== $mr ) );
		b1_check( "$label: audit events == model " . json_encode( $events ), $events === $mevents );
		$want = array( 'error', 'inert_audit_failed', 'inert_activation_failed', 'active', 'active' );
		b1_check( "$label: status {$res['status']}", $want[ $k ] === $res['status'] && ( 4 === $k ) === ( true === $res['audit_complete'] && 'active' === $res['status'] ) );
		if ( null !== $row && ! $usable ) {
			b1_check( "$label: unusable row is inert (expires_at = created_at, row_version 1)", $row['expires_at'] === $row['created_at'] && 1 === $row['row_version'] );
		}
	}
}

/* ---------- Conditional activation ---------- */
function b1_vec_activate( $A, $now ) {
	$A->reset();
	$inert = array( 'created_at' => $now, 'expires_at' => $now, 'row_version' => 1 );
	$id    = $A->seed( b1_row( $now, $inert ) );
	b1_check( 'activate once', 'activated' === Kapp_MCP_Grants_Store::activate_row( $id, 1, $now + 10 ) );
	b1_check( 'activate is not repeatable (no silent extension)', 'not_applied' === Kapp_MCP_Grants_Store::activate_row( $id, 1, $now + 999 ) );
	$t = b1_typed( $A, $id );
	b1_check( 'activated row: expiry set once, row_version 2', $now + 10 === $t['expires_at'] && 2 === $t['row_version'] );
	$id2 = $A->seed( b1_row( $now, $inert ) );
	Kapp_MCP_Grants_Store::revoke( $id2, 1, 1, 'admin', $now );
	b1_check( 'revoked inert row cannot be activated', 'not_applied' === Kapp_MCP_Grants_Store::activate_row( $id2, 1, $now + 10 ) );
	$id3 = $A->seed( b1_row( $now, $inert ) );
	b1_check( 'activation to expires <= created_at refused', 'not_applied' === Kapp_MCP_Grants_Store::activate_row( $id3, 1, $now ) && 'not_applied' === Kapp_MCP_Grants_Store::activate_row( $id3, 1, $now - 1 ) );
	b1_check( 'activation on another blog refused', 'not_applied' === Kapp_MCP_Grants_Store::activate_row( $id3, 2, $now + 10 ) );
	$id4 = $A->seed( b1_row( $now, array( 'created_at' => $now, 'expires_at' => $now, 'row_version' => 2 ) ) );
	b1_check( 'inert row with row_version 2 is not activated by the create path', 'not_applied' === Kapp_MCP_Grants_Store::activate_row( $id4, 1, $now + 10 ) );
	b1_check( 'activate bad input', 'bad_input' === Kapp_MCP_Grants_Store::activate_row( '1x', 1, $now + 10 ) && 'bad_input' === Kapp_MCP_Grants_Store::activate_row( $id3, 0, $now + 10 ) );
	b1_check( 'still inert after refusals', $now === b1_typed( $A, $id3 )['expires_at'] );
}

/* ---------- Errata E-6: audit-first widening edits vs model ---------- */
function b1_vec_e6( $A, $now ) {
	$act   = array( 'created_at' => $now - 100, 'expires_at' => $now + 1000, 'scopes' => 'read:content,read:site', 'row_version' => 3, 'revoked_at' => null );
	$inert = array( 'expires_at' => $now - 100 ) + $act;
	$w     = array(
		'activate inert'              => array( $inert, array( 'expires_at' => $now + 1000, 'scopes' => 'read:content,read:site' ), true ),
		'add scope'                   => array( $act, array( 'expires_at' => $now + 1000, 'scopes' => 'read:content,read:shop,read:site' ), true ),
		'add legacy'                  => array( $act, array( 'expires_at' => $now + 1000, 'scopes' => KAPP_B_LEGACY ), true ),
		'extend expiry'               => array( $act, array( 'expires_at' => $now + 2000, 'scopes' => 'read:content,read:site' ), true ),
		'narrow + extend'             => array( $act, array( 'expires_at' => $now + 2000, 'scopes' => 'read:site' ), true ),
		'legacy -> read, longer'      => array( array( 'scopes' => KAPP_B_LEGACY ) + $act, array( 'expires_at' => $now + 2000, 'scopes' => 'read:site' ), true ),
		'swap scope'                  => array( $act, array( 'expires_at' => $now + 1000, 'scopes' => 'read:divi,read:site' ), true ),
		'narrow'                      => array( $act, array( 'expires_at' => $now + 1000, 'scopes' => 'read:site' ), false ),
		'shorten'                     => array( $act, array( 'expires_at' => $now + 500, 'scopes' => 'read:content,read:site' ), false ),
		'label only'                  => array( $act, array( 'expires_at' => $now + 1000, 'scopes' => 'read:content,read:site', 'label' => 'x' ), false ),
		'legacy -> read, same expiry' => array( array( 'scopes' => KAPP_B_LEGACY ) + $act, array( 'expires_at' => $now + 1000, 'scopes' => 'read:site' ), false ),
	);
	foreach ( $w as $label => $c ) {
		b1_check( "real widening classification == model and design: $label", $c[2] === Kapp_MCP_Grants_Store::edit_is_widening( $c[0], $c[1] ) && $c[2] === kapp_b_edit_is_widening( $c[0], $c[1] ) );
		foreach ( array( 'none', 'audit', 'cas', 'post_audit' ) as $fp ) {
			$A->reset();
			$id      = $A->seed( b1_row( $now, $c[0] ) );
			$before  = b1_typed( $A, $id );
			$updated = false;
			$A->fault(
				function ( $sql ) use ( $fp, $id, &$updated ) {
					$is_audit = false !== strpos( $sql, 'kapp_mcp_connection_audit (' );
					$is_cas   = 0 === strpos( $sql, 'UPDATE ' ) && false !== strpos( $sql, 'SET label = ' );
					if ( $is_audit && ( 'audit' === $fp || ( 'post_audit' === $fp && $updated ) ) ) {
						return 'fail';
					}
					if ( $is_cas ) {
						$updated = true;
						if ( 'cas' === $fp ) {
							return array( 'bump', $id ); // A concurrent edit wins first.
						}
					}
					return null;
				}
			);
			$new = array( 'label' => $c[1]['label'] ?? 'agent', 'scopes' => $c[1]['scopes'], 'expires_at' => $c[1]['expires_at'] );
			$res = Kapp_MCP_Grants_Store::edit( $id, 1, 3, $new, 1, $now );
			$A->fault( null );
			$after   = b1_typed( $A, $id );
			$changed = array( $after['scopes'], $after['label'], $after['expires_at'] ) !== array( $before['scopes'], $before['label'], $before['expires_at'] );
			$events  = $A->events( $id );
			list( $mafter, $maud ) = kapp_b_edit_sequence( $c[0], $c[1], $fp );
			$mchanged = $mafter !== $c[0];
			$tag      = "E-6 '$label' fault '$fp'";
			b1_check( "$tag: row change == model", $changed === $mchanged );
			b1_check( "$tag: edit_intent written iff model", in_array( 'edit_intent', $events, true ) === in_array( 'edit_intent', $maud, true ) );
			b1_check( "$tag: edit_aborted written iff model", in_array( 'edit_aborted', $events, true ) === in_array( 'edit_aborted?', $maud, true ) );
			$post = array_values( array_intersect( $events, array( 'scopes_narrowed', 'expiry_changed', 'label_changed' ) ) );
			b1_check( "$tag: post-update audit iff model", ( 1 === count( $post ) ) === in_array( 'edit', $maud, true ) && count( $post ) <= 1 );
			if ( $c[2] ) {
				b1_check( "$tag: never changes the row without an audit row (CX-R1-3)", ! $changed || in_array( 'edit_intent', $events, true ) );
				if ( 'audit' === $fp ) {
					b1_check( "$tag: refused (no UPDATE), status audit_failed", ! $changed && 'audit_failed' === $res['status'] && $before === $after );
				}
				if ( in_array( 'edit_intent', $events, true ) ) {
					b1_check( "$tag: intent precedes any other event", 'edit_intent' === $events[0] );
				}
			} else {
				b1_check( "$tag: audit never precedes (R1 order)", ! in_array( 'edit_intent', $events, true ) );
			}
			if ( 'cas' === $fp ) {
				b1_check( "$tag: concurrent version wins, status stale", 'stale' === $res['status'] && $before['row_version'] + 1 === $after['row_version'] );
			}
		}
	}
	// Model 'unknown new scopes': the real store is stricter and refuses unknown scopes outright.
	$A->reset();
	$id  = $A->seed( b1_row( $now, $act ) );
	$res = Kapp_MCP_Grants_Store::edit( $id, 1, 3, array( 'label' => 'agent', 'scopes' => 'x', 'expires_at' => $now + 1000 ), 1, $now );
	b1_check( 'unknown new scopes: widening per model and refused as bad_input with no write', kapp_b_edit_is_widening( $act, array( 'expires_at' => $now + 1000, 'scopes' => 'x' ) ) && 'bad_input' === $res['status'] && array() === $A->events( $id ) && 3 === b1_typed( $A, $id )['row_version'] );
	// Audit-less inert row (crash between create steps 2 and 3): activation needs its audit row.
	$A->reset();
	$id = $A->seed( b1_row( $now, $inert ) );
	$A->fault(
		function ( $sql ) {
			return false !== strpos( $sql, 'kapp_mcp_connection_audit (' ) ? 'fail' : null;
		}
	);
	$res = Kapp_MCP_Grants_Store::edit( $id, 1, 3, array( 'label' => 'agent', 'scopes' => 'read:content,read:site', 'expires_at' => $now + 1000 ), 1, $now );
	$A->fault( null );
	b1_check( 'audit-less inert row stays inert when the activation audit fails', 'audit_failed' === $res['status'] && $now - 100 === b1_typed( $A, $id )['expires_at'] && array() === $A->events( $id ) );
	$res = Kapp_MCP_Grants_Store::edit( $id, 1, 3, array( 'label' => 'agent', 'scopes' => 'read:content,read:site', 'expires_at' => $now + 1000 ), 1, $now );
	b1_check( 'with a working audit table the same activation succeeds, intent first', 'updated' === $res['status'] && true === $res['widening'] && array( 'edit_intent' ) === $A->events( $id ) && $now + 1000 === b1_typed( $A, $id )['expires_at'] );
	// Other edit outcomes.
	$A->reset();
	$id = $A->seed( b1_row( $now, $act ) );
	b1_check( 'stale narrowing form refused before any write', 'stale' === Kapp_MCP_Grants_Store::edit( $id, 1, 2, array( 'label' => 'agent', 'scopes' => 'read:site', 'expires_at' => $now + 1000 ), 1, $now )['status'] && array() === $A->events( $id ) );
	b1_check( 'stale widening form refused before any write (no intent row)', 'stale' === Kapp_MCP_Grants_Store::edit( $id, 1, 2, array( 'label' => 'agent', 'scopes' => KAPP_B_LEGACY, 'expires_at' => $now + 2000 ), 1, $now )['status'] && array() === $A->events( $id ) );
	b1_check( 'future version refused', 'stale' === Kapp_MCP_Grants_Store::edit( $id, 1, 4, array( 'label' => 'agent', 'scopes' => 'read:site', 'expires_at' => $now + 1000 ), 1, $now )['status'] && 3 === b1_typed( $A, $id )['row_version'] );
	b1_check( 'unchanged edit writes nothing', 'unchanged' === Kapp_MCP_Grants_Store::edit( $id, 1, 3, array( 'label' => 'agent', 'scopes' => 'read:content,read:site', 'expires_at' => $now + 1000 ), 1, $now )['status'] && 3 === b1_typed( $A, $id )['row_version'] );
	b1_check( 'expiry before created_at refused', 'bad_input' === Kapp_MCP_Grants_Store::edit( $id, 1, 3, array( 'label' => 'agent', 'scopes' => 'read:site', 'expires_at' => $now - 101 ), 1, $now )['status'] );
	b1_check( 'edit on another blog: not_found', 'not_found' === Kapp_MCP_Grants_Store::edit( $id, 2, 3, array( 'label' => 'agent', 'scopes' => 'read:site', 'expires_at' => $now + 1000 ), 1, $now )['status'] );
	foreach ( array( 'empty label' => array( 'label' => ' ' ), 'long label' => array( 'label' => str_repeat( 'x', 101 ) ), 'non-canonical scopes' => array( 'scopes' => 'read:site,read:content' ), 'string expiry' => array( 'expires_at' => '1.5' ) ) as $l => $o ) {
		b1_check( "edit bad input: $l", 'bad_input' === Kapp_MCP_Grants_Store::edit( $id, 1, 3, $o + array( 'label' => 'agent', 'scopes' => 'read:site', 'expires_at' => $now + 1000 ), 1, $now )['status'] );
	}
	Kapp_MCP_Grants_Store::revoke( $id, 1, 1, 'admin', $now );
	b1_check( 'edit on a revoked row refused', 'revoked' === Kapp_MCP_Grants_Store::edit( $id, 1, 4, array( 'label' => 'agent', 'scopes' => 'read:content,read:site', 'expires_at' => $now + 5000 ), 1, $now )['status'] && null !== b1_typed( $A, $id )['revoked_at'] && $now + 1000 === b1_typed( $A, $id )['expires_at'] );
	$events = $A->events( $id );
	b1_check( 'refused and unchanged edits leave no audit row; the revoke does', array( 'revoked' ) === $events );
}

/* ---------- Revoke, last_seen, insert/find/bounds, audit, export ---------- */
function b1_vec_store( $A, $now ) {
	$A->reset();
	$id = $A->seed( b1_row( $now ) );
	b1_check( 'last_seen first write', 'written' === Kapp_MCP_Grants_Store::touch_last_seen( $id, 1, $now ) );
	b1_check( 'last_seen throttled at +899', 'skipped' === Kapp_MCP_Grants_Store::touch_last_seen( $id, 1, $now + 899 ) );
	b1_check( 'last_seen writes at +900', 'written' === Kapp_MCP_Grants_Store::touch_last_seen( $id, 1, $now + 900 ) );
	b1_check( 'last_seen does not bump row_version', 2 === b1_typed( $A, $id )['row_version'] );
	b1_check( 'last_seen on another blog: skipped', 'skipped' === Kapp_MCP_Grants_Store::touch_last_seen( $id, 2, $now + 5000 ) );
	$r = Kapp_MCP_Grants_Store::revoke( $id, 1, 1, 'admin', $now + 1000 );
	b1_check( 'revoke applies and audits', 'revoked' === $r['status'] && true === $r['audit'] && array( 'revoked' ) === $A->events( $id ) );
	$frozen = $A->raw( $id );
	b1_check( 'last_seen never writes a revoked row', 'skipped' === Kapp_MCP_Grants_Store::touch_last_seen( $id, 1, $now + 99999 ) && $A->raw( $id ) === $frozen );
	b1_check( 'second revoke is a no-op and keeps the first revoke', 'not_applied' === Kapp_MCP_Grants_Store::revoke( $id, 1, 2, 'user_deleted', $now + 2000 )['status'] && $A->raw( $id ) === $frozen );
	b1_check( 'revoke stores reason, actor and time once', (string) ( $now + 1000 ) === $frozen['revoked_at'] && '1' === (string) $frozen['revoked_by'] && 'admin' === $frozen['revoke_reason'] );
	$id2 = $A->seed( b1_row( $now ) );
	$A->fault(
		function ( $sql ) {
			return false !== strpos( $sql, 'kapp_mcp_connection_audit (' ) ? 'fail' : null;
		}
	);
	$r = Kapp_MCP_Grants_Store::revoke( $id2, 1, 0, 'credential_deleted', $now );
	$A->fault( null );
	b1_check( 'revoke never depends on the audit (automatic actor 0)', 'revoked' === $r['status'] && false === $r['audit'] && null !== b1_typed( $A, $id2 )['revoked_at'] );
	b1_check( 'stale revoke (no version precondition) still revokes', 'revoked' === Kapp_MCP_Grants_Store::revoke( $A->seed( b1_row( $now, array( 'row_version' => 9 ) ) ), 1, 1, 'admin', $now )['status'] );
	foreach ( array( 'unknown reason' => array( 1, 1, 1, 'other' ), 'empty reason' => array( 1, 1, 1, '' ), 'bad id' => array( 0, 1, 1, 'admin' ), 'negative actor' => array( 1, 1, -1, 'admin' ) ) as $l => $a ) {
		b1_check( "revoke bad input: $l", 'bad_input' === Kapp_MCP_Grants_Store::revoke( $a[0], $a[1], $a[2], $a[3], $now )['status'] );
	}
	// insert_inert, find, unique key incl. revoked/inert, bounds.
	$A->reset();
	$uuid = b1_uuid();
	$in   = array( 'blog_id' => 1, 'user_id' => 7, 'uuid' => $uuid, 'label' => 'Claude laptop', 'scopes' => 'read:content', 'created_by' => 1, 'now' => $now );
	$ins  = Kapp_MCP_Grants_Store::insert_inert( $in );
	b1_check( 'insert inert', 'inserted' === $ins['status'] && $ins['id'] > 0 );
	$f = Kapp_MCP_Grants_Store::find( 1, $uuid );
	b1_check( 'find returns the typed inert row', 'found' === $f['status'] && $now === $f['row']['expires_at'] && $now === $f['row']['created_at'] && 1 === $f['row']['row_version'] && 1 === $f['row']['scope_version'] && null === $f['row']['revoked_at'] && $ins['id'] === $f['row']['id'] );
	b1_check( 'duplicate (blog, uuid) refused while inert', 'duplicate' === Kapp_MCP_Grants_Store::insert_inert( $in )['status'] );
	Kapp_MCP_Grants_Store::revoke( $ins['id'], 1, 1, 'admin', $now );
	b1_check( 'duplicate (blog, uuid) refused after revoke (UUID never rebound)', 'duplicate' === Kapp_MCP_Grants_Store::insert_inert( $in )['status'] );
	b1_check( 'same uuid on another blog is a separate row', 'inserted' === Kapp_MCP_Grants_Store::insert_inert( array( 'blog_id' => 2 ) + $in )['status'] );
	b1_check( 'find none', 'none' === Kapp_MCP_Grants_Store::find( 1, b1_uuid() )['status'] );
	b1_check( 'find bad input (uppercase uuid, blog 0)', 'bad_input' === Kapp_MCP_Grants_Store::find( 1, strtoupper( $uuid ) )['status'] && 'bad_input' === Kapp_MCP_Grants_Store::find( 0, $uuid )['status'] );
	$bad_uuid = b1_uuid();
	$A->seed( b1_row( $now, array( 'app_password_uuid' => $bad_uuid, 'scopes' => 'read:site,read:content' ) ) );
	b1_check( 'find a corrupt row: invalid (connection_invalid)', 'invalid' === Kapp_MCP_Grants_Store::find( 1, $bad_uuid )['status'] );
	$bad = array(
		'uppercase uuid'      => array( 'uuid' => strtoupper( b1_uuid() ) ),
		'empty label'         => array( 'label' => '   ' ),
		'label 101 bytes'     => array( 'label' => str_repeat( 'é', 50 ) . 'x' ),
		'label control char'  => array( 'label' => "a\nb" ),
		'label invalid utf-8' => array( 'label' => "a\xffb" ),
		'non-canonical scope' => array( 'scopes' => 'read:site,read:content' ),
		'legacy combined'     => array( 'scopes' => 'admin:legacy-full,read:site' ),
		'user 0'              => array( 'user_id' => 0 ),
		'string user'         => array( 'user_id' => '07' ),
		'created_by 0'        => array( 'created_by' => 0 ),
	);
	foreach ( $bad as $l => $o ) {
		b1_check( "insert bad input: $l", 'bad_input' === Kapp_MCP_Grants_Store::insert_inert( array_merge( $in, array( 'uuid' => b1_uuid() ), $o ) )['status'] );
	}
	b1_check( 'label of exactly 100 bytes accepted', 'inserted' === Kapp_MCP_Grants_Store::insert_inert( array_merge( $in, array( 'uuid' => b1_uuid(), 'label' => str_repeat( 'é', 50 ) ) ) )['status'] );
	$A->reset();
	$ids = array();
	for ( $i = 0; $i < 20; $i++ ) {
		$ids[] = $A->seed( b1_row( $now, array( 'user_id' => 9 ) ) );
	}
	b1_check( 'per (blog, user) soft bound 20', 'limit' === Kapp_MCP_Grants_Store::insert_inert( array( 'user_id' => 9, 'uuid' => b1_uuid() ) + $in )['status'] );
	b1_check( 'the bound never blocks a revoke', 'revoked' === Kapp_MCP_Grants_Store::revoke( $ids[0], 1, 1, 'admin', $now )['status'] );
	b1_check( 'revoked rows do not count toward the bound', 'inserted' === Kapp_MCP_Grants_Store::insert_inert( array( 'user_id' => 9, 'uuid' => b1_uuid() ) + $in )['status'] );
	b1_check( 'bound reached again', 'limit' === Kapp_MCP_Grants_Store::insert_inert( array( 'user_id' => 9, 'uuid' => b1_uuid() ) + $in )['status'] );
	b1_check( 'other user on the same blog unaffected', 'inserted' === Kapp_MCP_Grants_Store::insert_inert( array( 'user_id' => 10, 'uuid' => b1_uuid() ) + $in )['status'] );
	$A->reset();
	for ( $i = 0; $i < 200; $i++ ) {
		$A->seed( b1_row( $now, array( 'blog_id' => 3, 'user_id' => 100 + $i ) ) );
	}
	b1_check( 'per blog soft bound 200', 'limit' === Kapp_MCP_Grants_Store::insert_inert( array( 'blog_id' => 3, 'user_id' => 99, 'uuid' => b1_uuid() ) + $in )['status'] );
	b1_check( 'other blog unaffected', 'inserted' === Kapp_MCP_Grants_Store::insert_inert( array( 'blog_id' => 4, 'user_id' => 99, 'uuid' => b1_uuid() ) + $in )['status'] );
	// Audit insert and export.
	$A->reset();
	foreach ( array( array( 5, 1, 'created' ), array( 5, 1, 'activated' ), array( 6, 2, 'created' ), array( 5, 1, 'revoked' ) ) as $i => $a ) {
		b1_check( "audit insert $i", Kapp_MCP_Grants_Store::insert_audit( $a[0], $a[1], 1, $a[2], 's=read:site;e=' . ( $now + $i ), $now + $i ) );
	}
	foreach ( array( 'unknown event' => array( 5, 1, 1, 'deleted', '' ), 'detail with space' => array( 5, 1, 1, 'created', 'a b' ), 'detail uppercase' => array( 5, 1, 1, 'created', 'S=x' ), 'detail 256' => array( 5, 1, 1, 'created', str_repeat( 'a', 256 ) ), 'connection 0' => array( 0, 1, 1, 'created', '' ), 'negative actor' => array( 5, 1, -1, 'created', '' ) ) as $l => $a ) {
		b1_check( "audit insert refused: $l", false === Kapp_MCP_Grants_Store::insert_audit( $a[0], $a[1], $a[2], $a[3], $a[4], $now ) );
	}
	$p1 = Kapp_MCP_Grants_Store::export_audit( 1, 0, 2 );
	b1_check( 'export page 1 (blog 1, ordered, typed)', 'ok' === $p1['status'] && 2 === count( $p1['rows'] ) && 'created' === $p1['rows'][0]['event'] && 'activated' === $p1['rows'][1]['event'] && is_int( $p1['rows'][0]['at'] ) );
	$p2 = Kapp_MCP_Grants_Store::export_audit( 1, $p1['rows'][1]['id'], 2 );
	b1_check( 'export page 2 continues after the last id, blog 2 excluded', 'ok' === $p2['status'] && 1 === count( $p2['rows'] ) && 'revoked' === $p2['rows'][0]['event'] );
	b1_check( 'export blog 2', 1 === count( Kapp_MCP_Grants_Store::export_audit( 2 )['rows'] ) );
	foreach ( array( array( 0, 0, 1 ), array( 1, -1, 1 ), array( 1, 0, 0 ), array( 1, 0, 1001 ), array( 1, '1.0', 5 ) ) as $a ) {
		b1_check( 'export bad input ' . json_encode( $a ), 'bad_input' === Kapp_MCP_Grants_Store::export_audit( $a[0], $a[1], $a[2] )['status'] );
	}
}
