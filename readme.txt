=== ZiiZ Consent ===
Contributors: ziizly
Tags: cookie banner, consent, gdpr, cookies, privacy
Requires at least: 5.8
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Cookie banner and consent for WordPress: blocks tracking until visitors agree, supports Google Consent Mode v2, and keeps a record of every choice.

== Description ==

ZiiZ Consent connects your WordPress site to the ZiiZ Consent service (https://ziiz.app/consent). You design the banner, run the cookie scan and see consent records in the ZiiZ Consent console; this plugin puts the banner on your site and holds tracking back until a visitor agrees.

A free ZiiZ Consent account is needed (sign up at https://consent.ziiz.app/signup). The plugin does nothing until you enter the Site ID from that account.

= What the plugin does =

* Adds the banner script as the first script in `<head>` (synchronous, no async or defer), so blocking and Google Consent Mode v2 work before anything else runs.
* Holds back well-known tracking scripts that WordPress or another plugin adds: Google Analytics (gtag), Microsoft Clarity, Hotjar, Meta Pixel, Google Ads and AdSense, DoubleClick, LinkedIn and TikTok. They are printed inert and run only after consent for their category. You can add your own scripts by handle.
* Shortcodes for your cookie policy page: `[ziiz_declaration]` shows the cookie table and the visitor's own choice (`mode="table"` or `mode="status"` for one part), and `[ziiz_settings_link]Change my choice[/ziiz_settings_link]` opens the settings window.
* "Test connection" button: checks that the Site ID is right, the site is published and this website's address is allowed.
* Warns you when another consent plugin is active, because two banners at once break both.
* The banner language follows the page (`<html lang>`), so it works with WPML and Polylang.

= What the ZiiZ Consent console does =

* Banner text and look, in several languages.
* Cookie scan of your site, with a warning when something runs before consent.
* Consent records you can export, and a cookie declaration that updates itself.

= Limits =

Scripts that a theme or plugin prints by hand (not through WordPress) cannot be caught by the plugin. Mark them in your theme as `type="text/plain" data-cmp-category="analytics"`, and use the cookie scan ("before consent" warnings) to find them.

== External services ==

This plugin relies on the ZiiZ Consent service, operated by Ziiz (https://ziiz.app). The plugin is only an installer: the banner and the consent records come from the service. Nothing is sent until you enter a Site ID and save.

What is sent, and when:

* On every page view of your site, the visitor's browser loads the banner script from `https://api.consent.ziiz.app/sdk.js` and the published banner settings for your Site ID from `https://api.consent.ziiz.app`. The request carries the visitor's IP address and browser details, as any web request does.
* When a visitor makes or changes a choice in the banner, the browser sends a consent record to `https://api.consent.ziiz.app`: a random browser identifier created by the banner, the chosen categories, the banner and policy version, the language and the page path. The path is not sent if you turn off "Send the page address" in the plugin's advanced settings. The IP address is shortened and hashed before it is stored.
* When you press "Test connection" in the plugin settings, your WordPress server asks `https://api.consent.ziiz.app` for your site's published settings, sending your Site ID and your website address.

No cookies are set by the plugin itself. The banner stores the visitor's choice in their browser.

The plugin does not connect to any other service. It contains a list of well-known tracking script addresses (Google Analytics and Google Ads, Microsoft Clarity, Hotjar, Meta Pixel, DoubleClick, LinkedIn, TikTok) only to recognise those scripts when WordPress or another plugin adds them to a page, and to print them inert until the visitor consents. The plugin never loads or calls these addresses itself.

Terms of service: https://ziiz.app/terms-of-service
Privacy notice for the service: https://ziiz.app/product-privacy
Privacy policy: https://ziiz.app/privacy-policy

== Installation ==

1. Install and activate the plugin (Plugins > Add New, search for "ZiiZ Consent").
2. Create a free account at https://consent.ziiz.app/signup and add your website.
3. In the console, setup guide, copy the Site ID (or the whole code shown there).
4. In WordPress open Settings > ZiiZ Consent, paste it and press Save.
5. Back in the console, press "I added the code" and "Publish". Then press "Test connection" in the plugin settings.
6. Create a cookie policy page (for example /cookies) and add `[ziiz_declaration]` to it in a Shortcode block (not a Code or Preformatted block). Link to your privacy policy and cookie policy pages from the banner settings in the console.

Multisite: activate network-wide; each site stores its own settings and its own Site ID.

== Frequently Asked Questions ==

= Do I need a ZiiZ Consent account? =

Yes. The plugin connects your site to the ZiiZ Consent service, where the banner, the cookie scan and the consent records live. There is a free plan.

= Does it work with Google Consent Mode v2? =

Yes. The banner sets the default consent state before any Google tag runs and updates it when the visitor chooses.

= Does it work with Google Tag Manager? =

Yes. The Tag Manager container is not held back: it reads Consent Mode and holds its own tags back until consent.

= Will it slow down my site? =

The banner script is small and loaded once per page. It is loaded synchronously on purpose, because it has to run before tracking scripts to block them.

= I use another cookie plugin. Can I use both? =

No. Two banners at once break both. The plugin warns you when it finds another consent plugin; deactivate the other one.

= The test says the site is not published =

Open the console, setup guide, and press "Publish the first version". Then press "Test connection" again.

== Screenshots ==

1. Plugin settings: paste the Site ID, save, test the connection.
2. The cookie banner on a WordPress site.
3. Detailed choice by category.
4. The cookie policy page with the `[ziiz_declaration]` shortcode: cookie table and the visitor's own choice.
5. The ZiiZ Consent console: setup guide with the WordPress steps.

== Changelog ==

= 1.0.0 =
* First public release.
