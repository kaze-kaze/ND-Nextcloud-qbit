/**
 * ND Downloader Nextcloud App Frontend Controller
 */
(function () {
    'use strict';

    const MAX_TORRENT_BYTES = 5 * 1024 * 1024;
    const POLL_INTERVAL_MS = 5000;
    // Adding a remote torrent URL makes the server fetch it (up to 20 s) before contacting the downloader.
    const ADD_TASK_TIMEOUT_MS = 60000;
    const ACTIVE_STATUSES = new Set(['submitting', 'metadata', 'downloading', 'queued', 'checking', 'moving']);
    const QBITTORRENT_URL_LABEL = 'Remote torrent URL:';
    const QBITTORRENT_URL_PLACEHOLDER = 'https://example.com/download?id=...';
    const QBITTORRENT_URL_HINT = 'Paste the complete HTTP/HTTPS torrent download URL. It does not need a .torrent suffix; signed links can be pasted as-is. Use aria2 for direct file downloads.';
    let currentFilter = 'all';
    let allTasks = [];
    let pollTimer = null;
    let settingsData = null;
    let tasksRequest = null;
    let hasTaskBaseline = false;
    let downloaderSelectedByUser = false;
    let selectedDownloaderId = '';
    const importStates = new Map();
    const pendingDeleteTaskIds = new Set();
    const deleteRequestsInFlight = new Set();
    let selectedTorrentFile = null;

    const formatBytes = (bytes) => {
        const amount = Number(bytes) || 0;
        if (amount <= 0) return '0 B';
        const units = ['B', 'KB', 'MB', 'GB', 'TB'];
        const index = Math.min(Math.floor(Math.log(amount) / Math.log(1024)), units.length - 1);
        return parseFloat((amount / Math.pow(1024, index)).toFixed(2)) + ' ' + units[index];
    };

    const formatSpeed = (bytesPerSec) => formatBytes(bytesPerSec) + '/s';

    const formatEta = (seconds) => {
        const value = Number(seconds);
        if (!Number.isFinite(value) || value <= 0) return '';
        const total = Math.round(value);
        const hours = Math.floor(total / 3600);
        const minutes = Math.floor((total % 3600) / 60);
        const secs = total % 60;
        if (hours > 0) return 'ETA: ' + hours + 'h ' + minutes + 'm ' + secs + 's';
        if (minutes > 0) return 'ETA: ' + minutes + 'm ' + secs + 's';
        return 'ETA: ' + secs + 's';
    };

    const getRequestToken = () => window.oc_requesttoken || (window.OC && window.OC.requestToken) || document.head?.dataset?.requesttoken || '';

    const getApiUrl = (endpoint) => {
        const prefix = '/apps/nddownloader_qbit';
        return window.OC && typeof window.OC.generateUrl === 'function'
            ? window.OC.generateUrl(prefix + endpoint)
            : prefix + endpoint;
    };

    const showNotification = (message, type) => {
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
    };

    const fetchJson = async (url, options, timeoutMs) => {
        const controller = new AbortController();
        const timer = window.setTimeout(() => controller.abort(), timeoutMs || 10000);
        const headers = Object.assign({ requesttoken: getRequestToken() }, (options && options.headers) || {});
        try {
            const response = await fetch(url, Object.assign({}, options || {}, { headers: headers, signal: controller.signal }));
            const body = await response.text();
            let data;
            try {
                data = JSON.parse(body);
            } catch (_) {
                data = { success: false, error: body || ('HTTP ' + response.status + ': Invalid server response') };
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
    };

    const setEngineStatus = (readyCount, loaded) => {
        const dot = document.getElementById('engine-dot');
        const label = document.getElementById('engine-status-label');
        if (!dot || !label) return;
        dot.className = 'engine-dot ' + (!loaded ? 'engine-dot-unknown' : readyCount > 0 ? 'engine-dot-ready' : 'engine-dot-offline');
        label.textContent = !loaded ? 'Downloaders: Checking...' : readyCount > 0
            ? 'Downloaders: ' + readyCount + ' enabled'
            : 'Downloaders: None enabled';
    };

    const getConfiguredDownloaders = (includeDisabled) => {
        if (!settingsData || !Array.isArray(settingsData.downloaders)) return [];
        return settingsData.downloaders.filter((downloader) => downloader && downloader.configured && (includeDisabled || downloader.enabled));
    };

    const getDownloader = (id) => {
        return (settingsData?.downloaders || []).find((downloader) => downloader.id === id) || null;
    };

    const supportsDownloadKind = (downloader, kind) => {
        if (!downloader) return false;
        if (kind === 'url' && downloader.id === 'qbittorrent') return downloader.capabilities?.torrentUrl === true;
        return downloader.capabilities?.[kind] === true;
    };

    const preferredDownloaderForKind = (kind, downloaders) => {
        const preferredId = kind === 'url' ? 'aria2' : 'qbittorrent';
        const preferred = downloaders.find((item) => item.id === preferredId && supportsDownloadKind(item, kind));
        if (preferred) return preferred.id;
        const defaultItem = downloaders.find((item) => item.id === settingsData?.defaultDownloader && supportsDownloadKind(item, kind));
        if (defaultItem) return defaultItem.id;
        const firstCapable = downloaders.find((item) => supportsDownloadKind(item, kind));
        return firstCapable ? firstCapable.id : (downloaders[0]?.id || '');
    };

    const populateDownloaderSelect = (select, downloaders, preferredId, preserveMissingSelection) => {
        if (!select) return;
        select.innerHTML = '';
        const hasPreferred = downloaders.some((downloader) => downloader.id === preferredId);
        if (preserveMissingSelection && preferredId && !hasPreferred) {
            const unavailable = document.createElement('option');
            unavailable.value = '';
            unavailable.textContent = 'Previously selected downloader is unavailable';
            unavailable.disabled = true;
            unavailable.selected = true;
            select.appendChild(unavailable);
        }
        downloaders.forEach((downloader) => {
            const option = document.createElement('option');
            option.value = downloader.id;
            option.textContent = downloader.name || downloader.id;
            select.appendChild(option);
        });
        const preferred = downloaders.find((downloader) => downloader.id === preferredId);
        if (preferred) select.value = preferred.id;
        else if (downloaders.length && !preserveMissingSelection) select.value = downloaders[0].id;
        select.disabled = downloaders.length === 0;
    };

    const updateDownloaderStatus = () => {
        const available = getConfiguredDownloaders(false);
        setEngineStatus(available.length, !!settingsData);
        const defaultLabel = document.getElementById('settings-default-downloader');
        if (defaultLabel && settingsData) {
            const chosen = getDownloader(settingsData.defaultDownloader);
            const visibleDefault = !settingsData.isAdmin && chosen && (!chosen.enabled || !chosen.configured);
            defaultLabel.textContent = 'Default downloader: ' + (visibleDefault ? 'Not available' : (chosen ? (chosen.name || chosen.id) : 'Not configured'));
        }
        const addSelect = document.getElementById('input-task-downloader');
        const selectedKind = document.getElementById('input-task-kind')?.value || 'url';
        const preferredId = downloaderSelectedByUser ? selectedDownloaderId : preferredDownloaderForKind(selectedKind, available);
        populateDownloaderSelect(addSelect, available, preferredId, downloaderSelectedByUser);
        if (addSelect?.value) selectedDownloaderId = addSelect.value;
        const testSelect = document.getElementById('input-test-downloader');
        populateDownloaderSelect(testSelect, settingsData?.isAdmin ? getConfiguredDownloaders(true) : [], settingsData?.defaultDownloader);
        const testControls = document.getElementById('test-connection-controls');
        if (testControls) testControls.classList.toggle('hidden', !settingsData?.isAdmin);
        const adminHint = document.getElementById('settings-admin-hint');
        if (adminHint) adminHint.classList.toggle('hidden', settingsData?.isAdmin !== false);
        renderSettingsBackends();
        updateAddFormState();
    };

    const loadSettings = async () => {
        try {
            const data = await fetchJson(getApiUrl('/api/settings'));
            if (!data.success) throw new Error(data.error || 'Failed to load settings');
            settingsData = data;
            updateDownloaderStatus();
            return data;
        } catch (error) {
            settingsData = null;
            setEngineStatus(0, false);
            const list = document.getElementById('nddownloader-settings-backends');
            if (list) list.textContent = 'Could not load downloader settings: ' + error.message;
            updateAddFormState();
            return null;
        }
    };

    const renderSettingsBackends = () => {
        const container = document.getElementById('nddownloader-settings-backends');
        if (!container || !settingsData) return;
        container.innerHTML = '';
        let downloaders = settingsData.downloaders || [];
        if (!settingsData.isAdmin) downloaders = downloaders.filter((item) => item.enabled && item.configured);
        if (downloaders.length === 0) {
            const empty = document.createElement('p');
            empty.textContent = settingsData.isAdmin ? 'No downloader is configured yet.' : 'No enabled downloader is available. Contact your administrator.';
            container.appendChild(empty);
            return;
        }
        downloaders.forEach((downloader) => {
            const card = document.createElement('div');
            card.className = 'nd-downloader-settings-card';
            const heading = document.createElement('strong');
            heading.textContent = downloader.name || downloader.id;
            card.appendChild(heading);
            const state = document.createElement('span');
            state.className = 'nd-downloader-settings-state';
            state.textContent = downloader.enabled && downloader.configured ? 'Enabled · Configured' : downloader.enabled ? 'Enabled · Needs configuration' : 'Disabled';
            card.appendChild(state);
            if (settingsData.isAdmin && downloader.endpoint) {
                const endpoint = document.createElement('span');
                endpoint.className = 'nd-downloader-settings-endpoint';
                endpoint.textContent = downloader.endpoint;
                card.appendChild(endpoint);
            }
            container.appendChild(card);
        });
    };

    const updateAddFormState = () => {
        const downloaderSelect = document.getElementById('input-task-downloader');
        const kindSelect = document.getElementById('input-task-kind');
        const hint = document.getElementById('input-task-capability-hint');
        const submit = document.getElementById('btn-submit-add');
        if (!downloaderSelect || !kindSelect || !submit) return;
        const downloader = getDownloader(downloaderSelect.value);
        const kind = kindSelect.value;
        const selectedOptionUnavailable = downloaderSelectedByUser && selectedDownloaderId && !downloader;
        const supported = !selectedOptionUnavailable && !!downloader && !!downloader.enabled && !!downloader.configured && supportsDownloadKind(downloader, kind);
        submit.disabled = !supported;
        if (selectedOptionUnavailable) {
            hint.textContent = 'The selected downloader is unavailable. Choose another downloader explicitly.';
            return;
        }
        if (kind === 'url' && downloader?.id === 'qbittorrent') {
            document.getElementById('input-task-url-label').textContent = QBITTORRENT_URL_LABEL;
            document.getElementById('input-task-url').placeholder = QBITTORRENT_URL_PLACEHOLDER;
            hint.textContent = QBITTORRENT_URL_HINT;
        } else if (kind === 'url') {
            document.getElementById('input-task-url-label').textContent = 'Download URL (HTTP / HTTPS / FTP):';
            document.getElementById('input-task-url').placeholder = 'https://example.com/file.zip or ftp://...';
            hint.textContent = 'HTTP and FTP direct downloads are handled by aria2.';
        } else if (kind === 'magnet') {
            hint.textContent = 'Magnet links are sent to the selected downloader. A failed request will not switch services.';
        } else {
            hint.textContent = 'Choose a .torrent file no larger than 5 MiB. The selected downloader will validate its contents.';
        }
        if (downloader && !supported) hint.textContent = 'The selected downloader does not support this download type.';
        if (!downloader) hint.textContent = 'No enabled and configured downloader is available.';
    };

    const setSelectedTorrentFile = (file) => {
        const input = document.getElementById('input-task-torrent');
        const name = document.getElementById('input-task-torrent-name');
        if (!file) {
            selectedTorrentFile = null;
            if (input) input.value = '';
            if (name) name.textContent = '';
            return true;
        }
        if (!/.torrent$/i.test(file.name || '')) {
            showNotification('Choose a file with the .torrent extension.', 'error');
            return false;
        }
        if (file.size > MAX_TORRENT_BYTES) {
            showNotification('Torrent files must be 5 MiB or smaller.', 'error');
            return false;
        }
        selectedTorrentFile = file;
        if (name) name.textContent = file.name + ' (' + formatBytes(file.size) + ')';
        return true;
    };

    const fileToBase64 = async (file) => {
        const bytes = new Uint8Array(await file.arrayBuffer());
        let binary = '';
        const chunkSize = 0x8000;
        for (let offset = 0; offset < bytes.length; offset += chunkSize) {
            binary += String.fromCharCode.apply(null, bytes.subarray(offset, Math.min(offset + chunkSize, bytes.length)));
        }
        return window.btoa(binary);
    };

    const statusLabel = (status) => ({
        submitting: 'Submitting',
        metadata: 'Fetching metadata',
        downloading: 'Downloading',
        queued: 'Queued',
        paused: 'Paused',
        checking: 'Checking',
        moving: 'Moving files',
        completed: 'Download complete',
        error: 'Error',
        offline: 'Offline',
        missing: 'Missing from downloader',
        legacy: 'Legacy task'
    })[status] || status || 'Unknown';

    const isTaskDeletePending = (task) => !!task && (!!task.deletePending || pendingDeleteTaskIds.has(String(task.id)));

    const makeButton = (label, className, handler, disabled) => {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = className;
        button.textContent = label;
        button.disabled = !!disabled;
        button.addEventListener('click', handler);
        return button;
    };

    const filesUrlForFolder = (folder) => {
        const path = '/' + String(folder || '').split('/').filter(Boolean).join('/');
        // generateUrl honours sub-directory installs and setups without pretty URLs.
        const base = window.OC && typeof window.OC.generateUrl === 'function' ? window.OC.generateUrl('/apps/files/') : '/apps/files/';
        return base + '?dir=' + encodeURIComponent(path);
    };

    const renderTasks = () => {
        const container = document.getElementById('nddownloader-task-list');
        const emptyState = document.getElementById('nddownloader-empty');
        if (!container || !emptyState) return;
        let filtered = allTasks;
        if (currentFilter === 'downloading') filtered = allTasks.filter((task) => ACTIVE_STATUSES.has(task.status));
        else if (currentFilter === 'paused') filtered = allTasks.filter((task) => task.status === 'paused');
        else if (currentFilter === 'completed') filtered = allTasks.filter((task) => task.downloadComplete || task.status === 'completed');
        container.innerHTML = '';
        if (filtered.length === 0) {
            emptyState.classList.remove('hidden');
            return;
        }
        emptyState.classList.add('hidden');
        filtered.forEach((task) => {
            const progress = Math.max(0, Math.min(100, (Number(task.progress) || 0) * 100));
            const card = document.createElement('div');
            card.className = 'nd-downloader-task-card';
            card.id = 'task-' + task.id;

            const header = document.createElement('div');
            header.className = 'task-card-header';
            const title = document.createElement('span');
            title.className = 'task-title';
            title.textContent = task.name || ('Task ' + task.id);
            title.title = title.textContent;
            const badges = document.createElement('div');
            badges.className = 'task-badges';
            const backendBadge = document.createElement('span');
            backendBadge.className = 'task-downloader-badge';
            const backend = getDownloader(task.downloader);
            backendBadge.textContent = backend ? (backend.name || backend.id) : (task.downloader || 'Unknown');
            badges.appendChild(backendBadge);
            const statusBadge = document.createElement('span');
            statusBadge.className = 'task-status-badge badge-' + (task.status || 'unknown');
            statusBadge.textContent = statusLabel(task.status);
            badges.appendChild(statusBadge);
            if (task.seeding) {
                const seedingBadge = document.createElement('span');
                seedingBadge.className = 'task-seeding-badge';
                seedingBadge.textContent = 'Seeding';
                badges.appendChild(seedingBadge);
            }
            header.appendChild(title);
            header.appendChild(badges);
            card.appendChild(header);

            const progressBar = document.createElement('div');
            progressBar.className = 'task-progress-bar';
            const fill = document.createElement('div');
            fill.className = 'task-progress-fill' + (task.status === 'metadata' || task.status === 'checking' ? ' indeterminate' : '');
            fill.style.width = progress + '%';
            progressBar.appendChild(fill);
            card.appendChild(progressBar);

            const details = document.createElement('div');
            details.className = 'task-card-meta';
            const stats = document.createElement('div');
            stats.className = 'task-transfer-stats';
            const total = Number(task.bytesTotal) > 0 ? formatBytes(task.bytesTotal) : 'Unknown size';
            stats.textContent = progress.toFixed(1) + '% (' + formatBytes(task.bytesDone) + ' / ' + total + ')';
            if (task.speedBps > 0) stats.textContent += ' · ↓ ' + formatSpeed(task.speedBps);
            if (task.uploadSpeedBps > 0) stats.textContent += ' · ↑ ' + formatSpeed(task.uploadSpeedBps);
            const eta = formatEta(task.etaSec);
            if (eta) stats.textContent += ' · ' + eta;
            if (task.error) stats.textContent += ' · ' + task.error;
            details.appendChild(stats);

            const importLine = document.createElement('div');
            importLine.className = 'task-import-state import-' + (task.importState || 'pending');
            if (task.importState === 'imported') importLine.textContent = 'Saved in Nextcloud Files' + (task.destination ? ': ' + task.destination : '');
            else if (task.downloadComplete && (task.importState === 'importing' || task.importState === 'pending')) importLine.textContent = task.importState === 'importing' ? 'Importing to Nextcloud Files…' : 'Waiting to import to Nextcloud Files…';
            else if (task.importState === 'failed') importLine.textContent = 'Import failed' + (task.importError ? ': ' + task.importError : '');
            else importLine.textContent = '';
            if (importLine.textContent) details.appendChild(importLine);

            const removalPending = isTaskDeletePending(task);
            let statusNote = '';
            if (removalPending) {
                statusNote = 'Removal requested. Waiting for the downloader to confirm.';
                if (task.importError) statusNote += ' Last attempt failed: ' + task.importError + ' Use Forget to drop the record; staged source files are kept.';
            }
            else if (task.status === 'missing') statusNote = 'This task is no longer present in the downloader. Its task record can be removed; downloaded files are kept.';
            else if (task.status === 'legacy') statusNote = 'Legacy task from the previous downloader. It cannot be controlled here; removing it will keep downloaded files.';
            else if (task.status === 'offline') statusNote = 'The downloader is unavailable. Task controls may return when the connection is restored. If the downloader was disabled or reconfigured, use Forget to drop this record.';
            if (statusNote) {
                const note = document.createElement('div');
                note.className = 'task-status-note';
                note.textContent = statusNote;
                details.appendChild(note);
            }

            const actions = document.createElement('div');
            actions.className = 'task-actions';
            if (!removalPending && task.canPause) actions.appendChild(makeButton('Pause', 'task-btn', () => window.ndDownloaderApp.pauseTask(task.id)));
            if (!removalPending && task.canResume) actions.appendChild(makeButton('Resume', 'task-btn', () => window.ndDownloaderApp.resumeTask(task.id)));
            if (task.canSync) {
                const label = task.importState === 'failed' ? 'Retry import' : 'Import to Files';
                actions.appendChild(makeButton(label, 'task-btn primary', () => window.ndDownloaderApp.syncTask(task.id)));
            }
            if (task.importState === 'imported') {
                const openLink = document.createElement('a');
                openLink.href = filesUrlForFolder(task.targetFolder || '');
                openLink.target = '_blank';
                openLink.rel = 'noopener noreferrer';
                openLink.className = 'task-btn primary task-open-files';
                openLink.textContent = 'Open in Files ↗';
                actions.appendChild(openLink);
            }
            if (task.canForget) actions.appendChild(makeButton('Forget', 'task-btn', () => window.ndDownloaderApp.forgetTask(task.id)));
            actions.appendChild(makeButton(removalPending ? 'Removal pending…' : 'Remove', 'task-btn danger', () => window.ndDownloaderApp.deleteTask(task.id), removalPending));
            details.appendChild(actions);
            card.appendChild(details);
            container.appendChild(card);
        });
    };

    const updateCounts = () => {
        const counts = {
            'count-all': allTasks.length,
            'count-downloading': allTasks.filter((task) => ACTIVE_STATUSES.has(task.status)).length,
            'count-paused': allTasks.filter((task) => task.status === 'paused').length,
            'count-completed': allTasks.filter((task) => task.downloadComplete || task.status === 'completed').length
        };
        Object.keys(counts).forEach((id) => {
            const node = document.getElementById(id);
            if (node) node.textContent = counts[id];
        });
    };

    const updateImportNotifications = (tasks) => {
        tasks.forEach((task) => {
            const previous = importStates.get(task.id);
            if (hasTaskBaseline && task.importState === 'imported' && previous !== 'imported') {
                showNotification((task.name || 'Download') + ' is now available in Nextcloud Files.', 'success');
            }
            importStates.set(task.id, task.importState || 'pending');
        });
        hasTaskBaseline = true;
    };

    const fetchTasks = () => {
        if (tasksRequest) return tasksRequest;
        tasksRequest = (async () => {
            try {
                const data = await fetchJson(getApiUrl('/api/tasks'));
                if (!data.success) throw new Error(data.error || 'Failed to fetch tasks');
                const tasks = Array.isArray(data.tasks) ? data.tasks : [];
                const tasksById = new Map(tasks.map((task) => [String(task.id), task]));
                pendingDeleteTaskIds.forEach((taskId) => {
                    if (deleteRequestsInFlight.has(taskId)) return;
                    const task = tasksById.get(taskId);
                    if (!task || !task.deletePending) pendingDeleteTaskIds.delete(taskId);
                });
                updateImportNotifications(tasks);
                allTasks = tasks;
                renderTasks();
                updateCounts();
                updateSpeedTotals(tasks);
                const errorBox = document.getElementById('nddownloader-error');
                if (errorBox) errorBox.classList.add('hidden');
                return tasks;
            } catch (error) {
                const errorBox = document.getElementById('nddownloader-error');
                const errorText = document.getElementById('nddownloader-error-text');
                if (errorText) errorText.textContent = 'Could not load downloads: ' + error.message;
                if (errorBox) errorBox.classList.remove('hidden');
                return null;
            } finally {
                tasksRequest = null;
            }
        })();
        return tasksRequest;
    };

    // Totals come from the task list itself, so polling needs one request instead of two.
    const updateSpeedTotals = (tasks) => {
        const totals = tasks.reduce((sum, task) => {
            sum.down += Number(task.speedBps) || 0;
            sum.up += Number(task.uploadSpeedBps) || 0;
            return sum;
        }, { down: 0, up: 0 });
        const down = document.getElementById('speed-download');
        const up = document.getElementById('speed-upload');
        if (down) down.textContent = formatSpeed(totals.down);
        if (up) up.textContent = formatSpeed(totals.up);
    };

    const performTaskAction = async (taskId, action, body) => {
        const task = allTasks.find((item) => String(item.id) === String(taskId));
        if (['pause', 'resume', 'delete'].includes(action) && (pendingDeleteTaskIds.has(String(taskId)) || task?.deletePending)) return null;
        try {
            const data = await fetchJson(getApiUrl('/api/tasks/' + encodeURIComponent(taskId) + '/' + action), {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(body || {})
            });
            if (!data.success) throw new Error(data.error || ('Could not ' + action + ' task'));
            await fetchTasks();
            return data;
        } catch (error) {
            showNotification(error.message, 'error');
            return null;
        }
    };

    window.ndDownloaderApp = {
        pauseTask: (taskId) => performTaskAction(taskId, 'pause'),
        resumeTask: (taskId) => performTaskAction(taskId, 'resume'),
        deleteTask: async (taskId) => {
            const taskKey = String(taskId);
            const task = allTasks.find((item) => String(item.id) === taskKey);
            if (pendingDeleteTaskIds.has(taskKey) || task?.deletePending) return;
            const removalDialog = window.NDDownloaderRemovalDialog;
            if (!removalDialog || typeof removalDialog.confirm !== 'function') {
                showNotification('Removal confirmation is unavailable. Reload the page before removing this task.', 'error');
                return;
            }
            let confirmation;
            try {
                confirmation = await removalDialog.confirm(task);
            } catch (error) {
                showNotification('Removal confirmation failed. No request was sent.', 'error');
                return;
            }
            if (confirmation === null) return;
            if (!confirmation || typeof confirmation.deleteFiles !== 'boolean') {
                showNotification('Removal confirmation failed. No request was sent.', 'error');
                return;
            }
            const currentTask = allTasks.find((item) => String(item.id) === taskKey);
            if (!currentTask || pendingDeleteTaskIds.has(taskKey) || currentTask.deletePending) return;
            const deleteFiles = confirmation.deleteFiles;
            pendingDeleteTaskIds.add(taskKey);
            deleteRequestsInFlight.add(taskKey);
            renderTasks();
            try {
                const data = await fetchJson(getApiUrl('/api/tasks/' + encodeURIComponent(taskKey) + '/delete'), {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ deleteFiles: deleteFiles })
                });
                if (!data.success) throw new Error(data.error || 'Could not remove task');
                deleteRequestsInFlight.delete(taskKey);
                if (data.removed === true) {
                    pendingDeleteTaskIds.delete(taskKey);
                    allTasks = allTasks.filter((task) => String(task.id) !== taskKey);
                    importStates.delete(taskKey);
                    showNotification(deleteFiles
                        ? 'Download task and staged source files removed. Files already imported into Nextcloud were kept.'
                        : 'Download task removed. Staged source files and imported Nextcloud files were kept.', 'success');
                } else if (data.pending === true) {
                    const currentTask = allTasks.find((task) => String(task.id) === taskKey);
                    if (currentTask) currentTask.deletePending = true;
                    showNotification('Removal requested. Waiting for the downloader to confirm.', 'info');
                    await fetchTasks();
                } else {
                    pendingDeleteTaskIds.delete(taskKey);
                    showNotification('Removal was not confirmed. Refresh the task list and try again.', 'error');
                    await fetchTasks();
                }
                renderTasks();
                updateCounts();
            } catch (error) {
                deleteRequestsInFlight.delete(taskKey);
                showNotification(error.message, 'error');
                await fetchTasks();
                renderTasks();
            }
        },
        forgetTask: async (taskId) => {
            const taskKey = String(taskId);
            if (deleteRequestsInFlight.has(taskKey)) return;
            const removalDialog = window.NDDownloaderRemovalDialog;
            if (!removalDialog || typeof removalDialog.confirmForget !== 'function') {
                showNotification('Confirmation is unavailable. Reload the page before forgetting this task.', 'error');
                return;
            }
            let confirmed;
            try {
                confirmed = await removalDialog.confirmForget();
            } catch (_) {
                showNotification('Confirmation failed. No request was sent.', 'error');
                return;
            }
            if (!confirmed || deleteRequestsInFlight.has(taskKey)) return;
            deleteRequestsInFlight.add(taskKey);
            try {
                const data = await fetchJson(getApiUrl('/api/tasks/' + encodeURIComponent(taskKey) + '/forget'), {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: '{}'
                });
                if (!data.success) throw new Error(data.error || 'Could not forget task');
                pendingDeleteTaskIds.delete(taskKey);
                importStates.delete(taskKey);
                allTasks = allTasks.filter((task) => String(task.id) !== taskKey);
                renderTasks();
                updateCounts();
                showNotification('Task removed from the list. Staged source files and imported files were kept.', 'success');
            } catch (error) {
                showNotification(error.message, 'error');
                await fetchTasks();
            } finally {
                deleteRequestsInFlight.delete(taskKey);
            }
        },
        syncTask: async (taskId) => {
            const data = await performTaskAction(taskId, 'sync');
            if (data && data.queued) showNotification('Import queued. Waiting for Nextcloud Files import to finish.', 'info');
        },
        refreshTasks: fetchTasks
    };

    const closeModal = (id) => {
        const modal = document.getElementById(id);
        if (modal) modal.classList.add('hidden');
    };

    const handleAddDownload = async () => {
        const submit = document.getElementById('btn-submit-add');
        const kind = document.getElementById('input-task-kind').value;
        const downloaderId = document.getElementById('input-task-downloader').value;
        const downloader = getDownloader(downloaderId);
        const targetFolder = document.getElementById('input-task-folder').value.trim();
        const filename = document.getElementById('input-task-filename').value.trim();
        const payload = { downloader: downloaderId, kind: kind, targetFolder: targetFolder };
        if (!downloader || !downloader.enabled || !downloader.configured) {
            showNotification('The selected downloader is not enabled and configured.', 'error');
            return;
        }
        if (!supportsDownloadKind(downloader, kind)) {
            showNotification('The selected downloader does not support this download type.', 'error');
            return;
        }
        if (filename) payload.filename = filename;
        if (kind === 'url') {
            const url = document.getElementById('input-task-url').value.trim();
            if (!url) return showNotification('Please enter a download URL.', 'error');
            if (downloaderId === 'qbittorrent' && !/^https?:\/\//i.test(url)) {
                return showNotification('qBittorrent requires an HTTP or HTTPS remote torrent URL.', 'error');
            }
            payload.url = url;
        } else if (kind === 'magnet') {
            const magnet = document.getElementById('input-task-magnet').value.trim();
            if (!magnet) return showNotification('Please enter a Magnet link.', 'error');
            payload.magnet = magnet;
        } else {
            if (!selectedTorrentFile) return showNotification('Choose a .torrent file first.', 'error');
            if (selectedTorrentFile.size > MAX_TORRENT_BYTES) return showNotification('Torrent files must be 5 MiB or smaller.', 'error');
            try {
                payload.torrent = await fileToBase64(selectedTorrentFile);
            } catch (error) {
                return showNotification('Could not read the torrent file: ' + error.message, 'error');
            }
        }
        submit.disabled = true;
        const original = submit.textContent;
        submit.textContent = 'Adding download…';
        try {
            const form = new FormData();
            Object.entries(payload).forEach(([key, value]) => form.append(key, String(value)));
            const data = await fetchJson(getApiUrl('/api/tasks'), {
                method: 'POST',
                body: form
            }, ADD_TASK_TIMEOUT_MS);
            if (!data.success) throw new Error(data.error || 'Failed to add download');
            closeModal('modal-add-task');
            document.getElementById('input-task-url').value = '';
            document.getElementById('input-task-magnet').value = '';
            document.getElementById('input-task-filename').value = '';
            setSelectedTorrentFile(null);
            await fetchTasks();
            showNotification('Download request accepted by ' + (downloader.name || downloader.id) + '.', 'success');
        } catch (error) {
            showNotification('Failed to add download: ' + error.message, 'error');
        } finally {
            submit.textContent = original;
            updateAddFormState();
        }
    };

    const testSavedConnection = async () => {
        const button = document.getElementById('btn-test-connection');
        const result = document.getElementById('test-connection-result');
        const downloader = document.getElementById('input-test-downloader')?.value;
        if (!button || !result || !downloader) return;
        button.disabled = true;
        result.classList.remove('hidden');
        result.className = 'nd-downloader-test-result';
        result.textContent = 'Testing saved connection…';
        try {
            const data = await fetchJson(getApiUrl('/api/settings/test'), {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ downloader: downloader })
            });
            result.classList.add(data.success ? 'test-success' : 'test-error');
            result.textContent = data.success ? 'Connection successful.' : 'Connection failed: ' + (data.error || 'Unreachable');
        } catch (error) {
            result.classList.add('test-error');
            result.textContent = 'Connection test failed: ' + error.message;
        } finally {
            button.disabled = false;
        }
    };

    const init = () => {
        document.querySelectorAll('.nd-downloader-filter-list li').forEach((item) => {
            item.addEventListener('click', (event) => {
                event.preventDefault();
                document.querySelectorAll('.nd-downloader-filter-list li').forEach((node) => node.classList.remove('active'));
                item.classList.add('active');
                currentFilter = item.getAttribute('data-filter') || 'all';
                renderTasks();
            });
        });
        document.getElementById('btn-refresh')?.addEventListener('click', () => { fetchTasks(); loadSettings(); });
        document.getElementById('btn-new-task')?.addEventListener('click', async () => {
            if (!settingsData) await loadSettings();
            document.getElementById('modal-add-task').classList.remove('hidden');
            updateAddFormState();
        });
        document.getElementById('modal-add-close')?.addEventListener('click', () => closeModal('modal-add-task'));
        document.getElementById('btn-cancel-add')?.addEventListener('click', () => closeModal('modal-add-task'));
        document.getElementById('input-task-kind')?.addEventListener('change', () => {
            const kind = document.getElementById('input-task-kind').value;
            document.getElementById('group-url').classList.toggle('hidden', kind !== 'url');
            document.getElementById('group-magnet').classList.toggle('hidden', kind !== 'magnet');
            document.getElementById('group-torrent').classList.toggle('hidden', kind !== 'torrent');
            document.getElementById('group-filename').classList.toggle('hidden', kind === 'magnet');
            if (!downloaderSelectedByUser) updateDownloaderStatus();
            updateAddFormState();
        });
        document.getElementById('input-task-downloader')?.addEventListener('change', (event) => {
            downloaderSelectedByUser = true;
            selectedDownloaderId = event.target.value;
            updateAddFormState();
        });
        document.getElementById('btn-submit-add')?.addEventListener('click', handleAddDownload);
        document.getElementById('input-task-torrent')?.addEventListener('change', (event) => {
            const file = event.target.files && event.target.files[0];
            if (file && !setSelectedTorrentFile(file)) event.target.value = '';
        });
        const torrentDropzone = document.getElementById('input-task-torrent-dropzone');
        torrentDropzone?.addEventListener('dragover', (event) => { event.preventDefault(); torrentDropzone.classList.add('dragover'); });
        torrentDropzone?.addEventListener('dragleave', () => torrentDropzone.classList.remove('dragover'));
        torrentDropzone?.addEventListener('drop', (event) => {
            event.preventDefault();
            torrentDropzone.classList.remove('dragover');
            const file = event.dataTransfer?.files?.[0];
            if (file && setSelectedTorrentFile(file)) {
                document.getElementById('input-task-kind').value = 'torrent';
                document.getElementById('input-task-kind').dispatchEvent(new Event('change'));
            }
        });

        const settingsModal = document.getElementById('modal-settings');
        document.getElementById('nddownloader-open-settings')?.addEventListener('click', async () => {
            settingsModal.classList.remove('hidden');
            await loadSettings();
        });
        document.getElementById('modal-settings-close')?.addEventListener('click', () => closeModal('modal-settings'));
        document.getElementById('btn-cancel-settings')?.addEventListener('click', () => closeModal('modal-settings'));
        document.getElementById('btn-test-connection')?.addEventListener('click', testSavedConnection);

        const addModal = document.getElementById('modal-add-task');
        [addModal, settingsModal].forEach((modal) => modal?.addEventListener('click', (event) => {
            if (event.target === modal) modal.classList.add('hidden');
        }));

        loadSettings();
        fetchTasks();
        // Background tabs stop polling; returning to the tab refreshes immediately.
        pollTimer = window.setInterval(() => { if (!document.hidden) fetchTasks(); }, POLL_INTERVAL_MS);
        document.addEventListener('visibilitychange', () => { if (!document.hidden) fetchTasks(); });
        window.addEventListener('beforeunload', () => { if (pollTimer) window.clearInterval(pollTimer); });
    };

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
})();
