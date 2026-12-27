<?php
/**
 * Plugin bootstrap.
 *
 * @package OKConsent
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Wires the parts together.
 */
class OKConsent_Plugin {

	/**
	 * Response headers to read instead of headers_list() when set (null reads
	 * PHP's response headers).
	 *
	 * @var string[]|null
	 */
	private static $response_headers = null;

	/**
	 * Whether this response is HTML and may carry the runtime's script and
	 * server-held scripts: a front-end HTML response (PHP's default `text/html`
	 * when no Content-Type header is set, else `text/html` or
	 * `application/xhtml+xml`) that is not admin, a feed, AJAX, the REST API,
	 * JSON, JSONP, XML, robots, a favicon, a trackback or an AMP page. The
	 * runtime printer and the whole-page buffer both ask this one decision.
	 *
	 * @return bool
	 */
	public static function response_is_html() {
		if ( is_admin() || is_feed() || wp_doing_ajax() ) {
			return false;
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return false;
		}
		if ( function_exists( 'wp_is_json_request' ) && wp_is_json_request() ) {
			return false;
		}
		if ( function_exists( 'wp_is_jsonp_request' ) && wp_is_jsonp_request() ) {
			return false;
		}
		if ( function_exists( 'wp_is_xml_request' ) && wp_is_xml_request() ) {
			return false;
		}
		if ( function_exists( 'is_robots' ) && is_robots() ) {
			return false;
		}
		if ( function_exists( 'is_favicon' ) && is_favicon() ) {
			return false;
		}
		if ( function_exists( 'is_trackback' ) && is_trackback() ) {
			return false;
		}
		if ( self::is_amp_request() ) {
			return false;
		}
		$headers      = null === self::$response_headers ? headers_list() : self::$response_headers;
		$content_type = '';
		foreach ( (array) $headers as $header ) {
			if ( 0 === stripos( $header, 'content-type:' ) ) {
				$content_type = trim( substr( $header, strlen( 'content-type:' ) ) );
			}
		}
		if ( '' === $content_type ) {
			return true;
		}
		$semicolon = strpos( $content_type, ';' );
		if ( false !== $semicolon ) {
			$content_type = substr( $content_type, 0, $semicolon );
		}
		$content_type = strtolower( trim( $content_type ) );
		return 'text/html' === $content_type || 'application/xhtml+xml' === $content_type;
	}

	/**
	 * Whether the current request is an AMP page, where the runtime must not
	 * run. Handles both the AMP plugin's current and older function.
	 *
	 * @return bool
	 */
	private static function is_amp_request() {
		if ( function_exists( 'amp_is_request' ) ) {
			return (bool) amp_is_request();
		}
		return function_exists( 'is_amp_endpoint' ) && (bool) is_amp_endpoint();
	}

	/**
	 * Registers the hooks.
	 *
	 * @return void
	 */
	public static function init() {
		// The translations are in the zip's languages folder, compiled from the
		// German .po files by build.sh.
		add_action( 'init', array( __CLASS__, 'load_textdomain' ) );
		// The earliest priority: the script must come before any other script in <head>.
		add_action( 'wp_head', array( __CLASS__, 'print_script' ), PHP_INT_MIN );

		OKConsent_Buffer::init();
		OKConsent_Consent_API::init();

		if ( is_admin() ) {
			OKConsent_Settings::init();
		}
	}

	/**
	 * Loads the plugin's translations from its languages folder.
	 *
	 * @return void
	 */
	public static function load_textdomain() {
		load_plugin_textdomain( 'okconsent', false, dirname( plugin_basename( OKCONSENT_FILE ) ) . '/languages' );
	}

	/**
	 * Prints the synchronous script tag of the site.
	 *
	 * No async or defer: the script has to run before everything after it. The
	 * data attributes keep common optimizers (caching, minifying and deferring
	 * plugins) from moving it.
	 *
	 * @return void
	 */
	public static function print_script() {
		if ( ! self::response_is_html() ) {
			return;
		}
		$src = OKConsent_Settings::script_tag_url();
		if ( '' === $src ) {
			return;
		}
		wp_print_script_tag(
			array(
				'src'              => $src,
				'data-cfasync'     => 'false',
				'data-no-optimize' => '1',
				'data-no-defer'    => '1',
				'data-no-minify'   => '1',
			)
		);
	}
}
