<?php
/**
 * Plugin Name:       Bridal Runway
 * Description:       Virtual runway for wedding dresses: the bride enters her measurements and face photos and gets an AI image and a short runway video of herself wearing the dress.
 * Version:           0.1.0
 * Requires at least: 6.4
 * Requires PHP:      8.1
 * Author:            Mousafeiris Tech
 * License:           Proprietary
 * Text Domain:       bridal-runway
 */

defined( 'ABSPATH' ) || exit;

define( 'BR_VERSION', '0.1.0' );
define( 'BR_FILE', __FILE__ );
define( 'BR_DIR', plugin_dir_path( __FILE__ ) );
define( 'BR_URL', plugin_dir_url( __FILE__ ) );

// Bumped whenever the consent text changes, so we can prove which text a bride accepted.
define( 'BR_CONSENT_VERSION', '2026-12-04' );

require_once BR_DIR . 'includes/class-br-body-profile.php';
require_once BR_DIR . 'includes/class-br-settings.php';
require_once BR_DIR . 'includes/class-br-storage.php';
require_once BR_DIR . 'includes/class-br-jobs.php';
require_once BR_DIR . 'includes/providers/interface-br-provider.php';
require_once BR_DIR . 'includes/providers/class-br-provider-fashn.php';
require_once BR_DIR . 'includes/providers/class-br-provider-google.php';
require_once BR_DIR . 'includes/providers/class-br-provider-selfhosted.php';
require_once BR_DIR . 'includes/class-br-pipeline.php';
require_once BR_DIR . 'includes/class-br-rest.php';
require_once BR_DIR . 'includes/class-br-shortcode.php';
require_once BR_DIR . 'includes/class-br-admin.php';

register_activation_hook( __FILE__, array( 'BR_Jobs', 'install' ) );
register_activation_hook( __FILE__, array( 'BR_Storage', 'install' ) );
register_activation_hook( __FILE__, 'br_schedule_cleanup' );
register_deactivation_hook( __FILE__, 'br_unschedule_cleanup' );

function br_schedule_cleanup(): void {
	if ( ! wp_next_scheduled( 'br_daily_cleanup' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'br_daily_cleanup' );
	}
}

function br_unschedule_cleanup(): void {
	wp_clear_scheduled_hook( 'br_daily_cleanup' );
}

add_action( 'br_daily_cleanup', array( 'BR_Jobs', 'purge_expired' ) );
add_action( BR_Pipeline::HOOK, array( 'BR_Pipeline', 'advance' ), 10, 1 );

add_action( 'rest_api_init', array( 'BR_Rest', 'register_routes' ) );
add_action( 'init', array( 'BR_Shortcode', 'register' ) );

if ( is_admin() ) {
	BR_Admin::init();
}
