#!/usr/bin/env python3
"""The top page's header slider in a browser (viewer/log-hero.js), Chromium (PC) and WebKit (iPhone).

Buttons, dots, the arrow keys (inside the slider and on the page), dragging with a mouse (and a drag not opening the
link), the pause button, the automatic advance and its stops, reduced motion, inert slides, swiping on a phone,
and no sideways scrolling of the page. Screenshots go to manga/dev/results/hero-shots/.
Usage: python manga/dev/log_hero_browser_test.py
"""
import json, secrets, sys
from pathlib import Path
ROOT = next(p for p in Path(__file__).resolve().parents if (p / 'manga/server').is_dir())
sys.path.insert(0, str(ROOT / 'manga/dev'))
if hasattr(sys.stdout, 'reconfigure'): sys.stdout.reconfigure(encoding='utf-8')
import attack_test as h
import log_test as base
from playwright.sync_api import sync_playwright

PORT = 5494
URL = f'http://{h.HOST}:{PORT}/'
SHOTS = base.RESULTS / 'hero-shots'
CUR = "(() => { const t = document.querySelector('.log-hero-track'); return Math.round(t.scrollLeft / t.clientWidth); })()"
OPEN = "[...document.querySelectorAll('.log-hero-slide')].map(s => s.inert ? 0 : 1).join('')"
DOT = "[...document.querySelectorAll('.log-hero-dot')].findIndex(d => d.getAttribute('aria-current') === 'true')"
checks = []
def check(name, ok):
    checks.append((name, bool(ok))); print(f"[{'PASS' if ok else 'FAIL'}] {name}", flush=True)


def setup():
    c, csrf, _ = base.install(PORT)
    def post(data, files=None, headers=None): return c.post('/admin/index.php', {'csrf': csrf, **data}, files=files, headers=headers)
    post({'do': 'settings_save_all', 'tab': 'log', 'sections[]': 'log_preferences', 'visibility': 'public', 'posts_per_page': '10', 'pager_form': '1', 'pager': 'numbers', 'pager_status': '1', 'post_nav': '1'}, headers={'Accept': 'application/json'})
    target = json.loads(post(base.payload('リンク先の記事\n本文')).text)['id']
    data = {'do': 'settings_save_all', 'tab': 'log', 'sections[]': 'log_hero', 'hero_enabled': '1', 'hero_height': 'normal', 'hero_quality': 'normal', 'hero_autoplay': '4'}
    files = {}
    for i in range(3):
        data.update({f'hero_slides[{i}][row]': str(i), f'hero_slides[{i}][alt]': f'{i + 1}枚目', f'hero_slides[{i}][title]': f'見出し{i + 1}', f'hero_slides[{i}][link]': 'url' if i == 0 else 'none'})
        files[f'hero_media_{i}'] = (f's{i}.png', h.png(1600, 700, seed=20 + i), 'image/png')
    data['hero_slides[0][url]'] = './' + target
    r = post(data, files=files, headers={'Accept': 'application/json'})
    return json.loads(r.text).get('ok') is True, target


def settle(page):
    # Wait until the smooth scroll has ended and the dots have stopped moving.
    page.wait_for_timeout(1500)


def press(page, selector):
    """Click where the element is now, without Playwright scrolling the page to reach a moving target."""
    box = page.locator(selector).bounding_box()
    page.mouse.click(box['x'] + box['width'] / 2, box['y'] + box['height'] / 2)


def pc(pw, target):
    # Classic scrollbars, as on Windows: an overlay scrollbar would hide a slider bar that should not be there.
    b = pw.chromium.launch(args=['--disable-features=OverlayScrollbar'])
    page = b.new_page(viewport={'width': 1440, 'height': 900})
    errors = []; page.on('pageerror', lambda e: errors.append(str(e)))
    page.goto(URL, wait_until='networkidle'); settle(page)
    check('PC：ボタンが出る', page.locator('.log-hero-controls').is_visible())
    check('PC：スライダーにスクロールバーを出さない', page.evaluate("(() => { const t = document.querySelector('.log-hero-track'); return t.offsetHeight - t.clientHeight; })()") == 0)
    check('PC：見えているスライドだけ操作できる（inert）', page.evaluate(OPEN) == '100' and page.evaluate(DOT) == 0)
    page.screenshot(path=str(SHOTS / 'pc.png'))
    page.click('.log-hero-next'); settle(page)
    check('PC：次へ', page.evaluate(CUR) == 1 and page.evaluate(OPEN) == '010' and page.evaluate(DOT) == 1)
    page.click('.log-hero-prev'); settle(page)
    check('PC：前へ', page.evaluate(CUR) == 0)
    page.click('.log-hero-prev'); settle(page)
    check('PC：最初から前へで最後へ', page.evaluate(CUR) == 2)
    press(page, '.log-hero-dot >> nth=1'); settle(page)
    check('PC：点の目印', page.evaluate(CUR) == 1)
    page.evaluate('document.activeElement.blur()'); page.mouse.move(2, 2)
    page.keyboard.press('ArrowRight'); settle(page)
    check('PC：ページの上で右矢印', page.evaluate(CUR) == 2)
    page.focus('.log-hero-track'); page.keyboard.press('ArrowLeft'); settle(page)
    check('PC：スライダーの中で左矢印', page.evaluate(CUR) == 1)
    page.evaluate('document.activeElement.blur()')
    press(page, '.log-hero-dot >> nth=0'); settle(page)
    box = page.locator('.log-hero-track').bounding_box(); y = box['y'] + box['height'] * 0.4
    page.mouse.move(box['x'] + box['width'] * 0.7, y); page.mouse.down()
    for k in range(1, 11): page.mouse.move(box['x'] + box['width'] * (0.7 - 0.04 * k), y)
    page.mouse.up(); settle(page)
    check('PC：マウスで左へ引っぱると次へ', page.evaluate(CUR) == 1)
    press(page, '.log-hero-dot >> nth=0'); settle(page)
    page.mouse.move(box['x'] + box['width'] * 0.3, y); page.mouse.down()
    for k in range(1, 11): page.mouse.move(box['x'] + box['width'] * (0.3 + 0.04 * k), y)
    page.mouse.up(); settle(page)
    check('PC：リンクのスライドを引っぱってもリンクは開かない', page.url == URL)
    press(page, '.log-hero-dot >> nth=0'); settle(page)
    page.click('.log-hero-slide >> nth=0', position={'x': 200, 'y': 120}); page.wait_for_load_state('networkidle')
    check('PC：クリックならリンクを開く', page.url.rstrip('/').endswith(target))
    page.goto(URL, wait_until='networkidle'); settle(page)
    page.mouse.move(2, 2); page.evaluate('document.activeElement.blur()')
    at = page.evaluate(CUR); page.wait_for_timeout(5200)
    check('PC：自動で次へ進む', page.evaluate(CUR) == (at + 1) % 3)
    box = page.locator('.log-hero-track').bounding_box()
    page.mouse.move(box['x'] + 100, box['y'] + 100); at = page.evaluate(CUR); page.wait_for_timeout(5200)
    check('PC：マウスを乗せている間は止まる', page.evaluate(CUR) == at)
    page.mouse.move(2, 2)
    page.click('.log-hero-pause'); page.mouse.move(2, 2); page.evaluate('document.activeElement.blur()')
    state = page.evaluate("[document.querySelector('.log-hero').classList.contains('is-paused'), document.querySelector('.log-hero-pause').getAttribute('aria-pressed')]")
    at = page.evaluate(CUR); page.wait_for_timeout(5200)
    check('PC：一時停止ボタンで止まったまま', state == [True, 'true'] and page.evaluate(CUR) == at)
    check('PC：ページが横にはみ出さない', not page.evaluate('document.documentElement.scrollWidth > innerWidth'))
    check('PC：エラーなし', errors == [])
    b.close()
    b = pw.chromium.launch()
    ctx = b.new_context(viewport={'width': 1440, 'height': 900}, reduced_motion='reduce')
    page = ctx.new_page(); page.goto(URL, wait_until='networkidle'); page.mouse.move(2, 2); page.wait_for_timeout(5200)
    check('動きを減らす設定では自動送りしない', page.evaluate(CUR) == 0 and page.evaluate("document.querySelector('.log-hero').classList.contains('is-paused')"))
    b.close()


def phone(pw):
    b = pw.webkit.launch()
    ctx = b.new_context(**pw.devices['iPhone 13'])
    page = ctx.new_page(); page.goto(URL, wait_until='networkidle'); settle(page)
    page.screenshot(path=str(SHOTS / 'phone.png'))
    check('iPhone：ボタンが画像の下に出る', page.evaluate("(() => { const c = document.querySelector('.log-hero-controls').getBoundingClientRect(), t = document.querySelector('.log-hero-track').getBoundingClientRect(); return c.top >= t.bottom; })()"))
    page.tap('.log-hero-pause')
    page.evaluate("document.querySelector('.log-hero-track').scrollBy({left: document.querySelector('.log-hero-track').clientWidth})"); settle(page)
    check('iPhone：横に払うと1枚進む', page.evaluate(CUR) == 1 and page.evaluate(DOT) == 1)
    page.tap('.log-hero-next'); settle(page)
    check('iPhone：次へ', page.evaluate(CUR) == 2)
    check('iPhone：ページが横にはみ出さない', not page.evaluate('document.documentElement.scrollWidth > innerWidth'))
    b.close()


def main():
    root = base.RESULTS / ('hero-browser-' + secrets.token_hex(4)); root.mkdir(parents=True)
    SHOTS.mkdir(parents=True, exist_ok=True)
    site = root / 'site'
    h.copy_server(site, ROOT / 'manga/server')
    process = base.start(site, PORT)
    try:
        ok, target = setup()
        check('3枚のスライダーを用意', ok)
        with sync_playwright() as pw:
            pc(pw, target)
            phone(pw)
    finally:
        process.terminate(); process.wait(timeout=10)
    passed = sum(ok for _, ok in checks)
    print(f"\n{passed} / {len(checks)} passed")
    raise SystemExit(0 if passed == len(checks) else 1)


if __name__ == '__main__':
    main()
