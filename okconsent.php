<?php
/**
 * Plugin Name:       OKConsent
 * Plugin URI:        https://okconsent.com/docs/wordpress-cookie-consent-plugin/
 * Description:       Cookie consent with a scanned, verified configuration. Loads the OKConsent script first, holds matching scripts and embeds back on the server and tells the WP Consent API what visitors chose.
 * Version:           0.1.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            OKConsent
 * Author URI:        https://okconsent.com/
 * License:           MIT
 * License URI:       https://opensource.org/licenses/MIT
 * Text Domain:       okconsent
 * Domain Path:       /languages
 *
 * @package OKConsent
 */

// Do not load this file directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'OKCONSENT_VERSION', '0.1.0' );
define( 'OKCONSENT_FILE', __FILE__ );
define( 'OKCONSENT_DIR', plugin_dir_path( __FILE__ ) );

require_once OKCONSENT_DIR . 'includes/class-okconsent-settings.php';
require_once OKCONSENT_DIR . 'includes/class-okconsent-rules.php';
require_once OKCONSENT_DIR . 'includes/class-okconsent-blocker.php';
require_once OKCONSENT_DIR . 'includes/class-okconsent-buffer.php';
require_once OKCONSENT_DIR . 'includes/class-okconsent-consent-api.php';
require_once OKCONSENT_DIR . 'includes/class-okconsent-plugin.php';

OKConsent_Plugin::init();
