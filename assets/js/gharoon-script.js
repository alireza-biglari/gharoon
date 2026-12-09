(function () {
	'use strict';

	function buildSparklineSvg(points, trendClass) {
		var pts = Array.isArray(points)
			? points.map(Number).filter(function (v) { return isFinite(v) && v > 0; })
			: [];
		if (pts.length < 2) {
			pts = pts.length === 1 ? [pts[0], pts[0]] : [1, 1];
		}

		var width = 30;
		var height = 12;
		var pad = 2;
		var min = Math.min.apply(null, pts);
		var max = Math.max.apply(null, pts);
		var range = (max - min) > 0 ? (max - min) : 1;
		var step = (width - 2 * pad) / (pts.length - 1);

		var coords = pts.map(function (val, i) {
			var x = Math.round((pad + i * step) * 10) / 10;
			var y = max === min
				? Math.round((height / 2) * 10) / 10
				: Math.round((height - pad - (((val - min) / range) * (height - 2 * pad))) * 10) / 10;
			return x + ',' + y;
		});

		var stroke = '#94a3b8';
		if (trendClass === 'gharoon-up') {
			stroke = '#22c55e';
		} else if (trendClass === 'gharoon-down') {
			stroke = '#ef4444';
		}

		var ns = 'http://www.w3.org/2000/svg';
		var svg = document.createElementNS(ns, 'svg');
		svg.setAttribute('width', String(width));
		svg.setAttribute('height', String(height));
		svg.setAttribute('viewBox', '0 0 ' + width + ' ' + height);
		svg.setAttribute('fill', 'none');
		svg.setAttribute('aria-hidden', 'true');

		var polyline = document.createElementNS(ns, 'polyline');
		polyline.setAttribute('fill', 'none');
		polyline.setAttribute('stroke', stroke);
		polyline.setAttribute('stroke-width', '1.6');
		polyline.setAttribute('stroke-linecap', 'round');
		polyline.setAttribute('stroke-linejoin', 'round');
		polyline.setAttribute('points', coords.join(' '));

		svg.appendChild(polyline);
		return svg;
	}

	document.addEventListener('DOMContentLoaded', function () {
		var bar = document.getElementById('gharoon-global-bar');
		if (bar) {
			if (sessionStorage.getItem('gharoon_bar_closed') === '1') {
				bar.classList.add('gharoon-hidden');
				document.body.classList.remove('gharoon-has-top-bar', 'gharoon-has-bottom-bar');
			}

			var closeBtn = bar.querySelector('.gharoon-close-btn');
			if (closeBtn) {
				closeBtn.addEventListener('click', function () {
					bar.classList.add('gharoon-hidden');
					document.body.classList.remove('gharoon-has-top-bar', 'gharoon-has-bottom-bar');
					sessionStorage.setItem('gharoon_bar_closed', '1');
				});
			}
		}

		if (typeof gharoonConfig === 'undefined' || !gharoonConfig.refreshSec || gharoonConfig.refreshSec <= 0) {
			return;
		}

		var intervalMs = Math.max(15, Number(gharoonConfig.refreshSec) || 60) * 1000;
		var inFlight = false;

		function hasVisibleTarget() {
			var barVisible = bar && !bar.classList.contains('gharoon-hidden');
			var hasShortcode = document.querySelector('.gharoon-shortcode-wrap') !== null;
			return Boolean(barVisible || hasShortcode);
		}

		setInterval(function () {
			if (document.hidden || inFlight || !hasVisibleTarget()) {
				return;
			}

			inFlight = true;
			var formData = new FormData();
			formData.append('action', 'gharoon_get_prices');

			fetch(gharoonConfig.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				body: formData
			})
				.then(function (res) {
					if (!res.ok) {
						throw new Error('HTTP ' + res.status);
					}
					return res.json();
				})
				.then(function (response) {
					if (!response || !response.success || !response.data) {
						return;
					}
					var data = response.data;
					['gold_18k', 'coin', 'silver', 'usd', 'btc'].forEach(function (key) {
						if (typeof data[key] !== 'undefined') {
							var nodes = document.querySelectorAll('[data-gharoon-price="' + key + '"]');
							nodes.forEach(function (el) {
								el.textContent = data[key];
							});
						}
						if (data.changes && data.changes[key]) {
							var chNodes = document.querySelectorAll('[data-gharoon-change="' + key + '"]');
							chNodes.forEach(function (el) {
								el.textContent = data.changes[key].text;
								el.classList.remove('gharoon-up', 'gharoon-down', 'gharoon-flat');
								el.classList.add(data.changes[key].class);
							});
						}
						if (data.sparkline_points && Array.isArray(data.sparkline_points[key])) {
							var trendCls = (data.changes && data.changes[key] && data.changes[key].class) ? data.changes[key].class : 'gharoon-flat';
							var spNodes = document.querySelectorAll('[data-gharoon-spark="' + key + '"]');
							spNodes.forEach(function (el) {
								el.textContent = '';
								el.appendChild(buildSparklineSvg(data.sparkline_points[key], trendCls));
							});
						}
					});

					var timeNodes = document.querySelectorAll('[data-gharoon-time]');
					timeNodes.forEach(function (el) {
						el.textContent = data.updated_at;
					});

					if (data.status && data.status.class) {
						var statusNodes = document.querySelectorAll('[data-gharoon-status]');
						statusNodes.forEach(function (el) {
							el.classList.remove('gharoon-status-live', 'gharoon-status-delayed', 'gharoon-status-unavailable');
							el.classList.add(data.status.class);
							if (data.status.title) {
								el.setAttribute('title', data.status.title);
							}
							var labelEl = el.querySelector('.gharoon-status-text');
							if (labelEl && data.status.label) {
								labelEl.textContent = data.status.label;
							}
						});
					}
				})
				.catch(function () {
					// خطای شبکه نادیده گرفته می‌شود تا در بروزرسانی بعدی اصلاح شود
				})
				.finally(function () {
					inFlight = false;
				});
		}, intervalMs);
	});
})();
