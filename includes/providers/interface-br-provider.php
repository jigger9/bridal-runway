<?php
/**
 * Contract every AI provider implements, so the shop can switch provider with one setting
 * (FASHN today, Google or our own open-source GPU server later).
 *
 * Every start_* call and poll() return one of:
 *   ['state' => 'pending', 'id' => '<provider job id>']
 *   ['state' => 'done', 'data_uri' => 'data:image/png;base64,...']
 *   ['state' => 'done', 'url' => 'https://...', 'headers' => [...]]   (downloaded by the pipeline)
 *   ['state' => 'failed', 'error' => 'short reason']
 *
 * Images are passed in as data URIs so face photos never need a public URL.
 */
interface BR_Provider {

	public function id(): string;

	/** True when the provider has its keys/URL configured. */
	public function is_configured(): bool;

	/**
	 * Full-body image of the bride from her face photo and a body prompt.
	 *
	 * @return array<string, mixed>
	 */
	public function start_body( string $face_data_uri, string $prompt ): array;

	/**
	 * The bride's body image wearing the dress.
	 *
	 * @param string $hint Optional details of the dress the AI must keep (e.g. "asymmetric one-shoulder neckline").
	 * @return array<string, mixed>
	 */
	public function start_tryon( string $body_data_uri, string $dress_data_uri, string $hint = '' ): array;

	/**
	 * Short runway video from the try-on image.
	 *
	 * @return array<string, mixed>
	 */
	public function start_video( string $image_data_uri, string $prompt, int $seconds, string $resolution ): array;

	/**
	 * Checks a pending job.
	 *
	 * @param string $stage body | tryon | video
	 * @return array<string, mixed>
	 */
	public function poll( string $stage, string $id ): array;
}

/** Shared HTTP helpers for providers. */
abstract class BR_Http_Provider implements BR_Provider {

	/**
	 * @param array<string, mixed>  $body
	 * @param array<string, string> $headers
	 * @return array<string, mixed>|WP_Error
	 */
	protected function post_json( string $url, array $body, array $headers, int $timeout = 60 ) {
		$response = wp_remote_post(
			$url,
			array(
				'timeout' => $timeout,
				'headers' => array_merge( array( 'Content-Type' => 'application/json' ), $headers ),
				'body'    => wp_json_encode( $body ),
			)
		);
		return $this->decode( $response );
	}

	/**
	 * @param array<string, string> $headers
	 * @return array<string, mixed>|WP_Error
	 */
	protected function get_json( string $url, array $headers, int $timeout = 30 ) {
		return $this->decode( wp_remote_get( $url, array( 'timeout' => $timeout, 'headers' => $headers ) ) );
	}

	/**
	 * @param array|WP_Error $response
	 * @return array<string, mixed>|WP_Error
	 */
	private function decode( $response ) {
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( $code < 200 || $code >= 300 ) {
			$msg = is_array( $data ) ? (string) ( $data['error']['message'] ?? $data['error'] ?? $data['message'] ?? '' ) : '';
			return new WP_Error( 'http_' . $code, $msg ?: 'HTTP ' . $code );
		}
		return is_array( $data ) ? $data : new WP_Error( 'bad_json', 'Invalid JSON response' );
	}

	/** @return array<string, string> */
	protected static function failed( string $error ): array {
		return array( 'state' => 'failed', 'error' => substr( $error, 0, 250 ) );
	}
}
