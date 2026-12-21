<?php
/**
 * Integración con YouTube Data API v3, cifrado OpenSSL de API Key, caché y WP-Cron.
 *
 * @package SocialStreamWP
 */

declare(strict_types=1);

namespace SocialStreamWP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Clase Api_Youtube.
 */
final class Api_Youtube {

	/**
	 * Endpoint oficial de búsqueda de directos en YouTube Data API v3.
	 */
	private const API_SEARCH_URL = 'https://www.googleapis.com/youtube/v3/search';

	/**
	 * Algoritmo de cifrado simétrico OpenSSL.
	 */
	private const CIPHER_METHOD = 'aes-256-cbc';

	/**
	 * Transient para cachear la respuesta de YouTube y proteger la cuota de API.
	 */
	private const CACHE_KEY = 'sswp_yt_live_cache';

	/**
	 * Opción donde se persiste el último estado detectado por la API.
	 */
	private const STATE_OPTION = 'sswp_youtube_live_state';

	/**
	 * Opción con la marca de tiempo UTC de la última comprobación.
	 */
	private const LAST_CHECK_OPTION = 'sswp_youtube_last_check';

	/**
	 * Registra el hook de WP-Cron para la verificación automática.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( SSWP_CRON_HOOK, array( $this, 'run_scheduled_check' ) );
	}

	/**
	 * Deriva una clave binaria de 32 bytes usando AUTH_KEY y AUTH_SALT de WordPress.
	 *
	 * @param string $context Contexto para derivar claves independientes (cifrado vs HMAC).
	 * @return string
	 */
	private static function derive_key( string $context ): string {
		$auth_key  = defined( 'AUTH_KEY' ) && is_string( AUTH_KEY ) && '' !== AUTH_KEY ? AUTH_KEY : wp_salt( 'auth' );
		$auth_salt = defined( 'AUTH_SALT' ) && is_string( AUTH_SALT ) && '' !== AUTH_SALT ? AUTH_SALT : wp_salt( 'secure_auth' );
		$material  = $auth_key . '|' . $auth_salt;

		if ( function_exists( 'hash_hkdf' ) ) {
			return hash_hkdf( 'sha256', $material, 32, 'sswp_' . $context );
		}

		return hash( 'sha256', $context . '|' . $material, true );
	}

	/**
	 * Cifra la YouTube API Key con AES-256-CBC + HMAC-SHA256 (Encrypt-then-MAC).
	 *
	 * @param string $plain_key Clave en texto plano.
	 * @return string Cadena codificada en base64 o cadena vacía si falla.
	 */
	public static function encrypt_api_key( string $plain_key ): string {
		$plain_key = trim( $plain_key );
		if ( '' === $plain_key ) {
			return '';
		}

		if ( ! function_exists( 'openssl_encrypt' ) ) {
			return '';
		}

		$iv_length = openssl_cipher_iv_length( self::CIPHER_METHOD );
		if ( false === $iv_length || $iv_length <= 0 ) {
			return '';
		}

		try {
			$iv = random_bytes( $iv_length );
		} catch ( \Throwable ) {
			return '';
		}

		$enc_key    = self::derive_key( 'encryption' );
		$mac_key    = self::derive_key( 'authentication' );
		$ciphertext = openssl_encrypt( $plain_key, self::CIPHER_METHOD, $enc_key, OPENSSL_RAW_DATA, $iv );

		if ( false === $ciphertext ) {
			return '';
		}

		$mac = hash_hmac( 'sha256', $iv . $ciphertext, $mac_key, true );

		return 'v1:' . base64_encode( $iv . $mac . $ciphertext );
	}

	/**
	 * Descifra una YouTube API Key previamente cifrada con encrypt_api_key().
	 *
	 * @param string $encrypted_value Valor cifrado almacenado en la base de datos.
	 * @return string Clave en texto plano o cadena vacía si es inválida/corrupta.
	 */
	public static function decrypt_api_key( string $encrypted_value ): string {
		$encrypted_value = trim( $encrypted_value );
		if ( '' === $encrypted_value || ! function_exists( 'openssl_decrypt' ) ) {
			return '';
		}

		if ( ! str_starts_with( $encrypted_value, 'v1:' ) ) {
			return '';
		}

		$decoded = base64_decode( substr( $encrypted_value, 3 ), true );
		if ( false === $decoded ) {
			return '';
		}

		$iv_length  = openssl_cipher_iv_length( self::CIPHER_METHOD );
		$mac_length = 32; // SHA-256 binario = 32 bytes.

		if ( false === $iv_length || strlen( $decoded ) <= ( $iv_length + $mac_length ) ) {
			return '';
		}

		$iv         = substr( $decoded, 0, $iv_length );
		$stored_mac = substr( $decoded, $iv_length, $mac_length );
		$ciphertext = substr( $decoded, $iv_length + $mac_length );

		$enc_key      = self::derive_key( 'encryption' );
		$mac_key      = self::derive_key( 'authentication' );
		$computed_mac = hash_hmac( 'sha256', $iv . $ciphertext, $mac_key, true );

		if ( ! hash_equals( $stored_mac, $computed_mac ) ) {
			return '';
		}

		$plaintext = openssl_decrypt( $ciphertext, self::CIPHER_METHOD, $enc_key, OPENSSL_RAW_DATA, $iv );

		return false !== $plaintext ? $plaintext : '';
	}

	/**
	 * Extrae el ID de video de 11 caracteres desde cualquier formato estándar de URL de YouTube.
	 *
	 * Soporta:
	 * - https://www.youtube.com/watch?v=VIDEO_ID
	 * - https://youtu.be/VIDEO_ID
	 * - https://www.youtube.com/live/VIDEO_ID
	 * - https://www.youtube.com/embed/VIDEO_ID
	 * - https://www.youtube.com/shorts/VIDEO_ID
	 * - ID directo de 11 caracteres
	 *
	 * @param string $url_or_id URL o ID de YouTube.
	 * @return string ID de 11 caracteres o cadena vacía si no coincide.
	 */
	public static function extract_video_id( string $url_or_id ): string {
		$input = trim( $url_or_id );
		if ( '' === $input ) {
			return '';
		}

		if ( preg_match( '/^[a-zA-Z0-9_-]{11}$/', $input ) ) {
			return $input;
		}

		$parsed = wp_parse_url( $input );
		if ( ! is_array( $parsed ) || empty( $parsed['host'] ) ) {
			return '';
		}

		$host = strtolower( preg_replace( '/^www\./', '', (string) $parsed['host'] ) );
		$path = isset( $parsed['path'] ) ? trim( (string) $parsed['path'], '/' ) : '';

		// Formato corto: youtu.be/VIDEO_ID.
		if ( 'youtu.be' === $host ) {
			$segments = explode( '/', $path );
			$candidate = $segments[0] ?? '';
			return preg_match( '/^[a-zA-Z0-9_-]{11}$/', $candidate ) ? $candidate : '';
		}

		$valid_hosts = array( 'youtube.com', 'm.youtube.com', 'youtube-nocookie.com', 'music.youtube.com' );
		if ( ! in_array( $host, $valid_hosts, true ) ) {
			return '';
		}

		// Formato clásico: /watch?v=VIDEO_ID.
		if ( ! empty( $parsed['query'] ) ) {
			parse_str( (string) $parsed['query'], $query_vars );
			if ( ! empty( $query_vars['v'] ) && is_string( $query_vars['v'] ) ) {
				$candidate = trim( $query_vars['v'] );
				if ( preg_match( '/^[a-zA-Z0-9_-]{11}$/', $candidate ) ) {
					return $candidate;
				}
			}
		}

		// Formatos por ruta: /live/VIDEO_ID, /embed/VIDEO_ID, /shorts/VIDEO_ID, /v/VIDEO_ID.
		if ( preg_match( '#^(?:live|embed|shorts|v)/([a-zA-Z0-9_-]{11})(?:$|[/?])#', $path, $matches ) ) {
			return $matches[1];
		}

		return '';
	}

	/**
	 * Indica si existe una API Key cifrada y válida almacenada.
	 *
	 * @return bool
	 */
	public function has_api_key(): bool {
		$settings = Activator::get_settings();
		$stored   = isset( $settings['yt_api_key_encrypted'] ) ? (string) $settings['yt_api_key_encrypted'] : '';

		return '' !== self::decrypt_api_key( $stored );
	}

	/**
	 * Devuelve una versión enmascarada de la API Key únicamente para referencia visual en wp-admin.
	 *
	 * @return string
	 */
	public function get_masked_api_key(): string {
		$settings = Activator::get_settings();
		$plain    = self::decrypt_api_key( (string) ( $settings['yt_api_key_encrypted'] ?? '' ) );

		if ( '' === $plain ) {
			return '';
		}

		$len = strlen( $plain );
		if ( $len <= 8 ) {
			return str_repeat( '•', $len );
		}

		return substr( $plain, 0, 4 ) . str_repeat( '•', $len - 8 ) . substr( $plain, -4 );
	}

	/**
	 * Ejecuta la tarea programada de WP-Cron para comprobar si el canal está en vivo.
	 *
	 * @return void
	 */
	public function run_scheduled_check(): void {
		$settings = Activator::get_settings();

		if ( empty( $settings['yt_auto_detect'] ) ) {
			return;
		}

		$this->check_live_status( false );
	}

	/**
	 * Comprueba si el canal de YouTube tiene un directo activo usando transients para proteger la cuota.
	 *
	 * @param bool        $force_refresh  Omite el transient y realiza la petición HTTP inmediata.
	 * @param string|null $override_key   API Key temporal (opcional, p. ej. para pruebas AJAX antes de guardar).
	 * @param string|null $override_chan  Channel ID temporal (opcional).
	 * @return array<string, mixed>
	 */
	public function check_live_status( bool $force_refresh = false, ?string $override_key = null, ?string $override_chan = null ): array {
		$settings   = Activator::get_settings();
		$channel_id = null !== $override_chan ? trim( $override_chan ) : trim( (string) ( $settings['yt_channel_id'] ?? '' ) );
		$api_key    = null !== $override_key && '' !== trim( $override_key )
			? trim( $override_key )
			: self::decrypt_api_key( (string) ( $settings['yt_api_key_encrypted'] ?? '' ) );

		if ( '' === $api_key || '' === $channel_id ) {
			return array(
				'success'     => false,
				'is_live'     => false,
				'video_id'    => '',
				'title'       => '',
				'description' => '',
				'url'         => '',
				'thumbnail'   => '',
				'checked_at'  => current_time( 'mysql', true ),
				'from_cache'  => false,
				'message'     => __( 'Falta configurar la YouTube API Key o el Channel ID.', 'socialstreamwp' ),
			);
		}

		if ( ! $force_refresh ) {
			$cached = get_transient( self::CACHE_KEY );
			if ( is_array( $cached ) && isset( $cached['success'] ) ) {
				$cached['from_cache'] = true;
				return $cached;
			}
		}

		$request_url = add_query_arg(
			array(
				'part'       => 'snippet',
				'channelId'  => rawurlencode( $channel_id ),
				'eventType'  => 'live',
				'type'       => 'video',
				'maxResults' => 1,
				'key'        => rawurlencode( $api_key ),
			),
			self::API_SEARCH_URL
		);

		$response = wp_remote_get(
			$request_url,
			array(
				'timeout' => 12,
				'headers' => array(
					'Accept'     => 'application/json',
					'User-Agent' => 'SocialStreamWP/' . SSWP_VERSION . '; ' . home_url( '/' ),
				),
			)
		);

		$checked_at = current_time( 'mysql', true );
		update_option( self::LAST_CHECK_OPTION, $checked_at, false );

		if ( is_wp_error( $response ) ) {
			$error_result = array(
				'success'     => false,
				'is_live'     => false,
				'video_id'    => '',
				'title'       => '',
				'description' => '',
				'url'         => '',
				'thumbnail'   => '',
				'checked_at'  => $checked_at,
				'from_cache'  => false,
				'message'     => sprintf(
					/* translators: %s: Mensaje de error HTTP */
					__( 'Error de conexión con YouTube API: %s', 'socialstreamwp' ),
					$response->get_error_message()
				),
			);

			set_transient( 'sswp_yt_api_error', $error_result['message'], 15 * MINUTE_IN_SECONDS );
			return $error_result;
		}

		$status_code = (int) wp_remote_retrieve_response_code( $response );
		$body        = wp_remote_retrieve_body( $response );
		$data        = json_decode( $body, true );

		if ( 200 !== $status_code || ! is_array( $data ) ) {
			$api_error_msg = __( 'Respuesta inválida de YouTube Data API v3.', 'socialstreamwp' );
			if ( is_array( $data ) && ! empty( $data['error']['message'] ) ) {
				$api_error_msg = wp_strip_all_tags( (string) $data['error']['message'] );
			}

			$error_result = array(
				'success'     => false,
				'is_live'     => false,
				'video_id'    => '',
				'title'       => '',
				'description' => '',
				'url'         => '',
				'thumbnail'   => '',
				'checked_at'  => $checked_at,
				'from_cache'  => false,
				'message'     => sprintf(
					/* translators: 1: Código HTTP, 2: Detalle de error */
					__( 'YouTube API devolvió HTTP %1$d: %2$s', 'socialstreamwp' ),
					$status_code,
					$api_error_msg
				),
			);

			set_transient( 'sswp_yt_api_error', $error_result['message'], 15 * MINUTE_IN_SECONDS );
			return $error_result;
		}

		delete_transient( 'sswp_yt_api_error' );

		$is_live     = false;
		$video_id    = '';
		$title       = '';
		$description = '';
		$url         = '';
		$thumbnail   = '';

		if ( ! empty( $data['items'] ) && is_array( $data['items'] ) ) {
			$first_item = $data['items'][0];
			$raw_id     = isset( $first_item['id']['videoId'] ) ? (string) $first_item['id']['videoId'] : '';
			$video_id   = self::extract_video_id( $raw_id );

			if ( '' !== $video_id ) {
				$is_live     = true;
				$snippet     = isset( $first_item['snippet'] ) && is_array( $first_item['snippet'] ) ? $first_item['snippet'] : array();
				$title       = isset( $snippet['title'] ) ? html_entity_decode( wp_strip_all_tags( (string) $snippet['title'] ), ENT_QUOTES, 'UTF-8' ) : '';
				$description = isset( $snippet['description'] ) ? html_entity_decode( wp_strip_all_tags( (string) $snippet['description'] ), ENT_QUOTES, 'UTF-8' ) : '';
				$url         = 'https://www.youtube.com/watch?v=' . $video_id;

				if ( ! empty( $snippet['thumbnails']['high']['url'] ) ) {
					$thumbnail = esc_url_raw( (string) $snippet['thumbnails']['high']['url'] );
				} elseif ( ! empty( $snippet['thumbnails']['default']['url'] ) ) {
					$thumbnail = esc_url_raw( (string) $snippet['thumbnails']['default']['url'] );
				}
			}
		}

		$result = array(
			'success'     => true,
			'is_live'     => $is_live,
			'video_id'    => $video_id,
			'title'       => $title,
			'description' => $description,
			'url'         => $url,
			'thumbnail'   => $thumbnail,
			'checked_at'  => $checked_at,
			'from_cache'  => false,
			'message'     => $is_live
				? sprintf(
					/* translators: %s: Título del directo detectado */
					__( '¡Conexión exitosa! Directo activo detectado: %s', 'socialstreamwp' ),
					'' !== $title ? $title : $video_id
				)
				: __( 'Conexión exitosa con YouTube Data API v3. El canal no está transmitiendo en vivo en este momento.', 'socialstreamwp' ),
		);

		// TTL de caché alineado con la frecuencia de cron (mínimo 5 minutos para proteger cuota).
		$interval_minutes = isset( $settings['yt_check_interval'] ) ? (int) $settings['yt_check_interval'] : 10;
		$ttl              = max( 5, min( 60, $interval_minutes ) ) * MINUTE_IN_SECONDS;

		set_transient( self::CACHE_KEY, $result, $ttl );
		update_option( self::STATE_OPTION, $result, false );

		return $result;
	}

	/**
	 * Devuelve el último estado detectado por la API de YouTube (sin hacer peticiones HTTP).
	 *
	 * @return array<string, mixed>
	 */
	public function get_cached_state(): array {
		$state = get_option( self::STATE_OPTION, array() );
		if ( ! is_array( $state ) ) {
			return array(
				'success'    => false,
				'is_live'    => false,
				'video_id'   => '',
				'title'      => '',
				'url'        => '',
				'checked_at' => (string) get_option( self::LAST_CHECK_OPTION, '' ),
			);
		}

		return $state;
	}

	/**
	 * Resuelve el estado efectivo del directo combinando control manual, override y detección automática.
	 *
	 * Reglas de prioridad:
	 * 1. Si el usuario activó el interruptor manual ("¡Estamos en vivo ahora!"), se usa la configuración manual.
	 * 2. Si "manual_override" está activo (el usuario forzó manualmente el estado), la API nunca sobrescribe.
	 * 3. Si "yt_auto_detect" está habilitado y la API detectó un directo activo, el sitio pasa automáticamente a EN VIVO.
	 * 4. En cualquier otro caso, el estado es Offline.
	 *
	 * @return array<string, mixed>
	 */
	public function get_effective_live_state(): array {
		$settings = Activator::get_settings();

		$manual_live     = ! empty( $settings['is_live'] );
		$manual_override = ! empty( $settings['manual_override'] );
		$auto_detect     = ! empty( $settings['yt_auto_detect'] );

		if ( $manual_live ) {
			$platform   = in_array( $settings['platform'], array( 'youtube', 'facebook', 'tiktok' ), true )
				? (string) $settings['platform']
				: 'youtube';
			$stream_url = (string) ( $settings['stream_url'] ?? '' );
			$video_id   = 'youtube' === $platform
				? ( ! empty( $settings['youtube_video_id'] ) ? (string) $settings['youtube_video_id'] : self::extract_video_id( $stream_url ) )
				: '';

			return array(
				'is_live'     => true,
				'source'      => 'manual',
				'platform'    => $platform,
				'stream_url'  => $stream_url,
				'video_id'    => $video_id,
				'title'       => (string) ( $settings['stream_title'] ?? '' ),
				'description' => (string) ( $settings['stream_description'] ?? '' ),
				'cta_text'    => (string) ( $settings['cta_text'] ?? '' ),
			);
		}

		if ( $auto_detect && ! $manual_override ) {
			$yt_state = $this->get_cached_state();
			if ( ! empty( $yt_state['is_live'] ) && ! empty( $yt_state['video_id'] ) ) {
				return array(
					'is_live'     => true,
					'source'      => 'youtube_api',
					'platform'    => 'youtube',
					'stream_url'  => (string) ( $yt_state['url'] ?? ( 'https://www.youtube.com/watch?v=' . $yt_state['video_id'] ) ),
					'video_id'    => (string) $yt_state['video_id'],
					'title'       => ! empty( $yt_state['title'] )
						? (string) $yt_state['title']
						: (string) ( $settings['stream_title'] ?? __( '¡Estamos en vivo en YouTube!', 'socialstreamwp' ) ),
					'description' => ! empty( $yt_state['description'] )
						? (string) $yt_state['description']
						: (string) ( $settings['stream_description'] ?? '' ),
					'cta_text'    => (string) ( $settings['cta_text'] ?? __( 'Ver transmisión en vivo', 'socialstreamwp' ) ),
				);
			}
		}

		return array(
			'is_live'     => false,
			'source'      => 'offline',
			'platform'    => (string) ( $settings['platform'] ?? 'youtube' ),
			'stream_url'  => (string) ( $settings['stream_url'] ?? '' ),
			'video_id'    => '',
			'title'       => (string) ( $settings['stream_title'] ?? '' ),
			'description' => (string) ( $settings['stream_description'] ?? '' ),
			'cta_text'    => (string) ( $settings['cta_text'] ?? '' ),
		);
	}

	/**
	 * Limpia la caché del transient de YouTube.
	 *
	 * @return void
	 */
	public function clear_cache(): void {
		delete_transient( self::CACHE_KEY );
		delete_transient( 'sswp_yt_api_error' );
	}
}
