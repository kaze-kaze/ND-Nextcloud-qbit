(function () {
    'use strict';

    let activeConfirmation = false;

    function translate(message) {
        return typeof window.t === 'function' ? window.t('nddownloader_qbit', message) : message;
    }

    function appendTextElement(parent, tagName, className, message) {
        const element = document.createElement(tagName);
        if (className) element.className = className;
        element.textContent = translate(message);
        parent.appendChild(element);
        return element;
    }

    function confirmRemoval(task) {
        if (activeConfirmation) return Promise.resolve(null);
        activeConfirmation = true;

        const legacy = task?.status === 'legacy' || task?.downloader === 'legacy';
        const dialog = document.createElement('dialog');
        dialog.className = 'nd-downloader-delete-dialog';
        dialog.setAttribute('aria-labelledby', 'nd-downloader-delete-title');
        dialog.setAttribute('aria-describedby', 'nd-downloader-delete-description');

        const title = appendTextElement(dialog, 'h2', 'nd-downloader-delete-title', 'Remove download task');
        title.id = 'nd-downloader-delete-title';
        const description = appendTextElement(dialog, 'p', 'nd-downloader-delete-description', legacy
            ? 'This is a legacy task. Only its history record can be removed here; source files cannot be deleted from this screen.'
            : 'Removing this task stops seeding. Source files already imported into Nextcloud will be kept.');
        description.id = 'nd-downloader-delete-description';

        let sourceFilesCheckbox = null;
        if (!legacy) {
            const option = document.createElement('label');
            option.className = 'nd-downloader-delete-option';
            sourceFilesCheckbox = document.createElement('input');
            sourceFilesCheckbox.type = 'checkbox';
            option.appendChild(sourceFilesCheckbox);
            const optionText = document.createElement('span');
            optionText.textContent = translate('Also delete the source files staged in the downloader.');
            option.appendChild(optionText);
            dialog.appendChild(option);
            appendTextElement(dialog, 'p', 'nd-downloader-delete-note', 'Only staged source files will be deleted. Files already imported into Nextcloud will remain.');
        }

        const actions = document.createElement('div');
        actions.className = 'nd-downloader-delete-actions';
        const cancelButton = document.createElement('button');
        cancelButton.type = 'button';
        cancelButton.className = 'button';
        cancelButton.textContent = translate('Cancel');
        actions.appendChild(cancelButton);
        const confirmButton = document.createElement('button');
        confirmButton.type = 'button';
        confirmButton.className = 'button primary';
        confirmButton.textContent = translate(legacy ? 'Remove history' : 'Remove task');
        actions.appendChild(confirmButton);
        dialog.appendChild(actions);
        document.body.appendChild(dialog);

        return new Promise((resolve) => {
            const finish = (deleteFiles) => {
                activeConfirmation = false;
                dialog.remove();
                resolve(deleteFiles === null ? null : { deleteFiles: deleteFiles });
            };
            cancelButton.addEventListener('click', () => dialog.close('cancel'));
            confirmButton.addEventListener('click', () => dialog.close('confirm'));
            dialog.addEventListener('keydown', (event) => {
                if (event.key !== 'Escape') return;
                event.preventDefault();
                event.stopPropagation();
                dialog.close('cancel');
            }, true);
            dialog.addEventListener('cancel', (event) => {
                event.preventDefault();
                event.stopPropagation();
                dialog.close('cancel');
            });
            if (sourceFilesCheckbox) {
                sourceFilesCheckbox.addEventListener('change', () => {
                    confirmButton.textContent = translate(sourceFilesCheckbox.checked
                        ? 'Remove task and delete source files'
                        : 'Remove task');
                });
            }
            dialog.addEventListener('close', () => {
                const confirmed = dialog.returnValue === 'confirm';
                finish(confirmed ? !!sourceFilesCheckbox?.checked : null);
            }, { once: true });
            try {
                dialog.showModal();
                cancelButton.focus();
            } catch (_) {
                activeConfirmation = false;
                dialog.remove();
                resolve(null);
            }
        });
    }

    /**
     * Confirms dropping only the local task record. Resolves true when confirmed.
     */
    function confirmForget() {
        if (activeConfirmation) return Promise.resolve(false);
        activeConfirmation = true;

        const dialog = document.createElement('dialog');
        dialog.className = 'nd-downloader-delete-dialog';
        dialog.setAttribute('aria-labelledby', 'nd-downloader-forget-title');
        dialog.setAttribute('aria-describedby', 'nd-downloader-forget-description');

        const title = appendTextElement(dialog, 'h2', 'nd-downloader-delete-title', 'Forget download task');
        title.id = 'nd-downloader-forget-title';
        const description = appendTextElement(dialog, 'p', 'nd-downloader-delete-description',
            'This removes the task from your list. If the downloader can still be reached, its task is stopped and removed as well. Staged source files and files already imported into Nextcloud are kept.');
        description.id = 'nd-downloader-forget-description';

        const actions = document.createElement('div');
        actions.className = 'nd-downloader-delete-actions';
        const cancelButton = document.createElement('button');
        cancelButton.type = 'button';
        cancelButton.className = 'button';
        cancelButton.textContent = translate('Cancel');
        actions.appendChild(cancelButton);
        const confirmButton = document.createElement('button');
        confirmButton.type = 'button';
        confirmButton.className = 'button primary';
        confirmButton.textContent = translate('Forget task');
        actions.appendChild(confirmButton);
        dialog.appendChild(actions);
        document.body.appendChild(dialog);

        return new Promise((resolve) => {
            cancelButton.addEventListener('click', () => dialog.close('cancel'));
            confirmButton.addEventListener('click', () => dialog.close('confirm'));
            dialog.addEventListener('cancel', (event) => {
                event.preventDefault();
                dialog.close('cancel');
            });
            dialog.addEventListener('close', () => {
                activeConfirmation = false;
                const confirmed = dialog.returnValue === 'confirm';
                dialog.remove();
                resolve(confirmed);
            }, { once: true });
            try {
                dialog.showModal();
                cancelButton.focus();
            } catch (_) {
                activeConfirmation = false;
                dialog.remove();
                resolve(false);
            }
        });
    }

    window.NDDownloaderRemovalDialog = { confirm: confirmRemoval, confirmForget: confirmForget };
})();
