<?php
/**
 * Panel de administración moderno, modular y responsivo de SocialStreamWP.
 *
 * @package SocialStreamWP
 */

declare(strict_types=1);

namespace SocialStreamWP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Clase Admin.
 */
final class Admin {

	/**
	 * Hook suffix de la página del plugin para carga condicional de assets.
	 *
	 * @var string
	 */
	private string $page_hook = '';

	/**
	 * Instancia de Api_Youtube.
	 *
	 * @var Api_Youtube
	 */
	private Api_Youtube $api_youtube;

	/**
	 * Instancia de Updater.
	 *
	 * @var Updater
	 */
	private Updater $updater;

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
	 * Registra los hooks de administración.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	/**
	 * Registra el menú principal "En Vivo" en el escritorio de WordPress.
	 *
	 * @return void
	 */
	public function register_menu(): void {
		$this->page_hook = (string) add_menu_page(
			__( 'En Vivo - SocialStreamWP', 'socialstreamwp' ),
			__( 'En Vivo', 'socialstreamwp' ),
			'manage_options',
			'socialstreamwp',
			array( $this, 'render_page' ),
			'dashicons-video-alt3',
			58
		);
	}

	/**
	 * Registra el grupo de opciones y su callback estricto de sanitización.
	 *
	 * @return void
	 */
	public function register_settings(): void {
		register_setting(
			'sswp_settings_group',
			SSWP_OPTION_NAME,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_settings' ),
				'default'           => Activator::get_default_settings(),
			)
		);
	}

	/**
	 * Encola los estilos y scripts únicamente en la página de SocialStreamWP.
	 *
	 * @param string $hook_suffix Identificador de la pantalla actual.
	 * @return void
	 */
	public function enqueue_assets( string $hook_suffix ): void {
		if ( '' === $this->page_hook || $hook_suffix !== $this->page_hook ) {
			return;
		}

		wp_enqueue_style(
			'sswp-admin',
			SSWP_PLUGIN_URL . 'assets/css/sswp-admin.css',
			array(),
			SSWP_VERSION
		);

		wp_enqueue_script(
			'sswp-admin',
			SSWP_PLUGIN_URL . 'assets/js/sswp-admin.js',
			array(),
			SSWP_VERSION,
			true
		);

		wp_localize_script(
			'sswp-admin',
			'sswpAdmin',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'sswp_admin_nonce' ),
				'i18n'    => array(
					'testing'       => __( 'Conectando con YouTube Data API v3…', 'socialstreamwp' ),
					'checking'      => __( 'Consultando GitHub…', 'socialstreamwp' ),
					'copied'        => __( '¡Copiado!', 'socialstreamwp' ),
					'copy'          => __( 'Copiar', 'socialstreamwp' ),
					'saving'        => __( 'Actualizando estado…', 'socialstreamwp' ),
					'liveBadge'     => __( 'EN VIVO', 'socialstreamwp' ),
					'offlineBadge'  => __( 'OFFLINE', 'socialstreamwp' ),
					'ytIdDetected'  => __( 'ID de YouTube detectado:', 'socialstreamwp' ),
					'ytIdInvalid'   => __( 'No se detectó un ID válido de YouTube en esta URL.', 'socialstreamwp' ),
					'networkError'  => __( 'Error de red al comunicarse con el servidor.', 'socialstreamwp' ),
				),
			)
		);
	}

	/**
	 * Valida y sanitiza todos los ajustes guardados desde el formulario de administración.
	 *
	 * @param mixed $input Datos enviados por POST.
	 * @return array<string, mixed>
	 */
	public function sanitize_settings( mixed $input ): array {
		$defaults = Activator::get_default_settings();
		$existing = Activator::get_settings();

		if ( ! is_array( $input ) ) {
			return $existing;
		}

		$platform = isset( $input['platform'] ) ? sanitize_key( (string) $input['platform'] ) : 'youtube';
		if ( ! in_array( $platform, array( 'youtube', 'facebook', 'tiktok' ), true ) ) {
			$platform = 'youtube';
		}

		$stream_url = isset( $input['stream_url'] ) ? esc_url_raw( trim( (string) $input['stream_url'] ) ) : '';
		$yt_vid_id  = 'youtube' === $platform ? Api_Youtube::extract_video_id( $stream_url ) : '';

		// Gestión segura de la API Key cifrada: mantener la existente si no se escribe una nueva.
		$encrypted_key = (string) ( $existing['yt_api_key_encrypted'] ?? '' );
		$clear_api_key = ! empty( $input['yt_clear_api_key'] );
		$new_plain_key = isset( $input['yt_api_key_new'] ) ? trim( sanitize_text_field( (string) $input['yt_api_key_new'] ) ) : '';

		if ( $clear_api_key ) {
			$encrypted_key = '';
		} elseif ( '' !== $new_plain_key ) {
			$encrypted_key = Api_Youtube::encrypt_api_key( $new_plain_key );
		}

		$interval = isset( $input['yt_check_interval'] ) ? absint( $input['yt_check_interval'] ) : 10;
		if ( ! in_array( $interval, array( 5, 10, 15 ), true ) ) {
			$interval = 10;
		}

		$bar_position = isset( $input['bar_position'] ) ? sanitize_key( (string) $input['bar_position'] ) : 'top';
		if ( ! in_array( $bar_position, array( 'top', 'bottom' ), true ) ) {
			$bar_position = 'top';
		}

		$theme_mode = isset( $input['theme_mode'] ) ? sanitize_key( (string) $input['theme_mode'] ) : 'dark';
		if ( ! in_array( $theme_mode, array( 'dark', 'light' ), true ) ) {
			$theme_mode = 'dark';
		}

		$sanitized = array(
			// Pestaña 1.
			'is_live'                => ! empty( $input['is_live'] ),
			'manual_override'        => ! empty( $input['manual_override'] ),
			'platform'               => $platform,
			'stream_url'             => $stream_url,
			'youtube_video_id'       => $yt_vid_id,
			'stream_title'           => isset( $input['stream_title'] ) ? sanitize_text_field( (string) $input['stream_title'] ) : $defaults['stream_title'],
			'stream_description'     => isset( $input['stream_description'] ) ? sanitize_textarea_field( (string) $input['stream_description'] ) : '',
			'cta_text'               => isset( $input['cta_text'] ) && '' !== trim( (string) $input['cta_text'] )
				? sanitize_text_field( (string) $input['cta_text'] )
				: $defaults['cta_text'],
			'floating_bar_enabled'   => ! empty( $input['floating_bar_enabled'] ),
			'floating_bar_url'       => isset( $input['floating_bar_url'] ) ? esc_url_raw( trim( (string) $input['floating_bar_url'] ) ) : '',
			'youtube_nocookie'       => ! empty( $input['youtube_nocookie'] ),
			'youtube_show_chat'      => ! empty( $input['youtube_show_chat'] ),
			'next_stream_datetime'   => isset( $input['next_stream_datetime'] )
				? Scheduler::sanitize_datetime_local( (string) $input['next_stream_datetime'] )
				: '',
			'next_stream_title'      => isset( $input['next_stream_title'] ) ? sanitize_text_field( (string) $input['next_stream_title'] ) : $defaults['next_stream_title'],
			'show_countdown_offline' => ! empty( $input['show_countdown_offline'] ),

			// Pestaña 2.
			'yt_auto_detect'         => ! empty( $input['yt_auto_detect'] ),
			'yt_api_key_encrypted'   => $encrypted_key,
			'yt_channel_id'          => isset( $input['yt_channel_id'] ) ? sanitize_text_field( trim( (string) $input['yt_channel_id'] ) ) : '',
			'yt_check_interval'      => $interval,

			// Pestaña 3.
			'bar_bg_color'           => sanitize_hex_color( (string) ( $input['bar_bg_color'] ?? '' ) ) ?: $defaults['bar_bg_color'],
			'bar_text_color'         => sanitize_hex_color( (string) ( $input['bar_text_color'] ?? '' ) ) ?: $defaults['bar_text_color'],
			'badge_color'            => sanitize_hex_color( (string) ( $input['badge_color'] ?? '' ) ) ?: $defaults['badge_color'],
			'button_color'           => sanitize_hex_color( (string) ( $input['button_color'] ?? '' ) ) ?: $defaults['button_color'],
			'bar_position'           => $bar_position,
			'offline_message'        => isset( $input['offline_message'] ) ? sanitize_textarea_field( (string) $input['offline_message'] ) : $defaults['offline_message'],
			'theme_mode'             => $theme_mode,
		);

		// Sincroniza WP-Cron según el estado de detección automática e intervalo.
		if ( $sanitized['yt_auto_detect'] ) {
			Activator::schedule_cron( $interval );
		} else {
			Activator::clear_cron();
		}

		// Limpia la caché de YouTube si cambió el canal o la clave.
		if (
			$sanitized['yt_channel_id'] !== ( $existing['yt_channel_id'] ?? '' )
			|| '' !== $new_plain_key
			|| $clear_api_key
		) {
			$this->api_youtube->clear_cache();
		}

		return $sanitized;
	}

	/**
	 * Renderiza la página completa de administración con 4 pestañas responsivas.
	 *
	 * @return void
	 */
	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$settings        = Activator::get_settings();
		$effective_state = $this->api_youtube->get_effective_live_state();
		$has_api_key     = $this->api_youtube->has_api_key();
		$masked_key      = $this->api_youtube->get_masked_api_key();
		$yt_cached       = $this->api_youtube->get_cached_state();
		$next_cron_ts    = wp_next_scheduled( SSWP_CRON_HOOK );
		$update_status   = $this->updater->get_update_status( false );
		$timezone_label  = wp_timezone_string();
		?>
		<div class="wrap sswp-admin-wrap">
			<header class="sswp-admin-header">
				<div class="sswp-brand">
					<span class="sswp-brand-icon dashicons dashicons-video-alt3" aria-hidden="true"></span>
					<div>
						<h1 class="sswp-brand-title">
							<?php esc_html_e( 'SocialStreamWP', 'socialstreamwp' ); ?>
							<span class="sswp-version-pill">v<?php echo esc_html( SSWP_VERSION ); ?></span>
						</h1>
						<p class="sswp-brand-subtitle">
							<?php esc_html_e( 'Control centralizado para YouTube Live, Facebook Live y TikTok Live.', 'socialstreamwp' ); ?>
						</p>
					</div>
				</div>

				<div class="sswp-header-status <?php echo ! empty( $effective_state['is_live'] ) ? 'is-live' : 'is-offline'; ?>" id="sswp-header-status-pill">
					<span class="sswp-status-dot" aria-hidden="true"></span>
					<span class="sswp-status-text">
						<?php echo ! empty( $effective_state['is_live'] ) ? esc_html__( 'EN VIVO', 'socialstreamwp' ) : esc_html__( 'OFFLINE', 'socialstreamwp' ); ?>
					</span>
				</div>
			</header>

			<?php settings_errors(); ?>

			<nav class="sswp-tabs-nav" role="tablist" aria-label="<?php esc_attr_e( 'Secciones de configuración de SocialStreamWP', 'socialstreamwp' ); ?>">
				<button type="button" class="sswp-tab-btn is-active" role="tab" aria-selected="true" aria-controls="sswp-tab-live" id="sswp-btn-live" data-tab="live">
					<span class="dashicons dashicons-controls-play" aria-hidden="true"></span>
					<span><?php esc_html_e( 'Control de Directo', 'socialstreamwp' ); ?></span>
				</button>
				<button type="button" class="sswp-tab-btn" role="tab" aria-selected="false" aria-controls="sswp-tab-youtube" id="sswp-btn-youtube" data-tab="youtube">
					<span class="dashicons dashicons-update" aria-hidden="true"></span>
					<span><?php esc_html_e( 'Automatización (YouTube API)', 'socialstreamwp' ); ?></span>
				</button>
				<button type="button" class="sswp-tab-btn" role="tab" aria-selected="false" aria-controls="sswp-tab-appearance" id="sswp-btn-appearance" data-tab="appearance">
					<span class="dashicons dashicons-admin-appearance" aria-hidden="true"></span>
					<span><?php esc_html_e( 'Apariencia y Textos', 'socialstreamwp' ); ?></span>
				</button>
				<button type="button" class="sswp-tab-btn" role="tab" aria-selected="false" aria-controls="sswp-tab-updates" id="sswp-btn-updates" data-tab="updates">
					<span class="dashicons dashicons-shortcode" aria-hidden="true"></span>
					<span><?php esc_html_e( 'Actualizaciones y Shortcodes', 'socialstreamwp' ); ?></span>
				</button>
			</nav>

			<form method="post" action="options.php" class="sswp-admin-form" id="sswp-settings-form">
				<?php settings_fields( 'sswp_settings_group' ); ?>

				<!-- PESTAÑA 1: CONTROL DE DIRECTO -->
				<section class="sswp-tab-panel is-active" id="sswp-tab-live" role="tabpanel" aria-labelledby="sswp-btn-live">
					<div class="sswp-card sswp-live-hero-card">
						<div class="sswp-live-hero-info">
							<h2><?php esc_html_e( '¡Estamos en vivo ahora!', 'socialstreamwp' ); ?></h2>
							<p><?php esc_html_e( 'Activa o apaga la transmisión con un solo clic. Tu URL y configuración permanecen guardadas para el próximo directo.', 'socialstreamwp' ); ?></p>
							<div id="sswp-quick-toggle-feedback" class="sswp-inline-feedback" aria-live="polite"></div>
						</div>
						<label class="sswp-switch sswp-switch-lg" for="sswp-is-live">
							<input
								type="checkbox"
								id="sswp-is-live"
								name="<?php echo esc_attr( SSWP_OPTION_NAME ); ?>[is_live]"
								value="1"
								<?php checked( ! empty( $settings['is_live'] ) ); ?>
							/>
							<span class="sswp-switch-slider" aria-hidden="true"></span>
							<span class="screen-reader-text"><?php esc_html_e( 'Activar o desactivar estado en vivo', 'socialstreamwp' ); ?></span>
						</label>
					</div>

					<div class="sswp-card">
						<h3 class="sswp-card-title"><?php esc_html_e( 'Detalles de la transmisión', 'socialstreamwp' ); ?></h3>

						<div class="sswp-form-grid">
							<div class="sswp-field">
								<label for="sswp-platform"><?php esc_html_e( 'Plataforma de transmisión', 'socialstreamwp' ); ?></label>
								<select id="sswp-platform" name="<?php echo esc_attr( SSWP_OPTION_NAME ); ?>[platform]">
									<option value="youtube" <?php selected( $settings['platform'], 'youtube' ); ?>><?php esc_html_e( 'YouTube Live', 'socialstreamwp' ); ?></option>
									<option value="facebook" <?php selected( $settings['platform'], 'facebook' ); ?>><?php esc_html_e( 'Facebook Live', 'socialstreamwp' ); ?></option>
									<option value="tiktok" <?php selected( $settings['platform'], 'tiktok' ); ?>><?php esc_html_e( 'TikTok Live', 'socialstreamwp' ); ?></option>
								</select>
							</div>

							<div class="sswp-field">
								<label for="sswp-stream-url"><?php esc_html_e( 'URL del directo', 'socialstreamwp' ); ?></label>
								<input
									type="url"
									id="sswp-stream-url"
									name="<?php echo esc_attr( SSWP_OPTION_NAME ); ?>[stream_url]"
									value="<?php echo esc_attr( (string) $settings['stream_url'] ); ?>"
									placeholder="https://www.youtube.com/watch?v=... o https://youtu.be/..."
								/>
								<p class="sswp-field-help" id="sswp-url-preview-hint">
									<?php esc_html_e( 'Soporta enlaces watch?v=, youtu.be/ y /live/ en YouTube, videos en vivo de Facebook y perfiles/lives de TikTok.', 'socialstreamwp' ); ?>
								</p>
							</div>

							<div class="sswp-field sswp-field-full sswp-youtube-only" id="sswp-youtube-options-row">
								<div class="sswp-checkbox-group">
									<label class="sswp-checkbox-label">
										<input
											type="checkbox"
											name="<?php echo esc_attr( SSWP_OPTION_NAME ); ?>[youtube_nocookie]"
											value="1"
											<?php checked( ! empty( $settings['youtube_nocookie'] ) ); ?>
										/>
										<span><?php esc_html_e( 'Usar dominio de privacidad mejorada (youtube-nocookie.com)', 'socialstreamwp' ); ?></span>
									</label>
									<label class="sswp-checkbox-label">
										<input
											type="checkbox"
											name="<?php echo esc_attr( SSWP_OPTION_NAME ); ?>[youtube_show_chat]"
											value="1"
											<?php checked( ! empty( $settings['youtube_show_chat'] ) ); ?>
										/>
										<span><?php esc_html_e( 'Mostrar / enlazar el chat en vivo de YouTube junto al reproductor', 'socialstreamwp' ); ?></span>
									</label>
								</div>
							</div>

							<div class="sswp-field">
								<label for="sswp-stream-title"><?php esc_html_e( 'Título del directo', 'socialstreamwp' ); ?></label>
								<input
									type="text"
									id="sswp-stream-title"
									name="<?php echo esc_attr( SSWP_OPTION_NAME ); ?>[stream_title]"
									value="<?php echo esc_attr( (string) $settings['stream_title'] ); ?>"
									placeholder="<?php esc_attr_e( 'Ej: Programa especial en vivo', 'socialstreamwp' ); ?>"
								/>
							</div>

							<div class="sswp-field">
								<label for="sswp-cta-text"><?php esc_html_e( 'Texto del botón (Llamada a la acción)', 'socialstreamwp' ); ?></label>
								<input
									type="text"
									id="sswp-cta-text"
									name="<?php echo esc_attr( SSWP_OPTION_NAME ); ?>[cta_text]"
									value="<?php echo esc_attr( (string) $settings['cta_text'] ); ?>"
									placeholder="<?php esc_attr_e( 'Ver transmisión en vivo', 'socialstreamwp' ); ?>"
								/>
							</div>

							<div class="sswp-field sswp-field-full">
								<label for="sswp-stream-description"><?php esc_html_e( 'Descripción corta (opcional)', 'socialstreamwp' ); ?></label>
								<textarea
									id="sswp-stream-description"
									name="<?php echo esc_attr( SSWP_OPTION_NAME ); ?>[stream_description]"
									rows="2"
									placeholder="<?php esc_attr_e( 'Acompáñanos en directo y participa en los comentarios.', 'socialstreamwp' ); ?>"
								><?php echo esc_textarea( (string) $settings['stream_description'] ); ?></textarea>
							</div>

							<div class="sswp-field sswp-field-full">
								<label class="sswp-checkbox-label">
									<input
										type="checkbox"
										name="<?php echo esc_attr( SSWP_OPTION_NAME ); ?>[manual_override]"
										value="1"
										<?php checked( ! empty( $settings['manual_override'] ) ); ?>
									/>
									<span><?php esc_html_e( 'Override manual: ignorar la detección automática de YouTube API mientras esta opción esté marcada.', 'socialstreamwp' ); ?></span>
								</label>
							</div>
						</div>
					</div>

					<div class="sswp-card">
						<h3 class="sswp-card-title"><?php esc_html_e( 'Barra Flotante Global', 'socialstreamwp' ); ?></h3>
						<div class="sswp-form-grid">
							<div class="sswp-field sswp-field-full sswp-toggle-row">
								<div>
									<label for="sswp-floating-bar-enabled"><?php esc_html_e( 'Mostrar barra flotante cuando estés en vivo', 'socialstreamwp' ); ?></label>
									<p class="sswp-field-help"><?php esc_html_e( 'Aparece de forma fija arriba o abajo del sitio con botón discreto para cerrarla en la sesión.', 'socialstreamwp' ); ?></p>
								</div>
								<label class="sswp-switch" for="sswp-floating-bar-enabled">
									<input
										type="checkbox"
										id="sswp-floating-bar-enabled"
										name="<?php echo esc_attr( SSWP_OPTION_NAME ); ?>[floating_bar_enabled]"
										value="1"
										<?php checked( ! empty( $settings['floating_bar_enabled'] ) ); ?>
									/>
									<span class="sswp-switch-slider" aria-hidden="true"></span>
								</label>
							</div>

							<div class="sswp-field sswp-field-full">
								<label for="sswp-floating-bar-url"><?php esc_html_e( 'URL de destino de la barra flotante (opcional)', 'socialstreamwp' ); ?></label>
								<input
									type="url"
									id="sswp-floating-bar-url"
									name="<?php echo esc_attr( SSWP_OPTION_NAME ); ?>[floating_bar_url]"
									value="<?php echo esc_attr( (string) $settings['floating_bar_url'] ); ?>"
									placeholder="<?php echo esc_attr( home_url( '/en-vivo/' ) ); ?>"
								/>
								<p class="sswp-field-help">
									<?php esc_html_e( 'Si se deja vacío, enlazará directamente a la transmisión externa. Si completas una URL, llevará a la página de WordPress donde incrustaste [socialstreamwp].', 'socialstreamwp' ); ?>
								</p>
							</div>
						</div>
					</div>

					<div class="sswp-card">
						<h3 class="sswp-card-title"><?php esc_html_e( 'Cuenta regresiva / Próxima transmisión', 'socialstreamwp' ); ?></h3>
						<div class="sswp-form-grid">
							<div class="sswp-field">
								<label for="sswp-next-datetime"><?php esc_html_e( 'Fecha y hora del próximo directo', 'socialstreamwp' ); ?></label>
								<input
									type="datetime-local"
									id="sswp-next-datetime"
									name="<?php echo esc_attr( SSWP_OPTION_NAME ); ?>[next_stream_datetime]"
									value="<?php echo esc_attr( (string) $settings['next_stream_datetime'] ); ?>"
								/>
								<p class="sswp-field-help">
									<?php
									printf(
										/* translators: %s: Zona horaria de WordPress */
										esc_html__( 'Zona horaria activa de WordPress: %s', 'socialstreamwp' ),
										'<strong>' . esc_html( $timezone_label ) . '</strong>'
									);
									?>
								</p>
							</div>

							<div class="sswp-field">
								<label for="sswp-next-title"><?php esc_html_e( 'Título del próximo evento', 'socialstreamwp' ); ?></label>
								<input
									type="text"
									id="sswp-next-title"
									name="<?php echo esc_attr( SSWP_OPTION_NAME ); ?>[next_stream_title]"
									value="<?php echo esc_attr( (string) $settings['next_stream_title'] ); ?>"
									placeholder="<?php esc_attr_e( 'Próxima transmisión en vivo', 'socialstreamwp' ); ?>"
								/>
							</div>

							<div class="sswp-field sswp-field-full">
								<label class="sswp-checkbox-label">
									<input
										type="checkbox"
										name="<?php echo esc_attr( SSWP_OPTION_NAME ); ?>[show_countdown_offline]"
										value="1"
										<?php checked( ! empty( $settings['show_countdown_offline'] ) ); ?>
									/>
									<span><?php esc_html_e( 'Mostrar la cuenta regresiva automáticamente cuando el estado esté en Offline.', 'socialstreamwp' ); ?></span>
								</label>
							</div>
						</div>
					</div>
				</section>

				<!-- PESTAÑA 2: AUTOMATIZACIÓN (YOUTUBE DATA API V3) -->
				<section class="sswp-tab-panel" id="sswp-tab-youtube" role="tabpanel" aria-labelledby="sswp-btn-youtube" hidden>
					<div class="sswp-card">
						<h3 class="sswp-card-title"><?php esc_html_e( 'Detección automática vía YouTube Data API v3', 'socialstreamwp' ); ?></h3>
						<p class="sswp-card-desc">
							<?php esc_html_e( 'Consulta periódicamente tu canal de YouTube mediante WP-Cron y transients para activar el estado EN VIVO automáticamente cuando inicies un directo.', 'socialstreamwp' ); ?>
						</p>

						<div class="sswp-form-grid">
							<div class="sswp-field sswp-field-full sswp-toggle-row">
								<div>
									<label for="sswp-yt-auto-detect"><?php esc_html_e( 'Habilitar detección automática en YouTube', 'socialstreamwp' ); ?></label>
									<p class="sswp-field-help"><?php esc_html_e( 'Si detecta un directo activo en el canal, actualiza el estado sin intervención manual (salvo override manual).', 'socialstreamwp' ); ?></p>
								</div>
								<label class="sswp-switch" for="sswp-yt-auto-detect">
									<input
										type="checkbox"
										id="sswp-yt-auto-detect"
										name="<?php echo esc_attr( SSWP_OPTION_NAME ); ?>[yt_auto_detect]"
										value="1"
										<?php checked( ! empty( $settings['yt_auto_detect'] ) ); ?>
									/>
									<span class="sswp-switch-slider" aria-hidden="true"></span>
								</label>
							</div>

							<div class="sswp-field">
								<label for="sswp-yt-api-key"><?php esc_html_e( 'YouTube API Key', 'socialstreamwp' ); ?></label>
								<input
									type="password"
									id="sswp-yt-api-key"
									name="<?php echo esc_attr( SSWP_OPTION_NAME ); ?>[yt_api_key_new]"
									value=""
									autocomplete="new-password"
									placeholder="<?php echo $has_api_key ? esc_attr( $masked_key ) : esc_attr__( 'AIzaSy...', 'socialstreamwp' ); ?>"
								/>
								<p class="sswp-field-help">
									<?php
									if ( $has_api_key ) {
										esc_html_e( 'Clave almacenada y cifrada con OpenSSL (AES-256-CBC + HMAC). Déjalo vacío para conservarla o escribe una nueva para reemplazarla.', 'socialstreamwp' );
									} else {
										esc_html_e( 'Se guarda cifrada con OpenSSL usando AUTH_KEY y AUTH_SALT de WordPress. Nunca se expone al frontend.', 'socialstreamwp' );
									}
									?>
								</p>
								<?php if ( $has_api_key ) : ?>
									<label class="sswp-checkbox-label sswp-mt-8">
										<input type="checkbox" name="<?php echo esc_attr( SSWP_OPTION_NAME ); ?>[yt_clear_api_key]" value="1" />
										<span><?php esc_html_e( 'Eliminar API Key guardada al guardar cambios', 'socialstreamwp' ); ?></span>
									</label>
								<?php endif; ?>
							</div>

							<div class="sswp-field">
								<label for="sswp-yt-channel-id"><?php esc_html_e( 'Channel ID de YouTube', 'socialstreamwp' ); ?></label>
								<input
									type="text"
									id="sswp-yt-channel-id"
									name="<?php echo esc_attr( SSWP_OPTION_NAME ); ?>[yt_channel_id]"
									value="<?php echo esc_attr( (string) $settings['yt_channel_id'] ); ?>"
									placeholder="UCxxxxxxxxxxxxxxxxxxxxxx"
								/>
								<p class="sswp-field-help"><?php esc_html_e( 'El identificador único de tu canal (comienza habitualmente por UC...).', 'socialstreamwp' ); ?></p>
							</div>

							<div class="sswp-field">
								<label for="sswp-yt-interval"><?php esc_html_e( 'Frecuencia de verificación (WP-Cron)', 'socialstreamwp' ); ?></label>
								<select id="sswp-yt-interval" name="<?php echo esc_attr( SSWP_OPTION_NAME ); ?>[yt_check_interval]">
									<option value="5" <?php selected( (int) $settings['yt_check_interval'], 5 ); ?>><?php esc_html_e( 'Cada 5 minutos', 'socialstreamwp' ); ?></option>
									<option value="10" <?php selected( (int) $settings['yt_check_interval'], 10 ); ?>><?php esc_html_e( 'Cada 10 minutos (Recomendado)', 'socialstreamwp' ); ?></option>
									<option value="15" <?php selected( (int) $settings['yt_check_interval'], 15 ); ?>><?php esc_html_e( 'Cada 15 minutos (Ahorro de cuota)', 'socialstreamwp' ); ?></option>
								</select>
							</div>

							<div class="sswp-field">
								<label><?php esc_html_e( 'Estado de WP-Cron y última comprobación', 'socialstreamwp' ); ?></label>
								<div class="sswp-info-box">
									<p>
										<strong><?php esc_html_e( 'Próximo chequeo:', 'socialstreamwp' ); ?></strong>
										<?php
										echo $next_cron_ts
											? esc_html( (string) wp_date( 'Y-m-d H:i:s', (int) $next_cron_ts, wp_timezone() ) )
											: esc_html__( 'No programado (activa la detección automática).', 'socialstreamwp' );
										?>
									</p>
									<p>
										<strong><?php esc_html_e( 'Último resultado:', 'socialstreamwp' ); ?></strong>
										<?php
										if ( ! empty( $yt_cached['is_live'] ) ) {
											echo esc_html__( 'Directo detectado', 'socialstreamwp' ) . ' (' . esc_html( (string) ( $yt_cached['video_id'] ?? '' ) ) . ')';
										} elseif ( ! empty( $yt_cached['checked_at'] ) ) {
											esc_html_e( 'Sin directo activo', 'socialstreamwp' );
										} else {
											esc_html_e( 'Sin comprobaciones todavía.', 'socialstreamwp' );
										}
										?>
									</p>
								</div>
							</div>

							<div class="sswp-field sswp-field-full">
								<button type="button" class="button button-secondary sswp-btn-action" id="sswp-test-youtube-btn">
									<span class="dashicons dashicons-cloud-saved" aria-hidden="true"></span>
									<span><?php esc_html_e( 'Probar conexión y comprobar ahora', 'socialstreamwp' ); ?></span>
								</button>
								<div id="sswp-youtube-test-result" class="sswp-ajax-result" aria-live="polite" hidden></div>
							</div>
						</div>
					</div>
				</section>

				<!-- PESTAÑA 3: APARIENCIA Y TEXTOS -->
				<section class="sswp-tab-panel" id="sswp-tab-appearance" role="tabpanel" aria-labelledby="sswp-btn-appearance" hidden>
					<div class="sswp-card">
						<h3 class="sswp-card-title"><?php esc_html_e( 'Colores y estilo de la Barra Flotante', 'socialstreamwp' ); ?></h3>

						<div class="sswp-live-bar-preview-wrap">
							<span class="sswp-preview-label"><?php esc_html_e( 'Vista previa en tiempo real', 'socialstreamwp' ); ?></span>
							<div
								class="sswp-bar-preview"
								id="sswp-bar-preview"
								style="--sswp-bg: <?php echo esc_attr( (string) $settings['bar_bg_color'] ); ?>; --sswp-text: <?php echo esc_attr( (string) $settings['bar_text_color'] ); ?>; --sswp-badge: <?php echo esc_attr( (string) $settings['badge_color'] ); ?>; --sswp-btn: <?php echo esc_attr( (string) $settings['button_color'] ); ?>;"
							>
								<span class="sswp-bar-preview-badge">
									<span class="sswp-bar-preview-dot"></span>
									<?php esc_html_e( 'EN VIVO', 'socialstreamwp' ); ?>
								</span>
								<span class="sswp-bar-preview-title" id="sswp-preview-title">
									<?php echo esc_html( (string) $settings['stream_title'] ); ?>
								</span>
								<span class="sswp-bar-preview-btn" id="sswp-preview-cta">
									<?php echo esc_html( (string) $settings['cta_text'] ); ?>
								</span>
							</div>
						</div>

						<div class="sswp-color-grid">
							<?php
							$color_fields = array(
								'bar_bg_color'   => __( 'Fondo de la barra flotante', 'socialstreamwp' ),
								'bar_text_color' => __( 'Color de texto', 'socialstreamwp' ),
								'badge_color'    => __( 'Color del badge "EN VIVO"', 'socialstreamwp' ),
								'button_color'   => __( 'Color de botones', 'socialstreamwp' ),
							);
							foreach ( $color_fields as $field_key => $label ) :
								$val = (string) $settings[ $field_key ];
								?>
								<div class="sswp-field sswp-color-field">
									<label for="sswp-<?php echo esc_attr( $field_key ); ?>"><?php echo esc_html( $label ); ?></label>
									<div class="sswp-color-control">
										<input
											type="color"
											id="sswp-<?php echo esc_attr( $field_key ); ?>-picker"
											class="sswp-color-picker"
											data-target="sswp-<?php echo esc_attr( $field_key ); ?>"
											data-preview-var="<?php echo esc_attr( $field_key ); ?>"
											value="<?php echo esc_attr( $val ); ?>"
										/>
										<input
											type="text"
											id="sswp-<?php echo esc_attr( $field_key ); ?>"
											name="<?php echo esc_attr( SSWP_OPTION_NAME ); ?>[<?php echo esc_attr( $field_key ); ?>]"
											class="sswp-hex-input"
											data-picker="sswp-<?php echo esc_attr( $field_key ); ?>-picker"
											data-preview-var="<?php echo esc_attr( $field_key ); ?>"
											value="<?php echo esc_attr( $val ); ?>"
											maxlength="7"
											pattern="^#[0-9A-Fa-f]{6}$"
										/>
									</div>
								</div>
							<?php endforeach; ?>
						</div>

						<div class="sswp-form-grid sswp-mt-16">
							<div class="sswp-field">
								<label for="sswp-bar-position"><?php esc_html_e( 'Posición de la barra flotante', 'socialstreamwp' ); ?></label>
								<select id="sswp-bar-position" name="<?php echo esc_attr( SSWP_OPTION_NAME ); ?>[bar_position]">
									<option value="top" <?php selected( $settings['bar_position'], 'top' ); ?>><?php esc_html_e( 'Superior fija (Top)', 'socialstreamwp' ); ?></option>
									<option value="bottom" <?php selected( $settings['bar_position'], 'bottom' ); ?>><?php esc_html_e( 'Inferior fija (Bottom)', 'socialstreamwp' ); ?></option>
								</select>
							</div>

							<div class="sswp-field">
								<label for="sswp-theme-mode"><?php esc_html_e( 'Tema del reproductor y tarjeta Offline', 'socialstreamwp' ); ?></label>
								<select id="sswp-theme-mode" name="<?php echo esc_attr( SSWP_OPTION_NAME ); ?>[theme_mode]">
									<option value="dark" <?php selected( $settings['theme_mode'], 'dark' ); ?>><?php esc_html_e( 'Modo Oscuro (Dark)', 'socialstreamwp' ); ?></option>
									<option value="light" <?php selected( $settings['theme_mode'], 'light' ); ?>><?php esc_html_e( 'Modo Claro (Light)', 'socialstreamwp' ); ?></option>
								</select>
							</div>

							<div class="sswp-field sswp-field-full">
								<label for="sswp-offline-message"><?php esc_html_e( 'Mensaje personalizable en estado Offline', 'socialstreamwp' ); ?></label>
								<textarea
									id="sswp-offline-message"
									name="<?php echo esc_attr( SSWP_OPTION_NAME ); ?>[offline_message]"
									rows="3"
								><?php echo esc_textarea( (string) $settings['offline_message'] ); ?></textarea>
							</div>
						</div>
					</div>
				</section>

				<!-- PESTAÑA 4: ACTUALIZACIONES Y SHORTCODES -->
				<section class="sswp-tab-panel" id="sswp-tab-updates" role="tabpanel" aria-labelledby="sswp-btn-updates" hidden>
					<div class="sswp-card">
						<h3 class="sswp-card-title"><?php esc_html_e( 'Shortcodes disponibles', 'socialstreamwp' ); ?></h3>
						<p class="sswp-card-desc">
							<?php esc_html_e( 'Copia y pega cualquiera de estos shortcodes en páginas, entradas, widgets o bloques de Gutenberg.', 'socialstreamwp' ); ?>
						</p>

						<div class="sswp-shortcode-list">
							<?php
							$shortcodes = array(
								array(
									'code' => '[socialstreamwp]',
									'desc' => __( 'Renderiza el reproductor principal de YouTube/Facebook, la tarjeta premium de TikTok Live o la tarjeta Offline con cuenta regresiva.', 'socialstreamwp' ),
								),
								array(
									'code' => '[socialstreamwp_status]',
									'desc' => __( 'Muestra un badge compacto "EN VIVO" (pulsante) o "OFFLINE" ideal para menús, cabeceras o widgets.', 'socialstreamwp' ),
								),
								array(
									'code' => '[socialstreamwp_countdown]',
									'desc' => __( 'Muestra únicamente la tarjeta de cuenta regresiva hacia la próxima transmisión programada.', 'socialstreamwp' ),
								),
							);

							foreach ( $shortcodes as $sc ) :
								?>
								<div class="sswp-shortcode-item">
									<div class="sswp-shortcode-meta">
										<code class="sswp-shortcode-code"><?php echo esc_html( $sc['code'] ); ?></code>
										<p><?php echo esc_html( $sc['desc'] ); ?></p>
									</div>
									<button type="button" class="button button-secondary sswp-copy-btn" data-copy="<?php echo esc_attr( $sc['code'] ); ?>">
										<?php esc_html_e( 'Copiar', 'socialstreamwp' ); ?>
									</button>
								</div>
							<?php endforeach; ?>
						</div>
					</div>

					<div class="sswp-card">
						<h3 class="sswp-card-title"><?php esc_html_e( 'Auto-actualizador desde GitHub', 'socialstreamwp' ); ?></h3>
						<div class="sswp-update-box">
							<div class="sswp-update-grid">
								<div>
									<span class="sswp-meta-label"><?php esc_html_e( 'Versión instalada', 'socialstreamwp' ); ?></span>
									<strong class="sswp-meta-value">v<?php echo esc_html( (string) $update_status['current_version'] ); ?></strong>
								</div>
								<div>
									<span class="sswp-meta-label"><?php esc_html_e( 'Última versión remota', 'socialstreamwp' ); ?></span>
									<strong class="sswp-meta-value" id="sswp-remote-version">
										<?php
										echo ! empty( $update_status['remote_version'] )
											? 'v' . esc_html( (string) $update_status['remote_version'] )
											: esc_html__( 'No disponible', 'socialstreamwp' );
										?>
									</strong>
								</div>
								<div>
									<span class="sswp-meta-label"><?php esc_html_e( 'Fuente de manifiesto', 'socialstreamwp' ); ?></span>
									<a href="<?php echo esc_url( (string) $update_status['info_url'] ); ?>" target="_blank" rel="noopener noreferrer" class="sswp-manifest-link">
										wp-plugins-updates/socialstreamwp/info.json
									</a>
								</div>
							</div>

							<div class="sswp-update-actions">
								<button type="button" class="button button-secondary sswp-btn-action" id="sswp-check-updates-btn">
									<span class="dashicons dashicons-update" aria-hidden="true"></span>
									<span><?php esc_html_e( 'Buscar actualizaciones ahora', 'socialstreamwp' ); ?></span>
								</button>
								<div id="sswp-update-check-result" class="sswp-ajax-result" aria-live="polite" hidden></div>
							</div>
						</div>
					</div>

					<div class="sswp-card">
						<h3 class="sswp-card-title"><?php esc_html_e( 'Autor y Soporte', 'socialstreamwp' ); ?></h3>
						<div class="sswp-update-grid">
							<div>
								<span class="sswp-meta-label"><?php esc_html_e( 'Desarrollado por', 'socialstreamwp' ); ?></span>
								<strong class="sswp-meta-value">Abel Daza</strong>
							</div>
							<div>
								<span class="sswp-meta-label"><?php esc_html_e( 'WhatsApp de soporte', 'socialstreamwp' ); ?></span>
								<a href="https://wa.me/51994447715" target="_blank" rel="noopener noreferrer" class="sswp-meta-value">
									+51 994447715
								</a>
							</div>
							<div>
								<span class="sswp-meta-label"><?php esc_html_e( 'Repositorio oficial', 'socialstreamwp' ); ?></span>
								<a href="https://github.com/AbelDM/SocialStreamWP" target="_blank" rel="noopener noreferrer" class="sswp-manifest-link">
									github.com/AbelDM/SocialStreamWP
								</a>
							</div>
						</div>
					</div>
				</section>

				<div class="sswp-submit-bar">
					<?php submit_button( __( 'Guardar cambios', 'socialstreamwp' ), 'primary sswp-btn-save', 'submit', false ); ?>
				</div>
			</form>
		</div>
		<?php
	}
}
