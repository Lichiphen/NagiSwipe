<?php
/* Personal LOG storage and safe markup. MIT License (c) 2026 Lichiphen. */
declare(strict_types=1);
if (!defined('NAGIMANGA')) { http_response_code(404); exit; }

const NL_POST_PATTERN = '/\A(?:[0-9]{14}(?:-[0-9]{2,6})?|d[a-f0-9]{16})\z/';
const NL_MEDIA_PATTERN = '/\A[a-f0-9]{16}\z/';
/** A LOG picture's file: the manga page names, plus SVG (checked by log-svg.php). */
const NL_MEDIA_FILE_PATTERN = '/\A(p[0-9]{4}_[a-f0-9]{8})\.(webp|jpg|gif|svg|mp4|webm|mp3|m4a|ogg|wav|flac|weba)\z/';
/** Pictures only: thumbnails, covers and everything an <img> shows. */
const NL_IMAGE_FILE_PATTERN = '/\A(p[0-9]{4}_[a-f0-9]{8})\.(webp|jpg|gif|svg)\z/';
const NL_BODY_MAX = 100000;
const NL_INDEX_SCHEMA = 8;
const NL_THEMES = ['light-blue' => 'ライトブルー', 'light-sage' => 'ライトセージ', 'light-paper' => 'ライトペーパー',
    'dark-navy' => 'ダークネイビー', 'dark-charcoal' => 'ダークチャコール', 'dark-plum' => 'ダークプラム'];
require_once __DIR__ . '/log-taxonomy.php';
require_once __DIR__ . '/log-sidebar.php';
require_once __DIR__ . '/log-links.php';
require_once __DIR__ . '/log-embed.php';
require_once __DIR__ . '/log-card.php';
require_once __DIR__ . '/log-grid.php';
require_once __DIR__ . '/log-likes.php';
require_once __DIR__ . '/log-comments.php';
require_once __DIR__ . '/log-feed.php';
require_once __DIR__ . '/log-veil.php';
require_once __DIR__ . '/log-svg.php';
require_once __DIR__ . '/log-pages.php';
require_once __DIR__ . '/log-topmenu.php';
require_once __DIR__ . '/log-og.php';
require_once __DIR__ . '/log-av.php';
require_once __DIR__ . '/log-url.php';
require_once __DIR__ . '/log-pins.php';
require_once __DIR__ . '/log-lock.php';
require_once __DIR__ . '/log-favicon.php';
require_once __DIR__ . '/log-css.php';
require_once __DIR__ . '/log-front.php';
require_once __DIR__ . '/log-hero.php';
require_once __DIR__ . '/log-outfit.php';
require_once __DIR__ . '/log-dates.php';
require_once __DIR__ . '/log-slots.php';

function nl_valid_post(string $id): bool { return (bool)preg_match(NL_POST_PATTERN, $id); }
/** The owner is logged in (on a public page: even while it is drawn as readers see it, log.php NL_OWNER_SESSION). */
function nl_owner_session(): bool { return defined('NL_OWNER_SESSION') ? (bool)NL_OWNER_SESSION : (defined('NL_OWNER') && NL_OWNER); }
function nl_valid_media(string $id): bool { return (bool)preg_match(NL_MEDIA_PATTERN, $id); }
function nl_root(): string { return NM_DATA . '/log'; }
/** Reuse a value within one request until the request writes data (see nm_data_generation). */
function nl_memo(string $key, callable $fn): mixed
{
    static $memo = [];
    $generation = nm_data_generation();
    if (!isset($memo[$key]) || $memo[$key][0] !== $generation) $memo[$key] = [$generation, $fn()];
    return $memo[$key][1];
}
/** Browser cache for public LOG images (seconds). */
const NL_MEDIA_MAX_AGE = 86400;
/** LOG pictures fit this box on upload, as on X: smaller files, and a size every phone's GPU can draw. */
const NL_MEDIA_MAX_SIDE = 4096;
function nl_post_file(string $id): string
{
    if (!nl_valid_post($id)) throw new InvalidArgumentException('bad post');
    return nl_root() . '/posts/' . (str_starts_with($id, 'd') ? 'drafts' : substr($id, 0, 4)) . '/' . $id . '.php';
}
function nl_media_dir(string $id): string
{
    if (!nl_valid_media($id)) throw new InvalidArgumentException('bad media');
    $secret = (string)(nm_config()['secret'] ?? '');
    if ($secret === '') throw new RuntimeException('not configured');
    return nl_root() . '/media/' . substr(hash_hmac('sha256', 'log-media|' . $id, $secret), 0, 32);
}
function nl_write_record(string $file, array $data): void
{
    // Guarded PHP data cannot be fetched as text on hosts ignoring .htaccess.
    nm_write_atomic($file, "<?php\nif (!defined('NAGIMANGA')) { http_response_code(404); exit; }\nreturn " . var_export($data, true) . ";\n");
    if (function_exists('opcache_invalidate')) @opcache_invalidate($file, true);
}
function nl_read_record(string $file): ?array
{
    if (!is_file($file) || is_link($file)) return null;
    $data = require $file;
    return is_array($data) ? $data : null;
}
function nl_load_post(string $id): ?array
{
    if (!nl_valid_post($id)) return null;
    $p = nl_read_record(nl_post_file($id));
    if ($p && is_array($p['categories'] ?? null)) $p['categories'] = array_map('strval', $p['categories']);
    return $p && ($p['id'] ?? '') === $id ? $p : null;
}
function nl_load_media(string $id): ?array
{
    if (!nl_valid_media($id)) return null;
    $m = nl_read_record(nl_media_dir($id) . '/media.php');
    if (!$m || ($m['id'] ?? '') !== $id || !preg_match(NL_MEDIA_FILE_PATTERN, (string)($m['f'] ?? ''))) return null;
    // A picture's file is a picture; a video or audio file has its kind and, if any, a picture as its cover.
    $av = isset(NL_AV_TYPES[pathinfo($m['f'], PATHINFO_EXTENSION)]);
    if ($av !== nl_is_av($m)) return null;
    if ($av && ($m['cover'] ?? '') !== '' && !preg_match(NL_IMAGE_FILE_PATTERN, (string)$m['cover'])) return null;
    return $m;
}
/** Delete a LOG picture's file and thumbnail (SVG included). */
function nl_delete_media_files(string $dir, string $file): void
{
    if (!preg_match(NL_MEDIA_FILE_PATTERN, $file)) return;
    @unlink("$dir/$file");
    @unlink("$dir/t_$file");
    // The header image's large version (lib/log-hero.php).
    @unlink("$dir/l_$file");
}
function nl_is_svg(?array $m): bool { return $m !== null && str_ends_with((string)$m['f'], '.svg'); }
/** Pictures the settings use outside posts: icon, title logo, shared OGP image, the top's header image, the ads in the slots. */
function nl_settings_media(array $s): array
{
    return array_values(array_unique([...array_filter([$s['icon'], $s['logo'], $s['og_image']], static fn($id) => $id !== ''), ...nl_hero_media_ids($s), ...nl_slots_media_ids($s)]));
}
function nl_post_summary(array $p): array
{
    return ['id' => $p['id'], 'created' => $p['created'], 'updated' => $p['updated'], 'title' => nl_post_title($p),
        'status' => $p['status'], 'media' => $p['media'] ?? [], 'manga' => array_values($p['manga'] ?? []), 'categories' => $p['categories'] ?? [], 'hashtags' => nl_hashtags($p['body']), 'thumb' => nl_post_thumb_ref($p), 'rating' => nl_post_rating($p), 'locked' => nl_is_locked($p)];
}
/** A small derived index; original post files remain the source of truth. */
function nl_post_summaries(bool $public = true): array
{
    return nl_memo('summaries:' . (int)$public, static fn() => nl_read_summaries($public));
}
function nl_read_summaries(bool $public): array
{
    $posts = [];
    $index = nl_read_record(nl_root() . '/index.php');
    if (($index['schema'] ?? 0) === NL_INDEX_SCHEMA && is_array($index['posts'] ?? null)) {
        $posts = array_values($index['posts']);
    } else {
        // Recovery when the derived index is removed (e.g. FTP edits) or written by an older version.
        foreach (glob(nl_root() . '/posts/*/*.php') ?: [] as $file) {
            $p = nl_load_post(basename($file, '.php'));
            if ($p && isset($p['created'], $p['status'])) $posts[] = nl_post_summary($p);
        }
        nl_index_upgrade($index, $posts);
    }
    $posts = array_values(array_filter($posts, static fn($p) => is_array($p) && nl_valid_post((string)($p['id'] ?? '')) && (!$public || ($p['status'] ?? '') === 'published')));
    usort($posts, static fn($a, $b) => ($b['created'] <=> $a['created']) ?: strnatcmp($b['id'], $a['id']));
    return $posts;
}
/**
 * An index from an older version is rewritten once, so later pages read it again instead of every post.
 * Only when nobody holds the LOG lock: a save in progress (or this request's own save) writes its own index.
 */
function nl_index_upgrade(?array $index, array $posts): void
{
    if ($index === null || !$posts) return;
    $fh = @fopen(NM_DATA . '/locks/personal-log.lock', 'c');
    if ($fh === false) return;
    try {
        if (!flock($fh, LOCK_EX | LOCK_NB)) return;
        $summaries = [];
        foreach ($posts as $p) $summaries[$p['id']] = $p;
        nl_write_record(nl_root() . '/index.php', ['schema' => NL_INDEX_SCHEMA, 'posts' => $summaries]);
        flock($fh, LOCK_UN);
    } catch (Throwable) {
    } finally { fclose($fh); }
}
function nl_list_posts(bool $public = true): array
{
    $out = [];
    foreach (nl_post_summaries($public) as $s) {
        $p = nl_load_post($s['id']);
        if ($p && (!$public || $p['status'] === 'published')) $out[] = $p;
    }
    return $out;
}
function nl_update_index(?array $post, string $remove = ''): void
{
    $summaries = [];
    foreach (nl_post_summaries(false) as $s) if ($s['id'] !== $remove) $summaries[$s['id']] = $s;
    if ($post) $summaries[$post['id']] = nl_post_summary($post);
    nl_write_record(nl_root() . '/index.php', ['schema' => NL_INDEX_SCHEMA, 'posts' => $summaries]);
    $entries = nl_search_index_read();
    if ($entries === null) { nl_search_index_rebuild(); return; }
    $entries = array_intersect_key($entries, $summaries);
    if ($post) $entries[$post['id']] = nl_search_entry($post);
    nl_search_index_write($entries);
}
function nl_rebuild_index(): void
{
    $summaries = []; $entries = [];
    foreach (glob(nl_root() . '/posts/*/*.php') ?: [] as $file) {
        $p = nl_load_post(basename($file, '.php'));
        if ($p) { $summaries[$p['id']] = nl_post_summary($p); $entries[$p['id']] = nl_search_entry($p); }
    }
    nl_write_record(nl_root() . '/index.php', ['schema' => NL_INDEX_SCHEMA, 'posts' => $summaries]);
    nl_search_index_write($entries);
}
function nl_list_media(): array
{
    $out = [];
    foreach (glob(nl_root() . '/media/*/media.php') ?: [] as $file) {
        $data = nl_read_record($file);
        $m = nl_load_media((string)($data['id'] ?? ''));
        if ($m && realpath(dirname($file)) === realpath(nl_media_dir($m['id']))) $out[] = $m;
    }
    usort($out, static fn($a, $b) => [$b['created'], $b['id']] <=> [$a['created'], $a['id']]);
    return $out;
}
/** Remove only an empty folder or its automatically created, empty guard. */
function nl_prune_empty_dir(string $dir): bool
{
    if (!is_dir($dir)) return true;
    if (is_link($dir)) return false;
    $names = @scandir($dir);
    if ($names === false) return false;
    $names = array_values(array_diff($names, ['.', '..']));
    if ($names === ['index.html'] && !is_link($dir . '/index.html') && is_file($dir . '/index.html') && filesize($dir . '/index.html') === 0) {
        if (!@unlink($dir . '/index.html')) return false;
        $names = [];
    }
    return $names !== [] || @rmdir($dir);
}
/** Delete a reviewed batch and its unshared images; roll back before commit. */
function nl_delete_posts(mixed $items): array
{
    return nm_with_lock('personal-log', static function () use ($items) {
        if (!is_array($items) || !array_is_list($items) || count($items) < 1 || count($items) > 100) throw new UnexpectedValueException(nm_t('削除する記事を1〜100件選んでください'));
        $selected = []; $candidates = [];
        foreach ($items as $item) {
            if (!is_array($item) || !is_string($item['id'] ?? null) || !is_int($item['revision'] ?? null) || !nl_valid_post($item['id']) || isset($selected[$item['id']])) throw new UnexpectedValueException(nm_t('記事の選択を確認してください'));
            $p = nl_load_post($item['id']);
            if (!$p) throw new UnexpectedValueException(nm_t('記事が見つかりません。一覧を開き直してください'));
            if ($p['revision'] !== $item['revision']) throw new UnexpectedValueException(nm_t('別の画面で更新された記事があります。一覧を開き直してください'));
            $selected[$p['id']] = $p;
            foreach (nl_media_refs($p['body']) as $id) $candidates[$id] = true;
            if (is_array($p['draft'] ?? null)) foreach (nl_media_refs((string)($p['draft']['body'] ?? '')) as $id) $candidates[$id] = true;
        }
        // Originals protect shared images even when the derived index is stale.
        $used = [];
        foreach (glob(nl_root() . '/posts/*/*.php') ?: [] as $file) {
            $p = nl_load_post(basename($file, '.php'));
            if ($p && !isset($selected[$p['id']])) {
                foreach (nl_media_refs($p['body']) as $id) $used[$id] = true;
                if (is_array($p['draft'] ?? null)) foreach (nl_media_refs((string)($p['draft']['body'] ?? '')) as $id) $used[$id] = true;
            }
        }
        foreach (nl_settings_media(nl_settings()) as $id) $used[$id] = true;
        foreach (nl_sidebar_media_ids() as $id) $used[$id] = true;
        foreach (nl_pages_media_ids() as $id) $used[$id] = true;
        $indexFile = nl_root() . '/index.php';
        $oldIndex = is_file($indexFile) ? file_get_contents($indexFile) : null;
        if ($oldIndex === false) throw new RuntimeException('cannot read index before delete');
        $stage = nl_root() . '/.delete-' . bin2hex(random_bytes(8));
        nm_ensure_dir($stage);
        $moved = [];
        $images = 0;
        $move = static function (string $from, string $to) use (&$moved): void {
            if (!rename($from, $to)) throw new RuntimeException('delete staging failed');
            $moved[] = [$from, $to];
            if (is_file($to) && function_exists('opcache_invalidate')) @opcache_invalidate($from, true);
        };
        try {
            foreach ($selected as $p) $move(nl_post_file($p['id']), $stage . '/post-' . $p['id'] . '.php');
            foreach (array_keys($candidates) as $id) {
                $id = (string)$id;
                if (isset($used[$id]) || !nl_load_media($id)) continue;
                $move(nl_media_dir($id), $stage . '/media-' . $id); $images++;
            }
            foreach (glob(nl_root() . '/receipts/*.php') ?: [] as $file) {
                $receipt = nl_read_record($file); $id = $receipt['id'] ?? '';
                if (is_string($id) && (isset($selected[$id]) || !nl_load_post($id))) $move($file, $stage . '/receipt-' . basename($file));
            }
            nl_rebuild_index();
        } catch (Throwable $e) {
            foreach (array_reverse($moved) as [$from, $to]) {
                if (!rename($to, $from)) throw new RuntimeException('delete rollback failed', 0, $e);
                if (is_file($from) && function_exists('opcache_invalidate')) @opcache_invalidate($from, true);
            }
            if (is_string($oldIndex)) nm_write_atomic($indexFile, $oldIndex); else @unlink($indexFile);
            if (function_exists('opcache_invalidate')) @opcache_invalidate($indexFile, true);
            nl_search_index_drop();
            if (!nl_prune_empty_dir($stage)) throw new RuntimeException('delete rollback cleanup failed', 0, $e);
            throw $e;
        }
        // The temporary transaction folder is removed, never retained as trash.
        nm_rmdir_recursive($stage);
        try { nl_likes_forget(array_map('strval', array_keys($selected))); } catch (Throwable) {}
        try { nl_comments_forget(array_map('strval', array_keys($selected))); } catch (Throwable) {}
        nl_og_forget(array_keys($selected));
        try { nl_pins_forget(array_map('strval', array_keys($selected))); } catch (Throwable) {}
        $clean = !is_dir($stage);
        foreach ($selected as $p) $clean = nl_prune_empty_dir(dirname(nl_post_file($p['id']))) && $clean;
        foreach (['posts', 'media', 'receipts'] as $dir) $clean = nl_prune_empty_dir(nl_root() . '/' . $dir) && $clean;
        nm_log('log_deleted', count($selected) . ' posts / ' . $images . ' images' . ($clean ? '' : ' / cleanup incomplete'));
        return ['posts' => count($selected), 'media' => $images, 'clean' => $clean];
    });
}
/** Public list paging: numbered pages, newer/older only, or a "show more" button (no infinite scroll). */
/** Headings the post editor can insert: ## and ###. h4 and below are left out (little use for readers or search). */
const NL_HEADINGS = ['h2', 'h3', 'h4'];
const NL_PAGERS = ['numbers' => '番号つき', 'simple' => '新しい・過去だけ', 'more' => 'もっと見る'];
/** What the breadcrumb's first step (the top page) says. */
const NL_CRUMB_HOMES = ['home' => 'HOME', 'site' => 'サイト名', 'custom' => '任意の文字'];
const NL_CRUMB_LABEL_MAX = 30;
function nl_crumb_label(string $text): string
{
    return mb_substr(trim((string)preg_replace('/[\x00-\x1F\x7F\s]+/u', ' ', mb_check_encoding($text, 'UTF-8') ? $text : '')), 0, NL_CRUMB_LABEL_MAX);
}
/** The breadcrumb's first step; a blank custom text falls back to HOME. */
function nl_crumb_home(array $s): string
{
    if ($s['crumb_home'] === 'site') return $s['title'];
    return $s['crumb_home'] === 'custom' && $s['crumb_label'] !== '' ? $s['crumb_label'] : 'HOME';
}
function nl_settings(): array
{
    return nl_memo('settings', 'nl_read_settings');
}
function nl_read_settings(): array
{
    $s = array_replace(['title' => 'わたしのLOG', 'description' => '日々のメモと、絵と漫画。', 'name' => 'わたし', 'theme' => 'light-blue', 'headings' => ['h2', 'h3', 'h4'], 'toc' => 'closed', 'icon' => '', 'og_image' => '', 'public' => true, 'show_login' => true, 'posts_per_page' => 10, 'pager' => 'numbers', 'pager_status' => true, 'post_nav' => true, 'show_footer' => true, 'footer_text' => 'Powered by NagiLog＆NagiManga', 'layout' => 'stream', 'likes' => true, 'related' => true, 'related_by' => 'both', 'related_order' => 'random', 'new_days' => 7, 'new_label' => 'NEW', 'crumb_home' => 'home', 'crumb_label' => '', 'show_description' => true, 'logo' => '', 'footer_home' => true, 'warning_presets' => NL_WARNING_PRESETS, 'search_engines' => true, 'favicon' => '', 'front' => false, 'front_page' => '', 'blog_slug' => 'blog', 'blog_label' => '', 'blog_topmenu' => true, 'blog_footer' => true, 'comments' => false, 'comment_text' => true, 'comment_stamps' => NL_COMMENT_STAMPS, 'comment_icons_off' => [], 'hero' => nl_hero_default(), 'dates' => [], 'slots' => nl_slots_default(), 'updated' => 0], nl_read_record(nl_root() . '/settings.php') ?? []);
    $s['public'] = $s['public'] === true;
    // Sites that saved the former default footer follow the new default; edited text is left alone.
    if ($s['footer_text'] === 'Powered by NagiManga / NagiSwipe') $s['footer_text'] = 'Powered by NagiLog＆NagiManga';
    $s['show_login'] = $s['show_login'] === true;
    $s['show_footer'] = $s['show_footer'] === true;
    $s['posts_per_page'] = max(1, min(100, (int)$s['posts_per_page']));
    if (!is_string($s['pager']) || !isset(NL_PAGERS[$s['pager']])) $s['pager'] = 'numbers';
    $s['pager_status'] = $s['pager_status'] !== false;
    $s['post_nav'] = $s['post_nav'] !== false;
    if (!isset(NL_THEMES[$s['theme']])) $s['theme'] = 'light-blue';
    if (!is_string($s['layout']) || !isset(NL_LAYOUTS[$s['layout']])) $s['layout'] = 'stream';
    $s['likes'] = $s['likes'] !== false;
    // Which headings the editor's H button offers (none: the button is hidden).
    $s['headings'] = is_array($s['headings']) ? array_values(array_intersect(NL_HEADINGS, $s['headings'])) : NL_HEADINGS;
    if (!isset(NL_TOC_MODES[$s['toc']])) $s['toc'] = 'closed';
    $s['related'] = $s['related'] !== false;
    if (!is_string($s['related_by']) || !isset(NL_RELATED_BY[$s['related_by']])) $s['related_by'] = 'both';
    if (!is_string($s['related_order']) || !isset(NL_RELATED_ORDER[$s['related_order']])) $s['related_order'] = 'random';
    $s['new_days'] = is_int($s['new_days']) ? max(0, min(NL_NEW_DAYS_MAX, $s['new_days'])) : 7;
    $s['new_label'] = is_string($s['new_label']) ? nl_new_label($s['new_label']) : 'NEW';
    if (!is_string($s['crumb_home']) || !isset(NL_CRUMB_HOMES[$s['crumb_home']])) $s['crumb_home'] = 'home';
    $s['crumb_label'] = is_string($s['crumb_label']) ? nl_crumb_label($s['crumb_label']) : '';
    $s['warning_presets'] = nl_warning_presets($s['warning_presets']);
    // false: every page asks search engines not to index or follow it (fan works, unofficial sites).
    $s['search_engines'] = $s['search_engines'] !== false;
    if ($s['icon'] !== '' && !nl_valid_media($s['icon'])) $s['icon'] = '';
    if ($s['og_image'] !== '' && !nl_valid_media($s['og_image'])) $s['og_image'] = '';
    // false: the description stays out of the page header and is only the meta description.
    $s['show_description'] = $s['show_description'] !== false;
    $s['footer_home'] = $s['footer_home'] !== false;
    if (!is_string($s['logo']) || ($s['logo'] !== '' && !nl_valid_media($s['logo']))) $s['logo'] = '';
    if (!is_string($s['favicon']) || ($s['favicon'] !== '' && !preg_match(NL_FAVICON_PATTERN, $s['favicon']))) $s['favicon'] = '';
    // The fixed top page (lib/log-front.php): off unless turned on; the blog's URL name and label are kept while it is off.
    $s['front'] = $s['front'] === true;
    if (!is_string($s['front_page']) || !preg_match(NL_PAGE_ID_PATTERN, $s['front_page'])) $s['front_page'] = '';
    if (!is_string($s['blog_slug']) || !preg_match(NL_PAGE_SLUG_PATTERN, $s['blog_slug']) || !nl_slug_free($s['blog_slug'])) $s['blog_slug'] = 'blog';
    $s['blog_label'] = is_string($s['blog_label']) ? nl_blog_label_clean($s['blog_label']) : '';
    $s['blog_topmenu'] = $s['blog_topmenu'] !== false;
    $s['blog_footer'] = $s['blog_footer'] !== false;
    // Comments (lib/log-comments.php): off until the owner turns them on.
    $s['comments'] = $s['comments'] === true;
    $s['comment_text'] = $s['comment_text'] !== false;
    $s['comment_stamps'] = nl_comment_stamps_clean($s['comment_stamps']);
    $s['comment_icons_off'] = is_array($s['comment_icons_off']) ? array_values(array_filter($s['comment_icons_off'], static fn($k) => is_string($k) && (isset(NL_COMMENT_ICONS[$k]) || preg_match(NL_COMMENT_ICON_KEY, $k)))) : [];
    // The top's header image (lib/log-hero.php): off until the owner turns it on.
    $s['hero'] = nl_hero_clean($s['hero']);
    // Names and dates for [年齢:名前] and the like (lib/log-dates.php).
    $s['dates'] = nl_dates_clean($s['dates']);
    // Parts placed in the fixed places of the public pages (lib/log-slots.php).
    $s['slots'] = nl_slots_clean($s['slots']);
    return $s;
}
function nl_date(int $time, string $format = 'Y/m/d H:i'): string
{
    // Japan has kept UTC+9 without summer time since 1951, so plain dates need no time zone object.
    if ($time > -568080000 && !preg_match('/[eIOPpTZcrU]/', $format)) return gmdate($format, $time + 32400);
    static $tz = null;
    $tz ??= new DateTimeZone('Asia/Tokyo');
    return (new DateTimeImmutable('@' . $time))->setTimezone($tz)->format($format);
}
function nl_new_id(int $time): string
{
    $base = nl_date($time, 'YmdHis');
    $id = $base;
    for ($seq = 2; is_file(nl_post_file($id)); $seq++) $id = $base . '-' . str_pad((string)$seq, 2, '0', STR_PAD_LEFT);
    return $id;
}
function nl_media_refs(string $body): array
{
    preg_match_all('/\[Image:([a-f0-9]{16})\]/', $body, $m);
    return array_values(array_unique($m[1]));
}
function nl_manga_refs(string $body, array $refs): array
{
    $out = [];
    foreach ($refs as $tag => $id) {
        if (!is_string($tag) || !preg_match('/\A\[Manga[^\]\r\n]{1,230}\]\z/u', $tag)
            || !is_string($id) || !nm_valid_id($id)) continue;
        if (str_contains($body, $tag)) $out[$tag] = $id;
    }
    return $out;
}
function nl_validate_body(string $body): void
{
    if (trim($body) === '') throw new UnexpectedValueException(nm_t('本文か画像、漫画を入れてください'));
    if (strlen($body) > NL_BODY_MAX || !mb_check_encoding($body, 'UTF-8')) throw new UnexpectedValueException(nm_t('本文は100KB以内にしてください'));
    if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $body)) throw new UnexpectedValueException(nm_t('本文に使えない文字があります'));
}
/** Called under the shared log lock; revisions prevent edits in two tabs losing data. */
function nl_save_post(array $input): array
{
    return nm_with_lock('personal-log', static function () use ($input) {
        $nonce = (string)($input['nonce'] ?? '');
        if (!preg_match('/\A[a-f0-9]{32}\z/', $nonce)) throw new UnexpectedValueException(nm_t('投稿画面を開き直してください'));
        $receiptFile = nl_root() . '/receipts/' . $nonce . '.php';
        $receipt = nl_read_record($receiptFile);
        if ($receipt && ($saved = nl_load_post((string)($receipt['id'] ?? '')))) return $saved;
        $id = (string)($input['id'] ?? '');
        $old = $id !== '' ? nl_load_post($id) : null;
        if ($id !== '' && !$old) throw new UnexpectedValueException(nm_t('投稿が見つかりません'));
        if ($old && (int)($input['revision'] ?? 0) !== (int)$old['revision']) throw new UnexpectedValueException(nm_t('別の画面で更新されています。本文をコピーしてから開き直してください'));
        $body = str_replace(["\r\n", "\r"], "\n", (string)($input['body'] ?? ''));
        nl_validate_body($body);
        $title = trim((string)($input['title'] ?? ''));
        if (!mb_check_encoding($title, 'UTF-8') || mb_strlen($title) > 200) throw new UnexpectedValueException(nm_t('タイトルは200文字以内にしてください'));
        $media = nl_media_refs($body);
        foreach ($media as $mid) if (!nl_load_media($mid)) throw new UnexpectedValueException(nm_t('本文に見つからない画像があります'));
        $refs = nl_manga_refs($body, (array)($input['manga'] ?? []));
        preg_match_all('/\[Manga[^\]\r\n]{1,230}\]/u', $body, $tags);
        foreach ($tags[0] as $tag) if (!isset($refs[$tag])) throw new UnexpectedValueException(nm_t('漫画タグは「漫画を選ぶ」から入れてください'));
        foreach ($refs as $wid) if (!nm_load_work($wid)) throw new UnexpectedValueException(nm_t('選んだ漫画が見つかりません'));
        $now = time();
        $status = (string)($input['status'] ?? '');
        if (!in_array($status, ['published', 'draft'], true)) throw new UnexpectedValueException(nm_t('公開か下書きを選んでください'));
        if (!$old) $id = $status === 'published' ? nl_new_id($now) : 'd' . bin2hex(random_bytes(8));
        elseif (str_starts_with($id, 'd') && $status === 'published') $id = nl_new_id($now);
        $taxonomy = nl_taxonomy(); $oldTaxonomy = $taxonomy;
        $categories = nl_post_categories($input, $taxonomy);
        [$rating, $warning] = nl_rating_input($input);
        $mediaRatings = nl_media_ratings_input($input['media_ratings'] ?? [], $media);
        // Editors without the lock fields (older pages, scripts) leave the lock as it was.
        $lock = !empty($input['lock_form']) ? nl_lock_input(!empty($input['lock']), (string)($input['lock_password'] ?? ''), $old) : ($old['lock'] ?? null);
        // The comment switch: editors without it (older pages, scripts) keep it; a new post follows the site's switch.
        $comments = is_bool($input['comments'] ?? null) ? $input['comments'] : nl_comments_default($old);
        // Saving a published post as a draft keeps the live post untouched and stores the edit in $p['draft'].
        $draftOnly = $old && $old['status'] === 'published' && $status === 'draft';
        if ($draftOnly) {
            $p = $old;
            $p['draft'] = [
                'title' => $title, 'body' => $body, 'manga' => $refs, 'media' => $media,
                'categories' => $categories, 'rating' => $rating, 'warning' => $warning, 'updated' => $now,
            ];
            $p['revision'] = (int)($old['revision'] ?? 0) + 1;
        } else {
            $p = ['id' => $id, 'title' => $title, 'body' => $body, 'manga' => $refs, 'media' => $media,
                'categories' => $categories, 'rating' => $rating, 'warning' => $warning,
                'status' => $status, 'created' => $old && (!str_starts_with($old['id'], 'd') || $status === 'draft') ? $old['created'] : $now,
                'updated' => $now, 'revision' => (int)($old['revision'] ?? 0) + 1, 'comments' => $comments];
            if ($lock !== null) $p['lock'] = $lock;
        }
        $indexFile = nl_root() . '/index.php';
        $oldIndex = is_file($indexFile) ? file_get_contents($indexFile) : null;
        $taxFile = nl_root() . '/taxonomy.php';
        $oldTaxBytes = is_file($taxFile) ? file_get_contents($taxFile) : null;
        $ratedMedia = [];
        try {
            if ($taxonomy !== $oldTaxonomy) { $taxonomy['revision']++; $taxonomy['updated'] = $now; nl_write_record($taxFile, $taxonomy); }
            nl_write_record(nl_post_file($id), $p);
            $ratedMedia = nl_media_ratings_apply($mediaRatings);
            if (!$draftOnly) nl_update_index($p, $old && $old['id'] !== $id ? $old['id'] : '');
            nl_write_record($receiptFile, ['id' => $id, 'created' => $now]);
        } catch (Throwable $e) {
            nl_media_ratings_apply($ratedMedia);
            if ($old && $old['id'] === $id) nl_write_record(nl_post_file($id), $old);
            else @unlink(nl_post_file($id));
            if (is_string($oldIndex)) nm_write_atomic($indexFile, $oldIndex); else @unlink($indexFile);
            if (function_exists('opcache_invalidate')) @opcache_invalidate($indexFile, true);
            nl_search_index_drop();
            if (is_string($oldTaxBytes)) nm_write_atomic($taxFile, $oldTaxBytes); else @unlink($taxFile);
            if (function_exists('opcache_invalidate')) @opcache_invalidate($taxFile, true);
            throw $e;
        }
        if ($old && $old['id'] !== $id) {
            @unlink(nl_post_file($old['id']));
            try { nl_pins_rename($old['id'], $id); } catch (Throwable) {}
        }
        // A changed image rating also changes the summaries of other posts showing the image.
        if ($ratedMedia) { try { nl_rebuild_index(); } catch (Throwable) {} }
        // Retain receipts for one day; they only prevent duplicate form submissions.
        foreach (glob(nl_root() . '/receipts/*.php') ?: [] as $f) if (filemtime($f) < $now - 86400) @unlink($f);
        nm_log($draftOnly ? 'log_draft_saved' : 'log_saved', $id);
        return $p;
    });
}
/** Discard the unpublished draft of a published post so editing starts from the live version again. */
function nl_discard_post_draft(string $id, int $revision): array
{
    return nm_with_lock('personal-log', static function () use ($id, $revision) {
        $p = nl_load_post($id);
        if (!$p) throw new UnexpectedValueException(nm_t('投稿が見つかりません'));
        if ((int)$p['revision'] !== $revision) throw new UnexpectedValueException(nm_t('別の画面で更新されています。開き直してください'));
        unset($p['draft']);
        $p['revision'] = (int)$p['revision'] + 1;
        nl_write_record(nl_post_file($id), $p);
        nm_log('log_draft_discarded', $id);
        return $p;
    });
}
/** Take a published post offline (status becomes draft; any separate draft copy becomes the draft body). */
function nl_unpublish_post(string $id, int $revision): array
{
    return nm_with_lock('personal-log', static function () use ($id, $revision) {
        $p = nl_load_post($id);
        if (!$p) throw new UnexpectedValueException(nm_t('投稿が見つかりません'));
        if ((int)$p['revision'] !== $revision) throw new UnexpectedValueException(nm_t('別の画面で更新されています。開き直してください'));
        if (is_array($p['draft'] ?? null)) {
            $d = $p['draft'];
            $p['title'] = (string)($d['title'] ?? $p['title']);
            $p['body'] = (string)($d['body'] ?? $p['body']);
            $p['manga'] = is_array($d['manga'] ?? null) ? $d['manga'] : ($p['manga'] ?? []);
            $p['media'] = nl_media_refs($p['body']);
            $p['categories'] = is_array($d['categories'] ?? null) ? $d['categories'] : ($p['categories'] ?? []);
            $p['rating'] = nl_rating($d['rating'] ?? ($p['rating'] ?? ''));
            $p['warning'] = nl_warning_text($d['warning'] ?? ($p['warning'] ?? ''));
            unset($p['draft']);
        }
        $p['status'] = 'draft';
        $p['updated'] = time();
        $p['revision'] = (int)$p['revision'] + 1;
        nl_write_record(nl_post_file($id), $p);
        nl_update_index($p);
        nm_touch_content();
        nm_log('log_unpublished', $id);
        return $p;
    });
}
/** $maxSide narrows the long side and $quality (60-100) replaces the site's quality for one use: the header image keeps its pictures small. */
function nl_upload_media(array $file, string $replace = '', int $revision = 0, int $maxSide = NL_MEDIA_MAX_SIDE, int $quality = 0): array
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])) {
        throw new UnexpectedValueException(nm_t('画像を受け取れませんでした。アップロード上限も確認してください'));
    }
    return nm_with_lock('personal-log', static function () use ($file, $replace, $revision, $maxSide, $quality) {
        $old = $replace !== '' ? nl_load_media($replace) : null;
        if ($replace !== '' && !$old) throw new UnexpectedValueException(nm_t('画像が見つかりません'));
        if ($old && $revision !== $old['revision']) throw new UnexpectedValueException(nm_t('別の画面で画像が更新されています。開き直してください'));
        $id = $old ? $old['id'] : bin2hex(random_bytes(8));
        $dir = nl_media_dir($id);
        $cfg = nm_config();
        // SVG is checked for scripts and outside references and written out again (log-svg.php); everything else is redrawn by GD.
        $page = nl_svg_upload($file['tmp_name'], (string)($file['name'] ?? ''))
            ? nl_svg_store((string)file_get_contents($file['tmp_name']), $dir)
            : nm_import_image($file['tmp_name'], $dir, 1, $quality > 0 ? max(60, min(100, $quality)) : (int)($cfg['image_quality'] ?? 90), (int)($cfg['max_upload_mb'] ?? 30) * 1024 * 1024, true, true, min($maxSide, NL_MEDIA_MAX_SIDE));
        if (is_string($page)) throw new UnexpectedValueException($page);
        $name = (string)($file['name'] ?? '画像');
        if (!mb_check_encoding($name, 'UTF-8')) $name = '画像';
        $name = mb_substr(basename(str_replace('\\', '/', $name)), 0, 200);
        $name = (string)preg_replace('/[\x00-\x1F\x7F]/u', '', $name);
        $m = array_merge($page, ['id' => $id, 'alt' => $old['alt'] ?? $name, 'created' => $old['created'] ?? time(), 'updated' => time(), 'revision' => (int)($old['revision'] ?? 0) + 1]);
        try { nl_write_record($dir . '/media.php', $m); }
        catch (Throwable $e) { nl_delete_media_files($dir, $page['f']); throw $e; }
        nm_touch_content();
        if ($old) nl_delete_media_files($dir, $old['f']);
        nm_log($old ? 'log_image_replaced' : 'log_image_uploaded', $id);
        return $m;
    });
}
function nl_media_public(string $id): bool { return nl_media_access($id) > 0; }
/**
 * Who may load a LOG picture: 0 only the owner, 1 everyone, 2 this reader only (only locked posts or pages
 * show it, and this browser opened one of them with the password).
 */
/** The posts whose summaries list this media (checked again against each post by the callers). */
function nl_media_post_ids(string $id): array
{
    $refs = nl_memo('media-refs', static function (): array {
        $refs = [];
        foreach (nl_post_summaries() as $p) foreach ($p['media'] ?? [] as $mid) $refs[$mid][] = $p['id'];
        return $refs;
    });
    return $refs[$id] ?? [];
}
/**
 * Whether this file is a share image (og:image): the shared OGP image, or the picture (a video's or audio file's
 * cover) a published post shares. Hotlink protection leaves it out, so a site introducing the page shows its card.
 */
function nl_media_is_og(array $m, bool $thumb, bool $cover): bool
{
    if ($thumb || $cover !== nl_is_av($m)) return false;
    if ($m['id'] === (string)(nl_settings()['og_image'] ?? '')) return !nl_is_svg($m);
    foreach (nl_media_post_ids($m['id']) as $pid) {
        $p = nl_load_post($pid);
        if (!$p || $p['status'] !== 'published') continue;
        $choice = nl_og_choice($p);
        if ($choice && $choice[0] === 'media' && $choice[1]['id'] === $m['id']) return true;
    }
    // A fixed page's chosen image, or the picture it shares without one.
    foreach (nl_pages(true) as $page) {
        if (($page['og_image'] ?? '') === $m['id']) return !nl_is_svg($m);
        if (!in_array($m['id'], $page['media'] ?? [], true)) continue;
        $choice = nl_page_og_choice($page);
        if ($choice && $choice[0] === 'media' && $choice[1]['id'] === $m['id']) return true;
    }
    return false;
}
function nl_media_access(string $id): int
{
    $s = nl_settings();
    if (!$s['public'] && !nl_owner_session()) return 0;
    if (in_array($id, nl_settings_media($s), true)) return 1;
    if (in_array($id, nl_memo('sidebar-media', static fn() => nl_sidebar_media_ids(true)), true)) return 1;
    $access = 0;
    foreach (nl_pages(true) as $page) {
        // The share image chosen for a published page is for everyone (sites that introduce it), even when the page is locked.
        if (($page['og_image'] ?? '') === $id) return 1;
        if (!in_array($id, $page['media'] ?? [], true)) continue;
        if (!nl_is_locked($page)) return 1;
        if (nl_unlocked($page)) $access = 2;
    }
    // Never trust cached visibility alone after unpublishing/deletion.
    foreach (nl_media_post_ids($id) as $pid) {
        $p = nl_load_post($pid);
        if (!$p || $p['status'] !== 'published' || !in_array($id, $p['media'], true)) continue;
        if (!nl_is_locked($p)) return 1;
        if (nl_unlocked($p)) $access = 2;
    }
    return $access;
}
function nl_media_url(array $m, bool $thumb = false, bool $admin = false, bool $cover = false): string
{
    $base = ($admin ? 'index.php?p=log_image&' : './?') . 'media=' . $m['id'];
    // A video's or audio file's pictures are its cover: the thumbnail, or the full one (a video's poster).
    if (nl_is_av($m)) {
        if ($thumb || $cover) return $base . ($thumb ? '&thumb=1' : '&cover=1') . '&v=' . $m['revision'] . '&format=image.' . pathinfo((string)$m['cover'], PATHINFO_EXTENSION);
        return $base . '&v=' . $m['revision'] . '&format=media.' . pathinfo($m['f'], PATHINFO_EXTENSION);
    }
    // End with the actual extension: NagiSwipe detects these links automatically.
    return $base . ($thumb ? '&thumb=1' : '') . '&v=' . $m['revision'] . '&format=image.' . pathinfo($m['f'], PATHINFO_EXTENSION);
}
function nl_serve_media(string $id, bool $thumb, bool $admin = false, bool $cover = false, bool $large = false): never
{
    if (!nl_valid_media($id)) nm_not_found();
    if (!$admin && !nl_settings()['public']) nm_not_found();
    // A player asks for a long file in many parts; only its first request counts toward the image guard.
    $range = (string)($_SERVER['HTTP_RANGE'] ?? '');
    if (!$admin && ($range === '' || preg_match('/\Abytes=0-/', $range))) nm_image_guard(nm_config());
    // Check visibility before conditional responses, including after unpublishing.
    $m = nl_load_media($id);
    $access = $admin ? 1 : nl_media_access($id);
    if (!$m || $access === 0) nm_not_found();
    // Hotlink protection for the LOG (its own switch, hotlink_log); a picture marked for other sites (a banner) and the
    // share images (og:image, shown by sites that introduce a page) are left out.
    $hotlink = !$admin && empty($m['hotlink_free']) && !empty(nm_config()['hotlink_log']);
    if ($hotlink && !nm_hotlink_ok(nm_config(), true) && !nl_media_is_og($m, $thumb, $cover)) nm_not_found();
    // A picture only an opened lock shows stays in this browser's own cache. So does one under hotlink protection:
    // the answer depends on the page asking, and a shared cache (a CDN) would hand it to other sites' pages too.
    $cache = ($access === 2 || $hotlink ? 'private' : 'public') . ', max-age=' . NL_MEDIA_MAX_AGE;
    $av = nl_is_av($m);
    if ($av && ($thumb || $cover) && ($m['cover'] ?? '') === '') nm_not_found();
    $name = $av && ($thumb || $cover) ? $m['cover'] : $m['f'];
    $file = nl_media_dir($id) . '/' . ($thumb ? 't_' : '') . $name;
    if (!is_file($file)) nm_not_found();
    // The header image's large version: made now if it is missing; the full size answers when it cannot be made.
    $large = $large && !$thumb && !$cover && nl_media_large_need($m);
    if ($large && (is_file(nl_media_large_file($m)) || nl_media_large_make($m, NL_HERO_QUALITIES[nl_hero_clean(nl_settings()['hero'] ?? null)['quality']][1]))) $file = nl_media_large_file($m);
    else $large = false;
    if ($av && !$thumb && !$cover) {
        header('X-Content-Type-Options: nosniff');
        header('Vary: Cookie, Range');
        header('Content-Disposition: inline');
        $etag = '"' . $id . '-' . $m['revision'] . '-' . (int)filemtime($file) . '"';
        header('ETag: ' . $etag);
        header('Cache-Control: ' . ($admin ? 'private, no-store' : $cache));
        nl_av_send($file, nl_av_mime($m), $etag, !isset($_GET['full']));
    }
    $m['f'] = $name;
    header('Content-Type: ' . nm_image_mime($m['f']));
    header('X-Content-Type-Options: nosniff');
    // An SVG opened on its own is a document: no scripts, no outside requests, nothing it may navigate.
    if (nl_is_svg($m)) {
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src data:; sandbox");
        header('Content-Disposition: inline; filename="image.svg"');
    }
    header('Vary: Cookie');
    if ($admin) {
        header('Cache-Control: private, no-store');
    } else {
        // URLs carry &v=<revision>, so a replaced image gets a new URL. Browsers keep the bytes for a day
        // and then ask again; the visibility check above still runs first, so unpublished images answer 404.
        $mtime = (int)filemtime($file);
        $etag = '"' . $id . '-' . $m['revision'] . ($thumb ? 't' : '') . ($large ? 'l' : '') . '-' . $mtime . '"';
        header('Cache-Control: ' . $cache);
        header('ETag: ' . $etag);
        header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
        $match = (string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? '');
        $since = strtotime((string)($_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? ''));
        if ($match !== '' ? in_array($etag, array_map('trim', explode(',', $match)), true) : ($since !== false && $since >= $mtime)) {
            http_response_code(304);
            exit;
        }
    }
    header('Content-Length: ' . filesize($file));
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'HEAD') readfile($file);
    exit;
}
/**
 * Description for search results, share cards and RSS: only the written sentences after the title line.
 * Image and manga tags, URLs (embeds, blog cards, links), hashtags and bold marks are left out.
 */
function nl_excerpt(array $p, int $length = 120): string
{
    // Markdown marks: alert marks and code blocks go, a link keeps its words, line marks (## - 1. >), table rules and emphasis marks are dropped.
    $text = (string)preg_replace([NL_MD_ALERT_MARK, NL_FRAME_MARK, '/^ {0,3}(`{3,}|~{3,}).*?^ {0,3}\1/ms', '/!\[[^\]]*\]\([^)]*\)/u', NL_MD_BUTTON_PLAIN, '/\[([^\]]*)\]\([^)]*\)/u', '/^ {0,3}(?:#{2,6}|>|[-*+]|[0-9]+[.)])[ \t]+/mu', '/^[ \t]*\|?[ \t:|-]*-[ \t:|-]*$/mu', '/^ {0,3}([-*_])(?:[ \t]*\1){2,}[ \t]*$/mu'], ['', '', '', '', '$1', '$1', '', '', ''], nl_ruby_plain(nl_post_parts($p)['body']));
    $text = (string)preg_replace(['/\[Image:[a-f0-9]{16}\]/', '/\[Manga[^\]\r\n]{1,230}\]/u', '~https?://[^\s<>"\[\]]+~u'], '', nl_dates_expand($text, false, false));
    $text = str_replace(['**', '~~', '`', '*', '|'], ['', '', '', '', ' '], (string)preg_replace(NL_HASHTAG_PATTERN, '', $text));
    $text = trim((string)preg_replace('/\s+/u', ' ', $text));
    return mb_strlen($text) > $length ? rtrim(mb_substr($text, 0, $length - 1)) . '…' : $text;
}
/** The first input line is the title. Keep first-line media in the body. */
function nl_post_parts(array $p): array
{
    $lines = preg_split('/\r?\n/', trim((string)$p['body']), 2);
    $line = $lines[0] ?? '';
    // A first line that is only an embeddable URL (YouTube etc.) is shown in the body, not as the title.
    $embed = nl_embed_name($line);
    $title = $embed !== '' ? '' : trim(str_replace('**', '', (string)preg_replace('/\[Image:[a-f0-9]{16}\]/', '', $line)));
    $title = (string)preg_replace('/\[Manga([^\]\r\n]+)\]/u', '$1', $title);
    preg_match_all('/\[Image:[a-f0-9]{16}\]|\[Manga[^\]\r\n]{1,230}\]/u', $line, $media);
    $body = $embed !== '' ? trim($line) : implode("\n", $media[0]);
    if (($lines[1] ?? '') !== '') $body .= ($body !== '' ? "\n" : '') . $lines[1];
    if ($title === '' && $embed !== '') $title = nm_t('{name}の記録', ['name' => $embed]);
    return ['title' => $title !== '' ? $title : nm_t('画像の記録'), 'body' => $body];
}
function nl_post_title(array $p, int $limit = 80): string
{
    $first = nl_ruby_plain(nl_post_parts($p)['title']);
    return $limit > 0 && mb_strlen($first) > $limit ? mb_substr($first, 0, $limit) . '…' : $first;
}
/** The whole title as HTML for the article's own heading, with its ruby (nl_post_title() is the plain text). */
function nl_post_title_html(array $p): string
{
    return nl_ruby(h(nl_post_parts($p)['title']));
}
/** Search folds width, case and katakana/hiragana one character to one, so match positions map back to the original text. */
function nl_search_norm(string $s): string
{
    return mb_strtolower(mb_convert_kana($s, 'asc', 'UTF-8'), 'UTF-8');
}
/** Up to 5 words; every word must match (AND). */
function nl_search_terms(string $q): array
{
    $words = preg_split('/[\s　]+/u', trim($q), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    return array_slice(array_values(array_unique(array_filter(array_map('nl_search_norm', $words), static fn($t) => $t !== ''))), 0, 5);
}
/** Readable text of a post: the body without image/manga tags (manga titles stay), plus its category names. */
function nl_search_text(array $p, array $categories): string
{
    $text = nl_search_body($p);
    foreach ($p['categories'] ?? [] as $id) if (isset($categories[$id])) $text .= "\n" . $categories[$id];
    return $text;
}
function nl_search_body(array $p): string
{
    return str_replace('**', '', (string)preg_replace(['/\[Image:[a-f0-9]{16}\]/', '/\[Manga([^\]\r\n]+)\]/u', NL_FRAME_MARK], ['', '$1', ' '], nl_dates_strip(nl_ruby_plain((string)$p['body']))));
}
/** What search looks through: the body without ruby marks, then the readings (検索 is found by けんさく too). */
function nl_search_hay(array $p): string
{
    return nl_search_norm(nl_search_body($p) . "\n" . nl_ruby_readings((string)$p['body']));
}
/**
 * Derived search file: folded body text per post, read only when someone searches.
 * An entry counts only while its "updated" equals the post summary's; otherwise the post file is read.
 */
function nl_search_file(): string { return nl_root() . '/search.php'; }
function nl_search_entry(array $p): array { return ['u' => (int)$p['updated'], 't' => nl_search_hay($p)]; }
function nl_search_index_write(array $entries): void
{
    try { nl_write_record(nl_search_file(), ['schema' => 1, 'posts' => $entries]); }
    catch (Throwable) { nl_search_index_drop(); }
}
/** Entries of the search file, or null when it is missing or unreadable (it is only a shortcut). */
function nl_search_index_read(): ?array
{
    try { $record = nl_read_record(nl_search_file()); } catch (Throwable) { return null; }
    return ($record['schema'] ?? 0) === 1 && is_array($record['posts'] ?? null) ? $record['posts'] : null;
}
function nl_search_index_rebuild(): void
{
    $entries = [];
    foreach (nl_post_summaries(false) as $s) if ($p = nl_load_post($s['id'])) $entries[$p['id']] = nl_search_entry($p);
    nl_search_index_write($entries);
}
function nl_search_index_drop(): void
{
    @unlink(nl_search_file());
    if (function_exists('opcache_invalidate')) @opcache_invalidate(nl_search_file(), true);
}
/** Summaries whose post contains every term. $locks: a locked post is found only by its title (and categories). */
function nl_search_posts(array $summaries, array $terms, bool $locks = true): array
{
    if (!$terms) return $summaries;
    $categories = array_map('nl_search_norm', nl_taxonomy()['categories']);
    $index = nl_search_index_read() ?? [];
    return array_values(array_filter($summaries, static function ($s) use ($terms, $categories, $index, $locks) {
        $e = $index[$s['id']] ?? null;
        if ($locks && !empty($s['locked'])) {
            $hay = nl_search_norm((string)$s['title']);
        } elseif (is_array($e) && ($e['u'] ?? null) === (int)$s['updated'] && is_string($e['t'] ?? null)) {
            $hay = $e['t'];
        } else {
            $p = nl_load_post($s['id']);
            if (!$p) return false;
            $hay = nl_search_hay($p);
        }
        foreach ($s['categories'] ?? [] as $id) if (isset($categories[$id])) $hay .= "\n" . $categories[$id];
        foreach ($terms as $t) if (!str_contains($hay, $t)) return false;
        return true;
    }));
}
/** Escaped text with each match wrapped in <mark>. */
function nl_search_mark(string $text, array $terms): string
{
    $orig = mb_str_split($text);
    $norm = mb_str_split(nl_search_norm($text));
    if (!$terms || count($orig) !== count($norm)) return h($text);
    $flat = implode('', $norm); $hit = [];
    foreach ($terms as $t) {
        $len = mb_strlen($t);
        for ($at = mb_strpos($flat, $t); $at !== false; $at = mb_strpos($flat, $t, $at + 1)) for ($i = 0; $i < $len; $i++) $hit[$at + $i] = true;
    }
    $out = ''; $open = false;
    foreach ($orig as $i => $ch) {
        $on = isset($hit[$i]);
        if ($on !== $open) { $out .= $on ? '<mark>' : '</mark>'; $open = $on; }
        $out .= h($ch);
    }
    return $out . ($open ? '</mark>' : '');
}
/** One line around the first match in the body (after the title line), for search results. */
function nl_search_snippet(array $p, array $terms, int $length = 80): string
{
    $parts = preg_split('/\r?\n/', nl_search_text($p, nl_taxonomy()['categories']), 2);
    $text = trim((string)preg_replace('/\s+/u', ' ', $parts[1] ?? ''));
    if ($text === '') return '';
    $norm = nl_search_norm($text); $first = null;
    foreach ($terms as $t) { $at = mb_strpos($norm, $t); if ($at !== false && ($first === null || $at < $first)) $first = $at; }
    $start = $first === null ? 0 : max(0, $first - 24);
    $piece = mb_substr($text, $start, $length);
    return ($start > 0 ? '…' : '') . nl_search_mark($piece, $terms) . ($start + $length < mb_strlen($text) ? '…' : '');
}
/**
 * The body of a post. The text between pictures, manga and embeds is Markdown (nl_markdown() in post mode:
 * line breaks kept, ## headings, lists, quotes, tables…); a code block is kept whole so nothing in it is embedded.
 * $toc: the post's own page, where headings get ids and four or more of them a table of contents.
 */
function nl_render_body(array $p, bool $admin = false, bool $toc = false): string
{
    $tokens = preg_split('/(^ {0,3}```[^\n]*\n(?s:.*?)^ {0,3}```[ \t]*$|^ {0,3}~~~[^\n]*\n(?s:.*?)^ {0,3}~~~[ \t]*$|\[Image:[a-f0-9]{16}\]|\[Manga[^\]\r\n]{1,230}\]|' . NL_EMBED_PATTERN . ')/imu', str_replace("\r\n", "\n", nl_post_parts($p)['body']), -1, PREG_SPLIT_DELIM_CAPTURE);
    $out = '';
    $dark = str_starts_with(nl_public_theme(), 'dark');
    // The first picture of a public page is usually what the reader sees first: fetch it at once.
    static $firstImage = true;
    // Readers see a folded post (R-18 / R-18G) or veiled pictures (センシティブ); the owner sees a note and badges.
    $postRating = nl_rating($p['rating'] ?? '');
    $warning = nl_warning_text($p['warning'] ?? '');
    $fold = !$admin && nl_rating_folds(nl_post_rating($p)) ? nl_post_rating($p) : '';
    // Pictures with only line breaks between them become one gallery of square thumbnails (like NagiMemo).
    // The line break right after a block (picture, gallery, card, player) would only leave an empty line: drop that one.
    // Text waits in $md until the next picture, player or card, so a list or quote is read as one piece.
    $run = []; $gap = ''; $block = false; $md = ''; $ids = [];
    $text = static function () use (&$md, &$out, &$block, &$ids, $admin): void {
        if ($block && $md !== '') { $md = (string)preg_replace('/\A\n/', '', $md); $block = false; }
        if ($md !== '') $out .= nl_markdown($md, $admin, true, $ids);
        $md = '';
    };
    $renderFigure = static function (array $item, bool $single) use ($admin, $fold, $warning): string {
        $im = $item['im']; $rating = $item['rating']; $load = $item['load'];
        if (!$admin && $fold === '' && $rating !== '') return nl_veil_figure($im, $rating, $warning, $admin, $single);
        $style = $single && (int)$im['w'] > 0 ? ' style="--log-img-w:' . (int)$im['w'] . 'px"' : '';
        $src = nl_media_url($im, !$single, $admin);
        if ($admin && $rating !== '') return '<figure class="log-figure is-rated' . ($single ? ' is-single' : '') . '"' . $style . '>' . nl_veil_badge($rating, 'log-veil-badge log-figure-badge') . '<a class="imagelink" href="' . h(nl_media_url($im, false, true)) . '" data-ns-width="' . (int)$im['w'] . '" data-ns-height="' . (int)$im['h'] . '"><img src="' . h($src) . '" width="' . (int)$im['w'] . '" height="' . (int)$im['h'] . '" alt="' . h($im['alt']) . '" loading="lazy"></a></figure>';
        return '<figure class="log-figure' . ($single ? ' is-single' : '') . '"' . $style . '><a class="imagelink" href="' . h(nl_media_url($im, false, $admin)) . '" data-ns-width="' . (int)$im['w'] . '" data-ns-height="' . (int)$im['h'] . '"><img src="' . h($src) . '" width="' . (int)$im['w'] . '" height="' . (int)$im['h'] . '" alt="' . h($im['alt']) . '" ' . $load . '></a></figure>';
    };
    $flush = static function () use (&$run, &$gap, &$out, &$block, &$md, $renderFigure): void {
        $single = count($run) === 1;
        $items = array_map(static fn($item) => $renderFigure($item, $single), $run);
        if (count($items) > 1) $out .= '<div class="log-gallery' . (in_array(count($items), [2, 4], true) ? ' is-two' : '') . '">' . implode('', $items) . '</div>';
        else $out .= implode('', $items);
        if ($run) $block = true;
        $md .= $gap;
        $run = []; $gap = '';
    };
    foreach ($tokens ?: [] as $token) {
        if ($run && preg_match('/\A\s*\z/u', $token)) { $gap .= $token; continue; }
        if (preg_match('/\A\[Image:([a-f0-9]{16})\]\z/', $token, $m) && ($im = nl_load_media($m[1])) && nl_is_av($im) && ($admin || nl_media_public($m[1]))) {
            // A video or audio player stands on its own line: it ends a gallery of pictures.
            $flush(); $text();
            $player = nl_av_html($im, $admin);
            $rating = nl_rating_max($postRating, nl_media_rating($p, $im));
            if (!$admin && $fold === '' && $rating !== '') $player = '<details class="log-veil log-veil-media" data-veil="' . h($rating) . '"><summary class="log-veil-cover">' . nl_veil_label($rating, $warning, nm_t('押して表示')) . '</summary>' . $player . '</details>';
            elseif ($admin && $rating !== '') $player = '<div class="log-figure is-rated">' . nl_veil_badge($rating, 'log-veil-badge log-figure-badge') . $player . '</div>';
            $out .= $player;
            $block = true;
            continue;
        }
        if (preg_match('/\A\[Image:([a-f0-9]{16})\]\z/', $token, $m) && ($im = nl_load_media($m[1])) && ($admin || nl_media_public($m[1]))) {
            if (!$run) $text();
            $gap = '';
            $rating = nl_rating_max($postRating, nl_media_rating($p, $im));
            $load = !$admin && $firstImage && $fold === '' && $rating === '' ? 'fetchpriority="high"' : 'loading="lazy"';
            if (!$admin && $rating === '') $firstImage = false;
            $run[] = ['im' => $im, 'rating' => $rating, 'load' => $load];
            continue;
        }
        $flush();
        // A URL alone on its line: a player for known services, otherwise a blog card when its OGP was fetched.
        if (preg_match('~\A[ \t]*https?://~i', $token) && !preg_match('/\s\S/', trim($token))) {
            $html = nl_embed_html(trim($token), $dark, $admin) ?? nl_card_html(trim($token), $admin);
            if ($html !== null) { $text(); $out .= $html; $block = true; }
            else $md .= $token;
            continue;
        }
        if (preg_match('/\A\[Image:[a-f0-9]{16}\]\z/', $token)) { $text(); $out .= '<span class="note">' . nm_t('画像が見つかりません') . '</span>'; $block = false; }
        elseif (isset($p['manga'][$token])) {
            $text();
            $w = nm_load_work($p['manga'][$token]);
            if (!$w || empty($w['pages'])) { $out .= '<span class="note">' . nm_t('漫画が見つかりません') . '</span>'; $block = false; continue; }
            $prefix = $admin ? '../' : '';
            $href = $prefix . 'read.php?nagimanga=' . $w['id'] . '&dir=' . rawurlencode($w['direction']);
            $cover = empty($w['password_hash']) && nm_work_page_public($w) ? $prefix . 'read.php?a=o&id=' . $w['id'] : $prefix . 'viewer/og.jpg';
            $out .= '<a class="log-manga" href="' . h($href) . '" data-nagimanga="' . h($w['id']) . '" data-endpoint="' . $prefix . 'read.php" data-direction="' . h($w['direction']) . '" data-view="auto" data-cover="1"><img src="' . h($cover) . '" alt="" loading="lazy"><span><strong>' . h($w['title']) . '</strong><small>' . (!empty($w['password_hash']) ? nm_t('パスワードを入れて読む') : nm_t('漫画を読む')) . '</small></span></a>';
            $block = true;
        } else $md .= preg_match('/\A {0,3}(`{3,}|~{3,})/', $token) ? $token : nl_dates_expand($token, $admin);
    }
    $flush(); $text();
    // Headings link to themselves only on the post's own page (a list of posts would repeat the ids).
    $out = $toc ? nl_toc($out) : (string)preg_replace('/(<h[234]) id="[^"]*"/', '$1', $out);
    $out = '<div class="log-body">' . nl_dates_mark($out, $admin) . '</div>';
    if (!$admin) $out = nm_filter_html('log_post_body', $out, $p);
    return $admin ? nl_veil_admin_note($p) . $out : ($fold !== '' ? nl_veil_post($fold, $warning, $out) : $out);
}
function nl_base_url(): string
{
    $base = (string)(nm_config()['base_url'] ?? '');
    if ($base !== '') return rtrim($base, '/');
    $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    if (!preg_match('/\A[a-z0-9.\-:\[\]]+\z/i', $host)) $host = 'localhost';
    $dir = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/log.php'))), '/');
    if (!defined('NL_FRONT')) $dir = (string)preg_replace('~/admin\z~', '', $dir);
    return (nm_is_https() ? 'https' : 'http') . '://' . $host . $dir;
}
