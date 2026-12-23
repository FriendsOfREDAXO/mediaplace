/**
 * Angaben direkt nach dem Hochladen abfragen: Titel, Beschreibung, Copyright … je Dateiart (Einstellung
 * required_fields, siehe RequiredFields.php). Gegenstueck zu upload_alt.js.
 * askMetaFields(filenames) -> Promise, erfuellt sobald der Dialog erledigt ist (sofort, wenn nichts zu tun ist).
 * refreshRequiredHint(panel, filename) aktualisiert den Hinweis "Pflichtangaben fehlen" in der Detailansicht.
 */

var MPCore = window.MPCore;
var t = MPCore.i18n.t;
var escAttr = MPCore.helpers.escAttr;

function rootData(key) {
    var root = document.getElementById('mp-root');
    return (root && root.dataset[key]) || '';
}

function post(body) {
    return fetch(MPCore.api.csrfUrl(rootData('metaUploadUrl')), {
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

export function askMetaFields(filenames) {
    if (rootData('metaUploadActive') !== '1' || !filenames || !filenames.length) return Promise.resolve();
    return post({ action: 'list', filenames: filenames })
        .then(function (data) { return data.items && data.items.length ? showDialog(data) : undefined; })
        // Ein Fehler hier darf den (bereits abgeschlossenen) Upload nicht blockieren.
        .catch(function (err) { console.error('MP upload fields dialog failed:', err); });
}

export function refreshRequiredHint(panel, filename) {
    var hint = panel && panel.querySelector('[data-required-hint]');
    if (!hint || !filename) return;
    post({ action: 'missing', filename: filename }).then(function (data) {
        var labels = (data && data.labels) || [];
        hint.hidden = !labels.length;
        var text = hint.querySelector('[data-required-hint-text]');
        if (text) text.textContent = t('mediaplace_required_missing', { fields: labels.join(', ') });
    }).catch(function () {});
}

function showDialog(data) {
    var required = data.items.some(function (item) { return item.fields.some(function (f) { return f.required; }); });
    return new Promise(function (resolve) {
        var dlg = document.createElement('dialog');
        dlg.className = 'mp-alt-upload mp-meta-upload';
        dlg.setAttribute('aria-labelledby', 'mp-meta-upload-title');
        dlg.innerHTML =
            '<form method="dialog" novalidate>' +
            '<header><h2 id="mp-meta-upload-title">' + t('mediaplace_meta_upload_title') + '</h2>' +
            '<p>' + t(required ? 'mediaplace_meta_upload_hint_required' : 'mediaplace_meta_upload_hint') + '</p></header>' +
            '<ul class="mp-alt-upload-list">' + data.items.map(function (item, i) {
                var thumb = item.thumb
                    ? '<img src="' + escAttr(item.thumb.replace(/&amp;/g, '&')) + '" alt="">'
                    : '<span class="mp-meta-upload-icon" aria-hidden="true"><i class="fa-solid fa-file"></i></span>';
                return '<li data-index="' + i + '">' + thumb + '<div>' +
                    '<strong class="mp-alt-upload-name">' + escAttr(item.filename) + '</strong>' +
                    (item.original && item.original !== item.filename ? '<span class="mp-meta-upload-original">' + escAttr(item.original) + '</span>' : '') +
                    item.fields.map(function (f) {
                        var id = 'mp-meta-up-' + i + '-' + f.name;
                        var attrs = ' id="' + id + '" data-field="' + escAttr(f.name) + '"' + (f.required ? ' data-required aria-required="true"' : '');
                        return '<label for="' + id + '">' + escAttr(f.label) + (f.required ? ' <span class="mp-meta-upload-req">(' + t('mediaplace_meta_upload_required') + ')</span>' : '') + '</label>' +
                            (f.kind === 'textarea' ? '<textarea rows="2"' + attrs + '></textarea>'
                                : f.kind === 'date' ? '<input type="date"' + attrs + '>'
                                : '<input type="text" maxlength="255" autocomplete="off"' + attrs + '>');
                    }).join('') +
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
        var inputs = function (row) { return Array.prototype.slice.call(row.querySelectorAll('[data-field]')); };
        var read = function (row) {
            var values = {};
            inputs(row).forEach(function (el) { values[el.dataset.field] = el.value.trim(); });
            return { filename: data.items[+row.dataset.index].filename, values: values };
        };
        var openRequired = function (row) { return inputs(row).filter(function (el) { return el.hasAttribute('data-required') && !el.value.trim(); }); };
        var complete = function (row) { return !openRequired(row).length && inputs(row).some(function (el) { return el.value.trim(); }); };
        var update = function () {
            var done = 0;
            rows.forEach(function (row) {
                var ok = complete(row);
                row.classList.toggle('is-done', ok);
                if (ok) done++;
            });
            dlg.querySelector('.mp-alt-upload-count').textContent = t('mediaplace_alt_upload_count', { done: done, total: rows.length });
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
            var missing = rows.map(openRequired).filter(function (list) { return list.length; });
            if (missing.length) {
                fail(t('mediaplace_meta_upload_incomplete'));
                missing[0][0].closest('li').scrollIntoView({ block: 'nearest' });
                missing[0][0].focus();
                return;
            }
            saveBtn.disabled = true;
            post({ action: 'save', items: rows.map(read) })
                .then(function (res) {
                    if (res.errors && res.errors.length) throw new Error(t('mediaplace_meta_upload_incomplete'));
                    dlg.dataset.done = '1';
                    finish();
                })
                .catch(function (err) { saveBtn.disabled = false; fail(err.message); });
        });
        update();
        dlg.showModal();
        var first = dlg.querySelector('[data-required]') || dlg.querySelector('[data-field]');
        if (first) first.focus();
    });
}
