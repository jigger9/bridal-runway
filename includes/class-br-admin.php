<?php
/**
 * Admin: settings page (WooCommerce > Πασαρέλα) and per-product options.
 */
class BR_Admin {

	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'woocommerce_product_options_general_product_data', array( __CLASS__, 'product_fields' ) );
		add_action( 'woocommerce_process_product_meta', array( __CLASS__, 'save_product_fields' ) );
	}

	public static function menu(): void {
		$parent = class_exists( 'WooCommerce' ) ? 'woocommerce' : 'options-general.php';
		add_submenu_page( $parent, 'Πασαρέλα νυφικών', 'Πασαρέλα', 'manage_options', 'bridal-runway', array( __CLASS__, 'page' ) );
	}

	public static function register_settings(): void {
		register_setting( 'br_settings', BR_Settings::OPTION, array( 'sanitize_callback' => array( __CLASS__, 'sanitize' ) ) );
	}

	/**
	 * @param mixed $in
	 * @return array<string, mixed>
	 */
	public static function sanitize( $in ): array {
		$in  = is_array( $in ) ? $in : array();
		$old = get_option( BR_Settings::OPTION, array() );
		$out = array(
			'provider'           => in_array( $in['provider'] ?? '', array_keys( BR_Pipeline::PROVIDERS ), true ) ? $in['provider'] : 'fashn',
			'free_runs_per_user' => max( 0, min( 20, (int) ( $in['free_runs_per_user'] ?? 3 ) ) ),
			'retention_days'     => max( 1, min( 30, (int) ( $in['retention_days'] ?? 7 ) ) ),
			'video_seconds'      => in_array( (int) ( $in['video_seconds'] ?? 5 ), array( 4, 5, 6, 8, 10 ), true ) ? (int) $in['video_seconds'] : 5,
			'video_resolution'   => in_array( $in['video_resolution'] ?? '', array( '480p', '720p', '1080p' ), true ) ? $in['video_resolution'] : '1080p',
			'video_prompt'       => sanitize_text_field( $in['video_prompt'] ?? '' ),
			'google_image_model' => sanitize_text_field( $in['google_image_model'] ?? '' ),
			'google_video_model' => sanitize_text_field( $in['google_video_model'] ?? '' ),
			'selfhosted_url'     => esc_url_raw( $in['selfhosted_url'] ?? '' ),
			'consultation_url'   => esc_url_raw( $in['consultation_url'] ?? '' ),
		);
		// Secret fields: an empty input keeps the stored value, so saving the form never wipes a key.
		foreach ( array( 'fashn_api_key', 'google_api_key', 'selfhosted_token' ) as $secret ) {
			$val            = trim( (string) ( $in[ $secret ] ?? '' ) );
			$out[ $secret ] = '' === $val ? ( $old[ $secret ] ?? '' ) : sanitize_text_field( $val );
		}
		return $out;
	}

	public static function page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$v = static fn( string $k ) => esc_attr( (string) BR_Settings::get( $k ) );
		$o = BR_Settings::OPTION;
		?>
		<div class="wrap">
			<h1>Πασαρέλα νυφικών</h1>
			<form method="post" action="options.php">
				<?php settings_fields( 'br_settings' ); ?>
				<table class="form-table" role="presentation">
					<tr><th scope="row">Πάροχος AI</th><td>
						<select name="<?php echo esc_attr( $o ); ?>[provider]">
							<?php foreach ( array( 'fashn' => 'FASHN', 'google' => 'Google (Gemini + Veo)', 'selfhosted' => 'Δικός μας server (open-source)' ) as $id => $label ) : ?>
								<option value="<?php echo esc_attr( $id ); ?>" <?php selected( BR_Settings::get( 'provider' ), $id ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
					</td></tr>
					<?php self::secret_row( 'fashn_api_key', 'FASHN API key' ); ?>
					<?php self::secret_row( 'google_api_key', 'Google API key' ); ?>
					<tr><th scope="row">Google μοντέλο εικόνας</th><td><input class="regular-text" name="<?php echo esc_attr( $o ); ?>[google_image_model]" value="<?php echo $v( 'google_image_model' ); ?>"></td></tr>
					<tr><th scope="row">Google μοντέλο βίντεο</th><td><input class="regular-text" name="<?php echo esc_attr( $o ); ?>[google_video_model]" value="<?php echo $v( 'google_video_model' ); ?>"></td></tr>
					<tr><th scope="row">URL δικού μας server</th><td><input class="regular-text" name="<?php echo esc_attr( $o ); ?>[selfhosted_url]" value="<?php echo $v( 'selfhosted_url' ); ?>"></td></tr>
					<?php self::secret_row( 'selfhosted_token', 'Token δικού μας server' ); ?>
					<tr><th scope="row">Δωρεάν πασαρέλες ανά νύφη</th><td><input type="number" min="0" max="20" name="<?php echo esc_attr( $o ); ?>[free_runs_per_user]" value="<?php echo $v( 'free_runs_per_user' ); ?>">
						<p class="description">Για περισσότερες σε συγκεκριμένη νύφη (π.χ. μετά από βιντεοκλήση), βάλε στο προφίλ της το user meta <code>br_extra_runs</code>.</p></td></tr>
					<tr><th scope="row">Διαγραφή φωτογραφιών μετά από (ημέρες)</th><td><input type="number" min="1" max="30" name="<?php echo esc_attr( $o ); ?>[retention_days]" value="<?php echo $v( 'retention_days' ); ?>"></td></tr>
					<tr><th scope="row">Διάρκεια βίντεο (δευτ.)</th><td><input type="number" name="<?php echo esc_attr( $o ); ?>[video_seconds]" value="<?php echo $v( 'video_seconds' ); ?>">
						<p class="description">FASHN: 5 ή 10. Google Veo: 4, 6 ή 8.</p></td></tr>
					<tr><th scope="row">Ανάλυση βίντεο</th><td><input name="<?php echo esc_attr( $o ); ?>[video_resolution]" value="<?php echo $v( 'video_resolution' ); ?>"></td></tr>
					<tr><th scope="row">Οδηγία κίνησης βίντεο</th><td><input class="large-text" name="<?php echo esc_attr( $o ); ?>[video_prompt]" value="<?php echo $v( 'video_prompt' ); ?>"></td></tr>
					<tr><th scope="row">Σελίδα κλεισίματος βιντεοκλήσης</th><td><input class="regular-text" name="<?php echo esc_attr( $o ); ?>[consultation_url]" value="<?php echo $v( 'consultation_url' ); ?>"></td></tr>
				</table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}

	private static function secret_row( string $key, string $label ): void {
		$from_const = BR_Settings::key_from_constant( $key );
		$is_set     = '' !== (string) BR_Settings::get( $key );
		?>
		<tr><th scope="row"><?php echo esc_html( $label ); ?></th><td>
			<?php if ( $from_const ) : ?>
				<em>Ορίζεται στο wp-config.php</em>
			<?php else : ?>
				<input type="password" class="regular-text" autocomplete="off" name="<?php echo esc_attr( BR_Settings::OPTION . '[' . $key . ']' ); ?>" placeholder="<?php echo $is_set ? '•••••• (αποθηκευμένο)' : ''; ?>">
			<?php endif; ?>
		</td></tr>
		<?php
	}

	public static function product_fields(): void {
		echo '<div class="options_group">';
		woocommerce_wp_checkbox(
			array(
				'id'          => '_br_enabled',
				'label'       => 'Πασαρέλα AI',
				'description' => 'Να μπορεί η νύφη να δει αυτό το νυφικό πάνω της σε πασαρέλα.',
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'          => '_br_dress_image_id',
				'label'       => 'ID φωτογραφίας για AI',
				'type'        => 'number',
				'desc_tip'    => true,
				'description' => 'Προαιρετικά: ID από τη Βιβλιοθήκη πολυμέσων για καθαρή, ολόσωμη φωτογραφία του νυφικού (σε κούκλα ή μοντέλο, χωρίς άλλα αντικείμενα). Αλλιώς χρησιμοποιείται η κύρια φωτογραφία.',
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'          => '_br_ai_hint',
				'label'       => 'Λεπτομέρειες για το AI',
				'desc_tip'    => true,
				'description' => 'Προαιρετικά, στα αγγλικά: ό,τι πρέπει να κρατήσει ακριβώς το AI, π.χ. "asymmetric one-shoulder neckline, bell sleeves, sheer side slit".',
			)
		);
		echo '</div>';
	}

	public static function save_product_fields( int $product_id ): void {
		update_post_meta( $product_id, '_br_enabled', isset( $_POST['_br_enabled'] ) ? 'yes' : 'no' ); // phpcs:ignore WordPress.Security.NonceVerification -- WooCommerce verifies the product form nonce.
		$img = isset( $_POST['_br_dress_image_id'] ) ? absint( $_POST['_br_dress_image_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$hint = isset( $_POST['_br_ai_hint'] ) ? sanitize_text_field( wp_unslash( $_POST['_br_ai_hint'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( '' !== $hint ) {
			update_post_meta( $product_id, '_br_ai_hint', substr( $hint, 0, 300 ) );
		} else {
			delete_post_meta( $product_id, '_br_ai_hint' );
		}
		if ( $img ) {
			update_post_meta( $product_id, '_br_dress_image_id', $img );
		} else {
			delete_post_meta( $product_id, '_br_dress_image_id' );
		}
	}
}
