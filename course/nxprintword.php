<?php
/**
 * Print to Word for the imathas-nx app (fork-only file): course/printlayoutword.php's job, the
 * test as a Word file the teacher edits before printing. course/nxprint.php renders the
 * questions as printlayoutword does (math as TeX, graphs as pictures), lays the versions out
 * and calls nx_word_send().
 *
 * printlayoutword.php posts its HTML to a separate pandoc web service (imathas-extras'
 * html2docx.php), because pandoc reads the files and fetches the addresses its input names.
 * Here the engine runs pandoc itself, so nothing that could make it read or fetch reaches it:
 * the HTML is cut down to plain formatting (nx_word_clean), and every picture is put into the
 * HTML as data (nx_word_image), the site's own files read from disk and others fetched here
 * from public addresses only. A picture that can't be had becomes its description in brackets.
 */

const NX_WORD_MAX_IMAGE = 5 * 1024 * 1024;
const NX_WORD_MAX_IMAGES = 300;
const NX_WORD_MAX_TOTAL = 60 * 1024 * 1024;

/** Elements kept, with only the attributes nx_word_attrs() allows. */
const NX_WORD_KEEP = ['p', 'div', 'span', 'br', 'hr', 'b', 'strong', 'i', 'em', 'u', 's', 'strike',
    'sub', 'sup', 'small', 'big', 'code', 'pre', 'blockquote', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
    'ol', 'ul', 'li', 'dl', 'dt', 'dd', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th',
    'caption', 'a', 'center'];
/** Elements dropped with everything in them. Any element in neither list is replaced by its content. */
const NX_WORD_DROP = ['script', 'style', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet',
    'video', 'audio', 'source', 'track', 'link', 'meta', 'base', 'head', 'title', 'noscript',
    'template', 'canvas', 'input', 'select', 'textarea', 'button', 'form', 'param', 'map', 'area',
    'picture', 'math'];
/** The site's own folders a picture may be read from (the graph filter's, question images, uploads). */
const NX_WORD_LOCAL_DIRS = ['filter/graph/imgs', 'assessment/qimages', 'course/files', 'filestore'];

/**
 * The HTML cut down to what pandoc turns into Word without reading or fetching anything:
 * the elements above, a few attributes, links to web and mail addresses, and pictures as data.
 */
function nx_word_clean(string $html): string {
    $doc = new DOMDocument();
    $prev = libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="utf-8"?><div>' . $html . '</div>', LIBXML_NONET | LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    $root = null;
    foreach ($doc->childNodes as $n) {
        if ($n instanceof DOMElement) { $root = $n; break; }
    }
    return $root === null ? '' : nx_word_walk($root);
}

function nx_word_esc(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8');
}

/** Hidden on the page (the engine's hidden answers and solutions, screen-reader-only text). */
function nx_word_hidden(DOMElement $e): bool {
    $cls = ' ' . strtolower(preg_replace('/\s+/', ' ', $e->getAttribute('class'))) . ' ';
    if (strpos($cls, ' hidden ') !== false || strpos($cls, ' sr-only ') !== false) return true;
    $style = strtolower(preg_replace('/\s+/', '', $e->getAttribute('style')));
    return strpos($style, 'display:none') !== false || strpos($style, 'visibility:hidden') !== false;
}

function nx_word_walk(DOMNode $node): string {
    $out = '';
    foreach ($node->childNodes as $c) {
        if ($c instanceof DOMText) { // and CDATA
            $out .= nx_word_esc($c->nodeValue);
            continue;
        }
        if (!($c instanceof DOMElement)) continue; // comments, processing instructions
        $tag = strtolower($c->localName ?? $c->tagName);
        if (nx_word_hidden($c)) continue;
        if ($tag === 'img') {
            $out .= nx_word_image($c->getAttribute('src'), $c->getAttribute('alt'), $c);
            continue;
        }
        if ($tag === 'svg') {
            // A drawing in the page: a picture of its own (Word shows SVG pictures).
            $xml = $c->ownerDocument->saveXML($c);
            if (strpos($xml, 'xmlns=') === false) $xml = preg_replace('/^<svg\b/', '<svg xmlns="http://www.w3.org/2000/svg"', $xml);
            $out .= nx_word_image('data:image/svg+xml;base64,' . base64_encode($xml), $c->getAttribute('aria-label'), $c);
            continue;
        }
        if (in_array($tag, NX_WORD_DROP, true)) continue;
        $inner = nx_word_walk($c);
        if (!in_array($tag, NX_WORD_KEEP, true)) {
            $out .= $inner;
            continue;
        }
        if ($tag === 'center') $tag = 'div';
        $attrs = nx_word_attrs($c, $tag);
        $out .= ($tag === 'br' || $tag === 'hr') ? "<$tag$attrs>" : "<$tag$attrs>$inner</$tag>";
    }
    return $out;
}

function nx_word_attrs(DOMElement $e, string $tag): string {
    $a = [];
    if ($tag === 'a') {
        $href = trim($e->getAttribute('href'));
        if (preg_match('~^(https?://|mailto:)~i', $href)) $a['href'] = $href;
    } elseif ($tag === 'td' || $tag === 'th') {
        foreach (['colspan', 'rowspan'] as $k) {
            $v = (int) $e->getAttribute($k);
            if ($v > 1 && $v < 100) $a[$k] = (string) $v;
        }
    } elseif ($tag === 'ol') {
        $start = (int) $e->getAttribute('start');
        if ($start > 1) $a['start'] = (string) $start;
        // The engine letters a list of choices with list-style-type upper-alpha.
        $types = ['upper-alpha' => 'A', 'upper-latin' => 'A', 'lower-alpha' => 'a', 'lower-latin' => 'a', 'upper-roman' => 'I', 'lower-roman' => 'i'];
        $type = $e->getAttribute('type');
        if (preg_match('/list-style-type\s*:\s*([a-z-]+)/i', $e->getAttribute('style'), $m) && isset($types[strtolower($m[1])])) {
            $type = $types[strtolower($m[1])];
        }
        if (in_array($type, ['1', 'a', 'A', 'i', 'I'], true)) $a['type'] = $type;
    }
    $s = '';
    foreach ($a as $k => $v) $s .= ' ' . $k . '="' . nx_word_esc($v) . '"';
    return $s;
}

/** A picture as data in the HTML, or its description in brackets when it can't be had. */
function nx_word_image(string $src, string $alt, ?DOMElement $e = null): string {
    static $cache = [], $count = 0, $total = 0;
    $src = trim($src);
    if (!array_key_exists($src, $cache)) {
        $cache[$src] = null;
        if ($count < NX_WORD_MAX_IMAGES && $total < NX_WORD_MAX_TOTAL) {
            $got = nx_word_image_bytes($src);
            if ($got !== null) {
                $count++;
                $total += strlen($got[0]);
                $cache[$src] = 'data:' . $got[1] . ';base64,' . base64_encode($got[0]);
            }
        }
    }
    $alt = trim(preg_replace('/\s+/', ' ', $alt));
    if ($cache[$src] === null) return $alt === '' ? '' : '[' . nx_word_esc($alt) . ']';
    $size = '';
    if ($e !== null) {
        // A size the author gave, in pixels; otherwise pandoc sizes it from the picture.
        foreach (['width', 'height'] as $k) {
            $v = trim($e->getAttribute($k));
            if (preg_match('/^\d{1,4}(px)?$/', $v)) $size .= ' ' . $k . '="' . (int) $v . '"';
        }
    }
    return '<img src="' . $cache[$src] . '" alt="' . nx_word_esc($alt) . '"' . $size . '>';
}

/** [bytes, mime] of a picture that is a PNG, JPEG, GIF or SVG, or null. */
function nx_word_picture(string $bytes, string $hint = ''): ?array {
    if ($bytes === '' || strlen($bytes) > NX_WORD_MAX_IMAGE) return null;
    $info = @getimagesizefromstring($bytes);
    if ($info !== false && in_array($info['mime'] ?? '', ['image/png', 'image/jpeg', 'image/gif'], true)) {
        return [$bytes, $info['mime']];
    }
    $head = substr(ltrim($bytes), 0, 2000);
    if ((stripos($hint, 'svg') !== false || stripos($head, '<svg') !== false) && stripos($bytes, '<svg') !== false) {
        return [$bytes, 'image/svg+xml'];
    }
    return null;
}

function nx_word_image_bytes(string $src): ?array {
    if ($src === '') return null;
    if (preg_match('~^data:(image/[a-z+.-]+);base64,([A-Za-z0-9+/=\s]+)$~i', $src, $m)) {
        $bytes = base64_decode(preg_replace('/\s+/', '', $m[2]), true);
        return $bytes === false ? null : nx_word_picture($bytes, $m[1]);
    }
    if (strpos($src, '//') === 0) $src = 'https:' . $src;
    if (preg_match('~^https?://~i', $src)) {
        $p = parse_url($src);
        $own = strtolower(Sanitize::domainNameWithPort($_SERVER['HTTP_HOST'] ?? ''));
        $host = strtolower(($p['host'] ?? '') . (isset($p['port']) ? ':' . $p['port'] : ''));
        if ($own !== '' && $host === $own) return nx_word_local($p['path'] ?? '');
        return nx_word_fetch($src);
    }
    if (preg_match('~^[a-z][a-z0-9+.-]*:~i', $src)) return null; // file:, ftp: and the like
    if ($src[0] !== '/') $src = $GLOBALS['imasroot'] . '/course/' . $src;
    return nx_word_local(parse_url($src, PHP_URL_PATH) ?? '');
}

/** One of the site's own pictures, read from disk, from the folders pictures are kept in. */
function nx_word_local(string $path): ?array {
    $path = rawurldecode($path);
    $root = (string) $GLOBALS['imasroot'];
    if ($root !== '' && strpos($path, $root . '/') === 0) $path = substr($path, strlen($root));
    $path = ltrim($path, '/');
    $base = dirname(__DIR__);
    foreach (NX_WORD_LOCAL_DIRS as $dir) {
        if (strpos($path, $dir . '/') !== 0) continue;
        $allowed = realpath($base . '/' . $dir);
        $file = realpath($base . '/' . $path);
        if ($allowed === false || $file === false || strpos($file, $allowed . DIRECTORY_SEPARATOR) !== 0) return null;
        if (!is_file($file) || filesize($file) > NX_WORD_MAX_IMAGE) return null;
        $bytes = @file_get_contents($file);
        return $bytes === false ? null : nx_word_picture($bytes, pathinfo($file, PATHINFO_EXTENSION));
    }
    return null;
}

/**
 * A picture on another site, fetched from a public address only (never this network's own
 * machines), on the web's usual ports, without following redirects, within 5 seconds and 5 MB.
 */
function nx_word_fetch(string $url): ?array {
    $p = parse_url($url);
    $scheme = strtolower($p['scheme'] ?? '');
    $host = $p['host'] ?? '';
    if (!in_array($scheme, ['http', 'https'], true) || $host === '' || isset($p['user'])) return null;
    $port = (int) ($p['port'] ?? ($scheme === 'https' ? 443 : 80));
    if ($port !== 80 && $port !== 443) return null;
    $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
    if (!$ips) return null;
    foreach ($ips as $ip) {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return null;
    }
    $bytes = '';
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RESOLVE => [$host . ':' . $port . ':' . $ips[0]],
        CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 5,
        CURLOPT_USERAGENT => 'IMathAS print to Word',
        CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (&$bytes) {
            $bytes .= $chunk;
            return strlen($bytes) > NX_WORD_MAX_IMAGE ? 0 : strlen($chunk);
        }
    ]);
    $ok = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $type = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    curl_close($ch);
    if ($ok === false || $status !== 200) return null;
    return nx_word_picture($bytes, $type);
}

/** Converts the cleaned HTML to a Word file with pandoc and sends it, or explains why it couldn't. */
function nx_word_send(string $body, string $filename): void {
    $tmp = sys_get_temp_dir();
    $in = tempnam($tmp, 'nxw');
    $out = tempnam($tmp, 'nxw');
    file_put_contents($in, '<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>' . $body . '</body></html>');
    $cmd = ['timeout', '90', 'pandoc',
        '--from=html+tex_math_double_backslash+tex_math_single_backslash', '--to=docx',
        '--lua-filter=' . __DIR__ . '/nxprintword.lua', '--output=' . $out, $in,
        '+RTS', '-M768m', '-RTS'];
    $proc = @proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']], $pipes);
    $err = '';
    $code = -1;
    if (is_resource($proc)) {
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $code = proc_close($proc);
    }
    @unlink($in);
    if ($code !== 0 || !is_file($out) || filesize($out) === 0) {
        @unlink($out);
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
        if ($code === 127 || $code === -1) exit('This server can’t make Word files: pandoc isn’t installed on the IMathAS engine.');
        if ($code === 124) exit('Making the Word file took too long. Try fewer versions, or print from the browser.');
        error_log('nxprint word: pandoc exited ' . $code . ': ' . substr($err, 0, 2000));
        exit('The Word file could not be made. Try printing from the browser instead.');
    }
    $name = trim(preg_replace('/[^A-Za-z0-9 ._()-]+/', '', $filename)) ?: 'test';
    header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
    header('Content-Disposition: attachment; filename="' . $name . '.docx"; filename*=UTF-8\'\'' . rawurlencode($filename . '.docx'));
    header('Content-Length: ' . filesize($out));
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex');
    readfile($out);
    @unlink($out);
}
