<?php
/**
 * Rutina de desinstalación limpia para SocialStreamWP.
 *
 * Elimina opciones, transients y tareas WP-Cron registradas por el plugin
 * tanto en instalaciones simples como en redes Multisite.
 *
 * @package SocialStreamWP
 */

declare(strict_types=1);

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Limpia todos los datos de SocialStreamWP para el sitio actual.
 *
 * @return void
 */
function sswp_uninstall_cleanup_site(): void {
	$options = array(
		'sswp_settings',
		'sswp_version',
		'sswp_activated_at',
		'sswp_youtube_live_state',
		'sswp_youtube_last_check',
	);

	foreach ( $options as $option_name ) {
		delete_option( $option_name );
	}

	$transients = array(
		'sswp_update_check',
		'sswp_yt_live_cache',
		'sswp_yt_api_error',
	);

	foreach ( $transients as $transient_name ) {
		delete_transient( $transient_name );
	}

	wp_clear_scheduled_hook( 'sswp_youtube_live_check' );
}

if ( is_multisite() ) {
	$site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);

	if ( is_array( $site_ids ) ) {
		foreach ( $site_ids as $site_id ) {
			switch_to_blog( (int) $site_id );
			sswp_uninstall_cleanup_site();
			restore_current_blog();
		}
	}

	delete_site_transient( 'sswp_update_check' );
} else {
	sswp_uninstall_cleanup_site();
}
