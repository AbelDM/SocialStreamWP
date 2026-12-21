<?php
/**
 * Auto-actualizador nativo y ligero desde GitHub para SocialStreamWP.
 *
 * Consulta el manifiesto info.json en el repositorio público:
 * https://github.com/AbelDM/wp-plugins-updates (carpeta socialstreamwp/info.json).
 *
 * @package SocialStreamWP
 */

declare(strict_types=1);

namespace SocialStreamWP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Clase Updater.
 */
final class Updater {

	/**
	 * Clave del transient para cachear la respuesta remota.
	 */
	private const CACHE_KEY = 'sswp_update_check';

	/**
	 * Duración de la caché de actualizaciones (12 horas).
	 */
	private const CACHE_TTL = 12 * HOUR_IN_SECONDS;

	/**
	 * Slug del plugin.
	 *
	 * @var string
	 */
	private string $plugin_slug;

	/**
	 * Basename del plugin (socialstreamwp/socialstreamwp.php).
	 *
	 * @var string
	 */
	private string $plugin_basename;

	/**
	 * Versión instalada actualmente.
	 *
	 * @var string
	 */
	private string $version;

	/**
	 * URL remota del archivo info.json.
	 *
	 * @var string
	 */
	private string $info_url;

	/**
	 * Último error de red o parseo registrado durante la verificación.
	 *
	 * @var string
	 */
	private string $last_error = '';

	/**
	 * Constructor.
	 *
	 * @param string|null $info_url URL personalizada opcional para info.json.
	 */
	public function __construct( ?string $info_url = null ) {
		$this->plugin_slug     = 'socialstreamwp';
		$this->plugin_basename = SSWP_PLUGIN_BASENAME;
		$this->version         = SSWP_VERSION;
		$this->info_url        = $info_url ?? SSWP_UPDATE_INFO_URL;
	}

	/**
	 * Registra los filtros y acciones nativos de actualización de WordPress.
	 *
	 * @return void
	 */
	public function init(): void {
		add_filter( 'plugins_api', array( $this, 'filter_plugins_api' ), 20, 3 );
		add_filter( 'pre_set_site_transient_update_plugins', array( $this, 'filter_update_plugins' ) );
		add_filter( 'upgrader_post_install', array( $this, 'after_install' ), 10, 3 );
		add_action( 'upgrader_process_complete', array( $this, 'purge_cache_on_upgrade' ), 10, 2 );
	}

	/**
	 * Obtiene y cachea el manifiesto info.json remoto.
	 *
	 * @param bool $force_refresh Si es true, omite el transient y consulta GitHub directamente.
	 * @return object|null
	 */
	public function get_remote_info( bool $force_refresh = false ): ?object {
		$this->last_error = '';

		if ( ! $force_refresh ) {
			$cached = get_transient( self::CACHE_KEY );
			if ( is_object( $cached ) && ! empty( $cached->version ) ) {
				return $cached;
			}
			if ( 'error' === $cached ) {
				return null;
			}
		}

		$response = wp_remote_get(
			$this->info_url,
			array(
				'timeout' => 10,
				'headers' => array(
					'Accept'     => 'application/json',
					'User-Agent' => 'SocialStreamWP/' . $this->version . '; ' . home_url( '/' ),
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			$this->last_error = $response->get_error_message();
			set_transient( self::CACHE_KEY, 'error', HOUR_IN_SECONDS );
			return null;
		}

		$status_code = (int) wp_remote_retrieve_response_code( $response );
		$body        = wp_remote_retrieve_body( $response );

		if ( 200 !== $status_code || empty( $body ) ) {
			$this->last_error = sprintf(
				/* translators: %d: Código HTTP */
				__( 'No se pudo leer el manifiesto de actualizaciones (HTTP %d).', 'socialstreamwp' ),
				$status_code
			);
			set_transient( self::CACHE_KEY, 'error', HOUR_IN_SECONDS );
			return null;
		}

		$data = json_decode( $body );

		if ( ! is_object( $data ) || empty( $data->version ) || empty( $data->download_url ) ) {
			$this->last_error = __( 'El archivo info.json remoto tiene un formato inválido o incompleto.', 'socialstreamwp' );
			set_transient( self::CACHE_KEY, 'error', HOUR_IN_SECONDS );
			return null;
		}

		set_transient( self::CACHE_KEY, $data, self::CACHE_TTL );

		return $data;
	}

	/**
	 * Proporciona los detalles del plugin para el modal "Ver detalles de la versión" en wp-admin.
	 *
	 * @param false|object|array<string, mixed> $result Resultado actual del filtro.
	 * @param string                            $action Acción solicitada.
	 * @param object                            $args   Argumentos de la solicitud.
	 * @return false|object|array<string, mixed>
	 */
	public function filter_plugins_api( false|object|array $result, string $action, object $args ): false|object|array {
		if ( 'plugin_information' !== $action ) {
			return $result;
		}

		if ( empty( $args->slug ) || $this->plugin_slug !== $args->slug ) {
			return $result;
		}

		$remote = $this->get_remote_info();
		if ( null === $remote ) {
			return $result;
		}

		$info                = new \stdClass();
		$info->name          = isset( $remote->name ) ? sanitize_text_field( (string) $remote->name ) : 'SocialStreamWP';
		$info->slug          = $this->plugin_slug;
		$info->version       = sanitize_text_field( (string) $remote->version );
		$info->author        = isset( $remote->author ) ? wp_kses_post( (string) $remote->author ) : 'Abel Daza (WhatsApp: +51 994447715)';
		$info->author_profile = isset( $remote->author_profile ) ? esc_url_raw( (string) $remote->author_profile ) : 'https://github.com/AbelDM';
		$info->homepage      = isset( $remote->homepage ) ? esc_url_raw( (string) $remote->homepage ) : 'https://github.com/AbelDM/SocialStreamWP';
		$info->requires      = isset( $remote->requires ) ? sanitize_text_field( (string) $remote->requires ) : SSWP_MIN_WP;
		$info->tested        = isset( $remote->tested ) ? sanitize_text_field( (string) $remote->tested ) : '';
		$info->requires_php  = isset( $remote->requires_php ) ? sanitize_text_field( (string) $remote->requires_php ) : SSWP_MIN_PHP;
		$info->last_updated  = isset( $remote->last_updated ) ? sanitize_text_field( (string) $remote->last_updated ) : '';
		$info->download_link = esc_url_raw( (string) $remote->download_url );
		$info->trunk         = esc_url_raw( (string) $remote->download_url );

		$sections = array();
		if ( isset( $remote->sections ) && is_object( $remote->sections ) ) {
			if ( ! empty( $remote->sections->description ) ) {
				$sections['description'] = wp_kses_post( (string) $remote->sections->description );
			}
			if ( ! empty( $remote->sections->installation ) ) {
				$sections['installation'] = wp_kses_post( (string) $remote->sections->installation );
			}
			if ( ! empty( $remote->sections->changelog ) ) {
				$sections['changelog'] = wp_kses_post( (string) $remote->sections->changelog );
			}
		}

		$info->sections = $sections;

		if ( isset( $remote->banners ) && is_object( $remote->banners ) ) {
			$info->banners = array(
				'low'  => ! empty( $remote->banners->low ) ? esc_url_raw( (string) $remote->banners->low ) : '',
				'high' => ! empty( $remote->banners->high ) ? esc_url_raw( (string) $remote->banners->high ) : '',
			);
		}

		return $info;
	}

	/**
	 * Inyecta la actualización disponible en el transient nativo de WordPress.
	 *
	 * @param object $transient Objeto del transient update_plugins.
	 * @return object
	 */
	public function filter_update_plugins( object $transient ): object {
		if ( empty( $transient->checked ) ) {
			return $transient;
		}

		$remote = $this->get_remote_info();
		if ( null === $remote ) {
			return $transient;
		}

		$remote_version = sanitize_text_field( (string) $remote->version );
		$requires_wp    = isset( $remote->requires ) ? sanitize_text_field( (string) $remote->requires ) : SSWP_MIN_WP;
		$requires_php   = isset( $remote->requires_php ) ? sanitize_text_field( (string) $remote->requires_php ) : SSWP_MIN_PHP;

		$item               = new \stdClass();
		$item->id           = $this->plugin_basename;
		$item->slug         = $this->plugin_slug;
		$item->plugin       = $this->plugin_basename;
		$item->new_version  = $remote_version;
		$item->url          = isset( $remote->homepage ) ? esc_url_raw( (string) $remote->homepage ) : 'https://github.com/AbelDM/SocialStreamWP';
		$item->package      = esc_url_raw( (string) $remote->download_url );
		$item->tested       = isset( $remote->tested ) ? sanitize_text_field( (string) $remote->tested ) : '';
		$item->requires     = $requires_wp;
		$item->requires_php = $requires_php;

		global $wp_version;
		$wp_compatible  = isset( $wp_version ) ? version_compare( (string) $wp_version, $requires_wp, '>=' ) : true;
		$php_compatible = version_compare( PHP_VERSION, $requires_php, '>=' );

		if ( version_compare( $this->version, $remote_version, '<' ) && $wp_compatible && $php_compatible ) {
			$transient->response[ $this->plugin_basename ] = $item;
			if ( isset( $transient->no_update[ $this->plugin_basename ] ) ) {
				unset( $transient->no_update[ $this->plugin_basename ] );
			}
		} else {
			$transient->no_update[ $this->plugin_basename ] = $item;
		}

		return $transient;
	}

	/**
	 * Garantiza que la carpeta instalada conserve el slug exacto "socialstreamwp" tras actualizar.
	 *
	 * @param bool                 $response   Resultado de la instalación.
	 * @param array<string, mixed> $hook_extra Metadatos de la actualización.
	 * @param array<string, mixed> $result     Información de rutas instaladas.
	 * @return array<string, mixed>|bool
	 */
	public function after_install( bool $response, array $hook_extra, array $result ): array|bool {
		if ( empty( $hook_extra['plugin'] ) || $this->plugin_basename !== $hook_extra['plugin'] ) {
			return $response;
		}

		global $wp_filesystem;

		if ( ! $wp_filesystem ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			WP_Filesystem();
		}

		if ( ! $wp_filesystem || empty( $result['destination'] ) ) {
			return $result;
		}

		$was_active  = is_plugin_active( $this->plugin_basename );
		$proper_dest = trailingslashit( WP_PLUGIN_DIR ) . $this->plugin_slug;

		if ( untrailingslashit( (string) $result['destination'] ) !== untrailingslashit( $proper_dest ) ) {
			$wp_filesystem->move( $result['destination'], $proper_dest, true );
			$result['destination']      = $proper_dest;
			$result['destination_name'] = $this->plugin_slug;
		}

		if ( $was_active ) {
			activate_plugin( $this->plugin_basename );
		}

		return $result;
	}

	/**
	 * Limpia la caché del actualizador al completar una actualización de plugins.
	 *
	 * @param \WP_Upgrader         $upgrader Instancia del actualizador.
	 * @param array<string, mixed> $options  Opciones del proceso de actualización.
	 * @return void
	 */
	public function purge_cache_on_upgrade( \WP_Upgrader $upgrader, array $options ): void {
		if (
			isset( $options['action'], $options['type'] )
			&& 'update' === $options['action']
			&& 'plugin' === $options['type']
		) {
			$this->clear_cache();
		}
	}

	/**
	 * Elimina el transient de caché de actualizaciones.
	 *
	 * @return void
	 */
	public function clear_cache(): void {
		delete_transient( self::CACHE_KEY );
	}

	/**
	 * Devuelve el estado resumido del actualizador para mostrar en la pestaña "Actualizaciones y Shortcodes".
	 *
	 * @param bool $force_refresh Si es true, fuerza una consulta fresca a GitHub.
	 * @return array<string, mixed>
	 */
	public function get_update_status( bool $force_refresh = false ): array {
		$remote = $this->get_remote_info( $force_refresh );

		if ( null === $remote ) {
			return array(
				'current_version'  => $this->version,
				'remote_version'   => null,
				'update_available' => false,
				'info_url'         => $this->info_url,
				'download_url'     => '',
				'last_updated'     => '',
				'error'            => '' !== $this->last_error
					? $this->last_error
					: __( 'No se pudo verificar actualizaciones en GitHub en este momento.', 'socialstreamwp' ),
			);
		}

		$remote_version   = sanitize_text_field( (string) $remote->version );
		$update_available = version_compare( $this->version, $remote_version, '<' );

		return array(
			'current_version'  => $this->version,
			'remote_version'   => $remote_version,
			'update_available' => $update_available,
			'info_url'         => $this->info_url,
			'download_url'     => esc_url_raw( (string) $remote->download_url ),
			'last_updated'     => isset( $remote->last_updated ) ? sanitize_text_field( (string) $remote->last_updated ) : '',
			'error'            => '',
		);
	}
}
