<?php
if (!defined('ABSPATH')) {
	exit;
}

class ZFI_Travelpayouts {
	private $settings;

	public function __construct($settings) {
		$this->settings = $settings;
	}

	public function render_widget() {
		$widget = isset($this->settings['travelpayouts_widget']) ? trim((string) $this->settings['travelpayouts_widget']) : '[zaletet_flight_search]';
		if ('' === $widget) {
			$widget = '[zaletet_flight_search]';
		}

		if ('[' === substr($widget, 0, 1)) {
			return do_shortcode($widget);
		}

		return wp_kses($widget, $this->allowed_widget_html());
	}

	private function allowed_widget_html() {
		return array(
			'div' => array(
				'id' => true,
				'class' => true,
				'style' => true,
				'data-*' => true,
			),
			'script' => array(
				'src' => true,
				'async' => true,
				'defer' => true,
				'charset' => true,
				'data-*' => true,
			),
			'iframe' => array(
				'src' => true,
				'width' => true,
				'height' => true,
				'style' => true,
				'loading' => true,
				'allow' => true,
				'allowfullscreen' => true,
			),
		);
	}
}
