// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

// Opens navigations to the Paperless link base in a new tab. Client-side
// convenience only: no requests, no DOM access, no token (S11).
(function () {
	'use strict'
	if (typeof window.navigation === 'undefined' || typeof window.OCP === 'undefined'
		|| !window.OCP.InitialState || typeof window.OCP.InitialState.loadState !== 'function') {
		return
	}
	let base
	try {
		base = new URL(window.OCP.InitialState.loadState('paperless_direct_search', 'link_base'))
	} catch (e) {
		return
	}
	if (base.protocol !== 'https:' && base.protocol !== 'http:') {
		return
	}
	const prefix = base.pathname.replace(/\/+$/, '') + '/documents'
	// The fallback flag stops the same-tab fallback below from being intercepted again.
	let fallback = false
	window.navigation.addEventListener('navigate', (event) => {
		if (fallback || !event.cancelable || event.navigationType !== 'push' || event.hashChange
			|| event.downloadRequest !== null || event.formData !== null) {
			return
		}
		let dest
		try {
			dest = new URL(event.destination.url)
		} catch (e) {
			return
		}
		if (dest.origin !== base.origin || (dest.pathname !== prefix && !dest.pathname.startsWith(prefix + '/'))) {
			return
		}
		event.preventDefault()
		// No 'noopener' feature: it would make window.open return null and hide a blocked
		// pop-up. The opener is therefore cleared by hand.
		const opened = window.open(dest.href, '_blank')
		if (opened) {
			opened.opener = null
		} else {
			fallback = true
			window.location.assign(dest.href)
		}
	})
})()
