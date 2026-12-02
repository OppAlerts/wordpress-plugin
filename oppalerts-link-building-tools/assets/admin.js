/* OppAlerts Link Building Tools — Admin & Dashboard Widget Script */
(function () {
	const PALETTE = ['#2f6f68', '#3b6ea5', '#8a5417', '#7c4d8b', '#b5485d', '#3e7d47'];

	function renderChart(el) {
		const raw = el.getAttribute('data-series');
		if (!raw) {
			return;
		}
		let parsed;
		try {
			parsed = JSON.parse(raw);
		} catch (_) {
			return;
		}
		const hosts = Object.keys(parsed || {});
		if (!hosts.length) {
			el.innerHTML = '<p class="oa-muted" style="margin:12px 8px">No PageRank history cached yet. Click Refresh to load scores.</p>';
			return;
		}

		// Collect sorted union of months (last 12 crawl months for readability)
		const monthSet = new Set();
		hosts.forEach((h) => {
			Object.keys(parsed[h] || {}).forEach((m) => monthSet.add(m));
		});
		const allMonths = Array.from(monthSet).sort();
		const months = allMonths.slice(-12);
		if (!months.length) {
			el.innerHTML = '<p class="oa-muted" style="margin:12px 8px">No monthly PageRank scores found for the tracked domains.</p>';
			return;
		}

		const series = hosts.slice(0, PALETTE.length).map((h, i) => {
			const vals = months.map((m) => {
				const pt = (parsed[h] || {})[m];
				if (!pt) {
					return null;
				}
				return pt.domain !== null && pt.domain !== undefined ? Number(pt.domain) : null;
			});
			return { name: h, color: PALETTE[i], width: i === 0 ? 2.6 : 1.8, values: vals };
		});

		const nums = [];
		series.forEach((s) => s.values.forEach((v) => { if (v !== null) nums.push(v); }));
		if (!nums.length) {
			el.innerHTML = '<p class="oa-muted" style="margin:12px 8px">Tracked domains are not yet indexed in the web graph.</p>';
			return;
		}

		const minY = Math.max(0, Math.floor((Math.min.apply(null, nums) - 4) / 5) * 5);
		const maxY = Math.min(100, Math.ceil((Math.max.apply(null, nums) + 4) / 5) * 5);
		const spanY = Math.max(5, maxY - minY);

		const compact = el.getAttribute('data-compact') === 'true';
		const W = compact ? 480 : 780;
		const H = compact ? 165 : 230;
		const pad = { top: 14, right: 28, bottom: 26, left: 36 };
		const plotW = W - pad.left - pad.right;
		const plotH = H - pad.top - pad.bottom;

		const xFor = (i) => months.length === 1 ? pad.left + plotW / 2 : pad.left + (i / (months.length - 1)) * plotW;
		const yFor = (v) => pad.top + (1 - (v - minY) / spanY) * plotH;

		let grid = '';
		const step = spanY <= 20 ? 5 : 10;
		for (let t = minY; t <= maxY; t += step) {
			const y = yFor(t).toFixed(1);
			grid += `<line x1="${pad.left}" y1="${y}" x2="${W - pad.right}" y2="${y}" stroke="#dcdcde" stroke-dasharray="2 3" />`;
			grid += `<text x="${pad.left - 6}" y="${Number(y) + 3.5}" text-anchor="end" font-size="10" fill="#646970">${t}</text>`;
		}

		let xLabels = '';
		months.forEach((m, i) => {
			if (compact && months.length > 6 && (months.length - 1 - i) % 2 !== 0) {
				return;
			}
			xLabels += `<text x="${xFor(i).toFixed(1)}" y="${H - 6}" text-anchor="middle" font-size="10" fill="#646970">${m}</text>`;
		});

		let paths = '';
		series.forEach((s) => {
			const pts = [];
			let lastPt = null;
			s.values.forEach((v, i) => {
				if (v === null) {
					return;
				}
				const pt = `${xFor(i).toFixed(1)},${yFor(v).toFixed(1)}`;
				pts.push(pt);
				lastPt = { x: xFor(i).toFixed(1), y: yFor(v).toFixed(1) };
			});
			if (pts.length > 1) {
				paths += `<polyline fill="none" stroke="${s.color}" stroke-width="${s.width}" stroke-linecap="round" stroke-linejoin="round" points="${pts.join(' ')}" />`;
			}
			if (lastPt) {
				paths += `<circle cx="${lastPt.x}" cy="${lastPt.y}" r="3.5" fill="${s.color}" />`;
			}
		});

		let hitZones = '';
		const sliceW = months.length > 1 ? plotW / (months.length - 1) : plotW;
		months.forEach((_, i) => {
			const cx = xFor(i);
			hitZones += `<rect data-month-idx="${i}" x="${(cx - sliceW / 2).toFixed(1)}" y="${pad.top}" width="${sliceW.toFixed(1)}" height="${plotH}" fill="transparent" style="cursor:crosshair" />`;
		});

		el.innerHTML = `<svg viewBox="0 0 ${W} ${H}" role="img" aria-label="PageRank history chart">${grid}${xLabels}<line class="oa-hover-line" x1="0" y1="${pad.top}" x2="0" y2="${pad.top + plotH}" stroke="#2f6f68" stroke-width="1" stroke-dasharray="3 2" visibility="hidden" />${paths}${hitZones}</svg>`;

		const readoutId = el.getAttribute('data-readout');
		const readout = readoutId ? document.getElementById(readoutId) : null;
		const hoverLine = el.querySelector('.oa-hover-line');

		function setReadout(idx) {
			if (!readout) {
				return;
			}
			const parts = series.map((s) => {
				const v = s.values[idx];
				return `<strong style="color:${s.color}">${s.name}</strong> ${v !== null ? v : '-'}`;
			});
			readout.innerHTML = `<strong>${months[idx]}:</strong> ` + parts.join(' &nbsp;·&nbsp; ');
		}
		setReadout(months.length - 1);

		el.querySelectorAll('rect[data-month-idx]').forEach((rect) => {
			rect.addEventListener('mouseenter', () => {
				const idx = Number(rect.getAttribute('data-month-idx'));
				const cx = xFor(idx).toFixed(1);
				hoverLine.setAttribute('x1', cx);
				hoverLine.setAttribute('x2', cx);
				hoverLine.setAttribute('visibility', 'visible');
				setReadout(idx);
			});
		});
		el.addEventListener('mouseleave', () => {
			hoverLine.setAttribute('visibility', 'hidden');
			setReadout(months.length - 1);
		});
	}

	function initTabs() {
		document.querySelectorAll('[data-tab-group]').forEach((group) => {
			const buttons = group.querySelectorAll('[data-tab-target]');
			buttons.forEach((btn) => {
				btn.addEventListener('click', () => {
					const target = btn.getAttribute('data-tab-target');
					buttons.forEach((b) => b.classList.toggle('active', b === btn));
					const scope = group.closest('.oa-tab-scope') || document;
					scope.querySelectorAll('[data-tab-panel]').forEach((panel) => {
						panel.hidden = panel.getAttribute('data-tab-panel') !== target;
					});
				});
			});
		});
	}

	function initFilters() {
		const idxFilter = document.getElementById('oa-filter-index');
		const rows = document.querySelectorAll('#oa-prospects-tbody tr');
		if (!idxFilter || !rows.length) {
			return;
		}
		idxFilter.addEventListener('change', () => {
			const v = idxFilter.value;
			rows.forEach((tr) => {
				tr.hidden = v !== 'all' && tr.getAttribute('data-index') !== v;
			});
		});
	}

	function initPrSourceToggle() {
		const radios = document.querySelectorAll('input[name="pr_domain_source"]');
		const customBox = document.getElementById('oa-custom-pr-box');
		const campBox = document.getElementById('oa-campaign-pr-box');
		if (!radios.length || !customBox || !campBox) {
			return;
		}
		function sync() {
			const checked = document.querySelector('input[name="pr_domain_source"]:checked');
			const isCustom = checked && checked.value === 'custom';
			customBox.hidden = !isCustom;
			campBox.hidden = isCustom;
		}
		radios.forEach((r) => r.addEventListener('change', sync));
		sync();
	}

	function initConfirmDialogs() {
		const dlg = document.getElementById('oa-confirm-dialog');
		if (!dlg) {
			return;
		}
		const msgEl = dlg.querySelector('[data-dialog-msg]');
		const yesBtn = dlg.querySelector('[data-dialog-yes]');
		const noBtn = dlg.querySelector('[data-dialog-no]');
		let pendingForm = null;
		let pendingSubmitter = null;

		document.querySelectorAll('form[data-confirm]').forEach((form) => {
			form.addEventListener('submit', (e) => {
				if (form.dataset.confirmed === '1') {
					form.dataset.confirmed = '';
					return;
				}
				e.preventDefault();
				pendingForm = form;
				pendingSubmitter = e.submitter || null;
				msgEl.textContent = form.getAttribute('data-confirm') || 'Are you sure?';
				yesBtn.textContent = form.getAttribute('data-confirm-yes') || 'Continue';
				dlg.showModal();
			});
		});

		noBtn.addEventListener('click', () => {
			pendingForm = null;
			dlg.close();
		});
		yesBtn.addEventListener('click', () => {
			dlg.close();
			if (pendingForm) {
				pendingForm.dataset.confirmed = '1';
				if (pendingSubmitter && pendingForm.requestSubmit) {
					pendingForm.requestSubmit(pendingSubmitter);
				} else {
					pendingForm.submit();
				}
				pendingForm = null;
			}
		});
	}

	document.addEventListener('DOMContentLoaded', () => {
		document.querySelectorAll('.oa-pr-chart').forEach(renderChart);
		initTabs();
		initFilters();
		initPrSourceToggle();
		initConfirmDialogs();
	});
})();

