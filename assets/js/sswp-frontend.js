/**
 * SocialStreamWP - Lógica Frontend (Vanilla JS ES6+):
 * 1. Cuenta regresiva precisa por segundo.
 * 2. Cierre temporal de la barra flotante con sessionStorage.
 * 3. Polling ligero al endpoint REST cuando la pestaña está visible.
 */
(() => {
	'use strict';

	const cfg = window.sswpFrontend || {
		restUrl: '',
		pollInterval: 60000,
		initialIsLive: false,
		i18n: { live: 'EN VIVO', offline: 'OFFLINE', startingNow: '¡La transmisión está comenzando!' },
	};

	const STORAGE_DISMISS_KEY = 'sswp_floating_bar_dismissed';

	/**
	 * Formatea un entero con 2 dígitos mínimos.
	 *
	 * @param {number} num
	 * @returns {string}
	 */
	function pad2(num) {
		return String(Math.max(0, Math.floor(num))).padStart(2, '0');
	}

	/**
	 * Inicializa el cierre temporal de la barra flotante persistido en sessionStorage.
	 */
	function initFloatingBar() {
		const bar = document.getElementById('sswp-floating-bar');
		const closeBtn = document.getElementById('sswp-floating-bar-close');
		if (!bar) return;

		try {
			if (sessionStorage.getItem(STORAGE_DISMISS_KEY) === '1') {
				bar.classList.add('is-dismissed');
			}
		} catch {
			// Ignorar si sessionStorage no está disponible.
		}

		if (closeBtn) {
			closeBtn.addEventListener('click', () => {
				bar.classList.add('is-dismissed');
				try {
					sessionStorage.setItem(STORAGE_DISMISS_KEY, '1');
				} catch {
					// Ignorar en modo privado estricto.
				}
			});
		}
	}

	/**
	 * Inicializa todas las tarjetas de cuenta regresiva presentes en la página.
	 */
	function initCountdowns() {
		const cards = document.querySelectorAll('[data-sswp-countdown="1"]');
		if (!cards.length) return;

		function tickCard(card) {
			const targetTs = parseInt(card.dataset.targetTs || '0', 10);
			if (!targetTs) return false;

			const nowSec = Math.floor(Date.now() / 1000);
			const diff = targetTs - nowSec;

			const daysEl = card.querySelector('[data-unit="days"]');
			const hoursEl = card.querySelector('[data-unit="hours"]');
			const minsEl = card.querySelector('[data-unit="minutes"]');
			const secsEl = card.querySelector('[data-unit="seconds"]');
			const finishedMsg = card.querySelector('.sswp-countdown-finished-msg');

			if (diff <= 0) {
				if (daysEl) daysEl.textContent = '00';
				if (hoursEl) hoursEl.textContent = '00';
				if (minsEl) minsEl.textContent = '00';
				if (secsEl) secsEl.textContent = '00';
				if (finishedMsg) {
					finishedMsg.textContent = cfg.i18n.startingNow || '¡La transmisión está comenzando!';
					finishedMsg.hidden = false;
				}
				return false;
			}

			const days = Math.floor(diff / 86400);
			const hours = Math.floor((diff % 86400) / 3600);
			const minutes = Math.floor((diff % 3600) / 60);
			const seconds = diff % 60;

			if (daysEl) daysEl.textContent = pad2(days);
			if (hoursEl) hoursEl.textContent = pad2(hours);
			if (minsEl) minsEl.textContent = pad2(minutes);
			if (secsEl) secsEl.textContent = pad2(seconds);

			return true;
		}

		cards.forEach((card) => {
			if (tickCard(card)) {
				const timerId = window.setInterval(() => {
					const keepGoing = tickCard(card);
					if (!keepGoing) {
						window.clearInterval(timerId);
						pollLiveStatus();
					}
				}, 1000);
			}
		});
	}

	/**
	 * Actualiza badges y barra flotante con el estado remoto recibido del endpoint REST.
	 *
	 * @param {object} data
	 */
	function applyRemoteStatus(data) {
		if (!data || typeof data.is_live !== 'boolean') return;

		const isLive = data.is_live;

		// Actualizar badges [socialstreamwp_status].
		document.querySelectorAll('[data-sswp-status-badge="1"]').forEach((badge) => {
			badge.classList.toggle('is-live', isLive);
			badge.classList.toggle('is-offline', !isLive);
			const labelEl = badge.querySelector('.sswp-status-label');
			if (labelEl) {
				labelEl.textContent = isLive
					? badge.dataset.liveText || cfg.i18n.live || 'EN VIVO'
					: badge.dataset.offlineText || cfg.i18n.offline || 'OFFLINE';
			}
		});

		// Actualizar barra flotante si existe en el DOM.
		const bar = document.getElementById('sswp-floating-bar');
		if (bar) {
			if (!isLive || !data.floating_bar_enabled) {
				bar.hidden = true;
			} else {
				bar.hidden = false;
				const titleEl = bar.querySelector('.sswp-floating-bar-title');
				if (titleEl && data.title) {
					titleEl.textContent = data.title;
				}
			}
		}
	}

	/**
	 * Consulta ligera de estado al endpoint REST (solo cuando la pestaña está activa).
	 */
	async function pollLiveStatus() {
		if (!cfg.restUrl || document.hidden) return;

		try {
			const res = await fetch(cfg.restUrl, {
				method: 'GET',
				headers: { Accept: 'application/json' },
				cache: 'no-store',
			});
			if (!res.ok) return;
			const data = await res.json();
			applyRemoteStatus(data);
		} catch {
			// Silenciar errores transitorios de red en polling en segundo plano.
		}
	}

	/**
	 * Inicia el intervalo de polling ligero.
	 */
	function initPolling() {
		if (!cfg.restUrl) return;
		const interval = Math.max(30000, parseInt(String(cfg.pollInterval || 60000), 10));
		window.setInterval(pollLiveStatus, interval);
	}

	document.addEventListener('DOMContentLoaded', () => {
		initFloatingBar();
		initCountdowns();
		initPolling();
	});
})();
