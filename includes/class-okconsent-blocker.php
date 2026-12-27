<?php
/**
 * Rewrites the finished HTML of a page so matching scripts and frames wait
 * for the visitor's choice.
 *
 * @package OKConsent
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Rewrites the tags whose service needs consent into the runtime's explicit
 * markup, so the browser does not fetch them before the visitor decided, even
 * if the runtime script is slow or fails to load:
 *
 *     <script type="text/plain" data-okc-service="google-analytics-4" src="...">
 *     <iframe data-okc-src="https://www.youtube.com/embed/..." data-okc-service="youtube">
 *
 * The whole page is judged in one pass: scripts enqueued through WordPress,
 * scripts printed directly by a plugin or a theme, modules, and frames from
 * the Embed block, oEmbed or written by hand in the page. The runtime releases
 * them, in page order, once their category is accepted.
 *
 * WordPress's inline code for a held handle (`-js-before`, `-js-after`,
 * `-js-extra`, `-js-translations`) is held with the handle's script. A script
 * that depends on a held handle (through `WP_Scripts`) is held with it, with
 * the services of everything it depends on, so it never runs before its
 * dependency.
 *
 * Only a page that carries the runtime's script tag is rewritten: without it
 * nothing would ever release what is held. Tags already marked by the runtime
 * (`data-okc-service`) are skipped, so a second pass is a no-op.
 */
class OKConsent_Blocker {

	/**
	 * Script types the browser runs: no type, a module, or a JavaScript MIME type.
	 * Data blocks such as JSON-LD are left alone.
	 */
	const EXECUTABLE_TYPE = '/^$|^module$|javascript|ecmascript/i';

	/**
	 * Services that hold each handle decided so far in this page (an empty
	 * list: not held). Dependencies are printed before what depends on them,
	 * so their entry exists when a dependent is judged.
	 *
	 * @var array
	 */
	private static $held = array();

	/**
	 * The `okconsent_block_script` decision for each handle decided in this
	 * page, true to hold it or false to exempt it. One decision per handle,
	 * also when a dependency is judged ahead of its own tag or reached through
	 * more than one dependency path.
	 *
	 * @var array
	 */
	private static $decisions = array();

	/**
	 * The document base URL once a `<base href>` before a tag was seen: the
	 * resolved base URL, false when it cannot be read, or null before any base
	 * tag with an href was seen (the request URL then applies).
	 *
	 * @var string|false|null
	 */
	private static $page_base = null;

	/**
	 * Rewrites a finished page. Returns the page byte for byte when the
	 * runtime's script tag is not in it, or when nothing matches.
	 *
	 * @param string $html    The finished page HTML.
	 * @param array  $rules   Script rules, see OKConsent_Rules::parse().
	 * @param array  $frames  Frame rules, see OKConsent_Rules::parse().
	 * @param string $own_url URL of the runtime's own script, never held.
	 * @return string
	 */
	public static function rewrite_page( $html, array $rules, array $frames, $own_url ) {
		if ( ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
			// WordPress before 6.2: leave the HTML; the runtime still holds the scripts in the browser.
			return $html;
		}
		self::$held      = array();
		self::$decisions = array();
		self::$page_base = null;

		$own = '' === $own_url ? '' : OKConsent_Rules::resolve_url( $own_url );
		if ( '' === $own ) {
			return $html;
		}

		$processor = new WP_HTML_Tag_Processor( $html );
		$tokens    = method_exists( $processor, 'next_token' );
		$found_own = false;
		$changed   = false;
		$handles   = array();

		while ( $tokens ? $processor->next_token() : $processor->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
			if ( $tokens && '#tag' !== $processor->get_token_type() ) {
				continue;
			}
			$tag = strtoupper( (string) $processor->get_tag() );
			if ( $processor->is_tag_closer() ) {
				continue;
			}
			if ( 'BASE' === $tag ) {
				self::remember_base( $processor );
				continue;
			}
			if ( 'IFRAME' === $tag ) {
				if ( self::hold_frame( $processor, $frames ) ) {
					$changed = true;
				}
				continue;
			}
			if ( 'SCRIPT' !== $tag ) {
				continue;
			}
			if ( null !== $processor->get_attribute( 'data-okc-service' ) ) {
				continue;
			}
			$type = self::executable_type( $processor );
			if ( null === $type ) {
				continue;
			}
			$src = $processor->get_attribute( 'src' );
			if ( ! is_string( $src ) || '' === trim( $src ) ) {
				continue;
			}
			// The HTML API already decoded the attribute once.
			$url = OKConsent_Rules::resolve_url( $src, self::base_url(), false );
			if ( '' === $url ) {
				continue;
			}
			if ( $url === $own ) {
				$found_own = true;
				continue;
			}
			$id     = $processor->get_attribute( 'id' );
			$id     = is_string( $id ) ? $id : '';
			$handle = self::handle_of( $id );
			$cases  = self::rule_services( $rules, $url );
			if ( '' !== $handle ) {
				$cases = array_merge( $cases, self::dependency_services( $rules, $handle, array( $handle ) ) );
			}
			$cases = array_values( array_unique( $cases ) );
			if ( '' !== $handle ) {
				$services              = self::enqueued_held( $cases, $handle, $url );
				self::$held[ $handle ] = $services;
			} else {
				$services = array() === $cases || ! self::filter_decision( $id, $url ) ? array() : $cases;
			}
			if ( array() === $services ) {
				continue;
			}
			self::mark_script( $processor, $services, $type );
			$changed = true;
			if ( '' !== $handle ) {
				$handles[ $handle ] = $services;
			}
		}

		if ( ! $found_own || ! $changed ) {
			return $html;
		}

		$rewritten = $processor->get_updated_html();
		if ( array() === $handles || ! method_exists( $processor, 'next_token' ) ) {
			return $rewritten;
		}
		$with_companions = self::mark_companions( $rewritten, $handles );
		return is_string( $with_companions ) ? $with_companions : $rewritten;
	}

	/**
	 * The enqueued script handle of a script tag's `id` attribute (`<handle>-js`)
	 * when that handle is registered in WordPress, else an empty string.
	 *
	 * @param string $id The script tag's id attribute.
	 * @return string
	 */
	private static function handle_of( $id ) {
		if ( '' === $id || '-js' !== substr( $id, -3 ) ) {
			return '';
		}
		$handle  = substr( $id, 0, -3 );
		$scripts = wp_scripts();
		return isset( $scripts->registered[ $handle ] ) ? $handle : '';
	}

	/**
	 * Holds WordPress's inline code of a held handle (`-js-before`, `-js-after`,
	 * `-js-extra`, `-js-translations`) with it. Runs on the page after the
	 * external scripts were marked, because WordPress prints some of the inline
	 * blocks before the script tag.
	 *
	 * @param string $html    Page HTML with external scripts marked.
	 * @param array  $handles Held handles with their services.
	 * @return string
	 */
	private static function mark_companions( $html, array $handles ) {
		$processor = new WP_HTML_Tag_Processor( $html );
		$changed   = false;
		while ( $processor->next_tag( 'script' ) ) {
			if ( null !== $processor->get_attribute( 'data-okc-service' ) ) {
				continue;
			}
			$id = $processor->get_attribute( 'id' );
			if ( ! is_string( $id ) || 1 !== preg_match( '/^(.+)-js-(?:before|after|extra|translations)$/', $id, $match ) ) {
				continue;
			}
			if ( ! isset( $handles[ $match[1] ] ) ) {
				continue;
			}
			$src = $processor->get_attribute( 'src' );
			if ( is_string( $src ) && '' !== trim( $src ) ) {
				continue;
			}
			$type = self::executable_type( $processor );
			if ( null === $type ) {
				continue;
			}
			self::mark_script( $processor, $handles[ $match[1] ], $type );
			$changed = true;
		}
		return $changed ? $processor->get_updated_html() : $html;
	}

	/**
	 * Holds one frame when its address matches the frame rules and its service
	 * needs consent. Addresses are resolved against the request URL or a
	 * readable `<base href>` before the frame; an unreadable base leaves
	 * relative addresses unchanged.
	 *
	 * @param WP_HTML_Tag_Processor $processor Tag processor at an iframe tag.
	 * @param array                 $frames    Frame rules, see OKConsent_Rules::parse().
	 * @return bool Whether the frame was marked.
	 */
	private static function hold_frame( $processor, array $frames ) {
		if ( array() === $frames ) {
			return false;
		}
		if ( null !== $processor->get_attribute( 'data-okc-service' ) || null !== $processor->get_attribute( 'data-okc-src' ) ) {
			return false;
		}
		$src = $processor->get_attribute( 'src' );
		if ( ! is_string( $src ) || '' === trim( $src ) ) {
			return false;
		}
		$resolved = OKConsent_Rules::resolve_url( $src, self::base_url(), false );
		$owners   = OKConsent_Rules::match( $frames, $resolved );
		if ( null === $owners || ! $owners['consent'] ) {
			return false;
		}
		/**
		 * Filters whether an embedded frame is held back on the server.
		 *
		 * @param bool   $block Whether to hold it.
		 * @param string $src   The frame's address.
		 * @param string $url   The address the embed was made from (empty on the whole-page pass).
		 */
		if ( ! apply_filters( 'okconsent_block_embed', true, $src, '' ) ) {
			return false;
		}
		$processor->set_attribute( 'data-okc-src', $resolved );
		$processor->remove_attribute( 'src' );
		$processor->set_attribute( 'data-okc-service', implode( ' ', $owners['services'] ) );
		return true;
	}

	/**
	 * Records the document base from the first `<base href>` before the tags
	 * being rewritten. A base that cannot be resolved makes relative addresses
	 * fail open; a later base tag is ignored, as in the browser.
	 *
	 * @param WP_HTML_Tag_Processor $processor Tag processor at a base tag.
	 * @return void
	 */
	private static function remember_base( $processor ) {
		if ( null !== self::$page_base ) {
			return;
		}
		$href = $processor->get_attribute( 'href' );
		if ( null === $href ) {
			return;
		}
		if ( true === $href ) {
			$href = '';
		}
		if ( ! is_string( $href ) ) {
			self::$page_base = false;
			return;
		}
		if ( '' === trim( $href ) ) {
			$request         = OKConsent_Rules::request_url();
			self::$page_base = '' === $request ? false : $request;
			return;
		}
		// The HTML API already decoded the attribute once.
		$resolved        = OKConsent_Rules::resolve_url( $href, null, false );
		self::$page_base = '' === $resolved ? false : $resolved;
	}

	/**
	 * The document base URL for resolving this page's script addresses: a
	 * readable `<base href>` seen before a tag, an empty string when that base
	 * could not be read (relative addresses then fail open), or null before any
	 * base was seen (the request URL then applies).
	 *
	 * @return string|null
	 */
	private static function base_url() {
		if ( is_string( self::$page_base ) ) {
			return self::$page_base;
		}
		return false === self::$page_base ? '' : null;
	}

	/**
	 * The services whose rules match a script URL and require consent.
	 *
	 * @param array  $rules Rules.
	 * @param string $url   Absolute script URL.
	 * @return string[]
	 */
	private static function rule_services( array $rules, $url ) {
		if ( '' === $url ) {
			return array();
		}
		$owners = OKConsent_Rules::match( $rules, $url );
		if ( null === $owners || ! $owners['consent'] ) {
			return array();
		}
		return $owners['services'];
	}

	/**
	 * The services that hold an enqueued script once all of its own and
	 * dependency services are known. The `okconsent_block_script` decision is
	 * made once per script handle in this page and kept: returning false
	 * leaves the script unheld.
	 *
	 * @param string[] $services Services from the script's URL and its dependencies.
	 * @param string   $handle   Script handle.
	 * @param string   $url      Absolute script URL, or an empty string.
	 * @return string[]
	 */
	private static function enqueued_held( array $services, $handle, $url ) {
		if ( array() === $services ) {
			return array();
		}
		if ( ! isset( self::$decisions[ $handle ] ) ) {
			self::$decisions[ $handle ] = self::filter_decision( $handle, $url );
		}
		return self::$decisions[ $handle ] ? $services : array();
	}

	/**
	 * Asks `okconsent_block_script` whether one script is held back on the
	 * server.
	 *
	 * @param string $handle Script handle, or the id of a script tag not enqueued (empty when it has none).
	 * @param string $url    Absolute script URL.
	 * @return bool
	 */
	private static function filter_decision( $handle, $url ) {
		/**
		 * Filters whether a script is held back on the server.
		 *
		 * @param bool   $block  Whether to block it.
		 * @param string $handle Script handle, or the id of a script tag not enqueued (empty when it has none).
		 * @param string $url    Absolute script URL.
		 */
		return (bool) apply_filters( 'okconsent_block_script', true, $handle, $url );
	}

	/**
	 * The services that hold the dependencies of a handle (and theirs, and so
	 * on). Handles without a source (aliases that only group dependencies) are
	 * walked through.
	 *
	 * @param array    $rules  Rules.
	 * @param string   $handle Script handle.
	 * @param string[] $seen   Handles visited, against cycles.
	 * @return string[]
	 */
	private static function dependency_services( array $rules, $handle, array $seen ) {
		$scripts = wp_scripts();
		if ( ! isset( $scripts->registered[ $handle ] ) ) {
			return array();
		}
		$services = array();
		foreach ( (array) $scripts->registered[ $handle ]->deps as $dependency ) {
			if ( in_array( $dependency, $seen, true ) ) {
				continue;
			}
			$seen[] = $dependency;
			if ( isset( self::$held[ $dependency ] ) ) {
				// Already decided, its own dependencies included.
				$services = array_merge( $services, self::$held[ $dependency ] );
				if ( array() === self::$held[ $dependency ] ) {
					// An exempted dependency still passes on what its own dependencies require.
					$services = array_merge( $services, self::dependency_services( $rules, $dependency, $seen ) );
				}
				continue;
			}
			// Not judged yet (or without a tag): decide from its registered source.
			$registered = isset( $scripts->registered[ $dependency ] ) ? $scripts->registered[ $dependency ] : null;
			if ( null === $registered ) {
				continue;
			}
			$dependency_deps = self::dependency_services( $rules, $dependency, $seen );
			if ( ! is_string( $registered->src ) || '' === $registered->src ) {
				// An alias handle has no tag of its own; its dependencies still hold the dependent.
				$services = array_merge( $services, $dependency_deps );
				continue;
			}
			$url      = OKConsent_Rules::resolve_url( self::absolute_source( $scripts, $registered->src ) );
			$merged   = array_values( array_unique( array_merge( self::rule_services( $rules, $url ), $dependency_deps ) ) );
			$decision = self::enqueued_held( $merged, $dependency, $url );
			// An exempted dependency still passes on what its own dependencies require.
			$services = array_merge( $services, array() === $decision ? $dependency_deps : $decision );
		}
		return $services;
	}

	/**
	 * A registered source as WordPress prints it: relative paths get the base URL.
	 *
	 * @param WP_Scripts $scripts The script registry.
	 * @param string     $src     Registered source.
	 * @return string
	 */
	private static function absolute_source( $scripts, $src ) {
		$has_host = 1 === preg_match( '|^(https?:)?//|', $src );
		if ( $has_host || ( ! empty( $scripts->content_url ) && 0 === strpos( $src, $scripts->content_url ) ) ) {
			return $src;
		}
		return $scripts->base_url . $src;
	}

	/**
	 * The script type when the browser runs the tag: no type, a module, or a
	 * JavaScript MIME type. Null for data blocks such as JSON-LD.
	 *
	 * @param WP_HTML_Tag_Processor $processor Tag processor at a script tag.
	 * @return string|null
	 */
	private static function executable_type( $processor ) {
		$type = $processor->get_attribute( 'type' );
		$type = is_string( $type ) ? trim( $type ) : '';
		return 1 === preg_match( self::EXECUTABLE_TYPE, $type ) ? $type : null;
	}

	/**
	 * Marks a script tag with the runtime's explicit markup.
	 *
	 * @param WP_HTML_Tag_Processor $processor   Tag processor at a script tag.
	 * @param string[]              $service_ids Services that hold the script.
	 * @param string                $type        The executable type, as executable_type() returns it.
	 * @return void
	 */
	private static function mark_script( $processor, array $service_ids, $type ) {
		if ( '' !== $type ) {
			$processor->set_attribute( 'data-okc-type', $type );
		}
		$processor->set_attribute( 'type', 'text/plain' );
		$processor->set_attribute( 'data-okc-service', implode( ' ', array_values( array_unique( $service_ids ) ) ) );
	}

	/**
	 * Turns every executable script in a piece of HTML into held-back markup.
	 *
	 * @param string   $html        HTML containing script tags.
	 * @param string[] $service_ids Services that hold the script.
	 * @return string
	 */
	public static function neutralize( $html, array $service_ids ) {
		if ( ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
			// WordPress before 6.2: leave the tag; the runtime still blocks it in the browser.
			return $html;
		}
		$processor = new WP_HTML_Tag_Processor( $html );
		while ( $processor->next_tag( 'script' ) ) {
			if ( null !== $processor->get_attribute( 'data-okc-service' ) ) {
				continue;
			}
			$type = self::executable_type( $processor );
			if ( null === $type ) {
				continue;
			}
			self::mark_script( $processor, $service_ids, $type );
		}
		return $processor->get_updated_html();
	}
}
