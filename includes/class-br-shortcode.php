<?php
/**
 * Front end: [bridal_runway product_id="123"] shortcode, also added automatically
 * under the "Add to cart" button of every dress with the runway enabled.
 */
class BR_Shortcode {

	public static function register(): void {
		add_shortcode( 'bridal_runway', array( __CLASS__, 'render' ) );
		add_action( 'woocommerce_single_product_summary', array( __CLASS__, 'auto_insert' ), 35 );
	}

	public static function auto_insert(): void {
		global $product;
		if ( $product && 'yes' === get_post_meta( $product->get_id(), '_br_enabled', true ) ) {
			echo self::render( array( 'product_id' => $product->get_id() ) ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
	}

	/** @param array<string, mixed>|string $atts */
	public static function render( $atts ): string {
		$atts       = shortcode_atts( array( 'product_id' => get_the_ID() ), (array) $atts );
		$product_id = (int) $atts['product_id'];
		if ( ! $product_id || 'yes' !== get_post_meta( $product_id, '_br_enabled', true ) ) {
			return '';
		}

		wp_enqueue_style( 'bridal-runway', BR_URL . 'assets/br.css', array(), BR_VERSION );
		wp_enqueue_script( 'bridal-runway', BR_URL . 'assets/br.js', array(), BR_VERSION, true );
		wp_localize_script(
			'bridal-runway',
			'BR_CONFIG',
			array(
				'api'          => esc_url_raw( rest_url( 'bridal-runway/v1' ) ),
				'nonce'        => wp_create_nonce( 'wp_rest' ),
				'loggedIn'     => is_user_logged_in(),
				'retention'    => (int) BR_Settings::get( 'retention_days' ),
				'consultation' => esc_url_raw( (string) BR_Settings::get( 'consultation_url' ) ),
			)
		);

		$login_url        = function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'myaccount' ) : wp_login_url( get_permalink( $product_id ) );
		$retention_days   = (int) BR_Settings::get( 'retention_days' );
		$consultation_url = (string) BR_Settings::get( 'consultation_url' );

		ob_start();
		include BR_DIR . 'templates/form.php';
		return (string) ob_get_clean();
	}
}
