#!/usr/bin/env python3
"""The top page's header image and slider (lib/log-hero.php, viewer/log-hero.css, viewer/log-hero.js), on fresh data.

Settings and their checks, where it is shown, several slides and what pressing one does, the picture for phones,
the size and quality limits, the large version of library pictures, escaping, the media kept in use,
and a backup restored on a second site. The slider's behaviour in a browser is in log_hero_browser_test.py.
Usage: python manga/dev/log_hero_test.py
"""
import argparse, io, json, os, re, secrets, socket, sys, zipfile
from urllib.parse import quote
from pathlib import Path
from PIL import Image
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


def run(site, c, csrf, other, other_csrf):
    pub = h.Client(args.port)
    json_head = {'Accept': 'application/json'}
    def post(data, files=None, client=c, token=csrf, headers=None): return client.post('/admin/index.php', {'csrf': token, **data}, files=files, headers=headers)
    def settings(section, data, files=None):
        return post({'do': 'settings_save_all', 'tab': 'log', 'sections[]': section, **data}, files=files, headers=json_head)
    def hero(slides=None, files=None, **f):
        data = {'hero_enabled': '1', 'hero_height': 'normal', 'hero_quality': 'normal', 'hero_autoplay': '6'}
        data.update({k: str(v) for k, v in f.items()})
        for i, slide in enumerate(slides if slides is not None else [{}]):
            data[f'hero_slides[{i}][row]'] = str(i)
            for k, v in slide.items(): data[f'hero_slides[{i}][{k}]'] = str(v)
        return settings('log_hero', data, files)
    def ok(r):
        try: return json.loads(r.text).get('ok') is True
        except ValueError: return False
    def section(html):
        m = re.search(r'<section class="log-hero.*?</section>', html, re.S)
        return m.group(0) if m else ''
    def stored():
        page = c.get('/admin/index.php?p=settings&section=log').text
        return re.findall(r'name="hero_slides\[(\d+)\]\[media\]" value="([a-f0-9]{16})"', page), page
    def png(name, w, hh, seed): return (name, h.png(w, hh, seed=seed), 'image/png')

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
    big = {'hero_media_0': png('wide.png', 1600, 700, 5)}
    r = hero([{'link': 'url', 'url': 'javascript:alert(1)'}], files=big)
    check('javascript: のリンク先を拒否', r.status == 422 and 'リンク先は' in r.text)
    r = hero([{'link': 'url', 'url': ''}], files=big)
    check('リンク先へ移動なのにURLがないと拒否', r.status == 422 and 'リンク先のURL' in r.text)
    r = hero([{'title': 'あ' * 81}], files=big)
    check('長すぎる見出しを拒否', r.status == 422)
    r = hero([{}], files=big, hero_height='huge')
    check('知らない高さを拒否', r.status == 422)
    r = hero([{}], files=big, hero_autoplay='3')
    check('知らない自動送りの間隔を拒否', r.status == 422)
    r = hero([{'title': '画像なしの見出し'}])
    check('文字だけのスライドは拒否', r.status == 422 and '1枚目：画像を選んでください' in r.text)
    r = hero([{'pick': './?media=0123456789abcdef'}])
    check('ないメディアのURLを拒否', r.status == 422 and 'メディア一覧の画像のURL' in r.text)
    check('拒否のあとも出していない', 'log-hero' not in pub.get('/').text)

    # --- One slide: a still picture ------------------------------------------------------------------
    files = {**big, 'hero_media_sp_0': png('square.png', 800, 800, 6)}
    r = hero([{'alt': '海の見える丘', 'title': '<script>alert(1)</script>見出し', 'text': '短い文です', 'link': 'url', 'url': './' + first, 'label': '読んでみる'}], files=files, hero_height='tall')
    check('ヘッダー画像を保存', ok(r))
    top = pub.get('/').text
    sec = section(top)
    check('トップの1ページ目に出す', sec != '' and 'log-has-hero' in top)
    check('ヘッダーのあと、本文とサイドバーの枠の前に置く', top.find('</header>') < top.find('<section class="log-hero') < top.find('class="log-site-grid"'))
    check('1枚なら止まった画像（スライダーにしない）', 'is-slider' not in sec and 'log-hero-controls' not in sec and 'log-hero.js' not in top)
    check('高さのクラス', 'log-hero log-hero-tall' in sec)
    check('画像を先に読み込む', re.search(r'<img class="log-hero-img" src="\./\?media=[a-f0-9]{16}&amp;v=\d+&amp;format=image\.\w+" width="1600" height="700" alt="海の見える丘" fetchpriority="high"', sec) is not None and 'thumb=1' not in sec)
    check('スマホ用の画像を source で切り替える', re.search(r'<source media="\(max-width: 900px\)" srcset="\./\?media=[a-f0-9]{16}[^"]*" width="800" height="800">', sec) is not None)
    check('見出しは文字として出す', '&lt;script&gt;alert(1)&lt;/script&gt;見出し' in sec and '<script>alert' not in sec)
    check('短い文・リンク先・ボタン', '<p class="log-hero-text">短い文です</p>' in sec and f'<a class="log-hero-link" href="./{first}">' in sec and '<span class="log-hero-button">読んでみる</span>' in sec)
    check('見た目のCSSを読み込む', '.log-hero-slide' in top or 'log-hero.css' in top)
    media = re.findall(r'media=([a-f0-9]{16})', sec)
    check('画像は公開ページで見られる', all(pub.get(f'/?media={m}&v=1&format=image.webp').status == 200 for m in media))

    # --- Where it is not shown -----------------------------------------------------------------------
    check('2ページ目には出さない', 'log-hero' not in pub.get('/?page=2').text)
    check('検索には出さない', 'log-hero' not in pub.get('/?q=' + quote('ひとつめ')).text)
    check('タグの一覧には出さない', 'log-hero' not in pub.get('/?tag=' + quote('らくがき')).text)
    check('記事のページには出さない', 'log-hero' not in pub.get('/?id=' + first).text)

    # --- Several slides: a slider ---------------------------------------------------------------------
    kept, _ = stored()
    one = kept[0][1]
    library = json.loads(post({'do': 'log_upload'}, files={'image': ('library.png', h.png(3000, 1500, seed=9), 'image/png')}).text)['media']
    lib_id = library['id']
    slides = [{'media': one, 'alt': '海の見える丘', 'link': 'none', 'order': '2'},
              {'pick': f'./?media={lib_id}&v=1&format=image.webp', 'alt': '大きな絵', 'title': '大きな絵', 'link': 'zoom', 'order': '1'},
              {'alt': '三枚目', 'link': 'url', 'url': 'https://example.com/', 'label': '外へ', 'new_tab': '1', 'order': '99'}]
    r = hero(slides, files={'hero_media_2': png('third.png', 1200, 500, 10)}, hero_autoplay='8')
    check('3枚のスライドを保存', ok(r))
    top = pub.get('/').text
    sec = section(top)
    check('2枚以上ならスライダー', 'log-hero log-hero-normal is-slider' in sec and 'data-hero-autoplay="8"' in sec and 'log-hero.js' in top)
    check('ボタンは JavaScript が動くまで隠す', '<div class="log-hero-controls" hidden>' in sec and sec.count('class="log-hero-dot"') == 3 and 'class="log-hero-pause"' in sec)
    check('順番の指定どおり（大きな絵が先頭）', sec.find('大きな絵') < sec.find('海の見える丘') < sec.find('三枚目'))
    check('スライドに番号の読み上げ', 'aria-label="1 / 3"' in sec and 'aria-label="3 / 3"' in sec)
    check('1枚目だけ先に読み込み、ほかは後回し', sec.count('fetchpriority="high"') == 1 and sec.count('loading="lazy"') == 2)
    check('画像を大きく表示：画像ビューアーで開く', f'class="log-hero-link imagelink" href="./?media={lib_id}' in sec and 'NagiSwipe-main.js' in top)
    check('リンク先へ移動：新しいタブ', '<a class="log-hero-link" href="https://example.com/" target="_blank" rel="noopener">' in sec and '<span class="log-hero-button">外へ</span>' in sec)
    check('なし：押しても何も起きない', '<div class="log-hero-link"><picture>' in sec)
    # The library picture (3000px) is shown through its large version.
    m = re.search(rf'src="(\./\?media={lib_id}&amp;size=l&amp;v=\d+&amp;format=image\.\w+)" width="1920" height="960"', sec)
    check('大きな画像は「大」の版（1920px）を使う', m is not None)
    large = pub.get(m.group(1).replace('&amp;', '&')[1:]) if m else None
    check('「大」の版の大きさ', large is not None and large.status == 200 and Image.open(io.BytesIO(large.body)).size == (1920, 960))
    # The media folders are named from the site's secret: look for the file anywhere under them.
    check('「大」の版は保存のときに作る', any((site / 'data/log/media').rglob('l_*')))

    # --- The pictures stay in use ------------------------------------------------------------------
    hero(slides=[{'media': one, 'alt': '海の見える丘'}, {'pick': lib_id, 'alt': '大きな絵'}])
    post({'do': 'log_media_delete', 'media': one, 'revision': '1'})
    check('使っている画像はメディア一覧から削除できない', pub.get(f'/?media={one}&v=1&format=image.webp').status == 200)
    post({'do': 'log_delete', 'post_id': second, 'revision': '1'})
    check('記事を消しても画像は残る', pub.get(f'/?media={one}&v=1&format=image.webp').status == 200 and 'log-hero' in pub.get('/').text)
    check('メディア一覧に使っている場所を出す', 'ヘッダー画像' in c.get('/admin/index.php?p=log&view=media').text)

    # --- Backup and restore on another site ---------------------------------------------------------------
    backup = post({'do': 'log_backup'})
    names = zipfile.ZipFile(io.BytesIO(backup.body)).namelist() if backup.body.startswith(b'PK') else []
    check('バックアップを作る', backup.status == 200 and names != [])
    check('「大」の版はバックアップに入れない', not any('/l_' in n for n in names))
    restored = other.post('/admin/index.php', {'csrf': other_csrf, 'do': 'log_restore', 'overwrite': '1'}, files={'backup': ('log.zip', backup.body, 'application/zip')})
    other_top = h.Client(args.other_port).get('/').text
    check('復元先でもスライダーを出す', restored.status == 303 and 'is-slider' in section(other_top) and '海の見える丘' in other_top)
    m = re.search(rf'src="(\./\?media={lib_id}&amp;size=l[^"]+)"', other_top)
    check('復元先では「大」の版を初めて求められたときに作る', m is not None and h.Client(args.other_port).get(m.group(1).replace('&amp;', '&')[1:]).status == 200)

    # --- Removing slides, and off -------------------------------------------------------------------------
    r = hero([{'media': one, 'alt': '海の見える丘'}, {'media': lib_id, 'remove': '1'}])
    check('スライドを外せる', ok(r) and 'is-slider' not in section(pub.get('/').text))
    post({'do': 'log_media_delete', 'media': lib_id, 'revision': '1'})
    check('外したあとは削除でき、「大」の版も消える', pub.get(f'/?media={lib_id}&v=1&format=image.webp').status == 404 and not any((site / 'data/log/media').rglob('l_*')))
    r = hero([{'media': one, 'alt': '海の見える丘'}], hero_enabled='0')
    check('オフにすると出さない', ok(r) and 'log-hero' not in pub.get('/').text)
    check('オフでも画像と文は残る', 'value="海の見える丘"' in c.get('/admin/index.php?p=settings&section=log').text)
    r = hero([{'media': one, 'remove': '1'}], hero_enabled='0')
    check('最後のスライドも外せる', ok(r) and not stored()[0])
    post({'do': 'log_media_delete', 'media': one, 'revision': '1'})
    check('外したあとは削除できる', pub.get(f'/?media={one}&v=1&format=image.webp').status == 404)

    # --- Size and quality: pictures taken in here are kept small ------------------------------------------
    huge = {'hero_media_0': png('huge.png', 3000, 1200, 7), 'hero_media_sp_0': png('tall.png', 2000, 2000, 8)}
    r = hero([{'alt': '大きな画像'}], files=huge, hero_quality='light')
    sec = section(pub.get('/').text)
    check('取り込む画像は長辺1920pxまでに縮める', ok(r) and 'width="1920" height="768"' in sec and 'size=l' not in sec)
    check('スマホ用の画像は長辺1200pxまでに縮める', 'width="1200" height="1200"' in sec)
    check('選んだ画質を覚える', re.search(r'<option value="light" selected>', c.get('/admin/index.php?p=settings&section=log').text) is not None)
    r = hero([{}], hero_quality='best')
    check('知らない画質を拒否', r.status == 422)
    frames = [Image.new('P', (2400, 300), i) for i in (1, 2)]
    buf = io.BytesIO(); frames[0].save(buf, 'GIF', save_all=True, append_images=frames[1:], duration=200, loop=0)
    r = hero([{}], files={'hero_media_0': ('anim.gif', buf.getvalue(), 'image/gif')})
    check('大きな動くGIFは断る', r.status == 422 and '動くGIF' in r.text)
    small = io.BytesIO(); frames2 = [Image.new('P', (600, 200), i) for i in (1, 2)]; frames2[0].save(small, 'GIF', save_all=True, append_images=frames2[1:], duration=200, loop=0)
    r = hero([{}], files={'hero_media_0': ('anim-small.gif', small.getvalue(), 'image/gif')})
    check('小さな動くGIFは受け付ける', ok(r) and 'width="600" height="200"' in section(pub.get('/').text))
    check('8枚を超えるスライドは拒否', hero([{} for _ in range(10)]).status == 422)

    # --- Slides from the pinned posts ---------------------------------------------------------------------------
    def upload(name, seed): return json.loads(post({'do': 'log_upload'}, files={'image': (name, h.png(900, 500, seed=seed), 'image/png')}).text)['media']['id']
    def save(body, **f): return json.loads(post(base.payload(body, **f)).text)['id']
    p_ok = save(f'ピン1の記事\n[Image:{upload("p1.png", 31)}]\n本文')
    p_text = save('画像のない記事\n本文')
    p_rated = save(f'注意の記事\n[Image:{upload("p3.png", 32)}]', rating='sensitive')
    p_locked = save(f'鍵の記事\n[Image:{upload("p4.png", 33)}]', lock_form='1', lock='1', lock_password='open-sesame')
    p_two = save(f'ピン2の記事\n[Image:{upload("p5.png", 34)}]')
    for pid in (p_ok, p_text, p_rated, p_locked, p_two): post({'do': 'log_pin', 'post_id': pid, 'pin': '1'})
    r = hero([], hero_source='pins')
    check('ピン留めから：画像を選ばなくても保存できる', ok(r))
    top = section(pub.get('/').text)
    check('ピン留めから：記事の最初の画像・タイトル・日付で、記事へのリンク', top.count('class="log-hero-slide"') == 2 and 'ピン1の記事' in top and 'ピン2の記事' in top and re.search(r'class="log-hero-link" href="\./[^"]*' + p_ok[:8], top) is not None)
    check('ピン留めから：鍵・閲覧注意・画像なしの記事は出さない', '注意の記事' not in top and '鍵の記事' not in top and '画像のない記事' not in top)
    check('ピン留めから：記事は下の一覧にも残る', 'ピン1の記事' in re.sub(r'<section class="log-hero.*?</section>', '', pub.get('/').text, flags=re.S))
    hero([], hero_source='nothing')
    check('知らないスライドの元は拒否', hero([], hero_source='nothing').status == 422)
    r = hero([], hero_source='images')
    check('選んだ画像に戻すと、画像がないので拒否（ピン留めから以外）', r.status == 422)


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
        run(site, c, csrf, other, other_csrf)
    finally:
        for process in processes: process.terminate(); process.wait(timeout=10)
    passed = sum(ok for _, ok in checks); print(f'\n{passed} / {len(checks)} passed')
    (temp / 'report.json').write_text(json.dumps({'passed': passed, 'total': len(checks), 'checks': checks}, ensure_ascii=False, indent=2), encoding='utf-8')
    raise SystemExit(0 if passed == len(checks) else 1)


if __name__ == '__main__': main()
