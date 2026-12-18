<?php
/**
 * Quarantine: move orphan files to a protected folder, restore them, or delete them permanently.
 *
 * @package NIBWOZ\MediaCleanup
 */

namespace NIBWOZ\MediaCleanup;

defined( 'ABSPATH' ) || exit;

/**
 * File operations in time-limited steps. Every file is checked again right before it is touched.
 */
final class Quarantine {

	public const CLASSES = array( 'converted', 'old_size', 'unrelated' );

	private const ROWS = 100;

	/**
	 * WordPress filesystem in direct mode.
	 */
	private static function fs(): ?\WP_Filesystem_Base {
		global $wp_filesystem;
		require_once ABSPATH . 'wp-admin/includes/file.php';
		if ( ! Diagnostics::direct_filesystem() || ! WP_Filesystem() ) {
			return null;
		}
		return $wp_filesystem instanceof \WP_Filesystem_Base ? $wp_filesystem : null;
	}

	/**
	 * Absolute quarantine folder, created and protected on first use.
	 */
	public static function dir( array $uploads ): string {
		$dir = $uploads['dir'] . '/' . Core::quarantine_folder();
		if ( ! is_dir( $dir ) && wp_mkdir_p( $dir ) ) {
			$fs = self::fs();
			if ( $fs ) {
				$fs->put_contents( $dir . '/index.php', "<?php // Silence is golden.\n", FS_CHMOD_FILE );
				$fs->put_contents( $dir . '/.htaccess', "# NIBWOZ Media Cleanup quarantine: no public access.\nRequire all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n", FS_CHMOD_FILE );
			}
		}
		return $dir;
	}

	/**
	 * Whether the scan can still be trusted: finished and nothing uploaded or saved since.
	 */
	public static function scan_is_current(): bool {
		$job = Scanner::job();
		return 'done' === $job['state'] && '' !== $job['fingerprint'] && hash_equals( (string) $job['fingerprint'], Core::fingerprint() );
	}

	/**
	 * Reasons that stop a move of the given class (empty when it may run).
	 *
	 * @param string $class File class, or "" for a selection of several classes.
	 * @return string[]
	 */
	public static function move_blockers( string $class ): array {
		$messages = Diagnostics::blockers();
		if ( ! self::scan_is_current() ) {
			$messages[] = __( 'The scan is missing or out of date: files were uploaded or content was saved after it finished. Run a new scan first.', 'nibwoz-media-cleanup' );
		}
		if ( in_array( $class, array( 'converted', 'all', '' ), true ) ) {
			$converter = Diagnostics::converted_blocker();
			if ( '' !== $converter ) {
				$messages[] = $converter;
			}
		}
		return $messages;
	}

	/**
	 * Resolves a relative path inside a base folder and rejects anything that escapes it.
	 */
	private static function inside( string $base, string $relative ): ?string {
		$relative = Matcher::normalize( $relative );
		return '' === $relative ? null : $base . '/' . $relative;
	}

	/**
	 * Moves one step of files to quarantine.
	 *
	 * @param string $batch Batch id; "" starts a new batch.
	 * @param string $class Class to move, or "".
	 * @param int[]  $ids   Selected file ids (used when $class is "").
	 * @return array{done: bool, batch: string, moved: int, bytes: int, skipped: int, errors: string[]}
	 */
	public static function move( string $batch, string $class, array $ids ): array {
		global $wpdb;
		$result  = array(
			'done'    => true,
			'batch'   => $batch,
			'moved'   => 0,
			'bytes'   => 0,
			'skipped' => 0,
			'errors'  => array(),
		);
		$uploads = Core::uploads();
		$fs      = self::fs();
		if ( null === $uploads || null === $fs ) {
			$result['errors'][] = __( 'The filesystem is not available.', 'nibwoz-media-cleanup' );
			return $result;
		}
		if ( '' === $batch ) {
			$batch           = gmdate( 'YmdHis' ) . wp_rand( 100, 999 );
			$result['batch'] = $batch;
		}
		$files    = Core::table( 'files' );
		$base     = $uploads['dir'];
		$target   = self::dir( $uploads );
		$deadline = microtime( true ) + Core::step_seconds();
		$ids      = array_values( array_filter( array_map( 'absint', $ids ) ) );
		do {
			if ( 'all' === $class ) {
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, path, bytes, mtime, class FROM %i WHERE status = 'found' ORDER BY id LIMIT %d", $files, self::ROWS ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin table, read while it changes.
			} elseif ( '' !== $class ) {
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, path, bytes, mtime, class FROM %i WHERE status = 'found' AND class = %s ORDER BY id LIMIT %d", $files, $class, self::ROWS ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin table, read while it changes.
			} elseif ( $ids ) {
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, path, bytes, mtime, class FROM %i WHERE status = 'found' AND id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY id LIMIT %d', array_merge( array( $files ), $ids, array( self::ROWS ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table; the IN list contains only %d placeholders.
			} else {
				$rows = array();
			}
			foreach ( $rows as $row ) {
				$source = self::inside( $base, (string) $row->path );
				$dest   = self::inside( $target, (string) $row->path );
				$status = 'changed';
				clearstatcache( true, (string) $source );
				if ( null !== $source && null !== $dest && is_file( $source ) && ! is_link( $source ) && (int) filesize( $source ) === (int) $row->bytes && (int) filemtime( $source ) === (int) $row->mtime ) {
					$status = 'error';
					if ( ( is_dir( dirname( $dest ) ) || wp_mkdir_p( dirname( $dest ) ) ) && ! file_exists( $dest ) && $fs->move( $source, $dest, false ) ) {
						$status = 'quarantined';
						$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin table.
							Core::table( 'quarantine' ),
							array(
								'batch'      => $batch,
								'path'       => (string) $row->path,
								'bytes'      => (int) $row->bytes,
								'class'      => (string) $row->class,
								'status'     => 'held',
								'created_at' => current_time( 'mysql', true ),
							),
							array( '%s', '%s', '%d', '%s', '%s', '%s' )
						);
						++$result['moved'];
						$result['bytes'] += (int) $row->bytes;
					} else {
						/* translators: %s: file path relative to the uploads folder. */
						$result['errors'][] = sprintf( __( 'Could not move %s.', 'nibwoz-media-cleanup' ), (string) $row->path );
					}
				}
				if ( 'changed' === $status ) {
					++$result['skipped'];
				}
				$wpdb->update( $files, array( 'status' => $status ), array( 'id' => (int) $row->id ), array( '%s' ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin table.
				if ( microtime( true ) >= $deadline ) {
					break;
				}
			}
			$more = count( $rows ) > 0;
		} while ( $more && microtime( true ) < $deadline );
		$result['done'] = ! $more;
		return $result;
	}

	/**
	 * Restores or deletes one step of a quarantine batch.
	 *
	 * @param string $batch     Batch id.
	 * @param string $operation restore or delete.
	 * @return array{done: bool, count: int, bytes: int, skipped: int, errors: string[]}
	 */
	public static function release( string $batch, string $operation ): array {
		global $wpdb;
		$result  = array(
			'done'    => true,
			'count'   => 0,
			'bytes'   => 0,
			'skipped' => 0,
			'errors'  => array(),
		);
		$uploads = Core::uploads();
		$fs      = self::fs();
		if ( null === $uploads || null === $fs || ! preg_match( '/^\d{14,20}$/', $batch ) ) {
			$result['errors'][] = __( 'The filesystem is not available.', 'nibwoz-media-cleanup' );
			return $result;
		}
		$table    = Core::table( 'quarantine' );
		$files    = Core::table( 'files' );
		$held     = $uploads['dir'] . '/' . Core::quarantine_folder();
		$deadline = microtime( true ) + Core::step_seconds();
		do {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, path, bytes FROM %i WHERE batch = %s AND status = 'held' ORDER BY id LIMIT %d", $table, $batch, self::ROWS ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin table, read while it changes.
			foreach ( $rows as $row ) {
				$stored   = self::inside( $held, (string) $row->path );
				$original = self::inside( $uploads['dir'], (string) $row->path );
				$status   = 'held';
				if ( null === $stored || null === $original ) {
					$status = 'missing';
				} elseif ( ! is_file( $stored ) || is_link( $stored ) ) {
					$status = 'missing';
				} elseif ( 'delete' === $operation ) {
					wp_delete_file( $stored );
					$status = file_exists( $stored ) ? 'held' : 'deleted';
				} elseif ( file_exists( $original ) ) {
					$status = 'conflict';
				} elseif ( ( is_dir( dirname( $original ) ) || wp_mkdir_p( dirname( $original ) ) ) && $fs->move( $stored, $original, false ) ) {
					$status = 'restored';
				}
				if ( 'held' === $status ) {
					/* translators: %s: file path relative to the uploads folder. */
					$result['errors'][] = sprintf( __( 'Could not process %s.', 'nibwoz-media-cleanup' ), (string) $row->path );
					$status             = 'error';
				}
				if ( in_array( $status, array( 'deleted', 'restored' ), true ) ) {
					++$result['count'];
					$result['bytes'] += (int) $row->bytes;
					$wpdb->update( $files, array( 'status' => 'restored' === $status ? 'found' : 'deleted' ), array( 'path_hash' => md5( (string) $row->path ) ), array( '%s' ), array( '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin table.
				} else {
					++$result['skipped'];
				}
				$wpdb->update( $table, array( 'status' => $status ), array( 'id' => (int) $row->id ), array( '%s' ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin table.
				if ( microtime( true ) >= $deadline ) {
					break;
				}
			}
			$more = count( $rows ) > 0;
		} while ( $more && microtime( true ) < $deadline );
		$result['done'] = ! $more;
		if ( $result['done'] ) {
			self::prune( $held );
		}
		return $result;
	}

	/**
	 * Removes empty folders left inside the quarantine folder (never the folder itself or its protection files).
	 */
	private static function prune( string $held ): void {
		$fs = self::fs();
		if ( null === $fs || ! is_dir( $held ) ) {
			return;
		}
		$dirs = array();
		try {
			$items = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $held, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
			foreach ( $items as $item ) {
				if ( $item->isDir() && ! $item->isLink() ) {
					$dirs[] = $item->getPathname();
				}
			}
		} catch ( \UnexpectedValueException $e ) {
			return;
		}
		foreach ( $dirs as $dir ) {
			$entries = scandir( $dir );
			if ( is_array( $entries ) && 2 === count( $entries ) ) {
				$fs->rmdir( $dir );
			}
		}
	}

	/**
	 * Quarantine batches with their totals.
	 *
	 * @return array<int, object{batch: string, created_at: string, files: int, bytes: int, held: int, held_bytes: int}>
	 */
	public static function batches(): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( "SELECT batch, MIN(created_at) AS created_at, COUNT(*) AS files, SUM(bytes) AS bytes, SUM(status = 'held') AS held, SUM(IF(status = 'held', bytes, 0)) AS held_bytes, SUM(status IN ('error','missing','conflict')) AS problems FROM %i GROUP BY batch ORDER BY batch DESC LIMIT 200", Core::table( 'quarantine' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin table summary on the plugin screen.
	}

	/**
	 * Totals still held in quarantine.
	 *
	 * @return array{files: int, bytes: int}
	 */
	public static function held(): array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS files, COALESCE(SUM(bytes), 0) AS bytes FROM %i WHERE status = 'held'", Core::table( 'quarantine' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin table summary.
		return array(
			'files' => $row ? (int) $row->files : 0,
			'bytes' => $row ? (int) $row->bytes : 0,
		);
	}
}
