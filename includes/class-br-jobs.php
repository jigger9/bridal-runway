<?php
/**
 * Runway jobs ("runs") and the bride's profile.
 *
 * A run is one dress for one bride and moves through three stages:
 *   body  -> an image of the bride's body with her face (skipped when her profile already has one)
 *   tryon -> that body wearing the dress
 *   video -> the try-on image turned into a short runway walk
 *
 * The profile (user meta `br_profile`) keeps measurements, face photos and the body image,
 * so a bride's second and third dress cost only try-on + video.
 */
class BR_Jobs {

	public const DB_VERSION = '1';
	public const PROFILE_META = 'br_profile';

	public const STAGES = array( 'body', 'tryon', 'video' );

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'br_runs';
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE $table (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				user_id BIGINT UNSIGNED NOT NULL,
				product_id BIGINT UNSIGNED NOT NULL,
				provider VARCHAR(20) NOT NULL,
				status VARCHAR(20) NOT NULL DEFAULT 'queued',
				stage VARCHAR(20) NOT NULL DEFAULT 'body',
				prediction_id VARCHAR(255) NULL,
				polls SMALLINT UNSIGNED NOT NULL DEFAULT 0,
				tryon_file VARCHAR(255) NULL,
				video_file VARCHAR(255) NULL,
				error VARCHAR(255) NULL,
				consent_version VARCHAR(20) NOT NULL,
				consent_at DATETIME NOT NULL,
				created_at DATETIME NOT NULL,
				updated_at DATETIME NOT NULL,
				purged TINYINT(1) NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				KEY user_id (user_id),
				KEY status (status)
			) $charset;"
		);
		update_option( 'br_db_version', self::DB_VERSION );
	}

	/** @return array<string, mixed>|null */
	public static function get( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ), ARRAY_A );
		return $row ?: null;
	}

	/** @param array<string, mixed> $data */
	public static function update( int $id, array $data ): void {
		global $wpdb;
		$data['updated_at'] = current_time( 'mysql', true );
		$wpdb->update( self::table(), $data, array( 'id' => $id ) );
	}

	public static function create( int $user_id, int $product_id, string $provider, bool $has_body ): int {
		global $wpdb;
		$now = current_time( 'mysql', true );
		$wpdb->insert(
			self::table(),
			array(
				'user_id'         => $user_id,
				'product_id'      => $product_id,
				'provider'        => $provider,
				'status'          => 'queued',
				'stage'           => $has_body ? 'tryon' : 'body',
				'consent_version' => BR_CONSENT_VERSION,
				'consent_at'      => $now,
				'created_at'      => $now,
				'updated_at'      => $now,
			)
		);
		return (int) $wpdb->insert_id;
	}

	/** Runs that count against the free limit (failed runs do not count). */
	public static function count_for_user( int $user_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::table() . " WHERE user_id = %d AND status <> 'failed'", $user_id )
		);
	}

	public static function has_active_run( int $user_id ): bool {
		global $wpdb;
		return (bool) $wpdb->get_var(
			$wpdb->prepare( 'SELECT 1 FROM ' . self::table() . " WHERE user_id = %d AND status IN ('queued','running') LIMIT 1", $user_id )
		);
	}

	/** @return array<int, array<string, mixed>> */
	public static function for_user( int $user_id ): array {
		global $wpdb;
		return (array) $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE user_id = %d ORDER BY id DESC LIMIT 20', $user_id ),
			ARRAY_A
		);
	}

	/** @return array<string, mixed> */
	public static function get_profile( int $user_id ): array {
		$profile = get_user_meta( $user_id, self::PROFILE_META, true );
		return is_array( $profile ) ? $profile : array();
	}

	/** @param array<string, mixed> $profile */
	public static function save_profile( int $user_id, array $profile ): void {
		update_user_meta( $user_id, self::PROFILE_META, $profile );
	}

	/**
	 * Replaces the profile when the bride sends new measurements or photos.
	 * The old photos and body image are deleted straight away.
	 *
	 * @param array<string, float> $measurements
	 * @param string[]             $face_files
	 */
	public static function replace_profile( int $user_id, array $measurements, array $face_files, ?string $full_body_file ): void {
		self::delete_profile_files( $user_id );
		self::save_profile(
			$user_id,
			array(
				'measurements'   => $measurements,
				'face_files'     => $face_files,
				'full_body_file' => $full_body_file,
				'body_file'      => null,
				'created_at'     => time(),
			)
		);
	}

	private static function delete_profile_files( int $user_id ): void {
		$old = self::get_profile( $user_id );
		foreach ( (array) ( $old['face_files'] ?? array() ) as $f ) {
			BR_Storage::delete( $f );
		}
		BR_Storage::delete( $old['full_body_file'] ?? null );
		BR_Storage::delete( $old['body_file'] ?? null );
	}

	/** "Delete my data now": files, profile and personal fields of every run. */
	public static function delete_user_data( int $user_id ): void {
		global $wpdb;
		BR_Storage::delete_user( $user_id );
		delete_user_meta( $user_id, self::PROFILE_META );
		// Keep the row (counts toward the free limit, proves consent) but drop all file references.
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . self::table() . " SET tryon_file = NULL, video_file = NULL, purged = 1,
				 status = IF(status IN ('queued','running'), 'failed', status),
				 error = IF(status IN ('queued','running'), 'deleted_by_user', error)
				 WHERE user_id = %d",
				$user_id
			)
		);
	}

	/** Daily cron: deletes photos and results older than the retention period. */
	public static function purge_expired(): void {
		global $wpdb;
		$days   = max( 1, (int) BR_Settings::get( 'retention_days' ) );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );

		$runs = $wpdb->get_results(
			$wpdb->prepare( 'SELECT id, tryon_file, video_file FROM ' . self::table() . ' WHERE purged = 0 AND created_at < %s', $cutoff ),
			ARRAY_A
		);
		foreach ( (array) $runs as $run ) {
			BR_Storage::delete( $run['tryon_file'] );
			BR_Storage::delete( $run['video_file'] );
			self::update( (int) $run['id'], array( 'tryon_file' => null, 'video_file' => null, 'purged' => 1 ) );
		}

		$users = get_users( array( 'meta_key' => self::PROFILE_META, 'fields' => 'ID' ) );
		foreach ( $users as $uid ) {
			$profile = self::get_profile( (int) $uid );
			if ( ( $profile['created_at'] ?? 0 ) < time() - $days * DAY_IN_SECONDS ) {
				self::delete_profile_files( (int) $uid );
				delete_user_meta( (int) $uid, self::PROFILE_META );
			}
		}
	}
}
