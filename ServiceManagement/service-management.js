import { adminRequest, adminErrorMessage } from "../Admin/admin-api.js";

const form = document.getElementById("service-form");
const list = document.getElementById("service-list");
const message = document.getElementById("message");
const nameInput = document.getElementById("service-name");
const descriptionInput = document.getElementById("service-description");
const durationInput = document.getElementById("service-duration");
const priorityInput = document.getElementById("service-priority");
let services = [];
let editingServiceId = null;
let busy = false;

function setBusy(value) {
    busy = value;
    for (const control of [...form.elements, ...list.querySelectorAll("button")]) control.disabled = value;
}

function resetForm() {
    form.reset();
    editingServiceId = null;
    document.getElementById("form-title").textContent = "Create Service";
    document.getElementById("form-description").textContent = "Add a service and its queue.";
    document.getElementById("save-service").textContent = "Create Service";
    document.getElementById("cancel-edit").hidden = true;
}

function renderServices() {
    list.replaceChildren();
    if (services.length === 0) {
        const item = document.createElement("tr");
        const cell = document.createElement("td");
        cell.colSpan = 5;
        cell.className = "empty-cell";
        cell.textContent = "No services yet. Use the form to create one.";
        item.appendChild(cell);
        list.appendChild(item);
    }
    for (const service of services) {
        const item = document.createElement("tr");
        const details = document.createElement("td");
        details.className = "name-cell";
        const name = document.createElement("span");
        name.className = "service-name";
        name.textContent = service.name;
        const description = document.createElement("span");
        description.className = "service-description";
        description.textContent = service.description;
        details.append(name, description);
        item.appendChild(details);
        for (const value of [`${service.expectedDuration} min`, service.priority[0].toUpperCase() + service.priority.slice(1)]) {
            const cell = document.createElement("td");
            cell.textContent = value;
            item.appendChild(cell);
        }
        const statusCell = document.createElement("td");
        const status = document.createElement("span");
        status.className = `status-badge${service.isOpen ? " is-filled" : ""}`;
        status.textContent = service.isOpen ? "Open" : "Closed";
        statusCell.appendChild(status);
        item.appendChild(statusCell);
        const edit = document.createElement("button");
        edit.type = "button";
        edit.textContent = "Edit";
        edit.setAttribute("aria-label", `Edit ${service.name}`);
        edit.addEventListener("click", () => {
            if (busy) return;
            editingServiceId = service.id;
            nameInput.value = service.name;
            descriptionInput.value = service.description;
            durationInput.value = service.expectedDuration;
            priorityInput.value = service.priority;
            document.getElementById("form-title").textContent = "Edit Service";
            document.getElementById("form-description").textContent = `Update ${service.name}.`;
            document.getElementById("save-service").textContent = "Save Changes";
            document.getElementById("cancel-edit").hidden = false;
            message.textContent = "";
            nameInput.focus();
        });
        const actionsCell = document.createElement("td");
        actionsCell.appendChild(edit);
        item.appendChild(actionsCell);
        list.appendChild(item);
    }
}

async function loadServices() {
    const data = await adminRequest("list-services.php");
    services = data.services;
    renderServices();
}

form.addEventListener("submit", async event => {
    event.preventDefault();
    if (busy) return;
    const editing = editingServiceId !== null;
    const input = { name: nameInput.value, description: descriptionInput.value,
        expectedDuration: Number(durationInput.value), priority: priorityInput.value };
    if (editing) input.serviceId = editingServiceId;
    setBusy(true);
    message.textContent = "Saving…";
    try {
        const { service } = await adminRequest(editing ? "update-service.php" : "create-service.php", input);
        // Clear the form only after MySQL confirms the save.
        resetForm();
        message.textContent = `${service.name} was ${editing ? "updated" : "created"}.`;
        try { await loadServices(); }
        catch (error) { message.textContent += " Saved, but the list could not refresh: " + adminErrorMessage(error); }
    } catch (error) { message.textContent = adminErrorMessage(error); }
    finally { setBusy(false); }
});

document.getElementById("cancel-edit").addEventListener("click", () => {
    if (busy) return;
    resetForm();
    message.textContent = "Edit canceled. No changes saved.";
});

async function refreshPage() {
    if (busy) return;
    setBusy(true);
    try { await loadServices(); }
    catch (error) { list.replaceChildren(); message.textContent = adminErrorMessage(error); }
    finally { setBusy(false); }
}
window.addEventListener("focus", refreshPage);
window.addEventListener("pageshow", event => { if (event.persisted) refreshPage(); });
refreshPage();
