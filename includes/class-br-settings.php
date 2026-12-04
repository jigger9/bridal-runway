<?php
/**
 * Plugin settings, stored in one option. API keys may instead come from wp-config.php
 * constants (BR_FASHN_API_KEY, BR_GOOGLE_API_KEY, BR_SELFHOSTED_TOKEN), which is preferred
 * so keys never sit in the database.
 */
class BR_Settings {

	public const OPTION = 'br_settings';

	public const DEFAULTS = array(
		'provider'            => 'fashn',   // fashn | google | selfhosted
		'free_runs_per_user'  => 3,
		'retention_days'      => 7,
		'video_seconds'       => 5,
		'video_resolution'    => '1080p',
		// Short on purpose: FASHN recommends short motion prompts. Google Veo accepts longer ones.
		'video_prompt'        => 'walking slowly towards the camera on a bright wedding runway',
		'fashn_api_key'       => '',
		'google_api_key'      => '',
		'google_image_model'  => 'gemini-3.1-flash-image',
		'google_video_model'  => 'veo-3.1-fast-generate-001',
		'selfhosted_url'      => '',
		'selfhosted_token'    => '',
		'consultation_url'    => '',
	);

	private const CONSTANTS = array(
		'fashn_api_key'    => 'BR_FASHN_API_KEY',
		'google_api_key'   => 'BR_GOOGLE_API_KEY',
		'selfhosted_token' => 'BR_SELFHOSTED_TOKEN',
	);

	/** @return mixed */
	public static function get( string $key ) {
		if ( isset( self::CONSTANTS[ $key ] ) && defined( self::CONSTANTS[ $key ] ) ) {
			return constant( self::CONSTANTS[ $key ] );
		}
		$all = get_option( self::OPTION, array() );
		return $all[ $key ] ?? self::DEFAULTS[ $key ] ?? null;
	}

	public static function key_from_constant( string $key ): bool {
		return isset( self::CONSTANTS[ $key ] ) && defined( self::CONSTANTS[ $key ] );
	}
}
