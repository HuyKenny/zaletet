<?php
if (!defined('ABSPATH')) {
	exit;
}

class ZFI_Pexels {
	private $settings;
	private $logger;

	public function __construct($settings, ZFI_Logger $logger) {
		$this->settings = $settings;
		$this->logger = $logger;
	}

	public function attach_featured_image($post_id, $query, $force = false) {
		$api_key = isset($this->settings['pexels_api_key']) ? trim((string) $this->settings['pexels_api_key']) : '';
		if (!$api_key || !$query) {
			return 0;
		}

		if (!$force && has_post_thumbnail($post_id)) {
			return (int) get_post_thumbnail_id($post_id);
		}

		$used_query = '';
		$photo = null;
		foreach ($this->photo_queries($post_id, $query) as $photo_query) {
			$photo = $this->search_photo($photo_query, $api_key);
			if ($photo && !empty($photo['src']['large'])) {
				$used_query = $photo_query;
				break;
			}
		}

		if (!$photo || empty($photo['src']['large'])) {
			return 0;
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$tmp = download_url(esc_url_raw($photo['src']['large']));
		if (is_wp_error($tmp)) {
			$this->logger->warning('Pexels fotku se nepodařilo stáhnout: ' . $tmp->get_error_message(), array('post_id' => $post_id));
			return 0;
		}

		$file = array(
			'name' => sanitize_file_name('pexels-' . $used_query . '-' . absint($photo['id']) . '.jpg'),
			'tmp_name' => $tmp,
		);

		$attachment_id = media_handle_sideload($file, $post_id, 'Foto destinace ' . $used_query);
		if (is_wp_error($attachment_id)) {
			@unlink($tmp);
			$this->logger->warning('Pexels fotku se nepodařilo uložit: ' . $attachment_id->get_error_message(), array('post_id' => $post_id));
			return 0;
		}

		set_post_thumbnail($post_id, $attachment_id);

		$photographer = isset($photo['photographer']) ? sanitize_text_field($photo['photographer']) : '';
		$photo_url = isset($photo['url']) ? esc_url_raw($photo['url']) : '';
		$photographer_url = isset($photo['photographer_url']) ? esc_url_raw($photo['photographer_url']) : '';
		$alt = sprintf('%s - foto: %s / Pexels', sanitize_text_field($used_query), $photographer ? $photographer : 'Pexels');

		update_post_meta($attachment_id, '_wp_attachment_image_alt', $alt);
		update_post_meta($post_id, '_zfi_pexels_query', sanitize_text_field($used_query));
		update_post_meta($post_id, '_zfi_pexels_photo_id', absint($photo['id']));
		update_post_meta($post_id, '_zfi_pexels_photo_url', $photo_url);
		update_post_meta($post_id, '_zfi_pexels_photographer', $photographer);
		update_post_meta($post_id, '_zfi_pexels_photographer_url', $photographer_url);

		return $attachment_id;
	}

	public function refresh_post_featured_image($post_id, $force = true) {
		$query = get_post_meta($post_id, '_zfi_destination', true);
		if (!$query) {
			$query = get_the_title($post_id);
		}

		return $this->attach_featured_image($post_id, $query, $force);
	}

	private function photo_queries($post_id, $query) {
		$title = get_the_title($post_id);
		$haystack = trim($query . ' ' . $title);
		$queries = array();

		if (false !== strpos($query, ',')) {
			$parts = array_filter(array_map('trim', explode(',', $query)));
			if ($parts) {
				$queries[] = reset($parts) . ' city travel';
			}
		}

		$places = array(
			'Malaze' => 'Malaga Spain city beach',
			'Malagy' => 'Malaga Spain city beach',
			'Malaga' => 'Malaga Spain city beach',
			'Baku' => 'Baku Azerbaijan city skyline',
			'Hurghada' => 'Hurghada Egypt beach',
			'Agadir' => 'Agadir Morocco city beach',
			'Brazílie' => 'Rio de Janeiro Brazil city',
			'Brazilie' => 'Rio de Janeiro Brazil city',
			'Brazil' => 'Rio de Janeiro Brazil city',
			'Egypt' => 'Cairo Egypt city',
			'Maroko' => 'Rabat Morocco city',
			'Portugalsko' => 'Lisbon Portugal city',
			'Španělsko' => 'Madrid Spain city',
			'Spanelsko' => 'Madrid Spain city',
			'Itálie' => 'Rome Italy city',
			'Italie' => 'Rome Italy city',
			'Jordánsko' => 'Amman Jordan city',
			'Jordansko' => 'Amman Jordan city',
			'Kolumbie' => 'Bogota Colombia city',
			'Malta' => 'Valletta Malta city',
			'Tenerife' => 'Tenerife Spain coast',
			'Azory' => 'Azores Portugal landscape',
			'Bergamo' => 'Bergamo Italy old town',
		);

		foreach ($places as $needle => $photo_query) {
			if (false !== stripos(remove_accents($haystack), remove_accents($needle))) {
				$queries[] = $photo_query;
				break;
			}
		}

		$clean_query = trim(preg_replace('/\s+/u', ' ', wp_strip_all_tags($query)));
		if ($clean_query) {
			$queries[] = $clean_query . ' city travel';
			$queries[] = $clean_query;
		}

		$queries[] = 'capital city travel';
		return array_values(array_unique(array_filter($queries)));
	}

	private function search_photo($query, $api_key) {
		$url = add_query_arg(array(
			'query' => $query,
			'orientation' => 'landscape',
			'locale' => 'cs-CZ',
			'per_page' => 5,
		), 'https://api.pexels.com/v1/search');

		$response = wp_remote_get($url, array(
			'timeout' => 20,
			'headers' => array('Authorization' => $api_key),
		));

		if (is_wp_error($response)) {
			$this->logger->warning('Pexels API chyba: ' . $response->get_error_message());
			return null;
		}

		$code = wp_remote_retrieve_response_code($response);
		if ($code < 200 || $code >= 300) {
			$this->logger->warning('Pexels API vrátilo neočekávaný stav.', array('code' => $code));
			return null;
		}

		$data = json_decode(wp_remote_retrieve_body($response), true);
		if (empty($data['photos']) || !is_array($data['photos'])) {
			return null;
		}

		return $data['photos'][0];
	}
}
