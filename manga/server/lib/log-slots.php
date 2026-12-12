<?php
/* Slots: fixed places on the public pages where the owner puts ready-made parts (who wrote this, an ad, a note). MIT License (c) 2026 Lichiphen. */
declare(strict_types=1);
if (!defined('NAGIMANGA')) { http_response_code(404); exit; }

/*
 * Layer B of manga/docs/hooks-plan.md: the places are fixed here, and so are the parts (layer A). No PHP, no outside script:
 * an ad is a picture with a link (rel="sponsored"), a note is Markdown like a fixed page.
 * Each place has its own switch, and each part in it too, so a part that looks wrong is stopped in one click.
 * An empty place prints nothing (an empty box would upset an outfit's order or grid).
 */
const NL_SLOTS = [
    'post_top' => '記事のタイトルの下',
    'post_bottom' => '記事の下（コメントの前）',
    'sidebar_top' => 'サイドバーの上',
    'footer_top' => 'フッターの上',
];
/** Places inside an article: they can also be shown on fixed pages. */
const NL_SLOTS_IN_ARTICLE = ['post_top', 'post_bottom'];
const NL_SLOT_PARTS = ['author' => 'この記事を書いた人', 'ad' => '広告枠（画像＋リンク）', 'text' => '文章（Markdown）'];
const NL_SLOT_ITEMS_MAX = 5;
const NL_SLOT_HEADING_MAX = 40;
const NL_SLOT_BIO_MAX = 300;
const NL_SLOT_TEXT_MAX = 2000;
const NL_SLOT_ALT_MAX = 200;
const NL_SLOT_LABEL_MAX = 20;
const NL_SLOT_AD_SIDE = 1200;

function nl_slots_default(): array
{
    $out = [];
    foreach (array_keys(NL_SLOTS) as $slot) $out[$slot] = ['enabled' => true, 'pages' => false, 'items' => []];
    return $out;
}
function nl_slot_line(mixed $v, int $max): string
{
    if (!is_string($v) || !mb_check_encoding($v, 'UTF-8')) return '';
    $v = trim((string)preg_replace('/[\x00-\x1F\x7F]/', ' ', $v));
    return mb_strlen($v) <= $max ? $v : mb_substr($v, 0, $max);
}
function nl_slot_text(mixed $v, int $max): string
{
    if (!is_string($v) || !mb_check_encoding($v, 'UTF-8')) return '';
    $v = trim(str_replace(["\r\n", "\r"], "\n", (string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $v)));
    return mb_strlen($v) <= $max ? $v : mb_substr($v, 0, $max);
}
function nl_slot_item_clean(mixed $raw): ?array
{
    if (!is_array($raw) || !isset(NL_SLOT_PARTS[$raw['part'] ?? ''])) return null;
    $part = (string)$raw['part'];
    $item = ['part' => $part, 'enabled' => !empty($raw['enabled']), 'heading' => nl_slot_line($raw['heading'] ?? '', NL_SLOT_HEADING_MAX)];
    if ($part === 'author') $item['text'] = nl_slot_text($raw['text'] ?? '', NL_SLOT_BIO_MAX);
    if ($part === 'text') $item['text'] = nl_slot_text($raw['text'] ?? '', NL_SLOT_TEXT_MAX);
    if ($part === 'ad') {
        $media = is_string($raw['media'] ?? null) && preg_match(NL_MEDIA_PATTERN, $raw['media']) ? $raw['media'] : '';
        $url = is_string($raw['url'] ?? null) ? nl_sidebar_url($raw['url']) : '';
        if ($media === '' || $url === '') return null;
        $item += ['media' => $media, 'url' => $url, 'alt' => nl_slot_line($raw['alt'] ?? '', NL_SLOT_ALT_MAX), 'label' => nl_slot_line($raw['label'] ?? '', NL_SLOT_LABEL_MAX), 'new_tab' => !empty($raw['new_tab'])];
    }
    return $item;
}
function nl_slots_clean(mixed $raw): array
{
    $out = nl_slots_default();
    if (!is_array($raw)) return $out;
    foreach (array_keys(NL_SLOTS) as $slot) {
        $r = $raw[$slot] ?? null;
        if (!is_array($r)) continue;
        $items = [];
        foreach (is_array($r['items'] ?? null) ? array_slice(array_values($r['items']), 0, NL_SLOT_ITEMS_MAX) : [] as $item) if ($item = nl_slot_item_clean($item)) $items[] = $item;
        $out[$slot] = ['enabled' => ($r['enabled'] ?? true) !== false, 'pages' => in_array($slot, NL_SLOTS_IN_ARTICLE, true) && !empty($r['pages']), 'items' => $items];
    }
    return $out;
}
/** Pictures the parts use: an ad's, and those a note shows ([Image:…], ./?media=…). Kept from deletion, public like the header's, carried by the backup. */
function nl_slots_media_ids(array $s): array
{
    $ids = [];
    foreach (nl_slots_clean($s['slots'] ?? null) as $slot) foreach ($slot['items'] as $item) {
        if ($item['part'] === 'ad') $ids[] = $item['media'];
        if ($item['part'] === 'text') array_push($ids, ...nl_page_media_refs($item['text']));
    }
    return array_values(array_unique($ids));
}

// ---------------------------------------------------------------------------
// Public pages
// ---------------------------------------------------------------------------

/** The profile block of the sidebar (shown there or not): its links and message are the author's too. */
function nl_slots_profile(): array
{
    foreach (nl_sidebar_settings()['items'] as $item) if (($item['kind'] ?? '') === 'links') return $item;
    return nl_links_default_item();
}
function nl_slot_author_html(array $item, array $s, bool $owner): string
{
    $profile = nl_slots_profile();
    $bio = $item['text'] !== '' ? $item['text'] : (string)($profile['message'] ?? '');
    $links = '';
    foreach ($profile['links'] ?? [] as $link) {
        $url = nl_link_url((string)($link['url'] ?? ''));
        if ($url === '') continue;
        $links .= '<a class="log-link-button" href="' . h($url) . '"' . (str_starts_with($url, 'mailto:') ? ' data-mail="' . h(substr($url, 7)) . '"' : ' target="_blank" rel="noopener noreferrer"') . '>' . nl_link_icon((string)($link['icon'] ?? 'link')) . '<span>' . h((string)($link['label'] ?? '')) . '</span></a>';
    }
    $heading = $item['heading'] !== '' ? $item['heading'] : nm_t('この記事を書いた人');
    return '<aside class="log-author-box" aria-label="' . h($heading) . '"><p class="log-author-heading">' . h($heading) . '</p><div class="log-author-body">'
        . '<div class="log-author-icon">' . nl_icon_html($s, '', 'log-avatar log-author-avatar') . '</div><div class="log-author-main">'
        . ($s['name'] !== '' ? '<p class="log-author-name">' . h($s['name']) . '</p>' : '')
        . ($bio !== '' ? '<p class="log-author-bio">' . nl2br(h(nl_dates_expand($bio, $owner, false)), false) . '</p>' : '')
        . ($links !== '' ? '<nav class="log-author-links log-link-buttons" aria-label="' . nm_t('リンク集') . '">' . $links . '</nav>' : '')
        . '</div></div></aside>';
}
function nl_slot_ad_html(array $item, bool $owner): string
{
    $m = nl_load_media($item['media']);
    if (!$m || nl_is_av($m)) return '';
    [$w, $h] = [(int)($m['w'] ?? 0), (int)($m['h'] ?? 0)];
    $label = $item['label'] !== '' ? $item['label'] : nm_t('広告');
    return '<aside class="log-slot-ad" aria-label="' . h($label) . '">' . ($item['heading'] !== '' ? '<p class="log-slot-heading">' . h($item['heading']) . '</p>' : '')
        . '<a class="log-slot-ad-link" href="' . h($item['url']) . '" rel="sponsored noopener"' . ($item['new_tab'] ? ' target="_blank"' : '') . '>'
        . '<img src="' . h(nl_media_url($m)) . '"' . ($w > 0 && $h > 0 ? ' width="' . $w . '" height="' . $h . '"' : '') . ' alt="' . h($item['alt']) . '" loading="lazy" decoding="async"></a>'
        . '<span class="log-slot-ad-label">' . h($label) . '</span></aside>';
}
function nl_slot_text_html(array $item, bool $owner): string
{
    if ($item['text'] === '') return '';
    return '<section class="log-slot-text">' . ($item['heading'] !== '' ? '<p class="log-slot-heading">' . h($item['heading']) . '</p>' : '')
        . '<div class="log-slot-text-body">' . nl_dates_mark(nl_markdown(nl_dates_expand_md($item['text'], $owner))) . '</div></section>';
}
/**
 * One place's parts as HTML, or '' when the place is off, has no part switched on, or does not belong on this page.
 * $where: 'post' (a post's own page), 'page' (a fixed page), 'other' (lists, the top).
 */
function nl_slot_html(string $slot, array $s, string $where, bool $owner = false): string
{
    if (!isset(NL_SLOTS[$slot])) return '';
    $place = nl_slots_clean($s['slots'] ?? null)[$slot];
    if (!$place['enabled']) return '';
    if (in_array($slot, NL_SLOTS_IN_ARTICLE, true) && !($where === 'post' || ($where === 'page' && $place['pages']))) return '';
    $html = '';
    foreach ($place['items'] as $item) {
        if (!$item['enabled']) continue;
        $html .= match ($item['part']) {
            'author' => nl_slot_author_html($item, $s, $owner),
            'ad' => nl_slot_ad_html($item, $owner),
            'text' => nl_slot_text_html($item, $owner),
            default => '',
        };
    }
    // A plugin may add to an open place (lib/plugins.php): never to one switched off.
    $html = nm_filter_html('log_slot', $html, $slot, $where);
    return $html === '' ? '' : '<div class="log-slot log-slot-' . str_replace('_', '-', $slot) . '">' . $html . '</div>';
}

// ---------------------------------------------------------------------------
// Admin: 設定 → LOG →「差し込み口と部品」
// ---------------------------------------------------------------------------

function nl_slot_pick(string $raw, string $at): string
{
    $raw = trim($raw);
    if ($raw === '') return '';
    $id = preg_match(NL_MEDIA_PATTERN, $raw) ? $raw : (preg_match('/[?&]media=([a-f0-9]{16})(?:&|#|\z)/', $raw, $m) ? $m[1] : '');
    $im = $id !== '' ? nl_load_media($id) : null;
    if (!$im || nl_is_av($im)) throw new UnexpectedValueException(nm_t('{at}：メディア一覧の画像のURL（./?media=…）を確かめてください', ['at' => $at]));
    return $id;
}
/** The form's values, checked before anything is stored; an ad's new picture is uploaded afterwards (nl_slots_uploads). */
function nl_slots_input(): array
{
    $raw = $_POST['slots'] ?? [];
    if (!is_array($raw)) throw new UnexpectedValueException(nm_t('差し込み口の設定を確かめてください'));
    $old = [];
    foreach (nl_slots_media_ids(nl_settings()) as $id) $old[$id] = true;
    $out = [];
    foreach (NL_SLOTS as $slot => $name) {
        $r = $raw[$slot] ?? [];
        if (!is_array($r) || !is_array($r['items'] ?? []) || count($r['items'] ?? []) > NL_SLOT_ITEMS_MAX + 1) throw new UnexpectedValueException(nm_t('差し込み口の設定を確かめてください'));
        $items = [];
        foreach (array_values($r['items'] ?? []) as $i => $it) {
            if (!is_array($it)) throw new UnexpectedValueException(nm_t('差し込み口の設定を確かめてください'));
            $part = is_string($it['part'] ?? null) ? $it['part'] : '';
            if ($part === '' || !empty($it['remove'])) continue;
            if (!isset(NL_SLOT_PARTS[$part])) throw new UnexpectedValueException(nm_t('差し込み口の設定を確かめてください'));
            $at = nm_t('「{place}」の{n}つ目', ['place' => nm_t($name), 'n' => $i + 1]);
            $heading = is_string($it['heading'] ?? null) ? trim($it['heading']) : '';
            if (mb_strlen($heading) > NL_SLOT_HEADING_MAX || preg_match('/[\x00-\x1F\x7F]/', $heading)) throw new UnexpectedValueException(nm_t('{at}：見出しは{max}文字以内の1行にしてください', ['at' => $at, 'max' => NL_SLOT_HEADING_MAX]));
            $text = is_string($it['text'] ?? null) ? trim(str_replace(["\r\n", "\r"], "\n", $it['text'])) : '';
            $max = $part === 'author' ? NL_SLOT_BIO_MAX : NL_SLOT_TEXT_MAX;
            if ($part !== 'ad' && mb_strlen($text) > $max) throw new UnexpectedValueException(nm_t('{at}：文は{max}文字以内にしてください', ['at' => $at, 'max' => $max]));
            if ($part === 'text' && $text === '') throw new UnexpectedValueException(nm_t('{at}：文を入力してください', ['at' => $at]));
            $item = ['part' => $part, 'enabled' => !empty($it['enabled']), 'heading' => $heading, 'text' => $text, 'order' => max(1, min(99, (int)($it['order'] ?? $i + 1))), 'row' => $i];
            if ($part === 'ad') {
                $rawUrl = is_string($it['url'] ?? null) ? trim($it['url']) : '';
                $url = $rawUrl === '' ? '' : nl_sidebar_url($rawUrl);
                if ($url === '') throw new UnexpectedValueException(nm_t('{at}：リンク先は https:// で始まるURLか、このLOGの中のURL（./ で始まる）にしてください', ['at' => $at]));
                $alt = is_string($it['alt'] ?? null) ? trim($it['alt']) : '';
                $label = is_string($it['label'] ?? null) ? trim($it['label']) : '';
                if (mb_strlen($alt) > NL_SLOT_ALT_MAX || preg_match('/[\x00-\x1F\x7F]/', $alt)) throw new UnexpectedValueException(nm_t('{at}：画像の説明は{max}文字以内の1行にしてください', ['at' => $at, 'max' => NL_SLOT_ALT_MAX]));
                if (mb_strlen($label) > NL_SLOT_LABEL_MAX || preg_match('/[\x00-\x1F\x7F]/', $label)) throw new UnexpectedValueException(nm_t('{at}：広告の表記は{max}文字以内の1行にしてください', ['at' => $at, 'max' => NL_SLOT_LABEL_MAX]));
                $kept = is_string($it['media'] ?? null) && isset($old[$it['media']]) ? $it['media'] : '';
                $pick = nl_slot_pick(is_string($it['pick'] ?? null) ? $it['pick'] : '', $at);
                $field = 'slot_media_' . $slot . '_' . $i;
                $file = $_FILES[$field] ?? null;
                $given = is_array($file) && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
                if (!$given && $pick === '' && $kept === '') throw new UnexpectedValueException(nm_t('{at}：広告の画像を選んでください', ['at' => $at]));
                $item += ['media' => $pick !== '' ? $pick : $kept, 'file' => $given ? $field : '', 'url' => $url, 'alt' => $alt, 'label' => $label, 'new_tab' => !empty($it['new_tab'])];
            }
            $items[] = $item;
        }
        if (count($items) > NL_SLOT_ITEMS_MAX) throw new UnexpectedValueException(nm_t('1つの差し込み口に置ける部品は{n}つまでです', ['n' => NL_SLOT_ITEMS_MAX]));
        usort($items, static fn($a, $b) => [$a['order'], $a['row']] <=> [$b['order'], $b['row']]);
        $out[$slot] = ['enabled' => !empty($r['enabled']), 'pages' => in_array($slot, NL_SLOTS_IN_ARTICLE, true) && !empty($r['pages']), 'items' => $items];
    }
    return $out;
}
/** Upload outside the settings lock, like the header pictures. Keyed by form field. */
function nl_slots_uploads(array $in): array
{
    $out = [];
    try {
        foreach ($in as $place) foreach ($place['items'] as $item) {
            if (($item['file'] ?? '') === '') continue;
            $m = nl_upload_media($_FILES[$item['file']], '', 0, NL_SLOT_AD_SIDE, 85);
            $out[$item['file']] = $m['id'];
            if (nl_is_av($m)) throw new UnexpectedValueException(nm_t('広告枠には画像を選んでください'));
        }
    } catch (Throwable $e) {
        nl_slots_uploads_undo($out);
        throw $e;
    }
    return $out;
}
/** Pictures taken in for this save, removed again when the save does not happen (nothing refers to them yet). */
function nl_slots_uploads_undo(array $uploads): void
{
    foreach ($uploads as $id) {
        if (!is_string($id) || !nl_valid_media($id) || in_array($id, nl_slots_media_ids(nl_settings()), true)) continue;
        try { nm_rmdir_recursive(nl_media_dir($id)); } catch (Throwable) {}
    }
    if ($uploads) nm_touch_content();
}
function nl_slots_apply(array $s, array $in, array $uploads): array
{
    $slots = [];
    foreach ($in as $slot => $place) {
        $items = [];
        foreach ($place['items'] as $item) {
            if ($item['part'] === 'ad' && ($item['file'] ?? '') !== '') $item['media'] = $uploads[$item['file']] ?? $item['media'];
            unset($item['order'], $item['row'], $item['file']);
            $items[] = $item;
        }
        $slots[$slot] = ['enabled' => $place['enabled'], 'pages' => $place['pages'], 'items' => $items];
    }
    $s['slots'] = nl_slots_clean($slots);
    return $s;
}
function nl_slot_row_html(string $slot, int $i, ?array $item): string
{
    $item ??= ['part' => '', 'enabled' => true, 'heading' => '', 'text' => ''];
    $part = $item['part'];
    $name = 'slots[' . $slot . '][items][' . $i . ']';
    $options = '<option value="">' . nm_t('（なし）') . '</option>';
    foreach (NL_SLOT_PARTS as $key => $label) $options .= '<option value="' . $key . '"' . ($part === $key ? ' selected' : '') . '>' . nm_t($label) . '</option>';
    $media = $part === 'ad' ? nl_load_media($item['media']) : null;
    $preview = $media ? '<img class="log-slot-edit-thumb" src="' . h('../' . nl_media_url($media, true)) . '" alt="">' : '';
    return '<fieldset class="log-slot-edit-item" data-slot-part="' . h($part) . '"><legend>' . nm_t('{n}つ目', ['n' => $i + 1]) . '</legend>'
        . '<div class="log-slot-edit-head"><label>' . nm_t('部品') . '<select name="' . $name . '[part]" data-slot-part-select>' . $options . '</select></label>'
        . '<label class="check"><input type="checkbox" name="' . $name . '[enabled]" value="1"' . ($item['enabled'] ? ' checked' : '') . '>' . nm_t('表示する') . '</label>'
        . '<label class="log-slot-edit-order">' . nm_t('順番') . '<input type="number" name="' . $name . '[order]" min="1" max="99" value="' . ($i + 1) . '"></label>'
        . ($part !== '' ? '<label class="check"><input type="checkbox" name="' . $name . '[remove]" value="1">' . nm_t('外す') . '</label>' : '') . '</div>'
        . '<div class="log-slot-edit-fields">'
        . '<label>' . nm_t('見出し（任意）') . '<input name="' . $name . '[heading]" maxlength="' . NL_SLOT_HEADING_MAX . '" value="' . h($item['heading']) . '" placeholder="' . nm_t('空欄なら部品ごとの標準') . '"></label>'
        . '<label class="log-slot-for-author log-slot-for-text">' . nm_t('文') . '<textarea name="' . $name . '[text]" rows="4" maxlength="' . NL_SLOT_TEXT_MAX . '">' . h((string)($item['text'] ?? '')) . '</textarea></label>'
        . '<p class="note log-slot-for-author">' . nm_t('「この記事を書いた人」は、アイコン・名前（LOGのデザイン）と、サイドバーの「プロフィールとリンク集」のリンクを使います。文は{n}文字まで。空欄なら、プロフィールのメッセージを出します。', ['n' => NL_SLOT_BIO_MAX]) . '</p>'
        . '<p class="note log-slot-for-text">' . nm_t('固定ページと同じMarkdownで書けます。{n}文字まで。', ['n' => NL_SLOT_TEXT_MAX]) . '</p>'
        . '<div class="log-slot-for-ad">' . $preview
        . ($media ? '<input type="hidden" name="' . $name . '[media]" value="' . h($media['id']) . '">' : '')
        . '<label>' . nm_t('画像を選ぶ') . '<input type="file" name="slot_media_' . $slot . '_' . $i . '" accept="image/*"></label>'
        . '<label>' . nm_t('またはメディア一覧の画像のURL') . '<input name="' . $name . '[pick]" placeholder="./?media=…"></label>'
        . '<label>' . nm_t('リンク先') . '<input name="' . $name . '[url]" maxlength="2000" placeholder="https://" value="' . h((string)($item['url'] ?? '')) . '"></label>'
        . '<label>' . nm_t('画像の説明（alt）') . '<input name="' . $name . '[alt]" maxlength="' . NL_SLOT_ALT_MAX . '" value="' . h((string)($item['alt'] ?? '')) . '"></label>'
        . '<label>' . nm_t('広告の表記') . '<input name="' . $name . '[label]" maxlength="' . NL_SLOT_LABEL_MAX . '" placeholder="' . nm_t('広告') . '" value="' . h((string)($item['label'] ?? '')) . '"></label>'
        . '<label class="check"><input type="checkbox" name="' . $name . '[new_tab]" value="1"' . (!empty($item['new_tab']) ? ' checked' : '') . '>' . nm_t('新しいタブで開く') . '</label>'
        . '<p class="note">' . nm_t('画像は長辺{n}pxまでに縮めて保存します。リンクには「広告」の印（rel="sponsored"）を付けます。外部のスクリプトを使う広告は置けません。', ['n' => NL_SLOT_AD_SIDE]) . '</p></div>'
        . '</div></fieldset>';
}
function nl_slots_panel(): string
{
    $slots = nl_slots_clean(nl_settings()['slots'] ?? null);
    $places = '';
    foreach (NL_SLOTS as $slot => $label) {
        $place = $slots[$slot];
        $rows = '';
        foreach ($place['items'] as $i => $item) $rows .= nl_slot_row_html($slot, $i, $item);
        if (count($place['items']) < NL_SLOT_ITEMS_MAX) $rows .= nl_slot_row_html($slot, count($place['items']), null);
        $places .= '<details class="log-slot-edit"' . ($place['items'] ? ' open' : '') . '><summary>' . nm_t($label) . ' <span class="note">' . nm_t('部品{n}つ', ['n' => count($place['items'])]) . '</span></summary>'
            . '<div class="log-slot-edit-body"><label class="check"><input type="checkbox" name="slots[' . $slot . '][enabled]" value="1"' . ($place['enabled'] ? ' checked' : '') . '>' . nm_t('この差し込み口を使う') . '</label>'
            . (in_array($slot, NL_SLOTS_IN_ARTICLE, true) ? '<label class="check"><input type="checkbox" name="slots[' . $slot . '][pages]" value="1"' . ($place['pages'] ? ' checked' : '') . '>' . nm_t('固定ページにも出す') . '</label>' : '')
            . $rows . '</div></details>';
    }
    return '<section class="card" id="log-slots-settings"><h2>' . nm_t('差し込み口と部品') . '</h2>' . nl_settings_block('log_slots')
        . '<p class="note">' . nm_t('決まった場所（差し込み口）に、用意された部品を置けます。場所ごと・部品ごとに表示を止められるので、表示が崩れたときは、その場所のチェックを外すだけで元に戻ります。') . '</p>'
        . $places
        . '<p class="note">' . nm_t('部品を増やすときは、空いている行で部品を選んで保存します。1つの場所に{n}つまで置けます。見た目は、着せ替えや追加CSSで .log-slot・.log-author-box などを使って変えられます。', ['n' => NL_SLOT_ITEMS_MAX]) . '</p>'
        . '</div></section>';
}
