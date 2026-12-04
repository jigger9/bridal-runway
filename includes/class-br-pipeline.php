<?php
/**
 * Moves a run through body -> tryon -> video, one small step per scheduled call,
 * so no PHP request ever waits minutes for the AI.
 *
 * Scheduling uses Action Scheduler (ships with WooCommerce) when present, else WP-Cron.
 * On Hostinger, add a real cron job that calls wp-cron.php every minute (see README).
 */
class BR_Pipeline {

	public const HOOK = 'br_advance_run';
	public const POLL_DELAY = 15;     // seconds between status checks
	public const MAX_POLLS = 80;      // ~20 minutes per stage before giving up

	/** @var array<string, class-string<BR_Provider>> */
	public const PROVIDERS = array(
		'fashn'      => BR_Provider_Fashn::class,
		'google'     => BR_Provider_Google::class,
		'selfhosted' => BR_Provider_Selfhosted::class,
	);

	public static function provider( string $id ): BR_Provider {
		$class = self::PROVIDERS[ $id ] ?? BR_Provider_Fashn::class;
		return new $class();
	}

	public static function schedule( int $run_id, int $delay = 0 ): void {
		$args = array( 'run_id' => $run_id );
		if ( function_exists( 'as_schedule_single_action' ) ) {
			if ( 0 === $delay && function_exists( 'as_enqueue_async_action' ) ) {
				as_enqueue_async_action( self::HOOK, $args, 'bridal-runway' );
			} else {
				as_schedule_single_action( time() + $delay, self::HOOK, $args, 'bridal-runway' );
			}
			return;
		}
		wp_schedule_single_event( time() + $delay, self::HOOK, $args );
		if ( 0 === $delay ) {
			spawn_cron();
		}
	}

	/** Entry point for the scheduled hook. */
	public static function advance( $run_id ): void {
		$run_id = (int) ( is_array( $run_id ) ? ( $run_id['run_id'] ?? 0 ) : $run_id );
		$lock   = 'br_lock_' . $run_id;
		if ( get_transient( $lock ) ) {
			return;
		}
		set_transient( $lock, 1, 5 * MINUTE_IN_SECONDS );
		try {
			self::step( $run_id );
		} catch ( Throwable $e ) {
			self::fail( $run_id, 'exception: ' . $e->getMessage() );
		} finally {
			delete_transient( $lock );
		}
	}

	private static function step( int $run_id ): void {
		$run = BR_Jobs::get( $run_id );
		if ( null === $run || ! in_array( $run['status'], array( 'queued', 'running' ), true ) ) {
			return;
		}
		$user_id  = (int) $run['user_id'];
		$profile  = BR_Jobs::get_profile( $user_id );
		$provider = self::provider( (string) $run['provider'] );
		$stage    = (string) $run['stage'];

		if ( empty( $profile['face_files'] ) && empty( $profile['full_body_file'] ) ) {
			self::fail( $run_id, 'profile_missing' );
			return;
		}

		// The body image may have been purged since the run was created.
		if ( 'tryon' === $stage && null === BR_Storage::abs_path( (string) ( $profile['body_file'] ?? '' ) ) ) {
			$stage = 'body';
			BR_Jobs::update( $run_id, array( 'stage' => 'body', 'prediction_id' => null, 'polls' => 0 ) );
		}

		// A full-body photo from the bride is better than any generated body: use it as is.
		if ( 'body' === $stage && ! empty( $profile['full_body_file'] ) ) {
			$profile['body_file'] = $profile['full_body_file'];
			BR_Jobs::save_profile( $user_id, $profile );
			self::next_stage( $run_id, 'tryon' );
			return;
		}

		// Extra triggers (duplicate cron spawns, retried requests) must not burn the poll budget:
		// poll at most once per POLL_DELAY. The scheduled follow-up check still comes.
		if ( ! empty( $run['prediction_id'] ) && time() - strtotime( $run['updated_at'] . ' UTC' ) < self::POLL_DELAY - 2 ) {
			return;
		}

		if ( empty( $run['prediction_id'] ) ) {
			$result = self::start( $provider, $stage, $run, $profile );
			BR_Jobs::update( $run_id, array( 'status' => 'running' ) );
		} else {
			$result = $provider->poll( $stage, (string) $run['prediction_id'] );
		}

		switch ( $result['state'] ) {
			case 'pending':
				$polls = (int) $run['polls'] + 1;
				if ( $polls > self::MAX_POLLS ) {
					self::fail( $run_id, 'timeout_' . $stage );
					return;
				}
				BR_Jobs::update( $run_id, array( 'prediction_id' => $result['id'], 'polls' => $polls ) );
				self::schedule( $run_id, self::POLL_DELAY );
				return;

			case 'done':
				self::store_output( $run_id, $user_id, $stage, $result, $profile );
				return;

			default:
				self::fail( $run_id, (string) ( $result['error'] ?? 'failed' ) );
		}
	}

	/**
	 * @param array<string, mixed> $run
	 * @param array<string, mixed> $profile
	 * @return array<string, mixed>
	 */
	private static function start( BR_Provider $provider, string $stage, array $run, array $profile ): array {
		switch ( $stage ) {
			case 'body':
				$body = new BR_Body_Profile( (array) $profile['measurements'], self::size_chart( (int) $run['product_id'] ) );
				return $provider->start_body( BR_Storage::data_uri( (string) $profile['face_files'][0] ), $body->prompt() );

			case 'tryon':
				return $provider->start_tryon(
					BR_Storage::data_uri( (string) $profile['body_file'] ),
					self::dress_data_uri( (int) $run['product_id'] ),
					trim( (string) get_post_meta( (int) $run['product_id'], '_br_ai_hint', true ) )
				);

			case 'video':
				return $provider->start_video(
					BR_Storage::data_uri( (string) $run['tryon_file'] ),
					(string) BR_Settings::get( 'video_prompt' ),
					(int) BR_Settings::get( 'video_seconds' ),
					(string) BR_Settings::get( 'video_resolution' )
				);
		}
		return array( 'state' => 'failed', 'error' => 'unknown_stage' );
	}

	/**
	 * @param array<string, mixed> $result
	 * @param array<string, mixed> $profile
	 */
	private static function store_output( int $run_id, int $user_id, string $stage, array $result, array $profile ): void {
		$prefix = 'video' === $stage ? 'runway' : $stage;
		if ( isset( $result['data_uri'] ) ) {
			if ( ! preg_match( '#^data:([^;]+);base64,(.+)$#s', (string) $result['data_uri'], $m ) ) {
				self::fail( $run_id, 'bad_output' );
				return;
			}
			$ext = str_contains( $m[1], 'png' ) ? 'png' : ( str_contains( $m[1], 'mp4' ) ? 'mp4' : 'jpg' );
			$rel = BR_Storage::save_bytes( $user_id, (string) base64_decode( $m[2] ), $prefix, $ext );
		} else {
			$rel = BR_Storage::save_remote( $user_id, (string) $result['url'], $prefix, (array) ( $result['headers'] ?? array() ) );
		}

		switch ( $stage ) {
			case 'body':
				$profile['body_file'] = $rel;
				BR_Jobs::save_profile( $user_id, $profile );
				self::next_stage( $run_id, 'tryon' );
				return;
			case 'tryon':
				BR_Jobs::update( $run_id, array( 'tryon_file' => $rel ) );
				self::next_stage( $run_id, 'video' );
				return;
			case 'video':
				BR_Jobs::update( $run_id, array( 'video_file' => $rel, 'status' => 'done', 'prediction_id' => null ) );
				self::notify( $run_id );
				return;
		}
	}

	private static function next_stage( int $run_id, string $stage ): void {
		BR_Jobs::update( $run_id, array( 'stage' => $stage, 'prediction_id' => null, 'polls' => 0, 'status' => 'running' ) );
		self::schedule( $run_id );
	}

	private static function fail( int $run_id, string $error ): void {
		BR_Jobs::update( $run_id, array( 'status' => 'failed', 'error' => substr( $error, 0, 250 ), 'prediction_id' => null ) );
	}

	/** The dress photo: a dedicated clean packshot if set on the product, else its main image. */
	private static function dress_data_uri( int $product_id ): string {
		$attachment = (int) get_post_meta( $product_id, '_br_dress_image_id', true ) ?: (int) get_post_thumbnail_id( $product_id );
		$path       = $attachment ? get_attached_file( $attachment ) : '';
		if ( ! $path || ! is_file( $path ) ) {
			throw new RuntimeException( 'dress_image_missing' );
		}
		$mime = wp_check_filetype( $path )['type'] ?: 'image/jpeg';
		return 'data:' . $mime . ';base64,' . base64_encode( (string) file_get_contents( $path ) );
	}

	/** @return array<int, array>|null */
	public static function size_chart( int $product_id ): ?array {
		$chart = apply_filters( 'br_size_chart', null, $product_id );
		return is_array( $chart ) ? $chart : null;
	}

	private static function notify( int $run_id ): void {
		$run  = BR_Jobs::get( $run_id );
		$user = $run ? get_userdata( (int) $run['user_id'] ) : false;
		if ( ! $user ) {
			return;
		}
		$product = get_the_title( (int) $run['product_id'] );
		$page    = get_permalink( (int) $run['product_id'] );
		wp_mail(
			$user->user_email,
			sprintf( 'Η πασαρέλα σου με το «%s» είναι έτοιμη', $product ),
			sprintf(
				"Γεια σου!\n\nΤο βίντεο της πασαρέλας σου με το νυφικό «%s» είναι έτοιμο. Δες το εδώ:\n%s\n\n" .
				"Οι φωτογραφίες σου και το βίντεο διαγράφονται αυτόματα σε %d ημέρες.\n",
				$product,
				$page,
				(int) BR_Settings::get( 'retention_days' )
			)
		);
	}
}
