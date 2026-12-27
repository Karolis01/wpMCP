<?php
/**
 * Guarded MCP v0.2 audit log (S9) and write limits (S10).
 *
 * Audit: one row per write attempt (refusals by policy, conflict, approval or
 * limits included; pure reads and dry runs excluded) in the small table
 * {prefix}kapp_mcp_audit. A row holds time (UTC), user ID and login, the
 * Application Password name and UUID when the request used one (never the
 * secret), tool, object type and ID, the NAMES of changed fields, values only
 * for non-PII price/stock/status fields, the snapshot ID, the result code and
 * the rollback result. Retention: newest 5000 rows and at most 90 days. The
 * table is not reachable through any MCP tool; Settings → Guarded MCP shows the
 * newest 50 rows (escaped). If the table is missing or the last insert failed,
 * wp-admin shows an error notice (warning only: writes are not refused, because
 * snapshots, verification and the write policy do not depend on the audit log).
 *
 * Limits: per user, at most 30 write calls per 60 s and 300 per hour; 10
 * consecutive failed write calls lock that user's writes for 5 minutes. Counters
 * are transients (best effort, not atomic across concurrent requests).
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 *
 * @package KappMCP
 */

defined( 'ABSPATH' ) || exit;

/**
 * Audit log and write limits.
 */
class Kapp_MCP_Audit {

	/** Table suffix (after $wpdb->prefix). */
	const TABLE = 'kapp_mcp_audit';

	/** Option holding the audit table schema version. */
	const DB_VERSION_OPTION = 'kapp_mcp_audit_db_version';

	/** Current schema version. */
	const DB_VERSION = '1';

	/** Option set (to a Unix time) while the last audit insert failed; cleared by the next success. */
	const FAILED_OPTION = 'kapp_mcp_audit_failed';

	/** Rows kept. */
	const KEEP_ROWS = 5000;

	/** Days kept. */
	const KEEP_DAYS = 90;

	/** Fields whose values are recorded (non-PII). */
	const VALUE_FIELDS = array( 'status', 'regular_price', 'sale_price', 'stock_quantity', 'stock_status', 'manage_stock' );

	/** Default limits. */
	const LIMITS = array(
		'per_minute'   => 30,
		'per_hour'     => 300,
		'max_failures' => 10,
		'lockout'      => 300,
	);

	/**
	 * Fake clock for tests (null = time()).
	 *
	 * @var int|null
	 */
	public static $now = null;

	/**
	 * Current Unix time.
	 *
	 * @return int
	 */
	private static function now() {
		return null === self::$now ? time() : (int) self::$now;
	}

	// ---- Table ----

	/**
	 * Full table name, or '' when no database is available.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return is_object( $wpdb ) && isset( $wpdb->prefix ) ? $wpdb->prefix . self::TABLE : '';
	}

	/**
	 * Create or upgrade the table when the stored schema version differs.
	 * Runs on activation, admin_init and before the first write of a request.
	 *
	 * @return bool Whether the table should exist now.
	 */
	public static function ensure_table() {
		global $wpdb;
		$table = self::table();
		if ( '' === $table ) {
			return false;
		}
		if ( self::DB_VERSION === get_option( self::DB_VERSION_OPTION ) ) {
			return true;
		}
		$upgrade = ABSPATH . 'wp-admin/includes/upgrade.php';
		if ( ! function_exists( 'dbDelta' ) && file_exists( $upgrade ) ) {
			require_once $upgrade;
		}
		if ( ! function_exists( 'dbDelta' ) || ! method_exists( $wpdb, 'get_charset_collate' ) ) {
			return false;
		}
		$collate = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  created_gmt datetime NOT NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  tool varchar(64) NOT NULL DEFAULT '',
  result varchar(32) NOT NULL DEFAULT '',
  entry text NOT NULL,
  PRIMARY KEY  (id),
  KEY created_gmt (created_gmt)
) {$collate};"
		);
		if ( ! self::table_exists() ) {
			return false; // Not created (for example no CREATE privilege): leave the version unset so the next call retries.
		}
		update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
		return true;
	}

	/**
	 * Whether the audit table exists now (true when this $wpdb cannot tell).
	 *
	 * @return bool
	 */
	private static function table_exists() {
		global $wpdb;
		$table = self::table();
		if ( '' === $table || ! method_exists( $wpdb, 'get_var' ) || ! method_exists( $wpdb, 'esc_like' ) ) {
			return true;
		}
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- internal audit table, no cache layer.
	}

	/**
	 * Audit problem for the admin warning: '' (none), 'missing' (no table) or
	 * 'insert_failed' (the last insert failed). Warning only; writes are not refused.
	 *
	 * @return string
	 */
	public static function problem() {
		if ( '' !== self::table() && ! self::table_exists() ) {
			return 'missing';
		}
		return get_option( self::FAILED_OPTION ) ? 'insert_failed' : '';
	}

	// ---- Recording ----

	/**
	 * Object type and id named by the arguments.
	 *
	 * @param string $tool Tool.
	 * @param array  $args Arguments.
	 * @return array
	 */
	private static function object_of( $tool, $args ) {
		if ( 'update_option' === $tool ) {
			return array( 'option', isset( $args['name'] ) && is_string( $args['name'] ) ? substr( $args['name'], 0, 191 ) : '' );
		}
		if ( 'update_custom_css' === $tool ) {
			return array( 'custom_css', '' );
		}
		if ( 'restore_snapshot' === $tool ) {
			return array( 'snapshot', isset( $args['snapshot_id'] ) && is_int( $args['snapshot_id'] ) ? (string) $args['snapshot_id'] : '' );
		}
		if ( 'wc_save_product' === $tool ) {
			return array( 'product', isset( $args['id'] ) && is_int( $args['id'] ) ? (string) $args['id'] : '' );
		}
		if ( isset( $args['id'] ) && is_int( $args['id'] ) ) {
			return array( 'post', (string) $args['id'] );
		}
		return array( 'create_post' === $tool ? 'post' : '', '' );
	}

	/**
	 * Build the audit entry (no content values, no secrets).
	 *
	 * @param string $tool     Tool name.
	 * @param string $category Tool category.
	 * @param array  $args     Arguments.
	 * @param mixed  $res      Tool result or WP_Error.
	 * @return array
	 */
	public static function entry( $tool, $category, $args, $res ) {
		$user              = function_exists( 'wp_get_current_user' ) ? wp_get_current_user() : null;
		$ident             = class_exists( 'Kapp_MCP_Auth' ) ? Kapp_MCP_Auth::audit_identity() : array();
		list( $type, $id ) = self::object_of( $tool, $args );
		$fields            = array();
		$values            = array();
		foreach ( $args as $key => $value ) {
			$key = (string) $key;
			if ( in_array( $key, array( 'id', 'snapshot_id', 'expected_modified', 'dry_run', 'confirm' ), true ) ) {
				continue;
			}
			$fields[] = Kapp_MCP_Schema::safe_field( $key );
			if ( in_array( $key, self::VALUE_FIELDS, true ) && ( is_scalar( $value ) || null === $value ) ) {
				$values[ $key ] = is_string( $value ) ? substr( $value, 0, 40 ) : $value;
			}
		}
		$code     = 'ok';
		$snapshot = null;
		$rollback = null;
		if ( is_wp_error( $res ) ) {
			$code = (string) $res->get_error_code();
			$data = $res->get_error_data();
			if ( ! in_array( $code, Kapp_MCP_Policy::CODES, true ) ) {
				$code = 'write_failed';
			}
			if ( is_array( $data ) ) {
				$snapshot = isset( $data['snapshot_id'] ) ? $data['snapshot_id'] : null;
				$rollback = isset( $data['rollback'] ) ? $data['rollback'] : null;
			}
		} elseif ( is_array( $res ) ) {
			$snapshot = isset( $res['snapshot_id'] ) ? $res['snapshot_id'] : ( isset( $res['undo_this_restore'] ) ? $res['undo_this_restore'] : null );
			if ( ! $id && isset( $res['id'] ) && is_int( $res['id'] ) ) {
				$id = (string) $res['id'];
			}
		}
		if ( is_array( $rollback ) ) {
			$rollback = array(
				'rolled_back' => ! empty( $rollback['rolled_back'] ),
				'code'        => isset( $rollback['code'] ) && is_string( $rollback['code'] ) ? $rollback['code'] : '',
			);
		}
		return array(
			'time'         => gmdate( 'Y-m-d H:i:s', self::now() ),
			'user_id'      => (int) get_current_user_id(),
			'user_login'   => $user && isset( $user->user_login ) ? (string) $user->user_login : '',
			'auth'         => isset( $ident['kind'] ) ? $ident['kind'] : '',
			'app_password' => isset( $ident['name'] ) ? $ident['name'] : '',
			'app_uuid'     => isset( $ident['uuid'] ) ? $ident['uuid'] : '',
			'tool'         => $tool,
			'category'     => $category,
			'object_type'  => $type,
			'object_id'    => $id,
			'fields'       => $fields,
			'values'       => $values ? $values : new stdClass(),
			'snapshot_id'  => is_int( $snapshot ) ? $snapshot : null,
			'result'       => $code,
			'rollback'     => $rollback,
		);
	}

	/**
	 * Record one write attempt. Failure to record never changes the tool result;
	 * it is reported through the kapp_mcp_tool_error action.
	 *
	 * @param string $tool     Tool name.
	 * @param string $category Tool category.
	 * @param array  $args     Arguments.
	 * @param mixed  $res      Tool result or WP_Error.
	 * @return bool
	 */
	public static function record( $tool, $category, $args, $res ) {
		global $wpdb;
		$entry = self::entry( $tool, $category, $args, $res );
		$table = self::table();
		if ( '' === $table || ! method_exists( $wpdb, 'insert' ) ) {
			do_action( 'kapp_mcp_tool_error', 'audit', 'no database' );
			return false;
		}
		self::ensure_table();
		$ok = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- internal audit table.
			$table,
			array(
				'created_gmt' => $entry['time'],
				'user_id'     => $entry['user_id'],
				'tool'        => substr( $tool, 0, 64 ),
				'result'      => substr( $entry['result'], 0, 32 ),
				'entry'       => wp_json_encode( $entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
			),
			array( '%s', '%d', '%s', '%s', '%s' )
		);
		if ( ! $ok ) {
			update_option( self::FAILED_OPTION, self::now(), false );
			if ( ! self::table_exists() ) {
				delete_option( self::DB_VERSION_OPTION ); // Retry creating the table on the next write.
			}
			do_action( 'kapp_mcp_tool_error', 'audit', 'insert failed' );
			return false;
		}
		if ( get_option( self::FAILED_OPTION ) ) {
			delete_option( self::FAILED_OPTION );
		}
		self::prune();
		return true;
	}

	/**
	 * Drop rows older than 90 days and beyond the newest 5000.
	 */
	private static function prune() {
		global $wpdb;
		$table = self::table();
		if ( '' === $table || ! method_exists( $wpdb, 'query' ) ) {
			return;
		}
		$cutoff = gmdate( 'Y-m-d H:i:s', self::now() - self::KEEP_DAYS * 86400 );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_gmt < %s', $table, $cutoff ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- internal audit table, no cache layer.
		$floor = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i ORDER BY id DESC LIMIT 1 OFFSET %d', $table, self::KEEP_ROWS - 1 ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- internal audit table, no cache layer.
		if ( $floor ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id < %d', $table, (int) $floor ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- internal audit table, no cache layer.
		}
	}

	/**
	 * Newest entries for the settings page.
	 *
	 * @param int $limit Rows (max 50).
	 * @return array[]
	 */
	public static function latest( $limit = 50 ) {
		global $wpdb;
		$table = self::table();
		if ( '' === $table || ! method_exists( $wpdb, 'get_col' ) || self::DB_VERSION !== get_option( self::DB_VERSION_OPTION ) ) {
			return array();
		}
		$rows = $wpdb->get_col( $wpdb->prepare( 'SELECT entry FROM %i ORDER BY id DESC LIMIT %d', $table, max( 1, min( 50, (int) $limit ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- internal audit table, no cache layer.
		$out  = array();
		foreach ( (array) $rows as $json ) {
			$entry = json_decode( (string) $json, true );
			if ( is_array( $entry ) ) {
				$out[] = $entry;
			}
		}
		return $out;
	}

	// ---- Limits (S10) ----

	/**
	 * Effective limits (site code may tune them with kapp_mcp_write_limits).
	 *
	 * @return array
	 */
	public static function limits() {
		$limits = apply_filters( 'kapp_mcp_write_limits', self::LIMITS );
		$out    = array();
		foreach ( self::LIMITS as $key => $default ) {
			$value       = is_array( $limits ) && isset( $limits[ $key ] ) && is_int( $limits[ $key ] ) && $limits[ $key ] > 0 ? $limits[ $key ] : $default;
			$out[ $key ] = $value;
		}
		return $out;
	}

	/**
	 * Transient key for a user counter.
	 *
	 * @param string $kind Counter kind.
	 * @param int    $user User ID.
	 * @return string
	 */
	private static function key( $kind, $user ) {
		return 'kapp_mcp_' . $kind . '_' . (int) $user;
	}

	/**
	 * Count this write call and refuse when a limit or lockout applies.
	 *
	 * @return true|WP_Error
	 */
	public static function admit_write() {
		$user   = (int) get_current_user_id();
		$limits = self::limits();
		$now    = self::now();
		$lock   = (int) get_transient( self::key( 'lock', $user ) ); // A scalar transient comes back as a string without an object cache.
		if ( $lock > $now ) {
			return Kapp_MCP_Policy::error(
				'rate_limited',
				'Writes are locked for this user after repeated failures. Try again later.',
				array( 'retry_after' => $lock - $now )
			);
		}
		foreach ( array(
			'm' => array( 60, $limits['per_minute'] ),
			'h' => array( 3600, $limits['per_hour'] ),
		) as $kind => $rule ) {
			list( $window, $max ) = $rule;
			$state                = get_transient( self::key( 'rl' . $kind, $user ) );
			if ( ! is_array( $state ) || ! isset( $state[0], $state[1] ) || $state[0] + $window <= $now ) {
				$state = array( $now, 0 );
			}
			if ( $state[1] >= $max ) {
				return Kapp_MCP_Policy::error(
					'rate_limited',
					'Too many write calls. At most ' . $max . ' per ' . $window . ' seconds.',
					array( 'retry_after' => $state[0] + $window - $now )
				);
			}
			++$state[1];
			set_transient( self::key( 'rl' . $kind, $user ), $state, $window );
		}
		return true;
	}

	/**
	 * Track consecutive failures; approval requests are not failures. Only a
	 * real (non-dry-run) success resets the count: a dry run writes nothing.
	 *
	 * @param mixed $res  Tool result or WP_Error.
	 * @param array $args Tool arguments.
	 */
	public static function after_write( $res, $args = array() ) {
		$user = (int) get_current_user_id();
		if ( ! is_wp_error( $res ) ) {
			if ( empty( $args['dry_run'] ) ) {
				delete_transient( self::key( 'fail', $user ) );
			}
			return;
		}
		if ( in_array( $res->get_error_code(), array( 'approval_required', 'rate_limited' ), true ) ) {
			return;
		}
		$limits = self::limits();
		$count  = (int) get_transient( self::key( 'fail', $user ) ) + 1;
		if ( $count >= $limits['max_failures'] ) {
			set_transient( self::key( 'lock', $user ), self::now() + $limits['lockout'], $limits['lockout'] );
			delete_transient( self::key( 'fail', $user ) );
			return;
		}
		set_transient( self::key( 'fail', $user ), $count, 3600 );
	}

	// ---- Uninstall (S5) ----

	/**
	 * Remove this site's KAPP data: snapshot records, the audit table, the
	 * policy/agent options. Deactivation never calls this.
	 *
	 * @return array Counts, for tests.
	 */
	public static function purge_site() {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'query' ) ) {
			self::purge_failed();
		}
		$deleted  = 0;
		$previous = array();
		$complete = false;
		for ( $i = 0; $i < 1000; $i++ ) {
			$ids = self::purge_ids( $wpdb->query( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s LIMIT 200", 'kapp_mcp_snapshot' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- checked internal uninstall read.
			if ( ! $ids ) {
				$complete = true;
				break;
			}
			if ( array_intersect( $ids, $previous ) ) {
				self::purge_failed(); // A filter can return success without removing a row.
			}
			foreach ( $ids as $id ) {
				if ( ! wp_delete_post( $id, true ) ) {
					self::purge_failed();
				}
				++$deleted;
			}
			$previous = $ids;
		}
		if ( ! $complete ) {
			self::purge_failed();
		}
		self::purge_orphan_meta();
		$table = self::table();
		if ( '' === $table || false === $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) ) || '' !== $wpdb->last_error ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- checked uninstall of internal audit table.
			self::purge_failed();
		}
		// RC F-E: rate-limit, lockout and notice transients (kapp_mcp_*_<user id>) of every user.
		if ( false === $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_kapp_mcp_' ) . '%', $wpdb->esc_like( '_transient_timeout_kapp_mcp_' ) . '%' ) ) || '' !== $wpdb->last_error ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- checked uninstall of this plugin's own transients.
			self::purge_failed();
		}
		foreach ( array( Kapp_MCP_Guard::POLICY_OPTION, Kapp_MCP_Guard::AGENT_OPTION, self::DB_VERSION_OPTION, self::FAILED_OPTION ) as $option ) {
			delete_option( $option );
			$result = $wpdb->query( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $option ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- verify uninstall independently of option caches.
			if ( 0 !== $result || '' !== $wpdb->last_error || array() !== $wpdb->last_result ) {
				self::purge_failed();
			}
		}
		return array( 'snapshots' => $deleted );
	}

	/**
	 * Check a bounded list of positive IDs against the last database result.
	 *
	 * @param mixed $result Return from an internal prepared SELECT with ID and LIMIT 200.
	 * @return int[] IDs; failure stops native plugin deletion.
	 */
	private static function purge_ids( $result ) {
		global $wpdb;
		if ( ! is_int( $result ) || $result < 0 || $result > 200 || '' !== $wpdb->last_error || ! is_array( $wpdb->last_result ) || count( $wpdb->last_result ) !== $result ) {
			self::purge_failed();
		}
		$ids = array();
		foreach ( $wpdb->last_result as $row ) {
			$id = is_object( $row ) ? ( $row->ID ?? null ) : null;
			if ( ! is_scalar( $id ) || ! ctype_digit( (string) $id ) || (int) $id < 1 || (string) (int) $id !== (string) $id ) {
				self::purge_failed();
			}
			$ids[] = (int) $id;
		}
		if ( count( array_unique( $ids ) ) !== count( $ids ) ) {
			self::purge_failed();
		}
		return $ids;
	}

	/**
	 * Native post deletion can leave metadata behind when a deletion is vetoed.
	 * Clean only this plugin's own snapshot keys on orphan records; retries can
	 * find those rows after their parent snapshot was already removed. Respect
	 * the same metadata-by-ID deletion API and verify progress before success.
	 */
	private static function purge_orphan_meta() {
		global $wpdb;
		$previous = array();
		for ( $i = 0; $i < 1000; $i++ ) {
			$ids = self::purge_ids( $wpdb->query( $wpdb->prepare( "SELECT m.meta_id AS ID FROM {$wpdb->postmeta} m LEFT JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE p.ID IS NULL AND m.meta_key IN (%s, %s, %s, %s, %s) ORDER BY m.meta_id LIMIT 200", '_kapp_kind', '_kapp_target', '_kapp_post_type', '_kapp_after', '_kapp_had' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- checked internal orphan metadata read.
			if ( ! $ids ) {
				return;
			}
			if ( array_intersect( $ids, $previous ) ) {
				self::purge_failed();
			}
			foreach ( $ids as $id ) {
				if ( ! delete_metadata_by_mid( 'post', $id ) ) {
					self::purge_failed();
				}
			}
			$previous = $ids;
		}
		self::purge_failed();
	}

	/** Stop native plugin deletion, retaining the files needed to retry cleanup. */
	private static function purge_failed() {
		wp_die( 'Guarded MCP was not fully uninstalled: cleanup could not be verified. Some earlier cleanup may have completed. Plugin files and remaining data were kept. Check snapshot-deletion filters and database access, then retry, or restore your backup.', 'Guarded MCP', array( 'response' => 500 ) );
	}
}
