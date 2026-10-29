/**
 * ND Downloader - Nextcloud Files Integration
 * Adds a shortcut to the Files "+ New" menu, drag and drop support, and an inline downloader dialog.
 */
(function () {
    'use strict';

    const MAX_TORRENT_BYTES = 5 * 1024 * 1024;
    const ACTIVE_STATUSES = new Set(['submitting', 'metadata', 'downloading', 'queued', 'checking', 'moving']);
    const QBITTORRENT_URL_LABEL = 'Remote torrent URL:';
    const QBITTORRENT_URL_PLACEHOLDER = 'https://example.com/download?id=...';
    const QBITTORRENT_URL_HINT = 'Paste the complete HTTP/HTTPS torrent download URL. It does not need a .torrent suffix; signed links can be pasted as-is. Use aria2 for direct file downloads.';
    const ND_SVG_ICON = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2v9M8 7l4 4 4-4"/><text x="12" y="20.5" font-family="sans-serif" font-size="8" font-weight="900" text-anchor="middle" fill="currentColor" stroke="none">ND</text><path d="M4 14v5a2 2 0 0 0 2 2h1m10 0h1a2 2 0 0 0 2-2v-5"/></svg>';
    let pollInterval = null;
    let settingsData = null;
    let activeTaskId = null;
    let selectedTorrentFile = null;
    let downloaderSelectedByUser = false;
    let selectedDownloaderId = '';
    let taskBaselineLoaded = false;
    let newFileMenuRegistered = false;
    const importStates = new Map();
    const renderedTaskIds = new Set();
    const pendingDeleteTaskIds = new Set();
    const deleteRequestsInFlight = new Set();
    const forgetRequestsInFlight = new Set();

    function getCurrentFolder() {
        try {
            const params = new URLSearchParams(window.location.search);
            const queryDir = params.get('dir');
            if (queryDir) return queryDir.replace(/^\/+|\/+$/g, '');
            const hash = window.location.hash;
            if (hash && hash.length > 1) {
                const cleanHash = hash.replace(/^#\/?/, '').split('?')[0];
                if (cleanHash && !cleanHash.startsWith('all-files')) return decodeURIComponent(cleanHash);
            }
            const fileList = window.OCA?.Files?.App?.fileList;
            if (fileList && typeof fileList.getCurrentDir === 'function') {
                const dir = fileList.getCurrentDir();
                if (dir && dir !== '/') return dir.replace(/^\/+|\/+$/g, '');
            }
            const breadcrumb = document.querySelector('.files-list__breadcrumbs [aria-current="page"]');
            if (breadcrumb && breadcrumb.textContent) {
                const name = breadcrumb.textContent.trim();
                if (name && name !== 'All files' && name !== 'Home') return name;
            }
        } catch (error) {
            console.debug('[ND Downloader] Could not read the current Files directory:', error);
        }
        return '';
    }

    function getRequestToken() {
        return window.oc_requesttoken || (window.OC && window.OC.requestToken) || document.head?.dataset?.requesttoken || '';
    }

    function getApiUrl(endpoint) {
        return window.OC && typeof window.OC.generateUrl === 'function'
            ? window.OC.generateUrl('/apps/nddownloader_qbit' + endpoint)
            : '/apps/nddownloader_qbit' + endpoint;
    }

    async function requestJson(url, options, timeoutMs) {
        const controller = new AbortController();
        const timer = window.setTimeout(() => controller.abort(), timeoutMs || 10000);
        const headers = Object.assign({ requesttoken: getRequestToken() }, (options && options.headers) || {});
        try {
            const response = await fetch(url, Object.assign({}, options || {}, { headers: headers, signal: controller.signal }));
            const raw = await response.text();
            let data;
            try {
                data = JSON.parse(raw);
            } catch (_) {
                data = { success: false, error: raw || ('HTTP ' + response.status + ': Invalid server response') };
            }
            if (!response.ok && data.success !== false) {
                data.success = false;
                data.error = data.error || ('HTTP ' + response.status);
            }
            return data;
        } catch (error) {
            if (error.name === 'AbortError') throw new Error('Request timed out');
            throw error;
        } finally {
            window.clearTimeout(timer);
        }
    }

    function formatBytes(bytes) {
        const amount = Number(bytes) || 0;
        if (amount <= 0) return '0 B';
        const units = ['B', 'KB', 'MB', 'GB', 'TB'];
        const index = Math.min(Math.floor(Math.log(amount) / Math.log(1024)), units.length - 1);
        return parseFloat((amount / Math.pow(1024, index)).toFixed(2)) + ' ' + units[index];
    }

    function formatSpeed(bytesPerSec) {
        return formatBytes(bytesPerSec) + '/s';
    }

    function formatEta(seconds) {
        const value = Number(seconds);
        if (!Number.isFinite(value) || value <= 0) return '';
        const total = Math.round(value);
        const hours = Math.floor(total / 3600);
        const minutes = Math.floor((total % 3600) / 60);
        const secs = total % 60;
        if (hours) return 'ETA: ' + hours + 'h ' + minutes + 'm ' + secs + 's';
        if (minutes) return 'ETA: ' + minutes + 'm ' + secs + 's';
        return 'ETA: ' + secs + 's';
    }

    function showToast(message, type) {
        if (window.OC?.Notification?.showTemporary) {
            window.OC.Notification.showTemporary(message);
            return;
        }
        if (window.OC?.Notification?.show) {
            window.OC.Notification.show(message, { timeout: 4 });
            return;
        }
        const existing = document.querySelector('.nd-downloader-toast');
        if (existing) existing.remove();
        const toast = document.createElement('div');
        toast.className = 'nd-downloader-toast nd-downloader-toast-' + (type || 'info');
        toast.textContent = message;
        document.body.appendChild(toast);
        window.setTimeout(() => toast.remove(), 4000);
    }

    function filesUrlForFolder(folder) {
        const path = '/' + String(folder || '').split('/').filter(Boolean).join('/');
        // generateUrl honours sub-directory installs and setups without pretty URLs.
        const base = window.OC && typeof window.OC.generateUrl === 'function' ? window.OC.generateUrl('/apps/files/') : '/apps/files/';
        return base + '?dir=' + encodeURIComponent(path);
    }

    function refreshNextcloudFileList() {
        try {
            const fileList = window.OCA?.Files?.App?.fileList;
            if (fileList && typeof fileList.reload === 'function') fileList.reload();
        } catch (error) {
            console.debug('[ND Downloader] Could not refresh the Files list:', error);
        }
    }

    function getAvailableDownloaders() {
        if (!Array.isArray(settingsData?.downloaders)) return [];
        let items = settingsData.downloaders.filter((item) => item && item.enabled && item.configured);
        if (!settingsData.isAdmin) items = items.filter((item) => item.enabled && item.configured);
        return items;
    }

    function findDownloader(id) {
        return (settingsData?.downloaders || []).find((item) => item.id === id) || null;
    }

    function supportsDownloadKind(downloader, kind) {
        if (!downloader) return false;
        if (kind === 'url' && downloader.id === 'qbittorrent') return downloader.capabilities?.torrentUrl === true;
        return downloader.capabilities?.[kind] === true;
    }

    function preferredDownloaderForKind(kind, downloaders) {
        const preferredId = kind === 'url' ? 'aria2' : 'qbittorrent';
        const preferred = downloaders.find((item) => item.id === preferredId && supportsDownloadKind(item, kind));
        if (preferred) return preferred.id;
        const configuredDefault = downloaders.find((item) => item.id === settingsData?.defaultDownloader && supportsDownloadKind(item, kind));
        if (configuredDefault) return configuredDefault.id;
        const firstCapable = downloaders.find((item) => supportsDownloadKind(item, kind));
        return firstCapable ? firstCapable.id : (downloaders[0]?.id || '');
    }

    function populateSelect(select, items, preferred, preserveMissingSelection) {
        if (!select) return;
        select.innerHTML = '';
        const hasPreferred = items.some((item) => item.id === preferred);
        if (preserveMissingSelection && preferred && !hasPreferred) {
            const unavailable = document.createElement('option');
            unavailable.value = '';
            unavailable.textContent = 'Previously selected downloader is unavailable';
            unavailable.disabled = true;
            unavailable.selected = true;
            select.appendChild(unavailable);
        }
        items.forEach((item) => {
            const option = document.createElement('option');
            option.value = item.id;
            option.textContent = item.name || item.id;
            select.appendChild(option);
        });
        if (items.some((item) => item.id === preferred)) select.value = preferred;
        else if (items.length && !preserveMissingSelection) select.value = items[0].id;
        select.disabled = items.length === 0;
    }

    function updateBackendSelectors() {
        const available = getAvailableDownloaders();
        const selector = document.getElementById('nd-downloader-backend-select');
        const kind = document.getElementById('nd-downloader-kind-select')?.value || 'url';
        const preferred = downloaderSelectedByUser ? selectedDownloaderId : preferredDownloaderForKind(kind, available);
        populateSelect(selector, available, preferred, downloaderSelectedByUser);
        if (selector?.value) selectedDownloaderId = selector.value;
        const testSelector = document.getElementById('nd-downloader-test-backend');
        populateSelect(testSelector, settingsData?.isAdmin ? settingsData.downloaders || [] : [], settingsData?.defaultDownloader);
        const testControls = document.getElementById('nd-downloader-admin-test-controls');
        if (testControls) testControls.classList.toggle('hidden', !settingsData?.isAdmin);
        updateFormState();
        renderSettingsSummary();
    }

    async function loadSettings() {
        const status = document.getElementById('nd-downloader-settings-status');
        try {
            const data = await requestJson(getApiUrl('/api/settings'));
            if (!data.success) throw new Error(data.error || 'Could not load downloader settings');
            settingsData = data;
            updateBackendSelectors();
            if (status) status.textContent = '';
            return data;
        } catch (error) {
            if (status) status.textContent = 'Could not load settings: ' + error.message;
            showToast('Could not load downloader settings.', 'error');
            return null;
        }
    }

    function renderSettingsSummary() {
        const container = document.getElementById('nd-downloader-settings-list');
        if (!container || !settingsData) return;
        container.innerHTML = '';
        const items = settingsData.isAdmin ? (settingsData.downloaders || []) : getAvailableDownloaders();
        const defaultItem = findDownloader(settingsData.defaultDownloader);
        const defaultLine = document.getElementById('nd-downloader-settings-default');
        const hiddenDefault = !settingsData.isAdmin && defaultItem && (!defaultItem.enabled || !defaultItem.configured);
        if (defaultLine) defaultLine.textContent = 'Default downloader: ' + (hiddenDefault ? 'Not available' : (defaultItem ? (defaultItem.name || defaultItem.id) : 'Not configured'));
        if (!items.length) {
            const empty = document.createElement('p');
            empty.textContent = settingsData.isAdmin ? 'No downloader is configured yet.' : 'No enabled downloader is available. Contact your administrator.';
            container.appendChild(empty);
            return;
        }
        items.forEach((item) => {
            const row = document.createElement('div');
            row.className = 'nd-downloader-settings-card';
            const title = document.createElement('strong');
            title.textContent = item.name || item.id;
            const state = document.createElement('span');
            state.className = 'nd-downloader-settings-state';
            state.textContent = item.enabled && item.configured ? 'Enabled · Configured' : item.enabled ? 'Enabled · Needs configuration' : 'Disabled';
            row.appendChild(title);
            row.appendChild(state);
            if (settingsData.isAdmin && item.endpoint) {
                const endpoint = document.createElement('span');
                endpoint.className = 'nd-downloader-settings-endpoint';
                endpoint.textContent = item.endpoint;
                row.appendChild(endpoint);
            }
            container.appendChild(row);
        });
        const adminNote = document.getElementById('nd-downloader-settings-admin-note');
        if (adminNote) adminNote.classList.toggle('hidden', settingsData.isAdmin);
    }

    function updateFormState() {
        const downloader = findDownloader(document.getElementById('nd-downloader-backend-select')?.value);
        const kind = document.getElementById('nd-downloader-kind-select')?.value || 'url';
        const hint = document.getElementById('nd-downloader-kind-hint');
        const start = document.getElementById('nd-downloader-start-btn');
        const urlLabel = document.getElementById('nd-downloader-url-label');
        const urlInput = document.getElementById('nd-downloader-url-input');
        const qbittorrentUrl = kind === 'url' && downloader?.id === 'qbittorrent';
        if (urlLabel) urlLabel.textContent = qbittorrentUrl ? QBITTORRENT_URL_LABEL : 'Download URL (HTTP / HTTPS / FTP):';
        if (urlInput) urlInput.placeholder = qbittorrentUrl ? QBITTORRENT_URL_PLACEHOLDER : 'https://example.com/file.zip';
        const selectedOptionUnavailable = downloaderSelectedByUser && selectedDownloaderId && !downloader;
        const supported = !!downloader && downloader.enabled && downloader.configured && supportsDownloadKind(downloader, kind);
        if (start) start.disabled = !supported;
        if (!hint) return;
        if (selectedOptionUnavailable) {
            hint.textContent = 'The selected downloader is unavailable. Choose another downloader explicitly.';
            return;
        }
        if (!downloader) hint.textContent = 'No enabled and configured downloader is available.';
        else if (!supported) hint.textContent = 'The selected downloader does not support this download type.';
        else if (kind === 'url' && downloader.id === 'qbittorrent') hint.textContent = QBITTORRENT_URL_HINT;
        else if (kind === 'url') hint.textContent = 'aria2 supports direct HTTP, HTTPS, and FTP downloads.';
        else if (kind === 'magnet') hint.textContent = 'The Magnet link is sent to the selected downloader without automatic fallback.';
        else hint.textContent = 'Choose a .torrent file no larger than 5 MiB. The selected service validates its contents.';
    }

    function setTorrentFile(file) {
        const input = document.getElementById('nd-downloader-torrent-input');
        const note = document.getElementById('nd-downloader-torrent-name');
        if (!file) {
            selectedTorrentFile = null;
            if (input) input.value = '';
            if (note) note.textContent = '';
            return true;
        }
        if (!/\.torrent$/i.test(file.name || '')) {
            showToast('Choose a file with the .torrent extension.', 'error');
            return false;
        }
        if (file.size > MAX_TORRENT_BYTES) {
            showToast('Torrent files must be 5 MiB or smaller.', 'error');
            return false;
        }
        selectedTorrentFile = file;
        if (note) note.textContent = file.name + ' (' + formatBytes(file.size) + ')';
        return true;
    }

    async function fileToBase64(file) {
        const bytes = new Uint8Array(await file.arrayBuffer());
        let binary = '';
        const chunkSize = 0x8000;
        for (let offset = 0; offset < bytes.length; offset += chunkSize) {
            binary += String.fromCharCode.apply(null, bytes.subarray(offset, Math.min(offset + chunkSize, bytes.length)));
        }
        return window.btoa(binary);
    }

    function openNdModal(targetFolder, droppedFile, droppedText) {
        const folder = targetFolder == null ? getCurrentFolder() : targetFolder;
        closeNdModal();
        renderedTaskIds.clear();
        selectedTorrentFile = null;

        const overlay = document.createElement('div');
        overlay.id = 'nd-downloader-modal-overlay';
        overlay.className = 'nd-downloader-modal-overlay';
        overlay.innerHTML = '<div class="nd-downloader-modal" role="dialog" aria-modal="true" aria-labelledby="nd-downloader-modal-title">' +
            '<div class="nd-downloader-modal-header"><h2 class="nd-downloader-modal-title" id="nd-downloader-modal-title">' + ND_SVG_ICON + '<span>ND Downloader</span></h2><button type="button" class="nd-downloader-modal-close" id="nd-downloader-modal-close" aria-label="Close">✕</button></div>' +
            '<div class="nd-downloader-tabs"><button type="button" class="nd-downloader-tab-btn active" data-tab="download">Download</button><button type="button" class="nd-downloader-tab-btn" data-tab="settings">Connections</button></div>' +
            '<div class="nd-downloader-modal-body">' +
                '<div class="nd-downloader-tab-content active" id="nd-downloader-tab-download">' +
                    '<div class="nd-downloader-folder-badge"><span>Nextcloud destination:</span><strong id="nd-downloader-current-dir"></strong></div>' +
                    '<div class="nd-downloader-form-group"><label for="nd-downloader-backend-select">Download with:</label><select id="nd-downloader-backend-select"></select></div>' +
                    '<div class="nd-downloader-form-group"><label for="nd-downloader-kind-select">Download type:</label><select id="nd-downloader-kind-select"><option value="url">URL</option><option value="magnet">Magnet link</option><option value="torrent">.torrent file</option></select><div class="nd-downloader-hint" id="nd-downloader-kind-hint"></div></div>' +
                    '<div class="nd-downloader-dropzone" id="nd-downloader-dropzone" tabindex="0"><div class="nd-downloader-dropzone-icon">⚡</div><div class="nd-downloader-dropzone-text">Drop a link or .torrent file here</div></div>' +
                    '<div class="nd-downloader-form-group" id="nd-downloader-url-group"><label for="nd-downloader-url-input" id="nd-downloader-url-label">Download URL:</label><textarea id="nd-downloader-url-input" placeholder="https://example.com/file.zip"></textarea></div>' +
                    '<div class="nd-downloader-form-group hidden" id="nd-downloader-magnet-group"><label for="nd-downloader-magnet-input">Magnet URI:</label><textarea id="nd-downloader-magnet-input" placeholder="magnet:?xt=urn:btih:..."></textarea></div>' +
                    '<div class="nd-downloader-form-group hidden" id="nd-downloader-torrent-group"><label for="nd-downloader-torrent-input">Torrent file (maximum 5 MiB):</label><input type="file" id="nd-downloader-torrent-input" accept=".torrent,application/x-bittorrent"><span id="nd-downloader-torrent-name"></span></div>' +
                    '<div class="nd-downloader-form-group" id="nd-downloader-filename-group"><label for="nd-downloader-filename-input">Custom file name (optional):</label><input type="text" id="nd-downloader-filename-input" placeholder="e.g. video.mp4"></div>' +
                    '<div class="nd-downloader-form-group"><label for="nd-downloader-target-folder">Destination folder in Nextcloud:</label><input type="text" id="nd-downloader-target-folder"></div>' +
                    '<div id="nd-downloader-progress-container" style="display:none;"></div>' +
                    '<div class="nd-downloader-modal-actions"><button type="button" class="nd-downloader-btn nd-downloader-btn-secondary" id="nd-downloader-cancel-btn">Close</button><button type="button" class="nd-downloader-btn nd-downloader-btn-primary" id="nd-downloader-start-btn" disabled><span>⚡ Start Download</span></button></div>' +
                '</div>' +
                '<div class="nd-downloader-tab-content" id="nd-downloader-tab-settings">' +
                    '<p class="nd-downloader-hint" id="nd-downloader-settings-default"></p><div id="nd-downloader-settings-list" class="nd-downloader-settings-backends"></div>' +
                    '<p class="nd-downloader-hint hidden" id="nd-downloader-settings-admin-note">Administrators can edit services, credentials, and safety limits in Nextcloud administration settings.</p>' +
                    '<div id="nd-downloader-admin-test-controls" class="nd-downloader-form-group hidden"><label for="nd-downloader-test-backend">Test saved connection:</label><div class="nd-downloader-test-controls"><select id="nd-downloader-test-backend"></select><button type="button" class="nd-downloader-btn nd-downloader-btn-secondary" id="nd-downloader-test-btn">Test Connection</button></div></div>' +
                    '<div id="nd-downloader-settings-status" role="status"></div><div id="nd-downloader-test-result" role="status"></div>' +
                '</div>' +
            '</div></div>';
        document.body.appendChild(overlay);
        document.getElementById('nd-downloader-current-dir').textContent = '/' + (folder || '');
        document.getElementById('nd-downloader-target-folder').value = folder || '';

        document.getElementById('nd-downloader-modal-close').addEventListener('click', closeNdModal);
        document.getElementById('nd-downloader-cancel-btn').addEventListener('click', closeNdModal);
        overlay.addEventListener('click', (event) => { if (event.target === overlay) closeNdModal(); });
        overlay.querySelectorAll('.nd-downloader-tab-btn').forEach((button) => button.addEventListener('click', () => {
            overlay.querySelectorAll('.nd-downloader-tab-btn').forEach((item) => item.classList.remove('active'));
            overlay.querySelectorAll('.nd-downloader-tab-content').forEach((item) => item.classList.remove('active'));
            button.classList.add('active');
            document.getElementById('nd-downloader-tab-' + button.dataset.tab).classList.add('active');
            if (button.dataset.tab === 'settings') loadSettings();
        }));

        const kind = document.getElementById('nd-downloader-kind-select');
        kind.addEventListener('change', updateKindGroups);
        document.getElementById('nd-downloader-backend-select').addEventListener('change', (event) => {
            downloaderSelectedByUser = true;
            selectedDownloaderId = event.target.value;
            updateKindGroups();
            updateFormState();
        });
        document.getElementById('nd-downloader-start-btn').addEventListener('click', handleStartDownload);
        document.getElementById('nd-downloader-test-btn').addEventListener('click', testSavedConnection);
        document.getElementById('nd-downloader-torrent-input').addEventListener('change', (event) => {
            const file = event.target.files && event.target.files[0];
            if (file && !setTorrentFile(file)) event.target.value = '';
        });
        document.getElementById('nd-downloader-url-input').addEventListener('keydown', (event) => {
            if (event.key === 'Enter' && (event.ctrlKey || event.metaKey)) {
                event.preventDefault();
                handleStartDownload();
            }
        });
        const dropzone = document.getElementById('nd-downloader-dropzone');
        ['dragenter', 'dragover'].forEach((name) => dropzone.addEventListener(name, (event) => {
            event.preventDefault();
            event.stopPropagation();
            dropzone.classList.add('dragover');
        }));
        ['dragleave', 'drop'].forEach((name) => dropzone.addEventListener(name, (event) => {
            event.preventDefault();
            event.stopPropagation();
            dropzone.classList.remove('dragover');
        }));
        dropzone.addEventListener('drop', (event) => handleDrop(event.dataTransfer));

        if (droppedFile) {
            if (setTorrentFile(droppedFile)) {
                kind.value = 'torrent';
                updateKindGroups();
            }
        } else if (droppedText) {
            fillDroppedText(droppedText);
        }
        loadSettings();
        checkAndDisplayTasks();
    }

    function updateKindGroups() {
        const kind = document.getElementById('nd-downloader-kind-select').value;
        document.getElementById('nd-downloader-url-group').classList.toggle('hidden', kind !== 'url');
        document.getElementById('nd-downloader-magnet-group').classList.toggle('hidden', kind !== 'magnet');
        document.getElementById('nd-downloader-torrent-group').classList.toggle('hidden', kind !== 'torrent');
        document.getElementById('nd-downloader-filename-group').classList.toggle('hidden', kind === 'magnet');
        if (!downloaderSelectedByUser) updateBackendSelectors();
        updateFormState();
    }

    function fillDroppedText(text) {
        const firstLine = String(text).split(/\r?\n/).map((line) => line.trim()).find((line) => line && !line.startsWith('#')) || '';
        if (/^magnet:\?/i.test(firstLine)) {
            document.getElementById('nd-downloader-kind-select').value = 'magnet';
            document.getElementById('nd-downloader-magnet-input').value = firstLine;
        } else if (/^(https?|ftp):\/\//i.test(firstLine)) {
            document.getElementById('nd-downloader-kind-select').value = 'url';
            document.getElementById('nd-downloader-url-input').value = firstLine;
        }
        updateKindGroups();
    }

    function handleDrop(dataTransfer) {
        const file = dataTransfer?.files?.[0];
        if (file && /\.torrent$/i.test(file.name || '')) {
            if (setTorrentFile(file)) {
                document.getElementById('nd-downloader-kind-select').value = 'torrent';
                updateKindGroups();
            }
            return;
        }
        const text = dataTransfer?.getData('text/uri-list') || dataTransfer?.getData('text/plain') || '';
        if (text) fillDroppedText(text);
    }

    async function handleStartDownload() {
        const button = document.getElementById('nd-downloader-start-btn');
        const kind = document.getElementById('nd-downloader-kind-select').value;
        const downloaderId = document.getElementById('nd-downloader-backend-select').value;
        const downloader = findDownloader(downloaderId);
        const targetFolder = document.getElementById('nd-downloader-target-folder').value.trim();
        const filename = document.getElementById('nd-downloader-filename-input').value.trim();
        const payload = { downloader: downloaderId, kind: kind, targetFolder: targetFolder };
        if (!downloader || !downloader.enabled || !downloader.configured) return showToast('The selected downloader is not enabled and configured.', 'error');
        if (!supportsDownloadKind(downloader, kind)) return showToast('The selected downloader does not support this download type.', 'error');
        if (filename) payload.filename = filename;
        if (kind === 'url') {
            const url = document.getElementById('nd-downloader-url-input').value.trim();
            if (!url) return showToast('Please enter a download URL.', 'error');
            if (downloaderId === 'qbittorrent' && !/^https?:\/\//i.test(url)) return showToast('qBittorrent requires an HTTP or HTTPS remote torrent URL.', 'error');
            payload.url = url;
        } else if (kind === 'magnet') {
            const magnet = document.getElementById('nd-downloader-magnet-input').value.trim();
            if (!magnet) return showToast('Please enter a Magnet link.', 'error');
            payload.magnet = magnet;
        } else {
            if (!selectedTorrentFile) return showToast('Choose a .torrent file first.', 'error');
            if (selectedTorrentFile.size > MAX_TORRENT_BYTES) return showToast('Torrent files must be 5 MiB or smaller.', 'error');
            try {
                payload.torrent = await fileToBase64(selectedTorrentFile);
            } catch (error) {
                return showToast('Could not read the torrent file: ' + error.message, 'error');
            }
        }
        button.disabled = true;
        button.textContent = 'Adding task…';
        try {
            const form = new FormData();
            Object.entries(payload).forEach(([key, value]) => form.append(key, String(value)));
            // The server may fetch a remote torrent URL (up to 20 s) before contacting the downloader.
            const data = await requestJson(getApiUrl('/api/tasks'), {
                method: 'POST',
                body: form
            }, 60000);
            if (!data.success) throw new Error(data.error || 'Failed to add download');
            activeTaskId = data.task?.id == null ? null : String(data.task.id);
            document.getElementById('nd-downloader-url-input').value = '';
            document.getElementById('nd-downloader-magnet-input').value = '';
            document.getElementById('nd-downloader-filename-input').value = '';
            setTorrentFile(null);
            showToast('Download request accepted by ' + (downloader.name || downloader.id) + '.', 'success');
            await pollTasks();
        } catch (error) {
            showToast('Failed to add download: ' + error.message, 'error');
        } finally {
            button.textContent = '⚡ Start Download';
            updateFormState();
        }
    }

    function taskStatusLabel(status) {
        return ({
            submitting: 'SUBMITTING', metadata: 'METADATA', downloading: 'DOWNLOADING', queued: 'QUEUED', paused: 'PAUSED',
            checking: 'CHECKING', moving: 'MOVING', completed: 'COMPLETE', error: 'ERROR', offline: 'OFFLINE', missing: 'MISSING', legacy: 'LEGACY'
        })[status] || String(status || 'UNKNOWN').toUpperCase();
    }

    function taskStatusMessage(task) {
        if (task.deletePending || pendingDeleteTaskIds.has(String(task.id))) {
            return 'Removal requested. Waiting for the downloader to confirm.'
                + (task.importError ? ' Last attempt failed: ' + task.importError + ' Use Forget to drop the record; staged source files are kept.' : '');
        }
        if (task.status === 'missing') {
            return 'This task is no longer present in the downloader. You can remove its record; downloaded files are kept.';
        }
        if (task.status === 'legacy') {
            return 'Legacy task from the previous downloader. It cannot be controlled here; removing it will keep downloaded files.';
        }
        if (task.status === 'offline') {
            return 'The downloader is unavailable. Task controls may return when the connection is restored. If the downloader was disabled or reconfigured, use Forget to drop this record.';
        }
        if (task.status === 'error' && task.error) return task.error;
        return '';
    }

    function taskMetric(task) {
        if (!task || task.id == null) return null;
        return {
            id: String(task.id), task: task,
            progress: Math.max(0, Math.min(100, (Number(task.progress) || 0) * 100)),
            done: formatBytes(task.bytesDone),
            total: Number(task.bytesTotal) > 0 ? formatBytes(task.bytesTotal) : 'Unknown size',
            speed: Number(task.speedBps) || 0,
            uploadSpeed: Number(task.uploadSpeedBps) || 0,
            eta: formatEta(task.etaSec)
        };
    }

    function makeTaskButton(text, action, taskId, className) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'nd-downloader-mini-btn' + (className ? ' ' + className : '');
        button.textContent = text;
        button.dataset.action = action;
        button.dataset.taskId = taskId;
        return button;
    }

    function renderTaskActions(task, container) {
        container.innerHTML = '';
        const removalPending = !!task.deletePending || pendingDeleteTaskIds.has(String(task.id));
        if (!removalPending && task.canPause) container.appendChild(makeTaskButton('⏸ Pause', 'pause', String(task.id)));
        if (!removalPending && task.canResume) container.appendChild(makeTaskButton('▶ Resume', 'resume', String(task.id)));
        if (!removalPending && task.canSync) container.appendChild(makeTaskButton(task.importState === 'failed' ? '↻ Retry import' : '📂 Import to Files', 'sync', String(task.id)));
        if (task.importState === 'imported') {
            const link = document.createElement('a');
            link.href = filesUrlForFolder(task.targetFolder);
            link.target = '_blank';
            link.rel = 'noopener noreferrer';
            link.className = 'nd-downloader-mini-btn nd-downloader-mini-btn-open';
            link.textContent = 'Open in Files ↗';
            container.appendChild(link);
        }
        if (task.canForget) container.appendChild(makeTaskButton('Forget', 'forget', String(task.id)));
        const removeButton = makeTaskButton(removalPending ? 'Removal pending…' : '✕ Remove', 'delete', String(task.id), 'nd-downloader-mini-btn-danger');
        removeButton.disabled = removalPending;
        container.appendChild(removeButton);
    }

    function updateOrRenderTaskCard(metric) {
        const container = document.getElementById('nd-downloader-progress-container');
        if (!container || !metric) return;
        const task = metric.task;
        container.style.display = 'block';
        let card = document.getElementById('nd-downloader-task-' + metric.id);
        if (!card) {
            card = document.createElement('div');
            card.className = 'nd-downloader-task-card';
            card.id = 'nd-downloader-task-' + metric.id;
            card.dataset.taskId = metric.id;
            const header = document.createElement('div');
            header.className = 'nd-downloader-task-card-header';
            const name = document.createElement('span');
            name.className = 'nd-downloader-task-name';
            const badges = document.createElement('div');
            badges.className = 'nd-downloader-task-badges';
            const backendBadge = document.createElement('span');
            backendBadge.className = 'nd-downloader-task-backend';
            const statusBadge = document.createElement('span');
            statusBadge.className = 'nd-downloader-task-status-badge';
            badges.appendChild(backendBadge);
            badges.appendChild(statusBadge);
            header.appendChild(name);
            header.appendChild(badges);
            const track = document.createElement('div');
            track.className = 'nd-downloader-progress-bar-bg';
            const fill = document.createElement('div');
            fill.className = 'nd-downloader-progress-bar-fill';
            track.appendChild(fill);
            const importStatus = document.createElement('div');
            importStatus.className = 'nd-downloader-task-import';
            const meta = document.createElement('div');
            meta.className = 'nd-downloader-task-meta';
            const stats = document.createElement('div');
            stats.className = 'nd-downloader-task-meta-stats';
            const actions = document.createElement('div');
            actions.className = 'nd-downloader-task-actions';
            meta.appendChild(stats);
            meta.appendChild(actions);
            card.appendChild(header);
            card.appendChild(track);
            card.appendChild(importStatus);
            card.appendChild(meta);
            container.prepend(card);
        }
        const removalPending = !!task.deletePending || pendingDeleteTaskIds.has(metric.id);
        card.dataset.deletePending = removalPending ? 'true' : 'false';
        card.dataset.taskStatus = task.status || '';
        card.dataset.downloader = task.downloader || '';
        const backend = findDownloader(task.downloader);
        const name = card.querySelector('.nd-downloader-task-name');
        name.textContent = task.name || ('Task ' + task.id);
        name.title = task.name || '';
        card.querySelector('.nd-downloader-task-backend').textContent = backend ? (backend.name || backend.id) : (task.downloader || 'Unknown');
        const badge = card.querySelector('.nd-downloader-task-status-badge');
        badge.className = 'nd-downloader-task-status-badge nd-downloader-status-' + (task.status || 'unknown');
        badge.textContent = taskStatusLabel(task.status);
        const fill = card.querySelector('.nd-downloader-progress-bar-fill');
        fill.style.width = metric.progress + '%';
        fill.classList.toggle('active', task.status === 'downloading');
        fill.classList.toggle('indeterminate', task.status === 'metadata' || task.status === 'checking');
        const stats = card.querySelector('.nd-downloader-task-meta-stats');
        stats.textContent = metric.progress.toFixed(1) + '% (' + metric.done + ' / ' + metric.total + ')';
        if (metric.speed > 0) stats.textContent += ' · ↓ ' + formatSpeed(metric.speed);
        if (metric.uploadSpeed > 0) stats.textContent += ' · ↑ ' + formatSpeed(metric.uploadSpeed);
        if (metric.eta) stats.textContent += ' · ' + metric.eta;
        if (task.seeding) stats.textContent += ' · Seeding';
        if (task.error) stats.textContent += ' · ' + task.error;
        const importStatus = card.querySelector('.nd-downloader-task-import');
        importStatus.className = 'nd-downloader-task-import import-' + (task.importState || 'pending');
        if (task.importState === 'imported') importStatus.textContent = 'Saved in Nextcloud Files' + (task.destination ? ': ' + task.destination : '');
        else if (task.importState === 'importing') importStatus.textContent = 'Importing to Nextcloud Files…';
        else if (task.importState === 'pending' && task.downloadComplete) importStatus.textContent = 'Waiting to import to Nextcloud Files…';
        else if (task.importState === 'failed') importStatus.textContent = 'Import failed' + (task.importError ? ': ' + task.importError : '');
        else importStatus.textContent = '';
        const statusMessage = taskStatusMessage(task);
        let statusNote = card.querySelector('.nd-downloader-task-status-note');
        if (statusMessage) {
            if (!statusNote) {
                statusNote = document.createElement('div');
                statusNote.className = 'nd-downloader-task-status-note';
                card.insertBefore(statusNote, card.querySelector('.nd-downloader-task-meta'));
            }
            statusNote.textContent = statusMessage;
        } else if (statusNote) {
            statusNote.remove();
        }
        renderTaskActions(task, card.querySelector('.nd-downloader-task-actions'));
        renderedTaskIds.add(metric.id);
    }

    async function taskActionHandler(event) {
        const button = event.target.closest('.nd-downloader-mini-btn[data-action]');
        if (!button) return;
        const action = button.dataset.action;
        const taskId = button.dataset.taskId;
        if (!action || !taskId) return;
        const task = Array.from(document.querySelectorAll('.nd-downloader-task-card')).find((card) => card.dataset.taskId === taskId);
        if (['pause', 'resume', 'delete'].includes(action) && (pendingDeleteTaskIds.has(taskId) || task?.dataset.deletePending === 'true')) return;
        let deleteFiles = false;
        if (action === 'delete') {
            const removalDialog = window.NDDownloaderRemovalDialog;
            if (!removalDialog || typeof removalDialog.confirm !== 'function') {
                showToast('Removal confirmation is unavailable. Reload the page before removing this task.', 'error');
                return;
            }
            let confirmation;
            try {
                confirmation = await removalDialog.confirm({
                    status: task?.dataset.taskStatus,
                    downloader: task?.dataset.downloader
                });
            } catch (error) {
                showToast('Removal confirmation failed. No request was sent.', 'error');
                return;
            }
            if (confirmation === null) return;
            if (!confirmation || typeof confirmation.deleteFiles !== 'boolean') {
                showToast('Removal confirmation failed. No request was sent.', 'error');
                return;
            }
            const currentTask = Array.from(document.querySelectorAll('.nd-downloader-task-card')).find((card) => card.dataset.taskId === taskId);
            if (!currentTask || pendingDeleteTaskIds.has(taskId) || currentTask.dataset.deletePending === 'true') return;
            deleteFiles = confirmation.deleteFiles;
        }
        if (action === 'forget') {
            if (forgetRequestsInFlight.has(taskId)) return;
            const removalDialog = window.NDDownloaderRemovalDialog;
            if (!removalDialog || typeof removalDialog.confirmForget !== 'function') {
                showToast('Confirmation is unavailable. Reload the page before forgetting this task.', 'error');
                return;
            }
            let confirmed;
            try {
                confirmed = await removalDialog.confirmForget();
            } catch (error) {
                showToast('Confirmation failed. No request was sent.', 'error');
                return;
            }
            // A poll re-render can re-enable the button while the first request is still running.
            if (!confirmed || forgetRequestsInFlight.has(taskId)) return;
            forgetRequestsInFlight.add(taskId);
        }
        if (action === 'delete') {
            pendingDeleteTaskIds.add(taskId);
            deleteRequestsInFlight.add(taskId);
            if (task) {
                task.dataset.deletePending = 'true';
                task.querySelectorAll('[data-action="pause"], [data-action="resume"], [data-action="delete"]').forEach((control) => { control.disabled = true; });
            }
        }
        button.disabled = true;
        const body = action === 'delete' ? { deleteFiles: deleteFiles } : {};
        requestJson(getApiUrl('/api/tasks/' + encodeURIComponent(taskId) + '/' + action), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(body)
        }).then(async (data) => {
            if (!data.success) throw new Error(data.error || 'Task action failed');
            if (action === 'delete') deleteRequestsInFlight.delete(taskId);
            if (action === 'sync' && data.queued) showToast('Import queued. Waiting for Nextcloud Files import to finish.', 'info');
            if (action === 'forget') {
                pendingDeleteTaskIds.delete(taskId);
                deleteRequestsInFlight.delete(taskId);
                const card = document.getElementById('nd-downloader-task-' + taskId);
                if (card) card.remove();
                renderedTaskIds.delete(taskId);
                showToast('Task removed from the list. Staged source files and imported files were kept.', 'success');
            }
            if (action === 'delete') {
                if (data.removed === true) {
                    pendingDeleteTaskIds.delete(taskId);
                    const card = document.getElementById('nd-downloader-task-' + taskId);
                    if (card) card.remove();
                    renderedTaskIds.delete(taskId);
                    showToast(deleteFiles
                        ? 'Download task and staged source files removed. Files already imported into Nextcloud were kept.'
                        : 'Download task removed. Staged source files and imported Nextcloud files were kept.', 'success');
                } else if (data.pending === true) {
                    showToast('Removal requested. Waiting for the downloader to confirm.', 'info');
                } else {
                    pendingDeleteTaskIds.delete(taskId);
                    showToast('Removal was not confirmed. Refresh the task list and try again.', 'error');
                }
            }
            await pollTasks();
        }).catch(async (error) => {
            if (action === 'delete') deleteRequestsInFlight.delete(taskId);
            showToast('Task action failed: ' + error.message, 'error');
            await pollTasks();
        }).finally(() => {
            button.disabled = false;
            if (action === 'forget') forgetRequestsInFlight.delete(taskId);
        });
    }

    async function checkAndDisplayTasks() {
        const container = document.getElementById('nd-downloader-progress-container');
        if (container && !container._hasHandlers) {
            container.addEventListener('click', taskActionHandler);
            container._hasHandlers = true;
        }
        await pollTasks();
        startTaskPolling();
    }

    async function pollTasks() {
        try {
            const data = await requestJson(getApiUrl('/api/tasks'));
            if (!data.success || !Array.isArray(data.tasks)) throw new Error(data.error || 'Could not load downloads');
            const tasks = data.tasks;
            const tasksById = new Map(tasks.map((task) => [String(task.id), task]));
            pendingDeleteTaskIds.forEach((taskId) => {
                if (deleteRequestsInFlight.has(taskId)) return;
                const task = tasksById.get(taskId);
                if (!task || !task.deletePending) pendingDeleteTaskIds.delete(taskId);
            });
            tasks.forEach((task) => {
                const previous = importStates.get(task.id);
                if (taskBaselineLoaded && task.importState === 'imported' && previous !== 'imported') {
                    showToast((task.name || 'Download') + ' is now available in Nextcloud Files.', 'success');
                    refreshNextcloudFileList();
                }
                importStates.set(task.id, task.importState || 'pending');
            });
            taskBaselineLoaded = true;
            const visibleTasks = tasks.filter((task) => ACTIVE_STATUSES.has(task.status) || ['missing', 'legacy', 'offline'].includes(task.status) || task.deletePending || (task.downloadComplete && (task.importState === 'pending' || task.importState === 'importing' || task.importState === 'failed')) || String(task.id) === String(activeTaskId) || renderedTaskIds.has(String(task.id)));
            visibleTasks.forEach((task) => updateOrRenderTaskCard(taskMetric(task)));
            renderedTaskIds.forEach((taskId) => {
                if (!tasks.some((task) => String(task.id) === taskId)) {
                    const card = document.getElementById('nd-downloader-task-' + taskId);
                    if (card) card.remove();
                    renderedTaskIds.delete(taskId);
                }
            });
            return tasks;
        } catch (error) {
            console.debug('[ND Downloader] Could not refresh task status:', error);
            return [];
        }
    }

    function startTaskPolling() {
        if (pollInterval) window.clearInterval(pollInterval);
        pollInterval = window.setInterval(() => {
            if (!document.getElementById('nd-downloader-modal-overlay')) {
                window.clearInterval(pollInterval);
                pollInterval = null;
                return;
            }
            if (!document.hidden) pollTasks();
        }, 4000);
    }

    async function testSavedConnection() {
        const button = document.getElementById('nd-downloader-test-btn');
        const result = document.getElementById('nd-downloader-test-result');
        const downloader = document.getElementById('nd-downloader-test-backend')?.value;
        if (!button || !result || !downloader) return;
        button.disabled = true;
        result.className = 'nd-downloader-test-result';
        result.textContent = 'Testing saved connection…';
        try {
            const data = await requestJson(getApiUrl('/api/settings/test'), {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ downloader: downloader })
            });
            result.classList.add(data.success ? 'test-success' : 'test-error');
            result.textContent = data.success ? 'Connection successful.' : 'Connection failed: ' + (data.error || 'Unreachable');
        } catch (error) {
            result.className = 'nd-downloader-test-result test-error';
            result.textContent = 'Connection test failed: ' + error.message;
        } finally {
            button.disabled = false;
        }
    }

    function closeNdModal() {
        if (pollInterval) {
            window.clearInterval(pollInterval);
            pollInterval = null;
        }
        activeTaskId = null;
        selectedTorrentFile = null;
        const overlay = document.getElementById('nd-downloader-modal-overlay');
        if (overlay) overlay.remove();
    }

    function registerInNewFileMenu() {
        if (newFileMenuRegistered) return true;
        try {
            const menu = window._nc_newfilemenu || window._nc_files_scope?.v4_0?.newFileMenu;
            if (!menu || typeof menu.registerEntry !== 'function') return false;
            if (typeof menu.getEntryIndex === 'function' && menu.getEntryIndex('nd-download') !== -1) {
                newFileMenuRegistered = true;
                return true;
            }
            menu.registerEntry({
                id: 'nd-download',
                displayName: 'Download with ND',
                iconSvgInline: ND_SVG_ICON,
                order: 35,
                category: 1,
                handler: (destination) => {
                    const dir = destination && destination.path ? destination.path.replace(/^\/+/, '') : getCurrentFolder();
                    openNdModal(dir);
                }
            });
            newFileMenuRegistered = true;
            console.log('[ND Downloader] Registered in the Files new-file menu.');
            return true;
        } catch (error) {
            console.debug('[ND Downloader] Could not register in the Files new-file menu:', error);
            return false;
        }
    }

    function attachGlobalDropListener() {
        window.addEventListener('dragover', (event) => {
            const items = Array.from(event.dataTransfer?.items || []);
            const torrentDragged = items.some((item) => {
                if (item.kind !== 'file') return false;
                const file = item.getAsFile();
                return !!file && /\.torrent$/i.test(file.name || '');
            });
            const types = Array.from(event.dataTransfer?.types || []);
            if (torrentDragged || types.includes('text/uri-list') || types.includes('text/plain')) event.preventDefault();
        });
        window.addEventListener('drop', (event) => {
            if (event.target.closest('input, textarea, button, .nd-downloader-modal')) return;
            const file = event.dataTransfer?.files?.[0];
            if (file && /\.torrent$/i.test(file.name || '')) {
                event.preventDefault();
                openNdModal(getCurrentFolder(), file);
                return;
            }
            const text = event.dataTransfer?.getData('text/uri-list') || event.dataTransfer?.getData('text/plain') || '';
            const firstLine = String(text).split(/\r?\n/).map((line) => line.trim()).find((line) => line && !line.startsWith('#')) || '';
            if (/^(https?|ftp):\/\//i.test(firstLine) || /^magnet:\?/i.test(firstLine)) {
                event.preventDefault();
                openNdModal(getCurrentFolder(), null, firstLine);
            }
        });
    }

    function init() {
        registerInNewFileMenu();
        let attempts = 0;
        const registrationTimer = window.setInterval(() => {
            attempts += 1;
            if (registerInNewFileMenu() || attempts >= 30) window.clearInterval(registrationTimer);
        }, 300);
        attachGlobalDropListener();
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
})();
