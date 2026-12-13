#!/usr/bin/env python3
"""Outfits (lib/log-outfit.php) on fresh data: making and editing one, its CSS checks and pictures, switching with
one click, the owner's preview, serving, and ZIPs both ways (including hostile ones).
Usage: python manga/dev/log_outfit_test.py
"""
import argparse, io, json, re, secrets, socket, stat, sys, zipfile
from pathlib import Path
parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument('--port', type=int, default=5438)
args = parser.parse_args()
ROOT = next(p for p in Path(__file__).resolve().parents if (p / 'manga/server').is_dir())
sys.path.insert(0, str(ROOT / 'manga/dev'))
import attack_test as h
import log_test as base
checks = []
def check(name, ok):
    checks.append((name, bool(ok))); print(f"[{'PASS' if ok else 'FAIL'}] {name}", flush=True)


def make_zip(files, wrap='', links=()):
    buf = io.BytesIO()
    with zipfile.ZipFile(buf, 'w') as z:
        for name, data in files.items():
            info = zipfile.ZipInfo((wrap + '/' if wrap else '') + name)
            if name in links:
                info.create_system = 3
                info.external_attr = (stat.S_IFLNK | 0o777) << 16
            z.writestr(info, data)
    return buf.getvalue()


def manifest(slug='neon-test', theme='dark-navy', **extra):
    return json.dumps({'format': 1, 'slug': slug, 'name': 'テストの着せ替え', 'author': 'ジョン', 'version': '1.0.0', 'theme': theme, **extra}, ensure_ascii=False)


def run(site, c, csrf):
    pub = h.Client(args.port)
    json_head = {'Accept': 'application/json'}
    def post(data, files=None, headers=None): return c.post('/admin/index.php', {'csrf': csrf, **data}, files=files, headers=headers)
    def saved(r):
        try: return json.loads(r.text)
        except ValueError: return {}
    def save_css(slug, css, revision):
        return post({'do': 'log_outfit_save', 'outfit': slug, 'revision': str(revision), 'css': css}, headers=json_head)
    def flash():
        return c.get('/admin/index.php?p=outfits').text
    def outfit_page(slug): return c.get(f'/admin/index.php?p=outfit&id={slug}').text
    def revision_of(slug): return int(re.search(r'name="do" value="log_outfit_meta">.*?name="revision" value="(\d+)"', outfit_page(slug), re.S).group(1))
    def import_zip(data, **f): return post({'do': 'log_outfit_import', **f}, files={'zip': ('o.zip', data, 'application/zip')})
    def revision_of_css(slug): return int(re.search(r'data-css-editor data-save-do="log_outfit_save" data-revision="(\d+)"', outfit_page(slug)).group(1))
    def slugs(): return re.findall(r'p=outfit&amp;id=([a-z0-9-]+)"', c.get('/admin/index.php?p=outfits').text)

    post({'do': 'settings_save_all', 'tab': 'log', 'sections[]': 'log_preferences', 'visibility': 'public', 'posts_per_page': '10', 'pager_form': '1', 'pager': 'numbers', 'pager_status': '1', 'post_nav': '1'}, headers=json_head)
    post(base.payload('ひとつめ\n本文'))

    # --- The list and a new outfit -----------------------------------------------------------------
    check('設定に着せ替えの枠', 'id="log-outfits"' in c.get('/admin/index.php?p=settings&section=log').text)
    check('一覧のページ', '着せ替え' in flash() and 'name="do" value="log_outfit_import"' in flash())
    r = post({'do': 'log_outfit_create', 'name': '夜のネオン'})
    slug = re.search(r'id=(outfit-[a-f0-9]{6})', r.getheader('Location') or '').group(1)
    check('新しく作ると編集ページへ', r.status == 303 and slug != '')
    page = outfit_page(slug)
    check('編集ページに追加CSSと同じ編集欄', 'data-css-editor data-save-do="log_outfit_save"' in page and 'css-editor.js' in page)

    # --- CSS and its checks ----------------------------------------------------------------------------
    r = save_css(slug, '.log-post { border-color: hotpink; }', 0)
    check('CSSを保存', saved(r).get('ok') is True and saved(r).get('revision') == 1)
    r = save_css(slug, '.x{}', 0)
    check('古い版の番号での保存は衝突として返す', r.status == 409 and saved(r).get('conflict') is True)
    bad = {
        '外部のURL': '.a { background: url(https://example.com/x.png); }',
        'data: のURL': '.a { background: url("data:image/svg+xml,<svg/>"); }',
        '@import': '@import "x.css";',
        'image-set()': '.a { background: image-set("https://example.com/x.png" 1x); }',
        '文字列の外の\\': '.a { b\\61 ckground: u\\72l(https://example.com/x.png); }',
        'ない画像': '.a { background: url(images/nothing.png); }',
        '閉じていない url(': '.a { background: url(https://example.com/x.png }',
        'フォントの外部URL': '@font-face { font-family: x; src: url(//example.com/f.woff2); }',
        'src()': '.a { background: src("https://example.com/x.png"); }',
    }
    for label, css in bad.items():
        r = save_css(slug, css, 1)
        check(f'拒否：{label}', r.status == 422 and saved(r).get('diagnostics'))
    r = save_css(slug, '/* url(https://example.com/x.png) */ .a { content: "url(https://example.com/x.png) \\201C"; }', 1)
    check('コメントと文字列の中の url( は通す', saved(r).get('ok') is True)
    css_revision = 2

    # --- Pictures --------------------------------------------------------------------------------------
    r = post({'do': 'log_outfit_images', 'outfit': slug, 'revision': str(revision_of(slug))}, files={'images[]': ('BG.PNG', h.png(64, 32, seed=3), 'image/png')})
    check('画像を足す（名前は小文字にそろえる）', r.status == 303 and 'images/bg.png' in outfit_page(slug))
    r = post({'do': 'log_outfit_images', 'outfit': slug, 'revision': str(revision_of(slug))}, files={'images[]': ('evil.png', b'<?php echo 1; ?>', 'image/png')})
    check('画像でないものを拒否', r.status == 303 and 'url(images/evil.png)' not in outfit_page(slug))
    r = post({'do': 'log_outfit_images', 'outfit': slug, 'revision': str(revision_of(slug))}, files={'images[]': ('a b.png', h.png(8, 8), 'image/png')})
    check('使えない名前を拒否', 'url(images/a b.png)' not in outfit_page(slug))
    r = save_css(slug, 'html[data-log-theme] { --log-accent: #ff2bd6; } .log-site { background: url(images/bg.png); } .log-post { background-image: url("images/bg.png"); }', css_revision)
    check('自分の画像を指すCSSは通す', saved(r).get('ok') is True)
    css_revision += 1
    # nm_ensure_dir() puts an empty index.html in every folder it makes.
    files = [f for f in (site / 'data/log/outfits' / slug / 'images').glob('*') if f.name != 'index.html']
    check('画像は描き直して保存', [f.name for f in files] == ['bg.png'] and files[0].read_bytes().startswith(b'\x89PNG'))
    post({'do': 'log_outfit_image_delete', 'outfit': slug, 'revision': str(revision_of(slug)), 'name': 'bg.png'})
    check('CSSで使っている画像は削除できない', (site / 'data/log/outfits' / slug / 'images/bg.png').is_file())
    # A url(images/…) inside a string must stay as it is when served: rewriting it would close the string (葵の点検 #1).
    trap = '.a { content: "url(images/bg.png); background: \\75rl(https://example.com/x.png); --x: \\""; } .log-site { background: url(images/bg.png); }'
    r = save_css(slug, trap, css_revision)
    check('文字列の中の url(images/…) は通す（文字列のまま）', saved(r).get('ok') is True)
    css_revision += 1

    # --- Details --------------------------------------------------------------------------------------
    rev = revision_of(slug)
    r = post({'do': 'log_outfit_meta', 'outfit': slug, 'revision': str(rev), 'name': '夜のネオン', 'author': 'ジョン', 'version': '1.2.0', 'description': '説明です', 'theme': 'dark-plum'})
    check('情報を保存', r.status == 303 and 'value="1.2.0"' in outfit_page(slug))
    post({'do': 'log_outfit_meta', 'outfit': slug, 'revision': str(rev), 'name': '古い', 'author': '', 'version': '', 'description': '', 'theme': 'dark-plum'})
    check('古い版の番号での情報の保存を拒否', '古い' not in outfit_page(slug))
    post({'do': 'log_outfit_meta', 'outfit': slug, 'revision': str(revision_of(slug)), 'name': 'x', 'author': '', 'version': '', 'description': '', 'theme': 'rainbow'})
    check('知らないテーマを拒否', 'value="x"' not in outfit_page(slug))

    # --- Not in use: nobody but the owner sees it ------------------------------------------------------------
    top = pub.get('/').text
    check('使っていないうちは公開ページに出ない', 'data-nl-outfit' not in top and 'data-log-outfit' not in top and 'data-log-theme="light-blue"' in top)
    link = re.search(r'href="(\./\?outfit_css=[a-f0-9]{16}&amp;o=' + slug + ')"', c.get('/?outfit_preview=' + slug).text)
    check('持ち主のプレビューでは着せ替えを着る', link is not None and 'data-log-theme="dark-plum"' in c.get('/?outfit_preview=' + slug).text)
    check('使っていない着せ替えのCSSは持ち主以外に出さない', pub.get(link.group(1).replace('&amp;', '&')[1:]).status == 404 if link else False)
    check('他人の ?outfit_preview は無視', 'data-nl-outfit' not in pub.get('/?outfit_preview=' + slug).text)
    check('使っていない着せ替えの画像も持ち主以外に出さない', pub.get(f'/?outfit_asset={slug}&f=bg.png').status == 404)

    # --- One click to use it ---------------------------------------------------------------------------------
    r = post({'do': 'log_outfit_use', 'outfit': slug})
    top = pub.get('/').text
    check('「使う」で切り替わる', r.status == 303 and f'data-log-outfit="{slug}"' in top and 'data-log-theme="dark-plum"' in top)
    link = re.search(r'href="(\./\?outfit_css=([a-f0-9]{16})&amp;o=' + slug + ')"', top)
    check('本体のCSSのあとに読み込む', link is not None and top.find('log.css') < top.find('data-nl-outfit') if 'log.css' in top else link is not None)
    css = pub.get(link.group(1).replace('&amp;', '&')[1:]) if link else None
    check('CSSを配る（長くキャッシュ）', css is not None and css.status == 200 and 'immutable' in (css.getheader('Cache-Control') or ''))
    asset = re.search(r'url\("\./\?outfit_asset=' + slug + r'&f=bg\.png&v=([a-f0-9]{12})"\)', css.body.decode() if css else '')
    body = css.body.decode() if css else ''
    check('url(images/…) を画像のURLに書き換える', asset is not None)
    check('文字列の中は書き換えない（引用符を閉じさせない）', '"url(images/bg.png); background: \\75rl(' in body and body.count('outfit_asset=') == 1)
    img = pub.get(f'/?outfit_asset={slug}&f=bg.png&v={asset.group(1)}') if asset else None
    check('画像を配る（今の版は長くキャッシュ）', img is not None and img.status == 200 and img.getheader('Content-Type') == 'image/png' and 'immutable' in (img.getheader('Cache-Control') or ''))
    stale = pub.get(f'/?outfit_asset={slug}&f=bg.png&v=000000000000')
    check('古い版のURLの画像は長くキャッシュさせない', stale.status == 200 and stale.getheader('Cache-Control') == 'no-cache')
    old = pub.get(f'/?outfit_css=0000000000000000&o={slug}')
    check('古いURLには今のCSSを短いキャッシュで', old.status == 200 and old.getheader('Cache-Control') == 'no-cache')
    check('知らない名前の画像は404', pub.get(f'/?outfit_asset={slug}&f=../meta.php').status == 404)
    check('管理画面には着せ替えを当てない', 'data-nl-outfit' not in c.get('/admin/index.php?p=settings').text)
    post({'do': 'log_outfit_delete', 'outfit': slug, 'revision': str(revision_of(slug))})
    check('使っている着せ替えは削除できない', slug in slugs())

    # --- ZIP out and back in ------------------------------------------------------------------------------
    out = c.get(f'/admin/index.php?p=outfit&id={slug}&download=1')
    names = zipfile.ZipFile(io.BytesIO(out.body)).namelist() if out.body.startswith(b'PK') else []
    check('ZIPで書き出す', sorted(names) == ['images/bg.png', 'outfit.json', 'style.css'])
    m = json.loads(zipfile.ZipFile(io.BytesIO(out.body)).read('outfit.json')) if names else {}
    check('outfit.json に名前・slug・テーマ', m.get('slug') == slug and m.get('theme') == 'dark-plum' and m.get('name') == '夜のネオン')
    import_zip(out.body)
    check('同じslugは置き換えにチェックしないと拒否', slugs().count(slug) == 1 and '同じslug' in flash())
    r = import_zip(out.body, replace='1')
    check('置き換えにチェックすると置き換える', r.status == 303 and slugs().count(slug) == 1)
    z = zipfile.ZipFile(io.BytesIO(out.body))
    copy = {n: z.read(n) for n in z.namelist()}
    copy['outfit.json'] = manifest('copy-outfit').encode()
    copy['evil.php'] = b'<?php echo 1;'
    copy['README.txt'] = b'hello'
    r = import_zip(make_zip(copy, wrap='copy-outfit'), use='1')
    notice = flash()
    check('入れなかったファイルの数を知らせる', '使わないファイルを2個' in notice)
    check('フォルダに包んだZIPを読み込み、すぐに使う', 'copy-outfit' in slugs() and 'data-log-outfit="copy-outfit"' in pub.get('/').text)
    check('使わないファイルは入れない', not any((site / 'data/log/outfits/copy-outfit').rglob('*.php')) or [p.name for p in (site / 'data/log/outfits/copy-outfit').rglob('*.php')] == ['meta.php'])
    # The six themes are listed with the outfits: using one stops the outfit and sets the LOG's theme.
    check('一覧に本体の6色のテーマ', c.get('/admin/index.php?p=outfits').text.count('name="do" value="log_outfit_theme"') >= 5)
    check('設定のデザインの欄で、着せ替えが優先されていると知らせる', '着せ替え「' in c.get('/admin/index.php?p=settings&section=log').text)
    r = post({'do': 'log_outfit_theme', 'theme': 'light-sage'})
    top = pub.get('/').text
    check('6色のテーマの「使う」で、着せ替えを止めてそのテーマに', r.status == 303 and 'data-log-outfit' not in top and 'data-log-theme="light-sage"' in top)
    check('知らないテーマは拒否', post({'do': 'log_outfit_theme', 'theme': 'rainbow'}).status == 303 and 'data-log-theme="light-sage"' in pub.get('/').text)
    post({'do': 'log_outfit_theme', 'theme': 'light-blue'})
    check('body にページの種類のクラス', 'class="log-site log-view-top' in pub.get('/').text)
    post({'do': 'log_outfit_use', 'outfit': 'copy-outfit'})
    post({'do': 'log_outfit_stop'})
    check('止めるとLOGのテーマに戻る', 'data-log-outfit' not in pub.get('/').text and 'data-log-theme="light-blue"' in pub.get('/').text)

    # --- Hostile ZIPs ---------------------------------------------------------------------------------------
    good_css = b'.a { color: red; }'
    hostile = {
        '../ で外へ出るファイル': make_zip({'outfit.json': manifest('evil-1'), '../evil.php': b'<?php'}),
        '絶対パス': make_zip({'outfit.json': manifest('evil-2'), '/etc/evil.css': good_css}),
        'リンク': make_zip({'outfit.json': manifest('evil-3'), 'style.css': b'/etc/passwd'}, links=('style.css',)),
        '大文字小文字だけ違う画像': make_zip({'outfit.json': manifest('evil-4'), 'images/A.png': h.png(4, 4), 'images/a.png': h.png(4, 4)}),
        'outfit.json がない': make_zip({'style.css': good_css}),
        '壊れた outfit.json': make_zip({'outfit.json': b'{not json', 'style.css': good_css}),
        '知らないテーマ': make_zip({'outfit.json': manifest('evil-5', theme='rainbow')}),
        '使えない slug': make_zip({'outfit.json': manifest('../../x')}),
        '外へ取りに行くCSS': make_zip({'outfit.json': manifest('evil-6'), 'style.css': b'.a{background:url(https://example.com/t.png)}'}),
        '画像でない画像': make_zip({'outfit.json': manifest('evil-7'), 'images/x.png': b'<?php echo 1;'}),
        '新しすぎる形式': make_zip({'outfit.json': manifest('evil-8', format=99)}),
        'ZIPでないもの': b'not a zip',
        'style.css が大文字小文字違いで2つ': make_zip({'outfit.json': manifest('evil-10'), 'style.css': good_css, 'STYLE.CSS': b'.b{}'}),
        '大きすぎる画像': make_zip({'outfit.json': manifest('evil-9'), 'images/big.png': b'\x89PNG' + b'0' * (3 * 1024 * 1024)}),
        'スクリプト入りのSVG': make_zip({'outfit.json': manifest('evil-11'), 'images/x.svg': b'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 8 8"><script>alert(1)</script></svg>'}),
        'onload 入りのSVG': make_zip({'outfit.json': manifest('evil-12'), 'images/x.svg': b'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 8 8" onload="alert(1)"><rect width="8" height="8"/></svg>'}),
        '外を読むSVG': make_zip({'outfit.json': manifest('evil-13'), 'images/x.svg': b'<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 8 8"><image xlink:href="https://example.com/t.png" width="8" height="8"/></svg>'}),
        'HTMLを埋め込んだSVG': make_zip({'outfit.json': manifest('evil-14'), 'images/x.svg': b'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 8 8"><foreignObject width="8" height="8"><div xmlns="http://www.w3.org/1999/xhtml">x</div></foreignObject></svg>'}),
        'ENTITY 宣言のSVG': make_zip({'outfit.json': manifest('evil-15'), 'images/x.svg': b'<?xml version="1.0"?><!DOCTYPE svg [<!ENTITY x SYSTEM "file:///etc/passwd">]><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 8 8"><text>&x;</text></svg>'}),
        'javascript: に飛ぶアニメーションのSVG': make_zip({'outfit.json': manifest('evil-16'), 'images/x.svg': b'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 8 8"><a><animate attributeName="href" to="javascript:alert(1)"/><rect width="8" height="8"/></a></svg>'}),
        'SVGでないSVG': make_zip({'outfit.json': manifest('evil-17'), 'images/x.svg': b'<?php echo 1;'}),
    }
    before = sorted(slugs())
    for label, data in hostile.items():
        import_zip(data)
        check(f'拒否：{label}', sorted(slugs()) == before)
    check('外にファイルを書いていない', not (site / 'data/log/evil.php').exists() and not list((site / 'data').rglob('evil.php')))
    check('作業用のフォルダを残さない', not [p for p in (site / 'data/log/outfits').iterdir() if p.name.startswith('.')])

    # --- SVG pictures: only drawing (and SMIL animation) passes; served with a sandboxing CSP --------------
    flower = (b'<svg xmlns="http://www.w3.org/2000/svg" xmlns:inkscape="http://www.inkscape.org/namespaces/inkscape" viewBox="0 0 20 20" width="20" height="20">'
              b'<metadata>editor data</metadata><g inkscape:label="petal"><path d="M10 2 C14 6 14 14 10 18 C6 14 6 6 10 2Z" fill="#f6aac2">'
              b'<animateTransform attributeName="transform" type="rotate" values="0 10 10;20 10 10;0 10 10" dur="3s" repeatCount="indefinite"/></path></g></svg>')
    r = import_zip(make_zip({'outfit.json': manifest('svg-outfit'), 'style.css': b'.log-site-title::before { content: ""; background: url(images/flower.svg); }', 'images/flower.svg': flower}), use='1')
    check('ZIPの読み込みと画像の追加では、待つあいだの円を出す', 'data-loading="' in c.get('/admin/index.php?p=outfits').text and outfit_page(slug).count('data-loading="') == 1)
    check('安全なSVGの入った着せ替えを読み込む', 'svg-outfit' in slugs() and 'data-log-outfit="svg-outfit"' in pub.get('/').text)
    stored = (site / 'data/log/outfits/svg-outfit/images/flower.svg').read_bytes() if (site / 'data/log/outfits/svg-outfit/images/flower.svg').exists() else b''
    check('SVGは書き直して、編集ソフトの情報を落とす', b'<path' in stored and b'animateTransform' in stored and b'metadata' not in stored and b'inkscape' not in stored)
    link = re.search(r'href="(\./\?outfit_css=[a-f0-9]{16}&amp;o=svg-outfit)"', pub.get('/').text)
    body = pub.get(link.group(1).replace('&amp;', '&')[1:]).body.decode() if link else ''
    asset = re.search(r'url\("\./\?outfit_asset=svg-outfit&f=flower\.svg&v=([a-f0-9]{12})"\)', body)
    svg = pub.get(f'/?outfit_asset=svg-outfit&f=flower.svg&v={asset.group(1)}') if asset else None
    check('SVGを画像のURLにして配る', svg is not None and svg.status == 200 and svg.getheader('Content-Type') == 'image/svg+xml')
    check('SVGは何も動かせないCSPで配る', svg is not None and 'sandbox' in (svg.getheader('Content-Security-Policy') or '') and "default-src 'none'" in (svg.getheader('Content-Security-Policy') or '') and svg.getheader('X-Content-Type-Options') == 'nosniff')
    # --- effects: every page loads LOG's own log-fx (the tap ripple is on for every theme); outfits only set variables ----
    top = pub.get('/').text
    check('どのページも本体の log-fx.js と log-fx.css を版付きで読む', re.search(r'<script src="[^"]*viewer/log-fx\.js\?v=[^"]+" defer>', top) is not None and re.search(r'href="[^"]*viewer/log-fx\.css\?v=[^"]+"', top) is not None)
    import_zip(make_zip({'outfit.json': manifest('fx-outfit'), 'style.css': b':root { --log-fall: petal; --log-fall-colors: #f6aac2, rgb(233, 121, 158); --log-reveal: rise; }'}), use='1')
    check('動きの変数を書いた着せ替えを読み込める', 'data-log-outfit="fx-outfit"' in pub.get('/').text)
    check('着せ替えのZIPにはスクリプトを入れないまま', not any((site / 'data/log/outfits/fx-outfit').rglob('*.js')))
    post({'do': 'log_outfit_use', 'outfit': 'svg-outfit'})
    page = outfit_page('svg-outfit')
    check('編集画面でSVGを選べる', 'image/svg+xml' in page and 'flower.svg' in page)
    r = post({'do': 'log_outfit_images', 'outfit': 'svg-outfit', 'revision': str(revision_of('svg-outfit'))}, files={'images[]': ('bad.svg', b'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 8 8"><script>alert(1)</script></svg>', 'image/svg+xml')})
    check('画像を足すときもスクリプト入りのSVGは拒否', not (site / 'data/log/outfits/svg-outfit/images/bad.svg').exists() and 'script' in flash())
    post({'do': 'log_outfit_stop'})
    post({'do': 'log_outfit_delete', 'outfit': 'svg-outfit', 'revision': str(revision_of('svg-outfit'))})
    check('SVGの着せ替えも削除できる', 'svg-outfit' not in slugs())

    # --- Limits ------------------------------------------------------------------------------------------------
    for i in range(12): post({'do': 'log_outfit_create', 'name': f'数合わせ{i}'})
    check('着せ替えは10個まで', len(slugs()) == 10)
    post({'do': 'log_outfit_delete', 'outfit': 'copy-outfit', 'revision': str(revision_of('copy-outfit'))})
    check('使っていない着せ替えは削除できる', 'copy-outfit' not in slugs() and not (site / 'data/log/outfits/copy-outfit').exists())
    r = post({'do': 'log_outfit_duplicate', 'outfit': slug})
    check('複製できる', r.status == 303 and len(slugs()) == 10)

    # --- The preview frame on the edit page ----------------------------------------------------------------
    pslug = sorted(slugs())[0]
    page = outfit_page(pslug)
    check('編集ページにプレビューの枠（読む人の画面で）', 'data-outfit-preview' in page and f'src="../?outfit_preview={pslug}&amp;as=reader"' in page)
    framed = c.get(f'/?outfit_preview={pslug}&as=reader')
    csp = framed.getheader('Content-Security-Policy') or ''
    check('プレビューの応答だけ、同じサイトの枠に入れられる', "frame-ancestors 'self'" in csp and "frame-ancestors 'none'" in (pub.get('/').getheader('Content-Security-Policy') or ''))
    check('読む人の画面のプレビューには編集の道具がなく、キャッシュもしない', 'log-compose-slot' not in framed.text and 'log-edit-link' not in framed.text and 'no-store' in (framed.getheader('Cache-Control') or '') and f'data-log-outfit="{pslug}"' in framed.text)
    check('ログインしていない人の as=reader では何も変わらない', f'data-log-outfit="{pslug}"' not in pub.get(f'/?outfit_preview={pslug}&as=reader').text or pslug == '')
    check('プレビューの記事のページも、その記事のURLにプレビューの指定を付ける', re.search(r'<option value="\.\./\?id=[0-9-]+&amp;outfit_preview=' + pslug + '&amp;as=reader">', page) is not None)
    check('管理画面は同じサイトの枠を読める', "frame-src 'self'" in (c.get(f'/admin/index.php?p=outfit&id={pslug}').getheader('Content-Security-Policy') or ''))

    colors = re.search(r'data-outfit-colors data-theme="([a-z-]+)" data-defaults="([^"]+)"', page)
    defaults = json.loads(colors.group(2).replace('&quot;', '"')) if colors else {}
    check('色選び：6テーマ×9色の既定の色を渡す', len(defaults) == 6 and all(len(v) == 9 for v in defaults.values()) and defaults['light-blue']['--log-card'] == '#ffffff')
    check('色選び：9色の行', page.count('data-color-var="') == 9)

    # --- After an update: names LOG renamed or removed ---------------------------------------------------------
    cat_file = site / 'lib/css-catalog.json'
    cat = json.loads(cat_file.read_text(encoding='utf-8'))
    cat['history'].append({'version': '9.9.9', 'renamed': [{'from': '.log-old-thing', 'to': '.log-new-thing'}], 'removed': ['--log-gone']})
    cat_file.write_text(json.dumps(cat, ensure_ascii=False), encoding='utf-8')
    old_slug = sorted(slugs())[0]
    save_css(old_slug, '/* .log-old-thing in a comment */\n.log-old-thing { color: red; }\n.log-old-thing-more { content: "--log-gone"; }\n.a { width: var(--log-gone); }\n', revision_of_css(old_slug))
    page = outfit_page(old_slug)
    check('更新後：改名した名前を行番号付きで知らせる', 'id="outfit-outdated"' in page and '2行目' in page and '.log-new-thing' in page)
    check('更新後：廃止した変数も知らせる（文字列とコメントの中・似た名前は数えない）', '4行目' in page and '古くなった名前（2か所）' in page)
    check('一覧にも古い名前の数', '古い名前 2か所' in flash())
    save_css(old_slug, '.ok { color: blue; }\n', revision_of_css(old_slug))
    check('直すと知らせは消える', 'id="outfit-outdated"' not in outfit_page(old_slug))

    # --- The LOG backup carries the outfits ------------------------------------------------------------------
    def active(): return (re.search(r"'active' => '([a-z0-9-]*)'", (site / 'data/log/outfits/state.php').read_text(encoding='utf-8')) or re.search('()', '')).group(1)
    def rezip(blob, edit):
        src = zipfile.ZipFile(io.BytesIO(blob)); buf = io.BytesIO()
        with zipfile.ZipFile(buf, 'w') as z:
            for info in src.infolist():
                data = edit(info.filename, src.read(info.filename))
                if data is not None: z.writestr(info.filename, data)
        return buf.getvalue()
    def restore(blob, overwrite=True):
        return post({'do': 'log_restore', **({'overwrite': '1'} if overwrite else {})}, files={'backup': ('log.zip', blob, 'application/zip')})
    target = sorted(slugs())[0]
    post({'do': 'log_outfit_use', 'outfit': target})
    before = sorted(slugs()); was = active()
    backup = post({'do': 'log_backup'}).body
    names = zipfile.ZipFile(io.BytesIO(backup)).namelist()
    mark = json.loads(zipfile.ZipFile(io.BytesIO(backup)).read('backup.json'))
    check('バックアップに着せ替えのZIPが全部入る', sorted(n[8:-4] for n in names if n.startswith('outfits/')) == before and mark.get('outfit_active') == was == target)
    inner = zipfile.ZipFile(io.BytesIO(zipfile.ZipFile(io.BytesIO(backup)).read(f'outfits/{target}.zip')))
    check('中のZIPは書き出しと同じ形', 'outfit.json' in inner.namelist() and 'style.css' in inner.namelist())
    gone = next(s for s in before if s != was)
    post({'do': 'log_outfit_stop'}); post({'do': 'log_outfit_delete', 'outfit': gone, 'revision': str(revision_of(gone))})
    r = restore(backup)
    check('上書きの復元で着せ替えと選択が戻る', sorted(slugs()) == before and active() == was)
    bad = rezip(backup, lambda n, d: (zipfile.ZipFile(io.BytesIO(d)) and make_zip({'outfit.json': manifest(target), 'style.css': b'.a{background:url(https://example.com/t.png)}'})) if n == f'outfits/{target}.zip' else d)
    post({'do': 'log_outfit_stop'})
    css_before = (site / f'data/log/outfits/{target}/style.css').read_bytes()
    restore(bad)
    check('壊れた着せ替えの入ったバックアップは、何も変えずに拒否', active() == '' and (site / f'data/log/outfits/{target}/style.css').read_bytes() == css_before)
    restore(backup, overwrite=False)
    check('上書きなしの復元：使っていなければ選択を戻す', active() == was)
    # The restore in steps (the admin's progress screen): outfits are checked and drawn again in the steps, after the pictures.
    post({'do': 'log_outfit_stop'}); post({'do': 'log_outfit_delete', 'outfit': gone, 'revision': str(revision_of(gone))})
    begun = saved(post({'do': 'log_restore_begin', 'overwrite': '1'}, files={'backup': ('log.zip', backup, 'application/zip')}, headers=json_head))
    token = begun.get('token', '')
    total = begun.get('total', 0); done = 0; rounds = 0
    while done < total and rounds < 50:
        done = saved(post({'do': 'log_restore_step', 'token': token}, headers=json_head)).get('done', total); rounds += 1
    fin = post({'do': 'log_restore_finish', 'token': token}, headers=json_head)
    check('段階の復元でも着せ替えと選択が戻る（数に着せ替えを含む）', total >= len(before) and sorted(slugs()) == before and active() == was and saved(fin).get('ok'))
    legacy = rezip(backup, lambda n, d: None if n.startswith('outfits/') else (json.dumps({k: v for k, v in json.loads(d).items() if k != 'outfit_active'}).encode() if n == 'backup.json' else d))
    restore(legacy)
    check('着せ替えを持たない古いバックアップでも、今の着せ替えはそのまま', sorted(slugs()) == before and active() == was)


def main():
    with socket.socket() as sock: sock.bind((h.HOST, args.port))
    temp = ROOT / 'manga/dev/results' / ('outfit-test-' + secrets.token_hex(4))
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
