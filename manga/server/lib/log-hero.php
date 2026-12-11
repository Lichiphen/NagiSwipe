<?php
/* The top page's header image (one slide now; several make a slider later). MIT License (c) 2026 Lichiphen. */
declare(strict_types=1);
if (!defined('NAGIMANGA')) { http_response_code(404); exit; }

/*
 * settings.php keeps it as 'hero' => ['enabled' => bool, 'height' => short|normal|tall, 'slides' => [slide, …]].
 * A slide: media (required), media_sp (a picture for narrow screens, optional), alt, title, text, url.
 * It is shown under the header, outside the posts and the sidebar, on the first page of the top only
 * (manga/docs/top-slider-plan.md). Only the first slide is used until the slider comes.
 */
const NL_HERO_HEIGHTS = ['short' => '低め', 'normal' => '標準', 'tall' => '高め'];
const NL_HERO_SLIDES_MAX = 8;
const NL_HERO_ALT_MAX = 200;
const NL_HERO_TITLE_MAX = 80;
const NL_HERO_TEXT_MAX = 160;
/** Pictures taken in from the header image settings are kept small: the long side and the quality (manga/docs/top-slider-plan.md). */
const NL_HERO_MAX_SIDE = 1920;
const NL_HERO_MAX_SIDE_SP = 1200;
/** The picture quality used when taking a picture in (light 75 / normal 85 / high 92); the site-wide quality is not used here. */
const NL_HERO_QUALITIES = ['light' => ['軽め（画質75）', 75], 'normal' => ['標準（画質85）', 85], 'high' => ['高め（画質92）', 92]];

function nl_hero_default(): array { return ['enabled' => false, 'height' => 'normal', 'quality' => 'normal', 'slides' => []]; }

/** One line of text: no control characters, trimmed, cut to $max characters. */
function nl_hero_line(mixed $v, int $max): string
{
    if (!is_string($v) || !mb_check_encoding($v, 'UTF-8')) return '';
    return mb_substr(trim((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $v)), 0, $max);
}
/** A slide as stored, or null when it has no usable picture. */
function nl_hero_slide_clean(mixed $raw): ?array
{
    if (!is_array($raw) || !is_string($raw['media'] ?? null) || !nl_valid_media($raw['media'])) return null;
    $sp = is_string($raw['media_sp'] ?? null) && nl_valid_media($raw['media_sp']) ? $raw['media_sp'] : '';
    $url = is_string($raw['url'] ?? null) ? nl_sidebar_url($raw['url']) : '';
    return ['media' => $raw['media'], 'media_sp' => $sp, 'alt' => nl_hero_line($raw['alt'] ?? '', NL_HERO_ALT_MAX),
        'title' => nl_hero_line($raw['title'] ?? '', NL_HERO_TITLE_MAX), 'text' => nl_hero_line($raw['text'] ?? '', NL_HERO_TEXT_MAX), 'url' => $url];
}
/** The stored setting, made safe: unknown values fall back, broken slides are dropped. */
function nl_hero_clean(mixed $raw): array
{
    $h = nl_hero_default();
    if (!is_array($raw)) return $h;
    $h['enabled'] = ($raw['enabled'] ?? false) === true;
    if (is_string($raw['height'] ?? null) && isset(NL_HERO_HEIGHTS[$raw['height']])) $h['height'] = $raw['height'];
    if (is_string($raw['quality'] ?? null) && isset(NL_HERO_QUALITIES[$raw['quality']])) $h['quality'] = $raw['quality'];
    foreach (is_array($raw['slides'] ?? null) ? array_slice(array_values($raw['slides']), 0, NL_HERO_SLIDES_MAX) : [] as $slide) {
        if (($clean = nl_hero_slide_clean($slide)) !== null) $h['slides'][] = $clean;
    }
    return $h;
}
/** Pictures the header image uses: they count as in use (not deleted with a post, kept by a backup). */
function nl_hero_media_ids(array $s): array
{
    $ids = [];
    foreach (nl_hero_clean($s['hero'] ?? null)['slides'] as $slide) {
        $ids[] = $slide['media'];
        if ($slide['media_sp'] !== '') $ids[] = $slide['media_sp'];
    }
    return array_values(array_unique($ids));
}

/**
 * The header image under the header, or '' when it is off, has no picture, or this is not the top's first page.
 * The first slide only; its picture is the full size (the thumbnails are 320px wide) and is fetched at once.
 */
function nl_hero_html(array $s, bool $top): string
{
    $h = nl_hero_clean($s['hero'] ?? null);
    if (!$top || !$h['enabled']) return '';
    foreach ($h['slides'] as $slide) {
        $im = nl_load_media($slide['media']);
        if (!$im || nl_is_av($im)) continue;
        $sp = $slide['media_sp'] !== '' ? nl_load_media($slide['media_sp']) : null;
        $alt = $slide['alt'] !== '' ? $slide['alt'] : $slide['title'];
        $picture = '<picture>'
            . ($sp && !nl_is_av($sp) ? '<source media="(max-width: 900px)" srcset="' . h(nl_media_url($sp)) . '" width="' . (int)$sp['w'] . '" height="' . (int)$sp['h'] . '">' : '')
            . '<img class="log-hero-img" src="' . h(nl_media_url($im)) . '" width="' . (int)$im['w'] . '" height="' . (int)$im['h'] . '" alt="' . h($alt) . '" fetchpriority="high" decoding="async"></picture>';
        $caption = $slide['title'] !== '' || $slide['text'] !== ''
            ? '<div class="log-hero-caption">' . ($slide['title'] !== '' ? '<p class="log-hero-title">' . h($slide['title']) . '</p>' : '') . ($slide['text'] !== '' ? '<p class="log-hero-text">' . h($slide['text']) . '</p>' : '') . '</div>'
            : '';
        $external = preg_match('~\Ahttps?://~i', $slide['url']) === 1;
        $inner = $slide['url'] !== ''
            ? '<a class="log-hero-link" href="' . h($slide['url']) . '"' . ($external ? ' rel="noopener"' : '') . '>' . $picture . $caption . '</a>'
            : '<div class="log-hero-link">' . $picture . $caption . '</div>';
        return '<section class="log-hero log-hero-' . h($h['height']) . '" aria-label="' . nm_t('ヘッダー画像') . '"><div class="log-hero-slide">' . $inner . '</div></section>';
    }
    return '';
}

// ---------------------------------------------------------------------------
// Admin: 設定 → LOG →「トップのヘッダー画像」
// ---------------------------------------------------------------------------

/** The form's values, checked before anything is stored; the pictures are uploaded afterwards (nl_hero_uploads). */
function nl_hero_input(): array
{
    $text = static function (string $key, int $max, string $label): string {
        $v = $_POST[$key] ?? '';
        if (!is_string($v) || !mb_check_encoding($v, 'UTF-8') || preg_match('/[\x00-\x1F\x7F]/', $v) || mb_strlen(trim($v)) > $max) throw new UnexpectedValueException(nm_t('{label}は{n}文字以内の1行で入力してください', ['label' => nm_t($label), 'n' => $max]));
        return trim($v);
    };
    $height = nm_str($_POST, 'hero_height', 10) ?: 'normal';
    if (!isset(NL_HERO_HEIGHTS[$height])) throw new UnexpectedValueException(nm_t('ヘッダー画像の高さを選んでください'));
    $quality = nm_str($_POST, 'hero_quality', 10) ?: 'normal';
    if (!isset(NL_HERO_QUALITIES[$quality])) throw new UnexpectedValueException(nm_t('ヘッダー画像の画質を選んでください'));
    $rawUrl = trim(nm_str($_POST, 'hero_url', 2100));
    $url = $rawUrl === '' ? '' : nl_sidebar_url($rawUrl);
    if ($rawUrl !== '' && $url === '') throw new UnexpectedValueException(nm_t('リンク先は https:// で始まるURLか、このLOGの中のURL（./ で始まる）にしてください'));
    $enabled = nm_str($_POST, 'hero_enabled', 1) === '1';
    $file = $_FILES['hero_media'] ?? null;
    $picked = is_array($file) && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
    $kept = !empty($_POST['hero_remove_media']) ? '' : (nl_hero_clean(nl_settings()['hero'] ?? null)['slides'][0]['media'] ?? '');
    if ($enabled && !$picked && $kept === '') throw new UnexpectedValueException(nm_t('ヘッダー画像を出すには、画像を選んでください'));
    return ['enabled' => $enabled, 'height' => $height, 'quality' => $quality,
        'alt' => $text('hero_alt', NL_HERO_ALT_MAX, '画像の説明'), 'title' => $text('hero_title', NL_HERO_TITLE_MAX, '見出し'), 'text' => $text('hero_text', NL_HERO_TEXT_MAX, '短い文'), 'url' => $url,
        'remove_media' => !empty($_POST['hero_remove_media']), 'remove_media_sp' => !empty($_POST['hero_remove_media_sp'])];
}
/** An animated GIF (more than one frame) whose long side is over $side. */
function nl_hero_big_animation(string $path, int $side): bool
{
    $info = @getimagesize($path);
    if (!$info || ($info[2] ?? 0) !== IMAGETYPE_GIF || max((int)$info[0], (int)$info[1]) <= $side) return false;
    $data = (string)@file_get_contents($path, false, null, 0, 32 * 1024 * 1024);
    // Each frame of an animation starts with a graphic control extension (21 F9 04).
    return substr_count($data, "\x21\xF9\x04") > 1;
}
/** Upload outside the settings lock, like the title logo (lib/log-admin.php nl_design_uploads). */
function nl_hero_uploads(array $in): array
{
    $ids = ['media' => null, 'media_sp' => null];
    foreach (['media' => ['hero_media', NL_HERO_MAX_SIDE], 'media_sp' => ['hero_media_sp', NL_HERO_MAX_SIDE_SP]] as $key => [$field, $side]) {
        $file = $_FILES[$field] ?? null;
        if (is_array($file) && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            // An animated GIF cannot be scaled down without losing its animation: refuse one over the limit.
            if (is_string($file['tmp_name'] ?? null) && is_file($file['tmp_name']) && nl_hero_big_animation($file['tmp_name'], $side)) throw new UnexpectedValueException(nm_t('動くGIFは長辺{n}px以内にしてください', ['n' => $side]));
            $m = nl_upload_media($file, '', 0, $side, NL_HERO_QUALITIES[$in['quality']][1]);
            if (nl_is_av($m)) throw new UnexpectedValueException(nm_t('ヘッダー画像には画像を選んでください'));
            $ids[$key] = $m['id'];
        }
    }
    return $ids;
}
function nl_hero_apply(array $s, array $in, array $uploads): array
{
    $old = nl_hero_clean($s['hero'] ?? null)['slides'][0] ?? null;
    $media = $uploads['media'] ?? ($in['remove_media'] ? '' : ($old['media'] ?? ''));
    $sp = $uploads['media_sp'] ?? ($in['remove_media_sp'] || $media === '' ? '' : ($old['media_sp'] ?? ''));
    if ($in['enabled'] && $media === '') throw new UnexpectedValueException(nm_t('ヘッダー画像を出すには、画像を選んでください'));
    $slides = $media === '' ? [] : [['media' => $media, 'media_sp' => $sp, 'alt' => $in['alt'], 'title' => $in['title'], 'text' => $in['text'], 'url' => $in['url']]];
    $s['hero'] = nl_hero_clean(['enabled' => $in['enabled'], 'height' => $in['height'], 'quality' => $in['quality'], 'slides' => $slides]);
    return $s;
}
function nl_hero_panel(): string
{
    $s = nl_settings();
    $h = nl_hero_clean($s['hero'] ?? null);
    $slide = $h['slides'][0] ?? ['media' => '', 'media_sp' => '', 'alt' => '', 'title' => '', 'text' => '', 'url' => ''];
    $im = $slide['media'] !== '' ? nl_load_media($slide['media']) : null;
    $sp = $slide['media_sp'] !== '' ? nl_load_media($slide['media_sp']) : null;
    $accept = 'image/jpeg,image/png,image/webp,image/gif,image/avif,image/bmp,image/svg+xml,.svg';
    $heights = '';
    foreach (NL_HERO_HEIGHTS as $key => $label) $heights .= '<option value="' . h($key) . '"' . ($key === $h['height'] ? ' selected' : '') . '>' . h(nm_t($label)) . '</option>';
    $qualities = '';
    foreach (NL_HERO_QUALITIES as $key => [$label]) $qualities .= '<option value="' . h($key) . '"' . ($key === $h['quality'] ? ' selected' : '') . '>' . h(nm_t($label)) . '</option>';
    $preview = static fn(?array $m, string $empty) => $m ? '<img src="' . h('../' . nl_media_url($m)) . '" alt="">' : '<span class="note">' . nm_t($empty) . '</span>';
    return '<section class="card" id="log-hero-settings"><h2>' . nm_t('トップのヘッダー画像') . '</h2>' . nl_settings_block('log_hero')
        . '<p class="note">' . nm_t('トップページの1ページ目で、サイト名の下に大きな画像を1枚出します。検索・タグ・カテゴリの一覧、2ページ目以降、記事や固定ページには出しません。トップを固定ページにしている場合は、その固定ページで出します。') . '</p>'
        . '<label class="check"><input type="checkbox" name="hero_enabled" value="1"' . ($h['enabled'] ? ' checked' : '') . '>' . nm_t('ヘッダー画像を出す') . '</label>'
        . '<div class="log-hero-preview">' . $preview($im, '未設定') . '</div>'
        . '<label>' . nm_t('画像') . '<input type="file" name="hero_media" accept="' . $accept . '"></label>'
        . '<p class="note">' . nm_t('横長の画像（例：1920×800px）が向いています。枠に合わせて切り抜いて表示します。読み込みを軽くするため、長辺{n}pxまでに縮めて保存します。', ['n' => NL_HERO_MAX_SIDE]) . '</p>'
        . ($im ? '<label class="check"><input type="checkbox" name="hero_remove_media" value="1">' . nm_t('ヘッダー画像を外す') . '</label>' : '')
        . '<h3>' . nm_t('スマホ用の画像（任意）') . '</h3><div class="log-hero-preview is-narrow">' . $preview($sp, 'なし（パソコンと同じ画像を使います）') . '</div>'
        . '<label>' . nm_t('スマホ用の画像') . '<input type="file" name="hero_media_sp" accept="' . $accept . '"></label>'
        . '<p class="note">' . nm_t('幅900px以下の画面で、こちらを使います。縦長寄りの画像（例：1080×1080px）にすると、スマホで大きく見せられます。長辺{n}pxまでに縮めて保存します。', ['n' => NL_HERO_MAX_SIDE_SP]) . '</p>'
        . ($sp ? '<label class="check"><input type="checkbox" name="hero_remove_media_sp" value="1">' . nm_t('スマホ用の画像を外す') . '</label>' : '')
        . '<label>' . nm_t('画像の説明') . '<input name="hero_alt" maxlength="' . NL_HERO_ALT_MAX . '" value="' . h($slide['alt']) . '"></label>'
        . '<p class="note">' . nm_t('画面の読み上げで使います。空欄のときは見出しを使います。') . '</p>'
        . '<label>' . nm_t('見出し（任意）') . '<input name="hero_title" maxlength="' . NL_HERO_TITLE_MAX . '" value="' . h($slide['title']) . '"></label>'
        . '<label>' . nm_t('短い文（任意）') . '<input name="hero_text" maxlength="' . NL_HERO_TEXT_MAX . '" value="' . h($slide['text']) . '"></label>'
        . '<p class="note">' . nm_t('見出しと短い文は、画像の左下に重ねて表示します。') . '</p>'
        . '<label>' . nm_t('リンク先（任意）') . '<input name="hero_url" maxlength="2000" inputmode="url" placeholder="./20261211223454" value="' . h($slide['url']) . '"></label>'
        . '<p class="note">' . nm_t('画像を押したときに開くページです。このLOGの記事や固定ページ（./ で始まるURL）か、https:// で始まるURLを書きます。空欄なら押しても何も起きません。') . '</p>'
        . '<label>' . nm_t('高さ') . '<select name="hero_height">' . $heights . '</select></label>'
        . '<label>' . nm_t('画質') . '<select name="hero_quality">' . $qualities . '</select></label>'
        . '<p class="note">' . nm_t('画像を取り込むときの画質です。軽めほどページが速く開き、高めほどくっきりします。暗い帯を重ねて切り抜くため、標準でも違いはほとんど分かりません。選び直したときは、画像を入れ直すと反映します。') . '</p>'
        . '</div></section>';
}
