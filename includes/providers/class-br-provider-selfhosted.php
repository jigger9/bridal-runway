<?php
/**
 * Our own GPU worker running open-source models (e.g. on RunPod, EU region).
 * Not built yet: this class fixes the HTTP contract so the worker can be written later
 * and switched on from the settings page without touching the rest of the plugin.
 *
 * Contract (JSON, Bearer token):
 *   POST {url}/jobs   {"stage":"body|tryon|video", "inputs":{...}}  -> {"id":"..."}
 *   GET  {url}/jobs/{id}  -> {"status":"pending|done|failed", "output":"data:...|https://...", "error":"..."}
 *
 * Candidate models (check each licence allows commercial use before deploying):
 *   tryon: FASHN VTON v1.5 (open weights), Leffa
 *   video: LTX-2.3, Wan
 *   body with face: an identity-preserving image model whose licence allows commercial use
 *   (several popular ones, e.g. those built on InsightFace, do not).
 */
class BR_Provider_Selfhosted extends BR_Http_Provider {

	public function id(): string {
		return 'selfhosted';
	}

	public function is_configured(): bool {
		return '' !== (string) BR_Settings::get( 'selfhosted_url' );
	}

	private function url( string $path ): string {
		return untrailingslashit( (string) BR_Settings::get( 'selfhosted_url' ) ) . $path;
	}

	/** @return array<string, string> */
	private function auth(): array {
		return array( 'Authorization' => 'Bearer ' . BR_Settings::get( 'selfhosted_token' ) );
	}

	/**
	 * @param array<string, mixed> $inputs
	 * @return array<string, mixed>
	 */
	private function submit( string $stage, array $inputs ): array {
		$res = $this->post_json( $this->url( '/jobs' ), array( 'stage' => $stage, 'inputs' => $inputs ), $this->auth() );
		if ( is_wp_error( $res ) ) {
			return self::failed( $res->get_error_message() );
		}
		return empty( $res['id'] ) ? self::failed( 'selfhosted_no_id' ) : array( 'state' => 'pending', 'id' => (string) $res['id'] );
	}

	public function start_body( string $face_data_uri, string $prompt ): array {
		return $this->submit( 'body', array( 'face' => $face_data_uri, 'prompt' => $prompt ) );
	}

	public function start_tryon( string $body_data_uri, string $dress_data_uri, string $hint = '' ): array {
		return $this->submit( 'tryon', array( 'person' => $body_data_uri, 'garment' => $dress_data_uri, 'hint' => $hint ) );
	}

	public function start_video( string $image_data_uri, string $prompt, int $seconds, string $resolution ): array {
		return $this->submit(
			'video',
			array( 'image' => $image_data_uri, 'prompt' => $prompt, 'seconds' => $seconds, 'resolution' => $resolution )
		);
	}

	public function poll( string $stage, string $id ): array {
		$res = $this->get_json( $this->url( '/jobs/' . rawurlencode( $id ) ), $this->auth() );
		if ( is_wp_error( $res ) ) {
			return array( 'state' => 'pending', 'id' => $id );
		}
		switch ( $res['status'] ?? '' ) {
			case 'done':
				$out = (string) ( $res['output'] ?? '' );
				if ( str_starts_with( $out, 'data:' ) ) {
					return array( 'state' => 'done', 'data_uri' => $out );
				}
				return array( 'state' => 'done', 'url' => $out, 'headers' => $this->auth() );
			case 'failed':
				return self::failed( (string) ( $res['error'] ?? 'selfhosted_failed' ) );
			default:
				return array( 'state' => 'pending', 'id' => $id );
		}
	}
}
