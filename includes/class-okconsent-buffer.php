<?php
/**
 * One whole-page output buffer for holding scripts and frames that need a
 * visitor's choice.
 *
 * @package OKConsent
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Buffers the finished HTML of a front-end page and rewrites it once, in one
 * pass over scripts and frames (OKConsent_Blocker::rewrite_page()).
 *
 * The buffer opens on `template_redirect` (priority 1, when the conditionals
 * are known and before any template output) and closes on `shutdown`
 * (priority 0, so the rewritten bytes enter an outer page-cache buffer before
 * the cache plugin's shutdown handler). Only front-end HTML responses with a
 * site ID, server-side blocking on and rules loaded are buffered; admin,
 * feeds, REST/JSON/JSONP/XML, AJAX, robots, favicons, trackbacks and AMP pages
 * are left alone. At rewrite time the page must carry the runtime's script
 * tag; otherwise the bytes come back unchanged.
 *
 * Fails open: an oversize page, markup that is not valid UTF-8, a foreign
 * buffer stack and any error return the original bytes untouched.
 */
class OKConsent_Buffer {

	/**
	 * Largest page that is rewritten (bytes). A larger page passes through
	 * unchanged, so the time and memory spent on one page are bounded.
	 */
	const MAX_BYTES = 2097152;

	/**
	 * Buffer level of our open buffer, or null when none is open.
	 *
	 * @var int|null
	 */
	private static $level = null;

	/**
	 * Chunks our output handler received before the page ended (flushed
	 * early), in order.
	 *
	 * @var string
	 */
	private static $pending = '';

	/**
	 * Whether we are closing our own buffer and its handler must return
	 * nothing.
	 *
	 * @var bool
	 */
	private static $closing = false;

	/**
	 * Registers the hooks.
	 *
	 * @return void
	 */
	public static function init() {
		if ( is_admin() ) {
			return;
		}
		add_action( 'template_redirect', array( __CLASS__, 'start' ), 1 );
		add_action( 'shutdown', array( __CLASS__, 'finish' ), 0 );
	}

	/**
	 * Opens the whole-page buffer when this response is an HTML page with a
	 * site ID, server blocking on and rules to apply.
	 *
	 * @return void
	 */
	public static function start() {
		if ( null !== self::$level ) {
			return;
		}
		if ( ! self::eligibility() ) {
			return;
		}
		self::$pending = '';
		self::$closing = false;
		if ( false === ob_start( array( __CLASS__, 'handle' ) ) ) {
			return;
		}
		self::$level = ob_get_level();
	}

	/**
	 * Output handler of our buffer: accumulates early chunks and, when
	 * something else closes our buffer, rewrites the whole page and returns it.
	 * Cleaning our buffer discards the accumulated HTML.
	 *
	 * @param string $buffer Buffered output.
	 * @param int    $phase  PHP_OUTPUT_HANDLER_* flags.
	 * @return string
	 */
	public static function handle( $buffer, $phase ) {
		$buffer = is_string( $buffer ) ? $buffer : (string) $buffer;
		if ( self::$closing ) {
			if ( $phase & PHP_OUTPUT_HANDLER_CLEAN ) {
				self::$pending = '';
			}
			return '';
		}
		if ( $phase & PHP_OUTPUT_HANDLER_CLEAN ) {
			self::$pending = '';
			self::$level   = null;
			return '';
		}
		self::$pending .= $buffer;
		if ( $phase & PHP_OUTPUT_HANDLER_FINAL ) {
			$html          = self::$pending;
			self::$pending = '';
			self::$level   = null;
			return self::rewrite_page( $html );
		}
		return '';
	}

	/**
	 * Closes our buffer at the end of the request and prints the rewritten
	 * page. Any error prints the original HTML.
	 *
	 * @return void
	 */
	public static function finish() {
		if ( null === self::$level ) {
			return;
		}
		if ( ob_get_level() !== self::$level || ! self::is_own_buffer( self::$level ) ) {
			// Our buffer was closed by other code (its handler already rewrote
			// the page), or foreign buffers sit above it and will flush through
			// our handler at the end of the request. Touch nothing.
			if ( ob_get_level() < self::$level ) {
				self::$level = null;
			}
			return;
		}
		$raw           = ob_get_contents();
		self::$closing = true;
		ob_end_clean();
		self::$closing = false;
		$html          = self::$pending . ( is_string( $raw ) ? $raw : '' );
		self::$pending = '';
		self::$level   = null;
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Original page HTML, only matching tags are marked.
		echo self::rewrite_page( $html );
	}

	/**
	 * Whether this response may be buffered.
	 *
	 * @return bool
	 */
	private static function eligibility() {
		try {
			if ( ! OKConsent_Plugin::response_is_html() ) {
				return false;
			}
			if ( '' === OKConsent_Settings::site_id() || ! OKConsent_Settings::server_blocking() ) {
				return false;
			}
			if ( '' === OKConsent_Settings::script_tag_url() ) {
				return false;
			}
			$rules  = OKConsent_Rules::get();
			$frames = OKConsent_Rules::frames();
			return array() !== $rules || array() !== $frames;
		} catch ( Throwable $error ) {
			return false;
		}
	}

	/**
	 * Rewrites one whole page, failing open to the original bytes on any error.
	 *
	 * @param string $html Page HTML.
	 * @return string
	 */
	private static function rewrite_page( $html ) {
		try {
			if ( ! OKConsent_Plugin::response_is_html() ) {
				return $html;
			}
			if ( '' === $html || strlen( $html ) > self::MAX_BYTES ) {
				return $html;
			}
			if ( false === stripos( $html, '<script' ) && false === stripos( $html, '<iframe' ) ) {
				return $html;
			}
			if ( 1 !== preg_match( '//u', $html ) ) {
				return $html;
			}
			if ( '' === OKConsent_Settings::site_id() || ! OKConsent_Settings::server_blocking() ) {
				return $html;
			}
			$own = OKConsent_Settings::script_tag_url();
			if ( '' === $own ) {
				return $html;
			}
			$rules  = OKConsent_Rules::get();
			$frames = OKConsent_Rules::frames();
			if ( array() === $rules && array() === $frames ) {
				return $html;
			}
			$output = OKConsent_Blocker::rewrite_page( $html, $rules, $frames, $own );
			return is_string( $output ) ? $output : $html;
		} catch ( Throwable $error ) {
			return $html;
		}
	}

	/**
	 * Whether the buffer at a level is ours.
	 *
	 * @param int $level Buffer level.
	 * @return bool
	 */
	private static function is_own_buffer( $level ) {
		$statuses = ob_get_status( true );
		$index    = $level - 1;
		return isset( $statuses[ $index ]['name'] ) && 'OKConsent_Buffer::handle' === $statuses[ $index ]['name'];
	}
}
