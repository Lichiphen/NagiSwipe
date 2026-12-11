#!/usr/bin/env python3
"""The top page's header image (lib/log-hero.php, viewer/log-hero.css), on fresh data.

Settings and their checks, where it is shown, the picture for phones, escaping, the media it keeps in use,
and a backup restored on a second site.
Usage: python manga/dev/log_hero_test.py
"""
import argparse, io, json, os, re, secrets, socket, sys
from PIL import Image
from urllib.parse import quote
from pathlib import Path
parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument('--port', type=int, default=5434)
parser.add_argument('--other-port', type=int, default=5436)
args = parser.parse_args()
ROOT = next(p for p in Path(__file__).resolve().parents if (p / 'manga/server').is_dir())
sys.path.insert(0, str(ROOT / 'manga/dev'))
import attack_test as h
import log_test as base
checks = []
def check(name, ok):
    checks.append((name, bool(ok))); print(f"[{'PASS' if ok else 'FAIL'}] {name}", flush=True)


def run(c, csrf, other, other_csrf):
    pub = h.Client(args.port)
    json_head = {'Accept': 'application/json'}
    def post(data, files=None, client=c, token=csrf, headers=None): return client.post('/admin/index.php', {'csrf': token, **data}, files=files, headers=headers)
    def settings(section, data, files=None):
        return post({'do': 'settings_save_all', 'tab': 'log', 'sections[]': section, **data}, files=files, headers=json_head)
    def hero(files=None, **f):
        data = {'hero_enabled': '1', 'hero_height': 'normal', 'hero_alt': '', 'hero_title': '', 'hero_text': '', 'hero_url': ''}
        data.update({k: str(v) for k, v in f.items()})
        return settings('log_hero', {k: v for k, v in data.items() if v is not None}, files)
    def ok(r):
        try: return json.loads(r.text).get('ok') is True
        except ValueError: return False
    def section(html):
        m = re.search(r'<section class="log-hero.*?</section>', html, re.S)
        return m.group(0) if m else ''

    settings('log_preferences', {'visibility': 'public', 'posts_per_page': '1', 'pager_form': '1', 'pager': 'numbers', 'pager_status': '1', 'post_nav': '1'})
    first = json.loads(post(base.payload('ひとつめ\n本文 #らくがき')).text)['id']
    second = json.loads(post(base.payload('ふたつめ\n本文')).text)['id']

    # --- Off (the default) ----------------------------------------------------------------------------
    top = pub.get('/').text
    check('既定ではヘッダー画像を出さない', 'log-hero' not in top and 'log-has-hero' not in top)
    check('設定画面に節がある', 'id="log-hero-settings"' in c.get('/admin/index.php?p=settings&section=log').text)

    # --- Checks before anything is stored ------------------------------------------------------------
    r = hero()
    check('画像なしで出そうとすると保存しない', r.status == 422 and 'ヘッダー画像を出すには、画像を選んでください' in r.text)
    big = {'hero_media': ('wide.png', h.png(1600, 700, seed=5), 'image/png')}
    r = hero(files=big, hero_url='javascript:alert(1)')
    check('javascript: のリンク先を拒否', r.status == 422 and 'リンク先は' in r.text)
    r = hero(files=big, hero_title='あ' * 81)
    check('長すぎる見出しを拒否', r.status == 422)
    r = hero(files=big, hero_height='huge')
    check('知らない高さを拒否', r.status == 422)
    check('拒否のあとも出していない', 'log-hero' not in pub.get('/').text)

    # --- On ------------------------------------------------------------------------------------------------
    files = {**big, 'hero_media_sp': ('square.png', h.png(800, 800, seed=6), 'image/png')}
    r = hero(files=files, hero_alt='海の見える丘', hero_title='<script>alert(1)</script>見出し', hero_text='短い文です', hero_url='./' + first, hero_height='tall')
    check('ヘッダー画像を保存', ok(r))
    top = pub.get('/').text
    sec = section(top)
    check('トップの1ページ目に出す', sec != '' and 'log-has-hero' in top)
    check('ヘッダーのあと、本文とサイドバーの枠の前に置く', top.find('</header>') < top.find('<section class="log-hero') < top.find('class="log-site-grid"'))
    check('高さのクラス', 'log-hero log-hero-tall' in sec)
    check('原寸の画像を先に読み込む', re.search(r'<img class="log-hero-img" src="\./\?media=[a-f0-9]{16}&amp;v=\d+&amp;format=image\.\w+" width="1600" height="700" alt="海の見える丘" fetchpriority="high"', sec) is not None and 'thumb=1' not in sec)
    check('スマホ用の画像を source で切り替える', re.search(r'<source media="\(max-width: 900px\)" srcset="\./\?media=[a-f0-9]{16}[^"]*" width="800" height="800">', sec) is not None)
    check('見出しは文字として出す', '&lt;script&gt;alert(1)&lt;/script&gt;見出し' in sec and '<script>alert' not in sec)
    check('短い文とリンク先', '<p class="log-hero-text">短い文です</p>' in sec and f'<a class="log-hero-link" href="./{first}">' in sec)
    check('見た目のCSSを読み込む', '.log-hero-slide' in top or 'log-hero.css' in top)
    media = re.findall(r'media=([a-f0-9]{16})', sec)
    check('画像は公開ページで見られる', all(pub.get(f'/?media={m}&v=1&format=image.webp').status == 200 for m in media))

    # --- Where it is not shown -----------------------------------------------------------------------
    check('2ページ目には出さない', 'log-hero' not in pub.get('/?page=2').text)
    check('検索には出さない', 'log-hero' not in pub.get('/?q=' + quote('ひとつめ')).text)
    check('タグの一覧には出さない', 'log-hero' not in pub.get('/?tag=' + quote('らくがき')).text)
    check('記事のページには出さない', 'log-hero' not in pub.get('/?id=' + first).text)

    # --- The pictures stay in use ------------------------------------------------------------------
    mid = media[0]
    post({'do': 'log_media_delete', 'media': mid, 'revision': '1'})
    check('使っている画像はメディア一覧から削除できない', pub.get(f'/?media={mid}&v=1&format=image.webp').status == 200)
    post({'do': 'log_delete', 'post_id': second, 'revision': '1'})
    check('記事を消しても画像は残る', pub.get(f'/?media={mid}&v=1&format=image.webp').status == 200 and 'log-hero' in pub.get('/').text)
    check('メディア一覧に使っている場所を出す', 'ヘッダー画像' in c.get('/admin/index.php?p=log&view=media').text)

    # --- Backup and restore on another site ---------------------------------------------------------------
    backup = post({'do': 'log_backup'})
    check('バックアップを作る', backup.status == 200 and backup.body.startswith(b'PK'))
    restored = other.post('/admin/index.php', {'csrf': other_csrf, 'do': 'log_restore', 'overwrite': '1'}, files={'backup': ('log.zip', backup.body, 'application/zip')})
    other_top = h.Client(args.other_port).get('/').text
    check('復元先でもヘッダー画像を出す', restored.status == 303 and section(other_top) != '' and '海の見える丘' in other_top)
    check('復元先でも画像を見られる', all(h.Client(args.other_port).get(f'/?media={m}&v=1&format=image.webp').status == 200 for m in media))

    # --- Off again, and removing the picture ---------------------------------------------------------------
    r = hero(hero_enabled='0', hero_alt='海の見える丘')
    check('オフにすると出さない', ok(r) and 'log-hero' not in pub.get('/').text)
    check('オフでも画像と文は残る', 'value="海の見える丘"' in c.get('/admin/index.php?p=settings&section=log').text)
    r = hero(hero_enabled='0', hero_remove_media='1')
    check('画像を外せる', ok(r) and 'name="hero_remove_media"' not in c.get('/admin/index.php?p=settings&section=log').text)
    post({'do': 'log_media_delete', 'media': mid, 'revision': '1'})
    check('外したあとは削除できる', pub.get(f'/?media={mid}&v=1&format=image.webp').status == 404)

    # --- Size and quality: pictures taken in here are kept small ------------------------------------------
    huge = {'hero_media': ('huge.png', h.png(3000, 1200, seed=7), 'image/png'), 'hero_media_sp': ('tall.png', h.png(2000, 2000, seed=8), 'image/png')}
    r = hero(files=huge, hero_quality='light', hero_alt='大きな画像')
    sec = section(pub.get('/').text)
    check('大きな画像は長辺1920pxまでに縮める', ok(r) and 'width="1920" height="768"' in sec)
    check('スマホ用の画像は長辺1200pxまでに縮める', 'width="1200" height="1200"' in sec)
    check('選んだ画質を覚える', re.search(r'<option value="light" selected>', c.get('/admin/index.php?p=settings&section=log').text) is not None)
    r = hero(hero_quality='best')
    check('知らない画質を拒否', r.status == 422)
    frames = [Image.new('P', (2400, 300), i) for i in (1, 2)]
    buf = io.BytesIO(); frames[0].save(buf, 'GIF', save_all=True, append_images=frames[1:], duration=200, loop=0)
    r = hero(files={'hero_media': ('anim.gif', buf.getvalue(), 'image/gif')})
    check('大きな動くGIFは断る', r.status == 422 and '動くGIF' in r.text)
    small = io.BytesIO(); frames2 = [Image.new('P', (600, 200), i) for i in (1, 2)]; frames2[0].save(small, 'GIF', save_all=True, append_images=frames2[1:], duration=200, loop=0)
    r = hero(files={'hero_media': ('anim-small.gif', small.getvalue(), 'image/gif')})
    check('小さな動くGIFは受け付ける', ok(r) and 'width="600" height="200"' in section(pub.get('/').text))


def main():
    for port in (args.port, args.other_port):
        with socket.socket() as sock: sock.bind((h.HOST, port))
    temp = ROOT / 'manga/dev/results' / ('hero-test-' + secrets.token_hex(4))
    site, other_site = temp / 'site', temp / 'other'
    h.copy_server(site, ROOT / 'manga/server'); h.copy_server(other_site, ROOT / 'manga/server')
    processes = []
    try:
        processes.append(base.start(site, args.port))
        processes.append(base.start(other_site, args.other_port))
        c, csrf, _ = base.install(args.port)
        other, other_csrf, _ = base.install(args.other_port)
        run(c, csrf, other, other_csrf)
    finally:
        for process in processes: process.terminate(); process.wait(timeout=10)
    passed = sum(ok for _, ok in checks); print(f'\n{passed} / {len(checks)} passed')
    (temp / 'report.json').write_text(json.dumps({'passed': passed, 'total': len(checks), 'checks': checks}, ensure_ascii=False, indent=2), encoding='utf-8')
    raise SystemExit(0 if passed == len(checks) else 1)


if __name__ == '__main__': main()
