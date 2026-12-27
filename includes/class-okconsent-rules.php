<?php
/**
 * The blocking rules of the published configuration.
 *
 * The rules are the resource patterns of the services in the site's published
 * configuration (`s/<site-id>.json` next to the script). Matching follows the
 * consent script's own matching (`matchesPattern` of `@okconsent/schema/wildcard`),
 * so the server and the browser agree on what a service owns.
 *
 * @package OKConsent
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Fetches, caches and matches the rules. Never breaks a page: every failure
 * yields no rules, and the runtime in the browser blocks on its own.
 */
class OKConsent_Rules {

	/**
	 * Rules stay fresh for this long (seconds); the CDN caches the file for five minutes.
	 */
	const FRESH_FOR = 900;

	/**
	 * After a transport failure (timeout, no connection) the plugin waits this
	 * long before trying again (seconds). After an answer it did not like (an
	 * HTTP error, a file that is not a configuration of this site) it waits the
	 * full FRESH_FOR: asking again sooner would not change the answer.
	 */
	const RETRY_AFTER = 60;

	/**
	 * Largest configuration file the plugin accepts (bytes).
	 */
	const MAX_BYTES = 1048576;

	/**
	 * Upper bound for the number of rules, so a broken file cannot bloat the cache.
	 */
	const MAX_RULES = 2000;

	/**
	 * Rules and frame rules of the current request (`rules`, `frames`).
	 *
	 * @var array|null
	 */
	private static $memo = null;

	/**
	 * Transient key for the current rules URL.
	 *
	 * @return string
	 */
	private static function key() {
		return 'okconsent_rules_' . md5( OKConsent_Settings::rules_url() );
	}

	/**
	 * The cached state: rules, revision, fetch time, last error.
	 *
	 * @return array|null
	 */
	public static function state() {
		if ( '' === OKConsent_Settings::rules_url() ) {
			return null;
		}
		$state = get_transient( self::key() );
		return is_array( $state ) && isset( $state['rules'] ) ? $state : null;
	}

	/**
	 * Forgets everything cached and fetches again.
	 *
	 * @return void
	 */
	public static function refresh() {
		self::$memo = null;
		$url        = OKConsent_Settings::rules_url();
		if ( '' === $url ) {
			return;
		}
		delete_transient( self::key() );
		self::load( $url );
	}

	/**
	 * The rules to apply on this request.
	 *
	 * @return array List of rules, see parse().
	 */
	public static function get() {
		return self::current()['rules'];
	}

	/**
	 * The frame rules to apply on this request: what the runtime holds a frame
	 * by, the resource patterns and the addresses of a service's frames
	 * (`embed.iframeUrls`), in the same form as the rules.
	 *
	 * @return array List of frame rules, see parse().
	 */
	public static function frames() {
		return self::current()['frames'];
	}

	/**
	 * Rules and frame rules of this request, loaded once.
	 *
	 * @return array `rules` and `frames`.
	 */
	private static function current() {
		if ( null !== self::$memo ) {
			return self::$memo;
		}
		$url = OKConsent_Settings::rules_url();
		if ( '' === $url ) {
			self::$memo = self::in_effect( null );
			return self::$memo;
		}
		$state = self::state();
		// A state an earlier version of the plugin cached has no frame rules: fetch again.
		if ( null !== $state && isset( $state['frames'] ) && time() < (int) $state['fresh_until'] ) {
			self::$memo = self::in_effect( $state );
			return self::$memo;
		}
		self::$memo = self::in_effect( self::load( $url ) );
		return self::$memo;
	}

	/**
	 * The rules and frame rules of a cached state, or none.
	 *
	 * @param array|null $state Cached state.
	 * @return array `rules` and `frames`.
	 */
	private static function in_effect( $state ) {
		return array(
			'rules'  => is_array( $state ) && isset( $state['rules'] ) && is_array( $state['rules'] ) ? $state['rules'] : array(),
			'frames' => is_array( $state ) && isset( $state['frames'] ) && is_array( $state['frames'] ) ? $state['frames'] : array(),
		);
	}

	/**
	 * Fetches the configuration and stores the result (or the failure).
	 *
	 * @param string $url Configuration URL.
	 * @return array The state now in effect.
	 */
	private static function load( $url ) {
		$result = self::fetch( $url );
		$now    = time();

		if ( is_array( $result ) ) {
			$wait  = self::FRESH_FOR;
			$state = array(
				'rules'    => $result['rules'],
				'frames'   => $result['frames'],
				'revision' => $result['revision'],
				'fetched'  => $now,
				'error'    => '',
			);
		} else {
			// No rules: the runtime in the browser blocks on its own. There is no
			// stale copy to fall back on; the failure itself is remembered for
			// the wait, so a broken CDN does not cost a request per page view.
			$wait  = 'request_failed' === $result ? self::RETRY_AFTER : self::FRESH_FOR;
			$state = array(
				'rules'    => array(),
				'frames'   => array(),
				'revision' => 0,
				'fetched'  => 0,
				'error'    => $result,
			);
		}
		$state['fresh_until'] = $now + $wait;
		set_transient( self::key(), $state, $wait );
		return $state;
	}

	/**
	 * Downloads and parses the configuration.
	 *
	 * Nothing about the site or its visitors is sent: no cookies, no site URL in
	 * the user agent, no referrer.
	 *
	 * @param string $url Configuration URL.
	 * @return array|string Parsed result, or a short error code.
	 */
	private static function fetch( $url ) {
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 2,
				'redirection'         => 2,
				'limit_response_size' => self::MAX_BYTES,
				'user-agent'          => 'okconsent-wordpress/' . OKCONSENT_VERSION,
				'headers'             => array( 'Accept' => 'application/json' ),
				'cookies'             => array(),
			)
		);
		if ( is_wp_error( $response ) ) {
			return 'request_failed';
		}
		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return 'http_status';
		}
		$config = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $config ) ) {
			return 'invalid_json';
		}
		$parsed = self::parse( $config, OKConsent_Settings::site_id() );
		return null === $parsed ? 'invalid_config' : $parsed;
	}

	/**
	 * Reads the rules from a published configuration.
	 *
	 * Every service contributes its resource patterns, flagged with whether the
	 * service needs consent: a more specific pattern of a service that needs none
	 * must still win over a general pattern of one that does, as in the browser.
	 * A rule that requires an element attribute (`requiresAttribute`) is left
	 * out, as the published rules file leaves it out: the server sees no element.
	 * Frame rules are what the runtime matches a frame against: the resource
	 * patterns and the addresses of the service's frames (`embed.iframeUrls`,
	 * where the file has them), for the embeds WordPress renders.
	 *
	 * @param array  $config  Decoded configuration.
	 * @param string $site_id The site the file must belong to.
	 * @return array|null `rules`, `frames` and `revision`, or null if the file is not a configuration of this site.
	 */
	public static function parse( array $config, $site_id ) {
		if ( ! isset( $config['schemaVersion'], $config['siteId'], $config['services'] ) ) {
			return null;
		}
		if ( 1 !== $config['schemaVersion'] || $config['siteId'] !== $site_id || ! is_array( $config['services'] ) ) {
			return null;
		}
		$rules  = array();
		$frames = array();
		foreach ( $config['services'] as $service ) {
			if ( ! is_array( $service ) || ! isset( $service['id'] ) || ! is_string( $service['id'] ) ) {
				continue;
			}
			$consent   = isset( $service['requiresConsent'] ) && true === $service['requiresConsent'];
			$resources = array();
			if ( isset( $service['block']['resources'] ) && is_array( $service['block']['resources'] ) ) {
				foreach ( $service['block']['resources'] as $rule ) {
					if ( ! is_array( $rule ) || ! empty( $rule['requiresAttribute'] ) ) {
						continue;
					}
					$resources[] = isset( $rule['pattern'] ) ? $rule['pattern'] : null;
				}
			}
			$iframes = isset( $service['embed']['iframeUrls'] ) && is_array( $service['embed']['iframeUrls'] )
				? $service['embed']['iframeUrls']
				: array();
			foreach ( array_merge( $resources, $iframes ) as $index => $pattern ) {
				if ( ! is_string( $pattern ) || '' === $pattern ) {
					continue;
				}
				if ( count( $frames ) >= self::MAX_RULES ) {
					break 2;
				}
				$rule = array(
					'pattern' => $pattern,
					'service' => $service['id'],
					'consent' => $consent,
				);
				// Resources hold scripts and frames; frame addresses hold frames only.
				if ( $index < count( $resources ) ) {
					$rules[] = $rule;
				}
				$frames[] = $rule;
			}
		}
		return array(
			'rules'    => $rules,
			'frames'   => $frames,
			'revision' => isset( $config['revision'] ) && is_int( $config['revision'] ) ? $config['revision'] : 0,
		);
	}

	/**
	 * Pattern match: `*` stands for any run of characters, the whole value must
	 * match, case-sensitive. The same semantics as `matchesPattern` of
	 * `@okconsent/schema/wildcard`, which the runtime uses.
	 *
	 * @param string $pattern Pattern.
	 * @param string $value   Value.
	 * @return bool
	 */
	public static function matches_pattern( $pattern, $value ) {
		$parts = explode( '*', $pattern );
		if ( 1 === count( $parts ) ) {
			return $value === $pattern;
		}
		$first = $parts[0];
		$last  = $parts[ count( $parts ) - 1 ];
		if ( strlen( $value ) < strlen( $first ) + strlen( $last ) ) {
			return false;
		}
		if ( 0 !== strncmp( $value, $first, strlen( $first ) ) ) {
			return false;
		}
		if ( '' !== $last && 0 !== substr_compare( $value, $last, -strlen( $last ) ) ) {
			return false;
		}
		$position = strlen( $first );
		$end      = strlen( $value ) - strlen( $last );
		foreach ( array_slice( $parts, 1, -1 ) as $part ) {
			if ( '' === $part ) {
				continue;
			}
			$index = strpos( $value, $part, $position );
			if ( false === $index || $index + strlen( $part ) > $end ) {
				return false;
			}
			$position = $index + strlen( $part );
		}
		return true;
	}

	/**
	 * How specific a pattern is: whether it names a path, then its literal length.
	 *
	 * @param string $pattern Pattern.
	 * @return int[] Pair to compare.
	 */
	private static function specificity( $pattern ) {
		$rest       = preg_replace( '#^https?://[^/]*#', '', $pattern );
		$names_path = '' !== str_replace( array( '*', '/' ), '', (string) $rest );
		return array( $names_path ? 1 : 0, strlen( str_replace( '*', '', $pattern ) ) );
	}

	/**
	 * The services that own a URL: those of the most specific matching rule.
	 * More than one means a tie, and the resource needs every one of them.
	 *
	 * @param array  $rules Rules from parse().
	 * @param string $url   Absolute URL.
	 * @return array|null `services` (IDs) and `consent` (whether any of them needs it), or null when no rule matches.
	 */
	public static function match( array $rules, $url ) {
		$best    = array( -1, -1 );
		$ids     = array();
		$consent = false;
		foreach ( $rules as $rule ) {
			if ( ! self::matches_pattern( $rule['pattern'], $url ) ) {
				continue;
			}
			$score = self::specificity( $rule['pattern'] );
			$order = $score[0] - $best[0];
			if ( 0 === $order ) {
				$order = $score[1] - $best[1];
			}
			if ( $order > 0 ) {
				$best    = $score;
				$ids     = array( $rule['service'] );
				$consent = $rule['consent'];
			} elseif ( 0 === $order ) {
				if ( ! in_array( $rule['service'], $ids, true ) ) {
					$ids[] = $rule['service'];
				}
				$consent = $consent || $rule['consent'];
			}
		}
		return array() === $ids ? null : array(
			'services' => $ids,
			'consent'  => $consent,
		);
	}

	/**
	 * Resolves a script address to the absolute URL the browser requests, the
	 * way the browser resolves it against the document's base: absolute,
	 * protocol-relative, root-relative and path-relative (`.`, `..` included)
	 * forms, with the query string kept and any fragment ignored. Scheme and
	 * host are lowercased, and a default port (`http` 80, `https` 443) is
	 * dropped as the browser drops it. HTML entities in the address are decoded
	 * once, unless the HTML parser already decoded the attribute (`$decode_entities` false).
	 *
	 * Fails open: an address that cannot be resolved with certainty (unparsable,
	 * an unknown scheme, `data:`, `blob:` or `javascript:`, a relative address
	 * with no usable base, whitespace or a backslash) yields an empty string,
	 * and the caller leaves its tag unchanged. `WP_Http::make_absolute_url()`
	 * handles protocol-relative and `..` paths but leaves `.` segments,
	 * fragments and host case as written and returns its input when parsing
	 * fails, so the steps it is not correct for are done here.
	 *
	 * @param string      $src             Address as in the attribute or passed by WordPress, HTML entities included.
	 * @param string|null $base            Absolute document base URL; null for the current request URL.
	 * @param bool        $decode_entities Whether to decode HTML entities in `$src` (false for an attribute value the HTML API already decoded).
	 * @return string Absolute URL, or an empty string if it cannot be resolved.
	 */
	public static function resolve_url( $src, $base = null, $decode_entities = true ) {
		if ( ! is_string( $src ) ) {
			return '';
		}
		// WordPress hands over `&#038;` in a query string; the browser sees `&`.
		$src = trim( $decode_entities ? html_entity_decode( $src, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : $src );
		if ( '' === $src ) {
			return '';
		}
		// A fragment is not part of the request and is never part of a rule.
		$hash = strpos( $src, '#' );
		if ( false !== $hash ) {
			$src = substr( $src, 0, $hash );
			if ( '' === $src ) {
				return '';
			}
		}
		// Whitespace and backslashes are not something to guess how a browser encodes or treats.
		if ( 1 === preg_match( '/[\x00-\x20\x7F\\\\]/', $src ) ) {
			return '';
		}
		$parts = wp_parse_url( $src );
		if ( ! is_array( $parts ) ) {
			return '';
		}
		if ( isset( $parts['scheme'] ) ) {
			$scheme = strtolower( $parts['scheme'] );
			if ( 'http' !== $scheme && 'https' !== $scheme ) {
				return '';
			}
			// `https:path` without an authority is ambiguous.
			if ( 0 !== strpos( strtolower( $src ), $scheme . '://' ) ) {
				return '';
			}
			return self::absolute_url( $parts );
		}
		if ( null === $base ) {
			$base = self::request_url();
		}
		if ( ! is_string( $base ) || '' === $base ) {
			return '';
		}
		$base_parts = wp_parse_url( $base );
		if ( ! is_array( $base_parts ) || empty( $base_parts['scheme'] ) || empty( $base_parts['host'] ) ) {
			return '';
		}
		$base_scheme = strtolower( $base_parts['scheme'] );
		if ( 'http' !== $base_scheme && 'https' !== $base_scheme ) {
			return '';
		}
		if ( 0 === strpos( $src, '//' ) ) {
			$resolved = wp_parse_url( $base_scheme . ':' . $src );
			if ( ! is_array( $resolved ) || empty( $resolved['host'] ) ) {
				return '';
			}
			return self::absolute_url( $resolved );
		}
		if ( isset( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['port'] ) ) {
			return '';
		}
		$base_path = isset( $base_parts['path'] ) && '' !== $base_parts['path'] ? $base_parts['path'] : '/';
		$query     = isset( $parts['query'] ) ? $parts['query'] : null;
		if ( isset( $parts['path'] ) && '' !== $parts['path'] ) {
			$path = $parts['path'];
			if ( '/' !== $path[0] ) {
				$slash = strrpos( $base_path, '/' );
				$path  = ( false === $slash ? '/' : substr( $base_path, 0, $slash + 1 ) ) . $path;
			}
		} elseif ( 0 === strpos( $src, '?' ) ) {
			$path = $base_path;
		} else {
			return '';
		}
		$resolved = array(
			'scheme' => $base_scheme,
			'host'   => $base_parts['host'],
			'path'   => self::remove_dot_segments( $path ),
		);
		if ( isset( $base_parts['port'] ) ) {
			$resolved['port'] = $base_parts['port'];
		}
		if ( null !== $query ) {
			$resolved['query'] = $query;
		}
		return self::absolute_url( $resolved );
	}

	/**
	 * The absolute URL of the current request, the document base when the page
	 * has no `<base href>` before a tag: home URL's scheme, host and port with
	 * the request's path and query, or the home URL's path when there is no
	 * request URI (as in tests and CLI).
	 *
	 * @return string Absolute URL, or an empty string when the home URL is unusable.
	 */
	public static function request_url() {
		$home = wp_parse_url( home_url( '/' ) );
		if ( ! is_array( $home ) || empty( $home['scheme'] ) || empty( $home['host'] ) ) {
			return '';
		}
		$parts = array(
			'scheme' => $home['scheme'],
			'host'   => $home['host'],
			'path'   => isset( $home['path'] ) && '' !== $home['path'] ? $home['path'] : '/',
		);
		if ( isset( $home['port'] ) ) {
			$parts['port'] = $home['port'];
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Parsed into path and query only; never printed or used as HTML.
		$request_uri = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
		if ( '' !== $request_uri && '/' === $request_uri[0] && 0 !== strpos( $request_uri, '//' ) ) {
			$uri = wp_parse_url( $request_uri );
			if ( is_array( $uri ) && isset( $uri['path'] ) && '/' === $uri['path'][0] && 0 !== strpos( $uri['path'], '//' ) ) {
				$parts['path'] = $uri['path'];
				if ( isset( $uri['query'] ) ) {
					$parts['query'] = $uri['query'];
				}
			}
		}
		return self::absolute_url( $parts );
	}

	/**
	 * Builds an absolute http(s) URL from parsed parts, without a fragment.
	 *
	 * @param array $parts Parts from wp_parse_url(), with scheme, host and optional port, path and query.
	 * @return string Absolute URL, or an empty string for an unusable URL.
	 */
	private static function absolute_url( array $parts ) {
		if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return '';
		}
		$scheme = strtolower( $parts['scheme'] );
		if ( 'http' !== $scheme && 'https' !== $scheme ) {
			return '';
		}
		$host = strtolower( $parts['host'] );
		if ( '[' === $host[0] ) {
			if ( 1 !== preg_match( '/^\[[0-9a-f:.]+\]$/', $host ) ) {
				return '';
			}
		} elseif ( 1 !== preg_match( '/^[a-z0-9._-]+$/', $host ) ) {
			return '';
		}
		$path = isset( $parts['path'] ) && '' !== $parts['path'] ? self::remove_dot_segments( $parts['path'] ) : '/';
		if ( '' === $path || '/' !== $path[0] ) {
			$path = '/' . ltrim( $path, '/' );
		}
		$port = '';
		if ( isset( $parts['port'] ) ) {
			$number = (int) $parts['port'];
			if ( ! ( ( 'http' === $scheme && 80 === $number ) || ( 'https' === $scheme && 443 === $number ) ) ) {
				$port = ':' . $number;
			}
		}
		return $scheme . '://' . $host
			. $port
			. $path
			. ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
	}

	/**
	 * Removes `.` and `..` segments from a path, as the browser does
	 * (RFC 3986, section 5.2.4). A leading `..` does not go above the root.
	 *
	 * @param string $path Path.
	 * @return string Normalized path.
	 */
	private static function remove_dot_segments( $path ) {
		$output = '';
		$input  = (string) $path;
		while ( '' !== $input ) {
			if ( 0 === strpos( $input, '../' ) ) {
				$input = substr( $input, 3 );
			} elseif ( 0 === strpos( $input, './' ) ) {
				$input = substr( $input, 2 );
			} elseif ( 0 === strpos( $input, '/./' ) ) {
				$input = '/' . substr( $input, 3 );
			} elseif ( '/.' === $input ) {
				$input = '/';
			} elseif ( 0 === strpos( $input, '/../' ) ) {
				$input  = '/' . substr( $input, 4 );
				$output = self::remove_last_segment( $output );
			} elseif ( '/..' === $input ) {
				$input  = '/';
				$output = self::remove_last_segment( $output );
			} elseif ( '.' === $input || '..' === $input ) {
				$input = '';
			} else {
				$offset = '/' === $input[0] ? 1 : 0;
				$slash  = strlen( $input ) > 1 ? strpos( $input, '/', $offset ) : false;
				if ( false === $slash ) {
					$output .= $input;
					$input   = '';
				} else {
					$output .= substr( $input, 0, $slash );
					$input   = substr( $input, $slash );
				}
			}
		}
		return $output;
	}

	/**
	 * The path without its last segment.
	 *
	 * @param string $path Path.
	 * @return string Path without its last segment.
	 */
	private static function remove_last_segment( $path ) {
		$slash = strrpos( $path, '/' );
		return false === $slash ? '' : substr( $path, 0, $slash );
	}
}
