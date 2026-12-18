<?php
/**
 * Thumbnails: choose which image sizes are generated, recreate them for every image and fix image records.
 *
 * @package NIBWOZ\MediaCleanup
 */

namespace NIBWOZ\MediaCleanup;

defined( 'ABSPATH' ) || exit;

final class Thumbs {

	/** The Media Library grid and the editor need this size; it is never switched off. */
	public const LOCKED = array( 'thumbnail' );

	private const BATCH  = 10;
	private const ERRORS = 20;

	public static function boot(): void {
		add_filter( 'intermediate_image_sizes_advanced', array( self::class, 'filter_sizes' ), 20 );
		add_filter( 'wp_get_missing_image_subsizes', array( self::class, 'filter_sizes' ), 20 ); // Used when recreating and when an upload resumes.
	}

	/**
	 * Sizes switched off in the plugin settings.
	 *
	 * @return string[]
	 */
	public static function disabled(): array {
		$settings = Core::settings();
		return array_values( array_diff( array_map( 'strval', (array) ( $settings['disabled_sizes'] ?? array() ) ), self::LOCKED ) );
	}

	/**
	 * Removes the switched-off sizes from the list WordPress is about to create.
	 *
	 * @param array<string, mixed> $sizes Sizes to create, keyed by name.
	 * @return array<string, mixed>
	 */
	public static function filter_sizes( array $sizes ): array {
		return array_diff_key( $sizes, array_flip( self::disabled() ) );
	}

	/**
	 * Registered sizes with their state. A size with the same width, height and crop as an earlier one is marked as repeated.
	 *
	 * @return array<string, array{width: int, height: int, crop: mixed, enabled: bool, locked: bool, same_as: string}>
	 */
	public static function sizes(): array {
		$disabled = self::disabled();
		$seen     = array();
		$sizes    = array();
		foreach ( wp_get_registered_image_subsizes() as $name => $size ) {
			$key            = (int) $size['width'] . 'x' . (int) $size['height'] . '|' . wp_json_encode( $size['crop'] );
			$sizes[ $name ] = array(
				'width'   => (int) $size['width'],
				'height'  => (int) $size['height'],
				'crop'    => $size['crop'],
				'enabled' => ! in_array( $name, $disabled, true ),
				'locked'  => in_array( $name, self::LOCKED, true ),
				'same_as' => $seen[ $key ] ?? '',
			);
			$seen[ $key ] ??= $name;
		}
		return $sizes;
	}

	/**
	 * Repeated sizes that can be switched off: every size that repeats an earlier one, except the locked ones.
	 *
	 * @return string[]
	 */
	public static function repeated(): array {
		return array_keys( array_filter( self::sizes(), static fn( array $size ): bool => '' !== $size['same_as'] && ! $size['locked'] ) );
	}

	/**
	 * Current job, with defaults.
	 *
	 * @return array<string, mixed>
	 */
	public static function job(): array {
		$job = get_option( 'nwzmc_thumbs_job' );
		return array_replace(
			array(
				'state'       => 'idle',
				'mode'        => 'regenerate',
				'delete_old'  => 0,
				'last_id'     => 0,
				'total'       => 0,
				'done'        => 0,
				'regenerated' => 0,
				'repaired'    => 0,
				'deleted'     => 0,
				'freed'       => 0,
				'kept'        => 0,
				'failed'      => 0,
				'errors'      => array(),
				'finished'    => 0,
			),
			is_array( $job ) ? $job : array()
		);
	}

	/**
	 * Reasons a job cannot start: the general blockers and, to delete old files, a missing or outdated scan.
	 *
	 * @return string[]
	 */
	public static function blockers( bool $delete_old ): array {
		$messages = Diagnostics::blockers();
		if ( $delete_old && ( 'done' !== Scanner::job()['state'] || ! Quarantine::scan_is_current() ) ) {
			$messages[] = __( 'Deleting old thumbnails needs a current scan, so that files used in content are kept. Run a new scan first.', 'nibwoz-media-cleanup' );
		}
		return $messages;
	}

	/**
	 * Starts a job over every image in the Media Library.
	 *
	 * @param string $mode       "regenerate" or "repair".
	 * @param bool   $delete_old Delete files of sizes no longer created (regenerate only).
	 * @return array<string, mixed>
	 */
	public static function start( string $mode, bool $delete_old ): array {
		global $wpdb;
		$job          = self::job();
		$job          = array_replace(
			$job,
			array(
				'state'       => 'running',
				'mode'        => 'repair' === $mode ? 'repair' : 'regenerate',
				'delete_old'  => 'repair' !== $mode && $delete_old ? 1 : 0,
				'last_id'     => 0,
				'done'        => 0,
				'regenerated' => 0,
				'repaired'    => 0,
				'deleted'     => 0,
				'freed'       => 0,
				'kept'        => 0,
				'failed'      => 0,
				'errors'      => array(),
				'finished'    => 0,
			)
		);
		$job['total'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type LIKE %s AND post_mime_type <> 'image/svg+xml'", 'image/%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live count for the progress bar.
		update_option( 'nwzmc_thumbs_job', $job, false );
		return $job;
	}

	public static function stop(): void {
		$job = self::job();
		if ( 'running' === $job['state'] ) {
			$job['state']    = 'stopped';
			$job['finished'] = time();
			update_option( 'nwzmc_thumbs_job', $job, false );
		}
	}

	/**
	 * Processes images until the step time runs out.
	 *
	 * @return array<string, mixed>
	 */
	public static function step(): array {
		global $wpdb;
		$job = self::job();
		if ( 'running' !== $job['state'] ) {
			return $job;
		}
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$deadline = microtime( true ) + Core::step_seconds();
		do {
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type LIKE %s AND post_mime_type <> 'image/svg+xml' AND ID > %d ORDER BY ID LIMIT %d", 'image/%', (int) $job['last_id'], self::BATCH ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Walks the images in ID order; resumes after the last one done.
			if ( ! $ids ) {
				$job['state']    = 'done';
				$job['finished'] = time();
				if ( $job['regenerated'] || $job['repaired'] || $job['deleted'] ) {
					update_option( 'nwzmc_thumbs_at', time(), false ); // Invalidates the scan: the files the Media Library knows have changed.
				}
				break;
			}
			foreach ( $ids as $id ) {
				'repair' === $job['mode'] ? self::repair( (int) $id, $job ) : self::regenerate( (int) $id, $job );
				$job['last_id'] = (int) $id;
				++$job['done'];
				if ( microtime( true ) >= $deadline ) {
					break 2;
				}
			}
		} while ( microtime( true ) < $deadline );
		update_option( 'nwzmc_thumbs_job', $job, false );
		return $job;
	}

	/**
	 * Recreates every enabled size of one image from its original file and, when asked, deletes the old size files.
	 *
	 * @param int                  $id  Attachment ID.
	 * @param array<string, mixed> $job Job, updated in place.
	 */
	private static function regenerate( int $id, array &$job ): void {
		$meta     = wp_get_attachment_metadata( $id );
		$original = wp_get_original_image_path( $id );
		if ( ! is_array( $meta ) || empty( $meta['file'] ) || ! $original || ! is_file( $original ) ) {
			self::fail( $job, $id, __( 'the original file is missing', 'nibwoz-media-cleanup' ) );
			return;
		}
		$old           = wp_list_pluck( (array) ( $meta['sizes'] ?? array() ), 'file' );
		$backup        = $meta;
		$meta['sizes'] = array();
		wp_update_attachment_metadata( $id, $meta );
		$new = wp_update_image_subsizes( $id );
		if ( is_wp_error( $new ) || ! is_array( $new ) ) {
			wp_update_attachment_metadata( $id, $backup );
			self::fail( $job, $id, is_wp_error( $new ) ? $new->get_error_message() : __( 'the sizes could not be created', 'nibwoz-media-cleanup' ) );
			return;
		}
		++$job['regenerated'];
		if ( ! $job['delete_old'] ) {
			return;
		}
		$keep = array_merge( wp_list_pluck( (array) ( $new['sizes'] ?? array() ), 'file' ), array( wp_basename( (string) $new['file'] ) ) );
		if ( ! empty( $new['original_image'] ) ) {
			$keep[] = (string) $new['original_image'];
		}
		$folder = dirname( (string) $meta['file'] );
		$base   = Core::uploads();
		foreach ( array_unique( array_diff( array_map( 'strval', $old ), $keep ) ) as $file ) {
			$relative = Matcher::normalize( ( '.' === $folder ? '' : $folder . '/' ) . $file );
			$path     = null === $base || '' === $relative ? '' : $base['dir'] . '/' . $relative;
			if ( '' === $path || ! is_file( $path ) || is_link( $path ) ) {
				continue;
			}
			if ( self::in_content( $relative ) ) {
				++$job['kept'];
				continue;
			}
			$bytes = (int) filesize( $path );
			wp_delete_file( $path );
			if ( ! file_exists( $path ) ) {
				++$job['deleted'];
				$job['freed'] += $bytes;
			}
		}
	}

	/**
	 * Removes from one image's record the sizes whose files no longer exist.
	 *
	 * @param int                  $id  Attachment ID.
	 * @param array<string, mixed> $job Job, updated in place.
	 */
	private static function repair( int $id, array &$job ): void {
		$meta = wp_get_attachment_metadata( $id );
		$file = get_attached_file( $id );
		if ( ! is_array( $meta ) || ! $file || ! is_file( $file ) ) {
			self::fail( $job, $id, __( 'the original file is missing', 'nibwoz-media-cleanup' ) );
			return;
		}
		$folder  = dirname( $file );
		$removed = 0;
		foreach ( (array) ( $meta['sizes'] ?? array() ) as $name => $size ) {
			if ( empty( $size['file'] ) || ! is_file( $folder . '/' . wp_basename( (string) $size['file'] ) ) ) {
				unset( $meta['sizes'][ $name ] );
				++$removed;
			}
		}
		if ( $removed ) {
			wp_update_attachment_metadata( $id, $meta );
			$job['repaired'] += $removed;
		}
	}

	/**
	 * Whether the last scan found this path in content (posts, Elementor data, custom fields, options).
	 */
	private static function in_content( string $relative ): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT in_content FROM %i WHERE path_hash = %s', Core::table( 'refs' ), md5( $relative ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin table, one key lookup per old file.
	}

	/**
	 * Counts a failed image and keeps the first messages for the report.
	 *
	 * @param array<string, mixed> $job Job, updated in place.
	 */
	private static function fail( array &$job, int $id, string $reason ): void {
		++$job['failed'];
		if ( count( $job['errors'] ) < self::ERRORS ) {
			/* translators: 1: attachment ID, 2: reason. */
			$job['errors'][] = sprintf( __( 'Image #%1$d: %2$s.', 'nibwoz-media-cleanup' ), $id, $reason );
		}
	}
}
