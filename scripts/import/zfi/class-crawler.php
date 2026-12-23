<?php
if (!defined('ABSPATH')) {
	exit;
}

class ZFI_Crawler {
	private $settings;
	private $logger;
	private $timeout;

	public function __construct($settings, ZFI_Logger $logger) {
		$this->settings = $settings;
		$this->logger = $logger;
		$this->timeout = max(8, absint(isset($settings['timeout']) ? $settings['timeout'] : 20));
	}

	public function collect_deals() {
		$deals = array();
		$sources = isset($this->settings['sources']) && is_array($this->settings['sources']) ? $this->settings['sources'] : array();

		foreach ($sources as $source) {
			if (empty($source['enabled']) || empty($source['url'])) {
				continue;
			}

			$items = $this->fetch_feed_items($source);
			foreach ($items as $item) {
				if (!empty($item['pelikan_calendar'])) {
					$deal = $this->extract_pelikan_calendar_deal($item, $source);
					if ($deal) {
						$deals[] = $deal;
					}
					continue;
				}

				if (!$this->item_recent_enough($item)) {
					$this->logger->info('Zdroj přeskočen, položka už není aktuální.', array('url' => $item['link'], 'published' => $item['published']));
					continue;
				}

				if (!$this->source_path_allowed($item['link'], $source)) {
					continue;
				}

				if (!$this->robots_allowed($item['link'])) {
					$this->logger->warning('Zdroj přeskočen kvůli robots.txt.', array('url' => $item['link']));
					continue;
				}

				$detail = $this->fetch_detail($item['link']);
				if (!$detail) {
					continue;
				}

				$deal = $this->extract_deal($item, $detail, $source);
				if (!$this->is_current_flight_deal($deal, $item, $detail)) {
					$this->logger->info('Zdroj přeskočen, nejde o samostatnou letenkovou akci.', array('url' => $item['link'], 'title' => $item['title']));
					continue;
				}

				$deals[] = $deal;
			}
		}

		return $deals;
	}

	private function fetch_feed_items($source) {
		$response = wp_remote_get(esc_url_raw($source['url']), array(
			'timeout' => $this->source_timeout($source),
			'user-agent' => 'Zaletet Flight Importer/1.0; https://zaletet.cz',
		));

		if (is_wp_error($response)) {
			$this->logger->error('Zdroj se nepodařilo načíst: ' . $response->get_error_message(), array('url' => $source['url']));
			return array();
		}

		$code = wp_remote_retrieve_response_code($response);
		if ($code < 200 || $code >= 300) {
			$this->logger->warning('Zdroj vrátil neočekávaný stav.', array('url' => $source['url'], 'code' => $code));
			return array();
		}

		$body = wp_remote_retrieve_body($response);
		if (!$body) {
			return array();
		}

		if (!function_exists('simplexml_load_string')) {
			$this->logger->error('Na serveru není dostupné PHP rozšíření SimpleXML, zdroj nelze parsovat.', array('url' => $source['url']));
			return array();
		}

		libxml_use_internal_errors(true);
		$xml = simplexml_load_string($body);
		if (!$xml) {
			$this->logger->warning('Zdroj nelze parsovat.', array('url' => $source['url']));
			return array();
		}

		if (isset($xml->Calendar->Calendar)) {
			return $this->fetch_pelikan_calendar_items($xml, $source);
		}

		$items = array();
		if (isset($xml->channel->item)) {
			foreach ($xml->channel->item as $item) {
				$link = trim((string) $item->link);
				if (!$link) {
					continue;
				}
				$to = array();
				foreach ($item->to as $to_code) {
					$code = trim((string) $to_code);
					if ($code) {
						$to[] = sanitize_text_field($code);
					}
				}
				$items[] = array(
					'title' => wp_strip_all_tags((string) $item->title),
					'link' => esc_url_raw($link),
					'description' => wp_strip_all_tags((string) $item->description),
					'published' => wp_strip_all_tags((string) $item->pubDate),
					'price' => wp_strip_all_tags((string) $item->price),
					'from' => wp_strip_all_tags((string) $item->from),
					'to' => $to,
				);
			}
		}

		return array_slice($items, 0, max(3, absint($this->settings['max_items']) * 4));
	}

	private function source_timeout($source) {
		$url = isset($source['url']) ? (string) $source['url'] : '';
		if (false !== strpos($url, 'calendars/xmlpromo')) {
			return max(45, $this->timeout);
		}
		return $this->timeout;
	}

	private function fetch_pelikan_calendar_items($xml, $source) {
		// Kept whole (not just today's imports) so deals from other feeds can link to the same flight.
		$this->logger->info('Pelikán kalendář uložen jako index pro párování.', array('offers' => ZFI_Pelikan_Index::save_from_xml($xml)));

		$daily_limit = min(30, max(0, absint(isset($this->settings['pelikan_daily_limit']) ? $this->settings['pelikan_daily_limit'] : 10)));
		if (!$daily_limit) {
			$this->logger->info('Pelikán kalendář je aktivní, ale denní limit je nastaven na 0.');
			return array();
		}

		$remaining = $daily_limit - $this->pelikan_imported_today_count();
		if ($remaining <= 0) {
			$this->logger->info('Pelikán kalendář dnes nepřidá další položky, denní limit už je naplněn.', array('limit' => $daily_limit));
			return array();
		}

		$items = array();
		$routes_today = $this->pelikan_imported_today_routes();
		$routes_in_batch = array();
		$seen = 0;
		$without_price = 0;
		$duplicates = 0;
		$route_duplicates = 0;
		foreach ($xml->Calendar->Calendar as $calendar) {
			$seen++;
			$id = $this->xml_text($calendar, 'CALENDAR_ID');
			$url = $this->xml_text($calendar, 'URL');
			$price = absint($this->xml_text($calendar, 'PRICE'));
			$from = $this->xml_text($calendar, 'FROM');
			$to = $this->xml_text($calendar, 'TO');
			if (!$id || !$url || !$price || !$from || !$to) {
				if (!$price) {
					$without_price++;
				}
				continue;
			}

			$source_hash = sha1('pelikan:' . $id);
			if ($this->source_hash_exists($source_hash)) {
				$duplicates++;
				continue;
			}

			$departure_iata = $this->xml_text($calendar, 'DEPARTURE_IATA');
			$destination_iata = $this->xml_text($calendar, 'DESTINATION_IATA');
			$route_key = $this->pelikan_route_key($from, $to);
			if (isset($routes_today[$route_key]) || isset($routes_in_batch[$route_key])) {
				$route_duplicates++;
				continue;
			}
			$routes_in_batch[$route_key] = true;

			$airline_code = $this->xml_text($calendar, 'AIRLINE');
			$terms = $this->pelikan_terms($calendar);
			$title = sprintf(
				'Letenky z %s do %s od %s Kč',
				$from,
				$to,
				number_format_i18n($price, 0)
			);

			$items[] = array(
				'pelikan_calendar' => true,
				'calendar_id' => sanitize_text_field($id),
				'title' => sanitize_text_field($title),
				'link' => esc_url_raw($url),
				'affiliate_link' => $this->append_pelikan_affiliate($url),
				'description' => sanitize_text_field(sprintf(
					'Pelikán kalendář uvádí akční letenku z %s do %s od %s Kč. Aerolinka: %s. Termíny: %s.',
					$from,
					$to,
					number_format_i18n($price, 0),
					$airline_code ? $this->airline_name($airline_code) : 'dle dostupnosti',
					$terms
				)),
				'published' => current_time('mysql'),
				'price' => $price,
				'from' => sanitize_text_field($from),
				'to' => sanitize_text_field($to),
				'departure_iata' => sanitize_text_field($departure_iata),
				'destination_iata' => sanitize_text_field($destination_iata),
				'citypair_iata' => sanitize_text_field($this->xml_text($calendar, 'CITYPAIR_IATA')),
				'airline_code' => sanitize_text_field($airline_code),
				'airline' => sanitize_text_field($this->airline_name($airline_code)),
				'terms' => sanitize_text_field($terms),
				'image_url' => esc_url_raw($this->xml_text($calendar, 'IMAGE_ORIGINAL') ? $this->xml_text($calendar, 'IMAGE_ORIGINAL') : $this->xml_text($calendar, 'IMAGE_970x250')),
				'source_hash' => $source_hash,
				'origin_priority' => $this->pelikan_origin_priority($departure_iata, $from),
				'interest_score' => $this->pelikan_interest_score($price, $from, $to, $departure_iata, $destination_iata, $airline_code),
			);
		}

		usort($items, array($this, 'sort_pelikan_items'));
		$items = array_slice($items, 0, $remaining);
		$this->logger->info('Pelikán kalendář připravil položky k importu.', array(
			'seen' => $seen,
			'without_price' => $without_price,
			'duplicates' => $duplicates,
			'route_duplicates' => $route_duplicates,
			'remaining_today' => $remaining,
			'prepared' => count($items),
		));
		return $items;
	}

	private function extract_pelikan_calendar_deal($item, $source) {
		$price = absint(isset($item['price']) ? $item['price'] : 0);
		if (!$price) {
			return array();
		}

		$origin = isset($item['from']) ? $item['from'] : '';
		$destination = isset($item['to']) ? $item['to'] : '';
		$airline = isset($item['airline']) ? $item['airline'] : '';
		$terms = isset($item['terms']) ? $item['terms'] : 'termíny dle kalendáře Pelikánu';
		$summary = sprintf(
			'Pelikán kalendář levných letenek uvádí nabídku %s - %s od %s Kč. Rezervace vede přímo na Pelikán s affiliate parametrem.',
			$origin,
			$destination,
			number_format_i18n($price, 0)
		);
		if ($airline) {
			$summary .= ' Aerolinka: ' . $airline . '.';
		}

		return array(
			'source_name' => isset($source['name']) ? sanitize_text_field($source['name']) : 'Pelikán kalendář',
			'source_url' => esc_url_raw($item['link']),
			'source_hash' => sanitize_text_field($item['source_hash']),
			'feed_title' => sanitize_text_field($item['title']),
			'destination' => sanitize_text_field($destination),
			'origin' => sanitize_text_field($origin),
			'target' => sanitize_text_field($destination),
			'price' => number_format_i18n($price, 0) . ' Kč',
			'price_numeric' => $price,
			'terms' => sanitize_text_field($terms),
			'airline' => sanitize_text_field($airline),
			'trip_type' => 'zpáteční letenka',
			'booking_url' => esc_url_raw($item['affiliate_link']),
			'pelikan_url' => esc_url_raw($item['affiliate_link']),
			'summary' => sanitize_text_field($summary),
			'extract' => sanitize_text_field($summary . ' Jde o faktický import z XML kalendáře, ne o převzatý článek. Text článku musí být vlastní a přirozený.'),
			'published' => sanitize_text_field($item['published']),
			'departure_iata' => sanitize_text_field(isset($item['departure_iata']) ? $item['departure_iata'] : ''),
			'destination_iata' => sanitize_text_field(isset($item['destination_iata']) ? $item['destination_iata'] : ''),
			'calendar_id' => sanitize_text_field(isset($item['calendar_id']) ? $item['calendar_id'] : ''),
		);
	}

	private function xml_text($element, $name) {
		if (!isset($element->{$name})) {
			return '';
		}
		return trim(wp_strip_all_tags((string) $element->{$name}));
	}

	private function pelikan_terms($calendar) {
		$weekend = $this->xml_text($calendar, 'WEEKEND_TERMS');
		$weekend_price = absint($this->xml_text($calendar, 'WEEKEND_TERMS_PRICE'));
		$next_weekend = $this->xml_text($calendar, 'NEXT_WEEKEND_TERMS');
		$next_weekend_price = absint($this->xml_text($calendar, 'NEXT_WEEKEND_TERMS_PRICE'));
		$parts = array();

		if ($weekend) {
			$parts[] = $weekend_price ? sprintf('víkendové termíny od %s Kč', number_format_i18n($weekend_price, 0)) : 'víkendové termíny dle kalendáře';
		}
		if ($next_weekend) {
			$parts[] = $next_weekend_price ? sprintf('další víkend od %s Kč', number_format_i18n($next_weekend_price, 0)) : 'další víkend dle kalendáře';
		}

		return $parts ? implode(', ', $parts) : 'termíny dle kalendáře Pelikánu';
	}

	private function airline_name($code) {
		return ZFI_Pelikan_Index::airline_name($code);
	}

	private function append_pelikan_affiliate($url) {
		$affiliate_id = isset($this->settings['affiliate_id']) && $this->settings['affiliate_id'] ? $this->settings['affiliate_id'] : 'Kencha';
		$url = esc_url_raw(html_entity_decode($url, ENT_QUOTES, get_bloginfo('charset')));
		if (!$url) {
			return '';
		}

		$url = remove_query_arg(array('a_aid', 'data1'), $url);
		return add_query_arg('a_aid', rawurlencode($affiliate_id), $url);
	}

	private function pelikan_imported_today_count() {
		$today = date('Y-m-d 00:00:00', current_time('timestamp'));
		$query = new WP_Query(array(
			'post_type' => 'post',
			'post_status' => array('publish', 'draft', 'pending', 'future', 'private'),
			'fields' => 'ids',
			'posts_per_page' => -1,
			'no_found_rows' => true,
			'date_query' => array(
				array(
					'after' => $today,
					'inclusive' => true,
				),
			),
			'meta_query' => array(
				array(
					'key' => '_zfi_source_url',
					'value' => 'www.pelikan.cz/akcni-letenka/',
					'compare' => 'LIKE',
				),
			),
		));

		return count($query->posts);
	}

	private function pelikan_imported_today_routes() {
		$today = date('Y-m-d 00:00:00', current_time('timestamp'));
		$query = new WP_Query(array(
			'post_type' => 'post',
			'post_status' => array('publish', 'draft', 'pending', 'future', 'private'),
			'fields' => 'ids',
			'posts_per_page' => -1,
			'no_found_rows' => true,
			'date_query' => array(
				array(
					'after' => $today,
					'inclusive' => true,
				),
			),
			'meta_query' => array(
				array(
					'key' => '_zfi_source_url',
					'value' => 'www.pelikan.cz/akcni-letenka/',
					'compare' => 'LIKE',
				),
			),
		));

		$routes = array();
		foreach ($query->posts as $post_id) {
			$origin = get_post_meta($post_id, '_zfi_origin', true);
			$destination = get_post_meta($post_id, '_zfi_destination', true);
			if ($origin && $destination) {
				$routes[$this->pelikan_route_key($origin, $destination)] = true;
			}
		}

		return $routes;
	}

	private function pelikan_route_key($from, $to) {
		return strtolower(remove_accents(trim((string) $from) . '|' . trim((string) $to)));
	}

	private function source_hash_exists($source_hash) {
		if (!$source_hash) {
			return false;
		}

		$query = new WP_Query(array(
			'post_type' => 'post',
			'post_status' => array('publish', 'draft', 'pending', 'future', 'private'),
			'fields' => 'ids',
			'posts_per_page' => 1,
			'no_found_rows' => true,
			'meta_query' => array(
				array(
					'key' => '_zfi_source_hash',
					'value' => $source_hash,
				),
			),
		));

		return $query->have_posts();
	}

	private function pelikan_origin_priority($iata, $from) {
		$key = strtoupper(trim((string) $iata));
		$from_key = remove_accents(strtolower((string) $from));
		$map = array(
			'PRG' => 0,
			'VIE' => 1,
			'BTS' => 1,
			'OSR' => 1,
			'BRQ' => 1,
			'KTW' => 2,
			'KRK' => 2,
			'MUC' => 3,
			'BER' => 3,
		);
		if (isset($map[$key])) {
			return $map[$key];
		}
		if (false !== strpos($from_key, 'praha')) {
			return 0;
		}
		if (false !== strpos($from_key, 'viden') || false !== strpos($from_key, 'bratislava') || false !== strpos($from_key, 'ostrava') || false !== strpos($from_key, 'brno')) {
			return 1;
		}
		return 4;
	}

	public function sort_pelikan_items($a, $b) {
		$score_a = isset($a['interest_score']) ? (int) $a['interest_score'] : 0;
		$score_b = isset($b['interest_score']) ? (int) $b['interest_score'] : 0;
		if ($score_a !== $score_b) {
			return $score_b - $score_a;
		}

		$priority_a = isset($a['origin_priority']) ? absint($a['origin_priority']) : 9;
		$priority_b = isset($b['origin_priority']) ? absint($b['origin_priority']) : 9;
		if ($priority_a !== $priority_b) {
			return $priority_a - $priority_b;
		}

		return absint(isset($a['price']) ? $a['price'] : 0) - absint(isset($b['price']) ? $b['price'] : 0);
	}

	private function pelikan_interest_score($price, $from, $to, $departure_iata, $destination_iata, $airline_code) {
		$price = absint($price);
		$score = 0;
		$origin_priority = $this->pelikan_origin_priority($departure_iata, $from);
		if (0 === $origin_priority) {
			$score += 35;
		} elseif (1 === $origin_priority) {
			$score += 26;
		} elseif (2 === $origin_priority) {
			$score += 15;
		} elseif (3 === $origin_priority) {
			$score += 8;
		}

		$destination_iata = strtoupper(trim((string) $destination_iata));
		$to_key = remove_accents(strtolower((string) $to));
		$high_value_iata = array('AGP', 'BCN', 'MAD', 'VLC', 'PMI', 'LIS', 'OPO', 'FNC', 'PDL', 'ATH', 'SKG', 'CFU', 'HER', 'CHQ', 'CTA', 'NAP', 'FCO', 'MXP', 'VCE', 'PAR', 'LON', 'DUB', 'DXB', 'AUH', 'IST', 'AMM', 'RAK', 'AGA', 'TFS', 'LPA', 'JFK', 'EWR', 'MIA', 'BKK', 'HKT', 'DPS', 'MLE', 'SEZ', 'ZNZ', 'CUN', 'MEX', 'RIO', 'GRU', 'SYD', 'NRT', 'HND', 'HAN', 'SGN');
		$high_value_words = array('barcelona', 'malaga', 'malorka', 'mallorca', 'lisabon', 'porto', 'madeira', 'azory', 'ateny', 'korfu', 'kreta', 'rim', 'neapol', 'benatky', 'pariz', 'londyn', 'dublin', 'dubaj', 'istanbul', 'amman', 'marakes', 'agadir', 'tenerife', 'kanarske', 'new york', 'miami', 'bangkok', 'phuket', 'bali', 'male', 'seychely', 'zanzibar', 'cancun', 'mexiko', 'rio', 'sao paulo', 'sydney', 'tokio', 'hanoj', 'vietnam');
		if (in_array($destination_iata, $high_value_iata, true)) {
			$score += 35;
		}
		foreach ($high_value_words as $word) {
			if (false !== strpos($to_key, $word)) {
				$score += 35;
				break;
			}
		}

		$low_value_words = array('poznan', 'poprad', 'timisoara', 'iasi', 'tuzla', 'nottingham uk');
		foreach ($low_value_words as $word) {
			if (false !== strpos($to_key, $word)) {
				$score -= 22;
				break;
			}
		}

		$long_haul_iata = array('JFK', 'EWR', 'MIA', 'BKK', 'HKT', 'DPS', 'MLE', 'SEZ', 'ZNZ', 'CUN', 'MEX', 'RIO', 'GRU', 'SYD', 'NRT', 'HND', 'HAN', 'SGN');
		if (in_array($destination_iata, $long_haul_iata, true)) {
			if ($price && $price <= 12000) {
				$score += 50;
			} elseif ($price && $price <= 18000) {
				$score += 35;
			} elseif ($price && $price <= 30000) {
				$score += 18;
			}
		} else {
			if ($price && $price <= 1200) {
				$score += 20;
			} elseif ($price && $price <= 2500) {
				$score += 28;
			} elseif ($price && $price <= 4500) {
				$score += 16;
			} elseif ($price && $price <= 7500) {
				$score += 8;
			}
		}

		$airline_code = strtoupper(trim((string) $airline_code));
		if (in_array($airline_code, array('FR', 'W6', 'VY', 'U2', 'QS'), true)) {
			$score += 4;
		}
		if (in_array($airline_code, array('EK', 'EY', 'QR', 'TK', 'IB', 'TP', 'OS', 'LH', 'AF', 'KL'), true)) {
			$score += 6;
		}

		return $score;
	}

	private function source_path_allowed($url, $source) {
		$path = wp_parse_url($url, PHP_URL_PATH);
		$include = isset($source['include_path']) ? trim((string) $source['include_path']) : '';
		$exclude = isset($source['exclude_path']) ? trim((string) $source['exclude_path']) : '';

		if ($include && false === strpos($path, $include)) {
			return false;
		}

		if ($exclude && false !== strpos($path, $exclude)) {
			return false;
		}

		return true;
	}

	private function fetch_detail($url) {
		$response = wp_remote_get(esc_url_raw($url), array(
			'timeout' => $this->timeout,
			'user-agent' => 'Zaletet Flight Importer/1.0; https://zaletet.cz',
		));

		if (is_wp_error($response)) {
			$this->logger->warning('Detail akce se nepodařilo načíst: ' . $response->get_error_message(), array('url' => $url));
			return '';
		}

		$code = wp_remote_retrieve_response_code($response);
		if ($code < 200 || $code >= 300) {
			$this->logger->warning('Detail akce vrátil neočekávaný stav.', array('url' => $url, 'code' => $code));
			return '';
		}

		return wp_remote_retrieve_body($response);
	}

	private function extract_deal($item, $html, $source) {
		$title = $item['title'];
		$plain = $this->html_to_text($html);
		$meta_description = $this->extract_meta_description($html);
		$feed_text = $title . ' ' . (isset($item['description']) ? $item['description'] : '') . ' ' . (isset($item['price']) ? $item['price'] : '');
		$price = $this->extract_price($feed_text . ' ' . $plain);
		$destination = $this->extract_destination($title, $feed_text);
		$origin = $this->extract_origin($feed_text . ' ' . $plain);
		$terms = $this->extract_terms($feed_text . ' ' . $plain);
		$airline = $this->extract_airline($feed_text . ' ' . $plain);
		$type = $this->extract_trip_type($feed_text . ' ' . $plain);
		$booking_links = $this->extract_booking_links($html, $airline);
		if (!$booking_links['pelikan_url'] || in_array(trim((string) wp_parse_url($booking_links['pelikan_url'], PHP_URL_PATH), '/'), array('', 'cs'), true)) {
			$match = ZFI_Pelikan_Index::match($title . ' ' . $destination, $origin, $airline, $price);
			if ($match) {
				$booking_links['pelikan_url'] = $this->append_pelikan_affiliate($match);
			}
		}

		return array(
			'source_name' => isset($source['name']) ? sanitize_text_field($source['name']) : '',
			'source_url' => esc_url_raw($item['link']),
			'source_hash' => sha1($item['link']),
			'feed_title' => sanitize_text_field($title),
			'destination' => $destination,
			'origin' => $origin,
			'target' => $destination,
			'price' => $price ? number_format_i18n($price, 0) . ' Kč' : '',
			'price_numeric' => $price,
			'terms' => ZFI_Code_Filter::clean_text($terms),
			'airline' => $airline,
			'trip_type' => $type,
			'booking_url' => $booking_links['booking_url'],
			'pelikan_url' => $booking_links['pelikan_url'],
			// The source's own promo code never reaches the model (ZFI_Code_Filter).
			'summary' => ZFI_Code_Filter::clean_text($this->trim_text($meta_description ? $meta_description : $plain, 500)),
			'extract' => ZFI_Code_Filter::clean_text($this->trim_text($plain, 1600)),
			'published' => sanitize_text_field($item['published']),
		);
	}

	public function extract_booking_links($html, $airline = '') {
		$links = array(
			'booking_url' => '',
			'pelikan_url' => '',
		);

		if (!preg_match_all('/href=["\']([^"\']+)["\']/i', $html, $matches)) {
			return $links;
		}

		$ryanair = '';
		$pelikan = '';
		foreach ($matches[1] as $href) {
			$url = esc_url_raw(html_entity_decode($href, ENT_QUOTES, get_bloginfo('charset')));
			if (!$url) {
				continue;
			}
			$host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
			if (!$ryanair && false !== strpos($host, 'ryanair.com')) {
				$ryanair = $url;
			}
			if (!$pelikan && false !== strpos($host, 'pelikan.cz')) {
				$pelikan = $url;
			}
			if ($ryanair && $pelikan) {
				break;
			}
		}

		$links['pelikan_url'] = $pelikan;
		if ($ryanair && false !== stripos($airline, 'Ryanair')) {
			$links['booking_url'] = $ryanair;
		} elseif ($pelikan) {
			$links['booking_url'] = $pelikan;
		}

		return $links;
	}

	private function item_recent_enough($item) {
		$published = isset($item['published']) ? trim((string) $item['published']) : '';
		if (!$published) {
			return true;
		}

		$timestamp = strtotime($published);
		if (!$timestamp) {
			return true;
		}

		$max_days = min(14, max(1, absint(isset($this->settings['max_age_days']) ? $this->settings['max_age_days'] : 3)));
		$now = current_time('timestamp');
		if ($timestamp > $now + HOUR_IN_SECONDS) {
			return false;
		}

		return ($now - $timestamp) <= ($max_days * DAY_IN_SECONDS);
	}

	private function is_current_flight_deal($deal, $item, $html) {
		$feed_text = implode(' ', array(
			isset($item['title']) ? $item['title'] : '',
			isset($item['description']) ? $item['description'] : '',
			isset($item['price']) ? $item['price'] : '',
		));
		$detail_text = implode(' ', array(
			isset($deal['summary']) ? $deal['summary'] : '',
			isset($deal['extract']) ? $deal['extract'] : '',
		));
		$feed_text = strtolower(remove_accents($this->html_to_text($feed_text)));
		$detail_text = strtolower(remove_accents($this->html_to_text($detail_text)));

		$exclude_signals = array(
			'all inclusive',
			'all-inclusive',
			'zajezd',
			'zajezdy',
			'hotel',
			'ubytovani',
			'pobyt',
			'noci',
			'nocu',
			'po vlastni ose',
			'cedok',
			'delegat',
			'transferem z letiste',
		);
		foreach ($exclude_signals as $signal) {
			if (false !== strpos($feed_text, $signal)) {
				return false;
			}
		}

		$text = $feed_text . ' ' . $detail_text;
		$flight_signals = array(
			'letenk',
			'let do',
			'lety do',
			'zpatecni',
			'jednosmern',
			'open jaw',
			'open-jaw',
			'aerolink',
			'ryanair',
			'wizz air',
			'iberia',
			'tap portugal',
			'novou link',
			'nove link',
		);
		foreach ($flight_signals as $signal) {
			if (false !== strpos($text, $signal)) {
				return true;
			}
		}

		$has_route = !empty($item['from']) && !empty($item['to']) && is_array($item['to']);
		$has_booking = !empty($deal['booking_url']) || !empty($deal['pelikan_url']);
		return $has_route && $has_booking && !empty($deal['price_numeric']);
	}

	private function html_to_text($html) {
		$html = preg_replace('/<script\b[^>]*>.*?<\/script>/is', ' ', $html);
		$html = preg_replace('/<style\b[^>]*>.*?<\/style>/is', ' ', $html);
		$html = preg_replace('/<nav\b[^>]*>.*?<\/nav>/is', ' ', $html);
		$html = preg_replace('/<footer\b[^>]*>.*?<\/footer>/is', ' ', $html);
		$text = html_entity_decode(wp_strip_all_tags($html), ENT_QUOTES, get_bloginfo('charset'));
		return trim(preg_replace('/\s+/u', ' ', $text));
	}

	private function extract_meta_description($html) {
		if (preg_match('/<meta[^>]+name=["\']description["\'][^>]+content=["\']([^"\']+)["\']/i', $html, $m)) {
			return html_entity_decode($m[1], ENT_QUOTES, get_bloginfo('charset'));
		}
		if (preg_match('/<meta[^>]+property=["\']og:description["\'][^>]+content=["\']([^"\']+)["\']/i', $html, $m)) {
			return html_entity_decode($m[1], ENT_QUOTES, get_bloginfo('charset'));
		}
		return '';
	}

	private function extract_price($text) {
		if (preg_match('/(\d[\d\s\.]{2,})\s*Kč/u', $text, $m)) {
			return absint(preg_replace('/[^\d]/', '', $m[1]));
		}
		return 0;
	}

	private function extract_destination($title, $text) {
		$haystack = $title . ' ' . $text;
		$patterns = array(
			'/do\s+([A-ZÁ-Ža-zá-ž\s\-]+?)\s*(?:-|–|:|\(|$)/u',
			'/letenky\s+do\s+([A-ZÁ-Ža-zá-ž\s\-]+?)(?:\s+od|\s+za|\s+-|\s+\(|$)/u',
			'/do\s+([A-ZÁ-Ža-zá-ž\s\-]+?)\s+(?:od|za|v akci|pod)/u',
			// "z Prahy na Madeiru přímým letem" has no separator after the place.
			'/z\s+(?:Prahy|Vídně|Brna|Bratislavy|Katovic)\s+(?:do|na)\s+([A-ZÁ-Ž][a-zá-ž]+(?:\s+[A-ZÁ-Ž][a-zá-ž]+)?)/u',
			'/(?:Praha|Prahy)\s*(?:-|–|→)\s*([A-ZÁ-Ž][a-zá-ž]+(?:\s+[A-ZÁ-Ž][a-zá-ž]+)?)/u',
			'/na\s+([A-ZÁ-Ža-zá-ž\s\-]+?)\s*(?:-|–|:|\(|$)/u',
			'/([A-ZÁ-Ž][A-ZÁ-Ža-zá-ž\s\-]+?)\s+z\s+(?:Prahy|Vídně|Brna|Bratislavy)/u',
		);

		$place_map = array(
			'Bangkoku' => 'Bangkok',
			'Bangkok' => 'Bangkok',
			'Jordanska' => 'Jordánsko',
			'Jordansko' => 'Jordánsko',
			'Ammanu' => 'Ammán',
			'Amman' => 'Ammán',
			'Azory' => 'Azory',
			'Ponta Delgada' => 'Azory',
			'Malaze' => 'Malaga',
			'Malagy' => 'Malaga',
			'Malaga' => 'Malaga',
			'Madeir' => 'Madeira',
			'Funchal' => 'Madeira',
			'Kanarsk' => 'Kanárské ostrovy',
			'Mallorc' => 'Mallorca',
			'Maltu' => 'Malta',
		);

		foreach ($patterns as $pattern) {
			if (preg_match($pattern, $title, $m)) {
				// Titles inflect the place ("na Madeiru"); prefer the map's base form.
				foreach ($place_map as $needle => $destination) {
					if (0 === stripos(remove_accents(trim($m[1])), remove_accents($needle))) {
						return $destination;
					}
				}
				return $this->clean_place($m[1]);
			}
		}

		foreach ($place_map as $needle => $destination) {
			if (false !== stripos(remove_accents($haystack), remove_accents($needle))) {
				return $destination;
			}
		}

		if (preg_match('/\b(Brazílie|Azory|Jordánsko|Tenerife|Kolumbie|Bergamo|Malta|Egypt|Portugalsko|Španělsko|Itálie)\b/u', $haystack, $m)) {
			return $this->clean_place($m[1]);
		}

		// The first title chunk is often a teaser ("Last minute letenky"), never print that as a place.
		$parts = preg_split('/[-–|:]/u', $title);
		$place = isset($parts[0]) ? $parts[0] : $title;
		if (preg_match('/letenk|last\s*minute|akce|sleva/iu', $place)) {
			return $this->clean_place('');
		}
		return $this->clean_place($place);
	}

	private function extract_origin($text) {
		$map = array(
			'Prahy' => 'Praha',
			'Vídně' => 'Vídeň',
			'Brna' => 'Brno',
			'Bratislavy' => 'Bratislava',
			'Katovic' => 'Katovice',
			'Mnichova' => 'Mnichov',
			'Berlína' => 'Berlín',
		);

		foreach ($map as $needle => $city) {
			if (preg_match('/z\s+' . preg_quote($needle, '/') . '\b/u', $text)) {
				return $city;
			}
		}

		if (preg_match('/\b(PRG|VIE|BRQ|BTS|KTW|MUC|BER)\b/u', $text, $m)) {
			return $m[1];
		}

		return 'Praha';
	}

	private function extract_terms($text) {
		// "dostupné za 6 152 Kč" is a price sentence, not dates; skip those matches.
		if (preg_match_all('/(?:termíny|termín|dostupné)\s+(?:jsou\s+)?([^\.]{20,180})\./iu', $text, $all)) {
			foreach ($all[1] as $candidate) {
				if (!preg_match('/Kč|→|^\s*za\s+\d/u', $candidate)) {
					return $this->trim_text($candidate, 180);
				}
			}
		}
		if (preg_match('/(?:leden|únor|březen|duben|květen|červen|červenec|srpen|září|říjen|listopad|prosinec)[^\.]{0,120}/iu', $text, $m)) {
			return $this->trim_text($m[0], 160);
		}
		return 'dle dostupnosti v rezervačním systému';
	}

	private function extract_airline($text) {
		$airlines = array('Iberia', 'Ryanair', 'Wizz Air', 'Smartwings', 'Eurowings', 'Lufthansa', 'KLM', 'Air France', 'Turkish Airlines', 'Qatar Airways', 'LOT', 'Austrian Airlines', 'TAP Air Portugal');
		foreach ($airlines as $airline) {
			if (false !== stripos($text, $airline)) {
				return $airline;
			}
		}
		return '';
	}

	private function extract_trip_type($text) {
		if (preg_match('/open[\s-]?jaw|návratem do/iu', $text)) {
			return 'open jaw';
		}
		if (preg_match('/jednosměrn/iu', $text)) {
			return 'jednosměrná letenka';
		}
		return 'zpáteční letenka';
	}

	private function clean_place($place) {
		$place = wp_strip_all_tags((string) $place);
		$place = preg_replace('/\s+/u', ' ', $place);
		$place = trim($place, " \t\n\r\0\x0B-–:.,");
		// "Do Malajsie" came through as the place name on 8. 10. 2026.
		$place = preg_replace('/^(?:(?:akční|levné|wow|nové|spousta|do|na|ze?)\s+)+/iu', '', $place);
		return sanitize_text_field($place ? $place : 'akční destinace');
	}

	private function trim_text($text, $limit) {
		$text = trim(preg_replace('/\s+/u', ' ', wp_strip_all_tags((string) $text)));
		if (function_exists('mb_strlen') && mb_strlen($text) > $limit) {
			return mb_substr($text, 0, $limit - 1) . '…';
		}
		return strlen($text) > $limit ? substr($text, 0, $limit - 1) . '...' : $text;
	}

	private function robots_allowed($url) {
		$host = wp_parse_url($url, PHP_URL_HOST);
		$scheme = wp_parse_url($url, PHP_URL_SCHEME);
		$path = wp_parse_url($url, PHP_URL_PATH);
		if (!$host || !$scheme || !$path) {
			return false;
		}

		$cache_key = 'zfi_robots_' . md5($scheme . '://' . $host);
		$robots = get_transient($cache_key);
		if (false === $robots) {
			$response = wp_remote_get($scheme . '://' . $host . '/robots.txt', array(
				'timeout' => $this->timeout,
				'user-agent' => 'Zaletet Flight Importer/1.0; https://zaletet.cz',
			));
			if (is_wp_error($response) || wp_remote_retrieve_response_code($response) < 200 || wp_remote_retrieve_response_code($response) >= 300) {
				return false;
			}
			$robots = wp_remote_retrieve_body($response);
			set_transient($cache_key, $robots, DAY_IN_SECONDS);
		}

		return $this->evaluate_robots($robots, $path);
	}

	private function evaluate_robots($robots, $path) {
		$rules = array();
		$applies = false;
		foreach (preg_split('/\R/u', (string) $robots) as $line) {
			$line = trim(preg_replace('/#.*/', '', $line));
			if ('' === $line || false === strpos($line, ':')) {
				continue;
			}
			list($field, $value) = array_map('trim', explode(':', $line, 2));
			$field = strtolower($field);
			if ('user-agent' === $field) {
				$applies = ('*' === $value);
				continue;
			}
			if ($applies && in_array($field, array('allow', 'disallow'), true)) {
				$rules[] = array('type' => $field, 'path' => $value);
			}
		}

		$matched = null;
		foreach ($rules as $rule) {
			if ('' === $rule['path']) {
				continue;
			}
			if (0 === strpos($path, $rule['path'])) {
				if (null === $matched || strlen($rule['path']) >= strlen($matched['path'])) {
					$matched = $rule;
				}
			}
		}

		return !$matched || 'allow' === $matched['type'];
	}
}
