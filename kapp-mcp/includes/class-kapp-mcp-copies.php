<?php
/**
 * Two installed copies of this plugin (the GitHub folder kapp-mcp/ and the
 * WordPress.org-style folder guarded-mcp/).
 *
 * WordPress sees the two folders as two plugins, but both use the same options,
 * tables, snapshots and agent user. This class keeps that safe:
 * - only one copy runs: a second copy loaded in the same request stays inert and
 *   refuses activation (both declare the same classes);
 * - administrators see which other copy is installed and how to remove it safely;
 * - deleting another copy from the Plugins screen while this one is active is
 *   stopped before that copy's uninstaller runs when the uninstaller is older than
 *   SAFE_UNINSTALL_SINCE (older uninstallers erase the shared data).
 * From SAFE_UNINSTALL_SINCE on, uninstall.php itself keeps the shared data while
 * another copy stays installed.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 *
 * @package KappMCP
 */

defined( 'ABSPATH' ) || exit;

/**
 * Detects and guards other installed copies.
 */
class Kapp_MCP_Copies {

	/** Main file names of every packaging of this plugin. */
	const MAIN_FILES = array( 'kapp-mcp.php', 'guarded-mcp.php' );

	/** First version whose uninstall.php keeps the shared data while another copy is installed. */
	const SAFE_UNINSTALL_SINCE = '0.2.0-beta.3';

	/**
	 * Basename of a second, inert copy loaded in this request ('' when none).
	 *
	 * @var string
	 */
	private static $inert = '';

	/**
	 * Whether a plugin basename (folder/main.php) is a copy of this plugin.
	 *
	 * @param string $plugin Plugin basename.
	 * @return bool
	 */
	public static function is_copy( $plugin ) {
		$plugin = (string) $plugin;
		return false !== strpos( $plugin, '/' ) && in_array( basename( $plugin ), self::MAIN_FILES, true );
	}

	/**
	 * Basename of the copy that runs in this request. A copy older than
	 * SAFE_UNINSTALL_SINCE defines no KAPP_MCP_FILE; its main file is kapp-mcp.php.
	 *
	 * @return string
	 */
	public static function running() {
		if ( defined( 'KAPP_MCP_FILE' ) ) {
			return plugin_basename( KAPP_MCP_FILE );
		}
		return defined( 'KAPP_MCP_DIR' ) ? plugin_basename( KAPP_MCP_DIR . '/kapp-mcp.php' ) : 'kapp-mcp/kapp-mcp.php';
	}

	/**
	 * Installed copies other than the supplied basename, read from disk.
	 * Never use get_plugins(): its cached inventory can omit a newly installed
	 * survivor. Inspect the canonical paths and every immediate plugin directory.
	 * Unknown/unreadable discovery is not evidence that the last copy is gone.
	 *
	 * @param string|null $own Excluded basename; defaults to the running copy.
	 * @return array|null Basename => version, or null when discovery is uncertain.
	 */
	public static function others( $own = null ) {
		$own = null === $own ? self::running() : $own;
		clearstatcache(); // A filesystem install may have happened earlier in this request.
		if ( ! defined( 'WP_PLUGIN_DIR' ) || ! is_readable( WP_PLUGIN_DIR ) || ( '\\' !== DIRECTORY_SEPARATOR && ! is_executable( WP_PLUGIN_DIR ) ) ) {
			return null;
		}
		$out = array();
		// These paths must be considered independently of any cached inventory.
		$folders = array( 'kapp-mcp', 'guarded-mcp' );
		$entries = scandir( WP_PLUGIN_DIR );
		if ( false === $entries ) {
			return null;
		}
		foreach ( $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			if ( is_dir( WP_PLUGIN_DIR . '/' . $entry ) ) {
				$folders[] = $entry;
			} elseif ( ! is_file( WP_PLUGIN_DIR . '/' . $entry ) ) {
				return null; // A listed entry whose type cannot be checked is not absent.
			}
		}
		foreach ( array_unique( $folders ) as $folder ) {
			$directory = WP_PLUGIN_DIR . '/' . $folder;
			if ( ! is_dir( $directory ) ) {
				continue;
			}
			if ( ! is_readable( $directory ) || ( '\\' !== DIRECTORY_SEPARATOR && ! is_executable( $directory ) ) ) {
				return null;
			}
			$names = scandir( $directory );
			if ( false === $names ) {
				return null;
			}
			foreach ( self::MAIN_FILES as $main ) {
				$file = $folder . '/' . $main;
				$path = WP_PLUGIN_DIR . '/' . $file;
				if ( $own !== $file && in_array( $main, $names, true ) ) {
					if ( ! is_file( $path ) || ! is_readable( $path ) ) {
						return null;
					}
					if ( ! function_exists( 'get_plugin_data' ) ) {
						require_once ABSPATH . 'wp-admin/includes/plugin.php';
					}
					$out[ $file ] = (string) ( get_plugin_data( $path, false, false )['Version'] ?? '' );
				}
			}
		}
		return $out;
	}

	/**
	 * Whether an installed version's uninstaller keeps the shared data.
	 *
	 * @param string $version Version header.
	 * @return bool
	 */
	public static function safe_uninstaller( $version ) {
		return '' !== (string) $version && version_compare( (string) $version, self::SAFE_UNINSTALL_SINCE, '>=' );
	}

	/**
	 * Register the hooks of the running copy.
	 */
	public static function register() {
		add_filter( 'validate_plugin_requirements', array( __CLASS__, 'activation_requirements' ), 10, 2 );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
		add_action( 'pre_uninstall_plugin', array( __CLASS__, 'guard_uninstall' ), 10, 1 );
	}

	/**
	 * Refuse a second copy before core's activation sandbox includes its PHP.
	 * This core filter (WP 6.9+) also covers WP-CLI's activate_plugin() calls.
	 * The declared runtime floor is WP 7.1; no CLI-specific interception is needed.
	 *
	 * @param bool|WP_Error $requirements Earlier validation result.
	 * @param string        $plugin       Basename being activated.
	 * @return bool|WP_Error Preserved result or a duplicate-copy refusal.
	 */
	public static function activation_requirements( $requirements, $plugin ) {
		if ( true !== $requirements || ! self::is_copy( $plugin ) || self::running() === $plugin ) {
			return $requirements;
		}
		return new WP_Error( 'kapp_mcp_duplicate_copy', 'Guarded MCP was not activated: another copy is running. Deactivate that copy first, then activate this one. Update an old legacy copy in place before deleting it; both copies share settings, snapshots and the audit log.' );
	}

	/**
	 * A second copy loaded in a request where another copy already runs: register
	 * only an activation refusal and a notice, nothing else.
	 *
	 * @param string $file The inert copy's main file.
	 */
	public static function inert( $file ) {
		if ( function_exists( 'register_activation_hook' ) ) {
			register_activation_hook( $file, array( __CLASS__, 'refuse_activation' ) );
		}
		self::$inert = plugin_basename( $file );
		add_action( 'admin_notices', array( __CLASS__, 'inert_notice' ) );
	}

	/**
	 * Activation hook of an inert copy: stop before WordPress records it as active.
	 */
	public static function refuse_activation() {
		$running = self::running();
		wp_die(
			esc_html( 'Guarded MCP was not activated: another copy of this plugin is active (' . $running . '). Deactivate that copy first, then activate this one. Both copies use the same settings, agent user, snapshots and audit log, so nothing is lost by switching.' ),
			'Guarded MCP',
			array(
				'response'  => 409,
				'back_link' => true,
			)
		);
	}

	/**
	 * Notice shown when two copies are active at once (only the first one runs).
	 */
	public static function inert_notice() {
		if ( ! current_user_can( 'activate_plugins' ) || '' === self::$inert ) {
			return;
		}
		$msg = 'Guarded MCP: two copies of this plugin are active (' . self::running() . ' and ' . self::$inert . '). Only ' . self::running() . ' runs. Deactivate the other copy.';
		echo '<div class="notice notice-error"><p>' . esc_html( $msg ) . '</p></div>';
	}

	/**
	 * On the Plugins screen and the settings page: name the other installed copy and
	 * the safe way to remove it.
	 */
	public static function notice() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && ! in_array( (string) $screen->id, array( 'plugins', 'settings_page_kapp-mcp' ), true ) ) {
			return;
		}
		$others = self::others();
		if ( null === $others ) {
			echo '<div class="notice notice-error"><p>' . esc_html( 'Guarded MCP could not verify the installed copies. Do not delete a copy until plugin-directory access is restored and the inventory can be checked. Shared data must be kept while another copy remains.' ) . '</p></div>';
			return;
		}
		foreach ( $others as $file => $version ) {
			$folder = dirname( $file );
			$text   = 'Guarded MCP: another copy of this plugin is installed in wp-content/plugins/' . $folder . '/ (version ' . ( '' === $version ? 'unknown' : $version ) . '). Both copies use the same settings, agent user, snapshots and audit log. ';
			if ( self::safe_uninstaller( $version ) ) {
				$text .= 'Keep that copy deactivated. You can delete it from the Plugins screen: while this copy stays installed, the shared data is kept.';
				$class = 'notice-warning';
			} else {
				$text .= 'Do not delete that copy from the Plugins screen yet: its older uninstaller would erase the shared data, so this plugin blocks that deletion. Safe ways to remove it: (1) update it in place with the ' . self::SAFE_UNINSTALL_SINCE . ' (or later) wpMCP ZIP from GitHub (Plugins > Add New > Upload Plugin, "Replace current with uploaded", do not activate it), then delete it here; or (2) delete the folder wp-content/plugins/' . $folder . '/ with a file manager or SFTP.';
				$class = 'notice-error';
			}
			echo '<div class="notice ' . esc_attr( $class ) . '"><p>' . esc_html( $text ) . '</p></div>';
		}
	}

	/**
	 * Runs (pre_uninstall_plugin) before WordPress includes another plugin's
	 * uninstall.php. When that plugin is an older copy of this one, its uninstaller
	 * would erase the data this copy uses, so stop the deletion before it runs.
	 *
	 * @param string $plugin Basename of the plugin being uninstalled.
	 */
	public static function guard_uninstall( $plugin ) {
		$plugin = (string) $plugin;
		if ( ! self::is_copy( $plugin ) || self::running() === $plugin ) {
			return;
		}
		if ( ! function_exists( 'get_plugin_data' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$path    = WP_PLUGIN_DIR . '/' . $plugin;
		$version = file_exists( $path ) ? (string) ( get_plugin_data( $path, false, false )['Version'] ?? '' ) : '';
		if ( self::safe_uninstaller( $version ) ) {
			return; // Its own uninstall.php sees this copy and keeps the shared data.
		}
		$msg = 'Not deleted: ' . $plugin . ' is an older copy of Guarded MCP (version ' . ( '' === $version ? 'unknown' : $version ) . '). Its uninstaller would erase the settings, snapshots and audit log that the active copy (' . self::running() . ') uses. Nothing was removed. Update that copy to ' . self::SAFE_UNINSTALL_SINCE . ' or later first, or delete its folder with a file manager or SFTP.';
		if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
			wp_send_json_error(
				array(
					'slug'         => dirname( $plugin ),
					'plugin'       => $plugin,
					'errorCode'    => 'kapp_mcp_shared_data',
					'errorMessage' => $msg,
				)
			);
		}
		wp_die(
			esc_html( $msg ),
			'Guarded MCP',
			array(
				'response'  => 409,
				'back_link' => true,
			)
		);
	}
}
