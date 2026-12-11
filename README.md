# Launch Gate

One switch to close a WooCommerce store, before launch or for temporary maintenance.

## How it works

- **Store open**: nothing is blocked.

- **Store closed**: visitors see the closed page on every front-end URL (HTTP 200, `noindex`, cacheable). Cart, checkout and payments are blocked for them.

The store is **closed by default**, also on a fresh install, until someone opens it. Administrators and shop managers always see the real store, can sign in at `wp-login.php` and can buy.

## Where to set it

- WooCommerce > Launch Gate (or Settings > Launch Gate without WooCommerce).
- Admin bar: "Store open / Store closed" with a quick switch.

## Preview link

In the settings, "Generate link" creates `https://your-site/?preview=TOKEN`. A visitor who opens it (no sign-in needed) gets a session cookie and uses the store as if it were open: sign up, sign in, cart, checkout. Everyone else keeps seeing the closed page. "Generate new link" or "Revoke link" ends every open preview session. Orders are real.

Pages served with the preview cookie are sent `no-store` and `noindex`. If a CDN caches HTML ("Cache Everything"), add a bypass rule for the cookie `launch_gate_preview`.

## Closed page

By default the published page with the slug `loja-fechada` or `store-closed`. Pick another page in the settings. If none exists, a simple built-in message is shown.

## WooCommerce "Coming soon"

Closing the store turns on WooCommerce's "Coming soon" site visibility. Opening turns it off. The plugin serves its own closed page instead of the WooCommerce one.

## Left open while closed

REST API, `wc-api` (payment and ERP webhooks), `wc-ajax`, and the real `/robots.txt`, `/favicon.ico` and `/wp-sitemap*` files (matched by path only), `wp-login.php`, `wp-admin`.

## Styling

While closed, visitors get the body class `launch-gate-closed`. Themes can use it to hide cart, account or search.

## Filters

- `launch_gate_bypass_capability` (default `manage_woocommerce`)
- `launch_gate_request_is_exempt`
