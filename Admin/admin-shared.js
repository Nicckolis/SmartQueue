import { adminRequest, adminErrorMessage } from "./admin-api.js";

const message = document.getElementById("message");
const dashboardBody = document.getElementById("dashboard-services");
const queueBody = document.getElementById("queue-list");
const serveButton = document.getElementById("serve-next");
const queueService = document.getElementById("queue-service");
const refreshButton = document.getElementById("refresh-queue");
let busy = false;
let queue = [];
let services = [];

function addCell(row, text) {
    const cell = document.createElement("td");
    cell.textContent = text;
    row.appendChild(cell);
    return cell;
}

function setBusy(value) {
    busy = value;
    if (serveButton) serveButton.disabled = value || queue.length === 0;
    if (queueService) queueService.disabled = value;
    if (refreshButton) refreshButton.disabled = value;
    for (const button of dashboardBody?.querySelectorAll("button") || []) button.disabled = value;
    for (const button of queueBody?.querySelectorAll("button") || []) button.disabled = value || button.dataset.boundary === "true";
}

function renderDashboard(services) {
    dashboardBody.replaceChildren();
    document.getElementById("dashboard-summary").textContent = `${services.length} services | ${queue.length} people waiting`;
    if (!services.length) {
        const row = document.createElement("tr");
        const cell = addCell(row, "No services available.");
        cell.colSpan = 4;
        cell.className = "empty-cell";
        dashboardBody.appendChild(row);
    }
    for (const service of services) {
        const row = document.createElement("tr");
        addCell(row, service.name).className = "name-cell";
        addCell(row, queue.filter(entry => entry.serviceId === service.id).length).className = "numeric";
        const status = document.createElement("span");
        status.className = `status-badge${service.isOpen ? " is-filled" : ""}`;
        status.textContent = service.isOpen ? "Open" : "Closed";
        addCell(row, "").appendChild(status);
        const button = document.createElement("button");
        button.type = "button";
        button.textContent = service.isOpen ? "Close Queue" : "Open Queue";
        button.setAttribute("aria-label", `${button.textContent} for ${service.name}`);
        button.addEventListener("click", () => changeQueue("set-service-open.php",
            { serviceId: service.id, isOpen: !service.isOpen },
            () => `${service.name} is now ${service.isOpen ? "closed" : "open"}.`));
        addCell(row, "").appendChild(button);
        dashboardBody.appendChild(row);
    }
}

function personLabel(entry) { return entry.name || entry.username || `User ${entry.userId}`; }

function updateQueueServices() {
    const selected = queueService.value;
    queueService.replaceChildren(new Option('All services (complete queue)', ''));
    for (const service of services) {
        queueService.appendChild(new Option(`${service.name}${service.isOpen ? '' : ' (closed)'}`, String(service.id)));
    }
    queueService.value = services.some(service => String(service.id) === selected) ? selected : '';
}

function renderQueue() {
    queueBody.replaceChildren();
    const serviceId = queueService.value ? Number(queueService.value) : null;
    const visible = queue.filter(entry => serviceId === null || entry.serviceId === serviceId);
    const service = services.find(service => service.id === serviceId);
    document.getElementById("queue-status").textContent = service
        ? `${visible.length} waiting in this service (${service.isOpen ? 'open' : 'closed'}) | ${queue.length} in the shared queue`
        : `${queue.length} ${queue.length === 1 ? "person" : "people"} waiting in the shared queue`;
    const empty = document.getElementById("empty-queue");
    empty.hidden = visible.length !== 0;
    empty.textContent = service ? 'No people are waiting for this service.' : 'No people are waiting.';
    document.getElementById("next-in-line").hidden = queue.length === 0;
    document.getElementById("next-user").textContent = queue.length ? `${personLabel(queue[0])} (User ${queue[0].userId}) · ${queue[0].serviceName}` : "";
    visible.forEach((entry, index) => {
        const row = document.createElement("tr");
        row.classList.toggle("is-next", entry === queue[0]);
        const position = document.createElement("span");
        position.className = "position-badge";
        position.textContent = entry.position;
        const positionCell = addCell(row, "");
        positionCell.className = "numeric";
        positionCell.appendChild(position);
        const person = addCell(row, personLabel(entry));
        person.className = 'name-cell';
        const detail = document.createElement('span');
        detail.className = 'queue-user-detail';
        detail.textContent = `User ${entry.userId}`;
        person.appendChild(detail);
        addCell(row, entry.serviceName).className = "name-cell";
        addCell(row, `${entry.waitMinutes} min`).className = "numeric";
        const actions = document.createElement('div');
        actions.className = 'queue-actions';
        for (const [direction, offset, label] of [['up', -1, 'Move Up'], ['down', 1, 'Move Down']]) {
            const neighbor = visible[index + offset];
            const button = document.createElement('button');
            button.type = 'button';
            button.textContent = label;
            button.setAttribute('aria-label', `${label}: ${personLabel(entry)}`);
            button.dataset.boundary = String(!neighbor);
            button.disabled = busy || !neighbor;
            button.addEventListener('click', () => {
                if (!neighbor || busy) return;
                changeQueue('move-queue-user.php',
                    {entryId: entry.entryId, direction, serviceId, neighborEntryId: neighbor.entryId},
                    () => `${personLabel(entry)} moved ${direction}.`);
            });
            actions.appendChild(button);
        }
        const remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'delete-button';
        remove.textContent = 'Remove';
        remove.disabled = busy;
        remove.setAttribute('aria-label', `Remove ${personLabel(entry)} from the queue`);
        remove.addEventListener('click', () => {
            if (busy || !confirm(`Remove ${personLabel(entry)} from the waiting queue? This visit will remain in history as removed.`)) return;
            changeQueue('remove-queue-user.php', {entryId: entry.entryId}, () => `${personLabel(entry)} was removed from the queue.`);
        });
        actions.appendChild(remove);
        addCell(row, '').appendChild(actions);
        queueBody.appendChild(row);
    });
}

async function loadPage() {
    const result = await adminRequest("admin-queue.php");
    queue = result.queue;
    const data = await adminRequest("list-services.php");
    services = data.services;
    if (dashboardBody) renderDashboard(services);
    if (queueBody) { updateQueueServices(); renderQueue(); }
}

function clearUnavailableData() {
    queue = [];
    dashboardBody?.replaceChildren();
    queueBody?.replaceChildren();
    if (dashboardBody) document.getElementById("dashboard-summary").textContent = "Service data unavailable.";
    if (queueBody) {
        document.getElementById("queue-status").textContent = "Queue data unavailable.";
        document.getElementById("next-in-line").hidden = true;
        document.getElementById("empty-queue").hidden = true;
    }
}

async function changeQueue(file, data, successMessage) {
    if (busy) return;
    setBusy(true);
    message.textContent = "Saving…";
    try {
        const result = await adminRequest(file, data);
        message.textContent = successMessage(result);
        // A refresh failure does not mean the saved operation failed.
        try { await loadPage(); }
        catch (error) { clearUnavailableData(); message.textContent += " Refresh failed: " + adminErrorMessage(error); }
    } catch (error) {
        message.textContent = adminErrorMessage(error);
        if (error.status === 409 || error.status === 404) {
            try { await loadPage(); }
            catch (refreshError) { clearUnavailableData(); message.textContent += ' ' + adminErrorMessage(refreshError); }
        }
    }
    finally { setBusy(false); }
}

serveButton?.addEventListener("click", () => changeQueue("serve-next.php", {},
    result => result.served ? `User ${result.served.userId} was served.` : "No users are waiting."));

async function refreshPage() {
    if (busy) return;
    setBusy(true);
    try { await loadPage(); message.textContent = ''; }
    catch (error) {
        clearUnavailableData();
        message.textContent = adminErrorMessage(error);
    } finally { setBusy(false); }
}
window.addEventListener("focus", refreshPage);
queueService?.addEventListener('change', () => { if (!busy) renderQueue(); });
refreshButton?.addEventListener('click', refreshPage);
window.addEventListener("pageshow", event => { if (event.persisted) refreshPage(); });
refreshPage();
