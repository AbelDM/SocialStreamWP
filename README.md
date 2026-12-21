# SocialStreamWP

Plugin profesional y modular para WordPress (PHP 8.2+, WordPress 6.4+) que permite gestionar y mostrar transmisiones en vivo de **YouTube Live**, **Facebook Live** y **TikTok Live** con diseño **Mobile-First**, detección automática mediante **YouTube Data API v3**, barra flotante personalizable, cuenta regresiva y auto-actualizaciones desde GitHub.

## Características principales

- **Control rápido de directo**: interruptor visual On/Off vía AJAX sin borrar la URL guardada.
- **Soporte multiplataforma**:
  - **YouTube Live**: reproductor responsivo `16:9` con opción `youtube-nocookie.com` y chat en vivo adaptable.
  - **Facebook Live**: Embed Video Plugin oficial sin desbordamientos horizontales.
  - **TikTok Live**: tarjeta visual premium oscura con botón táctil amplio.
- **Automatización con YouTube Data API v3**:
  - API Key cifrada con OpenSSL (`AES-256-CBC` + `HMAC-SHA256`) derivada de `AUTH_KEY` y `AUTH_SALT`.
  - Verificación periódica vía WP-Cron (5, 10 o 15 min) protegida con transients.
  - Botón de prueba inmediata vía AJAX y opción de *Override manual*.
- **Cuenta regresiva**: respeta `wp_timezone()` y se muestra automáticamente en estado Offline si hay una fecha futura.
- **Barra flotante global**: posición superior o inferior fija, soporte para `body.admin-bar` en móvil/escritorio, `env(safe-area-inset-bottom)` y cierre temporal en `sessionStorage`.
- **Auto-actualizaciones nativas**: conectadas a `AbelDM/wp-plugins-updates/socialstreamwp/info.json`.

## Shortcodes

- `[socialstreamwp]` — Reproductor principal, tarjeta TikTok Live o tarjeta Offline/Cuenta regresiva.
- `[socialstreamwp_status]` — Badge compacto `EN VIVO` / `OFFLINE` (actualizable por polling ligero).
- `[socialstreamwp_countdown]` — Solo el contador de la próxima transmisión.

## Requisitos

- WordPress 6.4 o superior
- PHP 8.2 o superior (extensión OpenSSL recomendada para cifrar la YouTube API Key)

## Autor

**Abel Daza** — WhatsApp: +51 994447715
