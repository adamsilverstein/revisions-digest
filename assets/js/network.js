/**
 * Revisions Digest network dashboard widget.
 *
 * Loads the summaries of sites whose digest was not cached when the page
 * rendered, one site at a time so the network is never asked to build every
 * digest at once.
 *
 * @package
 */

(function () {
	'use strict';

	const data = window.revisionsDigestNetwork;

	/**
	 * Show the empty message when no site has anything to show.
	 *
	 * @param {Element} widget Widget container.
	 */
	function updateEmptyState(widget) {
		const empty = widget.querySelector('.revisions-digest-empty');
		if (empty) {
			empty.hidden =
				widget.querySelector('.revisions-digest-network-site') !== null;
		}
	}

	/**
	 * Replace a placeholder with its site's summary.
	 *
	 * @param {Element} placeholder Pending site element.
	 * @return {Promise} Resolves once the placeholder is replaced.
	 */
	function loadSite(placeholder) {
		const body = new window.FormData();
		body.append('action', data.action);
		body.append('nonce', data.nonce);
		body.append('site_id', placeholder.dataset.siteId);

		return window
			.fetch(data.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				body,
			})
			.then(function (response) {
				return response.json();
			})
			.then(function (json) {
				if (!json || !json.success) {
					throw new Error('failed');
				}
				const template = document.createElement('template');
				template.innerHTML = json.data.html;
				placeholder.replaceWith(template.content);
			})
			.catch(function () {
				placeholder.classList.remove('is-pending');
				placeholder.classList.add('is-error');
				placeholder.textContent = data.i18n.error;
			});
	}

	/**
	 * Load every pending site in turn.
	 */
	function init() {
		const widget = document.querySelector('.revisions-digest-network');
		if (!widget || !data) {
			return;
		}

		const pending = Array.prototype.slice.call(
			widget.querySelectorAll('.revisions-digest-network-site.is-pending')
		);

		pending
			.reduce(function (chain, placeholder) {
				return chain.then(function () {
					return loadSite(placeholder);
				});
			}, Promise.resolve())
			.then(function () {
				updateEmptyState(widget);
			});
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
