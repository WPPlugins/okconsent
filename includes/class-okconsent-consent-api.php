<?php
/**
 * Integration with the WP Consent API.
 *
 * @package OKConsent
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Declares that the plugin follows the WP Consent API (the
 * `wp_consent_api_registered_{plugin}` filter, which the API's site health
 * check reads), sets the consent type, and passes the visitor's choices on to
 * the API in the browser (`wp_set_consent`).
 *
 * Mapping from the runtime's categories to the API's:
 *
 *     necessary  -> functional            (always allowed)
 *     functional -> preferences
 *     analytics  -> statistics, statistics-anonymous
 *     marketing  -> marketing
 *     media      -> (no equivalent; grants nothing)
 *
 * Nothing is granted that the visitor did not accept: statistics-anonymous
 * follows statistics, and media never grants marketing.
 */
class OKConsent_Consent_API {

	/**
	 * Handle of the script that passes the choices on.
	 */
	const HANDLE = 'okconsent-consent-api';

	/**
	 * Name of the runtime's global.
	 */
	const RUNTIME_GLOBAL = 'okconsent';

	/**
	 * Runtime category -> WP Consent API categories.
	 *
	 * @return array
	 */
	public static function category_map() {
		return array(
			'necessary'  => array( 'functional' ),
			'functional' => array( 'preferences' ),
			'analytics'  => array( 'statistics', 'statistics-anonymous' ),
			'marketing'  => array( 'marketing' ),
		);
	}

	/**
	 * Whether the WP Consent API plugin is active.
	 *
	 * @return bool
	 */
	public static function is_available() {
		return class_exists( 'WP_Consent_API' ) || function_exists( 'wp_has_consent' );
	}

	/**
	 * Hooks the registration and the script.
	 *
	 * @return void
	 */
	public static function init() {
		$plugin = plugin_basename( OKCONSENT_FILE );
		add_filter( "wp_consent_api_registered_{$plugin}", '__return_true' );
		add_filter( 'wp_get_consent_type', array( __CLASS__, 'consent_type' ) );
		// After the API's own script is enqueued (it uses PHP_INT_MAX - 100).
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ), PHP_INT_MAX - 50 );
	}

	/**
	 * Visitors opt in: nothing beyond functional is allowed before they choose.
	 * Without a site ID the plugin does nothing, so it does not claim the type.
	 *
	 * @param string $type The consent type so far.
	 * @return string
	 */
	public static function consent_type( $type ) {
		return '' === OKConsent_Settings::site_id() ? $type : 'optin';
	}

	/**
	 * Enqueues the script that signals choices to the WP Consent API.
	 *
	 * @return void
	 */
	public static function enqueue() {
		if ( '' === OKConsent_Settings::site_id() || ! wp_script_is( 'wp-consent-api', 'enqueued' ) ) {
			return;
		}
		wp_enqueue_script(
			self::HANDLE,
			plugins_url( 'assets/consent-api.js', OKCONSENT_FILE ),
			array( 'wp-consent-api' ),
			OKCONSENT_VERSION,
			true
		);
		wp_add_inline_script(
			self::HANDLE,
			'window.okcWpConsentApi = ' . wp_json_encode(
				array(
					'global' => self::RUNTIME_GLOBAL,
					'map'    => self::category_map(),
				)
			) . ';',
			'before'
		);
	}
}
