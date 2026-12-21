/**
 * SocialStreamWP - Lógica interactiva del panel de administración (Vanilla JS ES6+).
 */
(() => {
	'use strict';

	const cfg = window.sswpAdmin || { ajaxUrl: '', nonce: '', i18n: {} };

	/**
	 * Extrae el ID de 11 caracteres de YouTube desde watch?v=, youtu.be/ o /live/.
	 *
	 * @param {string} rawUrl
	 * @returns {string}
	 */
	function extractYouTubeId(rawUrl) {
		const input = (rawUrl || '').trim();
		if (!input) return '';
		if (/^[a-zA-Z0-9_-]{11}$/.test(input)) return input;

		try {
			const parsed = new URL(input);
			const host = parsed.hostname.replace(/^www\./, '').toLowerCase();
			const path = parsed.pathname.replace(/^\/+|\/+$/g, '');

			if (host === 'youtu.be') {
				const seg = path.split('/')[0] || '';
				return /^[a-zA-Z0-9_-]{11}$/.test(seg) ? seg : '';
			}

			if (['youtube.com', 'm.youtube.com', 'youtube-nocookie.com', 'music.youtube.com'].includes(host)) {
				const vParam = parsed.searchParams.get('v');
				if (vParam && /^[a-zA-Z0-9_-]{11}$/.test(vParam)) {
					return vParam;
				}
				const match = path.match(/^(?:live|embed|shorts|v)\/([a-zA-Z0-9_-]{11})(?:$|[/?])/);
				if (match) return match[1];
			}
		} catch {
			return '';
		}
		return '';
	}

	/**
	 * Navegación por pestañas con persistencia en sessionStorage y hash.
	 */
	function initTabs() {
		const buttons = document.querySelectorAll('.sswp-tab-btn');
		const panels = document.querySelectorAll('.sswp-tab-panel');
		if (!buttons.length || !panels.length) return;

		function activateTab(tabKey) {
			buttons.forEach((btn) => {
				const active = btn.dataset.tab === tabKey;
				btn.classList.toggle('is-active', active);
				btn.setAttribute('aria-selected', active ? 'true' : 'false');
			});

			panels.forEach((panel) => {
				const active = panel.id === `sswp-tab-${tabKey}`;
				panel.classList.toggle('is-active', active);
				panel.hidden = !active;
			});

			try {
				sessionStorage.setItem('sswp_active_tab', tabKey);
			} catch {
				// Ignorar en navegadores restringidos.
			}
		}

		buttons.forEach((btn) => {
			btn.addEventListener('click', () => {
				const key = btn.dataset.tab;
				if (key) {
					activateTab(key);
					if (history.replaceState) {
						history.replaceState(null, '', `#${key}`);
					}
				}
			});
		});

		const hashTab = window.location.hash.replace('#', '');
		let savedTab = '';
		try {
			savedTab = sessionStorage.getItem('sswp_active_tab') || '';
		} catch {
			savedTab = '';
		}

		const validTabs = ['live', 'youtube', 'appearance', 'updates'];
		if (validTabs.includes(hashTab)) {
			activateTab(hashTab);
		} else if (validTabs.includes(savedTab)) {
			activateTab(savedTab);
		}
	}

	/**
	 * Interruptor rápido On/Off vía AJAX sin borrar la URL guardada.
	 */
	function initQuickLiveToggle() {
		const checkbox = document.getElementById('sswp-is-live');
		const feedback = document.getElementById('sswp-quick-toggle-feedback');
		const statusPill = document.getElementById('sswp-header-status-pill');
		if (!checkbox) return;

		checkbox.addEventListener('change', async () => {
			const isLive = checkbox.checked;
			if (feedback) {
				feedback.className = 'sswp-inline-feedback';
				feedback.textContent = cfg.i18n.saving || 'Actualizando…';
			}

			const formData = new FormData();
			formData.append('action', 'sswp_toggle_live');
			formData.append('nonce', cfg.nonce);
			formData.append('is_live', isLive ? '1' : '0');

			try {
				const res = await fetch(cfg.ajaxUrl, { method: 'POST', body: formData, credentials: 'same-origin' });
				const json = await res.json();

				if (json && json.success) {
					if (feedback) {
						feedback.className = 'sswp-inline-feedback is-success';
						feedback.textContent = json.data?.message || '';
					}
					if (statusPill) {
						statusPill.classList.toggle('is-live', isLive);
						statusPill.classList.toggle('is-offline', !isLive);
						const label = statusPill.querySelector('.sswp-status-text');
						if (label) {
							label.textContent = isLive ? (cfg.i18n.liveBadge || 'EN VIVO') : (cfg.i18n.offlineBadge || 'OFFLINE');
						}
					}
				} else {
					checkbox.checked = !isLive;
					if (feedback) {
						feedback.className = 'sswp-inline-feedback is-error';
						feedback.textContent = json?.data?.message || cfg.i18n.networkError || 'Error.';
					}
				}
			} catch {
				checkbox.checked = !isLive;
				if (feedback) {
					feedback.className = 'sswp-inline-feedback is-error';
					feedback.textContent = cfg.i18n.networkError || 'Error de red.';
				}
			}
		});
	}

	/**
	 * Detección en tiempo real de plataforma y ID de YouTube.
	 */
	function initPlatformAndUrlHelper() {
		const platformSelect = document.getElementById('sswp-platform');
		const urlInput = document.getElementById('sswp-stream-url');
		const hint = document.getElementById('sswp-url-preview-hint');
		const ytRow = document.getElementById('sswp-youtube-options-row');
		if (!platformSelect || !urlInput) return;

		const defaultHint = hint ? hint.textContent : '';

		function updateState() {
			const isYouTube = platformSelect.value === 'youtube';
			if (ytRow) {
				ytRow.hidden = !isYouTube;
			}

			if (!hint) return;
			const val = urlInput.value.trim();

			if (!isYouTube || !val) {
				hint.className = 'sswp-field-help';
				hint.textContent = defaultHint;
				return;
			}

			const videoId = extractYouTubeId(val);
			if (videoId) {
				hint.className = 'sswp-field-help is-valid';
				hint.textContent = `${cfg.i18n.ytIdDetected || 'ID de YouTube detectado:'} ${videoId}`;
			} else {
				hint.className = 'sswp-field-help is-warning';
				hint.textContent = cfg.i18n.ytIdInvalid || 'No se detectó un ID válido de YouTube.';
			}
		}

		platformSelect.addEventListener('change', updateState);
		urlInput.addEventListener('input', updateState);
		updateState();
	}

	/**
	 * Sincronización de selectores de color y vista previa en tiempo real.
	 */
	function initColorPickersAndPreview() {
		const preview = document.getElementById('sswp-bar-preview');
		const varMap = {
			bar_bg_color: '--sswp-bg',
			bar_text_color: '--sswp-text',
			badge_color: '--sswp-badge',
			button_color: '--sswp-btn',
		};

		function applyPreviewColor(key, hex) {
			if (preview && varMap[key] && /^#[0-9A-Fa-f]{6}$/.test(hex)) {
				preview.style.setProperty(varMap[key], hex);
			}
		}

		document.querySelectorAll('.sswp-color-picker').forEach((picker) => {
			picker.addEventListener('input', () => {
				const hexInput = document.getElementById(picker.dataset.target);
				const val = picker.value.toUpperCase();
				if (hexInput) hexInput.value = val;
				applyPreviewColor(picker.dataset.previewVar, val);
			});
		});

		document.querySelectorAll('.sswp-hex-input').forEach((hexInput) => {
			hexInput.addEventListener('input', () => {
				const val = hexInput.value.trim();
				if (/^#[0-9A-Fa-f]{6}$/.test(val)) {
					const picker = document.getElementById(hexInput.dataset.picker);
					if (picker) picker.value = val;
					applyPreviewColor(hexInput.dataset.previewVar, val);
				}
			});
		});

		const titleInput = document.getElementById('sswp-stream-title');
		const ctaInput = document.getElementById('sswp-cta-text');
		const previewTitle = document.getElementById('sswp-preview-title');
		const previewCta = document.getElementById('sswp-preview-cta');

		if (titleInput && previewTitle) {
			titleInput.addEventListener('input', () => {
				previewTitle.textContent = titleInput.value.trim() || '¡Estamos transmitiendo en vivo!';
			});
		}

		if (ctaInput && previewCta) {
			ctaInput.addEventListener('input', () => {
				previewCta.textContent = ctaInput.value.trim() || 'Ver transmisión en vivo';
			});
		}
	}

	/**
	 * Botón AJAX "Probar conexión y comprobar ahora" para YouTube Data API v3.
	 */
	function initYouTubeTestButton() {
		const btn = document.getElementById('sswp-test-youtube-btn');
		const resultBox = document.getElementById('sswp-youtube-test-result');
		if (!btn || !resultBox) return;

		btn.addEventListener('click', async () => {
			const apiKeyInput = document.getElementById('sswp-yt-api-key');
			const channelInput = document.getElementById('sswp-yt-channel-id');

			btn.disabled = true;
			resultBox.hidden = false;
			resultBox.className = 'sswp-ajax-result';
			resultBox.textContent = cfg.i18n.testing || 'Probando conexión…';

			const formData = new FormData();
			formData.append('action', 'sswp_test_youtube');
			formData.append('nonce', cfg.nonce);
			formData.append('api_key', apiKeyInput ? apiKeyInput.value.trim() : '');
			formData.append('channel_id', channelInput ? channelInput.value.trim() : '');

			try {
				const res = await fetch(cfg.ajaxUrl, { method: 'POST', body: formData, credentials: 'same-origin' });
				const json = await res.json();

				if (json && json.success) {
					resultBox.className = 'sswp-ajax-result is-success';
					resultBox.textContent = json.data?.message || 'Conexión exitosa.';
				} else {
					resultBox.className = 'sswp-ajax-result is-error';
					resultBox.textContent = json?.data?.message || cfg.i18n.networkError || 'Error.';
				}
			} catch {
				resultBox.className = 'sswp-ajax-result is-error';
				resultBox.textContent = cfg.i18n.networkError || 'Error de red.';
			} finally {
				btn.disabled = false;
			}
		});
	}

	/**
	 * Botón AJAX "Buscar actualizaciones ahora" desde GitHub.
	 */
	function initUpdateCheckButton() {
		const btn = document.getElementById('sswp-check-updates-btn');
		const resultBox = document.getElementById('sswp-update-check-result');
		const remoteVerEl = document.getElementById('sswp-remote-version');
		if (!btn || !resultBox) return;

		btn.addEventListener('click', async () => {
			btn.disabled = true;
			resultBox.hidden = false;
			resultBox.className = 'sswp-ajax-result';
			resultBox.textContent = cfg.i18n.checking || 'Consultando GitHub…';

			const formData = new FormData();
			formData.append('action', 'sswp_check_updates');
			formData.append('nonce', cfg.nonce);

			try {
				const res = await fetch(cfg.ajaxUrl, { method: 'POST', body: formData, credentials: 'same-origin' });
				const json = await res.json();

				if (json && json.success) {
					resultBox.className = 'sswp-ajax-result is-success';
					resultBox.textContent = json.data?.message || '';
					if (remoteVerEl && json.data?.status?.remote_version) {
						remoteVerEl.textContent = `v${json.data.status.remote_version}`;
					}
				} else {
					resultBox.className = 'sswp-ajax-result is-error';
					resultBox.textContent = json?.data?.message || cfg.i18n.networkError || 'Error.';
				}
			} catch {
				resultBox.className = 'sswp-ajax-result is-error';
				resultBox.textContent = cfg.i18n.networkError || 'Error de red.';
			} finally {
				btn.disabled = false;
			}
		});
	}

	/**
	 * Botones de copiado rápido para shortcodes.
	 */
	function initCopyButtons() {
		document.querySelectorAll('.sswp-copy-btn').forEach((btn) => {
			btn.addEventListener('click', async () => {
				const text = btn.dataset.copy || '';
				if (!text) return;

				try {
					if (navigator.clipboard && navigator.clipboard.writeText) {
						await navigator.clipboard.writeText(text);
					} else {
						const temp = document.createElement('textarea');
						temp.value = text;
						temp.setAttribute('readonly', '');
						temp.style.position = 'absolute';
						temp.style.left = '-9999px';
						document.body.appendChild(temp);
						temp.select();
						document.execCommand('copy');
						document.body.removeChild(temp);
					}

					btn.textContent = cfg.i18n.copied || '¡Copiado!';
					window.setTimeout(() => {
						btn.textContent = cfg.i18n.copy || 'Copiar';
					}, 1800);
				} catch {
					// Silenciar error si el navegador bloquea el portapapeles.
				}
			});
		});
	}

	document.addEventListener('DOMContentLoaded', () => {
		initTabs();
		initQuickLiveToggle();
		initPlatformAndUrlHelper();
		initColorPickersAndPreview();
		initYouTubeTestButton();
		initUpdateCheckButton();
		initCopyButtons();
	});
})();
