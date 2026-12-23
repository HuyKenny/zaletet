<?php

if (!defined('ABSPATH')) {
	exit;
}

/**
 * Removes promo codes that belong to the sites we import deals from (zaletsi.cz's
 * "ZALETSI"). They are not ours to publish and do not work on the Pelikán links we
 * send readers to. Codes issued by an airline itself (VietJet's SALE99) are left alone.
 */
class ZFI_Code_Filter {
	private static $codes = array('ZALETSI');

	public static function clean_html($html) {
		$html = (string) $html;
		if (!self::mentions_code($html)) {
			return $html;
		}

		$html = preg_replace_callback('/(?<=>|^)[^<>]+/u', function ($m) {
			return self::clean_text($m[0]);
		}, $html);

		// A summary row that only carried the code condition still needs a value.
		$html = preg_replace('/(<dt>Termíny<\/dt>\s*<dd>)\s*(<\/dd>)/u', '$1dle dostupnosti v rezervačním systému$2', $html);
		return preg_replace('/<p>\s*<\/p>\s*/u', '', $html);
	}

	public static function clean_text($text) {
		$text = (string) $text;
		if (!self::mentions_code($text)) {
			return $text;
		}

		$lead = preg_match('/^\s+/u', $text, $m) ? $m[0] : '';
		$trail = preg_match('/\s+$/u', $text, $m) ? $m[0] : '';
		$parts = preg_split('/(?<=[.!?;])\s+/u', trim($text));
		$kept = array();
		foreach ($parts as $sentence) {
			$sentence = self::clean_sentence($sentence);
			if ('' !== $sentence) {
				$kept[] = $sentence;
			}
		}

		return $kept ? $lead . implode(' ', $kept) . $trail : '';
	}

	private static function mentions_code($text) {
		foreach (self::$codes as $code) {
			if (false !== stripos($text, $code)) {
				return true;
			}
		}
		// The same condition written without the code's name.
		return (bool) preg_match('/slevov\p{L}*\s+kód\p{L}*.{0,40}rezervac/iu', $text);
	}

	private static function clean_sentence($sentence) {
		if (!self::mentions_code($sentence)) {
			return $sentence;
		}

		$names = implode('|', array_map('preg_quote', self::$codes));
		$code = '(?:(?:slevov\p{L}*|promo)\s*)?kód\p{L}*(?:\s*[„"]?(?:' . $names . ')[“"]?)?';
		$where = '(?:\s+zadan\p{L}*)?(?:\s+(?:přímo\s+)?v\s+(?:posledním\s+kroku\s+(?:každé\s+)?rezervace|závěru\s+rezervace|rezervaci))?';
		$with = '(?:při\s+(?:použití|zadání)|po\s+zadání|s|se|použitím)';

		$rules = array(
			// "Cena platí s kódem X a zahrnuje zavazadlo" keeps its subject: "Cena zahrnuje zavazadlo".
			'/^((?:uvedená\s+)?cena)\s+(?:platí\s+)?' . $with . '\s+' . $code . $where . '\s+a\s+/iu' => '$1 ',
			// "…, přičemž cena platí po zadání kódu „X“ v závěru rezervace" / "Uvedená cena platí při použití kódu…"
			'/,?\s*(?:a\s+to\s+|přičemž\s+|a\s+)?(?:(?:uvedená|nejnižší|uvedené)\s+){0,2}(?:cena|ceny|nabídka)\s+(?:(?:platí|je\s+dostupná|jsou\s+dostupné|se\s+uplatní)\s+)?(?:pouze\s+|jen\s+)?' . $with . '\s+' . $code . $where . '/iu' => '',
			'/\s+a\s+(?:je|jsou)\s+podmíněn\p{L}*\s+(?:použitím\s+)?' . $code . $where . '/iu' => '',
			'/\s+a\s+(?:uplatní\s+se|platí)\s+' . $with . '\s+' . $code . $where . '/iu' => '',
			'/\s+a\s+možnost\s+využít\s+' . $code . $where . '/iu' => '',
			'/,?\s*(?:a\s+to\s+)?' . $with . '\s+' . $code . $where . '/iu' => '',
		);
		foreach ($rules as $rule => $replacement) {
			$sentence = preg_replace($rule, $replacement, $sentence);
		}

		$sentence = trim(preg_replace(array('/\s+([.,;!?])/u', '/,([.;])/u', '/\s{2,}/u'), array('$1', '$1', ' '), $sentence));

		// Whatever still names the code ("Nezapomeň zadat kód…") or is now an empty shell
		// ("Uvedená cena platí.") goes as a whole.
		if (self::mentions_code($sentence) || preg_match('/\bkód/iu', $sentence) && preg_match('/' . $names . '/iu', $sentence)) {
			return '';
		}
		if (preg_match('/^(?:(?:uvedená|nejnižší|uvedené|tato)\s+){0,2}(?:cena|ceny|nabídka|platí)?(?:\s+(?:platí|je\s+dostupná|jsou\s+podmíněné))?\s*[.;]?$/iu', $sentence)) {
			return '';
		}
		// "Podle dostupných informací platí." lost its object.
		if (!preg_match('/\d/u', $sentence) && preg_match('/\splatí[.;]?$/iu', $sentence)) {
			return '';
		}
		// "Uvedená cena 14 424 Kč platí." says nothing once the condition is gone.
		if (preg_match('/^(?:(?:uvedená|nejnižší)\s+)*(?:cena|ceny)\b.*\s(?:platí|je\s+dostupná|jsou\s+dostupné)(?:\s+pouze)?[.;]?$/iu', $sentence)) {
			return '';
		}
		return $sentence;
	}
}
