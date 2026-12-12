#!/usr/bin/env python3
"""Plugins (lib/plugins.php): safe loading, the public hooks, and the switches in Settings > 共通・安全 > プラグイン.

Broken plugins (an exception while loading, one inside a filter, a syntax error, a fatal error PHP cannot catch)
are stopped and the pages keep opening; Where: keeps admin and public plugins apart; Hooks-Version: newer than the core
is not loaded; log_slot is never asked for a place switched off; the owner's switches, stop-all and safe mode.
Usage: python manga/dev/log_plugins_test.py
"""
import argparse, json, re, secrets, socket, sys, urllib.parse
from pathlib import Path
parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument('--port', type=int, default=5444)
args = parser.parse_args()
ROOT = next(p for p in Path(__file__).resolve().parents if (p / 'manga/server').is_dir())
sys.path.insert(0, str(ROOT / 'manga/dev'))
import attack_test as h
import log_test as base
checks = []
def check(name, ok):
    checks.append((name, bool(ok))); print(f"[{'PASS' if ok else 'FAIL'}] {name}", flush=True)

HEAD = "<?php\n/*\n * Name: {name}\n * Description: test\n * Version: 1.0\n * Where: {where}\n{extra} */\nif (!defined('NAGIMANGA')) {{ http_response_code(404); exit; }}\n"
GOOD = HEAD.format(name='よいプラグイン', where='public', extra='') + """
nm_add_filter('log_head', fn($html) => $html . '<meta name="x-plugin" content="good">');
nm_add_filter('log_slot', fn($html, $slot, $where) => $html . '<p class="plg">P-' . $slot . '-' . $where . '</p>');
nm_add_filter('log_post_body', fn($html, $p) => $html . '<p class="plg-body">BODY-' . $p['id'] . '</p>');
"""
FILTER_THROWS = HEAD.format(name='フックで失敗', where='public', extra='') + "nm_add_filter('log_post_body', function ($html) { throw new RuntimeException('boom in filter'); });\n"
LOAD_THROWS = HEAD.format(name='読み込みで失敗', where='both', extra='') + "nm_add_filter('log_head', fn($h) => $h . '<meta name=\"x-half\" content=\"1\">');\nthrow new RuntimeException('boom on load');\n"
PARSE = HEAD.format(name='文法の誤り', where='public', extra='') + "function (\n"
FATAL = HEAD.format(name='致命的', where='public', extra='') + "function nm_config() {}\n"
NEWER = HEAD.format(name='新しすぎる', where='public', extra=' * Hooks-Version: 99\n') + "nm_add_filter('log_head', fn($h) => $h . '<meta name=\"x-newer\" content=\"1\">');\n"
ADMIN_ONLY = HEAD.format(name='管理画面だけ', where='admin', extra='') + "nm_add_filter('log_head', fn($h) => $h . '<meta name=\"x-admin-only\" content=\"1\">');\n"


def run(site, c, csrf):
    pub = h.Client(args.port)
    json_head = {'Accept': 'application/json'}
    plugins = site / 'plugins'
    def place(name, code): (plugins / name).write_text(code, encoding='utf-8')
    def stopped():
        f = site / 'data/plugins-stopped.php'
        return f.read_text(encoding='utf-8') if f.exists() else ''
    def post(data, files=None, headers=None): return c.post('/admin/index.php', {'csrf': csrf, **data}, files=files, headers=headers)
    def settings(section, data): return post({'do': 'settings_save_all', 'tab': 'common', 'sections[]': section, **data}, headers=json_head)
    def switches(on, all_off=False):
        shown = [p.name for p in sorted(plugins.glob('*.php'))]
        data = {'do': 'settings_save_all', 'tab': 'common', 'sections[]': 'plugins', 'csrf': csrf}
        body = [(k, v) for k, v in data.items()] + [('plugins_shown[]', n) for n in shown] + [('plugins_on[]', n) for n in on]
        if all_off: body.append(('plugins_all_off', '1'))
        return form(body)
    def form(pairs): return c.post('/admin/index.php', urllib.parse.urlencode(pairs).encode(), headers={**json_head, 'Content-Type': 'application/x-www-form-urlencoded'})
    def has(html, cls): return re.search(r'class="[^"]*\b' + re.escape(cls) + r'\b', html) is not None

    post({'do': 'settings_save_all', 'tab': 'log', 'sections[]': 'log_preferences', 'visibility': 'public', 'posts_per_page': '10', 'pager_form': '1', 'pager': 'numbers', 'pager_status': '1', 'post_nav': '1'}, headers=json_head)
    pid = json.loads(post(base.payload('記事のタイトル\n本文です')).text)['id']

    # --- A good public plugin ---------------------------------------------------------------------------
    place('good.php', GOOD); place('admin-only.php', ADMIN_ONLY); place('newer.php', NEWER)
    single = pub.get('/?id=' + pid).text
    check('公開ページ用のプラグインの log_head', '<meta name="x-plugin" content="good">' in single)
    check('log_post_body で本文を加工', f'BODY-{pid}' in single)
    check('管理画面だけのプラグインは公開ページで読まない', 'x-admin-only' not in single)
    check('新しすぎるフックの版を求めるプラグインは読まない', 'x-newer' not in single)
    check('CSPはそのまま', "script-src" in (pub.get('/?id=' + pid).headers.get('Content-Security-Policy') or ''))
    check('差し込み口が空でも開いていれば log_slot が足せる', 'P-post_bottom-post' in single and 'P-footer_top-post' in single)
    post({'do': 'settings_save_all', 'tab': 'log', 'sections[]': 'log_slots', 'slots[post_top][enabled]': '1', 'slots[sidebar_top][enabled]': '1', 'slots[footer_top][enabled]': '1'}, headers=json_head)
    single = pub.get('/?id=' + pid).text
    check('場所のスイッチがオフなら log_slot を呼ばない', 'P-post_bottom' not in single and 'P-post_top-post' in single)
    listing = pub.get('/').text
    check('一覧では記事の中の場所に log_slot を呼ばない', 'P-post_top' not in listing and 'P-sidebar_top-other' in listing)
    admin = c.get('/admin/index.php?p=settings&section=common').text
    check('設定にプラグインの一覧', 'id="plugins-settings"' in admin and 'よいプラグイン' in admin and 'good.php' in admin and '動いています' in admin)
    check('一覧に新しすぎるプラグインの理由', 'Hooks-Version: 99' in admin)

    # --- Broken plugins ------------------------------------------------------------------------------------
    place('filter-throws.php', FILTER_THROWS)
    r = pub.get('/?id=' + pid)
    check('フックの中の例外：ページは開き、本文はそのまま', r.status == 200 and '本文です' in r.text and f'BODY-{pid}' in r.text)
    check('フックの中の例外：そのプラグインを止める', "'filter-throws.php'" in stopped() and 'boom in filter' in stopped())
    place('load-throws.php', LOAD_THROWS)
    r = pub.get('/?id=' + pid)
    check('読み込みの例外：ページは開き、途中で足したフックも外す', r.status == 200 and 'x-half' not in r.text and "'load-throws.php'" in stopped())
    place('parse.php', PARSE)
    r = pub.get('/?id=' + pid)
    check('文法の誤り：ページは開き、止める', r.status == 200 and "'parse.php'" in stopped())
    place('fatal.php', FATAL)
    first = pub.get('/?id=' + pid)
    second = pub.get('/?id=' + pid)
    check('捕まえられない致命的なエラー：次の表示からは止めて開く', "'fatal.php'" in stopped() and second.status == 200 and '<meta name="x-plugin" content="good">' in second.text)
    check('止めたあとも、よいプラグインは動く', f'BODY-{pid}' in second.text)
    place('user-error.php', HEAD.format(name='利用者のエラー', where='public', extra='') + "trigger_error('stop here', E_USER_ERROR);\n")
    pub.get('/?id=' + pid); r = pub.get('/?id=' + pid)
    check('E_USER_ERROR でも止める', "'user-error.php'" in stopped() and r.status == 200)
    (plugins / 'user-error.php').unlink()
    admin = c.get('/admin/index.php?p=settings&section=common').text
    check('管理画面は開き、自動停止の理由を見せる', 'エラーで自動停止' in admin and 'boom in filter' in admin)

    # --- Switches -----------------------------------------------------------------------------------------
    r = switches(['admin-only.php', 'newer.php'])
    single = pub.get('/?id=' + pid).text
    check('スイッチで止める', json.loads(r.text).get('ok') and 'x-plugin' not in single)
    check('止めたプラグインは設定に残る', 'plugins_off' in (site / 'data/config.php').read_text(encoding='utf-8'))
    place('later.php', HEAD.format(name='あとから', where='public', extra='') + "nm_add_filter('log_head', fn($h) => $h . '<meta name=\"x-later\" content=\"1\">');\n")
    form([('csrf', csrf), ('do', 'settings_save_all'), ('tab', 'common'), ('sections[]', 'plugins'), ('plugins_shown[]', 'good.php'), ('plugins_on[]', 'good.php')])
    single = pub.get('/?id=' + pid).text
    check('画面を開いたあとに置いたプラグインは、保存で止めない', 'x-later' in single and 'x-plugin' in single)
    (plugins / 'filter-throws.php').unlink(); (plugins / 'load-throws.php').unlink(); (plugins / 'parse.php').unlink()
    switches(['good.php', 'later.php', 'fatal.php'])
    check('チェックを入れ直すと自動停止の記録を消す', "'fatal.php'" not in stopped())
    (plugins / 'fatal.php').unlink()
    place('again.php', FILTER_THROWS.replace('フックで失敗', 'また失敗'))
    pub.get('/?id=' + pid)
    switches(['good.php', 'later.php'])
    admin = c.get('/admin/index.php?p=settings&section=common').text
    check('ほかを保存しても、自動停止の理由は消えない', 'エラーで自動停止' in admin and 'again.php' not in (site / 'data/config.php').read_text(encoding='utf-8'))
    (plugins / 'again.php').unlink()
    r = switches(['good.php', 'later.php'], all_off=True)
    check('すべて止める', 'x-plugin' not in pub.get('/?id=' + pid).text and 'x-later' not in pub.get('/?id=' + pid).text)
    switches(['good.php', 'later.php'])
    check('すべて止めるを外すと戻る', 'x-plugin' in pub.get('/?id=' + pid).text)

    # --- Admin and safe mode ----------------------------------------------------------------------------------
    place('admin-boom.php', HEAD.format(name='管理画面で失敗', where='admin', extra='') + "throw new RuntimeException('admin boom');\n")
    r = c.get('/admin/index.php?p=settings&section=common')
    check('管理画面用のプラグインが失敗しても管理画面は開く', r.status == 200 and 'id="plugins-settings"' in r.text and "'admin-boom.php'" in stopped())
    (plugins / 'admin-boom.php').unlink()
    place('admin-fatal.php', HEAD.format(name='管理画面で致命的', where='admin', extra='') + "function nm_config() {}\n")
    r = c.get('/admin/index.php?safe_mode=1&p=settings&section=common')
    check('URLの safe_mode では止まらない（だれでも付けられるため）', "'admin-fatal.php'" in stopped() or r.status != 200)
    (site / 'data/plugins-stopped.php').unlink()
    (plugins / 'safe-mode.txt').write_text('', encoding='utf-8')
    r = c.get('/admin/index.php?p=settings&section=common')
    check('safe-mode.txt があればプラグインなしで開き、そう知らせる', r.status == 200 and 'safe-mode.txt があるため' in r.text and "'admin-fatal.php'" not in stopped())
    check('safe-mode.txt の間は公開ページのプラグインも読まない', 'x-plugin' not in pub.get('/?id=' + pid).text)
    (plugins / 'safe-mode.txt').unlink()
    c.get('/admin/index.php'); r = c.get('/admin/index.php?p=settings&section=common')
    check('管理画面の致命的なエラーも、次からは止めて開く', r.status == 200 and "'admin-fatal.php'" in stopped())
    check('公開ページでは管理画面用の失敗に関係なく動く', pub.get('/?id=' + pid).status == 200)


def main():
    with socket.socket() as sock: sock.bind((h.HOST, args.port))
    temp = ROOT / 'manga/dev/results' / ('plugins-test-' + secrets.token_hex(4))
    site = temp / 'site'
    h.copy_server(site, ROOT / 'manga/server')
    process = base.start(site, args.port)
    try:
        c, csrf, _ = base.install(args.port)
        run(site, c, csrf)
    finally:
        process.terminate(); process.wait(timeout=10)
    passed = sum(ok for _, ok in checks); print(f'\n{passed} / {len(checks)} passed')
    (temp / 'report.json').write_text(json.dumps({'passed': passed, 'total': len(checks), 'checks': checks}, ensure_ascii=False, indent=2), encoding='utf-8')
    raise SystemExit(0 if passed == len(checks) else 1)


if __name__ == '__main__': main()
