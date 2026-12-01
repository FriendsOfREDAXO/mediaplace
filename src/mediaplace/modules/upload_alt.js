/**
 * ALT-Texte direkt nach dem Hochladen abfragen (Einstellung alt_after_upload: off | ask | required).
 * askAltTexts(filenames) -> Promise, erfuellt sobald der Dialog erledigt ist (sofort, wenn nichts zu tun ist).
 * Gespeichert wird ins eigene ALT-Feld oder in med_alt, siehe Api\AltUpload.
 */

var MPCore = window.MPCore;
var t = MPCore.i18n.t;
var escAttr = MPCore.helpers.escAttr;

function rootData(key) {
    var root = document.getElementById('mp-root');
    return (root && root.dataset[key]) || '';
}

function post(body) {
    return fetch(MPCore.api.csrfUrl(rootData('altUploadUrl')), {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(body)
    }).then(function (res) {
        return res.json().then(function (json) {
            if (!res.ok) throw new Error(json.error || String(res.status));
            return json;
        });
    });
}

export function askAltTexts(filenames) {
    var mode = rootData('altAfterUpload');
    if ((mode !== 'ask' && mode !== 'required') || !filenames || !filenames.length) return Promise.resolve();
    return post({ action: 'list', filenames: filenames })
        .then(function (data) { return data.items && data.items.length ? showDialog(data) : undefined; })
        // Ein Fehler hier darf den (bereits abgeschlossenen) Upload nicht blockieren.
        .catch(function (err) { console.error('MP ALT dialog failed:', err); });
}

function showDialog(data) {
    var required = data.mode === 'required';
    var multi = data.clangs.length > 1;
    return new Promise(function (resolve) {
        var dlg = document.createElement('dialog');
        dlg.className = 'mp-alt-upload';
        dlg.setAttribute('aria-labelledby', 'mp-alt-upload-title');
        dlg.innerHTML =
            '<form method="dialog" novalidate>' +
            '<header><h2 id="mp-alt-upload-title">' + t('mediaplace_alt_upload_title') + '</h2>' +
            '<p>' + t(required ? 'mediaplace_alt_upload_hint_required' : 'mediaplace_alt_upload_hint') + '</p></header>' +
            '<ul class="mp-alt-upload-list">' + data.items.map(function (item, i) {
                return '<li data-index="' + i + '"><img src="' + escAttr(item.thumb.replace(/&amp;/g, '&')) + '" alt=""><div>' +
                    '<strong class="mp-alt-upload-name">' + escAttr(item.filename) + '</strong>' +
                    data.clangs.map(function (c) {
                        var id = 'mp-alt-up-' + i + '-' + c.id;
                        return '<label for="' + id + '">' + t('mediaplace_alt_upload_label') + (multi ? ' (' + escAttr(c.name) + ')' : '') + '</label>' +
                            '<textarea id="' + id + '" data-clang="' + c.id + '" rows="2" maxlength="500">' + escAttr((item.texts && item.texts[c.id]) || '') + '</textarea>';
                    }).join('') +
                    (data.decorative ? '<label class="mp-alt-upload-deco"><input type="checkbox" data-decorative> ' + t('mediaplace_alt_decorative_short') + '</label>' : '') +
                    '</div></li>';
            }).join('') + '</ul>' +
            '<p class="mp-alt-upload-error" role="alert" hidden></p>' +
            '<footer><span class="mp-alt-upload-count" aria-live="polite"></span>' +
            (required ? '' : '<button type="button" class="btn btn-default" data-later>' + t('mediaplace_alt_upload_later') + '</button>') +
            '<button type="submit" class="btn btn-primary" data-save>' + t('mediaplace_save') + '</button></footer></form>';
        document.body.appendChild(dlg);

        var rows = Array.prototype.slice.call(dlg.querySelectorAll('li'));
        var saveBtn = dlg.querySelector('[data-save]');
        var errorEl = dlg.querySelector('.mp-alt-upload-error');
        var read = function (row) {
            var deco = row.querySelector('[data-decorative]');
            var texts = {};
            row.querySelectorAll('textarea').forEach(function (el) { texts[el.dataset.clang] = el.value.trim(); });
            return { filename: data.items[+row.dataset.index].filename, texts: texts, decorative: !!(deco && deco.checked) };
        };
        var complete = function (v) {
            return v.decorative || Object.keys(v.texts).every(function (k) { return v.texts[k] !== ''; });
        };
        var update = function () {
            var done = 0;
            rows.forEach(function (row) {
                var v = read(row);
                var ok = complete(v);
                row.classList.toggle('is-done', ok);
                row.querySelectorAll('textarea').forEach(function (el) { el.disabled = v.decorative; });
                if (ok) done++;
            });
            dlg.querySelector('.mp-alt-upload-count').textContent = t('mediaplace_alt_upload_count', { done: done, total: rows.length });
            return done;
        };
        var finish = function () { dlg.close(); dlg.remove(); resolve(); };
        var fail = function (msg) { errorEl.textContent = msg; errorEl.hidden = false; };

        // Tasten/Klicks nicht an die Overlay-Shortcuts (Loeschen, Escape, Einfuegen …) weiterreichen
        ['keydown', 'keyup', 'paste', 'click'].forEach(function (type) { dlg.addEventListener(type, function (e) { e.stopPropagation(); }); });
        dlg.addEventListener('input', update);
        dlg.addEventListener('cancel', function (e) { e.preventDefault(); if (!required) finish(); });
        dlg.addEventListener('close', function () { if (dlg.isConnected && required && !dlg.dataset.done) dlg.showModal(); });
        var later = dlg.querySelector('[data-later]');
        if (later) later.addEventListener('click', finish);
        dlg.querySelector('form').addEventListener('submit', function (e) {
            e.preventDefault();
            errorEl.hidden = true;
            var values = rows.map(read);
            if (required) {
                var open = rows.filter(function (row) { return !complete(read(row)); });
                if (open.length) {
                    fail(t('mediaplace_alt_upload_incomplete'));
                    var el = open[0].querySelector('textarea');
                    open[0].scrollIntoView({ block: 'nearest' });
                    var empty = Array.prototype.slice.call(open[0].querySelectorAll('textarea')).filter(function (x) { return !x.value.trim(); })[0] || el;
                    empty.focus();
                    return;
                }
            }
            saveBtn.disabled = true;
            post({ action: 'save', items: values.filter(function (v) { return v.decorative || Object.keys(v.texts).some(function (k) { return v.texts[k] !== ''; }); }) })
                .then(function (res) {
                    if (res.errors && res.errors.length) throw new Error(t('mediaplace_alt_upload_incomplete'));
                    dlg.dataset.done = '1';
                    finish();
                })
                .catch(function (err) { saveBtn.disabled = false; fail(err.message); });
        });
        update();
        dlg.showModal();
        var first = dlg.querySelector('textarea');
        if (first) first.focus();
    });
}
