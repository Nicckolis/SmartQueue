const container = document.querySelector('#user-box');
const tpl = document.querySelector('#user-card');
const errorElement = document.getElementById('userManageError');
const searchInput = document.getElementById('user-search');
const roleFilter = document.getElementById('user-role-filter');
const countElement = document.getElementById('user-count');
const LOGIN_PAGE = '../LogIn/queue-login.html';
let users = [];
let busy = false;

function denyAccess() {
    window.location.replace(LOGIN_PAGE);
}

function setBusy(value) {
    busy = value;
    searchInput.disabled = value;
    roleFilter.disabled = value;
    for (const button of container.querySelectorAll('button')) button.disabled = value;
    container.setAttribute('aria-busy', String(value));
}

function renderUsers() {
    const query = searchInput.value.trim().toLowerCase();
    const visibleUsers = users.filter(user => `${user.name} ${user.username}`.toLowerCase().includes(query)
        && (roleFilter.value === 'all' || user.role === roleFilter.value));
    const fragment = document.createDocumentFragment();
    for (const user of visibleUsers) {
        const node = tpl.content.cloneNode(true);
        node.querySelector('.user').dataset.username = user.username;
        node.querySelector('.user-name').textContent = user.name || 'Name not provided';
        node.querySelector('.username').textContent = user.username;
        const badge = node.querySelector('.role');
        badge.textContent = user.role === 'admin' ? 'Admin' : 'User';
        badge.classList.toggle('is-filled', user.role === 'admin');
        node.querySelector('[data-action="promote"]').hidden = user.role === 'admin';
        node.querySelector('[data-action="demote"]').hidden = user.role !== 'admin';
        for (const button of node.querySelectorAll('button')) {
            button.disabled = busy;
            button.setAttribute('aria-label', `${button.textContent.trim()}: ${user.username}`);
        }
        fragment.appendChild(node);
    }
    if (!visibleUsers.length) {
        const row = document.createElement('tr');
        const cell = document.createElement('td');
        cell.colSpan = 4;
        cell.className = 'empty-cell';
        cell.textContent = users.length ? 'No accounts match these filters.' : 'No accounts available.';
        row.appendChild(cell);
        fragment.appendChild(row);
    }
    container.replaceChildren(fragment);
    countElement.textContent = `Showing ${visibleUsers.length} of ${users.length} accounts`;
}

async function loadUsers() {
    const userList = await accountStorage.getUserDetails();
    if (userList === false) {
        container.replaceChildren();
        countElement.textContent = 'Account data unavailable.';
        if (!(await accountStorage.isCurrentUserAdmin())) denyAccess();
        throw new Error(accountStorage.lastError || 'Could not load accounts.');
    }
    users = userList.map(user => ({
        username: user.username,
        role: user.role,
        name: [user.first_name, user.last_name].map(part => (part || '').trim()).filter(Boolean).join(' '),
    }));
    renderUsers();
}

searchInput.addEventListener('input', renderUsers);
roleFilter.addEventListener('change', renderUsers);

const actions = {
    delete: user => accountStorage.removeAccount(user),
    promote: user => accountStorage.addAdmin(user),
    demote: user => accountStorage.removeAdmin(user),
};

container.addEventListener('click', async event => {
    const button = event.target.closest('button[data-action]');
    if (!button || button.disabled || busy) return;
    const action = button.dataset.action;
    const username = button.closest('.user').dataset.username;
    if (!actions[action]) return;
    if (action === 'delete' && !confirm(`Delete ${username}?`)) return;
    setBusy(true);
    errorElement.textContent = '';
    try {
        if (!(await accountStorage.isCurrentUserAdmin())) return denyAccess();
        if (!(await actions[action](username))) {
            throw new Error(accountStorage.lastError || 'The account could not be updated.');
        }
        errorElement.textContent = action === 'delete' ? `${username} was deleted.`
            : `${username} is now ${action === 'promote' ? 'an admin' : 'a user'}.`;
        // Preserve the selected search and role filter after an account changes.
        try { await loadUsers(); }
        catch (error) { errorElement.textContent += ` Refresh failed: ${error.message}`; }
    } catch (error) {
        errorElement.textContent = error.message || 'The account could not be updated.';
    } finally {
        setBusy(false);
    }
});

(async () => {
    setBusy(true);
    try {
        if (!(await accountStorage.isCurrentUserAdmin())) return denyAccess();
        await loadUsers();
    } catch (error) {
        errorElement.textContent = error.message || 'Could not load accounts.';
        countElement.textContent = 'Account data unavailable.';
    } finally {
        setBusy(false);
    }
})();
