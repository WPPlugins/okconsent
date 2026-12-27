=== OKConsent ===
Contributors: okconsent
Tags: consent, cookies, privacy, cookie banner, cookie consent
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.1.0
License: MIT
License URI: https://opensource.org/licenses/MIT

Cookie consent that scans your site, checks in a real browser whether its blocking works, and can be set up by your AI agent.

== Description ==

OKConsent shows a cookie banner on your site and keeps trackers, pixels and embeds that need consent from loading until the visitor agrees. Three things make it work:

* **Scanning:** OKConsent opens your site in a real browser and finds services it uses, including ones other plugins add; you review the proposal.
* **Checked blocking:** OKConsent visits your site like a visitor, tries accepting, rejecting, choosing one category and withdrawing consent, and shows what loaded and when.
* **Set up with your AI agent:** if you use one, it can scan, set up and check your site for you; changes to what visitors see wait for your approval.

On WordPress the plugin also loads OKConsent's script first in the page's head. Before the page is sent to the browser, it holds back the scripts and embeds of services in your banner that need consent. It passes the visitor's choice on to plugins that use the WP Consent API. You set up the banner and its texts in your OKConsent account; in WordPress you only enter your site ID. This plugin does not provide legal advice and does not claim any certification. It has no IAB TCF integration.

= Requirements =

* An OKConsent account (the free plan covers one site) and a published site configuration. The plugin does nothing until you enter your site ID.
* WordPress 6.2 or later and PHP 7.4 or later.
* Optional: the WP Consent API plugin.

= External services =

This plugin connects to the OKConsent delivery network at `cdn.okconsent.com` (a content delivery network in the EU):

* **Every page view:** the visitor's browser loads one JavaScript file, `/s/<site-id>.js?src=wordpress-plugin`, from the delivery network. Like any request to a third-party server, this makes the visitor's IP address and browser details visible to that server. The file contains your published configuration and the consent script. Nothing else is sent to the delivery network.
* **On your server:** the plugin fetches your published configuration, `/s/<site-id>.json`, to learn which scripts and embeds to hold back. At most once every 15 minutes (after a network error, again within a minute), and again when you save the settings or press "Refresh blocking rules". The request carries no cookies and no data about your visitors; the user agent names the plugin and its version, not your site.
* **Each visitor decision, unless you switch consent records off:** the consent script sends one small record per visitor decision to the OKConsent API at `api.okconsent.com` (site ID, random consent ID, the version of the consent question, the choices, a timestamp, the language, the page path without query string, and where the visitor decided, such as the banner or the settings). The record stores no IP address and no user agent. Consent records are on for every site by default and kept for 365 days; you can switch them off through the OKConsent API.

The `src=wordpress-plugin` part of the script's address is the same on every site that uses this plugin, and the consent script ignores it. When OKConsent checks your site, it reads the address from your page and notes that the script was installed with this plugin. The parameter says nothing about your visitors or your pages.

The service's [terms](https://okconsent.com/terms/) and [privacy policy](https://okconsent.com/privacy/) apply; in German: [AGB](https://okconsent.com/de/agb/) and [Datenschutzerklärung](https://okconsent.com/de/datenschutz/).

== Installation ==

1. Install and activate the plugin.
2. Open Settings > OKConsent and enter your site ID. You can find it in your OKConsent dashboard, in the site's code task.
3. Optional: install and activate the WP Consent API plugin.
4. Reload your site. Open the page source and check that `<script src=".../s/<site-id>.js?src=wordpress-plugin">` is the first script in the head.

If you use a caching, minifying or script-deferring plugin, exclude that script from combining, delaying and deferring. The plugin marks the tag with `data-no-optimize`, `data-no-defer`, `data-no-minify` and `data-cfasync="false"`, which several of them respect.

== Frequently Asked Questions ==

= Which scripts does the server block? =

Scripts and embeds that are in your page when WordPress sends it and belong to a service in your banner that needs consent. This includes scripts other plugins or your theme add to the page, such as a header-and-footer code plugin, an analytics plugin or a tracking code in your theme, and videos added with the Embed block. The visitor's browser loads them only after the visitor agrees, in the same order as before. Code that WordPress adds to a held script, and scripts that depend on it in WordPress, are held with it, so nothing runs before the script it needs. Scripts that another script adds to the page while it runs are not part of the page WordPress sends. OKConsent's script in the browser keeps them back when it sees them. If the browser has already requested one before OKConsent's script could stop it, the request cannot be taken back. The check in your OKConsent account shows what reached a service before the visitor agreed. The plugin changes only pages that load OKConsent's script. Your login page, feeds and other output that is not a page stay unchanged.

= Which embeds does the server hold back? =

Embeds that are in your page: a video you add with the Embed block, an address on its own line, the `[embed]` shortcode, or a frame written directly into your page or added by a page builder. When the frame's address belongs to a service in your banner that needs consent, for example YouTube, the frame is sent without its address, so the visitor's browser does not contact the service. OKConsent's script shows a placeholder in its place and loads the frame once the visitor allows it.

= What if the rules cannot be loaded? =

The site keeps working. The plugin then holds nothing back on the server and the consent script in the browser holds back matching scripts and embeds; it keeps no older copy of the rules. After a network error (a timeout, no connection) it tries again within a minute. After any other failure, such as "file not found" or a file that is not the configuration of your site, it waits 15 minutes before asking again, because asking sooner would not change the answer. Settings > OKConsent shows the state of the rules and has a button to try right away.

= What if the consent script cannot be loaded? =

Scripts and embeds the server has already held back stay held back, so they do not run without a decision.

= Which categories does the WP Consent API get? =

* necessary (always on): functional
* functional: preferences
* analytics: statistics and statistics-anonymous
* marketing: marketing
* media: no equivalent, allows nothing

Nothing is allowed that the visitor did not accept: statistics-anonymous follows analytics, and media never allows marketing. The consent type is "optin". The plugin writes the WP Consent API's own cookies (`wp_consent_<category>`), which hold the visitor's choice; the API sets their lifetime (30 days by default).

If the site needs no consent at all (no service in your configuration requires it), there is no banner and no decision, so the WP Consent API keeps denying everything beyond functional. Plugins that follow the API then stay off until you have a service that needs consent, or until you change them.

= Does the banner work with my page builder or theme? =

The banner is drawn by the consent script in a shadow root, independent of your theme and page builder.

= Does the banner show a link to OKConsent? =

On OKConsent's free plan it does: a small "Powered by OKConsent" link to okconsent.com under the banner's buttons ("Bereitgestellt von OKConsent" in German). The OKConsent service adds it to your site's script; the plugin itself adds no link or credit to your site. On a paid plan the banner has no such link.

= Can I use a staging environment? =

Yes. Enter the same site ID on the copy and add the copy's address to your site in OKConsent. This works for a test address with a word like "staging" or "test" (such as staging.example.com) and for a preview address that carries your domain's name (such as example.vercel.app). Any other address under another domain you add in OKConsent as a site of its own. Any other subdomain of your domain, apart from its www address, belongs to your site with a licence. Leave the "Script address" field in the settings empty.

= Where is the data stored? =

Plugin settings and cached blocking rules are stored in your WordPress database (one option and a few transients) and removed when you delete the plugin.

== Screenshots ==

1. The banner on a WordPress site. The YouTube video waits behind a placeholder until the visitor agrees.
2. A passed check in the OKConsent dashboard: nothing that needs consent loads before visitors agree.
3. Settings > OKConsent: your site ID, and the state of the script and the blocking rules.

== Changelog ==

= 0.1.0 =
* First version: site ID setting, script first in the head, scripts and embeds held back on the server, WP Consent API integration, German interface translations in the zip.

== Upgrade Notice ==

= 0.1.0 =
First version.
