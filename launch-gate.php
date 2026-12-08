<?php
/**
 * Plugin Name: Launch Gate
 * Description: Closes the store before launch. Shows a chosen page to visitors while administrators keep full access, or only blocks purchases by non-administrators (for testing on staging).
 * Version: 0.1.0
 * Author: Jv Secate
 * Text Domain: launch-gate
 * Domain Path: /languages
 * Requires at least: 6.0
 * Requires PHP: 8.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'LAUNCH_GATE_VERSION', '0.1.0' );
define( 'LAUNCH_GATE_OPTION', 'launch_gate' );

/**
 * Modes:
 * - off:             nothing is blocked.
 * - coming_soon:     visitors see the chosen page (HTTP 503, noindex). Purchases are blocked for them.
 * - admin_purchases: site is visible to everyone, only administrators can buy.
 *
 * The LAUNCH_GATE_MODE constant (wp-config) overrides the saved mode.
 */
function launch_gate_modes() {
	return array(
		'off'             => __( 'Off (store open)', 'launch-gate' ),
		'coming_soon'     => __( 'Coming soon (visitors see the pre-launch page)', 'launch-gate' ),
		'admin_purchases' => __( 'Admin-only purchases (site visible, only administrators can buy)', 'launch-gate' ),
	);
}

function launch_gate_settings() {
	$saved = get_option( LAUNCH_GATE_OPTION, array() );
	$saved = is_array( $saved ) ? $saved : array();

	return wp_parse_args(
		$saved,
		array(
			'mode'           => 'off',
			'page_id'        => 0,
			'blocked_notice' => '',
			'retry_after'    => 3600,
		)
	);
}

function launch_gate_mode_is_locked() {
	return defined( 'LAUNCH_GATE_MODE' ) && array_key_exists( (string) LAUNCH_GATE_MODE, launch_gate_modes() );
}

function launch_gate_mode() {
	if ( launch_gate_mode_is_locked() ) {
		return (string) LAUNCH_GATE_MODE;
	}
	$mode = launch_gate_settings()['mode'];

	return array_key_exists( $mode, launch_gate_modes() ) ? $mode : 'off';
}

/**
 * Users who keep full access: administrators and shop managers by default.
 */
function launch_gate_user_can_bypass() {
	if ( ! is_user_logged_in() ) {
		return false;
	}
	$capability = apply_filters( 'launch_gate_bypass_capability', 'manage_woocommerce' );

	return current_user_can( $capability ) || current_user_can( 'manage_options' );
}

function launch_gate_blocks_purchases() {
	return 'off' !== launch_gate_mode() && ! launch_gate_user_can_bypass();
}

function launch_gate_is_closed_for_visitor() {
	return 'coming_soon' === launch_gate_mode() && ! launch_gate_user_can_bypass();
}

function launch_gate_blocked_notice() {
	$text = trim( (string) launch_gate_settings()['blocked_notice'] );

	return '' !== $text ? $text : __( 'Purchases are not available yet.', 'launch-gate' );
}

add_action(
	'init',
	function () {
		load_plugin_textdomain( 'launch-gate', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
	}
);

/* ---------------------------------------------------------------------------
 * Pre-launch page
 * ------------------------------------------------------------------------ */

function launch_gate_page_id() {
	$page_id = absint( launch_gate_settings()['page_id'] );

	return $page_id && 'publish' === get_post_status( $page_id ) ? $page_id : 0;
}

/**
 * Query vars that must keep working while closed (webhooks, REST, AJAX, robots, feeds of the system).
 */
function launch_gate_request_is_exempt( $query_vars ) {
	foreach ( array( 'rest_route', 'wc-api', 'wc-ajax', 'robots', 'sitemap', 'sitemap-stylesheet', 'favicon' ) as $key ) {
		if ( ! empty( $query_vars[ $key ] ) || isset( $_GET[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return true;
		}
	}

	return (bool) apply_filters( 'launch_gate_request_is_exempt', false, $query_vars );
}

// Serve the chosen page on every front-end URL while closed. The URL does not change.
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
		$retry = max( 60, absint( launch_gate_settings()['retry_after'] ) );
		status_header( 503 );
		nocache_headers();
		header( 'Retry-After: ' . $retry );
		header( 'X-Robots-Tag: noindex, nofollow' );
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
	},
	0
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
 * Minimal page when no pre-launch page is chosen (or it is not published).
 */
function launch_gate_render_fallback() {
	status_header( 503 );
	nocache_headers();
	header( 'Retry-After: ' . max( 60, absint( launch_gate_settings()['retry_after'] ) ) );
	header( 'X-Robots-Tag: noindex, nofollow' );
	header( 'Content-Type: text/html; charset=' . get_bloginfo( 'charset' ) );
	printf(
		'<!doctype html><html lang="%1$s"><head><meta charset="%2$s"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow"><title>%3$s</title></head><body style="font-family:sans-serif;display:grid;place-items:center;min-height:100vh;margin:0;text-align:center"><main><h1>%3$s</h1><p>%4$s</p></main></body></html>',
		esc_attr( get_bloginfo( 'language' ) ),
		esc_attr( get_bloginfo( 'charset' ) ),
		esc_html( get_bloginfo( 'name' ) ),
		esc_html__( 'Our new store is coming soon.', 'launch-gate' )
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

// Notice on cart and checkout pages.
add_action(
	'wp',
	function () {
		if ( ! function_exists( 'is_cart' ) || ! launch_gate_blocks_purchases() ) {
			return;
		}
		if ( ( is_cart() || is_checkout() ) && ! is_admin() && function_exists( 'wc_add_notice' ) && ! wc_has_notice( launch_gate_blocked_notice(), 'error' ) ) {
			wc_add_notice( launch_gate_blocked_notice(), 'error' );
		}
	}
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
 * Admin bar indicator
 * ------------------------------------------------------------------------ */

add_action(
	'admin_bar_menu',
	function ( $bar ) {
		$mode = launch_gate_mode();
		if ( 'off' === $mode || ! launch_gate_user_can_bypass() ) {
			return;
		}
		$bar->add_node(
			array(
				'id'    => 'launch-gate',
				'title' => 'coming_soon' === $mode ? __( 'Store closed: visitors see the pre-launch page', 'launch-gate' ) : __( 'Purchases: administrators only', 'launch-gate' ),
				'href'  => admin_url( 'options-general.php?page=launch-gate' ),
			)
		);
	},
	100
);

/* ---------------------------------------------------------------------------
 * Settings page
 * ------------------------------------------------------------------------ */

add_action(
	'admin_menu',
	function () {
		add_options_page( __( 'Launch Gate', 'launch-gate' ), __( 'Launch Gate', 'launch-gate' ), 'manage_options', 'launch-gate', 'launch_gate_render_settings' );
	}
);

add_action(
	'admin_init',
	function () {
		register_setting(
			'launch_gate',
			LAUNCH_GATE_OPTION,
			array(
				'sanitize_callback' => function ( $input ) {
					$input = is_array( $input ) ? $input : array();
					$mode  = isset( $input['mode'] ) ? sanitize_key( $input['mode'] ) : 'off';

					return array(
						'mode'           => array_key_exists( $mode, launch_gate_modes() ) ? $mode : 'off',
						'page_id'        => isset( $input['page_id'] ) ? absint( $input['page_id'] ) : 0,
						'blocked_notice' => isset( $input['blocked_notice'] ) ? sanitize_text_field( $input['blocked_notice'] ) : '',
						'retry_after'    => isset( $input['retry_after'] ) ? max( 60, absint( $input['retry_after'] ) ) : 3600,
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
	$locked   = launch_gate_mode_is_locked();
	$name     = LAUNCH_GATE_OPTION;
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'Launch Gate', 'launch-gate' ); ?></h1>
		<form method="post" action="options.php">
			<?php settings_fields( 'launch_gate' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="launch-gate-mode"><?php esc_html_e( 'Mode', 'launch-gate' ); ?></label></th>
					<td>
						<?php if ( $locked ) : ?>
							<p><strong><?php echo esc_html( launch_gate_modes()[ launch_gate_mode() ] ); ?></strong></p>
							<p class="description"><?php esc_html_e( 'Set by the LAUNCH_GATE_MODE constant in wp-config. It overrides this setting.', 'launch-gate' ); ?></p>
							<input type="hidden" name="<?php echo esc_attr( $name ); ?>[mode]" value="<?php echo esc_attr( $settings['mode'] ); ?>">
						<?php else : ?>
							<select id="launch-gate-mode" name="<?php echo esc_attr( $name ); ?>[mode]">
								<?php foreach ( launch_gate_modes() as $value => $label ) : ?>
									<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $settings['mode'], $value ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
						<?php endif; ?>
						<p class="description"><?php esc_html_e( 'Administrators and shop managers always keep full access. Sign in at wp-login.php.', 'launch-gate' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="launch-gate-page"><?php esc_html_e( 'Pre-launch page', 'launch-gate' ); ?></label></th>
					<td>
						<?php
						wp_dropdown_pages(
							array(
								'name'              => $name . '[page_id]',
								'id'                => 'launch-gate-page',
								'selected'          => absint( $settings['page_id'] ),
								'show_option_none'  => __( '— Built-in simple message —', 'launch-gate' ),
								'option_none_value' => 0,
							)
						);
						?>
						<p class="description"><?php esc_html_e( 'Used in "Coming soon" mode. Must be published. Build it with the block editor.', 'launch-gate' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="launch-gate-notice"><?php esc_html_e( 'Blocked purchase message', 'launch-gate' ); ?></label></th>
					<td>
						<input type="text" class="regular-text" id="launch-gate-notice" name="<?php echo esc_attr( $name ); ?>[blocked_notice]" value="<?php echo esc_attr( $settings['blocked_notice'] ); ?>" placeholder="<?php echo esc_attr__( 'Purchases are not available yet.', 'launch-gate' ); ?>">
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="launch-gate-retry"><?php esc_html_e( 'Retry-After (seconds)', 'launch-gate' ); ?></label></th>
					<td>
						<input type="number" min="60" step="60" id="launch-gate-retry" name="<?php echo esc_attr( $name ); ?>[retry_after]" value="<?php echo esc_attr( absint( $settings['retry_after'] ) ); ?>">
						<p class="description"><?php esc_html_e( 'Sent to search engines with the 503 status.', 'launch-gate' ); ?></p>
					</td>
				</tr>
			</table>
			<?php submit_button(); ?>
		</form>
	</div>
	<?php
}
