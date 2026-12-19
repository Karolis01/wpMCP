<?php
/**
 * Guarded MCP v0.2 safety core: site write policy, tool categories, agent identity,
 * post-type allowlist, per-object capabilities, conflict detection, the
 * preview/confirmation gate and the kses request scope.
 *
 * The write policy is a site option edited only on Settings → Guarded MCP
 * (manage_options + nonce + POST). Its "kapp_" prefix keeps it outside every
 * option allowlist, and the name is also on the fixed option deny list, so no
 * MCP tool can read or change it. Absent or invalid means read-only.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 *
 * @package KappMCP
 */

defined( 'ABSPATH' ) || exit;

/**
 * Shared safety checks used by Kapp_MCP_Tools::call() and the write tools.
 */
class Kapp_MCP_Guard {

	/** Site option: list of enabled write categories. */
	const POLICY_OPTION = 'kapp_mcp_write_policy';

	/** Site option: the designated agent user ID (0 = none: every MCP request is refused). */
	const AGENT_OPTION = 'kapp_mcp_agent_user';

	/** Write categories an administrator can enable. Order is the display order. */
	const WRITE_CATEGORIES = array( 'content', 'publish', 'woo', 'settings', 'destructive' );

	/** Categories a tool may carry. "restore" follows the snapshot's own category. */
	const TOOL_CATEGORIES = array( 'read', 'content', 'woo', 'settings', 'destructive', 'restore', 'disabled' );

	/** Categories of the built-in tools. These cannot be changed by the kapp_mcp_tools filter. */
	const BUILTIN = array(
		'site_info'          => 'read',
		'list_posts'         => 'read',
		'get_post'           => 'read',
		'search_options'     => 'read',
		'get_option'         => 'read',
		'get_custom_css'     => 'read',
		'list_media'         => 'read',
		'list_snapshots'     => 'read',
		'divi_outline'       => 'read',
		'divi_get_block'     => 'read',
		'divi_find_blocks'   => 'read',
		'divi_validate'      => 'read',
		'divi_theme_builder' => 'read',
		'wc_list_products'   => 'read',
		'wc_get_product'     => 'read',
		'create_post'        => 'content',
		'update_post'        => 'content',
		'replace_in_post'    => 'content',
		'update_post_meta'   => 'content',
		'divi_edit_block'    => 'content',
		'wc_save_product'    => 'woo',
		'update_option'      => 'settings',
		'update_custom_css'  => 'settings',
		'delete_post'        => 'destructive',
		'restore_snapshot'   => 'restore',
		'upload_media'       => 'disabled',
		'wp_rest'            => 'disabled',
		'clear_cache'        => 'disabled',
	);

	/** Post types the generic post tools may reach (whichever exist). */
	const POST_TYPES = array( 'post', 'page', 'et_pb_layout', 'et_header_layout', 'et_body_layout', 'et_footer_layout', 'et_template', 'et_theme_builder', 'product' );

	/** Types readable through generic tools but writable only through their dedicated tool. */
	const READ_ONLY_POST_TYPES = array( 'product' );

	/** Statuses whose entry or exit needs the "publish" category. */
	const PUBLISH_STATUSES = array( 'publish', 'private', 'future' );

	/** Control arguments shared by every write tool (never written themselves). */
	const CONTROL_ARGS = array( 'expected_modified', 'dry_run', 'confirm' );

	/** Longest string shown in full in a preview. */
	const PREVIEW_CHARS = 300;

	// ---- Write policy ----

	/**
	 * Keep only known write categories; anything else means none.
	 *
	 * @param mixed $value Raw option or form value.
	 * @return string[]
	 */
	public static function sanitize_policy( $value ) {
		if ( ! is_array( $value ) ) {
			return array();
		}
		$out = array();
		foreach ( self::WRITE_CATEGORIES as $category ) {
			if ( in_array( $category, $value, true ) ) {
				$out[] = $category;
			}
		}
		return $out;
	}

	/**
	 * Enabled write categories. Absent or invalid option: none (read-only).
	 *
	 * @return string[]
	 */
	public static function enabled() {
		return self::sanitize_policy( get_option( self::POLICY_OPTION, array() ) );
	}

	/**
	 * Whether one write category is enabled.
	 *
	 * @param string $category Category.
	 * @return bool
	 */
	public static function allows( $category ) {
		return in_array( $category, self::enabled(), true );
	}

	/**
	 * The stable refusal for a disabled category. State is unchanged.
	 *
	 * @param string $category Category.
	 * @return WP_Error
	 */
	public static function category_refusal( $category ) {
		return Kapp_MCP_Policy::error(
			'forbidden',
			'Writes in category ' . $category . ' are disabled on this site. A site administrator can enable them under Settings → Guarded MCP.',
			array(
				'reason'   => 'write_disabled',
				'category' => $category,
			)
		);
	}

	/**
	 * Category of a registered tool definition ('' when missing or invalid).
	 *
	 * @param array $tool Tool definition.
	 * @return string
	 */
	public static function category_of( $tool ) {
		$category = is_array( $tool ) && isset( $tool['category'] ) && is_string( $tool['category'] ) ? $tool['category'] : '';
		return in_array( $category, self::TOOL_CATEGORIES, true ) ? $category : '';
	}

	/**
	 * Apply categories after the kapp_mcp_tools filter: built-in tools always keep
	 * their fixed category; other tools keep theirs only when it is valid.
	 *
	 * @param array $tools Filtered registry.
	 * @return array
	 */
	public static function classify( $tools ) {
		$out = array();
		foreach ( (array) $tools as $name => $tool ) {
			if ( ! is_string( $name ) || ! is_array( $tool ) ) {
				continue;
			}
			if ( isset( self::BUILTIN[ $name ] ) ) {
				$tool['category'] = self::BUILTIN[ $name ];
			} else {
				// "restore" is reserved for the built-in restore_snapshot (v0.2 L-4).
				$category         = self::category_of( $tool );
				$tool['category'] = 'restore' === $category ? '' : $category;
			}
			$tool['readonly'] = 'read' === $tool['category'];
			$out[ $name ]     = $tool;
		}
		return $out;
	}

	/**
	 * Whether tools/list shows a tool of this category.
	 *
	 * @param string $category Tool category.
	 * @return bool
	 */
	public static function visible( $category ) {
		if ( 'read' === $category ) {
			return true;
		}
		if ( 'restore' === $category ) {
			return self::allows( 'content' ) || self::allows( 'woo' ) || self::allows( 'settings' );
		}
		if ( in_array( $category, array( 'content', 'woo', 'settings', 'destructive' ), true ) ) {
			return self::allows( $category );
		}
		return false; // disabled, missing or invalid.
	}

	/**
	 * Boundary check made in Kapp_MCP_Tools::call() before arguments are validated.
	 *
	 * @param string $category Tool category.
	 * @return true|WP_Error
	 */
	public static function admit( $category ) {
		if ( '' === $category ) {
			return Kapp_MCP_Policy::error( 'forbidden', 'This tool has no valid Guarded MCP category, so it is disabled.', array( 'reason' => 'no_category' ) );
		}
		if ( 'disabled' === $category ) {
			return Kapp_MCP_Policy::error( 'forbidden', 'This tool is disabled in Guarded MCP v0.2.', array( 'reason' => 'tool_disabled' ) );
		}
		if ( 'read' === $category ) {
			return current_user_can( 'read' ) ? true : Kapp_MCP_Policy::error( 'forbidden', 'This user cannot read this site.' );
		}
		if ( 'restore' === $category ) {
			if ( ! self::visible( 'restore' ) ) {
				return self::category_refusal( 'content' );
			}
			return true; // The snapshot's own category is checked by restore_snapshot.
		}
		return self::allows( $category ) ? true : self::category_refusal( $category );
	}

	// ---- Identity ----

	/**
	 * The designated agent user ID, 0 when none.
	 *
	 * @return int
	 */
	public static function agent_user() {
		$id = get_option( self::AGENT_OPTION, 0 );
		return is_numeric( $id ) && (int) $id > 0 ? (int) $id : 0;
	}

	/**
	 * Install the request-scoped capability filters: during an MCP request nobody
	 * has unfiltered_html or unfiltered_upload, so kses applies to every save (H-3).
	 */
	public static function enter_request() {
		add_filter( 'map_meta_cap', array( __CLASS__, 'deny_unfiltered_meta' ), PHP_INT_MAX, 2 );
		add_filter( 'user_has_cap', array( __CLASS__, 'strip_unfiltered' ), PHP_INT_MAX, 1 );
		if ( function_exists( 'kses_init' ) ) {
			kses_init(); // Re-evaluates unfiltered_html (now false) and installs the kses save filters.
		}
	}

	/**
	 * Map unfiltered_* meta checks to do_not_allow.
	 *
	 * @param array  $caps Primitive caps.
	 * @param string $cap  Requested cap.
	 * @return array
	 */
	public static function deny_unfiltered_meta( $caps, $cap ) {
		return in_array( $cap, array( 'unfiltered_html', 'unfiltered_upload' ), true ) ? array( 'do_not_allow' ) : $caps;
	}

	/**
	 * Remove unfiltered_* from the evaluated user's caps.
	 *
	 * @param array $allcaps Caps.
	 * @return array
	 */
	public static function strip_unfiltered( $allcaps ) {
		if ( is_array( $allcaps ) ) {
			unset( $allcaps['unfiltered_html'], $allcaps['unfiltered_upload'] );
		}
		return $allcaps;
	}

	/**
	 * Capability check with the stable forbidden refusal.
	 *
	 * @param string $cap  Capability.
	 * @param mixed  ...$args Object arguments.
	 * @return true|WP_Error
	 */
	public static function need( $cap, ...$args ) {
		return current_user_can( $cap, ...$args ) ? true : Kapp_MCP_Policy::error( 'forbidden', 'This user lacks the WordPress capability "' . $cap . '" for this object.', array( 'capability' => $cap ) );
	}

	/**
	 * Primitive capability a post type uses for an action (create_posts, publish_posts).
	 *
	 * @param string $type   Post type.
	 * @param string $action Key of the post type's cap object.
	 * @return string
	 */
	public static function type_cap( $type, $action ) {
		if ( function_exists( 'get_post_type_object' ) ) {
			$obj = get_post_type_object( $type );
			if ( $obj && isset( $obj->cap->$action ) ) {
				return (string) $obj->cap->$action;
			}
		}
		return 'create_posts' === $action ? 'edit_posts' : $action;
	}

	// ---- Post types ----

	/**
	 * Allowlisted post types that exist. The kapp_mcp_post_types filter can only remove.
	 *
	 * @return string[]
	 */
	public static function post_types() {
		$types = array();
		foreach ( self::POST_TYPES as $type ) {
			if ( ! function_exists( 'post_type_exists' ) || post_type_exists( $type ) ) {
				$types[] = $type;
			}
		}
		$filtered = apply_filters( 'kapp_mcp_post_types', $types );
		return is_array( $filtered ) ? array_values( array_intersect( $types, $filtered ) ) : $types;
	}

	/**
	 * Whether a generic post tool may touch this type.
	 *
	 * @param string $type  Post type.
	 * @param bool   $write Write access.
	 * @return bool
	 */
	public static function type_allowed( $type, $write = false ) {
		$type = (string) $type;
		if ( ! in_array( $type, self::post_types(), true ) ) {
			return false;
		}
		return ! $write || ! in_array( $type, self::READ_ONLY_POST_TYPES, true );
	}

	/**
	 * Whether the current user may read a post (published, or read_post for others).
	 *
	 * @param WP_Post $p Post.
	 * @return bool
	 */
	public static function can_read_post( $p ) {
		if ( 'publish' === $p->post_status ) {
			return true;
		}
		return (bool) current_user_can( 'read_post', (int) $p->ID );
	}

	/**
	 * Whether a status change needs the publish category.
	 *
	 * @param string $from Current status ('' when creating).
	 * @param string $to   New status.
	 * @return bool
	 */
	public static function involves_publish( $from, $to ) {
		if ( $from === $to ) {
			return false;
		}
		return in_array( $from, self::PUBLISH_STATUSES, true ) || in_array( $to, self::PUBLISH_STATUSES, true );
	}

	/**
	 * Publish gate: category plus publish capability.
	 *
	 * @param string $type Post type.
	 * @param int    $id   Post ID (0 when creating).
	 * @return true|WP_Error
	 */
	public static function publish_gate( $type, $id ) {
		if ( ! self::allows( 'publish' ) ) {
			return self::category_refusal( 'publish' );
		}
		return $id ? self::need( 'publish_post', (int) $id ) : self::need( self::type_cap( $type, 'publish_posts' ) );
	}

	// ---- Conflict detection (S7) ----

	/**
	 * Schema for expected_modified.
	 *
	 * @return array
	 */
	public static function expected_schema() {
		return array(
			'type'        => 'string',
			'description' => 'Required for changes to an existing object: the exact modified_gmt from your last read (get_post, list_posts, wc_get_product, get_custom_css). A mismatch returns stale_revision and nothing is written.',
			'maxLength'   => 100,
		);
	}

	/**
	 * Shared control properties for every write tool.
	 *
	 * @param bool $needs_modified Whether expected_modified applies.
	 * @return array
	 */
	public static function control_props( $needs_modified = true ) {
		$props = array(
			'dry_run' => array(
				'type'        => 'boolean',
				'description' => 'Validate and return a preview {object, type, fields: {name: {from, to}}} without writing or snapshotting.',
			),
			'confirm' => array(
				'type'        => 'boolean',
				'description' => 'Required for consequential changes (prices, stock, status, trash, replace_all, settings, restore); without it they return approval_required with the preview.',
			),
		);
		if ( $needs_modified ) {
			$props['expected_modified'] = self::expected_schema();
		}
		return $props;
	}

	/**
	 * Require expected_modified and compare it with the current token.
	 *
	 * @param array  $a       Arguments.
	 * @param string $current Current modified token.
	 * @return true|WP_Error invalid_input when missing, stale_revision on mismatch.
	 */
	public static function check_modified( $a, $current ) {
		if ( ! isset( $a['expected_modified'] ) || ! is_string( $a['expected_modified'] ) || '' === $a['expected_modified'] ) {
			return Kapp_MCP_Policy::error(
				'invalid_input',
				'expected_modified is required: pass the modified_gmt value from your last read of this object.',
				array(
					'field'            => 'expected_modified',
					'current_modified' => (string) $current,
				)
			);
		}
		if ( $a['expected_modified'] !== (string) $current ) {
			return Kapp_MCP_Policy::error(
				'stale_revision',
				'The object changed since your last read; nothing was written. Read it again and retry.',
				array( 'current_modified' => (string) $current )
			);
		}
		return true;
	}

	// ---- Preview and confirmation (S8) ----

	/**
	 * Bounded preview value: long strings become a length plus a prefix.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	public static function preview_value( $value ) {
		if ( is_string( $value ) ) {
			$len = function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : strlen( $value );
			if ( $len > self::PREVIEW_CHARS ) {
				return array(
					'chars'  => $len,
					'sha256' => hash( 'sha256', $value ),
					'start'  => function_exists( 'mb_substr' ) ? mb_substr( $value, 0, 120, 'UTF-8' ) : substr( $value, 0, 120 ),
				);
			}
			return $value;
		}
		if ( is_array( $value ) || is_object( $value ) ) {
			$json = wp_json_encode( $value );
			return is_string( $json ) && strlen( $json ) > self::PREVIEW_CHARS ? array(
				'bytes'  => strlen( $json ),
				'sha256' => hash( 'sha256', $json ),
			) : $value;
		}
		return $value;
	}

	/**
	 * Build a preview.
	 *
	 * @param string $object_id Object id or name.
	 * @param string $type      Object type.
	 * @param array  $fields    name => array( from, to ).
	 * @return array
	 */
	public static function preview( $object_id, $type, array $fields ) {
		$out = array();
		foreach ( $fields as $name => $pair ) {
			$out[ $name ] = array(
				'from' => self::preview_value( $pair[0] ),
				'to'   => self::preview_value( $pair[1] ),
			);
		}
		return array(
			'object' => $object_id,
			'type'   => $type,
			'fields' => $out ? $out : new stdClass(),
		);
	}

	/**
	 * Dry run and confirmation gate. Returns null when the write may proceed.
	 *
	 * @param array $a             Arguments.
	 * @param array $preview       Preview.
	 * @param bool  $consequential Whether confirm=true is required.
	 * @return array|WP_Error|null
	 */
	public static function gate( array $a, array $preview, $consequential ) {
		if ( ! empty( $a['dry_run'] ) ) {
			return array(
				'dry_run'          => true,
				'preview'          => $preview,
				'requires_confirm' => (bool) $consequential,
			);
		}
		if ( $consequential && true !== ( $a['confirm'] ?? null ) ) {
			return Kapp_MCP_Policy::error(
				'approval_required',
				'This change needs explicit confirmation. Show the preview to the user; if they approve, repeat the call with confirm=true.',
				array( 'preview' => $preview )
			);
		}
		return null;
	}

	// ---- kses pre-check (S2) ----

	/** Post field => save filters core applies to it in sanitize_post( 'db' ). */
	const SAVE_FILTERS = array(
		'post_content'          => array( 'pre_post_content', 'content_save_pre' ),
		'post_title'            => array( 'pre_post_title', 'title_save_pre' ),
		'post_excerpt'          => array( 'pre_post_excerpt', 'excerpt_save_pre' ),
		'post_content_filtered' => array( 'pre_post_content_filtered', 'content_filtered_save_pre' ),
	);

	/**
	 * Stored fields that wp_update_post(), wp_trash_post(), wp_untrash_post() and
	 * the WooCommerce product save re-run through the save filters, whether or not
	 * the request touched them (v0.2 H-1).
	 */
	const RECORD_FIELDS = array( 'post_title', 'post_content', 'post_excerpt', 'post_content_filtered' );

	/** URL schemes refused inside HTML/block comments, matched after normalisation (v0.2 M-1). */
	const BAD_URL_RE = '/javascript:|vbscript:|data:text\/html/';

	/**
	 * What the site's save filters (kses) would store for one post field value.
	 * The single definition of "kses would alter": kses_check() and the
	 * write_readiness diagnostic both use it.
	 *
	 * @param string $field Post field (a key of SAVE_FILTERS).
	 * @param string $value Raw value.
	 * @return string
	 */
	public static function filtered_value( $field, $value ) {
		$filtered = wp_slash( $value );
		foreach ( self::SAVE_FILTERS[ $field ] as $hook ) {
			$filtered = apply_filters( $hook, $filtered ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- core save filters listed in SAVE_FILTERS.
		}
		return wp_unslash( $filtered );
	}

	/**
	 * Refuse values the site's save filters (kses) would change, before anything
	 * is written. Divi/Gutenberg block attribute JSON that escapes <, >, & and --
	 * passes unchanged; scripts and disallowed HTML do not.
	 *
	 * @param array $fields post field => intended value.
	 * @return true|WP_Error
	 */
	public static function kses_check( array $fields ) {
		foreach ( $fields as $field => $value ) {
			if ( ! isset( self::SAVE_FILTERS[ $field ] ) || ! is_string( $value ) ) {
				continue;
			}
			if ( self::filtered_value( $field, $value ) !== $value ) {
				return Kapp_MCP_Policy::error(
					'invalid_input',
					'Not saved: the site\'s HTML filter (kses) would change this value, for example by removing a script or disallowed HTML, or by encoding a bare & as &amp;. Send the value exactly as it should be stored.',
					array(
						'field'  => self::field_name( $field ),
						'reason' => 'kses_would_alter',
					)
				);
			}
			if ( self::comment_has_bad_url( $value ) || self::shortcode_has_bad_url( $value ) ) {
				return Kapp_MCP_Policy::error(
					'invalid_input',
					'Not saved: a block, HTML comment or shortcode attribute in this value contains a javascript:, vbscript: or data:text/html URL. These are never accepted through KAPP.',
					array(
						'field'  => self::field_name( $field ),
						'reason' => 'unsafe_url_scheme',
					)
				);
			}
		}
		return true;
	}

	/**
	 * The stored fields of a post that every save re-filters.
	 *
	 * @param WP_Post $p Post.
	 * @return array post field => raw stored value.
	 */
	public static function stored_record( $p ) {
		$out = array();
		foreach ( self::RECORD_FIELDS as $field ) {
			$out[ $field ] = isset( $p->$field ) ? (string) $p->$field : '';
		}
		return $out;
	}

	/**
	 * Full-record pre-check (v0.2 H-1, RC F-B/F-C). Core re-sanitizes the WHOLE
	 * stored record on every save, and every accepted write must be restorable
	 * from its snapshot. So the object's CURRENT stored record is checked first,
	 * in full, including the current values of the fields the request replaces:
	 * if the save filters would change any of them, the object is read-only
	 * through KAPP (reason kses_would_alter_existing) and nothing is written. Then
	 * the requested values get the kses_check() refusal (kses_would_alter).
	 *
	 * @param array $current  Stored record (post field => raw value).
	 * @param array $intended Post fields the write sets (other keys are ignored).
	 * @param array $names    Optional post field => tool-facing field name.
	 * @return true|WP_Error invalid_input.
	 */
	public static function record_check( array $current, array $intended, array $names = array() ) {
		$existing  = array_intersect_key( $current, array_flip( self::RECORD_FIELDS ) );
		$requested = array_intersect_key( $intended, array_flip( self::RECORD_FIELDS ) );
		foreach ( array( $existing, $requested ) as $i => $fields ) {
			$check = self::kses_check( $fields );
			if ( ! is_wp_error( $check ) ) {
				continue;
			}
			$data  = (array) $check->get_error_data();
			$field = 'post_' . $data['field'];
			if ( ! isset( self::SAVE_FILTERS[ $field ] ) ) {
				$field = $data['field'];
			}
			$data['field'] = $names[ $field ] ?? $data['field'];
			if ( 1 === $i ) {
				return Kapp_MCP_Policy::error( 'invalid_input', $check->get_error_message(), $data );
			}
			$data['reason'] = 'kses_would_alter_existing';
			return Kapp_MCP_Policy::error(
				'invalid_input',
				'Not saved: the stored ' . $data['field'] . ' of this object contains markup that cannot be safely saved through KAPP (WordPress would filter or change it on any save, so a KAPP change could not be undone). This object is read-only through KAPP. Edit this object in WordPress instead. Nothing was written.',
				$data
			);
		}
		return true;
	}

	/**
	 * Whether a page template value is "default" or a template the active theme
	 * offers for the post type (the same list core validates against on save).
	 *
	 * @param mixed        $template  Requested _wp_page_template value.
	 * @param string       $post_type Post type.
	 * @param WP_Post|null $post      Existing post, if any.
	 * @param string       $field     Tool-facing field name.
	 * @return true|WP_Error invalid_input, reason invalid_template.
	 */
	public static function template_check( $template, $post_type, $post = null, $field = 'template' ) {
		if ( 'default' === $template ) {
			return true;
		}
		$offered = self::offered_templates( $post_type, $post );
		if ( is_string( $template ) && '' !== $template && isset( $offered[ $template ] ) ) {
			return true;
		}
		return Kapp_MCP_Policy::error(
			'invalid_input',
			'Invalid page template: use "default" or a template the active theme offers for ' . $post_type . ( $offered ? ' (' . implode( ', ', array_slice( array_map( 'strval', array_keys( $offered ) ), 0, 20 ) ) . ')' : ' (this theme offers none)' ) . '. Nothing was written.',
			array(
				'field'  => $field,
				'reason' => 'invalid_template',
			)
		);
	}

	/**
	 * Refuse a write that would re-save a post whose STORED page template the
	 * active theme no longer offers: core writes the row and only then returns
	 * invalid_page_template (or silently resets the template), so such a save can
	 * never succeed cleanly (RC F-A). update_post_meta does not re-save the post,
	 * so it stays available to set a valid template.
	 *
	 * @param WP_Post $p Post.
	 * @return true|WP_Error invalid_input, reason invalid_stored_template.
	 */
	public static function stored_template_check( $p ) {
		$stored = get_post_meta( (int) $p->ID, '_wp_page_template', true );
		if ( '' === $stored || 'default' === $stored || ( is_string( $stored ) && isset( self::offered_templates( $p->post_type, $p )[ $stored ] ) ) ) {
			return true;
		}
		return Kapp_MCP_Policy::error(
			'invalid_input',
			'Not saved: the stored page template of this object is not offered by the active theme, so WordPress would report an error on any save. Set a valid template first with update_post_meta (_wp_page_template = "default" or a template the theme offers). Nothing was written.',
			array(
				'field'  => 'template',
				'reason' => 'invalid_stored_template',
			)
		);
	}

	/**
	 * Templates the active theme offers for a post type (file => name).
	 *
	 * @param string       $post_type Post type.
	 * @param WP_Post|null $post      Existing post, if any.
	 * @return array
	 */
	public static function offered_templates( $post_type, $post = null ) {
		if ( ! function_exists( 'wp_get_theme' ) ) {
			return array();
		}
		$theme = wp_get_theme();
		return $theme ? (array) $theme->get_page_templates( $post, (string) $post_type ) : array();
	}

	/**
	 * Whether any HTML/block comment (where kses never checks URLs, for example
	 * Divi or block attribute JSON) holds a javascript:, vbscript: or
	 * data:text/html URL after normalisation (v0.2 M-1).
	 *
	 * @param string $value Value.
	 * @return bool
	 */
	public static function comment_has_bad_url( $value ) {
		return null !== self::comment_bad_url_at( $value );
	}

	/**
	 * Byte offset of the first comment that comment_has_bad_url() flags.
	 *
	 * @param string $value Value.
	 * @return int|null Null when no comment is flagged.
	 */
	public static function comment_bad_url_at( $value ) {
		if ( ! is_string( $value ) || false === strpos( $value, '<!--' ) ) {
			return null;
		}
		preg_match_all( '/<!--(.*?)(?:-->|\z)/s', $value, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
		foreach ( $m as $comment ) {
			if ( preg_match( self::BAD_URL_RE, self::normalise_url_text( $comment[1][0] ) ) ) {
				return (int) $comment[0][1];
			}
		}
		return null;
	}

	/**
	 * Whether a shortcode attribute value (Divi 4 stores buttons and links as
	 * shortcodes, which kses does not inspect) STARTS with javascript:,
	 * vbscript: or data:text/html after the same normalisation as comments
	 * (v0.2.0-beta.2 N-1). Only attribute values are checked, so prose and
	 * shortcode content that merely mention a scheme pass.
	 *
	 * @param string $value Value.
	 * @return bool
	 */
	public static function shortcode_has_bad_url( $value ) {
		return null !== self::shortcode_bad_url_at( $value );
	}

	/**
	 * Byte offset of the first shortcode that shortcode_has_bad_url() flags.
	 *
	 * @param string $value Value.
	 * @return int|null Null when no shortcode is flagged.
	 */
	public static function shortcode_bad_url_at( $value ) {
		$end = is_string( $value ) ? strrpos( $value, ']' ) : false;
		if ( false === $end ) {
			return null;
		}
		// Cut at the last "]" so every "[" has a closing bracket and the scan stays linear.
		preg_match_all( '/\[[A-Za-z][\w-]*\s[^\]]*\]/', substr( $value, 0, $end + 1 ), $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
		foreach ( $tags as $tag ) {
			preg_match_all( '/[A-Za-z_][\w:-]*\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'\]]+))/', $tag[0][0], $attrs, PREG_SET_ORDER );
			foreach ( $attrs as $attr ) {
				$text = implode( '', array_slice( $attr, 1 ) );
				if ( preg_match( '/^(?:javascript:|vbscript:|data:text\/html)/', self::normalise_url_text( $text ) ) ) {
					return (int) $tag[0][1];
				}
			}
		}
		return null;
	}

	/**
	 * Byte offset of the first unsafe-URL comment or shortcode attribute, for the
	 * write_readiness diagnostic. Built from the same two checks kses_check() uses
	 * (comment_has_bad_url() and shortcode_has_bad_url() wrap the same scans).
	 *
	 * @param string $value Value.
	 * @return int|null Null when the value has none.
	 */
	public static function bad_url_at( $value ) {
		$at = array_filter(
			array( self::comment_bad_url_at( $value ), self::shortcode_bad_url_at( $value ) ),
			static function ( $v ) {
				return null !== $v;
			}
		);
		return $at ? min( $at ) : null;
	}

	/**
	 * Decode JSON escapes, HTML entities (also without ";") and percent-encoding
	 * until stable, then lower-case and drop whitespace and control characters, so
	 * "Java&#x09;Script\u003a" and friends compare as "javascript:".
	 *
	 * @param string $s Text.
	 * @return string
	 */
	public static function normalise_url_text( $s ) {
		$chr = static function ( $code ) {
			return $code >= 0 && $code < 0x80 ? chr( $code ) : '?';
		};
		for ( $i = 0; $i < 8; $i++ ) {
			$prev = $s;
			$s    = preg_replace_callback(
				'/\\\\u([0-9a-fA-F]{4})/',
				static function ( $x ) use ( $chr ) {
					return $chr( hexdec( $x[1] ) );
				},
				$s
			);
			$s    = strtr(
				$s,
				array(
					'\\/' => '/',
					'\\t' => "\t",
					'\\n' => "\n",
					'\\r' => "\r",
					'\\b' => ' ',
					'\\f' => ' ',
					'\\"' => '"',
				)
			);
			$s    = preg_replace_callback(
				'/&#(x[0-9a-f]+|[0-9]+);?/i',
				static function ( $x ) use ( $chr ) {
					$n = 'x' === strtolower( $x[1][0] ) ? hexdec( substr( $x[1], 1 ) ) : (int) $x[1];
					return $chr( strlen( $x[1] ) > 8 ? -1 : $n );
				},
				$s
			);
			$s    = rawurldecode( html_entity_decode( $s, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			if ( $s === $prev ) {
				break;
			}
		}
		return (string) preg_replace( '/[\x00-\x20\x7f]+/', '', strtolower( $s ) );
	}

	/**
	 * Tool-facing name of a post field.
	 *
	 * @param string $field Post field.
	 * @return string
	 */
	public static function field_name( $field ) {
		return 0 === strpos( $field, 'post_' ) ? substr( $field, 5 ) : $field;
	}
}
