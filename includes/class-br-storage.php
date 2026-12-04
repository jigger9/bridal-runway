<?php
/**
 * Private file storage for face photos and generated images/videos.
 *
 * Files live in wp-content/uploads/bridal-runway-private/<user_id>/ behind a deny-all
 * .htaccess (Hostinger runs LiteSpeed, which honours it). Brides see their files only
 * through short-lived signed URLs served by BR_Rest::serve_file().
 * Inputs go to the AI providers as base64, so no public URL of a face photo ever exists.
 */
class BR_Storage {

	public const DIR = 'bridal-runway-private';
	public const SIGNED_URL_TTL = HOUR_IN_SECONDS;

	public const IMAGE_MIMES = array(
		'jpg|jpeg' => 'image/jpeg',
		'png'      => 'image/png',
		'webp'     => 'image/webp',
	);

	public static function install(): void {
		$base = self::base_dir();
		wp_mkdir_p( $base );
		if ( ! file_exists( $base . '/.htaccess' ) ) {
			file_put_contents( $base . '/.htaccess', "Require all denied\nDeny from all\n" );
		}
		if ( ! file_exists( $base . '/index.php' ) ) {
			file_put_contents( $base . '/index.php', "<?php // Silence.\n" );
		}
	}

	public static function base_dir(): string {
		$uploads = wp_upload_dir( null, false );
		return trailingslashit( $uploads['basedir'] ) . self::DIR;
	}

	private static function user_dir( int $user_id ): string {
		$dir = self::base_dir() . '/' . $user_id;
		wp_mkdir_p( $dir );
		return $dir;
	}

	/**
	 * Saves one uploaded image (an entry of $_FILES or a WP_REST_Request file param).
	 * Returns the path relative to base_dir.
	 *
	 * @param array<string, mixed> $file
	 * @throws RuntimeException
	 */
	public static function save_upload( int $user_id, array $file ): string {
		if ( ! empty( $file['error'] ) || empty( $file['tmp_name'] ) || ! is_uploaded_file( $file['tmp_name'] ) ) {
			throw new RuntimeException( 'upload_failed' );
		}
		if ( $file['size'] > 10 * MB_IN_BYTES ) {
			throw new RuntimeException( 'file_too_large' );
		}
		$check = wp_check_filetype_and_ext( $file['tmp_name'], $file['name'], self::IMAGE_MIMES );
		if ( empty( $check['type'] ) ) {
			throw new RuntimeException( 'not_an_image' );
		}
		$ext  = $check['ext'];
		$name = 'face-' . wp_generate_password( 16, false ) . '.' . $ext;
		$dest = self::user_dir( $user_id ) . '/' . $name;
		if ( ! move_uploaded_file( $file['tmp_name'], $dest ) ) {
			throw new RuntimeException( 'upload_failed' );
		}
		return $user_id . '/' . $name;
	}

	/** Saves bytes returned by a provider. Returns the relative path. */
	public static function save_bytes( int $user_id, string $bytes, string $prefix, string $ext ): string {
		$name = $prefix . '-' . wp_generate_password( 16, false ) . '.' . $ext;
		file_put_contents( self::user_dir( $user_id ) . '/' . $name, $bytes );
		return $user_id . '/' . $name;
	}

	/**
	 * Downloads a provider output URL into private storage.
	 *
	 * @param array<string, string> $headers
	 * @throws RuntimeException
	 */
	public static function save_remote( int $user_id, string $url, string $prefix, array $headers = array() ): string {
		$response = wp_remote_get( $url, array( 'timeout' => 120, 'headers' => $headers ) );
		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			throw new RuntimeException( 'download_failed' );
		}
		$type = (string) wp_remote_retrieve_header( $response, 'content-type' );
		$ext  = str_contains( $type, 'video' ) ? 'mp4' : ( str_contains( $type, 'png' ) ? 'png' : 'jpg' );
		return self::save_bytes( $user_id, wp_remote_retrieve_body( $response ), $prefix, $ext );
	}

	public static function abs_path( string $rel ): ?string {
		if ( '' === $rel || str_contains( $rel, '..' ) ) {
			return null;
		}
		$path = self::base_dir() . '/' . $rel;
		return is_file( $path ) ? $path : null;
	}

	/** data:<mime>;base64,... for sending a stored image to a provider. */
	public static function data_uri( string $rel ): string {
		$path = self::abs_path( $rel );
		if ( null === $path ) {
			throw new RuntimeException( 'file_missing' );
		}
		$mime = wp_check_filetype( $path )['type'] ?: 'image/jpeg';
		return 'data:' . $mime . ';base64,' . base64_encode( (string) file_get_contents( $path ) );
	}

	public static function signed_url( string $rel ): string {
		$exp = time() + self::SIGNED_URL_TTL;
		return add_query_arg(
			array(
				'f'   => rawurlencode( $rel ),
				'exp' => $exp,
				'sig' => self::sign( $rel, $exp ),
			),
			rest_url( 'bridal-runway/v1/file' )
		);
	}

	public static function sign( string $rel, int $exp ): string {
		return hash_hmac( 'sha256', $rel . '|' . $exp, wp_salt( 'auth' ) );
	}

	public static function verify( string $rel, int $exp, string $sig ): bool {
		return $exp >= time() && hash_equals( self::sign( $rel, $exp ), $sig );
	}

	public static function delete( ?string $rel ): void {
		if ( null === $rel ) {
			return;
		}
		$path = self::abs_path( $rel );
		if ( null !== $path ) {
			wp_delete_file( $path );
		}
	}

	/** Removes every file of one user ("delete my data"). */
	public static function delete_user( int $user_id ): void {
		$dir = self::base_dir() . '/' . $user_id;
		if ( ! is_dir( $dir ) ) {
			return;
		}
		foreach ( (array) glob( $dir . '/*' ) as $file ) {
			wp_delete_file( $file );
		}
		@rmdir( $dir );
	}
}
