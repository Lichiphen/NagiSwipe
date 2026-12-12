<?php
/* Plugins: plugins/*.php that the site owner put there over FTP, loaded so that one broken file cannot lock the owner out. MIT License (c) 2026 Lichiphen. */
declare(strict_types=1);
if (!defined('NAGIMANGA')) { http_response_code(404); exit; }

/*
 * Layer C of manga/docs/hooks-plan.md. A plugin is PHP, so it can do anything PHP can: it is the owner's own code,
 * never uploaded through the admin pages and never carried by a backup or an outfit. What the core makes safe:
 * - Where: a plugin says where it runs (Where: admin / public / both; admin when it says nothing). The admin pages
 *   never load a public-only plugin, so a broken public plugin cannot keep the owner out of the switches.
 * - A plugin that throws while loading or in one of its filters is stopped at once (its filter's value is left as it was);
 *   a fatal error PHP cannot catch stops it from the shutdown handler. Stopped plugins stay off until the owner turns them on again.
 * - Settings > 共通・安全 > プラグイン: one switch per plugin, and one that stops them all. A file plugins/safe-mode.txt
 *   (placed over FTP, like the plugins) keeps every plugin unloaded everywhere until it is removed: only someone who can
 *   place plugins can turn them all off this way, and it lasts across the saves needed to fix things.
 * - The hooks are few and listed (NM_HOOKS), with a version a plugin can ask for (Hooks-Version:). None can loosen the
 *   public pages' Content-Security-Policy.
 * Header lines read from the first 4 KB of the file (in a comment): Name:, Description:, Version:, Where:, Hooks-Version:.
 */
const NM_HOOKS_VERSION = 1;
/** name => [where it is asked, what it is for] */
const NM_HOOKS = [
    'guest_mode' => ['admin', '管理画面のゲストの入口（plugins/guest-mode.php）'],
    'log_head' => ['public', '公開ページの head 要素の終わりに足すHTML（CSPはそのまま）'],
    'log_slot' => ['public', '差し込み口に足すHTML（場所のスイッチがオフなら呼ばない）'],
    'log_post_body' => ['public', '記事の本文のHTMLを加工する'],
];
const NM_PLUGIN_WHERE = ['admin' => '管理画面', 'public' => '公開ページ', 'both' => '両方'];
const NM_PLUGIN_NAME = '/\A[a-z0-9][a-z0-9_-]*\.php\z/';

$GLOBALS['nm_filters'] = [];
$GLOBALS['nm_plugin_current'] = '';

/** Plugins register filters; the core asks for a value through nm_filter(). A filter added while a plugin loads belongs to it. */
function nm_add_filter(string $name, callable $fn): void
{
    $GLOBALS['nm_filters'][$name][] = [$fn, (string)$GLOBALS['nm_plugin_current']];
}
function nm_filter(string $name, mixed $value, mixed ...$args): mixed
{
    foreach ($GLOBALS['nm_filters'][$name] ?? [] as [$fn, $owner]) {
        if ($owner === '') { $value = $fn($value, ...$args); continue; }
        if (nm_plugin_stopped_now($owner)) continue;
        $before = $GLOBALS['nm_plugin_current'];
        $GLOBALS['nm_plugin_current'] = $owner;
        try { $value = $fn($value, ...$args); }
        catch (Throwable $e) { nm_plugin_stop($owner, $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')'); }
        finally { $GLOBALS['nm_plugin_current'] = $before; }
    }
    return $value;
}
/** The plugin files placed: plain names only, never links. */
function nm_plugin_files(): array
{
    $out = [];
    foreach (glob(NM_ROOT . '/plugins/*.php') ?: [] as $file) {
        if (!preg_match(NM_PLUGIN_NAME, basename($file)) || is_link($file) || !is_file($file)) continue;
        $out[basename($file)] = $file;
    }
    ksort($out);
    return $out;
}
/** A plugin's header lines (Name:, Description:, Version:, Where:, Hooks-Version:), with defaults. */
function nm_plugin_info(string $file): array
{
    $head = (string)@file_get_contents($file, false, null, 0, 4096);
    $field = static function (string $key) use ($head): string {
        return preg_match('/^[ \t\/*#]*' . preg_quote($key, '/') . '[ \t]*:[ \t]*(.+?)[ \t]*(?:\*\/)?$/mi', $head, $m) ? mb_substr(trim($m[1]), 0, 200) : '';
    };
    $name = $field('Name');
    if ($name === '' && preg_match('/NagiManga plugin:\s*(.+)$/mi', $head, $m)) $name = trim($m[1]);
    $where = strtolower($field('Where'));
    return ['file' => basename($file), 'name' => $name !== '' ? $name : basename($file, '.php'), 'description' => $field('Description'), 'version' => $field('Version'),
        'where' => isset(NM_PLUGIN_WHERE[$where]) ? $where : 'admin', 'hooks' => max(1, (int)($field('Hooks-Version') ?: '1'))];
}

// --- State ----------------------------------------------------------------------------------------------
// On/off is the owner's choice, in config.php (plugins_off, plugins_all_off). A plugin the core stopped is kept in
// data/plugins-stopped.php, written from any request, so config.php is never rewritten by a page a visitor opened.

function nm_plugin_stopped_file(): string { return NM_DATA . '/plugins-stopped.php'; }
function nm_plugins_safe_mode(): bool { return is_file(NM_ROOT . '/plugins/safe-mode.txt'); }
function nm_plugins_stopped_write(array $list): void
{
    nm_write_atomic(nm_plugin_stopped_file(), "<?php\nif (!defined('NAGIMANGA')) { http_response_code(404); exit; }\nreturn " . var_export($list, true) . ";\n");
    if (function_exists('opcache_invalidate')) @opcache_invalidate(nm_plugin_stopped_file(), true);
}
function nm_plugins_stopped(bool $reload = false): array
{
    static $list = null;
    if ($list === null || $reload) {
        $list = [];
        $path = nm_plugin_stopped_file();
        if (is_file($path)) { $v = @include $path; if (is_array($v)) $list = $v; }
    }
    return $list;
}
function nm_plugin_stopped_now(string $file): bool { return isset($GLOBALS['nm_plugins_stopped_run'][$file]); }
function nm_plugin_stop(string $file, string $why): void
{
    $GLOBALS['nm_plugins_stopped_run'][$file] = true;
    // This page was made with a plugin failing: never keep it in the page cache.
    if (!headers_sent()) { header('X-LiteSpeed-Cache-Control: no-cache'); header_remove('X-LiteSpeed-Tag'); }
    $error = mb_substr(preg_replace('/[\x00-\x1F\x7F]/', ' ', $why) ?? '', 0, 300);
    try {
        nm_with_lock('plugins-stopped', static function () use ($file, $error): void {
            $list = nm_plugins_stopped(true);
            $list[$file] = ['at' => time(), 'error' => $error];
            nm_plugins_stopped_write($list);
        });
    } catch (Throwable $e) {
        // data/ cannot be written: the plugin keeps failing on every page until the owner removes it. Say so where it can be read.
        error_log('NagiManga: could not record the stopped plugin ' . $file . ': ' . $e->getMessage());
    }
    nm_plugins_stopped(true);
    if (function_exists('nm_log')) { try { nm_log('plugin_stopped', $file . ' ' . $why); } catch (Throwable) {} }
}
/** Saving the switches: a plugin turned on again leaves the stopped list. */
function nm_plugins_unstop(array $files): void
{
    nm_with_lock('plugins-stopped', static function () use ($files): void {
        $list = nm_plugins_stopped(true);
        $left = array_diff_key($list, array_flip($files));
        if ($left !== $list) nm_plugins_stopped_write($left);
    });
    nm_plugins_stopped(true);
}
/** Why a plugin is not loaded here, or '' when it is. */
function nm_plugin_skip(array $info, string $where, ?array $cfg = null): string
{
    $cfg ??= nm_config() ?? [];
    if (nm_plugins_safe_mode()) return 'safe_mode';
    if (!empty($cfg['plugins_all_off'])) return 'all_off';
    if (in_array($info['file'], (array)($cfg['plugins_off'] ?? []), true)) return 'off';
    if (isset(nm_plugins_stopped()[$info['file']])) return 'stopped';
    if ($info['hooks'] > NM_HOOKS_VERSION) return 'newer';
    if ($info['where'] !== 'both' && $info['where'] !== $where) return 'elsewhere';
    return '';
}

/**
 * Load the plugins for $where ('admin' or 'public'). Once per request. A fatal error inside a plugin (one PHP cannot
 * catch) stops that plugin from the shutdown handler, so the next page opens without it.
 */
function nm_load_plugins(string $where = 'admin'): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    if (nm_plugins_safe_mode()) return;
    // A little memory kept aside, so that recording a plugin that ran out of memory can still be written.
    $GLOBALS['nm_plugins_reserve'] = str_repeat(' ', 64 * 1024);
    register_shutdown_function(static function (): void {
        unset($GLOBALS['nm_plugins_reserve']);
        $e = error_get_last();
        if (!$e || !in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR], true)) return;
        $file = (string)$GLOBALS['nm_plugin_current'];
        $root = realpath(NM_ROOT . '/plugins') ?: '';
        $at = realpath((string)$e['file']) ?: '';
        // A file right in plugins/ is the plugin itself; one in a folder under it cannot be told apart, so it is only noted.
        if ($file === '' && $root !== '' && dirname($at) === $root) $file = basename($at);
        elseif ($file === '' && $root !== '' && str_starts_with($at, $root . DIRECTORY_SEPARATOR)) error_log('NagiManga: a fatal error in ' . $at . ' (not stopped: it is not a plugin file itself)');
        if ($file !== '' && preg_match(NM_PLUGIN_NAME, $file)) nm_plugin_stop($file, $e['message'] . ' (' . basename((string)$e['file']) . ':' . $e['line'] . ')');
    });
    foreach (nm_plugin_files() as $name => $path) {
        if (nm_plugin_skip(nm_plugin_info($path), $where) !== '') continue;
        $GLOBALS['nm_plugin_current'] = $name;
        try { (static function (string $path): void { require_once $path; })($path); }
        catch (Throwable $e) {
            nm_plugin_stop($name, $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
            // A filter it added before failing goes with it.
            foreach ($GLOBALS['nm_filters'] as $hook => $fns) $GLOBALS['nm_filters'][$hook] = array_values(array_filter($fns, static fn($f) => $f[1] !== $name));
        }
        finally { $GLOBALS['nm_plugin_current'] = ''; }
    }
}
/** A hook that returns HTML: a plugin's answer counts only when it is a string. */
function nm_filter_html(string $name, string $html, mixed ...$args): string
{
    $out = nm_filter($name, $html, ...$args);
    return is_string($out) ? $out : $html;
}

// --- Admin: 設定 → 共通・安全 →「プラグイン」 --------------------------------------------------------------

function nm_settings_plugins(array $cfg): array
{
    $on = $_POST['plugins_on'] ?? [];
    $shown = $_POST['plugins_shown'] ?? [];
    if (!is_array($on) || !is_array($shown)) throw new UnexpectedValueException(nm_t('プラグインの設定を確かめてください'));
    // Only the plugins the screen showed: one placed over FTP after it opened keeps its state.
    $files = array_values(array_intersect(array_keys(nm_plugin_files()), array_filter($shown, 'is_string')));
    $on = array_values(array_intersect($files, array_filter($on, 'is_string')));
    $off = array_diff((array)($cfg['plugins_off'] ?? []), $files);
    // A plugin stopped for an error and left unticked stays on the stopped list (with its reason), not among the ones switched off.
    $stopped = nm_plugins_stopped(true);
    $turnedOff = array_filter(array_diff($files, $on), static fn($f) => !isset($stopped[$f]));
    $cfg['plugins_off'] = array_values(array_unique([...array_filter($off, static fn($f) => is_string($f) && preg_match(NM_PLUGIN_NAME, $f)), ...$turnedOff]));
    $cfg['plugins_all_off'] = nm_str($_POST, 'plugins_all_off', 1) === '1';
    $GLOBALS['nm_plugins_turned_on'] = $on;
    return $cfg;
}
function nm_plugins_card(array $cfg, callable $block): string
{
    $rows = '';
    $stopped = nm_plugins_stopped(true);
    foreach (nm_plugin_files() as $name => $path) {
        $info = nm_plugin_info($path);
        $skip = nm_plugin_skip($info, $info['where'] === 'public' ? 'public' : 'admin', $cfg);
        $state = match ($skip) {
            '' => nm_t('動いています'),
            'safe_mode' => nm_t('safe-mode.txt があるため、すべて止めています'),
            'all_off' => nm_t('すべて止めています'),
            'off' => nm_t('止めています'),
            'stopped' => nm_t('エラーで自動停止：{error}', ['error' => $stopped[$name]['error'] ?? '']),
            'newer' => nm_t('この版のNagiMangaより新しいフックが必要です（Hooks-Version: {n}）', ['n' => $info['hooks']]),
            default => '',
        };
        $checked = !in_array($name, (array)($cfg['plugins_off'] ?? []), true) && !isset($stopped[$name]);
        $rows .= '<tr><td><input type="hidden" name="plugins_shown[]" value="' . h($name) . '"><label class="check"><input type="checkbox" name="plugins_on[]" value="' . h($name) . '"' . ($checked ? ' checked' : '') . '>' . h($info['name']) . '</label>'
            . ($info['description'] !== '' ? '<p class="note">' . h($info['description']) . '</p>' : '') . '</td><td><code>' . h($name) . '</code>' . ($info['version'] !== '' ? '<br><span class="note">' . h($info['version']) . '</span>' : '') . '</td>'
            . '<td>' . nm_t(NM_PLUGIN_WHERE[$info['where']]) . '</td><td' . ($skip === 'stopped' ? ' class="err"' : '') . '>' . h($state) . '</td></tr>';
    }
    $hooks = '';
    foreach (NM_HOOKS as $hook => [$where, $what]) $hooks .= '<tr><td><code>' . $hook . '</code></td><td>' . nm_t(NM_PLUGIN_WHERE[$where]) . '</td><td>' . h(nm_t($what)) . '</td></tr>';
    return '<section class="card" id="plugins-settings"><h2>' . nm_t('プラグイン') . '</h2>' . $block('plugins')
        . '<p class="note">' . nm_t('FTPで plugins/ フォルダに置いたPHPのファイルです。管理画面からは置けず、バックアップや着せ替えにも入りません。中身はサイトの持ち主の責任で選んでください。') . '</p>'
        . ($rows !== '' ? '<table class="table"><thead><tr><th>' . nm_t('使う') . '</th><th>' . nm_t('ファイル') . '</th><th>' . nm_t('動く場所') . '</th><th>' . nm_t('状態') . '</th></tr></thead><tbody>' . $rows . '</tbody></table>'
            : '<p>' . nm_t('置かれているプラグインはありません。') . '</p>')
        . '<label class="check"><input type="checkbox" name="plugins_all_off" value="1"' . (!empty($cfg['plugins_all_off']) ? ' checked' : '') . '>' . nm_t('すべてのプラグインを止める') . '</label>'
        . (nm_plugins_safe_mode() ? '<p class="err">' . nm_t('plugins/ に safe-mode.txt があるため、どのプラグインも読み込んでいません。直し終えたら、FTPでこのファイルを消してください。') . '</p>' : '')
        . (!is_writable(NM_DATA) ? '<p class="err">' . nm_t('data フォルダに書き込めないため、エラーを出したプラグインを自動で止められません。権限と空き容量を確かめてください。') . '</p>' : '')
        . '<p class="note">' . nm_t('読み込みやフックの中でエラーを出したプラグインは、自動で止めます。直したら、チェックを入れ直して保存すると、また動きます。管理画面が開かなくなったときは、FTPで plugins/ に safe-mode.txt という名前のファイルを置くと、消すまで、どのプラグインも読まずに開けます。') . '</p>'
        . '<details><summary>' . nm_t('使えるフック（版 {n}）', ['n' => NM_HOOKS_VERSION]) . '</summary><table class="table"><thead><tr><th>' . nm_t('名前') . '</th><th>' . nm_t('動く場所') . '</th><th>' . nm_t('用途') . '</th></tr></thead><tbody>' . $hooks . '</tbody></table>'
        . '<p class="note">' . nm_t('プラグインの中で nm_add_filter にフックの名前と関数を渡すと、その関数の返す値が使われます。公開ページのCSP（読み込めるスクリプトの決まり）は、フックから変えられません。') . '</p></details>'
        . '</div></section>';
}
