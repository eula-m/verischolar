/* Prepares document pictures in the browser, then exports or sends the applicant record. */
(function () {
    'use strict';

    var PDFJS = 'https://cdn.jsdelivr.net/npm/pdfjs-dist@4.10.38/';
    var box = document.getElementById('record-tools');
    if (!box) { return; }
    var prepareUrl = box.dataset.prepareUrl;
    var csrf = document.querySelector('meta[name="csrf-token"]').content;
    var busy = false;

    function say(el, text, kind) {
        el.textContent = text;
        el.className = 'alert py-2 small alert-' + (kind || 'info') + (text ? '' : ' d-none');
    }

    async function getJson(url, options) {
        var res = await fetch(url, Object.assign({ credentials: 'same-origin' }, options || {}));
        var type = res.headers.get('Content-Type') || '';
        if (!res.ok || type.indexOf('application/json') !== 0) {
            throw new Error('The server did not respond properly. Refresh the page and log in again.');
        }
        return res.json();
    }

    function canvas(w, h) {
        var c = document.createElement('canvas');
        c.width = Math.max(1, Math.round(w));
        c.height = Math.max(1, Math.round(h));
        var ctx = c.getContext('2d');
        ctx.fillStyle = '#fff';
        ctx.fillRect(0, 0, c.width, c.height);
        return c;
    }

    async function upload(file, page, rendered, total, c) {
        var blob = await new Promise(function (ok) { c.toBlob(ok, 'image/jpeg', 0.72); });
        var body = new FormData();
        body.append('file', file.id);
        body.append('page', page);
        body.append('rendered', rendered);
        body.append('total', total);
        body.append('image', blob, 'page.jpg');
        await getJson(prepareUrl, { method: 'POST', body: body, headers: { 'X-CSRF-Token': csrf } });
    }

    async function renderImage(file, data) {
        var bmp = await createImageBitmap(new Blob([data]));
        var scale = Math.min(1, 1100 / bmp.width, 1500 / bmp.height);
        var c = canvas(bmp.width * scale, bmp.height * scale);
        c.getContext('2d').drawImage(bmp, 0, 0, c.width, c.height);
        await upload(file, 1, 1, 1, c);
    }

    async function renderPdf(file, data, maxPages) {
        var pdfjs = await import(PDFJS + 'build/pdf.min.mjs');
        pdfjs.GlobalWorkerOptions.workerSrc = PDFJS + 'build/pdf.worker.min.mjs';
        var task = pdfjs.getDocument({
            data: data,
            isEvalSupported: false,   // uploaded files are untrusted
            cMapUrl: PDFJS + 'cmaps/',
            cMapPacked: true,
            standardFontDataUrl: PDFJS + 'standard_fonts/'
        });
        try {
            var pdf = await task.promise;
            var rendered = Math.min(pdf.numPages, maxPages);
            for (var n = 1; n <= rendered; n++) {
                var page = await pdf.getPage(n);
                var base = page.getViewport({ scale: 1 });
                var vp = page.getViewport({ scale: Math.min(1000 / base.width, 1500 / base.height) });
                var c = canvas(vp.width, vp.height);
                await page.render({ canvasContext: c.getContext('2d'), viewport: vp, intent: 'print' }).promise;
                await upload(file, n, rendered, pdf.numPages, c);
            }
        } finally {
            await task.destroy();
        }
    }

    /* Returns the labels of the files that could not be prepared. */
    async function prepare(statusEl) {
        say(statusEl, 'Checking documents…');
        var list = await getJson(prepareUrl);
        var failed = [];
        for (var i = 0; i < list.files.length; i++) {
            var f = list.files[i];
            say(statusEl, 'Preparing document ' + (i + 1) + ' of ' + list.files.length + '… Please keep this page open.');
            try {
                var res = await fetch(prepareUrl.split('?')[0] + '?file=' + f.id, { credentials: 'same-origin' });
                if (!res.ok) { throw new Error('download failed'); }
                var data = await res.arrayBuffer();
                if (f.pdf) { await renderPdf(f, data, list.maxPages); } else { await renderImage(f, data); }
            } catch (err) {
                console.error(f.label, err);
                failed.push(f.label);
            }
        }
        return failed;
    }

    var exportBtn = document.getElementById('btn-export-record');
    var exportStatus = document.getElementById('export-status');
    exportBtn.addEventListener('click', async function () {
        if (busy) { return; }
        if (!window.confirm('Are you sure you want to download this applicant record to your device?')) { return; }
        busy = true;
        exportBtn.disabled = true;
        try {
            var failed = await prepare(exportStatus);
            if (failed.length) {
                say(exportStatus, 'Some document previews could not be prepared: ' + failed.join(', ') + '. The workbook will still be exported; those entries will be marked as unavailable.', 'warning');
            } else {
                say(exportStatus, 'All document previews are ready. Downloading the workbook…', 'success');
            }
            window.location.href = exportBtn.dataset.url;
        } catch (err) {
            say(exportStatus, err.message, 'danger');
            busy = false;
            exportBtn.disabled = false;
        }
    });

    var form = document.getElementById('provider-form');
    var sendBtn = document.getElementById('provider-send');
    var sendStatus = document.getElementById('send-status');
    var providerModalEl = document.getElementById('providerModal');
    var fieldsBox = document.getElementById('provider-fields');
    var confirmBox = document.getElementById('confirm-panel');
    var footer = document.getElementById('provider-footer');
    var confirmed = false;

    function showConfirm(on) {
        confirmBox.classList.toggle('d-none', !on);
        fieldsBox.classList.toggle('d-none', on);
        footer.classList.toggle('d-none', on);
    }

    // Step 1: "Send" only opens the confirmation step
    form.addEventListener('submit', function (ev) {
        ev.preventDefault();
        if (busy) { return; }
        if (!confirmed) {
            if (!form.reportValidity()) { return; }
            var n = parseInt(form.dataset.count, 10) || 0;
            var held = form.dataset.held || '';
            document.getElementById('confirm-text').textContent =
                'Submit ' + n + ' application' + (n === 1 ? '' : 's') + ' for "' + form.dataset.title +
                '" to ' + form.elements.email.value.trim() + '?' +
                (held ? '\n\nAre you sure the following student(s) will NOT be included because their requirements need correction? ' + held : '');
            showConfirm(true);
        }
    });

    document.getElementById('confirm-cancel').addEventListener('click', function () {
        if (!busy) { showConfirm(false); }
    });

    // Step 2: confirmed -> prepare the pictures, then post the form once
    document.getElementById('confirm-ok').addEventListener('click', function () {
        if (busy) { return; }
        confirmed = true;
        this.disabled = true;
        document.getElementById('confirm-cancel').disabled = true;
        send();
    });

    // A closed dialog always starts again from the form
    providerModalEl.addEventListener('hidden.bs.modal', function () { if (!busy) { showConfirm(false); } });

    async function send() {
        if (busy) { return; }
        busy = true;
        sendBtn.disabled = true;
        providerModalEl.querySelectorAll('.btn-close').forEach(function (b) { b.disabled = true; b.title = 'This window cannot be closed until the provider email has been sent.'; });
        try {
            say(sendStatus, 'Sending the email… This can take a few minutes. Please do not close this page.');
            HTMLFormElement.prototype.submit.call(form);   // the page reloads with a success or error message
        } catch (err) {
            say(sendStatus, err.message, 'danger');
            busy = false;
            confirmed = false;
            sendBtn.disabled = false;
            document.getElementById('confirm-ok').disabled = false;
            document.getElementById('confirm-cancel').disabled = false;
            providerModalEl.querySelectorAll('.btn-close').forEach(function (b) { b.disabled = false; b.title = ''; });
        }
    }
})();
