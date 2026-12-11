/* The top page's header image as a slider (lib/log-hero.php): buttons, dots, arrow keys, mouse dragging and the automatic advance. MIT License (c) 2026 Lichiphen. */
/*
 * Without this file the slides still scroll sideways one at a time (CSS scroll snapping): touch screens swipe natively.
 * This adds what CSS cannot: the buttons and dots, dragging with a mouse, the arrow keys, and moving on by itself.
 * The automatic advance stops while the pointer is over the slider, while something in it has focus, while the tab is
 * hidden, after the reader presses the pause button, and from the start on devices that ask for less motion.
 */
(() => {
    'use strict';
    const root = document.querySelector('.log-hero.is-slider');
    if (!root) return;
    const track = root.querySelector('.log-hero-track');
    const slides = [...track.children];
    const controls = root.querySelector('.log-hero-controls');
    const pause = root.querySelector('.log-hero-pause');
    const dots = [...root.querySelectorAll('.log-hero-dot')];
    const n = slides.length;
    if (!track || n < 2) return;
    const reduce = window.matchMedia('(prefers-reduced-motion: reduce)');
    const seconds = Number(root.dataset.heroAutoplay) || 0;
    let index = 0, userPaused = reduce.matches, hover = false, focused = false, timer = 0, settle = 0;

    controls.hidden = false;
    // Keyboard users can reach the slides with Tab and move them with the arrow keys.
    track.tabIndex = 0;

    const width = () => track.clientWidth || 1;
    const current = () => Math.max(0, Math.min(n - 1, Math.round(track.scrollLeft / width())));
    /** Only the slide in view can be read or reached with Tab. */
    function mark() {
        index = current();
        slides.forEach((slide, i) => { slide.inert = i !== index; });
        dots.forEach((dot, i) => { if (i === index) dot.setAttribute('aria-current', 'true'); else dot.removeAttribute('aria-current'); });
    }
    function go(i, byHand) {
        const to = (i % n + n) % n;
        // Read aloud only when the reader moved it; a slide changing by itself stays quiet.
        track.setAttribute('aria-live', byHand ? 'polite' : 'off');
        track.scrollTo({ left: to * width(), behavior: reduce.matches ? 'auto' : 'smooth' });
        if (byHand) restart();
    }
    function setPaused(on) {
        userPaused = on;
        root.classList.toggle('is-paused', on);
        if (!pause) return;
        pause.setAttribute('aria-pressed', on ? 'true' : 'false');
        pause.setAttribute('aria-label', on ? root.dataset.labelPlay : root.dataset.labelPause);
    }
    function tick() {
        if (userPaused || hover || focused || dragging || document.hidden) return;
        go(index + 1, false);
    }
    function restart() {
        if (!seconds) return;
        clearInterval(timer);
        timer = setInterval(tick, seconds * 1000);
    }

    track.addEventListener('scroll', () => { clearTimeout(settle); settle = setTimeout(mark, 90); }, { passive: true });
    if ('onscrollend' in window) track.addEventListener('scrollend', mark);
    window.addEventListener('resize', () => { track.scrollTo({ left: index * width(), behavior: 'auto' }); });

    root.querySelector('.log-hero-prev').addEventListener('click', () => go(index - 1, true));
    root.querySelector('.log-hero-next').addEventListener('click', () => go(index + 1, true));
    dots.forEach((dot, i) => dot.addEventListener('click', () => go(i, true)));
    if (pause) pause.addEventListener('click', () => { setPaused(!userPaused); restart(); });

    // The arrow keys: inside the slider, or anywhere on the page while nothing else has focus and the slider is in view.
    let inView = false;
    if ('IntersectionObserver' in window) new IntersectionObserver(entries => { inView = entries[0].intersectionRatio >= 0.5; }, { threshold: [0, 0.5, 1] }).observe(track);
    document.addEventListener('keydown', e => {
        if (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight' || e.altKey || e.ctrlKey || e.metaKey || e.shiftKey) return;
        const active = document.activeElement;
        const inside = root.contains(active);
        if (!inside && !(inView && (!active || active === document.body))) return;
        if (inside && active.matches('input, select, textarea')) return;
        if (document.querySelector('.log-menu-open, dialog[open]')) return;
        e.preventDefault();
        go(index + (e.key === 'ArrowRight' ? 1 : -1), true);
    });

    // A swipe with a finger is the reader's move too: the automatic advance waits a full interval after it.
    track.addEventListener('touchstart', restart, { passive: true });
    root.addEventListener('pointerenter', e => { if (e.pointerType === 'mouse') hover = true; });
    root.addEventListener('pointerleave', e => { if (e.pointerType === 'mouse') hover = false; });
    root.addEventListener('focusin', () => { focused = true; });
    root.addEventListener('focusout', e => { if (!root.contains(e.relatedTarget)) focused = false; });

    // Dragging with a mouse (touch screens already swipe). A drag is not a click: the link or the picture does not open.
    let dragging = false, moved = false, startX = 0, startLeft = 0, pointer = -1;
    track.addEventListener('pointerdown', e => {
        if (e.pointerType !== 'mouse' || e.button !== 0) return;
        dragging = true; moved = false; startX = e.clientX; startLeft = track.scrollLeft; pointer = e.pointerId;
    });
    track.addEventListener('pointermove', e => {
        if (!dragging || e.pointerId !== pointer) return;
        const dx = e.clientX - startX;
        if (!moved && Math.abs(dx) < 6) return;
        if (!moved) { moved = true; track.setPointerCapture(pointer); root.classList.add('is-dragging'); }
        track.scrollLeft = startLeft - dx;
    });
    const drop = e => {
        if (!dragging || e.pointerId !== pointer) return;
        dragging = false;
        if (!moved) return;
        root.classList.remove('is-dragging');
        if (track.hasPointerCapture(pointer)) track.releasePointerCapture(pointer);
        const dx = e.clientX - startX, from = Math.round(startLeft / width());
        go(Math.abs(dx) > width() * 0.15 ? from + (dx < 0 ? 1 : -1) : from, true);
    };
    track.addEventListener('pointerup', drop);
    track.addEventListener('pointercancel', drop);
    track.addEventListener('click', e => { if (moved) { e.preventDefault(); e.stopImmediatePropagation(); moved = false; } }, true);
    track.addEventListener('dragstart', e => e.preventDefault());

    reduce.addEventListener?.('change', () => { if (reduce.matches) setPaused(true); });
    setPaused(userPaused);
    mark();
    restart();
})();
