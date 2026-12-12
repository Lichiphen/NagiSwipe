/* The outfit page's preview frame (lib/log-outfit.php nl_outfit_preview_card): width, page, and a reload after saving. MIT License (c) 2026 Lichiphen. */
(() => {
    const card = document.querySelector('[data-outfit-preview]');
    if (!card) return;
    const frame = card.querySelector('[data-preview-frame]');
    const stage = card.querySelector('[data-preview-stage]');
    const page = card.querySelector('[data-preview-page]');
    // A computer's width: the page is laid out at 1280px and scaled down to the card.
    const fit = () => {
        const phone = stage.classList.contains('is-phone');
        const scale = phone ? 1 : Math.min(1, stage.clientWidth / 1280);
        frame.style.transform = phone ? '' : `scale(${scale})`;
        frame.style.height = phone ? '' : `${Math.round(720 / scale)}px`;
    };
    new ResizeObserver(fit).observe(stage);
    const reload = () => {
        // The same page is loaded again (the saved CSS has a new address); another page is opened.
        const url = new URL(page.value, location.href).href;
        // After a link inside the frame was refused, its page belongs to no one: open the address again instead.
        try { if (frame.src === url && frame.contentWindow) frame.contentWindow.location.reload(); else frame.src = url; } catch { frame.src = 'about:blank'; frame.src = url; }
    };
    card.querySelectorAll('[data-preview-width]').forEach(button => button.addEventListener('click', () => {
        card.querySelectorAll('[data-preview-width]').forEach(b => b.setAttribute('aria-pressed', String(b === button)));
        stage.classList.toggle('is-phone', button.dataset.previewWidth === 'phone');
        fit();
    }));
    page.addEventListener('change', reload);
    card.querySelector('[data-preview-reload]').addEventListener('click', reload);
    document.addEventListener('css-saved', reload);
})();
