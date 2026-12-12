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

/** Seconds between slides; 0 = no automatic advance. */
const NL_HERO_AUTOPLAY = [0, 4, 6, 8, 10];
/** What pressing a slide does: nothing, open the picture in the image viewer, or go to its link. */
const NL_HERO_LINKS = ['none' => 'なし（画像を見せるだけ）', 'zoom' => '画像を大きく表示', 'url' => 'リンク先へ移動'];
const NL_HERO_LABEL_MAX = 30;

/** Where the slides come from: the pictures chosen here, or the pinned posts (their first picture, title and date). */
const NL_HERO_SOURCES = ['images' => '選んだ画像', 'pins' => 'ピン留めした記事'];
function nl_hero_default(): array { return ['enabled' => false, 'source' => 'images', 'height' => 'normal', 'quality' => 'normal', 'autoplay' => 6, 'slides' => []]; }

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
    // Slides saved before the link choice had only a URL: a URL means "go there".
    $link = is_string($raw['link'] ?? null) && isset(NL_HERO_LINKS[$raw['link']]) ? $raw['link'] : ($url !== '' ? 'url' : 'none');
    if ($link === 'url' && $url === '') $link = 'none';
    return ['media' => $raw['media'], 'media_sp' => $sp, 'alt' => nl_hero_line($raw['alt'] ?? '', NL_HERO_ALT_MAX),
        'title' => nl_hero_line($raw['title'] ?? '', NL_HERO_TITLE_MAX), 'text' => nl_hero_line($raw['text'] ?? '', NL_HERO_TEXT_MAX),
        'link' => $link, 'url' => $url, 'label' => nl_hero_line($raw['label'] ?? '', NL_HERO_LABEL_MAX), 'new_tab' => ($raw['new_tab'] ?? false) === true];
}
/** The stored setting, made safe: unknown values fall back, broken slides are dropped. */
function nl_hero_clean(mixed $raw): array
{
    $h = nl_hero_default();
    if (!is_array($raw)) return $h;
    $h['enabled'] = ($raw['enabled'] ?? false) === true;
    if (is_string($raw['source'] ?? null) && isset(NL_HERO_SOURCES[$raw['source']])) $h['source'] = $raw['source'];
    if (is_string($raw['height'] ?? null) && isset(NL_HERO_HEIGHTS[$raw['height']])) $h['height'] = $raw['height'];
    if (is_string($raw['quality'] ?? null) && isset(NL_HERO_QUALITIES[$raw['quality']])) $h['quality'] = $raw['quality'];
    if (in_array($raw['autoplay'] ?? null, NL_HERO_AUTOPLAY, true)) $h['autoplay'] = $raw['autoplay'];
    foreach (is_array($raw['slides'] ?? null) ? array_slice(array_values($raw['slides']), 0, NL_HERO_SLIDES_MAX) : [] as $slide) {
        if (($clean = nl_hero_slide_clean($slide)) !== null) $h['slides'][] = $clean;
    }
    return $h;
}
/*
 * The large version (l_<file>, long side NL_HERO_MAX_SIDE) of a library picture that is bigger: the header image and
 * the slider use it instead of the full size (up to 4096px). Made when the owner saves the settings; a public request
 * that finds none makes it under a lock. It can be made again from the full size, so backups leave it out.
 */
function nl_media_large_need(array $m): bool
{
    return !nl_is_av($m) && in_array(strtolower(pathinfo((string)$m['f'], PATHINFO_EXTENSION)), ['webp', 'jpg'], true) && max((int)$m['w'], (int)$m['h']) > NL_HERO_MAX_SIDE;
}
function nl_media_large_file(array $m): string { return nl_media_dir($m['id']) . '/l_' . $m['f']; }
/** [width, height] of the picture the header image shows. */
function nl_media_large_size(array $m): array
{
    $w = max(1, (int)$m['w']); $h = max(1, (int)$m['h']);
    if (!nl_media_large_need($m)) return [$w, $h];
    $k = NL_HERO_MAX_SIDE / max($w, $h);
    return [max(1, (int)round($w * $k)), max(1, (int)round($h * $k))];
}
function nl_media_large_url(array $m): string
{
    if (!nl_media_large_need($m)) return nl_media_url($m);
    return './?media=' . $m['id'] . '&size=l&v=' . $m['revision'] . '&format=image.' . pathinfo($m['f'], PATHINFO_EXTENSION);
}
function nl_media_large_make(array $m, int $quality): bool
{
    if (!nl_media_large_need($m)) return false;
    return (bool)nm_with_lock('log-media-large', static function () use ($m, $quality): bool {
        $out = nl_media_large_file($m);
        if (is_file($out)) return true;
        // Public pages do not load the image tools otherwise.
        require_once __DIR__ . '/image.php';
        $src = nl_media_dir($m['id']) . '/' . $m['f'];
        $ext = strtolower(pathinfo($m['f'], PATHINFO_EXTENSION));
        $im = $ext === 'webp' ? (function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($src) : false) : @imagecreatefromjpeg($src);
        if (!$im) return false;
        [$w, $h] = nl_media_large_size(['w' => imagesx($im), 'h' => imagesy($im)] + $m);
        $dst = imagecreatetruecolor($w, $h);
        imagealphablending($dst, false); imagesavealpha($dst, true);
        imagecopyresampled($dst, $im, 0, 0, 0, 0, $w, $h, imagesx($im), imagesy($im));
        imagedestroy($im);
        $ok = nm_encode($dst, $out, $ext, $quality);
        imagedestroy($dst);
        return $ok;
    });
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

/** A small line icon for the slider's buttons (drawn with the current colour). */
function nl_hero_icon(string $name): string
{
    $path = match ($name) { 'prev' => 'M15 5l-7 7 7 7', 'next' => 'M9 5l7 7-7 7', 'pause' => 'M9 5v14M15 5v14', default => 'M8 5l11 7-11 7z' };
    return '<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><path d="' . $path . '" fill="' . ($name === 'play' ? 'currentColor' : 'none') . '" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/></svg>';
}
/** One slide's markup, or null when its picture is gone. $first: fetched at once; the others wait until needed. */
function nl_hero_slide_html(array $slide, bool $first, string $label): ?string
{
    $im = nl_load_media($slide['media']);
    if (!$im || nl_is_av($im)) return null;
    $sp = $slide['media_sp'] !== '' ? nl_load_media($slide['media_sp']) : null;
    if ($sp && nl_is_av($sp)) $sp = null;
    $alt = $slide['alt'] !== '' ? $slide['alt'] : $slide['title'];
    [$w, $h] = nl_media_large_size($im);
    $load = $first ? ' fetchpriority="high" decoding="async"' : ' loading="lazy" decoding="async"';
    $picture = '<picture>';
    if ($sp) { [$sw, $sh] = nl_media_large_size($sp); $picture .= '<source media="(max-width: 900px)" srcset="' . h(nl_media_large_url($sp)) . '" width="' . $sw . '" height="' . $sh . '">'; }
    $picture .= '<img class="log-hero-img" src="' . h(nl_media_large_url($im)) . '" width="' . $w . '" height="' . $h . '" alt="' . h($alt) . '"' . $load . '></picture>';
    $button = $slide['link'] === 'url' && $slide['label'] !== '' ? '<span class="log-hero-button">' . h($slide['label']) . '</span>' : '';
    $caption = $slide['title'] !== '' || $slide['text'] !== '' || $button !== ''
        ? '<div class="log-hero-caption">' . ($slide['title'] !== '' ? '<p class="log-hero-title">' . h($slide['title']) . '</p>' : '') . ($slide['text'] !== '' ? '<p class="log-hero-text">' . h($slide['text']) . '</p>' : '') . $button . '</div>'
        : '';
    $inner = $picture . $caption;
    if ($slide['link'] === 'url') {
        $external = preg_match('~\Ahttps?://~i', $slide['url']) === 1;
        $inner = '<a class="log-hero-link" href="' . h($slide['url']) . '"' . ($slide['new_tab'] ? ' target="_blank" rel="noopener"' : ($external ? ' rel="noopener"' : '')) . '>' . $inner . '</a>';
    } elseif ($slide['link'] === 'zoom') {
        // The image viewer (NagiSwipe) opens links marked like the posts' pictures; it shows the full size.
        $inner = '<a class="log-hero-link imagelink" href="' . h(nl_media_url($im)) . '" data-ns-width="' . (int)$im['w'] . '" data-ns-height="' . (int)$im['h'] . '">' . $inner . '</a>';
    } else {
        $inner = '<div class="log-hero-link">' . $inner . '</div>';
    }
    return '<div class="log-hero-slide"' . ($label !== '' ? ' role="group" aria-roledescription="' . nm_t('スライド') . '" aria-label="' . h($label) . '"' : '') . '>' . $inner . '</div>';
}
/**
 * The header image under the header, or '' when it is off, has no picture, or this is not the top's first page.
 * One slide is a still picture; two or more make a slider (viewer/log-hero.js adds the buttons, swiping, dragging and
 * the automatic advance; without it the slides still scroll sideways one at a time).
 */
/**
 * Slides made from the pinned posts, in the pins' order: each post's first picture, its title and date, a link to it.
 * Posts that are not published, locked, or rated (sensitive, R-18, R-18G, the post or any of its pictures) are left out,
 * as are posts without a picture. The posts stay in the list below too.
 */
function nl_hero_pin_slides(): array
{
    $slides = [];
    foreach (nl_pins() as $id) {
        if (count($slides) >= NL_HERO_SLIDES_MAX) break;
        $p = nl_load_post((string)$id);
        if (!$p || ($p['status'] ?? '') !== 'published' || nl_is_locked($p) || nl_post_rating($p) !== '') continue;
        foreach ($p['media'] ?? [] as $mid) {
            if (!is_string($mid) || !($m = nl_load_media($mid)) || nl_is_av($m) || nl_is_svg($m)) continue;
            $title = nl_post_title($p, NL_HERO_TITLE_MAX);
            $slides[] = ['media' => $mid, 'media_sp' => '', 'alt' => $title, 'title' => $title, 'text' => nl_date((int)$p['created'], 'Y/m/d'),
                'link' => 'url', 'url' => nl_post_url($p['id']), 'label' => '', 'new_tab' => false];
            break;
        }
    }
    return $slides;
}
function nl_hero_html(array $s, bool $top): string
{
    $h = nl_hero_clean($s['hero'] ?? null);
    if (!$top || !$h['enabled']) return '';
    $source = $h['source'] === 'pins' ? nl_hero_pin_slides() : $h['slides'];
    $slides = array_values(array_filter($source, static fn($slide) => ($m = nl_load_media($slide['media'])) && !nl_is_av($m)));
    $n = count($slides);
    if ($n === 0) return '';
    $class = 'log-hero log-hero-' . h($h['height']);
    if ($n === 1) return '<section class="' . $class . '" aria-label="' . nm_t('ヘッダー画像') . '">' . nl_hero_slide_html($slides[0], true, '') . '</section>';
    $items = ''; $dots = '';
    foreach ($slides as $i => $slide) {
        $items .= nl_hero_slide_html($slide, $i === 0, ($i + 1) . ' / ' . $n);
        $dots .= '<button type="button" class="log-hero-dot" aria-label="' . nm_t('{n}枚目へ', ['n' => $i + 1]) . '"' . ($i === 0 ? ' aria-current="true"' : '') . '></button>';
    }
    return '<section class="' . $class . ' is-slider" aria-roledescription="' . nm_t('スライドショー') . '" aria-label="' . nm_t('ヘッダー画像') . '" data-hero-autoplay="' . (int)$h['autoplay'] . '"'
        . ' data-label-pause="' . nm_t('自動送りを止める') . '" data-label-play="' . nm_t('自動送りを再開する') . '">'
        . '<div class="log-hero-track" aria-live="off">' . $items . '</div>'
        . '<div class="log-hero-controls" hidden>'
        . '<button type="button" class="log-hero-prev" aria-label="' . nm_t('前のスライド') . '">' . nl_hero_icon('prev') . '</button>'
        . ($h['autoplay'] > 0 ? '<button type="button" class="log-hero-pause" aria-pressed="false" aria-label="' . nm_t('自動送りを止める') . '">' . nl_hero_icon('pause') . nl_hero_icon('play') . '</button>' : '')
        . '<div class="log-hero-dots">' . $dots . '</div>'
        . '<button type="button" class="log-hero-next" aria-label="' . nm_t('次のスライド') . '">' . nl_hero_icon('next') . '</button>'
        . '</div></section>';
}

// ---------------------------------------------------------------------------
// Admin: 設定 → LOG →「トップのヘッダー画像」
// ---------------------------------------------------------------------------

/** A picture from the media library, given as its ID or a URL with media=<ID> (the library's「URL」button copies one). */
function nl_hero_pick(string $raw, int $n): string
{
    $raw = trim($raw);
    if ($raw === '') return '';
    $id = preg_match(NL_MEDIA_PATTERN, $raw) ? $raw : (preg_match('/[?&]media=([a-f0-9]{16})(?:&|#|\z)/', $raw, $m) ? $m[1] : '');
    $im = $id !== '' ? nl_load_media($id) : null;
    if (!$im || nl_is_av($im)) throw new UnexpectedValueException(nm_t('{n}枚目：メディア一覧の画像のURL（./?media=…）を確かめてください', ['n' => $n]));
    return $id;
}
function nl_hero_file_given(string $field): bool
{
    $file = $_FILES[$field] ?? null;
    return is_array($file) && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
}
/** The form's values, checked before anything is stored; the pictures are uploaded afterwards (nl_hero_uploads). */
function nl_hero_input(): array
{
    $line = static function (mixed $v, int $max, string $label, int $n): string {
        if ($v === null) return '';
        if (!is_string($v) || !mb_check_encoding($v, 'UTF-8') || preg_match('/[\x00-\x1F\x7F]/', $v) || mb_strlen(trim($v)) > $max) throw new UnexpectedValueException(nm_t('{n}枚目：{label}は{max}文字以内の1行で入力してください', ['n' => $n, 'label' => nm_t($label), 'max' => $max]));
        return trim($v);
    };
    $height = nm_str($_POST, 'hero_height', 10) ?: 'normal';
    if (!isset(NL_HERO_HEIGHTS[$height])) throw new UnexpectedValueException(nm_t('ヘッダー画像の高さを選んでください'));
    $quality = nm_str($_POST, 'hero_quality', 10) ?: 'normal';
    if (!isset(NL_HERO_QUALITIES[$quality])) throw new UnexpectedValueException(nm_t('ヘッダー画像の画質を選んでください'));
    $autoplay = (int)(nm_str($_POST, 'hero_autoplay', 3) ?: '6');
    if (!in_array($autoplay, NL_HERO_AUTOPLAY, true)) throw new UnexpectedValueException(nm_t('自動送りの間隔を選んでください'));
    $raw = $_POST['hero_slides'] ?? [];
    if (!is_array($raw) || count($raw) > NL_HERO_SLIDES_MAX + 1) throw new UnexpectedValueException(nm_t('ヘッダー画像の設定を確かめてください'));
    $old = [];
    foreach (nl_hero_clean(nl_settings()['hero'] ?? null)['slides'] as $slide) { $old[$slide['media']] = true; if ($slide['media_sp'] !== '') $old[$slide['media_sp']] = true; }
    $rows = [];
    foreach (array_values($raw) as $i => $r) {
        if (!is_array($r)) throw new UnexpectedValueException(nm_t('ヘッダー画像の設定を確かめてください'));
        $n = $i + 1;
        if (!empty($r['remove'])) continue;
        $row = (string)($r['row'] ?? '');
        if (!preg_match('/\A[0-9]{1,2}\z/', $row)) throw new UnexpectedValueException(nm_t('ヘッダー画像の設定を確かめてください'));
        $kept = is_string($r['media'] ?? null) && isset($old[$r['media']]) ? $r['media'] : '';
        $keptSp = is_string($r['media_sp'] ?? null) && isset($old[$r['media_sp']]) && empty($r['remove_sp']) ? $r['media_sp'] : '';
        $pick = nl_hero_pick(is_string($r['pick'] ?? null) ? $r['pick'] : '', $n);
        $pickSp = nl_hero_pick(is_string($r['pick_sp'] ?? null) ? $r['pick_sp'] : '', $n);
        $link = is_string($r['link'] ?? null) && isset(NL_HERO_LINKS[$r['link']]) ? $r['link'] : 'none';
        $rawUrl = trim(is_string($r['url'] ?? null) ? $r['url'] : '');
        $url = $rawUrl === '' ? '' : nl_sidebar_url($rawUrl);
        if ($rawUrl !== '' && $url === '') throw new UnexpectedValueException(nm_t('{n}枚目：リンク先は https:// で始まるURLか、このLOGの中のURL（./ で始まる）にしてください', ['n' => $n]));
        if ($link === 'url' && $url === '') throw new UnexpectedValueException(nm_t('{n}枚目：リンク先のURLを入力してください', ['n' => $n]));
        $item = ['row' => (int)$row, 'media' => $pick !== '' ? $pick : $kept, 'media_sp' => $pickSp !== '' ? $pickSp : $keptSp,
            'file' => nl_hero_file_given('hero_media_' . $row), 'file_sp' => nl_hero_file_given('hero_media_sp_' . $row),
            'alt' => $line($r['alt'] ?? '', NL_HERO_ALT_MAX, '画像の説明', $n), 'title' => $line($r['title'] ?? '', NL_HERO_TITLE_MAX, '見出し', $n),
            'text' => $line($r['text'] ?? '', NL_HERO_TEXT_MAX, '短い文', $n), 'link' => $link, 'url' => $url,
            'label' => $line($r['label'] ?? '', NL_HERO_LABEL_MAX, 'ボタンの文字', $n), 'new_tab' => !empty($r['new_tab']),
            'order' => max(1, min(99, (int)($r['order'] ?? $n)))];
        $filled = $item['media'] !== '' || $item['file'];
        $touched = $item['alt'] . $item['title'] . $item['text'] . $item['url'] . $item['label'] !== '' || $item['file_sp'] || $item['media_sp'] !== '';
        if (!$filled && !$touched) continue;
        if (!$filled) throw new UnexpectedValueException(nm_t('{n}枚目：画像を選んでください', ['n' => $n]));
        $rows[] = $item;
    }
    if (count($rows) > NL_HERO_SLIDES_MAX) throw new UnexpectedValueException(nm_t('ヘッダー画像は{n}枚までにしてください', ['n' => NL_HERO_SLIDES_MAX]));
    usort($rows, static fn($a, $b) => [$a['order'], $a['row']] <=> [$b['order'], $b['row']]);
    $enabled = nm_str($_POST, 'hero_enabled', 1) === '1';
    $source = nm_str($_POST, 'hero_source', 10) ?: 'images';
    if (!isset(NL_HERO_SOURCES[$source])) throw new UnexpectedValueException(nm_t('スライドの元を選んでください'));
    if ($enabled && $source === 'images' && !$rows) throw new UnexpectedValueException(nm_t('ヘッダー画像を出すには、画像を選んでください'));
    return ['enabled' => $enabled, 'source' => $source, 'height' => $height, 'quality' => $quality, 'autoplay' => $autoplay, 'rows' => $rows];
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
/** Upload outside the settings lock, like the title logo (lib/log-admin.php nl_design_uploads). Keyed by row. */
function nl_hero_uploads(array $in): array
{
    $out = [];
    foreach ($in['rows'] as $row) {
        foreach (['media' => ['hero_media_', NL_HERO_MAX_SIDE], 'media_sp' => ['hero_media_sp_', NL_HERO_MAX_SIDE_SP]] as $key => [$prefix, $side]) {
            $file = $_FILES[$prefix . $row['row']] ?? null;
            if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;
            // An animated GIF cannot be scaled down without losing its animation: refuse one over the limit.
            if (is_string($file['tmp_name'] ?? null) && is_file($file['tmp_name']) && nl_hero_big_animation($file['tmp_name'], $side)) throw new UnexpectedValueException(nm_t('動くGIFは長辺{n}px以内にしてください', ['n' => $side]));
            $m = nl_upload_media($file, '', 0, $side, NL_HERO_QUALITIES[$in['quality']][1]);
            if (nl_is_av($m)) throw new UnexpectedValueException(nm_t('ヘッダー画像には画像を選んでください'));
            $out[$row['row']][$key] = $m['id'];
        }
    }
    return $out;
}
function nl_hero_apply(array $s, array $in, array $uploads): array
{
    $slides = [];
    foreach ($in['rows'] as $row) {
        $media = $uploads[$row['row']]['media'] ?? $row['media'];
        if ($media === '') continue;
        $slides[] = ['media' => $media, 'media_sp' => $uploads[$row['row']]['media_sp'] ?? $row['media_sp'], 'alt' => $row['alt'], 'title' => $row['title'], 'text' => $row['text'],
            'link' => $row['link'], 'url' => $row['url'], 'label' => $row['label'], 'new_tab' => $row['new_tab']];
    }
    $s['hero'] = nl_hero_clean(['enabled' => $in['enabled'], 'source' => $in['source'], 'height' => $in['height'], 'quality' => $in['quality'], 'autoplay' => $in['autoplay'], 'slides' => $slides]);
    // Library pictures larger than the header needs get their large version now, not on a reader's first visit.
    $quality = NL_HERO_QUALITIES[$in['quality']][1];
    foreach (nl_hero_media_ids($s) as $id) if (($m = nl_load_media($id)) && nl_media_large_need($m)) nl_media_large_make($m, $quality);
    // Slides from the pinned posts: their pictures too, so the first readers do not all wait for the resizing.
    if ($s['hero']['source'] === 'pins') foreach (nl_hero_pin_slides() as $slide) if (($m = nl_load_media($slide['media'])) && nl_media_large_need($m)) nl_media_large_make($m, $quality);
    return $s;
}
function nl_hero_row_html(int $row, ?array $slide, int $count): string
{
    $slide ??= ['media' => '', 'media_sp' => '', 'alt' => '', 'title' => '', 'text' => '', 'link' => 'none', 'url' => '', 'label' => '', 'new_tab' => false];
    $name = static fn(string $k) => 'hero_slides[' . $row . '][' . $k . ']';
    $im = $slide['media'] !== '' ? nl_load_media($slide['media']) : null;
    $sp = $slide['media_sp'] !== '' ? nl_load_media($slide['media_sp']) : null;
    $accept = 'image/jpeg,image/png,image/webp,image/gif,image/avif,image/bmp,image/svg+xml,.svg';
    $orders = '';
    for ($i = 1; $i <= $count; $i++) $orders .= '<option value="' . $i . '"' . ($i === $row + 1 ? ' selected' : '') . '>' . $i . '</option>';
    $links = '';
    foreach (NL_HERO_LINKS as $key => $label) $links .= '<option value="' . h($key) . '"' . ($key === $slide['link'] ? ' selected' : '') . '>' . h(nm_t($label)) . '</option>';
    $thumb = static fn(?array $m) => $m ? '<img src="' . h('../' . nl_media_url($m, true)) . '" alt="">' : '<span class="note">' . nm_t('未設定') . '</span>';
    return '<fieldset class="log-hero-row"><legend>' . ($im ? nm_t('{n}枚目', ['n' => $row + 1]) : nm_t('スライドを足す（任意）')) . '</legend>'
        . '<input type="hidden" name="' . $name('row') . '" value="' . $row . '">'
        . '<input type="hidden" name="' . $name('media') . '" value="' . h($slide['media']) . '"><input type="hidden" name="' . $name('media_sp') . '" value="' . h($slide['media_sp']) . '">'
        . '<div class="log-hero-preview">' . $thumb($im) . '</div>'
        . '<label>' . nm_t('画像を選ぶ') . '<input type="file" name="hero_media_' . $row . '" accept="' . $accept . '"></label>'
        . '<label>' . nm_t('またはメディア一覧の画像のURL') . '<input name="' . $name('pick') . '" maxlength="300" placeholder="./?media=…" value=""></label>'
        . '<details class="log-hero-sp"><summary>' . nm_t('スマホ用の画像（任意）') . '</summary><div class="log-hero-preview is-narrow">' . $thumb($sp) . '</div>'
        . '<label>' . nm_t('スマホ用の画像') . '<input type="file" name="hero_media_sp_' . $row . '" accept="' . $accept . '"></label>'
        . '<label>' . nm_t('またはメディア一覧の画像のURL') . '<input name="' . $name('pick_sp') . '" maxlength="300" placeholder="./?media=…" value=""></label>'
        . ($sp ? '<label class="check"><input type="checkbox" name="' . $name('remove_sp') . '" value="1">' . nm_t('スマホ用の画像を外す') . '</label>' : '') . '</details>'
        . '<label>' . nm_t('画像の説明') . '<input name="' . $name('alt') . '" maxlength="' . NL_HERO_ALT_MAX . '" value="' . h($slide['alt']) . '"></label>'
        . '<label>' . nm_t('見出し（任意）') . '<input name="' . $name('title') . '" maxlength="' . NL_HERO_TITLE_MAX . '" value="' . h($slide['title']) . '"></label>'
        . '<label>' . nm_t('短い文（任意）') . '<input name="' . $name('text') . '" maxlength="' . NL_HERO_TEXT_MAX . '" value="' . h($slide['text']) . '"></label>'
        . '<label>' . nm_t('押したとき') . '<select name="' . $name('link') . '">' . $links . '</select></label>'
        . '<label>' . nm_t('リンク先のURL') . '<input name="' . $name('url') . '" maxlength="2000" inputmode="url" placeholder="./20261211223454" value="' . h($slide['url']) . '"></label>'
        . '<label>' . nm_t('ボタンの文字（任意）') . '<input name="' . $name('label') . '" maxlength="' . NL_HERO_LABEL_MAX . '" placeholder="' . nm_t('詳しく見る') . '" value="' . h($slide['label']) . '"></label>'
        . '<label class="check"><input type="checkbox" name="' . $name('new_tab') . '" value="1"' . ($slide['new_tab'] ? ' checked' : '') . '>' . nm_t('リンク先を新しいタブで開く') . '</label>'
        . ($im ? '<div class="log-hero-row-tools"><label>' . nm_t('順番') . '<select name="' . $name('order') . '">' . $orders . '</select></label>'
            . '<label class="check"><input type="checkbox" name="' . $name('remove') . '" value="1">' . nm_t('このスライドを外す') . '</label></div>'
            : '<input type="hidden" name="' . $name('order') . '" value="99">')
        . '</fieldset>';
}
function nl_hero_panel(): string
{
    $h = nl_hero_clean(nl_settings()['hero'] ?? null);
    $heights = ''; $qualities = ''; $autoplay = '';
    foreach (NL_HERO_HEIGHTS as $key => $label) $heights .= '<option value="' . h($key) . '"' . ($key === $h['height'] ? ' selected' : '') . '>' . h(nm_t($label)) . '</option>';
    foreach (NL_HERO_QUALITIES as $key => [$label]) $qualities .= '<option value="' . h($key) . '"' . ($key === $h['quality'] ? ' selected' : '') . '>' . h(nm_t($label)) . '</option>';
    foreach (NL_HERO_AUTOPLAY as $sec) $autoplay .= '<option value="' . $sec . '"' . ($sec === $h['autoplay'] ? ' selected' : '') . '>' . ($sec === 0 ? nm_t('しない') : nm_t('{n}秒ごと', ['n' => $sec])) . '</option>';
    $count = count($h['slides']);
    $rows = '';
    foreach ($h['slides'] as $i => $slide) $rows .= nl_hero_row_html($i, $slide, $count);
    if ($count < NL_HERO_SLIDES_MAX) $rows .= nl_hero_row_html($count, null, $count);
    return '<section class="card" id="log-hero-settings"><h2>' . nm_t('トップのヘッダー画像') . '</h2>' . nl_settings_block('log_hero')
        . '<p class="note">' . nm_t('トップページの1ページ目で、サイト名の下に大きな画像を出します。2枚以上にするとスライダーになります（{n}枚まで）。検索・タグ・カテゴリの一覧、2ページ目以降、記事や固定ページには出しません。トップを固定ページにしている場合は、その固定ページで出します。', ['n' => NL_HERO_SLIDES_MAX]) . '</p>'
        . '<label class="check"><input type="checkbox" name="hero_enabled" value="1"' . ($h['enabled'] ? ' checked' : '') . '>' . nm_t('ヘッダー画像を出す') . '</label>'
        . '<fieldset class="log-hero-source"><legend>' . nm_t('スライドの元') . '</legend>' . implode('', array_map(static fn($key, $label) => '<label class="check"><input type="radio" name="hero_source" value="' . $key . '"' . ($h['source'] === $key ? ' checked' : '') . '>' . nm_t($label) . '</label>', array_keys(NL_HERO_SOURCES), NL_HERO_SOURCES))
        . '<p class="note">' . nm_t('「ピン留めした記事」にすると、ピン留めの順に、記事の最初の画像・タイトル・日付をスライドにし、押すと記事へ移ります（{n}件まで）。鍵のかかった記事、閲覧注意の記事や画像、画像のない記事は出しません。記事は下の一覧にも残ります。下の「選んだ画像」の設定は、そのまま取っておきます。', ['n' => NL_HERO_SLIDES_MAX]) . '</p></fieldset>'
        . '<p class="note">' . nm_t('画像は横長（例：1920×800px）が向いています。枠に合わせて切り抜いて表示します。ここで取り込む画像は長辺{n}px（スマホ用は{sp}px）までに縮めて保存し、メディア一覧から選んだ大きな画像には長辺{n}pxの版を作って使います。', ['n' => NL_HERO_MAX_SIDE, 'sp' => NL_HERO_MAX_SIDE_SP]) . '</p>'
        . '<p class="note">' . nm_t('押したときの動きは、スライドごとに「なし（画像を見せるだけ）」「画像を大きく表示」「リンク先へ移動」から選べます。リンク先は、このLOGの記事や固定ページ（./ で始まるURL）か、https:// で始まるURLです。ボタンの文字を入れると、画像の上にボタンを出します。') . '</p>'
        . $rows
        . '<label>' . nm_t('自動送り') . '<select name="hero_autoplay">' . $autoplay . '</select></label>'
        . '<p class="note">' . nm_t('2枚以上のときに使います。マウスを乗せている間、操作している間、動きを減らす設定の端末では止まります。読む人は一時停止ボタンでも止められます。') . '</p>'
        . '<label>' . nm_t('高さ') . '<select name="hero_height">' . $heights . '</select></label>'
        . '<label>' . nm_t('画質') . '<select name="hero_quality">' . $qualities . '</select></label>'
        . '<p class="note">' . nm_t('画像を取り込むときの画質です。軽めほどページが速く開き、高めほどくっきりします。暗い帯を重ねて切り抜くため、標準でも違いはほとんど分かりません。選び直したときは、画像を入れ直すと反映します。') . '</p>'
        . '</div></section>';
}
