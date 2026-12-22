// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later
(function () {
	'use strict';

	const APP = 'paperless_direct_search';
	// Literal t('paperless_direct_search', '…') calls so Nextcloud's translation tooling can extract them.
	const t = typeof window.t === 'function' ? window.t : (app, text) => text;

	const MESSAGES = {
		invalid_token: t('paperless_direct_search', 'The token was not accepted by Paperless.'),
		not_configured: t('paperless_direct_search', 'An administrator has not configured Paperless yet.'),
		unreachable: t('paperless_direct_search', 'Paperless could not be reached.'),
		not_logged_in: t('paperless_direct_search', 'You are not logged in.'),
		address_changed: t('paperless_direct_search', 'The server address has changed. Reload the page and check it before you enter your token.'),
	};

	const CONFIRM = t('paperless_direct_search', 'Please confirm your password: reload the page and try again.');

	function withConfirmation(callback) {
		const pc = window.OC && window.OC.PasswordConfirmation;
		if (pc && typeof pc.requirePasswordConfirmation === 'function') {
			pc.requirePasswordConfirmation(callback);
		} else {
			callback();
		}
	}

	async function call(method, payload, url = OC.generateUrl('/apps/paperless_direct_search/personal/token')) {
		const options = {
			method,
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				requesttoken: OC.requestToken,
			},
		};
		if (payload !== undefined) {
			options.body = JSON.stringify(payload);
		}
		const response = await fetch(url, options);
		let body = {};
		try {
			body = await response.json();
		} catch (e) {
			body = {};
		}
		return { ok: response.ok, status: response.status, body };
	}

	function init() {
		const form = document.getElementById('pds-personal-form');
		const input = document.getElementById('pds-token');
		const status = document.getElementById('pds-personal-status');
		const state = document.getElementById('pds-token-state');
		const del = document.getElementById('pds-delete');
		if (!form || !input || !status || !state || !del) {
			return;
		}

		const helpToggle = document.getElementById('pds-help-toggle');
		const helpBox = document.getElementById('pds-token-help');
		const reveal = document.getElementById('pds-token-reveal');

		function setHelp(open) {
			helpBox.hidden = !open;
			helpToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
		}

		if (helpToggle && helpBox) {
			helpToggle.addEventListener('click', () => {
				setHelp(helpBox.hidden);
			});
			const closeOnEscape = (event) => {
				if (event.key === 'Escape' && !helpBox.hidden) {
					setHelp(false);
					helpToggle.focus();
				}
			};
			helpToggle.addEventListener('keydown', closeOnEscape);
			helpBox.addEventListener('keydown', closeOnEscape);
		}

		function setReveal(shown) {
			input.type = shown ? 'text' : 'password';
			if (reveal) {
				const label = shown
					? t('paperless_direct_search', 'Hide token')
					: t('paperless_direct_search', 'Show token');
				reveal.setAttribute('aria-pressed', shown ? 'true' : 'false');
				reveal.setAttribute('aria-label', label);
				reveal.setAttribute('title', label);
			}
		}

		if (reveal) {
			reveal.addEventListener('click', () => {
				setReveal(input.type === 'password');
			});
		}

		function setBadge(kind) {
			state.classList.remove('pds-badge--ok', 'pds-badge--none', 'pds-badge--warn');
			state.classList.add('pds-badge', 'pds-badge--' + kind);
		}

		form.addEventListener('submit', (event) => {
			event.preventDefault();
			const token = input.value;
			const target = form.dataset.target || '';
			input.value = '';
			setReveal(false);
			withConfirmation(async () => {
				status.textContent = '';
				try {
					const result = await call('POST', { token, target });
					if (result.ok) {
						setBadge('ok');
						state.textContent = t('paperless_direct_search', 'A token is saved.');
						status.textContent = t('paperless_direct_search', 'Saved.');
					} else {
						const code = result.body && result.body.code;
						if (result.status === 403 && code !== 'not_allowed') {
							status.textContent = t('paperless_direct_search', 'Please confirm your password: reload the page and try again.');
						} else if (code === 'not_allowed') {
							status.textContent = t('paperless_direct_search', 'You are not allowed to use Paperless search.');
						} else if (Object.prototype.hasOwnProperty.call(MESSAGES, code)) {
							status.textContent = MESSAGES[code];
						} else {
							status.textContent = t('paperless_direct_search', 'Saving failed.');
						}
					}
				} catch (e) {
					status.textContent = t('paperless_direct_search', 'Saving failed.');
				}
			});
		});

		del.addEventListener('click', async () => {
			status.textContent = '';
			try {
				const result = await call('DELETE');
				if (result.ok) {
					input.value = '';
					setBadge('none');
					setReveal(false);
					state.textContent = t('paperless_direct_search', 'No token saved.');
					status.textContent = t('paperless_direct_search', 'Token removed.');
				} else {
					status.textContent = result.status === 403 ? CONFIRM : t('paperless_direct_search', 'Removing failed.');
				}
			} catch (e) {
				status.textContent = t('paperless_direct_search', 'Removing failed.');
			}
		});

		const autoSearch = document.getElementById('pds-auto-search');
		const searchStatus = document.getElementById('pds-search-status');

		if (autoSearch && searchStatus) {
			autoSearch.addEventListener('change', async () => {
				const wanted = autoSearch.checked;
				autoSearch.disabled = true;
				searchStatus.textContent = '';
				try {
					const url = OC.generateUrl('/apps/paperless_direct_search/personal/preferences');
					const result = await call('POST', { autoSearch: wanted }, url);
					if (result.ok) {
						searchStatus.textContent = t('paperless_direct_search', 'Saved.');
					} else {
						autoSearch.checked = !wanted;
						searchStatus.textContent = t('paperless_direct_search', 'Saving failed.');
					}
				} catch (e) {
					autoSearch.checked = !wanted;
					searchStatus.textContent = t('paperless_direct_search', 'Saving failed.');
				} finally {
					autoSearch.disabled = false;
				}
			});
			autoSearch.disabled = false;
		}

		// Only now: every handler is attached, so nothing can be sent without them.
		input.disabled = false;
		del.disabled = false;
		if (reveal) {
			reveal.disabled = false;
		}
		const save = document.getElementById('pds-token-save');
		if (save) {
			save.disabled = false;
		}
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
