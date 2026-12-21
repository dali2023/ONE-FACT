/* ==========================================================================
   ONE FACT — Interactions front
   ========================================================================== */
(function () {
    'use strict';

    const $ = (sel, root = document) => root.querySelector(sel);
    const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));
    const csrfToken = () => $('meta[name="csrf-token"]')?.getAttribute('content') || '';
    const currency = () => $('meta[name="app-currency"]')?.getAttribute('content') || 'EUR';
    const decimalsSetting = () => {
        const n = parseInt($('meta[name="app-decimals"]')?.getAttribute('content') || '2', 10);
        return Number.isFinite(n) && n >= 0 && n <= 4 ? n : 2;
    };
    const roundingSetting = () => $('meta[name="app-rounding"]')?.getAttribute('content') || 'half_up';
    const currencySymbols = { EUR: '€', USD: '$', GBP: '£', TND: 'DT', XOF: 'FCFA', XAF: 'FCFA', MAD: 'DH', CHF: 'CHF', CAD: '$ CA' };
    const symbol = () => currencySymbols[currency()] || currency();

    const debounce = (fn, delay = 200) => {
        let timer;
        return (...args) => {
            clearTimeout(timer);
            timer = setTimeout(() => fn(...args), delay);
        };
    };
    const toNumber = (value) => {
        if (typeof value === 'number') return value;
        const n = parseFloat(String(value ?? '').replace(/\s|\u202f|\u00a0/g, '').replace(',', '.'));
        return Number.isFinite(n) ? n : 0;
    };
    const roundAmount = (value) => {
        const d = decimalsSetting();
        const factor = Math.pow(10, d);
        const n = toNumber(value);
        const sign = n < 0 ? -1 : 1;
        const x = Math.abs(n) * factor;
        let r;
        switch (roundingSetting()) {
            case 'half_even': {
                const floor = Math.floor(x + 1e-9);
                const diff = x - floor;
                if (Math.abs(diff - 0.5) < 1e-7) r = floor % 2 === 0 ? floor : floor + 1;
                else r = Math.round(x);
                break;
            }
            case 'up': r = Math.ceil(x - 1e-9); break;
            case 'down': r = Math.floor(x + 1e-9); break;
            default: r = Math.round(x);
        }
        const out = sign * r / factor;
        return out === 0 ? 0 : out;
    };
    const toleranceAmount = () => 0.5 * Math.pow(10, -decimalsSetting());
    const fmtFixed = (value) => roundAmount(value).toFixed(decimalsSetting());
    const fmtMoney = (value) => roundAmount(value).toLocaleString('fr-FR', { minimumFractionDigits: decimalsSetting(), maximumFractionDigits: decimalsSetting() }) + '\u00a0' + symbol();
    const fmtNum = (value, digits = decimalsSetting()) => toNumber(value).toLocaleString('fr-FR', { minimumFractionDigits: digits, maximumFractionDigits: digits });
    const fmtQty = (value) => {
        const n = toNumber(value);
        return (Math.round(n * 1000) / 1000).toLocaleString('fr-FR', { maximumFractionDigits: 3 });
    };
    const escapeHtml = (str) => String(str ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const refreshIcons = () => { if (window.lucide && typeof window.lucide.createIcons === 'function') window.lucide.createIcons(); };

    /* ----------------------------------------------------------------------
       Toasts
       ---------------------------------------------------------------------- */
    const toastIcons = { success: 'check-circle-2', error: 'x-circle', warning: 'alert-triangle', info: 'info' };
    function showToast(message, type = 'info', timeout = 5200) {
        const stack = $('#toastStack');
        if (!stack) return;
        const el = document.createElement('div');
        el.className = `toast toast-${type}`;
        el.setAttribute('data-toast', '');
        el.innerHTML = `<span class="toast-icon"><i data-lucide="${toastIcons[type] || 'info'}"></i></span>
            <span class="toast-message">${escapeHtml(message)}</span>
            <button type="button" class="toast-close" data-toast-close aria-label="Fermer"><i data-lucide="x"></i></button>`;
        stack.appendChild(el);
        refreshIcons();
        const remove = () => {
            if (!el.isConnected) return;
            el.classList.add('is-leaving');
            setTimeout(() => el.remove(), 220);
        };
        el.querySelector('[data-toast-close]')?.addEventListener('click', remove);
        if (timeout > 0) setTimeout(remove, timeout);
    }
    window.ofToast = showToast;
    window.ofMoney = fmtMoney;

    function initToasts() {
        $$('[data-toast]').forEach((toast) => {
            const type = Array.from(toast.classList).find((c) => c.startsWith('toast-'))?.replace('toast-', '') || 'info';
            const close = () => {
                if (!toast.isConnected) return;
                toast.classList.add('is-leaving');
                setTimeout(() => toast.remove(), 220);
            };
            toast.querySelector('[data-toast-close]')?.addEventListener('click', close);
            if (type === 'error') return;
            setTimeout(close, type === 'success' ? 6000 : 7500);
        });
    }

    /* ----------------------------------------------------------------------
       Sidebar (mobile) & navigation groups
       ---------------------------------------------------------------------- */
    function initSidebar() {
        const sidebar = $('#sidebar');
        const backdrop = $('#sidebarBackdrop');
        const toggle = $('#sidebarToggle');
        if (!sidebar) return;
        const close = () => { sidebar.classList.remove('open'); backdrop?.classList.remove('show'); };
        toggle?.addEventListener('click', () => {
            sidebar.classList.toggle('open');
            backdrop?.classList.toggle('show', sidebar.classList.contains('open'));
        });
        backdrop?.addEventListener('click', close);
        document.addEventListener('keydown', (e) => { if (e.key === 'Escape') close(); });

        $$('[data-nav-group] > .nav-group-toggle').forEach((btn) => {
            btn.addEventListener('click', () => {
                const group = btn.closest('[data-nav-group]');
                const open = group.classList.toggle('is-open');
                btn.setAttribute('aria-expanded', open ? 'true' : 'false');
            });
        });
    }

    /* ----------------------------------------------------------------------
       Dropdowns
       ---------------------------------------------------------------------- */
    function initDropdowns() {
        const closeAll = (except) => {
            $$('[data-dropdown].open').forEach((dd) => { if (dd !== except) dd.classList.remove('open'); });
        };
        $$('[data-dropdown]').forEach((dd) => {
            const toggle = dd.querySelector('[data-dropdown-toggle]');
            if (!toggle) return;
            toggle.addEventListener('click', (e) => {
                e.preventDefault();
                e.stopPropagation();
                const willOpen = !dd.classList.contains('open');
                closeAll(dd);
                dd.classList.toggle('open', willOpen);
            });
            dd.querySelector('.dropdown-menu')?.addEventListener('click', (e) => {
                if (e.target.closest('a.dropdown-item')) dd.classList.remove('open');
            });
        });
        document.addEventListener('click', (e) => {
            if (!e.target.closest('[data-dropdown]')) closeAll(null);
        });
    }

    /* ----------------------------------------------------------------------
       Modals
       ---------------------------------------------------------------------- */
    function openModal(id) {
        const overlay = document.getElementById(id);
        if (!overlay) return;
        overlay.hidden = false;
        document.body.style.overflow = 'hidden';
        overlay.querySelector('input:not([type="hidden"]), select, textarea, button')?.focus();
    }
    function closeModal(overlay) {
        if (!overlay) return;
        overlay.hidden = true;
        if (!$$('.modal-overlay:not([hidden])').length) document.body.style.overflow = '';
    }
    function initModals() {
        $$('.modal-overlay').forEach((overlay) => {
            overlay.addEventListener('mousedown', (e) => { if (e.target === overlay) closeModal(overlay); });
            $$('[data-modal-close]', overlay).forEach((btn) => btn.addEventListener('click', () => closeModal(overlay)));
        });
        document.addEventListener('click', (e) => {
            const opener = e.target.closest('[data-modal-open]');
            if (!opener) return;
            e.preventDefault();
            openModal(opener.getAttribute('data-modal-open'));
        });
        document.addEventListener('keydown', (e) => {
            if (e.key !== 'Escape') return;
            $$('.modal-overlay:not([hidden])').forEach(closeModal);
        });
    }
    window.ofOpenModal = openModal;
    window.ofCloseModal = closeModal;

    /* ----------------------------------------------------------------------
       Confirmations & copy
       ---------------------------------------------------------------------- */
    function initConfirm() {
        document.addEventListener('submit', (e) => {
            const form = e.target;
            if (!(form instanceof HTMLFormElement)) return;
            const message = form.getAttribute('data-confirm') || form.querySelector('[data-confirm-trigger]:checked')?.getAttribute('data-confirm');
            if (message && !window.confirm(message)) {
                e.preventDefault();
                e.stopPropagation();
            }
        }, true);
        document.addEventListener('click', (e) => {
            const btn = e.target.closest('[data-confirm-click]');
            if (btn && !window.confirm(btn.getAttribute('data-confirm-click'))) {
                e.preventDefault();
                e.stopPropagation();
            }
        }, true);
    }

    async function copyText(text) {
        try {
            if (navigator.clipboard && window.isSecureContext) {
                await navigator.clipboard.writeText(text);
            } else {
                const ta = document.createElement('textarea');
                ta.value = text;
                ta.style.position = 'fixed';
                ta.style.opacity = '0';
                document.body.appendChild(ta);
                ta.select();
                document.execCommand('copy');
                ta.remove();
            }
            showToast('Copié dans le presse-papiers.', 'success', 2600);
        } catch (err) {
            showToast('Impossible de copier automatiquement. Sélectionnez le texte manuellement.', 'warning');
        }
    }
    function initCopy() {
        document.addEventListener('click', (e) => {
            const btn = e.target.closest('[data-copy]');
            if (!btn) return;
            let text = btn.getAttribute('data-copy');
            const targetSel = btn.getAttribute('data-copy-target');
            if (targetSel) {
                const target = $(targetSel);
                text = target ? (target.value !== undefined ? target.value : target.textContent) : '';
            }
            if (text) copyText(text.trim());
        });
    }

    /* ----------------------------------------------------------------------
       Auto-submit filters & password reveal
       ---------------------------------------------------------------------- */
    function initAutoSubmit() {
        $$('[data-auto-submit]').forEach((field) => {
            field.addEventListener('change', () => field.form?.requestSubmit ? field.form.requestSubmit() : field.form?.submit());
        });
        $$('[data-password-toggle]').forEach((btn) => {
            btn.addEventListener('click', () => {
                const input = document.getElementById(btn.getAttribute('data-password-toggle'));
                if (!input) return;
                input.type = input.type === 'password' ? 'text' : 'password';
                const icon = btn.querySelector('[data-lucide], svg');
                if (icon) {
                    icon.outerHTML = `<i data-lucide="${input.type === 'password' ? 'eye' : 'eye-off'}"></i>`;
                    refreshIcons();
                }
            });
        });
    }

    /* ----------------------------------------------------------------------
       Command palette (Ctrl+K)
       ---------------------------------------------------------------------- */
    function initPalette() {
        const overlay = $('#commandPalette');
        const input = $('#paletteInput');
        const results = $('#paletteResults');
        const source = $('#paletteCommands');
        if (!overlay || !input || !results || !source) return;

        const staticItems = $$('[data-palette-item]', source).map((el) => ({
            group: el.dataset.group || 'Navigation',
            icon: el.dataset.icon || 'arrow-right',
            label: el.dataset.label || '',
            meta: el.dataset.meta || '',
            url: el.dataset.url || '#',
        }));
        const state = { items: [], filtered: [], selected: 0, requestId: 0, lastQuery: '' };
        const normalize = (s) => String(s || '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '');

        function render() {
            const items = state.filtered;
            if (!items.length) {
                results.innerHTML = `<div class="palette-empty">${state.lastQuery ? 'Aucun résultat pour « ' + escapeHtml(state.lastQuery) + ' ».' : 'Tapez pour rechercher un client, un article, un document ou une commande.'}</div>`;
                return;
            }
            let html = '';
            let currentGroup = null;
            items.forEach((item, idx) => {
                if (item.group !== currentGroup) {
                    if (idx > 0) html += '</div>';
                    currentGroup = item.group;
                    html += `<div class="palette-group">${escapeHtml(currentGroup)}</div><div class="palette-group-items">`;
                }
                html += `<button type="button" class="palette-item${idx === state.selected ? ' is-selected' : ''}" data-index="${idx}">
                    <span class="palette-icon"><i data-lucide="${escapeHtml(item.icon || 'arrow-right')}"></i></span>
                    <span class="palette-text"><strong>${escapeHtml(item.label)}</strong><small>${escapeHtml(item.meta || '')}</small></span>
                </button>`;
            });
            html += '</div>';
            results.innerHTML = html;
            refreshIcons();
            const sel = results.querySelector('.palette-item.is-selected');
            if (sel) sel.scrollIntoView({ block: 'nearest' });
        }

        function updateFiltered(q, dynamicItems = []) {
            const needle = normalize(q);
            if (!needle) {
                state.items = staticItems;
            } else {
                const local = staticItems
                    .map((item) => ({ item, score: paletteScore(item, needle) }))
                    .filter((x) => x.score > 0)
                    .sort((a, b) => b.score - a.score)
                    .map((x) => x.item);
                const seen = new Set();
                const merged = [];
                [...local, ...dynamicItems].forEach((item) => {
                    const key = item.url + '|' + item.label;
                    if (!seen.has(key)) { seen.add(key); merged.push(item); }
                });
                state.items = merged;
            }
            state.filtered = state.items;
            state.selected = 0;
            render();
        }

        function paletteScore(item, needle) {
            const label = normalize(item.label);
            const meta = normalize(item.meta);
            const group = normalize(item.group);
            if (label.startsWith(needle)) return 4;
            if (label.includes(needle)) return 3;
            if (meta.includes(needle)) return 2;
            if (group.includes(needle)) return 1;
            return 0;
        }

        const searchRemote = debounce(async (q) => {
            const requestId = ++state.requestId;
            if (q.length < 2) {
                if (state.lastQuery === q) updateFiltered(q, []);
                return;
            }
            try {
                const res = await fetch(`/api/quick-search?q=${encodeURIComponent(q)}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
                if (!res.ok) return;
                const data = await res.json();
                if (requestId !== state.requestId || input.value.trim() !== q) return;
                const dynamicItems = (data.items || []).map((it) => ({ group: it.group || 'Résultats', icon: it.icon || 'search', label: it.label || '', meta: it.meta || '', url: it.url || '#' }));
                updateFiltered(q, dynamicItems);
            } catch (err) { /* silencieux */ }
        }, 180);

        function open() {
            overlay.hidden = false;
            document.body.style.overflow = 'hidden';
            input.value = '';
            state.lastQuery = '';
            state.requestId++;
            state.selected = 0;
            state.items = staticItems;
            state.filtered = staticItems;
            render();
            setTimeout(() => input.focus(), 0);
        }
        function close() {
            overlay.hidden = true;
            if (!$$('.modal-overlay:not([hidden])').length) document.body.style.overflow = '';
        }
        function navigate(item) {
            if (!item) return;
            close();
            if (item.url && item.url !== '#') window.location.href = item.url;
        }

        input.addEventListener('input', () => {
            const q = input.value.trim();
            state.lastQuery = q;
            state.selected = 0;
            updateFiltered(q, []);
            searchRemote(q);
        });
        input.addEventListener('keydown', (e) => {
            if (e.key === 'ArrowDown') {
                e.preventDefault();
                if (!state.filtered.length) return;
                state.selected = (state.selected + 1) % state.filtered.length;
                render();
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                if (!state.filtered.length) return;
                state.selected = (state.selected - 1 + state.filtered.length) % state.filtered.length;
                render();
            } else if (e.key === 'Enter') {
                e.preventDefault();
                navigate(state.filtered[state.selected]);
            } else if (e.key === 'Escape') {
                e.preventDefault();
                close();
            }
        });
        results.addEventListener('click', (e) => {
            const btn = e.target.closest('[data-index]');
            if (btn) navigate(state.filtered[Number(btn.dataset.index)]);
        });
        overlay.addEventListener('mousedown', (e) => { if (e.target === overlay) close(); });
        $('#paletteOpenBtn')?.addEventListener('click', (e) => { e.preventDefault(); open(); });
        document.addEventListener('keydown', (e) => {
            if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
                e.preventDefault();
                overlay.hidden ? open() : close();
            }
        });
    }

    /* ----------------------------------------------------------------------
       Charts
       ---------------------------------------------------------------------- */
    function readJson(id) {
        const el = document.getElementById(id);
        if (!el) return null;
        try { return JSON.parse(el.textContent); } catch (err) { return null; }
    }
    function initCharts() {
        if (!window.Chart) return;
        const Chart = window.Chart;
        const cur = symbol();
        Chart.defaults.font.family = "'Inter', system-ui, sans-serif";
        Chart.defaults.font.size = 11.5;
        Chart.defaults.color = '#64748b';
        const grid = { color: '#eef1f6', drawBorder: false };
        const ticks = { color: '#94a3b8', padding: 6 };
        const moneyTick = (v) => (Math.abs(v) >= 1000 ? (v / 1000).toLocaleString('fr-FR', { maximumFractionDigits: 1 }) + ' k' : String(v)) + ' ' + cur;
        const tooltipMoney = (ctx) => `${ctx.dataset.label || ctx.label || ''} : ${toNumber(ctx.parsed.y ?? ctx.parsed.x ?? ctx.parsed).toLocaleString('fr-FR', { minimumFractionDigits: 2, maximumFractionDigits: 2 })} ${cur}`;
        const baseTooltip = { backgroundColor: '#0f172a', padding: 10, cornerRadius: 8, titleFont: { weight: '700' }, bodyFont: { weight: '500' }, displayColors: true, boxPadding: 4 };

        const rc = readJson('centerChartData');
        const rcEl = document.getElementById('chartCenter');
        if (rc && rcEl) {
            const horizontal = rc.labels.length > 8;
            new Chart(rcEl, { type: 'bar', data: { labels: rc.labels, datasets: [{ label: rc.title, data: rc.values, backgroundColor: '#3b5bfd', borderRadius: 6, maxBarThickness: 34 }] },
                options: { indexAxis: horizontal ? 'y' : 'x', responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false }, tooltip: { ...baseTooltip, callbacks: { label: (c) => rc.money ? tooltipMoney(c) : `${rc.title} : ${toNumber(c.parsed.x ?? c.parsed.y).toLocaleString('fr-FR')}` } } },
                    scales: horizontal ? { x: { grid, ticks: { ...ticks, callback: rc.money ? moneyTick : undefined } }, y: { grid: { display: false }, ticks } } : { x: { grid: { display: false }, ticks }, y: { grid, ticks: { ...ticks, callback: rc.money ? moneyTick : undefined } } } } });
        }
        const an = readJson('analyticsData');
        if (an) {
            const palette = ['#3b5bfd', '#14b8a6', '#f59e0b', '#ef4444', '#8b5cf6', '#06b6d4', '#84cc16', '#ec4899'];
            const scaleY = { grid, ticks: { ...ticks, callback: moneyTick }, beginAtZero: true };
            const mk = (id, cfg) => { const el = document.getElementById(id); if (el) new Chart(el, cfg); };
            const tip = { tooltip: { ...baseTooltip, callbacks: { label: tooltipMoney } } };
            mk('chartTrend', { type: 'bar', data: { labels: an.trend.labels, datasets: [
                { label: 'CA HT', data: an.trend.revenue, backgroundColor: '#3b5bfd', borderRadius: 6, maxBarThickness: 30 },
                { label: 'Marge', data: an.trend.margin, backgroundColor: '#14b8a6', borderRadius: 6, maxBarThickness: 30 },
                { label: 'Période comparée', data: an.trend.previous, type: 'line', borderColor: '#f59e0b', backgroundColor: '#f59e0b', tension: .3, spanGaps: true },
            ] }, options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { position: 'bottom' }, ...tip }, scales: { x: { grid: { display: false }, ticks }, y: scaleY } } });
            mk('chartCash', { type: 'bar', data: { labels: an.cash.map((w) => w.label), datasets: [
                { label: 'Encaissements', data: an.cash.map((w) => w.in), backgroundColor: '#14b8a6', borderRadius: 6 },
                { label: 'Décaissements', data: an.cash.map((w) => -w.out), backgroundColor: '#ef4444', borderRadius: 6 },
                { label: 'Solde cumulé', data: an.cash.map((w) => w.cumul), type: 'line', borderColor: '#3b5bfd', backgroundColor: '#3b5bfd', tension: .25 },
            ] }, options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { position: 'bottom' }, ...tip }, scales: { x: { grid: { display: false }, ticks }, y: { grid, ticks: { ...ticks, callback: moneyTick } } } } });
            const donut = (id, d) => mk(id, { type: 'doughnut', data: { labels: d.labels, datasets: [{ data: d.values, backgroundColor: palette }] }, options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { position: 'right' }, tooltip: { ...baseTooltip, callbacks: { label: tooltipMoney } } } } });
            donut('chartCategories', an.categories);
            donut('chartOwners', an.owners);
            mk('chartAnPipeline', { type: 'bar', data: { labels: an.pipeline.labels, datasets: [{ label: 'Montant', data: an.pipeline.values, backgroundColor: '#8b5cf6', borderRadius: 6 }] }, options: { indexAxis: 'y', responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false }, ...tip }, scales: { x: { grid, ticks: { ...ticks, callback: moneyTick } }, y: { grid: { display: false }, ticks } } } });
            const agingLabels = { not_due: 'Non échu', '1_30': '1-30 j', '31_60': '31-60 j', '61_90': '61-90 j', '90_plus': '90 j +' };
            const ag = an.aging || {};
            mk('chartAnAging', { type: 'bar', data: { labels: Object.keys(agingLabels).map((k) => agingLabels[k]), datasets: [{ label: 'Créances', data: Object.keys(agingLabels).map((k) => Math.round((ag[k] || 0) * 100) / 100), backgroundColor: ['#14b8a6', '#f59e0b', '#fb923c', '#ef4444', '#991b1b'], borderRadius: 6 }] }, options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false }, ...tip }, scales: { x: { grid: { display: false }, ticks }, y: scaleY } } });
        }

        const salesCanvas = document.getElementById('chartSales');
        const salesData = readJson('salesChartData');
        if (salesCanvas && salesData) {
            new Chart(salesCanvas, {
                type: 'bar',
                data: {
                    labels: salesData.labels || [],
                    datasets: [
                        { label: 'Ventes', data: salesData.sales || [], backgroundColor: '#3b5bfd', hoverBackgroundColor: '#2f49d6', borderRadius: 7, maxBarThickness: 26 },
                        { label: 'Achats', data: salesData.purchases || [], backgroundColor: '#c7d2fe', hoverBackgroundColor: '#a5b4fc', borderRadius: 7, maxBarThickness: 26 },
                    ],
                },
                options: {
                    responsive: true, maintainAspectRatio: false,
                    plugins: { legend: { display: true, position: 'top', align: 'end', labels: { usePointStyle: true, pointStyle: 'circle', boxWidth: 8, boxHeight: 8, padding: 14 } }, tooltip: { ...baseTooltip, callbacks: { label: tooltipMoney } } },
                    scales: { x: { grid: { display: false }, ticks }, y: { beginAtZero: true, grid, ticks: { ...ticks, callback: moneyTick } } },
                },
            });
        }

        const pipelineCanvas = document.getElementById('chartPipeline');
        const pipelineData = readJson('pipelineChartData');
        if (pipelineCanvas && pipelineData) {
            new Chart(pipelineCanvas, {
                type: 'bar',
                data: {
                    labels: pipelineData.labels || [],
                    datasets: [{ label: 'Montant', data: pipelineData.amounts || [], backgroundColor: pipelineData.colors || '#3b5bfd', hoverBackgroundColor: pipelineData.colors || '#3b5bfd', borderRadius: 7, maxBarThickness: 22 }],
                },
                options: {
                    indexAxis: 'y', responsive: true, maintainAspectRatio: false,
                    plugins: { legend: { display: false }, tooltip: { ...baseTooltip, callbacks: { label: tooltipMoney } } },
                    scales: { x: { beginAtZero: true, grid, ticks: { ...ticks, callback: moneyTick } }, y: { grid: { display: false }, ticks: { ...ticks, color: '#475569', font: { weight: '600' } } } },
                },
            });
        }

        const reportCanvas = document.getElementById('chartReport');
        const reportData = readJson('reportChartData');
        if (reportCanvas && reportData) {
            new Chart(reportCanvas, {
                type: 'bar',
                data: {
                    labels: reportData.labels || [],
                    datasets: [
                        { type: 'bar', label: 'Ventes TTC', data: reportData.sales || [], backgroundColor: 'rgba(59, 91, 253, .85)', borderRadius: 6, maxBarThickness: 28, yAxisID: 'y' },
                        { type: 'bar', label: 'Achats', data: reportData.purchases || [], backgroundColor: 'rgba(148, 163, 184, .55)', borderRadius: 6, maxBarThickness: 28, yAxisID: 'y' },
                        { type: 'line', label: 'Marge HT', data: reportData.margin || [], borderColor: '#10b981', backgroundColor: 'rgba(16, 185, 129, .12)', fill: true, tension: .35, pointRadius: 3, pointBackgroundColor: '#10b981', borderWidth: 2.5, yAxisID: 'y' },
                    ],
                },
                options: {
                    responsive: true, maintainAspectRatio: false, interaction: { mode: 'index', intersect: false },
                    plugins: { legend: { position: 'top', align: 'end', labels: { usePointStyle: true, pointStyle: 'circle', boxWidth: 8, boxHeight: 8, padding: 14 } }, tooltip: { ...baseTooltip, callbacks: { label: tooltipMoney } } },
                    scales: { x: { grid: { display: false }, ticks }, y: { beginAtZero: true, grid, ticks: { ...ticks, callback: moneyTick } } },
                },
            });
        }

        const agingCanvas = document.getElementById('chartAging');
        const agingData = readJson('agingChartData');
        if (agingCanvas && agingData && (agingData.values || []).some((v) => v > 0)) {
            new Chart(agingCanvas, {
                type: 'doughnut',
                data: { labels: agingData.labels || [], datasets: [{ data: agingData.values || [], backgroundColor: agingData.colors || ['#10b981', '#0ea5e9', '#f59e0b', '#f97316', '#ef4444'], borderWidth: 0, hoverOffset: 6 }] },
                options: {
                    responsive: true, maintainAspectRatio: false, cutout: '66%',
                    plugins: { legend: { position: 'bottom', labels: { usePointStyle: true, pointStyle: 'circle', boxWidth: 8, boxHeight: 8, padding: 12 } }, tooltip: { ...baseTooltip, callbacks: { label: (ctx) => `${ctx.label} : ${fmtMoney(ctx.parsed)}` } } },
                },
            });
        }
    }

    /* ----------------------------------------------------------------------
       Document form — dynamic lines editor
       ---------------------------------------------------------------------- */
    function initDocForm() {
        const form = $('[data-doc-form]');
        if (!form) return;
        const editor = $('[data-lines-editor]', form);
        const tbody = $('#linesBody');
        const tpl = $('#lineRowTemplate');
        const addBtn = $('[data-add-line]');
        const catalogEl = $('#productCatalogData');
        const hasEditableLines = form.getAttribute('data-editable-lines') === '1';
        const docType = form.getAttribute('data-doc-type') || 'quote';
        const isPurchase = docType === 'purchase_order';
        const defaultTax = toNumber(form.getAttribute('data-default-tax') || 20);

        let baseProducts = {};
        try { (JSON.parse(catalogEl?.textContent || '[]') || []).forEach((p) => { baseProducts[String(p.id)] = p; }); } catch (err) { baseProducts = {}; }
        let remoteProducts = {};
        let counter = $$('[data-line-row]', tbody).length;

        function variantsFor(id) {
            const b = baseProducts[String(id)];
            const r = remoteProducts[String(id)];
            if (b && Array.isArray(b.variants) && b.variants.length) return b.variants;
            if (r && Array.isArray(r.variants)) return r.variants;
            return [];
        }

        function productInfo(id) {
            const r = remoteProducts[String(id)];
            const b = baseProducts[String(id)];
            if (!r && !b) return null;
            if (isPurchase) {
                return { designation: (b || r).name, unit: (b || r).unit, purchase: true, cost: b ? b.purchaseCost : 0, price: b ? b.purchaseCost : 0, discount: 0, tax: toNumber((b || r).taxRate), stock: b ? b.stock : null, source: 'Coût d’achat catalogue' };
            }
            if (r) return { designation: r.name, unit: r.unit, price: toNumber(r.listPrice), netPrice: toNumber(r.price), discount: toNumber(r.discountPercent), tax: toNumber(r.taxRate), stock: r.stock?.available ?? null, low: !!r.stock?.low, source: r.source };
            return { designation: b.name, unit: b.unit, price: toNumber(b.salePrice), netPrice: toNumber(b.salePrice), discount: 0, tax: toNumber(b.taxRate), stock: b.stock, low: b.stock !== null && b.stock !== undefined && toNumber(b.stock) <= 0, source: 'Tarif standard' };
        }

        function applyTrace(row, resetVariant = false) {
            const sel = row.querySelector('[data-line-product]');
            const id = sel?.value || '';
            const p = baseProducts[String(id)] || remoteProducts[String(id)] || null;
            const variants = id ? variantsFor(id) : [];
            const varSel = row.querySelector('[data-line-variant]');
            const lot = row.querySelector('[data-line-lot]');
            const exp = row.querySelector('[data-line-expiry]');
            const trace = row.querySelector('[data-line-trace]');
            if (varSel) {
                const current = resetVariant ? '' : varSel.value;
                varSel.innerHTML = '<option value="">— Variante —</option>' + variants.map((v) => `<option value="${Number(v.id)}">${escapeHtml(v.label || v.sku)} (${escapeHtml(v.sku)})</option>`).join('');
                if (current && variants.some((v) => String(v.id) === String(current))) varSel.value = current;
                varSel.hidden = variants.length === 0;
            }
            const usesLots = !!(p && (p.usesLots === true || (p.tracking && p.tracking !== 'none')));
            const showLotFields = !!p && (usesLots || isPurchase);
            if (lot) lot.hidden = !showLotFields;
            if (exp) exp.hidden = !showLotFields;
            if (trace) trace.hidden = !p || (variants.length === 0 && !showLotFields);
        }

        function rowTotal(row) {
            const qty = toNumber(row.querySelector('[data-line-qty]')?.value);
            const price = toNumber(row.querySelector('[data-line-price]')?.value);
            const disc = toNumber(row.querySelector('[data-line-discount]')?.value);
            const tax = toNumber(row.querySelector('[data-line-tax]')?.value);
            const gross = qty * price;
            const discountAmount = roundAmount(gross * (disc / 100));
            const ht = roundAmount(gross - discountAmount);
            const taxAmount = roundAmount(ht * (tax / 100));
            const priceTtc = roundAmount(price * (1 - disc / 100) * (1 + tax / 100));
            return { qty, price, disc, tax, ht, discountAmount, taxAmount, priceTtc, ttc: roundAmount(ht + taxAmount) };
        }

        function updateRowTotal(row) {
            const t = rowTotal(row);
            const totalEl = row.querySelector('[data-line-total]');
            const subEl = row.querySelector('[data-line-subtotal]');
            const ttcEl = row.querySelector('[data-line-price-ttc]');
            if (totalEl) totalEl.textContent = fmtMoney(t.ttc);
            if (subEl) subEl.textContent = `${fmtQty(t.qty)} × ${fmtNum(t.price)}${t.disc > 0 ? ' (−' + fmtQty(t.disc) + ' %)' : ''}`;
            if (ttcEl) ttcEl.textContent = fmtMoney(t.priceTtc);
            const removeBtn = row.querySelector('[data-line-remove]');
            if (removeBtn) {
                const only = $$('[data-line-row]', tbody).length <= 1;
                removeBtn.disabled = only;
                removeBtn.style.opacity = only ? '.35' : '';
            }
        }

        function updateTotals() {
            let ht = 0, discount = 0, tax = 0, ttc = 0;
            $$('[data-line-row]', tbody).forEach((row) => {
                const t = rowTotal(row);
                ht += t.ht; discount += t.discountAmount; tax += t.taxAmount; ttc += t.ttc;
                updateRowTotal(row);
            });
            const set = (sel, val) => { $$(sel).forEach((el) => { el.textContent = fmtMoney(val); }); };
            set('[data-total-ht]', roundAmount(ht));
            set('[data-total-discount]', roundAmount(discount));
            set('[data-total-tax]', roundAmount(tax));
            set('[data-total-ttc]', roundAmount(ttc));
            const discRow = $('[data-total-discount-row]');
            if (discRow) discRow.hidden = roundAmount(discount) <= toleranceAmount();
        }

        function updateStockHint(row) {
            const hint = row.querySelector('[data-line-stock]');
            if (!hint) return;
            const sel = row.querySelector('[data-line-product]');
            const info = productInfo(sel?.value);
            if (!sel?.value || !info) { hint.textContent = ''; hint.classList.remove('is-low'); return; }
            if (isPurchase) { hint.textContent = `Coût catalogue : ${fmtMoney(info.price)}`; hint.classList.remove('is-low'); return; }
            if (info.stock !== null && info.stock !== undefined) {
                const qty = toNumber(row.querySelector('[data-line-qty]')?.value);
                const low = toNumber(info.stock) < qty || info.low;
                hint.textContent = `Stock dispo. : ${fmtQty(info.stock)}${info.source ? ' · ' + info.source : ''}`;
                hint.classList.toggle('is-low', low);
            } else {
                hint.textContent = info.source || '';
                hint.classList.remove('is-low');
            }
        }

        function applyProduct(row, force = true) {
            const sel = row.querySelector('[data-line-product]');
            const info = productInfo(sel?.value);
            applyTrace(row, true);
            if (!info) { updateStockHint(row); updateTotals(); return; }
            if (force) {
                const des = row.querySelector('[data-line-designation]');
                const unit = row.querySelector('[data-line-unit]');
                const price = row.querySelector('[data-line-price]');
                const disc = row.querySelector('[data-line-discount]');
                const tax = row.querySelector('[data-line-tax]');
                if (des) des.value = info.designation || '';
                if (unit) unit.value = info.unit || 'u';
                if (price) price.value = info.price ?? 0;
                if (disc) disc.value = info.discount ?? 0;
                if (tax) tax.value = info.tax ?? defaultTax;
            }
            updateStockHint(row);
            updateTotals();
        }

        function reindex() {
            $$('[data-line-row]', tbody).forEach((row, idx) => {
                row.querySelectorAll('[name]').forEach((input) => {
                    input.name = input.name.replace(/items\[[^\]]+\]/, `items[${idx}]`);
                });
            });
        }

        function addRow() {
            if (!tpl || !tbody) return;
            const html = tpl.innerHTML.replace(/__INDEX__/g, String(counter++));
            const wrap = document.createElement('tbody');
            wrap.innerHTML = html.trim();
            const row = wrap.querySelector('[data-line-row]');
            if (!row) return;
            tbody.appendChild(row);
            refreshIcons();
            reindex();
            updateTotals();
            if (row.querySelector('[data-line-product]')) applyProduct(row, true);
            row.querySelector('[data-line-designation]')?.focus();
        }

        async function refreshRemoteProducts() {
            if (isPurchase) return;
            const tp = form.querySelector('[name="third_party_id"]')?.value || '';
            const wh = form.querySelector('[name="warehouse_id"]')?.value || '';
            const params = new URLSearchParams({ limit: '200' });
            if (tp) params.set('third_party_id', tp);
            if (wh) params.set('warehouse_id', wh);
            try {
                const res = await fetch('/api/catalog/products?' + params.toString(), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
                if (!res.ok) return;
                const data = await res.json();
                remoteProducts = {};
                (data.products || []).forEach((p) => { remoteProducts[String(p.id)] = p; });
                $$('[data-line-row]', tbody).forEach((row) => {
                    const sel = row.querySelector('[data-line-product]');
                    const opt = sel?.selectedOptions?.[0];
                    updateStockHint(row);
                    if (opt && opt.value) {
                        const info = productInfo(opt.value);
                        const hint = row.querySelector('[data-line-stock]');
                        if (hint && info && info.stock !== null && info.stock !== undefined && info.source) {
                            hint.textContent = `Stock dispo. : ${fmtQty(info.stock)} · ${info.source}`;
                            hint.classList.toggle('is-low', toNumber(info.stock) < toNumber(row.querySelector('[data-line-qty]')?.value) || !!info.low);
                        }
                    }
                });
            } catch (err) { /* silencieux */ }
        }

        tbody?.addEventListener('change', (e) => {
            const row = e.target.closest('[data-line-row]');
            if (!row) return;
            if (e.target.matches('[data-line-product]')) { const pi = row.querySelector('[data-line-price]'); if (pi) delete pi.dataset.manual; applyProduct(row, true); requote(row); return; }
            if (e.target.matches('[data-line-variant]')) {
                const productId = row.querySelector('[data-line-product]')?.value || '';
                const variant = variantsFor(productId).find((v) => String(v.id) === String(e.target.value));
                const price = row.querySelector('[data-line-price]');
                if (variant && price) {
                    if (isPurchase && variant.purchaseCost !== null && variant.purchaseCost !== undefined) price.value = variant.purchaseCost;
                    if (!isPurchase && variant.salePrice !== null && variant.salePrice !== undefined) price.value = variant.salePrice;
                }
                updateStockHint(row);
                updateTotals();
                requote(row);
            }
        });
        // Prix par palier de quantité : re-cotation (liste de prix) tant que le prix n'a pas été saisi à la main.
        const requoteTimers = new WeakMap();
        function requote(row) {
            if (isPurchase) return;
            const productId = row.querySelector('[data-line-product]')?.value;
            const priceInput = row.querySelector('[data-line-price]');
            if (!productId || !priceInput || priceInput.dataset.manual === '1') return;
            clearTimeout(requoteTimers.get(row));
            requoteTimers.set(row, setTimeout(async () => {
                const params = new URLSearchParams({ product_id: productId, quantity: String(toNumber(row.querySelector('[data-line-qty]')?.value) || 1) });
                const tp = form.querySelector('[name="third_party_id"]')?.value;
                const variant = row.querySelector('[data-line-variant]')?.value;
                if (tp) params.set('third_party_id', tp);
                if (variant) params.set('variant_id', variant);
                try {
                    const res = await fetch('/api/catalog/price?' + params.toString(), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
                    if (!res.ok) return;
                    const q = await res.json();
                    priceInput.value = q.listPrice;
                    const disc = row.querySelector('[data-line-discount]');
                    if (disc) disc.value = q.discountPercent || 0;
                    const hint = row.querySelector('[data-line-stock]');
                    if (hint && q.priceList) hint.dataset.priceSource = q.source;
                    priceInput.title = q.source;
                    updateTotals();
                } catch (err) { /* silencieux */ }
            }, 350));
        }
        tbody?.addEventListener('input', (e) => {
            const row = e.target.closest('[data-line-row]');
            if (!row) return;
            if (e.target.matches('[data-line-price]')) e.target.dataset.manual = '1';
            if (e.target.matches('[data-line-qty]')) { updateStockHint(row); requote(row); }
            updateTotals();
        });
        tbody?.addEventListener('click', (e) => {
            const btn = e.target.closest('[data-line-remove]');
            if (!btn) return;
            const row = btn.closest('[data-line-row]');
            if (!row || $$('[data-line-row]', tbody).length <= 1) {
                showToast('Un document doit contenir au moins une ligne.', 'warning', 3000);
                return;
            }
            row.remove();
            reindex();
            updateTotals();
        });
        addBtn?.addEventListener('click', addRow);

        /* --- Saisie rapide & matricielle ---------------------------------- */
        const catalogList = Object.values(baseProducts);
        function isBlankRow(row) {
            return !row.querySelector('[data-line-product]')?.value && !row.querySelector('[data-line-designation]')?.value.trim();
        }
        function findRow(productId, variantId) {
            return $$('[data-line-row]', tbody).find((row) => {
                const pid = row.querySelector('[data-line-product]')?.value || '';
                const vid = row.querySelector('[data-line-variant]')?.value || '';
                return pid === String(productId) && vid === String(variantId || '');
            });
        }
        /** Ajoute (ou incrémente) une ligne pour un article / une variante. */
        function addLineFor(productId, variantId, quantity) {
            let row = findRow(productId, variantId);
            if (row) {
                const q = row.querySelector('[data-line-qty]');
                q.value = fmtPlain(toNumber(q.value) + quantity);
            } else {
                row = $$('[data-line-row]', tbody).find(isBlankRow);
                if (!row) { addRow(); row = $$('[data-line-row]', tbody).slice(-1)[0]; }
                const sel = row.querySelector('[data-line-product]');
                sel.value = String(productId);
                const price = row.querySelector('[data-line-price]'); if (price) delete price.dataset.manual;
                applyProduct(row, true);
                if (variantId) {
                    const vs = row.querySelector('[data-line-variant]');
                    if (vs) { vs.value = String(variantId); vs.dispatchEvent(new Event('change', { bubbles: true })); }
                }
                row.querySelector('[data-line-qty]').value = fmtPlain(quantity);
                requote(row);
            }
            updateStockHint(row);
            updateTotals();
            return row;
        }
        function fmtPlain(n) { return String(Math.round(n * 1000) / 1000); }
        function resolveCode(raw) {
            const text = raw.trim();
            if (!text) return null;
            let qty = 1, code = text;
            const m = text.match(/^(.*?)\s*[*xX×]\s*(\d+(?:[.,]\d+)?)$/);
            if (m && m[1]) { code = m[1].trim(); qty = toNumber(m[2]); }
            const low = code.toLowerCase();
            for (const p of catalogList) {
                for (const v of (p.variants || [])) {
                    if ((v.sku || '').toLowerCase() === low || (v.barcode || '').toLowerCase() === low) return { product: p, variant: v, qty };
                }
                if ((p.sku || '').toLowerCase() === low || (p.barcode || '').toLowerCase() === low) return { product: p, variant: null, qty };
                const pack = (p.barcodes || []).find((b) => (b.code || '').toLowerCase() === low);
                if (pack) return { product: p, variant: null, qty: qty * (pack.units || 1) };
            }
            const byName = catalogList.filter((p) => (p.name || '').toLowerCase().includes(low));
            if (byName.length === 1) return { product: byName[0], variant: null, qty };
            return { ambiguous: byName.length };
        }
        const quickInput = $('[data-quick-input]', form);
        const quickMsg = $('[data-quick-msg]', form);
        quickInput?.addEventListener('keydown', (e) => {
            if (e.key !== 'Enter') return;
            e.preventDefault();
            const res = resolveCode(quickInput.value);
            if (!res) return;
            if (!res.product) {
                const msg = res.ambiguous > 1 ? `${res.ambiguous} articles correspondent : précisez le SKU.` : 'Article introuvable.';
                if (quickMsg) quickMsg.textContent = msg;
                showToast(msg, 'warning', 2500);
                quickInput.select();
                return;
            }
            if (res.product.variants && res.product.variants.length && !res.variant) {
                const msg = `« ${res.product.name} » a des variantes : saisissez le SKU de la variante ou utilisez la saisie matricielle.`;
                if (quickMsg) quickMsg.textContent = msg;
                showToast(msg, 'info', 3500);
                openMatrix(res.product.id);
                return;
            }
            addLineFor(res.product.id, res.variant ? res.variant.id : '', res.qty);
            if (quickMsg) quickMsg.textContent = `Ajouté : ${res.variant ? (res.variant.label || res.variant.sku) : res.product.name} × ${fmtPlain(res.qty)}`;
            quickInput.value = '';
            quickInput.focus();
        });

        const matrixPanel = $('[data-matrix-panel]', form);
        const matrixSelect = $('[data-matrix-product]', form);
        const matrixGrid = $('[data-matrix-grid]', form);
        function openMatrix(productId) {
            if (!matrixPanel) return;
            matrixPanel.hidden = false;
            if (productId) matrixSelect.value = String(productId);
            renderMatrix();
        }
        function renderMatrix() {
            const p = baseProducts[String(matrixSelect?.value || '')];
            if (!p || !matrixGrid) { if (matrixGrid) matrixGrid.innerHTML = ''; return; }
            const variants = p.variants || [];
            const names = [];
            variants.forEach((v) => Object.keys(v.attrs || {}).forEach((k) => { if (!names.includes(k)) names.push(k); }));
            // 1 attribut : une colonne ; 2+ : 1er attribut en lignes, les autres combinés en colonnes.
            const rowKey = (v) => names.length ? String((v.attrs || {})[names[0]] || '—') : (v.label || v.sku);
            const colKey = (v) => names.length > 1 ? names.slice(1).map((n) => (v.attrs || {})[n] || '—').join(' / ') : 'Qté';
            const rows = [], cols = [];
            variants.forEach((v) => { if (!rows.includes(rowKey(v))) rows.push(rowKey(v)); if (!cols.includes(colKey(v))) cols.push(colKey(v)); });
            const cell = {};
            variants.forEach((v) => { cell[rowKey(v) + '||' + colKey(v)] = v; });
            let html = '<table class="table" style="width:auto"><thead><tr><th>' + escapeHtml(names[0] || 'Variante') + (names.length > 1 ? ' \\ ' + escapeHtml(names.slice(1).join(' / ')) : '') + '</th>' + cols.map((c) => `<th class="text-center">${escapeHtml(c)}</th>`).join('') + '<th class="text-center">Total</th></tr></thead><tbody>';
            rows.forEach((r) => {
                html += `<tr><th>${escapeHtml(r)}</th>`;
                cols.forEach((c) => {
                    const v = cell[r + '||' + c];
                    html += v ? `<td><input type="text" inputmode="decimal" class="form-control form-control-sm text-right" style="width:4.5rem" data-matrix-cell data-variant="${Number(v.id)}" aria-label="${escapeHtml((v.label || v.sku) + ' ' + (v.sku || ''))}" title="${escapeHtml(v.sku || '')}"></td>` : '<td class="text-muted text-center">—</td>';
                });
                html += '<td class="text-right" data-matrix-rowtotal>0</td></tr>';
            });
            html += '<tr><th>Total</th>' + cols.map(() => '<td class="text-right" data-matrix-coltotal>0</td>').join('') + '<td class="text-right"><strong data-matrix-grand>0</strong></td></tr></tbody></table>';
            matrixGrid.innerHTML = html;
            matrixGrid.dataset.cols = String(cols.length);
            matrixGrid.querySelector('[data-matrix-cell]')?.focus();
        }
        function matrixTotals() {
            const trs = $$('tbody tr', matrixGrid);
            const colTotals = [];
            let grand = 0;
            trs.forEach((tr, ri) => {
                if (ri === trs.length - 1) return;
                let rt = 0;
                $$('[data-matrix-cell]', tr).forEach((inp, ci) => { const q = toNumber(inp.value); rt += q; });
                tr.querySelector('[data-matrix-rowtotal]').textContent = fmtPlain(rt);
                grand += rt;
            });
            const lastRow = trs[trs.length - 1];
            if (lastRow) {
                const cells = $$('td[data-matrix-coltotal]', lastRow);
                cells.forEach((td, ci) => {
                    let ct = 0;
                    trs.slice(0, -1).forEach((tr) => { const tds = $$('td', tr); const inp = tds[ci]?.querySelector('[data-matrix-cell]'); if (inp) ct += toNumber(inp.value); });
                    td.textContent = fmtPlain(ct);
                });
                const g = lastRow.querySelector('[data-matrix-grand]'); if (g) g.textContent = fmtPlain(grand);
            }
        }
        $('[data-matrix-open]', form)?.addEventListener('click', () => openMatrix(''));
        $('[data-matrix-close]', form)?.addEventListener('click', () => { matrixPanel.hidden = true; });
        matrixSelect?.addEventListener('change', renderMatrix);
        matrixGrid?.addEventListener('input', matrixTotals);
        matrixGrid?.addEventListener('keydown', (e) => {
            if (!e.target.matches('[data-matrix-cell]')) return;
            const cells = $$('[data-matrix-cell]', matrixGrid);
            const i = cells.indexOf(e.target);
            const cols = Number(matrixGrid.dataset.cols || 1);
            let next = null;
            if (e.key === 'Enter' || e.key === 'ArrowRight') next = cells[i + 1];
            else if (e.key === 'ArrowLeft') next = cells[i - 1];
            else if (e.key === 'ArrowDown') next = cells[i + cols];
            else if (e.key === 'ArrowUp') next = cells[i - cols];
            if (next || e.key === 'Enter') { e.preventDefault(); (next || e.target).focus?.(); (next || e.target).select?.(); }
        });
        $('[data-matrix-apply]', form)?.addEventListener('click', () => {
            const pid = matrixSelect?.value;
            if (!pid) return;
            let n = 0;
            $$('[data-matrix-cell]', matrixGrid).forEach((inp) => {
                const q = toNumber(inp.value);
                if (q > 0) { addLineFor(pid, inp.dataset.variant, q); inp.value = ''; n++; }
            });
            matrixTotals();
            if (n) { showToast(`${n} ligne(s) ajoutée(s) depuis la matrice.`, 'success', 2500); matrixPanel.hidden = true; quickInput?.focus(); }
            else showToast('Aucune quantité saisie.', 'warning', 2500);
        });

        $$('[data-line-row]', tbody).forEach((row) => applyTrace(row, false));
        updateTotals();

        // Changement de tiers : remise, plafond d'encours, conditions de règlement
        const tpSelect = form.querySelector('[name="third_party_id"]');
        const tpInfo = $('[data-third-party-info]');
        tpSelect?.addEventListener('change', async () => {
            const tpId = tpSelect.value;
            if (tpInfo) { tpInfo.hidden = true; tpInfo.innerHTML = ''; }
            if (!tpId) { refreshRemoteProducts(); return; }
            try {
                const res = await fetch(`/api/catalog/third-party/${encodeURIComponent(tpId)}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
                if (!res.ok) return;
                const tp = await res.json();
                if (tpInfo) {
                    const parts = [];
                    if (tp.paymentTerms !== undefined && tp.paymentTerms !== null) parts.push(`<span class="chip"><i data-lucide="calendar-clock"></i>Règlement ${escapeHtml(tp.paymentTerms)} j</span>`);
                    if (tp.discountPercent > 0) parts.push(`<span class="chip"><i data-lucide="percent"></i>Remise contractuelle ${fmtQty(tp.discountPercent)} %</span>`);
                    if (tp.creditLimit > 0) parts.push(`<span class="chip"><i data-lucide="shield"></i>Encours ${fmtMoney(tp.outstanding)} / ${fmtMoney(tp.creditLimit)}</span>`);
                    if (tp.blocked) parts.push(`<span class="chip" style="border-color:#f9c9c9;background:#fdecec;color:#b91c1c"><i data-lucide="alert-triangle"></i>Tiers ${escapeHtml((tp.statusLabel || '').toLowerCase())} — dérogation requise</span>`);
                    tpInfo.innerHTML = parts.join('');
                    tpInfo.hidden = parts.length === 0;
                    refreshIcons();
                }
                if (!form.dataset.touchedPaymentTerms && tp.paymentTerms !== undefined && form.querySelector('[name="payment_terms"]')) {
                    form.querySelector('[name="payment_terms"]').value = tp.paymentTerms;
                }
                await refreshRemoteProducts();
            } catch (err) { /* silencieux */ }
        });
        form.querySelector('[name="payment_terms"]')?.addEventListener('input', (e) => { form.dataset.touchedPaymentTerms = '1'; });
        form.querySelector('[name="warehouse_id"]')?.addEventListener('change', refreshRemoteProducts);

        // Validation côté client des quantités / prix avant envoi
        form.addEventListener('submit', (e) => {
            if (!hasEditableLines) return;
            let hasLine = false;
            for (const row of $$('[data-line-row]', tbody)) {
                const designation = row.querySelector('[data-line-designation]')?.value.trim() || '';
                const productId = row.querySelector('[data-line-product]')?.value || '';
                if (!designation && !productId) continue;
                hasLine = true;
                const qty = toNumber(row.querySelector('[data-line-qty]')?.value);
                if (qty <= 0) {
                    e.preventDefault();
                    showToast('Chaque ligne doit avoir une quantité supérieure à zéro.', 'error');
                    row.querySelector('[data-line-qty]')?.focus();
                    return;
                }
            }
            if (!hasLine) {
                e.preventDefault();
                showToast('Ajoutez au moins une ligne au document.', 'error');
                addBtn?.focus();
            }
        });

        // Chargement initial des prix négociés / disponibilités
        refreshRemoteProducts();
    }

    /* ----------------------------------------------------------------------
       Payment form — open invoices & allocations
       ---------------------------------------------------------------------- */
    function initPaymentForm() {
        const form = $('[data-payment-form]');
        if (!form) return;
        const tpSelect = form.querySelector('[name="third_party_id"]');
        const box = $('#allocationsBox');
        const amountInput = form.querySelector('[name="amount"]');
        const allocHint = $('#allocationsHint');
        let amountTouched = amountInput && amountInput.value.trim() !== '';

        amountInput?.addEventListener('input', () => { amountTouched = true; });

        function updateHint(total) {
            if (!allocHint) return;
            const amount = toNumber(amountInput?.value);
            if (total > amount + toleranceAmount()) {
                allocHint.className = 'form-hint text-danger';
                allocHint.textContent = `Le total affecté (${fmtMoney(total)}) dépasse le montant du règlement (${fmtMoney(amount)}).`;
            } else {
                allocHint.className = 'form-hint';
                allocHint.textContent = amount > 0 ? `Reste non affecté : ${fmtMoney(Math.max(0, amount - total))}` : 'Saisissez un montant ou affectez les factures.';
            }
        }

        function recalc() {
            let total = 0;
            $$('[data-alloc-input]', form).forEach((inp) => { total += toNumber(inp.value); });
            const totalEl = $('#allocationsTotal');
            if (totalEl) totalEl.textContent = fmtMoney(total);
            updateHint(total);
            if (amountInput && !amountTouched && total > 0) amountInput.value = fmtFixed(total);
        }

        function allocRowHtml(doc, balance, meta, badge, kind, label) {
            return `<div class="alloc-row">
                <div class="alloc-info">
                    <strong>${escapeHtml(doc.number)}${badge}</strong>
                    <small>${meta}</small>
                </div>
                <div class="input-group">
                    <input type="text" inputmode="decimal" name="allocations[${Number(doc.id)}]" class="form-control form-control-sm text-right" value="" placeholder="0,00" data-alloc-input data-doc-kind="${kind}" data-balance="${toNumber(balance)}" aria-label="Montant affecté à ${escapeHtml(label)} ${escapeHtml(doc.number)}">
                    <span class="input-addon">${escapeHtml(symbol())}</span>
                </div>
            </div>`;
        }

        function bindAllocInputs(root) {
            $$('[data-alloc-input]', root).forEach((inp) => {
                inp.addEventListener('input', () => { amountTouched = false; recalc(); });
                inp.addEventListener('dblclick', () => { inp.value = fmtFixed(inp.dataset.balance); amountTouched = false; recalc(); });
            });
        }

        function renderDocuments(invoices, totalBalance, deliveries, totalDeliveries) {
            if (!box) return;
            if (!invoices.length && !deliveries.length) {
                box.innerHTML = `<div class="alloc-empty"><i data-lucide="check-circle-2" style="width:18px;height:18px;color:#10b981;vertical-align:middle"></i> Aucune facture ouverte ni bon de livraison à encaisser pour ce client. Le règlement sera enregistré comme acompte non affecté.</div>`;
                refreshIcons();
                recalc();
                return;
            }
            const summary = [];
            if (invoices.length) summary.push(`Factures : <strong>${fmtMoney(totalBalance)}</strong>`);
            if (deliveries.length) summary.push(`BL : <strong>${fmtMoney(totalDeliveries)}</strong>`);
            let html = `<div class="alloc-box-head"><span><i data-lucide="list-checks" style="width:15px;height:15px;vertical-align:middle"></i> Documents ouverts</span><span>${summary.join(' · ')}</span></div>`;
            if (invoices.length) {
                html += `<div class="alloc-group-label"><i data-lucide="receipt-text" style="width:14px;height:14px;vertical-align:-2px"></i> Factures ouvertes</div>`;
                html += invoices.map((inv) => {
                    const overdue = inv.daysOverdue > 0 ? `<span class="badge badge-danger" style="margin-left:6px">Échue ${inv.daysOverdue} j</span>` : '';
                    const meta = `Émise le ${escapeHtml(inv.issueDate || '—')} · Échéance ${escapeHtml(inv.dueDate || '—')} · Solde ${fmtMoney(inv.balance)}`;
                    return allocRowHtml(inv, inv.balance, meta, overdue, 'invoice', 'la facture');
                }).join('');
            }
            if (deliveries.length) {
                html += `<div class="alloc-group-label"><i data-lucide="truck" style="width:14px;height:14px;vertical-align:-2px"></i> Bons de livraison validés à encaisser</div>`;
                html += deliveries.map((d) => {
                    const paid = toNumber(d.paid) > 0 ? ` · déjà encaissé ${fmtMoney(d.paid)}` : '';
                    const meta = `Livré le ${escapeHtml(d.issueDate || '—')} · Reste à facturer ${fmtMoney(d.remaining)}${paid} · encaissable ${fmtMoney(d.payable)}`;
                    return allocRowHtml(d, d.payable, meta, '', 'delivery', 'le bon de livraison');
                }).join('');
            }
            html += `<div class="alloc-total"><span>Total affecté</span><span id="allocationsTotal">${fmtMoney(0)}</span></div>`;
            box.innerHTML = html;
            refreshIcons();
            bindAllocInputs(box);
            recalc();
        }

        tpSelect?.addEventListener('change', async () => {
            const tpId = tpSelect.value;
            amountTouched = false;
            if (!tpId) {
                if (box) box.innerHTML = '<div class="alloc-empty">Sélectionnez un client pour afficher ses factures ouvertes et bons de livraison à encaisser.</div>';
                recalc();
                return;
            }
            if (box) box.innerHTML = '<div class="alloc-empty">Chargement des documents ouverts…</div>';
            try {
                const res = await fetch(`/api/catalog/third-party/${encodeURIComponent(tpId)}/open-invoices`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
                if (!res.ok) throw new Error('Erreur');
                const data = await res.json();
                renderDocuments(data.invoices || [], toNumber(data.total_balance), data.deliveries || [], toNumber(data.total_deliveries));
            } catch (err) {
                if (box) box.innerHTML = '<div class="alloc-empty">Impossible de charger les documents ouverts.</div>';
                showToast('Impossible de charger les factures et bons de livraison de ce client.', 'error');
            }
        });
        if (box) bindAllocInputs(box);
        form.addEventListener('input', () => recalc());
        recalc();
    }

    /* ----------------------------------------------------------------------
       CRM — Kanban drag & drop
       ---------------------------------------------------------------------- */
    function initKanban() {
        const board = $('[data-kanban]');
        if (!board) return;
        const token = csrfToken();
        let dragged = null;

        function updateColumn(col) {
            const cards = $$('.kanban-card', col).filter((c) => c.style.display !== 'none');
            const countEl = col.querySelector('[data-col-count]');
            const totalEl = col.querySelector('[data-col-total]');
            if (countEl) countEl.textContent = String(cards.length);
            if (totalEl) totalEl.textContent = fmtMoney(cards.reduce((sum, c) => sum + toNumber(c.dataset.amount), 0));
            const empty = col.querySelector('.kanban-empty');
            if (empty) empty.style.display = cards.length ? 'none' : '';
        }

        $$('.kanban-card', board).forEach((card) => {
            card.addEventListener('dragstart', (e) => {
                dragged = card;
                card.classList.add('dragging');
                e.dataTransfer.effectAllowed = 'move';
                try { e.dataTransfer.setData('text/plain', card.dataset.id || ''); } catch (err) { /* ignore */ }
            });
            card.addEventListener('dragend', () => {
                card.classList.remove('dragging');
                $$('.kanban-col.drag-over', board).forEach((c) => c.classList.remove('drag-over'));
            });
        });

        $$('.kanban-col', board).forEach((col) => {
            col.addEventListener('dragover', (e) => {
                if (!dragged) return;
                e.preventDefault();
                e.dataTransfer.dropEffect = 'move';
                if (col.dataset.stage !== dragged.dataset.stage) col.classList.add('drag-over');
            });
            col.addEventListener('dragleave', (e) => {
                if (!col.contains(e.relatedTarget)) col.classList.remove('drag-over');
            });
            col.addEventListener('drop', async (e) => {
                e.preventDefault();
                col.classList.remove('drag-over');
                if (!dragged) return;
                const card = dragged;
                const targetStage = col.dataset.stage;
                const sourceCol = card.closest('.kanban-col');
                if (!targetStage || targetStage === card.dataset.stage) return;

                const url = card.dataset.stageUrl;
                const body = new URLSearchParams();
                body.set('stage', targetStage);
                body.set('_token', token);

                const previousStage = card.dataset.stage;
                // Optimistic move
                const emptyEl = col.querySelector('.kanban-empty');
                if (emptyEl) emptyEl.style.display = 'none';
                col.querySelector('.kanban-cards')?.appendChild(card);
                card.dataset.stage = targetStage;
                card.classList.remove('is-closed');
                updateColumn(col);
                if (sourceCol) updateColumn(sourceCol);

                try {
                    const res = await fetch(url, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8', 'X-CSRF-Token': token, Accept: 'application/json' },
                        body: body.toString(),
                        credentials: 'same-origin',
                    });
                    const data = await res.json().catch(() => ({}));
                    if (!res.ok || !data.ok) throw new Error(data.error || 'Erreur lors du déplacement.');
                    showToast(`Opportunité déplacée vers « ${data.label} » (probabilité ${data.probability} %).`, 'success', 3200);
                } catch (err) {
                    // Revert
                    const backCol = board.querySelector(`.kanban-col[data-stage="${previousStage}"]`);
                    card.dataset.stage = previousStage;
                    backCol?.querySelector('.kanban-cards')?.appendChild(card);
                    if (backCol) updateColumn(backCol);
                    updateColumn(col);
                    showToast(err.message || 'Impossible de déplacer cette opportunité.', 'error');
                }
            });
        });

        // Recherche instantanée côté client dans le kanban
        const search = $('[data-kanban-search]');
        search?.addEventListener('input', debounce(() => {
            const q = search.value.trim().toLowerCase();
            $$('.kanban-card', board).forEach((card) => {
                const hay = (card.dataset.search || card.textContent || '').toLowerCase();
                card.style.display = !q || hay.includes(q) ? '' : 'none';
            });
            $$('.kanban-col', board).forEach(updateColumn);
        }, 120));
    }

    /* ----------------------------------------------------------------------
       Stock transfer / adjust — stock hints
       ---------------------------------------------------------------------- */
    function initStockForms() {
        const transferForm = $('[data-transfer-form]');
        if (transferForm) {
            const productSel = transferForm.querySelector('[name="product_id"]');
            const fromSel = transferForm.querySelector('[name="from_id"]');
            const hint = $('#transferStockHint');
            const refresh = async () => {
                if (!productSel?.value || !hint) return;
                const opt = productSel.selectedOptions[0];
                const sku = opt?.dataset.sku || '';
                const params = new URLSearchParams({ q: sku, limit: '10' });
                if (fromSel?.value) params.set('warehouse_id', fromSel.value);
                try {
                    const res = await fetch('/api/catalog/products?' + params.toString(), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
                    if (!res.ok) return;
                    const data = await res.json();
                    const p = (data.products || []).find((x) => String(x.id) === String(productSel.value));
                    if (!p) { hint.textContent = ''; return; }
                    const avail = p.stock?.available ?? 0;
                    const fromOpt = fromSel?.selectedOptions?.[0];
                    hint.innerHTML = `<i data-lucide="warehouse" style="width:15px;height:15px;vertical-align:middle"></i> Disponible à ${escapeHtml(fromOpt?.textContent?.trim() || 'ce dépôt')} : <strong>${fmtQty(avail)} ${escapeHtml(p.unit || '')}</strong>${p.stock?.low ? ' <span class="badge badge-warning" style="margin-left:6px">Stock bas</span>' : ''}`;
                    refreshIcons();
                } catch (err) { /* silencieux */ }
            };
            productSel?.addEventListener('change', refresh);
            fromSel?.addEventListener('change', refresh);
            refresh();
        }

        const adjustForm = $('[data-adjust-form]');
        if (adjustForm) {
            const productSel = adjustForm.querySelector('[name="product_id"]');
            const whSel = adjustForm.querySelector('[name="warehouse_id"]');
            const hint = $('#adjustStockHint');
            const refresh = async () => {
                if (!productSel?.value || !whSel?.value || !hint) return;
                const opt = productSel.selectedOptions[0];
                const sku = opt?.dataset.sku || '';
                const params = new URLSearchParams({ q: sku, limit: '10', warehouse_id: whSel.value });
                try {
                    const res = await fetch('/api/catalog/products?' + params.toString(), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
                    if (!res.ok) return;
                    const data = await res.json();
                    const p = (data.products || []).find((x) => String(x.id) === String(productSel.value));
                    if (!p) { hint.innerHTML = ''; return; }
                    hint.innerHTML = `<div class="stock-current">
                        <div class="sc"><span>Physique</span><strong>${fmtQty(p.stock.physical)}</strong></div>
                        <div class="sc"><span>Réservé</span><strong>${fmtQty(p.stock.reserved)}</strong></div>
                        <div class="sc"><span>Disponible</span><strong>${fmtQty(p.stock.available)}</strong></div>
                    </div>`;
                } catch (err) { /* silencieux */ }
            };
            productSel?.addEventListener('change', refresh);
            whSel?.addEventListener('change', refresh);
        }
    }

    /* ----------------------------------------------------------------------
       Auto-refresh dashboard clock-free greeting & misc
       ---------------------------------------------------------------------- */
    function initMisc() {
        // Raccourci "/" pour la recherche globale (hors champs)
        document.addEventListener('keydown', (e) => {
            if (e.key !== '/' || e.ctrlKey || e.metaKey || e.altKey) return;
            const tag = (e.target.tagName || '').toLowerCase();
            if (tag === 'input' || tag === 'textarea' || tag === 'select' || e.target.isContentEditable) return;
            const input = $('#globalSearchInput');
            if (input) { e.preventDefault(); input.focus(); input.select(); }
        });
    }

    /* ----------------------------------------------------------------------
       Login — comptes de démonstration
       ---------------------------------------------------------------------- */
    function initLoginDemo() {
        const userInput = document.getElementById('username');
        const passInput = document.getElementById('password');
        if (!userInput || !passInput) return;
        $$('[data-demo-email]').forEach((btn) => {
            btn.addEventListener('click', () => {
                userInput.value = btn.getAttribute('data-demo-email') || '';
                passInput.value = btn.getAttribute('data-demo-password') || '';
                userInput.dispatchEvent(new Event('input', { bubbles: true }));
                passInput.dispatchEvent(new Event('input', { bubbles: true }));
                passInput.focus();
                showToast('Identifiants de démonstration pré-remplis. Cliquez sur « Se connecter ».', 'info', 3200);
            });
        });
    }

    function boot() {
        refreshIcons();
        initLoginDemo();
        initSidebar();
        initDropdowns();
        initModals();
        initToasts();
        initConfirm();
        initCopy();
        initAutoSubmit();
        initPalette();
        initCharts();
        initDocForm();
        initPaymentForm();
        initKanban();
        initStockForms();
        initMisc();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();
