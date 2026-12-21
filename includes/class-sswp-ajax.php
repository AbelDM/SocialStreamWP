<?php
/**
 * Endpoints AJAX de administración y ruta REST pública ligera para refrescar estado.
 *
 * @package SocialStreamWP
 */

declare(strict_types=1);

namespace SocialStreamWP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Clase Ajax.
 */
final class Ajax {

	/**
	 * Instancia de Api_Youtube.
	 *
	 * @var Api_Youtube|null
	 */
	private ?Api_Youtube $api_youtube;

	/**
	 * Instancia de Updater.
	 *
	 * @var Updater|null
	 */
	private ?Updater $updater;

	/**
	 * Constructor.
	 *
	 * @param object|null $api_youtube Instancia de Api_Youtube.
	 * @param object|null $updater     Instancia de Updater.
	 */
	public function __construct( ?object $api_youtube = null, ?object $updater = null ) {
		$this->api_youtube = $api_youtube instanceof Api_Youtube ? $api_youtube : new Api_Youtube();
		$this->updater     = $updater instanceof Updater ? $updater : new Updater();
	}

	/**
	 * Registra los hooks AJAX y REST API.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'wp_ajax_sswp_toggle_live', array( $this, 'handle_toggle_live' ) );
		add_action( 'wp_ajax_sswp_test_youtube', array( $this, 'handle_test_youtube' ) );
		add_action( 'wp_ajax_sswp_check_updates', array( $this, 'handle_check_updates' ) );
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
	}

	/**
	 * Registra la ruta REST pública ligera para polling desde el frontend.
	 *
	 * @return void
	 */
	public function register_rest_routes(): void {
		register_rest_route(
			'socialstreamwp/v1',
			'/status',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'rest_get_status' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Devuelve el estado público actual del directo para polling ligero en frontend.
	 * Nunca expone credenciales, API Keys ni información sensible.
	 *
	 * @return \WP_REST_Response
	 */
	public function rest_get_status(): \WP_REST_Response {
		$settings  = Activator::get_settings();
		$state     = $this->api_youtube->get_effective_live_state();
		$scheduler = new Scheduler();
		$countdown = $scheduler->get_countdown_data();

		$floating_url = ! empty( $settings['floating_bar_url'] )
			? esc_url_raw( (string) $settings['floating_bar_url'] )
			: esc_url_raw( (string) ( $state['stream_url'] ?? '' ) );

		$payload = array(
			'is_live'              => ! empty( $state['is_live'] ),
			'source'               => (string) ( $state['source'] ?? 'offline' ),
			'platform'             => (string) ( $state['platform'] ?? 'youtube' ),
			'title'                => (string) ( $state['title'] ?? '' ),
			'cta_text'             => (string) ( $state['cta_text'] ?? '' ),
			'floating_bar_enabled' => ! empty( $settings['floating_bar_enabled'] ),
			'floating_target_url'  => $floating_url,
			'has_upcoming'         => ! empty( $countdown['has_upcoming'] ),
			'target_timestamp'     => (int) ( $countdown['target_timestamp'] ?? 0 ),
			'server_timestamp'     => time(),
		);

		$response = new \WP_REST_Response( $payload, 200 );
		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0' );

		return $response;
	}

	/**
	 * Verifica nonce y permisos de administrador para endpoints AJAX privados.
	 *
	 * @return void
	 */
	private function verify_admin_request(): void {
		check_ajax_referer( 'sswp_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'No tienes permisos suficientes para realizar esta acción.', 'socialstreamwp' ),
				),
				403
			);
		}
	}

	/**
	 * Activa o desactiva rápidamente el estado "En Vivo" sin borrar la URL guardada.
	 *
	 * @return void
	 */
	public function handle_toggle_live(): void {
		$this->verify_admin_request();

		$is_live  = isset( $_POST['is_live'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['is_live'] ) );
		$settings = Activator::get_settings();

		$settings['is_live'] = $is_live;
		update_option( SSWP_OPTION_NAME, $settings, false );

		wp_send_json_success(
			array(
				'is_live' => $is_live,
				'message' => $is_live
					? __( 'Estado actualizado: ¡Ahora estás EN VIVO!', 'socialstreamwp' )
					: __( 'Estado actualizado: Transmisión marcada como OFFLINE (tu URL sigue guardada).', 'socialstreamwp' ),
			)
		);
	}

	/**
	 * Prueba la conexión con YouTube Data API v3 y comprueba inmediatamente si el canal está en vivo.
	 *
	 * @return void
	 */
	public function handle_test_youtube(): void {
		$this->verify_admin_request();

		$input_api_key    = isset( $_POST['api_key'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['api_key'] ) ) ) : '';
		$input_channel_id = isset( $_POST['channel_id'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['channel_id'] ) ) ) : '';

		$result = $this->api_youtube->check_live_status(
			true,
			'' !== $input_api_key ? $input_api_key : null,
			'' !== $input_channel_id ? $input_channel_id : null
		);

		if ( ! empty( $result['success'] ) ) {
			wp_send_json_success(
				array(
					'is_live'    => ! empty( $result['is_live'] ),
					'video_id'   => (string) ( $result['video_id'] ?? '' ),
					'title'      => (string) ( $result['title'] ?? '' ),
					'url'        => (string) ( $result['url'] ?? '' ),
					'checked_at' => (string) ( $result['checked_at'] ?? '' ),
					'message'    => (string) ( $result['message'] ?? '' ),
				)
			);
		}

		wp_send_json_error(
			array(
				'message' => (string) ( $result['message'] ?? __( 'Error desconocido al conectar con YouTube.', 'socialstreamwp' ) ),
			)
		);
	}

	/**
	 * Consulta el manifiesto info.json en GitHub de forma inmediata para comprobar actualizaciones.
	 *
	 * @return void
	 */
	public function handle_check_updates(): void {
		$this->verify_admin_request();

		$status = $this->updater->get_update_status( true );

		if ( ! empty( $status['error'] ) ) {
			wp_send_json_error(
				array(
					'message' => (string) $status['error'],
					'status'  => $status,
				)
			);
		}

		$message = ! empty( $status['update_available'] )
			? sprintf(
				/* translators: %s: Nueva versión disponible */
				__( '¡Nueva versión disponible: v%s! Puedes actualizar desde la sección Plugins de WordPress.', 'socialstreamwp' ),
				(string) $status['remote_version']
			)
			: sprintf(
				/* translators: %s: Versión actual */
				__( 'Tienes la última versión instalada (v%s).', 'socialstreamwp' ),
				(string) $status['current_version']
			);

		wp_send_json_success(
			array(
				'message' => $message,
				'status'  => $status,
			)
		);
	}
}
