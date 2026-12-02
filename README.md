# Headless WP Helper

WordPress plugin that turns a site into a **headless CMS** for the
[Next.js for WordPress](https://github.com/dk-wordpress/nextjs-wordpress-woocommerce-gravityforms-yoast-acf) frontend.
Supports **WooCommerce, ACF, Yoast SEO and Gravity Forms**.

> **Frontend app:** [dk-wordpress/nextjs-wordpress-woocommerce-gravityforms-yoast-acf](https://github.com/dk-wordpress/nextjs-wordpress-woocommerce-gravityforms-yoast-acf)
> — the Next.js site this plugin is made for. You need both.

## Table of Contents

- [Features](#features)
- [Requirements](#requirements)
- [Installation](#installation)
- [Settings](#settings)
- [Modules](#modules)
- [wp-config.php constants](#wp-configphp-constants)
- [REST endpoints](#rest-endpoints)
- [Cache revalidation](#cache-revalidation)
- [Supported plugins](#supported-plugins)
- [Development](#development)

## Features

- **Works with any theme** - the classic frontend is closed (404 + noindex or redirect), admin stays as is
- **Modular** - every feature is a module you switch on or off in **Settings → Headless**
- **Secure REST** - the API requires login; the frontend server signs in with an Application Password of a low-privilege user
- **Instant cache updates** - on every change the plugin tells Next.js exactly which cache tags to refresh, with retries
- **Frontend admin bar** - editors see "Edit this page" on the Next.js site via a short-lived signed token
- **Permalinks from WordPress** - post/category/tag/product bases and custom post types are published for the frontend router
- **Tested** - PHPUnit (unit + integration on real WP), WPCS 3 clean, Plugin Check clean

## Requirements

- WordPress **6.4+** (tested up to 7.1)
- PHP **7.4+**
- The Next.js frontend from the [app repository](https://github.com/dk-wordpress/nextjs-wordpress-woocommerce-gravityforms-yoast-acf)

## Installation

1. Download the plugin zip (or clone this repo) into `wp-content/plugins/` and activate **Headless**.
2. Create a user with the **Subscriber** role and generate an **Application Password** for it
   (Users → Profile → Application Passwords).
3. Open **Settings → Headless** and fill in the settings below.
4. Put the same values into the frontend's `.env.local`: `WP_URL`, `WP_USER`, `WP_APP_PASSWORD`, `REVALIDATE_SECRET`.
5. Assign menus to **Next.js: Header**, **Next.js: Header (mobile)** and **Next.js: Footer**.

## Settings

**Settings → Headless** (stored in the `headless_settings` option, also editable via `/wp/v2/settings`):

| Setting | Default | Description |
| --- | --- | --- |
| **Frontend URL** | — | Public address of the Next.js site. Used for redirects, preview links, sitemaps and the revalidation webhook. Overridden by `HEADLESS_FRONTEND_URL`. |
| **Redirect visitors to the frontend** | off | Off: the classic WP frontend shows a 404 + `noindex` notice. On: visitors are redirected to the same path on the frontend. |
| **Redirect status** | `302` | HTTP status for that redirect: `301`, `302`, `307` or `308`. |
| **Register menu locations** | on | Adds the `header_menu`, `header_menu_mobile` and `footer_menu` locations (shown as "Next.js: …"). |
| **Public REST prefixes** | `/wc/store` | REST routes guests may call without login (the WooCommerce Store API for cart/checkout). |
| **Webhook secret** | — | Shared secret for `POST {frontend}/api/revalidate`. Must equal `REVALIDATE_SECRET` on the frontend. Overridden by `HEADLESS_REVALIDATE_SECRET`. |
| **Frontend API user** | — | Login of the user the frontend server authenticates as. Without it all `headless/v1` routes are closed. Overridden by `HEADLESS_API_USER`. |
| **Modules** | all on | Toggle each module below. |

## Modules

| Module | What it does |
| --- | --- |
| **Frontend** | Closes the public WP site (404 + noindex or redirect), registers menu locations, `robots.txt` → `Disallow: /`. |
| **REST API: login required** | Guests get `401`; public prefixes stay open. |
| **Menus** | `GET /headless/v1/menus/{location}` — menu tree for a location. |
| **Reading settings** | `GET /headless/v1/settings/reading` — front page, posts page, posts per page, "discourage search engines" (+ GraphQL). |
| **ACF options** | `GET /headless/v1/options` — ACF options page fields (+ GraphQL `headlessOptions`). |
| **ACF Flexible Content** | Normalized flexible sections of posts/pages (`headless_sections` / GraphQL `headlessSections`): images, links, posts, terms. |
| **Comments** | Threaded comments and submission honoring Settings → Discussion; WooCommerce product reviews; works with Disable Comments. |
| **WooCommerce checkout** | `GET /headless/v1/checkout-settings` — countries, payment and shipping settings for the checkout page. |
| **WooCommerce My Account** | Login, registration, lost/reset password, orders, addresses, downloads, profile; customer token for the Store API; rate limited. |
| **Gravity Forms** | Form schema and submission through `GFAPI` (validation, conditional logic, multi-page forms, confirmations). |
| **Redirects** | `GET /headless/v1/redirects` — URL rules from the **Redirection** plugin (redirects, 404/410) for the frontend proxy. |
| **Search** | `GET /headless/v1/search` — **Relevanssi** search when installed, core search otherwise (+ GraphQL flag). |
| **Cache revalidation** | Sends affected cache tags to the frontend after every change; retries via Action Scheduler (1 / 5 / 15 min). |

Always on (not modules): **custom post order** support (Simple Custom Post Order, Post Types Order, Taxonomy Terms Order),
the **staff admin bar** token, and `GET /headless/v1/meta` (API version, modules, cache tags, permalink bases, custom post types).

## wp-config.php constants

Constants win over the values saved in the settings page — handy for secrets and per-environment URLs:

```php
define( 'HEADLESS_FRONTEND_URL', 'https://your-next-site.com' );
define( 'HEADLESS_REVALIDATE_SECRET', 'long-random-string' );   // = REVALIDATE_SECRET on the frontend
define( 'HEADLESS_API_USER', 'apiuser' );                       // Frontend API user login
define( 'HEADLESS_STAFF_SECRET', 'another-long-random-string' ); // Optional: admin-bar secret (= STAFF_TOKEN_SECRET)
```

## REST endpoints

All under `/wp-json/headless/v1/`, available only to the Frontend API user (except account routes, which use the customer token):

```
GET  /meta                        # API version, enabled modules, cache tags, routing (permalinks, CPT)
GET  /menus/{location}            # Menu tree
GET  /settings/reading            # Reading settings
GET  /options                     # ACF options
GET  /checkout-settings           # WooCommerce checkout settings
GET  /redirects                   # Redirection rules
GET  /search?s=…                  # Relevanssi / core search
GET  /comments/{post_id}          # Comment thread;  POST /comments — new comment
GET  /forms/{id}                  # Gravity Forms schema;  POST /forms/{id}/submit
POST /auth/login | logout | register | lost-password | reset-password    # Customer auth
GET  /auth/settings               # Registration / password options
GET  /account  /account/orders  /account/downloads  /account/details   # My Account
POST /revalidate                  # Manual cache flush (admin)
```

## Cache revalidation

1. A post, product, term, menu, comment or setting changes.
2. After the response is sent (`fastcgi_finish_request()`), the plugin posts
   `{"tags": [...]}` to `{frontend}/api/revalidate` with the `X-Headless-Secret` header.
3. If the frontend is down, Action Scheduler retries after 1, 5 and 15 minutes.

Stock changes refresh only the product page; stock status changes refresh the shop. WooCommerce options are
filtered by an allow-list so unrelated settings don't flush the cache.

## Supported plugins

WooCommerce · Advanced Custom Fields (options, Flexible Content) · Yoast SEO · Gravity Forms · WPGraphQL ·
Redirection · Relevanssi · Disable Comments · Disable Blog · Simple Custom Post Order · Post Types Order ·
Taxonomy Terms Order · CPT UI

## Development

```bash
npm install && npm run build        # Settings page (React, @wordpress/scripts) → build/
composer install
composer test                       # Unit tests (Brain Monkey, no WordPress needed)
WP_LOAD_PATH=/path/to/wp-load.php composer test:integration   # REST permission matrix on a real WP
vendor/bin/phpcs                    # WordPress Coding Standards
```

---

License: GPLv2 or later.
