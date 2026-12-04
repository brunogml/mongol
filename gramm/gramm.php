<?php
/**
 * Mongolian Grammar — multi-grammar browser (Poppe · Schmidt · Chinggaltai)
 * ------------------------------------------------------------------------
 * Displays and explores poppe.xml.
 *
 * URL modes:
 *   gramm.php                                → index of grammars
 *   gramm.php?grammar=schmidt                → grammar landing
 *   gramm.php?ref=42[&grammar=…][&id=…]      → single paragraph view (id only for duplicate refs)
 *   gramm.php?q=ablative[&scope=all][&exact=1] → full-text search
 *   gramm.php?section=Syntax - Cases         → all paragraphs in a section
 *
 * The XML is parsed once and cached as a serialized index (./cache or the
 * system temp dir). The cache is rebuilt automatically when poppe.xml changes.
 */

// ── Configuration ────────────────────────────────────────────────
$POPPE_XML = __DIR__ . '/poppe.xml';
$CACHE_DIR = __DIR__ . '/cache';
const INDEX_VERSION   = 5;      // bump to invalidate caches after code changes
const DEFAULT_GRAMMAR = 1;      // grammar id used when no ?grammar= is given
const SEARCH_LIMIT    = 200;

// <uig rom="…">script</uig>, tolerant of the malformed variants in the data:
//   <uig rom=amur"">…   <uig rom=""…   (missing ">")
const UIG_RE = '/<uig\b(?:\s+rom=(?:"([^"]*)"|([^"\s>]*)""))?\s*>?(.*?)<\/uig>/us';

// ── Index: build once, cache ─────────────────────────────────────
function gdata(): array {
    static $data = null;
    if ($data !== null) return $data;
    global $POPPE_XML, $CACHE_DIR;

    if (!is_file($POPPE_XML)) {
        http_response_code(500);
        die('poppe.xml not found');
    }
    $sig   = INDEX_VERSION . '-' . filemtime($POPPE_XML) . '-' . filesize($POPPE_XML);
    $name  = 'gramm-index-' . md5($POPPE_XML) . '.ser';
    $dirs  = [$CACHE_DIR, sys_get_temp_dir()];

    foreach ($dirs as $d) {
        $f = $d . '/' . $name;
        if (is_file($f)) {
            $c = @unserialize((string)file_get_contents($f), ['allowed_classes' => false]);
            if (is_array($c) && ($c['sig'] ?? '') === $sig) return $data = $c;
        }
    }

    $data = buildIndex($POPPE_XML);
    $data['sig'] = $sig;

    foreach ($dirs as $d) {
        if (!is_dir($d)) @mkdir($d, 0775, true);
        $f   = $d . '/' . $name;
        $tmp = $f . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, serialize($data)) !== false && @rename($tmp, $f)) break;
        @unlink($tmp);
    }
    return $data;
}

function buildIndex(string $path): array {
    libxml_use_internal_errors(true);
    $doc = simplexml_load_file($path, null, LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE);
    if ($doc === false) {
        http_response_code(500);
        die('Could not parse poppe.xml');
    }

    // Grammars
    $grammars = [];
    foreach ($doc->grammars->grammar as $g) {
        $id = (int)$g['id'];
        $yr = trim((string)$g->year);
        $grammars[$id] = [
            'id'     => $id,
            'slug'   => trim((string)$g['slug']),
            'author' => trim((string)$g->author),
            'title'  => trim((string)$g->title),
            'year'   => $yr !== '' ? (int)$yr : null,
            'note'   => trim((string)$g->note),
            'count'  => 0,
        ];
    }
    uasort($grammars, fn($a, $b) => ($a['year'] ?? 0) <=> ($b['year'] ?? 0) ?: $a['id'] <=> $b['id']);
    $slugs = [];
    foreach ($grammars as $id => $g) $slugs[$g['slug']] = $id;

    // Entries
    $entries = []; $order = []; $refIdx = []; $nav = [];
    foreach ($doc->entries->entry as $e) {
        $id  = (int)$e['id'];
        $gid = (int)$e['grammar_id'];
        if (!isset($grammars[$gid])) continue;
        $ref = trim((string)$e['ref']);

        $g  = trim((string)$e->navigation->group);
        $s  = trim((string)$e->navigation->sub);
        $ss = trim((string)$e->navigation->subsub);
        $parts = array_values(array_filter([$g, $s, $ss], fn($v) => $v !== ''));

        $paras = [];
        if (isset($e->paragraphs->paragraph)) {
            $i = 0;
            foreach ($e->paragraphs->paragraph as $p) {
                $paras[] = [(int)$p['pos'], $i++, (string)$p];
            }
            usort($paras, fn($a, $b) => $a[0] <=> $b[0] ?: $a[1] <=> $b[1]);
            $paras = array_column($paras, 2);
        }

        $xr = [];
        if (isset($e->cross_references->cross_reference)) {
            foreach ($e->cross_references->cross_reference as $cr) {
                $xr[] = [(int)$cr['other_id'], trim((string)$cr['note'])];
            }
        }

        $ti  = trim((string)$e->title);
        $ti2 = trim((string)$e->title2);
        $headSrc = $ti2 !== '' ? $ti2 : $ti;
        $segs    = array_values(array_filter(array_map('trim', explode(' - ', $headSrc)), 'strlen'));
        $heading = $segs ? end($segs) : ($parts ? end($parts) : '§ ' . $ref);

        $plain = []; $scripts = [];
        foreach ($paras as $p) {
            [$pt, $sc] = plainText($p);
            $plain[] = $pt;
            if ($sc !== '') $scripts[] = $sc;
        }
        $rawT = $ti . "\n" . $ti2;
        $rawB = implode("\n", $plain) . "\n" . implode(' ', $scripts);

        $order[$gid][] = $id;
        $refIdx[$gid][$ref][] = $id;
        $grammars[$gid]['count']++;

        $entries[$id] = [
            'id'      => $id,
            'gid'     => $gid,
            'seq'     => count($order[$gid]) - 1,
            'ref'     => $ref,
            'ti'      => $ti,
            'ti2'     => $ti2,
            'label'   => $ti2 !== '' ? $ti2 : $ti,
            'heading' => $heading,
            'g'       => $g,
            's'       => $s !== '' ? $s : null,
            'ss'      => $ss !== '' ? $ss : null,
            'parts'   => $parts,
            'paras'   => $paras,
            'plain'   => $plain,
            'xr'      => $xr,
            'rawT'    => $rawT,
            'rawB'    => $rawB,
            'hayT'    => foldStr($rawT),
            'hayB'    => foldStr($rawB),
        ];

        // Navigation tree
        if ($g === '' || str_starts_with($g, 'manque') || $g === 'xxx') continue;
        $tree = &$nav[$gid];
        $tree[$g] ??= ['count' => 0, 'subs' => []];
        $tree[$g]['count']++;
        if ($s !== '') {
            $tree[$g]['subs'][$s] ??= ['count' => 0, 'subsubs' => []];
            $tree[$g]['subs'][$s]['count']++;
            if ($ss !== '') {
                $tree[$g]['subs'][$s]['subsubs'][$ss] ??= ['count' => 0];
                $tree[$g]['subs'][$s]['subsubs'][$ss]['count']++;
            }
        }
        unset($tree);
    }

    return compact('grammars', 'slugs', 'entries', 'order', 'refIdx', 'nav');
}

// ── Text normalisation ───────────────────────────────────────────
/** Plain text of a paragraph (romanisation in place of script) + the Mongolian script it contains. */
function plainText(string $b): array {
    $scripts = [];
    $b = preg_replace_callback('/<tbl>(.*?)(?:<\/tbl>|$)/us',
        fn($m) => ' ' . str_replace([';;', '|'], [' ; ', ' · '], $m[1]) . ' ', $b);
    $b = preg_replace_callback(UIG_RE, function ($m) use (&$scripts) {
        $rom    = trim(html_entity_decode($m[1] . ($m[2] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $script = trim(strip_tags($m[3]));
        if ($script !== '') $scripts[] = $script;
        return ' ' . trim($script . ' ' . $rom) . ' ';
    }, $b);
    $b = preg_replace('/<(?:img|br|p|hr)\b[^>]*>/i', ' ', $b);
    $b = strip_tags($b);
    $b = html_entity_decode($b, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $b = preg_replace('/[\s\x{00A0}]+/u', ' ', $b);
    $b = preg_replace('/\s+([,.;:)])/u', '$1', $b);
    return [trim($b), implode(' ', $scripts)];
}

/** Case- and diacritic-insensitive form used for matching (γ→g, č→c, ö→o, Mongolian FVS removed…). */
function foldMap(): array {
    static $m = null;
    if ($m !== null) return $m;
    $groups = [
        'a' => 'áàâäãåāăąǎạ', 'e' => 'éèêëēĕėęěẹ', 'i' => 'íìîïīĭįǐı', 'o' => 'óòôöõøōŏőǒọ',
        'u' => 'úùûüūŭůűųǔǖǘǚǜụ', 'y' => 'ýÿŷ', 'c' => 'çćĉċč', 's' => 'śŝşšș', 'z' => 'źżž',
        'j' => 'ǰĵ', 'g' => 'γɣĝğġģǧ', 'n' => 'ñńņňŋ', 'k' => 'ķǩ', 'l' => 'ĺļľłḷ', 'r' => 'ŕŗř',
        't' => 'ţťțṭ', 'd' => 'ďđḍ', 'h' => 'ĥħḥ', 'q' => 'ʁ',
    ];
    $m = ['ß' => 'ss', 'æ' => 'ae', 'œ' => 'oe', "\u{2019}" => "'", "\u{02BC}" => "'"];
    foreach ($groups as $to => $chars) {
        foreach (mb_str_split($chars) as $c) $m[$c] = $to;
    }
    return $m;
}

function foldStr(string $s): string {
    $s = mb_strtolower($s, 'UTF-8');
    $s = strtr($s, foldMap());
    $s = preg_replace('/[\x{0300}-\x{036F}\x{180B}-\x{180F}\x{200B}-\x{200D}\x{00AD}\x{2060}]/u', '', $s);
    $s = preg_replace('/[\s\x{00A0}\x{202F}]+/u', ' ', $s);
    return $s;
}

/** Fold a string while keeping a map from folded char offsets back to original char offsets. */
function foldWithMap(string $s): array {
    static $cache = [];
    $chars = mb_str_split($s);
    $out = []; $map = [];
    $prevSpace = false;
    foreach ($chars as $i => $ch) {
        $f = $cache[$ch] ??= foldStr($ch);
        if ($f === '') continue;
        if ($f === ' ') {
            if ($prevSpace) continue;
            $prevSpace = true;
        } else {
            $prevSpace = false;
        }
        foreach (mb_str_split($f) as $fc) { $out[] = $fc; $map[] = $i; }
    }
    return [implode('', $out), $map, $chars];
}

// ── Grammar / URL helpers ────────────────────────────────────────
function grammarInfo(int $gid): array {
    return gdata()['grammars'][$gid]
        ?? ['id' => $gid, 'slug' => '', 'author' => '?', 'title' => '', 'year' => null, 'note' => '', 'count' => 0];
}
function slugOf(int $gid): string { return grammarInfo($gid)['slug']; }

function currentGrammarId(): int {
    static $gid = null;
    if ($gid === null) {
        $slug = trim((string)($_GET['grammar'] ?? ''));
        $gid  = gdata()['slugs'][$slug] ?? DEFAULT_GRAMMAR;
        if (!isset(gdata()['grammars'][$gid])) $gid = (int)array_key_first(gdata()['grammars']);
    }
    return $gid;
}

/** Build a gramm.php URL; the default grammar's slug is omitted to keep URLs short. */
function u(array $p): string {
    $p = array_filter($p, fn($v) => $v !== null && $v !== '' && $v !== false);
    if (isset($p['grammar']) && $p['grammar'] === slugOf(DEFAULT_GRAMMAR) && count($p) > 1) unset($p['grammar']);
    return 'gramm.php' . ($p ? '?' . http_build_query($p) : '');
}
function entryUrl(array $e, array $extra = []): string {
    $p = ['ref' => $e['ref'], 'grammar' => slugOf($e['gid'])];
    if (count(gdata()['refIdx'][$e['gid']][$e['ref']] ?? []) > 1) $p['id'] = $e['id'];
    return u($p + $extra);
}
function sectionUrl(string $section, int $gid): string {
    return u(['section' => $section, 'grammar' => slugOf($gid)]);
}
function refExists(int $gid, string $ref): bool {
    return isset(gdata()['refIdx'][$gid][$ref]);
}

// ── Authentication (shared with index.php) ───────────────────────
$LOGIN_FILE = __DIR__ . '/login.txt';

function loadLogins(string $path): array {
    $logins = [];
    if (!file_exists($path)) return $logins;
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $parts = explode('###', $line, 2);
        if (count($parts) === 2) {
            $logins[trim($parts[0])] = trim($parts[1]);
        }
    }
    return $logins;
}

session_start();

if (isset($_GET['logout'])) {
    session_destroy();
    header('Location: gramm.php');
    exit;
}

$loginError = '';
if (isset($_POST['login_user'])) {
    $logins   = loadLogins($LOGIN_FILE);
    $user     = trim((string)($_POST['login_user'] ?? ''));
    $password = (string)($_POST['login_pass'] ?? '');
    if (isset($logins[$user]) && hash_equals($logins[$user], $password)) {
        session_regenerate_id(true);
        $_SESSION['auth_user'] = $user;
        $dest = strtok($_SERVER['REQUEST_URI'] ?? 'gramm.php', '?');
        $qs   = $_GET;
        unset($qs['logout']);
        header('Location: ' . $dest . ($qs ? '?' . http_build_query($qs) : ''));
        exit;
    }
    $loginError = 'Incorrect username or password.';
}

$isLoggedIn = !empty($_SESSION['auth_user']);
$authUser   = $isLoggedIn ? (string)$_SESSION['auth_user'] : '';

// ── Rendering ────────────────────────────────────────────────────
function h(?string $s): string {
    return htmlspecialchars($s ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Render a paragraph body (an HTML-ish fragment) into safe HTML.
 *
 *   <uig rom="mal">ᠮᠠᠯ</uig>  → vertical script + italic romanisation
 *   <tbl>a|b;;c|d</tbl>       → table (first row = header)
 *   <img src="x.jpg">         → figure from img/
 *   <i> <b> <u> <mng> <sup> <sub>  → inline formatting (auto-balanced)
 *   <br> <p> <hr>             → line breaks / rule
 *   §123, § 123, §. 123       → link to that paragraph in the same grammar
 * All other text is entity-decoded and escaped.
 */
function renderParagraph(string $body, int $gid): string {
    $ph   = [];
    $hold = function (string $html) use (&$ph): string {
        $ph[] = $html;
        return "\u{E000}" . (count($ph) - 1) . "\u{E001}";
    };

    $body = preg_replace_callback('/<tbl>(.*?)(?:<\/tbl>|$)/us',
        fn($m) => $hold(renderTable($m[1], $gid)), $body);
    $body = preg_replace_callback(UIG_RE,
        fn($m) => $hold(renderUig($m[1] . ($m[2] ?? ''), $m[3])), $body);
    $body = preg_replace_callback('/<img\b([^>]*)>/ui',
        fn($m) => $hold(renderImg($m[1])), $body);

    return renderTokens($body, $ph, $gid);
}

function renderUig(string $rom, string $scriptRaw): string {
    $rom    = trim(html_entity_decode($rom, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    $script = trim(html_entity_decode(strip_tags($scriptRaw), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    $out    = '';
    if ($script !== '') {
        $tokens = preg_split('/\s+/u', $script, -1, PREG_SPLIT_NO_EMPTY);
        $words  = [];
        foreach ($tokens as $tok) {
            // attach short suffixes (MVS + a/e etc.) to the preceding word
            if ($words !== [] && preg_match('/^[\x{180E}\x{1820}-\x{1827}]{1,3}$/u', $tok)) {
                $words[count($words) - 1] .= ' ' . $tok;
            } else {
                $words[] = $tok;
            }
        }
        if (count($words) > 5) {
            $spans = array_map(fn($w) => '<span class="mng-word">' . h($w) . '</span>', $words);
            $out .= '<span class="mng-script mng-multi" lang="mn-Mong">' . implode('', $spans) . '</span>';
        } else {
            $out .= '<span class="mng-script" lang="mn-Mong">' . h($script) . '</span>';
        }
    }
    if ($rom !== '') {
        $out .= ($out !== '' ? ' ' : '') . '<em class="mng-rom">' . h($rom) . '</em>';
    }
    return $out;
}

function renderImg(string $attrs): string {
    preg_match_all('/\b(src|alt|title)\s*=\s*"([^"]*)"/i', $attrs, $mm, PREG_SET_ORDER);
    $a = [];
    foreach ($mm as $m) $a[strtolower($m[1])] = html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    if (empty($a['src'])) return '';
    $src = 'img/' . rawurlencode(basename(trim($a['src'])));
    $alt = trim($a['alt'] ?? $a['title'] ?? '');
    return '<figure class="po-figure">'
         . '<a href="' . h($src) . '" target="_blank" rel="noopener">'
         . '<img class="po-img" src="' . h($src) . '" alt="' . h($alt) . '" loading="lazy" decoding="async">'
         . '</a>'
         . ($alt !== '' ? '<figcaption class="po-figcaption">' . h($alt) . '</figcaption>' : '')
         . '</figure>';
}

function renderTable(string $inner, int $gid): string {
    $rows = [];
    foreach (explode(';;', $inner) as $row) {
        $row = preg_replace('/^(?:\s|<br\s*\/?>)+|(?:\s|<br\s*\/?>)+$/iu', '', $row);
        if ($row !== '') $rows[] = array_map('trim', explode('|', $row));
    }
    if (!$rows) return '';
    $cols = max(array_map('count', $rows));
    $html = '<div class="po-table-wrap"><table class="po-table">';
    foreach ($rows as $i => $cells) {
        $cells = array_pad($cells, $cols, '');
        $tag   = ($i === 0 && count($rows) > 1) ? 'th' : 'td';
        if ($i === 0 && $tag === 'th') $html .= '<thead>';
        if ($i === 1 || ($i === 0 && $tag === 'td')) $html .= '<tbody>';
        $html .= '<tr>';
        foreach ($cells as $c) $html .= "<$tag>" . renderParagraph($c, $gid) . "</$tag>";
        $html .= '</tr>';
        if ($i === 0 && $tag === 'th') $html .= '</thead>';
    }
    return $html . '</tbody></table></div>';
}

/** Tokenise remaining markup, escape text, balance inline tags (fixes stray </i> etc.). */
function renderTokens(string $s, array $ph, int $gid): string {
    static $INLINE = [
        'i'   => ['<em class="para-em">', '</em>'],
        'b'   => ['<strong>', '</strong>'],
        'u'   => ['<u>', '</u>'],
        'sup' => ['<sup>', '</sup>'],
        'sub' => ['<sub>', '</sub>'],
        'mng' => ['<span class="mng-tr">', '</span>'],
    ];
    static $ALIAS = ['em' => 'i', 'strong' => 'b'];

    $parts = preg_split('/(\x{E000}\d+\x{E001}|<\/?[a-zA-Z][a-zA-Z0-9]*\b[^>]*>)/u', $s, -1,
                        PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
    $toks = [];
    foreach ($parts as $p) {
        if (preg_match('/^\x{E000}(\d+)\x{E001}$/u', $p, $m)) {
            $toks[] = ['h', $ph[(int)$m[1]]];
        } elseif (preg_match('/^<(\/?)([a-zA-Z][a-zA-Z0-9]*)\b[^>]*>$/', $p, $m)) {
            $name   = strtolower($m[2]);
            $toks[] = ['t', $ALIAS[$name] ?? $name, $m[1] === '/'];
        } else {
            $toks[] = ['x', $p];
        }
    }

    $out = ''; $stack = []; $started = false; $n = count($toks);
    for ($i = 0; $i < $n; $i++) {
        $t = $toks[$i];
        if ($t[0] === 'h') { $out .= $t[1]; $started = true; continue; }
        if ($t[0] === 'x') {
            $txt  = html_entity_decode($t[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $out .= linkRefs(h($txt), $gid);
            if (trim($txt) !== '') $started = true;
            continue;
        }
        [, $name, $close] = $t;
        if ($name === 'br') { $out .= '<br>'; continue; }
        if ($name === 'p')  { if (!$close && $started) $out .= '<br>'; continue; }
        if ($name === 'hr') { $out .= '<hr class="po-hr">'; continue; }
        if (!isset($INLINE[$name])) continue;           // unknown tag: drop

        if (!$close) { $stack[] = $name; $out .= $INLINE[$name][0]; continue; }

        $keys = array_keys($stack, $name, true);
        if (!$keys) {
            // Stray close: treat as an opener when the next tag of this kind is also a close
            for ($j = $i + 1; $j < $n; $j++) {
                if ($toks[$j][0] === 't' && $toks[$j][1] === $name) break;
            }
            if ($j < $n && $toks[$j][2]) { $stack[] = $name; $out .= $INLINE[$name][0]; }
            continue;
        }
        $pos    = end($keys);
        $reopen = array_splice($stack, $pos + 1);
        foreach (array_reverse($reopen) as $r) $out .= $INLINE[$r][1];
        array_pop($stack);
        $out .= $INLINE[$name][1];
        foreach ($reopen as $r) { $stack[] = $r; $out .= $INLINE[$r][0]; }
    }
    foreach (array_reverse($stack) as $r) $out .= $INLINE[$r][1];
    return $out;
}

/** Turn §123 / § 123 / §. 123 / §§ 12, 13 in already-escaped text into links. */
function linkRefs(string $esc, int $gid): string {
    if (!str_contains($esc, '§')) return $esc;
    $link = function (string $num) use ($gid): array {
        $tail = '';
        if (!refExists($gid, $num) && preg_match('/^(\d+)([a-z])$/', $num, $m) && refExists($gid, $m[1])) {
            [$num, $tail] = [$m[1], $m[2]];
        }
        if (refExists($gid, $num)) {
            $ids  = gdata()['refIdx'][$gid][$num];
            $href = entryUrl(gdata()['entries'][$ids[0]]);
            return ['<a class="para-ref" href="' . h($href) . '">' . h($num) . '</a>', $tail];
        }
        return ['<span class="para-ref missing" title="not in this grammar">' . h($num) . '</span>', $tail];
    };
    return preg_replace_callback(
        '/(§§?)\s*\.?\s*(\d+[a-z]?)((?:\s*(?:,|–|-|and|und|u\.)\s*\d+[a-z]?\b)*)/u',
        function ($m) use ($link) {
            [$a, $tail] = $link($m[2]);
            $out = '<span class="para-ref-sign">' . $m[1] . '</span>&thinsp;' . $a . h($tail);
            if ($m[1] === '§§' && $m[3] !== '') {
                $out .= preg_replace_callback('/\d+[a-z]?/', fn($x) => implode('', $link($x[0])), $m[3]);
            } else {
                $out .= $m[3];
            }
            return $out;
        },
        $esc
    );
}

/** Paragraph list of an entry, dropping a first paragraph that only repeats the heading. */
function entryParagraphs(array $e): array {
    $paras = $e['paras'];
    if (count($paras) > 1) {
        $norm  = fn($s) => rtrim(mb_strtolower(trim($s)), '. :');
        $first = $norm($e['plain'][0] ?? '');
        $cands = array_map($norm, array_merge($e['parts'], [$e['heading'], $e['ti'], $e['ti2']]));
        if ($first !== '' && in_array($first, $cands, true)) array_shift($paras);
    }
    return $paras;
}

function renderCrossRefs(array $entry): void {
    if (!$entry['xr']) return;
    $all  = gdata()['entries'];
    $rows = [];
    foreach ($entry['xr'] as [$oid, $note]) {
        if (!isset($all[$oid])) continue;
        $o  = $all[$oid];
        $gi = grammarInfo($o['gid']);
        $rows[] = [$gi['year'] ?? 0, $o['seq'], $o, $gi, $note];
    }
    if (!$rows) return;
    usort($rows, fn($a, $b) => $a[0] <=> $b[0] ?: $a[1] <=> $b[1]);
    echo '<div class="crossref-box"><p class="crossref-box-title">See also in other grammars</p><ul>';
    foreach ($rows as [, , $o, $gi, $note]) {
        echo '<li><a class="cr-ref" href="' . h(entryUrl($o)) . '">§&thinsp;' . h($o['ref']) . '</a>';
        echo '<span class="cr-grammar">' . h($gi['author']) . ($gi['year'] ? ' ' . (int)$gi['year'] : '') . '</span>';
        echo '<span class="cr-label">' . h($o['label']) . '</span>';
        if ($note !== '') echo '<span class="cr-note">— ' . h($note) . '</span>';
        echo '</li>';
    }
    echo '</ul></div>';
}

// ── Queries ──────────────────────────────────────────────────────
function getEntriesBySection(string $section, int $gid): array {
    $parts = array_values(array_filter(array_map('trim', explode(' - ', $section)), 'strlen'));
    $depth = count($parts);
    if ($depth === 0) return [];
    $all = gdata()['entries'];
    $out = [];
    foreach (gdata()['order'][$gid] ?? [] as $id) {
        $e = $all[$id];
        $ok = $e['g'] === $parts[0]
           && ($depth < 2 || $e['s'] === $parts[1])
           && ($depth < 3 || $e['ss'] === $parts[2]);
        if ($ok) $out[] = $e;
    }
    return $out;
}

/** Split a query into terms; "quoted phrases" stay together. */
function parseQuery(string $q, bool $exact): array {
    preg_match_all('/"([^"]+)"|(\S+)/u', $q, $mm, PREG_SET_ORDER);
    $terms = [];
    foreach ($mm as $m) {
        $t = ($m[1] ?? '') !== '' ? $m[1] : $m[2];
        $t = $exact ? trim($t) : trim(foldStr($t));
        if ($t !== '' && $t !== '§') $terms[] = $t;
    }
    return array_values(array_unique($terms));
}

/**
 * All terms must occur (title, text, romanisation or Mongolian script).
 * Ranked: title hits first, then frequency, then book order.
 */
function searchEntries(array $terms, ?int $gid, bool $exact): array {
    if (!$terms) return ['total' => 0, 'hits' => []];
    $D    = gdata();
    $gids = $gid !== null ? [$gid] : array_keys($D['grammars']);
    $hits = []; $seq = 0;
    foreach ($gids as $g) {
        foreach ($D['order'][$g] ?? [] as $id) {
            $e  = $D['entries'][$id];
            $hT = $exact ? $e['rawT'] : $e['hayT'];
            $hB = $exact ? $e['rawB'] : $e['hayB'];
            $score = 0;
            foreach ($terms as $t) {
                $inT = str_contains($hT, $t);
                $cnt = substr_count($hB, $t);
                if (!$inT && !$cnt) continue 2;
                $score += ($inT ? 100 : 0) + min($cnt, 25);
            }
            $hits[] = [$id, $score, $seq++];
        }
    }
    usort($hits, fn($a, $b) => $b[1] <=> $a[1] ?: $a[2] <=> $b[2]);
    return ['total' => count($hits), 'hits' => array_column(array_slice($hits, 0, SEARCH_LIMIT), 0)];
}

/** Escaped snippet around the first match, with all terms wrapped in <mark>. */
function makeSnippet(array $e, array $terms, bool $exact, int $len = 220): string {
    $src = '';
    foreach ($e['plain'] as $p) {
        $hay = $exact ? $p : foldStr($p);
        foreach ($terms as $t) {
            if (str_contains($hay, $t)) { $src = $p; break 2; }
        }
    }
    if ($src === '') {
        foreach ($e['plain'] as $p) if (trim($p) !== '') { $src = $p; break; }
    }
    if ($src === '') return '';

    if ($exact) {
        $chars = mb_str_split($src);
        $f     = $src;
        $map   = range(0, max(0, count($chars) - 1));
    } else {
        [$f, $map, $chars] = foldWithMap($src);
    }
    // ranges of matches in original char offsets
    $ranges = [];
    foreach ($terms as $t) {
        $tl = mb_strlen($t); $off = 0;
        while (($p = mb_strpos($f, $t, $off)) !== false) {
            $ranges[] = [$map[$p], $map[$p + $tl - 1] + 1];
            $off = $p + max(1, $tl);
        }
    }
    sort($ranges);
    $total = count($chars);
    $start = $ranges ? max(0, $ranges[0][0] - 60) : 0;
    if ($start > 0) {                       // snap to a word boundary
        $sp = array_search(' ', array_slice($chars, $start, 20, true), true);
        if ($sp !== false) $start = $sp + 1;
    }
    $end = min($total, $start + $len);

    $html = $start > 0 ? '… ' : '';
    $pos  = $start;
    foreach ($ranges as [$a, $b]) {
        if ($b <= $pos || $a >= $end) continue;
        $a = max($a, $pos); $b = min($b, $end);
        $html .= h(implode('', array_slice($chars, $pos, $a - $pos)));
        $html .= '<mark>' . h(implode('', array_slice($chars, $a, $b - $a))) . '</mark>';
        $pos = $b;
    }
    $html .= h(implode('', array_slice($chars, $pos, $end - $pos)));
    return $html . ($end < $total ? ' …' : '');
}

// ── Dispatch ──────────────────────────────────────────────────────
$gid       = currentGrammarId();
$G         = grammarInfo($gid);
$grammarSlug = $G['slug'];
$grammars  = gdata()['grammars'];
$navGroups = gdata()['nav'][$gid] ?? [];
$hasGrammarParam = isset($_GET['grammar']) && isset(gdata()['slugs'][(string)$_GET['grammar']]);

$query   = isset($_GET['q'])       ? trim((string)$_GET['q'])       : '';
$ref     = isset($_GET['ref'])     ? trim((string)$_GET['ref'])     : '';
$section = isset($_GET['section']) ? trim((string)$_GET['section']) : '';
$scopeAll = ($_GET['scope'] ?? '') === 'all' && count($grammars) > 1;
$exact    = !empty($_GET['exact']);

$currentEntry   = null;
$sectionEntries = [];
$searchTerms    = [];
$searchTotal    = 0;
$searchResults  = [];
$jumpEntry      = null;
$prevEntry      = null;
$nextEntry      = null;
$notFound       = false;

if ($ref !== '') {
    $ids = gdata()['refIdx'][$gid][$ref] ?? [];
    if ($ids) {
        $want = (int)($_GET['id'] ?? 0);
        $id   = in_array($want, $ids, true) ? $want : $ids[0];
        $currentEntry = gdata()['entries'][$id];
        $ord = gdata()['order'][$gid];
        $s   = $currentEntry['seq'];
        $prevEntry = $s > 0 ? gdata()['entries'][$ord[$s - 1]] : null;
        $nextEntry = $s < count($ord) - 1 ? gdata()['entries'][$ord[$s + 1]] : null;
    } else {
        $notFound = true;
    }
} elseif ($section !== '') {
    $sectionEntries = getEntriesBySection($section, $gid);
    if (!$sectionEntries) $notFound = true;
} elseif ($query !== '') {
    $searchTerms = parseQuery($query, $exact);
    $res = searchEntries($searchTerms, $scopeAll ? null : $gid, $exact);
    $searchTotal   = $res['total'];
    $searchResults = array_map(fn($id) => gdata()['entries'][$id], $res['hits']);
    if (preg_match('/^§?\s*(\d+[a-z]?)$/u', $query, $m) && refExists($gid, $m[1])) {
        $jumpEntry = gdata()['entries'][gdata()['refIdx'][$gid][$m[1]][0]];
    }
}

function anchorId(string $label): string {
    return trim(preg_replace('/[^a-z0-9]+/', '-', mb_strtolower(trim($label))), '-') ?: 'x';
}
function isUnder(string $active, string $prefix): bool {
    return $active === $prefix || str_starts_with($active, $prefix . ' - ');
}

$activeSection = '';
if ($currentEntry)       $activeSection = implode(' - ', $currentEntry['parts']);
elseif ($section !== '') $activeSection = $section;

$pageTitle = 'Mongolian Grammar — ' . $G['author'];
if ($currentEntry)       $pageTitle .= ' · §' . $currentEntry['ref'] . ' ' . $currentEntry['heading'];
elseif ($section !== '') $pageTitle .= ' · ' . $section;
elseif ($query !== '')   $pageTitle .= ' · ' . $query;
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($pageTitle) ?></title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet"
      href="https://fonts.googleapis.com/css2?family=EB+Garamond:ital,wght@0,400;0,500;0,600;1,400&family=Noto+Serif:ital,wght@0,400;0,600;1,400&family=Noto+Sans+Mongolian&display=swap">
<style>
  :root {
      --paper:     #ffffff;
      --paper-2:   #f2f6fb;
      --ink:       #0f2747;
      --ink-soft:  #51678a;
      --rule:      #c4d4e6;
      --accent:    #1c4f8b;
      --accent-2:  #4a8bc4;
      --highlight: #dfeaf6;
  }
  * { box-sizing: border-box; }
  html, body { margin: 0; padding: 0; }
  body {
      background: var(--paper);
      color: var(--ink);
      font-family: "Noto Serif", Georgia, serif;
      font-size: 16px;
      line-height: 1.55;
      min-height: 100vh;
  }

  /* ── Masthead ── */
  .masthead {
      border-bottom: 1px solid var(--rule);
      background: var(--paper-2);
      padding: 1.4rem 0 1.2rem;
  }
  .masthead-inner {
      max-width: 1000px; margin: 0 auto; padding: 0 1.5rem;
      display: flex; align-items: center; gap: 1.6rem; flex-wrap: wrap;
  }
  .brand {
      display: flex; align-items: center; gap: .9rem;
      text-decoration: none; color: inherit;
  }
  .soyombo { height: 68px; width: auto; flex-shrink: 0; display: block; }
  .brand-text {
      font-family: "EB Garamond", serif;
      font-size: 1.35rem; line-height: 1.15;
      font-weight: 500; color: var(--ink);
  }
  .brand-sub {
      display: block; font-style: italic; font-weight: 400;
      font-size: .92em; color: var(--ink-soft);
  }
  .search-form {
      flex: 1; min-width: 260px;
      display: flex; gap: .5rem;
      background: #fff; border: 1px solid var(--rule);
      border-radius: 2px; padding: .25rem .25rem .25rem .8rem;
  }
  .search-form input[type=search] {
      flex: 1; border: 0; outline: 0; background: transparent;
      font: inherit; font-size: 1.05rem; padding: .35rem 0; color: var(--ink);
  }
  .search-form button {
      border: 0; background: var(--accent); color: #fff;
      font: inherit; font-weight: 600; letter-spacing: .04em;
      padding: .45rem 1.1rem; cursor: pointer;
      text-transform: uppercase; font-size: .78rem;
      border-radius: 1px; transition: background .15s;
  }
  .search-form button:hover { background: #143d6e; }

  /* ── Masthead user controls ── */
  .mast-user {
      display: flex; align-items: center; gap: .85rem;
      flex-shrink: 0;
      font-family: "EB Garamond", serif; font-size: .97rem;
  }
  .mast-home-link {
      display: inline-flex; align-items: center; gap: .25rem;
      color: var(--ink-soft); font-family: "EB Garamond", serif;
      font-size: .95rem; text-decoration: none;
      border-bottom: 1px dotted var(--rule);
      transition: color .12s;
  }
  .mast-home-link:hover { color: var(--accent); border-color: var(--accent); }
  .mast-username { color: var(--ink-soft); font-style: italic; }
  .mast-logout {
      color: var(--ink-soft); text-decoration: none;
      border-bottom: 1px dotted var(--rule); transition: color .12s;
  }
  .mast-logout:hover { color: var(--accent); border-color: var(--accent); }

  /* ── Masthead sign-in dropdown ── */
  .mast-login-wrap { position: relative; }
  .mast-signin-btn {
      border: 1px solid var(--rule); background: transparent;
      color: var(--ink-soft);
      font-family: "EB Garamond", serif; font-size: .97rem; font-style: italic;
      padding: .3rem .7rem; cursor: pointer; border-radius: 2px;
      transition: color .12s, border-color .12s, background .12s;
  }
  .mast-signin-btn:hover,
  .mast-signin-btn[aria-expanded="true"] {
      color: var(--accent); border-color: var(--accent);
      background: rgba(28,79,139,.05);
  }
  .signin-dropdown {
      position: absolute; top: calc(100% + .5rem); right: 0;
      width: 240px; background: #fff; border: 1px solid var(--rule);
      border-radius: 3px; box-shadow: 0 4px 20px rgba(15,39,71,.12);
      padding: 1.1rem 1.1rem .9rem; z-index: 200;
  }
  .signin-dropdown[hidden] { display: none; }
  .signin-field { margin-bottom: .7rem; }
  .signin-field label {
      display: block; font-size: .7rem; font-weight: 600;
      letter-spacing: .1em; text-transform: uppercase;
      color: var(--ink-soft); margin-bottom: .25rem;
      font-style: normal; font-family: "EB Garamond", serif;
  }
  .signin-field input {
      width: 100%; border: 1px solid var(--rule);
      padding: .4rem .6rem; font: inherit; font-size: .95rem;
      background: var(--paper); border-radius: 2px; transition: border-color .12s;
  }
  .signin-field input:focus { outline: none; border-color: var(--accent); }
  .signin-submit {
      width: 100%; margin-top: .2rem;
      border: 0; background: var(--accent); color: #fff;
      font: inherit; font-weight: 600; letter-spacing: .05em;
      padding: .45rem .8rem; cursor: pointer;
      text-transform: uppercase; font-size: .76rem;
      border-radius: 2px; transition: background .15s;
  }
  .signin-submit:hover { background: #143d6e; }
  .signin-error {
      background: #fdf3f3; border-left: 2px solid #b04545;
      padding: .35rem .6rem; font-size: .85rem;
      color: #b04545; margin-bottom: .7rem; border-radius: 1px;
  }

  /* ── Page shell ── */
  .page-shell {
      max-width: 1060px; margin: 0 auto; padding: 0 1.5rem;
      display: grid;
      grid-template-columns: 200px 1fr;
      gap: 2.5rem;
      align-items: start;
  }

  /* ── Left nav ── */
  .dict-nav {
      position: sticky; top: 1.75rem;
      padding-top: 2rem;
      max-height: calc(100vh - 3.5rem);
      overflow-y: auto;
  }
  .dict-nav-title {
      font-family: "EB Garamond", serif;
      font-size: .68rem; font-weight: 600;
      letter-spacing: .14em; text-transform: uppercase;
      color: var(--ink-soft); margin: 0 0 .6rem .1rem;
  }

  /* Accordion group */
  .nav-group { margin: 0 0 .15rem; }
  .nav-group-btn {
      width: 100%; text-align: left;
      background: none; border: none; border-left: 1px solid var(--rule);
      padding: .32rem .5rem .32rem .72rem;
      font-family: "EB Garamond", serif; font-size: .94rem; font-weight: 600;
      color: var(--ink); cursor: pointer; display: flex;
      align-items: center; justify-content: space-between;
      transition: background .12s, color .12s;
      line-height: 1.3;
      text-decoration: none;
  }
  .nav-group-btn:hover { background: rgba(255,255,255,.45); color: var(--accent); }
  .nav-group-btn.has-active { color: var(--accent); border-left-color: var(--accent); }
  .nav-group-arrow {
      font-size: .7em; margin-left: .4em; flex-shrink: 0;
      transition: transform .18s; display: inline-block;
  }
  .nav-group-btn[aria-expanded="true"] .nav-group-arrow { transform: rotate(90deg); }

  /* Subgroup list */
  .nav-sub {
      list-style: none; padding: 0; margin: 0;
      border-left: 1px solid var(--rule);
      overflow: hidden;
  }
  .nav-sub[hidden] { display: none; }
  .nav-sub li { margin: 0; }
  .nav-sub li a {
      display: block;
      padding: .24rem .55rem .24rem 1.1rem;
      font-family: "EB Garamond", serif; font-size: .88rem;
      color: var(--ink-soft); text-decoration: none;
      border-left: 2px solid transparent; margin-left: -1px;
      transition: color .12s, border-color .12s, background .12s;
      line-height: 1.3;
  }
  .nav-sub li a:hover {
      color: var(--ink); border-left-color: var(--rule);
      background: rgba(255,255,255,.45);
  }
  .nav-sub li a.active {
      color: var(--accent); font-weight: 500;
      border-left-color: var(--accent);
      background: rgba(28,79,139,.06);
  }

  /* ── Sub-accordion (level 2 → level 3) ── */
  .nav-sub-group { margin: 0; }
  .nav-sub-btn {
      display: flex; align-items: center; justify-content: space-between;
      width: 100%; padding: .24rem .45rem .24rem 1.1rem;
      font-family: "EB Garamond", serif; font-size: .88rem;
      color: var(--ink-soft); text-decoration: none;
      border-left: 2px solid transparent; margin-left: -1px;
      transition: color .12s, border-color .12s, background .12s;
      line-height: 1.3;
  }
  .nav-sub-btn:hover {
      color: var(--ink); border-left-color: var(--rule);
      background: rgba(255,255,255,.45);
  }
  .nav-sub-btn.has-active {
      color: var(--accent); font-weight: 500;
      border-left-color: var(--accent);
  }
  .nav-sub-btn[aria-expanded="true"] .nav-group-arrow { transform: rotate(90deg); }
  .nav-subsub {
      list-style: none; padding: 0; margin: 0;
      border-left: 1px solid var(--rule);
  }
  .nav-subsub[hidden] { display: none; }
  .nav-subsub li a {
      display: block;
      padding: .2rem .45rem .2rem 1.5rem;
      font-family: "EB Garamond", serif; font-size: .84rem;
      color: var(--ink-soft); text-decoration: none;
      border-left: 2px solid transparent; margin-left: -1px;
      transition: color .12s, border-color .12s, background .12s;
      line-height: 1.25;
  }
  .nav-subsub li a:hover {
      color: var(--ink); border-left-color: var(--rule);
      background: rgba(255,255,255,.45);
  }
  .nav-subsub li a.active {
      color: var(--accent); font-weight: 500;
      border-left-color: var(--accent);
      background: rgba(28,79,139,.06);
  }
  /* Top-level-only items (no subgroup) */
  .nav-top-item {
      border-left: 1px solid var(--rule);
  }
  .nav-top-item a {
      display: block;
      padding: .32rem .5rem .32rem .72rem;
      font-family: "EB Garamond", serif; font-size: .94rem; font-weight: 600;
      color: var(--ink); text-decoration: none;
      border-left: 2px solid transparent; margin-left: -1px;
      transition: color .12s, border-color .12s, background .12s;
      line-height: 1.3;
  }
  .nav-top-item a:hover { color: var(--accent); background: rgba(255,255,255,.45); }
  .nav-top-item a.active {
      color: var(--accent); border-left-color: var(--accent);
      background: rgba(28,79,139,.06);
  }
  .dict-nav .nav-count {
      font-size: .72em; font-style: italic; font-weight: 400;
      color: var(--ink-soft); margin-left: .3em; letter-spacing: 0;
  }
  html { scroll-behavior: smooth; }

  /* ── Content area ── */
  main {
      min-width: 0; margin: 2rem 0 4rem; padding: 0;
  }

  /* ── Backlink ── */
  .backlink {
      font-family: "EB Garamond", serif; font-style: italic;
      font-size: .95rem; color: var(--ink-soft); text-decoration: none;
      display: inline-block; margin-bottom: 1.2rem;
  }
  .backlink:hover { color: var(--accent); }

  /* ── Landing ── */
  .landing h2 {
      font-family: "EB Garamond", serif; font-weight: 500;
      font-size: 1.4rem; margin: 0 0 .75rem; color: var(--ink);
  }
  .landing p { color: var(--ink-soft); }
  .landing .intro-box {
      margin-top: 1rem; padding: 1rem 1.25rem;
      background: #fff; border-left: 3px solid var(--accent);
      border-radius: 2px;
  }

  /* ── Search results ── */
  .results-header {
      font-family: "EB Garamond", serif; font-style: italic;
      font-size: 1rem; color: var(--ink-soft);
      border-bottom: 1px solid var(--rule);
      padding-bottom: .5rem; margin-bottom: .75rem;
      display: flex; justify-content: space-between; align-items: baseline;
  }
  .results-header .count { font-size: .85rem; }
  .result-list { list-style: none; padding: 0; margin: 0; }
  .result-list li a {
      display: block;
      padding: .6rem .25rem; border-bottom: 1px dotted var(--rule);
      color: inherit; text-decoration: none; transition: background .12s;
  }
  .result-list li a:hover { background: rgba(255,255,255,.55); }
  .result-ref {
      font-family: "Courier New", monospace; font-size: .8rem;
      color: var(--accent); margin-right: .6em;
  }
  .result-title {
      font-family: "EB Garamond", serif; font-size: 1.05rem;
      color: var(--ink-soft); font-style: italic;
  }
  .result-snippet {
      font-size: .9rem; color: var(--ink-soft);
      margin-top: .2rem; line-height: 1.45;
  }
  .result-snippet em { background: var(--highlight); font-style: normal; padding: 0 .15em; }
  .no-results { font-style: italic; color: var(--ink-soft); padding: 1.5rem 0; }

  /* ── Subgroup anchor headings (group-level browse) ── */
  .subgroup-anchor {
      font-family: "EB Garamond", serif; font-weight: 500;
      font-size: 1.15rem; color: var(--ink);
      border-top: 1px solid var(--rule);
      margin: 2rem 0 1rem; padding-top: 1rem;
      scroll-margin-top: 2rem;
  }
  .subgroup-anchor:first-of-type { border-top: none; margin-top: 0; }

  .subsubgroup-anchor {
      font-family: "EB Garamond", serif; font-weight: 500;
      font-size: 1rem; color: var(--ink-soft);
      font-style: italic;
      border-top: 1px dotted var(--rule);
      margin: 1.4rem 0 .75rem; padding-top: .75rem;
      scroll-margin-top: 2rem;
  }

  /* ── Section browse ── */
  .section-header {
      border-top: 3px double var(--ink);
      border-bottom: 1px solid var(--rule);
      padding: 1rem 0 .85rem; margin-bottom: 1.5rem;
  }
  .section-header h1 {
      font-family: "EB Garamond", serif; font-weight: 500;
      font-size: 1.55rem; margin: 0; color: var(--ink);
  }
  .section-header .section-count {
      font-family: "EB Garamond", serif; font-style: italic;
      font-size: .9rem; color: var(--ink-soft); margin-top: .3rem;
  }

  /* ── Prev/Next paragraph navigation ── */
  .para-nav {
      display: flex; justify-content: space-between; align-items: center;
      gap: 1rem; padding: .5rem .7rem;
      margin-bottom: .9rem; background: var(--paper-2);
      border: 1px solid var(--rule); border-radius: 2px;
      font-family: "EB Garamond", serif; font-size: .95rem;
  }
  .para-nav a {
      display: flex; align-items: baseline; gap: .4rem;
      color: var(--accent); text-decoration: none; transition: color .12s;
      max-width: 44%;
  }
  .para-nav a:hover { color: #143d6e; }
  .para-nav .nav-arrow { flex-shrink: 0; }
  .para-nav .nav-ref {
      font-family: "Courier New", monospace; font-size: .78rem;
      color: var(--ink-soft); flex-shrink: 0;
  }
  .para-nav .nav-label {
      font-style: italic; color: var(--ink-soft);
      white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
  }
  .para-nav a.nav-next { margin-left: auto; text-align: right; flex-direction: row-reverse; }

  /* ── Single paragraph / section entry ── */
  .po-entry {
      margin: 0 0 2.2rem;
      padding: 0 0 1.6rem;
      border-bottom: 1px solid var(--rule);
  }
  .po-entry:last-child { border-bottom: none; }

  .po-head {
      border-top: 3px double var(--ink);
      border-bottom: 1px solid var(--rule);
      padding: 1rem 0 .85rem; margin-bottom: 1.2rem;
  }
  .po-head .po-ref {
      font-family: "Courier New", monospace; font-size: .78rem;
      color: var(--ink-soft); margin-bottom: .3rem;
  }
  .po-head .po-breadcrumb {
      font-family: "EB Garamond", serif; font-style: italic;
      font-size: .88rem; color: var(--ink-soft);
      display: flex; flex-wrap: wrap; gap: 0 .3em; align-items: baseline;
  }
  .po-head .bc-sep { color: var(--rule); }
  .po-head .bc-part { color: var(--ink-soft); }
  .po-head .bc-part a {
      color: inherit; text-decoration: none;
      border-bottom: 1px dotted var(--rule);
      transition: color .12s, border-color .12s;
  }
  .po-head .bc-part a:hover { color: var(--accent); border-color: var(--accent); }
  .po-head .bc-last { color: var(--ink); font-style: normal; font-weight: 500; }

  /* Section entry header (smaller, used when listing multiple entries) */
  .po-entry-head {
      display: flex; align-items: baseline; gap: .7em;
      margin-bottom: .7rem;
  }
  .po-entry-ref {
      font-family: "Courier New", monospace; font-size: .78rem;
      color: var(--accent); flex-shrink: 0;
  }
  .po-entry-breadcrumb {
      font-family: "EB Garamond", serif; font-style: italic;
      font-size: .88rem; color: var(--ink-soft);
  }
  .po-entry-breadcrumb a {
      color: var(--accent); text-decoration: none;
      border-bottom: 1px dotted var(--rule);
      transition: color .12s;
  }
  .po-entry-breadcrumb a:hover { color: #143d6e; }

  /* ── Paragraphs ── */
  .po-para {
      margin: 0 0 .85rem;
      line-height: 1.7;
      font-size: .985rem;
  }
  .po-para:last-child { margin-bottom: 0; }

  /* Mongolian script within a paragraph */
  .mng-script {
      font-family: "Mongolian Baiti", serif;
      font-size: 1.55em;
      writing-mode: vertical-lr;
      -webkit-writing-mode: vertical-lr;
      display: inline-block;
      line-height: 1.05;
      vertical-align: middle;
      color: var(--ink);
      margin: 0 .15em;
  }

  /* Multi-word Mongolian: each word is its own vertical column */
  .mng-script.mng-multi {
      writing-mode: horizontal-tb;
      -webkit-writing-mode: horizontal-tb;
      display: inline-flex;
      flex-direction: row;
      align-items: flex-start;
      vertical-align: middle;
      gap: .1em;
  }
  .mng-word {
      writing-mode: vertical-lr;
      -webkit-writing-mode: vertical-lr;
      display: inline-block;
      line-height: 1.05;
  }

  /* Italic text within paragraphs */
  em.para-em {
      font-style: italic;
  }

  /* Transcript after Mongolian script */
  .mng-tr {
      font-family: "EB Garamond", serif;
      font-style: italic; font-size: 1em;
      color: var(--accent);
  }

  /* Romanization immediately after Mongolian script span */
  em.mng-rom {
      font-family: "EB Garamond", serif;
      font-style: italic; font-size: 1em;
      color: var(--ink);
  }

  .po-table {
      border-collapse: collapse;
      margin: .6rem 0 .8rem;
      font-size: .93rem;
      width: auto;
      max-width: 100%;
  }
  .po-table th, .po-table td {
      border: 1px solid var(--rule);
      padding: .3rem .65rem;
      text-align: left;
      vertical-align: top;
      line-height: 1.45;
  }
  .po-table th {
      background: var(--paper-2);
      font-family: "EB Garamond", serif;
      font-weight: 600;
      font-size: .88rem;
      letter-spacing: .03em;
      color: var(--ink);
  }
  .po-table tr:nth-child(even) td { background: rgba(233,241,250,.45); }

  /* Cross-reference links §NNN */
  a.para-ref {
      font-family: "Courier New", monospace; font-size: .82em;
      color: var(--accent-2); text-decoration: none;
      border-bottom: 1px dotted var(--accent-2);
      transition: color .12s;
  }
  a.para-ref:hover { color: var(--accent); border-color: var(--accent); }

  /* ── Inline images ── */
  .po-figure {
      display: block;
      margin: .9rem 0 1rem;
      text-align: center;
  }
  .po-img {
      max-width: 100%;
      height: auto;
      border: 1px solid var(--rule);
      border-radius: 2px;
      box-shadow: 0 1px 4px rgba(15,39,71,.08);
  }
  .po-figcaption {
      font-family: "EB Garamond", serif;
      font-style: italic;
      font-size: .88rem;
      color: var(--ink-soft);
      margin-top: .35rem;
  }

  /* ── Alert ── */
  .alert {
      padding: 1rem 1.25rem; background: #fff;
      border-left: 3px solid var(--accent);
      font-style: italic; color: var(--ink-soft);
  }

  /* ── Grammar switcher ── */
  .grammar-switcher {
      display: flex; flex-direction: column; gap: .25rem; align-items: flex-start;
  }
  .gsw-pill {
      font-family: "EB Garamond", serif; font-size: .82rem; font-style: italic;
      color: var(--ink-soft); text-decoration: none;
      border: 1px solid var(--rule); border-radius: 20px;
      padding: .2rem .7rem; transition: all .15s;
      white-space: nowrap;
  }
  .gsw-pill:hover { color: var(--accent); border-color: var(--accent); }
  .gsw-pill.active { background: var(--accent); color: #fff; border-color: var(--accent); }
  .gsw-year { font-style: normal; font-size: .85em; opacity: .8; }

  /* ── Grammar listing (landing) ── */
  .grammar-cards { display: grid; gap: 1rem; margin-top: 1.25rem; }
  .grammar-card {
      border: 1px solid var(--rule); border-radius: 3px;
      padding: .9rem 1.15rem; background: #fff;
      text-decoration: none; color: inherit; display: block;
      transition: border-color .15s, box-shadow .15s;
  }
  .grammar-card:hover { border-color: var(--accent-2); box-shadow: 0 2px 8px rgba(28,79,139,.08); }
  .grammar-card-title {
      font-family: "EB Garamond", serif; font-size: 1.1rem;
      font-weight: 500; color: var(--ink); margin: 0 0 .2rem;
  }
  .grammar-card-meta {
      font-family: "EB Garamond", serif; font-style: italic;
      font-size: .88rem; color: var(--ink-soft);
  }
  .grammar-card-count {
      font-size: .8rem; color: var(--ink-soft); margin-top: .25rem;
  }

  /* ── Responsive ── */
  @media (max-width: 720px) {
      .page-shell { grid-template-columns: 1fr; gap: 0; padding: 0 1rem; }
      .dict-nav {
          position: static; max-height: none;
          padding-top: 1rem; border-bottom: 1px solid var(--rule);
          padding-bottom: .75rem; margin-bottom: .25rem;
          overflow-y: visible;
      }
      .nav-group-btn, .nav-top-item a {
          font-size: .83rem;
      }
      .nav-sub li a { font-size: .8rem; }
  }
  @media (max-width: 540px) {
      .masthead-inner { gap: 1rem; }
      .soyombo { height: 54px; }
      .brand-text { font-size: 1.15rem; }
      .mng-script { font-size: 1.3em; }
  }
  /* ── Cross-reference box ── */
  .crossref-box {
      margin-top: 1.6rem; padding: .75rem 1rem;
      border: 1px solid var(--rule); border-left: 3px solid var(--accent-2);
      border-radius: 2px; background: var(--paper-2);
  }
  .result-list li .crossref-box { margin-top: .5rem; }
  .crossref-box-title {
      font-family: "EB Garamond", serif; font-size: .72rem; font-weight: 600;
      letter-spacing: .12em; text-transform: uppercase; color: var(--ink-soft);
      margin: 0 0 .5rem;
  }
  .crossref-box ul { list-style: none; padding: 0; margin: 0; }
  .crossref-box li {
      display: flex; gap: .6em; align-items: baseline;
      padding: .28rem 0; border-bottom: 1px dotted var(--rule);
      font-family: "EB Garamond", serif; font-size: .95rem;
  }
  .crossref-box li:last-child { border-bottom: none; }
  .crossref-box .cr-ref { font-family: "Courier New", monospace; font-size: .8em; color: var(--accent); flex-shrink: 0; }
  .crossref-box .cr-grammar { font-style: italic; font-size: .82rem; color: var(--accent-2); flex-shrink: 0; }
  .crossref-box .cr-label { color: var(--ink-soft); }
  .crossref-box .cr-note { font-style: italic; font-size: .84rem; color: var(--ink-soft); }

  /* ── Additions ── */
  .mng-script, .mng-word { font-family: "Mongolian Baiti", "Noto Sans Mongolian", serif; }
  .po-para { margin: 0 0 .85rem; line-height: 1.7; font-size: .985rem; }
  .po-head h1.po-title {
      font-family: "EB Garamond", serif; font-weight: 500;
      font-size: 1.55rem; line-height: 1.25; margin: .15rem 0 .35rem; color: var(--ink);
  }
  .po-entry-head a.po-entry-ref { text-decoration: none; }
  .po-entry-title { font-family: "EB Garamond", serif; font-size: 1.08rem; font-weight: 500; }
  .po-entry-title a { color: var(--ink); text-decoration: none; border-bottom: 1px dotted var(--rule); }
  .po-entry-title a:hover { color: var(--accent); border-color: var(--accent); }
  .po-table-wrap { overflow-x: auto; max-width: 100%; margin: .6rem 0 .8rem; }
  .po-table-wrap .po-table { margin: 0; }
  .po-table .mng-script { font-size: 1.35em; }
  .po-hr { border: 0; border-top: 1px solid var(--rule); margin: .8rem 0; }
  .para-ref-sign { color: var(--accent-2); }
  span.para-ref.missing { font-family: "Courier New", monospace; font-size: .82em; color: var(--ink-soft); }
  mark { background: #fbe9a6; color: inherit; padding: 0 .1em; border-radius: 1px; }
  .result-snippet mark { background: var(--highlight); }

  .search-wrap { flex: 1; min-width: 260px; display: flex; flex-direction: column; gap: .3rem; }
  .search-wrap .search-form { min-width: 0; }
  .search-opts {
      display: flex; gap: 1rem; flex-wrap: wrap; align-items: center;
      font-family: "EB Garamond", serif; font-size: .88rem; color: var(--ink-soft);
      padding-left: .2rem;
  }
  .search-opts label { display: inline-flex; gap: .3rem; align-items: center; cursor: pointer; }
  .search-opts input { margin: 0; accent-color: var(--accent); }
  .search-hint { font-style: italic; opacity: .8; }

  .jump-box {
      margin: 0 0 1rem; padding: .6rem .9rem; background: var(--paper-2);
      border-left: 3px solid var(--accent); font-family: "EB Garamond", serif;
  }
  .jump-box a { color: var(--accent); }
  .result-group-title {
      font-family: "EB Garamond", serif; font-size: .78rem; font-weight: 600;
      letter-spacing: .12em; text-transform: uppercase; color: var(--ink-soft);
      margin: 1.4rem 0 .3rem;
  }
  .result-grammar {
      font-family: "EB Garamond", serif; font-style: italic; font-size: .82rem;
      color: var(--accent-2); margin-right: .5em;
  }
  .section-crumbs { font-family: "EB Garamond", serif; font-style: italic; font-size: .9rem; color: var(--ink-soft); }
  .section-crumbs a { color: inherit; text-decoration: none; border-bottom: 1px dotted var(--rule); }
  .section-crumbs a:hover { color: var(--accent); border-color: var(--accent); }
  .section-toc {
      columns: 2 220px; column-gap: 2rem; list-style: none; padding: .6rem 0 .2rem; margin: 0 0 1.5rem;
      font-family: "EB Garamond", serif; font-size: .95rem; border-bottom: 1px solid var(--rule);
  }
  .section-toc li { break-inside: avoid; padding: .1rem 0; }
  .section-toc a { color: var(--accent); text-decoration: none; }
  .section-toc a:hover { text-decoration: underline; }
  .section-toc .nav-count { font-size: .78em; font-style: italic; color: var(--ink-soft); margin-left: .3em; }
  .kbd-hint { font-size: .78rem; color: var(--ink-soft); font-style: italic; text-align: center; flex: 1; }
  @media (max-width: 720px) { .kbd-hint { display: none; } }
  @media print {
      .masthead, .dict-nav, .para-nav, .backlink { display: none; }
      .page-shell { display: block; }
  }
</style>
</head>
<body>

<header class="masthead">
  <div class="masthead-inner">
    <a class="brand" href="gramm.php">
      <img class="soyombo" src="../soyombo.png" alt="" width="36" height="68">
      <span class="brand-text">Mongolian Grammar<span class="brand-sub"><?= h($G['author']) ?><?= $G['year'] ? ' · ' . (int)$G['year'] : '' ?></span></span>
    </a>
    <?php if (count($grammars) > 1): ?>
    <div class="grammar-switcher">
      <?php foreach ($grammars as $g): ?>
        <a href="<?= h('gramm.php?' . http_build_query(['grammar' => $g['slug']])) ?>"
           class="gsw-pill <?= $g['id'] === $gid ? 'active' : '' ?>">
          <?= h($g['author']) ?> <span class="gsw-year"><?= $g['year'] ? (int)$g['year'] : '' ?></span>
        </a>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <div class="search-wrap">
      <form class="search-form" method="get" action="gramm.php" role="search" id="search-form">
        <?php if ($gid !== DEFAULT_GRAMMAR): ?>
          <input type="hidden" name="grammar" value="<?= h($grammarSlug) ?>">
        <?php endif; ?>
        <input type="search" name="q" value="<?= h($query) ?>"
               placeholder="Search… ablative, γar, ᠭᠠᠷ, § 42"
               aria-label="Search the grammar"
               autocomplete="off" spellcheck="false"
               <?= ($ref === '' && $query === '' && $section === '') ? 'autofocus' : '' ?>>
        <button type="submit">Search</button>
      </form>
      <div class="search-opts">
        <?php if (count($grammars) > 1): ?>
          <label><input type="checkbox" name="scope" value="all" form="search-form" <?= $scopeAll ? 'checked' : '' ?>> all grammars</label>
        <?php endif; ?>
        <label title="Match case and diacritics exactly (otherwise γ = g, č = c, ö = o …)">
          <input type="checkbox" name="exact" value="1" form="search-form" <?= $exact ? 'checked' : '' ?>> exact
        </label>
        <span class="search-hint">"quoted phrase" · all words must occur</span>
      </div>
    </div>
    <div class="mast-user">
      <?php if ($isLoggedIn): ?>
        <span class="mast-username"><?= h($authUser) ?></span>
        <a class="mast-logout" href="gramm.php?logout=1">Sign out</a>
      <?php else: ?>
        <div class="mast-login-wrap">
          <button class="mast-signin-btn" id="signin-toggle" aria-expanded="false" aria-controls="signin-dropdown">Sign in</button>
          <div class="signin-dropdown" id="signin-dropdown" hidden>
            <?php if ($loginError !== ''): ?>
              <div class="signin-error"><?= h($loginError) ?></div>
            <?php endif; ?>
            <form method="post" action="gramm.php<?= !empty($_SERVER['QUERY_STRING']) ? '?' . h($_SERVER['QUERY_STRING']) : '' ?>">
              <div class="signin-field">
                <label for="login_user">Username</label>
                <input type="text" id="login_user" name="login_user" autocomplete="username"
                       value="<?= h((string)($_POST['login_user'] ?? '')) ?>">
              </div>
              <div class="signin-field">
                <label for="login_pass">Password</label>
                <input type="password" id="login_pass" name="login_pass" autocomplete="current-password">
              </div>
              <button type="submit" class="signin-submit">Sign in</button>
            </form>
          </div>
        </div>
      <?php endif; ?>
    </div>
  </div>
</header>

<div class="page-shell">

  <!-- ── Left sidebar nav ── -->
  <nav class="dict-nav" aria-label="Grammar sections">
    <p class="dict-nav-title">Sections</p>
    <?php foreach ($navGroups as $gLabel => $gData):
        $gLabel  = (string)$gLabel;
        $gActive = isUnder($activeSection, $gLabel);
        $hasSubs = !empty($gData['subs']);
        $gIdAttr = 'ng-' . anchorId($gLabel);
    ?>
      <?php if (!$hasSubs): ?>
        <div class="nav-top-item">
          <a href="<?= h(sectionUrl($gLabel, $gid)) ?>" class="<?= $gActive ? 'active' : '' ?>">
            <?= h($gLabel) ?><span class="nav-count">(<?= $gData['count'] ?>)</span>
          </a>
        </div>
      <?php else: ?>
        <div class="nav-group">
          <a class="nav-group-btn <?= $gActive ? 'has-active' : '' ?>"
             href="<?= h(sectionUrl($gLabel, $gid)) ?>"
             aria-expanded="<?= $gActive ? 'true' : 'false' ?>"
             aria-controls="<?= h($gIdAttr) ?>">
            <span><?= h($gLabel) ?><span class="nav-count">(<?= $gData['count'] ?>)</span></span>
            <span class="nav-group-arrow">▶</span>
          </a>
          <ul class="nav-sub" id="<?= h($gIdAttr) ?>" <?= $gActive ? '' : 'hidden' ?>>
            <?php foreach ($gData['subs'] as $sLabel => $sData):
                $sSlug      = $gLabel . ' - ' . $sLabel;
                $sActive    = isUnder($activeSection, $sSlug);
                $hasSubSubs = !empty($sData['subsubs']);
                $sIdAttr    = 'ns-' . anchorId($sSlug);
            ?>
              <?php if (!$hasSubSubs): ?>
                <li>
                  <a href="<?= h(sectionUrl($sSlug, $gid)) ?>" class="<?= $sActive ? 'active' : '' ?>">
                    <?= h((string)$sLabel) ?><span class="nav-count">(<?= $sData['count'] ?>)</span>
                  </a>
                </li>
              <?php else: ?>
                <li class="nav-sub-group">
                  <a class="nav-sub-btn <?= $sActive ? 'has-active' : '' ?>"
                     href="<?= h(sectionUrl($sSlug, $gid)) ?>"
                     aria-expanded="<?= $sActive ? 'true' : 'false' ?>"
                     aria-controls="<?= h($sIdAttr) ?>">
                    <span><?= h((string)$sLabel) ?><span class="nav-count">(<?= $sData['count'] ?>)</span></span>
                    <span class="nav-group-arrow">▶</span>
                  </a>
                  <ul class="nav-subsub" id="<?= h($sIdAttr) ?>" <?= $sActive ? '' : 'hidden' ?>>
                    <?php foreach ($sData['subsubs'] as $ssLabel => $ssData):
                        $ssSlug = $sSlug . ' - ' . $ssLabel;
                    ?>
                      <li>
                        <a href="<?= h(sectionUrl($ssSlug, $gid)) ?>" class="<?= $activeSection === $ssSlug ? 'active' : '' ?>">
                          <?= h((string)$ssLabel) ?><span class="nav-count">(<?= $ssData['count'] ?>)</span>
                        </a>
                      </li>
                    <?php endforeach; ?>
                  </ul>
                </li>
              <?php endif; ?>
            <?php endforeach; ?>
          </ul>
        </div>
      <?php endif; ?>
    <?php endforeach; ?>
  </nav>

  <main>

<?php if ($currentEntry !== null): ?>
  <!-- ── Single paragraph view ──────────────────────────────── -->
  <?php
    $e = $currentEntry;
    $backHref = $query !== ''
        ? u(['q' => $query, 'grammar' => $grammarSlug, 'scope' => $scopeAll ? 'all' : null, 'exact' => $exact ? 1 : null])
        : sectionUrl(implode(' - ', $e['parts']) ?: $e['ti'], $gid);
    $navExtra = $query !== '' ? ['q' => $query, 'exact' => $exact ? 1 : null] : [];
  ?>
  <a class="backlink" href="<?= h($backHref) ?>">← <?= $query !== '' ? 'back to results' : 'back to section' ?></a>

  <?php if ($prevEntry !== null || $nextEntry !== null): ?>
  <div class="para-nav">
    <?php if ($prevEntry !== null): ?>
      <a href="<?= h(entryUrl($prevEntry, $navExtra)) ?>" class="nav-prev" rel="prev" id="nav-prev">
        <span class="nav-arrow">←</span>
        <span class="nav-ref">§<?= h($prevEntry['ref']) ?></span>
        <span class="nav-label"><?= h($prevEntry['heading']) ?></span>
      </a>
    <?php else: ?><span></span><?php endif; ?>
    <span class="kbd-hint">← → keys</span>
    <?php if ($nextEntry !== null): ?>
      <a href="<?= h(entryUrl($nextEntry, $navExtra)) ?>" class="nav-next" rel="next" id="nav-next">
        <span class="nav-arrow">→</span>
        <span class="nav-ref">§<?= h($nextEntry['ref']) ?></span>
        <span class="nav-label"><?= h($nextEntry['heading']) ?></span>
      </a>
    <?php else: ?><span></span><?php endif; ?>
  </div>
  <?php endif; ?>

  <article class="po-article" id="po-article">
    <div class="po-head">
      <div class="po-ref">§ <?= h($e['ref']) ?></div>
      <h1 class="po-title"><?= h($e['heading']) ?></h1>
      <div class="po-breadcrumb">
        <?php
          $acc = [];
          foreach ($e['parts'] as $i => $part):
              $acc[] = $part;
              if ($i > 0): ?><span class="bc-sep"> › </span><?php endif; ?>
              <span class="bc-part"><a href="<?= h(sectionUrl(implode(' - ', $acc), $gid)) ?>"><?= h($part) ?></a></span>
        <?php endforeach; ?>
      </div>
    </div>

    <?php foreach (entryParagraphs($e) as $p): ?>
      <div class="po-para"><?= renderParagraph($p, $gid) ?></div>
    <?php endforeach; ?>
    <?php renderCrossRefs($e); ?>
  </article>

<?php elseif ($sectionEntries !== []): ?>
  <!-- ── Section browse ──────────────────────────────────────── -->
  <?php
    $secParts = array_values(array_filter(array_map('trim', explode(' - ', $section)), 'strlen'));
    $depth    = count($secParts);
    $secLast  = end($secParts);
  ?>
  <div class="section-header">
    <?php if ($depth > 1): ?>
      <div class="section-crumbs">
        <?php $acc = []; foreach (array_slice($secParts, 0, -1) as $i => $sp): $acc[] = $sp; ?>
          <?= $i > 0 ? ' › ' : '' ?><a href="<?= h(sectionUrl(implode(' - ', $acc), $gid)) ?>"><?= h($sp) ?></a>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
    <h1><?= h($secLast) ?></h1>
    <div class="section-count">
      <?= count($sectionEntries) ?> paragraph<?= count($sectionEntries) === 1 ? '' : 's' ?>
      · §&thinsp;<?= h($sectionEntries[0]['ref']) ?><?= count($sectionEntries) > 1 ? '–' . h(end($sectionEntries)['ref']) : '' ?>
    </div>
  </div>

  <?php
    // Table of contents for sections that contain sub-sections
    $toc = [];
    foreach ($sectionEntries as $se) {
        $key = $depth <= 1 ? $se['s'] : ($depth === 2 ? $se['ss'] : null);
        if ($key !== null) $toc[$key] = ($toc[$key] ?? 0) + 1;
    }
    if (count($toc) > 1):
  ?>
    <ul class="section-toc">
      <?php foreach ($toc as $label => $cnt):
          $aid = $depth <= 1 ? anchorId((string)$label) : anchorId($secParts[1] . '-' . $label); ?>
        <li><a href="#<?= h($aid) ?>"><?= h((string)$label) ?></a><span class="nav-count">(<?= $cnt ?>)</span></li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>

  <?php
  $lastSub = false; $lastSubSub = false;
  foreach ($sectionEntries as $e):
      if ($depth <= 1 && $e['s'] !== $lastSub):
          $lastSub = $e['s']; $lastSubSub = false;
          if ($e['s'] !== null): ?>
    <h2 class="subgroup-anchor" id="<?= h(anchorId($e['s'])) ?>"><?= h($e['s']) ?></h2>
  <?php   endif; endif;
      if ($depth <= 2 && $e['ss'] !== $lastSubSub):
          $lastSubSub = $e['ss'];
          if ($e['ss'] !== null): ?>
    <h3 class="subsubgroup-anchor" id="<?= h(anchorId(($e['s'] ?? '') . '-' . $e['ss'])) ?>"><?= h($e['ss']) ?></h3>
  <?php   endif; endif; ?>
    <div class="po-entry" id="p<?= h($e['ref']) ?>">
      <div class="po-entry-head">
        <a class="po-entry-ref" href="<?= h(entryUrl($e)) ?>">§ <?= h($e['ref']) ?></a>
        <span class="po-entry-title"><a href="<?= h(entryUrl($e)) ?>"><?= h($e['heading']) ?></a></span>
      </div>
      <?php foreach (entryParagraphs($e) as $p): ?>
        <div class="po-para"><?= renderParagraph($p, $gid) ?></div>
      <?php endforeach; ?>
      <?php renderCrossRefs($e); ?>
    </div>
  <?php endforeach; ?>

<?php elseif ($query !== ''): ?>
  <!-- ── Search results ─────────────────────────────────────── -->
  <div class="results-header">
    <span>Results for <em>&ldquo;<?= h($query) ?>&rdquo;</em>
      <?= $scopeAll ? 'in all grammars' : 'in ' . h($G['author']) ?><?= $exact ? ' (exact)' : '' ?></span>
    <span class="count">
      <?= $searchTotal ?> <?= $searchTotal === 1 ? 'match' : 'matches' ?>
      <?= $searchTotal > count($searchResults) ? '· showing ' . count($searchResults) : '' ?>
    </span>
  </div>

  <?php if ($jumpEntry): ?>
    <div class="jump-box">Go to <a href="<?= h(entryUrl($jumpEntry)) ?>">§&thinsp;<?= h($jumpEntry['ref']) ?> — <?= h($jumpEntry['heading']) ?></a></div>
  <?php endif; ?>

  <?php if (!$searchResults): ?>
    <p class="no-results">No paragraphs match this search.
      <?php if (!$exact && !$scopeAll && count($grammars) > 1): ?>
        Try <a href="<?= h(u(['q' => $query, 'grammar' => $grammarSlug, 'scope' => 'all'])) ?>">all grammars</a>.
      <?php endif; ?>
    </p>
  <?php else: ?>
    <ul class="result-list">
      <?php foreach ($searchResults as $e):
          $snippet = makeSnippet($e, $searchTerms, $exact); ?>
        <li>
          <a href="<?= h(entryUrl($e, ['q' => $query, 'scope' => $scopeAll ? 'all' : null, 'exact' => $exact ? 1 : null])) ?>">
            <span class="result-ref">§ <?= h($e['ref']) ?></span>
            <?php if ($scopeAll): $rg = grammarInfo($e['gid']); ?>
              <span class="result-grammar"><?= h($rg['author']) ?><?= $rg['year'] ? ' ' . (int)$rg['year'] : '' ?></span>
            <?php endif; ?>
            <span class="result-title"><?= h($e['label']) ?></span>
            <?php if ($snippet !== ''): ?>
              <div class="result-snippet"><?= $snippet ?></div>
            <?php endif; ?>
          </a>
          <?php renderCrossRefs($e); ?>
        </li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>

<?php else: ?>
  <!-- ── Landing ──────────────────────────────────────────────── -->
  <?php if ($notFound): ?>
    <p class="alert"><?= $ref !== ''
        ? '§ ' . h($ref) . ' does not exist in ' . h($G['author']) . '.'
        : 'Section “' . h($section) . '” not found.' ?></p>
  <?php endif; ?>

  <?php if (count($grammars) > 1 && !$hasGrammarParam): ?>
    <div class="landing">
      <h2>Mongolian Grammars</h2>
      <p>Select a grammar to browse its sections and paragraphs, or search all of them at once.</p>
      <div class="grammar-cards">
        <?php foreach ($grammars as $g): ?>
          <a class="grammar-card" href="<?= h('gramm.php?' . http_build_query(['grammar' => $g['slug']])) ?>">
            <div class="grammar-card-title"><?= h($g['title']) ?></div>
            <div class="grammar-card-meta"><?= h($g['author']) ?><?= $g['year'] ? ' · ' . (int)$g['year'] : '' ?></div>
            <?php if ($g['note']): ?><div class="grammar-card-meta" style="margin-top:.15rem"><?= h($g['note']) ?></div><?php endif; ?>
            <div class="grammar-card-count"><?= $g['count'] ?> paragraphs</div>
          </a>
        <?php endforeach; ?>
      </div>
    </div>
  <?php else: ?>
    <div class="landing">
      <h2><?= h($G['title']) ?></h2>
      <p><?= h($G['author']) ?><?= $G['year'] ? ' · ' . (int)$G['year'] : '' ?>.
         <?= $G['count'] ?> numbered paragraphs.<?= $G['note'] ? ' ' . h($G['note']) : '' ?></p>
      <div class="intro-box">
        <p style="margin:0 0 .5rem">Browse by section using the navigation on the left, or search for any term, romanisation or Mongolian word.
           Search ignores case and diacritics (γ = g, č = c, ö = o) unless “exact” is ticked.</p>
        <?php $firstRef = gdata()['entries'][gdata()['order'][$gid][0]] ?? null; ?>
        <?php if ($firstRef): ?>
          <p style="margin:0">Cross-references like <a class="para-ref" href="<?= h(entryUrl($firstRef)) ?>">§&thinsp;<?= h($firstRef['ref']) ?></a> are clickable throughout.</p>
        <?php endif; ?>
      </div>
    </div>
  <?php endif; ?>
<?php endif; ?>

  </main>
</div><!-- /.page-shell -->

<script>
// ── Sign-in dropdown ─────────────────────────────────────────────
(function () {
  const toggle   = document.getElementById('signin-toggle');
  const dropdown = document.getElementById('signin-dropdown');
  if (!toggle || !dropdown) return;
  toggle.addEventListener('click', function (e) {
    e.stopPropagation();
    const open = dropdown.hasAttribute('hidden');
    dropdown.toggleAttribute('hidden', !open);
    toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    if (open) { const fi = dropdown.querySelector('input'); if (fi) fi.focus(); }
  });
  document.addEventListener('click', function (e) {
    if (!dropdown.hasAttribute('hidden') && !dropdown.contains(e.target)) {
      dropdown.setAttribute('hidden', '');
      toggle.setAttribute('aria-expanded', 'false');
    }
  });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && !dropdown.hasAttribute('hidden')) {
      dropdown.setAttribute('hidden', '');
      toggle.setAttribute('aria-expanded', 'false');
      toggle.focus();
    }
  });
  <?php if ($loginError !== ''): ?>
  dropdown.removeAttribute('hidden');
  toggle.setAttribute('aria-expanded', 'true');
  <?php endif; ?>
})();

// ── Accordion nav ────────────────────────────────────────────────
(function () {
  function initAccordion(selector) {
    document.querySelectorAll(selector).forEach(function (btn) {
      var arrow = btn.querySelector('.nav-group-arrow');
      if (!arrow) return;
      arrow.addEventListener('click', function (e) {
        e.preventDefault();
        e.stopPropagation();
        var sub = document.getElementById(btn.getAttribute('aria-controls'));
        if (!sub) return;
        var expanded = btn.getAttribute('aria-expanded') === 'true';
        btn.setAttribute('aria-expanded', expanded ? 'false' : 'true');
        sub.toggleAttribute('hidden', expanded);
      });
    });
  }
  initAccordion('.nav-group-btn');
  initAccordion('.nav-sub-btn');
  // keep the active item visible in the sticky sidebar
  var nav = document.querySelector('.dict-nav');
  var act = nav && (nav.querySelector('a.active') || nav.querySelector('.has-active'));
  if (act && nav.scrollHeight > nav.clientHeight) {
    nav.scrollTop = act.offsetTop - nav.clientHeight / 3;
  }
})();

// ── Keyboard: ← / → for previous / next paragraph ────────────────
(function () {
  document.addEventListener('keydown', function (e) {
    if (e.altKey || e.ctrlKey || e.metaKey || e.shiftKey) return;
    var t = e.target;
    if (t && (t.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(t.tagName))) return;
    var id = e.key === 'ArrowLeft' ? 'nav-prev' : e.key === 'ArrowRight' ? 'nav-next' : null;
    var a = id && document.getElementById(id);
    if (a) { window.location.href = a.href; }
  });
})();

// ── Highlight search terms when arriving from the results list ──
(function () {
  var terms  = <?= json_encode(($currentEntry && $query !== '') ? parseQuery($query, $exact) : [], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
  var exact  = <?= $exact ? 'true' : 'false' ?>;
  var root   = document.getElementById('po-article');
  if (!terms.length || !root) return;

  var SPECIAL = { 'γ': 'g', 'ɣ': 'g', 'ß': 'ss', 'æ': 'ae', 'œ': 'oe', 'ı': 'i', 'ø': 'o', 'ł': 'l', 'đ': 'd', 'ħ': 'h', 'ŋ': 'n' };
  function foldChar(c) {
    if (exact) return c;
    var l = c.toLowerCase();
    if (SPECIAL[l] !== undefined) return SPECIAL[l];
    l = l.normalize('NFD').replace(/[̀-ͯ]/g, '');
    if (/[᠋-᠏​-‍­⁠]/.test(l)) return '';
    if (/[\s  ]/.test(l)) return ' ';
    return l;
  }
  var walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT, null);
  var nodes = [], n;
  while ((n = walker.nextNode())) if (n.nodeValue.trim()) nodes.push(n);

  var first = null;
  nodes.forEach(function (node) {
    var s = node.nodeValue, f = '', map = [], prevSp = false;
    var chars = Array.from(s), offs = [], o = 0;
    chars.forEach(function (ch) { offs.push(o); o += ch.length; });
    offs.push(o);
    chars.forEach(function (ch, i) {
      var fc = foldChar(ch);
      if (fc === '') return;
      if (fc === ' ') { if (prevSp) return; prevSp = true; } else prevSp = false;
      for (var k = 0; k < fc.length; k++) { f += fc[k]; map.push(i); }
    });
    var ranges = [];
    terms.forEach(function (t) {
      var p = 0, idx;
      while ((idx = f.indexOf(t, p)) !== -1) {
        ranges.push([offs[map[idx]], offs[map[idx + t.length - 1] + 1]]);
        p = idx + Math.max(1, t.length);
      }
    });
    if (!ranges.length) return;
    ranges.sort(function (a, b) { return a[0] - b[0]; });
    var frag = document.createDocumentFragment(), pos = 0;
    ranges.forEach(function (r) {
      if (r[0] < pos) return;
      frag.appendChild(document.createTextNode(s.slice(pos, r[0])));
      var m = document.createElement('mark');
      m.textContent = s.slice(r[0], r[1]);
      frag.appendChild(m);
      if (!first) first = m;
      pos = r[1];
    });
    frag.appendChild(document.createTextNode(s.slice(pos)));
    node.parentNode.replaceChild(frag, node);
  });
  if (first) first.scrollIntoView({ block: 'center' });
})();
</script>

</body>
</html>