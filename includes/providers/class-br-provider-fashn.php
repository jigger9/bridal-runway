<?php
/**
 * FASHN API (https://docs.fashn.ai). One provider for all three stages:
 *   body  -> model-create with face_reference   (2k balanced + face = 6 credits)
 *   tryon -> tryon-max                           (2k quality = 4 credits)
 *   video -> image-to-video                      (5s 1080p = 6 credits)
 * At $0.075/credit: ~$1.20 for a bride's first dress, ~$0.75 for each next one.
 *
 * Images are sent and returned as base64 (return_base64), so FASHN keeps no copy of
 * the bride's photo and image outputs expire after 60 minutes on their side.
 */
class BR_Provider_Fashn extends BR_Http_Provider {

	private const BASE = 'https://api.fashn.ai/v1';

	public function id(): string {
		return 'fashn';
	}

	public function is_configured(): bool {
		return '' !== (string) BR_Settings::get( 'fashn_api_key' );
	}

	/** @return array<string, string> */
	private function auth(): array {
		return array( 'Authorization' => 'Bearer ' . BR_Settings::get( 'fashn_api_key' ) );
	}

	/**
	 * @param array<string, mixed> $inputs
	 * @return array<string, mixed>
	 */
	private function run( string $model, array $inputs ): array {
		$res = $this->post_json(
			self::BASE . '/run',
			array( 'model_name' => $model, 'inputs' => $inputs ),
			$this->auth()
		);
		if ( is_wp_error( $res ) ) {
			return self::failed( $res->get_error_message() );
		}
		if ( ! empty( $res['error'] ) || empty( $res['id'] ) ) {
			return self::failed( is_string( $res['error'] ?? null ) ? $res['error'] : 'fashn_run_failed' );
		}
		return array( 'state' => 'pending', 'id' => (string) $res['id'] );
	}

	public function start_body( string $face_data_uri, string $prompt ): array {
		return $this->run(
			'model-create',
			array(
				'prompt'              => $prompt,
				'face_reference'      => $face_data_uri,
				'face_reference_mode' => 'match_base', // keep the full-body pose from the prompt
				'aspect_ratio'        => '2:3',
				'resolution'          => '2k',
				'generation_mode'     => 'balanced',
				'output_format'       => 'jpeg',
				'return_base64'       => true,
			)
		);
	}

	public function start_tryon( string $body_data_uri, string $dress_data_uri, string $hint = '' ): array {
		$inputs = array(
			'model_image'     => $body_data_uri,
			'product_image'   => $dress_data_uri,
			'resolution'      => '2k',
			'generation_mode' => 'quality',
			'output_format'   => 'jpeg',
			'return_base64'   => true,
		);
		if ( '' !== $hint ) {
			// tryon-max takes short styling instructions; this pins details it tends to drift on.
			$inputs['prompt'] = 'keep the dress exactly as in the product photo: ' . $hint;
		}
		return $this->run( 'tryon-max', $inputs );
	}

	public function start_video( string $image_data_uri, string $prompt, int $seconds, string $resolution ): array {
		return $this->run(
			'image-to-video',
			array(
				'image'      => $image_data_uri,
				// FASHN advises short motion prompts or none at all.
				'prompt'     => $prompt,
				'duration'   => $seconds >= 10 ? 10 : 5,
				'resolution' => in_array( $resolution, array( '480p', '720p', '1080p' ), true ) ? $resolution : '1080p',
			)
		);
	}

	public function poll( string $stage, string $id ): array {
		$res = $this->get_json( self::BASE . '/status/' . rawurlencode( $id ), $this->auth() );
		if ( is_wp_error( $res ) ) {
			// Network hiccup: keep waiting, the pipeline caps the number of polls.
			return array( 'state' => 'pending', 'id' => $id );
		}
		$status = (string) ( $res['status'] ?? '' );
		if ( 'completed' === $status ) {
			$out = (string) ( $res['output'][0] ?? '' );
			if ( '' === $out ) {
				return self::failed( 'fashn_empty_output' );
			}
			return str_starts_with( $out, 'data:' )
				? array( 'state' => 'done', 'data_uri' => $out )
				: array( 'state' => 'done', 'url' => $out, 'headers' => array() );
		}
		if ( in_array( $status, array( 'failed', 'canceled', 'time_out' ), true ) ) {
			$err = $res['error'];
			return self::failed( is_array( $err ) ? (string) ( $err['name'] ?? 'fashn_failed' ) : (string) ( $err ?: 'fashn_failed' ) );
		}
		return array( 'state' => 'pending', 'id' => $id );
	}
}
