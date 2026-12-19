<?php
/**
 * Grants-store unit fake: a statement-level emulator of the exact SQL the store
 * issues, with $wpdb's result contract (query() return, last_error,
 * last_result, insert_id). Fake-WP only: real semantics (conditional UPDATE
 * atomicity, collation, dbDelta) are proven on MariaDB in
 * tests/integration/kapp-011-b1/. Unknown SQL is a syntax error, so any
 * statement the emulator does not model fails loudly.
 */

class B1_Die extends Exception {}

/* ---- WordPress stubs used by the store ---- */
$GLOBALS['b1_calls']   = array();
$GLOBALS['b1_options'] = array();
$GLOBALS['b1_hooks']   = array();
function b1_count_call( $fn ) {
	$GLOBALS['b1_calls'][ $fn ] = ( $GLOBALS['b1_calls'][ $fn ] ?? 0 ) + 1;
}
function add_action( $hook, $cb, $prio = 10, $args = 1 ) {
	$GLOBALS['b1_hooks'][] = array( 'action', $hook, $cb );
}
function register_activation_hook( $file, $cb ) {
	$GLOBALS['b1_hooks'][] = array( 'activation', $file, $cb );
}
function wp_doing_ajax() {
	return ! empty( $GLOBALS['b1_ajax'] );
}
function current_user_can( $cap ) {
	b1_count_call( 'current_user_can' );
	return 'activate_plugins' === $cap && ! empty( $GLOBALS['b1_can_activate'] );
}
function get_site_option( $name, $default = false ) {
	b1_count_call( 'get_site_option' );
	return array_key_exists( $name, $GLOBALS['b1_options'] ) ? $GLOBALS['b1_options'][ $name ] : $default;
}
function update_site_option( $name, $value ) {
	b1_count_call( 'update_site_option' );
	$GLOBALS['b1_options'][ $name ] = $value;
	return true;
}
function is_multisite() { return !empty($GLOBALS['b1_unsupported_multisite']); }
function delete_site_option( $name ) {
	b1_count_call( 'delete_site_option' );
	if ( ! empty( $GLOBALS['b1_refuse_schema_delete'] ) ) { return false; }
	unset( $GLOBALS['b1_options'][ $name ] );
	return true;
}
function get_option( $name, $default = false ) {
	b1_count_call( 'get_option' );
	return array_key_exists( $name, $GLOBALS['b1_options'] ) ? $GLOBALS['b1_options'][$name] : $default;
}
// v0.2: uninstall.php also purges the site's snapshots/audit table and the
// v0.2 policy options (Kapp_MCP_Audit::purge_site). This grants emulator
// has no snapshot records; cleanup failure cases have a dedicated suite.
function delete_option( $name ) {
	b1_count_call( 'delete_option' );
	unset( $GLOBALS['b1_options'][ $name ] );
	return true;
}
function wp_die( $message = '', $title = '', $args = array() ) {
	b1_count_call( 'wp_die' );
	throw new B1_Die( (string) $message );
}
function dbDelta( $queries ) { // phpcs:ignore
	b1_count_call( 'dbDelta' );
	$GLOBALS['b1_dbdelta'][] = $queries;
	foreach ( (array) $queries as $q ) {
		if ( preg_match( '/^CREATE TABLE (\S+) \(/', $q, $m ) && ! isset( $GLOBALS['wpdb']->tables[ $m[1] ] ) ) {
			$GLOBALS['wpdb']->tables[ $m[1] ] = array();
		}
	}
	return array();
}
// Sentinels: any of these reached from a classification is a failure.
foreach ( array( 'get_network_option', 'get_user_meta', 'get_metadata', 'wp_cache_get', 'wp_cache_get_multiple', 'wp_cache_set', 'wp_cache_add', 'wp_cache_delete', 'get_transient', 'get_site_transient', 'apply_filters', 'do_action' ) as $b1_fn ) {
	eval( 'function ' . $b1_fn . '() { b1_count_call( ' . var_export( $b1_fn, true ) . ' ); return false; }' ); // phpcs:ignore
}

/* ---- the emulator ---- */
class B1_Fake_DB {
	public $base_prefix   = 'wp_';
	public $prefix        = 'wp_';
	public $posts         = 'wp_posts';
	public $postmeta      = 'wp_postmeta';
	public $options       = 'wp_options';
	public $last_error    = '';
	public $last_result   = array();
	public $insert_id     = 0;
	public $rows_affected = 0;
	public $num_rows      = 0;
	public $ready         = true;
	public $suppress      = false;
	public $tables        = array();
	public $auto          = array();
	public $log           = array();
	/** Fault hook: callable( $sql, $db ) => null (run) | 'fail' | 'empty' | array( 'r', 'last_error', 'rows' ). */
	public $fault         = null;
	/** Column overrides for SHOW COLUMNS (schema corruption tests). */
	public $columns_override = null;

	public function __construct() {
		$this->tables = array( 'wp_kapp_mcp_connections' => array(), 'wp_kapp_mcp_connection_audit' => array() );
	}
	public function suppress_errors( $s = true ) {
		$p              = $this->suppress;
		$this->suppress = (bool) $s;
		return $p;
	}
	public function get_charset_collate() {
		return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci';
	}
	public function esc_like( $t ) {
		return addcslashes( $t, '_%\\' );
	}
	private function esc( $v ) {
		return str_replace( array( '\\', "'" ), array( '\\\\', "\\'" ), (string) $v );
	}
	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		$i   = 0;
		$out = preg_replace_callback(
			'/%[dsi]/',
			function ( $m ) use ( &$i, $args ) {
				$v = $args[ $i++ ] ?? null;
				if ( '%i' === $m[0] ) { return '`' . str_replace( '`', '``', (string) $v ) . '`'; }
				return '%d' === $m[0] ? (string) (int) $v : "'" . $this->esc( $v ) . "'";
			},
			$query
		);
		return $i === count( $args ) ? $out : null;
	}
	public function query( $sql ) {
		if ( ! $this->ready ) {
			return false;
		}
		if ( ! $sql ) {
			return false;
		}
		$this->last_error    = '';
		$this->last_result   = array();
		$this->rows_affected = 0;
		$this->num_rows      = 0;
		$this->log[]         = $sql;
		if ( $this->fault ) {
			$o = call_user_func( $this->fault, $sql, $this );
			if ( 'fail' === $o ) {
				$this->last_error = 'You have an error in your SQL syntax (injected fault)';
				return false;
			}
			if ( 'empty' === $o ) {
				return false; // wpdb returns false for an empty filtered query, last_error untouched.
			}
			if ( is_array( $o ) ) {
				$this->last_error  = $o['last_error'];
				$this->last_result = $o['rows'];
				return $o['r'];
			}
		}
		return $this->exec( $sql );
	}
	private function err( $msg ) {
		$this->last_error = $msg;
		return false;
	}
	private function select( array $rows ) {
		$this->last_result = array_map(
			function ( $r ) {
				return (object) $r;
			},
			array_values( $rows )
		);
		$this->num_rows    = count( $rows );
		return $this->num_rows;
	}
	private function table( $name ) {
		return array_key_exists( $name, $this->tables );
	}
	private function missing( $name ) {
		return $this->err( "Table 'wordpress.$name' doesn't exist" );
	}
	private function unq( $s ) {
		return stripcslashes( $s );
	}
	/** Parse a VALUES list of ints, quoted strings and NULL. */
	private function values( $list ) {
		preg_match_all( "/\s*('((?:[^'\\\\]|\\\\.)*)'|-?\d+|NULL)\s*(,|$)/", $list, $m, PREG_SET_ORDER );
		$out = array();
		foreach ( $m as $v ) {
			if ( 'NULL' === $v[1] ) {
				$out[] = null;
			} elseif ( "'" === $v[1][0] ) {
				$out[] = $this->unq( $v[2] );
			} else {
				$out[] = (string) (int) $v[1];
			}
		}
		return $out;
	}
	private function exec( $sql ) {
		if ( 0 === strpos( $sql, 'SELECT m.meta_id AS ID FROM wp_postmeta' ) ) { return $this->select( array() ); }
		if ( preg_match( "/^SELECT option_name FROM wp_options WHERE option_name = '([^']+)' LIMIT 1$/", $sql, $m ) ) { return $this->select( array_key_exists( $m[1], $GLOBALS['b1_options'] ) ? array( array( 'option_name' => $m[1] ) ) : array() ); }
		if ( "SELECT ID FROM wp_posts WHERE post_type = 'kapp_mcp_snapshot' LIMIT 200" === $sql ) { return $this->select( array() ); }
		if ( 0 === strpos( $sql, 'DELETE FROM wp_options WHERE option_name LIKE ' ) ) { return 0; }
		if ( 'DROP TABLE IF EXISTS `wp_kapp_mcp_audit`' === $sql ) { unset( $this->tables['wp_kapp_mcp_audit'] ); return true; }
		$q  = "'((?:[^'\\\\]|\\\\.)*)'";
		$cn = 'wp_kapp_mcp_connections';
		if ( preg_match( "/^SELECT 1 FROM (\S+) WHERE user_id = (\d+) AND app_password_uuid = $q LIMIT 1$/", $sql, $m ) ) {
			if ( ! $this->table( $m[1] ) ) {
				return $this->missing( $m[1] );
			}
			$hit = array();
			foreach ( $this->tables[ $m[1] ] as $r ) {
				if ( $r['user_id'] === $m[2] && 0 === strcasecmp( $r['app_password_uuid'], $this->unq( $m[3] ) ) ) {
					$hit[] = array( '1' => '1' );
					break;
				}
			}
			return $this->select( $hit );
		}
		if ( preg_match( "/^SHOW TABLES LIKE $q$/", $sql, $m ) ) {
			$want = str_replace( array( '\\_', '\\%', '\\\\' ), array( '_', '%', '\\' ), $this->unq( $m[1] ) );
			$hit  = array();
			foreach ( array_keys( $this->tables ) as $t ) {
				if ( 0 === strcasecmp( $t, $want ) ) {
					$hit[] = array( 'Tables_in_wordpress (' . $want . ')' => $t );
				}
			}
			return $this->select( $hit );
		}
		if ( preg_match( '/^SELECT 1 FROM (\S+) LIMIT 1$/', $sql, $m ) ) {
			if ( ! $this->table( $m[1] ) ) {
				return $this->missing( $m[1] );
			}
			return $this->select( $this->tables[ $m[1] ] ? array( array( '1' => '1' ) ) : array() );
		}
		if ( preg_match( "/^SELECT id, blog_id, user_id, app_password_uuid, label, scopes, scope_version, row_version, created_by, created_at, expires_at, last_seen_at, revoked_at, revoked_by, revoke_reason FROM (\S+) WHERE (?:blog_id = (\d+) AND app_password_uuid = $q|id = (\d+) AND blog_id = (\d+)) LIMIT 2$/", $sql, $m ) ) {
			if ( ! $this->table( $m[1] ) ) {
				return $this->missing( $m[1] );
			}
			$hit = array();
			foreach ( $this->tables[ $m[1] ] as $r ) {
				$ok = ( isset( $m[5] ) && '' !== $m[4] ) ? ( $r['id'] === $m[4] && $r['blog_id'] === $m[5] ) : ( $r['blog_id'] === $m[2] && 0 === strcasecmp( $r['app_password_uuid'], $this->unq( $m[3] ) ) );
				if ( $ok ) {
					$hit[] = $r;
				}
			}
			return $this->select( array_slice( $hit, 0, 2 ) );
		}
		if ( preg_match( '/^SELECT COUNT\(\*\) AS n FROM (\S+) WHERE blog_id = (\d+)(?: AND user_id = (\d+))? AND revoked_at IS NULL$/', $sql, $m ) ) {
			if ( ! $this->table( $m[1] ) ) {
				return $this->missing( $m[1] );
			}
			$n = 0;
			foreach ( $this->tables[ $m[1] ] as $r ) {
				$n += ( $r['blog_id'] === $m[2] && ( empty( $m[3] ) || $r['user_id'] === $m[3] ) && null === $r['revoked_at'] ) ? 1 : 0;
			}
			return $this->select( array( array( 'n' => (string) $n ) ) );
		}
		if ( preg_match( '/^INSERT INTO (\S+) \(([a-z_, ]+)\) VALUES \((.*)\)$/', $sql, $m ) ) {
			if ( ! $this->table( $m[1] ) ) {
				return $this->missing( $m[1] );
			}
			$cols = array_map( 'trim', explode( ',', $m[2] ) );
			$vals = $this->values( $m[3] );
			if ( count( $cols ) !== count( $vals ) ) {
				return $this->err( 'Column count does not match value count' );
			}
			$row = array_combine( $cols, $vals );
			if ( $m[1] === $cn ) {
				$row += array( 'last_seen_at' => null, 'revoked_at' => null, 'revoked_by' => null, 'revoke_reason' => null, 'row_version' => '1' );
				if ( strlen( $row['label'] ) > 100 ) {
					return $this->err( "Data too long for column 'label'" );
				}
				foreach ( $this->tables[ $cn ] as $r ) {
					if ( $r['blog_id'] === $row['blog_id'] && 0 === strcasecmp( $r['app_password_uuid'], $row['app_password_uuid'] ) ) {
						return $this->err( "Duplicate entry '{$row['blog_id']}-{$row['app_password_uuid']}' for key 'blog_uuid'" );
					}
				}
			}
			$this->auto[ $m[1] ] = ( $this->auto[ $m[1] ] ?? 0 ) + 1;
			$row['id']           = (string) $this->auto[ $m[1] ];
			$this->tables[ $m[1] ][ $row['id'] ] = $row;
			$this->insert_id     = (int) $row['id'];
			return $this->rows_affected = 1;
		}
		$upd = array(
			'activate' => '/^UPDATE (\S+) SET expires_at = (\d+), row_version = row_version \+ 1 WHERE id = (\d+) AND blog_id = (\d+) AND revoked_at IS NULL AND expires_at = created_at AND row_version = 1 AND created_at < (\d+)$/',
			'edit'     => "/^UPDATE (\S+) SET label = $q, scopes = $q, expires_at = (\d+), row_version = row_version \+ 1 WHERE id = (\d+) AND blog_id = (\d+) AND revoked_at IS NULL AND row_version = (\d+)$/",
			'revoke'   => "/^UPDATE (\S+) SET revoked_at = (\d+), revoked_by = (\d+), revoke_reason = $q, row_version = row_version \+ 1 WHERE id = (\d+) AND blog_id = (\d+) AND revoked_at IS NULL$/",
			'seen'     => '/^UPDATE (\S+) SET last_seen_at = (\d+) WHERE id = (\d+) AND blog_id = (\d+) AND revoked_at IS NULL AND \(last_seen_at IS NULL OR last_seen_at <= (-?\d+)\)$/',
		);
		foreach ( $upd as $kind => $re ) {
			if ( ! preg_match( $re, $sql, $m ) ) {
				continue;
			}
			if ( ! $this->table( $m[1] ) ) {
				return $this->missing( $m[1] );
			}
			$t = &$this->tables[ $m[1] ];
			$n = 0;
			foreach ( $t as $id => $r ) {
				if ( 'activate' === $kind && $r['id'] === $m[3] && $r['blog_id'] === $m[4] && null === $r['revoked_at'] && $r['expires_at'] === $r['created_at'] && '1' === $r['row_version'] && (int) $r['created_at'] < (int) $m[5] ) {
					$t[ $id ]['expires_at']  = $m[2];
					$t[ $id ]['row_version'] = (string) ( (int) $r['row_version'] + 1 );
					$n++;
				} elseif ( 'edit' === $kind && $r['id'] === $m[5] && $r['blog_id'] === $m[6] && null === $r['revoked_at'] && $r['row_version'] === $m[7] ) {
					$t[ $id ]['label']       = $this->unq( $m[2] );
					$t[ $id ]['scopes']      = $this->unq( $m[3] );
					$t[ $id ]['expires_at']  = $m[4];
					$t[ $id ]['row_version'] = (string) ( (int) $r['row_version'] + 1 );
					$n++;
				} elseif ( 'revoke' === $kind && $r['id'] === $m[5] && $r['blog_id'] === $m[6] && null === $r['revoked_at'] ) {
					$t[ $id ]['revoked_at']    = $m[2];
					$t[ $id ]['revoked_by']    = $m[3];
					$t[ $id ]['revoke_reason'] = $this->unq( $m[4] );
					$t[ $id ]['row_version']   = (string) ( (int) $r['row_version'] + 1 );
					$n++;
				} elseif ( 'seen' === $kind && $r['id'] === $m[3] && $r['blog_id'] === $m[4] && null === $r['revoked_at'] && ( null === $r['last_seen_at'] || (int) $r['last_seen_at'] <= (int) $m[5] ) ) {
					if ( $r['last_seen_at'] !== $m[2] ) {
						$t[ $id ]['last_seen_at'] = $m[2];
						$n++;
					}
				}
			}
			unset( $t );
			return $this->rows_affected = $n;
		}
		if ( preg_match( '/^SELECT id, connection_id, blog_id, actor_user_id, event, detail, at FROM (\S+) WHERE blog_id = (\d+) AND id > (\d+) ORDER BY id ASC LIMIT (\d+)$/', $sql, $m ) ) {
			if ( ! $this->table( $m[1] ) ) {
				return $this->missing( $m[1] );
			}
			$hit = array();
			foreach ( $this->tables[ $m[1] ] as $r ) {
				if ( $r['blog_id'] === $m[2] && (int) $r['id'] > (int) $m[3] ) {
					$hit[ (int) $r['id'] ] = array_intersect_key( $r, array_flip( array( 'id', 'connection_id', 'blog_id', 'actor_user_id', 'event', 'detail', 'at' ) ) );
				}
			}
			ksort( $hit );
			return $this->select( array_slice( $hit, 0, (int) $m[4] ) );
		}
		if ( preg_match( '/^SHOW (COLUMNS|INDEX) FROM (\S+)$/', $sql, $m ) ) {
			if ( ! $this->table( $m[2] ) ) {
				return $this->missing( $m[2] );
			}
			$which = $m[2] === $cn ? 'connections' : 'audit';
			$want  = Kapp_MCP_Grants_Store::expected_schema()[ $which ];
			$rows  = array();
			if ( 'COLUMNS' === $m[1] ) {
				$cols = $this->columns_override[ $which ] ?? $want['columns'];
				foreach ( $cols as $f => $d ) {
					$rows[] = array( 'Field' => $f, 'Type' => $d[0], 'Null' => $d[1] ? 'YES' : 'NO', 'Key' => '', 'Default' => null, 'Extra' => '' );
				}
			} else {
				foreach ( $want['keys'] as $k => $d ) {
					foreach ( $d[1] as $i => $c ) {
						$rows[] = array( 'Table' => $m[2], 'Non_unique' => $d[0] ? '0' : '1', 'Key_name' => $k, 'Seq_in_index' => (string) ( $i + 1 ), 'Column_name' => $c );
					}
				}
			}
			return $this->select( $rows );
		}
		if ( preg_match( '/^DROP TABLE IF EXISTS (\S+)$/', $sql, $m ) ) {
			unset( $this->tables[ $m[1] ] );
			return true;
		}
		return $this->err( 'You have an error in your SQL syntax near: ' . substr( $sql, 0, 40 ) );
	}
}
