/*
 * Fixed page editor (Markdown): the marks from the tool row, pictures by button, drop or paste,
 * a preview drawn by the server, and saving with fetch so a refused save keeps the text.
 * On a PC it is laid out like the post editor: tools above the text, 書く / プレビュー tabs and a picture dock.
 * Also: the 画像一覧 page's "add pictures only" box and its copy buttons.
 * MIT License (c) 2026 Lichiphen.
 */
(() => {
    'use strict';
    // Icons come from viewer/icons/ui.svg (its address is on <html data-icons>).
    const icon = (id, cls = '') => '<svg' + (cls ? ' class="' + cls + '"' : '') + ' viewBox="0 0 24 24" aria-hidden="true" focusable="false"><use href="' + document.documentElement.dataset.icons + '#' + id + '"/></svg>';
    // Texts in the admin's language (#nm-i18n from the page); Japanese, the key, when there is none.
    const i18n = (() => { try { return JSON.parse(document.getElementById('nm-i18n')?.textContent || '{}'); } catch { return {}; } })();
    const t = (text, vars = {}) => (i18n[text] ?? text).replace(/\{(\w+)\}/g, (m, k) => k in vars ? String(vars[k]) : m);
    const $ = (s, root = document) => root.querySelector(s);
    const $$ = (s, root = document) => [...root.querySelectorAll(s)];
    const csrf = $('input[name="csrf"]')?.value;
    const endpoint = new URL('index.php', location.href);
    const types = /^image\/(jpeg|png|webp|gif|avif|bmp|svg\+xml)$/;
    const isImage = file => types.test(file.type) || /\.svg$/i.test(file.name);
    async function send(data, json = true) {
        data.set('csrf', csrf);
        const response = await fetch(endpoint, { method: 'POST', body: data, credentials: 'same-origin', headers: { Accept: 'application/json' } });
        let result;
        try { result = await response.json(); }
        catch { throw new Error(t('ログインが切れた可能性があります。本文をコピーしてから、ログインし直してください。')); }
        if (!response.ok || result.error) throw new Error(result.error || t('保存できませんでした。もう一度お試しください。'));
        return json ? result : null;
    }
    async function uploadOne(file) {
        const data = new FormData(); data.set('do', 'log_upload'); data.set('image', file);
        const { media } = await send(data);
        return media;
    }
    // The public address of a LOG picture; pages and the sidebar use it as is.
    const publicUrl = media => './?media=' + media.id + '&format=image.' + String(media.f).split('.').pop();

    // --- Copy buttons and the upload box on 画像一覧 ---
    document.addEventListener('click', async event => {
        const button = event.target.closest('[data-copy-text]');
        if (!button) return;
        const label = button.querySelector('span'), before = label?.textContent;
        try { await navigator.clipboard.writeText(button.dataset.copyText); if (label) label.textContent = t('コピーしました'); }
        catch { window.prompt(t('コピーしてください'), button.dataset.copyText); }
        if (label) setTimeout(() => { label.textContent = before; }, 1600);
    });
    // メディア一覧: how a video plays, a song's cover and loop (dialogs of log-av.js); the list is read again after saving.
    document.addEventListener('click', async event => {
        const button = event.target.closest('[data-av-edit]');
        if (!button || !window.NagiLogAV?.playDialog) return;
        const m = JSON.parse(button.dataset.av);
        const media = { ...m, url: new URL(m.url, endpoint).href, thumb: m.thumb ? new URL(m.thumb, endpoint).href : '' };
        const open = button.dataset.avEdit === 'video' ? window.NagiLogAV.playDialog : window.NagiLogAV.tagDialog;
        if (await open(media, { endpoint: endpoint.href, csrf })) location.reload();
    });
    const box = $('[data-media-upload]');
    if (box) {
        const input = $('[data-media-upload-input]', box), status = $('[data-media-upload-status]', box);
        let busy = false;
        async function add(files) {
            const list = Array.from(files);
            if (!list.length || busy) return;
            const av = f => !!window.NagiLogAV?.isAV(f);
            const bad = list.filter(f => !isImage(f) && !av(f));
            const good = list.filter(f => isImage(f) || av(f));
            if (!good.length) { status.textContent = t('画像・動画・音声のファイルを選んでください。'); return; }
            busy = true; box.classList.add('is-busy');
            const errors = bad.map(f => t('{name}：対応していない形式です', { name: f.name }));
            let done = 0;
            for (const file of good) {
                const step = t('追加しています…（{i} / {n}）', { i: done + 1, n: good.length });
                status.textContent = step; status.classList.add('log-busy');
                try {
                    if (av(file)) {
                        const csrf = $('input[name="csrf"]').value;
                        await window.NagiLogAV.upload(file, { endpoint: new URL('index.php', location.href).href, csrf, onProgress: (ratio, phase) => {
                            status.textContent = step + ' ' + (phase === 'measure' ? t('{name} を調べています…', { name: file.name }) : t('{name} を送っています…（{p}%）', { name: file.name, p: Math.floor(ratio * 100) }));
                        } });
                    } else await uploadOne(file);
                    done++;
                }
                catch (e) { errors.push(t('{name}：{message}', { name: file.name, message: e.message })); }
            }
            busy = false; box.classList.remove('is-busy'); input.value = ''; status.classList.remove('log-busy');
            if (done && !errors.length) { status.textContent = t('{n}件追加しました。一覧を読み込み直しています…', { n: done }); location.href = 'index.php?p=log_media'; return; }
            status.textContent = (done ? t('{n}件追加しました。', { n: done }) : '') + errors.join(' / ') + (done ? t('（一覧は読み込み直すと出ます）') : '');
        }
        input.addEventListener('change', () => add(input.files));
        const files = e => [...(e.dataTransfer?.types || [])].includes('Files');
        let depth = 0;
        // Anywhere on the page except a card (dropping on a card replaces that picture).
        document.addEventListener('dragenter', e => { if (files(e) && !e.target.closest?.('[data-media-card]')) { depth++; box.classList.add('is-over'); } });
        document.addEventListener('dragleave', e => { if (files(e) && --depth <= 0) { depth = 0; box.classList.remove('is-over'); } });
        document.addEventListener('dragover', e => { if (files(e) && !e.target.closest?.('[data-media-card]')) { e.preventDefault(); e.dataTransfer.dropEffect = 'copy'; } });
        document.addEventListener('drop', e => {
            depth = 0; box.classList.remove('is-over');
            if (!files(e) || e.target.closest?.('[data-media-card]')) return;
            e.preventDefault(); add(e.dataTransfer.files);
        });
    }

    // --- The fixed page editor ---
    // Laid out like the post editor (log-editor.js): on a PC or sideways the tool row sits above the text, the preview is a
    // 書く / プレビュー tab in the text's place, the page's media and メディア一覧 stay open in a dock on the left,
    // and 本文へ beside the heading goes back to writing. On a phone held upright the row comes right under the text and
    // the preview opens over the whole screen at the size readers see.
    const form = $('[data-page-editor]');
    if (!form) return;
    const card = form.closest('.log-page-editor') || form;
    const body = $('[data-md-body]', form), status = $('[data-md-status]', form);
    const preview = $('[data-md-preview-body]', form), previewButton = $('[data-md-preview]', form);
    const wide = window.matchMedia('(orientation: landscape) and (min-width: 640px)');
    const reduce = window.matchMedia('(prefers-reduced-motion: reduce)');
    const dock = $('[data-media-dock]', card), toBody = $('[data-to-body]', card);
    const toolzone = $('[data-toolzone]', form), tabsRow = $('[data-compose-tabs]', form);
    const settingsPane = $('[data-page-settings]', form), summaryBtn = $('[data-page-summary]', form);
    const toolsScroll = $('[data-tools-scroll]', form), tools = $('.log-compose-tools', form);
    const attachments = $('[data-attachments]', form);
    const adminUrl = value => new URL(value, endpoint).href;
    const say = (text, error = false) => { delete status.dataset.default; status.textContent = text; status.classList.toggle('is-error', error); status.classList.toggle('log-busy', !error && /…(?:（[^）]*）)?$/.test(text)); };
    let dirty = false, saving = false, uploading = 0;
    let selection = [body.value.length, body.value.length];
    function rememberSelection() { selection = [body.selectionStart, body.selectionEnd]; }
    ['select', 'keyup', 'click', 'blur', 'input'].forEach(name => body.addEventListener(name, rememberSelection));
    form.addEventListener('input', () => { dirty = true; });
    window.addEventListener('beforeunload', e => { if ((dirty || uploading) && !saving) { e.preventDefault(); e.returnValue = ''; } });
    const previewing = () => form.classList.contains('is-previewing');
    const inSettings = () => form.classList.contains('is-settings');

    // --- Media groups & 〔メディアN〕 bands (same UX as the post editor) ---
    const mediaInfo = (() => { try { return JSON.parse(attachments.dataset.media || '{}'); } catch { return {}; } })();
    const MARK_RE = /〔(?:メディア|画像)(\d+)〕/g;
    const markOf = n => '〔メディア' + n + '〕';
    const SINGLE_IMG_TAG = /^[ \t]*\[Image:([a-f0-9]{16})\][ \t]*$/;
    const SINGLE_MD_MEDIA = /^[ \t]*!\[[^\]\n]*\]\(\s*<?[^\s)>]*[?&]media=([a-f0-9]{16})[^\s)>]*>?(?:\s+"[^"]*")?\s*\)[ \t]*$/;
    let groups = [], active = null, pinned = null;
    function parseMediaLine(line) {
        let m = SINGLE_IMG_TAG.exec(line);
        if (m) return { id: m[1], raw: '[Image:' + m[1] + ']' };
        m = SINGLE_MD_MEDIA.exec(line);
        if (m) return { id: m[1], raw: line.trim() };
        return null;
    }
    // Split standalone media lines into groups; consecutive lines without blank lines form one group (gallery when 2+).
    function split(value) {
        const lines = value.replace(/\r\n?/g, '\n').split('\n');
        const out = [], list = [];
        let fence = null, i = 0;
        while (i < lines.length) {
            const line = lines[i];
            const fm = /^ {0,3}(`{3,}|~{3,})/.exec(line);
            if (!fence && fm) { fence = fm[1]; out.push(line); i++; continue; }
            if (fence) {
                out.push(line);
                if (new RegExp('^ {0,3}' + fence[0] + '{' + fence.length + ',}\\s*$').test(line)) fence = null;
                i++; continue;
            }
            const parsed = parseMediaLine(line);
            if (!parsed) { out.push(line); i++; continue; }
            const items = [parsed];
            i++;
            while (i < lines.length) {
                const next = parseMediaLine(lines[i]);
                if (!next) break;
                items.push(next);
                i++;
            }
            const n = list.length + 1;
            list.push({ n, items });
            out.push(markOf(n));
        }
        return { text: out.join('\n'), groups: list };
    }
    function view(text = body.value) {
        const at = new Map();
        for (const m of text.matchAll(MARK_RE)) { const n = +m[1]; if (!at.has(n) && groups.some(g => g.n === n)) at.set(n, m.index); }
        return {
            marked: groups.filter(g => at.has(g.n)).sort((a, b) => at.get(a.n) - at.get(b.n)),
            end: groups.filter(g => !at.has(g.n)).sort((a, b) => a.n - b.n), at,
        };
    }
    const allMediaItems = () => { const v = view(); return [...v.marked, ...v.end].flatMap(g => g.items); };
    const allMediaIds = () => [...new Set(allMediaItems().map(it => it.id))];
    const nextNumber = () => Math.max(0, ...groups.map(g => g.n), ...[...body.value.matchAll(MARK_RE)].map(m => +m[1])) + 1;
    function compose(text = body.value) {
        const used = new Set(), { end } = view(text);
        const out = text.replace(/(\n)?〔(?:メディア|画像)(\d+)〕(\n)?/g, (m, lead = '', n, tail = '') => {
            const g = groups.find(x => x.n === +n), items = g && !used.has(g) ? g.items : [];
            if (g) used.add(g);
            return items.length ? lead + items.map(it => it.raw).join('\n') + tail : (lead && tail ? '\n' : '');
        });
        const restGroups = end.filter(g => g.items.length);
        if (!restGroups.length) return out;
        const rest = restGroups.map(g => g.items.map(it => it.raw).join('\n')).join('\n\n');
        if (out.trim() === '') return rest;
        return out + (out.endsWith('\n\n') ? '' : out.endsWith('\n') ? '\n' : '\n\n') + rest;
    }
    function useBody(value) {
        const parts = split(value);
        groups = parts.groups; active = null;
        body.value = parts.text;
    }
    useBody(body.value);
    selection = [body.value.length, body.value.length];

    // Overlay layer drawing 〔メディアN〕 bands over the textarea, draggable to another line.
    const markLayer = document.createElement('div');
    markLayer.className = 'log-mark-layer'; markLayer.setAttribute('aria-hidden', 'true'); markLayer.hidden = true;
    const markInner = document.createElement('div');
    markInner.style.cssText = 'position:relative;box-sizing:border-box;width:100%;will-change:transform;';
    markLayer.append(markInner);
    body.after(markLayer);
    const syncMarkScroll = () => { markInner.style.transform = 'translate3d(0,' + (-body.scrollTop) + 'px,0)'; };
    const COPIED = ['fontFamily', 'fontSize', 'fontWeight', 'fontStyle', 'lineHeight', 'letterSpacing', 'wordSpacing', 'textIndent', 'tabSize', 'paddingTop', 'paddingRight', 'paddingBottom', 'paddingLeft'];
    const grip = icon('grip');
    function drawMark() {
        const { at } = view();
        markLayer.hidden = !at.size;
        if (!at.size) return;
        const cs = getComputedStyle(body);
        COPIED.forEach(name => { markInner.style[name] = cs[name]; });
        placeMarks();
        const text = body.value, nodes = [];
        let from = 0;
        for (const m of text.matchAll(MARK_RE)) {
            const g = groups.find(x => x.n === +m[1]);
            if (!g || at.get(g.n) !== m.index) continue;
            nodes.push(text.slice(from, m.index));
            const mark = document.createElement('span'); mark.className = 'log-mark'; mark.dataset.len = String(m[0].length); mark.textContent = m[0];
            const band = document.createElement('span'); band.className = 'log-mark-band'; band.dataset.n = String(g.n);
            band.title = t('ドラッグで別の行へ動かす');
            band.innerHTML = grip;
            const label = document.createElement('b'); label.textContent = t('メディア{n}', { n: g.n }); band.append(label);
            g.items.slice(0, 4).forEach(it => {
                const thumb = mediaInfo[it.id]?.thumb;
                const img = document.createElement(thumb ? 'img' : 'i');
                if (thumb) { img.src = adminUrl(thumb); img.alt = ''; img.draggable = false; }
                band.append(img);
            });
            if (g.items.length > 4) band.append('+' + (g.items.length - 4));
            if (!g.items.length) band.append(t('空'));
            mark.append(band); nodes.push(mark);
            from = m.index + m[0].length;
        }
        nodes.push(text.slice(from), '\u200b');
        markInner.replaceChildren(...nodes);
        syncMarkScroll();
    }
    function placeMarks() {
        if (markLayer.hidden) return;
        markLayer.style.left = (body.offsetLeft + body.clientLeft) + 'px'; markLayer.style.top = (body.offsetTop + body.clientTop) + 'px';
        markLayer.style.width = body.clientWidth + 'px'; markLayer.style.height = body.clientHeight + 'px';
    }
    body.addEventListener('scroll', syncMarkScroll, { passive: true });
    if ('ResizeObserver' in window) {
        new ResizeObserver(() => drawMark()).observe(body);
        const moved = new ResizeObserver(placeMarks);
        [form, toolzone, tabsRow].forEach(el => el && moved.observe(el));
    }
    const caretAt = (x, y) => {
        if (document.caretPositionFromPoint) { const p = document.caretPositionFromPoint(x, y); return p ? [p.offsetNode, p.offset] : null; }
        if (document.caretRangeFromPoint) { const r = document.caretRangeFromPoint(x, y); return r ? [r.startContainer, r.startOffset] : null; }
        return null;
    };
    const nodeLength = node => node.nodeType === 3 ? node.length : +(node.dataset?.len || 0);
    function offsetIn(node, offset) {
        let at = 0;
        for (const child of markInner.childNodes) {
            if (child === node) return at + offset;
            if (child.contains(node)) return at + (node === child.firstChild ? offset : 0);
            at += nodeLength(child);
        }
        return null;
    }
    function pointIn(offset) {
        let at = 0;
        for (const child of markInner.childNodes) {
            const length = nodeLength(child);
            if (offset < at + length || child === markInner.lastChild) return child.nodeType === 3 ? [child, Math.min(offset - at, child.length)] : [child.firstChild, 0];
            at += length;
        }
        return null;
    }
    function lineAt(y) {
        const box = markLayer.getBoundingClientRect(), x = box.left + parseFloat(markInner.style.paddingLeft || '0') + 1;
        const text = body.value, last = document.createRange();
        last.selectNodeContents(markInner.lastChild);
        if (y > last.getBoundingClientRect().bottom) return text.length;
        markLayer.classList.add('is-probing');
        const hit = caretAt(x, Math.max(box.top + 1, Math.min(box.bottom - 1, y)));
        markLayer.classList.remove('is-probing');
        const offset = hit ? offsetIn(...hit) : null;
        if (offset === null) return null;
        return Math.min(offset, text.length) === text.length && y > box.bottom - 2 ? text.length : text.lastIndexOf('\n', Math.min(offset, text.length) - 1) + 1;
    }
    const dropLine = document.createElement('i'); dropLine.className = 'log-mark-drop'; dropLine.hidden = true;
    function showDrop(start) {
        if (start === null) { dropLine.hidden = true; return; }
        const range = document.createRange(), text = body.value;
        const [node, local] = pointIn(Math.min(start, Math.max(0, text.length - 1)));
        range.setStart(node, local); range.setEnd(node, Math.min(local + 1, node.length ?? 0));
        const rect = range.getClientRects()[0] || range.getBoundingClientRect(), box = markLayer.getBoundingClientRect();
        if (!dropLine.isConnected) markLayer.after(dropLine);
        dropLine.style.left = (markLayer.offsetLeft + 8) + 'px'; dropLine.style.width = (markLayer.offsetWidth - 16) + 'px';
        dropLine.style.top = (markLayer.offsetTop + (start >= text.length ? rect.bottom : rect.top) - box.top) + 'px'; dropLine.hidden = false;
    }
    function moveMark(n, start) {
        let text = body.value;
        const m = [...text.matchAll(MARK_RE)].find(x => +x[1] === n);
        if (!m || start === null) return;
        let a = m.index, b = a + m[0].length;
        if (text[b] === '\n') b++; else if (a > 0 && text[a - 1] === '\n') a--;
        if (start >= a && start <= b) return;
        text = text.slice(0, a) + text.slice(b);
        if (start > b) start -= b - a;
        start = Math.min(start, text.length);
        text = start >= text.length ? text + (text === '' || text.endsWith('\n') ? '' : '\n') + m[0] : text.slice(0, start) + m[0] + '\n' + text.slice(start);
        body.value = text; rememberSelection(); changed();
        say(t('「{mark}」の行を動かしました。', { mark: m[0] }));
    }
    let bandDrag = null;
    markLayer.addEventListener('pointerdown', e => {
        const band = e.target.closest('.log-mark-band');
        if (!band || e.button !== 0) return;
        e.preventDefault();
        bandDrag = { n: +band.dataset.n, band, x: e.clientX, y: e.clientY, pointer: e.pointerId, on: false, start: null };
        try { band.setPointerCapture(e.pointerId); } catch { /* already released */ }
    });
    markLayer.addEventListener('pointermove', e => {
        if (!bandDrag || e.pointerId !== bandDrag.pointer) return;
        if (!bandDrag.on) {
            if (Math.hypot(e.clientX - bandDrag.x, e.clientY - bandDrag.y) < 5) return;
            bandDrag.on = true; bandDrag.band.classList.add('is-dragging'); markLayer.classList.add('is-moving');
        }
        const box = body.getBoundingClientRect();
        if (e.clientY < box.top + 24) body.scrollTop -= 12; else if (e.clientY > box.bottom - 24) body.scrollTop += 12;
        syncMarkScroll();
        bandDrag.band.style.transform = 'translateY(calc(-50% + ' + (e.clientY - bandDrag.y) + 'px))';
        bandDrag.start = lineAt(e.clientY);
        showDrop(bandDrag.start);
    });
    function endBand(apply) {
        if (!bandDrag) return;
        const { n, on, start } = bandDrag;
        bandDrag = null; dropLine.hidden = true; markLayer.classList.remove('is-moving');
        if (on && apply) moveMark(n, start);
        drawMark();
    }
    markLayer.addEventListener('pointerup', e => { if (bandDrag && e.pointerId === bandDrag.pointer) endBand(true); });
    markLayer.addEventListener('pointercancel', () => endBand(false));

    const kindMark = kind => {
        const mark = document.createElement('span'); mark.className = 'log-kind-mark';
        mark.innerHTML = kind === 'audio' ? icon('audio') : kind === 'video' ? icon('video') : '';
        mark.append(kind === 'audio' ? t('音声') : kind === 'video' ? t('動画') : t('画像'));
        return mark;
    };
    const asked = new Set();
    async function lookup(ids) {
        ids.forEach(id => asked.add(id));
        try {
            const response = await fetch(adminUrl('index.php?p=log_media_json&ids=' + ids.join(',')), { credentials: 'same-origin', cache: 'no-store' });
            if (!response.ok) return;
            (await response.json()).items.forEach(item => { mediaInfo[item.id] = { thumb: item.thumb, alt: item.alt, kind: item.kind || 'image' }; });
            renderAttachments(); drawMark();
        } catch { /* placeholders stay */ }
    }
    function changed(user = true) {
        if (user) dirty = true;
        const { at } = view();
        groups = groups.filter(g => g.items.length || at.has(g.n));
        renderAttachments(); drawMark();
    }
    function renderAttachments() {
        const ids = allMediaIds();
        const unknown = ids.filter(id => !mediaInfo[id] && !asked.has(id));
        if (unknown.length) lookup(unknown);
        const { marked, end } = view(), rows = [...marked, ...end];
        const key = JSON.stringify([rows.map(g => [g.n, marked.includes(g), g === active, g.items.map(it => it.id + ':' + (mediaInfo[it.id]?.thumb || '') + ':' + (mediaInfo[it.id]?.kind || ''))])]);
        if (attachments.dataset.key === key) return;
        attachments.dataset.key = key;
        const button = (className, html, title, onClick) => {
            const b = document.createElement('button'); b.type = 'button'; b.className = className; b.innerHTML = html;
            if (title) b.title = title;
            b.addEventListener('click', onClick); return b;
        };
        const nodes = rows.map(g => {
            const inText = marked.includes(g);
            const group = document.createElement('section'); group.className = 'log-att-group' + (g === active ? ' is-active' : ''); group.dataset.n = String(g.n);
            const head = document.createElement('div'); head.className = 'log-att-head';
            const label = document.createElement('b'); label.className = 'log-att-label'; label.textContent = t('メディア{n}', { n: g.n });
            const where = document.createElement('span'); where.className = 'log-att-where';
            where.textContent = inText ? t('本文の「{mark}」の行', { mark: markOf(g.n) }) : t('本文の最後');
            head.append(label, where);
            if (inText) head.append(button('log-att-action', g.items.length ? t('本文の最後へ') : t('この場所を消す'), t(g.items.length ? '「{mark}」の行を消して、本文の最後に並べます' : '「{mark}」の行を消します', { mark: markOf(g.n) }), () => {
                body.value = removeMarkOf(body.value, g.n); rememberSelection(); changed();
                say(g.items.length ? t('メディア{n}を本文の最後に並べます。', { n: g.n }) : t('「{mark}」を消しました。', { mark: markOf(g.n) }));
            }));
            else head.append(button('log-att-action', t('カーソルの位置へ'), t('本文のカーソル位置に「{mark}」の行を入れます', { mark: markOf(g.n) }), () => {
                insertMark(g.n); say(t('「{mark}」の行にメディア{n}を並べます。本文の中の帯をドラッグすると、行を動かせます。', { mark: markOf(g.n), n: g.n }));
            }));
            const row = document.createElement('div'); row.className = 'log-att-row';
            g.items.forEach((it, i) => {
                const info = mediaInfo[it.id] || {};
                const item = document.createElement('div'); item.className = 'log-att'; item.dataset.mediaId = it.id; item.dataset.mediaRaw = it.raw; item.dataset.mediaKind = info.kind || 'image';
                const thumb = document.createElement('button'); thumb.type = 'button'; thumb.className = 'log-att-thumb';
                thumb.title = info.kind === 'audio' ? t('ドラッグで並べ替え・画像をドロップでジャケット設定') : t('ドラッグで並べ替え・別のまとまりへ移動'); thumb.setAttribute('aria-label', t('メディア{n}の{i}つ目（矢印キーで移動）', { n: g.n, i: i + 1 }));
                if (info.thumb) { const img = document.createElement('img'); img.src = adminUrl(info.thumb); img.alt = ''; img.draggable = false; thumb.append(img); }
                else thumb.append(kindMark(info.kind));
                const remove = button('log-att-remove', icon('close'), t('このページから外す（メディア一覧には残ります）'), () => {
                    g.items.splice(i, 1); changed();
                    ($$('.log-att-group[data-n="' + g.n + '"] .log-att-thumb', attachments)[Math.min(i, g.items.length - 1)] || body).focus();
                    say(t('外しました。ファイルそのものはメディア一覧に残っています。'));
                });
                remove.setAttribute('aria-label', t('メディア{n}の{i}つ目を外す', { n: g.n, i: i + 1 }));
                item.append(thumb, remove);
                if ((info.kind === 'video' || info.kind === 'audio') && window.NagiLogAV?.playDialog) {
                    const video = info.kind === 'video', avLabel = video ? t('再生のしかた') : t('ジャケットとループ位置');
                    const avBtn = button('log-att-av', video ? icon('sliders') : icon('loop'), avLabel, () => openAV(it.id, video));
                    avBtn.setAttribute('aria-label', avLabel + ' ' + t('メディア{n}の{i}つ目', { n: g.n, i: i + 1 }));
                    item.append(avBtn);
                    if (!video) {
                        const hasFiles = e => Array.from(e.dataTransfer?.types || []).includes('Files');
                        let over = 0;
                        item.addEventListener('dragenter', e => { if (!hasFiles(e)) return; e.preventDefault(); e.stopPropagation(); card.classList.remove('dragover'); over++; item.classList.add('is-cover-drop'); });
                        item.addEventListener('dragover', e => { if (!hasFiles(e)) return; e.preventDefault(); e.stopPropagation(); e.dataTransfer.dropEffect = 'copy'; card.classList.remove('dragover'); });
                        item.addEventListener('dragleave', e => { if (!hasFiles(e)) return; e.stopPropagation(); if (--over <= 0) { over = 0; item.classList.remove('is-cover-drop'); } });
                        item.addEventListener('drop', e => {
                            if (!hasFiles(e)) return;
                            e.preventDefault(); e.stopPropagation(); over = 0; item.classList.remove('is-cover-drop'); card.classList.remove('dragover');
                            const file = e.dataTransfer.files[0];
                            if (e.dataTransfer.files.length !== 1 || !window.NagiLogAV.isCoverImage?.(file)) { say(t('ジャケットにする画像（JPEG・PNG・WebP）を1枚だけドロップしてください。'), true); return; }
                            openAV(it.id, false, file);
                        });
                    }
                }
                row.append(item);
            });
            const add = button('log-att-add', icon('plus'), t('メディア{n}に追加', { n: g.n }), () => { active = pinned = g; picker.click(); });
            add.setAttribute('aria-label', t('メディア{n}に追加', { n: g.n }));
            row.append(add);
            group.append(head, row);
            return group;
        });
        if (ids.length || rows.length) nodes.push(button('log-att-new', icon('plus') + '<span>' + t('別の場所にもメディアを置く') + '</span>', t('本文のカーソル位置に新しい「〔メディアN〕」の行を入れます'), () => {
            const g = { n: nextNumber(), items: [] };
            groups.push(g); active = g; insertMark(g.n);
            say(t('「{mark}」の行を入れました。メディア{n}の＋から追加してください。', { mark: markOf(g.n), n: g.n }));
        }));
        attachments.replaceChildren(...nodes);
        attachments.hidden = !rows.length;
        dockCount();
    }
    async function openAV(id, video, initialCover = null) {
        try {
            const response = await fetch(adminUrl('index.php?p=log_media_json&ids=' + id), { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } });
            const m = (await response.json()).items?.[0];
            if (!m) throw new Error(t('メディアが見つかりません。'));
            const media = { ...m, url: adminUrl(m.url), thumb: m.thumb ? adminUrl(m.thumb) : '' };
            const saved = await (video ? window.NagiLogAV.playDialog : window.NagiLogAV.tagDialog)(media, { endpoint: endpoint.href, csrf, initialCover });
            if (!saved) return;
            mediaInfo[id] = { thumb: saved.thumb, alt: saved.alt, kind: saved.kind || 'image' };
            attachments.dataset.key = ''; renderAttachments(); drawMark();
            say(video ? t('再生のしかたを保存しました。') : t('ジャケットとループ位置を書き込んで、ファイルを差し替えました。'));
        } catch (e) { say(e.message, true); }
    }
    const removeMarkOf = (text, n) => text.replace(new RegExp('(\\n)?〔(?:メディア|画像)' + n + '〕(\\n)?', 'g'), (m, lead, tail) => lead && tail ? '\n' : '');
    function insertText(text, range = selection) {
        if (previewing() || inSettings()) showTab('write');
        const start = Math.min(range[0], body.value.length), end = Math.min(range[1], body.value.length);
        body.focus({ preventScroll: !!card.dataset.dock });
        body.setSelectionRange(start, end);
        if (document.activeElement !== body || !document.execCommand?.('insertText', false, text)) body.setRangeText(text, start, end, 'end');
        rememberSelection(); changed();
    }
    function insertMark(n, range = selection) {
        const [start, end] = range, before = body.value.slice(0, start);
        insertText((before === '' || before.endsWith('\n') ? '' : '\n') + markOf(n) + (body.value.slice(end).startsWith('\n') ? '' : '\n'), range);
    }

    // Drag-and-drop & keyboard sorting inside/across media groups (same as log-editor.js).
    let drag = null;
    const rowsNow = () => $$('.log-att-group', attachments);
    function endDrag(apply) {
        if (!drag) return;
        clearTimeout(drag.timer);
        if (drag.on) {
            drag.item.classList.remove('is-dragging'); attachments.classList.remove('is-sorting');
            if (apply) {
                rowsNow().forEach(row => {
                    const g = groups.find(x => x.n === +row.dataset.n);
                    if (g) g.items = $$('.log-att', row).map(n => ({ id: n.dataset.mediaId, raw: n.dataset.mediaRaw || ('[Image:' + n.dataset.mediaId + ']') }));
                });
                active = groups.find(x => x.n === +drag.item.closest('.log-att-group').dataset.n) || active;
                changed();
            } else { attachments.dataset.key = ''; renderAttachments(); }
        }
        drag = null;
    }
    attachments.addEventListener('pointerdown', e => {
        const thumb = e.target.closest('.log-att-thumb');
        if (!thumb || e.button !== 0) return;
        drag = { item: thumb.closest('.log-att'), x: e.clientX, y: e.clientY, pointer: e.pointerId, on: false, timer: 0 };
        drag.start = () => { drag.on = true; drag.item.classList.add('is-dragging'); attachments.classList.add('is-sorting'); try { drag.item.setPointerCapture(drag.pointer); } catch { /* already released */ } };
        if (e.pointerType === 'touch') drag.timer = setTimeout(() => { if (drag && !drag.on) drag.start(); }, 350);
    });
    attachments.addEventListener('pointermove', e => {
        if (!drag || e.pointerId !== drag.pointer) return;
        if (!drag.on) {
            if (Math.hypot(e.clientX - drag.x, e.clientY - drag.y) < 6) return;
            if (e.pointerType === 'touch') { endDrag(false); return; }
            drag.start();
        }
        e.preventDefault();
        const rows = rowsNow().map(group => [group, group.getBoundingClientRect()]);
        const [group] = rows.find(([, r]) => e.clientY >= r.top && e.clientY <= r.bottom) || rows.reduce((best, cur) => Math.abs(e.clientY - (cur[1].top + cur[1].bottom) / 2) < Math.abs(e.clientY - (best[1].top + best[1].bottom) / 2) ? cur : best);
        const row = $('.log-att-row', group);
        const next = $$('.log-att', row).filter(n => n !== drag.item).find(n => { const r = n.getBoundingClientRect(); return e.clientX < r.left + r.width / 2; }) || $('.log-att-add', row);
        if (drag.item.nextElementSibling !== next) row.insertBefore(drag.item, next);
        const box = row.getBoundingClientRect();
        if (e.clientX < box.left + 24) row.scrollLeft -= 12; else if (e.clientX > box.right - 24) row.scrollLeft += 12;
    });
    attachments.addEventListener('pointerup', e => { if (drag && e.pointerId === drag.pointer) endDrag(true); });
    attachments.addEventListener('pointercancel', () => endDrag(false));
    attachments.addEventListener('touchmove', e => { if (drag?.on) e.preventDefault(); }, { passive: false });
    attachments.addEventListener('contextmenu', e => { if (e.target.closest('.log-att-thumb')) e.preventDefault(); });
    attachments.addEventListener('keydown', e => {
        const thumb = e.target.closest('.log-att-thumb');
        if (!thumb || !['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown'].includes(e.key)) return;
        e.preventDefault();
        const { marked, end } = view(), rows = [...marked, ...end];
        const attEl = thumb.closest('.log-att');
        const g = groups.find(x => x.n === +thumb.closest('.log-att-group').dataset.n);
        const i = $$('.log-att', thumb.closest('.log-att-row')).indexOf(attEl);
        if (i < 0 || !g) return;
        const [moved] = g.items.slice(i, i + 1);
        if (e.key === 'ArrowLeft' || e.key === 'ArrowRight') {
            const to = i + (e.key === 'ArrowLeft' ? -1 : 1);
            if (to < 0 || to >= g.items.length) return;
            g.items.splice(i, 1); g.items.splice(to, 0, moved); changed();
            say(t('メディア{n}の{i}つ目に移しました。', { n: g.n, i: to + 1 }));
            $$('.log-att-group[data-n="' + g.n + '"] .log-att-thumb', attachments)[to]?.focus();
        } else {
            const other = rows[rows.indexOf(g) + (e.key === 'ArrowUp' ? -1 : 1)];
            if (!other) return;
            g.items.splice(i, 1); other.items.push(moved); active = other; changed();
            say(t('メディア{n}の最後に移しました。', { n: other.n }));
            $$('.log-att-group[data-n="' + other.n + '"] .log-att-thumb', attachments).at(-1)?.focus();
        }
    });

    function target() {
        const chosen = groups.includes(pinned) ? pinned : null;
        pinned = null;
        if (chosen) {
            if (!view().at.has(chosen.n)) insertMark(chosen.n, [body.value.length, body.value.length]);
            return { g: chosen, where: 'group' };
        }
        const text = body.value, caret = Math.min(selection[0], text.length), { at } = view();
        const lineStart = text.lastIndexOf('\n', caret - 1) + 1;
        let lineEnd = text.indexOf('\n', caret); if (lineEnd < 0) lineEnd = text.length;
        const atLineStart = text.slice(lineStart, caret).trim() === '';
        const lines = [text.slice(lineStart, lineEnd)];
        if (atLineStart && lineStart) lines.push(text.slice(text.lastIndexOf('\n', lineStart - 2) + 1, lineStart - 1));
        for (const line of lines) for (const m of line.matchAll(MARK_RE)) {
            const g = groups.find(x => x.n === +m[1]);
            if (g && at.has(g.n)) return { g, where: 'mark' };
        }
        const pos = atLineStart ? lineStart : lineEnd;
        const last = text.slice(pos).trim() === '' ? view().end[0] : null;
        const g = last || { n: nextNumber(), items: [] };
        if (!last) groups.push(g);
        insertMark(g.n, [pos, pos]);
        return { g, where: 'mark', created: !last };
    }
    const placeText = ({ g, where }) => where === 'group' ? t('メディア{n}', { n: g.n }) : t('本文のカーソル位置（「{mark}」の行）', { mark: markOf(g.n) });
    function showPlace(g) {
        requestAnimationFrame(() => {
            const band = $('.log-mark-band[data-n="' + g.n + '"]', markLayer), row = $('.log-att-group[data-n="' + g.n + '"]', attachments);
            [band, row].forEach(el => { if (!el) return; el.classList.remove('is-placed'); void el.offsetWidth; el.classList.add('is-placed'); setTimeout(() => el.classList.remove('is-placed'), 3300); });
            if (band) {
                const top = band.parentElement.offsetTop;
                if (top < body.scrollTop || top > body.scrollTop + body.clientHeight - 24) { body.scrollTop = Math.max(0, top - body.clientHeight / 2); syncMarkScroll(); }
            } else row?.scrollIntoView({ block: 'nearest' });
        });
    }
    function addMedia(id, place = target()) {
        place.g.items.push({ id, raw: '[Image:' + id + ']' }); active = place.g; changed();
        return true;
    }
    function absorb() {
        if (body.value.search(/\[Image:[a-f0-9]{16}\]/) < 0) return;
        const caret = body.selectionStart, found = [];
        let first = -1;
        let text = body.value.replace(/[ \t]*\[Image:([a-f0-9]{16})\][ \t]*\r?\n?/g, (m, id, offset) => { found.push({ id, raw: '[Image:' + id + ']' }); if (first < 0) first = offset; return ''; });
        if (found.length) {
            const g = { n: nextNumber(), items: found }; groups.push(g); active = g;
            text = text.slice(0, first) + markOf(g.n) + (text.slice(first).trim() !== '' ? '\n' : '') + text.slice(first);
        }
        const at = Math.max(0, Math.min(text.length, caret - (body.value.length - text.length)));
        body.value = text; body.setSelectionRange(at, at); rememberSelection();
        say(t('メディアのタグを、本文の下のメディアの列に移しました。'));
    }
    body.addEventListener('input', () => { absorb(); changed(); });

    // B, I and link on the tool row; 装飾 opens the dialog with headings, lists and the rest (NagiLogFormat in log-editor.js).
    form.addEventListener('click', event => {
        const tool = event.target.closest('[data-md]');
        if (tool) { if (previewing()) showPreview(false); window.NagiLogFormat?.apply(tool.dataset.md, body, selection); rememberSelection(); }
        if (event.target.closest('[data-md-menu]')) { if (previewing()) showPreview(false); window.NagiLogFormat?.open(body, { levels: [2, 3, 4], range: selection, done: rememberSelection }); }
    });
    // ? opens the Markdown table under the text.
    const help = $('#log-page-help', form), helpButton = $('[data-md-help]', form);
    helpButton?.addEventListener('click', () => { help.open = !help.open; if (help.open) help.scrollIntoView({ block: 'nearest', behavior: reduce.matches ? 'auto' : 'smooth' }); });
    help?.addEventListener('toggle', () => helpButton?.setAttribute('aria-expanded', String(help.open)));

    // Media upload (images, SVG, video, audio)
    const picker = $('[data-md-upload-input]', form);
    $('[data-md-upload]', form).addEventListener('click', () => picker.click());
    $('[data-dock-upload]', card)?.addEventListener('click', () => picker.click());
    picker.addEventListener('cancel', () => { pinned = null; });
    let uploadQueue = Promise.resolve();
    async function uploadFiles(files) {
        const list = Array.from(files);
        if (!list.length || saving) return;
        const av = f => !!window.NagiLogAV?.isAV(f);
        const good = list.filter(f => isImage(f) || av(f));
        const bad = list.filter(f => !isImage(f) && !av(f));
        if (!good.length) { say(t('画像・動画・音声のファイルを選んでください。'), true); return; }
        uploading++;
        uploadQueue = uploadQueue.then(async () => {
            if (card.dataset.dock) dockTab('page');
            const place = target(), where = placeText(place);
            say(t('{where}に置きます。アップロードしています…', { where })); showPlace(place.g);
            const errors = bad.map(f => t('{name}：対応していない形式です', { name: f.name }));
            let added = 0;
            for (const file of good) {
                try {
                    let media;
                    if (av(file)) {
                        media = await window.NagiLogAV.upload(file, { endpoint: endpoint.href, csrf, onProgress: (ratio, phase) => say(phase === 'measure' ? t('{name} を調べています…', { name: file.name }) : t('{name} を送っています…（{p}%）', { name: file.name, p: Math.floor(ratio * 100) })) });
                    } else {
                        media = await uploadOne(file);
                    }
                    mediaInfo[media.id] = { thumb: media.thumb, alt: media.alt, kind: media.kind || 'image' };
                    if (addMedia(media.id, place)) added++;
                } catch (e) { errors.push(t('{name}：{message}', { name: file.name, message: e.message })); }
            }
            if (place.created && !place.g.items.length) { body.value = removeMarkOf(body.value, place.g.n); rememberSelection(); changed(); }
            if (errors.length) say(errors.join(' / '), true);
            else if (added) { say(t('{where}に置きました。サムネイルや本文の帯をドラッグすると、場所を変えられます。', { where })); showPlace(place.g); }
            if (added && dockList.loaded && !dockList.search.value) dockList.load(true);
        }).finally(() => { uploading--; });
        await uploadQueue;
    }
    picker.addEventListener('change', () => { uploadFiles(picker.files); picker.value = ''; });
    // Drop anywhere on the editor card (the dock too); paste into the text.
    let pageDrag = false;
    document.addEventListener('dragstart', e => { pageDrag = !e.target.closest?.('textarea, input'); });
    document.addEventListener('dragend', () => { pageDrag = false; });
    const hasFiles = e => !pageDrag && [...(e.dataTransfer?.types || [])].includes('Files');
    let depth = 0;
    card.addEventListener('dragenter', e => { if (hasFiles(e)) { depth++; card.classList.add('is-over'); } });
    card.addEventListener('dragleave', e => { if (hasFiles(e) && --depth <= 0) { depth = 0; card.classList.remove('is-over'); } });
    card.addEventListener('dragover', e => { if (hasFiles(e)) { e.preventDefault(); e.dataTransfer.dropEffect = 'copy'; } });
    card.addEventListener('drop', e => {
        depth = 0; card.classList.remove('is-over');
        // The share image's box takes its own drop (below).
        if (pageDrag || !e.dataTransfer?.files.length || e.target.closest?.('[data-og-drop]')) return;
        e.preventDefault(); uploadFiles(e.dataTransfer.files);
    });
    body.addEventListener('paste', e => {
        const files = Array.from(e.clipboardData?.files || []);
        if (files.length) { e.preventDefault(); uploadFiles(files); }
    });
    ['dragover', 'drop'].forEach(type => document.addEventListener(type, e => { if (!e.defaultPrevented && hasFiles(e)) e.preventDefault(); }));

    // --- メディア一覧: in a dialog (a phone held upright) and in the dock (a PC or sideways) ---
    const tile = (cls, label, inner) => { const b = document.createElement('button'); b.type = 'button'; b.className = cls; b.setAttribute('aria-label', label); b.title = label; b.innerHTML = inner; return b; };
    function catalog(box, picked) {
        const list = { page: 1, generation: 0, loaded: false, search: $('[data-pick-search]', box) };
        const grid = $('[data-pick-grid]', box), more = $('[data-pick-more]', box), note = $('[data-pick-status]', box);
        list.load = async reset => {
            const ticket = ++list.generation;
            list.loaded = true;
            if (reset) { list.page = 1; grid.replaceChildren(); }
            const query = list.search.value.trim();
            note.textContent = t('読み込んでいます…'); note.classList.add('log-busy'); more.hidden = true;
            try {
                const url = new URL('index.php', location.href);
                url.search = new URLSearchParams({ p: 'log_media_json', page: String(list.page), q: query }).toString();
                const r = await fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
                if (r.redirected || !(r.headers.get('Content-Type') || '').includes('application/json')) throw new Error('login');
                const data = await r.json();
                if (ticket !== list.generation) return;
                data.items.forEach(m => {
                    mediaInfo[m.id] = { thumb: m.thumb, alt: m.alt, kind: m.kind || 'image' };
                    const b = tile('log-page-pick', t('{name}を本文に入れる', { name: m.alt || t('メディア') }), '');
                    if (m.thumb) {
                        const img = document.createElement('img'); img.src = adminUrl(m.thumb); img.alt = ''; img.loading = 'lazy';
                        b.append(img);
                    } else {
                        const k = document.createElement('span'); k.className = 'log-picker-kind'; k.append(kindMark(m.kind));
                        b.append(k);
                    }
                    const name = document.createElement('span'); name.textContent = m.alt || t('メディア');
                    b.append(name);
                    b.addEventListener('click', () => {
                        picked();
                        const place = target(), where = placeText(place);
                        addMedia(m.id, place);
                        say(t('{where}に置きました。サムネイルや本文の帯をドラッグすると、場所を変えられます。', { where }));
                        showPlace(place.g);
                    });
                    grid.append(b);
                });
                more.hidden = !data.more; list.page++;
                note.textContent = grid.children.length ? t('選ぶと、本文のカーソルの位置に入ります。') : (query ? t('見つかりませんでした。') : t('まだメディアがありません。「追加」から追加できます。'));
            } catch { if (ticket === list.generation) note.textContent = t('読み込めませんでした。ログインが切れた可能性があります。'); }
            finally { if (ticket === list.generation) note.classList.remove('log-busy'); }
        };
        let timer = 0;
        list.search.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(() => list.load(true), 300); });
        more.addEventListener('click', () => list.load(false));
        return list;
    }
    const dialog = $('[data-md-picker]');
    const pickerList = catalog(dialog, () => dialog.close());
    const dockList = catalog(dock, () => {});
    function openPicker() { dialog.showModal(); if (!pickerList.loaded) pickerList.load(true); pickerList.search.focus(); }
    function choose() {
        if (!card.dataset.dock) { openPicker(); return; }
        dockTab('library'); dockList.search.focus({ preventScroll: true });
        dock.classList.remove('is-called'); void dock.offsetWidth; dock.classList.add('is-called');
    }
    $('[data-md-pick]', form).addEventListener('click', choose);
    $('[data-pick-close]', dialog).addEventListener('click', () => dialog.close());
    dialog.addEventListener('click', e => { if (e.target === dialog) dialog.close(); });
    dock.addEventListener('animationend', () => dock.classList.remove('is-called'));

    // --- The dock: the page's media (attachments, moved in) and メディア一覧 ---
    function dockTab(name) {
        $$('[role="tab"][data-dock-tab]', dock).forEach(tab => { const on = tab.dataset.dockTab === name; tab.setAttribute('aria-selected', String(on)); tab.tabIndex = on ? 0 : -1; });
        $$('[data-dock-pane]', dock).forEach(pane => { pane.hidden = pane.dataset.dockPane !== name; });
        if (name === 'library' && !dockList.loaded) dockList.load(true);
        awayCheck();
    }
    $$('[data-dock-tab]', dock).forEach(button => button.addEventListener('click', () => {
        dockTab(button.dataset.dockTab);
        if (button.dataset.dockTab === 'library' && !button.matches('[role="tab"]')) dockList.search.focus({ preventScroll: true });
    }));
    const dockTabs = $$('[role="tab"][data-dock-tab]', dock);
    dockTabs.forEach(tab => tab.addEventListener('keydown', e => {
        if (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') return;
        e.preventDefault();
        const next = dockTabs[(dockTabs.indexOf(tab) + 1) % dockTabs.length];
        next.focus(); next.click();
    }));
    function dockCount() {
        const count = $('[data-dock-count]', dock), total = allMediaItems().length, n = String(total);
        if (count.textContent !== n) {
            const first = !dock.dataset.counted;
            count.textContent = n; dock.dataset.counted = '1';
            if (!first) { count.classList.remove('is-bump'); void count.offsetWidth; count.classList.add('is-bump'); }
        }
        $('[data-dock-empty]', dock).hidden = !attachments.hidden;
        tabBar?.setCount(total);
    }

    // --- Where things sit: a PC or sideways, or a phone held upright ---
    const toolzoneTop = document.createComment('tools'), stripHome = document.createComment('images'), previewHome = document.createComment('preview');
    toolzone.before(toolzoneTop); attachments.before(stripHome); preview.before(previewHome);
    function arrange() {
        form.classList.toggle('is-wide', wide.matches);
        document.body.classList.toggle('log-composing', !wide.matches);
        if (wide.matches && sheet.open) sheet.close();
        if (wide.matches && tabBar?.current() === 'media') showTab('write');
        if (wide.matches) toolzoneTop.after(toolzone); else previewHome.after(toolzone);
        const mode = wide.matches ? 'grid' : '';
        if ((card.dataset.dock || '') !== mode) {
            if (mode) { card.dataset.dock = mode; $('[data-dock-pane="page"]', dock).append(attachments); }
            else { delete card.dataset.dock; stripHome.after(attachments); }
        }
        dockCount(); toolsHint(); awayCheck(); placeMarks(); tabBar?.syncEmpty();
    }

    // --- Tabs (書く / プレビュー / メディア[スマホ] / 設定) & Preview ---
    const sheet = document.createElement('dialog');
    sheet.className = 'log-preview-sheet';
    sheet.setAttribute('aria-labelledby', 'log-preview-sheet-title');
    sheet.innerHTML = '<div class="log-preview-sheet-head"><h2 id="log-preview-sheet-title">' + icon('tool-preview', 'log-tool-icon') + t('プレビュー') + '</h2><p>' + t('公開したときの大きさで表示しています') + '</p></div>'
        + '<div class="log-preview-sheet-body"></div><div class="log-preview-sheet-foot"><button type="button" class="btn primary" data-preview-close>' + icon('close', 'log-tool-icon') + t('閉じて編集に戻る') + '</button></div>';
    document.body.append(sheet);
    const tabBar = window.NagiLogTabs.create({
        form,
        onTab: name => {
            if (name === 'preview') { if (!previewing()) openPreview(); }
            else if (name === 'media') showTab('media');
            else if (name === 'settings') showTab('settings');
            else { showTab('write'); body.focus(); }
        },
        onUpload: () => picker.click(),
        onPick: choose,
    });
    function fill(html) {
        const box = document.createElement('div'); box.innerHTML = html;
        const title = box.querySelector(':scope > h1');
        title?.remove();
        const text = document.createElement('div'); text.className = 'log-page-body';
        text.append(...box.childNodes);
        preview.replaceChildren(...(title ? [title] : []), text);
    }
    function showTab(name) {
        const isPreview = name === 'preview', isSet = name === 'settings';
        if (isPreview && !previewing()) preview.style.setProperty('--log-preview-height', Math.max(body.offsetHeight, 320) + 'px');
        preview.hidden = !isPreview;
        if (settingsPane) settingsPane.hidden = !isSet;
        form.classList.toggle('is-previewing', isPreview);
        form.classList.toggle('is-settings', isSet);
        previewButton.setAttribute('aria-pressed', String(isPreview));
        tabBar.select(name);
        if (isPreview && !wide.matches && !sheet.open) {
            preview.classList.replace('log-page-preview', 'log-post'); preview.classList.add('log-page');
            $('.log-preview-sheet-body', sheet).append(preview);
            document.documentElement.classList.add('log-preview-open');
            sheet.show(); sheet.scrollTop = 0;
            $('[data-preview-close]', sheet).focus({ preventScroll: true });
        } else if (!isPreview && sheet.open) sheet.close();
        if (name === 'write') placeMarks();
        awayCheck();
    }
    const showPreview = on => showTab(on ? 'preview' : 'write');
    async function openPreview() {
        const data = new FormData(); data.set('do', 'log_page_preview'); data.set('title', form.elements.title.value); data.set('body', compose());
        say(t('プレビューを作っています…'));
        try {
            const { html } = await send(data);
            fill(html); showTab('preview');
            window.NagiSwipe?.init();
            window.NagiLogEmbeds?.load?.(preview);
            window.NagiLogPlayers?.load?.(preview);
            window.NagiLogCode?.init?.(preview);
            window.NagiLogMermaid?.init?.(preview);
            say(t('プレビューです。公開ページでは、ページの幅の設定に合わせて表示します。'));
        } catch (e) { say(e.message, true); }
    }
    sheet.addEventListener('close', () => {
        preview.classList.replace('log-post', 'log-page-preview'); preview.classList.remove('log-page');
        document.documentElement.classList.remove('log-preview-open');
        previewHome.after(preview);
        if (wide.matches) return;
        if (previewing()) showTab('write');
        previewButton.focus({ preventScroll: true });
    });
    $('[data-preview-close]', sheet).addEventListener('click', () => sheet.close());
    sheet.addEventListener('keydown', e => {
        if (e.defaultPrevented || window.NagiSwipe?.isOpen || document.querySelector('.nm-viewer:not([hidden])')) return;
        if (e.key === 'Escape') { e.preventDefault(); sheet.close(); return; }
        if (e.key !== 'Tab') return;
        const focusable = $$('a[href],button:not(:disabled),input,summary,iframe,[tabindex]:not([tabindex="-1"])', sheet).filter(el => el.getClientRects().length);
        const first = focusable[0], last = focusable.at(-1);
        if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
        else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
    });
    previewButton.addEventListener('click', () => { if (previewing()) showTab('write'); else openPreview(); });
    // Summary bar under the title: opens ページ設定 and reflects live edits.
    summaryBtn?.addEventListener('click', () => {
        if (inSettings()) { showTab('write'); body.focus(); }
        else { showTab('settings'); settingsPane?.querySelector('input')?.focus(); }
    });
    function updateSummary() {
        if (!summaryBtn) return;
        const slugInput = form.elements.slug;
        const slugPrefix = slugInput?.previousElementSibling?.textContent || './';
        const slugVal = (slugInput?.value || '').trim();
        $('[data-summary-slug]', summaryBtn).textContent = slugVal ? slugPrefix + slugVal : t('URL名：自動');
        const checked = form.querySelector('input[name="layout"]:checked');
        const layoutName = checked?.closest('label')?.querySelector('b')?.textContent || '';
        if (layoutName) $('[data-summary-layout]', summaryBtn).textContent = layoutName;
        const lockEl = $('[data-summary-lock]', summaryBtn);
        if (lockEl) lockEl.hidden = !form.elements.lock?.checked;
    }
    settingsPane?.addEventListener('input', updateSummary);
    settingsPane?.addEventListener('change', updateSummary);

    // --- 本文へ beside the heading (a PC or sideways) ---
    let bodySeen = true;
    function awayCheck() {
        if (!toBody) return;
        toBody.hidden = !wide.matches;
        const away = previewing() || inSettings() || (!!card.dataset.dock && $('[data-dock-pane="page"]', dock).hidden) || !bodySeen;
        toBody.classList.toggle('is-away', away);
    }
    if (toBody && 'IntersectionObserver' in window) new IntersectionObserver(entries => { bodySeen = entries.at(-1).isIntersecting; awayCheck(); }, { threshold: 0.2 }).observe(body);
    toBody?.addEventListener('click', () => {
        const [from, to] = selection;
        showTab('write');
        if (card.dataset.dock) dockTab('page');
        const at = body.getBoundingClientRect();
        if (at.top < 8 || at.top > window.innerHeight - 160) tabsRow.scrollIntoView({ block: 'start', behavior: reduce.matches ? 'auto' : 'smooth' });
        body.focus({ preventScroll: true }); body.setSelectionRange(from, to);
        awayCheck();
    });

    // --- The tool row scrolls sideways when it does not fit ---
    function toolsHint() {
        const rest = tools.scrollWidth - tools.clientWidth;
        toolsScroll.classList.toggle('can-start', tools.scrollLeft > 2);
        toolsScroll.classList.toggle('can-end', rest > 2 && tools.scrollLeft < rest - 2);
    }
    tools.addEventListener('scroll', toolsHint, { passive: true });
    if ('ResizeObserver' in window) new ResizeObserver(toolsHint).observe(tools);
    $$('[data-tools-step]', toolsScroll).forEach(button => button.addEventListener('click', () => {
        tools.scrollBy({ left: +button.dataset.toolsStep * tools.clientWidth * 0.7, behavior: reduce.matches ? 'auto' : 'smooth' });
    }));

    // --- The share image (OGP) in the page settings: drop or choose one picture; without one the server uses the body's first ---
    const og = $('[data-og-field]', form);
    if (og) {
        const ogInput = $('[data-og-input]', og), ogDrop = $('[data-og-drop]', og), ogImg = $('[data-og-img]', og), ogEmpty = $('[data-og-empty]', og);
        const ogFile = $('[data-og-file]', og), ogRemove = $('[data-og-remove]', og), ogStatus = $('[data-og-status]', og);
        const ogTypes = /^image\/(jpeg|png|webp|gif|avif|bmp)$/;
        const ogShow = (id, thumb) => {
            ogInput.value = id;
            ogImg.hidden = !id; if (id) ogImg.src = thumb; else ogImg.removeAttribute('src');
            ogEmpty.hidden = !!id; ogRemove.hidden = !id; ogDrop.classList.toggle('has-image', !!id);
            dirty = true;
        };
        async function ogUpload(files) {
            const file = Array.from(files || []).find(f => ogTypes.test(f.type));
            if (!file) { ogStatus.textContent = t('JPEG・PNG・WebPなどの画像を選んでください（SVGは使えません）。'); return; }
            if (saving) return;
            uploading++; ogDrop.classList.add('is-busy'); ogStatus.textContent = t('{name} を送っています…', { name: file.name });
            try {
                const media = await uploadOne(file);
                ogShow(media.id, adminUrl(media.thumb));
                ogStatus.textContent = t('OGP画像にしました。保存すると反映されます。');
                if (dockList.loaded && !dockList.search.value) dockList.load(true);
            } catch (e) { ogStatus.textContent = t('{name}：{message}', { name: file.name, message: e.message }); }
            finally { uploading--; ogDrop.classList.remove('is-busy'); }
        }
        $('[data-og-choose]', og).addEventListener('click', () => ogFile.click());
        ogFile.addEventListener('change', () => { ogUpload(ogFile.files); ogFile.value = ''; });
        ogRemove.addEventListener('click', () => { ogShow('', ''); ogStatus.textContent = t('外しました。保存すると、本文の最初の画像を使います。'); });
        let ogDepth = 0;
        ogDrop.addEventListener('dragenter', e => { if (hasFiles(e)) { ogDepth++; ogDrop.classList.add('is-over'); } });
        ogDrop.addEventListener('dragleave', e => { if (hasFiles(e) && --ogDepth <= 0) { ogDepth = 0; ogDrop.classList.remove('is-over'); } });
        ogDrop.addEventListener('drop', e => {
            ogDepth = 0; ogDrop.classList.remove('is-over');
            if (pageDrag || !e.dataTransfer?.files.length) return;
            e.preventDefault(); ogUpload(e.dataTransfer.files);
        });
    }

    window.NagiLogTabs.bindViewport(card);
    wide.addEventListener('change', arrange);
    changed(false);
    arrange();
    // Save
    let saved = null;
    function savedDialog(result, published) {
        const el = (tag, className, text) => { const n = document.createElement(tag); if (className) n.className = className; if (text) n.textContent = text; return n; };
        const link = (text, href, className) => { const a = el('a', className, text); a.href = href; return a; };
        saved = el('dialog', 'log-saved-dialog');
        saved.setAttribute('aria-labelledby', 'log-saved-title');
        const draftOnly = !!result.draft_only;
        const heading = el('h2', '', published ? t('保存しました。ページを見ますか？') : (draftOnly ? t('下書きを保存しました（公開中のページはそのまま）') : t('下書きを保存しました'))); heading.id = 'log-saved-title';
        const lead = el('p', '', published ? t('公開ページで、編集した固定ページを確認できます。') : (draftOnly ? t('公開中のページにはまだ反映されていません。「公開して保存」を押すと公開中のページに上書き反映されます。') : t('下書きは公開ページに出ないため、続けて編集するか一覧に戻ってください。')));
        const editUrl = adminUrl(result.redirect || ('index.php?p=log_page&id=' + encodeURIComponent(result.id)));
        const listUrl = adminUrl(result.list || 'index.php?p=log_pages');
        const view = (published || draftOnly) && result.url ? link(draftOnly ? t('公開中のページを見る') : t('ページを見る'), adminUrl(result.url), published ? 'btn primary' : 'btn') : null;
        const actions = el('div', 'log-saved-dialog-actions');
        actions.append(link(t('続けて編集する'), editUrl, 'btn'), link(t('一覧に戻る'), listUrl, published ? 'btn' : 'btn primary'));
        if (view) actions.append(view);
        saved.append(heading, lead, actions);
        // Escape closes the dialog; the form holds the old revision, so reopen the editor.
        saved.addEventListener('cancel', e => { e.preventDefault(); location.replace(editUrl); });
        document.body.append(saved);
        say(published ? t('保存しました。') : t('下書きを保存しました。'));
        saved.showModal();
        (view || actions.lastElementChild).focus();
    }
    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (saving) return;
        if (uploading) { say(t('メディアの追加が終わってから保存してください。'), true); return; }
        if (!form.checkValidity()) {
            const invalid = form.querySelector(':invalid');
            if (invalid && settingsPane?.contains(invalid)) showTab('settings');
            form.reportValidity();
            return;
        }
        const data = new FormData(form);
        data.set('status', event.submitter?.value || 'draft');
        data.set('body', compose());
        saving = true; form.inert = true; say(t('保存しています…'));
        try {
            const result = await send(data);
            dirty = false;
            savedDialog(result, data.get('status') === 'published');
        } catch (e) { saving = false; say(e.message + ' ' + t('入力した内容はこの画面に残っています。'), true); }
        finally { form.inert = false; }
    });
})();
