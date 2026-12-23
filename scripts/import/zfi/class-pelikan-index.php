<?php

if (!defined('ABSPATH')) {
	exit;
}

/**
 * Every offer from the Pelikán XML calendar, kept so that deals imported from other
 * feeds can link to the same flight on Pelikán instead of its homepage.
 */
class ZFI_Pelikan_Index {
	const OPTION = 'zfi_pelikan_index';

	private static $airlines = array(
		'FR' => 'Ryanair',
		'W6' => 'Wizz Air',
		'QS' => 'Smartwings',
		'IB' => 'Iberia',
		'TP' => 'TAP Air Portugal',
		'OS' => 'Austrian Airlines',
		'EK' => 'Emirates',
		'EY' => 'Etihad Airways',
		'VJ' => 'VietJet Air',
		'LH' => 'Lufthansa',
		'KL' => 'KLM',
		'AF' => 'Air France',
		'LO' => 'LOT',
		'TK' => 'Turkish Airlines',
		'QR' => 'Qatar Airways',
		'EW' => 'Eurowings',
		'U2' => 'easyJet',
	);

	public static function airline_name($code) {
		$code = strtoupper(trim((string) $code));
		return isset(self::$airlines[$code]) ? self::$airlines[$code] : $code;
	}

	private static function airline_code($name) {
		$name = strtolower(trim((string) $name));
		if (strlen($name) < 3) {
			return '';
		}
		foreach (self::$airlines as $code => $airline) {
			$airline = strtolower($airline);
			// Articles shorten names: "TAP" for TAP Air Portugal, "Etihad" for Etihad Airways.
			if (0 === strpos($airline, $name) || 0 === strpos($name, $airline)) {
				return $code;
			}
		}
		return '';
	}

	public static function save_from_xml($xml) {
		$offers = array();
		foreach ($xml->Calendar->Calendar as $calendar) {
			$url = trim((string) $calendar->URL);
			$from = trim((string) $calendar->FROM);
			$to = trim((string) $calendar->TO);
			$price = absint((string) $calendar->PRICE);
			if (!$url || !$from || !$to || !$price) {
				continue;
			}
			$offers[] = array(
				'url' => esc_url_raw($url),
				'from' => sanitize_text_field($from),
				'to' => sanitize_text_field($to),
				'dep' => strtoupper(sanitize_text_field((string) $calendar->DEPARTURE_IATA)),
				'dst' => strtoupper(sanitize_text_field((string) $calendar->DESTINATION_IATA)),
				'air' => strtoupper(sanitize_text_field((string) $calendar->AIRLINE)),
				'price' => $price,
			);
		}

		if ($offers) {
			update_option(self::OPTION, array('saved' => time(), 'offers' => $offers), false);
		}
		return count($offers);
	}

	public static function offers() {
		$index = get_option(self::OPTION, array());
		return isset($index['offers']) && is_array($index['offers']) ? $index['offers'] : array();
	}

	/**
	 * Pelikán URL (without affiliate) of the offer that matches the deal, or '' when the
	 * route is unclear. A wrong flight is worse than the homepage, so ambiguity returns ''.
	 */
	public static function match($text, $origin = '', $airline = '', $price = 0, $offers = null) {
		$offers = null === $offers ? self::offers() : $offers;
		if (!$offers) {
			return '';
		}

		$words = self::words($text);
		// A round-the-world ticket names many places, none of which is "the" flight.
		if (false !== strpos(self::fold($text), 'kolem sveta')) {
			return '';
		}
		// The title says where the flight leaves from ("z Vídně", "z Mnichova"); the stored
		// origin often defaults to Praha, which matched Vienna deals to Prague flights.
		if (preg_match_all('/\bze?\s+(\p{Lu}\p{Ll}+)/u', $text, $from_title) && $from_title[1]) {
			$origin = implode(' ', $from_title[1]);
		}
		$origin_words = self::words($origin ? $origin : 'Praha');

		$by_destination = array();
		foreach ($offers as $offer) {
			if (!self::mentions($origin_words, $offer['from']) && !in_array(strtolower($offer['dep']), $origin_words, true)) {
				continue;
			}
			if (!self::mentions($words, $offer['to'])) {
				continue;
			}
			$by_destination[$offer['dst'] ? $offer['dst'] : $offer['to']][] = $offer;
		}

		// "Phuket, Bali, Austrálie…" names several places; no single flight fits.
		if (1 !== count($by_destination)) {
			return '';
		}
		$candidates = reset($by_destination);

		$code = self::airline_code($airline);
		if ($code) {
			$same = array_values(array_filter($candidates, function ($offer) use ($code) {
				return $offer['air'] === $code;
			}));
			if ($same) {
				$candidates = $same;
			}
		}

		$price = absint($price);
		usort($candidates, function ($a, $b) use ($price) {
			if ($price) {
				return abs($a['price'] - $price) - abs($b['price'] - $price);
			}
			return $a['price'] - $b['price'];
		});

		// Same route at four times the price is not the deal the article describes.
		$best = $candidates[0];
		if ($price && ($best['price'] > $price * 2.5 || $best['price'] < $price * 0.4)) {
			return '';
		}

		return $best['url'];
	}

	// Words that name different places in different offers ("Sal Island" vs Iceland = Island,
	// Santiago in Chile vs Cape Verde), so they must not decide a match on their own.
	private static $ambiguous = array('island', 'santiago', 'sever', 'severni', 'jizni', 'nove', 'novy', 'san', 'santa', 'saint', 'port', 'puerto', 'city', 'ostrov', 'ostrovy');

	private static function fold($text) {
		$text = function_exists('remove_accents') ? remove_accents((string) $text) : (string) $text;
		return strtolower(trim($text));
	}

	private static function words($text) {
		preg_match_all('/[a-z]{3,}/', self::fold($text), $m);
		return $m[0];
	}

	// Czech inflects names ("na Madeiru", "do Neapole"), so compare word stems.
	private static function mentions($words, $place) {
		foreach (self::words($place) as $name) {
			if (in_array($name, self::$ambiguous, true)) {
				continue;
			}
			if (strlen($name) < 4) {
				// "Sal", "Rim": too short for a stem, so only the exact word counts.
				if (in_array($name, $words, true)) {
					return true;
				}
				continue;
			}
			$stem = substr($name, 0, max(4, min(5, strlen($name) - 1)));
			// The e drops out when declined: Vídeň → z Vídně, Plzeň → z Plzně.
			$short = preg_match('/^(.+)e([^aeiouy])$/', $name, $m) ? $m[1] . $m[2] : '';
			foreach ($words as $word) {
				if (strlen($word) - strlen($name) > 3) {
					continue;
				}
				if (0 === strpos($word, $stem) || ($short && 0 === strpos($word, $short))) {
					return true;
				}
			}
		}
		return false;
	}
}
