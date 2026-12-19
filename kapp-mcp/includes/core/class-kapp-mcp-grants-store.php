<?php
/**
 * Per-connection grants storage. Inert: nothing here is wired to a request path.
 *
 * Storage rules:
 * - Every security-relevant read goes through db_read() (the `kapp_db_read`
 *   primitive): a direct, uncached $wpdb->query() whose result is accepted only
 *   when it is a non-negative integer, last_error is the empty string and
 *   last_result holds exactly that many rows. Anything else is a failed read and
 *   is never interpreted as "no rows".
 * - No option, network option, user meta or object-cache read takes part in a
 *   storage classification. The version option serves dbDelta upgrades only.
 * - Authorization columns change only through conditional single-statement
 *   UPDATEs: activate (inert rows only), compare-and-set edit on row_version,
 *   revoke (no version precondition, irreversible). last_seen never touches
 *   authorization columns and never writes a revoked row.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 *
 * @package Kapp_MCP
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- E-1 contract: direct uncached reads/writes are mandatory; caching is forbidden here.

/** Network-wide connection and audit tables. Not wired to requests (B1). */
class Kapp_MCP_Grants_Store {
	/** Installed schema version written to the site option after a verified dbDelta. */
	const DB_VERSION = 1;
	/** Site option (internal name; option tools deny kapp* names). Upgrade bookkeeping only. */
	const OPTION = 'kapp_mcp_grants_db_version';
	/** Connection table suffix (prefixed with $wpdb->base_prefix: network-wide). */
	const TABLE = 'kapp_mcp_connections';
	/** Audit table suffix (prefixed with $wpdb->base_prefix: network-wide). */
	const AUDIT_TABLE = 'kapp_mcp_connection_audit';
	/** Throttle for last_seen: at most one write per 15 minutes. */
	const LAST_SEEN_EVERY = 900;
	/** Label limit in bytes (column varchar(100)). */
	const MAX_LABEL = 100;
	/** Audit detail limit in bytes (column varchar(255)). */
	const MAX_DETAIL = 255;
	/** Create-time soft bound per (blog, user): racy by design, never blocks revoke or audit. */
	const MAX_ACTIVE_PER_USER = 20;
	/** Create-time soft bound per blog. */
	const MAX_ACTIVE_PER_BLOG = 200;
	/** Largest audit export page. */
	const EXPORT_MAX = 1000;
	/** Lowercase UUID, the only stored form. */
	const UUID_RE = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';
	/** UUID shape in any case, accepted by classify() (the column collation matches any case). */
	const UUID_ANY_CASE_RE = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/Di';
	/** Closed revoke reason set. */
	const REVOKE_REASONS = array( 'admin', 'credential_deleted', 'user_deleted', 'user_removed_from_blog', 'site_deleted', 'plugin_deactivated' );
	/** Closed audit event set. */
	const AUDIT_EVENTS = array( 'created', 'activated', 'activation_failed', 'scopes_narrowed', 'scopes_changed', 'label_changed', 'expiry_changed', 'revoked', 'credential_deleted', 'edit_intent', 'edit_aborted' );

	// ------------------------------------------------------------
	// Bootstrap and schema management
	// ------------------------------------------------------------

	/**
	 * Register the activation hook and the admin_init upgrade gate. No request hooks.
	 *
	 * @param string $plugin_file Main plugin file.
	 */
	public static function register( $plugin_file ) {
		if ( function_exists( 'register_activation_hook' ) ) {
			register_activation_hook( $plugin_file, array( __CLASS__, 'activate' ) );
		}
		add_action( 'admin_init', array( __CLASS__, 'admin_init' ) );
	}

	/**
	 * Activation hook: create or upgrade the schema (network-wide tables, so one
	 * run also covers network activation).
	 */
	public static function activate() {
		self::install();
	}

	/**
	 * The admin_init gate: only a user who can activate plugins, never an Ajax
	 * request, and only when the recorded version differs. Anonymous
	 * admin-ajax.php / admin-post.php hits never reach dbDelta.
	 */
	public static function admin_init() {
		if ( wp_doing_ajax() || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		$installed = get_site_option( self::OPTION, '' );
		if ( is_scalar( $installed ) && (string) self::DB_VERSION === (string) $installed ) {
			return;
		}
		self::install();
	}

	/**
	 * Run dbDelta, verify the result with direct reads, then record the version.
	 * The version is written only after verification, so a failed upgrade is
	 * retried on the next admin load.
	 *
	 * @return bool True when the verified schema is installed.
	 */
	public static function install() {
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		dbDelta( self::schema_sql() );
		if ( ! self::schema_ok() ) {
			return false;
		}
		update_site_option( self::OPTION, (string) self::DB_VERSION );
		return true;
	}

	/**
	 * The two CREATE TABLE statements in dbDelta format.
	 *
	 * @return string[]
	 */
	public static function schema_sql() {
		global $wpdb;
		$collate = $wpdb->get_charset_collate();
		$table   = $wpdb->base_prefix . self::TABLE;
		$audit   = $wpdb->base_prefix . self::AUDIT_TABLE;
		return array(
			"CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  blog_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  app_password_uuid char(36) NOT NULL,
  label varchar(100) NOT NULL,
  scopes varchar(255) NOT NULL,
  scope_version smallint(5) unsigned NOT NULL,
  row_version int(10) unsigned NOT NULL DEFAULT 1,
  created_by bigint(20) unsigned NOT NULL,
  created_at bigint(20) unsigned NOT NULL,
  expires_at bigint(20) unsigned NOT NULL,
  last_seen_at bigint(20) unsigned NULL,
  revoked_at bigint(20) unsigned NULL,
  revoked_by bigint(20) unsigned NULL,
  revoke_reason varchar(32) NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY blog_uuid (blog_id,app_password_uuid),
  KEY user_blog (user_id,blog_id),
  KEY user_uuid (user_id,app_password_uuid)
) {$collate};",
			"CREATE TABLE {$audit} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  connection_id bigint(20) unsigned NOT NULL,
  blog_id bigint(20) unsigned NOT NULL,
  actor_user_id bigint(20) unsigned NOT NULL,
  event varchar(32) NOT NULL,
  detail varchar(255) NOT NULL DEFAULT '',
  at bigint(20) unsigned NOT NULL,
  PRIMARY KEY  (id),
  KEY conn (connection_id),
  KEY blog_at (blog_id,at)
) {$collate};",
		);
	}

	/**
	 * Expected columns (name => [type, nullable]) and keys (name => [unique, columns]).
	 *
	 * @return array
	 */
	public static function expected_schema() {
		$big = 'bigint(20) unsigned';
		return array(
			'connections' => array(
				'columns' => array(
					'id'                => array( $big, false ),
					'blog_id'           => array( $big, false ),
					'user_id'           => array( $big, false ),
					'app_password_uuid' => array( 'char(36)', false ),
					'label'             => array( 'varchar(100)', false ),
					'scopes'            => array( 'varchar(255)', false ),
					'scope_version'     => array( 'smallint(5) unsigned', false ),
					'row_version'       => array( 'int(10) unsigned', false ),
					'created_by'        => array( $big, false ),
					'created_at'        => array( $big, false ),
					'expires_at'        => array( $big, false ),
					'last_seen_at'      => array( $big, true ),
					'revoked_at'        => array( $big, true ),
					'revoked_by'        => array( $big, true ),
					'revoke_reason'     => array( 'varchar(32)', true ),
				),
				'keys'    => array(
					'PRIMARY'   => array( true, array( 'id' ) ),
					'blog_uuid' => array( true, array( 'blog_id', 'app_password_uuid' ) ),
					'user_blog' => array( false, array( 'user_id', 'blog_id' ) ),
					'user_uuid' => array( false, array( 'user_id', 'app_password_uuid' ) ),
				),
			),
			'audit'       => array(
				'columns' => array(
					'id'            => array( $big, false ),
					'connection_id' => array( $big, false ),
					'blog_id'       => array( $big, false ),
					'actor_user_id' => array( $big, false ),
					'event'         => array( 'varchar(32)', false ),
					'detail'        => array( 'varchar(255)', false ),
					'at'            => array( $big, false ),
				),
				'keys'    => array(
					'PRIMARY' => array( true, array( 'id' ) ),
					'conn'    => array( false, array( 'connection_id' ) ),
					'blog_at' => array( false, array( 'blog_id', 'at' ) ),
				),
			),
		);
	}

	/**
	 * Verify both tables exactly (column names, types, nullability, keys) with
	 * direct checked reads.
	 *
	 * @return bool
	 */
	public static function schema_ok() {
		global $wpdb;
		$want = self::expected_schema();
		$got  = array(
			'connections' => array(
				self::db_read( $wpdb->query( "SHOW COLUMNS FROM {$wpdb->base_prefix}kapp_mcp_connections" ) ),
				self::db_read( $wpdb->query( "SHOW INDEX FROM {$wpdb->base_prefix}kapp_mcp_connections" ) ),
			),
			'audit'       => array(
				self::db_read( $wpdb->query( "SHOW COLUMNS FROM {$wpdb->base_prefix}kapp_mcp_connection_audit" ) ),
				self::db_read( $wpdb->query( "SHOW INDEX FROM {$wpdb->base_prefix}kapp_mcp_connection_audit" ) ),
			),
		);
		foreach ( $got as $name => $reads ) {
			if ( ! $reads[0]['ok'] || ! $reads[1]['ok'] ) {
				return false;
			}
			$cols = array();
			foreach ( $reads[0]['rows'] as $c ) {
				if ( ! isset( $c['Field'], $c['Type'], $c['Null'] ) ) {
					return false;
				}
				$cols[ (string) $c['Field'] ] = array( strtolower( (string) $c['Type'] ), 'YES' === $c['Null'] );
			}
			if ( $cols !== $want[ $name ]['columns'] ) {
				return false;
			}
			$keys = array();
			foreach ( $reads[1]['rows'] as $k ) {
				if ( ! isset( $k['Key_name'], $k['Non_unique'], $k['Seq_in_index'], $k['Column_name'] ) ) {
					return false;
				}
				$seq = self::norm_int( (string) $k['Seq_in_index'] );
				if ( null === $seq || $seq < 1 ) {
					return false;
				}
				$kn = (string) $k['Key_name'];
				if ( ! isset( $keys[ $kn ] ) ) {
					$keys[ $kn ] = array( '0' === (string) $k['Non_unique'], array() );
				}
				$keys[ $kn ][1][ $seq - 1 ] = (string) $k['Column_name'];
			}
			foreach ( $keys as $kn => $k ) {
				ksort( $keys[ $kn ][1] );
				$keys[ $kn ][1] = array_values( $keys[ $kn ][1] );
			}
			ksort( $keys );
			$wk = $want[ $name ]['keys'];
			ksort( $wk );
			if ( $keys !== $wk ) {
				return false;
			}
		}
		return true;
	}

	// ------------------------------------------------------------
	// The checked read primitive and the storage classification
	// ------------------------------------------------------------

	/**
	 * The `kapp_db_read` primitive. Call it with the return value of the
	 * query that was just run: db_read( $wpdb->query( $wpdb->prepare( ... ) ) ).
	 * A read succeeded iff that value is an int >= 0, $wpdb->last_error is ''
	 * and $wpdb->last_result holds exactly that many rows. Rows come only from
	 * last_result; no get_* helper (they conflate errors with "no row", F-34).
	 *
	 * @param mixed $query_result Return value of $wpdb->query().
	 * @return array ['ok' => bool, 'rows' => array[]]; rows are associative arrays.
	 */
	public static function db_read( $query_result ) {
		global $wpdb;
		$fail = array(
			'ok'   => false,
			'rows' => array(),
		);
		if ( ! is_object( $wpdb ) || ! is_int( $query_result ) || $query_result < 0 ) {
			return $fail;
		}
		if ( ! is_string( $wpdb->last_error ) || '' !== $wpdb->last_error ) {
			return $fail;
		}
		$result = $wpdb->last_result;
		if ( ! is_array( $result ) || count( $result ) !== $query_result ) {
			return $fail;
		}
		$rows = array();
		foreach ( $result as $row ) {
			if ( is_object( $row ) ) {
				$row = get_object_vars( $row );
			}
			if ( ! is_array( $row ) ) {
				return $fail;
			}
			$rows[] = $row;
		}
		return array(
			'ok'   => true,
			'rows' => $rows,
		);
	}

	/**
	 * Checked data-changing statement (INSERT/UPDATE): affected rows, or false.
	 *
	 * @param mixed $query_result Return value of $wpdb->query().
	 * @return int|false
	 */
	private static function db_write( $query_result ) {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! is_int( $query_result ) || $query_result < 0 ) {
			return false;
		}
		if ( ! is_string( $wpdb->last_error ) || '' !== $wpdb->last_error ) {
			return false;
		}
		return $query_result;
	}

	/**
	 * Confinement storage classification.
	 * Step 1, the bound lookup (KEY user_uuid): succeeded -> installed, bound iff
	 * exactly one row, any other count -> error. Step 2, only if step 1 failed:
	 * SHOW TABLES LIKE <exact name>: succeeded with 0 rows -> not_installed;
	 * anything else (the table exists, more or other names, a failed read) -> error.
	 * Never consults the version option or any cache. Malformed input -> error.
	 *
	 * @param mixed $user_id Application Password owner (int > 0 or canonical digit string).
	 * @param mixed $uuid    Application Password UUID.
	 * @return array ['state' => 'installed'|'not_installed'|'error', 'bound' => bool|null]
	 */
	public static function classify( $user_id, $uuid ) {
		global $wpdb;
		$error   = array(
			'state' => 'error',
			'bound' => null,
		);
		$user_id = self::norm_int( $user_id );
		if ( null === $user_id || $user_id < 1 || ! is_string( $uuid ) || ! preg_match( self::UUID_ANY_CASE_RE, $uuid ) || ! is_object( $wpdb ) ) {
			return $error;
		}
		$prev   = $wpdb->suppress_errors( true );
		$lookup = self::db_read( $wpdb->query( $wpdb->prepare( "SELECT 1 FROM {$wpdb->base_prefix}kapp_mcp_connections WHERE user_id = %d AND app_password_uuid = %s LIMIT 1", $user_id, $uuid ) ) );
		$exists = $lookup['ok'] ? null : self::table_existence();
		$wpdb->suppress_errors( $prev );
		if ( $lookup['ok'] ) {
			$n = count( $lookup['rows'] );
			if ( 1 === $n || 0 === $n ) {
				return array(
					'state' => 'installed',
					'bound' => 1 === $n,
				);
			}
			return $error;
		}
		if ( 'absent' === $exists ) {
			return array(
				'state' => 'not_installed',
				'bound' => false,
			);
		}
		return $error;
	}

	/**
	 * Catalogue check for the exact connection table name.
	 *
	 * @return string 'absent' (provably), 'present' (exactly the table), or 'error'.
	 */
	private static function table_existence() {
		global $wpdb;
		$name = $wpdb->base_prefix . self::TABLE;
		$read = self::db_read( $wpdb->query( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $name ) ) ) );
		if ( ! $read['ok'] ) {
			return 'error';
		}
		if ( ! $read['rows'] ) {
			return 'absent';
		}
		if ( 1 === count( $read['rows'] ) && 1 === count( $read['rows'][0] ) ) {
			$found = reset( $read['rows'][0] );
			if ( is_string( $found ) && 0 === strcasecmp( $found, $name ) ) {
				return 'present';
			}
		}
		return 'error';
	}

	/**
	 * Any connection row at all (uninstall guard).
	 *
	 * @return string 'empty', 'present', 'absent' (table provably absent) or 'error'.
	 */
	public static function connection_rows_state() {
		global $wpdb;
		if ( ! is_object( $wpdb ) ) {
			return 'error';
		}
		$prev   = $wpdb->suppress_errors( true );
		$read   = self::db_read( $wpdb->query( "SELECT 1 FROM {$wpdb->base_prefix}kapp_mcp_connections LIMIT 1" ) );
		$exists = $read['ok'] ? null : self::table_existence();
		$wpdb->suppress_errors( $prev );
		if ( $read['ok'] ) {
			$n = count( $read['rows'] );
			if ( 0 === $n ) {
				return 'empty';
			}
			return 1 === $n ? 'present' : 'error';
		}
		return 'absent' === $exists ? 'absent' : 'error';
	}

	// ------------------------------------------------------------
	// Uninstall (refuse while any connection row exists)
	// ------------------------------------------------------------

	/**
	 * Called by uninstall.php. With any connection row, or when that cannot be
	 * proven, wp_die() before anything is dropped (delete_plugins() then keeps
	 * the plugin files, F-41). Otherwise drop both tables and the version option.
	 * B7 replaces the refusal with verified credential deletion.
	 */
	public static function assert_uninstall_allowed() {
		$state = self::connection_rows_state();
		if ( 'empty' !== $state && 'absent' !== $state ) {
			wp_die( 'Guarded MCP was not uninstalled: KAPP connection records exist or could not be verified. No further cleanup was performed and plugin files were kept; earlier cleanup may have completed. Revoke and delete the bound Application Passwords first.', 'Guarded MCP', array( 'response' => 500 ) );
		}
	}

	/**
	 * Remove the empty grants schema after other final-uninstall cleanup.
	 */
	public static function uninstall() {
		self::assert_uninstall_allowed();
		if ( ! self::drop_schema() ) {
			wp_die( 'Guarded MCP cleanup stopped because its grants tables could not be removed. Earlier cleanup may have completed. Plugin files were kept; check the database and retry, or restore your backup.', 'Guarded MCP', array( 'response' => 500 ) );
		}
	}

	/**
	 * Drop both tables (connections first) and delete the version option.
	 *
	 * @return bool
	 */
	private static function drop_schema() {
		global $wpdb;
		$r = $wpdb->query( "DROP TABLE IF EXISTS {$wpdb->base_prefix}kapp_mcp_connections" );
		if ( true !== $r || '' !== $wpdb->last_error ) {
			return false;
		}
		$r = $wpdb->query( "DROP TABLE IF EXISTS {$wpdb->base_prefix}kapp_mcp_connection_audit" );
		if ( true !== $r || '' !== $wpdb->last_error ) {
			return false;
		}
		delete_site_option( self::OPTION );
		$read = self::db_read( $wpdb->query( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", self::OPTION ) ) );
		return $read['ok'] && array() === $read['rows'];
	}

	// ------------------------------------------------------------
	// Normalisation
	// ------------------------------------------------------------

	/**
	 * Strict integer from a $wpdb value: a PHP int >= 0 or a canonical digit string <= PHP_INT_MAX.
	 *
	 * @param mixed $v Value.
	 * @return int|null
	 */
	public static function norm_int( $v ) {
		if ( is_int( $v ) ) {
			return $v >= 0 ? $v : null;
		}
		if ( ! is_string( $v ) || ! preg_match( '/^(0|[1-9][0-9]{0,18})$/D', $v ) ) {
			return null;
		}
		if ( 19 === strlen( $v ) && strcmp( $v, (string) PHP_INT_MAX ) > 0 ) {
			return null;
		}
		return (int) $v;
	}

	/**
	 * Connection row from $wpdb (strings, NULL as null) to a typed row, or null
	 * (row invalid -> connection_invalid). Every column must be present.
	 *
	 * @param mixed $raw Raw row (array or object).
	 * @return array|null Typed row plus 'scope_list'.
	 */
	public static function normalize_row( $raw ) {
		if ( is_object( $raw ) ) {
			$raw = get_object_vars( $raw );
		}
		if ( ! is_array( $raw ) ) {
			return null;
		}
		$out = array();
		foreach ( array( 'id', 'blog_id', 'user_id', 'scope_version', 'row_version', 'created_by', 'created_at', 'expires_at' ) as $k ) {
			if ( ! array_key_exists( $k, $raw ) ) {
				return null;
			}
			$out[ $k ] = self::norm_int( $raw[ $k ] );
			if ( null === $out[ $k ] ) {
				return null;
			}
		}
		if ( $out['row_version'] < 1 ) {
			return null;
		}
		foreach ( array( 'last_seen_at', 'revoked_at', 'revoked_by' ) as $k ) {
			if ( ! array_key_exists( $k, $raw ) ) {
				return null;
			}
			if ( null === $raw[ $k ] ) {
				$out[ $k ] = null;
				continue;
			}
			$out[ $k ] = self::norm_int( $raw[ $k ] );
			if ( null === $out[ $k ] ) {
				return null;
			}
		}
		if ( ! array_key_exists( 'revoke_reason', $raw ) || ( null !== $raw['revoke_reason'] && ! in_array( $raw['revoke_reason'], self::REVOKE_REASONS, true ) ) ) {
			return null;
		}
		$out['revoke_reason'] = $raw['revoke_reason'];
		if ( ! isset( $raw['app_password_uuid'] ) || ! is_string( $raw['app_password_uuid'] ) || ! preg_match( self::UUID_RE, $raw['app_password_uuid'] ) ) {
			return null;
		}
		$out['app_password_uuid'] = $raw['app_password_uuid'];
		if ( ! isset( $raw['label'] ) || ! is_string( $raw['label'] ) ) {
			return null;
		}
		$out['label'] = $raw['label'];
		if ( ! isset( $raw['scopes'] ) ) {
			return null;
		}
		$list = Kapp_MCP_Scopes::parse( $raw['scopes'] );
		if ( null === $list ) {
			return null;
		}
		$out['scopes']     = $raw['scopes'];
		$out['scope_list'] = $list;
		return $out;
	}

	/**
	 * Audit row from $wpdb to a typed row, or null.
	 *
	 * @param mixed $raw Raw row.
	 * @return array|null
	 */
	public static function normalize_audit_row( $raw ) {
		if ( ! is_array( $raw ) ) {
			return null;
		}
		$out = array();
		foreach ( array( 'id', 'connection_id', 'blog_id', 'actor_user_id', 'at' ) as $k ) {
			$out[ $k ] = array_key_exists( $k, $raw ) ? self::norm_int( $raw[ $k ] ) : null;
			if ( null === $out[ $k ] ) {
				return null;
			}
		}
		if ( ! isset( $raw['event'], $raw['detail'] ) || ! in_array( $raw['event'], self::AUDIT_EVENTS, true ) || ! is_string( $raw['detail'] ) ) {
			return null;
		}
		$out['event']  = $raw['event'];
		$out['detail'] = $raw['detail'];
		return $out;
	}

	// ------------------------------------------------------------
	// Store
	// ------------------------------------------------------------

	/**
	 * Find the row for (blog, UUID). Direct uncached read, LIMIT 2 so that an
	 * ambiguous result is detected.
	 *
	 * @param mixed $blog_id Blog id.
	 * @param mixed $uuid    Lowercase UUID.
	 * @return array ['status' => 'found'|'none'|'invalid'|'bad_input'|'error', 'row' => array|null]
	 */
	public static function find( $blog_id, $uuid ) {
		global $wpdb;
		$blog_id = self::norm_int( $blog_id );
		if ( null === $blog_id || $blog_id < 1 || ! is_string( $uuid ) || ! preg_match( self::UUID_RE, $uuid ) ) {
			return self::status( 'bad_input' );
		}
		$read = self::db_read( $wpdb->query( $wpdb->prepare( "SELECT id, blog_id, user_id, app_password_uuid, label, scopes, scope_version, row_version, created_by, created_at, expires_at, last_seen_at, revoked_at, revoked_by, revoke_reason FROM {$wpdb->base_prefix}kapp_mcp_connections WHERE blog_id = %d AND app_password_uuid = %s LIMIT 2", $blog_id, $uuid ) ) );
		return self::single_row( $read, $blog_id, $uuid, null );
	}

	/**
	 * Read the row by (id, blog). Same checks as find().
	 *
	 * @param mixed $id      Row id.
	 * @param mixed $blog_id Blog id.
	 * @return array ['status' => ..., 'row' => array|null]
	 */
	public static function get( $id, $blog_id ) {
		global $wpdb;
		$id      = self::norm_int( $id );
		$blog_id = self::norm_int( $blog_id );
		if ( null === $id || $id < 1 || null === $blog_id || $blog_id < 1 ) {
			return self::status( 'bad_input' );
		}
		$read = self::db_read( $wpdb->query( $wpdb->prepare( "SELECT id, blog_id, user_id, app_password_uuid, label, scopes, scope_version, row_version, created_by, created_at, expires_at, last_seen_at, revoked_at, revoked_by, revoke_reason FROM {$wpdb->base_prefix}kapp_mcp_connections WHERE id = %d AND blog_id = %d LIMIT 2", $id, $blog_id ) ) );
		return self::single_row( $read, $blog_id, null, $id );
	}

	/**
	 * Interpret a LIMIT 2 single-row read.
	 *
	 * @param array       $read    db_read() result.
	 * @param int         $blog_id Expected blog.
	 * @param string|null $uuid    Expected UUID, if looked up by UUID.
	 * @param int|null    $id      Expected id, if looked up by id.
	 * @return array
	 */
	private static function single_row( $read, $blog_id, $uuid, $id ) {
		if ( ! $read['ok'] || count( $read['rows'] ) > 1 ) {
			return self::status( 'error' );
		}
		if ( ! $read['rows'] ) {
			return self::status( 'none' );
		}
		$row = self::normalize_row( $read['rows'][0] );
		if ( null === $row || $row['blog_id'] !== $blog_id || ( null !== $uuid && $row['app_password_uuid'] !== $uuid ) || ( null !== $id && $row['id'] !== $id ) ) {
			return self::status( 'invalid' );
		}
		return self::status( 'found', array( 'row' => $row ) );
	}

	/**
	 * Insert a row INERT (expires_at = created_at, row_version = 1). From this
	 * moment the UUID is bound (and, after B7, confined). Create-time soft bounds
	 * are checked first (racy by design).
	 *
	 * @param array $in blog_id, user_id, uuid, label, scopes (canonical), created_by, now.
	 * @return array ['status' => 'inserted'|'bad_input'|'limit'|'duplicate'|'error', 'id' => int|null]
	 */
	public static function insert_inert( array $in ) {
		global $wpdb;
		$blog  = self::norm_int( $in['blog_id'] ?? null );
		$user  = self::norm_int( $in['user_id'] ?? null );
		$actor = self::norm_int( $in['created_by'] ?? null );
		$now   = self::norm_int( $in['now'] ?? null );
		$uuid  = $in['uuid'] ?? null;
		$label = $in['label'] ?? null;
		$scope = $in['scopes'] ?? null;
		if ( null === $blog || $blog < 1 || null === $user || $user < 1 || null === $actor || $actor < 1 || null === $now || $now < 1
			|| ! is_string( $uuid ) || ! preg_match( self::UUID_RE, $uuid ) || ! self::label_ok( $label ) || null === Kapp_MCP_Scopes::parse( $scope ) ) {
			return self::status( 'bad_input', array( 'id' => null ) );
		}
		$per_user = self::db_read( $wpdb->query( $wpdb->prepare( "SELECT COUNT(*) AS n FROM {$wpdb->base_prefix}kapp_mcp_connections WHERE blog_id = %d AND user_id = %d AND revoked_at IS NULL", $blog, $user ) ) );
		$per_blog = self::db_read( $wpdb->query( $wpdb->prepare( "SELECT COUNT(*) AS n FROM {$wpdb->base_prefix}kapp_mcp_connections WHERE blog_id = %d AND revoked_at IS NULL", $blog ) ) );
		$n_user   = self::count_value( $per_user );
		$n_blog   = self::count_value( $per_blog );
		if ( null === $n_user || null === $n_blog ) {
			return self::status( 'error', array( 'id' => null ) );
		}
		if ( $n_user >= self::MAX_ACTIVE_PER_USER || $n_blog >= self::MAX_ACTIVE_PER_BLOG ) {
			return self::status( 'limit', array( 'id' => null ) );
		}
		$w = self::db_write( $wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->base_prefix}kapp_mcp_connections (blog_id, user_id, app_password_uuid, label, scopes, scope_version, row_version, created_by, created_at, expires_at) VALUES (%d, %d, %s, %s, %s, %d, 1, %d, %d, %d)", $blog, $user, $uuid, $label, $scope, Kapp_MCP_Scopes::VERSION, $actor, $now, $now ) ) );
		if ( 1 !== $w ) {
			$dup = is_string( $wpdb->last_error ) && false !== stripos( $wpdb->last_error, 'Duplicate entry' );
			return self::status( $dup ? 'duplicate' : 'error', array( 'id' => null ) );
		}
		$id = self::norm_int( $wpdb->insert_id );
		if ( null === $id || $id < 1 ) {
			return self::status( 'error', array( 'id' => null ) );
		}
		return self::status( 'inserted', array( 'id' => $id ) );
	}

	/**
	 * Activate an inert row: only while it is unrevoked, still inert
	 * (expires_at = created_at) and at row_version 1, and only to a future
	 * expiry. Not repeatable, so it can never silently extend a grant.
	 *
	 * @param mixed $id         Row id.
	 * @param mixed $blog_id    Blog id.
	 * @param mixed $expires_at New expiry (must exceed created_at).
	 * @return string 'activated', 'not_applied', 'bad_input' or 'error'.
	 */
	public static function activate_row( $id, $blog_id, $expires_at ) {
		global $wpdb;
		$id      = self::norm_int( $id );
		$blog_id = self::norm_int( $blog_id );
		$exp     = self::norm_int( $expires_at );
		if ( null === $id || $id < 1 || null === $blog_id || $blog_id < 1 || null === $exp || $exp < 1 ) {
			return 'bad_input';
		}
		$w = self::db_write( $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->base_prefix}kapp_mcp_connections SET expires_at = %d, row_version = row_version + 1 WHERE id = %d AND blog_id = %d AND revoked_at IS NULL AND expires_at = created_at AND row_version = 1 AND created_at < %d", $exp, $id, $blog_id, $exp ) ) );
		if ( false === $w || $w > 1 ) {
			return 'error';
		}
		return 1 === $w ? 'activated' : 'not_applied';
	}

	/**
	 * Create: insert inert -> audit `created` -> activate ->
	 * audit `activated` (best effort). If the `created` audit fails, the row stays
	 * inert and activation is not attempted. If activation fails, a best-effort
	 * `activation_failed` audit follows. No failure point leaves an active row
	 * without its `created` audit row.
	 *
	 * @param array $in insert_inert() input plus expires_at.
	 * @return array ['status' => 'active'|'inert_audit_failed'|'inert_activation_failed'|<insert status>, 'id' => int|null, 'audit_complete' => bool]
	 */
	public static function create( array $in ) {
		$exp = self::norm_int( $in['expires_at'] ?? null );
		$now = self::norm_int( $in['now'] ?? null );
		if ( null === $exp || null === $now || $exp <= $now ) {
			return self::status(
				'bad_input',
				array(
					'id'             => null,
					'audit_complete' => false,
				)
			);
		}
		$ins = self::insert_inert( $in );
		if ( 'inserted' !== $ins['status'] ) {
			return $ins + array( 'audit_complete' => false );
		}
		$id    = $ins['id'];
		$blog  = self::norm_int( $in['blog_id'] );
		$actor = self::norm_int( $in['created_by'] );
		if ( ! self::insert_audit( $id, $blog, $actor, 'created', 's=' . $in['scopes'] . ';e=' . $exp, $now ) ) {
			return self::status(
				'inert_audit_failed',
				array(
					'id'             => $id,
					'audit_complete' => false,
				)
			);
		}
		if ( 'activated' !== self::activate_row( $id, $blog, $exp ) ) {
			self::insert_audit( $id, $blog, $actor, 'activation_failed', 'e=' . $exp, $now );
			return self::status(
				'inert_activation_failed',
				array(
					'id'             => $id,
					'audit_complete' => true,
				)
			);
		}
		return self::status(
			'active',
			array(
				'id'             => $id,
				'audit_complete' => self::insert_audit( $id, $blog, $actor, 'activated', 'e=' . $exp, $now ),
			)
		);
	}

	/**
	 * Edit classification. Widening =
	 * activates an inert row, adds any scope (legacy-full covers every scope), or
	 * extends the expiry. Unknown scopes count as widening.
	 *
	 * @param array $old      Typed current row (created_at, expires_at, scopes).
	 * @param array $proposed Submitted values (expires_at, scopes).
	 * @return bool
	 */
	public static function edit_is_widening( array $old, array $proposed ) {
		if ( $old['expires_at'] === $old['created_at'] && $proposed['expires_at'] !== $old['created_at'] ) {
			return true;
		}
		return Kapp_MCP_Scopes::widens( $old['scopes'], $proposed['scopes'] ) || $proposed['expires_at'] > $old['expires_at'];
	}

	/**
	 * Compare-and-set edit. The current row is read
	 * directly and must be unrevoked and at $expected_version. A widening edit
	 * writes its `edit_intent` audit row FIRST and is refused (no UPDATE) when
	 * that insert fails; if the CAS UPDATE then affects no row, a best-effort
	 * `edit_aborted` row follows. A non-widening edit keeps the R1 order: CAS
	 * UPDATE, then a best-effort audit row.
	 *
	 * @param mixed $id               Row id.
	 * @param mixed $blog_id          Blog id.
	 * @param mixed $expected_version row_version the form displayed.
	 * @param array $proposed         Label, scopes (canonical), expires_at.
	 * @param mixed $actor            Admin user id.
	 * @param mixed $now              Unix time.
	 * @return array ['status' => 'updated'|'unchanged'|'stale'|'revoked'|'not_found'|'invalid'|'audit_failed'|'bad_input'|'error', 'widening' => bool|null, 'audit' => bool]
	 */
	public static function edit( $id, $blog_id, $expected_version, array $proposed, $actor, $now ) {
		global $wpdb;
		$version = self::norm_int( $expected_version );
		$actor   = self::norm_int( $actor );
		$now     = self::norm_int( $now );
		$exp     = self::norm_int( $proposed['expires_at'] ?? null );
		$label   = $proposed['label'] ?? null;
		$scopes  = $proposed['scopes'] ?? null;
		$result  = array(
			'widening' => null,
			'audit'    => false,
		);
		if ( null === $version || $version < 1 || null === $actor || $actor < 1 || null === $now || null === $exp || ! self::label_ok( $label ) || null === Kapp_MCP_Scopes::parse( $scopes ) ) {
			return self::status( 'bad_input', $result );
		}
		$cur = self::get( $id, $blog_id );
		if ( 'found' !== $cur['status'] ) {
			return self::status( 'none' === $cur['status'] ? 'not_found' : $cur['status'], $result );
		}
		$row = $cur['row'];
		if ( null !== $row['revoked_at'] ) {
			return self::status( 'revoked', $result );
		}
		if ( $row['row_version'] !== $version ) {
			return self::status( 'stale', $result );
		}
		if ( $exp < $row['created_at'] ) {
			return self::status( 'bad_input', $result );
		}
		if ( $label === $row['label'] && $scopes === $row['scopes'] && $exp === $row['expires_at'] ) {
			return self::status( 'unchanged', $result );
		}
		$new_typed          = array(
			'expires_at' => $exp,
			'scopes'     => $scopes,
		);
		$widening           = self::edit_is_widening( $row, $new_typed );
		$result['widening'] = $widening;
		$detail             = self::edit_detail( $row, $label, $scopes, $exp );
		if ( $widening ) {
			if ( ! self::insert_audit( $row['id'], $row['blog_id'], $actor, 'edit_intent', $detail, $now ) ) {
				return self::status( 'audit_failed', $result );
			}
			$result['audit'] = true;
		}
		$w = self::db_write( $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->base_prefix}kapp_mcp_connections SET label = %s, scopes = %s, expires_at = %d, row_version = row_version + 1 WHERE id = %d AND blog_id = %d AND revoked_at IS NULL AND row_version = %d", $label, $scopes, $exp, $row['id'], $row['blog_id'], $version ) ) );
		if ( 1 !== $w ) {
			if ( $widening ) {
				self::insert_audit( $row['id'], $row['blog_id'], $actor, 'edit_aborted', $detail, $now );
			}
			return self::status( 0 === $w ? 'stale' : 'error', $result );
		}
		if ( ! $widening ) {
			if ( $scopes !== $row['scopes'] ) {
				$event = 'scopes_narrowed';
			} elseif ( $exp !== $row['expires_at'] ) {
				$event = 'expiry_changed';
			} else {
				$event = 'label_changed';
			}
			$result['audit'] = self::insert_audit( $row['id'], $row['blog_id'], $actor, $event, $detail, $now );
		}
		return self::status( 'updated', $result );
	}

	/**
	 * Canonical audit detail for an edit: scopes, expiry and whether the label
	 * changed. Never the label text, secrets or hashes.
	 *
	 * @param array  $row    Typed current row.
	 * @param string $label  New label.
	 * @param string $scopes New canonical scopes.
	 * @param int    $exp    New expiry.
	 * @return string
	 */
	private static function edit_detail( array $row, $label, $scopes, $exp ) {
		return 's=' . $row['scopes'] . '>' . $scopes . ';e=' . $row['expires_at'] . '>' . $exp . ';l=' . ( $label === $row['label'] ? '0' : '1' );
	}

	/**
	 * Revoke: no version precondition, so a stale form still
	 * revokes; irreversible because nothing ever clears revoked_at. The audit row
	 * is best effort and the revoke never depends on it.
	 *
	 * @param mixed  $id      Row id.
	 * @param mixed  $blog_id Blog id.
	 * @param mixed  $actor   Admin user id, or 0 for automatic revokes.
	 * @param string $reason  Closed revoke reason.
	 * @param mixed  $now     Unix time.
	 * @return array ['status' => 'revoked'|'not_applied'|'bad_input'|'error', 'audit' => bool]
	 */
	public static function revoke( $id, $blog_id, $actor, $reason, $now ) {
		global $wpdb;
		$id      = self::norm_int( $id );
		$blog_id = self::norm_int( $blog_id );
		$actor   = self::norm_int( $actor );
		$now     = self::norm_int( $now );
		if ( null === $id || $id < 1 || null === $blog_id || $blog_id < 1 || null === $actor || null === $now || ! in_array( $reason, self::REVOKE_REASONS, true ) ) {
			return self::status( 'bad_input', array( 'audit' => false ) );
		}
		$w = self::db_write( $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->base_prefix}kapp_mcp_connections SET revoked_at = %d, revoked_by = %d, revoke_reason = %s, row_version = row_version + 1 WHERE id = %d AND blog_id = %d AND revoked_at IS NULL", $now, $actor, $reason, $id, $blog_id ) ) );
		if ( false === $w || $w > 1 ) {
			return self::status( 'error', array( 'audit' => false ) );
		}
		if ( 0 === $w ) {
			return self::status( 'not_applied', array( 'audit' => false ) );
		}
		return self::status( 'revoked', array( 'audit' => self::insert_audit( $id, $blog_id, $actor, 'revoked', 'r=' . $reason, $now ) ) );
	}

	/**
	 * Write last_seen: at most one write per 15 minutes, never on a
	 * revoked row, never touching row_version or any revoke column, so it can
	 * never clear or overwrite a revoke.
	 *
	 * @param mixed $id      Row id.
	 * @param mixed $blog_id Blog id.
	 * @param mixed $now     Unix time.
	 * @return string 'written', 'skipped', 'bad_input' or 'error'.
	 */
	public static function touch_last_seen( $id, $blog_id, $now ) {
		global $wpdb;
		$id      = self::norm_int( $id );
		$blog_id = self::norm_int( $blog_id );
		$now     = self::norm_int( $now );
		if ( null === $id || $id < 1 || null === $blog_id || $blog_id < 1 || null === $now || $now < self::LAST_SEEN_EVERY ) {
			return 'bad_input';
		}
		$w = self::db_write( $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->base_prefix}kapp_mcp_connections SET last_seen_at = %d WHERE id = %d AND blog_id = %d AND revoked_at IS NULL AND (last_seen_at IS NULL OR last_seen_at <= %d)", $now, $id, $blog_id, $now - self::LAST_SEEN_EVERY ) ) );
		if ( false === $w || $w > 1 ) {
			return 'error';
		}
		return 1 === $w ? 'written' : 'skipped';
	}

	/**
	 * Insert one audit row. Insert-only: no code path updates or deletes audit
	 * rows (uninstall drops the table). Never writes secrets: the detail is a
	 * code-built canonical string.
	 *
	 * @param mixed  $connection_id Row id.
	 * @param mixed  $blog_id       Blog id.
	 * @param mixed  $actor         Admin user id, or 0 for automatic events.
	 * @param string $event         Closed audit event.
	 * @param string $detail        Canonical detail.
	 * @param mixed  $now           Unix time.
	 * @return bool
	 */
	public static function insert_audit( $connection_id, $blog_id, $actor, $event, $detail, $now ) {
		global $wpdb;
		$cid   = self::norm_int( $connection_id );
		$blog  = self::norm_int( $blog_id );
		$actor = self::norm_int( $actor );
		$now   = self::norm_int( $now );
		if ( null === $cid || $cid < 1 || null === $blog || $blog < 1 || null === $actor || null === $now
			|| ! in_array( $event, self::AUDIT_EVENTS, true ) || ! is_string( $detail ) || ! preg_match( '/^[a-z0-9:,>=;_-]{0,255}$/D', $detail ) ) {
			return false;
		}
		$w = self::db_write( $wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->base_prefix}kapp_mcp_connection_audit (connection_id, blog_id, actor_user_id, event, detail, at) VALUES (%d, %d, %d, %s, %s, %d)", $cid, $blog, $actor, $event, $detail, $now ) ) );
		return 1 === $w;
	}

	/**
	 * Audit export query (read-only, keyset pagination by id). The CSV endpoint,
	 * its nonce and capability checks belong to B2.
	 *
	 * @param mixed $blog_id  Blog id.
	 * @param mixed $after_id Return rows with id > this.
	 * @param mixed $limit    Page size, 1..EXPORT_MAX.
	 * @return array ['status' => 'ok'|'bad_input'|'error', 'rows' => array[]]
	 */
	public static function export_audit( $blog_id, $after_id = 0, $limit = 500 ) {
		global $wpdb;
		$blog_id  = self::norm_int( $blog_id );
		$after_id = self::norm_int( $after_id );
		$limit    = self::norm_int( $limit );
		if ( null === $blog_id || $blog_id < 1 || null === $after_id || null === $limit || $limit < 1 || $limit > self::EXPORT_MAX ) {
			return self::status( 'bad_input', array( 'rows' => array() ) );
		}
		$read = self::db_read( $wpdb->query( $wpdb->prepare( "SELECT id, connection_id, blog_id, actor_user_id, event, detail, at FROM {$wpdb->base_prefix}kapp_mcp_connection_audit WHERE blog_id = %d AND id > %d ORDER BY id ASC LIMIT %d", $blog_id, $after_id, $limit ) ) );
		if ( ! $read['ok'] || count( $read['rows'] ) > $limit ) {
			return self::status( 'error', array( 'rows' => array() ) );
		}
		$rows = array();
		foreach ( $read['rows'] as $raw ) {
			$row = self::normalize_audit_row( $raw );
			if ( null === $row || $row['blog_id'] !== $blog_id ) {
				return self::status( 'error', array( 'rows' => array() ) );
			}
			$rows[] = $row;
		}
		return self::status( 'ok', array( 'rows' => $rows ) );
	}

	// ------------------------------------------------------------
	// Helpers
	// ------------------------------------------------------------

	/**
	 * Label rule: non-blank string, at most MAX_LABEL bytes, valid UTF-8, no
	 * control characters. Output escaping is the caller's job.
	 *
	 * @param mixed $label Label.
	 * @return bool
	 */
	public static function label_ok( $label ) {
		return is_string( $label ) && '' !== trim( $label ) && strlen( $label ) <= self::MAX_LABEL && 1 === preg_match( '/^[^\x00-\x1F\x7F]+$/Du', $label );
	}

	/**
	 * Single COUNT(*) value from a checked read.
	 *
	 * @param array $read db_read() result.
	 * @return int|null
	 */
	private static function count_value( $read ) {
		if ( ! $read['ok'] || 1 !== count( $read['rows'] ) || ! array_key_exists( 'n', $read['rows'][0] ) ) {
			return null;
		}
		return self::norm_int( $read['rows'][0]['n'] );
	}

	/**
	 * Result array with a status.
	 *
	 * @param string $status Status.
	 * @param array  $extra  Extra keys.
	 * @return array
	 */
	private static function status( $status, array $extra = array() ) {
		return array_merge(
			array(
				'status' => $status,
				'row'    => null,
			),
			$extra
		);
	}
}
