/**
 * ND Downloader Nextcloud App - Admin Settings Handler
 */
(function () {
    'use strict';

    const BACKENDS = [
        { id: 'aria2', title: 'aria2', description: 'Direct HTTP / HTTPS / FTP downloads, Magnet links, and .torrent files.' },
        { id: 'qbittorrent', title: 'qBittorrent', description: 'Magnet links, .torrent files, and remote torrent URLs. API Key is preferred; username and password can be used for SID authentication.' }
    ];
    let savedSettings = null;
    let elements = {};

    const getRequestToken = () => window.oc_requesttoken || (window.OC && window.OC.requestToken) || document.head?.dataset?.requesttoken || '';

    const getApiUrl = (endpoint) => window.OC && typeof window.OC.generateUrl === 'function'
        ? window.OC.generateUrl('/apps/nddownloader_qbit' + endpoint)
        : '/apps/nddownloader_qbit' + endpoint;

    const requestJson = async (endpoint, options) => {
        const response = await fetch(getApiUrl(endpoint), Object.assign({}, options || {}, {
            headers: Object.assign({ requesttoken: getRequestToken() }, (options && options.headers) || {})
        }));
        const data = await response.json().catch(() => ({ success: false, error: 'Invalid server response' }));
        if (!response.ok && data.success !== false) {
            data.success = false;
            data.error = data.error || ('HTTP ' + response.status);
        }
        return data;
    };

    const backendElementId = (backend, field) => 'nddownloader_admin_' + backend + '_' + field;

    const buildForm = (content) => {
        let backendMarkup = '';
        BACKENDS.forEach((backend) => {
            const id = backend.id;
            backendMarkup += '<section class="nddownloader-admin-backend" aria-labelledby="nddownloader_admin_' + id + '_title">' +
                '<h3 id="nddownloader_admin_' + id + '_title">' + backend.title + '</h3>' +
                '<p class="hint">' + backend.description + '</p>' +
                '<label class="nddownloader-admin-check"><input type="checkbox" id="' + backendElementId(id, 'enabled') + '"> Enable ' + backend.title + '</label>' +
                '<div class="nddownloader-admin-grid">' +
                    '<label>Service endpoint<input type="url" id="' + backendElementId(id, 'endpoint') + '" autocomplete="url"></label>' +
                    (id === 'qbittorrent' ? '<label>Username (SID fallback)<input type="text" id="' + backendElementId(id, 'username') + '" autocomplete="username"></label>' : '') +
                    '<label>' + (id === 'aria2' ? 'RPC secret' : 'API Key (qBittorrent 5.2+, preferred)') + '<input type="password" id="' + backendElementId(id, 'secret') + '" autocomplete="new-password"></label>' +
                    '<label class="nddownloader-admin-check"><input type="checkbox" id="' + backendElementId(id, 'clear_secret') + '"> Clear saved ' + (id === 'aria2' ? 'secret' : 'API Key') + '</label>' +
                    (id === 'qbittorrent' ? '<label>Password (SID fallback)<input type="password" id="' + backendElementId(id, 'password') + '" autocomplete="new-password"></label><label class="nddownloader-admin-check"><input type="checkbox" id="' + backendElementId(id, 'clear_password') + '"> Clear saved SID password</label>' : '') +
                    '<label>Download directory<input type="text" id="' + backendElementId(id, 'download_dir') + '"></label>' +
                    '<label>Local directory mapping<input type="text" id="' + backendElementId(id, 'local_dir') + '"></label>' +
                '</div>' +
                '<div class="nddownloader-admin-backend-actions"><button type="button" class="button" data-test-downloader="' + id + '">Test saved connection</button><span id="' + backendElementId(id, 'test_result') + '" role="status"></span></div>' +
            '</section>';
        });

        content.innerHTML = '<div class="nddownloader-admin-globals">' +
            '<label for="nddownloader_admin_default">Default downloader</label>' +
            '<select id="nddownloader_admin_default"></select>' +
            '<label for="nddownloader_admin_max_active">Maximum active tasks per user (0 = unlimited)</label>' +
            '<input type="number" id="nddownloader_admin_max_active" min="0" step="1">' +
            '</div>' + backendMarkup +
            '<section class="nddownloader-admin-security"><h3>Download safety</h3>' +
                '<label>Domain allowlist (comma-separated)<input type="text" id="nddownloader_admin_allowlist" placeholder="*.archive.org, debian.org"></label>' +
                '<label>Domain denylist (comma-separated)<input type="text" id="nddownloader_admin_denylist" placeholder="internal.example, blocked.example"></label>' +
                '<label class="nddownloader-admin-check"><input type="checkbox" id="nddownloader_admin_allow_private"> Allow downloads from private network addresses</label>' +
            '</section>' +
            '<div class="nddownloader-admin-actions"><button type="button" class="button button-primary" id="nddownloader_admin_save">Save Settings</button><span id="nddownloader_admin_status" role="status"></span></div>';

        elements = {
            content: content,
            save: document.getElementById('nddownloader_admin_save'),
            status: document.getElementById('nddownloader_admin_status'),
            defaultDownloader: document.getElementById('nddownloader_admin_default'),
            maxActive: document.getElementById('nddownloader_admin_max_active'),
            allowlist: document.getElementById('nddownloader_admin_allowlist'),
            denylist: document.getElementById('nddownloader_admin_denylist'),
            allowPrivate: document.getElementById('nddownloader_admin_allow_private'),
            backends: {}
        };
        BACKENDS.forEach((backend) => {
            const id = backend.id;
            elements.backends[id] = {
                enabled: document.getElementById(backendElementId(id, 'enabled')),
                endpoint: document.getElementById(backendElementId(id, 'endpoint')),
                secret: document.getElementById(backendElementId(id, 'secret')),
                clearSecret: document.getElementById(backendElementId(id, 'clear_secret')),
                username: id === 'qbittorrent' ? document.getElementById(backendElementId(id, 'username')) : null,
                password: id === 'qbittorrent' ? document.getElementById(backendElementId(id, 'password')) : null,
                clearPassword: id === 'qbittorrent' ? document.getElementById(backendElementId(id, 'clear_password')) : null,
                downloadDir: document.getElementById(backendElementId(id, 'download_dir')),
                localDir: document.getElementById(backendElementId(id, 'local_dir')),
                test: content.querySelector('[data-test-downloader="' + id + '"]'),
                testResult: document.getElementById(backendElementId(id, 'test_result'))
            };
        });
    };

    const findBackend = (id) => (savedSettings?.downloaders || []).find((item) => item.id === id) || {};

    const populateForm = (data) => {
        savedSettings = data;
        const backends = data.downloaders || [];
        elements.defaultDownloader.innerHTML = '';
        BACKENDS.forEach((backend) => {
            const option = document.createElement('option');
            option.value = backend.id;
            const configured = backends.find((item) => item.id === backend.id);
            option.textContent = configured?.name || backend.title;
            elements.defaultDownloader.appendChild(option);
        });
        elements.defaultDownloader.value = data.defaultDownloader || BACKENDS[0].id;
        elements.maxActive.value = Number(data.maxActiveTasksPerUser ?? 5);
        elements.allowlist.value = data.domainAllowlist || '';
        elements.denylist.value = data.domainDenylist || '';
        elements.allowPrivate.checked = !!data.allowPrivateNetwork;

        BACKENDS.forEach((backend) => {
            const saved = findBackend(backend.id);
            const fields = elements.backends[backend.id];
            fields.enabled.checked = !!saved.enabled;
            fields.endpoint.value = saved.endpoint || '';
            fields.downloadDir.value = saved.downloadDir || '';
            fields.localDir.value = saved.localDir || '';
            if (fields.secret) {
                fields.secret.value = '';
                fields.secret.placeholder = saved.hasSecret ? 'Saved; leave blank to keep current ' + (backend.id === 'qbittorrent' ? 'API Key' : 'secret') : 'No ' + (backend.id === 'qbittorrent' ? 'API Key' : 'secret') + ' saved';
                fields.clearSecret.checked = false;
            }
            if (fields.username) fields.username.value = saved.username || '';
            if (fields.password) {
                fields.password.value = '';
                fields.password.placeholder = saved.hasPassword ? 'Saved; leave blank to keep current SID password' : 'No SID password saved';
                fields.clearPassword.checked = false;
            }
            fields.testResult.textContent = '';
        });
    };

    const showStatus = (message, isError) => {
        elements.status.textContent = message;
        elements.status.className = isError ? 'nddownloader-admin-error' : 'nddownloader-admin-success';
    };

    const loadSettings = async () => {
        try {
            const data = await requestJson('/api/settings');
            if (!data.success) throw new Error(data.error || 'Failed to load settings');
            if (!data.isAdmin) throw new Error('Administrator access is required to edit downloader settings.');
            populateForm(data);
            showStatus('', false);
        } catch (error) {
            showStatus('Could not load settings: ' + error.message, true);
        }
    };

    const buildChangedPayload = () => {
        const payload = {};
        if (elements.defaultDownloader.value !== (savedSettings.defaultDownloader || BACKENDS[0].id)) {
            payload.defaultDownloader = elements.defaultDownloader.value;
        }
        const maxActiveValue = elements.maxActive.value === '' ? NaN : Number(elements.maxActive.value);
        if (!Number.isInteger(maxActiveValue) || maxActiveValue < 0) throw new Error('Maximum active tasks must be a whole number of 0 or greater.');
        if (maxActiveValue !== Number(savedSettings.maxActiveTasksPerUser ?? 5)) payload.maxActiveTasksPerUser = maxActiveValue;
        if (elements.allowlist.value !== (savedSettings.domainAllowlist || '')) payload.domainAllowlist = elements.allowlist.value;
        if (elements.denylist.value !== (savedSettings.domainDenylist || '')) payload.domainDenylist = elements.denylist.value;
        if (elements.allowPrivate.checked !== !!savedSettings.allowPrivateNetwork) payload.allowPrivateNetwork = elements.allowPrivate.checked;

        const changedBackends = {};
        BACKENDS.forEach((backend) => {
            const id = backend.id;
            const saved = findBackend(id);
            const fields = elements.backends[id];
            const changed = {};
            if (fields.enabled.checked !== !!saved.enabled) changed.enabled = fields.enabled.checked;
            if (fields.endpoint.value.trim() !== (saved.endpoint || '')) changed.endpoint = fields.endpoint.value.trim();
            if (fields.downloadDir.value.trim() !== (saved.downloadDir || '')) changed.downloadDir = fields.downloadDir.value.trim();
            if (fields.localDir.value.trim() !== (saved.localDir || '')) changed.localDir = fields.localDir.value.trim();
            if (fields.secret && fields.secret.value !== '' && !fields.clearSecret.checked) changed.secret = fields.secret.value;
            if (fields.clearSecret?.checked && fields.secret.value === '') changed.clearSecret = true;
            if (fields.username && fields.username.value !== (saved.username || '')) changed.username = fields.username.value;
            if (fields.password && fields.password.value !== '' && !fields.clearPassword.checked) changed.password = fields.password.value;
            if (fields.clearPassword?.checked && fields.password.value === '') changed.clearPassword = true;
            if (Object.keys(changed).length) changedBackends[id] = changed;
        });
        if (Object.keys(changedBackends).length) payload.downloaders = changedBackends;
        return payload;
    };

    const saveSettings = async () => {
        if (!savedSettings) return;
        let payload;
        try {
            payload = buildChangedPayload();
        } catch (error) {
            showStatus(error.message, true);
            return;
        }
        if (Object.keys(payload).length === 0) {
            showStatus('No changes to save.', false);
            return;
        }
        elements.save.disabled = true;
        showStatus('Saving settings…', false);
        try {
            const data = await requestJson('/api/settings', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload)
            });
            if (!data.success) throw new Error(data.error || 'Failed to save settings');
            await loadSettings();
            showStatus('Settings saved successfully.', false);
            if (window.OC?.Notification?.showTemporary) window.OC.Notification.showTemporary('ND Downloader settings saved');
        } catch (error) {
            showStatus('Failed to save settings: ' + error.message, true);
        } finally {
            elements.save.disabled = false;
        }
    };

    const testConnection = async (backendId, button) => {
        const fields = elements.backends[backendId];
        if (!fields) return;
        button.disabled = true;
        fields.testResult.className = 'nddownloader-admin-test-result';
        fields.testResult.textContent = 'Testing saved connection…';
        try {
            const data = await requestJson('/api/settings/test', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ downloader: backendId })
            });
            fields.testResult.classList.add(data.success ? 'nddownloader-admin-success' : 'nddownloader-admin-error');
            fields.testResult.textContent = data.success ? 'Connection successful.' : 'Connection failed: ' + (data.error || 'Unreachable');
        } catch (error) {
            fields.testResult.className = 'nddownloader-admin-test-result nddownloader-admin-error';
            fields.testResult.textContent = 'Connection test failed: ' + error.message;
        } finally {
            button.disabled = false;
        }
    };

    const initAdminSettings = () => {
        const container = document.getElementById('nddownloader-admin-settings');
        const content = document.getElementById('nddownloader-admin-settings-content');
        if (!container || !content) return;
        buildForm(content);
        elements.save.addEventListener('click', saveSettings);
        content.querySelectorAll('[data-test-downloader]').forEach((button) => {
            button.addEventListener('click', () => testConnection(button.dataset.testDownloader, button));
        });
        BACKENDS.forEach((backend) => {
            const fields = elements.backends[backend.id];
            if (fields.secret) fields.secret.addEventListener('input', () => { if (fields.secret.value) fields.clearSecret.checked = false; });
            if (fields.password) fields.password.addEventListener('input', () => { if (fields.password.value) fields.clearPassword.checked = false; });
        });
        loadSettings();
    };

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', initAdminSettings);
    else initAdminSettings();
})();
