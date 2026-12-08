# Launch Gate

Closes a WooCommerce store before launch.

## Modes

- **Off**: nothing is blocked.
- **Coming soon**: visitors see a page you pick (built with the block editor) on every front-end URL. HTTP 503, `noindex`, no cache. Purchases are blocked for them.
- **Admin-only purchases**: the site is visible to everyone. Only administrators and shop managers can add to cart, check out or pay.

Administrators and shop managers always keep full access. Sign in at `wp-login.php`.

## Settings

Settings > Launch Gate. To lock the mode per environment, define the constant in `wp-config.php`:

```php
define( 'LAUNCH_GATE_MODE', 'admin_purchases' ); // off | coming_soon | admin_purchases
```

## Left open while closed

REST API, `wc-api` (payment and ERP webhooks), `wc-ajax`, `robots.txt`, sitemaps, `wp-login.php`, `wp-admin`.

## Pre-launch page styling

While closed, the body gets the class `launch-gate-closed`. Themes can use it to hide cart, account or search in the header.

## Filters

- `launch_gate_bypass_capability` (default `manage_woocommerce`)
- `launch_gate_request_is_exempt`
