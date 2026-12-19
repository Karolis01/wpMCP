<?php
/**
 * Settings → Guarded MCP: write policy (v0.2 S1), agent user (S2), the newest audit
 * entries (S9), the endpoint and credential-safe client guidance. Changes are
 * saved only through admin-post.php with manage_options and a nonce. This page
 * never collects, stores or shows credentials.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 *
 * @package KappMCP
 */

defined( 'ABSPATH' ) || exit;

/**
 * Settings page.
 */
class Kapp_MCP_Admin {

	/** Nonce action. */
	const NONCE = 'kapp_mcp_save_settings';

	/** Roles offered in the agent-user picker. */
	const AGENT_ROLES = array( 'administrator', 'editor', 'shop_manager', 'author' );

	/** Labels for the write categories. */
	const LABELS = array(
		'content'     => 'Content: edit posts, pages and Divi layouts (update_post, replace_in_post, divi_edit_block, update_post_meta), create drafts, undo content changes.',
		'publish'     => 'Publish: allow status changes to or from published, private or scheduled (with Content or WooCommerce).',
		'woo'         => 'WooCommerce: change name, descriptions, status, prices and stock of existing simple products, undo product changes.',
		'settings'    => 'Settings: change allowlisted options and existing Additional CSS, undo settings changes.',
		'destructive' => 'Destructive: move posts and pages to the trash (never permanent deletion).',
	);

	/**
	 * Register the page.
	 */
	public static function register() {
		add_options_page( 'Guarded MCP', 'Guarded MCP', 'manage_options', 'kapp-mcp', array( __CLASS__, 'render' ) );
	}

	/**
	 * Keep the audit table schema current after updates without reactivation.
	 */
	public static function admin_init() {
		if ( current_user_can( 'manage_options' ) ) {
			Kapp_MCP_Audit::ensure_table();
		}
	}

	/**
	 * Warn administrators when the audit log is not recording (admin_notices).
	 * Warning only: writes still proceed, protected by snapshots and verification.
	 */
	public static function audit_notice() {
		if ( ! current_user_can( 'manage_options' ) || '' === Kapp_MCP_Audit::problem() ) {
			return;
		}
		echo '<div class="notice notice-error"><p><strong>Guarded MCP audit log is not recording.</strong> The audit table is missing or the last write could not be logged, so write attempts may be unaudited. Writes are still allowed and protected by snapshots. Reactivate the plugin or check that the database user may create tables.</p></div>';
	}

	/**
	 * Save the policy and agent user (admin-post.php, POST only).
	 */
	public static function save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html( 'You are not allowed to change Guarded MCP settings.' ), 403 );
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		if ( 'POST' !== $method ) {
			wp_die( esc_html( 'Invalid request.' ), 405 );
		}
		check_admin_referer( self::NONCE );
		$raw = isset( $_POST['kapp_mcp_categories'] ) && is_array( $_POST['kapp_mcp_categories'] )
			? array_map( 'sanitize_key', wp_unslash( $_POST['kapp_mcp_categories'] ) )
			: array();
		update_option( Kapp_MCP_Guard::POLICY_OPTION, Kapp_MCP_Guard::sanitize_policy( $raw ), false );

		$agent = isset( $_POST['kapp_mcp_agent_user'] ) ? absint( wp_unslash( $_POST['kapp_mcp_agent_user'] ) ) : 0;
		if ( $agent && ! get_userdata( $agent ) ) {
			$agent = 0;
		}
		update_option( Kapp_MCP_Guard::AGENT_OPTION, $agent, false );

		set_transient( 'kapp_mcp_saved_' . get_current_user_id(), 1, 60 );
		wp_safe_redirect( admin_url( 'options-general.php?page=kapp-mcp' ) );
		exit;
	}

	/**
	 * Users offered as agent user (plus the current choice).
	 *
	 * @param int $current Current agent user ID.
	 * @return WP_User[]
	 */
	private static function candidates( $current ) {
		$users = get_users(
			array(
				'role__in' => self::AGENT_ROLES,
				'number'   => 200,
				'orderby'  => 'login',
			)
		);
		if ( $current ) {
			$found = false;
			foreach ( $users as $u ) {
				$found = $found || (int) $u->ID === $current;
			}
			$cur = get_userdata( $current );
			if ( ! $found && $cur ) {
				$users[] = $cur;
			}
		}
		return $users;
	}

	/**
	 * Render the page.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$url         = Kapp_MCP_Server::endpoint_url();
		$enabled     = Kapp_MCP_Guard::enabled();
		$agent       = Kapp_MCP_Guard::agent_user();
		$agent_user  = $agent ? get_userdata( $agent ) : false;
		$agent_admin = $agent_user && user_can( $agent_user, 'manage_options' );
		$profile     = $agent_user ? admin_url( 'user-edit.php?user_id=' . (int) $agent . '#application-passwords-section' ) : '';
		$app_pw      = function_exists( 'wp_is_application_passwords_available' ) && wp_is_application_passwords_available();
		$user_app_pw = $app_pw && $agent_user && function_exists( 'wp_is_application_passwords_available_for_user' )
			&& wp_is_application_passwords_available_for_user( $agent_user );
		$audit       = Kapp_MCP_Audit::latest( 50 );
		$visible     = count( Kapp_MCP_Tools::list_for_mcp() );
		$saved       = (bool) get_transient( 'kapp_mcp_saved_' . get_current_user_id() );
		if ( $saved ) {
			delete_transient( 'kapp_mcp_saved_' . get_current_user_id() );
		}
		?>
		<div class="wrap">
			<h1>Guarded MCP <?php echo esc_html( KAPP_MCP_VERSION ); ?></h1>
			<?php if ( $saved ) : ?>
				<div class="notice notice-success"><p>Settings saved.</p></div>
			<?php endif; ?>
			<div class="notice notice-warning"><p><strong>Beta for supervised use.</strong> Test on a staging copy first, keep normal backups and review what the AI client proposes before you confirm it. Everything the tools return is sent to the AI client.</p></div>
			<?php if ( ! $agent_user ) : ?>
				<div class="notice notice-error"><p><strong>No agent user is designated, so every MCP request is refused.</strong> Choose one under "2. Agent user" below.</p></div>
			<?php elseif ( $agent_admin ) : ?>
				<div class="notice notice-warning"><p><strong>The agent user is an administrator. This is not recommended.</strong> Its Application Passwords work only on the Guarded MCP endpoint, but an administrator account can still do anything in its own browser session and through any other credential it has. Use a dedicated Editor or Shop Manager account instead.</p></div>
			<?php endif; ?>

			<h2>1. Write policy</h2>
			<p>
				<?php if ( $enabled ) : ?>
					Enabled write categories: <strong><?php echo esc_html( implode( ', ', $enabled ) ); ?></strong>.
				<?php else : ?>
					<strong>Read-only.</strong> No write category is enabled, so MCP clients can only read.
				<?php endif; ?>
				<?php echo (int) $visible; ?> tools are currently offered to clients. Media upload, the generic REST tool and cache flushing are disabled in this version. No MCP tool can change these settings.
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="kapp_mcp_save_settings" />
				<?php wp_nonce_field( self::NONCE ); ?>
				<fieldset>
					<legend class="screen-reader-text">Write categories</legend>
					<?php foreach ( Kapp_MCP_Guard::WRITE_CATEGORIES as $category ) : ?>
						<p><label>
							<input type="checkbox" name="kapp_mcp_categories[]" value="<?php echo esc_attr( $category ); ?>" <?php checked( in_array( $category, $enabled, true ) ); ?> />
							<?php echo esc_html( self::LABELS[ $category ] ); ?>
						</label></p>
					<?php endforeach; ?>
				</fieldset>

				<h2>2. Agent user</h2>
				<p>Only this one account can connect; administrators have no implicit access. With no agent user, every MCP request is refused. Use a dedicated, less privileged account (for example an Editor for content, or a Shop Manager for content and WooCommerce). An administrator can be chosen, but this is not recommended.</p>
				<p>The agent user's Application Passwords work <strong>only</strong> on the Guarded MCP endpoint: WordPress refuses them on every other REST API route and on XML-RPC. Its browser (cookie) sessions are not affected. Every write still needs that account's own WordPress permission for the object, and HTML is always filtered (no scripts) for MCP requests.</p>
				<p><label for="kapp-mcp-agent-user">Agent user</label>
					<select id="kapp-mcp-agent-user" name="kapp_mcp_agent_user">
						<option value="0" <?php selected( 0, $agent ); ?>>None (MCP disabled)</option>
						<?php foreach ( self::candidates( $agent ) as $u ) : ?>
							<option value="<?php echo (int) $u->ID; ?>" <?php selected( (int) $u->ID, $agent ); ?>><?php echo esc_html( $u->user_login . ' (' . implode( ', ', (array) $u->roles ) . ')' ); ?></option>
						<?php endforeach; ?>
					</select>
				</p>
				<?php submit_button( 'Save settings' ); ?>
			</form>

			<h2>3. Recent write attempts (newest 50)</h2>
			<?php if ( ! $audit ) : ?>
				<p><?php echo '' === Kapp_MCP_Audit::problem() ? 'No write attempts recorded yet.' : 'The audit log is not recording (see the warning at the top of this page).'; ?></p>
			<?php else : ?>
				<table class="widefat striped">
					<thead><tr><th>Time (UTC)</th><th>User</th><th>Credential</th><th>Tool</th><th>Object</th><th>Fields</th><th>Result</th><th>Snapshot</th><th>Rollback</th></tr></thead>
					<tbody>
					<?php foreach ( $audit as $e ) : ?>
						<tr>
							<td><?php echo esc_html( (string) ( $e['time'] ?? '' ) ); ?></td>
							<td><?php echo esc_html( (string) ( $e['user_login'] ?? '' ) . ' #' . (int) ( $e['user_id'] ?? 0 ) ); ?></td>
							<td><?php echo esc_html( '' !== (string) ( $e['app_password'] ?? '' ) ? (string) $e['app_password'] : (string) ( $e['auth'] ?? '' ) ); ?></td>
							<td><?php echo esc_html( (string) ( $e['tool'] ?? '' ) ); ?></td>
							<td><?php echo esc_html( trim( (string) ( $e['object_type'] ?? '' ) . ' ' . (string) ( $e['object_id'] ?? '' ) ) ); ?></td>
							<td><?php echo esc_html( implode( ', ', array_map( 'strval', (array) ( $e['fields'] ?? array() ) ) ) ); ?>
								<?php
								$values = (array) ( $e['values'] ?? array() );
								if ( $values ) {
									echo '<br /><small>' . esc_html( (string) wp_json_encode( $values ) ) . '</small>';
								}
								?>
							</td>
							<td><?php echo esc_html( (string) ( $e['result'] ?? '' ) ); ?></td>
							<td><?php echo isset( $e['snapshot_id'] ) ? (int) $e['snapshot_id'] : ''; ?></td>
							<td><?php echo is_array( $e['rollback'] ?? null ) ? esc_html( ! empty( $e['rollback']['rolled_back'] ) ? 'rolled back' : 'FAILED: ' . (string) ( $e['rollback']['code'] ?? '' ) ) : ''; ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>

			<h2>4. Connect a client</h2>
			<p>Endpoint: <code><?php echo esc_html( $url ); ?></code></p>
			<p>Use HTTPS with certificate verification enabled; do not disable TLS verification.</p>
			<?php if ( ! $app_pw ) : ?>
				<div class="notice notice-error"><p><strong>Application Passwords are unavailable.</strong> Check HTTPS and your site's Application Password policy before connecting a client.</p></div>
			<?php elseif ( $agent_user && ! $user_app_pw ) : ?>
				<div class="notice notice-error"><p><strong>Application Passwords are unavailable for the agent user.</strong> Check that account's Application Password policy before connecting a client.</p></div>
			<?php endif; ?>
			<?php if ( $agent_user ) : ?>
				<p>In the agent user's <a href="<?php echo esc_url( $profile ); ?>">profile → Application Passwords</a>, create a separate, clearly named password for each client connection (the name appears in the log above). A WordPress Application Password authenticates to this site; it is not an OpenAI or Anthropic API key.</p>
			<?php else : ?>
				<p>Designate an agent user first, then create a separate, clearly named Application Password for each client connection in that account's profile.</p>
			<?php endif; ?>
			<p>Put the password only in your local secret manager or a supported masked secret prompt. Never paste it into this page, an AI conversation, a shell command, shell history or a shared configuration file, and do not export it into the environment of a shell that the AI agent itself can use. Follow the current <a href="https://code.claude.com/docs/en/mcp">Claude Code MCP documentation</a> or <a href="https://learn.chatgpt.com/docs/extend/mcp?surface=cli">Codex MCP documentation</a>.</p>
			<p>Be realistic: an AI agent that runs on your computer with shell or file access can usually read any credential stored there. What bounds the damage is that this password works only on the Guarded MCP endpoint and that the write policy above limits what KAPP will do.</p>
			<p>To disconnect, revoke the named Application Password in the same profile and remove its value from your client. This page does not collect, store or show credentials.</p>
		</div>
		<?php
	}
}
