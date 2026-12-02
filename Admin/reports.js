import { adminRequest, adminErrorMessage } from './admin-api.js';

const form = document.getElementById('report-filters');
const fields = document.getElementById('filter-fields');
const results = document.getElementById('report-results');
const message = document.getElementById('message');
const serviceSelect = document.getElementById('report-service');
const exportButtons = [...document.querySelectorAll('[data-export]')];
let appliedFilters = null;
let busy = false;

function paramsFor(filters) {
    return new URLSearchParams(Object.entries(filters).filter(([, value]) => value !== '' && value !== null));
}

function display(value) { return value === null || value === '' ? '—' : String(value); }

function tableRows(id, rows, columns, emptyMessage) {
    const body = document.getElementById(id);
    body.replaceChildren();
    for (const row of rows) {
        const tr = document.createElement('tr');
        for (const column of columns) {
            const td = document.createElement('td');
            td.textContent = display(row[column]);
            tr.appendChild(td);
        }
        body.appendChild(tr);
    }
    if (!rows.length) {
        const tr = document.createElement('tr');
        const td = document.createElement('td');
        td.colSpan = columns.length;
        td.textContent = emptyMessage;
        tr.appendChild(td);
        body.appendChild(tr);
    }
}

function render(report) {
    const stats = document.getElementById('report-stats');
    stats.replaceChildren();
    const labels = { visits: 'Total visits', uniqueUsers: 'Unique participants', served: 'Served visits',
        uniqueUsersServed: 'Unique users served', averageWaitMinutes: 'Average wait (min)', waiting: 'Waiting',
        left: 'Left', removed: 'Removed', no_show: 'No-show' };
    for (const [key, label] of Object.entries(labels)) {
        const item = document.createElement('div');
        const title = document.createElement('dt');
        const value = document.createElement('dd');
        title.textContent = label;
        value.textContent = display(report.summary[key]);
        item.append(title, value);
        stats.appendChild(item);
    }
    const counts = ['visits', 'served', 'waiting', 'left', 'removed', 'no_show', 'averageWaitMinutes'];
    tableRows('report-users', report.users, ['id', 'username', 'name', 'role', ...counts], 'No registered accounts.');
    tableRows('report-services', report.services, ['name', 'description', 'expectedDuration', 'priority', 'queueStatus', ...counts], 'No services available.');
    tableRows('report-history', report.history, ['entryId', 'username', 'name', 'serviceName', 'status', 'joinedAt', 'completedAt', 'waitMinutes'], 'No queue visits match these filters.');
    document.getElementById('history-count').textContent = `${report.history.length} visits, newest first.`;
    const serviceName = report.filters.serviceId === null ? 'All services' : report.services[0].name;
    document.getElementById('report-context').textContent = `${serviceName} · Joined ${report.filters.from ?? 'any date'} through ${report.filters.to ?? 'any date'} · Generated ${report.generatedAt} (${report.clock}).`;
    results.hidden = false;
}

function setBusy(value) {
    busy = value;
    fields.disabled = value;
    exportButtons.forEach(button => { button.disabled = value || appliedFilters === null; });
    results.setAttribute('aria-busy', String(value));
}

async function generate(filters) {
    if (busy) return;
    setBusy(true);
    message.textContent = 'Generating report…';
    try {
        const { report } = await adminRequest(`reports.php?${paramsFor(filters)}`);
        appliedFilters = report.filters;
        render(report);
        message.textContent = report.summary.visits ? 'Report generated.' : 'Report generated. No visits match these filters.';
    } catch (error) {
        appliedFilters = null;
        results.hidden = true;
        message.textContent = adminErrorMessage(error);
    } finally { setBusy(false); }
}

form.addEventListener('submit', event => {
    event.preventDefault();
    generate(Object.fromEntries(new FormData(form)));
});
form.addEventListener('input', () => {
    if (appliedFilters) message.textContent = 'Filters changed. Select Generate report to update the results and exports.';
});
document.getElementById('reset-filters').addEventListener('click', () => {
    form.reset();
    generate({});
});

for (const button of exportButtons) {
    button.addEventListener('click', async () => {
        if (busy || appliedFilters === null) return;
        const section = button.dataset.export;
        const params = paramsFor(appliedFilters);
        params.set('format', 'pdf');
        params.set('section', section);
        setBusy(true);
        message.textContent = 'Preparing PDF…';
        try {
            const response = await fetch(`../Backend/reports.php?${params}`, { credentials: 'same-origin', cache: 'no-store' });
            if (!response.ok) {
                const body = await response.json();
                const error = new Error(body.error || 'PDF download failed.');
                error.status = response.status;
                throw error;
            }
            if (!response.headers.get('content-type')?.includes('application/pdf')) throw new Error('The server did not return PDF.');
            const url = URL.createObjectURL(await response.blob());
            const link = document.createElement('a');
            link.href = url;
            link.download = `queuesmart-${section}.pdf`;
            document.body.appendChild(link);
            link.click();
            link.remove();
            setTimeout(() => URL.revokeObjectURL(url), 1000);
            message.textContent = 'PDF downloaded using the displayed report filters.';
        } catch (error) {
            if (error.status === 401 || error.status === 403) { results.hidden = true; appliedFilters = null; }
            message.textContent = adminErrorMessage(error);
        } finally { setBusy(false); }
    });
}

async function initialize() {
    try {
        const { services } = await adminRequest('list-services.php');
        for (const service of services) {
            const option = document.createElement('option');
            option.value = service.id;
            option.textContent = service.name;
            serviceSelect.appendChild(option);
        }
        await generate({});
    } catch (error) { message.textContent = adminErrorMessage(error); }
}
initialize();
