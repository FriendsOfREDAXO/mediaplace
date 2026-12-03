/*
 * Schilder anderer AddOns an Dateien und Kategorien (MEDIAPLACE_FILE_BADGES / MEDIAPLACE_CATEGORY_BADGES).
 * Unabhängig davon, woher die Kartendaten stammen: Ein MutationObserver sammelt neu gezeichnete Karten, Listenzeilen
 * und Kategorien, fragt einmal gebündelt nach und hängt die Schilder an. Ohne badges-URL (niemand liefert) passiert nichts.
 */
var url = '';
var fileCache = {};      // filename -> badges (auch leere Liste, damit nicht erneut gefragt wird)
var categoryCache = {};  // id -> badges
var timer = null;

function esc(s) {
    return String(s).replace(/[&<>"']/g, function (c) {
        return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
}

function badgeHtml(badges, compact) {
    return badges.map(function (b) {
        return '<span class="mp-ext-badge mp-ext-badge--' + esc(b.tone) + '" title="' + esc(b.label) + '">' +
            '<i class="' + esc(b.icon) + '" aria-hidden="true"></i>' +
            (compact ? '<span class="mp-visually-hidden">' + esc(b.label) + '</span>' : ' <span>' + esc(b.label) + '</span>') +
            '</span>';
    }).join('');
}

function applyFile(el, badges) {
    el.setAttribute('data-mp-badged', '1');
    var old = el.querySelector('.mp-ext-badges');
    if (old) old.remove();
    if (!badges || !badges.length) return;
    var holder = document.createElement('span');
    holder.className = 'mp-ext-badges';
    holder.innerHTML = badgeHtml(badges, true);
    var target = el.classList.contains('mp-list-row') ? (el.querySelector('.mp-list-name-wrap') || el) : el;
    target.appendChild(holder);
}

function applyCategory(node, badges) {
    node.setAttribute('data-mp-badged', '1');
    var link = node.querySelector(':scope > .mp-cat-row > .mp-cat') || node;
    var old = link.querySelector('.mp-ext-badges');
    if (old) old.remove();
    if (!badges || !badges.length) return;
    var holder = document.createElement('span');
    holder.className = 'mp-ext-badges mp-ext-badges--cat';
    holder.innerHTML = badgeHtml(badges, true);
    link.appendChild(holder);
}

function scan() {
    timer = null;
    var overlay = document.getElementById('mp-overlay');
    if (!overlay) return;
    var fileEls = overlay.querySelectorAll('.mp-card[data-filename]:not([data-mp-badged]), .mp-list-row[data-filename]:not([data-mp-badged]), .mp-masonry-card[data-filename]:not([data-mp-badged])');
    var catEls = overlay.querySelectorAll('.mp-cat-node[data-cat-id]:not([data-mp-badged])');
    var askFiles = [];
    var askCats = [];
    fileEls.forEach(function (el) {
        var fn = el.getAttribute('data-filename');
        if (fn in fileCache) applyFile(el, fileCache[fn]);
        else if (askFiles.indexOf(fn) === -1) askFiles.push(fn);
    });
    catEls.forEach(function (el) {
        var id = el.getAttribute('data-cat-id');
        if (id in categoryCache) applyCategory(el, categoryCache[id]);
        else if (askCats.indexOf(id) === -1) askCats.push(id);
    });
    if (!askFiles.length && !askCats.length) return;
    var q = url + (url.indexOf('?') === -1 ? '?' : '&') +
        'filenames=' + encodeURIComponent(askFiles.slice(0, 300).join(',')) +
        '&categories=' + encodeURIComponent(askCats.slice(0, 300).join(','));
    fetch(q, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
        .then(function (r) { return r.ok ? r.json() : { files: {}, categories: {} }; })
        .catch(function () { return { files: {}, categories: {} }; })
        .then(function (data) {
            askFiles.forEach(function (fn) { fileCache[fn] = (data.files && data.files[fn]) || []; });
            askCats.forEach(function (id) { categoryCache[id] = (data.categories && data.categories[id]) || []; });
            schedule();
        });
}

function schedule() {
    if (!timer) timer = setTimeout(scan, 120);
}

/** Nach Änderungen (z. B. Rechte, Verschieben) neu fragen */
export function refreshBadges() {
    fileCache = {};
    categoryCache = {};
    document.querySelectorAll('#mp-overlay [data-mp-badged]').forEach(function (el) { el.removeAttribute('data-mp-badged'); });
    schedule();
}

export function initBadges(badgesUrl) {
    url = badgesUrl || '';
    if (!url || !window.MutationObserver) return;
    new MutationObserver(schedule).observe(document.body, { childList: true, subtree: true });
    schedule();
}
