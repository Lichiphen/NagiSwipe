<?php
/*
 * Fixed pages (privacy policy, terms, about…) written in Markdown. MIT License (c) 2026 Lichiphen.
 * Each page is one guarded PHP record in data/log/pages/; the public URL is ./<URL name> (./?pg=<URL name> without clean URLs).
 * Markdown is turned into HTML here from escaped text only: raw HTML in the source is shown as text.
 */
declare(strict_types=1);
if (!defined('NAGIMANGA')) { http_response_code(404); exit; }

const NL_PAGE_LAYOUTS = ['sidebar' => 'サイドバー付き（通常）', 'wide' => '幅広1カラム', 'narrow' => '幅狭1カラム'];
const NL_PAGE_MAX = 200;
const NL_PAGE_BODY_MAX = 200000;
const NL_PAGE_TITLE_MAX = 100;
const NL_PAGE_ID_PATTERN = '/\Apg[a-f0-9]{12}\z/';
/** The URL name: lowercase letters, digits and hyphens (privacy, terms, about-me). */
const NL_PAGE_SLUG_PATTERN = '/\A[a-z0-9](?:[a-z0-9-]{0,38}[a-z0-9])?\z/';

function nl_page_file(string $id): string
{
    if (!preg_match(NL_PAGE_ID_PATTERN, $id)) throw new InvalidArgumentException('bad page');
    return nl_root() . '/pages/' . $id . '.php';
}
function nl_load_page(string $id): ?array
{
    if (!preg_match(NL_PAGE_ID_PATTERN, $id)) return null;
    $p = nl_read_record(nl_page_file($id));
    return $p && ($p['id'] ?? '') === $id && is_string($p['slug'] ?? null) ? $p : null;
}
/** Every page (or only the published ones), newest change first. */
function nl_pages(bool $public = false): array
{
    $all = nl_memo('pages', static function (): array {
        $out = [];
        foreach (glob(nl_root() . '/pages/pg*.php') ?: [] as $file) if ($p = nl_load_page(basename($file, '.php'))) $out[] = $p;
        usort($out, static fn($a, $b) => [$b['updated'], $b['id']] <=> [$a['updated'], $a['id']]);
        return $out;
    });
    return $public ? array_values(array_filter($all, static fn($p) => $p['status'] === 'published')) : $all;
}
function nl_find_page(string $slug): ?array
{
    foreach (nl_pages() as $p) if ($p['slug'] === $slug) return $p;
    return null;
}
function nl_fixed_url(array $p): string { return './' . nl_page_path($p); }
/** LOG pictures and media a page shows (written as ./?media=<id>… or [Image:<id>] in its Markdown). */
function nl_page_media_refs(string $body): array
{
    preg_match_all('/(?:[?&]media=|\[Image:)([a-f0-9]{16})/', $body, $m);
    return array_values(array_unique($m[1]));
}
function nl_pages_media_ids(bool $public = false): array
{
    $ids = [];
    foreach (nl_pages($public) as $p) {
        foreach ($p['media'] ?? [] as $id) $ids[$id] = true;
        if (($p['og_image'] ?? '') !== '') $ids[$p['og_image']] = true;
        if (!$public && is_array($p['draft'] ?? null)) {
            foreach (nl_page_media_refs((string)($p['draft']['body'] ?? '')) as $id) $ids[$id] = true;
            if (($p['draft']['og_image'] ?? '') !== '') $ids[$p['draft']['og_image']] = true;
        }
    }
    return array_keys($ids);
}
/** Checked page fields from the editor (nothing written). */
function nl_page_input(array $in): array
{
    $title = trim((string)($in['title'] ?? ''));
    $slug = strtolower(trim((string)($in['slug'] ?? '')));
    $body = str_replace(["\r\n", "\r"], "\n", (string)($in['body'] ?? ''));
    $layout = (string)($in['layout'] ?? '');
    $status = (string)($in['status'] ?? '');
    $og = (string)($in['og_image'] ?? '');
    if ($title === '' || mb_strlen($title) > NL_PAGE_TITLE_MAX || preg_match('/[\x00-\x1F\x7F]/', $title)) throw new UnexpectedValueException(nm_t('タイトルを{n}文字以内の1行で入力してください', ['n' => NL_PAGE_TITLE_MAX]));
    if ($slug === '') $slug = 'page-' . bin2hex(random_bytes(3));
    if (!preg_match(NL_PAGE_SLUG_PATTERN, $slug)) throw new UnexpectedValueException(nm_t('URL名は半角の英小文字・数字・ハイフンで、40文字以内にしてください（例：privacy）'));
    if (strlen($body) > NL_PAGE_BODY_MAX || !mb_check_encoding($body, 'UTF-8')) throw new UnexpectedValueException(nm_t('本文は200KB以内にしてください'));
    if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $body)) throw new UnexpectedValueException(nm_t('本文に使えない文字があります'));
    if (!isset(NL_PAGE_LAYOUTS[$layout])) throw new UnexpectedValueException(nm_t('ページの幅を選んでください'));
    if (!in_array($status, ['published', 'draft'], true)) throw new UnexpectedValueException(nm_t('公開か下書きを選んでください'));
    // The share image chosen for this page (a LOG picture), or '' for the first picture of the body (nl_page_og_image).
    if ($og !== '' && !nl_valid_media($og)) throw new UnexpectedValueException(nm_t('OGP画像を選び直してください'));
    return ['title' => $title, 'slug' => $slug, 'body' => $body, 'layout' => $layout, 'status' => $status, 'og_image' => $og];
}
/** Save under the LOG lock; the revision stops two tabs overwriting each other. $lock: [switch, typed password], or null to keep the lock. */
function nl_page_save(string $id, int $revision, array $fields, ?array $lock = null, ?bool $comments = null): array
{
    return nm_with_lock('personal-log', static function () use ($id, $revision, $fields, $lock, $comments) {
        $old = $id !== '' ? nl_load_page($id) : null;
        if ($id !== '' && !$old) throw new UnexpectedValueException(nm_t('固定ページが見つかりません。一覧を開き直してください'));
        if ($old && $old['revision'] !== $revision) throw new UnexpectedValueException(nm_t('別の画面で更新されています。本文をコピーしてから開き直してください'));
        if (!$old && count(nl_pages()) >= NL_PAGE_MAX) throw new UnexpectedValueException(nm_t('固定ページは{n}件までです', ['n' => NL_PAGE_MAX]));
        foreach (nl_pages() as $p) if ($p['slug'] === $fields['slug'] && $p['id'] !== $id) throw new UnexpectedValueException(nm_t('URL名「{slug}」はほかの固定ページで使っています', ['slug' => $fields['slug']]));
        $now = time();
        // A new URL name may not be a folder of the LOG or look like a post (older pages keep theirs).
        if ($fields['slug'] === nl_blog_slug()) throw new UnexpectedValueException(nm_t('URL名「{slug}」はブログ（投稿の一覧）のURLで使っています', ['slug' => $fields['slug']]));
        if ((!$old || $old['slug'] !== $fields['slug']) && !nl_slug_free($fields['slug'])) throw new UnexpectedValueException(nm_t('URL名「{slug}」はLOGのフォルダー名や記事の番号と重なるため使えません', ['slug' => $fields['slug']]));
        // Saving a published page as a draft keeps the live version untouched and stores the edit in $page['draft'].
        if ($old && $old['status'] === 'published' && $fields['status'] === 'draft') {
            $page = $old;
            $page['draft'] = [
                'title' => $fields['title'],
                'slug' => $fields['slug'],
                'body' => $fields['body'],
                'layout' => $fields['layout'],
                'og_image' => $fields['og_image'],
                'updated' => $now,
            ];
            $page['revision'] = ($old['revision'] ?? 0) + 1;
            nl_write_record(nl_page_file($page['id']), $page);
            nm_log('log_page_draft_saved', $page['id']);
            return $page;
        }
        $page = $fields + ['id' => $old['id'] ?? 'pg' . bin2hex(random_bytes(6)), 'media' => nl_page_media_refs($fields['body']), 'created' => $old['created'] ?? $now, 'updated' => $now, 'revision' => ($old['revision'] ?? 0) + 1, 'comments' => $comments ?? nl_comments_default($old)];
        $locked = $lock !== null ? nl_lock_input($lock[0], $lock[1], $old) : ($old['lock'] ?? null);
        if ($locked !== null) $page['lock'] = $locked;
        nl_write_record(nl_page_file($page['id']), $page);
        nm_log('log_page_saved', $page['id']);
        return $page;
    });
}
/** Discard the unpublished draft of a published page so editing starts from the live version again. */
function nl_page_discard_draft(string $id, int $revision): array
{
    return nm_with_lock('personal-log', static function () use ($id, $revision) {
        $p = nl_load_page($id);
        if (!$p) throw new UnexpectedValueException(nm_t('固定ページが見つかりません'));
        if ($p['revision'] !== $revision) throw new UnexpectedValueException(nm_t('別の画面で更新されています。開き直してください'));
        unset($p['draft']);
        $p['revision'] = ($p['revision'] ?? 0) + 1;
        nl_write_record(nl_page_file($id), $p);
        nm_log('log_page_draft_discarded', $id);
        return $p;
    });
}
/** Take a published fixed page offline (status becomes draft; any separate draft copy is kept as the draft body). */
function nl_page_unpublish(string $id, int $revision): array
{
    return nm_with_lock('personal-log', static function () use ($id, $revision) {
        $p = nl_load_page($id);
        if (!$p) throw new UnexpectedValueException(nm_t('固定ページが見つかりません'));
        if ($p['revision'] !== $revision) throw new UnexpectedValueException(nm_t('別の画面で更新されています。開き直してください'));
        if (is_array($p['draft'] ?? null)) {
            $d = $p['draft'];
            $p['title'] = (string)($d['title'] ?? $p['title']);
            $p['slug'] = (string)($d['slug'] ?? $p['slug']);
            $p['body'] = (string)($d['body'] ?? $p['body']);
            $p['layout'] = (string)($d['layout'] ?? $p['layout']);
            $p['og_image'] = (string)($d['og_image'] ?? $p['og_image'] ?? '');
            $p['media'] = nl_page_media_refs($p['body']);
            unset($p['draft']);
        }
        $p['status'] = 'draft';
        $p['updated'] = time();
        $p['revision'] = ($p['revision'] ?? 0) + 1;
        nl_write_record(nl_page_file($id), $p);
        nm_touch_content();
        nm_log('log_page_unpublished', $id);
        return $p;
    });
}
function nl_page_delete(string $id, int $revision): void
{
    nm_with_lock('personal-log', static function () use ($id, $revision) {
        $p = nl_load_page($id);
        if (!$p) throw new UnexpectedValueException(nm_t('固定ページが見つかりません'));
        if ($p['revision'] !== $revision) throw new UnexpectedValueException(nm_t('別の画面で更新されています。開き直してください'));
        if (!@unlink(nl_page_file($id))) throw new RuntimeException('delete failed');
        if (function_exists('opcache_invalidate')) @opcache_invalidate(nl_page_file($id), true);
        try { nl_comments_forget([$id]); } catch (Throwable) {}
        nl_og_forget([$id]);
        nm_touch_content();
        nm_log('log_page_deleted', $id);
    });
}

/* ---- Markdown ------------------------------------------------------------------------------- */

/**
 * The supported subset: headings (# and ## are 見出し2, ### 見出し3, #### and smaller 見出し4), paragraphs with
 * line breaks kept, **bold**, *italic*, ~~strike~~, `code`, code blocks (```), > quotes, lists (-, 1.) with
 * nesting, tables, --- rules, [links](URL), ![pictures](URL), bare URLs and ruby (|漢字《かんじ》, nl_ruby()).
 * HTML is shown as text.
 * Posts ($post) use the same marks, with their own differences: every line break is kept as is (no paragraphs),
 * a heading needs ## or more (# starts a hashtag), and #hashtags become links.
 */
function nl_markdown(string $md, bool $admin = false, bool $post = false, ?array &$ids = null): string
{
    $ids ??= [];
    return nl_md_blocks(explode("\n", str_replace(["\r\n", "\r"], "\n", $md)), $admin, 0, $ids, $post);
}
const NL_MD_ITEM = '/\A( *)([-*+]|[0-9]{1,9}[.)])(?: +(.*))?\z/u';
function nl_md_blocks(array $lines, bool $admin, int $depth, array &$ids, bool $post = false): string
{
    $out = ''; $para = []; $mediaRun = []; $n = count($lines);
    $dark = !$post && str_starts_with(nl_public_theme(), 'dark');
    // A post keeps its blank lines as line breaks; next to a heading, list or other block they would only add space.
    $after = false;
    $flushMedia = static function () use (&$mediaRun, &$out, $admin): void {
        if (!$mediaRun) return;
        $single = count($mediaRun) === 1;
        $items = [];
        foreach ($mediaRun as $item) {
            if ($item['kind'] === 'local') {
                $m = $item['media'];
                $full = nl_media_url($m, false, $admin);
                $src = nl_media_url($m, !$single, $admin);
                $style = $single && (int)$m['w'] > 0 ? ' style="--log-img-w:' . (int)$m['w'] . 'px"' : '';
                $alt = $item['alt'] !== '' ? $item['alt'] : (string)$m['alt'];
                $items[] = '<figure class="log-figure' . ($single ? ' is-single' : '') . '"' . $style . '><a class="imagelink log-md-image" href="' . h($full) . '" data-ns-width="' . (int)$m['w'] . '" data-ns-height="' . (int)$m['h'] . '"><img src="' . h($src) . '" width="' . (int)$m['w'] . '" height="' . (int)$m['h'] . '" alt="' . h($alt) . '" loading="lazy"></a></figure>';
            } else {
                $items[] = '<figure class="log-figure' . ($single ? ' is-single' : '') . '"><img class="log-md-image" src="' . h($item['src']) . '" alt="' . h($item['alt']) . '" loading="lazy" referrerpolicy="no-referrer"></figure>';
            }
        }
        if (count($items) > 1) $out .= '<div class="log-gallery' . (in_array(count($items), [2, 4], true) ? ' is-two' : '') . '">' . implode('', $items) . '</div>';
        else $out .= implode('', $items);
        $mediaRun = [];
    };
    $flush = static function (bool $block = true) use (&$para, &$out, &$after, $admin, $post, $flushMedia): void {
        $flushMedia();
        if ($post) {
            if ($block) while ($para && trim(end($para)) === '') array_pop($para);
            if ($para) $out .= implode('<br>', array_map(static fn($l) => nl_md_inline(rtrim($l), $admin, true, true), $para));
            $after = $block;
        } elseif ($para) $out .= '<p>' . implode('<br>', array_map(static fn($l) => nl_md_inline(trim($l), $admin), $para)) . '</p>';
        $para = [];
    };
    for ($i = 0; $i < $n; $i++) {
        $line = str_replace("\t", '    ', $lines[$i]);
        if (trim($line) === '') {
            if (!$post) $flush();
            elseif (!$after) $para[] = '';
            continue;
        }
        $after = false;
        if (preg_match('/\A {0,3}(`{3,}|~{3,})[ \t]*([^\s`]*)/', $line, $fence)) {
            $flush(); $code = [];
            for ($i++; $i < $n && !preg_match('/\A {0,3}' . preg_quote($fence[1], '/') . '\s*\z/', $lines[$i]); $i++) $code[] = $lines[$i];
            // ```mermaid is drawn as a diagram by viewer/log-mermaid.js; the source stays as text until then (and without scripts).
            $out .= strtolower($fence[2]) === 'mermaid'
                ? '<div class="log-mermaid" data-mermaid><pre class="log-mermaid-source"><code>' . h(implode("\n", $code)) . '</code></pre></div>'
                : '<pre class="log-md-code"><code>' . h(implode("\n", $code)) . '</code></pre>';
            continue;
        }
        if (preg_match($post ? '/\A {0,3}(#{2,6})[ \t]+(.+?)(?:[ \t]+#+)?[ \t]*\z/u' : '/\A {0,3}(#{1,6})[ \t]+(.+?)(?:[ \t]+#+)?[ \t]*\z/u', $line, $m)) {
            $flush();
            $level = min(4, max(2, strlen($m[1])));
            $out .= '<h' . $level . ' id="' . h(nl_md_anchor($m[2], $ids)) . '"' . ($post ? ' class="log-heading-' . $level . '"' : '') . '>' . nl_md_inline($m[2], $admin, true, $post) . '</h' . $level . '>';
            continue;
        }
        if (preg_match('/\A {0,3}([-*_])(?:[ \t]*\1){2,}[ \t]*\z/', $line)) { $flush(); $out .= '<hr>'; continue; }
        if (preg_match('/\A {0,3}>/', $line)) {
            $flush(); $quote = [];
            for (; $i < $n && preg_match('/\A {0,3}> ?(.*)\z/u', $lines[$i], $q); $i++) $quote[] = $q[1];
            $i--;
            // GitHub's alerts: > [!NOTE] (TIP, IMPORTANT, WARNING, CAUTION) alone on the first line.
            if (preg_match('/\A\s*\[!(NOTE|TIP|IMPORTANT|WARNING|CAUTION)\]\s*\z/i', $quote[0], $alert)) {
                $rest = array_slice($quote, 1);
                $out .= nl_md_alert(strtolower($alert[1]), $depth < 8 ? nl_md_blocks($rest, $admin, $depth + 1, $ids, $post) : h(implode("\n", $rest)));
                continue;
            }
            $out .= '<blockquote>' . ($depth < 8 ? nl_md_blocks($quote, $admin, $depth + 1, $ids, $post) : h(implode("\n", $quote))) . '</blockquote>';
            continue;
        }
        if (str_contains($line, '|') && $i + 1 < $n && nl_md_table_rule($lines[$i + 1]) !== null) {
            $flush();
            [$html, $i] = nl_md_table($lines, $i, $admin, $post);
            $out .= $html;
            continue;
        }
        if (($frame = nl_frame_parse($line)) !== null) { $flush(); $out .= nl_frame_html($frame, $admin); continue; }
        if (!$post && ($mediaLine = nl_md_media_line($line, $admin)) !== null) {
            if ($para) { $out .= '<p>' . implode('<br>', array_map(static fn($l) => nl_md_inline(trim($l), $admin), $para)) . '</p>'; $para = []; }
            if ($mediaLine['kind'] === 'av') { $flushMedia(); $out .= nl_av_html($mediaLine['media'], $admin); }
            elseif ($mediaLine['kind'] === 'missing') { $flushMedia(); $out .= '<p><span class="note">' . nm_t('画像が見つかりません') . '</span></p>'; }
            elseif ($mediaLine['kind'] !== 'hidden') $mediaRun[] = $mediaLine;
            continue;
        }
        if (!$post && preg_match('/\A[ \t]*(https?:\/\/[^\s<>"\[\]]+)[ \t]*\z/i', $line, $um)) {
            $embed = nl_embed_html($um[1], $dark, $admin) ?? nl_card_html($um[1], $admin);
            if ($embed !== null) { $flush(); $out .= $embed; continue; }
        }
        if (preg_match(NL_MD_ITEM, $line, $item) && ($item[3] ?? '') !== '' || preg_match('/\A *[-*+]\z/', $line)) {
            $flush();
            [$html, $i] = nl_md_list($lines, $i, $admin, $depth, $ids, $post);
            $out .= $html;
            continue;
        }
        $flushMedia();
        $para[] = $line;
    }
    $flush(false);
    return $out;
}
/** A line that is solely a LOG media tag ([Image:<id>]) or Markdown image (![alt](url)), or null. */
function nl_md_media_line(string $line, bool $admin): ?array
{
    $trimmed = trim($line);
    if (preg_match('/\A\[Image:([a-f0-9]{16})\]\z/', $trimmed, $m)) {
        $media = nl_load_media($m[1]);
        if (!$media) return ['kind' => 'missing'];
        if (!$admin && !(defined('NL_OWNER') && NL_OWNER) && !nl_media_public($media['id'])) return ['kind' => 'hidden'];
        return nl_is_av($media) ? ['kind' => 'av', 'media' => $media] : ['kind' => 'local', 'media' => $media, 'alt' => ''];
    }
    if (preg_match('/\A!\[([^\]\n]*)\]\(\s*<?([^\s)>]+)>?(?:\s+"[^"]*")?\s*\)\z/u', $trimmed, $m)) {
        $alt = mb_substr($m[1], 0, 300);
        if ($media = nl_md_media($m[2])) {
            if (!$admin && !(defined('NL_OWNER') && NL_OWNER) && !nl_media_public($media['id'])) return ['kind' => 'hidden'];
            return nl_is_av($media) ? ['kind' => 'av', 'media' => $media] : ['kind' => 'local', 'media' => $media, 'alt' => $alt];
        }
        $src = nl_sidebar_url($m[2], true);
        return $src !== '' ? ['kind' => 'ext', 'src' => $src, 'alt' => $alt] : null;
    }
    return null;
}
/** GitHub's alert kinds: the Japanese title and the icon (the same drawings as the documentation site's boxes). */
const NL_MD_ALERTS = [
    'note' => ['補足', '<circle cx="12" cy="12" r="8.5"/><path d="M12 11v5.5M12 7.6v.1"/>'],
    'tip' => ['ヒント', '<path d="M9.2 18.2h5.6M10 21h4M12 3.5a6 6 0 0 0-3.6 10.8c.6.5.9 1.2.9 2V16h5.4v-.7c0-.8.3-1.5.9-2A6 6 0 0 0 12 3.5Z"/>'],
    'important' => ['重要', '<path d="M5 4.5h14v11H11l-4 4v-4H5Z"/><path d="M12 7.5v4M12 13.8v.1"/>'],
    'warning' => ['注意', '<path d="M10.3 4.2a2 2 0 0 1 3.4 0l7.6 13.1a2 2 0 0 1-1.7 3H4.4a2 2 0 0 1-1.7-3Z"/><path d="M12 9.5v4.2M12 16.9v.1"/>'],
    'caution' => ['警告', '<path d="M8.3 3.5h7.4l5.3 5.3v7.4l-5.3 5.3H8.3L3 16.2V8.8Z"/><path d="M12 8v4.6M12 15.8v.1"/>'],
];
/** The alert's first line (> [!NOTE]), which descriptions and search snippets leave out. */
const NL_MD_ALERT_MARK = '/^ {0,3}>?[ \t]*\[!(?:NOTE|TIP|IMPORTANT|WARNING|CAUTION)\][ \t]*$/mi';
/** An alert box with GitHub's class names (.markdown-alert.markdown-alert-note .markdown-alert-title), so CSS written for GitHub fits. */
function nl_md_alert(string $kind, string $body): string
{
    [$label, $icon] = NL_MD_ALERTS[$kind];
    // Other languages use GitHub's own titles (Note, Tip…): "警告" already means Warning elsewhere in the table.
    $title = nm_lang() === 'ja' ? $label : ucfirst($kind);
    return '<div class="markdown-alert markdown-alert-' . $kind . '" role="note"><p class="markdown-alert-title"><svg class="markdown-alert-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false">' . $icon . '</svg><span>' . h($title) . '</span></p>' . $body . '</div>';
}
/** Column alignments of a table's second row (|---|:--:|), or null when the row is not one. */
function nl_md_table_rule(string $line): ?array
{
    $cells = nl_md_cells($line);
    if (!$cells || !str_contains($line, '-')) return null;
    $align = [];
    foreach ($cells as $cell) {
        if (!preg_match('/\A(:?)-+(:?)\z/', $cell, $m)) return null;
        $align[] = $m[1] !== '' && $m[2] !== '' ? 'center' : ($m[2] !== '' ? 'right' : ($m[1] !== '' ? 'left' : ''));
    }
    return $align;
}
function nl_md_cells(string $line): array
{
    $line = trim($line);
    if (str_starts_with($line, '|')) $line = substr($line, 1);
    if (str_ends_with($line, '|') && !str_ends_with($line, '\\|')) $line = substr($line, 0, -1);
    return array_map(static fn($c) => trim(str_replace('\\|', '|', $c)), preg_split('/(?<!\\\\)\|/', $line) ?: []);
}
function nl_md_table(array $lines, int $i, bool $admin, bool $post = false): array
{
    $head = nl_md_cells($lines[$i]); $align = nl_md_table_rule($lines[$i + 1]) ?? [];
    $cols = count($head);
    $cell = static function (string $tag, string $text, int $c) use ($align, $admin, $post): string {
        $a = $align[$c] ?? '';
        return '<' . $tag . ($a !== '' ? ' class="is-' . $a . '"' : '') . '>' . nl_md_inline($text, $admin, true, $post) . '</' . $tag . '>';
    };
    $html = '<div class="log-md-table"><table><thead><tr>';
    foreach ($head as $c => $text) $html .= $cell('th', $text, $c);
    $html .= '</tr></thead><tbody>';
    for ($i += 2; $i < count($lines) && trim($lines[$i]) !== '' && str_contains($lines[$i], '|'); $i++) {
        $row = array_pad(array_slice(nl_md_cells($lines[$i]), 0, $cols), $cols, '');
        $html .= '<tr>';
        foreach ($row as $c => $text) $html .= $cell('td', $text, $c);
        $html .= '</tr>';
    }
    return [$html . '</tbody></table></div>', $i - 1];
}
/** One list (with the lists nested in its items); returns [html, index of its last line]. */
function nl_md_list(array $lines, int $i, bool $admin, int $depth, array &$ids, bool $post = false): array
{
    $n = count($lines);
    preg_match(NL_MD_ITEM, str_replace("\t", '    ', $lines[$i]), $first);
    $indent = strlen($first[1]);
    $ordered = !in_array($first[2], ['-', '*', '+'], true);
    $items = [];
    $same = static function (array $m) use ($indent, $ordered): bool {
        return strlen($m[1]) === $indent && $ordered === !in_array($m[2], ['-', '*', '+'], true);
    };
    for (; $i < $n; $i++) {
        $line = str_replace("\t", '    ', $lines[$i]);
        if (trim($line) === '') {
            // A blank line ends the list unless the list (or the item's nested part) goes on after it.
            $j = $i + 1;
            while ($j < $n && trim($lines[$j]) === '') $j++;
            $next = $j < $n ? str_replace("\t", '    ', $lines[$j]) : '';
            if ($j < $n && $items && ((preg_match(NL_MD_ITEM, $next, $m) && $same($m)) || strlen($next) - strlen(ltrim($next, ' ')) > $indent)) { $items[count($items) - 1][] = ''; continue; }
            break;
        }
        if (preg_match(NL_MD_ITEM, $line, $m) && $same($m)) { $items[] = [$m[3] ?? '']; continue; }
        $lead = strlen($line) - strlen(ltrim($line, ' '));
        if ($items && $lead > $indent) { $items[count($items) - 1][] = substr($line, min($lead, $indent + 2)); continue; }
        break;
    }
    $html = '';
    foreach ($items as $item) {
        $text = array_shift($item);
        $rest = $item && $depth < 8 ? nl_md_blocks($item, $admin, $depth + 1, $ids, $post) : '';
        $html .= '<li>' . nl_md_inline($text, $admin, true, $post) . $rest . '</li>';
    }
    $start = $ordered ? (int)$first[2] : 1;
    return [($ordered ? '<ol' . ($start !== 1 ? ' start="' . $start . '"' : '') . '>' : '<ul>') . $html . ($ordered ? '</ol>' : '</ul>'), $i - 1];
}
/** A heading's id for #links: its words, like GitHub (見出し → #見出し), numbered when repeated. */
function nl_md_anchor(string $text, array &$ids): string
{
    $plain = (string)preg_replace([NL_MD_BUTTON_PLAIN, '/!?\[([^\]]*)\]\([^)]*\)/u', '/[*_~`]/'], ['$1', '$1', ''], nl_ruby_plain($text));
    $id = trim((string)preg_replace('/[^\p{L}\p{N}_-]+/u', '-', mb_strtolower($plain, 'UTF-8')), '-');
    $id = mb_substr($id !== '' ? $id : 'section', 0, 60);
    $base = $id;
    for ($k = 1; isset($ids[$id]); $k++) $id = $base . '-' . $k;
    $ids[$id] = true;
    return $id;
}
/**
 * Ruby (読み仮名) on escaped text, as in Aozora Bunko and novel sites: |親文字《よみ》 (or ｜), or 漢字《かんじ》 where the
 * kanji right before 《 take the reading. |《 shows 《 itself. <rp> keeps the reading in brackets where ruby is not shown.
 */
const NL_RUBY_PATTERN = '/[|｜]([^|｜《》\n]{1,50})《([^《》\n\x01\x02]{1,50})》|([\p{Han}々〆ヶ〇]{1,20})《([^《》\n\x01\x02]{1,50})》/u';
function nl_ruby(string $html): string
{
    $html = (string)preg_replace_callback(NL_RUBY_PATTERN, static function (array $m): string {
        $base = ($m[1] ?? '') !== '' ? $m[1] : $m[3];
        $reading = ($m[2] ?? '') !== '' ? $m[2] : $m[4];
        return '<ruby>' . $base . '<rp>（</rp><rt>' . trim($reading) . '</rt><rp>）</rp></ruby>';
    }, $html);
    return (string)preg_replace('/[|｜](?=《)/u', '', $html);
}
/** The text without ruby marks: only the base characters (for titles, descriptions, heading ids and search). */
function nl_ruby_plain(string $text): string
{
    $text = (string)preg_replace_callback(NL_RUBY_PATTERN, static fn(array $m): string => ($m[1] ?? '') !== '' ? $m[1] : $m[3], $text);
    return (string)preg_replace('/[|｜](?=《)/u', '', $text);
}
/** The readings alone, one space apart, so search finds a word by its reading too. */
function nl_ruby_readings(string $text): string
{
    preg_match_all(NL_RUBY_PATTERN, $text, $found, PREG_SET_ORDER);
    return implode(' ', array_map(static fn(array $m): string => ($m[2] ?? '') !== '' ? $m[2] : $m[4], $found));
}
/**
 * Inline marks on one line. Links, pictures, code and URLs become placeholders so bold can wrap them.
 * $tags: #hashtags become links to their list (posts).
 */
function nl_md_inline(string $text, bool $admin, bool $links = true, bool $tags = false): string
{
    $tokens = [];
    $keep = static function (string $html) use (&$tokens): string { $tokens[] = $html; return "\x01" . (count($tokens) - 1) . "\x02"; };
    $plain = static function (string $s) use ($tags, $links, $admin, $keep): string {
        if (!$tags || !$links) return h($s);
        $out = ''; $at = 0;
        preg_match_all(NL_HASHTAG_PATTERN, $s, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($found as $t) {
            $out .= h(substr($s, $at, $t[0][1] - $at)) . $keep('<a class="log-hashtag" href="' . h(nl_list_url('tag=' . rawurlencode($t[1][0]), $admin ? '../' : './')) . '">' . h($t[0][0]) . '</a>');
            $at = $t[0][1] + strlen($t[0][0]);
        }
        return $out . h(substr($s, $at));
    };
    // A bare URL may hold parentheses in pairs (Wikipedia); a closing one of its own belongs to the text.
    // [[words]](URL "color icon") is a button (nl_md_button()); an ordinary link never starts with [[.
    $pattern = '/(`+)(.+?)\1|!\[([^\]\n]*)\]\(\s*<?([^\s)>]+)>?(?:\s+"[^"]*")?\s*\)|\[([^\]\n]+)\]\(\s*<?([^\s)>]+)>?(?:\s+"[^"]*")?\s*\)|(https?:\/\/(?:[^\s<>"\[\]()]|\([^\s<>"\[\]()]*\))+)|' . NL_MD_BUTTON . '/u';
    $out = ''; $at = 0;
    preg_match_all($pattern, $text, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
    foreach ($all as $m) {
        [$whole, $offset] = $m[0];
        $out .= $plain(substr($text, $at, $offset - $at));
        $at = $offset + strlen($whole);
        if (($m[2][1] ?? -1) >= 0 && $m[1][0] !== '') { $out .= $keep('<code>' . h($m[2][0]) . '</code>'); continue; }
        if (($m[4][1] ?? -1) >= 0) { $out .= $keep(nl_md_image($m[3][0], $m[4][0], $admin)); continue; }
        if (($m[6][1] ?? -1) >= 0) {
            $href = $links ? nl_md_url($m[6][0]) : '';
            $label = nl_md_inline($m[5][0], $admin, false);
            $out .= $keep($href !== '' ? '<a href="' . h($href) . '"' . (preg_match('~\Ahttps?://~i', $href) ? ' rel="noopener noreferrer"' : '') . '>' . $label . '</a>' : $label);
            continue;
        }
        if (($m[9][1] ?? -1) >= 0) { $out .= $keep(nl_md_button($m[8][0], $m[9][0], $m[10][0] ?? '', $admin, $links)); continue; }
        $url = rtrim($m[7][0], nm_t('.,!?;:。、'));
        $at -= strlen($m[7][0]) - strlen($url);
        $out .= $keep($links && filter_var($url, FILTER_VALIDATE_URL) ? '<a href="' . h($url) . '" rel="noopener noreferrer">' . h($url) . '</a>' : h($url));
    }
    $out .= $plain(substr($text, $at));
    $out = nl_ruby($out);
    $out = (string)preg_replace(['/\*\*(?=\S)(.+?)(?<=\S)\*\*/u', '/~~(?=\S)(.+?)(?<=\S)~~/u', '/(?<!\*)\*(?=[^\s*])(.+?)(?<=[^\s*])\*(?!\*)/u'], ['<strong>$1</strong>', '<del>$1</del>', '<em>$1</em>'], $out);
    return (string)preg_replace_callback('/\x01([0-9]+)\x02/', static fn($t) => $tokens[(int)$t[1]] ?? '', $out);
}
/**
 * Buttons: [[words]](URL), with an optional "title" of words naming a color, an icon and the filled look in any order
 * ([[ダウンロード]](https://… "download green")). It is ordinary Markdown, so elsewhere it is a link with a tooltip.
 * Groups: the words, the URL, the title. Unknown words are left out, as a link's title is.
 */
const NL_MD_BUTTON = '\[\[([^\[\]\n]+)\]\]\(\s*<?([^\s)>]+)>?(?:\s+"([^"]*)")?\s*\)';
/** The marks without the button: its words stay (descriptions, heading ids, search snippets). */
const NL_MD_BUTTON_PLAIN = '/' . NL_MD_BUTTON . '/u';
/** Colors of the palette (the theme's accent without one); each has a light and a dark tone in log.css. */
const NL_MD_BUTTON_COLORS = ['blue', 'green', 'orange', 'red', 'purple', 'pink', 'gray'];
/** Line icons in the alert boxes' style (24×24, round ends). */
const NL_MD_BUTTON_ICONS = [
    'download' => '<path d="M12 4v10.5M7.5 10l4.5 4.5 4.5-4.5M5 19.5h14"/>',
    'link' => '<path d="M14 4.5h5.5V10M19.5 4.5 11.5 12.5"/><path d="M18 14v4.5c0 .8-.7 1.5-1.5 1.5h-11c-.8 0-1.5-.7-1.5-1.5v-11C4 6.7 4.7 6 5.5 6H10"/>',
    'arrow' => '<path d="M5 12h13.5M13.5 7l5 5-5 5"/>',
    'play' => '<path d="M8 5.5v13l10.5-6.5Z"/>',
    'book' => '<path d="M3.5 5.5c3-1 5.8-.7 8.5 1.2 2.7-1.9 5.5-2.2 8.5-1.2v13c-3-1-5.8-.7-8.5 1.2-2.7-1.9-5.5-2.2-8.5-1.2Z"/><path d="M12 6.7v13"/>',
    'mail' => '<rect x="3.5" y="5.5" width="17" height="13" rx="2.5"/><path d="m4.5 7.5 7.5 5.5 7.5-5.5"/>',
    'cart' => '<path d="M3 4.5h2.4l2.1 10h10.2l2-7H6.4"/><circle cx="9" cy="19" r="1.4"/><circle cx="16.5" cy="19" r="1.4"/>',
    'heart' => '<path d="M12 19.5s-7.5-4.3-7.5-9.6A4 4 0 0 1 12 7.6a4 4 0 0 1 7.5 2.3c0 5.3-7.5 9.6-7.5 9.6Z"/>',
    'star' => '<path d="m12 3.8 2.5 5.1 5.6.8-4 4 .9 5.6-5-2.6-5 2.6.9-5.6-4-4 5.6-.8Z"/>',
    'home' => '<path d="M3.8 11 12 4.3l8.2 6.7"/><path d="M6.2 9.3v10.2h11.6V9.3"/><path d="M10 19.5v-5h4v5"/>',
];
/** The words a title may hold, English and Japanese, and what each one sets. */
const NL_MD_BUTTON_WORDS = [
    'blue' => 'blue', '青' => 'blue', 'green' => 'green', '緑' => 'green', 'orange' => 'orange', '橙' => 'orange', 'オレンジ' => 'orange',
    'red' => 'red', '赤' => 'red', 'purple' => 'purple', '紫' => 'purple', 'pink' => 'pink', 'ピンク' => 'pink', '桃' => 'pink',
    'gray' => 'gray', 'grey' => 'gray', '灰' => 'gray', 'グレー' => 'gray',
    'download' => 'download', 'ダウンロード' => 'download', 'link' => 'link', 'external' => 'link', 'リンク' => 'link', '外部' => 'link',
    'arrow' => 'arrow', '矢印' => 'arrow', '次へ' => 'arrow', 'play' => 'play', '再生' => 'play', '動画' => 'play',
    'book' => 'book', '本' => 'book', '読む' => 'book', 'mail' => 'mail', 'メール' => 'mail', 'cart' => 'cart', 'shop' => 'cart', 'カート' => 'cart', '購入' => 'cart',
    'heart' => 'heart', 'ハート' => 'heart', '応援' => 'heart', 'star' => 'star', '星' => 'star', 'スター' => 'star', 'home' => 'home', 'ホーム' => 'home',
    'none' => 'none', 'なし' => 'none', 'solid' => 'solid', 'fill' => 'solid', '塗り' => 'solid',
];
/** Addresses of files to save: such a button shows the download icon when its title names none. */
const NL_MD_BUTTON_FILE = '/\.(?:zip|7z|rar|lzh|tar|gz|tgz|bz2|xz|exe|msi|dmg|pkg|appimage|deb|rpm|apk|ipa|pdf|epub|cbz|clip|psd)(?:[?#]|\z)/i';
/** The button icons' drawings for the editors' button dialog (admin/log-editor.js reads #nl-button-icons). */
function nl_md_button_icons_script(): string
{
    return '<script type="application/json" id="nl-button-icons">' . json_encode(NL_MD_BUTTON_ICONS, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) . '</script>';
}
function nl_md_button(string $words, string $url, string $title, bool $admin, bool $links): string
{
    $label = nl_md_inline($words, $admin, false);
    $href = $links ? nl_md_url($url) : '';
    if ($href === '') return $label;
    $color = ''; $icon = ''; $solid = false;
    foreach (preg_split('/[\s,、，・]+/u', mb_strtolower(trim($title), 'UTF-8'), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
        $set = NL_MD_BUTTON_WORDS[$word] ?? '';
        if (in_array($set, NL_MD_BUTTON_COLORS, true)) $color = $set;
        elseif ($set === 'solid') $solid = true;
        elseif ($set !== '') $icon = $set;
    }
    if ($icon === '') $icon = str_starts_with(strtolower($href), 'mailto:') ? 'mail' : (preg_match(NL_MD_BUTTON_FILE, (string)parse_url($href, PHP_URL_PATH)) ? 'download' : '');
    if ($icon === 'none') $icon = '';
    // A download button asks the browser to save the file. Browsers save files from another site only when that
    // site says so (Content-Disposition: attachment); a picture from there still opens in the tab.
    $download = $icon === 'download' && preg_match('~\A(?:https?://|[./?#]|[^:]*\z)~i', $href);
    return '<a class="log-button' . ($color !== '' ? ' log-button-' . $color : '') . ($solid ? ' log-button-solid' : '') . '" href="' . h($href) . '"'
        . ($icon !== '' ? ' data-icon="' . $icon . '"' : '') . ($download ? ' download' : '') . (preg_match('~\Ahttps?://~i', $href) ? ' rel="noopener noreferrer"' : '') . '>'
        . ($icon !== '' ? '<svg class="log-button-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false">' . NL_MD_BUTTON_ICONS[$icon] . '</svg>' : '')
        . '<span class="log-button-label">' . $label . '</span></a>';
}
/**
 * The table of contents of an article or page: with NL_TOC_MIN headings or more (and the setting not "off"),
 * a foldable list of them right above the first 見出し2 (above the first heading when there is none).
 */
const NL_TOC_MIN = 4;
const NL_TOC_MODES = ['closed' => '畳んで表示', 'open' => '開いて表示', 'off' => '表示しない'];
function nl_toc(string $html): string
{
    $mode = nl_settings()['toc'];
    if ($mode === 'off' || preg_match_all('~<h([234]) id="([^"]+)"[^>]*>(.*?)</h\1>~s', $html, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) < NL_TOC_MIN) return $html;
    $items = '';
    foreach ($found as $m) {
        // Ruby stays (its words are escaped already); every other tag goes.
        $label = trim(strip_tags($m[3][0], '<ruby><rp><rt>'));
        if (trim(strip_tags($label)) !== '') $items .= '<li class="log-toc-' . $m[1][0] . '"><a href="#' . $m[2][0] . '">' . $label . '</a></li>';
    }
    $at = $found[0][0][1];
    foreach ($found as $m) if ($m[1][0] === '2') { $at = $m[0][1]; break; }
    $toc = '<details class="log-toc"' . ($mode === 'open' ? ' open' : '') . '><summary>' . nm_t('目次') . '</summary><ol class="log-toc-list">' . $items . '</ol></details>';
    return substr($html, 0, $at) . $toc . substr($html, $at);
}
/** Link targets: ordinary and relative links (as in the sidebar), plus mail and phone links. */
function nl_md_url(string $url): string
{
    $url = trim($url);
    if (preg_match('/\Amailto:[^\s@<>"]+@[^\s@<>"]+\z/i', $url) || preg_match('/\Atel:\+?[0-9()\-]{3,30}\z/i', $url)) return $url;
    return nl_sidebar_url($url);
}
/** The LOG picture a URL points to (./?media=<id>…, or the same under this site's address), if any. */
function nl_md_media(string $url): ?array
{
    $base = nl_base_url();
    $local = !preg_match('~\A[a-z][a-z0-9+.-]*:~i', $url) && !str_starts_with($url, '//');
    if (!$local && !str_starts_with(strtolower($url), strtolower($base) . '/')) return null;
    if (!preg_match('/[?&]media=([a-f0-9]{16})(?:&|#|\z)/', $url, $m)) return null;
    return nl_load_media($m[1]);
}
function nl_md_image(string $alt, string $url, bool $admin): string
{
    $alt = mb_substr($alt, 0, 300);
    if ($m = nl_md_media($url)) {
        // Readers see pictures that something published uses; the owner also sees them on a draft page.
        if (!$admin && !(defined('NL_OWNER') && NL_OWNER) && !nl_media_public($m['id'])) return '';
        // The address is rebuilt from the record, so a replaced picture shows its new version.
        $src = nl_media_url($m, false, $admin);
        return '<a class="imagelink log-md-image" href="' . h($src) . '" data-ns-width="' . (int)$m['w'] . '" data-ns-height="' . (int)$m['h'] . '"><img src="' . h($src) . '" width="' . (int)$m['w'] . '" height="' . (int)$m['h'] . '" alt="' . h($alt !== '' ? $alt : $m['alt']) . '" loading="lazy"></a>';
    }
    $src = nl_sidebar_url($url, true);
    return $src !== '' ? '<img class="log-md-image" src="' . h($src) . '" alt="' . h($alt) . '" loading="lazy" referrerpolicy="no-referrer">' : h($alt);
}
/** Outside picture hosts a rendered page uses, for the page's Content-Security-Policy. */
function nl_md_image_origins(string $html): string
{
    preg_match_all('/<img\b[^>]*\bsrc="(https:\/\/[^"]+)"/i', $html, $m);
    $origins = [];
    foreach ($m[1] as $src) {
        $p = parse_url(html_entity_decode($src, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $origin = 'https://' . strtolower((string)($p['host'] ?? '')) . (isset($p['port']) ? ':' . (int)$p['port'] : '');
        if (preg_match('~\Ahttps://[a-z0-9.\[\]:-]+\z~', $origin)) $origins[$origin] = true;
    }
    return $origins ? ' ' . implode(' ', array_keys($origins)) : '';
}
/** Plain text of a page for its description: Markdown marks and URLs removed. */
function nl_page_excerpt(array $p, int $length = 120): string
{
    $text = (string)preg_replace([NL_MD_ALERT_MARK, NL_FRAME_MARK, '/^ {0,3}(`{3,}|~{3,}).*?^ {0,3}\1/ms', '/\[Image:[a-f0-9]{16}\]/', '/!\[[^\]]*\]\([^)]*\)/u', NL_MD_BUTTON_PLAIN, '/\[([^\]]*)\]\([^)]*\)/u', '~https?://\S+~u', '/^ {0,3}(?:#{1,6}|>|[-*+]|[0-9]+[.)])[ \t]+/mu', '/^[\s|:-]+$/mu', '/[*_~`|]/u'], ['', '', '', '', '', '$1', '$1', '', '', '', ''], nl_dates_expand(nl_ruby_plain($p['body']), false, false));
    $text = trim((string)preg_replace('/\s+/u', ' ', $text));
    return mb_strlen($text) > $length ? rtrim(mb_substr($text, 0, $length - 1)) . '…' : $text;
}

/* ---- Admin ---------------------------------------------------------------------------------- */

function nl_pages_tabs(string $current): string
{
    $tab = static fn(string $key, string $href, string $icon, string $label) => '<a href="' . $href . '"' . ($key === $current ? ' aria-current="page"' : '') . '>' . nl_ui_icon($icon) . '<span>' . nm_t($label) . '</span></a>';
    return '<nav class="workspace-tabs log-admin-tabs" aria-label="' . nm_t('LOGの管理') . '">' . $tab('posts', 'index.php?p=log', 'list', nm_t('投稿一覧')) . $tab('taxonomy', 'index.php?p=log&amp;view=taxonomy', 'tag', nm_t('カテゴリ・タグ'))
        . $tab('pages', 'index.php?p=log_pages', 'page', nm_t('固定ページ'))
        // Comments: while they are on, or while some are kept.
        . (nl_settings()['comments'] || nl_comments_index()['n'] ? str_replace('</span></a>', '</span>' . nl_comments_menu_badge() . '</a>', $tab('comments', 'index.php?p=log_comments', 'comment', nm_t('コメント'))) : '') . $tab('settings', 'index.php?p=settings&amp;section=log', 'settings', nm_t('LOGの設定')) . '</nav>';
}
function nl_view_pages(): void
{
    $rows = '';
    foreach (nl_pages() as $p) {
        $published = $p['status'] === 'published';
        $hasDraft = $published && is_array($p['draft'] ?? null);
        $rows .= '<li class="log-page-row"><a class="log-page-row-title" href="index.php?p=log_page&amp;id=' . h($p['id']) . '">' . nl_ui_icon('page') . '<span>' . h($p['title']) . '</span>' . ($published ? ($hasDraft ? '<small class="badge">' . nm_t('下書きあり') . '</small>' : '') : '<small class="badge">' . nm_t('下書き') . '</small>') . (nl_is_locked($p) ? nl_lock_badge() : '') . nl_comments_badge($p['id']) . '</a>'
            . '<code class="log-page-row-url">' . h(nl_fixed_path($p['slug'])) . '</code><span class="log-page-row-layout">' . h(nm_t(NL_PAGE_LAYOUTS[$p['layout']] ?? '')) . '</span><span class="log-page-row-time">' . nl_ui_icon('time') . '<time datetime="' . h(nl_date($p['updated'], 'c')) . '">' . h(nl_date($p['updated'])) . '</time></span>'
            . ($published ? '<a class="btn log-list-view" href="../' . h(nl_fixed_url($p)) . '">' . nl_ui_icon('view') . '<span>' . nm_t('ページを見る') . '</span></a>' : '<span class="log-list-view note">' . nm_t('非公開') . '</span>')
            . '<a class="btn log-list-edit" href="index.php?p=log_page&amp;id=' . h($p['id']) . '">' . nl_ui_icon() . '<span>' . nm_t('編集') . '</span></a></li>';
    }
    $s = nl_settings();
    nm_layout(nm_t('固定ページ'), '<div class="log-heading"><div><h1>' . nm_t('固定ページ') . '</h1><p class="note">' . h($s['title']) . ' ' . nm_t('· プライバシーポリシー・利用規約・プロフィールなど、日付の流れに入らないページです。') . '</p></div><div class="log-toolbar"><a class="btn primary" href="index.php?p=log_page">' . nl_ui_icon() . '<span>' . nm_t('新しい固定ページ') . '</span></a></div></div>'
        . nl_pages_tabs('pages')
        . '<p class="note">' . nm_t('本文はMarkdownで書きます。トップメニューやサイドバーのリンク集から、タイトルで探してリンクできます。') . '</p>'
        . '<ul class="log-page-list">' . ($rows ?: '<li class="log-empty">' . nm_t('まだ固定ページはありません。「新しい固定ページ」から作れます。') . '</li>') . '</ul>');
}
/** Markdown help for the page editor. */
function nl_page_help(): string
{
    $rows = [
        [nm_t('## 見出し'), nm_t('大きな見出し（# も同じ）。### で小見出し、#### でさらに小さく。見出しが4つ以上あると、最初の見出しの上に目次が出ます')],
        [nm_t('**太字** *斜体* ~~取り消し線~~'), nm_t('文字の強調')],
        [nm_t('|親文字《ルビ》'), nm_t('ルビ（読み仮名）。漢字だけなら | は省けます（漢字《かんじ》）。表の中では全角の ｜ を使います')],
        [nm_t('- 項目 / 1. 項目'), nm_t('箇条書きと番号付きリスト。行頭に空白2つで入れ子')],
        [nm_t('[文字](https://example.com/)'), nm_t('リンク。./privacy や ./?pg=privacy のようなサイト内のURLも使えます')],
        [nm_t('[[ダウンロード]](https://…') . ' "download green")', nm_t('ボタン。URLの後ろの引用符の中に、色（blue・green・orange・red・purple・pink・gray）、アイコン（download・link・arrow・play・book・mail・cart・heart・star・home）、塗り（solid）を空白で区切って書けます。どれも省けます')],
        [nm_t('![説明](./?media=…)'), nm_t('画像・動画・音声。「メディアを追加」かドロップ・貼り付けで入ります。1枚なら幅いっぱいに、2枚以上並べるとサムネイル型で表示します')],
        ['https://…', nm_t('URLだけを1行に書くと、X（Twitter）やYouTubeなどは埋め込み、ほかのページはOGPのブログカードで表示します')],
        ['> ' . nm_t('引用'), nm_t('引用')],
        ['> [!NOTE]<br>> ' . nm_t('本文'), nm_t('注意書きの箱（GitHubと同じ書き方）。NOTE・TIP・IMPORTANT・WARNING・CAUTION の5種類')],
        [nm_t('| 項目 | 内容 |<br>|---|---|<br>| a | b |'), nm_t('表（2行目は区切り）')],
        ['---', nm_t('区切り線')],
        [nm_t('`コード` / ```'), nm_t('コード。``` で囲むと複数行')],
        ['```mermaid', nm_t('Mermaidの図（フローチャート・シーケンス図など）。画面の幅に合わせて表示し、「拡大」で大きく見られます')],
        [nm_t('[ページ埋込]URL[/ページ埋込]'), nm_t('ほかのページ（ゲームなど）を枠に入れて表示。押すと読み込み、「全画面」で画面いっぱいにできます。枠は16:9で、[ページ埋込 9:16] のように書くと形を変えられます（16:9・4:3・3:2・1:1・2:3・3:4・9:16・21:9）')],
    ];
    $body = '';
    foreach ($rows as [$code, $note]) $body .= '<tr><td><code>' . str_replace('&lt;br&gt;', '<br>', h($code)) . '</code></td><td>' . h($note) . '</td></tr>';
    return '<details class="log-page-help" id="log-page-help"><summary>' . nm_t('Markdownの書き方') . '</summary><table class="table"><tbody>' . $body . '</tbody></table><p class="note">' . nm_t('改行はそのまま改行になり、空行で段落が分かれます。HTMLのタグは文字として表示します。') . '</p></details>';
}
/** The page's share image in its settings: drop a picture here or choose one; empty uses the first picture of the body. */
function nl_page_og_field(array $edit): string
{
    $m = ($edit['og_image'] ?? '') !== '' ? nl_load_media((string)$edit['og_image']) : null;
    $usable = $m && !nl_is_av($m) && !nl_is_svg($m);
    return '<fieldset class="log-page-og" data-og-field><legend>' . nl_ui_icon('images') . '<span>' . nm_t('OGP画像（共有したときの画像）') . '</span></legend>'
        . '<input type="hidden" name="og_image" value="' . h($usable ? $m['id'] : '') . '" data-og-input>'
        . '<div class="log-page-og-drop' . ($usable ? ' has-image' : '') . '" data-og-drop><img data-og-img alt="' . nm_t('選んだOGP画像') . '"' . ($usable ? ' src="' . h(nl_media_url($m, true, true)) . '"' : ' hidden') . '>'
        . '<p class="log-page-og-empty" data-og-empty' . ($usable ? ' hidden' : '') . '>' . nm_t('ここへ画像をドロップ') . '<small>' . nm_t('未設定：本文の最初の画像を使います') . '</small></p></div>'
        . '<div class="log-page-og-actions"><button type="button" class="btn" data-og-choose>' . nl_compose_icon('upload') . nm_t('画像を選ぶ') . '</button><button type="button" class="btn" data-og-remove' . ($usable ? '' : ' hidden') . '>' . nm_t('外す') . '</button></div>'
        . '<input type="file" data-og-file accept="image/jpeg,image/png,image/webp,image/gif,image/avif,image/bmp" hidden>'
        . '<p class="note">' . nm_t('リンクを共有したときに表示される紹介画像です。横1200×縦630pxの画像が目安です（SVGは使えません）。選ばないときは投稿と同じく、本文の最初の画像を自動で使います（閲覧注意やパスワード付きなら、ぼかした画像）。本文に画像がなければ、共通のOGP画像を使います。') . '</p>'
        . '<p class="note" data-og-status role="status" aria-live="polite"></p></fieldset>';
}
function nl_view_page_edit(string $id): void
{
    $p = $id !== '' ? nl_load_page($id) : null;
    if ($id !== '' && !$p) nm_not_found();
    $p ??= ['id' => '', 'title' => '', 'slug' => '', 'body' => '', 'layout' => 'narrow', 'status' => 'draft', 'revision' => 0];
    $public = $p['id'] !== '' && $p['status'] === 'published';
    $hasDraft = $public && is_array($p['draft'] ?? null);
    $edit = $hasDraft ? array_merge($p, $p['draft']) : $p;
    $locked = nl_is_locked($p);
    $plain = $locked ? nl_lock_plain($p) : null;
    $layouts = '';
    $notes = ['sidebar' => nm_t('投稿のページと同じ、右にサイドバーのある形です。'), 'wide' => nm_t('サイドバーを出さず、本文を全幅で表示します。表の多いページに。'), 'narrow' => nm_t('サイドバーを出さず、本文の列だけを中央に寄せます。規約やポリシーの読みやすい幅です。')];
    foreach (NL_PAGE_LAYOUTS as $key => $label) $layouts .= '<label class="log-page-layout-choice"><input type="radio" name="layout" value="' . $key . '"' . ($edit['layout'] === $key ? ' checked' : '') . '><span class="log-page-layout-figure is-' . $key . '" aria-hidden="true"><i></i><i></i></span><span><b>' . h(nm_t($label)) . '</b><small>' . h($notes[$key]) . '</small></span></label>';
    // The same row of icon tools as the post editor (lib/log-admin.php nl_editor); log-pages.js moves it above the text on a PC.
    $tool = static fn(string $name, string $label, string $attrs) => '<button type="button" class="log-tool" ' . $attrs . ' aria-label="' . h($label) . '" title="' . h($label) . '">' . nl_compose_icon($name) . '</button>';
    $media = [];
    foreach (nl_page_media_refs($edit['body']) as $mid) if ($m = nl_load_media($mid)) $media[$m['id']] = ['thumb' => nl_admin_media_data($m)['thumb'], 'alt' => $m['alt'], 'kind' => $m['kind'] ?? 'image'];
    $draftBanner = $hasDraft ? nl_draft_notice_html('page', $p['id'], (int)$p['revision'], (int)($p['draft']['updated'] ?? $p['updated'])) : '';
    nm_layout($p['id'] !== '' ? nm_t('固定ページを編集') : nm_t('新しい固定ページ'), '<p class="crumb crumb-back">' . nm_t('<a href="index.php?p=log_pages">固定ページの一覧へ戻る</a>') . '</p>'
        . '<section class="card log-page-editor"><div class="log-page-editor-head"><h1>' . ($p['id'] !== '' ? nm_t('固定ページを編集') : nm_t('新しい固定ページ')) . '</h1>'
        // A PC or sideways: back to the text from the preview, the media list or a scrolled page.
        . '<button type="button" class="log-to-body" data-to-body hidden>' . nm_icon('ui-pen', 'log-tool-icon') . '<span>' . nm_t('本文へ') . '</span></button>'
        . '<a class="btn log-page-close" href="index.php?p=log_pages">' . nm_t('閉じる') . '</a></div>'
        . $draftBanner
        // The dock on a PC or sideways (log-pages.js moves the page's media into its first tab, like the post editor).
        . '<aside class="log-media-dock" data-media-dock aria-label="' . nm_t('メディア') . '"><div class="log-dock-tabs" role="tablist">'
        . '<button type="button" role="tab" id="log-page-dock-tab-page" aria-selected="true" aria-controls="log-page-dock-page" data-dock-tab="page">' . nl_compose_icon('upload') . '<span>' . nm_t('このページ') . '</span><b class="log-dock-count" data-dock-count>0</b></button>'
        . '<button type="button" role="tab" id="log-page-dock-tab-library" aria-selected="false" aria-controls="log-page-dock-library" tabindex="-1" data-dock-tab="library">' . nl_compose_icon('media') . '<span>' . nm_t('メディア一覧') . '</span></button></div>'
        . '<div class="log-dock-pane" id="log-page-dock-page" role="tabpanel" aria-labelledby="log-page-dock-tab-page" data-dock-pane="page"><div class="log-dock-empty" data-dock-empty hidden><p>' . nm_t('このページのメディアはまだありません。') . '</p>'
        . '<p class="note">' . nm_t('ファイルをここへドロップするか、追加してください。') . '</p><div class="log-dock-empty-actions"><button type="button" class="btn" data-dock-upload>' . nl_compose_icon('upload') . nm_t('追加') . '</button><button type="button" class="btn" data-dock-tab="library">' . nl_compose_icon('media') . nm_t('一覧から選ぶ') . '</button></div></div></div>'
        . '<div class="log-dock-pane" id="log-page-dock-library" role="tabpanel" aria-labelledby="log-page-dock-tab-library" data-dock-pane="library" hidden>'
        . '<label class="sr-only" for="log-page-dock-search">' . nm_t('メディアを検索') . '</label><input type="search" id="log-page-dock-search" data-pick-search placeholder="' . nm_t('説明文で探す') . '" autocomplete="off">'
        . '<p class="note" data-pick-status role="status" aria-live="polite"></p><div class="log-dock-grid" data-pick-grid></div><button type="button" class="btn" data-pick-more hidden>' . nm_t('さらに表示') . '</button></div></aside>'
        . '<form method="post" action="index.php" class="form" data-page-editor>' . nl_csrf_field() . '<input type="hidden" name="do" value="log_page_save"><input type="hidden" name="page_id" value="' . h($p['id']) . '"><input type="hidden" name="revision" value="' . (int)$p['revision'] . '">'
        . '<label class="log-page-title-field"><span class="log-page-title-label">' . nm_t('タイトル') . '</span><input name="title" maxlength="' . NL_PAGE_TITLE_MAX . '" required value="' . h($edit['title']) . '" placeholder="' . nm_t('タイトル（例：プライバシーポリシー）') . '"></label>'
        . '<button type="button" class="log-page-summary" data-page-summary aria-controls="log-page-settings" title="' . nm_t('ページ設定を開く') . '">'
        . nl_ui_icon('settings') . '<span data-summary-slug>' . h(($edit['slug'] !== '' ? (nl_pretty() ? './' : './?pg=') . $edit['slug'] : nm_t('URL名：自動'))) . '</span>'
        . '<span aria-hidden="true">·</span><span data-summary-layout>' . h(nm_t(NL_PAGE_LAYOUTS[$edit['layout']] ?? '')) . '</span>'
        . '<span class="log-page-summary-lock" data-summary-lock' . ($locked ? '' : ' hidden') . '>' . nl_ui_icon('lock') . nm_t('パスワードあり') . '</span>'
        . '<span class="log-page-summary-edit">' . nm_t('設定を変える') . '</span></button>'
        . nl_editor_tabs('log-page', 'log-page-body', 'log-page-preview', 'log-page-settings')
        . '<div class="log-compose-toolzone" data-toolzone><div class="log-compose-bar" role="toolbar" aria-label="' . nm_t('Markdownの入力') . '"><div class="log-compose-scroll" data-tools-scroll>'
        . '<button type="button" class="log-tools-hint is-start" data-tools-step="-1" tabindex="-1" aria-hidden="true">' . nm_icon('prev') . '</button><div class="log-compose-tools">'
        . $tool('upload', nm_t('画像・動画・音声を追加'), 'data-md-upload') . $tool('media', nm_t('メディア一覧から選ぶ'), 'data-md-pick aria-haspopup="dialog"')
        . '<span class="log-tool-sep" aria-hidden="true"></span>' . $tool('bold', nm_t('太字'), 'data-md="bold"') . $tool('italic', nm_t('斜体'), 'data-md="italic"') . $tool('strike', nm_t('取り消し線'), 'data-md="strike"') . nl_md_button_icons_script() . $tool('link', nm_t('リンク'), 'data-md="link"')
        . $tool('format', nm_t('装飾（見出し・箇条書き・引用など）'), 'data-md-menu aria-haspopup="dialog"')
        . '<span class="log-tool-sep" aria-hidden="true"></span>' . $tool('help', nm_t('Markdownの書き方'), 'data-md-help aria-expanded="false" aria-controls="log-page-help"')
        . '</div><button type="button" class="log-tools-hint is-end" data-tools-step="1" tabindex="-1" aria-hidden="true">' . nm_icon('next') . '</button></div>' . $tool('preview', nm_t('プレビュー'), 'data-md-preview aria-pressed="false"') . '</div></div>'
        . '<label class="sr-only" for="log-page-body">' . nm_t('本文（Markdown）') . '</label>'
        . '<textarea id="log-page-body" name="body" rows="22" maxlength="' . NL_PAGE_BODY_MAX . '" spellcheck="false" data-md-body placeholder="' . nm_t('## はじめに&#10;このサイトでは…') . '">' . h($edit['body']) . '</textarea>'
        . '<div class="log-page-preview" id="log-page-preview" role="tabpanel" aria-labelledby="log-page-tab-preview" data-md-preview-body hidden></div>'
        . '<div class="log-page-settings" id="log-page-settings" role="tabpanel" aria-labelledby="log-page-tab-settings" data-page-settings hidden>'
        . '<label>' . nm_t('URL名（半角英小文字・数字・ハイフン）') . '<span class="log-page-slug"><span aria-hidden="true">' . (nl_pretty() ? './' : './?pg=') . '</span><input name="slug" maxlength="40" pattern="[a-z0-9](?:[a-z0-9\-]{0,38}[a-z0-9])?" value="' . h($edit['slug']) . '" placeholder="privacy" autocapitalize="off" spellcheck="false"></span></label>'
        . '<p class="note">' . nm_t('空欄なら自動で付けます。変えると以前のURLは404になるので、公開後はなるべく変えないでください。') . '</p>'
        . '<fieldset class="log-page-layouts"><legend>' . nm_t('ページの幅（PC）') . '</legend>' . $layouts . '<p class="note">' . nm_t('スマホでは、どの形でもサイドバーを「MENU」の中に出します。') . '</p></fieldset>'
        . nl_page_og_field($edit)
        . '<fieldset class="log-page-lock"><legend>' . nl_ui_icon('lock') . '<span>' . nm_t('パスワード（鍵）') . '</span></legend><input type="hidden" name="lock_form" value="1">'
        . '<label class="check"><input type="checkbox" name="lock" value="1"' . ($locked ? ' checked' : '') . '>' . nm_t('このページにパスワードをかける') . '</label>'
        . '<label>' . nm_t('パスワード（{min}〜{max}文字）', ['min' => NL_LOCK_MIN, 'max' => NL_LOCK_MAX]) . '<input type="text" name="lock_password" maxlength="' . NL_LOCK_MAX . '" value="' . h($plain ?? '') . '"' . ($locked && $plain === null ? ' placeholder="' . nm_t('設定済み（変えるときだけ入力）') . '"' : '') . ' autocomplete="off" autocapitalize="off" spellcheck="false" data-lpignore="true" data-1p-ignore="true" data-bwignore="true" data-form-type="other"></label>'
        . '<p class="note">' . nm_t('読者にはタイトルとパスワードの入力欄だけを見せ、正しいパスワードを入れた人にだけ本文を表示します。開いた人のブラウザーには、パスワードではなく、このページを読める印をクッキーで{days}日間残します。', ['days' => NL_LOCK_DAYS]) . '</p></fieldset>'
        . nl_comments_switch($p['id'] !== '' ? $p : null, true)
        . ($p['id'] !== '' ? '<div class="log-page-settings-actions">'
            . ($public ? '<a class="btn" href="../' . h(nl_fixed_url($p)) . '" target="_blank" rel="noopener">' . nl_ui_icon('view') . '<span>' . nm_t('公開ページで見る') . '</span></a>' : '')
            . ($public ? '<button type="submit" class="btn" form="log-page-unpublish-form">' . nm_t('非公開にする') . '</button>' : '')
            . '<button type="submit" class="btn danger" form="log-page-delete-form">' . nm_t('固定ページを削除') . '</button></div>' : '')
        . '</div>'
        . '<div class="log-attachments" id="log-page-media-pane" data-attachments data-md-images data-media="' . h(json_encode((object)$media, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '" aria-label="' . nm_t('本文のメディア') . '"></div>'
        . nl_editor_media_empty('log-page-media-empty', 'data-media-tab-upload', 'data-media-tab-pick')
        . '<input type="file" data-md-upload-input accept="image/jpeg,image/png,image/webp,image/gif,image/avif,image/bmp,image/svg+xml,.svg,video/mp4,video/quicktime,video/webm,audio/mpeg,audio/mp4,audio/x-m4a,audio/aac,audio/ogg,audio/wav,audio/x-wav,audio/flac,audio/webm,.mp4,.m4v,.mov,.webm,.mp3,.m4a,.ogg,.oga,.opus,.wav,.flac" multiple hidden>'
        . '<p class="note" role="status" aria-live="polite" data-md-status data-default="1">' . nm_t('画像・動画・音声はこの枠のどこへドロップしても、本文へ貼り付けても追加できます。サムネイルや本文の帯をドラッグすると場所を変えられます。') . '</p>'
        . nl_page_help()
        . '<div class="log-submit"><button class="btn" name="status" value="draft">' . nm_t('下書き保存') . '</button><button class="btn primary" name="status" value="published">' . nm_t('公開して保存') . '</button></div></form>'
        . '<dialog class="log-page-picker" aria-labelledby="log-page-picker-title" data-md-picker><div class="log-page-picker-head"><h2 id="log-page-picker-title">' . nm_t('メディア一覧から選ぶ') . '</h2><button type="button" class="btn" data-pick-close>' . nm_t('閉じる') . '</button></div>'
        . '<label class="log-page-picker-search"><span class="sr-only">' . nm_t('メディアを検索') . '</span><input type="search" data-pick-search placeholder="' . nm_t('説明文で探す') . '" autocomplete="off"></label><p class="note" data-pick-status role="status" aria-live="polite"></p>'
        . '<div class="log-page-picker-grid" data-pick-grid></div><button type="button" class="btn" data-pick-more hidden>' . nm_t('さらに表示') . '</button></dialog>'
        . ($public ? '<p class="log-page-public-link"><a class="btn" href="../' . h(nl_fixed_url($p)) . '" target="_blank" rel="noopener">' . nl_ui_icon('view') . '<span>' . nm_t('公開ページで見る') . '</span></a></p>' : '')
        . '</section>'
        . ($public ? '<section class="card"><h2>' . nm_t('この固定ページを非公開にする') . '</h2><p class="note">' . nm_t('公開を取り下げて下書きに戻します。読者からは見えなくなります（ログイン中だけ確認できます）。') . '</p><form id="log-page-unpublish-form" method="post" action="index.php" class="js-confirm" data-confirm="' . nm_t('この固定ページを非公開（下書き）にしますか？') . '">' . nl_csrf_field() . '<input type="hidden" name="do" value="log_page_unpublish"><input type="hidden" name="page_id" value="' . h($p['id']) . '"><input type="hidden" name="revision" value="' . (int)$p['revision'] . '"><button class="btn">' . nm_t('非公開にする') . '</button></form></section>' : '')
        . ($p['id'] !== '' ? '<section class="card"><h2>' . nm_t('この固定ページを削除') . '</h2><p class="note">' . nm_t('トップメニューやサイドバーに書いたリンクは残るので、あわせて外してください。本文の画像は画像一覧に残ります。') . '</p><form id="log-page-delete-form" method="post" action="index.php" class="js-confirm" data-confirm="' . nm_t('この固定ページを削除しますか？元に戻せません。') . '">' . nl_csrf_field() . '<input type="hidden" name="do" value="log_page_delete"><input type="hidden" name="page_id" value="' . h($p['id']) . '"><input type="hidden" name="revision" value="' . (int)$p['revision'] . '"><button class="btn danger">' . nm_t('固定ページを削除') . '</button></form></section>' : ''));
}
