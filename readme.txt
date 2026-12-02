=== Headless ===
Contributors: dmitriykudleichuk
Tags: headless, nextjs, rest api, woocommerce, gravity forms
Requires at least: 6.4
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

WordPress as a headless CMS for a Next.js frontend.

== Description ==

Every part is a module you switch on or off in Settings → Headless:

* Frontend — closes the public WordPress site (404 + noindex, or a redirect to the frontend), registers menu locations, robots.txt "Disallow: /". Works with any theme.
* REST API: login required — guests get 401; the frontend server signs in with an Application Password. Public prefixes (default /wc/store).
* Menus — GET /headless/v1/menus/{location}.
* Reading settings — GET /headless/v1/settings/reading (+ GraphQL readingSettings.blogPublic).
* ACF options — GET /headless/v1/options.
* Comments — threads and submission honoring Settings → Discussion, product reviews (REST + GraphQL).
* WooCommerce checkout — GET /headless/v1/checkout-settings.
* WooCommerce My Account — login, registration, password reset, orders, addresses, downloads.
* Gravity Forms — form schema and submission through GFAPI (conditional logic, multi-page forms).
* Cache revalidation — on every change WordPress posts the cache tags to {frontend}/api/revalidate.

Constants for wp-config.php (override the settings): HEADLESS_FRONTEND_URL, HEADLESS_REVALIDATE_SECRET.

== Development ==

The settings page is built with @wordpress/scripts: `npm install && npm run build` (output in build/).

== Changelog ==

= 1.0.2 =
* Security: the customer token logs in only on Store API routes (the query string no longer counts).
* Security: failed logins can no longer lock the owner out — only IPs that already failed are stopped; a password reset clears the counters.
* Admin bar token lives 2 hours; optional HEADLESS_STAFF_SECRET.

= 1.0.1 =
* Settings page: the "Generate" button sits next to the webhook secret field again.

= 1.0.0 =
* Replaces the headless-* mu-plugins and the Headless theme: works with any theme.
