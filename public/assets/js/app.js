document.addEventListener('submit', (event) => {
    const form = event.target.closest('form[data-confirm]');

    if (form && !window.confirm(form.dataset.confirm)) {
        event.preventDefault();
    }
});

(() => {
    const dropArea = document.getElementById('uploadDropArea');
    const fileInput = document.getElementById('fileInput');
    const uploadButton = document.getElementById('uploadButton');
    const chooseFilesButton = document.getElementById('chooseFilesButton');
    const queuePanel = document.getElementById('uploadQueue');
    const fileList = document.getElementById('selectedFiles');
    const queueCount = document.getElementById('uploadQueueCount');
    const status = document.getElementById('uploadStatus');
    const progressTrack = document.getElementById('uploadProgressTrack');
    const progressBar = document.getElementById('uploadProgressBar');
    const clearButton = document.getElementById('clearUploadQueue');
    const startButton = document.getElementById('startUpload');
    const notice = document.getElementById('uploadNotice');

    if (!dropArea || !fileInput || !queuePanel || !fileList || !startButton) {
        return;
    }

    const maxFileBytes = 10 * 1024 * 1024;
    const queue = [];
    let uploading = false;

    function formatBytes(bytes) {
        if (bytes < 1024) {
            return `${bytes} B`;
        }
        if (bytes < 1024 * 1024) {
            return `${(bytes / 1024).toFixed(1)} KB`;
        }
        return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
    }

    function renderQueue() {
        fileList.replaceChildren();
        queue.forEach((item, index) => {
            const row = document.createElement('li');
            row.className = 'selected-file-item';

            const details = document.createElement('span');
            details.className = 'selected-file-details';
            const name = document.createElement('strong');
            name.className = 'selected-file-name';
            name.textContent = item.file.name;
            const size = document.createElement('small');
            size.textContent = formatBytes(item.file.size);
            details.append(name, size);

            const itemStatus = document.createElement('span');
            itemStatus.className = 'selected-file-status';
            itemStatus.textContent = item.status;
            row.append(details, itemStatus);

            if (!uploading) {
                const removeButton = document.createElement('button');
                removeButton.type = 'button';
                removeButton.className = 'queue-remove-button';
                removeButton.setAttribute('aria-label', `Batalkan ${item.file.name}`);
                removeButton.title = 'Batalkan file ini';
                removeButton.textContent = '×';
                removeButton.addEventListener('click', () => {
                    if (queue[index].previewUrl) {
                        URL.revokeObjectURL(queue[index].previewUrl);
                    }
                    queue.splice(index, 1);
                    renderQueue();
                });
                row.append(removeButton);
            }

            if (item.previewUrl) {
                const preview = document.createElement('img');
                preview.className = 'selected-file-preview';
                preview.src = item.previewUrl;
                preview.alt = '';
                row.prepend(preview);
            }

            fileList.append(row);
        });

        queuePanel.hidden = queue.length === 0;
        queueCount.textContent = `${queue.length} file`;
        const hasOversizedFile = queue.some((item) => item.file.size > maxFileBytes);
        startButton.disabled = uploading || queue.length === 0 || hasOversizedFile;
        if (clearButton) {
            clearButton.disabled = uploading || queue.length === 0;
        }
        if (uploadButton) {
            uploadButton.disabled = uploading;
        }
        if (chooseFilesButton) {
            chooseFilesButton.disabled = uploading;
        }
    }

    function addFiles(files) {
        if (uploading || !dropArea.dataset.bucketId || !files.length) {
            return;
        }

        files.forEach((file) => {
            queue.push({
                file,
                status: file.size > maxFileBytes ? 'Melebihi batas 10 MB' : 'Siap diunggah',
                previewUrl: file.type === 'image/jpeg' ? URL.createObjectURL(file) : null,
            });
        });
        renderQueue();
    }

    function showNotice(type, message) {
        if (!notice) {
            return;
        }
        notice.className = `alert upload-notice alert-${type}`;
        notice.textContent = message;
        notice.hidden = false;
    }

    function uploadFile(file, index, total) {
        return new Promise((resolve) => {
            const formData = new FormData();
            formData.append('csrf_token', dropArea.dataset.csrfToken || '');
            formData.append('bucket_id', dropArea.dataset.bucketId || '');
            formData.append('folder_id', dropArea.dataset.folderId || '');
            formData.append('file', file, file.name);

            const request = new XMLHttpRequest();
            request.open('POST', 'upload.php');
            request.timeout = 120000;

            request.upload.addEventListener('progress', (event) => {
                if (!event.lengthComputable) {
                    return;
                }
                const percent = Math.round((event.loaded / event.total) * 100);
                status.textContent = `Mengunggah ${index + 1} dari ${total} · ${percent}%`;
                progressTrack.hidden = false;
                progressBar.style.width = `${percent}%`;
                progressBar.setAttribute('aria-valuenow', String(percent));
            });

            request.addEventListener('load', () => {
                let result;
                try {
                    result = JSON.parse(request.responseText);
                } catch {
                    resolve({ success: false, message: 'Server mengirim respons yang tidak dapat dibaca.' });
                    return;
                }

                resolve({
                    success: request.status >= 200 && request.status < 300
                        && result !== null
                        && typeof result === 'object'
                        && result.success === true,
                    message: result !== null && typeof result === 'object' && typeof result.message === 'string'
                        ? result.message
                        : 'Upload gagal.',
                });
            });

            request.addEventListener('error', () => {
                resolve({ success: false, message: 'Koneksi terputus saat mengunggah.' });
            });
            request.addEventListener('timeout', () => {
                resolve({ success: false, message: 'Upload melewati batas waktu.' });
            });
            request.addEventListener('abort', () => {
                resolve({ success: false, message: 'Upload dibatalkan.' });
            });

            request.send(formData);
        });
    }

    function finishBatch(successful, failed) {
        const parts = [];
        if (successful.length) {
            parts.push(`${successful.length} file berhasil diunggah`);
        }
        if (failed.length) {
            parts.push(`${failed.length} file gagal`);
        }

        const failureDetails = failed
            .map((item) => `${item.file.name}: ${item.message}`)
            .join(' · ');
        const message = [parts.join(', '), failureDetails].filter(Boolean).join('. ');
        const type = failed.length === 0 ? 'success' : (successful.length ? 'warning' : 'danger');
        queue.forEach((item) => {
            if (item.previewUrl) {
                URL.revokeObjectURL(item.previewUrl);
                item.previewUrl = null;
            }
        });

        try {
            sessionStorage.setItem('bucket-storage-upload-notice', JSON.stringify({ type, message }));
        } catch {
            renderQueue();
            showNotice(type, message);
            status.textContent = 'Selesai. Muat ulang halaman untuk memperbarui daftar file.';
            return;
        }
        window.location.reload();
    }

    if (uploadButton) {
        uploadButton.addEventListener('click', () => fileInput.click());
    }
    if (chooseFilesButton) {
        chooseFilesButton.addEventListener('click', (event) => {
            event.stopPropagation();
            fileInput.click();
        });
    }
    fileInput.addEventListener('change', () => {
        addFiles(Array.from(fileInput.files || []));
        fileInput.value = '';
    });

    dropArea.addEventListener('click', (event) => {
        if (!event.target.closest('button') && !uploading && dropArea.dataset.bucketId) {
            fileInput.click();
        }
    });
    dropArea.addEventListener('keydown', (event) => {
        if ((event.key === 'Enter' || event.key === ' ') && !uploading && dropArea.dataset.bucketId) {
            event.preventDefault();
            fileInput.click();
        }
    });
    dropArea.addEventListener('dragover', (event) => {
        event.preventDefault();
        if (!uploading) {
            dropArea.classList.add('is-dragover');
        }
    });
    dropArea.addEventListener('dragleave', (event) => {
        if (!dropArea.contains(event.relatedTarget)) {
            dropArea.classList.remove('is-dragover');
        }
    });
    dropArea.addEventListener('drop', (event) => {
        event.preventDefault();
        dropArea.classList.remove('is-dragover');
        if (!uploading && event.dataTransfer) {
            addFiles(Array.from(event.dataTransfer.files));
        }
    });
    document.addEventListener('dragover', (event) => event.preventDefault());
    document.addEventListener('drop', (event) => {
        if (!(event.target instanceof Element) || !event.target.closest('#uploadDropArea')) {
            event.preventDefault();
        }
    });

    if (clearButton) {
        clearButton.addEventListener('click', () => {
            if (!uploading) {
                queue.forEach((item) => {
                    if (item.previewUrl) {
                        URL.revokeObjectURL(item.previewUrl);
                    }
                });
                queue.length = 0;
                status.textContent = '';
                progressTrack.hidden = true;
                renderQueue();
            }
        });
    }

    startButton.addEventListener('click', async () => {
        if (uploading || queue.length === 0 || !dropArea.dataset.bucketId) {
            return;
        }

        uploading = true;
        const successful = [];
        const failed = [];
        progressTrack.hidden = false;
        renderQueue();

        for (let index = 0; index < queue.length; index += 1) {
            queue[index].status = 'Mengunggah...';
            progressBar.style.width = '0%';
            progressBar.setAttribute('aria-valuenow', '0');
            renderQueue();

            const result = await uploadFile(queue[index].file, index, queue.length);
            queue[index].status = result.success ? 'Berhasil' : 'Gagal';
            renderQueue();
            if (result.success) {
                successful.push(queue[index]);
            } else {
                failed.push({ file: queue[index].file, message: result.message });
            }
        }

        uploading = false;
        finishBatch(successful, failed);
    });

    try {
        const savedNotice = sessionStorage.getItem('bucket-storage-upload-notice');
        if (savedNotice) {
            const result = JSON.parse(savedNotice);
            sessionStorage.removeItem('bucket-storage-upload-notice');
            if (result && typeof result.message === 'string') {
                showNotice(['success', 'warning', 'danger'].includes(result.type) ? result.type : 'success', result.message);
            }
        }
    } catch {
        sessionStorage.removeItem('bucket-storage-upload-notice');
    }
})();

(() => {
    const button = document.getElementById('folderUploadButton');
    const input = document.getElementById('folderUploadInput');
    const queue = document.getElementById('folderUploadQueue');
    const list = document.getElementById('folderSelectedFiles');
    const count = document.getElementById('folderUploadCount');
    const status = document.getElementById('folderUploadStatus');
    const clearButton = document.getElementById('clearFolderUpload');
    const startButton = document.getElementById('startFolderUpload');
    const notice = document.getElementById('folderUploadNotice');
    if (!button || !input || !queue || !list || !startButton) {
        return;
    }

    let selected = [];

    function showNotice(type, message) {
        notice.className = `alert upload-notice alert-${type}`;
        notice.textContent = message;
        notice.hidden = false;
    }

    function render() {
        list.replaceChildren();
        selected.forEach((file) => {
            const row = document.createElement('li');
            row.className = 'selected-file-item';
            const details = document.createElement('span');
            details.className = 'selected-file-details';
            const name = document.createElement('strong');
            name.className = 'selected-file-name';
            name.textContent = file.webkitRelativePath || file.name;
            const size = document.createElement('small');
            size.textContent = file.size < 1048576
                ? `${Math.max(1, Math.round(file.size / 1024))} KB`
                : `${(file.size / 1048576).toFixed(1)} MB`;
            details.append(name, size);
            row.append(details);
            list.append(row);
        });
        queue.hidden = selected.length === 0;
        count.textContent = `${selected.length} file`;
        startButton.disabled = selected.length === 0 || selected.some((file) => file.size > 10 * 1024 * 1024);
    }

    button.addEventListener('click', () => input.click());
    input.addEventListener('change', () => {
        selected = Array.from(input.files || []);
        render();
        status.textContent = '';
    });
    clearButton.addEventListener('click', () => {
        selected = [];
        input.value = '';
        status.textContent = '';
        render();
    });

    startButton.addEventListener('click', async () => {
        if (selected.length === 0) {
            return;
        }
        const bucketId = document.querySelector('[data-bucket-id]')?.dataset.bucketId;
        if (!bucketId) {
            showNotice('danger', 'Pilih bucket terlebih dahulu.');
            return;
        }

        startButton.disabled = true;
        button.disabled = true;
        status.textContent = 'Mengunggah folder...';
        const formData = new FormData();
        formData.append('csrf_token', input.dataset.csrfToken || '');
        formData.append('bucket_id', bucketId);
        const folderId = document.querySelector('[data-folder-id]')?.dataset.folderId;
        if (folderId) {
            formData.append('folder_id', folderId);
        }
        selected.forEach((file, index) => {
            formData.append('files[]', file, file.name);
            formData.append('paths[]', file.webkitRelativePath || file.name);
        });

        let result;
        try {
            const response = await fetch('folder_upload.php', {
                method: 'POST',
                body: formData,
            });
            result = await response.json();
        } catch {
            result = { success: false, message: 'Unggah folder gagal diproses.' };
        }

        startButton.disabled = false;
        button.disabled = false;
        if (result && result.success) {
            const summary = `${result.successful || 0} file berhasil · ${result.failed || 0} file gagal`;
            sessionStorage.setItem(
                'bucket-storage-upload-notice',
                JSON.stringify({ type: result.failed ? 'warning' : 'success', message: summary })
            );
            window.location.reload();
            return;
        }
        status.textContent = '';
        showNotice('danger', result && result.message ? result.message : 'Unggah folder gagal.');
    });
})();
