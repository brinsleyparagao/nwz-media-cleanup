<?php
/**
 * Schema, settings, uploads location and lifecycle.
 *
 * @package NIBWOZ\MediaCleanup
 */

namespace NIBWOZ\MediaCleanup;

defined( 'ABSPATH' ) || exit;

/**
 * Shared helpers.
 */
final class Core {

	public const SCHEMA = '1';

	/**
	 * Plugin table name.
	 *
	 * @param string $suffix refs, files or quarantine.
	 */
	public static function table( string $suffix ): string {
		global $wpdb;
		return $wpdb->prefix . 'nwzmc_' . $suffix;
	}

	/**
	 * Saved settings with defaults.
	 *
	 * @return array{uninstall_cleanup: int}
	 */
	public static function settings(): array {
		$saved = get_option( 'nwzmc_settings', array() );
		return array_replace( array( 'uninstall_cleanup' => 0, 'disabled_sizes' => array(), 'workers' => 2 ), is_array( $saved ) ? $saved : array() );
	}

	/**
	 * Uploads folder: absolute base directory and the URL path marker used to find references in content.
	 *
	 * @return array{dir: string, marker: string}|null Null when the uploads folder is not available.
	 */
	public static function uploads(): ?array {
		$uploads = wp_get_upload_dir();
		if ( ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) || ! is_dir( $uploads['basedir'] ) ) {
			return null;
		}
		$path = (string) wp_parse_url( (string) $uploads['baseurl'], PHP_URL_PATH );
		return array(
			'dir'    => untrailingslashit( wp_normalize_path( (string) $uploads['basedir'] ) ),
			'marker' => trim( $path, '/' ),
		);
	}

	/**
	 * Name of the quarantine folder inside uploads, random per site so it cannot be guessed.
	 */
	public static function quarantine_folder(): string {
		$name = (string) get_option( 'nwzmc_quarantine_folder', '' );
		if ( ! preg_match( '/^nwzmc-quarantine-[a-z0-9]{12}$/', $name ) ) {
			$name = 'nwzmc-quarantine-' . strtolower( wp_generate_password( 12, false, false ) );
			update_option( 'nwzmc_quarantine_folder', $name, false );
		}
		return $name;
	}

	/**
	 * State of the media library and content when the scan finished. A change means the scan is stale.
	 */
	public static function fingerprint(): string {
		global $wpdb;
		// Attachments (new uploads or deletions) and saved content; oEmbed caches and revisions change on their own and are left out.
		$row = $wpdb->get_row( "SELECT MAX(CASE WHEN post_type = 'attachment' THEN ID END) AS max_id, SUM(post_type = 'attachment') AS attachments, MAX(CASE WHEN post_type NOT IN ('attachment','revision','oembed_cache') AND post_status <> 'auto-draft' THEN post_modified_gmt END) AS modified FROM {$wpdb->posts}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live state check; a cached value would hide new uploads and edits.
		$thumbs = (int) get_option( 'nwzmc_thumbs_at', 0 ); // Set when thumbnails were recreated or deleted.
		return $row ? md5( $row->max_id . '|' . $row->attachments . '|' . $row->modified . ( $thumbs ? '|' . $thumbs : '' ) ) : '';
	}

	/**
	 * Creates or updates the plugin tables. Charset utf8mb4 with utf8mb4_unicode_ci; paths are compared by MD5, so collation never affects matching.
	 */
	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$collate = 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
		dbDelta(
			'CREATE TABLE ' . self::table( 'refs' ) . " (
			path_hash char(32) NOT NULL,
			stem_hash char(32) NOT NULL,
			path varchar(1024) NOT NULL,
			attachment_id bigint(20) unsigned NOT NULL DEFAULT 0,
			registered tinyint(1) NOT NULL DEFAULT 0,
			in_content tinyint(1) NOT NULL DEFAULT 0,
			PRIMARY KEY  (path_hash),
			KEY stem (stem_hash,registered)
			) $collate;"
		);
		dbDelta(
			'CREATE TABLE ' . self::table( 'files' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			path_hash char(32) NOT NULL,
			path varchar(1024) NOT NULL,
			bytes bigint(20) unsigned NOT NULL DEFAULT 0,
			mtime bigint(20) unsigned NOT NULL DEFAULT 0,
			class varchar(20) NOT NULL,
			parent varchar(1024) NOT NULL DEFAULT '',
			status varchar(20) NOT NULL DEFAULT 'found',
			PRIMARY KEY  (id),
			UNIQUE KEY path_hash (path_hash),
			KEY class_status (class,status)
			) $collate;"
		);
		dbDelta(
			'CREATE TABLE ' . self::table( 'quarantine' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			batch varchar(20) NOT NULL,
			path varchar(1024) NOT NULL,
			bytes bigint(20) unsigned NOT NULL DEFAULT 0,
			class varchar(20) NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'held',
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY batch_status (batch,status)
			) $collate;"
		);
		update_option( 'nwzmc_schema', self::SCHEMA, false );
	}

	public static function activate(): void {
		self::install();
		self::quarantine_folder();
	}

	/**
	 * Deactivation keeps scan results and quarantined files: nothing is lost by turning the plugin off.
	 */
	public static function deactivate(): void {
		delete_transient( 'nwzmc_lock' );
	}

	public static function boot(): void {
		load_plugin_textdomain( 'nibwoz-media-cleanup', false, dirname( plugin_basename( FILE ) ) . '/languages' ); // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- Loads the pt_BR translation bundled in /languages, which language packs do not provide yet.
		if ( self::SCHEMA !== get_option( 'nwzmc_schema' ) ) {
			self::install();
		}
		Thumbs::boot();
		if ( is_admin() ) {
			Admin::boot();
		}
	}

	/**
	 * Short lock so two tabs never run the same step at the same time.
	 */
	public static function lock( string $key = '' ): bool {
		if ( get_transient( 'nwzmc_lock' . $key ) ) {
			return false;
		}
		set_transient( 'nwzmc_lock' . $key, 1, 120 );
		return true;
	}

	public static function unlock( string $key = '' ): void {
		delete_transient( 'nwzmc_lock' . $key );
	}

	/**
	 * Seconds available for one step of a batch request: 8 by default, never more than a third of max_execution_time.
	 */
	public static function step_seconds(): float {
		$limit   = (int) ini_get( 'max_execution_time' );
		$seconds = (float) apply_filters( 'nwzmc_step_seconds', 8.0 );
		if ( $limit > 0 ) {
			$seconds = min( $seconds, max( 2.0, $limit / 3 ) );
		}
		return max( 1.0, $seconds );
	}
}
