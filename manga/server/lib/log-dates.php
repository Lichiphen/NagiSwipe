<?php
/* Dates in the text: ages, years since and days until, counted from dates kept in the settings. MIT License (c) 2026 Lichiphen. */
declare(strict_types=1);
if (!defined('NAGIMANGA')) { http_response_code(404); exit; }

/*
 * Settings > LOG >「誕生日・記念日」keeps names with a date (YYYY-MM-DD, or MM-DD when the year is not known).
 * In a post's text, [年齢:名前] shows the age, [年数:名前] the years since (the same count, for anniversaries) and
 * [日数:名前] the days until the next one (0 on the day). English: [Age:name], [Years:name], [Days:name].
 * Counted each time a page is shown, in Japan time like every LOG date (nl_date). A 29 February date counts on
 * 1 March in other years; a date still to come counts 0 years. Code blocks and inline code are left as written.
 * The page cache is cleared once on the first visit of a new day (nl_dates_new_day), so no page keeps yesterday's number.
 * manga/docs/hooks-plan.md
 */
const NL_DATES_MAX = 30;
const NL_DATES_NAME_MAX = 20;
const NL_DATES_KINDS = ['年齢' => 'age', 'Age' => 'age', '年数' => 'age', 'Years' => 'age', '日数' => 'days', 'Days' => 'days'];
const NL_DATES_PATTERN = '/\[(年齢|Age|年数|Years|日数|Days):([^\]\[\r\n:]{1,20})\]/u';

/** The stored list, made safe: [['name' => …, 'date' => 'YYYY-MM-DD' | 'MM-DD'], …] */
function nl_dates_clean(mixed $raw): array
{
    $out = []; $seen = [];
    foreach (is_array($raw) ? array_slice(array_values($raw), 0, NL_DATES_MAX) : [] as $row) {
        if (!is_array($row)) continue;
        $name = nl_dates_name($row['name'] ?? '');
        $date = is_string($row['date'] ?? null) ? nl_dates_date($row['date']) : '';
        if ($name === '' || $date === '' || isset($seen[$name])) continue;
        $seen[$name] = true;
        $out[] = ['name' => $name, 'date' => $date];
    }
    return $out;
}
/** A name as the text calls it; '' when it cannot be one (brackets, a colon, a line break, too long). */
function nl_dates_name(mixed $v): string
{
    if (!is_string($v) || !mb_check_encoding($v, 'UTF-8')) return '';
    $v = trim($v);
    return $v !== '' && mb_strlen($v) <= NL_DATES_NAME_MAX && !preg_match('/[\[\]:\x00-\x1F\x7F]/u', $v) ? $v : '';
}
/** 'YYYY-MM-DD' or 'MM-DD' when it is a real date (29 February needs no year); '' otherwise. */
function nl_dates_date(string $v): string
{
    $v = trim($v);
    if (preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $v, $m)) return checkdate((int)$m[2], (int)$m[3], (int)$m[1]) && (int)$m[1] >= 1 ? $v : '';
    if (preg_match('/\A([0-9]{2})-([0-9]{2})\z/', $v, $m)) return checkdate((int)$m[1], (int)$m[2], 2000) ? $v : '';
    return '';
}
function nl_dates(): array { return nl_dates_clean(nl_settings()['dates'] ?? []); }
/** Today in Japan time as [year, month, day]. */
function nl_dates_today(?int $now = null): array
{
    [$y, $m, $d] = array_map('intval', explode('-', nl_date($now ?? time(), 'Y-m-d')));
    return [$y, $m, $d];
}
function nl_dates_leap(int $y): bool { return ($y % 4 === 0 && $y % 100 !== 0) || $y % 400 === 0; }
/** The month and day the date falls on in year $y: 29 February is 1 March in a common year. */
function nl_dates_on(int $m, int $d, int $y): array { return $m === 2 && $d === 29 && !nl_dates_leap($y) ? [3, 1] : [$m, $d]; }
/** The number a mark shows, or null when it cannot be counted (an age without a year). */
function nl_dates_value(string $kind, string $date, ?array $today = null): ?int
{
    [$ty, $tm, $td] = $today ?? nl_dates_today();
    $parts = array_map('intval', explode('-', $date));
    [$y, $m, $d] = count($parts) === 3 ? $parts : [0, $parts[0], $parts[1]];
    if ($kind === 'age') {
        if ($y === 0) return null;
        [$am, $ad] = nl_dates_on($m, $d, $ty);
        $years = $ty - $y - ([$tm, $td] < [$am, $ad] ? 1 : 0);
        return max(0, $years);
    }
    // Days until the next one: this year's if it is still to come (or today), else next year's.
    // A date with a year still in the future counts to that day itself.
    $todayTs = gmmktime(0, 0, 0, $tm, $td, $ty);
    if ($y > 0 && [$y, $m, $d] > [$ty, $tm, $td]) return (int)round((gmmktime(0, 0, 0, $m, $d, $y) - $todayTs) / 86400);
    [$am, $ad] = nl_dates_on($m, $d, $ty);
    $next = gmmktime(0, 0, 0, $am, $ad, $ty);
    if ($next < $todayTs) { [$am, $ad] = nl_dates_on($m, $d, $ty + 1); $next = gmmktime(0, 0, 0, $am, $ad, $ty + 1); }
    return (int)round(($next - $todayTs) / 86400);
}
/**
 * The marks in a piece of text replaced by their numbers. Inline code (`…`) is left alone. A name that is not
 * registered (or an age without a year) shows nothing to readers; the owner ($admin) sees the mark, marked.
 * $html: the result goes into HTML-building code (the number is plain; the owner's note is a span).
 */
function nl_dates_expand(string $text, bool $admin = false, bool $html = true): string
{
    // The two characters nl_dates_mark() looks for never come from the text itself.
    if (str_contains($text, "\u{E000}") || str_contains($text, "\u{E001}")) $text = str_replace(["\u{E000}", "\u{E001}"], '', $text);
    if (!str_contains($text, '[') || !preg_match(NL_DATES_PATTERN, $text)) return $text;
    $known = [];
    foreach (nl_dates() as $row) $known[$row['name']] = $row['date'];
    // The logged-in owner sees the marks to fix on the public pages too (they are never cached for the owner).
    $admin = $admin || (defined('NL_OWNER') && NL_OWNER);
    $parts = preg_split('/(`+[^`\n]*`+)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
    foreach ($parts as $i => $part) {
        if ($i % 2 === 1) continue;
        $parts[$i] = (string)preg_replace_callback(NL_DATES_PATTERN, static function (array $m) use ($known, $admin, $html): string {
            $name = trim($m[2]);
            $value = isset($known[$name]) ? nl_dates_value(NL_DATES_KINDS[$m[1]], $known[$name]) : null;
            if ($value !== null) return (string)$value;
            // The text goes through Markdown, which shows HTML as text: wrap the mark in two private-use characters,
            // and nl_dates_mark() turns them into the owner's note after Markdown.
            return $admin && $html ? "\u{E000}" . $m[0] . "\u{E001}" : '';
        }, $part);
    }
    return implode('', $parts);
}
/** A whole Markdown text: lines inside a fenced code block (``` or ~~~) are left as written. */
function nl_dates_expand_md(string $md, bool $admin = false): string
{
    $md = str_replace(["\u{E000}", "\u{E001}"], '', $md);
    if (!str_contains($md, '[')) return $md;
    $lines = explode("\n", $md); $fence = '';
    foreach ($lines as $i => $line) {
        if ($fence !== '') { if (preg_match('/\A {0,3}' . preg_quote($fence[0], '/') . '{' . strlen($fence) . ',}\s*\z/', $line)) $fence = ''; continue; }
        if (preg_match('/\A {0,3}(`{3,}|~{3,})/', $line, $m)) { $fence = $m[1]; continue; }
        $lines[$i] = nl_dates_expand($line, $admin);
    }
    return implode("\n", $lines);
}
/** After Markdown: the owner's marks (wrapped by nl_dates_expand) as a note; the text inside is already escaped. */
function nl_dates_mark(string $html, bool $admin = false): string
{
    if (!str_contains($html, "\u{E000}") && !str_contains($html, "\u{E001}")) return $html;
    // Only between tags, and only around a whole mark: inside a tag (an alt text) or anywhere else the two characters
    // just go, so nothing coming from elsewhere (a card's title, a picture's description) can open a tag.
    $title = h(nm_t('「誕生日・記念日」に登録していない名前か、年のない日付です'));
    // The note is for the owner only: readers just lose the two characters.
    $show = $admin || (defined('NL_OWNER') && NL_OWNER);
    $parts = preg_split('/(<[^>]*>)/u', $html, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$html];
    foreach ($parts as $i => $part) {
        if ($i % 2 === 0 && $show) $part = (string)preg_replace('/\x{E000}(\[(?:年齢|Age|年数|Years|日数|Days):[^\]\[\r\n:<>"]{1,20}\])\x{E001}/u', '<span class="log-date-missing" title="' . $title . '">$1</span>', $part);
        $parts[$i] = str_replace(["\u{E000}", "\u{E001}"], '', $part);
    }
    return implode('', $parts);
}
/** The marks left out (for the search index: a number that changes every year should not be found). */
function nl_dates_strip(string $text): string { return (string)preg_replace(NL_DATES_PATTERN, '', $text); }
/**
 * Once a day: when a date is registered and the day (Japan time) changed since the last visit, clear the page cache,
 * so a cached page does not keep yesterday's number. The day is kept in data/log/last-day.txt.
 */
function nl_dates_new_day(): void
{
    if (!nl_dates()) return;
    $file = nl_root() . '/last-day.txt';
    $today = nl_date(time(), 'Y-m-d');
    $last = @file_get_contents($file);
    if (is_string($last) && trim($last) === $today) return;
    try { nm_write_atomic($file, $today); } catch (Throwable) { return; }
    nm_lscache_purge();
}

// ---------------------------------------------------------------------------
// Admin: 設定 → LOG →「誕生日・記念日」
// ---------------------------------------------------------------------------

function nl_dates_input(): Closure
{
    $raw = $_POST['dates'] ?? [];
    if (!is_array($raw) || count($raw) > NL_DATES_MAX + 5) throw new UnexpectedValueException(nm_t('誕生日・記念日の設定を確かめてください'));
    $rows = []; $seen = [];
    foreach (array_values($raw) as $i => $r) {
        if (!is_array($r)) throw new UnexpectedValueException(nm_t('誕生日・記念日の設定を確かめてください'));
        $nameRaw = is_string($r['name'] ?? null) ? trim($r['name']) : '';
        $dateRaw = is_string($r['date'] ?? null) ? trim($r['date']) : '';
        if ($nameRaw === '' && $dateRaw === '') continue;
        $n = $i + 1;
        $name = nl_dates_name($nameRaw);
        if ($name === '') throw new UnexpectedValueException(nm_t('{n}行目：名前は{max}文字以内で、[ ] : を使わずに入力してください', ['n' => $n, 'max' => NL_DATES_NAME_MAX]));
        $date = nl_dates_date($dateRaw);
        if ($date === '') throw new UnexpectedValueException(nm_t('{n}行目：日付は 2001-03-15 のように（年が分からなければ 03-15 のように）入力してください', ['n' => $n]));
        if (isset($seen[$name])) throw new UnexpectedValueException(nm_t('{n}行目：同じ名前がほかの行にあります', ['n' => $n]));
        $seen[$name] = true;
        $rows[] = ['name' => $name, 'date' => $date];
    }
    if (count($rows) > NL_DATES_MAX) throw new UnexpectedValueException(nm_t('誕生日・記念日は{n}件までにしてください', ['n' => NL_DATES_MAX]));
    return static function (array $s) use ($rows): array { $s['dates'] = $rows; return $s; };
}
function nl_dates_panel(): string
{
    $rows = nl_dates();
    $today = nl_dates_today();
    $lines = '';
    foreach ([...$rows, ...array_fill(0, 3, ['name' => '', 'date' => ''])] as $i => $row) {
        $preview = '';
        if ($row['date'] !== '') {
            $age = nl_dates_value('age', $row['date'], $today);
            $days = nl_dates_value('days', $row['date'], $today);
            $preview = '<span class="note">' . h(($age !== null ? nm_t('今日：{n}', ['n' => $age]) . nm_t('、') : '') . nm_t('次まで{n}日', ['n' => $days])) . '</span>';
        }
        $lines .= '<div class="log-dates-row"><label>' . nm_t('名前') . '<input name="dates[' . $i . '][name]" maxlength="' . NL_DATES_NAME_MAX . '" value="' . h($row['name']) . '"></label>'
            . '<label>' . nm_t('日付') . '<input name="dates[' . $i . '][date]" maxlength="10" placeholder="2001-03-15" inputmode="numeric" value="' . h($row['date']) . '"></label>' . $preview . '</div>';
    }
    return '<section class="card" id="log-dates-settings"><h2>' . nm_t('誕生日・記念日') . '</h2>' . nl_settings_block('log_dates')
        . '<p class="note">' . nm_t('ここに名前と日付を登録しておくと、記事の本文に書いた目印が、表示のたびに今日の数に置き換わります。毎年記事を書き直さなくても、年齢や周年が自動で増えます。') . '</p>'
        . '<table class="table"><thead><tr><th>' . nm_t('目印') . '</th><th>' . nm_t('出すもの') . '</th></tr></thead><tbody>'
        . '<tr><td><code>[年齢:名前]</code></td><td>' . nm_t('年齢（今日までに迎えた誕生日の数）') . '</td></tr>'
        . '<tr><td><code>[年数:名前]</code></td><td>' . nm_t('何周年か（年齢と同じ数え方）') . '</td></tr>'
        . '<tr><td><code>[日数:名前]</code></td><td>' . nm_t('次の日まであと何日か（当日は0）') . '</td></tr></tbody></table>'
        . $lines
        . '<p class="note">' . nm_t('日付は 2001-03-15 のように書きます。年が分からないときは 03-15 のように書くと、[日数:名前] だけ使えます。2月29日は、うるう年でない年は3月1日に数えます。未来の日付は0歳として数えます。日付は日本時間で数え、日付が変わったあと最初の表示でページのキャッシュを消すため、古い数が残りません。名前を空にした行は消えます。{n}件まで登録できます。', ['n' => NL_DATES_MAX]) . '</p>'
        . '<p class="note">' . nm_t('記事のタイトルの行と、コード（`…` や ``` で囲んだ部分）の中では置き換えません。登録していない名前の目印は、読む人には何も表示しません（ログイン中の自分には印を付けて見せます）。') . '</p>'
        . '</div></section>';
}
