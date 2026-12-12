<?php
/**
 * Google: Gemini image model for body + try-on, Veo for the runway video.
 * Uses the Gemini API (generativelanguage.googleapis.com) with an API key, which is the
 * quickest way to test. For production with EU data residency, move the same calls to
 * Vertex AI / Gemini Enterprise in an EU region (see README).
 *
 * Model ids are settings because Google renames them often; check them against
 * https://ai.google.dev/gemini-api/docs/models before going live.
 *
 * Cost (Dec 2026): ~$0.07 per image, Veo 3.1 Fast $0.12/s at 1080p -> ~$0.85 per first runway.
 */
class BR_Provider_Google extends BR_Http_Provider {

	private const BASE = 'https://generativelanguage.googleapis.com/v1beta';

	private const TRYON_PROMPT = 'Dress the woman in the first image in the wedding dress shown in the second image. ' .
		'Keep her face, hair, skin tone, body shape and pose exactly the same. Reproduce the dress faithfully: ' .
		'neckline, sleeves, lace pattern, embroidery, fabric, colour, silhouette and full length with its train. ' .
		'Take ONLY the dress from the second image: ignore the model wearing it, her jewellery, necklace, earrings, veil, ' .
		'hairstyle, shoes, pose and background. Do not add anything the dress does not have, such as a leg slit, extra ' .
		'cut-outs, a belt or jewellery; if a detail is unclear in the photo, keep that part of the dress closed and simple. ' .
		'The woman wears no jewellery. Full body visible from head to feet, neutral light grey studio background, photorealistic.';

	public function id(): string {
		return 'google';
	}

	public function is_configured(): bool {
		return '' !== (string) BR_Settings::get( 'google_api_key' );
	}

	/** @return array<string, string> */
	private function auth(): array {
		return array( 'x-goog-api-key' => (string) BR_Settings::get( 'google_api_key' ) );
	}

	/** @return array{mime_type: string, data: string} */
	private static function inline( string $data_uri ): array {
		if ( ! preg_match( '#^data:([^;]+);base64,(.+)$#s', $data_uri, $m ) ) {
			throw new InvalidArgumentException( 'not_a_data_uri' );
		}
		return array( 'mime_type' => $m[1], 'data' => $m[2] );
	}

	/**
	 * Gemini image generation is synchronous, so these stages finish in one call.
	 *
	 * @param string[] $images data URIs
	 * @return array<string, mixed>
	 */
	private function generate_image( string $prompt, array $images ): array {
		$parts = array( array( 'text' => $prompt ) );
		foreach ( $images as $img ) {
			$parts[] = array( 'inline_data' => self::inline( $img ) );
		}
		$model = rawurlencode( (string) BR_Settings::get( 'google_image_model' ) );
		$res   = $this->post_json(
			self::BASE . "/models/$model:generateContent",
			array(
				'contents'         => array( array( 'parts' => $parts ) ),
				'generationConfig' => array(
					'responseModalities' => array( 'IMAGE' ),
					'imageConfig'        => array( 'aspectRatio' => '2:3' ),
				),
			),
			$this->auth(),
			120
		);
		if ( is_wp_error( $res ) ) {
			return self::failed( $res->get_error_message() );
		}
		foreach ( (array) ( $res['candidates'][0]['content']['parts'] ?? array() ) as $part ) {
			$data = $part['inlineData'] ?? $part['inline_data'] ?? null;
			if ( is_array( $data ) && ! empty( $data['data'] ) ) {
				$mime = $data['mimeType'] ?? $data['mime_type'] ?? 'image/png';
				return array( 'state' => 'done', 'data_uri' => "data:$mime;base64," . $data['data'] );
			}
		}
		$reason = (string) ( $res['candidates'][0]['finishReason'] ?? $res['promptFeedback']['blockReason'] ?? 'google_no_image' );
		return self::failed( $reason );
	}

	public function start_body( string $face_data_uri, string $prompt ): array {
		return $this->generate_image( $prompt . ' Use the face in the attached photo exactly.', array( $face_data_uri ) );
	}

	public function start_tryon( string $body_data_uri, string $dress_data_uri, string $hint = '' ): array {
		$prompt = self::TRYON_PROMPT . ( '' !== $hint ? ' Keep these dress details exactly: ' . $hint . '.' : '' );
		return $this->generate_image( $prompt, array( $body_data_uri, $dress_data_uri ) );
	}

	public function start_video( string $image_data_uri, string $prompt, int $seconds, string $resolution ): array {
		$img       = self::inline( $image_data_uri );
		$model_raw = (string) BR_Settings::get( 'google_video_model' );
		if ( str_starts_with( $model_raw, 'gemini-omni' ) ) {
			return $this->start_omni( $model_raw, $img, $prompt, $seconds, $resolution );
		}
		$model = rawurlencode( $model_raw );
		// Veo accepts 4, 6 or 8 seconds; 1080p only exists for 8 s, so shorter clips use 720p.
		$secs = $seconds <= 4 ? 4 : ( $seconds <= 6 ? 6 : 8 );
		$res_out = ( '1080p' === $resolution && 8 === $secs ) ? '1080p' : '720p';
		// Gemini API (Dec 2026): image goes as inlineData, audio is always on (no generateAudio),
		// and image-to-video only accepts personGeneration "allow_adult".
		$res  = $this->post_json(
			self::BASE . "/models/$model:predictLongRunning",
			array(
				'instances'  => array(
					array(
						'prompt' => $prompt,
						'image'  => array( 'inlineData' => array( 'mimeType' => $img['mime_type'], 'data' => $img['data'] ) ),
					),
				),
				'parameters' => array(
					'aspectRatio'      => '9:16',
					'durationSeconds'  => $secs,
					'resolution'       => $res_out,
					'personGeneration' => 'allow_adult',
				),
			),
			$this->auth()
		);
		if ( is_wp_error( $res ) ) {
			return self::failed( $res->get_error_message() );
		}
		return empty( $res['name'] ) ? self::failed( 'veo_no_operation' ) : array( 'state' => 'pending', 'id' => (string) $res['name'] );
	}

	/**
	 * Gemini Omni Flash (Google's default video model since late 2026) runs through the
	 * Interactions API. With background=true it answers at once with an id we poll.
	 *
	 * @param array{mime_type: string, data: string} $img
	 */
	private function start_omni( string $model, array $img, string $prompt, int $seconds, string $resolution ): array {
		$secs = max( 3, min( 15, $seconds ) );
		$res  = $this->post_json(
			self::BASE . '/interactions',
			array(
				'model'           => $model,
				'input'           => array(
					array( 'type' => 'image', 'data' => $img['data'], 'mime_type' => $img['mime_type'] ),
					array( 'type' => 'text', 'text' => $prompt . ' Use the image as the first frame. No music, no dialogue.' ),
				),
				'response_format' => array(
					'type'         => 'video',
					'aspect_ratio' => '9:16',
					'duration'     => $secs . 's',
					'resolution'   => in_array( $resolution, array( '360p', '720p', '1080p' ), true ) ? $resolution : '720p',
				),
				'background'      => true,
			),
			$this->auth()
		);
		if ( is_wp_error( $res ) ) {
			return self::failed( $res->get_error_message() );
		}
		return empty( $res['id'] ) ? self::failed( 'omni_no_id' ) : array( 'state' => 'pending', 'id' => 'omni:' . $res['id'] );
	}

	private function poll_omni( string $id ): array {
		$res = $this->get_json( self::BASE . '/interactions/' . rawurlencode( substr( $id, 5 ) ), $this->auth(), 120 );
		if ( is_wp_error( $res ) ) {
			return array( 'state' => 'pending', 'id' => $id );
		}
		$status = (string) ( $res['status'] ?? '' );
		if ( 'in_progress' === $status || '' === $status ) {
			return array( 'state' => 'pending', 'id' => $id );
		}
		if ( 'completed' !== $status ) {
			return self::failed( 'omni_' . $status . ( isset( $res['error']['message'] ) ? ': ' . $res['error']['message'] : '' ) );
		}
		foreach ( array_reverse( (array) ( $res['steps'] ?? array() ) ) as $step ) {
			foreach ( (array) ( $step['content'] ?? array() ) as $c ) {
				if ( 'video' === ( $c['type'] ?? '' ) && ! empty( $c['data'] ) ) {
					return array( 'state' => 'done', 'data_uri' => 'data:' . ( $c['mime_type'] ?? 'video/mp4' ) . ';base64,' . $c['data'] );
				}
				if ( 'video' === ( $c['type'] ?? '' ) && ! empty( $c['uri'] ) ) {
					return array( 'state' => 'done', 'url' => (string) $c['uri'], 'headers' => $this->auth() );
				}
			}
		}
		return self::failed( 'omni_empty_output' );
	}

	public function poll( string $stage, string $id ): array {
		if ( 'video' !== $stage ) {
			return self::failed( 'google_unexpected_poll' );
		}
		if ( str_starts_with( $id, 'omni:' ) ) {
			return $this->poll_omni( $id );
		}
		// $id is an operation name like "models/veo-.../operations/abc"; keep its slashes.
		$res = $this->get_json( self::BASE . '/' . ltrim( $id, '/' ), $this->auth() );
		if ( is_wp_error( $res ) ) {
			return array( 'state' => 'pending', 'id' => $id );
		}
		if ( empty( $res['done'] ) ) {
			return array( 'state' => 'pending', 'id' => $id );
		}
		if ( ! empty( $res['error'] ) ) {
			return self::failed( (string) ( $res['error']['message'] ?? 'veo_failed' ) );
		}
		$uri = $res['response']['generateVideoResponse']['generatedSamples'][0]['video']['uri'] ?? '';
		if ( '' === $uri ) {
			return self::failed( 'veo_empty_output' );
		}
		return array( 'state' => 'done', 'url' => $uri, 'headers' => $this->auth() );
	}
}
