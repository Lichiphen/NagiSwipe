#!/usr/bin/env python3
"""Dates in the text (lib/log-dates.php): [年齢:名前], [年数:名前], [日数:名前] counted from Settings > 誕生日・記念日.

The counting on fixed days (29 February, a date still to come, the day itself), the settings and their checks,
the marks in a post (code left alone, unknown names), the share description, search, the feed, and the daily cache clear.
Usage: python manga/dev/log_dates_test.py
"""
import argparse, json, os, re, secrets, socket, subprocess, sys
from datetime import datetime, timedelta, timezone
from urllib.parse import quote
from pathlib import Path
parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument('--port', type=int, default=5442)
args = parser.parse_args()
ROOT = next(p for p in Path(__file__).resolve().parents if (p / 'manga/server').is_dir())
sys.path.insert(0, str(ROOT / 'manga/dev'))
import attack_test as h
import log_test as base
checks = []
def check(name, ok):
    checks.append((name, bool(ok))); print(f"[{'PASS' if ok else 'FAIL'}] {name}", flush=True)


def php(site, code):
    env = dict(os.environ, NAGIMANGA_DATA=str(site / 'data'))
    cmd = h.php_cmd(0, False, site)
    prefix = "define('NAGIMANGA',true); require '" + (site / 'lib/bootstrap.php').as_posix() + "'; require '" + (site / 'lib/log.php').as_posix() + "'; "
    return subprocess.run(cmd[:cmd.index('-S')] + ['-r', prefix + code], env=env, capture_output=True, text=True, encoding='utf-8').stdout


def run(site, c, csrf):
    pub = h.Client(args.port)
    json_head = {'Accept': 'application/json'}
    def post(data, files=None, headers=None): return c.post('/admin/index.php', {'csrf': csrf, **data}, files=files, headers=headers)
    def dates(rows):
        data = {'do': 'settings_save_all', 'tab': 'log', 'sections[]': 'log_dates'}
        for i, (name, date) in enumerate(rows): data[f'dates[{i}][name]'] = name; data[f'dates[{i}][date]'] = date
        return post(data, headers=json_head)
    def ok(r):
        try: return json.loads(r.text).get('ok') is True
        except ValueError: return False

    # --- Counting on fixed days ----------------------------------------------------------------------
    cases = {
        '誕生日の前日は数えない': ("age", "2001-03-15", [2026, 3, 14], 24),
        '誕生日の当日に1つ増える': ("age", "2001-03-15", [2026, 3, 15], 25),
        '2月29日生まれ：平年は2月28日にはまだ': ("age", "2000-02-29", [2026, 2, 28], 25),
        '2月29日生まれ：平年は3月1日に増える': ("age", "2000-02-29", [2026, 3, 1], 26),
        '2月29日生まれ：うるう年は2月29日に増える': ("age", "2000-02-29", [2028, 2, 29], 28),
        '未来の日付は0歳': ("age", "2999-01-01", [2026, 12, 12], 0),
        '日数：当日は0': ("days", "03-15", [2026, 3, 15], 0),
        '日数：翌日': ("days", "03-15", [2026, 3, 14], 1),
        '日数：過ぎたら来年まで': ("days", "03-15", [2026, 3, 16], 364),
        '日数：年をまたぐ': ("days", "01-01", [2026, 12, 31], 1),
        '日数：2月29日は平年は3月1日まで': ("days", "02-29", [2026, 2, 27], 2),
        '日数：未来の日付はその日まで': ("days", "2027-01-01", [2026, 12, 31], 1),
        '年のない日付の年齢は数えない': ("age", "03-15", [2026, 3, 15], None),
    }
    for label, (kind, date, today, want) in cases.items():
        got = php(site, f"echo json_encode(nl_dates_value('{kind}', '{date}', {today}));").strip()
        check(f'計算：{label}', json.loads(got) == want)
    check('日付の形：ない日は拒否', json.loads(php(site, "echo json_encode([nl_dates_date('2001-02-30'), nl_dates_date('2001-02-29'), nl_dates_date('02-29'), nl_dates_date('13-01'), nl_dates_date('2000-02-29')]);")) == ['', '', '02-29', '', '2000-02-29'])

    # --- Settings ------------------------------------------------------------------------------------------
    post({'do': 'settings_save_all', 'tab': 'log', 'sections[]': 'log_preferences', 'visibility': 'public', 'posts_per_page': '10', 'pager_form': '1', 'pager': 'numbers', 'pager_status': '1', 'post_nav': '1'}, headers=json_head)
    check('設定画面に節がある', 'id="log-dates-settings"' in c.get('/admin/index.php?p=settings&section=log').text)
    check('ない日付を拒否', dates([('凪', '2001-02-30')]).status == 422)
    check('「:」を含む名前を拒否', dates([('な:ぎ', '2001-03-15')]).status == 422)
    check('同じ名前を拒否', dates([('凪', '2001-03-15'), ('凪', '2002-01-01')]).status == 422)
    jst = datetime.now(timezone(timedelta(hours=9))).date()
    born = jst.replace(year=jst.year - 30) if not (jst.month == 2 and jst.day == 29) else jst.replace(year=jst.year - 28)
    tomorrow = jst + timedelta(days=1)
    r = dates([('凪', born.isoformat()), ('ねこ', tomorrow.strftime('%m-%d')), ('', '')])
    check('名前と日付を保存', ok(r))
    page = c.get('/admin/index.php?p=settings&section=log').text
    check('設定画面で今日の数を見られる', f'今日：{jst.year - born.year}' in page)

    # --- Marks in a post --------------------------------------------------------------------------------
    body = 'ふたりの記録\n凪は[年齢:凪]歳。[年数:凪]周年。ねこの日まで[日数:ねこ]日。\n`[年齢:凪]` はコードのまま。\n```\n[年齢:凪]\n```\nだれ[年齢:だれ]かな。ねこ[年齢:ねこ]歳。'
    pid = json.loads(post(base.payload(body)).text)['id']
    single = pub.get('/?id=' + pid).text
    age = jst.year - born.year
    check('年齢を今日の数に', f'凪は{age}歳。' in single and f'{age}周年。' in single)
    check('日数を今日の数に', 'ねこの日まで1日。' in single)
    check('インラインのコードは置き換えない', '<code>[年齢:凪]</code>' in single)
    check('コードブロックは置き換えない', re.search(r'<pre[^>]*><code[^>]*>\[年齢:凪\]', single) is not None)
    check('登録していない名前・年のない年齢は、読む人には出さない', 'だれかな。' in single and 'ねこ歳。' in single and 'log-date-missing' not in single)
    owner = c.get('/?id=' + pid).text
    check('ログイン中の自分には印を付けて見せる', 'class="log-date-missing"' in owner and '[年齢:だれ]' in owner)
    check('共有の説明文も今日の数', re.search(r'<meta name="description" content="[^"]*凪は' + str(age) + '歳', single) is not None)
    check('RSSの説明文も今日の数', f'凪は{age}歳' in pub.get('/?feed=rss').text)
    def main_of(html): return (re.search(r'<main class="log-site-main".*?</main>', html, re.S) or re.search('', '')).group(0)
    check('検索の索引に目印を残さない', pid not in main_of(pub.get('/?q=' + quote('年齢')).text) and pid in main_of(pub.get('/?q=' + quote('周年')).text))
    check('日付が変わったら消すための日付を残す', (site / 'data/log/last-day.txt').read_text(encoding='utf-8').strip() == jst.isoformat())
    (site / 'data/log/last-day.txt').write_text('2000-01-01', encoding='utf-8')
    r = pub.get('/')
    check('前の日付なら最初の表示で書き直す', (site / 'data/log/last-day.txt').read_text(encoding='utf-8').strip() == jst.isoformat() and r.status == 200)

    post({'do': 'log_page_save', 'page_id': '', 'revision': '0', 'title': '自己紹介', 'slug': 'about', 'body': '## わたし\n凪は[年齢:凪]歳です。\n```\n[年齢:凪]\n```', 'layout': 'narrow', 'status': 'published'})
    about = pub.get('/?pg=about').text
    check('固定ページの本文も今日の数（コードブロックはそのまま）', f'凪は{age}歳です。' in about and re.search(r'<code[^>]*>\[年齢:凪\]', about) is not None)
    check('固定ページの説明文も今日の数', re.search(r'<meta name="description" content="[^"]*凪は' + str(age) + '歳', about) is not None)

    # The two private characters used for the owner's marks never open a tag, even inside a picture's description.
    img = json.loads(post({'do': 'log_upload'}, files={'image': ('a.png', h.png(40, 30, seed=2), 'image/png')}).text)['media']
    post({'do': 'log_page_save', 'page_id': '', 'revision': '0', 'title': '印', 'slug': 'marks', 'body': f'![凪は[年齢:凪]歳](./?media={img["id"]})\n\n![だれ[年齢:だれ]](./?media={img["id"]})\n\n\ue000[年齢:凪]\ue001 と \ue000<b>x</b>\ue001', 'layout': 'narrow', 'status': 'published'})
    own = c.get('/?pg=marks').text
    tag = re.search(r'<img[^>]*media=' + img['id'] + r'[^>]*>', own)
    check('画像の説明の目印も今日の数（タグは壊さない）', tag is not None and '<span' not in tag.group(0) and f'alt="凪は{age}歳"' in tag.group(0))
    check('登録していない名前の目印を含む画像の記法は、文字のまま安全に出る', re.search(r'<img[^>]*alt="だれ', own) is None)
    check('本文に紛れた私用の文字は消える', '\ue000' not in own and '\ue001' not in own and '<b>x</b>' not in own and f'{age} と' in own)

    # --- Removing a name -----------------------------------------------------------------------------------
    check('名前を空にした行は消える', ok(dates([('凪', born.isoformat()), ('', '')])) and 'ねこの日まで日。' in pub.get('/?id=' + pid).text)


def main():
    with socket.socket() as sock: sock.bind((h.HOST, args.port))
    temp = ROOT / 'manga/dev/results' / ('dates-test-' + secrets.token_hex(4))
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
