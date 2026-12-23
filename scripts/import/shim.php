<?php
/**
 * Minimal WordPress environment for the flight importer (scripts/import/zfi/*, copied unchanged from the
 * WP plugin). Text functions are WordPress' own formatting.php/kses.php; storage is src/data/posts/*.json.
 */
define('ABSPATH', __DIR__ . '/fake/');
define('HOUR_IN_SECONDS', 3600); define('DAY_IN_SECONDS', 86400);
define('ZFI_LOG_OPTION', 'zfi_import_log');
define('ROOT', dirname(__DIR__, 2)); define('POSTS', ROOT . '/src/data/posts/'); define('STATE', ROOT . '/src/data/import-state.json');
date_default_timezone_set('UTC');
$GLOBALS['shortcode_tags'] = array(); $GLOBALS['opt'] = array('blog_charset' => 'UTF-8'); $GLOBALS['wp_filter'] = array(); $GLOBALS['new'] = array(); $GLOBALS['transient'] = array();
$GLOBALS['state'] = json_decode(file_get_contents(STATE), true);
$GLOBALS['zfi_dry'] = in_array('--dry', $argv, true);

// the only default text filter the importer relies on
function apply_filters($n, $v, ...$a) { return 'sanitize_title' === $n ? sanitize_title_with_dashes($v, $a[0] ?? '', $a[1] ?? 'display') : $v; }
function apply_filters_deprecated($n, $a) { return $a[0]; }
function add_filter() { return true; } function remove_filter() { return true; } function has_filter() { return false; }
function do_action() {} function did_action() { return 0; } function _deprecated_function() {} function _doing_it_wrong() {} function _deprecated_argument() {}
function __($s) { return $s; } function _x($s) { return $s; } function esc_html__($s) { return $s; }
function get_locale() { return 'cs_CZ'; } function is_admin() { return false; } function current_theme_supports() { return false; }
function get_option($k, $d = false) { return $GLOBALS['opt'][$k] ?? $d; }
function update_option($k, $v) { $GLOBALS['opt'][$k] = $v; return true; }
function get_transient($k) { return $GLOBALS['transient'][$k] ?? false; } function set_transient($k, $v) { $GLOBALS['transient'][$k] = $v; return true; }
function get_bloginfo($w = '') { return 'charset' === $w ? 'UTF-8' : ''; } function is_utf8_charset() { return true; } function wp_is_valid_utf8($s) { return mb_check_encoding($s, 'UTF-8'); }
function mbstring_binary_safe_encoding() {} function reset_mbstring_encoding() {}
function get_shortcode_regex() { return '(?!)'; } function do_shortcode($s) { return ''; }
function wp_load_alloptions() { return $GLOBALS['opt']; } function wp_allowed_protocols() { return array('http', 'https', 'mailto'); }
function absint($v) { return abs((int) $v); }
function wp_parse_url($u, $c = -1) { return parse_url((string) $u, $c); }
function wp_parse_args($a, $d = array()) { return array_merge($d, (array) $a); }
function wp_json_encode($d, $f = 0) { return json_encode($d, $f); }
function current_time($t) { $n = new DateTime('now', new DateTimeZone('Europe/Prague')); return 'mysql' === $t ? $n->format('Y-m-d H:i:s') : time() + $n->getOffset(); }
function number_format_i18n($n, $d = 0) { return number_format((float) $n, $d, ',', "\u{a0}"); }
function add_query_arg(...$a) {
	list($args, $url) = is_array($a[0]) ? array($a[0], $a[1]) : array(array($a[0] => $a[1]), $a[2]);
	$frag = strstr($url, '#') ?: ''; $url = $frag ? substr($url, 0, -strlen($frag)) : $url;
	list($base, $q) = array_pad(explode('?', $url, 2), 2, '');
	parse_str($q, $p); foreach ($args as $k => $v) { if (false === $v) { unset($p[$k]); } else { $p[$k] = $v; } }
	$out = array(); $walk = function ($p, $pre) use (&$walk, &$out) { foreach ($p as $k => $v) { $key = '' === $pre ? $k : $pre . '[' . $k . ']'; is_array($v) ? $walk($v, $key) : $out[] = $key . ('' === (string) $v ? '=' : '=' . $v); } };
	// WordPress keeps existing values url-encoded and leaves new ones as given
	$enc = array(); parse_str($q, $old); array_walk_recursive($old, function (&$v) { $v = urlencode($v); });
	$walk(array_merge(array_intersect_key($old, $p), array_diff_key($args, array_filter($args, fn($v) => false === $v))), '');
	return $base . ($out ? '?' . implode('&', $out) : '') . $frag;
}
function remove_query_arg($k, $url) { return add_query_arg(array_fill_keys((array) $k, false), $url); }
class WP_Error { public function __construct(public $c = '', public $m = '') {} public function get_error_message() { return $this->m; } public function get_error_code() { return $this->c; } }
function is_wp_error($x) { return $x instanceof WP_Error; }
require __DIR__ . '/wp/formatting.php'; require __DIR__ . '/wp/kses.php';

/** --- HTTP --- */
function zfi_http($method, $url, $a) {
	for ($try = 0; $try < 2; $try++) {
		$h = array(); foreach ($a['headers'] ?? array() as $k => $v) { $h[] = "$k: $v"; }
		$c = stream_context_create(array('http' => array('method' => $method, 'header' => $h, 'content' => $a['body'] ?? '', 'timeout' => (float) ($a['timeout'] ?? 20), 'user_agent' => $a['user-agent'] ?? 'Zaletet Flight Importer/1.0; https://zaletet.cz', 'ignore_errors' => true, 'follow_location' => 1, 'max_redirects' => 5)));
		$b = @file_get_contents($url, false, $c); $hd = $http_response_header ?? array(); $code = 0;
		foreach ($hd as $l) { if (preg_match('#^HTTP/\S+ (\d+)#', $l, $m)) { $code = (int) $m[1]; } }
		if (false !== $b && $code) { return array('code' => $code, 'body' => $b); }
		if ('POST' === $method) { break; } sleep(3);
	}
	return new WP_Error('http', 'spojení selhalo: ' . parse_url($url, PHP_URL_HOST));
}
function wp_remote_get($u, $a = array()) { return zfi_http('GET', zfi_feed_override($u), $a); }
function wp_remote_post($u, $a = array()) { if (getenv('ZFI_FAKE_OPENAI')) { return zfi_fake_openai(getenv('ZFI_FAKE_OPENAI')); } return zfi_http('POST', $u, $a); }
function zfi_feed_override($u) { return $u; }
function wp_remote_retrieve_response_code($r) { return $r['code'] ?? 0; } function wp_remote_retrieve_body($r) { return $r['body'] ?? ''; }
function zfi_fake_openai($mode) {
	if ('fail' === $mode) { return array('code' => 429, 'body' => '{"error":{"message":"You exceeded your current quota, please check your plan and billing details.","code":"insufficient_quota"}}'); }
	// "echo": empty object => the class' own template fills every field (tests only, never published)
	return array('code' => 200, 'body' => '{"output_text":"{}"}');
}
function download_url($u) { $r = zfi_http('GET', $u, array('timeout' => 40)); if (is_wp_error($r)) { return $r; } if (200 !== $r['code']) { return new WP_Error('dl', 'HTTP ' . $r['code']); } $t = tempnam(sys_get_temp_dir(), 'px'); file_put_contents($t, $r['body']); return $t; }

/** --- storage --- */
function zfi_key($k, $v) { return substr(sha1($k . '|' . $v), 0, 16); }
function zfi_seen($k, $v) { return in_array(zfi_key($k, $v), $GLOBALS['state']['seen'], true); }
class WP_Query {
	public $posts = array();
	public function __construct($a) {
		$m = $a['meta_query'][0];
		if ('LIKE' === ($m['compare'] ?? '')) { // Pelikán items imported today
			$today = substr(current_time('mysql'), 0, 10);
			foreach ($GLOBALS['state']['pelikan'] as $i => $p) { if ($p[0] === $today) { $this->posts[] = 'p' . $i; } }
		} elseif ('' !== (string) $m['value'] && zfi_seen($m['key'], $m['value'])) { $this->posts = array(1); }
	}
	public function have_posts() { return (bool) $this->posts; }
}
function get_post_meta($id, $k, $s = true) {
	if (is_string($id) && 'p' === $id[0]) { $p = $GLOBALS['state']['pelikan'][(int) substr($id, 1)]; return '_zfi_origin' === $k ? $p[1] : ('_zfi_destination' === $k ? $p[2] : ''); }
	return $GLOBALS['new'][$id]['meta'][$k] ?? '';
}
function update_post_meta($id, $k, $v) { if ('_wp_attachment_image_alt' === $k) { $GLOBALS['alt'][$id] = $v; return; } $GLOBALS['new'][$id]['meta'][$k] = $v; }
function get_permalink($id) { return 'https://zaletet.cz/levne-letenky-za-akcni-cenu/'; } function get_category_link($id) { return get_permalink($id); }
function get_the_title($id) { return $GLOBALS['new'][$id]['title'] ?? ''; }
function zfi_slug($s) {
	$pages = json_decode(file_get_contents(ROOT . '/src/data/pages.json'), true); $red = json_decode(file_get_contents(ROOT . '/src/data/redirects.json'), true) + array_change_key_case(json_decode(file_get_contents(ROOT . '/src/data/affiliate-links.json'), true));
	$used = array_flip(array_column($GLOBALS['new'], 'slug')); $x = $s; $n = 2;
	while (file_exists(POSTS . $x . '.json') || isset($used[$x], $s) || isset($pages[$x]) || isset($pages["/$x/"]) || isset($red[$x]) || isset($red["/$x"]) || file_exists(ROOT . "/public/$x") || in_array($x, array('blog', 'hledat', 'feed', 'data', 'js', 'category', 'tag', 'author'), true)) { $x = $s . '-' . $n++; }
	return $x;
}
function wp_insert_post($p, $e = false) { $id = $GLOBALS['state']['nextId'] + count($GLOBALS['new']); $GLOBALS['new'][$id] = array('title' => $p['post_title'], 'slug' => zfi_slug($p['post_name']), 'status' => $p['post_status'], 'excerpt' => $p['post_excerpt'], 'content' => $p['post_content'], 'meta' => array()); return $id; }
function has_post_thumbnail($id) { return !empty($GLOBALS['new'][$id]['img']); } function get_post_thumbnail_id($id) { return 1; }
function set_post_thumbnail($id, $a) { $GLOBALS['new'][$id]['img'] = $a; }
function media_handle_sideload($f, $id, $t = '') {
	if (!($s = @getimagesize($f['tmp_name']))) { return new WP_Error('img', 'soubor není obrázek'); }
	$dir = '/wp-content/uploads/' . substr(str_replace('-', '/', current_time('mysql')), 0, 7); @mkdir(ROOT . '/public' . $dir, 0755, true);
	$path = "$dir/" . $f['name']; if (!file_exists(ROOT . "/public$path")) { copy($f['tmp_name'], ROOT . "/public$path"); chmod(ROOT . "/public$path", 0644); $GLOBALS['files'][] = ROOT . "/public$path"; } unlink($f['tmp_name']);
	$GLOBALS['att'][$id] = array('src' => $path, 'w' => $s[0], 'h' => $s[1]); return $id;
}

class ZFI_Logger {
	public $n = array('info' => 0, 'warning' => 0, 'error' => 0);
	public function info($m, $c = array()) { $this->add('info', $m, $c); } public function warning($m, $c = array()) { $this->add('warning', $m, $c); } public function error($m, $c = array()) { $this->add('error', $m, $c); }
	public function add($l, $m, $c = array()) { $this->n[$l]++; echo strtoupper($l) . " $m " . ($c ? json_encode($c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '') . "\n"; }
}
