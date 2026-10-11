<div id="app" class="nd-downloader-app">
    <div id="app-navigation" class="nd-downloader-nav">
        <ul class="nd-downloader-filter-list">
            <li class="active" data-filter="all">
                <a href="#all" class="icon-folder"><span class="nav-label">All Downloads</span><span class="nav-count" id="count-all">0</span></a>
            </li>
            <li data-filter="downloading">
                <a href="#downloading" class="icon-download"><span class="nav-label">Active</span><span class="nav-count" id="count-downloading">0</span></a>
            </li>
            <li data-filter="paused">
                <a href="#paused" class="icon-pause"><span class="nav-label">Paused</span><span class="nav-count" id="count-paused">0</span></a>
            </li>
            <li data-filter="completed">
                <a href="#completed" class="icon-checkmark"><span class="nav-label">Completed</span><span class="nav-count" id="count-completed">0</span></a>
            </li>
        </ul>

        <div id="app-settings">
            <div id="app-settings-header">
                <button class="settings-button" id="nddownloader-open-settings" title="Downloader connections"><span>ND Settings</span></button>
            </div>
        </div>
    </div>

    <div id="app-content" class="nd-downloader-content">
        <div class="nd-downloader-toolbar">
            <div class="toolbar-left">
                <button id="btn-new-task" class="primary button"><span class="icon-add"></span> + New Download</button>
                <button id="btn-refresh" class="button" title="Refresh list">Refresh</button>
            </div>

            <div class="toolbar-right">
                <div id="engine-status-indicator" class="engine-indicator" title="Configured downloaders">
                    <span id="engine-dot" class="engine-dot engine-dot-unknown"></span>
                    <span id="engine-status-label">Downloaders: Checking...</span>
                </div>
                <div class="speed-indicator">
                    <span class="speed-item speed-down" title="Download speed">⬇ <span id="speed-download">0 B/s</span></span>
                    <span class="speed-item speed-up" title="Upload speed">⬆ <span id="speed-upload">0 B/s</span></span>
                </div>
            </div>
        </div>

        <div class="nd-downloader-task-container">
            <div id="nddownloader-loading" class="nd-downloader-banner hidden"><span class="icon-loading-small"></span> Loading tasks...</div>
            <div id="nddownloader-error" class="nd-downloader-banner nd-downloader-banner-error hidden"><span id="nddownloader-error-text"></span></div>
            <div id="nddownloader-empty" class="nd-downloader-empty hidden">
                <div class="empty-icon">📥</div>
                <h2>No downloads yet</h2>
                <p>Click <strong>+ New Download</strong> above to add a URL, Magnet link, or .torrent file.</p>
            </div>
            <div id="nddownloader-task-list" class="nd-downloader-task-list"></div>
        </div>
    </div>

    <div id="modal-add-task" class="nd-downloader-modal-backdrop hidden">
        <div class="nd-downloader-modal" role="dialog" aria-modal="true" aria-labelledby="add-task-title">
            <div class="modal-header">
                <h3 id="add-task-title">Add New Download</h3>
                <button class="modal-close" id="modal-add-close" aria-label="Close">&times;</button>
            </div>
            <div class="modal-body">
                <div class="form-group">
                    <label for="input-task-downloader">Download with:</label>
                    <select id="input-task-downloader" class="form-control"></select>
                </div>
                <div class="form-group">
                    <label for="input-task-kind">Download type:</label>
                    <select id="input-task-kind" class="form-control">
                        <option value="url">URL</option>
                        <option value="magnet">Magnet link</option>
                        <option value="torrent">.torrent file</option>
                    </select>
                </div>
                <div id="input-task-capability-hint" class="nd-downloader-hint" role="status"></div>
                <div class="form-group" id="group-url">
                    <label id="input-task-url-label" for="input-task-url">Download URL:</label>
                    <input type="url" id="input-task-url" class="form-control" placeholder="https://example.com/file.zip or ftp://...">
                </div>
                <div class="form-group hidden" id="group-magnet">
                    <label for="input-task-magnet">Magnet URI:</label>
                    <input type="text" id="input-task-magnet" class="form-control" placeholder="magnet:?xt=urn:btih:...">
                </div>
                <div class="form-group hidden" id="group-torrent">
                    <label for="input-task-torrent">Torrent file (maximum 5 MiB):</label>
                    <input type="file" id="input-task-torrent" class="form-control" accept=".torrent,application/x-bittorrent">
                    <div id="input-task-torrent-dropzone" class="nd-downloader-dropzone" tabindex="0">Drop a .torrent file here or choose a file.</div>
                    <small id="input-task-torrent-name"></small>
                </div>
                <div class="form-group" id="group-filename">
                    <label for="input-task-filename">Optional custom filename:</label>
                    <input type="text" id="input-task-filename" class="form-control" placeholder="custom-name.iso">
                </div>
                <div class="form-group">
                    <label for="input-task-folder">Destination in Nextcloud:</label>
                    <input type="text" id="input-task-folder" class="form-control" value="Downloads" placeholder="Downloads">
                </div>
            </div>
            <div class="modal-footer">
                <button class="button" id="btn-cancel-add">Cancel</button>
                <button class="button primary" id="btn-submit-add" disabled>Start Download</button>
            </div>
        </div>
    </div>

    <div id="modal-settings" class="nd-downloader-modal-backdrop hidden">
        <div class="nd-downloader-modal" role="dialog" aria-modal="true" aria-labelledby="settings-title">
            <div class="modal-header">
                <h3 id="settings-title">Downloader Connections</h3>
                <button class="modal-close" id="modal-settings-close" aria-label="Close">&times;</button>
            </div>
            <div class="modal-body">
                <p id="settings-default-downloader" class="nd-downloader-hint"></p>
                <div id="nddownloader-settings-backends" class="nd-downloader-settings-backends"></div>
                <div id="test-connection-controls" class="nd-downloader-test-controls hidden">
                    <label for="input-test-downloader">Test saved connection:</label>
                    <select id="input-test-downloader" class="form-control"></select>
                    <button type="button" class="button" id="btn-test-connection">Test Connection</button>
                </div>
                <div id="test-connection-result" class="nd-downloader-test-result hidden" role="status"></div>
                <p id="settings-admin-hint" class="nd-downloader-hint hidden">Administrators can edit downloader settings in the Nextcloud administration settings.</p>
            </div>
            <div class="modal-footer">
                <button class="button" id="btn-cancel-settings">Close</button>
            </div>
        </div>
    </div>
</div>
