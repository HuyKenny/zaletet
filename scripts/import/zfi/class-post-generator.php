<?php
if (!defined('ABSPATH')) {
	exit;
}

class ZFI_Post_Generator {
	private $settings;
	private $logger;
	private $pexels;
	private $travelpayouts;

	public function __construct($settings, ZFI_Logger $logger, ZFI_Pexels $pexels, ZFI_Travelpayouts $travelpayouts) {
		$this->settings = $settings;
		$this->logger = $logger;
		$this->pexels = $pexels;
		$this->travelpayouts = $travelpayouts;
	}

	public function create_post($deal, $category_id) {
		if ($this->is_duplicate($deal)) {
			return 'skipped';
		}

		$article = $this->generate_article($deal);
		if (is_wp_error($article)) {
			return $article;
		}

		$slug = sanitize_title($article['slug']);
		if (!$slug) {
			$slug = sanitize_title($article['title']);
		}

		$content = ZFI_Code_Filter::clean_html($this->build_post_content($deal, $article));
		$problems = $this->quality_problems($content);
		if ($problems) {
			$this->logger->warning('Článek má chybu, ukládám ho jako koncept.', array('problems' => $problems, 'source_url' => $deal['source_url']));
		}

		$post_id = wp_insert_post(array(
			'post_title' => sanitize_text_field($article['title']),
			'post_name' => $slug,
			'post_status' => $problems ? 'draft' : $this->post_status(),
			'post_type' => 'post',
			'post_category' => array(absint($category_id)),
			'post_excerpt' => sanitize_textarea_field(ZFI_Code_Filter::clean_text($article['excerpt'])),
			// Safety net in case the model repeats a source's promo code anyway.
			'post_content' => $content,
		), true);

		if (is_wp_error($post_id)) {
			return $post_id;
		}

		$this->save_meta($post_id, $deal, $article);
		if ($problems) {
			update_post_meta($post_id, '_zfi_quality_problems', implode('; ', $problems));
		}
		$this->pexels->attach_featured_image($post_id, $deal['destination']);
		$this->logger->info('Vytvořen nový článek o akční letence.', array('post_id' => $post_id, 'source_url' => $deal['source_url']));

		return $post_id;
	}

	private function generate_article($deal) {
		$api_key = isset($this->settings['openai_api_key']) ? trim((string) $this->settings['openai_api_key']) : '';
		if (!$api_key) {
			$this->logger->warning('OpenAI API key není nastavený, používám záložní šablonu.', array('source_url' => $deal['source_url']));
			return $this->fallback_article($deal);
		}

		$payload = array(
			'model' => isset($this->settings['openai_model']) && $this->settings['openai_model'] ? $this->settings['openai_model'] : 'gpt-5.5',
			'reasoning' => array('effort' => 'low'),
			'max_output_tokens' => 2500,
			'instructions' => $this->instructions(),
			'input' => wp_json_encode($this->deal_for_prompt($deal), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
			'text' => array(
				'format' => array(
					'type' => 'json_schema',
					'name' => 'zaletet_flight_article',
					'strict' => true,
					'schema' => $this->article_schema(),
				),
			),
		);

		$response = wp_remote_post('https://api.openai.com/v1/responses', array(
			'timeout' => 45,
			'headers' => array(
				'Authorization' => 'Bearer ' . $api_key,
				'Content-Type' => 'application/json',
			),
			'body' => wp_json_encode($payload),
		));

		if (is_wp_error($response)) {
			return new WP_Error('zfi_openai_error', 'OpenAI API chyba: ' . $response->get_error_message());
		}

		$code = wp_remote_retrieve_response_code($response);
		$body = json_decode(wp_remote_retrieve_body($response), true);
		if ($code < 200 || $code >= 300) {
			$message = isset($body['error']['message']) ? $body['error']['message'] : 'neočekávaná odpověď';
			return new WP_Error('zfi_openai_status', 'OpenAI API vrátilo chybu: ' . $message);
		}

		$json = $this->extract_output_text($body);
		$article = json_decode($json, true);
		if (!is_array($article)) {
			return new WP_Error('zfi_openai_json', 'OpenAI odpověď se nepodařilo převést na JSON.');
		}

		return $this->normalize_article($article, $deal);
	}

	private function instructions() {
		return 'Jsi český editor cestovatelského webu Zaletet.cz. Vytvoř originální SEO článek o akční letence výhradně z dodaných faktů. Nekopíruj formulace, strukturu, odkazy ani fotografie ze zdrojového webu. Neuváděj neověřená data. Nikdy neuváděj slevové ani promo kódy webů, ze kterých nabídka pochází (např. ZALETSI); kód smíš zmínit jen tehdy, když ho vydala přímo aerolinka. Piš přirozeně, věcně, bez přehnaně reklamního stylu. Výstup musí být validní JSON podle schématu.';
	}

	private function deal_for_prompt($deal) {
		return array(
			'destination' => $deal['destination'],
			'origin' => $deal['origin'],
			'target' => $deal['target'],
			'price' => $deal['price'],
			'price_numeric' => $deal['price_numeric'],
			'terms' => $deal['terms'],
			'airline' => $deal['airline'],
			'trip_type' => $deal['trip_type'],
			'summary' => $deal['summary'],
			'extract_for_facts_only' => $deal['extract'],
			'source_name_for_internal_check' => $deal['source_name'],
			'source_url_for_internal_check' => $deal['source_url'],
		);
	}

	private function article_schema() {
		return array(
			'type' => 'object',
			'additionalProperties' => false,
			'properties' => array(
				'title' => array('type' => 'string'),
				'seo_title' => array('type' => 'string'),
				'meta_description' => array('type' => 'string'),
				'slug' => array('type' => 'string'),
				'intro' => array('type' => 'string'),
				'deal_params' => array(
					'type' => 'object',
					'additionalProperties' => false,
					'properties' => array(
						'destination' => array('type' => 'string'),
						'origin' => array('type' => 'string'),
						'price' => array('type' => 'string'),
						'terms' => array('type' => 'string'),
						'airline' => array('type' => 'string'),
						'trip_type' => array('type' => 'string'),
					),
					'required' => array('destination', 'origin', 'price', 'terms', 'airline', 'trip_type'),
				),
				'destination_copy' => array('type' => 'string'),
				'why_worth_it' => array('type' => 'string'),
				'cta_label' => array('type' => 'string'),
				'excerpt' => array('type' => 'string'),
			),
			'required' => array('title', 'seo_title', 'meta_description', 'slug', 'intro', 'deal_params', 'destination_copy', 'why_worth_it', 'cta_label', 'excerpt'),
		);
	}

	private function extract_output_text($body) {
		if (isset($body['output_text']) && is_string($body['output_text'])) {
			return $body['output_text'];
		}

		if (!empty($body['output']) && is_array($body['output'])) {
			$text = '';
			foreach ($body['output'] as $output) {
				if (empty($output['content']) || !is_array($output['content'])) {
					continue;
				}
				foreach ($output['content'] as $content) {
					if (isset($content['text'])) {
						$text .= $content['text'];
					}
				}
			}
			return $text;
		}

		return '';
	}

	private function normalize_article($article, $deal) {
		$fallback = $this->fallback_article($deal);
		foreach ($fallback as $key => $value) {
			if (!isset($article[$key]) || '' === $article[$key]) {
				$article[$key] = $value;
			}
		}

		if (empty($article['deal_params']) || !is_array($article['deal_params'])) {
			$article['deal_params'] = $fallback['deal_params'];
		} else {
			$article['deal_params'] = wp_parse_args($article['deal_params'], $fallback['deal_params']);
		}

		$article['cta_label'] = $article['cta_label'] ? $article['cta_label'] : 'Vyhledat letenku';
		return $article;
	}

	private function fallback_article($deal) {
		$destination = $deal['destination'] ? $deal['destination'] : 'vybrané destinace';
		$price = $deal['price'] ? $deal['price'] : 'výhodnou cenu';
		$title = sprintf('Levné letenky do %s od %s', $destination, $price);

		return array(
			'title' => $title,
			'seo_title' => $title . ' | Zaletet.cz',
			'meta_description' => sprintf('Akční letenky do destinace %s z odletového letiště %s. Podívejte se na dostupné termíny a vyhledejte aktuální cenu.', $destination, $deal['origin']),
			'slug' => sanitize_title('levne-letenky-' . $destination . '-' . $price),
			'intro' => sprintf('Objevila se zajímavá akční letenka do destinace %s. Letí se z letiště %s a orientační cena začíná na %s.', $destination, $deal['origin'], $price),
			'deal_params' => array(
				'destination' => $destination,
				'origin' => $deal['origin'],
				'price' => $price,
				'terms' => $deal['terms'],
				'airline' => $deal['airline'] ? $deal['airline'] : 'dle dostupnosti',
				'trip_type' => $deal['trip_type'],
			),
			'destination_copy' => sprintf('%s patří mezi destinace, které dávají při dobré ceně letenky smysl pro kratší i delší cestu. Před rezervací doporučujeme porovnat délku přestupů, zahrnutá zavazadla a celkovou cenu celé trasy.', $destination),
			'why_worth_it' => 'Akce je zajímavá hlavně kombinací ceny, dostupných termínů a možnosti vyhledat návazné varianty podle vlastních preferencí. Nejlepší termíny u podobných akcí obvykle mizí rychle, proto se vyplatí cenu ověřit co nejdříve.',
			'cta_label' => 'Vyhledat letenku',
			'excerpt' => sprintf('Akční letenky do %s od %s.', $destination, $price),
		);
	}

	private function build_post_content($deal, $article) {
		$params = $article['deal_params'];
		$affiliate_url = $this->build_booking_url($deal);
		$landing_url = get_permalink($this->landing_page_id());
		if (!$landing_url) {
			$landing_url = get_category_link(absint($this->settings['category_id']));
		}

		$rows = array(
			'Destinace' => $params['destination'],
			'Odlet' => $params['origin'],
			'Cena' => $params['price'],
			'Termíny' => $params['terms'],
			'Aerolinka' => $params['airline'],
			'Typ letenky' => $params['trip_type'],
		);

		$html = '';
		$html .= wpautop(esc_html($article['intro']));
		$html .= '<div class="zfi-flight-box"><h2>Přehled akční letenky</h2><dl>';
		foreach ($rows as $label => $value) {
			$html .= '<dt>' . esc_html($label) . '</dt><dd>' . esc_html($value ? $value : 'dle dostupnosti') . '</dd>';
		}
		$html .= '</dl></div>';
		$html .= '<h2>O destinaci</h2>';
		$html .= wpautop(esc_html($article['destination_copy']));
		$html .= '<h2>Proč se letenka vyplatí</h2>';
		$html .= wpautop(esc_html($article['why_worth_it']));
		$html .= '<p><a class="zfi-cta-button" href="' . esc_url($affiliate_url) . '" rel="nofollow sponsored noopener" target="_blank">' . esc_html($article['cta_label']) . '</a></p>';
		$html .= '<p>Další tipy najdete na stránce <a href="' . esc_url($landing_url) . '">Levné letenky za akční cenu</a>.</p>';

		return $html;
	}

	public function build_booking_url($deal) {
		$booking_url = isset($deal['booking_url']) ? esc_url_raw($deal['booking_url']) : '';
		if ($booking_url) {
			if (false !== strpos(strtolower((string) wp_parse_url($booking_url, PHP_URL_HOST)), 'pelikan.cz')) {
				return $this->append_pelikan_affiliate($booking_url);
			}
			if (false !== strpos(strtolower((string) wp_parse_url($booking_url, PHP_URL_HOST)), 'ryanair.com') && !empty($deal['airline']) && false !== stripos($deal['airline'], 'Ryanair')) {
				return $booking_url;
			}
		}

		if (!empty($deal['pelikan_url'])) {
			return $this->append_pelikan_affiliate($deal['pelikan_url']);
		}

		return $this->build_pelikan_url($deal);
	}

	public function build_pelikan_url($deal) {
		$special_url = $this->special_pelikan_url($deal);
		if ($special_url) {
			return $this->append_pelikan_affiliate($special_url);
		}

		$route_url = $this->pelikan_route_url_for_deal($deal);
		if ($route_url) {
			return $this->append_pelikan_affiliate($route_url);
		}

		$base = isset($this->settings['affiliate_url']) && $this->settings['affiliate_url'] ? $this->settings['affiliate_url'] : 'https://www.pelikan.cz/cs';
		$affiliate_id = isset($this->settings['affiliate_id']) && $this->settings['affiliate_id'] ? $this->settings['affiliate_id'] : 'Kencha';
		$url = esc_url_raw(strtok($base, '?'));
		if (!$url) {
			$url = 'https://www.pelikan.cz/cs';
		}

		return untrailingslashit($url) . '?a_aid=' . rawurlencode($affiliate_id);
	}

	private function special_pelikan_url($deal) {
		$text = remove_accents(strtolower(implode(' ', array(
			isset($deal['feed_title']) ? $deal['feed_title'] : '',
			isset($deal['destination']) ? $deal['destination'] : '',
			isset($deal['summary']) ? $deal['summary'] : '',
			isset($deal['airline']) ? $deal['airline'] : '',
		))));

		if (false !== strpos($text, 'brazil') && false !== strpos($text, 'iberia')) {
			return 'https://www.pelikan.cz/cs/akcni-letenky/AF:IB,AT:REC-FOR-RIO-BUE-SAO,S:PRI';
		}

		return '';
	}

	private function pelikan_route_url_for_deal($deal) {
		$origin = $this->iata_for_place(isset($deal['origin']) ? $deal['origin'] : '');
		$destination = $this->iata_for_place((isset($deal['destination']) ? $deal['destination'] : '') . ' ' . (isset($deal['target']) ? $deal['target'] : '') . ' ' . (isset($deal['feed_title']) ? $deal['feed_title'] : ''));
		$dates = $this->dates_from_text((isset($deal['terms']) ? $deal['terms'] : '') . ' ' . (isset($deal['summary']) ? $deal['summary'] : ''));
		if (!$origin || !$destination || empty($dates['depart_date']) || empty($dates['return_date'])) {
			return '';
		}

		return sprintf(
			'https://www.pelikan.cz/cs/letenky/T:1,P:1000E;;,CDF:C%s,CDT:C%s,R:1,DD:%s,DR:%s/',
			rawurlencode($origin),
			rawurlencode($destination),
			rawurlencode(str_replace('-', '_', $dates['depart_date'])),
			rawurlencode(str_replace('-', '_', $dates['return_date']))
		);
	}

	private function iata_for_place($text) {
		$haystack = remove_accents((string) $text);
		$map = array(
			'Pardubice' => 'PED',
			'Praha' => 'PRG',
			'Prague' => 'PRG',
			'Viden' => 'VIE',
			'Vienna' => 'VIE',
			'Brno' => 'BRQ',
			'Bratislava' => 'BTS',
			'Katovice' => 'KTW',
			'Krakov' => 'KRK',
			'Mnichov' => 'MUC',
			'Berlin' => 'BER',
			'Ostrava' => 'OSR',
			'Malaga' => 'AGP',
			'Baku' => 'GYD',
			'Hurghada' => 'HRG',
			'Agadir' => 'AGA',
			'Brazilie' => 'RIO',
			'Brazil' => 'RIO',
			'Rio de Janeiro' => 'RIO',
			'Sao Paulo' => 'GRU',
			'Recife' => 'REC',
			'Fortaleza' => 'FOR',
			'Jordansko' => 'AMM',
			'Amman' => 'AMM',
			'Azory' => 'PDL',
			'Ponta Delgada' => 'PDL',
			'Dubaj' => 'DXB',
			'Dubai' => 'DXB',
			'Tenerife' => 'TCI',
			'Malta' => 'MLA',
			'Bergamo' => 'BGY',
			'Rim' => 'ROM',
			'Rome' => 'ROM',
			'Lisabon' => 'LIS',
			'Lisbon' => 'LIS',
		);

		foreach ($map as $needle => $code) {
			if (false !== stripos($haystack, remove_accents($needle))) {
				return $code;
			}
		}

		return '';
	}

	private function dates_from_text($text) {
		$result = array('depart_date' => '', 'return_date' => '');
		if (preg_match('/(\d{1,2})\.\s*(\d{1,2})\.\s*(\d{4})\s*[–-]\s*(\d{1,2})\.\s*(\d{1,2})\.\s*(\d{4})/u', $text, $m)) {
			$result['depart_date'] = $this->date_from_parts($m[3], $m[2], $m[1]);
			$result['return_date'] = $this->date_from_parts($m[6], $m[5], $m[4]);
			return $result;
		}
		if (preg_match('/(\d{1,2})\.\s*(\d{1,2})\.\s*[–-]\s*(\d{1,2})\.\s*(\d{1,2})\.\s*(\d{4})/u', $text, $m)) {
			$result['depart_date'] = $this->date_from_parts($m[5], $m[2], $m[1]);
			$result['return_date'] = $this->date_from_parts($m[5], $m[4], $m[3]);
		}
		return $result;
	}

	private function date_from_parts($year, $month, $day) {
		$year = absint($year);
		$month = absint($month);
		$day = absint($day);
		if (!$year || !$month || !$day || !checkdate($month, $day, $year)) {
			return '';
		}
		return sprintf('%04d-%02d-%02d', $year, $month, $day);
	}

	public function append_pelikan_affiliate($url) {
		$affiliate_id = isset($this->settings['affiliate_id']) && $this->settings['affiliate_id'] ? $this->settings['affiliate_id'] : 'Kencha';
		$url = esc_url_raw(html_entity_decode($url, ENT_QUOTES, get_bloginfo('charset')));
		if (!$url) {
			return $this->build_pelikan_url(array());
		}

		$url = remove_query_arg(array('a_aid', 'data1'), $url);
		return add_query_arg('a_aid', rawurlencode($affiliate_id), $url);
	}

	private function save_meta($post_id, $deal, $article) {
		update_post_meta($post_id, '_zfi_source_url', esc_url_raw($deal['source_url']));
		update_post_meta($post_id, '_zfi_source_name', sanitize_text_field($deal['source_name']));
		update_post_meta($post_id, '_zfi_source_hash', sanitize_text_field($deal['source_hash']));
		update_post_meta($post_id, '_zfi_dedupe_key', $this->dedupe_key($deal));
		update_post_meta($post_id, '_zfi_destination', sanitize_text_field($deal['destination']));
		update_post_meta($post_id, '_zfi_origin', sanitize_text_field($deal['origin']));
		update_post_meta($post_id, '_zfi_price_numeric', absint($deal['price_numeric']));
		update_post_meta($post_id, '_zfi_terms', sanitize_text_field($deal['terms']));
		update_post_meta($post_id, '_zfi_airline', sanitize_text_field($deal['airline']));
		update_post_meta($post_id, '_zfi_trip_type', sanitize_text_field($deal['trip_type']));
		update_post_meta($post_id, '_zfi_booking_url', esc_url_raw(isset($deal['booking_url']) ? $deal['booking_url'] : ''));
		update_post_meta($post_id, '_zfi_pelikan_url', esc_url_raw(isset($deal['pelikan_url']) ? $deal['pelikan_url'] : ''));
		update_post_meta($post_id, '_zfi_affiliate_url', esc_url_raw($this->build_booking_url($deal)));

		update_post_meta($post_id, '_rank_math_title', sanitize_text_field($article['seo_title']));
		update_post_meta($post_id, '_rank_math_description', sanitize_text_field(ZFI_Code_Filter::clean_text($article['meta_description'])));
	}

	private function is_duplicate($deal) {
		$checks = array(
			array('key' => '_zfi_source_url', 'value' => $deal['source_url']),
			array('key' => '_zfi_source_hash', 'value' => $deal['source_hash']),
			array('key' => '_zfi_dedupe_key', 'value' => $this->dedupe_key($deal)),
		);

		foreach ($checks as $check) {
			$query = new WP_Query(array(
				'post_type' => 'post',
				'post_status' => array('publish', 'draft', 'pending', 'future', 'private'),
				'fields' => 'ids',
				'posts_per_page' => 1,
				'no_found_rows' => true,
				'meta_query' => array(
					array(
						'key' => $check['key'],
						'value' => $check['value'],
					),
				),
			));

			if ($query->have_posts()) {
				return true;
			}
		}

		return false;
	}

	private function dedupe_key($deal) {
		$parts = array(
			isset($deal['destination']) ? $deal['destination'] : '',
			isset($deal['origin']) ? $deal['origin'] : '',
			isset($deal['price_numeric']) ? $deal['price_numeric'] : '',
			isset($deal['source_name']) ? $deal['source_name'] : '',
		);
		return sha1(strtolower(remove_accents(implode('|', $parts))));
	}

	/**
	 * Mistakes found on 8. 10. 2026 that a reader would see. A post with any of them is
	 * saved as a draft (and reported by bin/zaletet-hlidac.py) instead of going live.
	 */
	private function quality_problems($content) {
		$problems = array();
		$field = function ($label) use ($content) {
			return preg_match('/<dt>' . $label . '<\/dt>\s*<dd>(.*?)<\/dd>/su', $content, $m) ? trim(wp_strip_all_tags($m[1])) : '';
		};
		$destination = $field('Destinace');
		if (!$destination || preg_match('/letenk|last\s*minute|akční destinace|vybrané destinace|^(?:do|na|ze?)\s/iu', $destination)) {
			$problems[] = 'destinace „' . $destination . '“';
		}
		// Prices in the dates are fine ("víkendy od 2 651 Kč"); a scraped price line is not.
		if (preg_match('/→|Zobrazit|^\s*za\s+\d|Termíny\s+za/u', $field('Termíny'))) {
			$problems[] = 'termíny obsahují řádek s cenou';
		}
		if (preg_match('/ZALETSI|slevov\p{L}*\s+kód/iu', $content)) {
			$problems[] = 'slevový kód zdrojového webu';
		}
		if (false === strpos($content, 'zfi-cta-button')) {
			$problems[] = 'chybí tlačítko rezervace';
		}
		return $problems;
	}

	private function post_status() {
		$status = isset($this->settings['post_status']) ? $this->settings['post_status'] : 'publish';
		return in_array($status, array('draft', 'publish', 'pending'), true) ? $status : 'publish';
	}

	private function landing_page_id() {
		return isset($this->settings['landing_page_id']) ? absint($this->settings['landing_page_id']) : 0;
	}
}
