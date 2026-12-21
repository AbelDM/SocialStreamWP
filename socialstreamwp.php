<?php
/**
 * Plugin Name:       SocialStreamWP
 * Plugin URI:        https://github.com/AbelDM/SocialStreamWP
 * Description:       Gestiona y muestra transmisiones en vivo de YouTube Live, Facebook Live y TikTok Live con detección automática vía YouTube Data API v3, barra flotante responsiva, cuenta regresiva y actualizaciones desde GitHub.
 * Version:           1.0.0
 * Requires at least: 6.4
 * Requires PHP:      8.2
 * Author:            Abel Daza (WhatsApp: +51 994447715)
 * Author URI:        https://github.com/AbelDM
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       socialstreamwp
 * Domain Path:       /languages
 * Update URI:        https://raw.githubusercontent.com/AbelDM/wp-plugins-updates/main/socialstreamwp/info.json
 *
 * @package SocialStreamWP
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Constantes globales del plugin.
 */
define( 'SSWP_VERSION', '1.0.0' );
define( 'SSWP_MIN_PHP', '8.2' );
define( 'SSWP_MIN_WP', '6.4' );
define( 'SSWP_PLUGIN_FILE', __FILE__ );
define( 'SSWP_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'SSWP_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'SSWP_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );
define( 'SSWP_OPTION_NAME', 'sswp_settings' );
define( 'SSWP_CRON_HOOK', 'sswp_youtube_live_check' );
define( 'SSWP_UPDATE_INFO_URL', 'https://raw.githubusercontent.com/AbelDM/wp-plugins-updates/main/socialstreamwp/info.json' );

/**
 * Autoloader PSR-4 nativo (sin Composer) adaptado a la convención de nombres de WordPress.
 *
 * Mapeo de clases:
 * - SocialStreamWP\Activator   -> includes/class-sswp-activator.php
 * - SocialStreamWP\Api_Youtube -> includes/class-sswp-api-youtube.php
 * - SocialStreamWP\Updater     -> includes/class-sswp-updater.php
 */
spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'SocialStreamWP\\';
		$length = strlen( $prefix );

		if ( strncmp( $prefix, $class, $length ) !== 0 ) {
			return;
		}

		$relative_class = substr( $class, $length );
		$parts          = explode( '\\', $relative_class );
		$class_name     = array_pop( $parts );

		if ( empty( $class_name ) ) {
			return;
		}

		$sub_path = '';
		if ( ! empty( $parts ) ) {
			$normalized_dirs = array_map(
				static fn( string $segment ): string => strtolower( str_replace( '_', '-', $segment ) ),
				$parts
			);
			$sub_path        = implode( DIRECTORY_SEPARATOR, $normalized_dirs ) . DIRECTORY_SEPARATOR;
		}

		$file_slug = strtolower( str_replace( '_', '-', $class_name ) );
		$file_path = SSWP_PLUGIN_DIR . 'includes' . DIRECTORY_SEPARATOR . $sub_path . 'class-sswp-' . $file_slug . '.php';

		if ( is_readable( $file_path ) ) {
			require_once $file_path;
		}
	}
);

/**
 * Verifica los requisitos mínimos de PHP y WordPress.
 *
 * @return bool
 */
function sswp_requirements_met(): bool {
	global $wp_version;

	$php_ok = version_compare( PHP_VERSION, SSWP_MIN_PHP, '>=' );
	$wp_ok  = isset( $wp_version ) ? version_compare( (string) $wp_version, SSWP_MIN_WP, '>=' ) : true;

	return $php_ok && $wp_ok;
}

/**
 * Muestra un aviso en el panel de administración si no se cumplen los requisitos mínimos.
 *
 * @return void
 */
function sswp_requirements_notice(): void {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}

	$message = sprintf(
		/* translators: 1: Versión mínima de PHP, 2: Versión mínima de WordPress */
		esc_html__( 'SocialStreamWP requiere PHP %1$s o superior y WordPress %2$s o superior para funcionar correctamente.', 'socialstreamwp' ),
		SSWP_MIN_PHP,
		SSWP_MIN_WP
	);

	printf(
		'<div class="notice notice-error"><p><strong>%s:</strong> %s</p></div>',
		esc_html__( 'SocialStreamWP', 'socialstreamwp' ),
		esc_html( $message )
	);
}

/**
 * Registra los intervalos personalizados de WP-Cron desde el inicio para activación y ejecución.
 */
add_filter(
	'cron_schedules',
	static function ( array $schedules ): array {
		if ( class_exists( \SocialStreamWP\Activator::class ) ) {
			return \SocialStreamWP\Activator::register_cron_schedules( $schedules );
		}

		return $schedules;
	}
);

/**
 * Hooks de activación y desactivación del plugin.
 */
register_activation_hook(
	SSWP_PLUGIN_FILE,
	static function (): void {
		if ( ! sswp_requirements_met() ) {
			deactivate_plugins( SSWP_PLUGIN_BASENAME );
			wp_die(
				sprintf(
					/* translators: 1: Versión mínima de PHP, 2: Versión mínima de WordPress */
					esc_html__( 'SocialStreamWP requiere PHP %1$s+ y WordPress %2$s+.', 'socialstreamwp' ),
					esc_html( SSWP_MIN_PHP ),
					esc_html( SSWP_MIN_WP )
				),
				esc_html__( 'Requisitos no cumplidos', 'socialstreamwp' ),
				array( 'back_link' => true )
			);
		}

		\SocialStreamWP\Activator::activate();
	}
);

register_deactivation_hook(
	SSWP_PLUGIN_FILE,
	static function (): void {
		\SocialStreamWP\Activator::deactivate();
	}
);

/**
 * Añade enlace rápido de "Ajustes" en la lista de plugins instalados.
 *
 * @param array<int|string, string> $links Enlaces existentes.
 * @return array<int|string, string>
 */
function sswp_plugin_action_links( array $links ): array {
	$settings_url  = admin_url( 'admin.php?page=socialstreamwp' );
	$settings_link = sprintf(
		'<a href="%s">%s</a>',
		esc_url( $settings_url ),
		esc_html__( 'Ajustes', 'socialstreamwp' )
	);

	array_unshift( $links, $settings_link );

	return $links;
}
add_filter( 'plugin_action_links_' . SSWP_PLUGIN_BASENAME, 'sswp_plugin_action_links' );

/**
 * Contenedor principal (Singleton ligero) para inicializar todos los módulos del plugin.
 */
final class SSWP_Plugin {

	/**
	 * Instancia única del plugin.
	 *
	 * @var self|null
	 */
	private static ?self $instance = null;

	/**
	 * Instancia del actualizador de GitHub.
	 *
	 * @var \SocialStreamWP\Updater|null
	 */
	public ?\SocialStreamWP\Updater $updater = null;

	/**
	 * Instancia de la API de YouTube.
	 *
	 * @var object|null
	 */
	public ?object $api_youtube = null;

	/**
	 * Instancia del programador de directos.
	 *
	 * @var object|null
	 */
	public ?object $scheduler = null;

	/**
	 * Instancia del panel de administración.
	 *
	 * @var object|null
	 */
	public ?object $admin = null;

	/**
	 * Instancia de endpoints AJAX/REST.
	 *
	 * @var object|null
	 */
	public ?object $ajax = null;

	/**
	 * Instancia del renderizador frontend.
	 *
	 * @var object|null
	 */
	public ?object $frontend = null;

	/**
	 * Devuelve la instancia única del plugin.
	 *
	 * @return self
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Constructor privado para garantizar una única instancia.
	 */
	private function __construct() {
		$this->load_textdomain();
		$this->init_modules();
	}

	/**
	 * Carga los archivos de traducción del plugin.
	 *
	 * @return void
	 */
	private function load_textdomain(): void {
		load_plugin_textdomain(
			'socialstreamwp',
			false,
			dirname( SSWP_PLUGIN_BASENAME ) . '/languages'
		);
	}

	/**
	 * Inicializa los módulos disponibles según su existencia.
	 *
	 * @return void
	 */
	private function init_modules(): void {
		if ( class_exists( \SocialStreamWP\Updater::class ) ) {
			$this->updater = new \SocialStreamWP\Updater();
			$this->updater->init();
		}

		if ( class_exists( \SocialStreamWP\Api_Youtube::class ) ) {
			$this->api_youtube = new \SocialStreamWP\Api_Youtube();
			if ( method_exists( $this->api_youtube, 'init' ) ) {
				$this->api_youtube->init();
			}
		}

		if ( class_exists( \SocialStreamWP\Scheduler::class ) ) {
			$this->scheduler = new \SocialStreamWP\Scheduler();
			if ( method_exists( $this->scheduler, 'init' ) ) {
				$this->scheduler->init();
			}
		}

		if ( class_exists( \SocialStreamWP\Ajax::class ) ) {
			$this->ajax = new \SocialStreamWP\Ajax( $this->api_youtube, $this->updater );
			if ( method_exists( $this->ajax, 'init' ) ) {
				$this->ajax->init();
			}
		}

		if ( is_admin() && class_exists( \SocialStreamWP\Admin::class ) ) {
			$this->admin = new \SocialStreamWP\Admin( $this->api_youtube, $this->updater );
			if ( method_exists( $this->admin, 'init' ) ) {
				$this->admin->init();
			}
		}

		if ( ! is_admin() && class_exists( \SocialStreamWP\Frontend::class ) ) {
			$this->frontend = new \SocialStreamWP\Frontend( $this->scheduler, $this->api_youtube );
			if ( method_exists( $this->frontend, 'init' ) ) {
				$this->frontend->init();
			}
		}
	}
}

/**
 * Arranca SocialStreamWP cuando WordPress carga todos los plugins.
 *
 * @return void
 */
function sswp_boot(): void {
	if ( ! sswp_requirements_met() ) {
		add_action( 'admin_notices', 'sswp_requirements_notice' );
		return;
	}

	SSWP_Plugin::instance();
}
add_action( 'plugins_loaded', 'sswp_boot' );
