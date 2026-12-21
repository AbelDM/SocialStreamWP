<?php
/**
 * Gestión de activación, desactivación, configuración por defecto y WP-Cron.
 *
 * @package SocialStreamWP
 */

declare(strict_types=1);

namespace SocialStreamWP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Clase Activator.
 */
final class Activator {

	/**
	 * Devuelve los valores por defecto completos de la configuración del plugin.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_default_settings(): array {
		return array(
			// Pestaña 1: Control de Directo.
			'is_live'                => false,
			'manual_override'        => false,
			'platform'               => 'youtube',
			'stream_url'             => '',
			'youtube_video_id'       => '',
			'stream_title'           => __( '¡Estamos transmitiendo en vivo!', 'socialstreamwp' ),
			'stream_description'     => '',
			'cta_text'               => __( 'Ver transmisión en vivo', 'socialstreamwp' ),
			'floating_bar_enabled'   => true,
			'floating_bar_url'       => '',
			'youtube_nocookie'       => true,
			'youtube_show_chat'      => false,
			'next_stream_datetime'   => '',
			'next_stream_title'      => __( 'Próxima transmisión en vivo', 'socialstreamwp' ),
			'show_countdown_offline' => true,

			// Pestaña 2: Automatización (YouTube Data API v3).
			'yt_auto_detect'         => false,
			'yt_api_key_encrypted'   => '',
			'yt_channel_id'          => '',
			'yt_check_interval'      => 10,

			// Pestaña 3: Apariencia y Textos.
			'bar_bg_color'           => '#0f172a',
			'bar_text_color'         => '#f8fafc',
			'badge_color'            => '#ef4444',
			'button_color'           => '#2563eb',
			'bar_position'           => 'top',
			'offline_message'        => __( 'No hay ninguna transmisión en vivo en este momento. ¡Vuelve pronto!', 'socialstreamwp' ),
			'theme_mode'             => 'dark',
		);
	}

	/**
	 * Obtiene la configuración actual combinada con los valores por defecto.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_settings(): array {
		$saved = get_option( SSWP_OPTION_NAME, array() );

		if ( ! is_array( $saved ) ) {
			$saved = array();
		}

		return wp_parse_args( $saved, self::get_default_settings() );
	}

	/**
	 * Registra los intervalos personalizados de WP-Cron para la verificación de YouTube.
	 *
	 * @param array<string, array<string, int|string>> $schedules Intervalos existentes.
	 * @return array<string, array<string, int|string>>
	 */
	public static function register_cron_schedules( array $schedules ): array {
		$custom_intervals = array(
			'sswp_5min'  => array(
				'interval' => 5 * MINUTE_IN_SECONDS,
				'display'  => __( 'Cada 5 minutos (SocialStreamWP)', 'socialstreamwp' ),
			),
			'sswp_10min' => array(
				'interval' => 10 * MINUTE_IN_SECONDS,
				'display'  => __( 'Cada 10 minutos (SocialStreamWP)', 'socialstreamwp' ),
			),
			'sswp_15min' => array(
				'interval' => 15 * MINUTE_IN_SECONDS,
				'display'  => __( 'Cada 15 minutos (SocialStreamWP)', 'socialstreamwp' ),
			),
		);

		foreach ( $custom_intervals as $key => $config ) {
			if ( ! isset( $schedules[ $key ] ) ) {
				$schedules[ $key ] = $config;
			}
		}

		return $schedules;
	}

	/**
	 * Ejecuta las rutinas iniciales al activar el plugin.
	 *
	 * @return void
	 */
	public static function activate(): void {
		$existing = get_option( SSWP_OPTION_NAME, null );
		$defaults = self::get_default_settings();

		if ( null === $existing || ! is_array( $existing ) ) {
			add_option( SSWP_OPTION_NAME, $defaults, '', false );
			$settings = $defaults;
		} else {
			$settings = wp_parse_args( $existing, $defaults );
			update_option( SSWP_OPTION_NAME, $settings, false );
		}

		update_option( 'sswp_version', SSWP_VERSION, false );

		if ( false === get_option( 'sswp_activated_at', false ) ) {
			add_option( 'sswp_activated_at', current_time( 'mysql', true ), '', false );
		}

		if ( ! empty( $settings['yt_auto_detect'] ) ) {
			$interval = isset( $settings['yt_check_interval'] ) ? (int) $settings['yt_check_interval'] : 10;
			self::schedule_cron( $interval );
		}
	}

	/**
	 * Ejecuta la limpieza segura al desactivar el plugin (sin borrar ajustes del usuario).
	 *
	 * @return void
	 */
	public static function deactivate(): void {
		self::clear_cron();
	}

	/**
	 * Programa o reprograma el evento WP-Cron según el intervalo configurado.
	 *
	 * @param int $interval_minutes Frecuencia en minutos (5, 10 o 15).
	 * @return void
	 */
	public static function schedule_cron( int $interval_minutes = 10 ): void {
		$allowed_map = array(
			5  => 'sswp_5min',
			10 => 'sswp_10min',
			15 => 'sswp_15min',
		);

		$recurrence = $allowed_map[ $interval_minutes ] ?? 'sswp_10min';

		self::clear_cron();

		if ( ! wp_next_scheduled( SSWP_CRON_HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, $recurrence, SSWP_CRON_HOOK );
		}
	}

	/**
	 * Elimina cualquier evento programado de SocialStreamWP en WP-Cron.
	 *
	 * @return void
	 */
	public static function clear_cron(): void {
		wp_clear_scheduled_hook( SSWP_CRON_HOOK );
	}
}
