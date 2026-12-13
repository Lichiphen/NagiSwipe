<?php
/* Public personal LOG. MIT License (c) 2026 Lichiphen. */
declare(strict_types=1);
define('NAGIMANGA', true);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/auth.php';
require __DIR__ . '/lib/log.php';
require __DIR__ . '/lib/log-public.php';
require __DIR__ . '/lib/log-admin.php';
require __DIR__ . '/lib/analytics.php';
require __DIR__ . '/lib/scope.php';
// Keep old bookmarks; all generated and canonical URLs use the directory root (a post or page goes straight to its clean URL).
if (!defined('NL_FRONT') && in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    $query = (string)($_SERVER['QUERY_STRING'] ?? '');
    $to = './' . ($query !== '' ? '?' . $query : '');
    if (nl_pretty() && array_keys($_GET) === ['id'] && is_string($_GET['id']) && nl_valid_post($_GET['id'])) $to = './' . nl_post_path($_GET['id']);
    elseif (nl_pretty() && array_keys($_GET) === ['pg'] && is_string($_GET['pg']) && preg_match(NL_PAGE_SLUG_PATTERN, $_GET['pg'])) $to = './' . nl_fixed_path($_GET['pg']);
    header('Location: ' . $to, true, 301);
    header('Cache-Control: no-cache');
    exit;
}
if (!nm_config() || empty(nm_config()['admin_hash'])) nm_not_found();
// Addresses the owner turned away in NagiScope's access screen (a page LiteSpeed already cached may still reach them).
if (ns_denied()) nm_not_found();
// Anonymous readers create no session. Only a valid owner session adds controls.
$owner = false;
if (isset($_COOKIE['nm_admin']) && is_string($_COOKIE['nm_admin'])) {
    nm_session_start();
    $owner = nm_ip_allowed(nm_config()) && nm_is_logged_in() && !nm_is_guest();
}
if ($owner) require __DIR__ . '/lib/admin-menu.php';
$s = nl_settings();
// Public pages speak the admin language when it is set to one (English…); otherwise Japanese.
nm_lang(nm_site_lang());
header('Vary: Cookie');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
// The site's icons, also for a private Memo (its login page shows them).
if (isset($_GET['favicon']) && in_array($method, ['GET', 'HEAD'], true)) { nm_lscache_header(false, false); nl_serve_favicon(nm_str($_GET, 'favicon', 10)); }
if (!$s['public'] && !$owner) nm_not_found();
// The outfit page's preview frame (&as=reader): the owner sees the page as readers do, without the editing tools,
// and is still never counted or cached as a reader ($ownerSession).
$ownerSession = $owner;
if ($owner && isset($_GET['outfit_preview']) && ($_GET['as'] ?? '') === 'reader') $owner = false;
define('NL_OWNER', $owner);
// Logged in as the owner, even while the page is drawn as readers see it (a private Memo's pictures, the preview's theme).
define('NL_OWNER_SESSION', $ownerSession);
// The owner's additional CSS (./?css=<hash>), served as text/css apart from the pages.
if (isset($_GET['css']) && in_array($method, ['GET', 'HEAD'], true)) { nm_lscache_header(false, false); nl_css_serve(nm_str($_GET, 'css', 16), $s['public']); }
// The outfit's stylesheet and pictures (lib/log-outfit.php): the one in use for everyone, any other for the owner only.
if (isset($_GET['outfit_css']) && in_array($method, ['GET', 'HEAD'], true)) { nm_lscache_header(false, false); nl_outfit_serve_css(nm_str($_GET, 'outfit_css', 16), nm_str($_GET, 'o', 40), $owner, $s['public']); }
if (isset($_GET['outfit_asset']) && in_array($method, ['GET', 'HEAD'], true)) { nm_lscache_header(false, false); nl_outfit_serve_asset(nm_str($_GET, 'outfit_asset', 40), nm_str($_GET, 'f', 80), nm_str($_GET, 'v', 12), $owner, $s['public']); }
// The password form of a locked post or page.
if ($method === 'POST' && isset($_POST['nl_unlock'])) nl_unlock_request();
// LiteSpeed caches only what a visitor without the login cookie sees on a public LOG; images stay with PHP (BOT guard).
$file = isset($_GET['media']) || isset($_GET['card']) || isset($_GET['ogimage']);
// [年齢:名前] and the like change with the day: the first page of a new day clears the page cache (lib/log-dates.php).
if (!$file) nl_dates_new_day();
// The owner's plugins that run on the public pages (lib/plugins.php): never for pictures and files.
if (!$file) nm_load_plugins('public');
nm_lscache_header(!$owner && $s['public'] && !isset($_COOKIE['nm_admin']) && !$file, !$file);
if (!in_array($method, ['GET', 'HEAD'], true)) nm_not_found();
// Turned away from search engines: images say so too (image search).
if (!$s['search_engines'] && $file) header('X-Robots-Tag: noindex, nofollow');
if (isset($_GET['card'])) nl_serve_card(nm_str($_GET, 'card', 20));
if (isset($_GET['ogimage'])) nl_serve_og(nm_str($_GET, 'ogimage', 24));
if (isset($_GET['media'])) nl_serve_media(nm_str($_GET, 'media', 16), isset($_GET['thumb']), $owner, isset($_GET['cover']), nm_str($_GET, 'size', 2) === 'l');
$id = nm_str($_GET, 'id', 24);
$single = isset($_GET['id']);
$post = $single ? nl_load_post($id) : null;
if ($single && (!$post || $post['status'] !== 'published')) nm_not_found();
// With the fixed top page (lib/log-front.php), ./blog (./?pg=blog) is the post list and ./ shows the chosen page.
$blogSlug = nl_blog_slug();
$blog = !$single && $blogSlug !== '' && isset($_GET['pg']) && $_GET['pg'] === $blogSlug;
// A fixed page (./<URL name> or ./?pg=<URL name>); the owner also sees drafts.
$fixed = !$single && !$blog && isset($_GET['pg']) ? nl_find_page(nm_str($_GET, 'pg', 40)) : null;
// Links to the blog outlive turning it off: they go back to the list at the top.
if (!$single && !$fixed && $blogSlug === '' && $s['front_page'] !== '' && isset($_GET['pg']) && $_GET['pg'] === $s['blog_slug']) nl_move_to(nl_list_path(nl_list_query($_GET)));
if (!$single && !$blog && isset($_GET['pg']) && (!$fixed || ($fixed['status'] !== 'published' && !$owner))) nm_not_found();
// The top page shows its fixed page under ./ only; its own URL moves there.
if ($fixed && nl_is_front($fixed)) nl_move_to('');
$front = !$single && !$blog && !$fixed && $blogSlug !== '' && !isset($_GET['feed']) && !isset($_GET['sitemap']) ? nl_front_page($owner) : null;
if ($blogSlug !== '' && !$single && !$blog && !$fixed && !isset($_GET['feed']) && !isset($_GET['sitemap'])) {
    // Lists asked for at the top (old links, ./?category=…) move to the blog, and so does the top while its page is missing or a draft.
    if (nl_list_query($_GET) !== '' || !$front) nl_move_to(nl_list_path(nl_list_query($_GET)));
    $fixed = $front;
}
// ./?id=… and ./?pg=… (and a trailing slash) move to the clean URL where the server has it.
if ($single) nl_clean_redirect(nl_post_path($post['id']));
if ($fixed) nl_clean_redirect(nl_page_path($fixed));
// A locked post or page shows its content only to the owner and to readers who opened it with the password.
$closed = ($single && !nl_unlocked($post)) || ($fixed && !nl_unlocked($fixed));
$lockState = isset($_GET['locked']) && in_array($_GET['locked'], ['wrong', 'wait', 'busy'], true) ? (string)$_GET['locked'] : '';
$summaries = nl_post_summaries();
if (!$single && !$fixed && isset($_GET['feed'])) nl_serve_feed($s, $summaries);
if (!$single && !$fixed && isset($_GET['sitemap'])) nl_serve_sitemap($s, $summaries);
$grid = $s['layout'] === 'grid';
$filter = nl_archive_filter($single ? ['month' => nl_date($post['created'], 'Y-m')] : ($fixed ? [] : $_GET));
$all = $single ? [$post] : ($fixed ? [] : array_values(array_filter($summaries, static function ($p) use ($filter) {
    if ($filter['category'] !== '') return in_array($filter['category'], $p['categories'] ?? [], true);
    if ($filter['tag'] !== '') return in_array($filter['tag'], $p['hashtags'] ?? [], true);
    if ($filter['search'] !== '') return true;
    return $filter['query'] === '' || nl_date($p['created'], $filter['date'] !== '' ? 'Y-m-d' : 'Y-m') === ($filter['date'] ?: $filter['month']);
})));
if ($filter['search'] !== '') $all = nl_search_posts($all, $filter['terms']);
// The top page lists the pinned posts first, in the owner's order.
$pins = !$single && !$fixed && $filter['query'] === '' ? array_flip(nl_pins()) : [];
if ($pins) $all = nl_pinned_first($all);
$page = max(1, min(100000, (int)nm_str($_GET, 'page', 6)));
$perPage = $s['posts_per_page'];
// A page past the end (old bookmark, typed URL) is not an empty list.
if (!$single && $all && ($page - 1) * $perPage >= count($all)) nm_not_found();
$pageSummaries = $single || $fixed ? [] : array_slice($all, ($page - 1) * $perPage, $perPage);
// Tiles need only the summary index; the mini blog reads each post on the page.
$posts = $single ? [$post] : ($fixed ? [] : ($grid ? $pageSummaries : array_values(array_filter(array_map(static fn($s) => nl_load_post($s['id']), $pageSummaries), static fn($p) => $p && $p['status'] === 'published'))));
$base = nl_base_url();
$query = $filter['query'] . ($page > 1 ? ($filter['query'] !== '' ? '&' : '') . 'page=' . $page : '');
// ./blog/, index.php?pg=blog and the like move to the blog's clean URL.
if ($blog && nl_pretty() && nl_request_leaf() !== $blogSlug) nl_move_to(nl_list_path($query));
$canonical = $base . '/' . ($single ? nl_post_path($id) : ($fixed ? nl_page_path($fixed) : nl_list_path($query)));
$title = $single ? nl_post_title($post) : ($front ? $s['title'] : ($fixed ? $fixed['title'] : ($filter['label'] !== '' ? $filter['label'] . nm_t('｜') . $s['title'] : ($blog ? nl_blog_label($s) . nm_t('｜') . $s['title'] : $s['title']))));
$rating = $single ? nl_post_rating($post) : '';
$desc = $single ? (nl_is_locked($post) ? nl_lock_description() : (nl_veil_description($post) ?: nl_excerpt($post) ?: $s['description']))
    : ($fixed ? (nl_is_locked($fixed) ? nl_lock_description(true) : ($front ? ($s['description'] ?: nl_page_excerpt($fixed)) : (nl_page_excerpt($fixed) ?: $s['description']))) : $s['description']);
// Share cards need a bitmap: an SVG is never used as og:image.
[$ogImage, $ogWidth, $ogHeight] = ($og = nl_load_media($s['og_image'])) && !nl_is_svg($og) ? [nl_public_url(nl_media_url($og)), (int)$og['w'], (int)$og['h']] : [$base . '/viewer/log-og.png?v=' . nm_asset_version(__DIR__ . '/viewer/log-og.png'), 0, 0];
// A post shares its first picture without a warning; with only warned pictures, a blurred copy with the rating's label
// (lib/log-og.php). Text and manga only posts use the shared image.
// A locked post shares its first picture only blurred, under a lock (lib/log-og.php).
if ($single && ($postOg = nl_og_image($post))) [$ogImage, $ogWidth, $ogHeight] = $postOg;
// A fixed page shares the image chosen in its editor; without one, its first picture as a post does (lib/log-og.php).
// The top page keeps the shared image unless its page has one chosen.
elseif ($fixed && (!$front || nl_page_og_media($fixed)) && ($pageOg = nl_page_og_image($fixed))) [$ogImage, $ogWidth, $ogHeight] = $pageOg;
$robots = $fixed ? ($s['search_engines'] && $fixed['status'] === 'published' ? 'index,follow' : 'noindex,nofollow') : nl_robots($s, $single, $filter, $page, count($all));
// R-18 posts stay out of search engines, and so do locked posts and pages (there is nothing to read without the password).
if (($rating === 'r18' || ($single && nl_is_locked($post)) || ($fixed && nl_is_locked($fixed))) && $robots === 'index,follow') $robots = 'noindex,follow';
// The answer of the lock form is for this reader only.
if ($lockState !== '') { $robots = 'noindex,nofollow'; nm_lscache_header(false); }
header('Content-Type: text/html; charset=UTF-8');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Cache-Control: ' . ($owner ? 'private, no-store' : 'no-cache'));
header('X-Robots-Tag: ' . $robots);
// One trail for the visible breadcrumb and the BreadcrumbList JSON-LD (allowed in the CSP by its hash).
[$breadcrumbHtml, $breadcrumb] = nl_breadcrumb($front ? [] : ($fixed ? [[nl_crumb_home($s), ''], [$fixed['title'], null]] : nl_breadcrumb_trail($s, $filter, $page, $single ? $post : null)), $canonical);
$jsonHash = $breadcrumb !== '' ? " 'sha256-" . base64_encode(hash('sha256', $breadcrumb, true)) . "'" : '';
function nl_public_asset(string $file): string { return h($file . '?v=' . nm_asset_version(__DIR__ . '/' . $file)); }
// The top page keeps the open editor; other pages open it from the floating button.
$index = !$single && !$fixed && $filter['query'] === '' && $page === 1;
// Posts moved from another server lack the IDs some embeds need (Bandcamp, Bluesky, Mastodon).
// The owner's visit fetches the missing ones; visitors never cause outside requests.
if ($owner && !headers_sent()) {
    $embedDeadline = microtime(true) + 8; $embedResolved = 0;
    foreach ($posts as $embedPost) if (isset($embedPost['body']) && microtime(true) < $embedDeadline) $embedResolved += nl_embeds_prepare((string)$embedPost['body'], $embedDeadline);
    if ($fixed && isset($fixed['body']) && microtime(true) < $embedDeadline) $embedResolved += nl_embeds_prepare((string)$fixed['body'], $embedDeadline);
    if ($embedResolved > 0) nm_lscache_purge();
}
// Parts the owner placed in the fixed places (lib/log-slots.php); each is '' when its place is off or empty.
$slotWhere = $single ? 'post' : ($fixed ? 'page' : 'other');
$slotPostTop = nl_slot_html('post_top', $s, $slotWhere, $owner);
$slotPostBottom = nl_slot_html('post_bottom', $s, $slotWhere, $owner);
$postsHtml = '';
if ($fixed) $postsHtml = '<article class="log-post log-page">' . ($owner ? '<div class="log-post-meta">' . ($fixed['status'] !== 'published' ? '<span class="badge">' . nm_t('下書き（ログイン中だけ表示）') . '</span>' : (is_array($fixed['draft'] ?? null) ? '<span class="badge">' . nm_t('未公開の下書きあり') . '</span>' : '')) . (nl_is_locked($fixed) ? nl_lock_badge() : '') . '<a class="log-edit-link" href="admin/index.php?p=log_page&amp;id=' . h($fixed['id']) . '">' . nl_ui_icon() . '<span>' . nm_t(is_array($fixed['draft'] ?? null) ? '下書きを編集' : '編集') . '</span></a></div>' : '')
    . '<h1>' . h($fixed['title']) . '</h1>' . $slotPostTop . ($closed ? nl_lock_form($fixed, true, $lockState) : '<div class="log-page-body">' . nl_dates_mark(nl_toc(nl_markdown(nl_dates_expand_md($fixed['body'], $owner)))) . '</div>') . '</article>';
elseif ($grid && !$single) $postsHtml = nl_tiles($posts, $s, $pins);
else foreach ($posts as $p) {
    // A locked post shows its title; its content waits behind the password (the form on its own page).
    $open = nl_unlocked($p);
    $pinned = isset($pins[$p['id']]);
    $postsHtml .= '<article class="log-post' . ($pinned ? ' is-pinned' : '') . '">' . ($single ? '' : nl_new_badge($p, $s, 'log-post-new')) . '<div class="log-post-meta">' . nl_icon_html($s) . '<strong>' . h($s['name']) . '</strong><a href="' . h(nl_post_url($p['id'])) . '"><time datetime="' . h(nl_date($p['created'], 'c')) . '" title="' . h(nl_date($p['created'])) . '">' . h(nl_date($p['created'], 'Y/m/d')) . '</time></a>'
        . ($pinned ? nl_pin_badge() : '') . ($owner && is_array($p['draft'] ?? null) ? '<span class="badge">' . nm_t('未公開の下書きあり') . '</span>' : '') . ($owner && nl_is_locked($p) ? nl_lock_badge() : '')
        . ($owner ? '<a class="log-edit-link" href="admin/index.php?p=log_edit&id=' . h($p['id']) . '">' . nl_ui_icon() . '<span>' . nm_t(is_array($p['draft'] ?? null) ? '下書きを編集' : '編集') . '</span></a>'
            . '<form class="log-delete-form" method="post" action="admin/index.php" data-log-delete><input type="hidden" name="csrf" value="' . h(nm_csrf_token()) . '"><input type="hidden" name="do" value="log_delete"><input type="hidden" name="post_id" value="' . h($p['id']) . '"><input type="hidden" name="revision" value="' . (int)$p['revision'] . '"><input type="hidden" name="back" value="public">'
            . '<button class="log-delete-link" type="submit" title="' . nm_t('この記事を削除') . '">' . nl_ui_icon('delete') . '<span>' . nm_t('削除') . '</span></button></form>' : '') . "</div>\n"
        . ($single ? '<h1>' . nl_post_title_html($p) . '</h1>' . $slotPostTop : '<h2><a href="' . h(nl_post_url($p['id'])) . '">' . nl_post_title_html($p) . '</a></h2>')
        . ($open ? nl_render_body($p, false, $single) : ($single ? nl_lock_form($p, false, $lockState) : nl_lock_teaser($p))) . nl_category_links($p) . ($s['public'] ? nl_share_row($p) : '') . '</article>';
}
$relatedHtml = $single && $s['public'] ? nl_related_html($summaries, $post, $s) : '';
$slotSidebarTop = nl_slot_html('sidebar_top', $s, $slotWhere, $owner);
$sidebarHtml = nl_sidebar($summaries, $filter, $s, $owner, $slotSidebarTop);
$slotFooterTop = nl_slot_html('footer_top', $s, $slotWhere, $owner);
// The parts outside the posts' HTML, for the checks below that look for pictures, code and diagrams.
$slotsOutside = $slotPostBottom . $slotFooterTop . $slotSidebarTop;
// The page shown, for the menus' current link.
$here = ['pg' => $fixed['slug'] ?? null, 'category' => $filter['category'] !== '' ? $filter['category'] : null, 'tag' => $filter['tag'] !== '' ? $filter['tag'] : null, 'id' => $single ? $post['id'] : null,
    'top' => $front !== null || ($blogSlug === '' && !$single && !$fixed && $filter['query'] === ''), 'blog' => $blog && $filter['query'] === ''];
$topmenuHtml = nl_topmenu_html($here);
// The header image (lib/log-hero.php): the first page of the top only, under the header and outside the posts and the sidebar.
$heroHtml = nl_hero_html($s, $here['top'] && $page === 1);
// What kind of page this is, for outfits and the additional CSS: the top's first page, a list, a post or a fixed page.
$view = $here['top'] && $page === 1 ? 'top' : ($single ? 'post' : ($fixed ? 'page' : 'list'));
// The outfit this page wears (lib/log-outfit.php): it brings its own theme. A preview (?outfit_preview=, the owner only) is never cached.
$outfit = nl_outfit_current($ownerSession);
if (($outfit && $outfit['preview']) || $ownerSession !== $owner) header('Cache-Control: private, no-store');
$theme = $outfit['theme'] ?? $s['theme'];
// Access analytics count visitors only, not the owner's own visits.
$analytics = nm_analytics_csp(!$ownerSession);
// NagiScope: what this page is, for viewer/scope.js (null: off, the owner, or a private Memo).
$scope = ns_on() && !$ownerSession && $s['public'] && !$closed ? ($single ? ['k' => 'p', 'i' => $post['id']] : ($fixed ? ['k' => 'g', 'i' => $fixed['id']] : ['k' => 'l'])) : null;
if ($scope !== null && $scope['k'] === 'l') {
    if ($filter['search'] !== '') $scope['q'] = mb_substr($filter['search'], 0, 100);
    if ($filter['tag'] !== '') $scope['tg'] = $filter['tag'];
}
// The existing viewers set styles dynamically and use data/blob placeholders.
// Embeds: frames only for the known services; their scripts are loaded by viewer/log-embed.js. A fixed page adds the hosts of its outside pictures.
header("Content-Security-Policy: default-src 'self'; script-src 'self' " . nl_embed_script_src() . $jsonHash . $analytics['script'] . "; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob: " . implode(' ', NL_THUMB_ORIGINS) . nl_sidebar_image_origins() . nl_md_image_origins(($fixed ? $postsHtml : '') . $slotsOutside . ($single ? $slotPostTop : '')) . $analytics['img'] . "; frame-src " . nl_embed_frame_src() . "; media-src 'self' blob: https:; connect-src 'self'" . $analytics['connect'] . "; form-action 'self'; object-src 'none'; base-uri 'none'; frame-ancestors " . ($outfit && $outfit['preview'] ? "'self'" : "'none'") . "");
// The site title (logo or icon and name) is the page's h1 on the lists; a post or a fixed page has its own title as h1.
$logo = nl_load_media($s['logo']);
$brand = $logo ? '<img class="log-site-logo" src="' . h(nl_media_url($logo)) . '" width="' . (int)$logo['w'] . '" height="' . (int)$logo['h'] . '" alt="' . h($s['title']) . '">'
    : nl_icon_html($s, '', 'log-site-avatar') . '<span>' . h($s['title']) . '</span>';
$titleTag = !$single && !$fixed ? 'h1' : 'p';
// The image viewer and the manga reader load only where something uses them. The owner keeps both (editor previews),
// and so does a "show more" list with pages still to come, which may bring images or manga in later.
// Comments (lib/log-comments.php): under one post or a fixed page that takes them, once this reader may read it.
$commentItem = $single ? $post : $fixed;
$commentsHtml = $commentItem && !$closed && nl_comments_open($commentItem) ? nl_comments_section($commentItem) : '';
$more = !$single && !$fixed && $s['pager'] === 'more' && $page * $perPage < count($all);
$swipe = $owner || $more || nl_has_image_links($postsHtml . $sidebarHtml . $slotsOutside . $heroHtml);
$shareRows = $s['public'] && $posts && (!$grid || $single);
$manga = $owner || $more || str_contains($postsHtml, 'data-nagimanga=');
// The table of contents again, beside the article on wide screens (viewer/log-toc.js adds the floating button on narrower ones).
// A folded post (R-18 / R-18G) keeps its headings behind the fold.
$tocRail = ($single || $fixed) && !str_contains($postsHtml, 'log-veil-post') && preg_match('~<details class="log-toc"[^>]*><summary>[^<]*</summary>(<ol class="log-toc-list">.*?</ol>)</details>~s', $postsHtml, $tocMatch)
    ? '<aside class="log-toc-rail" aria-labelledby="log-toc-rail-title" data-toc-rail><div class="log-toc-rail-card"><p class="log-toc-rail-title" id="log-toc-rail-title">' . nm_icon('toc') . '<span>' . nm_t('目次') . '</span></p>'
        . '<div class="log-toc-progress" aria-hidden="true"><i></i></div>' . $tocMatch[1] . '</div></aside>'
    : '';
// The feature stylesheets go where the placeholder is in the head, once the finished page shows which features it uses.
// A reader's page holds them (and the image viewer's) as one <style>: small files, and none of them holds back the first paint.
// The owner and "show more" lists load every feature, so they keep the cached files.
$inlineCss = !$owner && !$more;
ob_start(static function (string $html) use ($owner, $more, $inlineCss, $swipe): string {
    $files = nl_feature_css_files($html, $owner || $more);
    if ($inlineCss && $swipe) $files[] = 'viewer/NagiSwipe-main.css';
    $css = $inlineCss ? nl_inline_css($files) : '';
    if ($css === '') $css = implode('', array_map(static fn($f) => '<link rel="stylesheet" href="' . nl_public_asset($f) . '">', $files));
    return str_replace('<!--nl-feature-css-->', $css, $html);
});
?><!DOCTYPE html>
<html lang="<?= nm_lang() ?>" data-icons="<?= h(nm_icon_url()) ?>" data-log-theme="<?= h($theme) ?>"<?= $outfit ? ' data-log-outfit="' . h($outfit['slug']) . '"' : '' ?>><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($single || ($fixed && !$front) ? $title . nm_t('｜') . $s['title'] : $title) ?></title>
<meta name="description" content="<?= h($desc) ?>"><meta name="robots" content="<?= $robots ?>">
<link rel="canonical" href="<?= h($canonical) ?>"><meta property="og:url" content="<?= h($canonical) ?>">
<meta property="og:type" content="<?= $single ? 'article' : 'website' ?>"><meta property="og:site_name" content="<?= h($s['title']) ?>">
<meta property="og:title" content="<?= h($title) ?>"><meta property="og:description" content="<?= h($desc) ?>"><meta property="og:image" content="<?= h($ogImage) ?>"><?php if ($ogWidth > 0): ?><meta property="og:image:width" content="<?= $ogWidth ?>"><meta property="og:image:height" content="<?= $ogHeight ?>"><?php endif; ?>
<meta name="twitter:card" content="summary_large_image"><meta name="twitter:title" content="<?= h($title) ?>"><meta name="twitter:description" content="<?= h($desc) ?>"><meta name="twitter:image" content="<?= h($ogImage) ?>">
<?php if (($favicon = nl_favicon_links()) !== ''): ?><?= $favicon ?><?php else: ?><link rel="icon" href="<?= ($icon = nl_load_media($s['icon'])) ? h(nl_media_url($icon, true)) : nl_public_asset('viewer/favicon.svg') ?>"><?php endif; ?><link rel="stylesheet" href="<?= nl_public_asset('viewer/log.css') ?>"><!--nl-feature-css--><?php if ($owner): ?><link rel="stylesheet" href="<?= nl_public_asset('viewer/log-owner.css') ?>"><link rel="stylesheet" href="<?= nl_public_asset('viewer/admin-menu.css') ?>"><script src="<?= nl_public_asset('viewer/admin-menu.js') ?>" defer></script><?php endif; ?>
<?php if ($swipe): ?><?php if (!$inlineCss): ?><link rel="stylesheet" href="<?= nl_public_asset('viewer/NagiSwipe-main.css') ?>"><?php endif; ?>
<script src="<?= nl_public_asset('viewer/NagiSwipe-main.js') ?>" defer></script><?php endif; ?>
<link rel="stylesheet" href="<?= nl_public_asset('viewer/log-fx.css') ?>"><script src="<?= nl_public_asset('viewer/log-fx.js') ?>" defer></script>
<?= nl_outfit_link($outfit) ?><?= nl_css_link() ?>
<?php if ($manga): ?><script src="<?= nl_public_asset('viewer/NagiManga.js') ?>" defer></script><?php endif; ?>
<script src="<?= nl_public_asset('viewer/log-menu.js') ?>" defer></script>
<script src="<?= nl_public_asset('viewer/log-loading.js') ?>" defer></script>
<?php if (str_contains($heroHtml, 'is-slider')): ?><script src="<?= nl_public_asset('viewer/log-hero.js') ?>" defer></script><?php endif; ?>
<?php if ($topmenuHtml !== ''): ?><script src="<?= nl_public_asset('viewer/log-topmenu.js') ?>" defer></script><?php endif; ?>
<script src="<?= nl_public_asset('viewer/log-mail.js') ?>" defer></script>
<?php if ($shareRows): ?><script src="<?= nl_public_asset('viewer/log-share.js') ?>" defer></script><?php endif; ?>
<?php if ($shareRows && $s['likes']): ?><script src="<?= nl_public_asset('viewer/log-like.js') ?>" defer></script><?php endif; ?>
<?php if ($commentsHtml !== ''): ?><script src="<?= nl_public_asset('viewer/log-comment.js') ?>" defer></script><?php endif; ?>
<?php if (str_contains($relatedHtml, 'data-related-random')): ?><script src="<?= nl_public_asset('viewer/log-related.js') ?>" defer></script><?php endif; ?>
<?php if ($s['public']): ?><link rel="alternate" type="application/rss+xml" title="<?= h($s['title']) ?>" href="<?= h(nl_feed_url()) ?>"><?php if (!$single && ($filter['category'] !== '' || $filter['tag'] !== '')): ?><link rel="alternate" type="application/rss+xml" title="<?= h($title) ?>" href="<?= h(nl_feed_url($filter['query'])) ?>"><?php endif; ?><?php endif; ?>
<script src="<?= nl_public_asset('viewer/log-embed.js') ?>" defer></script>
<?php if ($owner || str_contains($postsHtml . $slotsOutside, 'data-player=')): ?><script src="<?= nl_public_asset('viewer/log-player.js') ?>" defer></script><?php endif; ?>
<?php if ($owner || $more || str_contains($postsHtml . $relatedHtml, 'data-veil=')): ?><script src="<?= nl_public_asset('viewer/log-veil.js') ?>" defer></script><?php endif; ?>
<?php if ($tocRail !== ''): ?><script src="<?= nl_public_asset('viewer/log-toc.js') ?>" defer></script><?php endif; ?>
<?php if ($owner || $more || str_contains($postsHtml . $slotsOutside, 'log-md-code')): ?><script src="<?= nl_public_asset('viewer/log-code.js') ?>" defer></script><?php endif; ?>
<?php if ($owner || $more || str_contains($postsHtml . $slotsOutside, 'log-mermaid')): ?><script src="<?= nl_public_asset('viewer/log-mermaid.js') ?>" defer></script><?php endif; ?>
<?php if (str_contains($postsHtml, 'data-new-until=')): ?><script src="<?= nl_public_asset('viewer/log-new.js') ?>" defer></script><?php endif; ?>
<?php if (!$single && !$fixed && $s['pager'] === 'more'): ?><script src="<?= nl_public_asset('viewer/log-pager.js') ?>" defer></script><?php endif; ?>
<?php if ($owner): ?><script src="<?= nl_public_asset('admin/log-av.js') ?>" defer></script><script src="<?= nl_public_asset('admin/log-editor.js') ?>" defer></script><?php endif; ?>
<?= nm_t_script($commentsHtml !== '' ? [...NM_FRONT_TEXTS, ...NM_COMMENT_TEXTS] : NM_FRONT_TEXTS) ?>
<?php if ($breadcrumb !== ''): ?><script type="application/ld+json"><?= $breadcrumb ?></script><?php endif; ?>
<?php if ($scope !== null): ?><script src="<?= nl_public_asset('viewer/scope.js') ?>" data-scope="<?= h(json_encode($scope, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?>" defer></script><?php endif; ?>
<?= nm_search_verify_meta() ?><?= nm_analytics_html(!$ownerSession) ?>
<?= nm_filter_html('log_head', '') ?>
</head><body class="log-site log-view-<?= $view ?><?= $fixed ? ' log-layout-' . h($fixed['layout']) : '' ?><?= $heroHtml !== '' ? ' log-has-hero' : '' ?>"><div class="log-bg" aria-hidden="true"></div><header class="log-site-header"><<?= $titleTag ?> class="log-site-title<?= $logo ? ' has-logo' : '' ?>"><a href="./"<?= $logo ? '' : nl_title_fit($s['title']) ?>><?= $brand ?></a></<?= $titleTag ?>><?php if ($s['show_description'] && $s['description'] !== ''): ?><p class="log-site-description"><?= h($s['description']) ?></p><?php endif; ?></header>
<?= $topmenuHtml ?><?= $heroHtml ?><button class="log-menu-toggle" type="button" aria-controls="log-sidebar" aria-expanded="false" aria-label="<?= nm_t('メニューを開く') ?>"><?= nm_icon('menu') ?><span class="log-menu-label" aria-hidden="true">MENU</span></button>
<div class="log-menu-backdrop" hidden></div><div class="log-site-grid"><?= $tocRail ?><main class="log-site-main" id="log-main">
<?= $breadcrumbHtml ?>
<?php if (!$single && $filter['label'] !== ''): ?><div class="log-archive-head"><h2 class="log-archive-title"><?= h($filter['label']) ?></h2><span class="log-archive-count"><?= nm_t('{n}件', ['n' => count($all)]) ?></span><a class="log-all-chip" href="<?= h(nl_list_url()) ?>"><?= nl_all_icon() ?><span><?= nm_t('すべての投稿') ?></span><span class="log-all-count"><?= count($summaries) ?></span></a></div><?php endif; ?>
<?php if ($owner): ?><?php if (!$s['public']): ?><p class="log-private-note"><?= nm_t('自分専用Memo · 記事とLOGの画像はログイン時だけ表示されます。') ?></p><?php endif; ?><div class="log-compose-slot<?= $index ? '' : ' log-compose-collapsed' ?>" data-compose-slot><?= nl_editor(null, true) ?></div><?php endif; ?>
<?= $postsHtml ?>
<?php if (!$posts && !$fixed): ?><p class="log-empty"><?= nm_t($filter['search'] !== '' ? '見つかりませんでした。言葉を短くするか、別の言葉で探してみてください。' : ($filter['tag'] !== '' || $filter['category'] !== '' ? 'この分類の記録はありません。' : ($filter['query'] !== '' ? 'この日の記録はありません。' : 'まだ記録はありません。'))) ?></p><?php endif; ?>
<?= $slotPostBottom ?><?= $single ? $commentsHtml . $relatedHtml . ($s['post_nav'] ? nl_post_nav($summaries, $post) : '') : ($fixed ? $commentsHtml : nl_pager($s, $filter['query'], $page, count($all))) ?>
</main><?= $sidebarHtml ?></div><?= $shareRows ? nl_share_dialog() : '' ?><?= $slotFooterTop ?><?= nl_footer_html($s, $here) ?><?= $owner ? nm_menu_dialog('admin/', '', false, 'log') : '' ?></body></html>
