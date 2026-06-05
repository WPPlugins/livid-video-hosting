<?php

namespace Livid;

defined( 'ABSPATH' ) || exit;

use Livid\Migration\Scanner;
use Livid\Migration\Strategy_Registry;

/**
 * Admin-facing "download a diagnostics report" feature.
 *
 * Gives a non-technical site owner a one-click way to produce a JSON file that
 * tells support exactly where Vimeo references live on their site (including the
 * page-builder areas, widgets, custom fields, and custom tables the migration
 * itself doesn't reach). They click the button, email us the file, done.
 */
final class Diagnostics {

	private const ACTION = 'livid_download_diagnostics';
	private const NONCE  = 'livid_diagnostics';

	/** @var Scanner */
	private $scanner;

	/** @var Strategy_Registry */
	private $strategies;

	public function __construct( Scanner $scanner, Strategy_Registry $strategies ) {
		$this->scanner    = $scanner;
		$this->strategies = $strategies;

		add_action( 'admin_post_' . self::ACTION, [ $this, 'download' ] );
	}

	/**
	 * The nonce-protected URL the download button points at.
	 */
	public static function download_url(): string {
		return wp_nonce_url(
			admin_url( 'admin-post.php?action=' . self::ACTION ),
			self::NONCE
		);
	}

	/**
	 * Build the report and stream it back as a JSON file download.
	 */
	public function download(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You need to be an administrator to do that.', 'livid' ), '', [ 'response' => 403 ] );
		}
		check_admin_referer( self::NONCE );

		// Sweeping every table can take a while on a large site; give it room.
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		$report = ( new Diagnostics_Report( $this->scanner, $this->strategies ) )->build();
		$json   = wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( ! is_string( $json ) ) {
			$json = '{"error":"Failed to encode diagnostics report."}';
		}

		$host     = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$filename = 'livid-diagnostics-' . sanitize_file_name( $host ) . '-' . gmdate( 'Ymd-His' ) . '.json';

		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'Content-Length: ' . strlen( $json ) );

		// Raw file body: this is a downloaded .json attachment, not HTML output.
		echo $json; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}
}
