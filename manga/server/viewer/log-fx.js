/*
 * Effects for the LOG's pages. Every page loads this file (log.php); the outfit (or the additional CSS) picks and tunes
 * the effects with CSS custom properties on html, and an outfit itself never carries a script.
 * MIT License (c) 2026 Lichiphen.
 *
 * Shapes, for every part below: dot, square, star, petal, spark, heart or snow (one is picked for each piece).
 * Colours: a comma list, picked at random; without one, the theme's accent.
 *
 * Tap: where a reader clicks or touches, rings spread like a drop falling on water, in the theme's accent. This is
 * on for every theme and outfit unless turned off.
 *   --log-tap: ripple particles;          ripple, particles, or both; none turns it off (unset: ripple)
 *   --log-tap-colors                      the first colour draws the rings, the second the glint of the drop
 *   --log-tap-ripple: 72px;               how wide the rings spread (24px–160px)
 *   --log-tap-rings: 3;                   how many rings (1–3); 0 leaves only the drop
 *   --log-tap-shape / --log-tap-count (1–24, 10) / --log-tap-size (4px–24px, 8px)   the particles
 *
 * Fall: pieces drifting down behind the posts, swaying as they go (seen in the margins and gaps, never over the text).
 *   --log-fall: petal;                    the shapes (none turns it off)
 *   --log-fall-colors / --log-fall-count (1–40, 16; at most 10 on a phone) / --log-fall-size (4px–28px, 10px)
 *   --log-fall-speed: 14s;                the time one piece takes to cross the screen (6s–40s)
 *
 * Trail: a short tail of pieces behind the mouse pointer (mice and pens only, never touch).
 *   --log-trail: dot;                     the shapes (none turns it off)
 *   --log-trail-colors / --log-trail-size (3px–16px, 6px)
 *
 * Reveal: posts, tiles and side widgets ease in as they scroll into view.
 *   --log-reveal: rise;                   rise, fade or zoom (none turns it off)
 *
 * Type: the site title is typed out once, letter by letter, with a blinking caret.
 *   --log-type: title;                    (none turns it off)
 *   --log-type-speed: 70ms;               the time for one letter (20ms–200ms)
 *
 * Nothing moves when the reader's system asks for less motion. Pieces are few and small, and each is removed when
 * its animation ends; falling pieces stop while the tab is hidden.
 */
(() => {
    'use strict';
    const root = document.documentElement;
    const calm = matchMedia('(prefers-reduced-motion: reduce)');
    const phone = matchMedia('(max-width: 720px)');
    const fine = matchMedia('(hover: hover) and (pointer: fine)');
    const SHAPES = ['dot', 'square', 'star', 'petal', 'spark', 'heart', 'snow'];
    const MAX_LIVE = 96;
    let layer = null, live = 0;

    // ---- reading the settings ----
    const css = () => getComputedStyle(root);
    const prop = (cs, name) => cs.getPropertyValue(name).trim().toLowerCase();
    const words = (cs, name) => prop(cs, name).split(/\s+/).filter(Boolean);
    const clamp = (v, lo, hi) => Math.min(hi, Math.max(lo, v));
    const num = (cs, name, fallback, lo, hi) => clamp(Number.parseFloat(cs.getPropertyValue(name)) || fallback, lo, hi);
    // A comma list that may hold rgb(…, …) and the like: split only at the top level.
    function colors(cs, name) {
        const text = cs.getPropertyValue(name);
        const out = []; let depth = 0, from = 0;
        for (let i = 0; i <= text.length; i++) {
            const ch = text[i];
            if (ch === '(') depth++;
            else if (ch === ')') depth = Math.max(0, depth - 1);
            else if ((ch === ',' || ch === undefined) && depth === 0) { const c = text.slice(from, i).trim(); if (c) out.push(c); from = i + 1; }
        }
        const list = out.filter(c => CSS.supports('color', c)).slice(0, 12);
        return list.length ? list : [cs.getPropertyValue('--log-accent').trim() || '#888'];
    }
    const shapes = (cs, name) => { const l = words(cs, name).filter(s => SHAPES.includes(s)); return l.length ? l : ['dot']; };
    const wants = (cs, name) => { const w = words(cs, name); return w.length > 0 && !w.includes('none'); };
    const pick = list => list[Math.floor(Math.random() * list.length)];

    // ---- one short-lived piece on the shared layer ----
    function piece(className, x, y, vars, life = 2000) {
        if (live >= MAX_LIVE) return null;
        if (!layer || !layer.isConnected) {
            layer = document.createElement('div');
            layer.className = 'log-fx-layer';
            layer.setAttribute('aria-hidden', 'true');
            document.body.append(layer);
        }
        const el = document.createElement('i');
        el.className = className;
        el.style.left = x + 'px'; el.style.top = y + 'px';
        for (const [k, v] of Object.entries(vars)) el.style.setProperty(k, v);
        live++;
        const done = () => { if (el.isConnected) { el.remove(); live--; } };
        el.addEventListener('animationend', done, {once: true});
        setTimeout(done, life);
        layer.append(el);
        return el;
    }

    // ---- tap ----
    document.addEventListener('pointerdown', event => {
        if (calm.matches || !event.isPrimary || (event.pointerType === 'mouse' && event.button !== 0)) return;
        const cs = css();
        const set = words(cs, '--log-tap'), kinds = set.length ? set : ['ripple'];
        const ripple = kinds.includes('ripple'), particles = kinds.includes('particles');
        if (!ripple && !particles) return;
        const list = colors(cs, '--log-tap-colors'), kindsOf = shapes(cs, '--log-tap-shape');
        const count = Math.round(num(cs, '--log-tap-count', 10, 1, 24)), base = num(cs, '--log-tap-size', 8, 4, 24);
        const x = event.clientX, y = event.clientY;
        if (ripple) {
            // A drop: a small bright bead where it lands, then up to three rings, each later, fainter and thinner.
            const wide = num(cs, '--log-tap-ripple', 72, 24, 160).toFixed(0) + 'px';
            const glint = list[1] || list[0];
            piece('log-fx-splash', x, y, {'--fx-color': list[0], '--fx-glint': glint});
            const asked = Number.parseFloat(cs.getPropertyValue('--log-tap-rings'));
            const rings = Number.isNaN(asked) ? 3 : Math.round(clamp(asked, 0, 3));
            for (let i = 0; i < rings; i++) piece('log-fx-ripple', x, y, {'--fx-color': list[0], '--fx-glint': glint, '--fx-wide': wide, '--fx-delay': (i * 150) + 'ms', '--fx-fade': (1 - i * .28).toFixed(2)});
        }
        if (!particles) return;
        for (let i = 0; i < count; i++) {
            const angle = (Math.PI * 2 * i) / count + (Math.random() - .5) * .8;
            const dist = 26 + Math.random() * 46;
            const size = base * (.6 + Math.random() * .7);
            if (!piece('log-fx-bit log-fx-burst is-' + pick(kindsOf), x, y, {
                '--fx-color': pick(list), '--fx-size': size.toFixed(1) + 'px',
                '--fx-x': (Math.cos(angle) * dist).toFixed(1) + 'px', '--fx-y': (Math.sin(angle) * dist).toFixed(1) + 'px',
                '--fx-fall': (14 + Math.random() * 26).toFixed(1) + 'px',
                '--fx-turn': ((Math.random() - .5) * 540).toFixed(0) + 'deg',
                '--fx-time': (620 + Math.random() * 420).toFixed(0) + 'ms',
            })) break;
        }
    }, {passive: true});

    // ---- trail ----
    let lastX = -99, lastY = -99, lastAt = 0;
    document.addEventListener('pointermove', event => {
        if (calm.matches || !fine.matches || event.pointerType === 'touch') return;
        const now = event.timeStamp;
        if (now - lastAt < 28 || Math.hypot(event.clientX - lastX, event.clientY - lastY) < 10) return;
        const cs = css();
        if (!wants(cs, '--log-trail')) return;
        lastAt = now; lastX = event.clientX; lastY = event.clientY;
        const size = num(cs, '--log-trail-size', 6, 3, 16) * (.7 + Math.random() * .5);
        piece('log-fx-bit log-fx-trail is-' + pick(shapes(cs, '--log-trail')), lastX, lastY, {
            '--fx-color': pick(colors(cs, '--log-trail-colors')), '--fx-size': size.toFixed(1) + 'px',
            '--fx-y': (6 + Math.random() * 10).toFixed(1) + 'px', '--fx-turn': ((Math.random() - .5) * 180).toFixed(0) + 'deg',
        }, 1200);
    }, {passive: true});

    // ---- fall ----
    // A fixed set of pieces, each looping forever from a random start; nothing is created after the first build,
    // so the cost stays flat however long the page is open.
    let fallBox = null;
    function buildFall() {
        if (fallBox) { fallBox.remove(); fallBox = null; }
        const cs = css();
        if (calm.matches || !wants(cs, '--log-fall')) return;
        const kindsOf = shapes(cs, '--log-fall'), list = colors(cs, '--log-fall-colors');
        const count = Math.round(Math.min(num(cs, '--log-fall-count', 16, 1, 40), phone.matches ? 10 : 40));
        const base = num(cs, '--log-fall-size', 10, 4, 28), speed = num(cs, '--log-fall-speed', 14, 6, 40);
        fallBox = document.createElement('div');
        fallBox.className = 'log-fx-fall';
        fallBox.setAttribute('aria-hidden', 'true');
        for (let i = 0; i < count; i++) {
            const time = speed * (.75 + Math.random() * .5);
            const drop = document.createElement('i');
            drop.className = 'log-fx-drop';
            drop.style.left = (Math.random() * 100).toFixed(2) + '%';
            drop.style.setProperty('--fx-time', time.toFixed(2) + 's');
            drop.style.setProperty('--fx-delay', (-Math.random() * time).toFixed(2) + 's');
            drop.style.setProperty('--fx-sway', ((10 + Math.random() * 36) * (Math.random() < .5 ? -1 : 1)).toFixed(0) + 'px');
            drop.style.setProperty('--fx-sway-time', (2.4 + Math.random() * 2.6).toFixed(2) + 's');
            const size = base * (.6 + Math.random() * .8);
            const bit = document.createElement('i');
            bit.className = 'log-fx-bit log-fx-spin is-' + pick(kindsOf);
            bit.style.setProperty('--fx-color', pick(list));
            bit.style.setProperty('--fx-size', size.toFixed(1) + 'px');
            bit.style.setProperty('--fx-spin-time', (3 + Math.random() * 5).toFixed(2) + 's');
            bit.style.opacity = (.55 + Math.random() * .45).toFixed(2);
            drop.append(bit);
            fallBox.append(drop);
        }
        document.body.append(fallBox);
    }
    document.addEventListener('visibilitychange', () => { if (fallBox) fallBox.classList.toggle('is-paused', document.hidden); });

    // ---- reveal ----
    function buildReveal() {
        const kind = words(css(), '--log-reveal').find(w => ['rise', 'fade', 'zoom'].includes(w));
        if (calm.matches || !kind || !('IntersectionObserver' in window)) return;
        const seen = new IntersectionObserver(entries => {
            for (const e of entries) if (e.isIntersecting) { e.target.classList.add('is-shown'); seen.unobserve(e.target); }
        }, {rootMargin: '0px 0px -8% 0px'});
        const fold = innerHeight;
        // A side column that scrolls inside itself never meets the window's edge: leave its blocks alone.
        const boxed = el => { for (let p = el.parentElement; p && p !== document.body; p = p.parentElement) if (p.scrollHeight > p.clientHeight + 1 && /auto|scroll|overlay/.test(getComputedStyle(p).overflowY)) return true; return false; };
        const waiting = [];
        for (const el of document.querySelectorAll('.log-site-main > .log-post, .log-site-main > .log-tiles > li, .log-sidebar .log-sidebar-block')) {
            // Only what is still below the fold: what the reader already sees never blinks.
            if (el.getBoundingClientRect().top < fold || boxed(el)) continue;
            el.classList.add('log-fx-reveal', 'is-' + kind);
            seen.observe(el);
            waiting.push(el);
        }
        // At the very end of the page everything is shown, so nothing can stay hidden.
        if (waiting.length) addEventListener('scroll', function end() {
            if (scrollY + innerHeight < document.documentElement.scrollHeight - 4) return;
            for (const el of waiting) el.classList.add('is-shown');
            removeEventListener('scroll', end);
        }, {passive: true});
    }

    // ---- type ----
    function buildType() {
        const cs = css();
        if (calm.matches || !words(cs, '--log-type').includes('title')) return;
        const link = document.querySelector('.log-site-title > a');
        // The words of a text title: the link itself, or its one span beside an avatar. A logo image stays as it is.
        const box = !link ? null : !link.children.length ? link
            : [...link.children].filter(c => c.tagName === 'SPAN').length === 1 ? link.querySelector(':scope > span') : null;
        if (!box || box.children.length || !box.textContent.trim()) return;
        const text = box.textContent;
        const step = num(cs, '--log-type-speed', 70, 20, 200);
        box.textContent = '';
        const said = document.createElement('span');
        said.className = 'log-fx-said';
        said.textContent = text;
        box.append(said);
        const chars = Array.from(text);
        chars.forEach((ch, i) => {
            const span = document.createElement('span');
            span.className = 'log-fx-char';
            span.setAttribute('aria-hidden', 'true');
            span.style.animationDelay = (i * step) + 'ms';
            span.textContent = ch;
            box.append(span);
        });
        box.classList.add('log-fx-typing');
        setTimeout(() => box.classList.add('is-typed'), chars.length * step + 1600);
    }

    function start() { buildFall(); buildReveal(); buildType(); }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start, {once: true});
    else start();
    // The reader turned "less motion" on or off, or the window crossed the phone width: rebuild the falling pieces.
    calm.addEventListener('change', buildFall);
    phone.addEventListener('change', buildFall);
})();
