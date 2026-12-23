<?php
/**
 * Nightly import (was: WP cron, ZFI run_import). Writes src/data/posts/<slug>.json, photos and import-state.json.
 *   php scripts/import/run.php [--dry]     needs OPENAI_API_KEY, PEXELS_API_KEY
 * Never fails the build: problems end as ::warning:: and the site is still rebuilt with fresh prices.
 */
require __DIR__ . '/shim.php';
foreach (array('code-filter', 'pelikan-index', 'crawler', 'pexels', 'travelpayouts', 'post-generator') as $c) { require __DIR__ . "/zfi/class-$c.php"; }
const DEALS = 'levne-letenky-za-akcni-cenu';
$dry = $GLOBALS['zfi_dry'];
$settings = array(
	'sources' => array(
		array('name' => 'Honzovy letenky', 'url' => 'https://honzovyletenky.cz/feed/', 'enabled' => 1, 'include_path' => '', 'exclude_path' => ''),
		array('name' => 'Zaletsi akce', 'url' => 'https://zaletsi.cz/feed/', 'enabled' => 1, 'include_path' => '/akce/', 'exclude_path' => '/zajezdy/'),
		array('name' => 'Pelikán kalendář', 'url' => 'http://www.pelikan.cz/gf3/pelijee-cz/calendars/xmlpromo', 'enabled' => 1, 'include_path' => '', 'exclude_path' => ''),
	),
	'affiliate_id' => 'Kencha', 'affiliate_url' => 'https://www.pelikan.cz/cs?a_aid=Kencha', 'openai_api_key' => getenv('ZFI_FAKE_OPENAI') ? 'test' : trim((string) getenv('OPENAI_API_KEY')), 'pexels_api_key' => trim((string) getenv('PEXELS_API_KEY')),
	'openai_model' => 'gpt-5.5', 'category_id' => 46, 'landing_page_id' => 6010, 'post_status' => 'publish', 'max_items' => 12, 'pelikan_daily_limit' => 10, 'max_age_days' => 3, 'timeout' => 20,
);
$warn = function ($m) { echo "::warning::$m\n"; };
$log = new ZFI_Logger();
/** Photos are reused per destination to stay far below the 20 000 file limit of Cloudflare Pages. */
class Reuse_Pexels extends ZFI_Pexels {
	public $by = array();
	public function attach_featured_image($post_id, $query, $force = false) {
		$k = remove_accents(mb_strtolower(trim((string) $query)));
		if (isset($this->by[$k])) { $GLOBALS['new'][$post_id]['reuse'] = $this->by[$k]; return 1; }
		return $GLOBALS['zfi_dry'] ? 0 : parent::attach_featured_image($post_id, $query, $force);
	}
}
$pexels = new Reuse_Pexels($settings, $log); $posts = array();
foreach (glob(POSTS . '*.json') as $f) { $p = json_decode(file_get_contents($f), true); $posts[$f] = $p; if (!empty($p['deal']['destination']) && !empty($p['img'])) { $pexels->by[remove_accents(mb_strtolower(trim($p['deal']['destination'])))] = $p['img']; } }

$deals = (new ZFI_Crawler($settings, $log))->collect_deals();
echo 'deals: ' . count($deals) . "\n";
$generator = new ZFI_Post_Generator($settings, $log, $pexels, new ZFI_Travelpayouts($settings));
$created = $skipped = $errors = $drafts = 0; $stop = '';
if (!$settings['openai_api_key'] && !getenv('ZFI_FAKE_OPENAI')) { $stop = 'chybí OPENAI_API_KEY'; } // no template articles
foreach ($deals as $deal) {
	if ($stop || $created >= $settings['max_items'] || $errors >= 5) { break; }
	$r = $generator->create_post($deal, 46);
	if (is_wp_error($r)) { $errors++; $log->error($r->get_error_message(), array('source_url' => $deal['source_url'])); if (preg_match('/quota|billing|api key/i', $r->get_error_message())) { $stop = $r->get_error_message(); } continue; }
	if ('skipped' === $r) { $skipped++; continue; }
	$GLOBALS['new'][$r]['pelikan'] = false !== strpos($deal['source_url'], 'www.pelikan.cz/akcni-letenka/');
	// "seen" right away: two feeds can carry the same deal in one run
	foreach (array('_zfi_source_url', '_zfi_source_hash', '_zfi_dedupe_key') as $k) { $GLOBALS['state']['seen'][] = zfi_key($k, $GLOBALS['new'][$r]['meta'][$k]); }
	'publish' === $GLOBALS['new'][$r]['status'] ? $created++ : $drafts++;
}

$iso = (new DateTime('now', new DateTimeZone('Europe/Prague')))->format('Y-m-d\TH:i:sP');
foreach ($GLOBALS['new'] as $id => $n) {
	$m = $n['meta'];
	if ('publish' !== $n['status']) { $warn("Vadný článek se nevydal ({$n['title']}): " . ($m['_zfi_quality_problems'] ?? '')); continue; }
	$content = str_replace('https://zaletet.cz/', '/', trim(wpautop(wptexturize($n['content']))));
	$img = $n['reuse'] ?? null;
	if (!$img && !empty($GLOBALS['att'][$id])) { $img = $GLOBALS['att'][$id] + array('alt' => $GLOBALS['alt'][$id] ?? '', 'sizes' => new stdClass()); }
	$post = array('id' => $id, 'slug' => $n['slug'], 'title' => wptexturize($n['title']), 'date' => $iso, 'modified' => $iso, 'cats' => array(DEALS), 'tags' => array(), 'excerpt' => $n['excerpt'],
		'min' => max(1, (int) ceil(count(preg_split('/\s+/u', trim(wp_strip_all_tags($n['content'])))) / 200)));
	if ($img) { $post['img'] = $img; }
	$post += array('deal' => array('destination' => $m['_zfi_destination'], 'origin' => $m['_zfi_origin'], 'price' => (int) $m['_zfi_price_numeric'], 'trip' => $m['_zfi_trip_type'], 'airline' => $m['_zfi_airline']), 'content' => $content);
	if (!empty($n['pelikan'])) { $GLOBALS['state']['pelikan'][] = array(substr($iso, 0, 10), $m['_zfi_origin'], $m['_zfi_destination']); }
	$posts[POSTS . $n['slug'] . '.json'] = $post;
	echo "NEW /{$n['slug']}/ {$n['title']}\n";
	if ($dry) { if (in_array('--show', $argv, true)) { echo json_encode($post, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n"; } continue; }
	file_put_contents(POSTS . $n['slug'] . '.json', json_encode($post, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

// Articles that still point to the Pelikán homepage get the matching calendar offer (was refresh_pelikan_matches).
$matched = 0;
foreach ($posts as $f => $p) {
	if (empty($p['deal']) || !preg_match('/<a class="zfi-cta-button" href="([^"]*)"/', $p['content'], $a)) { continue; }
	$u = parse_url(html_entity_decode($a[1]));
	if (false === strpos($u['host'] ?? '', 'pelikan.cz') || !in_array(trim($u['path'] ?? '', '/'), array('', 'cs'), true)) { continue; }
	$url = ZFI_Pelikan_Index::match(wp_strip_all_tags($p['title']) . ' ' . $p['deal']['destination'], $p['deal']['origin'], $p['deal']['airline'] ?? '', $p['deal']['price']);
	if (!$url) { continue; }
	$matched++;
	$p['content'] = str_replace($a[0], '<a class="zfi-cta-button" href="' . esc_url($generator->append_pelikan_affiliate($url)) . '"', $p['content']);
	if (!$dry) { file_put_contents($f, json_encode($p, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)); }
}

$s = &$GLOBALS['state'];
$s['nextId'] += count($GLOBALS['new']); $s['pelikan'] = array_slice($s['pelikan'], -40);
if ($created) { $s['lastArticle'] = substr($iso, 0, 10); }
if (!$dry) { file_put_contents(STATE, json_encode($s, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)); }
if ($stop) { $warn("Nové články nevznikly – OpenAI: $stop. Web a ceny se přesto aktualizují."); }
if (!$deals && !$log->n['info']) { $warn('Žádný zdroj akcí nevrátil data.'); }
if ((strtotime($iso) - strtotime($s['lastArticle'])) > 2 * 86400) { $warn("Poslední nový článek vyšel {$s['lastArticle']}."); }
$sum = "import: created $created, drafts $drafts, skipped $skipped, errors $errors, pelikan matched $matched\n"; echo $sum;
if (getenv('GITHUB_STEP_SUMMARY')) { file_put_contents(getenv('GITHUB_STEP_SUMMARY'), $sum, FILE_APPEND); }
