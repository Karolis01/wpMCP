<?php
/**
 * Undo snapshots (v0.2 S5). Before every write the old state is stored as a
 * private "kapp_mcp_snapshot" record and read back (content hash and target);
 * if that fails the write is refused (snapshot_failed). Kinds:
 *   post     selected post fields          (update_post, replace_in_post, divi_edit_block, delete_post)
 *   meta     one allowlisted meta key       (update_post_meta, update_post template)
 *   option   one allowlisted option         (update_option)
 *   created  a post created by create_post  (restore moves it to the trash)
 *   product  the allowed WooCommerce fields (wc_save_product)
 *   css      the active theme's Additional CSS (update_custom_css)
 * After a successful write the snapshot is "sealed" with the object's state
 * token (post_modified_gmt, or a hash for meta/options); restore refuses with
 * stale_revision when the object changed since, unless the caller acknowledges
 * the current token. restore() snapshots the current state first, so a restore
 * can be undone too. Records are excluded from export, REST, XML-RPC, search and every
 * generic post tool; uninstall removes them.
 *
 * Retention: newest 20 per target and 2000 overall, but a record younger than
 * 7 days is never evicted (the cap is soft; storing never fails open).
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

defined( 'ABSPATH' ) || exit;

class Kapp_MCP_Snapshots {

	const CPT = 'kapp_mcp_snapshot';

	/** Kept per target. */
	const KEEP_PER_TARGET = 20;

	/** Global soft cap. */
	const KEEP_TOTAL = 2000;

	/** Never evict records younger than this (seconds). */
	const MIN_AGE = 604800;

	const POST_FIELDS = array( 'post_title', 'post_content', 'post_excerpt', 'post_status', 'post_name', 'post_parent', 'menu_order' );

	/** Meta key of what a post or product had that no field of the snapshot shows, see had(). Since 0.2.0-beta.5. */
	const HAD = '_kapp_had';

	/** Settings that WordPress clears when their page goes to the trash. */
	const READING = array(
		'page_on_front'  => 'front page',
		'page_for_posts' => 'posts page',
	);

	/** Statuses that visitors do not see. */
	const HIDDEN = array( 'draft', 'auto-draft', 'pending', 'private', 'trash' );

	/** Statuses a legacy post snapshot may put back. */
	const RESTORE_STATUSES = array( 'publish', 'draft', 'pending', 'private', 'future', 'trash' );

	/** Write category each kind belongs to. */
	const KIND_CATEGORY = array(
		'post'    => 'content',
		'meta'    => 'content',
		'created' => 'content',
		'product' => 'woo',
		'option'  => 'settings',
		'css'     => 'settings',
	);

	/** Every right that WordPress asks for when somebody reads, adds, changes or deletes a record. */
	const RIGHTS = array( 'read', 'read_post', 'edit_post', 'delete_post', 'create_posts', 'publish_posts', 'read_private_posts', 'edit_posts', 'edit_others_posts', 'edit_private_posts', 'edit_published_posts', 'delete_posts', 'delete_others_posts', 'delete_private_posts', 'delete_published_posts' );

	/**
	 * Register the record type. XML-RPC serves every type by its rights, whatever "public" and
	 * "show_in_rest" say, so nobody has any: a record holds hidden option values, and an undo
	 * writes what it holds. The plugin itself reads and writes records without asking for rights.
	 */
	public static function register() {
		register_post_type(
			self::CPT,
			array(
				'public'              => false,
				'publicly_queryable'  => false,
				'exclude_from_search' => true,
				'show_ui'             => false,
				'show_in_menu'        => false,
				'show_in_nav_menus'   => false,
				'show_in_rest'        => false,
				'query_var'           => false,
				'rewrite'             => false,
				'can_export'          => false,
				'capabilities'        => array_fill_keys( self::RIGHTS, 'do_not_allow' ),
				'map_meta_cap'        => false,
				'supports'            => array( 'title' ),
			)
		);
	}

	// ---- Taking snapshots ----

	/** Snapshot a post's main fields. */
	public static function post( $post_id, $note = '' ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return 0;
		}
		$data = array();
		foreach ( self::POST_FIELDS as $field ) {
			$data[ $field ] = $post->$field;
		}
		return self::store( 'post', (string) $post_id, $data, '' !== (string) $note ? $note : $post->post_type . ' "' . $post->post_title . '"', $post->post_type );
	}

	/** Snapshot one post meta key (all values). */
	public static function meta( $post_id, $key, $note = '' ) {
		$data = array(
			'post_id' => (int) $post_id,
			'key'     => $key,
			'exists'  => metadata_exists( 'post', $post_id, $key ),
			'values'  => get_post_meta( $post_id, $key, false ),
		);
		return self::store( 'meta', $post_id . ':' . $key, $data, $note );
	}

	/** Snapshot one option. */
	public static function option( $name, $note = '' ) {
		$missing = new stdClass();
		$value   = get_option( $name, $missing );
		$data    = array(
			'name'   => $name,
			'exists' => $value !== $missing,
			'value'  => $value === $missing ? null : $value,
		);
		return self::store( 'option', $name, $data, $note );
	}

	/**
	 * Record a post created by create_post (restore = move it to the trash).
	 *
	 * @param int    $post_id New post ID.
	 * @param string $note    Note.
	 * @return int Snapshot id or 0.
	 */
	public static function created( $post_id, $note = '' ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return 0;
		}
		return self::store(
			'created',
			(string) $post_id,
			array(
				'post_id'   => (int) $post_id,
				'post_type' => $post->post_type,
			),
			'' !== (string) $note ? $note : 'create_post',
			$post->post_type
		);
	}

	/**
	 * Store and verify a "created" undo record BEFORE create_post inserts anything
	 * (RC F-1). It targets "0" until bind_created() points it at the new post.
	 *
	 * @param string $post_type Post type about to be created.
	 * @return int Snapshot id or 0 (then nothing may be inserted).
	 */
	public static function created_intent( $post_type ) {
		return self::store(
			'created',
			'0',
			array(
				'post_id'   => 0,
				'post_type' => (string) $post_type,
			),
			'create_post',
			(string) $post_type
		);
	}

	/**
	 * Point a created_intent() record at the inserted post and verify it again.
	 *
	 * @param int $snapshot_id Snapshot id from created_intent().
	 * @param int $post_id     New post ID.
	 * @return bool
	 */
	public static function bind_created( $snapshot_id, $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post || 'created' !== (string) get_post_meta( $snapshot_id, '_kapp_kind', true ) || '0' !== (string) get_post_meta( $snapshot_id, '_kapp_target', true ) ) {
			return false;
		}
		$target  = (string) (int) $post_id;
		$data    = array(
			'post_id'   => (int) $post_id,
			'post_type' => $post->post_type,
		);
		$payload = base64_encode( serialize( $data ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- internal snapshot payload, as in store().
		$res     = wp_update_post(
			array(
				'ID'           => (int) $snapshot_id,
				'post_title'   => 'created:' . $target,
				'post_content' => $payload,
			),
			true
		);
		if ( is_wp_error( $res ) || ! $res ) {
			return false;
		}
		update_post_meta( $snapshot_id, '_kapp_target', $target );
		return self::verify_stored( (int) $snapshot_id, 'created', $target, $payload );
	}

	/**
	 * Whether this site has a trash. Without one WordPress deletes for good.
	 *
	 * @return bool
	 */
	public static function has_trash() {
		return ! defined( 'EMPTY_TRASH_DAYS' ) || EMPTY_TRASH_DAYS;
	}

	/**
	 * The refusal of an undo that would delete the post for good.
	 *
	 * @return WP_Error
	 */
	private static function no_trash() {
		return Kapp_MCP_Policy::error( 'forbidden', 'The trash is disabled on this site (EMPTY_TRASH_DAYS = 0), so WordPress would delete the post for good. Refused; nothing was changed.' );
	}

	/**
	 * Delete an unused snapshot record (only records of this plugin).
	 *
	 * @param int $snapshot_id Snapshot id.
	 */
	public static function discard( $snapshot_id ) {
		$snap = get_post( $snapshot_id );
		if ( $snap && self::CPT === $snap->post_type ) {
			wp_delete_post( (int) $snapshot_id, true );
		}
	}

	/**
	 * Snapshot the allowed WooCommerce fields of a product.
	 *
	 * @param WC_Product $product Product.
	 * @param string     $note    Note.
	 * @return int Snapshot id or 0.
	 */
	public static function product( $product, $note = '' ) {
		$data = array(
			'id'            => (int) $product->get_id(),
			'fields'        => Kapp_MCP_Woo::read_fields( $product ),
			'date_modified' => self::token( 'product', (string) $product->get_id() ),
		);
		return self::store( 'product', (string) $product->get_id(), $data, $note, 'product' );
	}

	/**
	 * Snapshot the active theme's Additional CSS post.
	 *
	 * @param WP_Post $post Custom CSS post.
	 * @param string  $note Note.
	 * @return int Snapshot id or 0.
	 */
	public static function css( $post, $note = '' ) {
		$data = array(
			'post_id'    => (int) $post->ID,
			'stylesheet' => (string) $post->post_name,
			'css'        => (string) $post->post_content,
		);
		return self::store( 'css', (string) $post->ID, $data, $note, (string) $post->post_type );
	}

	/**
	 * Store a snapshot and verify it by reading it back.
	 *
	 * @param string $kind      Kind.
	 * @param string $target    Target id.
	 * @param array  $data      Payload.
	 * @param string $note      Note.
	 * @param string $post_type Post type of a post target.
	 * @return int Snapshot id, or 0 when it could not be stored and verified (callers must then not write).
	 */
	private static function store( $kind, $target, $data, $note, $post_type = '' ) {
		$meta = array(
			'_kapp_kind'   => $kind,
			'_kapp_target' => $target,
		);
		if ( '' !== $post_type ) {
			$meta['_kapp_post_type'] = $post_type;
		}
		if ( 'post' === $kind || 'product' === $kind ) {
			$meta[ self::HAD ] = self::had( (int) $target, (string) get_post( (int) $target )->post_password );
		}
		// serialize() keeps PHP types (objects, ints vs strings) exactly; base64 keeps
		// content filters from touching it.
		$payload = base64_encode( serialize( $data ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- internal snapshot payload; read back with allowed_classes stdClass only.
		$id      = wp_insert_post(
			array(
				'post_type'    => self::CPT,
				'post_status'  => 'private',
				'post_title'   => $kind . ':' . $target,
				'post_content' => $payload,
				'post_excerpt' => wp_slash( mb_substr( (string) $note, 0, 200 ) ),
				'meta_input'   => $meta,
			),
			true
		);
		if ( is_wp_error( $id ) || ! $id ) {
			return 0;
		}
		if ( ! self::verify_stored( (int) $id, $kind, $target, $payload ) ) {
			wp_delete_post( (int) $id, true );
			return 0;
		}
		self::prune( $target );
		return (int) $id;
	}

	/**
	 * Read a stored snapshot back and compare it with what was meant to be stored.
	 *
	 * @param int    $id      Snapshot id.
	 * @param string $kind    Kind.
	 * @param string $target  Target.
	 * @param string $payload Encoded payload.
	 * @return bool
	 */
	private static function verify_stored( $id, $kind, $target, $payload ) {
		if ( function_exists( 'clean_post_cache' ) ) {
			clean_post_cache( $id );
		}
		$stored = get_post( $id );
		return $stored
			&& self::CPT === $stored->post_type
			&& hash_equals( hash( 'sha256', $payload ), hash( 'sha256', (string) $stored->post_content ) )
			&& (string) get_post_meta( $id, '_kapp_kind', true ) === $kind
			&& (string) get_post_meta( $id, '_kapp_target', true ) === $target;
	}

	/**
	 * Retention: newest KEEP_PER_TARGET per target and KEEP_TOTAL overall; records
	 * younger than MIN_AGE are never evicted. Deletes at most 50 per call.
	 *
	 * @param string $target Target just written.
	 */
	private static function prune( $target ) {
		global $wpdb;
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - self::MIN_AGE );
		// Asked of the database itself: get_posts() lets other plugins and themes add posts of
		// their own to the answer, and what is found here is deleted for good.
		$scopes = array(
			array( self::KEEP_PER_TARGET, (string) $target ),
			array( self::KEEP_TOTAL, '' ), // Any target.
		);
		foreach ( $scopes as list( $keep, $only ) ) {
			$floor = (int) $wpdb->get_var( $wpdb->prepare( "SELECT p.ID FROM %i p WHERE p.post_type = %s AND p.post_status = 'private' AND ( %s = '' OR EXISTS ( SELECT 1 FROM %i m WHERE m.post_id = p.ID AND m.meta_key = '_kapp_target' AND m.meta_value = %s ) ) ORDER BY p.ID DESC LIMIT 1 OFFSET %d", $wpdb->posts, self::CPT, $only, $wpdb->postmeta, $only, $keep - 1 ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- see above.
			if ( ! $floor ) {
				continue;
			}
			$old = $wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM %i p WHERE p.post_type = %s AND p.post_status = 'private' AND ( %s = '' OR EXISTS ( SELECT 1 FROM %i m WHERE m.post_id = p.ID AND m.meta_key = '_kapp_target' AND m.meta_value = %s ) ) AND p.ID < %d AND p.post_date_gmt < %s ORDER BY p.ID LIMIT 50", $wpdb->posts, self::CPT, $only, $wpdb->postmeta, $only, $floor, $cutoff ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- see above.
			foreach ( $old as $id ) {
				self::discard( (int) $id ); // Looks at the type once more.
			}
		}
	}

	// ---- Changes of the status that an undo could not take back (0.2.0-beta.5) ----

	/**
	 * What a post has besides the fields of a snapshot and can lose with a change of its
	 * status: a password (never its value) and its part in Settings → Reading.
	 *
	 * @param int    $post_id  Post.
	 * @param string $password Its password.
	 * @return string "password", "page_on_front" and "page_for_posts" with commas, or "none".
	 */
	private static function had( $post_id, $password ) {
		$had = '' === $password ? array() : array( 'password' );
		foreach ( self::READING as $name => $label ) {
			if ( 'page' === get_option( 'show_on_front' ) && (int) get_option( $name ) === $post_id ) { // Otherwise the numbers are leftovers.
				$had[] = $name;
			}
		}
		return $had ? implode( ',', $had ) : 'none';
	}

	/**
	 * What had() has noted in a snapshot.
	 *
	 * @param int $snapshot_id Snapshot.
	 * @return string[]|null Null when the snapshot is of a version that did not note it.
	 */
	private static function noted( $snapshot_id ) {
		$had = (string) get_post_meta( $snapshot_id, self::HAD, true );
		return '' === $had ? null : explode( ',', $had );
	}

	/**
	 * Refuse a change of the status with which WordPress would drop something that no undo
	 * brings back: the password of content that becomes private, and the setting of a front
	 * page or posts page that goes to the trash.
	 *
	 * @param WP_Post $post Post as stored now.
	 * @param string  $to   New status.
	 * @return true|WP_Error
	 */
	public static function status_check( $post, $to ) {
		if ( $to === $post->post_status ) {
			return true;
		}
		if ( 'private' === $to && '' !== (string) $post->post_password ) {
			return self::refused( 'password_protected', 'This content is protected with a password. WordPress removes the password when content becomes private, and an undo could then publish it without one. To hide it, use the status draft, or make it private in WordPress.' );
		}
		$had = 'trash' === $to ? array_intersect_key( self::READING, array_flip( explode( ',', self::had( (int) $post->ID, '' ) ) ) ) : array();
		if ( $had ) {
			return self::refused( 'reading_setting', 'This is the ' . implode( ' and the ', $had ) . ' of the site. WordPress clears that setting when the page goes to the trash, and an undo does not bring it back. Choose another page in Settings → Reading first, or move this one to the trash in WordPress.' );
		}
		return true;
	}

	/**
	 * Refuse a plain change of the status of something in the trash. Only the functions of
	 * WordPress for the trash bring its comments and reviews back.
	 *
	 * @return WP_Error
	 */
	public static function trash_refusal() {
		return self::refused( 'in_trash', 'This would move something into or out of the trash by its status alone. Its comments and reviews would not move with it. Do that in WordPress first, then repeat the call if it is still needed. What delete_post has deleted, restore_snapshot brings back.' );
	}

	/**
	 * What to say when content has no password now, but had one when the snapshot was taken, or
	 * may have had one.
	 *
	 * @param array $snap Snapshot.
	 * @return string '' when there is nothing to say.
	 */
	public static function password_note( array $snap ) {
		$post = 'post' === $snap['kind'] || 'product' === $snap['kind'] ? get_post( (int) $snap['target'] ) : null;
		$had  = self::noted( $snap['id'] );
		if ( ! $post || '' !== (string) $post->post_password || ( $had && ! in_array( 'password', $had, true ) ) ) {
			return '';
		}
		return $had
			? 'The content had a password when this snapshot was taken, and has none now.'
			: 'This snapshot does not say whether the content had a password (snapshots of older versions do not), and it has none now.';
	}

	/**
	 * Refuse an undo that would show content without the password that it had, or may have had.
	 * What the snapshot holds was protected, whoever removed the password since. A snapshot that
	 * does not say whether there was one is refused only when the undo changes the status of
	 * something that visitors do not see now.
	 *
	 * @param array   $snap Snapshot.
	 * @param WP_Post $post Post as stored now.
	 * @param string  $to   Status after the undo.
	 * @return true|WP_Error
	 */
	private static function password_check( array $snap, $post, $to ) {
		$note = self::password_note( $snap );
		if ( '' === $note || 'private' === $to || 'trash' === $to ) {
			return true;
		}
		$from = $post->post_status;
		if ( 'trash' === $from ) {
			// The status before counts. The last note is the true one: content that left the trash
			// by its status alone has kept the note of that time.
			$notes = get_post_meta( $post->ID, '_wp_trash_meta_status', false );
			$from  = $notes ? (string) end( $notes ) : 'trash';
		}
		if ( 'private' !== $from && in_array( $to, self::HIDDEN, true ) ) {
			return true; // Visitors do not see it after the undo either; restore() tells.
		}
		if ( null === self::noted( $snap['id'] ) ) {
			return ! in_array( $from, self::HIDDEN, true ) ? true : self::refused( 'password_gone', $note . ' The undo could show it without protection, now or when it is published. Set the status, and a password if it needs one, in WordPress.' );
		}
		return self::refused( 'password_gone', $note . ' The undo could show the content of that time without protection, now or when it is published. Set a password in WordPress and repeat the undo, or make the change there.' );
	}

	/**
	 * Refusal of one of these checks.
	 *
	 * @param string $reason  Reason code.
	 * @param string $message Explanation.
	 * @return WP_Error
	 */
	private static function refused( $reason, $message ) {
		return Kapp_MCP_Policy::error( 'forbidden', $message . ' Refused; nothing was changed.', array( 'reason' => $reason ) );
	}

	/**
	 * Settings → Reading after a page has left the trash: WordPress does not set it again.
	 *
	 * @param int     $snapshot_id Snapshot that was restored.
	 * @param WP_Post $post        The page.
	 * @return string[] Warnings.
	 */
	private static function reading_warning( $snapshot_id, $post ) {
		$had = self::noted( $snapshot_id );
		$out = array();
		foreach ( self::READING as $name => $label ) {
			if ( 'page' === $post->post_type && ! get_option( $name ) && ( null === $had || in_array( $name, $had, true ) ) ) {
				$out[] = $label;
			}
		}
		if ( ! $out ) {
			return array();
		}
		return array( ( $had ? 'The page was the ' : 'If the page was the ' ) . implode( $had ? ' and the ' : ' or the ', $out ) . ( $had ? ' of the site and is not any more' : ' of the site, it is not any more' ) . ': WordPress clears that setting when a page goes to the trash. Tell the user to set it again in Settings → Reading.' );
	}

	// ---- State tokens and sealing (S7) ----

	/**
	 * Keyed digest of a stored value. Keyed with the site salt so a token of an
	 * option that holds hidden keys cannot be used to guess them offline.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private static function digest( $value ) {
		$key = function_exists( 'wp_salt' ) ? wp_salt( 'nonce' ) : 'kapp-mcp';
		return substr( hash_hmac( 'sha256', serialize( $value ), $key ), 0, 32 ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- hashed only, never unserialized.
	}

	/**
	 * Current state token of a target: post_modified_gmt for post-backed kinds,
	 * a hash of the stored value for meta keys and options.
	 *
	 * @param string $kind   Kind.
	 * @param string $target Target.
	 * @return string
	 */
	public static function token( $kind, $target ) {
		if ( 'meta' === $kind ) {
			$pos = strpos( (string) $target, ':' );
			if ( false === $pos ) {
				return '';
			}
			$values = get_post_meta( (int) substr( $target, 0, $pos ), substr( $target, $pos + 1 ), false );
			return 'meta:' . self::digest( $values );
		}
		if ( 'option' === $kind ) {
			$missing = new stdClass();
			$value   = get_option( $target, $missing );
			return 'option:' . ( $value === $missing ? 'missing' : self::digest( $value ) );
		}
		if ( function_exists( 'clean_post_cache' ) ) {
			clean_post_cache( (int) $target );
		}
		$post = get_post( (int) $target );
		return $post ? (string) $post->post_modified_gmt : '';
	}

	/**
	 * Record the object's post-write state on a snapshot.
	 *
	 * @param int $snapshot_id Snapshot id.
	 * @return bool
	 */
	public static function seal( $snapshot_id ) {
		$kind   = (string) get_post_meta( $snapshot_id, '_kapp_kind', true );
		$target = (string) get_post_meta( $snapshot_id, '_kapp_target', true );
		if ( '' === $kind ) {
			return false;
		}
		return (bool) update_post_meta( $snapshot_id, '_kapp_after', self::token( $kind, $target ) );
	}

	/**
	 * Undo a failed write: restore without a "before" snapshot or policy checks.
	 * Never throws. When the object already matches the snapshot nothing is
	 * written (code "unchanged"). When WordPress reports an error AFTER saving
	 * (core's wp_update_post() can write the row and then return, for example,
	 * invalid_page_template), the object is re-read: rolled_back is true only
	 * if it now matches the snapshot, otherwise false with the error code (RC F-A).
	 *
	 * @param int $snapshot_id Snapshot id.
	 * @return array {rolled_back: bool, code: string, snapshot_id: int}
	 */
	public static function rollback( $snapshot_id ) {
		$out = array(
			'rolled_back' => true,
			'code'        => 'ok',
			'snapshot_id' => (int) $snapshot_id,
		);
		try {
			if ( ! self::differs( $snapshot_id ) ) {
				$out['code'] = 'unchanged';
				return $out;
			}
			$res = self::restore( $snapshot_id, false );
			if ( is_wp_error( $res ) && ! self::differs( $snapshot_id ) ) {
				$data            = (array) $res->get_error_data();
				$out['wp_error'] = (string) ( $data['wp_error'] ?? $res->get_error_code() );
				return $out;
			}
		} catch ( Throwable $e ) {
			do_action( 'kapp_mcp_tool_error', 'rollback', get_class( $e ) );
			$res = Kapp_MCP_Policy::error( 'write_failed', 'Rollback failed.' );
		}
		if ( is_wp_error( $res ) ) {
			$out['rolled_back'] = false;
			$out['code']        = (string) $res->get_error_code();
		}
		return $out;
	}

	/**
	 * Whether the object's current state differs from a snapshot's payload
	 * (fields the snapshot holds only). Unknown or unreadable: true.
	 *
	 * @param int $snapshot_id Snapshot id.
	 * @return bool
	 */
	public static function differs( $snapshot_id ) {
		$snap = self::load( $snapshot_id );
		if ( ! $snap || ! is_array( $snap['data'] ) || is_wp_error( self::validate( $snap ) ) ) {
			return true;
		}
		$d = $snap['data'];
		switch ( $snap['kind'] ) {
			case 'post':
				if ( function_exists( 'clean_post_cache' ) ) {
					clean_post_cache( (int) $snap['target'] );
				}
				$now = get_post( (int) $snap['target'] );
				if ( ! $now ) {
					return true;
				}
				foreach ( $d as $f => $v ) {
					if ( (string) $now->$f !== (string) $v ) {
						return true;
					}
				}
				return false;
			case 'meta':
				$exists = (bool) metadata_exists( 'post', (int) $d['post_id'], $d['key'] );
				if ( $exists !== $d['exists'] ) {
					return true;
				}
				return $exists && serialize( array_values( (array) get_post_meta( (int) $d['post_id'], $d['key'], false ) ) ) !== serialize( array_values( $d['values'] ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- byte comparison only, never unserialized.
			case 'created':
				$post = get_post( (int) $d['post_id'] );
				return $post && 'trash' !== $post->post_status;
			case 'product':
				return ! function_exists( 'wc_get_product' ) || (bool) Kapp_MCP_Woo::compare( (int) $d['id'], $d['fields'] );
		}
		return true;
	}

	// ---- Reading ----

	/**
	 * Load a snapshot record.
	 *
	 * @param int $snapshot_id Snapshot ID.
	 * @return array|null
	 */
	public static function load( $snapshot_id ) {
		$snap = get_post( $snapshot_id );
		if ( ! $snap || self::CPT !== $snap->post_type ) {
			return null;
		}
		$data = unserialize( base64_decode( $snap->post_content ), array( 'allowed_classes' => array( 'stdClass' ) ) );
		return array(
			'id'     => $snap->ID,
			'kind'   => get_post_meta( $snap->ID, '_kapp_kind', true ),
			'target' => get_post_meta( $snap->ID, '_kapp_target', true ),
			'after'  => (string) get_post_meta( $snap->ID, '_kapp_after', true ),
			'note'   => $snap->post_excerpt,
			'date'   => $snap->post_date,
			'data'   => $data,
		);
	}

	public static function list_snapshots( $target = '', $limit = 30 ) {
		$args = array(
			'post_type'      => self::CPT,
			'post_status'    => 'private',
			'orderby'        => 'ID',
			'order'          => 'DESC',
			'posts_per_page' => max( 1, min( 200, (int) $limit ) ),
		);
		if ( '' !== $target ) {
			// "12" matches the post itself and its meta snapshots ("12:key"), not post 123.
			$args['meta_query'] = array(
				'relation' => 'OR',
				array(
					'key'   => '_kapp_target',
					'value' => (string) $target,
				),
				array(
					'key'     => '_kapp_target',
					'value'   => '^' . preg_quote( (string) $target, '' ) . ':',
					'compare' => 'REGEXP',
				),
			);
		}
		$out = array();
		foreach ( get_posts( $args ) as $p ) {
			if ( ! self::listable( $p->ID ) ) {
				continue;
			}
			$out[] = array(
				'snapshot_id' => $p->ID,
				'what'        => $p->post_title,
				'note'        => $p->post_excerpt,
				'date'        => $p->post_date,
			);
		}
		return $out;
	}

	/**
	 * Hide snapshots of denied options/meta keys so listings do not disclose them.
	 *
	 * @param int $snapshot_id Snapshot id.
	 * @return bool
	 */
	private static function listable( $snapshot_id ) {
		$kind   = (string) get_post_meta( $snapshot_id, '_kapp_kind', true );
		$target = (string) get_post_meta( $snapshot_id, '_kapp_target', true );
		if ( 'option' === $kind ) {
			return Kapp_MCP_Policy::option_allowed( $target );
		}
		if ( 'meta' === $kind ) {
			$pos = strpos( $target, ':' );
			return false !== $pos && Kapp_MCP_Policy::meta_key_allowed( substr( $target, $pos + 1 ) );
		}
		return isset( self::KIND_CATEGORY[ $kind ] );
	}

	// ---- Validation and description (used by restore_snapshot before writing) ----

	/**
	 * Build the recovery_required error (nothing was written).
	 *
	 * @param string $why Reason (fixed text).
	 * @return WP_Error
	 */
	private static function recovery( $why ) {
		return Kapp_MCP_Policy::error( 'recovery_required', 'This snapshot cannot be restored automatically (' . $why . '). Nothing was changed.' );
	}

	/**
	 * Check a loaded snapshot's payload shape. Nothing is read from the target.
	 *
	 * @param array $snap Loaded snapshot.
	 * @return true|WP_Error recovery_required on any unexpected shape.
	 */
	public static function validate( array $snap ) {
		$d = $snap['data'];
		if ( ! is_array( $d ) ) {
			return self::recovery( 'unreadable payload' );
		}
		switch ( $snap['kind'] ) {
			case 'post':
				if ( array_diff( array_keys( $d ), self::POST_FIELDS ) || ! preg_match( '/^\d+$/', (string) $snap['target'] ) ) {
					return self::recovery( 'payload has fields outside the restore allowlist' );
				}
				foreach ( array( 'post_title', 'post_content', 'post_excerpt', 'post_name' ) as $f ) {
					if ( isset( $d[ $f ] ) && ! is_string( $d[ $f ] ) ) {
						return self::recovery( 'invalid field type' );
					}
				}
				foreach ( array( 'post_parent', 'menu_order' ) as $f ) {
					if ( isset( $d[ $f ] ) && ! preg_match( '/^-?\d+$/', (string) $d[ $f ] ) ) {
						return self::recovery( 'invalid field type' );
					}
				}
				if ( isset( $d['post_status'] ) && ! in_array( $d['post_status'], self::RESTORE_STATUSES, true ) ) {
					return self::recovery( 'post status not restorable' );
				}
				return true;
			case 'meta':
				$keys = array_keys( $d );
				sort( $keys );
				if ( array( 'exists', 'key', 'post_id', 'values' ) !== $keys || ! is_array( $d['values'] ) || ! is_string( $d['key'] ) || ! is_bool( $d['exists'] ) ) {
					return self::recovery( 'payload has fields outside the restore allowlist' );
				}
				return Kapp_MCP_Policy::meta_key_allowed( $d['key'] ) ? true : self::recovery( 'meta key is not on the allowlist' );
			case 'option':
				$keys = array_keys( $d );
				sort( $keys );
				if ( array( 'exists', 'name', 'value' ) !== $keys || ! is_string( $d['name'] ) || ! is_bool( $d['exists'] ) ) {
					return self::recovery( 'payload has fields outside the restore allowlist' );
				}
				return Kapp_MCP_Policy::option_allowed( $d['name'] ) ? true : self::recovery( 'option is not on the allowlist' );
			case 'created':
				$keys = array_keys( $d );
				sort( $keys );
				if ( array( 'post_id', 'post_type' ) !== $keys || ! is_int( $d['post_id'] ) || (string) $d['post_id'] !== (string) $snap['target'] ) {
					return self::recovery( 'payload has fields outside the restore allowlist' );
				}
				return true;
			case 'product':
				$keys = array_keys( $d );
				sort( $keys );
				if ( array( 'date_modified', 'fields', 'id' ) !== $keys || ! is_array( $d['fields'] ) || (string) $d['id'] !== (string) $snap['target'] ) {
					return self::recovery( 'payload has fields outside the restore allowlist' );
				}
				$bad = Kapp_MCP_Woo::validate_snapshot_fields( $d['fields'] );
				return true === $bad ? true : self::recovery( 'invalid product field' );
			case 'css':
				$keys = array_keys( $d );
				sort( $keys );
				if ( array( 'css', 'post_id', 'stylesheet' ) !== $keys || ! is_string( $d['css'] ) || ! is_string( $d['stylesheet'] ) ) {
					return self::recovery( 'payload has fields outside the restore allowlist' );
				}
				return true;
		}
		return self::recovery( 'unknown snapshot kind' );
	}

	/**
	 * Describe what a restore would change: category, object, capability checks,
	 * status transition and preview fields. Reads only.
	 *
	 * @param array $snap Loaded, validated snapshot.
	 * @return array|WP_Error
	 */
	public static function describe( array $snap ) {
		$d    = $snap['data'];
		$kind = $snap['kind'];
		$out  = array(
			'category' => self::KIND_CATEGORY[ $kind ],
			'object'   => (string) $snap['target'],
			'type'     => $kind,
			'fields'   => array(),
			'post_id'  => 0,
			'status'   => null,
			'caps'     => array(),
		);
		switch ( $kind ) {
			case 'post':
				$raw  = get_post( (int) $snap['target'] );
				$type = get_post_meta( $snap['id'], '_kapp_post_type', true );
				if ( $raw && '' !== (string) $type && $type !== $raw->post_type ) {
					return self::recovery( 'the post type changed since the snapshot' );
				}
				$post = Kapp_MCP_Policy::get_public_post( (int) $snap['target'], true );
				if ( is_wp_error( $post ) ) {
					return $post;
				}
				foreach ( $d as $f => $v ) {
					if ( (string) $post->$f !== (string) $v ) {
						$out['fields'][ Kapp_MCP_Guard::field_name( $f ) ] = array( $post->$f, $v );
					}
				}
				$out['post_id'] = (int) $post->ID;
				$out['type']    = $post->post_type;
				$out['caps'][]  = array( 'edit_post', (int) $post->ID );
				if ( isset( $d['post_status'] ) ) {
					$out['status'] = array( $post->post_status, $d['post_status'] );
				}
				return $out;
			case 'meta':
				$post = Kapp_MCP_Policy::get_public_post( (int) $d['post_id'], true );
				if ( is_wp_error( $post ) ) {
					return $post;
				}
				$out['post_id']             = (int) $post->ID;
				$out['type']                = 'meta';
				$out['fields'][ $d['key'] ] = array( get_post_meta( $post->ID, $d['key'], false ), $d['exists'] ? $d['values'] : null );
				$out['meta']                = array( (int) $post->ID, $d['key'] );
				return $out;
			case 'option':
				$missing                     = new stdClass();
				$now                         = get_option( $d['name'], $missing );
				$from                        = $now === $missing ? null : Kapp_MCP_Policy::strip_sensitive( $now );
				$to                          = $d['exists'] ? Kapp_MCP_Policy::strip_sensitive( $d['value'] ) : null;
				$out['type']                 = 'option';
				$out['fields'][ $d['name'] ] = array( is_wp_error( $from ) ? '(not shown)' : $from, is_wp_error( $to ) ? '(not shown)' : $to );
				$out['caps'][]               = array( 'manage_options' );
				return $out;
			case 'created':
				$post = Kapp_MCP_Policy::get_public_post( $d['post_id'], true );
				if ( is_wp_error( $post ) ) {
					return $post;
				}
				if ( 'trash' !== $post->post_status && ! self::has_trash() ) {
					return self::no_trash();
				}
				$out['post_id']          = (int) $post->ID;
				$out['type']             = $post->post_type;
				$out['fields']['status'] = array( $post->post_status, 'trash' );
				$out['caps'][]           = array( 'delete_post', (int) $post->ID );
				return $out;
			case 'product':
				$product = function_exists( 'wc_get_product' ) ? wc_get_product( (int) $d['id'] ) : null;
				if ( ! $product ) {
					return Kapp_MCP_Policy::error( 'not_found', 'Product not found.' );
				}
				$now = Kapp_MCP_Woo::read_fields( $product );
				foreach ( $d['fields'] as $f => $v ) {
					if ( Kapp_MCP_Woo::norm( $now[ $f ] ?? null ) !== Kapp_MCP_Woo::norm( $v ) ) {
						$out['fields'][ $f ] = array( $now[ $f ] ?? null, $v );
					}
				}
				$out['post_id'] = (int) $d['id'];
				$out['type']    = 'product';
				$out['caps'][]  = array( 'edit_post', (int) $d['id'] );
				if ( isset( $d['fields']['status'] ) ) {
					$out['status'] = array( (string) ( $now['status'] ?? '' ), (string) $d['fields']['status'] );
				}
				return $out;
			case 'css':
				$post = function_exists( 'wp_get_custom_css_post' ) ? wp_get_custom_css_post( $d['stylesheet'] ) : null;
				if ( ! $post || (int) $post->ID !== (int) $d['post_id'] ) {
					return self::recovery( 'the Additional CSS post changed or is gone' );
				}
				$out['type']          = 'custom_css';
				$out['fields']['css'] = array( (string) $post->post_content, $d['css'] );
				$out['caps'][]        = array( 'edit_theme_options' );
				$out['caps'][]        = array( 'manage_options' );
				return $out;
		}
		return self::recovery( 'unknown snapshot kind' );
	}

	// ---- Restoring ----

	/**
	 * Put back a snapshot's state. Only allowlisted
	 * payload shapes are restored; anything else is recovery_required and nothing
	 * is written. With $before, the current state is snapshotted first (refused
	 * with snapshot_failed if that fails) and sealed afterwards. The written state
	 * is re-read and compared. Policy, capabilities, conflicts and confirmation are
	 * checked by the restore_snapshot tool before this runs.
	 *
	 * @param int  $snapshot_id Snapshot id.
	 * @param bool $before      Take an undo snapshot of the current state.
	 * @return array|WP_Error
	 */
	public static function restore( $snapshot_id, $before = true ) {
		$snap = self::load( $snapshot_id );
		if ( ! $snap ) {
			return Kapp_MCP_Policy::error( 'not_found', 'Snapshot not found.' );
		}
		$valid = self::validate( $snap );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}
		$d   = $snap['data'];
		$pre = self::precheck( $snap, $before );
		if ( is_wp_error( $pre ) ) {
			return $pre;
		}
		$note = self::noted( $snapshot_id ) ? self::password_note( $snap ) : '';
		switch ( $snap['kind'] ) {
			case 'post':
				$res = self::restore_post( $snap, $d, $snapshot_id, $before );
				break;
			case 'meta':
				$res = self::restore_meta( $d, $snapshot_id, $before );
				break;
			case 'option':
				$res = self::restore_option( $d, $snapshot_id, $before );
				break;
			case 'created':
				$res = self::restore_created( $d, $snapshot_id, $before );
				break;
			case 'product':
				$res = self::restore_product( $d, $snapshot_id, $before );
				break;
			case 'css':
				$res = self::restore_css( $d, $snapshot_id, $before );
				break;
			default:
				return self::recovery( 'unknown snapshot kind' );
		}
		if ( $note && ! is_wp_error( $res ) ) {
			$res['warnings'] = array_merge( $res['warnings'] ?? array(), array( $note . ' The undo does not bring it back: the user must set one in WordPress before the content is published, if it still needs one.' ) );
		}
		if ( ! is_wp_error( $res ) && ! empty( $res['undo_this_restore'] ) ) {
			self::seal( (int) $res['undo_this_restore'] );
		}
		return $res;
	}

	/**
	 * Full-record kses pre-check of a restore (v0.2 H-1): every stored field the
	 * restore's saves re-filter, i.e. the current record overlaid with the
	 * snapshot (and the current record alone when wp_untrash_post() or
	 * wp_trash_post() re-saves it first). Content that would change is never
	 * touched: invalid_input, nothing written, never partial_failure.
	 *
	 * A user restore ($user true, restore_snapshot) is a KAPP write like any
	 * other (RC F-B/F-C): the object's CURRENT stored record must be kses-stable
	 * too, and its stored page template valid. The internal rollback of a failed
	 * write skips those two checks: the pre-write state was checked before the
	 * write, and the rollback must not be blocked by what the failed write left.
	 *
	 * @param array $snap Loaded, validated snapshot.
	 * @param bool  $user Whether this is a user restore (not an internal rollback).
	 * @return true|WP_Error
	 */
	public static function precheck( array $snap, $user = true ) {
		$d = $snap['data'];
		switch ( $snap['kind'] ) {
			case 'post':
				$post = get_post( (int) $snap['target'] );
				if ( ! $post ) {
					return true; // The restore itself answers not_found.
				}
				$to = $d['post_status'] ?? $post->post_status;
				$ok = self::status_check( $post, $to );
				$ok = true === $ok ? self::password_check( $snap, $post, $to ) : $ok;
				if ( is_wp_error( $ok ) ) {
					return $ok;
				}
				$current = Kapp_MCP_Guard::stored_record( $post );
				$untrash = 'trash' === $post->post_status && isset( $d['post_status'] ) && 'trash' !== $d['post_status'];
				if ( $user || $untrash ) {
					$ok = Kapp_MCP_Guard::record_check( $current, array() );
					if ( true === $ok && $user ) {
						$ok = Kapp_MCP_Guard::stored_template_check( $post );
					}
					if ( is_wp_error( $ok ) ) {
						return $ok;
					}
				}
				$target = array_merge( $current, array_intersect_key( $d, array_flip( Kapp_MCP_Guard::RECORD_FIELDS ) ) );
				return Kapp_MCP_Guard::record_check( array_map( 'strval', $target ), array() );
			case 'meta':
				$post = $user ? get_post( (int) $d['post_id'] ) : null;
				return $post ? Kapp_MCP_Guard::record_check( Kapp_MCP_Guard::stored_record( $post ), array() ) : true;
			case 'created':
				$post = get_post( (int) $d['post_id'] );
				if ( ! $post || 'trash' === $post->post_status ) {
					return true;
				}
				$ok = self::status_check( $post, 'trash' );
				if ( is_wp_error( $ok ) ) {
					return $ok;
				}
				$ok = Kapp_MCP_Guard::record_check( Kapp_MCP_Guard::stored_record( $post ), array() );
				return true === $ok && $user ? Kapp_MCP_Guard::stored_template_check( $post ) : $ok;
			case 'product':
				$post    = get_post( (int) $d['id'] );
				$product = function_exists( 'wc_get_product' ) ? wc_get_product( (int) $d['id'] ) : null;
				if ( ! $post || ! $product || ! is_array( $d['fields'] ) ) {
					return true;
				}
				$to = $d['fields']['status'] ?? $post->post_status;
				$ok = $to !== $post->post_status && in_array( 'trash', array( $to, $post->post_status ), true ) ? self::trash_refusal() : self::status_check( $post, $to );
				$ok = true === $ok ? self::password_check( $snap, $post, $to ) : $ok;
				if ( is_wp_error( $ok ) ) {
					return $ok;
				}
				$current = Kapp_MCP_Woo::read_fields( $product );
				if ( $user ) {
					$ok = Kapp_MCP_Woo::record_check( $post, $current, array() );
					if ( true === $ok ) {
						$ok = Kapp_MCP_Guard::stored_template_check( $post );
					}
					if ( is_wp_error( $ok ) ) {
						return $ok;
					}
				}
				return Kapp_MCP_Woo::record_check( $post, array_merge( $current, $d['fields'] ), array() );
			case 'css':
				// The restore re-saves through the HTML filter: CSS it would change (for example
				// a > selector) is refused instead of being stored encoded (final review G-1).
				// A user restore also checks the CURRENT CSS: overwriting unstable admin CSS could never be undone (G1-R1).
				$css_now = $user && function_exists( 'wp_get_custom_css_post' ) ? wp_get_custom_css_post( (string) $d['stylesheet'] ) : null;
				if ( is_wp_error( Kapp_MCP_Guard::kses_check( array( 'post_content' => (string) $d['css'] ) ) ) || ( $css_now && is_wp_error( Kapp_MCP_Guard::kses_check( array( 'post_content' => (string) $css_now->post_content ) ) ) ) ) {
					return Kapp_MCP_Policy::error(
						'invalid_input',
						'Not restored: the Additional CSS (the snapshot or the one stored now) contains characters the site\'s HTML filter (kses) would change (for example >), so the restore could not be undone. Restore it in Appearance → Customize → Additional CSS instead. Nothing was written.',
						array(
							'field'  => 'css',
							'reason' => 'kses_would_alter_existing',
						)
					);
				}
				return true;
		}
		return true;
	}

	/**
	 * The "before" snapshot of a restore, or 0 when not wanted.
	 *
	 * @param bool     $before   Whether wanted.
	 * @param callable $take     Snapshot callback.
	 * @return int|WP_Error
	 */
	private static function before( $before, $take ) {
		if ( ! $before ) {
			return 0;
		}
		$id = call_user_func( $take );
		return $id ? $id : Kapp_MCP_Policy::error( 'snapshot_failed', 'Could not store a snapshot of the current state; nothing was restored.' );
	}

	/**
	 * Restore allowlisted post fields.
	 *
	 * @param array $snap        Loaded snapshot.
	 * @param array $d           Payload.
	 * @param int   $snapshot_id Snapshot id.
	 * @param bool  $take        Take a before snapshot.
	 * @return array|WP_Error
	 */
	private static function restore_post( array $snap, array $d, $snapshot_id, $take ) {
		$post_id = (int) $snap['target'];
		$post    = Kapp_MCP_Policy::get_public_post( $post_id, true );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$type = get_post_meta( $snap['id'], '_kapp_post_type', true );
		if ( '' !== (string) $type && $type !== $post->post_type ) {
			return self::recovery( 'the post type changed since the snapshot' );
		}
		if ( ! empty( $d['post_parent'] ) ) {
			$parent = Kapp_MCP_Policy::get_public_post( (int) $d['post_parent'] );
			if ( is_wp_error( $parent ) ) {
				return self::recovery( 'the parent post is gone' );
			}
		}
		$before = self::before(
			$take,
			function () use ( $post_id, $snapshot_id ) {
				return self::post( $post_id, 'before restoring snapshot ' . $snapshot_id );
			}
		);
		if ( is_wp_error( $before ) ) {
			return $before;
		}
		// Through the functions of WordPress for the trash: they also see to the comments and to
		// its own notes about the post. A post that still has these notes needs no new ones.
		$moved = '';
		$from  = get_post_status( $post_id );
		$to    = $d['post_status'] ?? $from;
		if ( 'trash' === $from && 'trash' !== $to ) {
			$moved = wp_untrash_post( $post_id ) ? 'taken out of the trash' : '';
		} elseif ( 'trash' !== $from && 'trash' === $to && self::has_trash() && ! get_post_meta( $post_id, '_wp_trash_meta_status', false ) ) {
			if ( ! wp_trash_post( $post_id ) || 'trash' !== get_post_status( $post_id ) ) {
				return Kapp_MCP_Policy::error( 'write_failed', 'The post could not be moved to the trash.', array( 'undo_this_restore' => $before ) );
			}
			$moved = 'moved to the trash';
		}
		$reading = 'taken out of the trash' === $moved ? self::reading_warning( $snapshot_id, $post ) : array();
		$res     = wp_update_post( wp_slash( array_merge( array( 'ID' => $post_id ), $d ) ), true );
		Kapp_MCP_Divi::clear_cache( $post_id );
		if ( is_wp_error( $res ) || ! $res ) {
			$data = array( 'undo_this_restore' => $before );
			if ( is_wp_error( $res ) && preg_match( '/^[a-z0-9_]{1,64}$/', (string) $res->get_error_code() ) ) {
				$data['wp_error'] = (string) $res->get_error_code();
			}
			return Kapp_MCP_Policy::error(
				$moved ? 'partial_failure' : 'write_failed',
				( $moved ? "The post was $moved, but its fields could not be restored." : 'The post could not be restored.' ) . rtrim( ' ' . implode( ' ', $reading ) ),
				$data
			);
		}
		$now      = get_post( $post_id );
		$mismatch = array();
		foreach ( array( 'post_title', 'post_content', 'post_excerpt', 'post_status', 'post_parent' ) as $f ) {
			if ( isset( $d[ $f ] ) && ( ! $now || (string) $now->$f !== (string) $d[ $f ] ) ) {
				$mismatch[] = $f;
			}
		}
		if ( $mismatch ) {
			return Kapp_MCP_Policy::error(
				'partial_failure',
				'The restore was written but these fields differ from the snapshot: ' . implode( ', ', $mismatch ) . '.' . rtrim( ' ' . implode( ' ', $reading ) ),
				array(
					'fields'            => $mismatch,
					'undo_this_restore' => $before,
				)
			);
		}
		$out = array(
			'restored'          => $snap['target'],
			'undo_this_restore' => $before,
		);
		return $reading ? $out + array( 'warnings' => $reading ) : $out;
	}

	/**
	 * Restore one allowlisted meta key.
	 *
	 * @param array $d           Payload.
	 * @param int   $snapshot_id Snapshot id.
	 * @param bool  $take        Take a before snapshot.
	 * @return array|WP_Error
	 */
	private static function restore_meta( array $d, $snapshot_id, $take ) {
		$post_id = (int) $d['post_id'];
		$post    = Kapp_MCP_Policy::get_public_post( $post_id, true );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$can = Kapp_MCP_Policy::meta_write_check( $post_id, $d['key'] );
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$before = self::before(
			$take,
			function () use ( $post_id, $d, $snapshot_id ) {
				return self::meta( $post_id, $d['key'], 'before restoring snapshot ' . $snapshot_id );
			}
		);
		if ( is_wp_error( $before ) ) {
			return $before;
		}
		delete_post_meta( $post_id, $d['key'] );
		$failed = 0;
		if ( $d['exists'] ) {
			foreach ( $d['values'] as $v ) {
				if ( false === add_post_meta( $post_id, $d['key'], wp_slash( $v ) ) ) {
					++$failed;
				}
			}
		}
		Kapp_MCP_Divi::clear_cache( $post_id );
		$now = get_post_meta( $post_id, $d['key'], false );
		if ( $failed || count( (array) $now ) !== ( $d['exists'] ? count( $d['values'] ) : 0 ) ) {
			return Kapp_MCP_Policy::error(
				'partial_failure',
				'The meta key was only partly restored.',
				array( 'undo_this_restore' => $before )
			);
		}
		return array(
			'restored'          => $post_id . ':' . $d['key'],
			'undo_this_restore' => $before,
		);
	}

	/**
	 * Restore one allowlisted option.
	 *
	 * @param array $d           Payload.
	 * @param int   $snapshot_id Snapshot id.
	 * @param bool  $take        Take a before snapshot.
	 * @return array|WP_Error
	 */
	private static function restore_option( array $d, $snapshot_id, $take ) {
		$before = self::before(
			$take,
			function () use ( $d, $snapshot_id ) {
				return self::option( $d['name'], 'before restoring snapshot ' . $snapshot_id );
			}
		);
		if ( is_wp_error( $before ) ) {
			return $before;
		}
		if ( $d['exists'] ) {
			update_option( $d['name'], $d['value'] );
		} else {
			delete_option( $d['name'] );
		}
		Kapp_MCP_Divi::clear_cache();
		$missing = new stdClass();
		$now     = get_option( $d['name'], $missing );
		$ok      = $d['exists'] ? ( $now !== $missing && maybe_serialize( $now ) === maybe_serialize( $d['value'] ) ) : ( $now === $missing );
		if ( ! $ok ) {
			return Kapp_MCP_Policy::error(
				'partial_failure',
				'The option was written but does not match the snapshot.',
				array( 'undo_this_restore' => $before )
			);
		}
		return array(
			'restored'          => $d['name'],
			'undo_this_restore' => $before,
		);
	}

	/**
	 * Undo a create_post: move the created post to the trash.
	 *
	 * @param array $d           Payload.
	 * @param int   $snapshot_id Snapshot id.
	 * @param bool  $take        Take a before snapshot.
	 * @return array|WP_Error
	 */
	private static function restore_created( array $d, $snapshot_id, $take ) {
		$post_id = (int) $d['post_id'];
		$post    = Kapp_MCP_Policy::get_public_post( $post_id, true );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		if ( 'trash' === $post->post_status ) {
			return array(
				'restored'          => (string) $post_id,
				'trashed'           => true,
				'noop'              => true,
				'undo_this_restore' => null,
			);
		}
		if ( ! self::has_trash() ) {
			return self::no_trash();
		}
		$before = self::before(
			$take,
			function () use ( $post_id, $snapshot_id ) {
				return self::post( $post_id, 'before restoring snapshot ' . $snapshot_id );
			}
		);
		if ( is_wp_error( $before ) ) {
			return $before;
		}
		wp_trash_post( $post_id );
		$status = get_post_status( $post_id );
		if ( false !== $status && 'trash' !== $status ) {
			return Kapp_MCP_Policy::error( 'write_failed', 'The created post could not be moved to the trash.', array( 'undo_this_restore' => $before ) );
		}
		return array(
			'restored'          => (string) $post_id,
			'trashed'           => true,
			'undo_this_restore' => $before ? $before : null,
		);
	}

	/**
	 * Restore the allowed WooCommerce fields of a product.
	 *
	 * @param array $d           Payload.
	 * @param int   $snapshot_id Snapshot id.
	 * @param bool  $take        Take a before snapshot.
	 * @return array|WP_Error
	 */
	private static function restore_product( array $d, $snapshot_id, $take ) {
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( (int) $d['id'] ) : null;
		if ( ! $product ) {
			return Kapp_MCP_Policy::error( 'not_found', 'Product not found.' );
		}
		$before = self::before(
			$take,
			function () use ( $product, $snapshot_id ) {
				return self::product( $product, 'before restoring snapshot ' . $snapshot_id );
			}
		);
		if ( is_wp_error( $before ) ) {
			return $before;
		}
		$written = Kapp_MCP_Woo::write_fields( $product, $d['fields'] );
		if ( is_wp_error( $written ) ) {
			return Kapp_MCP_Policy::error( 'write_failed', 'The product could not be restored.', array( 'undo_this_restore' => $before ) );
		}
		$mismatch = Kapp_MCP_Woo::compare( (int) $d['id'], $d['fields'] );
		if ( $mismatch ) {
			return Kapp_MCP_Policy::error(
				'partial_failure',
				'The restore was written but these product fields differ from the snapshot: ' . implode( ', ', $mismatch ) . '.',
				array(
					'fields'            => $mismatch,
					'undo_this_restore' => $before,
				)
			);
		}
		return array(
			'restored'          => (string) $d['id'],
			'undo_this_restore' => $before,
		);
	}

	/**
	 * Restore the Additional CSS.
	 *
	 * @param array $d           Payload.
	 * @param int   $snapshot_id Snapshot id.
	 * @param bool  $take        Take a before snapshot.
	 * @return array|WP_Error
	 */
	private static function restore_css( array $d, $snapshot_id, $take ) {
		$post = function_exists( 'wp_get_custom_css_post' ) ? wp_get_custom_css_post( $d['stylesheet'] ) : null;
		if ( ! $post || (int) $post->ID !== (int) $d['post_id'] ) {
			return self::recovery( 'the Additional CSS post changed or is gone' );
		}
		$before = self::before(
			$take,
			function () use ( $post, $snapshot_id ) {
				return self::css( $post, 'before restoring snapshot ' . $snapshot_id );
			}
		);
		if ( is_wp_error( $before ) ) {
			return $before;
		}
		$res = wp_update_custom_css_post( $d['css'], array( 'stylesheet' => $d['stylesheet'] ) );
		Kapp_MCP_Divi::clear_cache();
		if ( function_exists( 'clean_post_cache' ) ) {
			clean_post_cache( (int) $d['post_id'] );
		}
		$now = get_post( (int) $d['post_id'] );
		if ( is_wp_error( $res ) || ! $now || (string) $now->post_content !== $d['css'] ) {
			return Kapp_MCP_Policy::error( 'partial_failure', 'The Additional CSS does not match the snapshot after restoring.', array( 'undo_this_restore' => $before ) );
		}
		return array(
			'restored'          => 'custom_css',
			'undo_this_restore' => $before,
		);
	}
}
