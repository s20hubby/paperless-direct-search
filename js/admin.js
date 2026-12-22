// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later
(function () {
	'use strict';

	const APP = 'paperless_direct_search';
	// Literal t('paperless_direct_search', '…') calls so Nextcloud's translation tooling can extract them.
	const t = typeof window.t === 'function' ? window.t : (app, text) => text;

	function withConfirmation(callback) {
		const pc = window.OC && window.OC.PasswordConfirmation;
		if (pc && typeof pc.requirePasswordConfirmation === 'function') {
			pc.requirePasswordConfirmation(callback);
		} else {
			callback();
		}
	}

	function init() {
		const form = document.getElementById('pds-admin-form');
		const status = document.getElementById('pds-admin-status');
		if (!form || !status) {
			return;
		}
		form.addEventListener('submit', (event) => {
			event.preventDefault();
			const groups = document.getElementById('pds-groups').value
				.split('\n').map((g) => g.trim()).filter((g) => g !== '');
			const payload = {
				internalUrl: document.getElementById('pds-internal-url').value,
				publicUrl: document.getElementById('pds-public-url').value,
				allowLocal: document.getElementById('pds-allow-local').checked,
				groups,
				allowHttp: document.getElementById('pds-allow-http').checked,
			};
			withConfirmation(async () => {
				status.textContent = '';
				try {
					const response = await fetch(OC.generateUrl('/apps/paperless_direct_search/admin/settings'), {
						method: 'POST',
						credentials: 'same-origin',
						headers: {
							'Content-Type': 'application/json',
							requesttoken: OC.requestToken,
						},
						body: JSON.stringify(payload),
					});
					if (response.ok) {
						status.textContent = t('paperless_direct_search', 'Saved.');
					} else if (response.status === 403) {
						status.textContent = t('paperless_direct_search', 'Please confirm your password: reload the page and try again.');
					} else {
						let body = {};
						try {
							body = await response.json();
						} catch (e) {
							body = {};
						}
						if (body && body.code === 'http_not_confirmed') {
							status.textContent = t('paperless_direct_search', 'Please confirm the unencrypted connection (HTTP) or use an HTTPS address.');
						} else {
							status.textContent = t('paperless_direct_search', 'Invalid settings.');
						}
					}
				} catch (e) {
					status.textContent = t('paperless_direct_search', 'Saving failed.');
				}
			});
		});

		// The HTTP confirmation belongs to one address: editing the address withdraws it.
		const internalUrl = document.getElementById('pds-internal-url');
		const allowHttp = document.getElementById('pds-allow-http');
		if (internalUrl && allowHttp) {
			internalUrl.addEventListener('input', () => {
				allowHttp.checked = false;
			});
		}

		// Only now: without the submit handler nothing may be sent.
		const save = document.getElementById('pds-admin-save');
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
