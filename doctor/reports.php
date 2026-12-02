<?php
require_once __DIR__ . "/../includes/auth.php";
require_role('doctor');

$page_title = "My Reports";
$report_export = true;  
$nav_links = [
    ['label' => 'Dashboard', 'url' => 'dashboard.php'],
    ['label' => 'Patients',  'url' => 'patients.php'],
    ['label' => 'Appointments', 'url' => 'appointments.php'],
    ['label' => 'Reports', 'url' => 'reports.php', 'active' => true],
];

ob_start();
?>
<div class="card">
    <div class="report-toolbar">
        <div class="field"><label>From</label><input type="date" id="dateFrom"></div>
        <div class="field"><label>To</label><input type="date" id="dateTo"></div>
    </div>

    <div class="kpi-grid" id="kpiGrid">
        <div class="kpi-card" style="--kpi-accent: var(--indigo); --kpi-icon-bg: var(--indigo-tint);">
            <div class="kpi-icon"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 11 12 14 22 4"/><path d="M21 12v7a2 2 0 01-2 2H5a2 2 0 01-2-2V5a2 2 0 012-2h11"/></svg></div>
            <div class="kpi-number kpi-skeleton" id="kpiTotalConsults">—</div>
            <div class="kpi-label">Consultations</div>
        </div>
        <div class="kpi-card" style="--kpi-accent: var(--teal); --kpi-icon-bg: var(--teal-tint);">
            <div class="kpi-icon"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="9" cy="7" r="4"/><path d="M2 21v-2a4 4 0 014-4h6a4 4 0 014 4v2"/></svg></div>
            <div class="kpi-number kpi-skeleton" id="kpiDistinctPatients">—</div>
            <div class="kpi-label">Distinct Patients Seen</div>
        </div>
    </div>
</div>

<div class="section-block">
    <div class="section-block-title">Appointment Outcomes</div>
    <div class="card" id="statusChartCard"></div>
</div>

<div class="section-block">
    <div class="section-block-title">Most Common Diagnoses</div>
    <div class="report-note">
        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
        <span id="dxCoverage">Counts are grouped by ICD-10-CM code.</span>
    </div>
    <div class="card" id="diagnosisCard">
        <div class="loading-state" id="diagnosisLoading">Loading…</div>
    </div>
</div>

<style>
.loading-state, .empty-note { text-align: center; padding: 32px 20px; color: var(--text-muted); font-size: 0.85rem; }

.dx-row { padding: 11px 0; border-bottom: 1px solid var(--border); }
.dx-row:first-child { padding-top: 0; }
.dx-row:last-child { border-bottom: none; padding-bottom: 0; }
.dx-top { display: flex; align-items: baseline; gap: 10px; margin-bottom: 7px; }
.dx-code { font-family: monospace; font-weight: 800; font-size: 0.78rem; color: var(--indigo-dark); background: var(--indigo-tint); padding: 1px 8px; border-radius: 6px; flex-shrink: 0; }
.dx-code.muted { color: var(--text-muted); background: var(--bg); font-family: 'Plus Jakarta Sans', sans-serif; font-weight: 700; }
.dx-name { font-size: 0.84rem; flex: 1; min-width: 0; overflow-wrap: anywhere; }
.dx-count { font-weight: 700; font-size: 0.86rem; flex-shrink: 0; }
.dx-track { height: 8px; background: var(--bg); border-radius: 999px; overflow: hidden; }
.dx-fill { height: 100%; border-radius: 999px; background: var(--indigo); }
.dx-fill.muted { background: #9A93B3; }
</style>
<?php
$page_content = ob_get_clean();
require __DIR__ . "/../includes/dashboard_shell.php";
?>

<script>
function escapeHtml(str) {
    const div = document.createElement('div');
    div.textContent = str ?? '';
    return div.innerHTML;
}
function formatStatus(s) {
    const map = { scheduled: 'Scheduled', completed: 'Completed', cancelled: 'Cancelled', no_show: 'No-show' };
    return map[s] || s;
}
const statusColors = { scheduled: '#4F3FBF', completed: '#0F3D3E', cancelled: '#B3261E', no_show: '#B45309' };

function dxRow(code, name, cnt, max, muted) {
    const tone = muted ? ' muted' : '';
    return `
        <div class="dx-row">
            <div class="dx-top">
                <span class="dx-code${tone}">${escapeHtml(code)}</span>
                <span class="dx-name">${escapeHtml(name)}</span>
                <span class="dx-count">${cnt}</span>
            </div>
            <div class="dx-track"><div class="dx-fill${tone}" style="width:${(cnt / max * 100)}%;"></div></div>
        </div>
    `;
}

const dateFrom = document.getElementById('dateFrom');
const dateTo   = document.getElementById('dateTo');
const today = new Date();
dateTo.value = today.toISOString().slice(0, 10);
dateFrom.value = new Date(today.getFullYear(), today.getMonth(), 1).toISOString().slice(0, 10);

async function loadReport() {
    const statusCard = document.getElementById('statusChartCard');
    const diagnosisCard = document.getElementById('diagnosisCard');
    const coverageEl = document.getElementById('dxCoverage');

    try {
        const params = new URLSearchParams({ date_from: dateFrom.value, date_to: dateTo.value });
        const response = await fetch('<?= base_url("api/reports_doctor.php") ?>?' + params.toString());
        const data = await response.json();
        if (!data.success) return;

        const setKpi = (id, value) => { const el = document.getElementById(id); el.textContent = value; el.classList.remove('kpi-skeleton'); };
        setKpi('kpiTotalConsults', data.total_consultations);
        setKpi('kpiDistinctPatients', data.distinct_patients);

        const maxCount = Math.max(...Object.values(data.status_breakdown), 1);
        statusCard.innerHTML = Object.entries(data.status_breakdown).map(([status, cnt]) => `
            <div class="bar-chart-row">
                <span class="bar-chart-label">${formatStatus(status)}</span>
                <div class="bar-chart-track"><div class="bar-chart-fill" style="width:${(cnt/maxCount*100)}%;background:${statusColors[status]};"></div></div>
                <span class="bar-chart-value">${cnt}</span>
            </div>
        `).join('');

        const coded = data.coded_total;
        const uncoded = data.uncoded_total;
        const withDx = coded + uncoded;

        if (withDx === 0) {
            diagnosisCard.innerHTML = '<div class="empty-note">No diagnoses recorded in this range.</div>';
            coverageEl.textContent = 'Counts are grouped by ICD-10-CM code.';
        } else {
            const maxDx = Math.max(...data.diagnosis_coded.map(d => d.cnt), uncoded, 1);
            let html = data.diagnosis_coded.map(d => dxRow(d.diagnosis_code, d.diagnosis_name || '', d.cnt, maxDx, false)).join('');
            if (uncoded > 0) {
                html += dxRow('No code', 'Typed manually without a standard code', uncoded, maxDx, true);
            }
            diagnosisCard.innerHTML = html;
            coverageEl.textContent = `${coded} of ${withDx} diagnoses in this range have an ICD-10-CM code (${Math.round(coded / withDx * 100)}%). Manually typed diagnoses are listed separately.`;
        }
    } catch (err) {
        // fail quietly — reports are non-critical
    }
}

dateFrom.addEventListener('change', loadReport);
dateTo.addEventListener('change', loadReport);
loadReport();
</script>