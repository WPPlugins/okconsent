<?php
/**
 * Plugin settings: storage, validation and the settings page.
 *
 * @package OKConsent
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The site ID, the delivery base URL and the server-side blocking switch.
 */
class OKConsent_Settings {

	/**
	 * Name of the option that holds all settings.
	 */
	const OPTION = 'okconsent_settings';

	/**
	 * Where the published script and configuration are served from.
	 *
	 * The only place the default lives.
	 */
	const DEFAULT_CDN_BASE = 'https://cdn.okconsent.com';

	/**
	 * The install source this plugin names in the script's address (`?src=`),
	 * one of the install sources OKConsent knows.
	 */
	const INSTALL_SOURCE = 'wordpress-plugin';

	/**
	 * Settings page slug.
	 */
	const PAGE = 'okconsent';

	/**
	 * Settings group (for the Settings API).
	 */
	const GROUP = 'okconsent_settings_group';

	/**
	 * Hooks the admin side.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'add_page' ) );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_post_okconsent_refresh_rules', array( __CLASS__, 'handle_refresh' ) );
		add_action( 'admin_notices', array( __CLASS__, 'missing_site_id_notice' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( OKCONSENT_FILE ), array( __CLASS__, 'action_links' ) );
		add_action( 'update_option_' . self::OPTION, array( 'OKConsent_Rules', 'refresh' ) );
		add_action( 'add_option_' . self::OPTION, array( 'OKConsent_Rules', 'refresh' ) );
	}

	/**
	 * Default values.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'site_id'         => '',
			'cdn_base'        => '',
			'server_blocking' => 1,
		);
	}

	/**
	 * The stored settings, completed with defaults.
	 *
	 * @return array
	 */
	public static function all() {
		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		return array_merge( self::defaults(), $stored );
	}

	/**
	 * Whether a value is a usable site ID.
	 *
	 * @param mixed $value Candidate.
	 * @return bool
	 */
	public static function is_valid_site_id( $value ) {
		return is_string( $value ) && 1 === preg_match( '/^[A-Za-z0-9_-]{1,64}\z/', $value );
	}

	/**
	 * The configured site ID, or an empty string.
	 *
	 * @return string
	 */
	public static function site_id() {
		$id = self::all()['site_id'];
		return self::is_valid_site_id( $id ) ? $id : '';
	}

	/**
	 * Whether enqueued scripts are blocked on the server.
	 *
	 * @return bool
	 */
	public static function server_blocking() {
		return ! empty( self::all()['server_blocking'] );
	}

	/**
	 * Base URL of the delivery network, without a trailing slash.
	 *
	 * @return string
	 */
	public static function cdn_base() {
		// A stored value is checked again here: whatever got into the database
		// (an import, a direct edit) never reaches a page or a request unchecked.
		$base = self::validate_cdn_base( self::all()['cdn_base'] );
		if ( '' === $base ) {
			$base = self::DEFAULT_CDN_BASE;
		}
		/**
		 * Filters the base URL the script and the configuration are loaded from.
		 * Code-level escape hatch (for example for a staging setup in wp-config);
		 * the value is not checked.
		 *
		 * @param string $base URL without a trailing slash.
		 */
		$base = apply_filters( 'okconsent_cdn_base', $base );
		return untrailingslashit( (string) $base );
	}

	/**
	 * Checks a delivery URL: absolute, https, with a host, and without
	 * credentials, query or fragment. A path is allowed (a CDN prefix).
	 *
	 * @param mixed $value Candidate.
	 * @return string The URL without a trailing slash, or an empty string if it is not acceptable.
	 */
	public static function validate_cdn_base( $value ) {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$value = trim( $value );
		// Control characters, spaces, quotes, angle brackets, backslashes, and any
		// query or fragment marker (even an empty one).
		if ( '' === $value || 1 === preg_match( '/[\x00-\x20\x7f#?\\\\"\'`<>{}|^]/', $value ) ) {
			return '';
		}
		$parts = wp_parse_url( $value );
		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) ) {
			return '';
		}
		if ( 'https' !== strtolower( $parts['scheme'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return '';
		}
		if ( 1 !== preg_match( '/^(?:[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?\.)*[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?$/', $parts['host'] ) ) {
			return '';
		}
		return untrailingslashit( $value );
	}

	/**
	 * URL of the site's script, or an empty string without a site ID.
	 *
	 * @return string
	 */
	public static function script_url() {
		$id = self::site_id();
		return '' === $id ? '' : self::cdn_base() . '/s/' . rawurlencode( $id ) . '.js';
	}

	/**
	 * URL of the site's script as the page loads it: the stable address plus the
	 * install source (`?src=wordpress-plugin`), which the service's own scan
	 * reads to count installs per channel and which changes nothing about what is
	 * served. Empty without a site ID.
	 *
	 * @return string
	 */
	public static function script_tag_url() {
		$url = self::script_url();
		return '' === $url ? '' : $url . '?src=' . self::INSTALL_SOURCE;
	}

	/**
	 * URL of the published configuration the blocking rules come from.
	 *
	 * @return string
	 */
	public static function rules_url() {
		$id = self::site_id();
		if ( '' === $id ) {
			return '';
		}
		$url = self::cdn_base() . '/s/' . rawurlencode( $id ) . '.json';
		/**
		 * Filters the URL the blocking rules are fetched from.
		 *
		 * @param string $url Configuration URL.
		 */
		return (string) apply_filters( 'okconsent_rules_url', $url );
	}

	/**
	 * Cleans submitted settings.
	 *
	 * @param mixed $input Raw input.
	 * @return array
	 */
	public static function sanitize( $input ) {
		$input = is_array( $input ) ? $input : array();
		$clean = self::defaults();

		$stored = self::all();

		// An invalid site ID typed over a working one leaves the working one in place.
		$site_id = isset( $input['site_id'] ) && is_string( $input['site_id'] ) ? trim( sanitize_text_field( wp_unslash( $input['site_id'] ) ) ) : '';
		if ( '' !== $site_id && ! self::is_valid_site_id( $site_id ) ) {
			add_settings_error(
				self::OPTION,
				'okconsent_site_id',
				__( 'The site ID may only contain letters, digits, hyphens and underscores (up to 64 characters). The previous value was kept.', 'okconsent' )
			);
			$site_id = self::site_id();
		}
		$clean['site_id'] = $site_id;

		$clean['cdn_base'] = self::sanitize_cdn_base( $input, is_string( $stored['cdn_base'] ) ? $stored['cdn_base'] : '' );

		$clean['server_blocking'] = empty( $input['server_blocking'] ) ? 0 : 1;

		return $clean;
	}

	/**
	 * Decides what happens to a submitted delivery URL. The URL decides where
	 * the script every visitor runs comes from, so only someone who may publish
	 * arbitrary scripts (`unfiltered_html`) can set one other than the default.
	 *
	 * @param array  $input Submitted settings.
	 * @param string $old   The stored value.
	 * @return string The value to store: empty for the default.
	 */
	private static function sanitize_cdn_base( array $input, $old ) {
		if ( ! array_key_exists( 'cdn_base', $input ) || ! is_string( $input['cdn_base'] ) ) {
			return $old;
		}
		$raw = trim( wp_unslash( $input['cdn_base'] ) );
		if ( '' === $raw ) {
			return '';
		}
		if ( $raw === $old ) {
			return $old;
		}
		$valid = self::validate_cdn_base( $raw );
		if ( '' === $valid ) {
			add_settings_error(
				self::OPTION,
				'okconsent_cdn_base',
				__( 'The script address must be an absolute https address without credentials, a question mark or #. The previous value was kept.', 'okconsent' )
			);
			return $old;
		}
		if ( self::DEFAULT_CDN_BASE === $valid ) {
			return '';
		}
		if ( ! current_user_can( 'unfiltered_html' ) ) {
			add_settings_error(
				self::OPTION,
				'okconsent_cdn_base_cap',
				__( 'Only users who may publish unfiltered HTML can change the script address. The previous value was kept.', 'okconsent' )
			);
			return $old;
		}
		return $valid;
	}

	/**
	 * Adds the page under Settings.
	 *
	 * @return void
	 */
	public static function add_page() {
		add_options_page(
			__( 'OKConsent', 'okconsent' ),
			__( 'OKConsent', 'okconsent' ),
			'manage_options',
			self::PAGE,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * Registers the setting (the Settings API checks the nonce and capability).
	 *
	 * @return void
	 */
	public static function register() {
		register_setting(
			self::GROUP,
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
				'default'           => self::defaults(),
			)
		);
	}

	/**
	 * Adds a Settings link on the plugins screen.
	 *
	 * @param array $links Existing links.
	 * @return array
	 */
	public static function action_links( $links ) {
		$url = admin_url( 'options-general.php?page=' . self::PAGE );
		array_unshift(
			$links,
			'<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'okconsent' ) . '</a>'
		);
		return $links;
	}

	/**
	 * Tells administrators that no banner shows until a site ID is set.
	 *
	 * @return void
	 */
	public static function missing_site_id_notice() {
		if ( ! current_user_can( 'manage_options' ) || '' !== self::site_id() ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->id, array( 'plugins', 'settings_page_' . self::PAGE ), true ) ) {
			return;
		}
		$url = admin_url( 'options-general.php?page=' . self::PAGE );
		printf(
			'<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
			esc_html__( 'OKConsent does nothing until you enter your site ID.', 'okconsent' ),
			esc_url( $url ),
			esc_html__( 'Open the settings', 'okconsent' )
		);
	}

	/**
	 * Refreshes the blocking rules on request (admin-post, nonce and capability checked).
	 *
	 * @return void
	 */
	public static function handle_refresh() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'okconsent' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'okconsent_refresh_rules' );
		OKConsent_Rules::refresh();
		wp_safe_redirect( add_query_arg( 'okconsent_refreshed', '1', admin_url( 'options-general.php?page=' . self::PAGE ) ) );
		exit;
	}

	/**
	 * A sentence about the state of the blocking rules.
	 *
	 * @return string Plain text.
	 */
	public static function rules_status() {
		if ( '' === self::site_id() ) {
			return __( 'Enter a site ID first.', 'okconsent' );
		}
		if ( ! self::server_blocking() ) {
			return __( 'Server-side blocking is switched off. The consent script in the browser still holds back matching scripts and embeds.', 'okconsent' );
		}
		$state = OKConsent_Rules::state();
		if ( null === $state || empty( $state['fetched'] ) ) {
			$error = is_array( $state ) && ! empty( $state['error'] ) ? $state['error'] : '';
			if ( '' === $error ) {
				return __( 'Not loaded yet. They load with the next page view.', 'okconsent' );
			}
			return sprintf(
				/* translators: %s: short error code, for example http_status. */
				__( 'The rules could not be loaded (%s). Matching scripts and embeds are held back only by the consent script in the browser. The plugin tries again automatically; use the button below to try now.', 'okconsent' ),
				$error
			);
		}
		$count = count( $state['rules'] );
		return sprintf(
			/* translators: 1: number of rules, 2: time ago, for example "4 minutes". */
			_n( '%1$d rule loaded, %2$s ago.', '%1$d rules loaded, %2$s ago.', $count, 'okconsent' ),
			$count,
			human_time_diff( (int) $state['fetched'] )
		);
	}

	/**
	 * Renders the settings page.
	 *
	 * @return void
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$settings = self::all();
		$name     = self::OPTION;
		?>
		<div class="wrap">
			<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>
			<?php // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only decides whether to show a notice. ?>
			<?php if ( isset( $_GET['okconsent_refreshed'] ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Blocking rules refreshed.', 'okconsent' ); ?></p></div>
			<?php endif; ?>
			<form method="post" action="options.php">
				<?php settings_fields( self::GROUP ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="okconsent-site-id"><?php esc_html_e( 'Site ID', 'okconsent' ); ?></label></th>
						<td>
							<input name="<?php echo esc_attr( $name ); ?>[site_id]" id="okconsent-site-id" type="text" class="regular-text code" maxlength="64" value="<?php echo esc_attr( $settings['site_id'] ); ?>" autocomplete="off" />
							<p class="description"><?php esc_html_e( 'You can find your site ID in your OKConsent dashboard.', 'okconsent' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Server-side blocking', 'okconsent' ); ?></th>
						<td>
							<label for="okconsent-server-blocking">
								<input name="<?php echo esc_attr( $name ); ?>[server_blocking]" id="okconsent-server-blocking" type="checkbox" value="1" <?php checked( ! empty( $settings['server_blocking'] ) ); ?> />
								<?php esc_html_e( 'Hold back scripts and embeds that need consent before the page is sent to the browser', 'okconsent' ); ?>
							</label>
							<p class="description"><?php esc_html_e( 'Uses your published configuration. If it cannot be loaded, the site keeps working and OKConsent\'s script in the browser holds back matching scripts and embeds.', 'okconsent' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="okconsent-cdn-base"><?php esc_html_e( 'Script address', 'okconsent' ); ?></label></th>
						<td>
							<?php if ( current_user_can( 'unfiltered_html' ) ) : ?>
								<input name="<?php echo esc_attr( $name ); ?>[cdn_base]" id="okconsent-cdn-base" type="url" class="regular-text code" value="<?php echo esc_attr( $settings['cdn_base'] ); ?>" placeholder="<?php echo esc_attr( self::DEFAULT_CDN_BASE ); ?>" />
								<p class="description"><?php esc_html_e( 'Only for OKConsent support. Leave it empty unless support asks you to change it. It must be an https address without credentials, question mark or #.', 'okconsent' ); ?></p>
							<?php else : ?>
								<code id="okconsent-cdn-base"><?php echo esc_html( self::cdn_base() ); ?></code>
								<p class="description"><?php esc_html_e( 'Only users who may publish unfiltered HTML can change this.', 'okconsent' ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>

			<h2><?php esc_html_e( 'Status', 'okconsent' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Script', 'okconsent' ); ?></th>
					<td><code><?php echo '' === self::script_url() ? esc_html__( 'not printed (no site ID)', 'okconsent' ) : esc_html( self::script_url() ); ?></code></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Blocking rules', 'okconsent' ); ?></th>
					<td><?php echo esc_html( self::rules_status() ); ?></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'WP Consent API', 'okconsent' ); ?></th>
					<td>
						<?php
						echo esc_html(
							OKConsent_Consent_API::is_available()
								? __( 'Active. Visitor choices are passed on.', 'okconsent' )
								: __( 'Not installed. Optional: only needed when another plugin asks for it.', 'okconsent' )
						);
						?>
					</td>
				</tr>
			</table>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="okconsent_refresh_rules" />
				<?php wp_nonce_field( 'okconsent_refresh_rules' ); ?>
				<?php submit_button( __( 'Refresh blocking rules', 'okconsent' ), 'secondary', 'submit', false ); ?>
			</form>
		</div>
		<?php
	}
}
