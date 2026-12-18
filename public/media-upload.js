'use strict';

for (const form of document.querySelectorAll('form[data-media-chunk]')) {
    const input = form.elements.namedItem('media_file');
    const product = form.elements.namedItem('product_id');
    const button = form.querySelector('button[type="submit"]');
    const progress = form.querySelector('[data-media-progress]');
    const status = form.querySelector('[data-media-status]');
    const chunkSize = Number(form.dataset.mediaChunk);
    const maxSize = Number(form.dataset.mediaLimit);
    const normalLimit = Number(form.elements.namedItem('MAX_FILE_SIZE').value);
    const en = document.documentElement.lang === 'en';
    const label = button.textContent;
    let busy = false;
    let upload;

    function validate() {
        const file = input.files[0];
        if (!file) return true;
        const ext = '.' + file.name.split('.').pop().toLowerCase();
        const limit = ['.mp4', '.mov', '.webm', '.zip'].includes(ext) ? maxSize : normalLimit;
        if (!input.accept.split(',').includes(ext)) {
            status.textContent = en ? 'Choose one of the supported file types.' : '请选择上方列出的文件格式。';
        } else if (!file.size || file.size > limit) {
            const mb = limit / 1048576;
            status.textContent = en ? 'Choose a nonempty file up to ' + mb + ' MB.' : '文件须大于 0 且不超过 ' + mb + ' MB。';
        } else {
            return true;
        }
        button.disabled = true;
        return false;
    }

    form.addEventListener('change', () => {
        upload = null;
        status.textContent = '';
        progress.hidden = true;
        button.textContent = label;
        validate();
    });

    async function send(part) {
        for (let attempt = 0; attempt < 3; attempt++) {
            if (attempt) {
                status.textContent = en ? 'Retrying this part…' : '正在重试当前分片…';
                await new Promise(resolve => setTimeout(resolve, 1000 * attempt));
            }
            const controller = new AbortController();
            const timeout = setTimeout(() => controller.abort(), 120000);
            let response, result;
            try {
                response = await fetch(form.action, {
                    method: 'POST', body: part, signal: controller.signal, credentials: 'same-origin'
                });
                if (response.headers.get('content-type')?.includes('application/json')) {
                    result = await response.json();
                }
            } catch {
                continue;
            } finally {
                clearTimeout(timeout);
            }
            if (response.ok && result) return result;
            if (response.status >= 500 || [408, 429].includes(response.status)) continue;
            if ([401, 403].includes(response.status)) {
                throw new Error(en ? 'Please sign in again and restart the upload.' : '请重新登录后再上传。');
            }
            throw new Error(result?.error || (en ? 'Upload failed. Select the file again.' : '上传失败，请重新选择文件。'));
        }
        throw new Error(en ? 'Transfer interrupted. Click Resume to retry.' : '传输中断，请点击「继续上传」重试。');
    }

    form.addEventListener('submit', async event => {
        const file = input.files[0];
        if (busy || !file || !product.value || !validate()) {
            event.preventDefault();
            return;
        }
        if (file.size <= chunkSize) return;
        event.preventDefault();
        busy = true;
        input.disabled = product.disabled = button.disabled = true;
        button.textContent = en ? 'Uploading…' : '上传中…';
        progress.hidden = false;
        progress.max = file.size;
        try {
            if (!upload) {
                const bytes = crypto.getRandomValues(new Uint8Array(16));
                upload = {id: Array.from(bytes, n => n.toString(16).padStart(2, '0')).join(''), offset: 0};
            }
            while (upload.offset < file.size) {
                const start = upload.offset;
                const end = Math.min(start + chunkSize, file.size);
                progress.value = start;
                const pct = Math.floor(start / file.size * 100) + '%';
                status.textContent = pct + (en ? ' · Keep this page open.' : ' · 请保持此页面打开。');
                const part = new FormData();
                part.set('csrf', form.elements.namedItem('csrf').value);
                part.set('video_action', 'chunk');
                part.set('product_id', product.value);
                part.set('upload_id', upload.id);
                part.set('offset', String(start));
                part.set('file_size', String(file.size));
                part.set('media_file', file.slice(start, end), file.name);
                const result = await send(part);
                if (result.next !== end || (end === file.size && !result.redirect?.startsWith('?p='))) {
                    throw new Error(en ? 'Unexpected upload response. Try again.' : '上传确认失败，请重试。');
                }
                progress.value = upload.offset = end;
                if (end === file.size) {
                    status.textContent = en ? 'Uploaded.' : '文件已上传。';
                    location.assign(result.redirect);
                }
            }
        } catch (error) {
            busy = false;
            input.disabled = product.disabled = button.disabled = false;
            button.textContent = en ? 'Resume' : '继续上传';
            status.textContent = error.message;
        }
    });
}
