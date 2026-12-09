// Report selection, local configuration state, and read-only previews.
let reportPreviewValid = false;
let currentPreviewController = null;
let previewRevision = 0;
let previewTimer;
let activeReportType = null;
let lastReportType = 'reservations';
let catalogScroll = 0;
let catalogFocus = null;
const reportConfigurations = new Map();
const reportElement = id => document.getElementById(id);
const reportForm = () => reportElement('reportForm');

function defaultReportConfiguration() {
    return { values: {}, datePreset: 'this_month', columns: null, format: 'csv', columnsOpen: false };
}

function saveReportConfiguration() {
    if (!activeReportType) return;
    const values = {};
    for (const input of reportForm().querySelectorAll('input[name],select[name]')) {
        if (['report_type', 'date_preset', 'columns[]'].includes(input.name) || input.disabled) continue;
        values[input.name] = input.value;
    }
    reportConfigurations.set(activeReportType, {
        values, datePreset: reportElement('hiddenDatePreset').value,
        columns: [...reportElement('columnCheckboxes').querySelectorAll('input:checked')].map(input => input.value),
        format: reportElement('exportFormat').value,
        columnsOpen: !reportElement('columnCheckboxes').hidden
    });
}

function dateForInput(date) {
    return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
}

function applyDatePreset(preset) {
    // Calendar dates use the hotel's timezone, independently of the staff device.
    const parts = new Intl.DateTimeFormat('en-US', { timeZone: 'Asia/Manila', year: 'numeric', month: 'numeric', day: 'numeric' }).formatToParts(new Date());
    const value = type => Number(parts.find(part => part.type === type).value);
    const today = new Date(value('year'), value('month') - 1, value('day'), 12);
    let start = new Date(today), end = new Date(today);
    if (preset === 'last_7_days') start.setDate(start.getDate() - 6);
    else if (preset === 'last_30_days') start.setDate(start.getDate() - 29);
    else if (preset === 'this_month') {
        start = new Date(today.getFullYear(), today.getMonth(), 1, 12);
        end = new Date(today.getFullYear(), today.getMonth() + 1, 0, 12);
    } else if (preset === 'last_month') {
        start = new Date(today.getFullYear(), today.getMonth() - 1, 1, 12);
        end = new Date(today.getFullYear(), today.getMonth(), 0, 12);
    } else if (preset === 'this_year') {
        start = new Date(today.getFullYear(), 0, 1, 12);
        end = new Date(today.getFullYear(), 11, 31, 12);
    }
    reportElement('inputStartDate').value = preset === 'all_time' ? '' : dateForInput(start);
    reportElement('inputEndDate').value = preset === 'all_time' ? '' : dateForInput(end);
    reportElement('hiddenDatePreset').value = preset;
    syncDateButtons();
}

function syncDateButtons() {
    document.querySelectorAll('.date-btn').forEach(button => {
        const active = button.dataset.preset === reportElement('hiddenDatePreset').value;
        button.classList.toggle('active', active);
        button.setAttribute('aria-pressed', String(active));
    });
}

function setDatePreset(preset) { applyDatePreset(preset); triggerPreview(); }
function setCustomDate() {
    reportElement('hiddenDatePreset').value = 'custom';
    syncDateButtons();
    triggerPreview();
}

function renderColumnCheckboxes(type, chosen = null) {
    const definition = reportDefinitions[type];
    const selected = chosen ?? definition.default_cols;
    const container = reportElement('columnCheckboxes');
    container.replaceChildren();
    for (const [key, text] of Object.entries(definition.all_cols)) {
        const label = document.createElement('label');
        label.className = 'col-checkbox-label';
        const input = document.createElement('input');
        input.type = 'checkbox'; input.name = 'columns[]'; input.value = key; input.checked = selected.includes(key);
        input.addEventListener('change', onColumnCheckboxChanged);
        const span = document.createElement('span'); span.textContent = text;
        label.append(input, span); container.append(label);
    }
    updateColCountBadge();
}

function updateColCountBadge() {
    reportElement('colCountBadge').textContent = `${reportElement('columnCheckboxes').querySelectorAll('input:checked').length} columns selected`;
}
function onColumnCheckboxChanged() { updateColCountBadge(); triggerPreview(); }
function selectAllColumns(checked) {
    reportElement('columnCheckboxes').querySelectorAll('input').forEach(input => input.checked = checked);
    onColumnCheckboxChanged();
}
function resetDefaultColumns() {
    renderColumnCheckboxes(activeReportType); triggerPreview();
}
function toggleColumnBox() {
    const columns = reportElement('columnCheckboxes'); columns.hidden = !columns.hidden;
    document.querySelector('.columns-toggle').setAttribute('aria-expanded', String(!columns.hidden));
}

function selectReportType(type) {
    if (!reportDefinitions[type]) return;
    saveReportConfiguration();
    activeReportType = type; lastReportType = type;
    const configuration = reportConfigurations.get(type) ?? defaultReportConfiguration();
    // Remove hidden report-specific controls from FormData and native validation.
    reportForm().reset();
    reportElement('reportTypeSelect').value = type;
    reportElement('hiddenReportType').value = type;
    reportElement('builderReportName').textContent = reportDefinitions[type].name;
    document.querySelectorAll('.report-card').forEach(card => card.classList.toggle('active-card', card.dataset.reportType === type));
    document.querySelectorAll('.dynamic-filter-group').forEach(group => {
        const active = group.id === `filters_${type}`;
        group.classList.toggle('filter-hidden', !active);
        group.querySelectorAll('input,select').forEach(input => input.disabled = !active);
    });
    const hasDate = reportDefinitions[type].has_date;
    reportElement('dateFilterSection').hidden = !hasDate;
    reportElement('dateFilterSection').style.display = hasDate ? 'flex' : 'none';
    reportElement('inputStartDate').disabled = !hasDate;
    reportElement('inputEndDate').disabled = !hasDate;
    applyDatePreset(configuration.datePreset);
    for (const input of reportForm().querySelectorAll('input[name],select[name]')) {
        if (!input.disabled && Object.hasOwn(configuration.values, input.name)) input.value = configuration.values[input.name];
    }
    renderColumnCheckboxes(type, configuration.columns);
    reportElement('exportFormat').value = configuration.format;
    reportElement('columnCheckboxes').hidden = !configuration.columnsOpen;
    document.querySelector('.columns-toggle').setAttribute('aria-expanded', String(configuration.columnsOpen));
    reportElement('reportShortStays').hidden = true;
    syncDateButtons();
}

function setReportRoute(hash) {
    if (location.hash === hash) { renderReportRoute(); return; }
    history.pushState(null, '', location.pathname + location.search + hash);
    renderReportRoute();
}
function openReport(type) {
    if (reportDefinitions[type]) setReportRoute(`#report/${type}`);
}
function renderReportRoute() {
    const hash = location.hash;
    const candidate = hash.startsWith('#report/') ? hash.slice(8) : null;
    const type = hash === '#reportBuilder' ? lastReportType : (reportDefinitions[candidate] ? candidate : null);
    const workspace = reportElement('reportWorkspace');
    const wasOpen = !workspace.hidden;
    if (type) {
        if (!wasOpen) {
            catalogScroll = window.scrollY;
            catalogFocus = document.activeElement;
        }
        if (activeReportType !== type) selectReportType(type);
        document.querySelectorAll('[data-report-catalog]').forEach(section => section.hidden = true);
        workspace.hidden = false;
        reportElement('builderReportTitle').focus({ preventScroll: true });
        workspace.scrollIntoView({ behavior: 'instant', block: 'start' });
        triggerPreview();
    } else {
        saveReportConfiguration();
        clearTimeout(previewTimer); currentPreviewController?.abort(); previewRevision++;
        workspace.hidden = true;
        document.querySelectorAll('[data-report-catalog]').forEach(section => section.hidden = false);
        if (hash === '#recentExports') {
            const heading = reportElement('recentExportsTitle');
            heading.tabIndex = -1; heading.focus({ preventScroll: true });
            reportElement('recentExports').scrollIntoView({ behavior: 'instant', block: 'start' });
        } else if (wasOpen) {
            const target = catalogFocus?.isConnected && catalogFocus.closest('[data-report-catalog]')
                ? catalogFocus : reportElement(`card_${lastReportType}`)?.querySelector('button');
            target?.focus({ preventScroll: true });
            window.scrollTo({ top: catalogScroll, behavior: 'instant' });
        }
    }
}

function applyPreset(key) {
    const presets = {
        monthly_res: ['reservations', 'this_month', {}],
        pending_payments: ['payments', 'last_30_days', { pay_status: 'pending' }],
        room_inventory: ['inventory', 'this_month', {}],
        guest_requests: ['guest_requests', 'today', {}],
        active_promos: ['promotions', 'this_month', { promo_status: 'active' }]
    };
    if (!presets[key]) return;
    saveReportConfiguration();
    const [type, datePreset, values] = presets[key];
    reportConfigurations.set(type, { ...defaultReportConfiguration(), datePreset, values });
    // Presets intentionally replace this report's configuration.
    activeReportType = null;
    openReport(type);
}

function reportPreviewState(state, message) {
    reportPreviewValid = state === 'ready';
    reportElement('btnDownload').disabled = !reportPreviewValid;
    reportElement('reportPreview').setAttribute('aria-busy', String(state === 'loading'));
    reportElement('reportPreviewStatus').textContent = message;
    reportElement('retryPreview').hidden = state !== 'error';
    // Stale rows and metadata must never appear to describe the new filters.
    reportElement('previewTable').hidden = state !== 'ready';
    document.querySelector('.preview-meta-row').hidden = state !== 'ready';
    if (state !== 'ready') reportElement('reportShortStays').hidden = true;
}

function updateShortStaySummary(summary) {
    const card = reportElement('reportShortStays');
    card.hidden = !summary || activeReportType !== 'reservations';
    if (card.hidden) return;
    const empty = summary.bookings === 0 && summary.hours === 0 && summary.revenue === 0;
    card.classList.toggle('is-empty', empty);
    card.querySelector('[data-short-empty]').hidden = !empty;
    card.querySelector('[data-short-period]').textContent = summary.date_label;
    card.querySelector('[data-short-bookings]').textContent = Number(summary.bookings).toLocaleString();
    card.querySelector('[data-short-hours]').textContent = Number(summary.hours).toLocaleString('en-PH', { minimumFractionDigits: 1, maximumFractionDigits: 1 });
    card.querySelector('[data-short-revenue]').textContent = '₱' + Number(summary.revenue).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

function renderReportPreview(data) {
    const head = document.createElement('tr');
    for (const column of data.columns) {
        const th = document.createElement('th'); th.scope = 'col'; th.textContent = column.label; head.append(th);
    }
    reportElement('previewThead').replaceChildren(head);
    const body = reportElement('previewTbody'); body.replaceChildren();
    if (!data.rows.length) {
        const row = body.insertRow(), cell = row.insertCell();
        cell.colSpan = data.columns.length; cell.className = 'report-empty-cell';
        cell.textContent = 'No records found. Adjust the dates or filters to try again.';
    } else {
        for (const record of data.rows) {
            const row = body.insertRow();
            for (const column of data.columns) {
                const cell = row.insertCell(); const value = String(record[column.key] ?? '');
                if (['res_status', 'payment_status', 'room_status', 'housekeeping_status', 'refund_status', 'request_status', 'status'].includes(column.key)) {
                    const badge = document.createElement('span'); badge.className = 'report-status-badge';
                    const state = value.toLowerCase();
                    badge.dataset.state = state;
                    badge.dataset.tone = ['confirmed', 'paid', 'available', 'clean', 'approved', 'completed', 'active'].includes(state) ? 'positive'
                        : ['cancelled', 'failed', 'rejected', 'maintenance', 'disabled', 'inactive'].includes(state) ? 'negative' : 'neutral';
                    badge.textContent = value.replaceAll('_', ' '); cell.append(badge);
                } else cell.textContent = value;
            }
        }
    }
    reportElement('previewCountText').textContent = `${data.total_records} ${Number(data.total_records) === 1 ? 'record' : 'records'}`;
    reportElement('previewPeriodText').textContent = data.date_label;
    reportElement('previewPillMetric').hidden = !data.summary_metric;
    reportElement('previewMetricText').textContent = data.summary_metric || '';
    updateShortStaySummary(data.short_stays);
}

function triggerPreview() {
    if (!activeReportType || reportElement('reportWorkspace').hidden) return;
    clearTimeout(previewTimer); currentPreviewController?.abort();
    const revision = ++previewRevision;
    const start = reportElement('inputStartDate'), end = reportElement('inputEndDate');
    const datesValid = !reportDefinitions[activeReportType].has_date || (!start.value || !end.value || start.value <= end.value);
    const chosen = [...reportElement('columnCheckboxes').querySelectorAll('input:checked')];
    if (!datesValid || !chosen.length) {
        reportPreviewState('invalid', !datesValid ? 'End date must be on or after the start date.' : 'Select at least one report column.');
        return;
    }
    reportPreviewState('loading', 'Updating preview…');
    // Group changes from presets and fast filter edits into one request.
    previewTimer = setTimeout(async () => {
        currentPreviewController = new AbortController();
        const params = new URLSearchParams(new FormData(reportForm()));
        params.set('action', 'preview');
        try {
            const response = await fetch('reports.php?' + params, { signal: currentPreviewController.signal });
            if (!response.ok) throw new Error('Preview request failed');
            const data = await response.json();
            if (revision !== previewRevision) return;
            if (!data.success || !Array.isArray(data.columns) || !Array.isArray(data.rows)) throw new Error('Invalid preview');
            renderReportPreview(data);
            reportPreviewState(data.total_records ? 'ready' : 'empty', data.total_records ? `Preview ready. Showing ${data.rows.length} of ${data.total_records} records.` : 'No matching records. Adjust your dates or filters.');
            // Empty is a successful preview, but there is nothing to download.
            reportElement('previewTable').hidden = false;
            document.querySelector('.preview-meta-row').hidden = false;
            updateShortStaySummary(data.short_stays);
            saveReportConfiguration();
        } catch (error) {
            if (error.name !== 'AbortError' && revision === previewRevision) reportPreviewState('error', 'Could not load this preview. Try again.');
        }
    }, 120);
}

document.addEventListener('DOMContentLoaded', () => {
    // This view owns scroll restoration, including direct builder links.
    history.scrollRestoration = 'manual';
    document.querySelectorAll('.report-card').forEach(card => card.addEventListener('click', () => openReport(card.dataset.reportType)));
    reportElement('backToReports').addEventListener('click', () => setReportRoute(''));
    reportElement('openReportBuilder').addEventListener('click', event => { event.preventDefault(); openReport(lastReportType); });
    reportElement('openRecentExports').addEventListener('click', event => { event.preventDefault(); setReportRoute('#recentExports'); });
    reportElement('retryPreview').addEventListener('click', triggerPreview);
    reportElement('inputStartDate').setAttribute('aria-label', 'Start date');
    reportElement('inputEndDate').setAttribute('aria-label', 'End date');
    reportElement('exportFormat').setAttribute('aria-label', 'Export format');
    window.addEventListener('popstate', renderReportRoute);
    window.addEventListener('hashchange', renderReportRoute);
    renderReportRoute();
});
