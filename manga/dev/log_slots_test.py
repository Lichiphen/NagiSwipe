#!/usr/bin/env python3
"""Slots and their parts (lib/log-slots.php): who wrote this, an ad (a picture with a link), a note in Markdown.

The checks before saving, each place on the pages it belongs to, the switches of a place and of a part, an empty place
printing nothing, the stylesheet loaded only where used, and the ad's picture kept from deletion while it is placed.
Usage: python manga/dev/log_slots_test.py
"""
import argparse, json, re, secrets, socket, sys
from pathlib import Path
parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument('--port', type=int, default=5443)
args = parser.parse_args()
ROOT = next(p for p in Path(__file__).resolve().parents if (p / 'manga/server').is_dir())
sys.path.insert(0, str(ROOT / 'manga/dev'))
import attack_test as h
import log_test as base
checks = []
def check(name, ok):
    checks.append((name, bool(ok))); print(f"[{'PASS' if ok else 'FAIL'}] {name}", flush=True)


def run(site, c, csrf):
    pub = h.Client(args.port)
    json_head = {'Accept': 'application/json'}
    def post(data, files=None, headers=None): return c.post('/admin/index.php', {'csrf': csrf, **data}, files=files, headers=headers)
    def settings(section, data, files=None): return post({'do': 'settings_save_all', 'tab': 'log', 'sections[]': section, **data}, files=files, headers=json_head)
    def slots(places, files=None):
        """places: {slot: {'enabled': bool, 'pages': bool, 'items': [ {part, enabled, ...}, … ]}}"""
        data = {}
        for slot, place in places.items():
            if place.get('enabled', True): data[f'slots[{slot}][enabled]'] = '1'
            if place.get('pages'): data[f'slots[{slot}][pages]'] = '1'
            for i, item in enumerate(place.get('items', [])):
                for k, v in item.items():
                    if isinstance(v, bool):
                        if v: data[f'slots[{slot}][items][{i}][{k}]'] = '1'
                    else: data[f'slots[{slot}][items][{i}][{k}]'] = v
        return settings('log_slots', data, files)
    def ok(r):
        try: return json.loads(r.text).get('ok') is True
        except ValueError: return False
    def has(html, cls): return re.search(r'class="[^"]*\b' + re.escape(cls) + r'\b', html) is not None
    def main_of(html): return (re.search(r'<main class="log-site-main".*?</main>', html, re.S) or re.search('', '')).group(0)

    settings('log_preferences', {'visibility': 'public', 'posts_per_page': '10', 'pager_form': '1', 'pager': 'numbers', 'pager_status': '1', 'post_nav': '1'})
    settings('log_dates', {'dates[0][name]': '凪', 'dates[0][date]': '2001-03-15'})
    pid = json.loads(post(base.payload('記事のタイトル\n本文です')).text)['id']
    post({'do': 'log_page_save', 'page_id': '', 'revision': '0', 'title': '自己紹介', 'slug': 'about', 'body': '## わたし\n自己紹介の本文', 'layout': 'narrow', 'status': 'published'})

    # --- Off by default --------------------------------------------------------------------------------
    single = pub.get('/?id=' + pid).text
    check('既定では差し込み口を何も出さない（CSSも読まない）', 'log-slot' not in single)
    check('設定画面に節がある', 'id="log-slots-settings"' in c.get('/admin/index.php?p=settings&section=log').text)

    # --- Checks before anything is stored ----------------------------------------------------------------
    r = slots({'post_top': {'items': [{'part': 'text', 'enabled': True, 'text': ''}]}})
    check('空の文章の部品は保存しない', r.status == 422 and '文を入力してください' in r.text)
    r = slots({'sidebar_top': {'items': [{'part': 'ad', 'enabled': True, 'url': 'https://example.com/'}]}})
    check('画像のない広告枠は保存しない', r.status == 422 and '広告の画像を選んでください' in r.text)
    img = {'slot_media_sidebar_top_0': ('ad.png', h.png(1600, 400, seed=3), 'image/png')}
    r = slots({'sidebar_top': {'items': [{'part': 'ad', 'enabled': True, 'url': 'javascript:alert(1)'}]}}, files=img)
    check('広告枠の危ないリンク先は保存しない', r.status == 422 and 'リンク先' in r.text)
    r = slots({'post_top': {'items': [{'part': 'banana', 'enabled': True}]}})
    check('知らない部品は保存しない', r.status == 422)
    r = slots({'post_top': {'items': [{'part': 'text', 'enabled': True, 'text': 'x'}] * 6}})
    check('1か所に6つは置けない', r.status == 422)
    check('拒否のあとも何も出ない', 'log-slot' not in pub.get('/?id=' + pid).text)

    # --- Places ------------------------------------------------------------------------------------------
    r = slots({
        'post_top': {'items': [{'part': 'text', 'enabled': True, 'heading': 'おしらせ', 'text': '**太字**のお知らせ。凪は[年齢:凪]歳。<script>alert(1)</script>'}]},
        'post_bottom': {'items': [{'part': 'author', 'enabled': True, 'text': 'イラストを描いています。\n2行目。'}]},
        'sidebar_top': {'items': [{'part': 'ad', 'enabled': True, 'url': 'https://example.com/shop', 'alt': '新刊の案内', 'label': 'PR', 'new_tab': True}]},
        'footer_top': {'items': [{'part': 'text', 'enabled': True, 'text': 'フッターの上の文'}]},
    }, files=img)
    check('4か所の部品を保存', ok(r))
    stored = json.loads(base.php_settings(site)) if hasattr(base, 'php_settings') else None
    single = pub.get('/?id=' + pid).text
    top = re.search(r'<h1>記事のタイトル</h1>(.*?)<div class="log-body">', single, re.S)
    check('記事のタイトルの下：h1の直後に文章の部品', top is not None and 'class="log-slot log-slot-post-top"' in top.group(1) and '<strong>太字</strong>' in top.group(1))
    check('文章の部品：HTMLは文字として出す', '<script>alert(1)</script>' not in single and '&lt;script&gt;' in single)
    check('文章の部品：年齢の目印も置き換える', re.search(r'凪は\d+歳', single) is not None)
    bottom = re.search(r'</article>(.*?)</main>', single, re.S)
    check('記事の下：記事のあとに「この記事を書いた人」', bottom is not None and 'class="log-slot log-slot-post-bottom"' in bottom.group(1) and 'class="log-author-box"' in bottom.group(1))
    author = re.search(r'<aside class="log-author-box".*?</aside>', single, re.S).group(0)
    check('この記事を書いた人：見出し・アイコン・名前・文（改行あり）', 'この記事を書いた人' in author and 'log-author-avatar' in author and 'class="log-author-name"' in author and 'イラストを描いています。<br>' in author and '2行目。' in author)
    check('この記事を書いた人：リンク集のリンクを使う', author.count('class="log-link-button"') == 5 and 'rel="noopener noreferrer"' in author)
    side = re.search(r'<aside class="log-sidebar".*?</aside>\s*</div>', single, re.S) or re.search(r'<aside class="log-sidebar".*', single, re.S)
    check('サイドバーの上：見出しのすぐ後に広告枠', re.search(r'</button></div><div class="log-slot log-slot-sidebar-top"><aside class="log-slot-ad"', single) is not None)
    ad = re.search(r'<aside class="log-slot-ad".*?</aside>', single, re.S).group(0)
    check('広告枠：rel="sponsored"・新しいタブ・alt・表記', 'href="https://example.com/shop" rel="sponsored noopener" target="_blank"' in ad and 'alt="新刊の案内"' in ad and '<span class="log-slot-ad-label">PR</span>' in ad)
    media = re.search(r'src="\./\?media=([a-f0-9]{16})', ad).group(1)
    check('広告枠の画像は長辺1200pxまで', 'width="1200" height="300"' in ad)
    check('広告枠の画像はだれでも見られる', pub.get(f'/?media={media}&v=1&format=image.webp').status == 200)
    check('フッターの上：フッターの直前', re.search(r'<div class="log-slot log-slot-footer-top">.*?</div><footer class="log-site-footer">', single, re.S) is not None)
    check('使うページだけ差し込み口のCSSを読む', '.log-slot-footer-top {' in single)
    listing = pub.get('/').text
    check('一覧：記事の中の差し込み口は出さない', not has(listing, 'log-slot-post-top') and not has(listing, 'log-slot-post-bottom'))
    check('一覧：サイドバーとフッターの差し込み口は出す', has(listing, 'log-slot-sidebar-top') and has(listing, 'log-slot-footer-top'))
    page = pub.get('/?pg=about').text
    check('固定ページ：既定では記事の中の差し込み口を出さない', not has(page, 'log-slot-post-top') and not has(page, 'log-slot-post-bottom') and 'わたし' in page)

    # --- Switches ------------------------------------------------------------------------------------------
    def current():
        form = c.get('/admin/index.php?p=settings&section=log').text
        return form
    r = slots({
        'post_top': {'pages': True, 'items': [{'part': 'text', 'enabled': True, 'text': '固定ページにも'}]},
        'post_bottom': {'enabled': False, 'items': [{'part': 'author', 'enabled': True}]},
        'sidebar_top': {'items': [{'part': 'ad', 'enabled': False, 'media': media, 'url': 'https://example.com/shop'}]},
        'footer_top': {'items': []},
    })
    check('スイッチを保存', ok(r))
    single = pub.get('/?id=' + pid).text
    check('場所のスイッチを切ると、その場所は出ない', not has(single, 'log-slot-post-bottom') and not has(single, 'log-author-box'))
    check('部品のスイッチを切ると、その部品は出ず、空の場所の箱も出ない', not has(single, 'log-slot-sidebar-top') and not has(single, 'log-slot-ad'))
    check('部品のない場所は何も出さない', not has(single, 'log-slot-footer-top'))
    page = pub.get('/?pg=about').text
    check('「固定ページにも出す」で固定ページにも出る', has(page, 'log-slot-post-top') and '固定ページにも' in page)
    form = current()
    check('止めた広告枠も設定に残る', f'value="{media}"' in form)
    check('止めた広告枠の画像も削除できない', (post({'do': 'log_media_delete', 'media': media, 'revision': '1'}) and pub.get(f'/?media={media}&v=1&format=image.webp').status == 200))

    # --- Order and removing ------------------------------------------------------------------------------------
    r = slots({'post_top': {'items': [{'part': 'text', 'enabled': True, 'text': 'あとの文', 'order': '2'}, {'part': 'text', 'enabled': True, 'text': 'さきの文', 'order': '1'}]},
               'sidebar_top': {'items': [{'part': 'ad', 'enabled': True, 'media': media, 'url': 'https://example.com/shop', 'remove': True}]}})
    single = pub.get('/?id=' + pid).text
    check('順番の数で並べる', ok(r) and single.index('さきの文') < single.index('あとの文'))
    check('「外す」で部品を外す', not has(single, 'log-slot-ad') and f'value="{media}"' not in current())
    r = post({'do': 'log_media_delete', 'media': media, 'revision': '1'})
    check('外したあとは画像を削除できる', pub.get(f'/?media={media}&v=1&format=image.webp').status == 404)

    # --- A note's picture counts as used ---------------------------------------------------------------------
    up = json.loads(post({'do': 'log_upload'}, files={'image': ('n.png', h.png(300, 200, seed=9), 'image/png')}).text)['media']
    nid = up['id'] if isinstance(up, dict) else up
    slots({'footer_top': {'items': [{'part': 'text', 'enabled': True, 'text': f'[Image:{nid}]'}]}})
    check('文章の部品の画像は読む人にも見える', pub.get(f'/?media={nid}&v=1&format=image.webp').status == 200)
    post({'do': 'log_media_delete', 'media': nid, 'revision': '1'})
    check('文章の部品の画像は削除できない', pub.get(f'/?media={nid}&v=1&format=image.webp').status == 200)

    # --- A failed save keeps no picture it took in ---------------------------------------------------------------
    def media_count(): return sum(1 for d in (site / 'data/log/media').rglob('*') if d.is_dir() and any(d.glob('p*_*.*')))
    before_count = media_count()
    two = {'slot_media_sidebar_top_0': ('a.png', h.png(600, 200, seed=11), 'image/png'), 'slot_media_sidebar_top_1': ('b.png', b'not a picture', 'image/png')}
    r = slots({'sidebar_top': {'items': [{'part': 'ad', 'enabled': True, 'url': 'https://example.com/a'}, {'part': 'ad', 'enabled': True, 'url': 'https://example.com/b'}]}}, files=two)
    check('2枚目で失敗したら、1枚目に取り込んだ画像も残さない', r.status == 422 and media_count() == before_count)
    r = slots({'sidebar_top': {'items': [{'part': 'ad', 'enabled': True, 'url': 'https://example.com/a'}]}, 'post_top': {'items': [{'part': 'text', 'enabled': True, 'text': ''}]}}, files={'slot_media_sidebar_top_0': ('a.png', h.png(600, 200, seed=12), 'image/png')})
    check('ほかの欄の誤りで保存しないときも、画像を残さない', r.status == 422 and media_count() == before_count)

    # --- Owner's marks ----------------------------------------------------------------------------------------
    slots({'post_top': {'items': [{'part': 'text', 'enabled': True, 'text': 'だれ[年齢:だれ]'}]}})
    check('ログイン中は、登録していない名前に印を付ける', 'class="log-date-missing"' in c.get('/?id=' + pid).text and 'log-date-missing' not in pub.get('/?id=' + pid).text)


def main():
    with socket.socket() as sock: sock.bind((h.HOST, args.port))
    temp = ROOT / 'manga/dev/results' / ('slots-test-' + secrets.token_hex(4))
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
