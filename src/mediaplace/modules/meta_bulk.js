/**
 * Massenbearbeitung von Metadaten (med_*-Felder) fuer eine Auswahl im Grid
 * oder alle Dateien einer Kategorie. Server: Api\MetaBulk + lib/MetaBulk.php.
 *
 * Ablauf: Felder waehlen (je Feld ein Modus: nur leere fuellen, ueberschreiben,
 * anhaengen, leeren) -> Vorschau (wie viele Dateien aendern sich, wie viele
 * werden uebersprungen) -> Anwenden in Abschnitten -> Rueckgaengig moeglich.
 *
 * ctx-Vertrag (initMetaBulk):
 *   loadFiles(catId, reset)  Grid neu laden
 *   getCurrentCat()          aktuelle Kategorie
 */

var ctx = null;

var MPCore = window.MPCore;
var t = MPCore.i18n.t;
var tText = MPCore.i18n.tText;
var escAttr = MPCore.helpers.escAttr;
var qs = MPCore.helpers.qs;
var qsa = MPCore.helpers.qsa;

var CHUNK = 100;
var fieldsCache = null;

export function initMetaBulk(theCtx) {
    ctx = theCtx;
}

/** Massenbearbeitung verfuegbar (Recht + metainfo), siehe boot.php data-meta-bulk-url */
export function metaBulkAvailable() {
    return '' !== endpoint();
}

function endpoint() {
    var root = document.getElementById('mp-root');
    return (root && root.dataset.metaBulkUrl) || '';
}

function getJson(action) {
    var url = endpoint();
    return fetch(url + (url.indexOf('?') === -1 ? '?' : '&') + 'action=' + encodeURIComponent(action), {
        credentials: 'same-origin',
        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
    }).then(parse);
}

function post(body) {
    return fetch(MPCore.api.csrfUrl(endpoint()), {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        body: JSON.stringify(body)
    }).then(parse);
}

function parse(r) {
    return r.json().catch(function () { return {}; }).then(function (json) {
        if (!r.ok || json.error) {
            throw new Error((json && json.error) ? json.error : ('HTTP ' + r.status));
        }
        return json;
    });
}

function loadFields() {
    if (fieldsCache) return Promise.resolve(fieldsCache);
    return getJson('fields').then(function (data) {
        fieldsCache = data.fields || [];
        return fieldsCache;
    });
}

/**
 * Dialog oeffnen.
 * scope: { files: [...] } oder { category_id: n }, label: Text fuer den Kopf
 */
export function openMetaBulk(scope, label) {
    var overlay = document.createElement('div');
    overlay.className = 'mp-cat-move-modal-overlay';
    overlay.innerHTML =
        '<div class="mp-cat-move-modal mp-meta-bulk-modal" role="dialog" aria-modal="true" aria-labelledby="mp-meta-bulk-title">' +
        '<h5 class="mp-cat-move-modal-title" id="mp-meta-bulk-title"><i class="fa-solid fa-pen-to-square"></i> ' + t('mediaplace_meta_bulk_title') + '</h5>' +
        '<p class="mp-cat-move-modal-info">' + label + '</p>' +
        '<div class="mp-meta-bulk-body"><p class="mp-meta-bulk-loading"><i class="fa-solid fa-spinner fa-spin"></i></p></div>' +
        '<div class="mp-meta-bulk-result" aria-live="polite"></div>' +
        '<p class="mp-cat-move-modal-error" style="display:none"></p>' +
        '<div class="mp-cat-move-modal-actions">' +
        '<button type="button" class="btn btn-default btn-sm mp-meta-bulk-history">' + t('mediaplace_meta_bulk_history') + '</button>' +
        '<span class="mp-meta-bulk-spacer"></span>' +
        '<button type="button" class="btn btn-default btn-sm mp-meta-bulk-preview" disabled>' + t('mediaplace_meta_bulk_preview') + '</button>' +
        '<button type="button" class="btn btn-primary btn-sm mp-cat-move-modal-ok mp-meta-bulk-apply" disabled>' + t('mediaplace_meta_bulk_apply') + '</button>' +
        '<button type="button" class="btn btn-default btn-sm mp-cat-move-modal-cancel mp-meta-bulk-close">' + t('mediaplace_close') + '</button>' +
        '</div>' +
        '</div>';
    document.body.appendChild(overlay);

    var body = qs('.mp-meta-bulk-body', overlay);
    var result = qs('.mp-meta-bulk-result', overlay);
    var errorEl = qs('.mp-cat-move-modal-error', overlay);
    var previewBtn = qs('.mp-meta-bulk-preview', overlay);
    var applyBtn = qs('.mp-meta-bulk-apply', overlay);
    var closeBtn = qs('.mp-meta-bulk-close', overlay);
    var historyBtn = qs('.mp-meta-bulk-history', overlay);
    var running = false;
    var changed = false;

    function close() {
        if (running) return;
        document.removeEventListener('keydown', onKeydown);
        if (overlay.parentNode) overlay.parentNode.removeChild(overlay);
        if (changed && ctx) ctx.loadFiles(ctx.getCurrentCat(), true);
    }
    function onKeydown(e) {
        if ('Escape' === e.key) close();
    }
    document.addEventListener('keydown', onKeydown);
    closeBtn.addEventListener('click', close);
    overlay.addEventListener('click', function (e) { if (e.target === overlay) close(); });

    function showError(msg) {
        errorEl.textContent = msg;
        errorEl.style.display = msg ? '' : 'none';
    }

    loadFields().then(function (fields) {
        if (!fields.length) {
            body.innerHTML = '<p class="mp-meta-bulk-empty">' + t('mediaplace_meta_bulk_no_fields') + '</p>';
            return;
        }
        body.innerHTML = '<table class="mp-meta-bulk-table"><thead><tr><th>' + t('mediaplace_meta_bulk_field') + '</th><th>' + t('mediaplace_meta_bulk_mode') + '</th><th>' + t('mediaplace_meta_bulk_value') + '</th></tr></thead><tbody>' +
            fields.map(fieldRow).join('') + '</tbody></table>' +
            '<p class="mp-meta-bulk-hint">' + t('mediaplace_meta_bulk_hint') + '</p>';
        qsa('.mp-meta-bulk-row', body).forEach(syncRow);
        previewBtn.disabled = false;
    }).catch(function (err) {
        body.innerHTML = '';
        showError(err.message);
    });

    // Jede Aenderung macht eine vorhandene Vorschau ungueltig
    body.addEventListener('change', function (e) {
        var row = e.target.closest('.mp-meta-bulk-row');
        if (row) syncRow(row);
        invalidate();
    });
    body.addEventListener('input', invalidate);

    function invalidate() {
        applyBtn.disabled = true;
        if (!running) result.innerHTML = '';
    }

    function collect() {
        var changes = [];
        qsa('.mp-meta-bulk-row', body).forEach(function (row) {
            var mode = qs('.mp-meta-bulk-mode', row).value;
            if ('keep' === mode) return;
            var kind = row.getAttribute('data-kind');
            var value;
            if ('multi' === kind) {
                value = qsa('input[type=checkbox]:checked', row).map(function (cb) { return cb.value; });
            } else if ('flag' === kind) {
                value = qs('.mp-meta-bulk-input', row).checked ? '1' : '';
            } else {
                value = qs('.mp-meta-bulk-input', row).value;
            }
            changes.push({ field: row.getAttribute('data-field'), mode: mode, value: value });
        });
        return changes;
    }

    previewBtn.addEventListener('click', function () {
        var changes = collect();
        showError('');
        if (!changes.length) {
            showError(tText('mediaplace_meta_bulk_nothing'));
            return;
        }
        previewBtn.disabled = true;
        result.innerHTML = '<p><i class="fa-solid fa-spinner fa-spin"></i></p>';
        post({ action: 'preview', scope: scope, changes: changes })
            .then(function (p) {
                result.innerHTML = renderPreview(p);
                applyBtn.disabled = 0 === p.files_changed;
                applyBtn._changes = changes;
                applyBtn._total = p.total;
            })
            .catch(function (err) {
                result.innerHTML = '';
                showError(err.message);
            })
            .then(function () { previewBtn.disabled = false; });
    });

    applyBtn.addEventListener('click', function () {
        var changes = applyBtn._changes;
        if (!changes) return;
        running = true;
        changed = true;
        applyBtn.disabled = previewBtn.disabled = closeBtn.disabled = historyBtn.disabled = true;
        qsa('input, select, textarea', body).forEach(function (el) { el.disabled = true; });
        var total = applyBtn._total || 0;
        var done = 0;
        var changedCount = 0;
        var errors = [];
        result.innerHTML = progressHtml();

        function step(run, offset) {
            post({ action: 'apply', scope: scope, changes: changes, run: run, offset: offset, limit: CHUNK })
                .then(function (r) {
                    done += r.processed;
                    changedCount += r.changed;
                    errors = errors.concat(r.errors || []);
                    total = r.total;
                    setProgress(Math.min(done, total), total);
                    if (r.processed > 0 && r.next_offset < r.total) {
                        step(r.run, r.next_offset);
                    } else {
                        finish(r.run);
                    }
                })
                .catch(function (err) {
                    running = false;
                    closeBtn.disabled = false;
                    showError(err.message);
                });
        }

        function finish(run) {
            running = false;
            closeBtn.disabled = historyBtn.disabled = false;
            result.innerHTML = '<p class="mp-meta-bulk-done"><i class="fa-solid fa-circle-check"></i> ' + t('mediaplace_meta_bulk_done', { count: changedCount }) + '</p>' +
                errorList(errors) +
                (changedCount > 0 ? '<button type="button" class="btn btn-default btn-sm mp-meta-bulk-undo" data-run="' + escAttr(run) + '"><i class="fa-solid fa-rotate-left"></i> ' + t('mediaplace_meta_bulk_undo') + '</button>' : '');
        }

        step('', 0);
    });

    function progressHtml() {
        return '<p class="mp-meta-bulk-progress-text">' + t('mediaplace_bulk_progress', { processed: 0, total: applyBtn._total || 0 }) + '</p>' +
            '<div class="mp-bulk-progress-track"><div class="mp-bulk-progress-fill" style="width:0%"></div></div>';
    }

    function setProgress(processed, total) {
        var text = qs('.mp-meta-bulk-progress-text', result);
        var fill = qs('.mp-bulk-progress-fill', result);
        if (text) text.innerHTML = t('mediaplace_bulk_progress', { processed: processed, total: total });
        if (fill) fill.style.width = (total > 0 ? Math.round(processed / total * 100) : 100) + '%';
    }

    // Rueckgaengig: direkt nach dem Lauf oder aus der Liste der letzten Laeufe
    result.addEventListener('click', function (e) {
        var btn = e.target.closest('.mp-meta-bulk-undo');
        if (!btn || running) return;
        var run = btn.getAttribute('data-run');
        running = true;
        changed = true;
        closeBtn.disabled = historyBtn.disabled = true;
        var restored = 0;
        var conflicts = 0;
        result.innerHTML = progressHtml();

        function step(offset) {
            post({ action: 'undo', run: run, offset: offset, limit: CHUNK })
                .then(function (r) {
                    restored += r.restored;
                    conflicts += r.conflicts;
                    setProgress(Math.min(r.next_offset, r.total), r.total);
                    if (r.next_offset < r.total) {
                        step(r.next_offset);
                        return;
                    }
                    running = false;
                    closeBtn.disabled = historyBtn.disabled = false;
                    result.innerHTML = '<p class="mp-meta-bulk-done"><i class="fa-solid fa-rotate-left"></i> ' + t('mediaplace_meta_bulk_undone', { count: restored }) + '</p>' +
                        (conflicts > 0 ? '<p class="mp-meta-bulk-warning">' + t('mediaplace_meta_bulk_undo_conflicts', { count: conflicts }) + '</p>' : '');
                })
                .catch(function (err) {
                    running = false;
                    closeBtn.disabled = historyBtn.disabled = false;
                    showError(err.message);
                });
        }
        step(0);
    });

    historyBtn.addEventListener('click', function () {
        showError('');
        result.innerHTML = '<p><i class="fa-solid fa-spinner fa-spin"></i></p>';
        getJson('runs').then(function (data) {
            var runs = data.runs || [];
            if (!runs.length) {
                result.innerHTML = '<p class="mp-meta-bulk-empty">' + t('mediaplace_meta_bulk_history_empty') + '</p>';
                return;
            }
            result.innerHTML = '<table class="mp-meta-bulk-runs"><tbody>' + runs.map(function (r) {
                var when = new Date(r.created);
                var scopeText = r.scope.files !== undefined ? t('mediaplace_meta_bulk_scope_files_short', { count: r.scope.files }) : t('mediaplace_meta_bulk_scope_category_short', { id: r.scope.category_id });
                return '<tr><td>' + escAttr(when.toLocaleString(document.documentElement.lang || undefined, { dateStyle: 'medium', timeStyle: 'short' })) + '<br><small>' + escAttr(r.user) + '</small></td>' +
                    '<td>' + escAttr(r.fields.join(', ')) + '<br><small>' + scopeText + ' · ' + t('mediaplace_meta_bulk_changed_files', { count: r.count }) + '</small></td>' +
                    '<td class="mp-meta-bulk-runs-action">' + (r.undone
                        ? '<span class="mp-meta-bulk-muted">' + t('mediaplace_meta_bulk_is_undone') + '</span>'
                        : (r.count > 0 ? '<button type="button" class="btn btn-default btn-xs mp-meta-bulk-undo" data-run="' + escAttr(r.id) + '"><i class="fa-solid fa-rotate-left"></i> ' + t('mediaplace_meta_bulk_undo') + '</button>' : '')) +
                    '</td></tr>';
            }).join('') + '</tbody></table>';
        }).catch(function (err) {
            result.innerHTML = '';
            showError(err.message);
        });
    });
}

function fieldRow(f) {
    var text = 'text' === f.kind || 'textarea' === f.kind;
    var modes = ['keep', 'fill_empty', 'overwrite'].concat(text ? ['append'] : []).concat(['clear']);
    var input;
    if ('textarea' === f.kind) {
        input = '<textarea class="form-control input-sm mp-meta-bulk-input" rows="2"></textarea>';
    } else if ('text' === f.kind) {
        input = '<input type="text" class="form-control input-sm mp-meta-bulk-input">';
    } else if ('single' === f.kind) {
        input = '<select class="form-control input-sm mp-meta-bulk-input">' + f.options.map(function (o) {
            return '<option value="' + escAttr(o.value) + '">' + escAttr(o.label) + '</option>';
        }).join('') + '</select>';
    } else if ('flag' === f.kind) {
        input = '<label class="mp-meta-bulk-check"><input type="checkbox" class="mp-meta-bulk-input" value="1" checked> ' + t('mediaplace_meta_bulk_yes') + '</label>';
    } else {
        input = f.options.map(function (o) {
            return '<label class="mp-meta-bulk-check"><input type="checkbox" value="' + escAttr(o.value) + '"> ' + escAttr(o.label) + '</label>';
        }).join('');
    }
    var id = 'mp-meta-bulk-' + f.name;
    return '<tr class="mp-meta-bulk-row" data-field="' + escAttr(f.name) + '" data-kind="' + escAttr(f.kind) + '">' +
        '<td><label for="' + escAttr(id) + '">' + escAttr(f.label) + '</label>' + (f.restrictions && f.restrictions.length ? '<br><small class="mp-meta-bulk-muted">' + t('mediaplace_meta_bulk_restricted') + '</small>' : '') + '</td>' +
        '<td><select id="' + escAttr(id) + '" class="form-control input-sm mp-meta-bulk-mode">' + modes.map(function (m) {
            return '<option value="' + m + '">' + t('mediaplace_meta_bulk_mode_' + m) + '</option>';
        }).join('') + '</select></td>' +
        '<td class="mp-meta-bulk-value">' + input + '</td></tr>';
}

/** Werteingabe nur zeigen, wenn der Modus einen Wert braucht */
function syncRow(row) {
    var mode = qs('.mp-meta-bulk-mode', row).value;
    var cell = qs('.mp-meta-bulk-value', row);
    cell.style.visibility = ('keep' === mode || 'clear' === mode) ? 'hidden' : '';
    row.classList.toggle('mp-meta-bulk-row-active', 'keep' !== mode);
}

function renderPreview(p) {
    var html = '<p class="mp-meta-bulk-summary">' + t('mediaplace_meta_bulk_summary', { changed: p.files_changed, total: p.total }) + '</p>' +
        '<table class="mp-meta-bulk-preview-table"><thead><tr><th>' + t('mediaplace_meta_bulk_field') + '</th><th>' + t('mediaplace_meta_bulk_col_change') + '</th><th>' + t('mediaplace_meta_bulk_col_skip') + '</th></tr></thead><tbody>' +
        p.fields.map(function (f) {
            return '<tr><td>' + escAttr(f.label) + '</td><td>' + f.change + '</td><td>' + f.skip + (f.not_applicable ? ' <small class="mp-meta-bulk-muted">(+' + f.not_applicable + ' ' + t('mediaplace_meta_bulk_not_applicable') + ')</small>' : '') + '</td></tr>';
        }).join('') + '</tbody></table>';
    if (p.denied > 0) {
        html += '<p class="mp-meta-bulk-warning">' + t('mediaplace_meta_bulk_denied', { count: p.denied }) + '</p>';
    }
    if (0 === p.files_changed) {
        html += '<p class="mp-meta-bulk-muted">' + t('mediaplace_meta_bulk_no_change') + '</p>';
    }
    return html;
}

function errorList(errors) {
    if (!errors.length) return '';
    return '<div class="mp-bulk-progress-errors">' + errors.slice(0, 20).map(function (err) {
        return '<div class="mp-bulk-progress-error-item"><i class="fa-solid fa-triangle-exclamation"></i><div class="mp-bulk-progress-error-text">' + err.message + '</div></div>';
    }).join('') + '</div>';
}
