<?php
/**
 * Resumable scan in time-limited steps: registered files, references in content, files on disk, plugin folders.
 *
 * @package NIBWOZ\MediaCleanup
 */

namespace NIBWOZ\MediaCleanup;

defined( 'ABSPATH' ) || exit;

/**
 * Scan state machine. State lives in the nwzmc_job option, so a closed tab or a cut request resumes where it stopped.
 */
final class Scanner {

	public const PHASES = array( 'registered', 'posts', 'postmeta', 'termmeta', 'usermeta', 'options', 'files', 'folders' );

	/** Meta keys read in the "registered" phase; skipped when looking for references. */
	private const ATTACHMENT_KEYS = array( '_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_backup_sizes' );

	/** Rows per database batch; text rows are capped lower because Elementor data can be large. */
	private const ROWS = 300;
	private const TEXT_ROWS = 150;
	private const FILES = 400;

	/**
	 * Current job, with defaults.
	 *
	 * @return array<string, mixed>
	 */
	public static function job(): array {
		$job = get_option( 'nwzmc_job', array() );
		return array_replace(
			array(
				'state'       => 'idle',
				'phase'       => '',
				'cursor'      => 0,
				'started'     => 0,
				'finished'    => 0,
				'fingerprint' => '',
				'dirs'        => array(),
				'folders'     => array(),
				'stats'       => self::empty_stats(),
			),
			is_array( $job ) ? $job : array()
		);
	}

	/**
	 * Counters shown on the screens.
	 *
	 * @return array<string, int>
	 */
	public static function empty_stats(): array {
		return array(
			'attachments'   => 0,
			'registered'    => 0,
			'rows'          => 0,
			'references'    => 0,
			'files'         => 0,
			'bytes'         => 0,
			'kept_registered' => 0,
			'kept_content'  => 0,
			'orphans'       => 0,
		);
	}

	private static function save( array $job ): void {
		update_option( 'nwzmc_job', $job, false );
	}

	/**
	 * Starts a new scan: clears the previous results (quarantine records are kept).
	 *
	 * @return array<string, mixed>
	 */
	public static function start(): array {
		global $wpdb;
		foreach ( array( 'refs', 'files' ) as $suffix ) {
			$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', Core::table( $suffix ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Empties the plugin's own result tables before a new scan.
		}
		$job = array_replace(
			self::job(),
			array(
				'state'       => 'running',
				'phase'       => self::PHASES[0],
				'cursor'      => 0,
				'started'     => time(),
				'finished'    => 0,
				'fingerprint' => '',
				'dirs'        => array(),
				'folders'     => array(),
				'stats'       => self::empty_stats(),
			)
		);
		self::save( $job );
		return $job;
	}

	/**
	 * Stops the scan. Results are discarded because a partial scan cannot tell orphans apart.
	 */
	public static function stop(): void {
		$job          = self::job();
		$job['state'] = 'idle';
		$job['phase'] = '';
		self::save( $job );
	}

	/**
	 * Runs phases until the time budget ends.
	 *
	 * @return array<string, mixed> Job after the step.
	 */
	public static function step(): array {
		$job     = self::job();
		$uploads = Core::uploads();
		if ( 'running' !== $job['state'] || null === $uploads ) {
			return $job;
		}
		$deadline = microtime( true ) + Core::step_seconds();
		while ( 'running' === $job['state'] && microtime( true ) < $deadline ) {
			$more = match ( $job['phase'] ) {
				'registered' => self::registered( $job, $uploads ),
				'posts'      => self::text_rows( $job, $uploads, 'posts' ),
				'postmeta'   => self::text_rows( $job, $uploads, 'postmeta' ),
				'termmeta'   => self::text_rows( $job, $uploads, 'termmeta' ),
				'usermeta'   => self::text_rows( $job, $uploads, 'usermeta' ),
				'options'    => self::text_rows( $job, $uploads, 'options' ),
				'files'      => self::files( $job, $uploads, $deadline ),
				'folders'    => self::folders( $job, $uploads, $deadline ),
				default      => false,
			};
			if ( ! $more ) {
				$next = array_search( $job['phase'], self::PHASES, true );
				if ( false === $next || ! isset( self::PHASES[ $next + 1 ] ) ) {
					$job['state']       = 'done';
					$job['phase']       = '';
					$job['finished']    = time();
					$job['fingerprint'] = Core::fingerprint();
				} else {
					$job['phase']  = self::PHASES[ $next + 1 ];
					$job['cursor'] = 0;
				}
			}
			self::save( $job );
		}
		return $job;
	}

	/**
	 * Inserts or merges references. Flags only go up: a path seen as registered stays registered.
	 *
	 * @param array<string, array{0: int, 1: int, 2: int}> $rows Path => [attachment id, registered, in content].
	 */
	private static function upsert( array $rows ): void {
		global $wpdb;
		foreach ( array_chunk( $rows, 200, true ) as $chunk ) {
			$values = array();
			$args   = array( Core::table( 'refs' ) );
			foreach ( $chunk as $path => $row ) {
				$values[] = '(%s,%s,%s,%d,%d,%d)';
				array_push( $args, md5( (string) $path ), md5( Matcher::stem( (string) $path ) ), (string) $path, $row[0], $row[1], $row[2] );
			}
			$sql = 'INSERT INTO %i (path_hash,stem_hash,path,attachment_id,registered,in_content) VALUES ' . implode( ',', $values )
				. ' ON DUPLICATE KEY UPDATE attachment_id = IF(VALUES(attachment_id) > 0, VALUES(attachment_id), attachment_id), registered = GREATEST(registered, VALUES(registered)), in_content = GREATEST(in_content, VALUES(in_content))';
			$wpdb->query( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin table; $sql holds only placeholders built above.
		}
	}

	/**
	 * Converts a stored attachment path (relative, or absolute inside uploads on old sites) to a relative path.
	 *
	 * @param string $file    Stored value of _wp_attached_file.
	 * @param string $basedir Absolute uploads folder.
	 */
	private static function relative( string $file, string $basedir ): string {
		$file = wp_normalize_path( $file );
		if ( str_starts_with( $file, $basedir . '/' ) ) {
			$file = substr( $file, strlen( $basedir ) + 1 );
		} elseif ( str_starts_with( $file, '/' ) || preg_match( '~^[a-z]:/~i', $file ) ) {
			return '';
		}
		return Matcher::normalize( $file );
	}

	/**
	 * Phase 1: every file the Media Library knows: main file, sizes, extra formats in the metadata, original before scaling, backups from the image editor.
	 */
	private static function registered( array &$job, array $uploads ): bool {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND ID > %d ORDER BY ID LIMIT %d", (int) $job['cursor'], self::ROWS ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Batched read of the whole library; caching would only waste memory.
		if ( ! $ids ) {
			return false;
		}
		$ids  = array_map( 'intval', $ids );
		$meta = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') AND meta_key IN (%s,%s,%s)', array_merge( $ids, self::ATTACHMENT_KEYS ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- One query per batch; the IN list contains only %d placeholders.
		$byId = array();
		foreach ( $meta as $row ) {
			$byId[ (int) $row->post_id ][ $row->meta_key ] = $row->meta_value;
		}
		$rows = array();
		foreach ( $byId as $id => $values ) {
			$file = isset( $values['_wp_attached_file'] ) ? self::relative( (string) $values['_wp_attached_file'], $uploads['dir'] ) : '';
			$data = isset( $values['_wp_attachment_metadata'] ) ? maybe_unserialize( $values['_wp_attachment_metadata'] ) : array();
			$data = is_array( $data ) ? $data : array();
			if ( '' === $file && ! empty( $data['file'] ) && is_string( $data['file'] ) ) {
				$file = self::relative( $data['file'], $uploads['dir'] );
			}
			if ( '' === $file ) {
				continue;
			}
			$dir   = str_contains( $file, '/' ) ? dirname( $file ) . '/' : '';
			$names = self::metadata_names( $data );
			$backs = isset( $values['_wp_attachment_backup_sizes'] ) ? maybe_unserialize( $values['_wp_attachment_backup_sizes'] ) : array();
			foreach ( is_array( $backs ) ? $backs : array() as $backup ) {
				if ( is_array( $backup ) && ! empty( $backup['file'] ) && is_string( $backup['file'] ) ) {
					$names[] = $backup['file'];
				}
			}
			$rows[ $file ] = array( $id, 1, 0 );
			foreach ( $names as $name ) {
				$path = Matcher::normalize( $dir . basename( wp_normalize_path( $name ) ) );
				if ( '' !== $path ) {
					$rows[ $path ] = array( $id, 1, 0 );
				}
			}
		}
		self::upsert( $rows );
		$job['cursor']                  = end( $ids );
		$job['stats']['attachments']   += count( $ids );
		$job['stats']['registered']    += count( $rows );
		return count( $ids ) === self::ROWS;
	}

	/**
	 * File names inside attachment metadata: sizes, "sources" (other formats saved by WordPress or Performance Lab) and original_image.
	 *
	 * @param array<string, mixed> $data Attachment metadata.
	 * @return string[]
	 */
	public static function metadata_names( array $data ): array {
		$names = array();
		$add   = static function ( $sources ) use ( &$names ): void {
			foreach ( is_array( $sources ) ? $sources : array() as $source ) {
				if ( is_array( $source ) && ! empty( $source['file'] ) && is_string( $source['file'] ) ) {
					$names[] = $source['file'];
				}
			}
		};
		foreach ( array( 'original_image', 'file' ) as $key ) {
			if ( ! empty( $data[ $key ] ) && is_string( $data[ $key ] ) ) {
				$names[] = $data[ $key ];
			}
		}
		$add( $data['sources'] ?? array() );
		foreach ( is_array( $data['sizes'] ?? null ) ? $data['sizes'] : array() as $size ) {
			if ( is_array( $size ) ) {
				if ( ! empty( $size['file'] ) && is_string( $size['file'] ) ) {
					$names[] = $size['file'];
				}
				$add( $size['sources'] ?? array() );
			}
		}
		return $names;
	}

	/**
	 * Phases 2 to 6: stored text that can point to an upload. Only rows that mention the uploads folder or an image extension are read.
	 */
	private static function text_rows( array &$job, array $uploads, string $source ): bool {
		global $wpdb;
		$segment = basename( '' !== $uploads['marker'] ? $uploads['marker'] : 'uploads' );
		$likes   = array( '%' . $wpdb->esc_like( $segment ) . '%' );
		foreach ( array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg' ) as $extension ) {
			$likes[] = '%' . $wpdb->esc_like( '.' . $extension ) . '%';
		}
		$map = array(
			'posts'    => array( $wpdb->posts, 'ID', "CONCAT_WS(' ', post_content, post_excerpt)", '', array() ),
			'postmeta' => array( $wpdb->postmeta, 'meta_id', 'meta_value', ' AND meta_key NOT IN (%s,%s,%s)', self::ATTACHMENT_KEYS ),
			'termmeta' => array( $wpdb->termmeta, 'meta_id', 'meta_value', '', array() ),
			'usermeta' => array( $wpdb->usermeta, 'umeta_id', 'meta_value', '', array() ),
			'options'  => array( $wpdb->options, 'option_id', 'option_value', ' AND option_name NOT LIKE %s AND option_name NOT LIKE %s AND option_name NOT LIKE %s', array( $wpdb->esc_like( '_transient_' ) . '%', $wpdb->esc_like( '_site_transient_' ) . '%', $wpdb->esc_like( 'nwzmc_' ) . '%' ) ),
		);
		[ $table, $key, $column, $extra, $extraArgs ] = $map[ $source ];
		$where = implode( ' OR ', array_fill( 0, count( $likes ), "{$column} LIKE %s" ) );
		$sql   = "SELECT {$key} AS row_id, {$column} AS body FROM %i WHERE {$key} > %d{$extra} AND ({$where}) ORDER BY {$key} LIMIT %d";
		$rows  = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( array( $table, (int) $job['cursor'] ), $extraArgs, $likes, array( self::TEXT_ROWS ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Column and key names come from the fixed map above; every value is a placeholder.
		if ( ! $rows ) {
			return false;
		}
		$found = array();
		foreach ( $rows as $row ) {
			foreach ( Matcher::extract( (string) $row->body, $uploads['marker'] ) as $path ) {
				$found[ $path ] = array( 0, 0, 1 );
			}
		}
		self::upsert( $found );
		$job['cursor']               = (int) end( $rows )->row_id;
		$job['stats']['rows']       += count( $rows );
		$job['stats']['references'] += count( $found );
		return count( $rows ) === self::TEXT_ROWS;
	}

	/**
	 * Folders that hold media: the uploads root (its files only) and the year/month folders.
	 *
	 * @param string $base Absolute uploads folder.
	 * @return string[] Relative folders, "" for the root.
	 */
	public static function media_dirs( string $base ): array {
		$dirs = array( '' );
		foreach ( self::list_dir( $base ) as $year ) {
			if ( preg_match( '/^(19|20)\d{2}$/', $year ) && is_dir( $base . '/' . $year ) && ! is_link( $base . '/' . $year ) ) {
				foreach ( self::list_dir( $base . '/' . $year ) as $month ) {
					if ( preg_match( '/^[01]\d$/', $month ) && is_dir( "$base/$year/$month" ) && ! is_link( "$base/$year/$month" ) ) {
						$dirs[] = "$year/$month";
					}
				}
			}
		}
		return $dirs;
	}

	/**
	 * Sorted entries of a folder, without dot entries.
	 *
	 * @param string $dir Absolute folder.
	 * @return string[]
	 */
	private static function list_dir( string $dir ): array {
		$entries = is_readable( $dir ) ? scandir( $dir, SCANDIR_SORT_ASCENDING ) : false;
		return false === $entries ? array() : array_values( array_diff( $entries, array( '.', '..' ) ) );
	}

	/**
	 * Phase 7: files on disk compared with the references, in batches; orphans are classified and saved.
	 */
	private static function files( array &$job, array $uploads, float $deadline ): bool {
		if ( 0 === $job['cursor'] || ! is_array( $job['cursor'] ) ) {
			$job['dirs']   = self::media_dirs( $uploads['dir'] );
			$job['cursor'] = array( 0, 0 );
		}
		[ $index, $offset ] = $job['cursor'];
		while ( isset( $job['dirs'][ $index ] ) && microtime( true ) < $deadline ) {
			$rel     = $job['dirs'][ $index ];
			$abs     = '' === $rel ? $uploads['dir'] : $uploads['dir'] . '/' . $rel;
			$entries = self::list_dir( $abs );
			$batch   = array();
			while ( isset( $entries[ $offset ] ) && count( $batch ) < self::FILES ) {
				$name = $entries[ $offset++ ];
				$file = $abs . '/' . $name;
				if ( ! Matcher::ignored( $name ) && is_file( $file ) && ! is_link( $file ) ) {
					$batch[ ( '' === $rel ? '' : $rel . '/' ) . $name ] = $file;
				}
			}
			self::evaluate( $job, $batch );
			if ( ! isset( $entries[ $offset ] ) ) {
				++$index;
				$offset = 0;
			}
		}
		$job['cursor'] = array( $index, $offset );
		return isset( $job['dirs'][ $index ] );
	}

	/**
	 * Compares one batch of files with the references.
	 *
	 * @param array<string, string> $batch Relative path => absolute path.
	 */
	private static function evaluate( array &$job, array $batch ): void {
		global $wpdb;
		if ( ! $batch ) {
			return;
		}
		$refs   = Core::table( 'refs' );
		$hashes = array_map( 'md5', array_keys( $batch ) );
		$known  = array();
		foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT path_hash, registered FROM %i WHERE path_hash IN (' . implode( ',', array_fill( 0, count( $hashes ), '%s' ) ) . ')', array_merge( array( $refs ), $hashes ) ) ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table; the IN list contains only %s placeholders.
			$known[ $row->path_hash ] = (int) $row->registered;
		}
		$orphans = array();
		$lookup  = array();
		foreach ( $batch as $path => $file ) {
			$hash = md5( $path );
			++$job['stats']['files'];
			if ( isset( $known[ $hash ] ) ) {
				++$job['stats'][ $known[ $hash ] ? 'kept_registered' : 'kept_content' ];
				continue;
			}
			$candidates       = Matcher::candidates( $path );
			$orphans[ $path ] = $candidates;
			foreach ( array_merge( $candidates['paths'], $candidates['stems'] ) as $candidate ) {
				$lookup[ md5( $candidate ) ] = true;
			}
		}
		$parents = array();
		if ( $lookup ) {
			$keys = array_keys( $lookup );
			$in   = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
			foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT path_hash, stem_hash, path FROM %i WHERE registered = 1 AND (path_hash IN ($in) OR stem_hash IN ($in)) ORDER BY path", array_merge( array( $refs ), $keys, $keys ) ) ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table; the IN lists contain only %s placeholders.
				$parents['p' . $row->path_hash] = $row->path;
				$parents[ 's' . $row->stem_hash ] ??= $row->path;
			}
		}
		$rows = array();
		foreach ( $orphans as $path => $candidates ) {
			$parent = null;
			foreach ( $candidates['paths'] as $candidate ) {
				$parent ??= $parents[ 'p' . md5( $candidate ) ] ?? null;
			}
			foreach ( $candidates['stems'] as $candidate ) {
				$parent ??= $parents[ 's' . md5( $candidate ) ] ?? null;
			}
			$bytes  = (int) filesize( $batch[ $path ] );
			$rows[] = array( md5( $path ), $path, $bytes, (int) filemtime( $batch[ $path ] ), Matcher::classify( $path, $parent ), (string) $parent );
			++$job['stats']['orphans'];
			$job['stats']['bytes'] += $bytes;
		}
		foreach ( array_chunk( $rows, 200 ) as $chunk ) {
			$args = array( Core::table( 'files' ) );
			foreach ( $chunk as $row ) {
				array_push( $args, ...$row );
			}
			$sql = 'INSERT IGNORE INTO %i (path_hash,path,bytes,mtime,class,parent) VALUES ' . implode( ',', array_fill( 0, count( $chunk ), '(%s,%s,%d,%d,%s,%s)' ) );
			$wpdb->query( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Plugin table; $sql holds only placeholders.
		}
	}

	/**
	 * Known plugin folders in uploads, to explain what they are. Never scanned for deletion.
	 *
	 * @return array<string, array{0: string, 1: string[]}> Folder => [plugin name, plugin files].
	 */
	public static function known_folders(): array {
		return array(
			'elementor'          => array( 'Elementor', array( 'elementor/elementor.php' ) ),
			'wpforms'            => array( 'WPForms', array( 'wpforms-lite/wpforms.php', 'wpforms/wpforms.php' ) ),
			'woocommerce_uploads' => array( 'WooCommerce', array( 'woocommerce/woocommerce.php' ) ),
			'wc-logs'            => array( 'WooCommerce', array( 'woocommerce/woocommerce.php' ) ),
			'gravity_forms'      => array( 'Gravity Forms', array( 'gravityforms/gravityforms.php' ) ),
			'ShortpixelBackups'  => array( 'ShortPixel', array( 'shortpixel-image-optimiser/wp-shortpixel.php' ) ),
			'backup'             => array( 'Imagify', array( 'imagify/imagify.php' ) ),
			'ewww'               => array( 'EWWW Image Optimizer', array( 'ewww-image-optimizer/ewww-image-optimizer.php' ) ),
			'smush'              => array( 'Smush', array( 'wp-smushit/wp-smush.php' ) ),
			'smush-webp'         => array( 'Smush', array( 'wp-smushit/wp-smush.php' ) ),
			'litespeed'          => array( 'LiteSpeed Cache', array( 'litespeed-cache/litespeed-cache.php' ) ),
			'wpo'                => array( 'WP-Optimize', array( 'wp-optimize/wp-optimize.php' ) ),
			'nwz-better-img'     => array( 'NIBWOZ Better Img', array( 'nibwoz-better-img/nibwoz-better-img.php' ) ),
			'bb-plugin'          => array( 'Beaver Builder', array( 'beaver-builder-lite-version/fl-builder.php', 'bb-plugin/fl-builder.php' ) ),
			'et-cache'           => array( 'Divi', array() ),
			'astra'              => array( 'Astra', array() ),
			'oxygen'             => array( 'Oxygen', array( 'oxygen/functions.php' ) ),
			'brizy'              => array( 'Brizy', array( 'brizy/brizy.php' ) ),
			'revslider'          => array( 'Slider Revolution', array( 'revslider/revslider.php' ) ),
			'rank-math'          => array( 'Rank Math SEO', array( 'seo-by-rank-math/rank-math.php' ) ),
			'redux'              => array( 'Redux Framework', array() ),
			'wordpress-popular-posts' => array( 'WP Popular Posts', array( 'wordpress-popular-posts/wordpress-popular-posts.php' ) ),
			'wpcf7_uploads'      => array( 'Contact Form 7', array( 'contact-form-7/wp-contact-form-7.php' ) ),
		);
	}

	/**
	 * Phase 8: size of the other folders in uploads, capped per folder so a huge folder never blocks the scan.
	 */
	private static function folders( array &$job, array $uploads, float $deadline ): bool {
		if ( 0 === $job['cursor'] ) {
			$skip            = Core::quarantine_folder();
			$job['folders']  = array();
			foreach ( self::list_dir( $uploads['dir'] ) as $name ) {
				$path = $uploads['dir'] . '/' . $name;
				if ( $name !== $skip && ! preg_match( '/^(19|20)\d{2}$/', $name ) && is_dir( $path ) && ! is_link( $path ) ) {
					$job['folders'][] = array(
						'name'   => $name,
						'bytes'  => 0,
						'files'  => 0,
						'capped' => false,
						'done'   => false,
					);
				}
			}
			$job['cursor'] = 1;
		}
		foreach ( $job['folders'] as &$folder ) {
			if ( $folder['done'] ) {
				continue;
			}
			if ( microtime( true ) >= $deadline ) {
				return true;
			}
			$stop = min( $deadline, microtime( true ) + 2.0 );
			try {
				$items = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $uploads['dir'] . '/' . $folder['name'], \FilesystemIterator::SKIP_DOTS ) );
				foreach ( $items as $item ) {
					if ( $item->isFile() && ! $item->isLink() ) {
						$folder['bytes'] += (int) $item->getSize();
						++$folder['files'];
					}
					if ( microtime( true ) > $stop ) {
						$folder['capped'] = true;
						break;
					}
				}
			} catch ( \UnexpectedValueException $e ) {
				$folder['capped'] = true;
			}
			$folder['done'] = true;
		}
		unset( $folder );
		return false;
	}
}
