/**
 * Passes the visitor's choice from the OKConsent script to the
 * WP Consent API. Configuration (the runtime's global name and the category
 * mapping) comes from window.okcWpConsentApi, printed by the plugin.
 */
( function () {
	'use strict';

	var config = window.okcWpConsentApi;
	var runtime = config && window[ config.global ];

	// The script did not load (blocked or offline): leave the API's defaults,
	// which deny everything beyond functional under "optin".
	if ( ! runtime || typeof window.wp_set_consent !== 'function' ) {
		return;
	}

	var api = [ 'functional', 'preferences', 'statistics', 'statistics-anonymous', 'marketing' ];

	/**
	 * Sets every API category from a runtime record (null: no valid choice).
	 *
	 * @param {Object|null} record Copy of the runtime's current record.
	 */
	function sync( record ) {
		var granted = {};
		if ( record && Array.isArray( record.categories ) ) {
			record.categories.forEach( function ( category ) {
				( config.map[ category ] || [] ).forEach( function ( name ) {
					granted[ name ] = true;
				} );
			} );
		}
		// "necessary" is always on, whatever the record says.
		( config.map.necessary || [] ).forEach( function ( name ) {
			granted[ name ] = true;
		} );

		api.forEach( function ( name ) {
			if ( granted[ name ] ) {
				window.wp_set_consent( name, 'allow' );
			} else if ( window.wp_has_consent( name ) ) {
				// Revoke an earlier choice (withdrawal, a new revision, an
				// expired record); write nothing for categories never allowed.
				window.wp_set_consent( name, 'deny' );
			}
		} );
	}

	runtime.on( 'consent', sync );
	// The stored choice is announced once on load; this catches it if it fired
	// before this script ran.
	runtime.ready().then( function () {
		sync( runtime.get() );
	} );
}() );
