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

	/** Sizes WordPress itself registers; shown in their own block. */
	public const CORE = array( 'thumbnail', 'medium', 'medium_large', 'large', '1536x1536', '2048x2048' );

	/** Upper limit, in pixels of the longest side, of each block of other sizes. */
	private const BLOCKS = array(
		'small'  => 300,
		'medium' => 800,
		'large'  => 1600,
		'xlarge' => PHP_INT_MAX,
	);

	public const MAX_WORKERS = 4;

	/**
	 * Registered sizes grouped in blocks: "core" for the WordPress sizes, then by the longest side.
	 *
	 * @return array<string, array<string, array<string, mixed>>> Block key => sizes.
	 */
	public static function blocks(): array {
		$blocks = array_fill_keys( array_merge( array( 'core' ), array_keys( self::BLOCKS ) ), array() );
		foreach ( self::sizes() as $name => $size ) {
			if ( in_array( $name, self::CORE, true ) ) {
				$blocks['core'][ $name ] = $size;
				continue;
			}
			$side = max( $size['width'], $size['height'] );
			foreach ( self::BLOCKS as $key => $limit ) {
				if ( $side <= $limit ) {
					$blocks[ $key ][ $name ] = $size;
					break;
				}
			}
		}
		return array_filter( $blocks );
	}

	/**
	 * Workers configured for the next job (1 to MAX_WORKERS).
	 */
	public static function workers(): int {
		return max( 1, min( self::MAX_WORKERS, (int) ( Core::settings()['workers'] ?? 2 ) ) );
	}

	/**
	 * Current job, with the counters of every worker added up.
	 *
	 * @return array<string, mixed>
	 */
	public static function job(): array {
		$saved    = get_option( 'nwzmc_thumbs_job' );
		$defaults = array(
			'state'      => 'idle',
			'mode'       => 'regenerate',
			'delete_old' => 0,
			'workers'    => 1,
			'total'      => 0,
			'finished'   => 0,
		);
		$job      = array_replace( $defaults, is_array( $saved ) ? array_intersect_key( $saved, $defaults ) : array() );
		$job  += self::counters();
		$running = false;
		for ( $k = 0; $k < (int) $job['workers']; $k++ ) {
			$worker   = self::worker( $k );
			$running  = $running || 'running' === $worker['state'];
			foreach ( array( 'done', 'regenerated', 'repaired', 'deleted', 'freed', 'kept', 'failed' ) as $key ) {
				$job[ $key ] += (int) $worker[ $key ];
			}
			$job['errors'] = array_slice( array_merge( $job['errors'], $worker['errors'] ), 0, self::ERRORS );
			foreach ( $worker['sizes'] as $name => $size ) {
				foreach ( $size as $key => $value ) {
					$job['sizes'][ $name ][ $key ] = ( $job['sizes'][ $name ][ $key ] ?? 0 ) + (int) $value;
				}
			}
		}
		if ( 'running' === $job['state'] && ! $running ) {
			$job['state'] = 'done';
		}
		ksort( $job['sizes'] );
		return $job;
	}

	/**
	 * Empty counters of a worker (and of the merged job).
	 *
	 * @return array<string, mixed>
	 */
	private static function counters(): array {
		return array(
			'done'        => 0,
			'regenerated' => 0,
			'repaired'    => 0,
			'deleted'     => 0,
			'freed'       => 0,
			'kept'        => 0,
			'failed'      => 0,
			'errors'      => array(),
			'sizes'       => array(),
		);
	}

	/**
	 * State of one worker: its own cursor and counters, in its own option so workers never overwrite each other.
	 *
	 * @return array<string, mixed>
	 */
	private static function worker( int $k ): array {
		$saved = get_option( 'nwzmc_thumbs_w' . $k );
		return array_replace( array( 'state' => 'idle', 'last_id' => 0 ) + self::counters(), is_array( $saved ) ? $saved : array() );
	}

	/**
	 * Last size analysis, kept apart so that recreating does not erase it.
	 *
	 * @return array{finished: int, images: int, sizes: array<string, array<string, int>>}
	 */
	public static function analysis(): array {
		$saved = get_option( 'nwzmc_thumbs_analysis' );
		return array_replace( array( 'finished' => 0, 'images' => 0, 'sizes' => array() ), is_array( $saved ) ? $saved : array() );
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
	 * Starts a job over every image in the Media Library, split among the workers by image ID.
	 *
	 * @param string $mode       "regenerate", "repair" or "analyze".
	 * @param bool   $delete_old Delete files of sizes no longer created (regenerate only).
	 * @param int    $workers    Parallel workers, 1 to MAX_WORKERS.
	 * @return array<string, mixed>
	 */
	public static function start( string $mode, bool $delete_old, int $workers = 1 ): array {
		global $wpdb;
		$mode    = in_array( $mode, array( 'regenerate', 'repair', 'analyze' ), true ) ? $mode : 'regenerate';
		$workers = max( 1, min( self::MAX_WORKERS, $workers ) );
		for ( $k = 0; $k < self::MAX_WORKERS; $k++ ) {
			$k < $workers ? update_option( 'nwzmc_thumbs_w' . $k, array( 'state' => 'running' ), false ) : delete_option( 'nwzmc_thumbs_w' . $k );
		}
		update_option(
			'nwzmc_thumbs_job',
			array(
				'state'      => 'running',
				'mode'       => $mode,
				'delete_old' => 'regenerate' === $mode && $delete_old ? 1 : 0,
				'workers'    => $workers,
				'total'      => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type LIKE %s AND post_mime_type <> 'image/svg+xml'", 'image/%' ) ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live count for the progress bar.
				'finished'   => 0,
			),
			false
		);
		return self::job();
	}

	public static function stop(): void {
		$saved = get_option( 'nwzmc_thumbs_job' );
		if ( is_array( $saved ) && 'running' === $saved['state'] ) {
			$saved['state']    = 'stopped';
			$saved['finished'] = time();
			update_option( 'nwzmc_thumbs_job', $saved, false );
		}
	}

	/**
	 * Processes the images of one worker (ID modulo workers = k) until the step time runs out.
	 *
	 * @return array<string, mixed> The merged job.
	 */
	public static function step( int $k = 0 ): array {
		global $wpdb;
		$saved = get_option( 'nwzmc_thumbs_job' );
		if ( ! is_array( $saved ) || 'running' !== $saved['state'] || $k < 0 || $k >= (int) $saved['workers'] ) {
			return self::job();
		}
		$worker = self::worker( $k );
		if ( 'running' === $worker['state'] ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
			$deadline = microtime( true ) + Core::step_seconds();
			do {
				$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type LIKE %s AND post_mime_type <> 'image/svg+xml' AND ID > %d AND MOD(ID, %d) = %d ORDER BY ID LIMIT %d", 'image/%', (int) $worker['last_id'], (int) $saved['workers'], $k, self::BATCH ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Walks this worker's share of the images in ID order; resumes after the last one done.
				if ( ! $ids ) {
					$worker['state'] = 'done';
					break;
				}
				foreach ( $ids as $id ) {
					match ( $saved['mode'] ) {
						'repair'  => self::repair( (int) $id, $worker ),
						'analyze' => self::analyze( (int) $id, $worker ),
						default   => self::regenerate( (int) $id, $worker, ! empty( $saved['delete_old'] ) ),
					};
					$worker['last_id'] = (int) $id;
					++$worker['done'];
					if ( microtime( true ) >= $deadline ) {
						break 2;
					}
				}
			} while ( microtime( true ) < $deadline );
			update_option( 'nwzmc_thumbs_w' . $k, $worker, false );
		}
		$merged = self::job();
		if ( 'done' === $merged['state'] && 'running' === $saved['state'] ) {
			self::finish( $merged );
		}
		return $merged;
	}

	/**
	 * Closes a job once every worker is done: stores the analysis, and invalidates the scan when files or records changed.
	 *
	 * @param array<string, mixed> $job Merged job.
	 */
	private static function finish( array $job ): void {
		$saved             = (array) get_option( 'nwzmc_thumbs_job' );
		$saved['state']    = 'done';
		$saved['finished'] = time();
		update_option( 'nwzmc_thumbs_job', $saved, false );
		if ( 'analyze' === $job['mode'] ) {
			update_option(
				'nwzmc_thumbs_analysis',
				array(
					'finished' => time(),
					'images'   => (int) $job['done'],
					'sizes'    => $job['sizes'],
				),
				false
			);
		} elseif ( $job['regenerated'] || $job['repaired'] || $job['deleted'] ) {
			update_option( 'nwzmc_thumbs_at', time(), false ); // Invalidates the scan: the files the Media Library knows have changed.
		}
	}

	/**
	 * Counts, per size name in one image record: images, files on disk, bytes, missing files and files that appear in content.
	 *
	 * @param int                  $id     Attachment ID.
	 * @param array<string, mixed> $worker Worker, updated in place.
	 */
	private static function analyze( int $id, array &$worker ): void {
		$meta = wp_get_attachment_metadata( $id );
		$file = get_attached_file( $id );
		if ( ! is_array( $meta ) || empty( $meta['file'] ) || ! $file ) {
			return;
		}
		$folder   = dirname( (string) $meta['file'] );
		$absolute = dirname( $file );
		foreach ( (array) ( $meta['sizes'] ?? array() ) as $name => $size ) {
			if ( empty( $size['file'] ) ) {
				continue;
			}
			$row  = $worker['sizes'][ $name ] ?? array( 'images' => 0, 'files' => 0, 'bytes' => 0, 'missing' => 0, 'in_content' => 0 );
			$path = $absolute . '/' . wp_basename( (string) $size['file'] );
			++$row['images'];
			if ( is_file( $path ) ) {
				++$row['files'];
				$row['bytes'] += (int) filesize( $path );
				$row['in_content'] += self::in_content( Matcher::normalize( ( '.' === $folder ? '' : $folder . '/' ) . wp_basename( (string) $size['file'] ) ) ) ? 1 : 0;
			} else {
				++$row['missing'];
			}
			$worker['sizes'][ $name ] = $row;
		}
	}

	/**
	 * Recreates every enabled size of one image from its original file and, when asked, deletes the old size files.
	 *
	 * @param int                  $id         Attachment ID.
	 * @param array<string, mixed> $job        Worker counters, updated in place.
	 * @param bool                 $delete_old Delete the files of sizes no longer created.
	 */
	private static function regenerate( int $id, array &$job, bool $delete_old ): void {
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
		if ( ! $delete_old ) {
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
	 * @param array<string, mixed> $job Worker counters, updated in place.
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
