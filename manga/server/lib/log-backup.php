<?php
/* Personal LOG portable ZIP backup. MIT License (c) 2026 Lichiphen. */
declare(strict_types=1);
if (!defined('NAGIMANGA')) { http_response_code(404); exit; }

function nl_backup_download(): never
{
    if (!nm_zip_available()) nm_not_found();
    $tmp = NM_DATA . '/tmp/log-backup-' . bin2hex(random_bytes(8)) . '.zip';
    nm_ensure_dir(dirname($tmp));
    nm_with_lock('personal-log', static function () use ($tmp) {
        $zip = new ZipArchive();
        if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::EXCL) !== true) throw new RuntimeException('zip failed');
        // The outfits and the one in use, read together under the outfits' lock (lib/log-outfit.php).
        [$outfitActive, $outfitZips] = nl_outfit_lock(static function (): array {
            $zips = [];
            foreach (nl_outfit_list() as $o) $zips[$o['slug']] = nl_outfit_zip_bytes($o['slug']);
            return [nl_outfit_state_read()['active'], $zips];
        });
        try {
            $zip->addFromString('backup.json', json_encode(['app' => 'NagiMangaLog', 'schema' => 1, 'created' => time(), 'settings' => nl_settings(), 'taxonomy' => nl_taxonomy(), 'sidebar' => nl_sidebar_settings(), 'topmenu' => nl_topmenu_settings(), 'footmenu' => nl_menu_settings('foot'), 'pins' => nl_pins(), 'likes' => (object)nl_like_counts(), 'custom_css' => nl_css_backup(), ...($outfitZips ? ['outfit_active' => $outfitActive] : []), 'comment_icons' => (object)array_map(static fn($i) => $i['name'], nl_comment_icons_custom())], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            // Comments (one file per post or page, so a busy site never makes backup.json too large) and the owner's comment icons.
            foreach (nl_comments_backup() as $id => $items) $zip->addFromString('comments/' . $id . '.json', json_encode($items, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            foreach (nl_comment_icons_custom() as $key => $icon) $zip->addFile(nl_comment_icons_dir() . '/' . $key . '.' . $icon['type'], 'comment-icons/' . $key . '.' . $icon['type']);
            // Outfits: each one as the ZIP its own export makes, read back through the same checks (lib/log-outfit.php).
            foreach ($outfitZips as $slug => $bytes) { $zip->addFromString('outfits/' . $slug . '.zip', $bytes); $zip->setCompressionName('outfits/' . $slug . '.zip', ZipArchive::CM_STORE); }
            foreach (nl_pages() as $page) $zip->addFromString('pages/' . $page['id'] . '.json', json_encode($page, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            foreach (nl_post_summaries(false) as $summary) {
                $p = nl_load_post($summary['id']);
                if ($p) $zip->addFromString('posts/' . $p['id'] . '.json', json_encode($p, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            }
            foreach (nl_list_media() as $m) {
                $prefix = 'media/' . $m['id'] . '/';
                $zip->addFromString($prefix . 'media.json', json_encode($m, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
                $files = nl_is_av($m) ? array_merge([$m['f']], ($m['cover'] ?? '') !== '' ? [$m['cover'], 't_' . $m['cover']] : []) : [$m['f'], 't_' . $m['f']];
                foreach ($files as $file) {
                    $path = nl_media_dir($m['id']) . '/' . $file;
                    if (!is_file($path)) throw new RuntimeException('missing image');
                    $zip->addFile($path, $prefix . $file); $zip->setCompressionName($prefix . $file, ZipArchive::CM_STORE);
                }
            }
        } finally { $zip->close(); }
    });
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="nagimanga-log-' . nl_date(time(), 'Ymd-His') . '.zip"');
    header('Content-Length: ' . filesize($tmp)); header('Cache-Control: no-store');
    readfile($tmp); @unlink($tmp); exit;
}
function nl_restore_string(array $data, string $key, int $max): string
{
    $value = $data[$key] ?? '';
    if (!is_string($value) || strlen($value) > $max || !mb_check_encoding($value, 'UTF-8') || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value)) throw new UnexpectedValueException(nm_t('バックアップの文字データが壊れています'));
    return $value;
}
/** A content warning from a backup; older backups have none. An unknown value stops the restore rather than dropping a warning. */
function nl_restore_rating(array $data): string
{
    $rating = $data['rating'] ?? '';
    if (!is_string($rating) || ($rating !== '' && !isset(NL_RATINGS[$rating]))) throw new UnexpectedValueException(nm_t('閲覧注意の設定が壊れています'));
    return $rating;
}
function nl_restore_json(ZipArchive $zip, int $index, mixed &$native = null): array
{
    $raw = nm_zip_read($zip, $index, 2 * 1024 * 1024);
    $data = $raw !== null ? json_decode($raw, true) : null;
    if (!is_array($data)) throw new UnexpectedValueException(nm_t('バックアップのデータを読めません'));
    $native = json_decode($raw);
    return $data;
}
/** Check a backup without converting its images: layout, settings and posts. Returns everything the restore needs. */
function nl_restore_plan(ZipArchive $zip): array
{
    if ($zip->numFiles > 20000) throw new UnexpectedValueException(nm_t('バックアップのファイル数が多すぎます'));
    $entries = []; $postEntries = []; $mediaEntries = []; $pageEntries = []; $commentEntries = []; $iconEntries = []; $outfitEntries = []; $total = 0;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $stat = $zip->statIndex($i);
        if (!$stat) throw new UnexpectedValueException(nm_t('ZIPの項目を読めません'));
        $name = $stat['name'];
        if (isset($entries[$name])) throw new UnexpectedValueException(nm_t('ZIPの項目が重複しています'));
        $entries[$name] = $i;
        // Video and audio files may be large; pictures and data stay small.
        $big = (bool)preg_match('~\Amedia/[a-f0-9]{16}/p[0-9]{4}_[a-f0-9]{8}\.(?:mp4|webm|mp3|m4a|ogg|wav|flac|weba)\z~', $name);
        if ($stat['size'] > ($big ? NL_AV_MAX_MB * 1048576 : 60 * 1024 * 1024) || ($total += $stat['size']) > 16 * 1024 * 1024 * 1024) throw new UnexpectedValueException(nm_t('バックアップが大きすぎます'));
        if ($name === 'backup.json') continue;
        if (preg_match('~\Aposts/([0-9]{14}(?:-[0-9]{2,6})?|d[a-f0-9]{16})\.json\z~', $name, $m)) $postEntries[$m[1]] = $i;
        elseif (preg_match('~\Amedia/([a-f0-9]{16})/(media\.json|(?:t_)?p[0-9]{4}_[a-f0-9]{8}\.(?:jpg|webp|gif|svg)|p[0-9]{4}_[a-f0-9]{8}\.(?:mp4|webm|mp3|m4a|ogg|wav|flac|weba))\z~', $name, $m)) $mediaEntries[$m[1]][$m[2]] = $i;
        elseif (preg_match('~\Apages/(pg[a-f0-9]{12})\.json\z~', $name, $m)) $pageEntries[$m[1]] = $i;
        elseif (preg_match('~\Acomments/(pg[a-f0-9]{12}|[0-9]{14}(?:-[0-9]{2,6})?)\.json\z~', $name, $m)) $commentEntries[$m[1]] = $i;
        elseif (preg_match('~\Acomment-icons/(u[a-f0-9]{12})\.(?:svg|png)\z~', $name, $m)) $iconEntries[$m[1]] = $i;
        elseif (preg_match('~\Aoutfits/([a-z0-9][a-z0-9-]{0,39})\.zip\z~', $name, $m)) $outfitEntries[$m[1]] = $name;
        else throw new UnexpectedValueException(nm_t('LOG以外のファイルが入っています'));
    }
    if (!isset($entries['backup.json'])) throw new UnexpectedValueException(nm_t('LOGのバックアップではありません'));
    $mark = nl_restore_json($zip, $entries['backup.json'], $nativeMark);
    if (($mark['app'] ?? '') !== 'NagiMangaLog' || ($mark['schema'] ?? 0) !== 1) throw new UnexpectedValueException(nm_t('LOGのバックアップではありません'));
    $sidebar = null;
    if (array_key_exists('sidebar', $mark)) {
        if (!is_object($nativeMark) || !is_object($nativeMark->sidebar ?? null) || !is_array($nativeMark->sidebar->items ?? null) || !is_array($mark['sidebar']) || !is_int($mark['sidebar']['revision'] ?? null) || $mark['sidebar']['revision'] < 0) throw new UnexpectedValueException(nm_t('サイドバーの設定が壊れています'));
        $sidebar = nl_sidebar_validate($mark['sidebar']['items'] ?? null);
    }
    $topmenu = null;
    if (array_key_exists('topmenu', $mark)) {
        if (!is_array($mark['topmenu']) || !is_array($mark['topmenu']['items'] ?? null)) throw new UnexpectedValueException(nm_t('トップメニューの設定が壊れています'));
        $topmenu = nl_topmenu_validate($mark['topmenu']['items']);
    }
    $footmenu = null;
    if (array_key_exists('footmenu', $mark)) {
        if (!is_array($mark['footmenu']) || !is_array($mark['footmenu']['items'] ?? null)) throw new UnexpectedValueException(nm_t('フッターのリンクの設定が壊れています'));
        $footmenu = nl_topmenu_validate($mark['footmenu']['items'], 'foot');
    }
    $settings = (array)($mark['settings'] ?? []);
    $preferences = [];
    foreach (['public', 'show_login', 'show_footer', 'pager_status', 'post_nav', 'show_description', 'footer_home'] as $field) {
        if (array_key_exists($field, $settings) && !is_bool($settings[$field])) throw new UnexpectedValueException(nm_t('LOGの公開設定が壊れています'));
        $preferences[$field] = $settings[$field] ?? nl_settings()[$field];
    }
    if (array_key_exists('posts_per_page', $settings) && (!is_int($settings['posts_per_page']) || $settings['posts_per_page'] < 1 || $settings['posts_per_page'] > 100)) throw new UnexpectedValueException(nm_t('LOGの表示件数が壊れています'));
    $preferences['posts_per_page'] = $settings['posts_per_page'] ?? nl_settings()['posts_per_page'];
    if (array_key_exists('pager', $settings) && (!is_string($settings['pager']) || !isset(NL_PAGERS[$settings['pager']]))) throw new UnexpectedValueException(nm_t('LOGのページ送りの設定が壊れています'));
    $preferences['pager'] = $settings['pager'] ?? nl_settings()['pager'];
    foreach (['likes', 'related', 'search_engines', 'comments', 'comment_text'] as $field) {
        if (array_key_exists($field, $settings) && !is_bool($settings[$field])) throw new UnexpectedValueException(nm_t('LOGの表示設定が壊れています'));
        $preferences[$field] = $settings[$field] ?? nl_settings()[$field];
    }
    if (array_key_exists('headings', $settings) && (!is_array($settings['headings']) || array_diff($settings['headings'], NL_HEADINGS))) throw new UnexpectedValueException(nm_t('LOGの表示設定が壊れています'));
    $preferences['headings'] = array_values($settings['headings'] ?? nl_settings()['headings']);
    foreach (['layout' => NL_LAYOUTS, 'related_by' => NL_RELATED_BY, 'related_order' => NL_RELATED_ORDER, 'toc' => NL_TOC_MODES] as $field => $choices) {
        if (array_key_exists($field, $settings) && (!is_string($settings[$field]) || !isset($choices[$settings[$field]]))) throw new UnexpectedValueException(nm_t('LOGの表示設定が壊れています'));
        $preferences[$field] = $settings[$field] ?? nl_settings()[$field];
    }
    if (array_key_exists('new_days', $settings) && (!is_int($settings['new_days']) || $settings['new_days'] < 0 || $settings['new_days'] > NL_NEW_DAYS_MAX)) throw new UnexpectedValueException(nm_t('LOGの表示設定が壊れています'));
    if (array_key_exists('new_label', $settings) && (!is_string($settings['new_label']) || nl_new_label($settings['new_label']) !== $settings['new_label'])) throw new UnexpectedValueException(nm_t('LOGの表示設定が壊れています'));
    $preferences['new_days'] = $settings['new_days'] ?? nl_settings()['new_days'];
    $preferences['new_label'] = $settings['new_label'] ?? nl_settings()['new_label'];
    if (array_key_exists('crumb_home', $settings) && (!is_string($settings['crumb_home']) || !isset(NL_CRUMB_HOMES[$settings['crumb_home']]))) throw new UnexpectedValueException(nm_t('LOGの表示設定が壊れています'));
    if (array_key_exists('crumb_label', $settings) && (!is_string($settings['crumb_label']) || nl_crumb_label($settings['crumb_label']) !== $settings['crumb_label'])) throw new UnexpectedValueException(nm_t('LOGの表示設定が壊れています'));
    $preferences['crumb_home'] = $settings['crumb_home'] ?? nl_settings()['crumb_home'];
    $preferences['crumb_label'] = $settings['crumb_label'] ?? nl_settings()['crumb_label'];
    if (array_key_exists('warning_presets', $settings) && (!is_array($settings['warning_presets']) || !array_is_list($settings['warning_presets']) || nl_warning_presets($settings['warning_presets']) !== $settings['warning_presets'])) throw new UnexpectedValueException(nm_t('閲覧注意の定型文が壊れています'));
    $preferences['warning_presets'] = $settings['warning_presets'] ?? nl_settings()['warning_presets'];
    // The fixed top page and the blog (lib/log-front.php). A page id that is not in the backup just leaves the top on the blog.
    foreach (['front', 'blog_topmenu', 'blog_footer'] as $field) {
        if (array_key_exists($field, $settings) && !is_bool($settings[$field])) throw new UnexpectedValueException(nm_t('トップページとブログの設定が壊れています'));
        $preferences[$field] = $settings[$field] ?? nl_settings()[$field];
    }
    if (array_key_exists('front_page', $settings) && (!is_string($settings['front_page']) || ($settings['front_page'] !== '' && !preg_match(NL_PAGE_ID_PATTERN, $settings['front_page'])))) throw new UnexpectedValueException(nm_t('トップページとブログの設定が壊れています'));
    if (array_key_exists('blog_slug', $settings) && (!is_string($settings['blog_slug']) || !preg_match(NL_PAGE_SLUG_PATTERN, $settings['blog_slug']) || !nl_slug_free($settings['blog_slug']))) throw new UnexpectedValueException(nm_t('トップページとブログの設定が壊れています'));
    if (array_key_exists('blog_label', $settings) && (!is_string($settings['blog_label']) || nl_blog_label_clean($settings['blog_label']) !== $settings['blog_label'])) throw new UnexpectedValueException(nm_t('トップページとブログの設定が壊れています'));
    foreach (['front_page', 'blog_slug', 'blog_label'] as $field) $preferences[$field] = $settings[$field] ?? nl_settings()[$field];
    // Comment settings: older backups have none and keep the ones here.
    if (array_key_exists('comment_stamps', $settings) && (!is_array($settings['comment_stamps']) || nl_comment_stamps_clean($settings['comment_stamps']) !== array_values($settings['comment_stamps']))) throw new UnexpectedValueException(nm_t('コメントの設定が壊れています'));
    if (array_key_exists('comment_icons_off', $settings) && (!is_array($settings['comment_icons_off']) || array_filter($settings['comment_icons_off'], static fn($k) => !is_string($k) || (!isset(NL_COMMENT_ICONS[$k]) && !preg_match(NL_COMMENT_ICON_KEY, $k))))) throw new UnexpectedValueException(nm_t('コメントの設定が壊れています'));
    foreach (['comment_stamps', 'comment_icons_off'] as $field) $preferences[$field] = array_values($settings[$field] ?? nl_settings()[$field]);
    // The top's header image: older backups have none and keep the one here.
    if (array_key_exists('hero', $settings) && !is_array($settings['hero'])) throw new UnexpectedValueException(nm_t('ヘッダー画像の設定が壊れています'));
    // Made safe like a stored one: fields added later fall back to their defaults; the pictures are checked below.
    $preferences['hero'] = array_key_exists('hero', $settings) ? nl_hero_clean($settings['hero']) : nl_settings()['hero'];
    // Names and dates for [年齢:名前]: older backups have none and keep the ones here.
    if (array_key_exists('dates', $settings) && !is_array($settings['dates'])) throw new UnexpectedValueException(nm_t('誕生日・記念日の設定が壊れています'));
    $preferences['dates'] = array_key_exists('dates', $settings) ? nl_dates_clean($settings['dates']) : nl_settings()['dates'];
    // Parts in the slots: older backups have none and keep the ones here.
    if (array_key_exists('slots', $settings) && !is_array($settings['slots'])) throw new UnexpectedValueException(nm_t('差し込み口の設定が壊れています'));
    $preferences['slots'] = array_key_exists('slots', $settings) ? nl_slots_clean($settings['slots']) : nl_settings()['slots'];
    $comments = [];
    foreach ($commentEntries as $id => $i) {
        $items = nl_restore_json($zip, $i);
        if (!array_is_list($items) || count($items) > NL_COMMENT_ITEM_MAX) throw new UnexpectedValueException(nm_t('コメントが壊れています'));
        foreach ($items as $c) if (($comments[(string)$id][] = nl_comment_restore($c)) === null) throw new UnexpectedValueException(nm_t('コメントが壊れています'));
    }
    $iconNames = $mark['comment_icons'] ?? [];
    if (!is_array($iconNames) || count($iconEntries) > NL_COMMENT_ICON_UPLOADS) throw new UnexpectedValueException(nm_t('コメントのアイコンが壊れています'));
    $icons = [];
    foreach ($iconEntries as $key => $i) {
        // Checked and converted like a new one (an SVG through lib/log-svg.php, a PNG drawn again).
        $svg = nl_comment_icon_convert((string)nm_zip_read($zip, $i, NL_COMMENT_ICON_BYTES));
        $name = $iconNames[$key] ?? '';
        if (is_string($svg) || !is_string($name) || mb_strlen($name) > 30 || preg_match('/[\x00-\x1F\x7F]/', $name)) throw new UnexpectedValueException(nm_t('コメントのアイコンが壊れています'));
        $icons[(string)$key] = ['name' => $name, 'type' => $svg['type'], 'bytes' => $svg['bytes']];
    }
    $likes = $mark['likes'] ?? [];
    if (!is_array($likes) || count($likes) > 100000) throw new UnexpectedValueException(nm_t('いいねの数が壊れています'));
    foreach ($likes as $id => $n) if (!nl_valid_post((string)$id) || !is_int($n) || $n < 0 || $n > NL_LIKE_MAX) throw new UnexpectedValueException(nm_t('いいねの数が壊れています'));
    $preferences['footer_text'] = nl_restore_string($settings + ['footer_text' => nl_settings()['footer_text']], 'footer_text', 800);
    if (mb_strlen($preferences['footer_text']) > 200 || preg_match('/[\x00-\x1F\x7F]/', $preferences['footer_text'])) throw new UnexpectedValueException(nm_t('フッターの文字データが壊れています'));
    $settings = ['title' => nl_restore_string($settings, 'title', 600), 'description' => nl_restore_string($settings, 'description', 1500), 'name' => nl_restore_string($settings, 'name', 600),
        'theme' => nl_restore_string($settings + ['theme' => 'light-blue'], 'theme', 30), 'icon' => nl_restore_string($settings, 'icon', 16), 'og_image' => nl_restore_string($settings, 'og_image', 16), 'logo' => nl_restore_string($settings, 'logo', 16), 'updated' => time()];
    if (!isset(NL_THEMES[$settings['theme']]) || ($settings['icon'] !== '' && !nl_valid_media($settings['icon'])) || ($settings['og_image'] !== '' && !nl_valid_media($settings['og_image'])) || ($settings['logo'] !== '' && !nl_valid_media($settings['logo']))) throw new UnexpectedValueException(nm_t('デザインや紹介画像の設定が壊れています'));
    $settings = array_replace($settings, $preferences);
    $tax = $mark['taxonomy']['categories'] ?? [];
    if (!is_array($tax) || count($tax) > 10000) throw new UnexpectedValueException(nm_t('カテゴリの設定が壊れています'));
    foreach ($tax as $id => $name) if (!preg_match('/\A[a-f0-9]{12}\z/', (string)$id) || !is_string($name) || nl_category_name($name) !== $name) throw new UnexpectedValueException(nm_t('カテゴリの設定が壊れています'));
    $tagOrder = $mark['taxonomy']['hashtag_order'] ?? nl_taxonomy()['hashtag_order'];
    if (!is_array($tagOrder) || !array_is_list($tagOrder) || count($tagOrder) > 10000) throw new UnexpectedValueException(nm_t('ハッシュタグの順序が壊れています'));
    foreach ($tagOrder as $tag) if (!is_string($tag) || !preg_match('/\A[\p{L}\p{M}\p{N}_]{1,60}\z/u', $tag)) throw new UnexpectedValueException(nm_t('ハッシュタグの順序が壊れています'));
    if (count(array_unique($tagOrder)) !== count($tagOrder)) throw new UnexpectedValueException(nm_t('ハッシュタグの順序が重複しています'));
    $posts = [];
    foreach ($postEntries as $id => $i) {
        // Numeric timestamp keys are converted to integers by PHP arrays.
        $id = (string)$id;
        $p = nl_restore_json($zip, $i);
        if (($p['id'] ?? '') !== $id || !in_array($p['status'] ?? '', ['draft', 'published'], true)
            || (str_starts_with($id, 'd') && $p['status'] === 'published')) throw new UnexpectedValueException(nm_t('投稿の設定が壊れています'));
        $body = nl_restore_string($p, 'body', NL_BODY_MAX); nl_validate_body($body);
        $refs = nl_manga_refs($body, (array)($p['manga'] ?? []));
        $categories = $p['categories'] ?? [];
        if (!is_array($categories) || count($categories) > 20) throw new UnexpectedValueException(nm_t('投稿のカテゴリが壊れています'));
        foreach ($categories as $cid) if ((!is_string($cid) && !is_int($cid)) || !preg_match('/\A[a-f0-9]{12}\z/', (string)$cid)) throw new UnexpectedValueException(nm_t('投稿のカテゴリが壊れています'));
        $categories = array_map('strval', $categories);
        $posts[$id] = ['comments' => ($p['comments'] ?? false) === true, 'id' => $id, 'title' => nl_restore_string($p, 'title', 1000), 'body' => $body, 'manga' => $refs, 'media' => nl_media_refs($body), 'categories' => array_values(array_unique($categories)), 'rating' => nl_restore_rating($p), 'warning' => nl_warning_text(nl_restore_string($p, 'warning', 400)), 'status' => $p['status'], 'lock' => nl_lock_restore($p['lock'] ?? null), 'created' => max(0, (int)($p['created'] ?? 0)), 'updated' => time(), 'revision' => max(1, (int)($p['revision'] ?? 1))];
    }
    $media = [];
    foreach ($mediaEntries as $id => $files) {
        if (!isset($files['media.json'])) throw new UnexpectedValueException(nm_t('画像の設定がありません'));
        $media[(string)$id] = $files;
    }
    $pages = [];
    if (count($pageEntries) > NL_PAGE_MAX) throw new UnexpectedValueException(nm_t('固定ページが多すぎます'));
    foreach ($pageEntries as $id => $i) {
        $p = nl_restore_json($zip, $i);
        if (($p['id'] ?? '') !== $id) throw new UnexpectedValueException(nm_t('固定ページの設定が壊れています'));
        try {
            $fields = nl_page_input(['title' => nl_restore_string($p, 'title', 1000), 'slug' => nl_restore_string($p, 'slug', 200), 'body' => nl_restore_string($p, 'body', NL_PAGE_BODY_MAX), 'layout' => nl_restore_string($p, 'layout', 10), 'status' => nl_restore_string($p, 'status', 10), 'og_image' => nl_restore_string($p, 'og_image', 16)]);
        } catch (UnexpectedValueException $e) { throw new UnexpectedValueException(nm_t('固定ページ「{title}」が壊れています：{message}', ['title' => mb_strimwidth((string)($p['title'] ?? ''), 0, 40, '…', 'UTF-8'), 'message' => nm_t($e->getMessage())]), 0, $e); }
        $pages[$id] = $fields + ['comments' => ($p['comments'] ?? false) === true, 'id' => $id, 'media' => nl_page_media_refs($fields['body']), 'lock' => nl_lock_restore($p['lock'] ?? null), 'created' => max(0, (int)($p['created'] ?? 0)), 'updated' => time(), 'revision' => max(1, (int)($p['revision'] ?? 1))];
    }
    $slugs = array_column($pages, 'slug');
    if (count($slugs) !== count(array_unique($slugs))) throw new UnexpectedValueException(nm_t('固定ページのURL名が重複しています'));
    $pins = $mark['pins'] ?? [];
    if (!is_array($pins) || !array_is_list($pins) || count($pins) > NL_PINS_MAX) throw new UnexpectedValueException(nm_t('ピン留めの設定が壊れています'));
    foreach ($pins as $pid) if (!is_string($pid) || !nl_valid_post($pid)) throw new UnexpectedValueException(nm_t('ピン留めの設定が壊れています'));
    return ['settings' => $settings, 'tax' => $tax, 'tag_order' => $tagOrder, 'sidebar' => $sidebar, 'topmenu' => $topmenu, 'footmenu' => $footmenu, 'pages' => $pages, 'likes' => $likes, 'media' => $media, 'posts' => $posts, 'pins' => array_values(array_unique($pins)),
        // Backups made before the additional CSS existed have none: the CSS here is then kept as it is.
        'custom_css' => nl_css_restore_plan($mark), 'comments' => $comments, 'comment_icons' => $icons, 'outfits' => nl_outfit_restore_plan($outfitEntries, $mark)];
}
/** Convert one image of a backup into $stage/media/<id> and return its record. */
function nl_restore_image(ZipArchive $zip, string $stage, string $id, array $files): array
{
    $m = nl_restore_json($zip, $files['media.json']);
    if (($m['id'] ?? '') !== $id || !is_string($m['f'] ?? null) || !preg_match(NL_MEDIA_FILE_PATTERN, $m['f']) || !isset($files[$m['f']])) throw new UnexpectedValueException(nm_t('画像の設定が壊れています'));
    if (isset(NL_AV_TYPES[pathinfo($m['f'], PATHINFO_EXTENSION)])) return nl_restore_av($zip, $stage, $id, $files, $m);
    $bytes = nm_zip_read($zip, $files[$m['f']], NM_RESTORE_MAX_ENTRY);
    if ($bytes === null) throw new UnexpectedValueException(nm_t('画像を読めませんでした'));
    $dir = $stage . '/media/' . $id;
    if (is_dir($dir)) nm_rmdir_recursive($dir);
    // An SVG from a backup is checked again like an upload; other pictures are redrawn.
    if (str_ends_with($m['f'], '.svg')) $image = nl_svg_store($bytes, $dir);
    else {
        $input = $stage . '/image.tmp'; file_put_contents($input, $bytes);
        $image = nm_import_image($input, $dir, 1, 90, NM_RESTORE_MAX_ENTRY, true, true);
        @unlink($input);
    }
    if (is_string($image)) throw new UnexpectedValueException($image);
    return array_merge($image, ['id' => $id, 'alt' => nl_restore_string($m, 'alt', 1500), 'rating' => nl_restore_rating($m), 'created' => max(0, (int)($m['created'] ?? 0)), 'updated' => time(), 'revision' => max(1, (int)($m['revision'] ?? 1))]);
}
/** A video or audio file from a backup: copied as it is after its first bytes are checked; its cover is redrawn like a picture. */
function nl_restore_av(ZipArchive $zip, string $stage, string $id, array $files, array $m): array
{
    $ext = pathinfo($m['f'], PATHINFO_EXTENSION);
    $kind = NL_AV_TYPES[$ext][0];
    $dir = $stage . '/media/' . $id;
    if (is_dir($dir)) nm_rmdir_recursive($dir);
    nm_ensure_dir($dir);
    $in = $zip->getStream($zip->getNameIndex($files[$m['f']]));
    $out = fopen($dir . '/' . $m['f'], 'wb');
    if (!$in || !$out) throw new UnexpectedValueException(nm_t('画像を読めませんでした'));
    try {
        $copied = stream_copy_to_stream($in, $out, NL_AV_MAX_MB * 1048576 + 1);
        if ($copied === false || $copied > NL_AV_MAX_MB * 1048576) throw new UnexpectedValueException(nm_t('バックアップが大きすぎます'));
    } finally { fclose($in); fclose($out); }
    if (nl_av_detect($dir . '/' . $m['f'], $kind === 'audio') !== $ext) throw new UnexpectedValueException(nm_t('画像の設定が壊れています'));
    $cover = ['f' => '', 'w' => 0, 'h' => 0];
    $name = (string)($m['cover'] ?? '');
    if ($name !== '' && preg_match(NL_IMAGE_FILE_PATTERN, $name) && isset($files[$name])) {
        $bytes = nm_zip_read($zip, $files[$name], NM_RESTORE_MAX_ENTRY);
        if ($bytes !== null) {
            $input = $stage . '/cover.tmp'; file_put_contents($input, $bytes);
            $image = nm_import_image($input, $dir, 1, 90, NM_RESTORE_MAX_ENTRY, true, true, 2048);
            @unlink($input);
            if (is_array($image)) $cover = $image;
        }
    }
    $peaks = [];
    foreach (array_slice(is_array($m['peaks'] ?? null) ? $m['peaks'] : [], 0, NL_AV_PEAKS) as $v) $peaks[] = max(0, min(100, (int)$v));
    $num = static fn(string $k, int $max) => max(0, min($max, (int)($m[$k] ?? 0)));
    $duration = round(max(0.0, min(86400.0, (float)($m['duration'] ?? 0))), 2);
    return ['id' => $id, 'kind' => $kind, 'f' => $m['f'], 'size' => (int)filesize($dir . '/' . $m['f']), 'duration' => $duration,
        'w' => $cover['f'] !== '' ? (int)$cover['w'] : $num('vw', 16384), 'h' => $cover['f'] !== '' ? (int)$cover['h'] : $num('vh', 16384), 'vw' => $num('vw', 16384), 'vh' => $num('vh', 16384),
        'cover' => $cover['f'], 'cw' => (int)$cover['w'], 'ch' => (int)$cover['h'], 'peaks' => $peaks, 'loop' => $kind === 'audio' ? nl_av_loop($m['loop'] ?? null, $duration) : null, 'play' => $kind === 'video' ? nl_av_play($m['play'] ?? null) : null,
        'alt' => nl_restore_string($m, 'alt', 1500), 'rating' => nl_restore_rating($m), 'created' => max(0, (int)($m['created'] ?? 0)), 'updated' => time(), 'revision' => max(1, (int)($m['revision'] ?? 1))];
}
/** Swap the converted images, posts and settings in, all or nothing. */
function nl_restore_apply(string $stage, array $plan, array $media, bool $overwrite): array
{
    ['settings' => $settings, 'tax' => $tax, 'tag_order' => $tagOrder, 'sidebar' => $sidebar, 'likes' => $likes, 'posts' => $posts] = $plan;
    // Plans saved by an older version (a restore in progress during an update) have no pages or top menu.
    $pages = $plan['pages'] ?? []; $topmenu = $plan['topmenu'] ?? null; $footmenu = $plan['footmenu'] ?? null; $pins = $plan['pins'] ?? []; $customCss = $plan['custom_css'] ?? null; $outfits = $plan['outfits'] ?? null; $comments = $plan['comments'] ?? []; $commentIcons = $plan['comment_icons'] ?? [];
    // The favicon's files are not in the backup: the icons in use stay.
    $settings['favicon'] = nl_settings()['favicon'];
    return nm_with_lock('personal-log', static function () use ($stage, $media, $posts, $pages, $topmenu, $footmenu, $settings, $tax, $tagOrder, $sidebar, $likes, $overwrite, $pins, $customCss, $comments, $commentIcons, $outfits) {
        // Validate all references before replacing any live file.
        if ($settings['icon'] !== '' && !isset($media[$settings['icon']]) && !nl_load_media($settings['icon'])) throw new UnexpectedValueException(nm_t('アイコンの画像がバックアップにありません'));
        if ($settings['og_image'] !== '' && !isset($media[$settings['og_image']]) && !nl_load_media($settings['og_image'])) throw new UnexpectedValueException(nm_t('紹介画像がバックアップにありません'));
        if ($settings['logo'] !== '' && !isset($media[$settings['logo']]) && !nl_load_media($settings['logo'])) throw new UnexpectedValueException(nm_t('タイトルロゴの画像がバックアップにありません'));
        foreach (nl_hero_media_ids($settings) as $id) if (!isset($media[$id]) && !nl_load_media($id)) throw new UnexpectedValueException(nm_t('ヘッダー画像の画像がバックアップにありません'));
        foreach (nl_slots_media_ids($settings) as $id) if (!isset($media[$id]) && !nl_load_media($id)) throw new UnexpectedValueException(nm_t('差し込み口の部品の画像がバックアップにありません'));
        $taxonomy = nl_taxonomy();
        $taxonomy['categories'] = $overwrite ? $tax + $taxonomy['categories'] : $taxonomy['categories'] + $tax;
        $taxonomy['hashtag_order'] = $overwrite ? $tagOrder : array_values(array_unique(array_merge($taxonomy['hashtag_order'], $tagOrder)));
        foreach ($posts as $p) foreach ($p['categories'] as $id) if (!isset($taxonomy['categories'][$id])) throw new UnexpectedValueException(nm_t('投稿のカテゴリがバックアップにありません'));
        foreach ($posts as $p) foreach ($p['media'] as $id) if (!isset($media[$id]) && !nl_load_media($id)) throw new UnexpectedValueException(nm_t('投稿に必要な画像がバックアップにありません'));
        nl_outfit_restore_check($outfits, $overwrite);
        $changes = []; $result = ['media' => 0, 'posts' => 0];
        try {
            $dest = nl_root() . '/taxonomy.php';
            $changes[] = ['file', $dest, is_file($dest) ? file_get_contents($dest) : null];
            $taxonomy['revision']++; $taxonomy['updated'] = time();
            nl_write_record($dest, $taxonomy);
            foreach ($media as $id => $m) {
                $id = (string)$id;
                $old = nl_load_media($id);
                if ($old && !$overwrite) continue;
                if ($old) $m['revision'] = max($m['revision'], $old['revision'] + 1);
                $new = $stage . '/media/' . $id;
                nl_write_record($new . '/media.php', $m);
                nm_touch_content();
                $dest = nl_media_dir($id); nm_ensure_dir(dirname($dest));
                $backup = $stage . '/old-media-' . $id;
                if (is_dir($dest) && !rename($dest, $backup)) throw new RuntimeException('swap failed');
                $changes[] = ['dir', $dest, is_dir($backup) ? $backup : null];
                if (!rename($new, $dest)) throw new RuntimeException('swap failed');
                $result['media']++;
            }
            foreach ($posts as $id => $p) {
                $old = nl_load_post((string)$id);
                if ($old && !$overwrite) continue;
                if ($old) $p['revision'] = max($p['revision'], $old['revision'] + 1);
                $dest = nl_post_file((string)$id);
                $changes[] = ['file', $dest, is_file($dest) ? file_get_contents($dest) : null];
                nl_write_record($dest, $p); $result['posts']++;
            }
            if ($overwrite || !is_file(nl_root() . '/settings.php')) {
                $dest = nl_root() . '/settings.php';
                $changes[] = ['file', $dest, is_file($dest) ? file_get_contents($dest) : null];
                nl_write_record($dest, $settings);
            }
            $taken = [];
            foreach (nl_pages() as $p) if (!isset($pages[$p['id']]) || !$overwrite) $taken[$p['slug']] = $p['id'];
            foreach ($pages as $id => $p) {
                $old = nl_load_page((string)$id);
                if ($old && !$overwrite) continue;
                if ($old) $p['revision'] = max($p['revision'], $old['revision'] + 1);
                // Another page already has this URL name: keep both, the restored one with a number.
                for ($n = 2, $slug = $p['slug']; isset($taken[$slug]) && $taken[$slug] !== $id; $n++) $slug = substr($p['slug'], 0, 36) . '-' . $n;
                $p['slug'] = $slug; $taken[$slug] = $id;
                $dest = nl_page_file((string)$id);
                $changes[] = ['file', $dest, is_file($dest) ? file_get_contents($dest) : null];
                nl_write_record($dest, $p);
            }
            foreach (['top' => $topmenu, 'foot' => $footmenu] as $kind => $menu) {
                $dest = nl_root() . '/' . NL_MENUS[$kind]['file'] . '.php';
                if ($menu === null || (!$overwrite && is_file($dest))) continue;
                $changes[] = ['file', $dest, is_file($dest) ? file_get_contents($dest) : null];
                nl_write_record($dest, ['revision' => nl_menu_settings($kind)['revision'] + 1, 'updated' => time(), 'items' => $menu]);
            }
            if ($sidebar !== null && ($overwrite || !is_file(nl_root() . '/sidebar.php'))) {
                $dest = nl_root() . '/sidebar.php';
                $changes[] = ['file', $dest, is_file($dest) ? file_get_contents($dest) : null];
                $oldSidebar = nl_sidebar_settings();
                nl_write_record($dest, ['revision' => $oldSidebar['revision'] + 1, 'updated' => time(), 'items' => $sidebar]);
            }
            if ($likes) {
                $dest = nl_likes_file();
                $changes[] = ['file', $dest, is_file($dest) ? file_get_contents($dest) : null];
                nm_with_lock('log-likes', static function () use ($likes, $overwrite) {
                    $counts = nl_likes_read();
                    foreach ($likes as $id => $n) if ($overwrite || !isset($counts[(string)$id])) $counts[(string)$id] = $n;
                    nl_likes_write($counts);
                });
            }
            if ($pins) {
                // Overwriting takes the backup's order; otherwise its pins join after the ones here.
                $dest = nl_pins_file();
                $changes[] = ['file', $dest, is_file($dest) ? file_get_contents($dest) : null];
                $list = array_values(array_unique($overwrite ? $pins : array_merge(nl_pins(), $pins)));
                nl_pins_write(array_slice(array_values(array_filter($list, static fn($id) => nl_load_post($id) !== null)), 0, NL_PINS_MAX));
            }
            if ($comments || $commentIcons) {
                // Comments: overwriting takes the backup's list of a post or page; otherwise the ones not here yet join in time order.
                foreach ($comments as $id => $items) {
                    $dest = nl_comments_file((string)$id);
                    $changes[] = ['file', $dest, is_file($dest) ? file_get_contents($dest) : null];
                    if (!$overwrite) {
                        $have = nl_comments_read((string)$id); $ids = array_flip(array_column($have, 'id'));
                        foreach ($items as $c) if (!isset($ids[$c['id']])) $have[] = $c;
                        usort($have, static fn($a, $b) => $a['t'] <=> $b['t']);
                        $items = array_slice($have, -NL_COMMENT_ITEM_MAX);
                    }
                    nl_comments_write((string)$id, $items);
                }
                if ($commentIcons) {
                    $dest = nl_comment_icons_file();
                    $changes[] = ['file', $dest, is_file($dest) ? file_get_contents($dest) : null];
                    $record = nl_read_record($dest) ?? ['icons' => []];
                    nm_ensure_dir(nl_comment_icons_dir());
                    foreach ($commentIcons as $key => $icon) {
                        if (isset($record['icons'][$key]) && !$overwrite) continue;
                        if (!isset($record['icons'][$key]) && count($record['icons']) >= NL_COMMENT_ICON_UPLOADS) break;
                        $file = nl_comment_icons_dir() . '/' . $key . '.' . $icon['type'];
                        $changes[] = ['file', $file, is_file($file) ? file_get_contents($file) : null];
                        nm_write_atomic($file, $icon['bytes']);
                        $record['icons'][$key] = ['name' => $icon['name'], 'added' => $record['icons'][$key]['added'] ?? time(), 'type' => $icon['type']];
                    }
                    nl_write_record($dest, $record);
                }
                $dest = nl_comments_index_file();
                $changes[] = ['file', $dest, is_file($dest) ? file_get_contents($dest) : null];
                nl_comments_index_rebuild();
            }
            $cssBefore = nl_css_restore_apply($customCss, $overwrite);
            if ($cssBefore !== false) $changes[] = ['file', nl_css_dir() . '/state.php', $cssBefore];
            // Outfits: checked and drawn again when the plan was made, waiting in the stage; put in place here, undone with the rest.
            nl_outfit_restore_apply($stage, $outfits, $overwrite, $changes);
            $dest = nl_root() . '/index.php';
            $changes[] = ['file', $dest, is_file($dest) ? file_get_contents($dest) : null];
            nl_rebuild_index();
            return $result;
        } catch (Throwable $e) {
            foreach (array_reverse($changes) as [$kind, $dest, $old]) {
                if ($kind === 'dir') { if (is_dir($dest)) nm_rmdir_recursive($dest); if ($old !== null) rename($old, $dest); if (function_exists('opcache_invalidate') && is_file($dest . '/meta.php')) @opcache_invalidate($dest . '/meta.php', true); }
                elseif ($old !== null) { nm_write_atomic($dest, $old); if (function_exists('opcache_invalidate')) @opcache_invalidate($dest, true); }
                else @unlink($dest);
            }
            throw $e;
        }
    });
}
function nl_backup_restore(string $file, bool $overwrite): array
{
    if (!nm_zip_available()) throw new UnexpectedValueException(nm_t('ZipArchiveがありません'));
    $zip = new ZipArchive();
    if ($zip->open($file, ZipArchive::RDONLY) !== true) throw new UnexpectedValueException(nm_t('ZIPを開けませんでした'));
    $stage = NM_DATA . '/tmp/log-restore-' . bin2hex(random_bytes(8));
    nm_ensure_dir($stage);
    try {
        $plan = nl_restore_plan($zip);
        $media = [];
        foreach ($plan['media'] as $id => $files) $media[(string)$id] = nl_restore_image($zip, $stage, (string)$id, $files);
        foreach ($plan['outfits']['entries'] ?? [] as $slug => $entry) nl_outfit_restore_stage($zip, $stage, (string)$slug, $entry);
        return nl_restore_apply($stage, $plan, $media, $overwrite);
    } finally { $zip->close(); if (is_dir($stage)) nm_rmdir_recursive($stage); }
}
/*
 * Restore in steps, for the admin's progress screen. One request converting every image can
 * outlast the host's time limit (a 503 from the proxy), so the browser uploads the ZIP once,
 * asks for a few seconds of image work at a time, then asks for the swap.
 * The job lives in data/tmp/log-restore-job-<token>/ and belongs to the session that started it.
 */
const NL_RESTORE_STEP_SECONDS = 4;
function nl_restore_job_dir(string $token): string
{
    if (!preg_match('/\A[a-f0-9]{16}\z/', $token) || !hash_equals((string)($_SESSION['nl_restore'] ?? ''), $token) || !is_file(NM_DATA . '/tmp/log-restore-job-' . $token . '/job.php')) throw new UnexpectedValueException(nm_t('復元の受付が切れました。もう一度ZIPを選んでください'));
    return NM_DATA . '/tmp/log-restore-job-' . $token;
}
function nl_restore_job_write(string $dir, array $job): void
{
    // Not nm_write_atomic: a job's progress is not site content and must not mark caches stale.
    $file = $dir . '/job.php';
    if (file_put_contents($file . '.tmp', "<?php\nif (!defined('NAGIMANGA')) { http_response_code(404); exit; }\nreturn " . var_export($job, true) . ";\n", LOCK_EX) === false || !rename($file . '.tmp', $file)) throw new RuntimeException('write failed');
    if (function_exists('opcache_invalidate')) @opcache_invalidate($file, true);
}
/** Receive the ZIP and check everything but the images. */
function nl_restore_begin(array $file, bool $overwrite): array
{
    if (!nm_zip_available()) throw new UnexpectedValueException(nm_t('ZipArchiveがありません'));
    if (($file['error'] ?? -1) !== UPLOAD_ERR_OK || !is_uploaded_file((string)($file['tmp_name'] ?? ''))) throw new UnexpectedValueException(nm_t('バックアップを受け取れませんでした'));
    // Jobs left by a closed tab.
    foreach (glob(NM_DATA . '/tmp/log-restore-job-*', GLOB_ONLYDIR) ?: [] as $old) if (filemtime($old) < time() - 86400) nm_rmdir_recursive($old);
    $token = bin2hex(random_bytes(8));
    $dir = NM_DATA . '/tmp/log-restore-job-' . $token;
    nm_ensure_dir($dir);
    try {
        if (!move_uploaded_file($file['tmp_name'], $dir . '/backup.zip')) throw new RuntimeException('move failed');
        $zip = new ZipArchive();
        if ($zip->open($dir . '/backup.zip', ZipArchive::RDONLY) !== true) throw new UnexpectedValueException(nm_t('ZIPを開けませんでした'));
        try { $plan = nl_restore_plan($zip); } finally { $zip->close(); }
        nl_restore_job_write($dir, ['plan' => $plan, 'overwrite' => $overwrite, 'ids' => array_map('strval', array_keys($plan['media'])), 'media' => [], 'outfits' => array_map('strval', array_keys($plan['outfits']['entries'] ?? [])), 'staged' => []]);
    } catch (Throwable $e) { nm_rmdir_recursive($dir); throw $e; }
    $_SESSION['nl_restore'] = $token;
    return ['token' => $token, 'done' => 0, 'total' => count($plan['media']) + count($plan['outfits']['entries'] ?? []), 'posts' => count($plan['posts'])];
}
/** Convert images for a few seconds, at least one. */
function nl_restore_step(string $token): array
{
    $dir = nl_restore_job_dir($token);
    return nm_with_lock('log-restore', static function () use ($dir) {
        $job = nl_read_record($dir . '/job.php');
        if (!$job) throw new UnexpectedValueException(nm_t('復元の受付が切れました。もう一度ZIPを選んでください'));
        $total = count($job['ids']);
        $outfits = $job['outfits'] ?? [];
        $zip = new ZipArchive();
        if ($zip->open($dir . '/backup.zip', ZipArchive::RDONLY) !== true) throw new UnexpectedValueException(nm_t('ZIPを開けませんでした'));
        try {
            $start = microtime(true);
            while (count($job['media']) < $total) {
                $id = $job['ids'][count($job['media'])];
                $job['media'][$id] = nl_restore_image($zip, $dir, $id, $job['plan']['media'][$id]);
                if (microtime(true) - $start >= NL_RESTORE_STEP_SECONDS) break;
            }
            // Then the outfits: each checked and its pictures drawn again, like an uploaded ZIP (lib/log-outfit.php).
            while (count($job['media']) >= $total && count($job['staged'] ?? []) < count($outfits) && microtime(true) - $start < NL_RESTORE_STEP_SECONDS) {
                $slug = $outfits[count($job['staged'] ?? [])];
                nl_outfit_restore_stage($zip, $dir, $slug, $job['plan']['outfits']['entries'][$slug]);
                $job['staged'][] = $slug;
            }
        } catch (Throwable $e) { $zip->close(); nm_rmdir_recursive($dir); throw $e; }
        $zip->close();
        nl_restore_job_write($dir, $job);
        return ['done' => count($job['media']) + count($job['staged'] ?? []), 'total' => $total + count($outfits)];
    });
}
/** Swap everything in once the images are ready. */
function nl_restore_finish(string $token): array
{
    $dir = nl_restore_job_dir($token);
    try {
        return nm_with_lock('log-restore', static function () use ($dir) {
            // The job folder goes inside the lock: a second "finish" waiting on it finds no job and does nothing twice.
            try {
                $job = nl_read_record($dir . '/job.php');
                if (!$job || count($job['media']) < count($job['ids']) || count($job['staged'] ?? []) < count($job['outfits'] ?? [])) throw new UnexpectedValueException(nm_t('画像の復元が終わっていません'));
                return nl_restore_apply($dir, $job['plan'], $job['media'], $job['overwrite']);
            } finally { if (is_dir($dir)) nm_rmdir_recursive($dir); }
        });
    } finally { unset($_SESSION['nl_restore']); }
}
function nl_restore_cancel(string $token): void
{
    try { $dir = nl_restore_job_dir($token); } catch (UnexpectedValueException) { return; }
    nm_with_lock('log-restore', static fn() => nm_rmdir_recursive($dir));
    unset($_SESSION['nl_restore']);
}
