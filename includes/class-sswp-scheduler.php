<?php
/**
 * Programador de próximos directos y lógica de cuenta regresiva respetando wp_timezone().
 *
 * @package SocialStreamWP
 */

declare(strict_types=1);

namespace SocialStreamWP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Clase Scheduler.
 */
final class Scheduler {

	/**
	 * Inicializa el módulo (reservado para futuros hooks de programación).
	 *
	 * @return void
	 */
	public function init(): void {
		// Sin hooks requeridos actualmente; mantiene contrato uniforme de módulos.
	}

	/**
	 * Parsea la fecha/hora programada en la zona horaria configurada en WordPress.
	 *
	 * @param string|null $raw_datetime Cadena opcional en formato Y-m-d\TH:i o Y-m-d H:i:s.
	 * @return \DateTimeImmutable|null
	 */
	public function get_next_stream_datetime( ?string $raw_datetime = null ): ?\DateTimeImmutable {
		if ( null === $raw_datetime ) {
			$settings     = Activator::get_settings();
			$raw_datetime = isset( $settings['next_stream_datetime'] ) ? (string) $settings['next_stream_datetime'] : '';
		}

		$raw_datetime = trim( $raw_datetime );
		if ( '' === $raw_datetime ) {
			return null;
		}

		$timezone = wp_timezone();
		$formats  = array( 'Y-m-d\TH:i', 'Y-m-d\TH:i:s', 'Y-m-d H:i', 'Y-m-d H:i:s' );

		foreach ( $formats as $format ) {
			$dt = \DateTimeImmutable::createFromFormat( $format, $raw_datetime, $timezone );
			if ( false !== $dt ) {
				$errors = \DateTimeImmutable::getLastErrors();
				if ( false === $errors || ( 0 === $errors['warning_count'] && 0 === $errors['error_count'] ) ) {
					return $dt;
				}
			}
		}

		try {
			return new \DateTimeImmutable( $raw_datetime, $timezone );
		} catch ( \Throwable ) {
			return null;
		}
	}

	/**
	 * Verifica si existe una transmisión futura programada respecto a la hora actual del sitio.
	 *
	 * @return bool
	 */
	public function has_upcoming_stream(): bool {
		$target = $this->get_next_stream_datetime();
		if ( null === $target ) {
			return false;
		}

		$now = current_datetime();

		return $target->getTimestamp() > $now->getTimestamp();
	}

	/**
	 * Determina si debe mostrarse la cuenta regresiva en el estado Offline.
	 *
	 * @param bool $is_live Estado actual de la transmisión.
	 * @return bool
	 */
	public function should_show_offline_countdown( bool $is_live ): bool {
		if ( $is_live ) {
			return false;
		}

		$settings = Activator::get_settings();
		if ( empty( $settings['show_countdown_offline'] ) ) {
			return false;
		}

		return $this->has_upcoming_stream();
	}

	/**
	 * Calcula y devuelve todos los datos estructurados para renderizar la cuenta regresiva.
	 *
	 * @return array<string, mixed>
	 */
	public function get_countdown_data(): array {
		$settings = Activator::get_settings();
		$target   = $this->get_next_stream_datetime();
		$now      = current_datetime();
		$title    = isset( $settings['next_stream_title'] ) && '' !== trim( (string) $settings['next_stream_title'] )
			? (string) $settings['next_stream_title']
			: __( 'Próxima transmisión en vivo', 'socialstreamwp' );

		if ( null === $target || $target->getTimestamp() <= $now->getTimestamp() ) {
			return array(
				'has_upcoming'     => false,
				'show_offline'     => ! empty( $settings['show_countdown_offline'] ),
				'title'            => $title,
				'target_timestamp' => 0,
				'target_iso8601'   => '',
				'formatted_date'   => '',
				'timezone_label'   => wp_timezone_string(),
				'remaining'        => array(
					'days'    => 0,
					'hours'   => 0,
					'minutes' => 0,
					'seconds' => 0,
				),
			);
		}

		$diff_seconds = max( 0, $target->getTimestamp() - $now->getTimestamp() );
		$days         = intdiv( $diff_seconds, DAY_IN_SECONDS );
		$hours        = intdiv( $diff_seconds % DAY_IN_SECONDS, HOUR_IN_SECONDS );
		$minutes      = intdiv( $diff_seconds % HOUR_IN_SECONDS, MINUTE_IN_SECONDS );
		$seconds      = $diff_seconds % MINUTE_IN_SECONDS;

		$date_format    = (string) get_option( 'date_format', 'j F Y' );
		$time_format    = (string) get_option( 'time_format', 'H:i' );
		$formatted_date = wp_date( $date_format . ' · ' . $time_format, $target->getTimestamp(), wp_timezone() );

		return array(
			'has_upcoming'     => true,
			'show_offline'     => ! empty( $settings['show_countdown_offline'] ),
			'title'            => $title,
			'target_timestamp' => $target->getTimestamp(),
			'target_iso8601'   => $target->format( \DateTimeInterface::ATOM ),
			'formatted_date'   => is_string( $formatted_date ) ? $formatted_date : $target->format( 'Y-m-d H:i' ),
			'timezone_label'   => wp_timezone_string(),
			'remaining'        => array(
				'days'    => $days,
				'hours'   => $hours,
				'minutes' => $minutes,
				'seconds' => $seconds,
			),
		);
	}

	/**
	 * Sanitiza una fecha/hora enviada desde el input HTML datetime-local.
	 *
	 * @param string $value Valor recibido del formulario.
	 * @return string Cadena normalizada Y-m-d\TH:i o cadena vacía si es inválida.
	 */
	public static function sanitize_datetime_local( string $value ): string {
		$value = trim( sanitize_text_field( $value ) );
		if ( '' === $value ) {
			return '';
		}

		$dt = \DateTimeImmutable::createFromFormat( 'Y-m-d\TH:i', $value, wp_timezone() );
		if ( false !== $dt ) {
			return $dt->format( 'Y-m-d\TH:i' );
		}

		$dt_with_seconds = \DateTimeImmutable::createFromFormat( 'Y-m-d\TH:i:s', $value, wp_timezone() );
		if ( false !== $dt_with_seconds ) {
			return $dt_with_seconds->format( 'Y-m-d\TH:i' );
		}

		return '';
	}
}
