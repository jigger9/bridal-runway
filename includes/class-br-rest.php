<?php
/**
 * REST API used by the bride's form (assets/br.js).
 *
 *   POST   /bridal-runway/v1/runs        start a runway for a dress (multipart: measurements, photos, consent)
 *   GET    /bridal-runway/v1/runs/{id}   status and, when done, signed URLs to the image and video
 *   GET    /bridal-runway/v1/me          remaining free runs, saved profile, previous runs
 *   DELETE /bridal-runway/v1/me          delete all my photos, videos and profile now
 *   GET    /bridal-runway/v1/file        serves a private file through a signed, expiring URL
 *
 * All routes except /file need a logged-in WooCommerce customer and a valid wp_rest nonce.
 */
class BR_Rest {

	private const NS = 'bridal-runway/v1';

	public static function register_routes(): void {
		$auth = static fn() => is_user_logged_in();

		register_rest_route( self::NS, '/runs', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'create_run' ), 'permission_callback' => $auth ) );
		register_rest_route(
			self::NS,
			'/runs/(?P<id>\d+)',
			array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'get_run' ), 'permission_callback' => $auth )
		);
		register_rest_route(
			self::NS,
			'/me',
			array(
				array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'get_me' ), 'permission_callback' => $auth ),
				array( 'methods' => 'DELETE', 'callback' => array( __CLASS__, 'delete_me' ), 'permission_callback' => $auth ),
			)
		);
		register_rest_route( self::NS, '/file', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'serve_file' ), 'permission_callback' => '__return_true' ) );
	}

	private static function error( string $code, int $status = 400 ): WP_Error {
		return new WP_Error( $code, BR_Messages::get( $code ), array( 'status' => $status ) );
	}

	public static function create_run( WP_REST_Request $req ) {
		$user_id    = get_current_user_id();
		$product_id = (int) $req->get_param( 'product_id' );
		$provider   = BR_Pipeline::provider( (string) BR_Settings::get( 'provider' ) );

		if ( ! $provider->is_configured() ) {
			return self::error( 'not_configured', 503 );
		}
		if ( ! $product_id || 'publish' !== get_post_status( $product_id ) || 'yes' !== get_post_meta( $product_id, '_br_enabled', true ) ) {
			return self::error( 'product_not_enabled' );
		}
		if ( '1' !== (string) $req->get_param( 'consent' ) || '1' !== (string) $req->get_param( 'adult' ) ) {
			return self::error( 'consent_required' );
		}
		if ( BR_Jobs::has_active_run( $user_id ) ) {
			return self::error( 'already_running', 429 );
		}
		if ( BR_Jobs::count_for_user( $user_id ) >= self::limit_for( $user_id ) ) {
			return self::error( 'limit_reached', 429 );
		}

		$profile = BR_Jobs::get_profile( $user_id );
		$files   = $req->get_file_params();
		$faces   = self::normalise_files( $files['faces'] ?? array() );
		$full    = ! empty( $files['full_body']['tmp_name'] ) ? $files['full_body'] : null;
		$new     = ! empty( $faces ) || null !== $full;

		if ( $new || empty( $profile ) ) {
			try {
				$measurements = ( new BR_Body_Profile( (array) $req->get_param( 'measurements' ) ) )->to_array();
			} catch ( InvalidArgumentException $e ) {
				return self::error( 'bad_measurements' );
			}
			if ( empty( $faces ) ) {
				return self::error( 'face_required' );
			}
			try {
				$saved = array();
				foreach ( array_slice( $faces, 0, 3 ) as $f ) {
					$saved[] = BR_Storage::save_upload( $user_id, $f );
				}
				$full_rel = $full ? BR_Storage::save_upload( $user_id, $full ) : null;
			} catch ( RuntimeException $e ) {
				foreach ( $saved ?? array() as $rel ) {
					BR_Storage::delete( $rel );
				}
				return self::error( $e->getMessage() );
			}
			BR_Jobs::replace_profile(
				$user_id,
				array_intersect_key( $measurements, array_flip( array( 'height', 'bust', 'waist', 'hips' ) ) ),
				$saved,
				$full_rel
			);
			$profile = BR_Jobs::get_profile( $user_id );
		}

		$has_body = null !== BR_Storage::abs_path( (string) ( $profile['body_file'] ?? '' ) );
		$run_id   = BR_Jobs::create( $user_id, $product_id, $provider->id(), $has_body );
		BR_Pipeline::schedule( $run_id );

		return rest_ensure_response( self::run_payload( (array) BR_Jobs::get( $run_id ) ) );
	}

	public static function get_run( WP_REST_Request $req ) {
		$run = BR_Jobs::get( (int) $req['id'] );
		if ( null === $run || (int) $run['user_id'] !== get_current_user_id() ) {
			return self::error( 'not_found', 404 );
		}
		return rest_ensure_response( self::run_payload( $run ) );
	}

	public static function get_me() {
		$user_id = get_current_user_id();
		$profile = BR_Jobs::get_profile( $user_id );
		$size    = null;
		if ( ! empty( $profile['measurements'] ) ) {
			try {
				$size = ( new BR_Body_Profile( $profile['measurements'] ) )->to_array();
			} catch ( InvalidArgumentException $e ) {
				$size = null;
			}
		}
		return rest_ensure_response(
			array(
				'remaining'   => max( 0, self::limit_for( $user_id ) - BR_Jobs::count_for_user( $user_id ) ),
				'has_profile' => ! empty( $profile ),
				'profile'     => $size,
				'runs'        => array_map( array( __CLASS__, 'run_payload' ), BR_Jobs::for_user( $user_id ) ),
			)
		);
	}

	public static function delete_me() {
		BR_Jobs::delete_user_data( get_current_user_id() );
		return rest_ensure_response( array( 'deleted' => true ) );
	}

	public static function serve_file( WP_REST_Request $req ) {
		$rel  = rawurldecode( (string) $req->get_param( 'f' ) );
		$exp  = (int) $req->get_param( 'exp' );
		$sig  = (string) $req->get_param( 'sig' );
		$path = BR_Storage::verify( $rel, $exp, $sig ) ? BR_Storage::abs_path( $rel ) : null;
		if ( null === $path ) {
			return self::error( 'not_found', 404 );
		}
		$mime = wp_check_filetype( $path )['type'] ?: 'application/octet-stream';
		nocache_headers();
		header( 'Content-Type: ' . $mime );
		header( 'Content-Length: ' . filesize( $path ) );
		header( 'X-Robots-Tag: noindex' );
		header( 'Content-Disposition: inline; filename="' . basename( $path ) . '"' );
		readfile( $path );
		exit;
	}

	/**
	 * @param array<string, mixed> $run
	 * @return array<string, mixed>
	 */
	public static function run_payload( array $run ): array {
		$done = 'done' === ( $run['status'] ?? '' );
		return array(
			'id'         => (int) $run['id'],
			'product_id' => (int) $run['product_id'],
			'status'     => $run['status'],
			'stage'      => $run['stage'],
			'error'      => 'failed' === $run['status'] ? BR_Messages::get( 'generation_failed' ) : null,
			'image'      => $done && $run['tryon_file'] ? BR_Storage::signed_url( (string) $run['tryon_file'] ) : null,
			'video'      => $done && $run['video_file'] ? BR_Storage::signed_url( (string) $run['video_file'] ) : null,
			'purged'     => (bool) $run['purged'],
		);
	}

	/** Free runs per bride; the shop can raise it per user (e.g. after a video call) with user meta `br_extra_runs`. */
	private static function limit_for( int $user_id ): int {
		return (int) BR_Settings::get( 'free_runs_per_user' ) + (int) get_user_meta( $user_id, 'br_extra_runs', true );
	}

	/**
	 * PHP gives multi-file inputs as parallel arrays; turn them into a list of single files.
	 *
	 * @param array<string, mixed> $files
	 * @return array<int, array<string, mixed>>
	 */
	private static function normalise_files( array $files ): array {
		if ( empty( $files['name'] ) ) {
			return array();
		}
		if ( ! is_array( $files['name'] ) ) {
			return array( $files );
		}
		$out = array();
		foreach ( array_keys( $files['name'] ) as $i ) {
			if ( empty( $files['tmp_name'][ $i ] ) ) {
				continue;
			}
			$out[] = array(
				'name'     => $files['name'][ $i ],
				'type'     => $files['type'][ $i ],
				'tmp_name' => $files['tmp_name'][ $i ],
				'error'    => $files['error'][ $i ],
				'size'     => $files['size'][ $i ],
			);
		}
		return $out;
	}
}

/** Greek messages shown to the bride. */
class BR_Messages {
	private const TEXT = array(
		'not_configured'      => 'Η πασαρέλα δεν είναι διαθέσιμη αυτή τη στιγμή.',
		'product_not_enabled' => 'Η πασαρέλα δεν είναι διαθέσιμη για αυτό το νυφικό.',
		'consent_required'    => 'Χρειάζεται η συγκατάθεσή σου και επιβεβαίωση ότι είσαι 18+.',
		'already_running'     => 'Ετοιμάζουμε ήδη μια πασαρέλα για σένα. Περίμενε να τελειώσει.',
		'limit_reached'       => 'Έχεις χρησιμοποιήσει τις δωρεάν πασαρέλες σου. Κλείσε δωρεάν βιντεοκλήση για περισσότερες.',
		'bad_measurements'    => 'Έλεγξε τις διαστάσεις σου (σε εκατοστά).',
		'face_required'       => 'Ανέβασε τουλάχιστον μία φωτογραφία προσώπου.',
		'upload_failed'       => 'Η φωτογραφία δεν ανέβηκε. Δοκίμασε ξανά.',
		'file_too_large'      => 'Η φωτογραφία είναι πάνω από 10 MB.',
		'not_an_image'        => 'Δεκτές φωτογραφίες: JPG, PNG ή WebP.',
		'not_found'           => 'Δεν βρέθηκε.',
		'generation_failed'   => 'Κάτι πήγε στραβά στη δημιουργία. Δεν χρεώθηκε στις δωρεάν πασαρέλες σου, δοκίμασε ξανά.',
	);

	public static function get( string $code ): string {
		return self::TEXT[ $code ] ?? self::TEXT['upload_failed'];
	}
}
