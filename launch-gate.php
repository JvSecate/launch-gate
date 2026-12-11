<?php
/**
 * Plugin Name: Launch Gate
 * Description: Closes the store with one switch. While closed, visitors see a chosen page; administrators keep full access and can buy. Also usable for temporary maintenance.
 * Version: 0.1.5
 * Author: Jv Secate
 * Text Domain: launch-gate
 * Domain Path: /languages
 * Requires at least: 6.0
 * Requires PHP: 8.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'LAUNCH_GATE_VERSION', '0.1.5' );
define( 'LAUNCH_GATE_OPTION', 'launch_gate' );

/* ---------------------------------------------------------------------------
 * Settings
 * ------------------------------------------------------------------------ */

function launch_gate_settings() {
	$saved = get_option( LAUNCH_GATE_OPTION, array() );
	$saved = is_array( $saved ) ? $saved : array();

	// Migrate the old "mode" setting: only "coming_soon" was a closed store.
	if ( ! array_key_exists( 'closed', $saved ) && isset( $saved['mode'] ) ) {
		$saved['closed'] = 'coming_soon' === $saved['mode'] ? 1 : 0;
	}

	return wp_parse_args(
		$saved,
		array(
			'closed'         => 1,
			'page_id'        => 0,
			'blocked_notice' => '',
			'preview_token'  => '',
		)
	);
}

/* ---------------------------------------------------------------------------
 * Preview link
 * ------------------------------------------------------------------------ */

define( 'LAUNCH_GATE_PREVIEW_COOKIE', 'launch_gate_preview' );

function launch_gate_preview_token() {
	return (string) launch_gate_settings()['preview_token'];
}

function launch_gate_preview_url() {
	$token = launch_gate_preview_token();

	return '' === $token ? '' : add_query_arg( 'preview', rawurlencode( $token ), home_url( '/' ) );
}

function launch_gate_set_preview_token( $token ) {
	$settings                  = launch_gate_settings();
	$settings['preview_token'] = $token;
	update_option( LAUNCH_GATE_OPTION, $settings );
}

/** Value stored in the visitor's cookie. It changes whenever the token changes. */
function launch_gate_preview_cookie_value( $token ) {
	return hash_hmac( 'sha256', 'launch-gate-preview|' . $token, wp_salt( 'auth' ) );
}

/** True when the visitor holds a cookie made from the current preview token. */
function launch_gate_preview_active() {
	$token = launch_gate_preview_token();
	if ( '' === $token || empty( $_COOKIE[ LAUNCH_GATE_PREVIEW_COOKIE ] ) ) {
		return false;
	}

	return hash_equals( launch_gate_preview_cookie_value( $token ), (string) wp_unslash( $_COOKIE[ LAUNCH_GATE_PREVIEW_COOKIE ] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
}

// Opening the secret link sets the session cookie and returns to the same address without the token.
add_action(
	'init',
	function () {
		if ( is_admin() || empty( $_GET['preview'] ) || ! is_string( $_GET['preview'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		$token = launch_gate_preview_token();
		$given = sanitize_text_field( wp_unslash( $_GET['preview'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( '' === $token || ! hash_equals( $token, $given ) ) {
			return;
		}
		$value = launch_gate_preview_cookie_value( $token );
		setcookie(
			LAUNCH_GATE_PREVIEW_COOKIE,
			$value,
			array(
				'expires'  => 0,
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => COOKIE_DOMAIN,
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
		$_COOKIE[ LAUNCH_GATE_PREVIEW_COOKIE ] = $value;
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow' );
		wp_safe_redirect( remove_query_arg( 'preview' ) );
		exit;
	},
	1
);

// Pages seen through the preview link are never cached or indexed.
add_action(
	'send_headers',
	function () {
		if ( launch_gate_is_closed() && launch_gate_preview_active() ) {
			nocache_headers();
			header( 'Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0' );
			header( 'X-Robots-Tag: noindex, nofollow' );
		}
	},
	0
);

add_filter(
	'wp_robots',
	function ( $robots ) {
		if ( launch_gate_is_closed() && launch_gate_preview_active() ) {
			$robots['noindex']  = true;
			$robots['nofollow'] = true;
			unset( $robots['index'], $robots['follow'] );
		}

		return $robots;
	}
);

add_action(
	'admin_post_launch_gate_preview',
	function () {
		check_admin_referer( 'launch_gate_preview' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'launch-gate' ), '', array( 'response' => 403 ) );
		}
		$do = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		if ( 'generate' === $do ) {
			launch_gate_set_preview_token( wp_generate_password( 32, false, false ) );
		} elseif ( 'revoke' === $do ) {
			launch_gate_set_preview_token( '' );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=launch-gate' ) );
		exit;
	}
);

function launch_gate_is_closed() {
	return (bool) launch_gate_settings()['closed'];
}

/**
 * Users who keep full access: administrators and shop managers by default.
 */
function launch_gate_user_can_bypass() {
	if ( launch_gate_preview_active() ) {
		return true;
	}
	if ( ! is_user_logged_in() ) {
		return false;
	}
	$capability = apply_filters( 'launch_gate_bypass_capability', 'manage_woocommerce' );

	return current_user_can( $capability ) || current_user_can( 'manage_options' );
}

function launch_gate_blocks_purchases() {
	return launch_gate_is_closed() && ! launch_gate_user_can_bypass();
}

function launch_gate_is_closed_for_visitor() {
	return launch_gate_blocks_purchases();
}

function launch_gate_blocked_notice() {
	$text = trim( (string) launch_gate_settings()['blocked_notice'] );

	return '' !== $text ? $text : __( 'The store is closed. Purchases are not available right now.', 'launch-gate' );
}

/**
 * Open or close the store and keep WooCommerce's "Coming soon" site visibility in step.
 */
function launch_gate_set_closed( $closed ) {
	$settings           = launch_gate_settings();
	$settings['closed'] = $closed ? 1 : 0;
	unset( $settings['mode'] );
	update_option( LAUNCH_GATE_OPTION, $settings );
	launch_gate_sync_woocommerce( (bool) $closed );
}

function launch_gate_sync_woocommerce( $closed ) {
	if ( ! class_exists( 'WooCommerce' ) ) {
		return;
	}
	update_option( 'woocommerce_coming_soon', $closed ? 'yes' : 'no' );
	if ( $closed ) {
		update_option( 'woocommerce_store_pages_only', 'no' );
	}
}

// Closed from the first activation: save the default and turn on WooCommerce "Coming soon".
register_activation_hook(
	__FILE__,
	function () {
		if ( false === get_option( LAUNCH_GATE_OPTION ) ) {
			launch_gate_set_closed( true );
		}
	}
);

// Closed by default: until the setting is saved once, the store is closed. Save that default and sync WooCommerce.
add_action(
	'admin_init',
	function () {
		if ( false === get_option( LAUNCH_GATE_OPTION ) ) {
			launch_gate_set_closed( true );
		}
	}
);

add_action(
	'init',
	function () {
		load_plugin_textdomain( 'launch-gate', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
	}
);

/* ---------------------------------------------------------------------------
 * Closed page
 * ------------------------------------------------------------------------ */

/**
 * The page shown while closed: the one chosen in settings, otherwise the published
 * page with the slug "loja-fechada" or "store-closed".
 */
function launch_gate_page_id() {
	$page_id = absint( launch_gate_settings()['page_id'] );
	if ( $page_id && 'publish' === get_post_status( $page_id ) ) {
		return $page_id;
	}
	foreach ( array( 'loja-fechada', 'store-closed' ) as $slug ) {
		$page = get_page_by_path( $slug );
		if ( $page && 'publish' === $page->post_status ) {
			return (int) $page->ID;
		}
	}

	return 0;
}

/**
 * Requests that must keep working while closed: REST API, WooCommerce webhooks and AJAX
 * (they answer on their own and never print store pages), plus the real robots.txt,
 * favicon and sitemap files. The files are matched by path, not by query string, so
 * "?robots=1" on a store URL does not open the store.
 */
function launch_gate_request_is_exempt( $query_vars ) {
	foreach ( array( 'rest_route', 'wc-api', 'wc-ajax' ) as $key ) {
		if ( ! empty( $query_vars[ $key ] ) || isset( $_GET[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return true;
		}
	}

	$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
	$base = rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
	if ( '' !== $base && 0 === strpos( $path, $base . '/' ) ) {
		$path = substr( $path, strlen( $base ) );
	}
	if ( preg_match( '#^/(robots\.txt|favicon\.ico|wp-sitemap[^/]*\.(xml|xsl)|wp-json(/.*)?)$#', $path ) ) {
		return true;
	}

	return (bool) apply_filters( 'launch_gate_request_is_exempt', false, $query_vars );
}

// Serve the closed page on every front-end URL. The URL does not change.
add_filter(
	'request',
	function ( $query_vars ) {
		if ( ! launch_gate_is_closed_for_visitor() || launch_gate_request_is_exempt( $query_vars ) ) {
			return $query_vars;
		}
		$page_id = launch_gate_page_id();
		if ( ! $page_id ) {
			return $query_vars;
		}

		return array( 'page_id' => $page_id );
	},
	20
);

add_action(
	'template_redirect',
	function () {
		if ( ! launch_gate_is_closed_for_visitor() || launch_gate_request_is_exempt( array() ) ) {
			return;
		}
		if ( ! launch_gate_page_id() ) {
			launch_gate_render_fallback();
		}
		// HTTP 200 with noindex so the page can be cached.
		status_header( 200 );
		header( 'X-Robots-Tag: noindex, nofollow' );
	},
	0
);

// WooCommerce's own "Coming soon" screen stays out of the way: this plugin serves the closed page.
add_filter(
	'woocommerce_coming_soon_exclude',
	function ( $exclude ) {
		return ( launch_gate_is_closed_for_visitor() || launch_gate_preview_active() ) ? true : $exclude;
	}
);

add_filter(
	'body_class',
	function ( $classes ) {
		if ( launch_gate_is_closed_for_visitor() ) {
			$classes[] = 'launch-gate-closed';
		}

		return $classes;
	}
);

add_filter(
	'wp_robots',
	function ( $robots ) {
		if ( launch_gate_is_closed_for_visitor() ) {
			$robots['noindex']  = true;
			$robots['nofollow'] = true;
			unset( $robots['index'], $robots['follow'] );
		}

		return $robots;
	}
);

/**
 * Minimal page when no closed page exists.
 */
function launch_gate_render_fallback() {
	status_header( 200 );
	header( 'X-Robots-Tag: noindex, nofollow' );
	header( 'Content-Type: text/html; charset=' . get_bloginfo( 'charset' ) );
	printf(
		'<!doctype html><html lang="%1$s"><head><meta charset="%2$s"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow"><title>%3$s</title></head><body style="font-family:sans-serif;display:grid;place-items:center;min-height:100vh;margin:0;text-align:center"><main><h1>%3$s</h1><p>%4$s</p></main></body></html>',
		esc_attr( get_bloginfo( 'language' ) ),
		esc_attr( get_bloginfo( 'charset' ) ),
		esc_html( get_bloginfo( 'name' ) ),
		esc_html__( 'The store is closed for now. Please come back soon.', 'launch-gate' )
	);
	exit;
}

/* ---------------------------------------------------------------------------
 * Purchase guard (WooCommerce)
 * ------------------------------------------------------------------------ */

add_filter(
	'woocommerce_is_purchasable',
	function ( $purchasable ) {
		return launch_gate_blocks_purchases() ? false : $purchasable;
	},
	PHP_INT_MAX
);

add_filter(
	'woocommerce_variation_is_purchasable',
	function ( $purchasable ) {
		return launch_gate_blocks_purchases() ? false : $purchasable;
	},
	PHP_INT_MAX
);

add_filter(
	'woocommerce_add_to_cart_validation',
	function ( $valid ) {
		if ( launch_gate_blocks_purchases() ) {
			wc_add_notice( launch_gate_blocked_notice(), 'error' );

			return false;
		}

		return $valid;
	},
	1
);

add_action(
	'woocommerce_after_checkout_validation',
	function ( $data, $errors ) {
		if ( launch_gate_blocks_purchases() ) {
			$errors->add( 'launch_gate_blocked', launch_gate_blocked_notice() );
		}
	},
	1,
	2
);

add_filter(
	'woocommerce_available_payment_gateways',
	function ( $gateways ) {
		return launch_gate_blocks_purchases() ? array() : $gateways;
	},
	PHP_INT_MAX
);

// Block Store API cart and checkout writes (block-based cart and checkout).
add_filter(
	'rest_pre_dispatch',
	function ( $result, $server, $request ) {
		if ( ! launch_gate_blocks_purchases() || 'GET' === $request->get_method() ) {
			return $result;
		}
		if ( preg_match( '#^/wc/store(/v\d+)?/(cart|checkout)#', $request->get_route() ) ) {
			return new WP_Error( 'launch_gate_blocked', launch_gate_blocked_notice(), array( 'status' => 403 ) );
		}

		return $result;
	},
	10,
	3
);

/* ---------------------------------------------------------------------------
 * Admin bar: status and quick switch
 * ------------------------------------------------------------------------ */

add_action(
	'admin_bar_menu',
	function ( $bar ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$closed = launch_gate_is_closed();
		$bar->add_node(
			array(
				'id'    => 'launch-gate',
				'title' => $closed ? __( 'Store closed', 'launch-gate' ) : __( 'Store open', 'launch-gate' ),
				'href'  => admin_url( 'admin.php?page=launch-gate' ),
				'meta'  => array( 'class' => $closed ? 'launch-gate-bar-closed' : 'launch-gate-bar-open' ),
			)
		);
		$bar->add_node(
			array(
				'parent' => 'launch-gate',
				'id'     => 'launch-gate-toggle',
				'title'  => $closed ? __( 'Open the store', 'launch-gate' ) : __( 'Close the store', 'launch-gate' ),
				'href'   => wp_nonce_url( admin_url( 'admin-post.php?action=launch_gate_toggle' ), 'launch_gate_toggle' ),
			)
		);
	},
	100
);

add_action(
	'admin_post_launch_gate_toggle',
	function () {
		check_admin_referer( 'launch_gate_toggle' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'launch-gate' ), '', array( 'response' => 403 ) );
		}
		launch_gate_set_closed( ! launch_gate_is_closed() );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=launch-gate' ) );
		exit;
	}
);

add_action(
	'wp_head',
	function () {
		if ( is_admin_bar_showing() && launch_gate_is_closed() ) {
			echo '<style>#wp-admin-bar-launch-gate>.ab-item{background:#b32d2e!important;color:#fff!important}</style>';
		}
	}
);
add_action(
	'admin_head',
	function () {
		if ( launch_gate_is_closed() ) {
			echo '<style>#wp-admin-bar-launch-gate>.ab-item{background:#b32d2e!important;color:#fff!important}</style>';
		}
	}
);

/* ---------------------------------------------------------------------------
 * Dashboard widget and settings page
 * ------------------------------------------------------------------------ */

add_action(
	'admin_menu',
	function () {
		$capability = 'manage_options';
		if ( class_exists( 'WooCommerce' ) ) {
			add_submenu_page( 'woocommerce', __( 'Launch Gate', 'launch-gate' ), __( 'Launch Gate', 'launch-gate' ), $capability, 'launch-gate', 'launch_gate_render_settings' );
		} else {
			add_options_page( __( 'Launch Gate', 'launch-gate' ), __( 'Launch Gate', 'launch-gate' ), $capability, 'launch-gate', 'launch_gate_render_settings' );
		}
	},
	99
);

add_action(
	'admin_init',
	function () {
		register_setting(
			'launch_gate',
			LAUNCH_GATE_OPTION,
			array(
				'sanitize_callback' => function ( $input ) {
					$input  = is_array( $input ) ? $input : array();
					$closed = ! empty( $input['closed'] ) ? 1 : 0;
					launch_gate_sync_woocommerce( (bool) $closed );

					return array(
						'closed'         => $closed,
						'page_id'        => isset( $input['page_id'] ) ? absint( $input['page_id'] ) : 0,
						'blocked_notice' => isset( $input['blocked_notice'] ) ? sanitize_text_field( $input['blocked_notice'] ) : '',
						'preview_token'  => isset( $input['preview_token'] ) ? preg_replace( '/[^A-Za-z0-9]/', '', (string) $input['preview_token'] ) : launch_gate_preview_token(),
					);
				},
			)
		);
	}
);

function launch_gate_render_settings() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$settings = launch_gate_settings();
	$name     = LAUNCH_GATE_OPTION;
	$auto     = launch_gate_page_id();
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'Launch Gate', 'launch-gate' ); ?></h1>
		<form method="post" action="options.php">
			<?php settings_fields( 'launch_gate' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Store status', 'launch-gate' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="<?php echo esc_attr( $name ); ?>[closed]" value="1" <?php checked( ! empty( $settings['closed'] ) ); ?>>
							<strong><?php esc_html_e( 'Store closed', 'launch-gate' ); ?></strong>
						</label>
						<p class="description"><?php esc_html_e( 'While closed, visitors see the closed page on every address. Administrators and shop managers see the real store, can sign in at wp-login.php and can buy. Use it before launch or for temporary maintenance.', 'launch-gate' ); ?></p>
						<?php if ( class_exists( 'WooCommerce' ) ) : ?>
							<p class="description"><?php esc_html_e( 'WooCommerce "Coming soon" site visibility is switched on and off together with this setting.', 'launch-gate' ); ?></p>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="launch-gate-page"><?php esc_html_e( 'Closed page', 'launch-gate' ); ?></label></th>
					<td>
						<?php
						wp_dropdown_pages(
							array(
								'name'              => $name . '[page_id]',
								'id'                => 'launch-gate-page',
								'selected'          => absint( $settings['page_id'] ),
								'show_option_none'  => __( '— Automatic (page "Loja Fechada") —', 'launch-gate' ),
								'option_none_value' => 0,
							)
						);
						?>
						<p class="description">
							<?php
							echo $auto
								? esc_html( sprintf( /* translators: %s: page title */ __( 'Page in use now: %s.', 'launch-gate' ), get_the_title( $auto ) ) )
								: esc_html__( 'No published page found. A simple built-in message is shown instead.', 'launch-gate' );
							?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="launch-gate-notice"><?php esc_html_e( 'Blocked purchase message', 'launch-gate' ); ?></label></th>
					<td>
						<input type="text" class="regular-text" id="launch-gate-notice" name="<?php echo esc_attr( $name ); ?>[blocked_notice]" value="<?php echo esc_attr( $settings['blocked_notice'] ); ?>" placeholder="<?php echo esc_attr__( 'The store is closed. Purchases are not available right now.', 'launch-gate' ); ?>">
					</td>
				</tr>
			</table>
			<?php submit_button(); ?>
		</form>

		<h2><?php esc_html_e( 'Preview link', 'launch-gate' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Anyone who opens this link, even without signing in, uses the store as if it were open until they close the browser: sign up, sign in, add to cart and buy. Everyone else keeps seeing the closed page. Orders made this way are real.', 'launch-gate' ); ?></p>
		<?php $preview_url = launch_gate_preview_url(); ?>
		<?php if ( '' !== $preview_url ) : ?>
			<p>
				<input type="text" class="large-text code" id="launch-gate-preview-url" readonly value="<?php echo esc_attr( $preview_url ); ?>" onfocus="this.select()">
			</p>
			<p>
				<button type="button" class="button" onclick="var f=document.getElementById('launch-gate-preview-url');f.select();navigator.clipboard?navigator.clipboard.writeText(f.value):document.execCommand('copy');this.textContent=this.dataset.done;" data-done="<?php echo esc_attr__( 'Copied', 'launch-gate' ); ?>"><?php esc_html_e( 'Copy link', 'launch-gate' ); ?></button>
			</p>
		<?php else : ?>
			<p><em><?php esc_html_e( 'No preview link is active.', 'launch-gate' ); ?></em></p>
		<?php endif; ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin-right:8px">
			<input type="hidden" name="action" value="launch_gate_preview">
			<input type="hidden" name="do" value="generate">
			<?php wp_nonce_field( 'launch_gate_preview' ); ?>
			<?php submit_button( '' !== $preview_url ? __( 'Generate new link', 'launch-gate' ) : __( 'Generate link', 'launch-gate' ), 'secondary', 'submit', false ); ?>
		</form>
		<?php if ( '' !== $preview_url ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block">
				<input type="hidden" name="action" value="launch_gate_preview">
				<input type="hidden" name="do" value="revoke">
				<?php wp_nonce_field( 'launch_gate_preview' ); ?>
				<?php submit_button( __( 'Revoke link', 'launch-gate' ), 'delete', 'submit', false ); ?>
			</form>
			<p class="description"><?php esc_html_e( 'Generating a new link or revoking it ends every open preview session.', 'launch-gate' ); ?></p>
		<?php endif; ?>
	</div>
	<?php
}
