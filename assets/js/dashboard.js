(function () {
	'use strict';

	const SVG_NS = 'http://www.w3.org/2000/svg';

	// ---------------------------------------------------------------------
	// Utilities
	// ---------------------------------------------------------------------

	function pickStride(count) {
		if (count <= 12) return 1;
		if (count <= 20) return 2;
		if (count <= 45) return 3;
		if (count <= 70) return 5;
		if (count <= 120) return 10;
		return Math.ceil(count / 12);
	}

	function fmtInt(n) {
		return Number(n).toLocaleString();
	}

	function abbrev(n) {
		n = Number(n) || 0;
		if (n >= 1000000) return (Math.round(n / 100000) / 10).toString().replace(/\.0$/, '') + 'M';
		if (n >= 10000) return Math.round(n / 1000) + 'k';
		if (n >= 1000) return (Math.round(n / 100) / 10).toString().replace(/\.0$/, '') + 'k';
		return Math.round(n).toString();
	}

	function fmtDateShort(iso) {
		// Hour-mode keys arrive as "YYYY-MM-DD HH:00" — render as "HH:00".
		const hm = /^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2})$/.exec(iso || '');
		if (hm) return hm[4] + ':00';
		const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(iso || '');
		if (!m) return iso || '';
		const d = new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3]));
		return d.toLocaleDateString(undefined, { day: 'numeric', month: 'short' });
	}

	function fmtDateLong(iso) {
		const hm = /^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2})$/.exec(iso || '');
		if (hm) {
			const d = new Date(Number(hm[1]), Number(hm[2]) - 1, Number(hm[3]), Number(hm[4]));
			return d.toLocaleDateString(undefined, { weekday: 'short', day: 'numeric', month: 'short' }) + ' · ' + hm[4] + ':00';
		}
		const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(iso || '');
		if (!m) return iso || '';
		const d = new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3]));
		return d.toLocaleDateString(undefined, { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' });
	}

	function parseJsonAttr(el, attr) {
		const raw = el.getAttribute(attr);
		if (!raw) return null;
		try {
			return JSON.parse(raw);
		} catch (e) {
			return null;
		}
	}

	function tweenNumber(el, from, to, durationMs) {
		if (!el) return;
		durationMs = typeof durationMs === 'number' ? durationMs : 500;
		const reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
		if (reduce || durationMs <= 0) {
			el.textContent = abbrev(to);
			return;
		}
		const start = performance.now();
		const delta = to - from;
		function step(now) {
			const t = Math.min(1, (now - start) / durationMs);
			const eased = 1 - Math.pow(1 - t, 3);
			const v = Math.round(from + delta * eased);
			el.textContent = abbrev(v);
			if (t < 1) requestAnimationFrame(step);
		}
		requestAnimationFrame(step);
	}

	function runHeroTweens(root) {
		root.querySelectorAll('[data-va-tween]').forEach(function (el) {
			const target = parseInt(el.getAttribute('data-va-tween'), 10) || 0;
			if (target <= 0) return;
			tweenNumber(el, 0, target, 550);
		});
	}

	// ---------------------------------------------------------------------
	// VaChart — main daily bar chart.
	// ---------------------------------------------------------------------

	function VaChart(opts) {
		this.el = opts.el;
		this.data = Array.isArray(opts.data) ? opts.data : [];
		this.prior = Array.isArray(opts.prior) ? opts.prior : [];
		// Metric toggle: 'pv' | 'vis' | 'both'. Default 'both' for parity with
		// the existing behaviour.
		this.metric = (opts.metric === 'pv' || opts.metric === 'vis') ? opts.metric : 'both';
		this.tooltip = null;
		this.svg = null;
		this.render();
	}

	VaChart.prototype.setMetric = function (metric) {
		if (metric !== 'pv' && metric !== 'vis' && metric !== 'both') return;
		if (metric === this.metric) return;
		this.metric = metric;
		this.el.setAttribute('data-va-metric', metric);
		this.render();
	};

	VaChart.prototype.render = function () {
		if (!this.el || !this.data.length) return;

		const host = this.el;
		host.classList.add('va-chart-host-live');

		// Draw at the container's real width. This used to be a fixed 900-unit
		// viewBox with preserveAspectRatio="none", which meant the browser stretched
		// the whole chart horizontally to fill the card — on a wide screen that's a
		// ~1.4x distortion, and every axis label is SVG text, so the dates came out
		// visibly squashed sideways.
		const W = Math.max(320, Math.round(host.clientWidth || 900));
		const H = 280;
		const padL = 36, padR = 12, padT = 14, padB = 28;
		const innerW = W - padL - padR;
		const innerH = H - padT - padB;

		const n = this.data.length;

		// Scale to whichever series is on screen. Keying the axis off pageviews in
		// visitors-only mode squashed the visitor bars against a ceiling that
		// belonged to a metric the user wasn't looking at.
		const showsPv = this.metric === 'pv' || this.metric === 'both';
		const peak = (rows) => rows.reduce(
			(m, d) => Math.max(m, showsPv ? (d.pageviews | 0) : (d.visitors | 0)),
			0
		);
		const maxCur = peak(this.data);
		const maxPrv = this.prior.length ? peak(this.prior) : 0;
		const max = Math.max(1, maxCur, maxPrv);

		const yTicks = [0, max / 2, max];

		const slot = innerW / n;
		const barW = Math.max(2, slot * 0.72);
		const hasPrev = this.prior.length > 0;

		const svg = document.createElementNS(SVG_NS, 'svg');
		svg.setAttribute('class', 'va-chart-svg');
		svg.setAttribute('viewBox', '0 0 ' + W + ' ' + H);

		const gridG = document.createElementNS(SVG_NS, 'g');
		gridG.setAttribute('class', 'va-chart-grid');
		yTicks.forEach(function (v) {
			const y = padT + innerH - (v / max) * innerH;
			const line = document.createElementNS(SVG_NS, 'line');
			line.setAttribute('class', 'va-chart-gridline');
			line.setAttribute('x1', String(padL));
			line.setAttribute('x2', String(W - padR));
			line.setAttribute('y1', String(y));
			line.setAttribute('y2', String(y));
			gridG.appendChild(line);

			const label = document.createElementNS(SVG_NS, 'text');
			label.setAttribute('class', 'va-chart-axis-label');
			label.setAttribute('x', String(padL - 6));
			label.setAttribute('y', String(y + 3));
			label.setAttribute('text-anchor', 'end');
			label.textContent = abbrev(Math.round(v));
			gridG.appendChild(label);
		});
		svg.appendChild(gridG);

		// Prior period is reference data, so it gets a hairline at the level the
		// metric reached, not a bar. Drawn as a filled rect of the same width it
		// sat behind the current bar and towered over it on any day traffic fell,
		// which handed the silhouette to the series nobody is asking about.
		if (hasPrev) {
			const prvCount = this.prior.length;
			let d = '';
			for (let i = 0; i < prvCount; i++) {
				const row = this.prior[i];
				const v = showsPv ? (row.pageviews | 0) : (row.visitors | 0);
				if (v <= 0) continue;
				const h = (v / max) * innerH;
				const idx = Math.round((i / Math.max(1, prvCount - 1)) * (n - 1));
				const x = padL + idx * slot + (slot - barW) / 2;
				const y = padT + innerH - h;
				d += 'M' + x.toFixed(2) + ' ' + y.toFixed(2) + 'h' + barW.toFixed(2);
			}
			if ('' !== d) {
				const prvG = document.createElementNS(SVG_NS, 'g');
				prvG.setAttribute('class', 'va-chart-bars-prev');
				const path = document.createElementNS(SVG_NS, 'path');
				path.setAttribute('class', 'va-chart-prev-line');
				path.setAttribute('d', d);
				// The chart stretches to fit its host, so keep the hairline from
				// stretching with it.
				path.setAttribute('vector-effect', 'non-scaling-stroke');
				prvG.appendChild(path);
				svg.appendChild(prvG);
			}
		}

		const barsG = document.createElementNS(SVG_NS, 'g');
		barsG.setAttribute('class', 'va-chart-bars');
		const self = this;
		const showPv  = this.metric === 'pv'  || this.metric === 'both';
		const showVis = this.metric === 'vis' || this.metric === 'both';
		for (let i = 0; i < n; i++) {
			const pv = this.data[i].pageviews | 0;
			const vis = this.data[i].visitors | 0;
			const hPv  = pv  > 0 ? (pv  / max) * innerH : 0;
			const hVis = vis > 0 ? (vis / max) * innerH : 0;
			const x = padL + i * slot + (slot - barW) / 2;
			const yStart = padT + innerH;

			// Pageviews bar (lighter, rendered first so visitors overlays).
			const barPv = document.createElementNS(SVG_NS, 'rect');
			barPv.setAttribute('class', 'va-chart-bar va-chart-bar-pv' + (showPv ? '' : ' is-hidden'));
			barPv.setAttribute('x', String(x));
			barPv.setAttribute('y', String(yStart));
			barPv.setAttribute('width', String(barW));
			barPv.setAttribute('height', '0');
			barPv.setAttribute('rx', '2');
			barPv.setAttribute('data-idx', String(i));
			barPv.setAttribute('data-series', 'pv');

			// Visitors bar (darker, narrower, overlayed).
			const barVis = document.createElementNS(SVG_NS, 'rect');
			barVis.setAttribute('class', 'va-chart-bar va-chart-bar-vis' + (showVis ? '' : ' is-hidden'));
			barVis.setAttribute('x', String(x));
			barVis.setAttribute('y', String(yStart));
			barVis.setAttribute('width', String(barW));
			barVis.setAttribute('height', '0');
			barVis.setAttribute('rx', '2');
			barVis.setAttribute('data-idx', String(i));
			barVis.setAttribute('data-series', 'vis');

			const hit = document.createElementNS(SVG_NS, 'rect');
			hit.setAttribute('class', 'va-chart-bar-hit');
			hit.setAttribute('x', String(padL + i * slot));
			hit.setAttribute('y', String(padT));
			hit.setAttribute('width', String(slot));
			hit.setAttribute('height', String(innerH));
			hit.setAttribute('fill', 'transparent');
			hit.setAttribute('data-idx', String(i));

			barsG.appendChild(barPv);
			barsG.appendChild(barVis);
			barsG.appendChild(hit);

			hit.addEventListener('mouseenter', function (idx, pvEl, visEl) {
				return function () {
					self.showTooltip(idx, pvEl);
					pvEl.classList.add('is-hover');
					visEl.classList.add('is-hover');
				};
			}(i, barPv, barVis));
			hit.addEventListener('mouseleave', function (pvEl, visEl) {
				return function () {
					self.hideTooltip();
					pvEl.classList.remove('is-hover');
					visEl.classList.remove('is-hover');
				};
			}(barPv, barVis));
		}
		svg.appendChild(barsG);

		const axisG = document.createElementNS(SVG_NS, 'g');
		axisG.setAttribute('class', 'va-chart-axis-x');
		const stride = pickStride(n);
		for (let i = 0; i < n; i++) {
			const isEdge = i === 0 || i === n - 1;
			if (!isEdge && i % stride !== 0) continue;
			const x = padL + i * slot + slot / 2;
			const label = document.createElementNS(SVG_NS, 'text');
			label.setAttribute('class', 'va-chart-axis-label');
			label.setAttribute('x', String(x));
			label.setAttribute('y', String(H - 8));
			label.setAttribute('text-anchor', i === 0 ? 'start' : i === n - 1 ? 'end' : 'middle');
			label.textContent = fmtDateShort(this.data[i].date);
			axisG.appendChild(label);
		}
		svg.appendChild(axisG);

		host.textContent = '';
		host.appendChild(svg);

		const tip = document.createElement('div');
		tip.className = 'va-chart-tooltip';
		tip.setAttribute('role', 'tooltip');
		host.appendChild(tip);

		this.svg = svg;
		this.tooltip = tip;

		const bars = barsG.querySelectorAll('.va-chart-bar');
		requestAnimationFrame(function () {
			bars.forEach(function (rect) {
				const idx    = parseInt(rect.getAttribute('data-idx'), 10) || 0;
				const series = rect.getAttribute('data-series') || 'pv';
				const hidden = rect.classList.contains('is-hidden');
				const d      = self.data[idx] || {};
				const v      = (series === 'vis' ? (d.visitors | 0) : (d.pageviews | 0));
				const h      = (!hidden && v > 0) ? (v / max) * innerH : 0;
				const delay  = Math.min(300, n > 0 ? (idx / n) * 200 : 0);
				rect.style.transition = 'y 0.45s cubic-bezier(0.2,0.8,0.2,1) ' + delay + 'ms, height 0.45s cubic-bezier(0.2,0.8,0.2,1) ' + delay + 'ms';
				rect.setAttribute('height', String(h));
				rect.setAttribute('y', String(padT + innerH - h));
			});
		});
	};

	VaChart.prototype.showTooltip = function (idx, barEl) {
		if (!this.tooltip || !this.svg) return;
		const d = this.data[idx];
		if (!d) return;
		const prev = this.prior[idx];

		const parts = [
			'<div class="va-chart-tooltip-date">' + escapeHtml(fmtDateLong(d.date)) + '</div>',
			'<div class="va-chart-tooltip-row"><span class="va-dot pv"></span>' + escapeHtml(fmtInt(d.pageviews)) + ' pageviews</div>',
			'<div class="va-chart-tooltip-row"><span class="va-dot uv"></span>' + escapeHtml(fmtInt(d.visitors)) + ' visitors</div>'
		];
		if (prev) {
			parts.push('<div class="va-chart-tooltip-row"><span class="va-dot prv"></span>' + escapeHtml(fmtInt(prev.pageviews)) + ' prior</div>');
		}
		this.tooltip.innerHTML = parts.join('');

		const barRect = barEl.getBoundingClientRect();
		const hostRect = this.svg.parentNode.getBoundingClientRect();
		const cx = barRect.left + barRect.width / 2 - hostRect.left;
		const cy = barRect.top - hostRect.top;

		this.tooltip.style.left = cx + 'px';
		this.tooltip.style.top = cy + 'px';
		this.tooltip.classList.add('is-visible');
	};

	VaChart.prototype.hideTooltip = function () {
		if (this.tooltip) this.tooltip.classList.remove('is-visible');
	};

	function escapeHtml(s) {
		return String(s).replace(/[&<>"']/g, function (ch) {
			switch (ch) {
				case '&': return '&amp;';
				case '<': return '&lt;';
				case '>': return '&gt;';
				case '"': return '&quot;';
				default:  return '&#39;';
			}
		});
	}

	// ---------------------------------------------------------------------
	// Hero sparkline
	// ---------------------------------------------------------------------

	function renderHeroSparkline(host) {
		const data = parseJsonAttr(host, 'data-va-series');
		if (!Array.isArray(data) || data.length < 2) return;

		const W = 240, H = 40, pad = 2;
		const max = data.reduce(function (m, d) { return Math.max(m, d.pageviews | 0); }, 0) || 1;
		const step = (W - 2 * pad) / Math.max(1, data.length - 1);

		const coords = data.map(function (d, i) {
			const x = pad + i * step;
			const y = pad + (H - 2 * pad) - ((d.pageviews | 0) / max) * (H - 2 * pad);
			return [x.toFixed(2), y.toFixed(2)];
		});

		const line = coords.map(function (c) { return c[0] + ',' + c[1]; }).join(' ');
		let area = 'M ' + coords[0][0] + ' ' + (H - pad);
		coords.forEach(function (c) { area += ' L ' + c[0] + ' ' + c[1]; });
		area += ' L ' + coords[coords.length - 1][0] + ' ' + (H - pad) + ' Z';

		const svg = document.createElementNS(SVG_NS, 'svg');
		svg.setAttribute('viewBox', '0 0 ' + W + ' ' + H);
		svg.setAttribute('preserveAspectRatio', 'none');
		svg.setAttribute('aria-hidden', 'true');

		const areaEl = document.createElementNS(SVG_NS, 'path');
		areaEl.setAttribute('class', 'va-spark-area');
		areaEl.setAttribute('d', area);
		svg.appendChild(areaEl);

		const lineEl = document.createElementNS(SVG_NS, 'polyline');
		lineEl.setAttribute('class', 'va-spark-line');
		lineEl.setAttribute('points', line);
		svg.appendChild(lineEl);

		host.textContent = '';
		host.appendChild(svg);
	}

	// ---------------------------------------------------------------------
	// Custom-range panel toggle
	// ---------------------------------------------------------------------

	function wireCustomPanel(root) {
		const trigger = root.querySelector('[data-va-custom]');
		const panel = root.querySelector('[data-va-custom-panel]');
		if (!trigger || !panel) return;
		trigger.addEventListener('click', function (ev) {
			ev.preventDefault();
			if (panel.hasAttribute('hidden')) {
				panel.removeAttribute('hidden');
			} else {
				panel.setAttribute('hidden', '');
			}
		});
	}

	// Filter-chip bar — auto-submit on change so users don't have to reach
	// for an Apply button. <noscript> keeps the fallback button visible when
	// JS is off.
	function wireFilterBar(root) {
		const bar = root.querySelector('[data-va-filter-bar]');
		if (!bar) return;
		bar.querySelectorAll('[data-va-filter]').forEach(function (sel) {
			sel.addEventListener('change', function () { bar.submit(); });
		});
	}

	// ---------------------------------------------------------------------
	// Init
	// ---------------------------------------------------------------------

	function init() {
		const root = document.querySelector('.va-root');
		if (!root) return;

		wireCustomPanel(root);
		wireFilterBar(root);
		runHeroTweens(root);

		root.querySelectorAll('[data-va-hero-spark]').forEach(renderHeroSparkline);

		const chartEl = root.querySelector('[data-va-chart]');
		if (chartEl) {
			const data = parseJsonAttr(chartEl, 'data-va-series') || [];
			const prev = parseJsonAttr(chartEl, 'data-va-series-prev') || [];
			const metric = chartEl.getAttribute('data-va-metric') || 'both';
			if (data.length) {
				const chart = new VaChart({ el: chartEl, data: data, prior: prev, metric: metric });

				// The chart is drawn at the container's width, so it has to be
				// redrawn when that width changes. Without this it would keep the
				// width it happened to be built at.
				let resizeTimer = null;
				let lastWidth = chartEl.clientWidth;
				window.addEventListener('resize', function () {
					if (chartEl.clientWidth === lastWidth) return;
					window.clearTimeout(resizeTimer);
					resizeTimer = window.setTimeout(function () {
						lastWidth = chartEl.clientWidth;
						chart.render();
					}, 150);
				});

				// Wire up in-page metric toggle. Clicking any button re-renders
				// the chart without a page reload; the URL is also updated so
				// bookmarking + sharing the page preserves the view.
				root.querySelectorAll('.va-chart-metric-btn').forEach(function (btn) {
					btn.addEventListener('click', function (ev) {
						ev.preventDefault();
						const m = btn.getAttribute('data-va-metric');
						if (!m || m === chart.metric) return;
						chart.setMetric(m);
						root.querySelectorAll('.va-chart-metric-btn').forEach(function (b) {
							const active = (b === btn);
							b.classList.toggle('is-active', active);
							b.setAttribute('aria-pressed', active ? 'true' : 'false');
						});
						try {
							const url = new URL(window.location.href);
							url.searchParams.set('chart_metric', m);
							window.history.replaceState({}, '', url.toString());
						} catch (e) { /* IE/legacy — leave URL as-is. */ }
					});
				});
			}
		}
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}

	window.VireoAnalytics = window.VireoAnalytics || {};
	window.VireoAnalytics.Chart = VaChart;
	window.VireoAnalytics.tweenNumber = tweenNumber;
	window.VireoAnalytics.abbrev = abbrev;
})();
