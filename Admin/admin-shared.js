import { adminRequest, adminErrorMessage } from "./admin-api.js";

const message = document.getElementById("message");
const dashboardBody = document.getElementById("dashboard-services");
const queueBody = document.getElementById("queue-list");
const serveButton = document.getElementById("serve-next");
let busy = false;
let queue = [];

function addCell(row, text) {
    const cell = document.createElement("td");
    cell.textContent = text;
    row.appendChild(cell);
    return cell;
}

function setBusy(value) {
    busy = value;
    if (serveButton) serveButton.disabled = value || queue.length === 0;
    for (const button of dashboardBody?.querySelectorAll("button") || []) button.disabled = value;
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

function renderQueue() {
    queueBody.replaceChildren();
    document.getElementById("queue-status").textContent = `${queue.length} ${queue.length === 1 ? "person" : "people"} waiting`;
    document.getElementById("empty-queue").hidden = queue.length !== 0;
    document.getElementById("next-in-line").hidden = queue.length === 0;
    document.getElementById("next-user").textContent = queue.length ? `User ${queue[0].userId} · ${queue[0].serviceName}` : "";
    for (const entry of queue) {
        const row = document.createElement("tr");
        row.classList.toggle("is-next", entry === queue[0]);
        const position = document.createElement("span");
        position.className = "position-badge";
        position.textContent = entry.position;
        const positionCell = addCell(row, "");
        positionCell.className = "numeric";
        positionCell.appendChild(position);
        addCell(row, entry.userId).className = "numeric";
        addCell(row, entry.serviceName).className = "name-cell";
        addCell(row, `${entry.waitMinutes} min`).className = "numeric";
        queueBody.appendChild(row);
    }
}

async function loadPage() {
    const result = await adminRequest("admin-queue.php");
    queue = result.queue;
    if (dashboardBody) {
        const data = await adminRequest("list-services.php");
        renderDashboard(data.services);
    }
    if (queueBody) renderQueue();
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
    } catch (error) { message.textContent = adminErrorMessage(error); }
    finally { setBusy(false); }
}

serveButton?.addEventListener("click", () => changeQueue("serve-next.php", {},
    result => result.served ? `User ${result.served.userId} was served.` : "No users are waiting."));

async function refreshPage() {
    if (busy) return;
    setBusy(true);
    try { await loadPage(); }
    catch (error) {
        clearUnavailableData();
        message.textContent = adminErrorMessage(error);
    } finally { setBusy(false); }
}
window.addEventListener("focus", refreshPage);
window.addEventListener("pageshow", event => { if (event.persisted) refreshPage(); });
refreshPage();
