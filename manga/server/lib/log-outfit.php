<?php
/* Outfits (着せ替え): a look laid over one of the six themes, switched with one click. MIT License (c) 2026 Lichiphen. */
declare(strict_types=1);
if (!defined('NAGIMANGA')) { http_response_code(404); exit; }

/*
 * An outfit is a folder data/log/outfits/<slug>/ with meta.php (name, author, version, description, the theme it is laid
 * over), style.css and images/. It holds no PHP and no JavaScript: only CSS and pictures (manga/docs/outfit-plan.md).
 * state.php names the one in use. The public pages load it after LOG's own CSS and before the additional CSS
 * (./?outfit_css=<hash>), and while it is in use the page takes its theme. The admin pages never use it.
 *
 * Safety: the CSS passes the additional CSS's syntax check, and url() may only name a picture of the outfit
 * (images/<name>); @import, image-set(), data: and outside addresses are refused, and so is any backslash outside a
 * string (an escape could spell url( or @import). Pictures are drawn again with GD under names we check; an SVG goes
 * through the LOG's SVG check (log-svg.php: scripts, event handlers and outside references are refused) and is written
 * out again from its allowlist, and it is served with a sandboxing CSP.
 * A ZIP (WordPress-style upload) gives only outfit.json, style.css and images/<name>; anything else is left out.
 */
const NL_OUTFIT_MAX = 10;
const NL_OUTFIT_FORMAT = 1;
const NL_OUTFIT_SLUG = '/\A[a-z0-9][a-z0-9-]{0,39}\z/';
const NL_OUTFIT_IMAGE_NAME = '/\A[a-z0-9][a-z0-9_-]{0,59}\.(png|jpg|jpeg|webp|gif|svg)\z/';
const NL_OUTFIT_IMAGES_MAX = 20;
const NL_OUTFIT_IMAGE_BYTES = 2 * 1024 * 1024;
const NL_OUTFIT_IMAGES_TOTAL = 10 * 1024 * 1024;
const NL_OUTFIT_IMAGE_SIDE = 4096;
const NL_OUTFIT_ZIP_BYTES = 12 * 1024 * 1024;
const NL_OUTFIT_UNZIP_BYTES = 15 * 1024 * 1024;
const NL_OUTFIT_ZIP_ENTRIES = 80;
const NL_OUTFIT_FIELDS = ['name' => 60, 'author' => 60, 'version' => 20, 'description' => 300];

/** Another tab or device saved the outfit first. */
final class NlOutfitConflict extends UnexpectedValueException
{
    public function __construct(public readonly int $revision)
    {
        parent::__construct(nm_t('別の画面でこの着せ替えが保存されています。編集中の内容は残しています'));
    }
}

function nl_outfit_root(): string { return nl_root() . '/outfits'; }
function nl_outfit_valid_slug(string $slug): bool { return (bool)preg_match(NL_OUTFIT_SLUG, $slug); }
function nl_outfit_dir(string $slug): string
{
    if (!nl_outfit_valid_slug($slug)) throw new InvalidArgumentException('bad outfit');
    return nl_outfit_root() . '/' . $slug;
}

// ---------------------------------------------------------------------------
// Reading
// ---------------------------------------------------------------------------

function nl_outfit_state(): array { return nl_memo('outfit-state', 'nl_outfit_state_read'); }
function nl_outfit_state_read(): array
{
    $s = nl_read_record(nl_outfit_root() . '/state.php') ?? [];
    $active = is_string($s['active'] ?? null) && nl_outfit_valid_slug($s['active']) && is_file(nl_outfit_root() . '/' . $s['active'] . '/meta.php') ? $s['active'] : '';
    return ['active' => $active, 'revision' => max(0, (int)($s['revision'] ?? 0)), 'updated' => max(0, (int)($s['updated'] ?? 0))];
}
/** One line of text (or the description), no control characters, cut to its length. */
function nl_outfit_text(mixed $v, int $max): string
{
    if (!is_string($v) || !mb_check_encoding($v, 'UTF-8')) return '';
    return mb_substr(trim((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $v)), 0, $max);
}
function nl_outfit_meta_clean(array $raw): array
{
    $m = [];
    foreach (NL_OUTFIT_FIELDS as $key => $max) $m[$key] = nl_outfit_text($raw[$key] ?? '', $max);
    $m['theme'] = is_string($raw['theme'] ?? null) && isset(NL_THEMES[$raw['theme']]) ? $raw['theme'] : 'light-blue';
    $m['nagilog'] = is_string($raw['nagilog'] ?? null) && preg_match('/\A[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}\z/', $raw['nagilog']) ? $raw['nagilog'] : NM_VERSION;
    foreach (['revision', 'css_revision', 'created', 'updated'] as $key) $m[$key] = max(0, (int)($raw[$key] ?? 0));
    return $m;
}
function nl_outfit_load(string $slug): ?array
{
    if (!nl_outfit_valid_slug($slug)) return null;
    $raw = nl_read_record(nl_outfit_dir($slug) . '/meta.php');
    if (!$raw) return null;
    $m = nl_outfit_meta_clean($raw);
    if ($m['name'] === '') $m['name'] = $slug;
    return ['slug' => $slug] + $m;
}
/** Every outfit, by name. */
function nl_outfit_list(): array
{
    $out = [];
    foreach (glob(nl_outfit_root() . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
        $slug = basename($dir);
        if (!nl_outfit_valid_slug($slug) || is_link($dir)) continue;
        if ($o = nl_outfit_load($slug)) $out[] = $o;
    }
    usort($out, static fn($a, $b) => strcmp($a['name'], $b['name']));
    return $out;
}
function nl_outfit_css(string $slug): string
{
    $raw = @file_get_contents(nl_outfit_dir($slug) . '/style.css');
    return is_string($raw) ? $raw : '';
}
/** name => ['bytes', 'hash' (12 hex, for the URL), 'w', 'h'] */
function nl_outfit_images(string $slug): array
{
    $out = [];
    foreach (glob(nl_outfit_dir($slug) . '/images/*') ?: [] as $file) {
        $name = basename($file);
        if (!preg_match(NL_OUTFIT_IMAGE_NAME, $name) || is_link($file) || !is_file($file)) continue;
        $size = str_ends_with($name, '.svg') ? nl_outfit_svg_size($file) : @getimagesize($file);
        $out[$name] = ['bytes' => (int)filesize($file), 'hash' => substr((string)hash_file('sha256', $file), 0, 12), 'w' => (int)($size[0] ?? 0), 'h' => (int)($size[1] ?? 0)];
    }
    ksort($out);
    return $out;
}

// ---------------------------------------------------------------------------
// Checking the CSS and the pictures
// ---------------------------------------------------------------------------

/**
 * The places a stylesheet points at: [[offset, kind, value], …]. kind is url, import, image-set or escape.
 * Comments are skipped; strings are read through (a url() may hold one).
 */
function nl_outfit_css_refs(string $css): array
{
    $refs = [];
    $n = strlen($css);
    // $plain: the CSS without comments and with every string's inside masked (so a "url(" in a string is no url);
    // $real: the same positions unmasked, to read a url("…") argument. $map: position in $plain => offset in $css.
    $plain = ''; $real = ''; $map = [];
    for ($i = 0; $i < $n; ) {
        $c = $css[$i];
        if ($c === '/' && ($css[$i + 1] ?? '') === '*') { $end = strpos($css, '*/', $i + 2); $i = $end === false ? $n : $end + 2; $plain .= ' '; $real .= ' '; $map[] = $i - 1; continue; }
        if ($c === '"' || $c === "'") {
            $j = $i + 1;
            while ($j < $n && $css[$j] !== $c && $css[$j] !== "\n") { if ($css[$j] === '\\') $j++; $j++; }
            $len = min($n, $j + 1) - $i;
            $text = substr($css, $i, $len);
            $real .= $text;
            $plain .= $c . str_repeat('x', max(0, $len - 2)) . ($len > 1 ? $text[$len - 1] : '');
            for ($k = 0; $k < $len; $k++) $map[] = $i + $k;
            $i += $len;
            continue;
        }
        if ($c === '\\') $refs[] = [$i, 'escape', ''];
        $plain .= $c; $real .= $c; $map[] = $i; $i++;
    }
    if (preg_match_all('/@import\b/i', $plain, $m, PREG_OFFSET_CAPTURE)) foreach ($m[0] as [, $at]) $refs[] = [$map[$at] ?? 0, 'import', ''];
    if (preg_match_all('/(?:-webkit-)?image-set\s*\(/i', $plain, $m, PREG_OFFSET_CAPTURE)) foreach ($m[0] as [, $at]) $refs[] = [$map[$at] ?? 0, 'image-set', ''];
    // src() (CSS Values 4) takes an address like url() does.
    if (preg_match_all('/(?<![\w-])src\s*\(/i', $plain, $m, PREG_OFFSET_CAPTURE)) foreach ($m[0] as [, $at]) $refs[] = [$map[$at] ?? 0, 'image-set', ''];
    $read = [];
    if (preg_match_all('/\burl\(\s*("[^"]*"|\'[^\']*\'|[^)\s"\']*)\s*\)/i', $plain, $m, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
        foreach ($m as $hit) {
            [$arg, $argAt] = $hit[1];
            $value = substr($real, $argAt, strlen($arg));
            if ($value !== '' && ($value[0] === '"' || $value[0] === "'")) $value = substr($value, 1, -1);
            $end = $hit[0][1] + strlen($hit[0][0]) - 1;
            $refs[] = [$map[$hit[0][1]] ?? 0, 'url', $value, ($map[$end] ?? $n - 1) + 1];
            $read[] = $hit[0][1];
        }
    }
    // A url( the pattern above could not read (an unclosed one) is refused too.
    if (preg_match_all('/\burl\(/i', $plain, $m, PREG_OFFSET_CAPTURE)) {
        foreach ($m[0] as [, $at]) if (!in_array($at, $read, true)) $refs[] = [$map[$at] ?? 0, 'url', "\0"];
    }
    usort($refs, static fn($a, $b) => $a[0] <=> $b[0]);
    return $refs;
}
/** Problems with what the CSS points at, in the editor's format (line, column, offset, message). */
function nl_outfit_css_problems(string $css, array $images): array
{
    $out = [];
    foreach (nl_outfit_css_refs($css) as [$at, $kind, $value]) {
        $message = match ($kind) {
            'escape' => nm_t('着せ替えのCSSでは、文字列の外でバックスラッシュを使えません'),
            'import' => nm_t('着せ替えのCSSでは @import を使えません'),
            'image-set' => nm_t('着せ替えのCSSでは image-set() と src() を使えません。url(images/…) を使ってください'),
            default => preg_match('~\Aimages/([^/]+)\z~', $value, $mm) && preg_match(NL_OUTFIT_IMAGE_NAME, $mm[1]) && isset($images[$mm[1]]) ? ''
                : (preg_match('~\Aimages/~', $value) ? nm_t('着せ替えにない画像です：{name}', ['name' => mb_substr($value, 0, 80)]) : nm_t('url() に書けるのは、この着せ替えの画像（url(images/名前)）だけです')),
        };
        if ($message !== '' && count($out) < NL_CSS_ERRORS_MAX) $out[] = nl_css_place($css, $at) + ['message' => $message];
    }
    return $out;
}
/** The text is checked like the additional CSS, then for what it points at; NlCssSyntaxError carries the list. */
function nl_outfit_css_check(mixed $css, array $images): string
{
    $css = nl_css_input($css);
    $errors = [...nl_css_errors($css), ...nl_outfit_css_problems($css, $images)];
    if ($errors) {
        usort($errors, static fn($a, $b) => $a['offset'] <=> $b['offset']);
        throw new NlCssSyntaxError($errors);
    }
    return $css;
}
/** A picture's name as an outfit keeps it: lower case, checked; '' when it cannot be used. */
function nl_outfit_image_name(string $name): string
{
    $name = strtolower(basename(str_replace('\\', '/', $name)));
    return preg_match(NL_OUTFIT_IMAGE_NAME, $name) ? $name : '';
}
/** An SVG's width and height (as getimagesize gives them: [w, h]); [0, 0] when it cannot be read. */
function nl_outfit_svg_size(string $file): array
{
    require_once __DIR__ . '/log-svg.php';
    $doc = new DOMDocument();
    $before = libxml_use_internal_errors(true);
    try { $ok = $doc->loadXML((string)file_get_contents($file, false, null, 0, NL_OUTFIT_IMAGE_BYTES + 1), LIBXML_NONET | LIBXML_COMPACT); }
    finally { libxml_clear_errors(); libxml_use_internal_errors($before); }
    return $ok && $doc->documentElement ? nl_svg_size($doc->documentElement) : [0, 0];
}
/** Draw a picture again with GD in its own format (an SVG: check it and write it out again); the bytes to store, or an error message. */
function nl_outfit_image_redraw(string $bytes, string $name): string|array
{
    require_once __DIR__ . '/image.php';
    if (strlen($bytes) > NL_OUTFIT_IMAGE_BYTES) return nm_t('画像は1枚{n}MBまでにしてください（{name}）', ['n' => NL_OUTFIT_IMAGE_BYTES / 1048576, 'name' => $name]);
    if (pathinfo($name, PATHINFO_EXTENSION) === 'svg') {
        require_once __DIR__ . '/log-svg.php';
        $svg = nl_svg_clean($bytes);
        return is_string($svg) ? $svg . nm_t('（{name}）', ['name' => $name]) : ['bytes' => $svg['svg']];
    }
    $info = @getimagesizefromstring($bytes);
    $ext = pathinfo($name, PATHINFO_EXTENSION);
    $want = match ($ext) { 'png' => IMAGETYPE_PNG, 'jpg', 'jpeg' => IMAGETYPE_JPEG, 'webp' => IMAGETYPE_WEBP, 'gif' => IMAGETYPE_GIF, default => 0 };
    if (!$info || ($info[2] ?? -1) !== $want) return nm_t('画像として読めないか、拡張子と中身が違います（{name}）', ['name' => $name]);
    [$w, $h] = [(int)$info[0], (int)$info[1]];
    if ($w < 1 || $h < 1 || $w > NL_OUTFIT_IMAGE_SIDE || $h > NL_OUTFIT_IMAGE_SIDE) return nm_t('画像の縦横は{n}pxまでにしてください（{name}）', ['n' => NL_OUTFIT_IMAGE_SIDE, 'name' => $name]);
    if (!function_exists('imagecreatefromstring')) return nm_t('サーバーの PHP に GD がありません');
    // A small file can unpack into a large picture: refuse before decoding if it cannot fit (~5 bytes/px + margin).
    if ($w * $h * 5 * 1.8 > nm_memory_available()) return nm_t('サーバーのメモリが足りません（画像を小さくしてください）');
    $im = @imagecreatefromstring($bytes);
    if (!$im) return nm_t('画像として読めません（{name}）', ['name' => $name]);
    if ($want !== IMAGETYPE_GIF && !imageistruecolor($im)) imagepalettetotruecolor($im);
    imagealphablending($im, false); imagesavealpha($im, true);
    ob_start();
    $ok = match ($want) {
        IMAGETYPE_PNG => imagepng($im, null, 9),
        IMAGETYPE_JPEG => imagejpeg($im, null, 90),
        IMAGETYPE_WEBP => function_exists('imagewebp') && imagewebp($im, null, 90),
        IMAGETYPE_GIF => imagegif($im),
    };
    $out = (string)ob_get_clean();
    imagedestroy($im);
    if (!$ok || $out === '') return nm_t('画像を書き直せませんでした（{name}）', ['name' => $name]);
    if (strlen($out) > NL_OUTFIT_IMAGE_BYTES) return nm_t('画像は1枚{n}MBまでにしてください（{name}）', ['n' => NL_OUTFIT_IMAGE_BYTES / 1048576, 'name' => $name]);
    return ['bytes' => $out];
}

// ---------------------------------------------------------------------------
// The public pages
// ---------------------------------------------------------------------------

/** The outfit this page wears: the one in use, or (for the owner) the one being previewed with ?outfit_preview=<slug>. */
function nl_outfit_current(bool $owner): ?array
{
    $preview = $owner ? nm_str($_GET, 'outfit_preview', 40) : '';
    if ($preview !== '' && ($o = nl_outfit_load($preview))) return $o + ['preview' => true];
    $active = nl_outfit_state()['active'];
    return $active !== '' && ($o = nl_outfit_load($active)) ? $o + ['preview' => false] : null;
}
/** The theme this page shows: the outfit's (in use, or the owner's preview), else the LOG's. Embeds follow it (light or dark). */
function nl_public_theme(): string
{
    $o = nl_outfit_current(nl_owner_session());
    return $o['theme'] ?? nl_settings()['theme'];
}
/** The stylesheet as served: url(images/<name>) points at the picture's address, with its content hash. */
function nl_outfit_built(string $slug): string
{
    return nl_memo('outfit-built-' . $slug, static function () use ($slug): string {
        $images = nl_outfit_images($slug);
        $css = nl_outfit_css($slug);
        // Only the url() the check read: never one inside a comment or a string (rewriting there could close a string).
        $out = ''; $at = 0;
        foreach (nl_outfit_css_refs($css) as $ref) {
            if ($ref[1] !== 'url' || !isset($ref[3])) continue;
            $name = preg_match('~\Aimages/([^/]+)\z~', strtolower($ref[2]), $m) ? $m[1] : '';
            $out .= substr($css, $at, $ref[0] - $at) . (isset($images[$name]) ? 'url("./?outfit_asset=' . $slug . '&f=' . $name . '&v=' . $images[$name]['hash'] . '")' : 'none');
            $at = $ref[3];
        }
        return $out . substr($css, $at);
    });
}
function nl_outfit_hash(string $slug): string { return substr(hash('sha256', $slug . "\n" . nl_outfit_built($slug)), 0, 16); }
function nl_outfit_link(?array $o): string
{
    if (!$o || nl_outfit_css($o['slug']) === '') return '';
    return '<link rel="stylesheet" href="./?outfit_css=' . nl_outfit_hash($o['slug']) . '&amp;o=' . h($o['slug']) . '" data-nl-outfit>';
}
/** May this reader have the outfit's files? The one in use: anyone who may read the LOG; any other: the owner only. */
function nl_outfit_reachable(string $slug, bool $owner): bool
{
    if (!nl_outfit_valid_slug($slug) || !is_file(nl_outfit_root() . '/' . $slug . '/meta.php')) return false;
    return $owner || nl_outfit_state()['active'] === $slug;
}
function nl_outfit_serve_css(string $hash, string $slug, bool $owner, bool $public): never
{
    if (!nl_outfit_reachable($slug, $owner)) nm_not_found();
    $css = nl_outfit_built($slug);
    if ($css === '') nm_not_found();
    $now = nl_outfit_hash($slug);
    header('Content-Type: text/css; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    header('Content-Length: ' . strlen($css));
    // An old address (an older page in a cache) gets today's CSS, briefly cached; the owner's previews are never kept.
    header('Cache-Control: ' . ($owner && nl_outfit_state()['active'] !== $slug ? 'private, no-store' : ($hash === $now ? ($public ? 'public' : 'private') . ', max-age=31536000, immutable' : 'no-cache')));
    header('ETag: "' . $now . '"');
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') echo $css;
    exit;
}
function nl_outfit_serve_asset(string $slug, string $name, string $version, bool $owner, bool $public): never
{
    if (!nl_outfit_reachable($slug, $owner) || !preg_match(NL_OUTFIT_IMAGE_NAME, $name)) nm_not_found();
    $file = nl_outfit_dir($slug) . '/images/' . $name;
    if (!is_file($file) || is_link($file)) nm_not_found();
    $type = match (pathinfo($name, PATHINFO_EXTENSION)) { 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif', 'svg' => 'image/svg+xml', default => 'image/jpeg' };
    header('Content-Type: ' . $type);
    header('X-Content-Type-Options: nosniff');
    // An SVG opened on its own is a document: nothing in it may run or load (the same as the LOG's own SVG pictures).
    if ($type === 'image/svg+xml') header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src data:; sandbox");
    header('Content-Length: ' . filesize($file));
    // Kept for a year only at the address that names this content; a picture replaced under the same name gets a new one.
    $current = $version === substr((string)hash_file('sha256', $file), 0, 12);
    header('Cache-Control: ' . ($owner && nl_outfit_state()['active'] !== $slug ? 'private, no-store' : ($current ? ($public ? 'public' : 'private') . ', max-age=31536000, immutable' : 'no-cache')));
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') readfile($file);
    exit;
}

// ---------------------------------------------------------------------------
// Writing (one lock for all outfits; a folder is written beside the old one and swapped in)
// ---------------------------------------------------------------------------

function nl_outfit_lock(callable $fn): mixed { return nm_with_lock('log-outfits', $fn); }
function nl_outfit_state_write(array $state): void
{
    nm_ensure_dir(nl_outfit_root());
    nl_write_record(nl_outfit_root() . '/state.php', $state);
    nm_touch_content();
}
function nl_outfit_meta_write(string $slug, array $meta): void
{
    $clean = nl_outfit_meta_clean($meta);
    nl_write_record(nl_outfit_dir($slug) . '/meta.php', $clean);
}
/** Write a whole outfit into a new folder, then put it in place of the old one (if any). */
function nl_outfit_write_folder(string $slug, array $meta, string $css, array $images): void
{
    $root = nl_outfit_root();
    nm_ensure_dir($root);
    $tmp = $root . '/.new-' . bin2hex(random_bytes(6));
    nm_ensure_dir($tmp . '/images');
    try {
        nl_write_record($tmp . '/meta.php', nl_outfit_meta_clean($meta));
        nm_write_atomic($tmp . '/style.css', $css);
        foreach ($images as $name => $bytes) nm_write_atomic($tmp . '/images/' . $name, $bytes);
        $dir = nl_outfit_dir($slug);
        $old = is_dir($dir) ? $root . '/.old-' . bin2hex(random_bytes(6)) : '';
        if ($old !== '' && !@rename($dir, $old)) throw new RuntimeException('outfit swap failed');
        if (!@rename($tmp, $dir)) { if ($old !== '') @rename($old, $dir); throw new RuntimeException('outfit swap failed'); }
        if ($old !== '') nm_rmdir_recursive($old);
        // The old meta.php may still be in OPcache under the same path.
        if (function_exists('opcache_invalidate')) @opcache_invalidate($dir . '/meta.php', true);
    } catch (Throwable $e) {
        if (is_dir($tmp)) nm_rmdir_recursive($tmp);
        throw $e;
    }
    nm_touch_content();
}
function nl_outfit_need(string $slug): array
{
    $o = nl_outfit_load($slug);
    if (!$o) throw new UnexpectedValueException(nm_t('着せ替えが見つかりません'));
    return $o;
}
function nl_outfit_check_revision(array $o, int $revision): void
{
    if ($o['revision'] !== $revision) throw new UnexpectedValueException(nm_t('別の画面でこの着せ替えが変更されています。開き直してください'));
}
/** A new, empty outfit laid over the LOG's current theme. */
function nl_outfit_create(string $name): string
{
    $name = nl_outfit_text($name, NL_OUTFIT_FIELDS['name']);
    if ($name === '') throw new UnexpectedValueException(nm_t('着せ替えの名前を入力してください'));
    return nl_outfit_lock(static function () use ($name): string {
        if (count(nl_outfit_list()) >= NL_OUTFIT_MAX) throw new UnexpectedValueException(nm_t('着せ替えは{n}個までです。使わないものを削除してください', ['n' => NL_OUTFIT_MAX]));
        do { $slug = 'outfit-' . bin2hex(random_bytes(3)); } while (is_dir(nl_outfit_dir($slug)));
        $time = time();
        nl_outfit_write_folder($slug, ['name' => $name, 'theme' => nl_settings()['theme'], 'nagilog' => NM_VERSION, 'version' => '1.0.0', 'revision' => 1, 'css_revision' => 0, 'created' => $time, 'updated' => $time], '', []);
        nm_log('outfit_created', $slug);
        return $slug;
    });
}
function nl_outfit_save_meta(string $slug, int $revision, array $in): void
{
    $fields = [];
    foreach (NL_OUTFIT_FIELDS as $key => $max) {
        $v = $in[$key] ?? '';
        if (!is_string($v) || !mb_check_encoding($v, 'UTF-8') || mb_strlen(trim($v)) > $max || ($key !== 'description' && preg_match('/[\x00-\x1F\x7F]/', $v))) throw new UnexpectedValueException(nm_t('{field}は{n}文字以内にしてください', ['field' => nm_t(['name' => '名前', 'author' => '作者', 'version' => '版', 'description' => '説明'][$key]), 'n' => $max]));
        $fields[$key] = trim($v);
    }
    if ($fields['name'] === '') throw new UnexpectedValueException(nm_t('着せ替えの名前を入力してください'));
    $theme = is_string($in['theme'] ?? null) ? $in['theme'] : '';
    if (!isset(NL_THEMES[$theme])) throw new UnexpectedValueException(nm_t('土台のテーマを6種類から選んでください'));
    nl_outfit_lock(static function () use ($slug, $revision, $fields, $theme): void {
        $o = nl_outfit_need($slug);
        nl_outfit_check_revision($o, $revision);
        nl_outfit_meta_write($slug, array_merge($o, $fields, ['theme' => $theme, 'revision' => $o['revision'] + 1, 'updated' => time()]));
        nm_touch_content();
    });
}
/** The CSS from the editor (viewer of admin/css-editor.js): returns what the editor shows next. */
function nl_outfit_save_css(string $slug, int $revision, mixed $css): array
{
    return nl_outfit_lock(static function () use ($slug, $revision, $css): array {
        $o = nl_outfit_need($slug);
        if ($o['css_revision'] !== $revision) throw new NlOutfitConflict($o['css_revision']);
        $text = nl_outfit_css_check($css, nl_outfit_images($slug));
        nm_write_atomic(nl_outfit_dir($slug) . '/style.css', $text);
        nl_outfit_meta_write($slug, array_merge($o, ['css_revision' => $o['css_revision'] + 1, 'updated' => time()]));
        nm_touch_content();
        nm_log('outfit_css_saved', $slug);
        return ['revision' => $o['css_revision'] + 1, 'hash' => $text === '' ? '' : substr(hash('sha256', $text), 0, 16), 'size' => strlen($text), 'updated' => time(), 'updated_text' => nl_date(time(), 'Y/m/d H:i'), 'enabled' => true, 'restorable' => false, 'css' => $text];
    });
}
function nl_outfit_use(string $slug): void
{
    nl_outfit_lock(static function () use ($slug): void {
        nl_outfit_need($slug);
        $s = nl_outfit_state_read();
        nl_outfit_state_write(['active' => $slug, 'revision' => $s['revision'] + 1, 'updated' => time()]);
        nm_log('outfit_used', $slug);
    });
}
function nl_outfit_stop(): void
{
    nl_outfit_lock(static function (): void {
        $s = nl_outfit_state_read();
        nl_outfit_state_write(['active' => '', 'revision' => $s['revision'] + 1, 'updated' => time()]);
        nm_log('outfit_stopped');
    });
}
/** One of the six themes from the outfit list: stops the outfit in use and sets the LOG's theme (Settings > LOG > デザイン). */
function nl_outfit_use_theme(string $theme): void
{
    if (!isset(NL_THEMES[$theme])) throw new UnexpectedValueException(nm_t('土台のテーマを6種類から選んでください'));
    nl_settings_update([static function (array $s) use ($theme): array {
        // A new colour also colours the iPhone icon's background, as when it is chosen in the settings.
        if ($s['favicon'] !== '' && $s['theme'] !== $theme) $s['favicon'] = nl_favicon_retheme($s['favicon'], $theme);
        $s['theme'] = $theme;
        return $s;
    }]);
    if (nl_outfit_state_read()['active'] !== '') nl_outfit_stop();
    nm_log('outfit_theme', $theme);
}
function nl_outfit_delete(string $slug, int $revision): void
{
    nl_outfit_lock(static function () use ($slug, $revision): void {
        $o = nl_outfit_need($slug);
        nl_outfit_check_revision($o, $revision);
        if (nl_outfit_state_read()['active'] === $slug) throw new UnexpectedValueException(nm_t('使っている着せ替えは削除できません。先に止めるか、ほかの着せ替えに切り替えてください'));
        nm_rmdir_recursive(nl_outfit_dir($slug));
        if (function_exists('opcache_invalidate')) @opcache_invalidate(nl_outfit_dir($slug) . '/meta.php', true);
        nm_touch_content();
        nm_log('outfit_deleted', $slug);
    });
}
function nl_outfit_duplicate(string $slug): string
{
    return nl_outfit_lock(static function () use ($slug): string {
        $o = nl_outfit_need($slug);
        if (count(nl_outfit_list()) >= NL_OUTFIT_MAX) throw new UnexpectedValueException(nm_t('着せ替えは{n}個までです。使わないものを削除してください', ['n' => NL_OUTFIT_MAX]));
        do { $copy = 'outfit-' . bin2hex(random_bytes(3)); } while (is_dir(nl_outfit_dir($copy)));
        $images = [];
        foreach (nl_outfit_images($slug) as $name => $_) $images[$name] = (string)file_get_contents(nl_outfit_dir($slug) . '/images/' . $name);
        $time = time();
        nl_outfit_write_folder($copy, array_merge($o, ['name' => mb_substr(nm_t('{name}のコピー', ['name' => $o['name']]), 0, NL_OUTFIT_FIELDS['name']), 'revision' => 1, 'css_revision' => 0, 'created' => $time, 'updated' => $time]), nl_outfit_css($slug), $images);
        return $copy;
    });
}
/** Pictures from the editor's upload field (several at once). */
function nl_outfit_images_add(string $slug, int $revision, array $files): int
{
    $list = [];
    foreach (is_array($files['name'] ?? null) ? array_keys($files['name']) : [] as $i) {
        if (($files['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;
        $tmp = $files['tmp_name'][$i] ?? '';
        if (($files['error'][$i] ?? 1) !== UPLOAD_ERR_OK || !is_string($tmp) || !is_uploaded_file($tmp)) throw new UnexpectedValueException(nm_t('画像を受け取れませんでした。アップロード上限も確認してください'));
        $name = nl_outfit_image_name((string)($files['name'][$i] ?? ''));
        if ($name === '') throw new UnexpectedValueException(nm_t('画像の名前は半角の英小文字・数字・「-」「_」と、拡張子（.png .jpg .webp .gif .svg）にしてください'));
        $redrawn = nl_outfit_image_redraw((string)file_get_contents($tmp, false, null, 0, NL_OUTFIT_IMAGE_BYTES + 1), $name);
        if (is_string($redrawn)) throw new UnexpectedValueException($redrawn);
        $list[$name] = $redrawn['bytes'];
    }
    if (!$list) throw new UnexpectedValueException(nm_t('画像を選んでください'));
    return nl_outfit_lock(static function () use ($slug, $revision, $list): int {
        $o = nl_outfit_need($slug);
        nl_outfit_check_revision($o, $revision);
        $have = nl_outfit_images($slug);
        $after = array_merge(array_map(static fn($i) => $i['bytes'], $have), array_map('strlen', $list));
        if (count($after) > NL_OUTFIT_IMAGES_MAX) throw new UnexpectedValueException(nm_t('画像は{n}枚までです', ['n' => NL_OUTFIT_IMAGES_MAX]));
        if (array_sum($after) > NL_OUTFIT_IMAGES_TOTAL) throw new UnexpectedValueException(nm_t('画像は合計{n}MBまでです', ['n' => NL_OUTFIT_IMAGES_TOTAL / 1048576]));
        nm_ensure_dir(nl_outfit_dir($slug) . '/images');
        foreach ($list as $name => $bytes) nm_write_atomic(nl_outfit_dir($slug) . '/images/' . $name, $bytes);
        nl_outfit_meta_write($slug, array_merge($o, ['revision' => $o['revision'] + 1, 'updated' => time()]));
        nm_touch_content();
        return count($list);
    });
}
function nl_outfit_image_delete(string $slug, int $revision, string $name): void
{
    if (!preg_match(NL_OUTFIT_IMAGE_NAME, $name)) throw new UnexpectedValueException(nm_t('画像が見つかりません'));
    nl_outfit_lock(static function () use ($slug, $revision, $name): void {
        $o = nl_outfit_need($slug);
        nl_outfit_check_revision($o, $revision);
        $file = nl_outfit_dir($slug) . '/images/' . $name;
        if (!is_file($file)) throw new UnexpectedValueException(nm_t('画像が見つかりません'));
        foreach (nl_outfit_css_refs(nl_outfit_css($slug)) as [, $kind, $value]) if ($kind === 'url' && strtolower($value) === 'images/' . $name) throw new UnexpectedValueException(nm_t('CSSで使っている画像は削除できません（{name}）', ['name' => $name]));
        @unlink($file);
        nl_outfit_meta_write($slug, array_merge($o, ['revision' => $o['revision'] + 1, 'updated' => time()]));
        nm_touch_content();
    });
}

// ---------------------------------------------------------------------------
// ZIP (outfit.json, style.css, images/<name>)
// ---------------------------------------------------------------------------

/**
 * Read an uploaded ZIP into [manifest, css, images, ignored]. Nothing is written here.
 * One folder around everything (as zipped from a folder) is allowed; links, absolute paths, "..", repeated names
 * (after lower-casing), over-large entries and too many entries are refused; other files are left out and listed.
 */
function nl_outfit_zip_read(string $path): array
{
    if (!class_exists('ZipArchive')) throw new UnexpectedValueException(nm_t('ZIPを読むには、PHPのZipArchiveが必要です'));
    $size = @filesize($path);
    if ($size === false || $size > NL_OUTFIT_ZIP_BYTES) throw new UnexpectedValueException(nm_t('ZIPは{n}MBまでにしてください', ['n' => NL_OUTFIT_ZIP_BYTES / 1048576]));
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::RDONLY) !== true) throw new UnexpectedValueException(nm_t('ZIPとして読めません'));
    try {
        if ($zip->numFiles < 1 || $zip->numFiles > NL_OUTFIT_ZIP_ENTRIES) throw new UnexpectedValueException(nm_t('ZIPのファイルが多すぎるか、空です'));
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if (!$stat) throw new UnexpectedValueException(nm_t('ZIPの項目を読めません'));
            $raw = (string)$stat['name'];
            $name = str_replace('\\', '/', $raw);
            if ($name === '' || str_ends_with($name, '/')) continue;
            if (str_starts_with($name, '/') || preg_match('~(^|/)\.\.(/|$)|:|\x00~', $name)) throw new UnexpectedValueException(nm_t('ZIPに使えない場所のファイルが入っています'));
            if ($zip->getExternalAttributesIndex($i, $opsys, $attr) && $opsys === ZipArchive::OPSYS_UNIX && (($attr >> 16) & 0170000) === 0120000) throw new UnexpectedValueException(nm_t('ZIPにリンクが入っています'));
            if (preg_match('~(^|/)(__MACOSX|\.DS_Store|Thumbs\.db|desktop\.ini)(/|$)~i', $name)) continue;
            $entries[] = ['i' => $i, 'name' => $name, 'size' => (int)$stat['size']];
        }
        // One folder around everything: drop it.
        $tops = array_unique(array_map(static fn($e) => str_contains($e['name'], '/') ? strstr($e['name'], '/', true) : '', $entries));
        if (count($tops) === 1 && reset($tops) !== '') foreach ($entries as &$e) $e['name'] = substr($e['name'], strlen((string)reset($tops)) + 1);
        unset($e);
        $manifest = null; $css = null; $images = []; $ignored = []; $total = 0; $read = 0;
        foreach ($entries as $e) {
            $lower = strtolower($e['name']);
            if ($e['size'] < 0 || ($total += $e['size']) > NL_OUTFIT_UNZIP_BYTES) throw new UnexpectedValueException(nm_t('ZIPの中身が大きすぎます'));
            if ($lower === 'outfit.json') {
                if ($manifest !== null) throw new UnexpectedValueException(nm_t('ZIPに同じ名前のファイルが2つあります'));
                $text = nm_zip_read($zip, $e['i'], 64 * 1024);
                $manifest = is_string($text) ? json_decode($text, true) : null;
                if (!is_array($manifest)) throw new UnexpectedValueException(nm_t('outfit.json を読めません'));
            } elseif ($lower === 'style.css') {
                if ($css !== null) throw new UnexpectedValueException(nm_t('ZIPに同じ名前のファイルが2つあります'));
                $text = nm_zip_read($zip, $e['i'], NL_CSS_MAX);
                if (!is_string($text)) throw new UnexpectedValueException(nm_t('style.css は256KiBまでにしてください'));
                $css = $text;
                $read += strlen($text);
            } elseif (str_starts_with($lower, 'images/') && substr_count($lower, '/') === 1) {
                $name = nl_outfit_image_name(substr($lower, 7));
                if ($name === '') { $ignored[] = $e['name']; continue; }
                if (isset($images[$name])) throw new UnexpectedValueException(nm_t('ZIPに同じ名前の画像が2つあります（{name}）', ['name' => $name]));
                if (count($images) >= NL_OUTFIT_IMAGES_MAX) throw new UnexpectedValueException(nm_t('画像は{n}枚までです', ['n' => NL_OUTFIT_IMAGES_MAX]));
                $bytes = nm_zip_read($zip, $e['i'], NL_OUTFIT_IMAGE_BYTES);
                if (!is_string($bytes)) throw new UnexpectedValueException(nm_t('画像は1枚{n}MBまでにしてください（{name}）', ['n' => NL_OUTFIT_IMAGE_BYTES / 1048576, 'name' => $name]));
                $images[$name] = $bytes;
                // The sizes in the ZIP's directory can lie: count what was really read.
                if (($read += strlen($bytes)) > NL_OUTFIT_UNZIP_BYTES) throw new UnexpectedValueException(nm_t('ZIPの中身が大きすぎます'));
            } else {
                $ignored[] = $e['name'];
            }
        }
    } finally {
        $zip->close();
    }
    if ($manifest === null) throw new UnexpectedValueException(nm_t('着せ替えのZIPではありません（outfit.json がありません）'));
    return [$manifest, $css ?? '', $images, $ignored];
}
/** Take in an uploaded ZIP; $replace lets an outfit with the same slug be overwritten. Returns [slug, ignored files]. */
function nl_outfit_import(string $path, bool $replace): array
{
    [$manifest, $css, $raw, $ignored] = nl_outfit_zip_read($path);
    [$slug, $meta, $css, $images] = nl_outfit_prepare($manifest, $css, $raw);
    nl_outfit_store($slug, $meta, $css, $images, $replace);
    return [$slug, $ignored];
}
/** A ZIP's contents checked and made safe (pictures drawn again, CSS checked): [slug, meta, css, images]. Nothing is written. */
function nl_outfit_prepare(array $manifest, string $css, array $raw): array
{
    if ((int)($manifest['format'] ?? 1) > NL_OUTFIT_FORMAT) throw new UnexpectedValueException(nm_t('この着せ替えは、もっと新しいNagiLog向けです。本体を更新してから読み込んでください'));
    $slug = is_string($manifest['slug'] ?? null) ? strtolower($manifest['slug']) : '';
    if (!nl_outfit_valid_slug($slug)) throw new UnexpectedValueException(nm_t('outfit.json の slug は、半角の英小文字・数字・「-」で40文字以内にしてください'));
    $meta = nl_outfit_meta_clean($manifest);
    if ($meta['name'] === '') throw new UnexpectedValueException(nm_t('outfit.json に name（名前）がありません'));
    if (!is_string($manifest['theme'] ?? null) || !isset(NL_THEMES[$manifest['theme']])) throw new UnexpectedValueException(nm_t('outfit.json の theme（土台のテーマ）は、6種類のテーマ名のどれかにしてください'));
    $images = [];
    foreach ($raw as $name => $bytes) {
        $redrawn = nl_outfit_image_redraw($bytes, $name);
        if (is_string($redrawn)) throw new UnexpectedValueException($redrawn);
        $images[$name] = $redrawn['bytes'];
    }
    if (array_sum(array_map('strlen', $images)) > NL_OUTFIT_IMAGES_TOTAL) throw new UnexpectedValueException(nm_t('画像は合計{n}MBまでです', ['n' => NL_OUTFIT_IMAGES_TOTAL / 1048576]));
    try { $css = nl_outfit_css_check($css, $images); }
    catch (NlCssSyntaxError $e) {
        throw new UnexpectedValueException(nm_t('style.css に問題があるため読み込みません：{list}', ['list' => implode(' / ', array_map(static fn($d) => nm_t('{line}行{column}列：{message}', $d), array_slice($e->errors, 0, 5)))]));
    }
    return [$slug, $meta, $css, $images];
}
function nl_outfit_store(string $slug, array $meta, string $css, array $images, bool $replace): void
{
    nl_outfit_lock(static function () use ($slug, $replace, $meta, $css, $images): void {
        $old = nl_outfit_load($slug);
        if ($old && !$replace) throw new UnexpectedValueException(nm_t('同じslugの着せ替え（{name}）があります。置き換えるときは「同じ着せ替えを置き換える」にチェックしてください', ['name' => $old['name']]));
        if (!$old && count(nl_outfit_list()) >= NL_OUTFIT_MAX) throw new UnexpectedValueException(nm_t('着せ替えは{n}個までです。使わないものを削除してください', ['n' => NL_OUTFIT_MAX]));
        $time = time();
        nl_outfit_write_folder($slug, array_merge($meta, ['revision' => ($old['revision'] ?? 0) + 1, 'css_revision' => ($old['css_revision'] ?? 0) + 1, 'created' => $old['created'] ?? $time, 'updated' => $time]), $css, $images);
        nm_log($old ? 'outfit_replaced' : 'outfit_imported', $slug);
    });
}
/** One outfit as the bytes of its ZIP (outfit.json, style.css, images/), as the export and the LOG backup write it. */
function nl_outfit_zip_bytes(string $slug): string
{
    $o = nl_outfit_load($slug);
    if (!$o) throw new RuntimeException('no outfit');
    $tmp = NM_DATA . '/tmp/outfit-' . bin2hex(random_bytes(8)) . '.zip';
    nm_ensure_dir(dirname($tmp));
    try {
        $zip = new ZipArchive();
        if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) throw new RuntimeException('zip open failed');
        $zip->addFromString('outfit.json', json_encode(nl_outfit_manifest($o), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
        $zip->addFromString('style.css', nl_outfit_css($slug));
        foreach (nl_outfit_images($slug) as $name => $_) $zip->addFile(nl_outfit_dir($slug) . '/images/' . $name, 'images/' . $name);
        if (!$zip->close() || !is_file($tmp)) throw new RuntimeException('zip write failed');
        return (string)file_get_contents($tmp);
    } finally { @unlink($tmp); }
}
/** An outfit's ZIP inside a LOG backup, read and checked like an uploaded one: [slug, meta, css, images]. */
function nl_outfit_from_backup(ZipArchive $zip, string $entry, string $slug, string $stage = ''): array
{
    $index = $zip->locateName($entry);
    $bytes = $index === false ? null : nm_zip_read($zip, $index, NL_OUTFIT_ZIP_BYTES);
    if (!is_string($bytes)) throw new UnexpectedValueException(nm_t('着せ替え（{slug}）が大きすぎます', ['slug' => $slug]));
    // In the restore's own folder when there is one, so a request cut short leaves nothing the job's cleanup misses.
    $tmp = ($stage !== '' ? $stage : NM_DATA . '/tmp') . '/outfit-restore-' . bin2hex(random_bytes(8)) . '.zip';
    nm_ensure_dir(dirname($tmp));
    try {
        nm_write_atomic($tmp, $bytes);
        [$manifest, $css, $raw] = nl_outfit_zip_read($tmp);
        $out = nl_outfit_prepare($manifest, $css, $raw);
    } catch (UnexpectedValueException $e) {
        throw new UnexpectedValueException(nm_t('着せ替え（{slug}）が壊れています：{message}', ['slug' => $slug, 'message' => $e->getMessage()]));
    } finally { @unlink($tmp); }
    if ($out[0] !== $slug) throw new UnexpectedValueException(nm_t('着せ替え（{slug}）が壊れています：{message}', ['slug' => $slug, 'message' => 'slug']));
    return $out;
}
/** The restore's plan: which outfits the backup holds. Each is checked and drawn again later, one at a time (nl_outfit_restore_stage). */
function nl_outfit_restore_plan(array $entries, array $mark): ?array
{
    // Backups made before outfits were carried, or from a site without any, have neither: the outfits here are kept as they are.
    if (!$entries && !array_key_exists('outfit_active', $mark)) return null;
    if (count($entries) > NL_OUTFIT_MAX) throw new UnexpectedValueException(nm_t('着せ替えが多すぎます'));
    $active = is_string($mark['outfit_active'] ?? null) && isset($entries[$mark['outfit_active']]) ? $mark['outfit_active'] : '';
    return ['slugs' => array_map('strval', array_keys($entries)), 'entries' => array_map('strval', $entries), 'active' => $active];
}
/**
 * One outfit of the backup checked like an uploaded ZIP (pictures drawn again) and written ready into $stage/outfits/<slug>/,
 * for nl_outfit_restore_apply(). The restore's steps call it after the pictures, a few seconds at a time.
 */
function nl_outfit_restore_stage(ZipArchive $zip, string $stage, string $slug, string $entry): void
{
    [$slug, $meta, $css, $images] = nl_outfit_from_backup($zip, $entry, $slug, $stage);
    $dir = $stage . '/outfits/' . $slug;
    nm_ensure_dir($dir . '/images');
    nm_write_atomic($dir . '/meta.json', json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    nm_write_atomic($dir . '/style.css', $css);
    foreach ($images as $name => $bytes) nm_write_atomic($dir . '/images/' . $name, $bytes);
}
/** Before anything is replaced: overwriting must not leave more outfits than the limit. */
function nl_outfit_restore_check(?array $plan, bool $overwrite): void
{
    if ($plan === null || !$overwrite) return;
    $have = array_column(nl_outfit_list(), 'slug');
    if (count(array_unique([...$have, ...$plan['slugs']])) > NL_OUTFIT_MAX) throw new UnexpectedValueException(nm_t('復元すると着せ替えが{n}個を超えます。使わない着せ替えを削除してから復元してください', ['n' => NL_OUTFIT_MAX]));
}
/**
 * Inside the restore (its lock and its undo list): put the staged outfits in place. Overwrite replaces the ones with the
 * same slug and takes the backup's choice of outfit (and refuses when the outfits would be more than the limit);
 * otherwise only missing ones are added, up to the limit, and the choice is taken only when no outfit is in use.
 */
function nl_outfit_restore_apply(string $stage, ?array $plan, bool $overwrite, array &$changes): void
{
    if ($plan === null) return;
    nl_outfit_lock(static function () use ($stage, $plan, $overwrite, &$changes): void {
        $have = array_column(nl_outfit_list(), 'slug');
        nl_outfit_restore_check($plan, $overwrite);
        $count = count($have);
        $root = nl_outfit_root();
        nm_ensure_dir($root);
        foreach ($plan['slugs'] as $slug) {
            $exists = in_array($slug, $have, true);
            if ($exists && !$overwrite) continue;
            if (!$exists && $count >= NL_OUTFIT_MAX) continue;
            $from = $stage . '/outfits/' . $slug;
            if (!is_file($from . '/meta.json')) throw new RuntimeException('outfit not staged');
            $meta = json_decode((string)file_get_contents($from . '/meta.json'), true);
            if (!is_array($meta)) throw new RuntimeException('outfit stage');
            $images = [];
            foreach (glob($from . '/images/*') ?: [] as $file) if (preg_match(NL_OUTFIT_IMAGE_NAME, basename($file))) $images[basename($file)] = (string)file_get_contents($file);
            $dir = nl_outfit_dir($slug);
            $old = null;
            if ($exists) {
                $old = $stage . '/outfit-old-' . $slug;
                $prev = nl_outfit_load($slug);
                $meta = array_merge($meta, ['revision' => ($prev['revision'] ?? 0) + 1, 'css_revision' => ($prev['css_revision'] ?? 0) + 1, 'created' => $prev['created'] ?? time()]);
                if (!@rename($dir, $old)) throw new RuntimeException('outfit swap failed');
            } else {
                $meta += ['revision' => 1, 'css_revision' => 1, 'created' => time()];
                $count++;
            }
            $changes[] = ['dir', $dir, $old];
            nl_outfit_write_folder($slug, array_merge($meta, ['updated' => time()]), (string)file_get_contents($from . '/style.css'), $images);
        }
        $state = $root . '/state.php';
        $current = nl_outfit_state_read()['active'];
        $next = $current;
        if ($overwrite) $next = $plan['active'];
        elseif ($current === '' && $plan['active'] !== '') $next = $plan['active'];
        if ($next !== $current && ($next === '' || is_file(nl_outfit_dir($next) . '/meta.php'))) {
            $changes[] = ['file', $state, is_file($state) ? (string)file_get_contents($state) : null];
            $s = nl_outfit_state_read();
            nl_outfit_state_write(['active' => $next, 'revision' => $s['revision'] + 1, 'updated' => time()]);
        }
    });
}
// ---------------------------------------------------------------------------
// After an update: names the outfit uses that LOG renamed, removed or marked old
// ---------------------------------------------------------------------------

/** The CSS with comments blanked and the inside of strings masked, at the same length (line numbers stay). */
function nl_outfit_css_blank(string $css): string
{
    return (string)preg_replace_callback('~/\*.*?(?:\*/|\z)|"(?:[^"\\\\\n]|\\\\.)*"?|\'(?:[^\'\\\\\n]|\\\\.)*\'?~s', static function (array $m): string {
        $t = $m[0];
        if ($t[0] === '/') return (string)preg_replace('/[^\n]/', ' ', $t);
        // The inside of a string becomes x, but a line break (an escaped one) stays, so line numbers still match.
        return $t[0] . (string)preg_replace('/[^\n]/', 'x', substr($t, 1, max(0, strlen($t) - 2))) . (strlen($t) > 1 ? $t[strlen($t) - 1] : '');
    }, $css);
}
/**
 * The names the catalog (lib/css-catalog.json) records as renamed, removed or deprecated, and the entries marked deprecated:
 * name => [kind, new name or '', note, version]. Only these are looked for: a name the catalog never listed says nothing.
 */
function nl_outfit_outdated_names(): array
{
    $cat = nl_css_catalog();
    $out = [];
    foreach ($cat['history'] ?? [] as $h) {
        foreach (['removed', 'renamed', 'deprecated'] as $kind) foreach ($h[$kind] ?? [] as $c) {
            $name = is_array($c) ? (string)($c['from'] ?? $c['name'] ?? '') : (string)$c;
            if ($name === '') continue;
            $out[$name] = [$kind, is_array($c) ? (string)($c['to'] ?? '') : '', is_array($c) ? nl_css_catalog_text($c['note'] ?? '') : '', (string)($h['version'] ?? '')];
        }
    }
    foreach ([...($cat['selectors'] ?? []), ...($cat['variables'] ?? [])] as $e) if (!empty($e['deprecated']) && !isset($out[$e['name']])) $out[(string)$e['name']] = ['deprecated', '', nl_css_catalog_text($e['deprecated'] === true ? '' : $e['deprecated']), ''];
    return $out;
}
/** Where an outfit's CSS uses those names: [[line, name, kind, new name, note, version], …], whole names only (.log-post is not .log-post-meta). */
function nl_outfit_outdated(string $css): array
{
    $names = nl_outfit_outdated_names();
    if (!$names || $css === '') return [];
    $plain = nl_outfit_css_blank($css);
    $hits = [];
    foreach ($names as $name => [$kind, $to, $note, $version]) {
        $quoted = preg_quote($name, '/');
        // A class or a variable ends where a name character would go on; anything else is matched as written.
        // A class may follow an element or another class (article.log-post, .a.log-post); a variable stands alone.
        $pattern = str_starts_with($name, '--') && preg_match('/\A--[\w-]+\z/', $name) ? '/(?<![\w-])' . $quoted . '(?![\w-])/'
            : (preg_match('/\A\.[\w-]+\z/', $name) ? '/(?<!\\\\)' . $quoted . '(?![\w-])/' : '/' . $quoted . '/');
        if (!preg_match_all($pattern, $plain, $m, PREG_OFFSET_CAPTURE)) continue;
        foreach ($m[0] as [, $at]) $hits[] = [substr_count($plain, "\n", 0, $at) + 1, $name, $kind, $to, $note, $version];
    }
    usort($hits, static fn($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
    return $hits;
}
function nl_outfit_outdated_html(array $hits): string
{
    if (!$hits) return '';
    $rows = '';
    foreach ($hits as [$line, $name, $kind, $to, $note, $version]) {
        $what = match ($kind) {
            'renamed' => nm_t('改名：{to} に書き換えてください', ['to' => $to]),
            'removed' => nm_t('廃止：もう使われていません'),
            default => nm_t('非推奨：今後なくなる予定です'),
        };
        $rows .= '<li>' . nm_t('{line}行目', ['line' => $line]) . ' <code>' . h($name) . '</code> — ' . h($what) . ($version !== '' ? ' <span class="note">(' . h(nl_css_version_label($version)) . ')</span>' : '') . ($note !== '' ? ' <span class="note">' . h($note) . '</span>' : '') . '</li>';
    }
    return '<section class="card log-outfit-outdated" id="outfit-outdated"><h2>' . nm_t('古くなった名前（{n}か所）', ['n' => count($hits)]) . '</h2>'
        . '<p class="note">' . nm_t('本体の更新で名前が変わったり、なくなったりした指定です。そのままでも表示は止まりませんが、見た目が変わることがあります。') . '</p><ol>' . $rows . '</ol></section>';
}

function nl_outfit_manifest(array $o): array
{
    return ['format' => NL_OUTFIT_FORMAT, 'slug' => $o['slug'], 'name' => $o['name'], 'author' => $o['author'], 'version' => $o['version'], 'description' => $o['description'], 'theme' => $o['theme'], 'nagilog' => $o['nagilog']];
}
function nl_outfit_export(string $slug): never
{
    $o = nl_outfit_load($slug) ?? nm_not_found();
    if (!class_exists('ZipArchive')) nm_not_found();
    // Built in the data folder, as the LOG backup does: some hosts keep PHP out of the system's temporary folder.
    try { $bytes = nl_outfit_zip_bytes($o['slug']); }
    catch (Throwable $e) {
        nm_log('outfit_error', 'export ' . $e->getMessage());
        nm_flash('err', nm_t('ZIPを作れませんでした。空き容量や書き込み権限を確認してください'));
        nm_redirect('p=outfit&id=' . $slug);
    }
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . $slug . '.zip"');
    header('Content-Length: ' . strlen($bytes));
    header('Cache-Control: private, no-store');
    echo $bytes;
    exit;
}

// ---------------------------------------------------------------------------
// Admin
// ---------------------------------------------------------------------------

function nl_outfit_back(string $slug = ''): never { nm_redirect($slug !== '' ? 'p=outfit&id=' . $slug : 'p=outfits'); }
/** log_outfit_* (guests and bad CSRF tokens were turned away before this). */
function nl_outfit_handle_post(string $do): never
{
    $slug = nm_str($_POST, 'outfit', 40);
    $revision = (int)nm_str($_POST, 'revision', 10);
    $json = str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
    try {
        switch ($do) {
            case 'log_outfit_use':
                nl_outfit_use($slug);
                nm_flash('ok', nm_t('着せ替え「{name}」に切り替えました', ['name' => nl_outfit_need($slug)['name']]));
                nl_outfit_back(nm_str($_POST, 'back', 10) === 'edit' ? $slug : '');
            case 'log_outfit_theme':
                $theme = nm_str($_POST, 'theme', 30);
                nl_outfit_use_theme($theme);
                nm_flash('ok', nm_t('テーマ「{name}」に切り替えました', ['name' => nm_t(NL_THEMES[$theme])]));
                nl_outfit_back();
            case 'log_outfit_stop':
                nl_outfit_stop();
                nm_flash('ok', nm_t('着せ替えを止めました。LOGのテーマで表示します'));
                nl_outfit_back();
            case 'log_outfit_create':
                $new = nl_outfit_create(nm_str($_POST, 'name', 600));
                nm_flash('ok', nm_t('着せ替えを作りました。CSSと画像を足していきましょう'));
                nl_outfit_back($new);
            case 'log_outfit_meta':
                nl_outfit_save_meta($slug, $revision, $_POST);
                nm_flash('ok', nm_t('着せ替えの情報を保存しました'));
                nl_outfit_back($slug);
            case 'log_outfit_save':
                $state = nl_outfit_save_css($slug, $revision, $_POST['css'] ?? null);
                if ($json) nm_json(['ok' => true, 'message' => nm_t('着せ替えのCSSを保存しました')] + $state);
                nm_flash('ok', nm_t('着せ替えのCSSを保存しました'));
                nl_outfit_back($slug);
            case 'log_outfit_images':
                $n = nl_outfit_images_add($slug, $revision, $_FILES['images'] ?? []);
                nm_flash('ok', nm_t('画像を{n}枚足しました', ['n' => $n]));
                nl_outfit_back($slug);
            case 'log_outfit_image_delete':
                nl_outfit_image_delete($slug, $revision, nm_str($_POST, 'name', 80));
                nm_flash('ok', nm_t('画像を削除しました'));
                nl_outfit_back($slug);
            case 'log_outfit_duplicate':
                $copy = nl_outfit_duplicate($slug);
                nm_flash('ok', nm_t('着せ替えを複製しました'));
                nl_outfit_back($copy);
            case 'log_outfit_delete':
                nl_outfit_delete($slug, $revision);
                nm_flash('ok', nm_t('着せ替えを削除しました'));
                nl_outfit_back();
            case 'log_outfit_import':
                $file = $_FILES['zip'] ?? null;
                if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])) throw new UnexpectedValueException(nm_t('ZIPを受け取れませんでした。アップロード上限も確認してください'));
                [$new, $ignored] = nl_outfit_import($file['tmp_name'], !empty($_POST['replace']));
                nm_flash('ok', nm_t('着せ替え「{name}」を読み込みました', ['name' => nl_outfit_need($new)['name']]) . ($ignored ? nm_t('（使わないファイルを{n}個入れませんでした）', ['n' => count($ignored)]) : ''));
                if (!empty($_POST['use'])) nl_outfit_use($new);
                nl_outfit_back();
        }
        nm_not_found();
    } catch (Throwable $e) {
        $message = $e instanceof UnexpectedValueException ? $e->getMessage() : nm_t('保存できませんでした。空き容量や書き込み権限を確認してください');
        if (!$e instanceof UnexpectedValueException) nm_log('outfit_error', $e->getMessage());
        if ($json) nm_json(['error' => $message] + ($e instanceof NlCssSyntaxError ? ['diagnostics' => $e->errors] : ($e instanceof NlOutfitConflict ? ['conflict' => true, 'revision' => $e->revision] : [])), $e instanceof NlOutfitConflict ? 409 : ($e instanceof UnexpectedValueException ? 422 : 500));
        nm_flash('err', $message . ($e instanceof NlCssSyntaxError ? ' ' . implode(' / ', array_map(static fn($d) => nm_t('{line}行{column}列：{message}', $d), array_slice($e->errors, 0, 5))) : ''));
        nl_outfit_back(nl_outfit_valid_slug($slug) && is_dir(nl_outfit_dir($slug)) && !in_array($do, ['log_outfit_import', 'log_outfit_use', 'log_outfit_stop'], true) ? $slug : '');
    }
}
/** The card in Settings > LOG. */
function nl_outfit_settings_card(): string
{
    $active = nl_outfit_state()['active'];
    $o = $active !== '' ? nl_outfit_load($active) : null;
    return '<section class="card" id="log-outfits"><h2>' . nm_t('着せ替え') . '</h2><p>' . nm_t('テーマの上に重ねる見た目の包みです。ZIPで読み込んだり、ここで作って直したりでき、一覧のボタン1つで切り替えられます。管理画面には適用しません。') . '</p>'
        . '<p class="note">' . h($o ? nm_t('今は「{name}」を使っています（土台のテーマ：{theme}）。', ['name' => $o['name'], 'theme' => nm_t(NL_THEMES[$o['theme']])]) : nm_t('今は着せ替えを使っていません。')) . '</p>'
        . '<p><a class="btn" href="index.php?p=outfits">' . nm_t('着せ替えを開く') . '</a></p></section>';
}
function nl_outfit_swatch(string $theme): string
{
    return '<span class="log-theme-swatch" data-log-theme="' . h($theme) . '" aria-hidden="true"><span></span><span></span><span></span></span>';
}
/** index.php?p=outfits: the list, one click to switch, new / ZIP. */
function nl_outfit_list_view(): void
{
    $csrf = nm_csrf_field();
    $active = nl_outfit_state()['active'];
    $cards = '';
    foreach (nl_outfit_list() as $o) {
        $on = $o['slug'] === $active;
        $slugField = '<input type="hidden" name="outfit" value="' . h($o['slug']) . '">';
        $old = count(nl_outfit_outdated(nl_outfit_css($o['slug'])));
        $cards .= '<article class="log-outfit-card' . ($on ? ' is-active' : '') . '">'
            . '<div class="log-outfit-head">' . nl_outfit_swatch($o['theme']) . '<div><h2>' . h($o['name']) . ($on ? ' <span class="badge">' . nm_t('使用中') . '</span>' : '')
            . ($old ? ' <a class="badge warn" href="index.php?p=outfit&amp;id=' . h($o['slug']) . '#outfit-outdated">' . nm_t('古い名前 {n}か所', ['n' => $old]) . '</a>' : '') . '</h2>'
            . '<p class="note">' . h(implode(' · ', array_filter([$o['version'] !== '' ? 'v' . $o['version'] : '', $o['author'], nm_t(NL_THEMES[$o['theme']])]))) . '</p></div></div>'
            . ($o['description'] !== '' ? '<p class="log-outfit-desc">' . nl2br(h($o['description'])) . '</p>' : '')
            . '<div class="log-outfit-actions">'
            . ($on ? '<form method="post" action="index.php">' . $csrf . '<input type="hidden" name="do" value="log_outfit_stop"><button class="btn">' . nm_t('止める') . '</button></form>'
                : '<form method="post" action="index.php">' . $csrf . '<input type="hidden" name="do" value="log_outfit_use">' . $slugField . '<button class="btn primary">' . nm_t('使う') . '</button></form>')
            . '<a class="btn" href="../?outfit_preview=' . h($o['slug']) . '" target="_blank" rel="noopener">' . nm_t('プレビュー') . '</a>'
            . '<a class="btn" href="index.php?p=outfit&amp;id=' . h($o['slug']) . '">' . nm_t('編集') . '</a>'
            . '<a class="btn" href="index.php?p=outfit&amp;id=' . h($o['slug']) . '&amp;download=1">' . nm_t('ZIPで書き出す') . '</a>'
            . '<form method="post" action="index.php">' . $csrf . '<input type="hidden" name="do" value="log_outfit_duplicate">' . $slugField . '<button class="btn">' . nm_t('複製') . '</button></form>'
            . ($on ? '' : '<form method="post" action="index.php" class="js-confirm" data-confirm="' . h(nm_t('着せ替え「{name}」を削除しますか？元に戻せません。', ['name' => $o['name']])) . '">' . $csrf . '<input type="hidden" name="do" value="log_outfit_delete">' . $slugField . '<input type="hidden" name="revision" value="' . $o['revision'] . '"><button class="btn danger">' . nm_t('削除') . '</button></form>')
            . '</div></article>';
    }
    $count = count(nl_outfit_list());
    // The six themes come first: they are the outfits LOG has built in, and choosing one here is the same as in Settings.
    $theme = nl_settings()['theme'];
    $themes = '';
    foreach (NL_THEMES as $key => $label) {
        $on = $active === '' && $key === $theme;
        $themes .= '<li class="log-outfit-theme' . ($on ? ' is-active' : '') . '">' . nl_outfit_swatch($key) . '<span>' . h(nm_t($label)) . '</span>'
            . ($on ? '<span class="badge">' . nm_t('使用中') . '</span>' : '<form method="post" action="index.php">' . $csrf . '<input type="hidden" name="do" value="log_outfit_theme"><input type="hidden" name="theme" value="' . h($key) . '"><button class="btn">' . nm_t('使う') . '</button></form>') . '</li>';
    }
    $body = '<section class="card log-outfit-page"><p class="css-back"><a href="index.php?p=settings&amp;section=log#log-outfits">' . nm_t('設定に戻る') . '</a></p><h1>' . nm_t('着せ替え') . '</h1>'
        . '<p>' . nm_t('テーマの上に重ねる見た目の包みです。「使う」を押すと、公開ページがその着せ替えに切り替わります（土台のテーマも着せ替えが決めます）。管理画面には適用しないため、崩れてもここから止められます。') . '</p>'
        . '<p class="note">' . h($active !== '' ? nm_t('使っている着せ替え：{name}', ['name' => nl_outfit_load($active)['name'] ?? $active]) : nm_t('今は着せ替えを使っていません（LOGのテーマ：{theme}）。', ['theme' => nm_t(NL_THEMES[nl_settings()['theme']])])) . '</p>'
        . '<h2>' . nm_t('本体のテーマ（6色）') . '</h2><p class="note">' . nm_t('LOGに最初から入っている6つの配色です。ここで「使う」を押すと、使っている着せ替えを止めて、このテーマで表示します（設定の「LOGのデザイン・アイコン」で選ぶのと同じです）。') . '</p><ul class="log-outfit-themes">' . $themes . '</ul>'
        . '<h2>' . nm_t('着せ替え') . '</h2>'
        . ($cards !== '' ? '<div class="log-outfit-list">' . $cards . '</div>' : '<p class="note">' . nm_t('まだ着せ替えはありません。下で作るか、ZIPを読み込んでください。') . '</p>')
        . '</section>'
        . '<section class="card"><h2>' . nm_t('ZIPを読み込む') . '</h2><form method="post" action="index.php" enctype="multipart/form-data" class="form" data-loading="' . h(nm_t('ZIPを読み込んで、中身を確かめています…')) . '">' . $csrf . '<input type="hidden" name="do" value="log_outfit_import">'
        . '<label>' . nm_t('着せ替えのZIP') . '<input type="file" name="zip" accept=".zip,application/zip" required></label>'
        . '<label class="check"><input type="checkbox" name="use" value="1">' . nm_t('読み込んだらすぐに使う') . '</label>'
        . '<label class="check"><input type="checkbox" name="replace" value="1">' . nm_t('同じ着せ替え（同じslug）があれば置き換える') . '</label>'
        . '<button class="btn primary">' . nm_t('読み込む') . '</button></form>'
        . '<p class="note">' . nm_t('ZIPに入れるのは outfit.json（名前・slug・土台のテーマなど）、style.css、images/ の画像（png・jpg・webp・gif、1枚2MB・合計10MB・20枚まで）です。ほかのファイルは入れません。CSSは追加CSSと同じ構文チェックをし、url() はこの着せ替えの画像（url(images/名前)）だけを使えます。画像は読み直して保存します。ZIPは12MBまでです。') . '</p></section>'
        . '<section class="card"><h2>' . nm_t('新しく作る') . '</h2><form method="post" action="index.php" class="form">' . $csrf . '<input type="hidden" name="do" value="log_outfit_create">'
        . '<label>' . nm_t('名前') . '<input name="name" maxlength="' . NL_OUTFIT_FIELDS['name'] . '" required></label><button class="btn"' . ($count >= NL_OUTFIT_MAX ? ' disabled' : '') . '>' . nm_t('作る') . '</button></form>'
        . '<p class="note">' . nm_t('着せ替えは{n}個まで持てます。今は{count}個です。', ['n' => NL_OUTFIT_MAX, 'count' => $count]) . '</p></section>';
    nm_layout(nm_t('着せ替え'), $body, true, '<link rel="stylesheet" href="' . nm_asset('css-editor.css') . '">');
}
/** index.php?p=outfit&id=<slug>: the outfit's details, its CSS (the additional CSS's editor) and pictures; ?download=1 for its ZIP. */
/** The colour variables a theme sets, read from viewer/log.css: theme => [--log-… => #rrggbb]. */
const NL_OUTFIT_COLORS = ['--log-bg' => '背景', '--log-card' => 'カード', '--log-text' => '文字', '--log-muted' => '薄い文字', '--log-line' => '線', '--log-field' => '入力欄の枠', '--log-accent' => 'アクセント', '--log-cyan' => '2つ目のアクセント', '--log-on-accent' => 'アクセントの上の文字'];
function nl_outfit_theme_colors(): array
{
    $css = (string)@file_get_contents(NM_ROOT . '/viewer/log.css');
    $out = [];
    foreach (array_keys(NL_THEMES) as $theme) {
        if (!preg_match('/\[data-log-theme="' . preg_quote($theme, '/') . '"\]\s*\{([^}]*)\}/', $css, $m)) continue;
        foreach (array_keys(NL_OUTFIT_COLORS) as $var) {
            if (!preg_match('/' . preg_quote($var, '/') . ':\s*#([0-9a-f]{3}|[0-9a-f]{6})\b/i', $m[1], $c)) continue;
            $hex = strtolower($c[1]);
            $out[$theme][$var] = '#' . (strlen($hex) === 3 ? $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2] : $hex);
        }
    }
    return $out;
}
/**
 * Colour pickers for the theme's variables (admin/outfit-colors.js). They write one marked block into the CSS above,
 * html[data-log-outfit] { … }, so hand-written CSS is never touched; saving is the CSS's own save.
 */
function nl_outfit_colors_card(array $o): string
{
    $rows = '';
    foreach (NL_OUTFIT_COLORS as $var => $label) {
        $rows .= '<div class="log-outfit-color" data-color-var="' . h($var) . '"><label><span>' . nm_t($label) . ' <code>' . h($var) . '</code></span>'
            . '<input type="color" data-color-pick aria-label="' . h(nm_t($label)) . '"></label><input data-color-text maxlength="7" pattern="#[0-9a-fA-F]{6}" aria-label="' . h(nm_t('{name}の色の値', ['name' => nm_t($label)])) . '">'
            . '<button type="button" class="btn" data-color-reset>' . nm_t('テーマの色に戻す') . '</button></div>';
    }
    return '<section class="card log-outfit-colors" data-outfit-colors data-theme="' . h($o['theme']) . '" data-defaults="' . h(json_encode(nl_outfit_theme_colors(), JSON_UNESCAPED_SLASHES)) . '"'
        . ' data-label-ratio="' . h(nm_t('{a}と{b}：{ratio}')) . '" data-label-low="' . h(nm_t('読みにくい')) . '">'
        . '<h2>' . nm_t('色') . '</h2><p class="note">' . nm_t('土台のテーマの色を、この着せ替えの色に置き換えます。選ぶと、下のCSSの「色」の区切りの中を書き換えます（手で書いたCSSには触りません）。CSSの「保存」で保存します。') . '</p>'
        . '<p class="err" data-color-broken hidden>' . nm_t('CSSの「色」の区切りの印が書き換えられているため、色選びでは書き換えません。印を元に戻すか、区切りごと消してください。') . '</p>'
        . '<div class="log-outfit-color-list">' . $rows . '</div><ul class="log-outfit-contrast" data-color-contrast aria-live="polite"></ul>'
        . '<p class="note">' . nm_t('コントラスト比は、文字は4.5以上、アクセントとカードは3以上が目安です。下回ると「読みにくい」と出ますが、保存はできます。') . '</p></section>';
}
/** The public page wearing this outfit, in a frame on the edit page: a computer's width or a phone's, and which page. */
function nl_outfit_preview_card(string $slug): string
{
    // As readers see it (&as=reader, log.php): no editing tools in the frame. Each page at its own address (clean or not),
    // so no redirect drops the preview.
    $query = 'outfit_preview=' . rawurlencode($slug) . '&as=reader';
    $at = static fn(string $path) => '../' . $path . (str_contains($path, '?') ? '&' : '?') . $query;
    $base = $at('');
    $pages = [$base => nm_t('トップ')];
    foreach (nl_post_summaries() as $p) { $pages[$at(nl_post_path($p['id']))] = nm_t('記事：{title}', ['title' => mb_strimwidth($p['title'], 0, 30, '…', 'UTF-8')]); break; }
    foreach (nl_pages() as $p) { if ($p['status'] === 'published' && !nl_is_front($p)) { $pages[$at(nl_page_path($p))] = nm_t('固定ページ：{title}', ['title' => mb_strimwidth($p['title'], 0, 30, '…', 'UTF-8')]); break; } }
    $options = '';
    foreach ($pages as $url => $label) $options .= '<option value="' . h($url) . '">' . h($label) . '</option>';
    return '<section class="card log-outfit-preview" data-outfit-preview><h2>' . nm_t('プレビュー') . '</h2>'
        . '<div class="log-outfit-preview-bar"><div class="log-outfit-preview-widths" role="group" aria-label="' . nm_t('表示の幅') . '">'
        . '<button type="button" class="btn" data-preview-width="pc" aria-pressed="true">' . nm_t('パソコン') . '</button><button type="button" class="btn" data-preview-width="phone" aria-pressed="false">' . nm_t('スマホ') . '</button></div>'
        . '<label>' . nm_t('ページ') . '<select data-preview-page>' . $options . '</select></label><button type="button" class="btn" data-preview-reload>' . nm_t('読み直す') . '</button></div>'
        . '<div class="log-outfit-preview-stage" data-preview-stage><iframe src="' . h($base) . '" title="' . nm_t('着せ替えのプレビュー') . '" data-preview-frame></iframe></div>'
        . '<p class="note">' . nm_t('読む人に見える画面で表示します。CSSを保存すると読み直します。枠の中のリンクは開けないため、ほかのページは「ページ」で選んでください。表示が消えたときは「読み直す」を押します。') . '</p></section>';
}
function nl_outfit_edit_view(string $slug): void
{
    $o = nl_outfit_load($slug);
    if (!$o) { nm_flash('err', nm_t('着せ替えが見つかりません')); nm_redirect('p=outfits'); }
    if (isset($_GET['download'])) nl_outfit_export($slug);
    $csrf = nm_csrf_field();
    $on = nl_outfit_state()['active'] === $slug;
    $slugField = '<input type="hidden" name="outfit" value="' . h($slug) . '">';
    $css = nl_outfit_css($slug);
    $themes = '';
    foreach (NL_THEMES as $key => $label) $themes .= '<option value="' . h($key) . '"' . ($key === $o['theme'] ? ' selected' : '') . '>' . h(nm_t($label)) . '</option>';
    $images = nl_outfit_images($slug);
    $rows = '';
    foreach ($images as $name => $im) {
        $rows .= '<li class="log-outfit-image"><img src="../?outfit_asset=' . h($slug) . '&amp;f=' . h($name) . '&amp;v=' . $im['hash'] . '" alt="" loading="lazy">'
            . '<div><strong>' . h($name) . '</strong><span class="note">' . $im['w'] . '×' . $im['h'] . ' · ' . nl_css_size_text($im['bytes']) . '</span><code>url(images/' . h($name) . ')</code></div>'
            . '<form method="post" action="index.php" class="js-confirm" data-confirm="' . h(nm_t('画像「{name}」を削除しますか？', ['name' => $name])) . '">' . $csrf . '<input type="hidden" name="do" value="log_outfit_image_delete">' . $slugField . '<input type="hidden" name="revision" value="' . $o['revision'] . '"><input type="hidden" name="name" value="' . h($name) . '"><button class="btn danger">' . nm_t('削除') . '</button></form></li>';
    }
    $body = '<section class="card"><p class="css-back"><a href="index.php?p=outfits">' . nm_t('着せ替えの一覧に戻る') . '</a></p><h1>' . h($o['name']) . ($on ? ' <span class="badge">' . nm_t('使用中') . '</span>' : '') . '</h1>'
        . '<div class="log-outfit-actions">'
        . ($on ? '' : '<form method="post" action="index.php">' . $csrf . '<input type="hidden" name="do" value="log_outfit_use">' . $slugField . '<input type="hidden" name="back" value="edit"><button class="btn primary">' . nm_t('この着せ替えを使う') . '</button></form>')
        . '<a class="btn" href="../?outfit_preview=' . h($slug) . '" target="_blank" rel="noopener">' . nm_t('プレビュー') . '</a>'
        . '<a class="btn" href="index.php?p=outfit&amp;id=' . h($slug) . '&amp;download=1">' . nm_t('ZIPで書き出す') . '</a></div>'
        . '<form method="post" action="index.php" class="form">' . $csrf . '<input type="hidden" name="do" value="log_outfit_meta">' . $slugField . '<input type="hidden" name="revision" value="' . $o['revision'] . '">'
        . '<label>' . nm_t('名前') . '<input name="name" maxlength="' . NL_OUTFIT_FIELDS['name'] . '" required value="' . h($o['name']) . '"></label>'
        . '<label>' . nm_t('作者') . '<input name="author" maxlength="' . NL_OUTFIT_FIELDS['author'] . '" value="' . h($o['author']) . '"></label>'
        . '<label>' . nm_t('版') . '<input name="version" maxlength="' . NL_OUTFIT_FIELDS['version'] . '" value="' . h($o['version']) . '"></label>'
        . '<label>' . nm_t('説明') . '<textarea name="description" maxlength="' . NL_OUTFIT_FIELDS['description'] . '">' . h($o['description']) . '</textarea></label>'
        . '<label>' . nm_t('土台のテーマ') . '<select name="theme">' . $themes . '</select></label>'
        . '<p class="note">' . nm_t('この着せ替えを使っている間は、公開ページをこのテーマで表示し、その上にCSSを重ねます。slug（ZIPの識別名）：{slug}', ['slug' => $slug]) . '</p>'
        . '<button class="btn">' . nm_t('情報を保存') . '</button></form></section>'
        . nl_outfit_outdated_html(nl_outfit_outdated($css))
        . nl_outfit_colors_card($o)
        . nl_outfit_preview_card($slug)
        . '<section class="card css-page" data-css-editor data-save-do="log_outfit_save" data-revision="' . $o['css_revision'] . '" data-max="' . NL_CSS_MAX . '" data-saved-hash="' . ($css === '' ? '' : substr(hash('sha256', $css), 0, 16)) . '" data-conflict-text="' . h(nm_t('別の画面（ほかのタブや端末）で、この着せ替えのCSSが先に保存されました。どちらを残すか選んでください。')) . '">'
        . '<h2>CSS</h2><p class="note">' . nm_t('LOG本体のCSSのあと、追加CSSの前に読み込みます。画像は url(images/名前) で書きます。色はテーマの変数（--log-accent など）を html[data-log-theme] で上書きするのが基本です。') . '</p>'
        . '<form class="css-form" method="post" action="index.php" data-css-form>' . $csrf . '<input type="hidden" name="do" value="log_outfit_save">' . $slugField . '<input type="hidden" name="revision" value="' . $o['css_revision'] . '" data-css-revision>'
        . '<div class="css-toolbar"><button class="btn primary" data-css-save>' . nm_t('保存') . '</button><label class="btn css-file-button">' . nm_t('CSSファイルを選ぶ') . '<input type="file" accept=".css,text/css" data-css-file></label></div>'
        . '<div class="css-editor" data-css-drop><div class="css-gutter" aria-hidden="true" data-css-gutter></div><div class="css-code"><pre class="css-highlight" aria-hidden="true"><code data-css-highlight></code></pre>'
        . '<textarea name="css" data-css-text spellcheck="false" autocapitalize="off" autocomplete="off" autocorrect="off" wrap="off" aria-label="' . nm_t('着せ替えのCSS') . '">' . h($css) . '</textarea></div>'
        . '<p class="css-drop-hint" data-css-drop-hint hidden>' . nm_t('ここに.cssファイルをドロップすると、編集中の内容と置き換えます') . '</p></div>'
        . '<p class="css-status" data-css-status role="status" aria-live="polite">' . h($o['updated'] ? nm_t('最終保存：{time}', ['time' => nl_date($o['updated'], 'Y/m/d H:i')]) : nm_t('まだ保存していません')) . '</p>'
        . '<div class="css-diagnostics" data-css-diagnostics hidden><h2 data-css-diagnostics-title></h2><ol data-css-diagnostics-list></ol></div></form></section>'
        . '<section class="card"><h2>' . nm_t('画像') . '</h2>'
        . ($rows !== '' ? '<ul class="log-outfit-images">' . $rows . '</ul>' : '<p class="note">' . nm_t('まだ画像はありません。') . '</p>')
        . '<form method="post" action="index.php" enctype="multipart/form-data" class="form" data-loading="' . h(nm_t('画像を読み込んで、中身を確かめています…')) . '">' . $csrf . '<input type="hidden" name="do" value="log_outfit_images">' . $slugField . '<input type="hidden" name="revision" value="' . $o['revision'] . '">'
        . '<label>' . nm_t('画像を足す（複数選べます）') . '<input type="file" name="images[]" multiple accept="image/png,image/jpeg,image/webp,image/gif,image/svg+xml,.svg"></label><button class="btn">' . nm_t('足す') . '</button></form>'
        . '<p class="note">' . nm_t('名前は半角の英小文字・数字・「-」「_」と拡張子（.png .jpg .webp .gif .svg）にしてください。SVGは、スクリプトや外部への参照が入っていないものだけ使えます。同じ名前の画像は置き換えます。1枚2MB・合計10MB・20枚までです。CSSで使っている画像は削除できません。') . '</p></section>';
    nm_layout($o['name'] . nm_t('｜') . nm_t('着せ替え'), $body, true, '<link rel="stylesheet" href="' . nm_asset('css-editor.css') . '"><script src="' . nm_asset('css-editor.js') . '" defer></script><script src="' . nm_asset('outfit-preview.js') . '" defer></script><script src="' . nm_asset('outfit-colors.js') . '" defer></script>');
}
