/* The outfit page's colour pickers (lib/log-outfit.php nl_outfit_colors_card): they keep one marked block in the CSS. MIT License (c) 2026 Lichiphen. */
(() => {
    const card = document.querySelector('[data-outfit-colors]');
    const text = document.querySelector('[data-css-text]');
    if (!card || !text) return;
    const START = '/* 色（色選びの画面が書き換えます） */';
    const END = '/* 色ここまで */';
    const defaults = JSON.parse(card.dataset.defaults || '{}')[card.dataset.theme] || {};
    const rows = [...card.querySelectorAll('[data-color-var]')];
    // Stronger than a theme's own html[data-log-theme] rules, even ones written further down by hand.
    const SELECTOR = 'html[data-log-theme][data-log-outfit]';
    let writing = false;
    const hex = v => /^#[0-9a-f]{6}$/i.test(v) ? v.toLowerCase() : (/^#[0-9a-f]{3}$/i.test(v) ? '#' + v.slice(1).replace(/./g, c => c + c).toLowerCase() : '');

    const OURS = rows.map(r => r.dataset.colorVar);
    /** Where the block is: [start, end] around both marks, null when there is none, false when its marks are broken. */
    const where = css => {
        const a = css.indexOf(START), b = a < 0 ? -1 : css.indexOf(END, a + START.length);
        if (a < 0) return css.includes(END) ? false : null;
        if (b < 0 || css.indexOf(START, a + 1) >= 0) return false;
        return [a, b + END.length];
    };
    /** The block's values as written in the CSS: { '--log-accent': '#ff0080', … } */
    const readBlock = () => {
        const at = where(text.value), out = {};
        if (!at) return out;
        for (const m of text.value.slice(at[0], at[1]).matchAll(/(--log-[a-z-]+)\s*:\s*(#(?:[0-9a-fA-F]{6}|[0-9a-fA-F]{3}))\s*;/g)) out[m[1]] = hex(m[2]);
        return out;
    };
    const writeBlock = values => {
        const css = text.value, at = where(css);
        const broken = card.querySelector('[data-color-broken]');
        broken.hidden = at !== false;
        // A block whose marks were edited by hand is left alone: rewriting it could swallow the CSS around it.
        if (at === false) return;
        // Lines in the block other than the nine colours (written there by hand) are kept.
        const kept = at ? text.value.slice(at[0], at[1]).split('\n').filter(l => /^\s*--[\w-]+\s*:/.test(l) && !OURS.includes(l.trim().split(':')[0].trim())).map(l => '  ' + l.trim()) : [];
        const lines = [...Object.entries(values).filter(([k, v]) => v && v !== defaults[k]).map(([k, v]) => `  ${k}: ${v};`), ...kept];
        const block = lines.length ? `${START}\n${SELECTOR} {\n${lines.join('\n')}\n}\n${END}` : '';
        let next;
        if (at) next = css.slice(0, at[0]) + block + (block ? css.slice(at[1]) : css.slice(at[1]).replace(/^\n/, ''));
        else next = block ? block + '\n' + css : css;
        if (next === css) return;
        writing = true;
        text.value = next;
        // The editor (css-editor.js) redraws its colours and marks the text unsaved.
        text.dispatchEvent(new Event('input', { bubbles: true }));
        writing = false;
    };
    const current = () => Object.fromEntries(rows.map(r => [r.dataset.colorVar, hex(r.querySelector('[data-color-text]').value) || defaults[r.dataset.colorVar]]));

    // Contrast (WCAG): text on its background 4.5, the accent against the card 3.
    const lum = h => { const c = [1, 3, 5].map(i => parseInt(h.slice(i, i + 2), 16) / 255).map(v => v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4); return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2]; };
    const ratio = (a, b) => { const [x, y] = [lum(a), lum(b)].sort((p, q) => q - p); return (x + 0.05) / (y + 0.05); };
    const name = v => rows.find(r => r.dataset.colorVar === v)?.querySelector('span')?.firstChild?.textContent.trim() || v;
    const PAIRS = [['--log-text', '--log-bg', 4.5], ['--log-text', '--log-card', 4.5], ['--log-muted', '--log-card', 4.5], ['--log-on-accent', '--log-accent', 4.5], ['--log-accent', '--log-card', 3]];
    const contrast = () => {
        const v = current(), list = card.querySelector('[data-color-contrast]');
        list.replaceChildren(...PAIRS.filter(([a, b]) => v[a] && v[b]).map(([a, b, need]) => {
            const r = ratio(v[a], v[b]), li = document.createElement('li');
            li.textContent = card.dataset.labelRatio.replace('{a}', name(a)).replace('{b}', name(b)).replace('{ratio}', r.toFixed(2));
            if (r < need) { li.className = 'is-low'; li.append(' — ' + card.dataset.labelLow); }
            return li;
        }));
    };
    const show = () => {
        card.querySelector('[data-color-broken]').hidden = where(text.value) !== false;
        const block = readBlock();
        for (const r of rows) {
            const v = block[r.dataset.colorVar] || defaults[r.dataset.colorVar] || '#000000';
            r.querySelector('[data-color-pick]').value = v;
            r.querySelector('[data-color-text]').value = v;
            r.classList.toggle('is-changed', !!block[r.dataset.colorVar] && block[r.dataset.colorVar] !== defaults[r.dataset.colorVar]);
        }
        contrast();
    };
    for (const r of rows) {
        const pick = r.querySelector('[data-color-pick]'), field = r.querySelector('[data-color-text]');
        pick.addEventListener('input', () => { field.value = pick.value; writeBlock(current()); r.classList.toggle('is-changed', pick.value !== defaults[r.dataset.colorVar]); contrast(); });
        field.addEventListener('change', () => { const v = hex(field.value); if (!v) { field.value = pick.value; return; } pick.value = v; field.value = v; writeBlock(current()); show(); });
        r.querySelector('[data-color-reset]').addEventListener('click', () => { field.value = defaults[r.dataset.colorVar] || ''; writeBlock(current()); show(); });
    }
    // Hand edits of the block (or a file dropped in) show in the pickers.
    text.addEventListener('input', () => { if (!writing) show(); });
    show();
})();
