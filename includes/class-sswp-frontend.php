<?php
/**
 * Renderizado Frontend de SocialStreamWP: shortcodes, barra flotante y carga condicional de assets.
 *
 * @package SocialStreamWP
 */

declare(strict_types=1);

namespace SocialStreamWP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Clase Frontend.
 */
final class Frontend {

	/**
	 * Instancia de Scheduler.
	 *
	 * @var Scheduler
	 */
	private Scheduler $scheduler;

	/**
	 * Instancia de Api_Youtube.
	 *
	 * @var Api_Youtube
	 */
	private Api_Youtube $api_youtube;

	/**
	 * Bandera para evitar encolar assets más de una vez por petición.
	 *
	 * @var bool
	 */
	private bool $assets_enqueued = false;

	/**
	 * Constructor.
	 *
	 * @param object|null $scheduler   Instancia de Scheduler.
	 * @param object|null $api_youtube Instancia de Api_Youtube.
	 */
	public function __construct( ?object $scheduler = null, ?object $api_youtube = null ) {
		$this->scheduler   = $scheduler instanceof Scheduler ? $scheduler : new Scheduler();
		$this->api_youtube = $api_youtube instanceof Api_Youtube ? $api_youtube : new Api_Youtube();
	}

	/**
	 * Registra los hooks públicos del frontend y los shortcodes.
	 *
	 * @return void
	 */
	public function init(): void {
		add_shortcode( 'socialstreamwp', array( $this, 'shortcode_main' ) );
		add_shortcode( 'socialstreamwp_status', array( $this, 'shortcode_status' ) );
		add_shortcode( 'socialstreamwp_countdown', array( $this, 'shortcode_countdown' ) );

		add_action( 'wp_enqueue_scripts', array( $this, 'maybe_enqueue_assets' ) );
		add_action( 'wp_footer', array( $this, 'render_floating_bar' ) );
		add_filter( 'body_class', array( $this, 'filter_body_class' ) );
	}

	/**
	 * Determina si la barra flotante debe mostrarse en la vista actual.
	 *
	 * @return bool
	 */
	private function should_render_floating_bar(): bool {
		$settings = Activator::get_settings();
		if ( empty( $settings['floating_bar_enabled'] ) ) {
			return false;
		}

		$state = $this->api_youtube->get_effective_live_state();
		return ! empty( $state['is_live'] );
	}

	/**
	 * Comprueba si el contenido del post actual contiene algún shortcode de SocialStreamWP.
	 *
	 * @return bool
	 */
	private function current_post_has_shortcode(): bool {
		global $post;

		if ( ! $post instanceof \WP_Post || empty( $post->post_content ) ) {
			return false;
		}

		$content = $post->post_content;

		return has_shortcode( $content, 'socialstreamwp' )
			|| has_shortcode( $content, 'socialstreamwp_status' )
			|| has_shortcode( $content, 'socialstreamwp_countdown' );
	}

	/**
	 * Registra los assets y los encola condicionalmente solo cuando son necesarios.
	 *
	 * @return void
	 */
	public function maybe_enqueue_assets(): void {
		wp_register_style(
			'sswp-frontend',
			SSWP_PLUGIN_URL . 'assets/css/sswp-frontend.css',
			array(),
			SSWP_VERSION
		);

		wp_register_script(
			'sswp-frontend',
			SSWP_PLUGIN_URL . 'assets/js/sswp-frontend.js',
			array(),
			SSWP_VERSION,
			true
		);

		if ( $this->should_render_floating_bar() || $this->current_post_has_shortcode() ) {
			$this->enqueue_frontend_assets();
		}
	}

	/**
	 * Encola CSS/JS del frontend e inyecta variables de color personalizadas (idempotente).
	 *
	 * @return void
	 */
	private function enqueue_frontend_assets(): void {
		if ( $this->assets_enqueued ) {
			return;
		}

		$this->assets_enqueued = true;

		if ( ! wp_style_is( 'sswp-frontend', 'registered' ) ) {
			wp_register_style(
				'sswp-frontend',
				SSWP_PLUGIN_URL . 'assets/css/sswp-frontend.css',
				array(),
				SSWP_VERSION
			);
		}

		if ( ! wp_script_is( 'sswp-frontend', 'registered' ) ) {
			wp_register_script(
				'sswp-frontend',
				SSWP_PLUGIN_URL . 'assets/js/sswp-frontend.js',
				array(),
				SSWP_VERSION,
				true
			);
		}

		wp_enqueue_style( 'sswp-frontend' );
		wp_enqueue_script( 'sswp-frontend' );

		$settings = Activator::get_settings();
		$bg       = sanitize_hex_color( (string) $settings['bar_bg_color'] ) ?: '#0f172a';
		$text     = sanitize_hex_color( (string) $settings['bar_text_color'] ) ?: '#f8fafc';
		$badge    = sanitize_hex_color( (string) $settings['badge_color'] ) ?: '#ef4444';
		$btn      = sanitize_hex_color( (string) $settings['button_color'] ) ?: '#2563eb';

		$inline_css = sprintf(
			':root{--sswp-bar-bg:%1$s;--sswp-bar-text:%2$s;--sswp-badge-color:%3$s;--sswp-btn-color:%4$s;}',
			$bg,
			$text,
			$badge,
			$btn
		);

		wp_add_inline_style( 'sswp-frontend', $inline_css );

		$state = $this->api_youtube->get_effective_live_state();

		wp_localize_script(
			'sswp-frontend',
			'sswpFrontend',
			array(
				'restUrl'       => esc_url_raw( rest_url( 'socialstreamwp/v1/status' ) ),
				'pollInterval'  => 60000,
				'initialIsLive' => ! empty( $state['is_live'] ),
				'i18n'          => array(
					'live'        => __( 'EN VIVO', 'socialstreamwp' ),
					'offline'     => __( 'OFFLINE', 'socialstreamwp' ),
					'startingNow' => __( '¡La transmisión está comenzando!', 'socialstreamwp' ),
				),
			)
		);
	}

	/**
	 * Añade clases auxiliares al body cuando la barra flotante está activa.
	 *
	 * @param array<int, string> $classes Clases actuales del body.
	 * @return array<int, string>
	 */
	public function filter_body_class( array $classes ): array {
		if ( ! $this->should_render_floating_bar() ) {
			return $classes;
		}

		$settings = Activator::get_settings();
		$position = 'bottom' === $settings['bar_position'] ? 'bottom' : 'top';

		$classes[] = 'sswp-has-floating-bar';
		$classes[] = 'sswp-bar-pos-' . $position;

		return $classes;
	}

	/**
	 * Shortcode principal: [socialstreamwp]
	 *
	 * @param array<string, mixed>|string $atts Atributos opcionales del shortcode.
	 * @return string
	 */
	public function shortcode_main( array|string $atts = array() ): string {
		$this->enqueue_frontend_assets();

		$settings = Activator::get_settings();
		$atts     = shortcode_atts(
			array(
				'theme' => (string) $settings['theme_mode'],
			),
			is_array( $atts ) ? $atts : array(),
			'socialstreamwp'
		);

		$theme = 'light' === sanitize_key( (string) $atts['theme'] ) ? 'light' : 'dark';
		$state = $this->api_youtube->get_effective_live_state();

		if ( empty( $state['is_live'] ) ) {
			return $this->render_offline_card( $settings, $theme );
		}

		$platform = (string) ( $state['platform'] ?? 'youtube' );

		return match ( $platform ) {
			'facebook' => $this->render_facebook_player( $state, $theme ),
			'tiktok'   => $this->render_tiktok_card( $state, $theme ),
			default    => $this->render_youtube_player( $state, $settings, $theme ),
		};
	}

	/**
	 * Shortcode compacto de estado: [socialstreamwp_status]
	 *
	 * @param array<string, mixed>|string $atts Atributos opcionales del shortcode.
	 * @return string
	 */
	public function shortcode_status( array|string $atts = array() ): string {
		$this->enqueue_frontend_assets();

		$atts = shortcode_atts(
			array(
				'live_text'    => __( 'EN VIVO', 'socialstreamwp' ),
				'offline_text' => __( 'OFFLINE', 'socialstreamwp' ),
				'url'          => '',
			),
			is_array( $atts ) ? $atts : array(),
			'socialstreamwp_status'
		);

		$state   = $this->api_youtube->get_effective_live_state();
		$is_live = ! empty( $state['is_live'] );
		$label   = $is_live ? (string) $atts['live_text'] : (string) $atts['offline_text'];
		$url     = esc_url( (string) $atts['url'] );
		$classes = 'sswp-status-badge ' . ( $is_live ? 'is-live' : 'is-offline' );

		$inner = sprintf(
			'<span class="sswp-pulse-dot" aria-hidden="true"></span><span class="sswp-status-label">%s</span>',
			esc_html( $label )
		);

		$data_attrs = sprintf(
			'data-sswp-status-badge="1" data-live-text="%s" data-offline-text="%s"',
			esc_attr( (string) $atts['live_text'] ),
			esc_attr( (string) $atts['offline_text'] )
		);

		if ( '' !== $url ) {
			return sprintf(
				'<a href="%s" class="%s" %s>%s</a>',
				$url,
				esc_attr( $classes ),
				$data_attrs,
				$inner
			);
		}

		return sprintf(
			'<span class="%s" %s>%s</span>',
			esc_attr( $classes ),
			$data_attrs,
			$inner
		);
	}

	/**
	 * Shortcode de cuenta regresiva: [socialstreamwp_countdown]
	 *
	 * @param array<string, mixed>|string $atts Atributos opcionales del shortcode.
	 * @return string
	 */
	public function shortcode_countdown( array|string $atts = array() ): string {
		$this->enqueue_frontend_assets();

		$settings = Activator::get_settings();
		$atts     = shortcode_atts(
			array(
				'theme' => (string) $settings['theme_mode'],
			),
			is_array( $atts ) ? $atts : array(),
			'socialstreamwp_countdown'
		);

		$theme     = 'light' === sanitize_key( (string) $atts['theme'] ) ? 'light' : 'dark';
		$countdown = $this->scheduler->get_countdown_data();

		if ( empty( $countdown['has_upcoming'] ) ) {
			return sprintf(
				'<div class="sswp-container sswp-theme-%s"><div class="sswp-card sswp-offline-card"><p class="sswp-offline-text">%s</p></div></div>',
				esc_attr( $theme ),
				esc_html( (string) $settings['offline_message'] )
			);
		}

		return $this->render_countdown_markup( $countdown, $theme );
	}

	/**
	 * Renderiza el reproductor responsivo de YouTube (16:9 + opción de chat en vivo).
	 *
	 * @param array<string, mixed> $state    Estado efectivo del directo.
	 * @param array<string, mixed> $settings Configuración del plugin.
	 * @param string               $theme    Tema visual (dark|light).
	 * @return string
	 */
	private function render_youtube_player( array $state, array $settings, string $theme ): string {
		$video_id = (string) ( $state['video_id'] ?? '' );
		if ( '' === $video_id && ! empty( $state['stream_url'] ) ) {
			$video_id = Api_Youtube::extract_video_id( (string) $state['stream_url'] );
		}

		if ( '' === $video_id ) {
			return $this->render_offline_card( $settings, $theme );
		}

		$domain    = ! empty( $settings['youtube_nocookie'] ) ? 'https://www.youtube-nocookie.com' : 'https://www.youtube.com';
		$embed_url = sprintf( '%s/embed/%s?rel=0&modestbranding=1', $domain, rawurlencode( $video_id ) );
		$show_chat = ! empty( $settings['youtube_show_chat'] );
		$host      = wp_parse_url( home_url(), PHP_URL_HOST );
		$chat_url  = $show_chat && is_string( $host ) && '' !== $host
			? sprintf( 'https://www.youtube.com/live_chat?v=%s&embed_domain=%s', rawurlencode( $video_id ), rawurlencode( $host ) )
			: '';
		$watch_url = ! empty( $state['stream_url'] ) ? (string) $state['stream_url'] : 'https://www.youtube.com/watch?v=' . $video_id;

		ob_start();
		?>
		<div class="sswp-container sswp-theme-<?php echo esc_attr( $theme ); ?>">
			<div class="sswp-player-card">
				<div class="sswp-player-header">
					<span class="sswp-live-pill">
						<span class="sswp-pulse-dot" aria-hidden="true"></span>
						<?php esc_html_e( 'EN VIVO', 'socialstreamwp' ); ?>
					</span>
					<?php if ( ! empty( $state['title'] ) ) : ?>
						<h2 class="sswp-player-title"><?php echo esc_html( (string) $state['title'] ); ?></h2>
					<?php endif; ?>
				</div>

				<div class="sswp-media-layout <?php echo $show_chat ? 'has-chat' : ''; ?>">
					<div class="sswp-video-wrapper">
						<iframe
							src="<?php echo esc_url( $embed_url ); ?>"
							title="<?php echo esc_attr( ! empty( $state['title'] ) ? (string) $state['title'] : __( 'Transmisión en vivo de YouTube', 'socialstreamwp' ) ); ?>"
							loading="lazy"
							allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share"
							referrerpolicy="strict-origin-when-cross-origin"
							allowfullscreen
						></iframe>
					</div>

					<?php if ( $show_chat ) : ?>
						<div class="sswp-chat-wrapper">
							<?php if ( '' !== $chat_url ) : ?>
								<iframe
									src="<?php echo esc_url( $chat_url ); ?>"
									title="<?php esc_attr_e( 'Chat en vivo de YouTube', 'socialstreamwp' ); ?>"
									loading="lazy"
								></iframe>
							<?php endif; ?>
							<a href="<?php echo esc_url( $watch_url ); ?>" target="_blank" rel="noopener noreferrer" class="sswp-chat-fallback-link">
								<?php esc_html_e( 'Abrir chat en YouTube ↗', 'socialstreamwp' ); ?>
							</a>
						</div>
					<?php endif; ?>
				</div>

				<?php if ( ! empty( $state['description'] ) ) : ?>
					<p class="sswp-player-desc"><?php echo esc_html( (string) $state['description'] ); ?></p>
				<?php endif; ?>
			</div>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Renderiza el reproductor responsivo oficial de Facebook Live.
	 *
	 * @param array<string, mixed> $state Estado efectivo del directo.
	 * @param string               $theme Tema visual (dark|light).
	 * @return string
	 */
	private function render_facebook_player( array $state, string $theme ): string {
		$stream_url = trim( (string) ( $state['stream_url'] ?? '' ) );
		if ( '' === $stream_url ) {
			return $this->render_offline_card( Activator::get_settings(), $theme );
		}

		$embed_url = 'https://www.facebook.com/plugins/video.php?href=' . rawurlencode( $stream_url ) . '&show_text=false&t=0';

		ob_start();
		?>
		<div class="sswp-container sswp-theme-<?php echo esc_attr( $theme ); ?>">
			<div class="sswp-player-card">
				<div class="sswp-player-header">
					<span class="sswp-live-pill">
						<span class="sswp-pulse-dot" aria-hidden="true"></span>
						<?php esc_html_e( 'EN VIVO', 'socialstreamwp' ); ?>
					</span>
					<?php if ( ! empty( $state['title'] ) ) : ?>
						<h2 class="sswp-player-title"><?php echo esc_html( (string) $state['title'] ); ?></h2>
					<?php endif; ?>
				</div>

				<div class="sswp-video-wrapper sswp-facebook-wrapper">
					<iframe
						src="<?php echo esc_url( $embed_url ); ?>"
						title="<?php echo esc_attr( ! empty( $state['title'] ) ? (string) $state['title'] : __( 'Transmisión en vivo de Facebook', 'socialstreamwp' ) ); ?>"
						loading="lazy"
						scrolling="no"
						allow="autoplay; clipboard-write; encrypted-media; picture-in-picture; web-share"
						allowfullscreen
					></iframe>
				</div>

				<div class="sswp-player-footer">
					<?php if ( ! empty( $state['description'] ) ) : ?>
						<p class="sswp-player-desc"><?php echo esc_html( (string) $state['description'] ); ?></p>
					<?php endif; ?>
					<a href="<?php echo esc_url( $stream_url ); ?>" target="_blank" rel="noopener noreferrer" class="sswp-cta-btn">
						<?php echo esc_html( ! empty( $state['cta_text'] ) ? (string) $state['cta_text'] : __( 'Ver en Facebook Live', 'socialstreamwp' ) ); ?>
					</a>
				</div>
			</div>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Renderiza la tarjeta visual premium para TikTok Live (sin embed nativo disponible).
	 *
	 * @param array<string, mixed> $state Estado efectivo del directo.
	 * @param string               $theme Tema visual (dark|light).
	 * @return string
	 */
	private function render_tiktok_card( array $state, string $theme ): string {
		$stream_url = trim( (string) ( $state['stream_url'] ?? '' ) );
		$title      = ! empty( $state['title'] ) ? (string) $state['title'] : __( '¡Estamos transmitiendo en TikTok Live!', 'socialstreamwp' );
		$desc       = ! empty( $state['description'] )
			? (string) $state['description']
			: __( 'Únete ahora mismo a nuestra transmisión en vivo directamente en TikTok.', 'socialstreamwp' );
		$cta        = ! empty( $state['cta_text'] ) ? (string) $state['cta_text'] : __( 'Abrir Live en TikTok', 'socialstreamwp' );

		ob_start();
		?>
		<div class="sswp-container sswp-theme-<?php echo esc_attr( $theme ); ?>">
			<div class="sswp-card sswp-tiktok-card">
				<div class="sswp-tiktok-glow" aria-hidden="true"></div>
				<div class="sswp-tiktok-content">
					<span class="sswp-live-pill">
						<span class="sswp-pulse-dot" aria-hidden="true"></span>
						<?php esc_html_e( 'TIKTOK LIVE · EN VIVO', 'socialstreamwp' ); ?>
					</span>
					<h2 class="sswp-card-heading"><?php echo esc_html( $title ); ?></h2>
					<p class="sswp-card-subtext"><?php echo esc_html( $desc ); ?></p>

					<?php if ( '' !== $stream_url ) : ?>
						<a href="<?php echo esc_url( $stream_url ); ?>" target="_blank" rel="noopener noreferrer" class="sswp-cta-btn sswp-tiktok-btn">
							<?php echo esc_html( $cta ); ?>
						</a>
					<?php endif; ?>
				</div>
			</div>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Renderiza el estado Offline (con cuenta regresiva si hay una transmisión futura programada).
	 *
	 * @param array<string, mixed> $settings Configuración del plugin.
	 * @param string               $theme    Tema visual (dark|light).
	 * @return string
	 */
	private function render_offline_card( array $settings, string $theme ): string {
		if ( $this->scheduler->should_show_offline_countdown( false ) ) {
			$countdown = $this->scheduler->get_countdown_data();
			return $this->render_countdown_markup( $countdown, $theme, (string) $settings['offline_message'] );
		}

		ob_start();
		?>
		<div class="sswp-container sswp-theme-<?php echo esc_attr( $theme ); ?>">
			<div class="sswp-card sswp-offline-card">
				<span class="sswp-offline-pill"><?php esc_html_e( 'OFFLINE', 'socialstreamwp' ); ?></span>
				<p class="sswp-offline-text"><?php echo esc_html( (string) $settings['offline_message'] ); ?></p>
			</div>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Genera el HTML de la tarjeta de cuenta regresiva.
	 *
	 * @param array<string, mixed> $countdown       Datos calculados por Scheduler.
	 * @param string               $theme           Tema visual (dark|light).
	 * @param string               $offline_message Mensaje offline opcional de respaldo.
	 * @return string
	 */
	private function render_countdown_markup( array $countdown, string $theme, string $offline_message = '' ): string {
		$remaining = is_array( $countdown['remaining'] ?? null ) ? $countdown['remaining'] : array();
		$days      = str_pad( (string) (int) ( $remaining['days'] ?? 0 ), 2, '0', STR_PAD_LEFT );
		$hours     = str_pad( (string) (int) ( $remaining['hours'] ?? 0 ), 2, '0', STR_PAD_LEFT );
		$minutes   = str_pad( (string) (int) ( $remaining['minutes'] ?? 0 ), 2, '0', STR_PAD_LEFT );
		$seconds   = str_pad( (string) (int) ( $remaining['seconds'] ?? 0 ), 2, '0', STR_PAD_LEFT );

		ob_start();
		?>
		<div class="sswp-container sswp-theme-<?php echo esc_attr( $theme ); ?>">
			<div
				class="sswp-card sswp-countdown-card"
				data-sswp-countdown="1"
				data-target-ts="<?php echo esc_attr( (string) (int) ( $countdown['target_timestamp'] ?? 0 ) ); ?>"
			>
				<span class="sswp-offline-pill"><?php esc_html_e( 'PRÓXIMA TRANSMISIÓN', 'socialstreamwp' ); ?></span>
				<h2 class="sswp-card-heading"><?php echo esc_html( (string) ( $countdown['title'] ?? '' ) ); ?></h2>

				<?php if ( ! empty( $countdown['formatted_date'] ) ) : ?>
					<p class="sswp-countdown-date">
						<?php echo esc_html( (string) $countdown['formatted_date'] ); ?>
						<?php if ( ! empty( $countdown['timezone_label'] ) ) : ?>
							<span class="sswp-countdown-tz">(<?php echo esc_html( (string) $countdown['timezone_label'] ); ?>)</span>
						<?php endif; ?>
					</p>
				<?php endif; ?>

				<div class="sswp-countdown-grid" role="timer" aria-live="off">
					<div class="sswp-cd-unit">
						<span class="sswp-cd-value" data-unit="days"><?php echo esc_html( $days ); ?></span>
						<span class="sswp-cd-label"><?php esc_html_e( 'Días', 'socialstreamwp' ); ?></span>
					</div>
					<div class="sswp-cd-unit">
						<span class="sswp-cd-value" data-unit="hours"><?php echo esc_html( $hours ); ?></span>
						<span class="sswp-cd-label"><?php esc_html_e( 'Horas', 'socialstreamwp' ); ?></span>
					</div>
					<div class="sswp-cd-unit">
						<span class="sswp-cd-value" data-unit="minutes"><?php echo esc_html( $minutes ); ?></span>
						<span class="sswp-cd-label"><?php esc_html_e( 'Min', 'socialstreamwp' ); ?></span>
					</div>
					<div class="sswp-cd-unit">
						<span class="sswp-cd-value" data-unit="seconds"><?php echo esc_html( $seconds ); ?></span>
						<span class="sswp-cd-label"><?php esc_html_e( 'Seg', 'socialstreamwp' ); ?></span>
					</div>
				</div>

				<p class="sswp-countdown-finished-msg" hidden></p>

				<?php if ( '' !== trim( $offline_message ) ) : ?>
					<p class="sswp-card-subtext sswp-countdown-note"><?php echo esc_html( $offline_message ); ?></p>
				<?php endif; ?>
			</div>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Renderiza la barra flotante fija (superior o inferior) en el footer del sitio.
	 *
	 * @return void
	 */
	public function render_floating_bar(): void {
		if ( ! $this->should_render_floating_bar() ) {
			return;
		}

		$this->enqueue_frontend_assets();

		$settings   = Activator::get_settings();
		$state      = $this->api_youtube->get_effective_live_state();
		$position   = 'bottom' === $settings['bar_position'] ? 'bottom' : 'top';
		$custom_url = trim( (string) ( $settings['floating_bar_url'] ?? '' ) );
		$target_url = '' !== $custom_url ? $custom_url : trim( (string) ( $state['stream_url'] ?? '' ) );
		$is_ext     = '' === $custom_url && '' !== $target_url;
		$title      = ! empty( $state['title'] ) ? (string) $state['title'] : __( '¡Estamos en vivo ahora!', 'socialstreamwp' );
		$cta_text   = ! empty( $state['cta_text'] ) ? (string) $state['cta_text'] : __( 'Ver ahora', 'socialstreamwp' );
		?>
		<aside
			id="sswp-floating-bar"
			class="sswp-floating-bar sswp-bar-<?php echo esc_attr( $position ); ?>"
			role="region"
			aria-label="<?php esc_attr_e( 'Aviso de transmisión en vivo', 'socialstreamwp' ); ?>"
			data-sswp-floating-bar="1"
		>
			<div class="sswp-floating-bar-inner">
				<div class="sswp-floating-bar-main">
					<span class="sswp-live-pill sswp-live-pill-sm">
						<span class="sswp-pulse-dot" aria-hidden="true"></span>
						<?php esc_html_e( 'EN VIVO', 'socialstreamwp' ); ?>
					</span>
					<span class="sswp-floating-bar-title"><?php echo esc_html( $title ); ?></span>
				</div>

				<div class="sswp-floating-bar-actions">
					<?php if ( '' !== $target_url ) : ?>
						<a
							href="<?php echo esc_url( $target_url ); ?>"
							class="sswp-floating-bar-cta"
							<?php if ( $is_ext ) : ?>
								target="_blank" rel="noopener noreferrer"
							<?php endif; ?>
						>
							<?php echo esc_html( $cta_text ); ?>
						</a>
					<?php endif; ?>

					<button
						type="button"
						class="sswp-floating-bar-close"
						id="sswp-floating-bar-close"
						aria-label="<?php esc_attr_e( 'Cerrar barra de transmisión en vivo', 'socialstreamwp' ); ?>"
					>
						<span aria-hidden="true">&times;</span>
					</button>
				</div>
			</div>
		</aside>
		<?php
	}
}
