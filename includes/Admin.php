<?php
/**
 * Admin screens (NIBWOZ UI), AJAX steps and admin actions.
 *
 * @package NIBWOZ\MediaCleanup
 */

namespace NIBWOZ\MediaCleanup;

use NIBWOZ\UI\V1_4_0\Ui;

defined( 'ABSPATH' ) || exit;

/**
 * Tools > NWZ Media Cleanup.
 */
final class Admin {

	private const VIEWS = array( 'home', 'scan', 'results', 'quarantine', 'thumbs', 'diagnostics', 'about' );

	private const PER_PAGE = 50;

	public static function boot(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
		add_action( 'wp_ajax_nwzmc_scan', array( self::class, 'ajax_scan' ) );
		add_action( 'wp_ajax_nwzmc_move', array( self::class, 'ajax_move' ) );
		add_action( 'wp_ajax_nwzmc_release', array( self::class, 'ajax_release' ) );
		add_action( 'admin_post_nwzmc_export', array( self::class, 'export' ) );
		add_action( 'admin_post_nwzmc_uninstall', array( self::class, 'save_uninstall' ) );
		add_action( 'wp_ajax_nwzmc_thumbs', array( self::class, 'ajax_thumbs' ) );
		add_action( 'admin_post_nwzmc_sizes', array( self::class, 'save_sizes' ) );
		add_filter( 'removable_query_args', static fn( array $args ): array => array_merge( $args, array( 'nwzmc_notice', 'nwzmc_count', 'nwzmc_bytes' ) ) );
		add_filter(
			'plugin_action_links_' . plugin_basename( FILE ),
			static fn( array $links ): array => array( 'settings' => '<a href="' . esc_url( self::url( 'home' ) ) . '">' . esc_html__( 'Settings', 'nibwoz-media-cleanup' ) . '</a>' ) + $links
		);
	}

	public static function menu(): void {
		add_management_page( 'NIBWOZ Media Cleanup', 'NWZ Media Cleanup', 'manage_options', 'nwzmc', array( self::class, 'render' ) );
	}

	private static function require_kit(): void {
		require_once dirname( FILE ) . '/assets/nibwoz-ui/Ui.php';
	}

	public static function assets( string $hook ): void {
		if ( 'tools_page_nwzmc' !== $hook ) {
			return;
		}
		self::require_kit();
		$ui = Ui::enqueue( 'nwzmc', plugins_url( 'assets/nibwoz-ui/', FILE ) );
		wp_enqueue_style( 'nwzmc-admin', plugins_url( 'assets/admin.css', FILE ), array( $ui ), VERSION );
		wp_enqueue_script( 'nwzmc-admin', plugins_url( 'assets/admin.js', FILE ), array( $ui ), VERSION, array( 'in_footer' => true, 'strategy' => 'defer' ) );
		wp_localize_script(
			'nwzmc-admin',
			'nwzmcAdmin',
			array(
				'ajax'  => admin_url( 'admin-ajax.php' ),
				'nonce' => wp_create_nonce( 'nwzmc_ajax' ),
				'urls'  => array(
					'results'    => self::url( 'results' ),
					'quarantine' => self::url( 'quarantine' ),
					'thumbs'     => self::url( 'thumbs' ),
				),
				'i18n'  => array(
					'phases'        => self::phase_labels(),
					'scanDone'      => __( 'Scan finished.', 'nibwoz-media-cleanup' ),
					'scanStopped'   => __( 'Scan stopped.', 'nibwoz-media-cleanup' ),
					/* translators: 1: files checked, 2: orphan files found. */
					'scanProgress'  => __( '%1$s files checked, %2$s orphan files found.', 'nibwoz-media-cleanup' ),
					/* translators: %s: number of database rows read. */
					'rowsProgress'  => __( '%s database rows read.', 'nibwoz-media-cleanup' ),
					/* translators: 1: files moved, 2: total size, such as 12 MB. */
					'moveProgress'  => __( '%1$s files moved (%2$s).', 'nibwoz-media-cleanup' ),
					/* translators: 1: images processed, 2: total images. */
					'thumbsProgress' => __( '%1$s of %2$s images processed.', 'nibwoz-media-cleanup' ),
					'thumbsStopped' => __( 'Stopped. Continue to finish.', 'nibwoz-media-cleanup' ),
					/* translators: %s: number of files. */
					'releaseProgress' => __( '%s files processed.', 'nibwoz-media-cleanup' ),
					'busy'          => __( 'Another step is running. Retrying…', 'nibwoz-media-cleanup' ),
					'failed'        => __( 'The request failed. Check your connection and try again; nothing was lost.', 'nibwoz-media-cleanup' ),
					'nothing'       => __( 'Select at least one file.', 'nibwoz-media-cleanup' ),
					'confirmCheck'  => __( 'Confirm that you checked the site before deleting.', 'nibwoz-media-cleanup' ),
				),
			)
		);
	}

	/**
	 * Labels of the scan phases.
	 *
	 * @return array<string, string>
	 */
	private static function phase_labels(): array {
		return array(
			'registered' => __( 'Reading the Media Library', 'nibwoz-media-cleanup' ),
			'posts'      => __( 'Reading posts and pages', 'nibwoz-media-cleanup' ),
			'postmeta'   => __( 'Reading post data (Elementor, custom fields)', 'nibwoz-media-cleanup' ),
			'termmeta'   => __( 'Reading term data', 'nibwoz-media-cleanup' ),
			'usermeta'   => __( 'Reading user data', 'nibwoz-media-cleanup' ),
			'options'    => __( 'Reading site options and widgets', 'nibwoz-media-cleanup' ),
			'files'      => __( 'Checking files in the uploads folder', 'nibwoz-media-cleanup' ),
			'folders'    => __( 'Measuring other folders', 'nibwoz-media-cleanup' ),
		);
	}

	/**
	 * Labels of the file classes.
	 *
	 * @return array<string, string>
	 */
	private static function class_labels(): array {
		return array(
			'converted' => __( 'Converted copy', 'nibwoz-media-cleanup' ),
			'old_size'  => __( 'Old size', 'nibwoz-media-cleanup' ),
			'unrelated' => __( 'Unrelated file', 'nibwoz-media-cleanup' ),
		);
	}

	/**
	 * URL of a plugin screen.
	 *
	 * @param string               $view  Screen.
	 * @param array<string, mixed> $extra Extra query arguments.
	 */
	private static function url( string $view, array $extra = array() ): string {
		return add_query_arg( array_merge( array( 'page' => 'nwzmc', 'view' => $view ), $extra ), admin_url( 'tools.php' ) );
	}

	private static function view(): string {
		$view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : 'home'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation between the plugin's own screens.
		return in_array( $view, self::VIEWS, true ) ? $view : 'home';
	}

	private static function date( int $timestamp ): string {
		return $timestamp > 0 ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp ) : '—';
	}

	private static function icon( string $name ): string {
		return '<span class="dashicons dashicons-' . esc_attr( $name ) . '" aria-hidden="true"></span>';
	}

	/**
	 * Counts and sizes of the orphan files still in place, per class.
	 *
	 * @return array<string, array{files: int, bytes: int}>
	 */
	private static function totals(): array {
		global $wpdb;
		$totals = array_fill_keys( array_merge( Quarantine::CLASSES, array( 'all' ) ), array( 'files' => 0, 'bytes' => 0 ) );
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT class, COUNT(*) AS files, SUM(bytes) AS bytes FROM %i WHERE status = 'found' GROUP BY class", Core::table( 'files' ) ) ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin table summary.
			if ( isset( $totals[ $row->class ] ) ) {
				$totals[ $row->class ]  = array( 'files' => (int) $row->files, 'bytes' => (int) $row->bytes );
				$totals['all']['files'] += (int) $row->files;
				$totals['all']['bytes'] += (int) $row->bytes;
			}
		}
		return $totals;
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		self::require_kit();
		$view     = self::view();
		$sections = array(
			'home'        => array( __( 'Home', 'nibwoz-media-cleanup' ), 'dashicons-admin-home' ),
			'scan'        => array( __( 'Scan', 'nibwoz-media-cleanup' ), 'dashicons-update' ),
			'results'     => array( __( 'Results', 'nibwoz-media-cleanup' ), 'dashicons-images-alt2' ),
			'quarantine'  => array( __( 'Quarantine', 'nibwoz-media-cleanup' ), 'dashicons-vault' ),
			'thumbs'      => array( __( 'Thumbnails', 'nibwoz-media-cleanup' ), 'dashicons-format-gallery' ),
			'diagnostics' => array( __( 'Diagnostics', 'nibwoz-media-cleanup' ), 'dashicons-search' ),
			'about'       => array( __( 'About', 'nibwoz-media-cleanup' ), 'dashicons-info-outline' ),
		);
		$items    = array();
		foreach ( $sections as $id => $section ) {
			$items[] = array( $section[0], self::url( $id ), $section[1], $view === $id );
		}
		Ui::shell_open(
			array(
				'title'        => 'NIBWOZ Media Cleanup',
				'product'      => 'Media Cleanup',
				/* translators: %s: plugin version number. */
				'version'      => sprintf( __( 'Version %s', 'nibwoz-media-cleanup' ), VERSION ),
				'wordmark_url' => plugins_url( 'assets/nibwoz-ui/nibwoz-wordmark.svg', FILE ),
				'nav_label'    => __( 'Media Cleanup sections', 'nibwoz-media-cleanup' ),
				'items'        => $items,
				'class'        => 'nwzmc',
				'leave'        => __( 'There are unsaved changes in the image sizes.', 'nibwoz-media-cleanup' ),
				'save'         => 'thumbs' === $view ? array(
					'form'  => 'nwzmc-sizes',
					'label' => __( 'Save changes', 'nibwoz-media-cleanup' ),
					'dirty' => __( 'Unsaved changes', 'nibwoz-media-cleanup' ),
				) : null,
			)
		);
		self::notice();
		match ( $view ) {
			'scan'        => self::screen_scan(),
			'results'     => self::screen_results(),
			'quarantine'  => self::screen_quarantine(),
			'thumbs'      => self::screen_thumbs(),
			'diagnostics' => self::screen_diagnostics(),
			'about'       => self::screen_about(),
			default       => self::screen_home(),
		};
		Ui::shell_close();
	}

	/**
	 * Result of the last action, shown after a redirect.
	 */
	private static function notice(): void {
		if ( empty( $_GET['nwzmc_notice'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only message after a verified action.
			return;
		}
		$key   = sanitize_key( wp_unslash( $_GET['nwzmc_notice'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only message after a verified action.
		$count = isset( $_GET['nwzmc_count'] ) ? number_format_i18n( absint( $_GET['nwzmc_count'] ) ) : '0'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only message after a verified action.
		$bytes = isset( $_GET['nwzmc_bytes'] ) ? size_format( absint( $_GET['nwzmc_bytes'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only message after a verified action.
		$bytes = $bytes ? $bytes : '0 B';
		$messages = array(
			'saved'    => __( 'Preference saved.', 'nibwoz-media-cleanup' ),
			'sizes'    => __( 'Image sizes saved. They apply to new uploads and to the next recreation.', 'nibwoz-media-cleanup' ),
			'thumbs'   => __( 'Thumbnails job finished. See the results below.', 'nibwoz-media-cleanup' ),
			'scanned'  => __( 'Scan finished.', 'nibwoz-media-cleanup' ),
			/* translators: 1: number of files, 2: total size. */
			'moved'    => sprintf( __( '%1$s files moved to quarantine (%2$s). Check the site, then restore or delete them.', 'nibwoz-media-cleanup' ), $count, $bytes ),
			/* translators: 1: number of files, 2: total size. */
			'restored' => sprintf( __( '%1$s files restored to their original place (%2$s).', 'nibwoz-media-cleanup' ), $count, $bytes ),
			/* translators: 1: number of files, 2: total size. */
			'deleted'  => sprintf( __( '%1$s files deleted permanently (%2$s freed).', 'nibwoz-media-cleanup' ), $count, $bytes ),
		);
		if ( isset( $messages[ $key ] ) ) {
			Ui::toast( $messages[ $key ] );
		}
	}

	/** Page head followed by the status region, so messages sit under the title without shifting the layout. */
	private static function page_head( string $eyebrow, string $title, string $lead ): void {
		Ui::page_head( $eyebrow, $title, $lead );
		echo '<div class="nwz-live-region" data-nwzmc-live role="status" aria-live="polite"></div>';
	}

	private static function blockers_notice(): void {
		$blockers = Diagnostics::blockers();
		if ( $blockers ) {
			Ui::notice( 'warning', $blockers );
		}
	}

	private static function screen_home(): void {
		$job    = Scanner::job();
		$totals = self::totals();
		$held   = Quarantine::held();
		self::page_head(
			__( 'Home', 'nibwoz-media-cleanup' ),
			__( 'Overview', 'nibwoz-media-cleanup' ),
			__( 'Orphan files in the uploads folder: copies left by image converters, old sizes and files the Media Library does not know.', 'nibwoz-media-cleanup' )
		);
		self::blockers_notice();
		if ( 'done' !== $job['state'] ) {
			Ui::notice( 'info', array( 'running' === $job['state'] ? __( 'A scan was started and did not finish. Open the Scan screen to continue it.', 'nibwoz-media-cleanup' ) : __( 'No scan has been run yet. Start one on the Scan screen; nothing is changed by a scan.', 'nibwoz-media-cleanup' ) ) );
		} elseif ( ! Quarantine::scan_is_current() ) {
			Ui::notice( 'warning', array( __( 'Files were uploaded or content was saved after the last scan. Run a new scan before moving files.', 'nibwoz-media-cleanup' ) ) );
		}
		echo '<div class="nwz-stat-grid">';
		/* translators: %s: number of files. */
		$files = static fn( int $n ): string => sprintf( _n( '%s file', '%s files', $n, 'nibwoz-media-cleanup' ), number_format_i18n( $n ) );
		Ui::stat( __( 'Orphan files', 'nibwoz-media-cleanup' ), size_format( $totals['all']['bytes'] ) ?: '0 B', $files( $totals['all']['files'] ), 'blue' );
		Ui::stat( __( 'Converted copies', 'nibwoz-media-cleanup' ), size_format( $totals['converted']['bytes'] ) ?: '0 B', $files( $totals['converted']['files'] ), 'green' );
		Ui::stat( __( 'Old sizes', 'nibwoz-media-cleanup' ), size_format( $totals['old_size']['bytes'] ) ?: '0 B', $files( $totals['old_size']['files'] ), 'dark' );
		Ui::stat( __( 'In quarantine', 'nibwoz-media-cleanup' ), size_format( $held['bytes'] ) ?: '0 B', $files( $held['files'] ), 'orange' );
		echo '</div><div class="nwz-grid-2">';
		echo '<section class="nwz-card"><h3>' . esc_html__( 'Last scan', 'nibwoz-media-cleanup' ) . '</h3>';
		$stats = $job['stats'];
		Ui::dl(
			array(
				array( __( 'Finished', 'nibwoz-media-cleanup' ), esc_html( self::date( (int) $job['finished'] ) ) ),
				array( __( 'Media Library items', 'nibwoz-media-cleanup' ), esc_html( number_format_i18n( (int) $stats['attachments'] ) ) ),
				array( __( 'Files checked', 'nibwoz-media-cleanup' ), esc_html( number_format_i18n( (int) $stats['files'] ) ) ),
				array( __( 'Kept: registered in the library', 'nibwoz-media-cleanup' ), esc_html( number_format_i18n( (int) $stats['kept_registered'] ) ) ),
				array( __( 'Kept: used in content but not registered', 'nibwoz-media-cleanup' ), esc_html( number_format_i18n( (int) $stats['kept_content'] ) ) ),
				array( __( 'Unrelated files', 'nibwoz-media-cleanup' ), esc_html( number_format_i18n( $totals['unrelated']['files'] ) . ' · ' . ( size_format( $totals['unrelated']['bytes'] ) ?: '0 B' ) ) ),
			)
		);
		echo '<div class="nwz-actions"><a class="button button-primary" href="' . esc_url( self::url( 'scan' ) ) . '">' . self::icon( 'update' ) . esc_html__( 'Go to Scan', 'nibwoz-media-cleanup' ) . '</a><a class="button" href="' . esc_url( self::url( 'results' ) ) . '">' . self::icon( 'images-alt2' ) . esc_html__( 'See results', 'nibwoz-media-cleanup' ) . '</a></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() returns escaped markup.
		echo '</section><section class="nwz-card"><h3>' . esc_html__( 'How it works', 'nibwoz-media-cleanup' ) . '</h3><ol class="nwz-steps">';
		$steps = array(
			__( 'Back up the site (files and database) before any cleanup.', 'nibwoz-media-cleanup' ),
			__( 'Scan: reads the Media Library, the content (Elementor included) and the files. Nothing is changed.', 'nibwoz-media-cleanup' ),
			__( 'Review the results and move files to quarantine. They leave the public folders but stay on the server.', 'nibwoz-media-cleanup' ),
			__( 'Check the site. Restore a batch if anything is missing, or delete it permanently to free the space.', 'nibwoz-media-cleanup' ),
		);
		foreach ( $steps as $index => $step ) {
			$ok = 'done' === $job['state'] && 1 === $index; // Only the scan step is known; the backup is the user's.
			echo '<li class="' . ( $ok ? 'is-ok' : 'is-pending' ) . '">' . self::icon( $ok ? 'yes-alt' : 'marker' ) . '<span>' . esc_html( $step ) . '</span></li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() returns escaped markup.
		}
		echo '</ol></section></div>';
	}

	private static function screen_scan(): void {
		$job     = Scanner::job();
		$running = 'running' === $job['state'];
		self::page_head(
			__( 'Scan', 'nibwoz-media-cleanup' ),
			__( 'Find orphan files', 'nibwoz-media-cleanup' ),
			__( 'Runs in short steps while this screen is open. If the page closes, continue later from where it stopped.', 'nibwoz-media-cleanup' )
		);
		self::blockers_notice();
		echo '<section class="nwz-card"><h3>' . esc_html__( 'Progress', 'nibwoz-media-cleanup' ) . '</h3>';
		$labels = self::phase_labels();
		echo '<ol class="nwz-steps" data-nwzmc-phases>';
		$current = array_search( $job['phase'], Scanner::PHASES, true );
		foreach ( Scanner::PHASES as $index => $phase ) {
			$ok = 'done' === $job['state'] || ( $running && false !== $current && $index < $current );
			echo '<li data-phase="' . esc_attr( $phase ) . '" class="' . ( $ok ? 'is-ok' : 'is-pending' ) . '">' . self::icon( $ok ? 'yes-alt' : 'marker' ) . '<span>' . esc_html( $labels[ $phase ] ) . '</span></li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() returns escaped markup.
		}
		echo '</ol>';
		$status = $running ? __( 'Paused. Continue to finish the scan.', 'nibwoz-media-cleanup' ) : ( 'done' === $job['state'] ? __( 'Scan finished.', 'nibwoz-media-cleanup' ) : __( 'Ready.', 'nibwoz-media-cleanup' ) );
		/* translators: 1: files checked, 2: orphan files found. */
		$counts = sprintf( __( '%1$s files checked, %2$s orphan files found.', 'nibwoz-media-cleanup' ), number_format_i18n( (int) $job['stats']['files'] ), number_format_i18n( (int) $job['stats']['orphans'] ) );
		echo '<div class="nwz-meter"><div class="nwz-meter-label"><strong data-nwzmc-status>' . esc_html( $status ) . '</strong><span data-nwzmc-counts>' . esc_html( $counts ) . '</span></div>';
		$percent = 'done' === $job['state'] ? 100 : ( false === $current ? 0 : (int) round( 100 * $current / count( Scanner::PHASES ) ) );
		echo '<div class="nwz-track" role="progressbar" aria-label="' . esc_attr__( 'Scan progress', 'nibwoz-media-cleanup' ) . '" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' . esc_attr( (string) $percent ) . '" data-nwzmc-track><span class="nwzmc-fill-' . esc_attr( (string) ( 5 * (int) round( $percent / 5 ) ) ) . '"></span></div></div>';
		echo '<div class="nwz-actions">';
		echo '<button type="button" class="button button-primary" data-nwzmc-scan="' . esc_attr( $running ? 'step' : 'start' ) . '">' . self::icon( $running ? 'controls-play' : 'search' ) . esc_html( $running ? __( 'Continue scan', 'nibwoz-media-cleanup' ) : ( 'done' === $job['state'] ? __( 'Scan again', 'nibwoz-media-cleanup' ) : __( 'Start scan', 'nibwoz-media-cleanup' ) ) ) . '</button>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() returns escaped markup.
		echo '<button type="button" class="button" data-nwzmc-scan="stop"' . ( $running ? '' : ' hidden' ) . '>' . self::icon( 'controls-pause' ) . esc_html__( 'Stop', 'nibwoz-media-cleanup' ) . '</button>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() returns escaped markup.
		echo '</div><p><small class="nwzmc-note">' . esc_html__( 'Stopping discards the partial result: an incomplete scan cannot tell orphan files apart. Quarantined files are never affected by a scan.', 'nibwoz-media-cleanup' ) . '</small></p></section>';
		echo '<section class="nwz-card"><h3>' . esc_html__( 'What is kept', 'nibwoz-media-cleanup' ) . '</h3><ul class="nwz-list">';
		$rules = array(
			__( 'Every file of every Media Library item: original, sizes, the original before scaling, extra formats saved in the metadata and backups from the image editor.', 'nibwoz-media-cleanup' ),
			__( 'Every file whose address appears in posts, Elementor data, custom fields, term and user data, widgets and options.', 'nibwoz-media-cleanup' ),
			__( 'Only the uploads root and the year/month folders are checked. Other folders (elementor, plugin backups) are listed with their size and never touched.', 'nibwoz-media-cleanup' ),
		);
		foreach ( $rules as $rule ) {
			echo '<li>' . esc_html( $rule ) . '</li>';
		}
		echo '</ul></section>';
	}

	private static function screen_results(): void {
		global $wpdb;
		$job     = Scanner::job();
		$totals  = self::totals();
		$labels  = self::class_labels();
		$class   = isset( $_GET['class'] ) ? sanitize_key( wp_unslash( $_GET['class'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filter.
		$class   = in_array( $class, Quarantine::CLASSES, true ) ? $class : '';
		$page    = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only pagination.
		$current = $totals[ '' === $class ? 'all' : $class ];
		self::page_head(
			__( 'Results', 'nibwoz-media-cleanup' ),
			__( 'Orphan files', 'nibwoz-media-cleanup' ),
			__( 'Files in the uploads folder that no Media Library item and no content refers to. Largest first.', 'nibwoz-media-cleanup' )
		);
		if ( 'done' !== $job['state'] ) {
			Ui::notice( 'info', array( __( 'There are no results yet. Run a scan first.', 'nibwoz-media-cleanup' ) ) );
			echo '<div class="nwz-actions"><a class="button button-primary" href="' . esc_url( self::url( 'scan' ) ) . '">' . self::icon( 'search' ) . esc_html__( 'Go to Scan', 'nibwoz-media-cleanup' ) . '</a></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() returns escaped markup.
			return;
		}
		$blockers = Quarantine::move_blockers( $class ); // '' covers every type, the converted copies included.
		if ( $blockers ) {
			Ui::notice( 'warning', $blockers );
		}
		echo '<nav class="nwzmc-filters" aria-label="' . esc_attr__( 'Filter by type', 'nibwoz-media-cleanup' ) . '">';
		$filters = array(
			''          => __( 'All', 'nibwoz-media-cleanup' ),
			'converted' => __( 'Converted copies', 'nibwoz-media-cleanup' ),
			'old_size'  => __( 'Old sizes', 'nibwoz-media-cleanup' ),
			'unrelated' => __( 'Unrelated files', 'nibwoz-media-cleanup' ),
		);
		foreach ( $filters as $key => $label ) {
			$total = $totals[ '' === $key ? 'all' : $key ];
			echo '<a class="button' . ( $key === $class ? ' button-primary' : '' ) . '" href="' . esc_url( self::url( 'results', '' === $key ? array() : array( 'class' => $key ) ) ) . '"' . ( $key === $class ? ' aria-current="page"' : '' ) . '>' . esc_html( $label . ' · ' . number_format_i18n( $total['files'] ) . ' · ' . ( size_format( $total['bytes'] ) ?: '0 B' ) ) . '</a>';
		}
		echo '</nav>';
		$help = array(
			''          => __( 'Converted copies and old sizes are tied to an image that is still registered. Unrelated files need a closer look: they can be documents uploaded by FTP.', 'nibwoz-media-cleanup' ),
			'converted' => __( 'Other formats of a registered image (photo.webp, photo.jpg.webp, photo-300x200.avif), left by a converter that is no longer installed.', 'nibwoz-media-cleanup' ),
			'old_size'  => __( 'Resized copies in the original format that are no longer listed in the image metadata, usually from a previous theme.', 'nibwoz-media-cleanup' ),
			'unrelated' => __( 'Files that nothing registered explains. Open a few before moving them: they can be documents or images inserted by other means.', 'nibwoz-media-cleanup' ),
		);
		echo '<p class="nwzmc-intro">' . esc_html( $help[ $class ] ) . '</p>';
		$files  = Core::table( 'files' );
		$offset = ( $page - 1 ) * self::PER_PAGE;
		$rows   = '' === $class
			? $wpdb->get_results( $wpdb->prepare( "SELECT id, path, bytes, class, parent FROM %i WHERE status = 'found' ORDER BY bytes DESC, id LIMIT %d OFFSET %d", $files, self::PER_PAGE, $offset ) ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin table, paginated.
			: $wpdb->get_results( $wpdb->prepare( "SELECT id, path, bytes, class, parent FROM %i WHERE status = 'found' AND class = %s ORDER BY bytes DESC, id LIMIT %d OFFSET %d", $files, $class, self::PER_PAGE, $offset ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin table, paginated.
		if ( ! $rows ) {
			Ui::notice( 'success', array( __( 'No orphan files of this type.', 'nibwoz-media-cleanup' ) ) );
		} else {
			$base = trailingslashit( wp_get_upload_dir()['baseurl'] );
			echo '<section class="nwz-card nwzmc-table-card"><div class="nwz-card-head"><h3>' . esc_html__( 'Files', 'nibwoz-media-cleanup' ) . '</h3><div class="nwz-actions">';
			echo '<button type="button" class="button" data-nwzmc-move="selected">' . self::icon( 'vault' ) . esc_html__( 'Move selected to quarantine', 'nibwoz-media-cleanup' ) . '</button>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() returns escaped markup.
			if ( '' !== $class ) {
				/* translators: 1: number of files, 2: total size. */
				$confirm = sprintf( __( 'Move all %1$s files of this type (%2$s) to quarantine?', 'nibwoz-media-cleanup' ), number_format_i18n( $current['files'] ), size_format( $current['bytes'] ) ?: '0 B' );
				$label   = __( 'Move all of this type to quarantine', 'nibwoz-media-cleanup' );
			} else {
				/* translators: 1: number of files, 2: total size. */
				$confirm = sprintf( __( 'Move all %1$s orphan files, on every page and of every type (%2$s), to quarantine?', 'nibwoz-media-cleanup' ), number_format_i18n( $current['files'] ), size_format( $current['bytes'] ) ?: '0 B' );
				$label   = __( 'Move all orphan files to quarantine', 'nibwoz-media-cleanup' );
			}
			echo '<button type="button" class="button button-primary" data-nwzmc-move="class" data-class="' . esc_attr( '' !== $class ? $class : 'all' ) . '" data-nwzmc-confirm="' . esc_attr( $confirm ) . '">' . self::icon( 'vault' ) . esc_html( $label ) . '</button>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() returns escaped markup.
			echo '</div></div><div class="nwzmc-table-wrap"><table class="nwzmc-table"><caption class="screen-reader-text">' . esc_html__( 'Orphan files', 'nibwoz-media-cleanup' ) . '</caption><thead><tr>';
			echo '<td class="nwzmc-check"><input type="checkbox" id="nwzmc-all" data-nwzmc-all aria-label="' . esc_attr__( 'Select all on this page', 'nibwoz-media-cleanup' ) . '"></td>';
			echo '<th scope="col">' . esc_html__( 'File', 'nibwoz-media-cleanup' ) . '</th><th scope="col">' . esc_html__( 'Type', 'nibwoz-media-cleanup' ) . '</th><th scope="col">' . esc_html__( 'Size', 'nibwoz-media-cleanup' ) . '</th><th scope="col">' . esc_html__( 'Tied to', 'nibwoz-media-cleanup' ) . '</th></tr></thead><tbody>';
			foreach ( $rows as $row ) {
				$id = 'nwzmc-file-' . (int) $row->id;
				echo '<tr><td class="nwzmc-check"><input type="checkbox" id="' . esc_attr( $id ) . '" value="' . esc_attr( (string) $row->id ) . '" data-nwzmc-item aria-label="' . esc_attr( (string) $row->path ) . '"></td>';
				echo '<td><a href="' . esc_url( $base . implode( '/', array_map( 'rawurlencode', explode( '/', (string) $row->path ) ) ) ) . '" target="_blank" rel="noopener noreferrer"><code>' . esc_html( (string) $row->path ) . '</code></a></td>';
				echo '<td>' . esc_html( $labels[ $row->class ] ?? (string) $row->class ) . '</td><td class="nwzmc-num">' . esc_html( size_format( (int) $row->bytes ) ?: '0 B' ) . '</td>';
				echo '<td>' . ( '' !== (string) $row->parent ? '<code>' . esc_html( basename( (string) $row->parent ) ) . '</code>' : '—' ) . '</td></tr>';
			}
			echo '</tbody></table></div>';
			$pages = (int) ceil( $current['files'] / self::PER_PAGE );
			if ( $pages > 1 ) {
				echo '<nav class="nwzmc-pages" aria-label="' . esc_attr__( 'Pages', 'nibwoz-media-cleanup' ) . '">';
				$link = static fn( int $p ): string => self::url( 'results', array_filter( array( 'class' => $class, 'paged' => $p ) ) );
				if ( $page > 1 ) {
					echo '<a class="button" href="' . esc_url( $link( $page - 1 ) ) . '">' . self::icon( 'arrow-left-alt2' ) . esc_html__( 'Previous', 'nibwoz-media-cleanup' ) . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() returns escaped markup.
				}
				/* translators: 1: current page, 2: total pages. */
				echo '<span>' . esc_html( sprintf( __( 'Page %1$s of %2$s', 'nibwoz-media-cleanup' ), number_format_i18n( $page ), number_format_i18n( $pages ) ) ) . '</span>';
				if ( $page < $pages ) {
					echo '<a class="button" href="' . esc_url( $link( $page + 1 ) ) . '">' . esc_html__( 'Next', 'nibwoz-media-cleanup' ) . self::icon( 'arrow-right-alt2' ) . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() returns escaped markup.
				}
				echo '</nav>';
			}
			echo '<div class="nwz-actions"><a class="button" href="' . esc_url( wp_nonce_url( add_query_arg( array( 'action' => 'nwzmc_export', 'class' => $class ), admin_url( 'admin-post.php' ) ), 'nwzmc_export' ) ) . '">' . self::icon( 'download' ) . esc_html__( 'Export this list (CSV)', 'nibwoz-media-cleanup' ) . '</a></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() returns escaped markup.
			echo '</section>';
		}
		self::folders_card( $job );
	}

	/**
	 * Other folders inside uploads, with size and owner plugin. Never scanned for deletion.
	 */
	private static function folders_card( array $job ): void {
		if ( empty( $job['folders'] ) ) {
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$known = Scanner::known_folders();
		echo '<section class="nwz-card"><h3>' . esc_html__( 'Other folders in uploads (not scanned)', 'nibwoz-media-cleanup' ) . '</h3>';
		echo '<p class="nwzmc-intro">' . esc_html__( 'Data of plugins and themes. This plugin never changes them. A folder whose plugin is no longer active may be leftover data that you can review and remove by hand.', 'nibwoz-media-cleanup' ) . '</p>';
		echo '<div class="nwzmc-table-wrap"><table class="nwzmc-table"><thead><tr><th scope="col">' . esc_html__( 'Folder', 'nibwoz-media-cleanup' ) . '</th><th scope="col">' . esc_html__( 'Size', 'nibwoz-media-cleanup' ) . '</th><th scope="col">' . esc_html__( 'Files', 'nibwoz-media-cleanup' ) . '</th><th scope="col">' . esc_html__( 'Belongs to', 'nibwoz-media-cleanup' ) . '</th></tr></thead><tbody>';
		foreach ( $job['folders'] as $folder ) {
			$owner = esc_html__( 'Unknown', 'nibwoz-media-cleanup' );
			if ( isset( $known[ $folder['name'] ] ) ) {
				[ $name, $plugins ] = $known[ $folder['name'] ];
				$active             = (bool) array_filter( $plugins, 'is_plugin_active' );
				$owner              = esc_html( $name ) . ( $plugins ? ' ' . Ui::badge( $active, __( 'active', 'nibwoz-media-cleanup' ), __( 'not active', 'nibwoz-media-cleanup' ) ) : '' );
			}
			$size = size_format( (int) $folder['bytes'] ) ?: '0 B';
			/* translators: %s: folder size, such as 120 MB. Shown when measuring stopped early. */
			$size = $folder['capped'] ? sprintf( __( 'at least %s', 'nibwoz-media-cleanup' ), $size ) : $size;
			echo '<tr><td><code>' . esc_html( $folder['name'] ) . '/</code></td><td class="nwzmc-num">' . esc_html( $size ) . '</td><td class="nwzmc-num">' . esc_html( number_format_i18n( (int) $folder['files'] ) ) . '</td><td>' . wp_kses_post( $owner ) . '</td></tr>';
		}
		echo '</tbody></table></div></section>';
	}

	private static function screen_quarantine(): void {
		$batches = Quarantine::batches();
		$held    = Quarantine::held();
		$folder  = Core::quarantine_folder();
		self::page_head(
			__( 'Quarantine', 'nibwoz-media-cleanup' ),
			__( 'Moved files', 'nibwoz-media-cleanup' ),
			__( 'Files wait here, out of public reach, until you restore them or delete them permanently. The space is only freed when they are deleted.', 'nibwoz-media-cleanup' )
		);
		self::blockers_notice();
		echo '<div class="nwz-stat-grid nwzmc-stats-2">';
		/* translators: %s: number of files. */
		Ui::stat( __( 'In quarantine', 'nibwoz-media-cleanup' ), size_format( $held['bytes'] ) ?: '0 B', sprintf( _n( '%s file', '%s files', $held['files'], 'nibwoz-media-cleanup' ), number_format_i18n( $held['files'] ) ), 'orange' );
		Ui::stat( __( 'Batches', 'nibwoz-media-cleanup' ), number_format_i18n( count( $batches ) ), '', 'blue' );
		echo '</div>';
		if ( ! $batches ) {
			Ui::notice( 'info', array( __( 'Nothing has been moved to quarantine yet.', 'nibwoz-media-cleanup' ) ) );
			return;
		}
		/* translators: %s: folder name inside uploads. */
		echo '<p class="nwzmc-intro">' . esc_html( sprintf( __( 'Folder: uploads/%s/ (protected against public access on Apache and LiteSpeed; on Nginx the random name keeps it hidden).', 'nibwoz-media-cleanup' ), $folder ) ) . '</p>';
		foreach ( $batches as $batch ) {
			$open = (int) $batch->held > 0;
			echo '<section class="nwz-card' . ( $open ? ' nwz-danger' : '' ) . '"><div class="nwz-card-head"><h3>';
			/* translators: %s: date and time. */
			echo esc_html( sprintf( __( 'Batch of %s', 'nibwoz-media-cleanup' ), self::date( (int) strtotime( $batch->created_at . ' UTC' ) ) ) ) . '</h3>';
			echo $open ? '<span class="nwz-pill is-stale">' . esc_html__( 'Waiting for review', 'nibwoz-media-cleanup' ) . '</span>' : '<span class="nwz-pill is-ok">' . esc_html__( 'Closed', 'nibwoz-media-cleanup' ) . '</span>';
			echo '</div>';
			Ui::dl(
				array(
					array( __( 'Files moved', 'nibwoz-media-cleanup' ), esc_html( number_format_i18n( (int) $batch->files ) . ' · ' . ( size_format( (int) $batch->bytes ) ?: '0 B' ) ) ),
					array( __( 'Still in quarantine', 'nibwoz-media-cleanup' ), esc_html( number_format_i18n( (int) $batch->held ) . ' · ' . ( size_format( (int) $batch->held_bytes ) ?: '0 B' ) ) ),
					array( __( 'Problems', 'nibwoz-media-cleanup' ), esc_html( number_format_i18n( (int) $batch->problems ) ) ),
				)
			);
			if ( $open ) {
				$check = 'nwzmc-check-' . $batch->batch;
				echo '<div class="nwz-field"><label class="nwzmc-confirm" for="' . esc_attr( $check ) . '"><input type="checkbox" id="' . esc_attr( $check ) . '" data-nwzmc-confirm-check> ' . esc_html__( 'I checked the site and these files are not needed.', 'nibwoz-media-cleanup' ) . '</label><small>' . esc_html__( 'Required only to delete. Deleting cannot be undone; restoring is always possible before that.', 'nibwoz-media-cleanup' ) . '</small></div>';
				echo '<div class="nwz-actions">';
				echo '<button type="button" class="button" data-nwzmc-release="restore" data-batch="' . esc_attr( $batch->batch ) . '">' . self::icon( 'undo' ) . esc_html__( 'Restore this batch', 'nibwoz-media-cleanup' ) . '</button>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() returns escaped markup.
				/* translators: 1: number of files, 2: total size. */
				$confirm = sprintf( __( 'Delete %1$s files (%2$s) permanently? This cannot be undone.', 'nibwoz-media-cleanup' ), number_format_i18n( (int) $batch->held ), size_format( (int) $batch->held_bytes ) ?: '0 B' );
				echo '<button type="button" class="button nwz-button-danger" data-nwzmc-release="delete" data-batch="' . esc_attr( $batch->batch ) . '" data-nwzmc-confirm="' . esc_attr( $confirm ) . '">' . self::icon( 'trash' ) . esc_html__( 'Delete permanently', 'nibwoz-media-cleanup' ) . '</button>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() returns escaped markup.
				echo '</div>';
			}
			echo '</section>';
		}
	}

	private static function screen_diagnostics(): void {
		global $wp_version;
		$uploads    = Core::uploads();
		$converters = Diagnostics::active( Diagnostics::CONVERTERS );
		$offload    = Diagnostics::active( Diagnostics::OFFLOAD );
		$rules      = Diagnostics::rewrite_rules();
		$yes        = __( 'Yes', 'nibwoz-media-cleanup' );
		$no         = __( 'No', 'nibwoz-media-cleanup' );
		self::page_head(
			__( 'Diagnostics', 'nibwoz-media-cleanup' ),
			__( 'Environment and safety', 'nibwoz-media-cleanup' ),
			__( 'Checks that decide whether files can be moved safely on this site.', 'nibwoz-media-cleanup' )
		);
		self::blockers_notice();
		echo '<div class="nwz-grid-2"><section class="nwz-card"><h3>' . esc_html__( 'Safety checks', 'nibwoz-media-cleanup' ) . '</h3>';
		Ui::dl(
			array(
				array( __( 'Single site', 'nibwoz-media-cleanup' ), Ui::badge( ! is_multisite(), $yes, __( 'Multisite: not supported', 'nibwoz-media-cleanup' ) ) ),
				array( __( 'Uploads folder writable', 'nibwoz-media-cleanup' ), Ui::badge( null !== $uploads && wp_is_writable( $uploads['dir'] ), $yes, $no ) ),
				array( __( 'Direct file access', 'nibwoz-media-cleanup' ), Ui::badge( Diagnostics::direct_filesystem(), $yes, __( 'No (FTP credentials required)', 'nibwoz-media-cleanup' ) ) ),
				array( __( 'Media offload', 'nibwoz-media-cleanup' ), $offload ? Ui::badge( false, '', implode( ', ', $offload ) ) : Ui::badge( true, __( 'None', 'nibwoz-media-cleanup' ), '' ) ),
				array( __( 'Active image converters', 'nibwoz-media-cleanup' ), $converters ? Ui::badge( false, '', implode( ', ', $converters ) ) : Ui::badge( true, __( 'None', 'nibwoz-media-cleanup' ), '' ) ),
				array( __( 'WebP/AVIF rewrite rules', 'nibwoz-media-cleanup' ), $rules ? Ui::badge( false, '', implode( ', ', $rules ) ) : Ui::badge( true, __( 'None', 'nibwoz-media-cleanup' ), '' ) ),
			)
		);
		if ( $rules ) {
			echo '<p><small class="nwzmc-note">' . esc_html__( 'Rewrite rules for WebP or AVIF were found. If the converter that wrote them is gone, remove the rules by hand after the cleanup; until then, keep converted copies in quarantine and check the site.', 'nibwoz-media-cleanup' ) . '</small></p>';
		}
		echo '</section><section class="nwz-card"><h3>' . esc_html__( 'Environment', 'nibwoz-media-cleanup' ) . '</h3>';
		Ui::dl(
			array(
				array( 'WordPress', esc_html( (string) $wp_version ) ),
				array( 'PHP', esc_html( PHP_VERSION ) ),
				array( __( 'Uploads folder', 'nibwoz-media-cleanup' ), null === $uploads ? '—' : '<code>' . esc_html( str_replace( wp_normalize_path( ABSPATH ), '', $uploads['dir'] ) ) . '</code>' ),
				array( __( 'Address path searched in content', 'nibwoz-media-cleanup' ), null === $uploads ? '—' : '<code>/' . esc_html( $uploads['marker'] ) . '/</code>' ),
				array( __( 'Time per step', 'nibwoz-media-cleanup' ), esc_html( number_format_i18n( Core::step_seconds(), 1 ) . ' s' ) ),
				array( 'max_execution_time', esc_html( (string) ini_get( 'max_execution_time' ) ) ),
				array( 'memory_limit', esc_html( (string) ini_get( 'memory_limit' ) ) ),
			)
		);
		echo '</section></div>';
		echo '<section class="nwz-card"><h3>' . esc_html__( 'Limits', 'nibwoz-media-cleanup' ) . '</h3><ul class="nwz-list">';
		$limits = array(
			__( 'Images referenced only in theme or plugin files (PHP, CSS, JavaScript) are not seen. Keep moved files in quarantine while you check the pages that use custom designs.', 'nibwoz-media-cleanup' ),
			__( 'Images loaded from other sites or apps (newsletters, other domains) are not seen. Unrelated files deserve the closest look.', 'nibwoz-media-cleanup' ),
			__( 'Themes that create sizes on demand (old resize scripts) recreate them on the next visit if needed.', 'nibwoz-media-cleanup' ),
		);
		foreach ( $limits as $limit ) {
			echo '<li>' . esc_html( $limit ) . '</li>';
		}
		echo '</ul></section>';
	}

	private static function screen_about(): void {
		Ui::about(
			array(
				'kicker'             => __( 'Information', 'nibwoz-media-cleanup' ),
				'title'              => __( 'About', 'nibwoz-media-cleanup' ),
				/* translators: %s: plugin name. */
				'intro'              => sprintf( __( 'Development, environment, support and storage of %s.', 'nibwoz-media-cleanup' ), 'NIBWOZ Media Cleanup' ),
				'development_title'  => __( 'Development', 'nibwoz-media-cleanup' ),
				'developer_label'    => __( 'Developer', 'nibwoz-media-cleanup' ),
				'company_label'      => __( 'Company', 'nibwoz-media-cleanup' ),
				'version_label'      => __( 'Installed version', 'nibwoz-media-cleanup' ),
				'kit_label'          => __( 'Interface kit', 'nibwoz-media-cleanup' ),
				'support_title'      => __( 'Support and documentation', 'nibwoz-media-cleanup' ),
				'support_text'       => __( 'For questions about the plugin or services, use the official company channels.', 'nibwoz-media-cleanup' ),
				'kb_label'           => __( 'Knowledge base', 'nibwoz-media-cleanup' ),
				'ticket_label'       => __( 'Open a ticket', 'nibwoz-media-cleanup' ),
				'nibwoz_title'       => __( 'About NIBWOZ', 'nibwoz-media-cleanup' ),
				'nibwoz_text'        => __( 'Hosting, WordPress, domains, development and technical support.', 'nibwoz-media-cleanup' ),
				'site_label'         => __( 'NIBWOZ website', 'nibwoz-media-cleanup' ),
				'company_link_label' => __( 'About the company', 'nibwoz-media-cleanup' ),
				'storage_title'      => __( 'Storage and connections', 'nibwoz-media-cleanup' ),
				'privacy_label'      => __( 'NIBWOZ privacy policy', 'nibwoz-media-cleanup' ),
				'uninstall_title'    => __( 'Uninstall', 'nibwoz-media-cleanup' ),
				'version'            => VERSION,
				'storage_items'      => array(
					__( 'Scan results are stored in the site database (tables <code>nwzmc_refs</code>, <code>nwzmc_files</code> and <code>nwzmc_quarantine</code>, options <code>nwzmc_*</code>).', 'nibwoz-media-cleanup' ),
					__( 'Quarantined files stay inside the uploads folder, in a protected folder with a random name.', 'nibwoz-media-cleanup' ),
					__( 'No external connections. Nothing is sent to NIBWOZ.', 'nibwoz-media-cleanup' ),
					__( 'Uninstalling keeps everything unless "Delete all data on uninstall" is on. Quarantined files are never deleted by uninstalling.', 'nibwoz-media-cleanup' ),
				),
				'uninstall'          => array( self::class, 'uninstall_form' ),
			)
		);
	}

	public static function uninstall_form(): void {
		$settings = Core::settings();
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="nwzmc_uninstall">';
		wp_nonce_field( 'nwzmc_uninstall' );
		Ui::toggle(
			array(
				'id'      => 'nwzmc-uninstall-cleanup',
				'name'    => 'uninstall_cleanup',
				'checked' => ! empty( $settings['uninstall_cleanup'] ),
				'label'   => __( 'Delete all data on uninstall', 'nibwoz-media-cleanup' ),
				'help'    => __( 'Removes the plugin tables and options. Files still in quarantine are kept, with their records, so they can be restored later.', 'nibwoz-media-cleanup' ),
			)
		);
		echo '<p class="description">' . esc_html__( 'Off is the safe default.', 'nibwoz-media-cleanup' ) . '</p>';
		echo '<div class="nwz-actions"><button type="submit" class="button" data-nwz-busy-on-submit>' . self::icon( 'saved' ) . esc_html__( 'Save preference', 'nibwoz-media-cleanup' ) . '</button></div></form>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() returns escaped markup.
	}

	public static function save_uninstall(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'nibwoz-media-cleanup' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'nwzmc_uninstall' );
		$settings                      = Core::settings();
		$settings['uninstall_cleanup'] = ! empty( $_POST['uninstall_cleanup'] ) ? 1 : 0;
		update_option( 'nwzmc_settings', $settings, false );
		wp_safe_redirect( self::url( 'about', array( 'nwzmc_notice' => 'saved' ) ) );
		exit;
	}

	/**
	 * Common checks of the AJAX endpoints.
	 */
	private static function screen_thumbs(): void {
		$job      = Thumbs::job();
		$running  = 'running' === $job['state'];
		$analysis = Thumbs::analysis();
		$counts   = $analysis['sizes'];
		self::page_head(
			__( 'Thumbnails', 'nibwoz-media-cleanup' ),
			__( 'Image sizes and thumbnails', 'nibwoz-media-cleanup' ),
			__( 'Analyze the sizes, choose which ones WordPress creates, recreate them for every image and fix image records. Runs in short steps while this screen is open.', 'nibwoz-media-cleanup' )
		);
		self::blockers_notice();
		Ui::notice( 'warning', array( __( 'Back up the uploads folder before recreating with "Delete old thumbnails" on: deleted files do not go to quarantine and cannot be restored.', 'nibwoz-media-cleanup' ) ) );

		// Analysis summary.
		echo '<section class="nwz-card"><h3>' . esc_html__( 'Size analysis', 'nibwoz-media-cleanup' ) . '</h3>';
		if ( ! $analysis['finished'] ) {
			echo '<p class="nwzmc-intro">' . esc_html__( 'No analysis yet. "Analyze sizes" counts, for every size, the images that have it, the files on disk, the space they use, the files that appear in content and the missing files. Nothing is changed.', 'nibwoz-media-cleanup' ) . '</p>';
		} else {
			$sizes      = Thumbs::sizes();
			$freeable   = array( 'files' => 0, 'bytes' => 0 );
			$total      = array( 'files' => 0, 'bytes' => 0 );
			$unregistered = array();
			foreach ( $counts as $name => $row ) {
				$total['files'] += $row['files'];
				$total['bytes'] += $row['bytes'];
				if ( ! isset( $sizes[ $name ] ) ) {
					$unregistered[ $name ] = $row;
				}
				if ( ! isset( $sizes[ $name ] ) || ! $sizes[ $name ]['enabled'] ) {
					$freeable['files'] += $row['files'] - $row['in_content'];
					$freeable['bytes'] += $row['bytes'];
				}
			}
			/* translators: %s: total size. */
			$up_to = sprintf( __( 'up to %s', 'nibwoz-media-cleanup' ), size_format( $freeable['bytes'] ) ?: '0 B' );
			Ui::dl(
				array(
					array( __( 'Analyzed', 'nibwoz-media-cleanup' ), esc_html( self::date( (int) $analysis['finished'] ) ) ),
					array( __( 'Images', 'nibwoz-media-cleanup' ), esc_html( number_format_i18n( (int) $analysis['images'] ) ) ),
					array( __( 'Thumbnail files', 'nibwoz-media-cleanup' ), esc_html( number_format_i18n( $total['files'] ) . ' · ' . ( size_format( $total['bytes'] ) ?: '0 B' ) ) ),
					array( __( 'Missing files (fix with "Fix records only")', 'nibwoz-media-cleanup' ), esc_html( number_format_i18n( (int) array_sum( wp_list_pluck( $counts, 'missing' ) ) ) ) ),
					array( __( 'Files of switched-off or unregistered sizes', 'nibwoz-media-cleanup' ), esc_html( number_format_i18n( max( 0, $freeable['files'] ) ) . ' · ' . $up_to ) ),
				)
			);
			if ( 'done' !== Scanner::job()['state'] ) {
				echo '<p><small class="nwzmc-note">' . esc_html__( 'The "in content" numbers come from the scan: run a scan, then analyze again.', 'nibwoz-media-cleanup' ) . '</small></p>';
			}
			echo '<p><small class="nwzmc-note">' . esc_html__( 'Recreating with "Delete old thumbnails" frees the space of switched-off and unregistered sizes, except files that appear in content. A size used only by the theme templates does not appear in content: switch off only the sizes you know the site does not use.', 'nibwoz-media-cleanup' ) . '</small></p>';
			if ( $unregistered ) {
				echo '<h4>' . esc_html__( 'Sizes no longer registered', 'nibwoz-media-cleanup' ) . '</h4><p class="nwzmc-intro">' . esc_html__( 'Left by themes or plugins that were removed. Nothing creates them anymore.', 'nibwoz-media-cleanup' ) . '</p><ul class="nwz-list">';
				foreach ( $unregistered as $name => $row ) {
					echo '<li><strong>' . esc_html( (string) $name ) . '</strong> · ' . esc_html( self::size_counts( $row ) ) . '</li>';
				}
				echo '</ul>';
			}
		}
		echo '</section>';

		// Sizes, in blocks.
		echo '<section class="nwz-card"><h3>' . esc_html__( 'Image sizes', 'nibwoz-media-cleanup' ) . '</h3>';
		echo '<p class="nwzmc-intro">' . esc_html__( 'Sizes registered by WordPress, the theme and plugins. A size switched off is no longer created for new uploads or when recreating; the site then shows the nearest larger size. Switching off takes effect only while this plugin is active.', 'nibwoz-media-cleanup' ) . '</p>';
		echo '<form id="nwzmc-sizes" data-nwz-settings method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="nwzmc_sizes">';
		wp_nonce_field( 'nwzmc_sizes' );
		$titles = array(
			'core'   => __( 'WordPress sizes', 'nibwoz-media-cleanup' ),
			'small'  => __( 'Small: up to 300 px', 'nibwoz-media-cleanup' ),
			'medium' => __( 'Medium: 301 to 800 px', 'nibwoz-media-cleanup' ),
			'large'  => __( 'Large: 801 to 1,600 px', 'nibwoz-media-cleanup' ),
			'xlarge' => __( 'Extra large: over 1,600 px', 'nibwoz-media-cleanup' ),
		);
		foreach ( Thumbs::blocks() as $block => $sizes ) {
			$switchable = array_filter( $sizes, static fn( array $size ): bool => ! $size['locked'] );
			echo '<fieldset class="nwzmc-block" data-nwzmc-block><legend>' . esc_html( $titles[ $block ] ) . '</legend>';
			if ( count( $switchable ) > 1 ) {
				$id = 'nwzmc-block-' . $block;
				echo '<label class="nwzmc-block-all" for="' . esc_attr( $id ) . '"><input type="checkbox" id="' . esc_attr( $id ) . '" data-nwzmc-block-all> ' . esc_html__( 'Whole block', 'nibwoz-media-cleanup' ) . '</label>';
			}
			echo '<div class="nwzmc-sizes">';
			foreach ( $sizes as $name => $size ) {
				/* translators: 1: width in pixels (∞ = any), 2: height in pixels (∞ = any). */
				$help = sprintf( __( '%1$s × %2$s px', 'nibwoz-media-cleanup' ), $size['width'] ? number_format_i18n( $size['width'] ) : '∞', $size['height'] ? number_format_i18n( $size['height'] ) : '∞' );
				$help .= $size['crop'] ? ' · ' . __( 'cropped', 'nibwoz-media-cleanup' ) : '';
				if ( '' !== $size['same_as'] ) {
					/* translators: %s: name of the size with the same dimensions. */
					$help .= ' · ' . sprintf( __( 'repeats %s', 'nibwoz-media-cleanup' ), $size['same_as'] );
				}
				if ( isset( $counts[ $name ] ) ) {
					$help .= ' · ' . self::size_counts( $counts[ $name ] );
				}
				if ( $size['locked'] ) {
					echo '<p class="nwzmc-size-locked"><strong>' . esc_html( (string) $name ) . '</strong> <small>' . esc_html( $help . ' · ' . __( 'always created: the Media Library uses it', 'nibwoz-media-cleanup' ) ) . '</small></p>';
					continue;
				}
				Ui::toggle(
					array(
						'id'      => 'nwzmc-size-' . sanitize_html_class( (string) $name ),
						'name'    => 'sizes[' . $name . ']',
						'checked' => $size['enabled'],
						'label'   => (string) $name,
						'help'    => $help,
					)
				);
			}
			echo '</div></fieldset>';
		}
		$repeated = Thumbs::repeated();
		if ( $repeated ) {
			/* translators: %s: list of size names. */
			echo '<p class="nwzmc-note">' . esc_html( sprintf( __( 'Repeated sizes: %s. They create identical files under different names.', 'nibwoz-media-cleanup' ), implode( ', ', $repeated ) ) ) . '</p>';
			echo '<div class="nwz-actions"><button type="submit" class="button" name="repeated" value="1" data-nwz-busy-on-submit>' . self::icon( 'images-alt' ) . esc_html__( 'Switch off repeated sizes', 'nibwoz-media-cleanup' ) . '</button></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() returns escaped markup.
		}
		echo '</form></section>';

		// Jobs.
		echo '<section class="nwz-card"><h3>' . esc_html__( 'Analyze, recreate and fix', 'nibwoz-media-cleanup' ) . '</h3>';
		$percent = 'done' === $job['state'] ? 100 : ( $job['total'] ? (int) floor( 100 * $job['done'] / $job['total'] ) : 0 );
		$status  = $running ? __( 'Stopped. Continue to finish.', 'nibwoz-media-cleanup' ) : ( 'done' === $job['state'] ? __( 'Finished.', 'nibwoz-media-cleanup' ) : __( 'Ready.', 'nibwoz-media-cleanup' ) );
		/* translators: 1: images processed, 2: total images. */
		$progress = sprintf( __( '%1$s of %2$s images processed.', 'nibwoz-media-cleanup' ), number_format_i18n( (int) $job['done'] ), number_format_i18n( (int) $job['total'] ) );
		echo '<div class="nwz-meter"><div class="nwz-meter-label"><strong data-nwzmc-tstatus>' . esc_html( $status ) . '</strong><span data-nwzmc-tcounts>' . esc_html( $progress ) . '</span></div>';
		echo '<div class="nwz-track" role="progressbar" aria-label="' . esc_attr__( 'Thumbnails progress', 'nibwoz-media-cleanup' ) . '" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' . esc_attr( (string) $percent ) . '" data-nwzmc-ttrack><span class="nwzmc-fill-' . esc_attr( (string) ( 5 * (int) round( $percent / 5 ) ) ) . '"></span></div></div>';
		echo '<div class="nwz-grid-2">';
		Ui::number(
			array(
				'id'    => 'nwzmc-workers',
				'name'  => 'workers',
				'value' => $running ? (int) $job['workers'] : Thumbs::workers(),
				'min'   => 1,
				'max'   => Thumbs::MAX_WORKERS,
				'label' => __( 'Parallel threads', 'nibwoz-media-cleanup' ),
				'help'  => __( 'Images processed at the same time. More threads finish sooner but load the server more; use 1 or 2 on shared hosting.', 'nibwoz-media-cleanup' ),
				'unit'  => __( 'threads', 'nibwoz-media-cleanup' ),
			)
		);
		Ui::toggle(
			array(
				'id'      => 'nwzmc-delete-old',
				'name'    => 'delete_old',
				'checked' => (bool) $job['delete_old'],
				'label'   => __( 'Delete old thumbnails', 'nibwoz-media-cleanup' ),
				'help'    => __( 'When recreating, deletes the files of sizes that are no longer created (removed or switched off). Files that appear in content are kept. Needs a current scan.', 'nibwoz-media-cleanup' ),
			)
		);
		echo '</div><div class="nwz-actions">';
		if ( $running ) {
			echo '<button type="button" class="button button-primary" data-nwzmc-thumbs="step" data-workers="' . esc_attr( (string) $job['workers'] ) . '">' . self::icon( 'controls-play' ) . esc_html__( 'Continue', 'nibwoz-media-cleanup' ) . '</button>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() returns escaped markup.
		}
		echo '<button type="button" class="button' . ( $running ? '' : ' button-primary' ) . '" data-nwzmc-thumbs="analyze">' . self::icon( 'chart-bar' ) . esc_html__( 'Analyze sizes', 'nibwoz-media-cleanup' ) . '</button>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() returns escaped markup.
		echo '<button type="button" class="button" data-nwzmc-thumbs="regenerate">' . self::icon( 'update' ) . esc_html__( 'Recreate thumbnails', 'nibwoz-media-cleanup' ) . '</button>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() returns escaped markup.
		echo '<button type="button" class="button" data-nwzmc-thumbs="repair">' . self::icon( 'admin-tools' ) . esc_html__( 'Fix records only', 'nibwoz-media-cleanup' ) . '</button>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() returns escaped markup.
		echo '<button type="button" class="button" data-nwzmc-thumbs="stop" hidden>' . self::icon( 'controls-pause' ) . esc_html__( 'Stop', 'nibwoz-media-cleanup' ) . '</button>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() returns escaped markup.
		echo '</div><p><small class="nwzmc-note">' . esc_html__( '"Fix records only" removes from each image record the sizes whose files no longer exist; no file is created or deleted. After recreating or fixing, run a new scan before moving files to quarantine.', 'nibwoz-media-cleanup' ) . '</small></p></section>';

		if ( in_array( $job['state'], array( 'done', 'stopped' ), true ) && 'analyze' !== $job['mode'] ) {
			echo '<section class="nwz-card"><h3>' . esc_html__( 'Last job', 'nibwoz-media-cleanup' ) . '</h3>';
			Ui::dl(
				array(
					array( __( 'Finished', 'nibwoz-media-cleanup' ), esc_html( self::date( (int) $job['finished'] ) ) ),
					array( __( 'Job', 'nibwoz-media-cleanup' ), esc_html( 'repair' === $job['mode'] ? __( 'Fix records only', 'nibwoz-media-cleanup' ) : __( 'Recreate thumbnails', 'nibwoz-media-cleanup' ) ) ),
					array( __( 'Images processed', 'nibwoz-media-cleanup' ), esc_html( number_format_i18n( (int) $job['done'] ) . ' / ' . number_format_i18n( (int) $job['total'] ) ) ),
					array( __( 'Images recreated', 'nibwoz-media-cleanup' ), esc_html( number_format_i18n( (int) $job['regenerated'] ) ) ),
					array( __( 'Records fixed (sizes removed)', 'nibwoz-media-cleanup' ), esc_html( number_format_i18n( (int) $job['repaired'] ) ) ),
					array( __( 'Old thumbnails deleted', 'nibwoz-media-cleanup' ), esc_html( number_format_i18n( (int) $job['deleted'] ) . ' · ' . ( size_format( (int) $job['freed'] ) ?: '0 B' ) ) ),
					array( __( 'Kept: used in content', 'nibwoz-media-cleanup' ), esc_html( number_format_i18n( (int) $job['kept'] ) ) ),
					array( __( 'Images with errors', 'nibwoz-media-cleanup' ), esc_html( number_format_i18n( (int) $job['failed'] ) ) ),
				)
			);
			if ( $job['errors'] ) {
				echo '<ul class="nwz-list">';
				foreach ( $job['errors'] as $error ) {
					echo '<li>' . esc_html( (string) $error ) . '</li>';
				}
				echo '</ul>';
			}
			echo '</section>';
		}
	}

	/**
	 * One line with the analysis numbers of a size.
	 *
	 * @param array<string, int> $row Counts from the analysis.
	 */
	private static function size_counts( array $row ): string {
		/* translators: 1: number of files, 2: total size, 3: files that appear in content. */
		$text = sprintf( __( '%1$s files · %2$s · %3$s in content', 'nibwoz-media-cleanup' ), number_format_i18n( $row['files'] ), size_format( $row['bytes'] ) ?: '0 B', number_format_i18n( $row['in_content'] ) );
		if ( $row['missing'] ) {
			/* translators: %s: number of missing files. */
			$text .= ' · ' . sprintf( __( '%s missing', 'nibwoz-media-cleanup' ), number_format_i18n( $row['missing'] ) );
		}
		return $text;
	}

	public static function save_sizes(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'nibwoz-media-cleanup' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'nwzmc_sizes' );
		$sent     = isset( $_POST['sizes'] ) && is_array( $_POST['sizes'] ) ? array_map( 'absint', wp_unslash( $_POST['sizes'] ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each value is cast with absint; keys are checked against the registered sizes below.
		$disabled = array();
		foreach ( array_keys( Thumbs::sizes() ) as $name ) {
			if ( isset( $sent[ $name ] ) && 0 === $sent[ $name ] && ! in_array( $name, Thumbs::LOCKED, true ) ) {
				$disabled[] = (string) $name;
			}
		}
		if ( ! empty( $_POST['repeated'] ) ) {
			$disabled = array_merge( $disabled, Thumbs::repeated() );
		}
		$settings                   = Core::settings();
		$settings['disabled_sizes'] = array_values( array_unique( $disabled ) );
		update_option( 'nwzmc_settings', $settings, false );
		wp_safe_redirect( self::url( 'thumbs', array( 'nwzmc_notice' => 'sizes' ) ) );
		exit;
	}

	public static function ajax_thumbs(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified in ajax_guard() below, before anything changes.
		$op      = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : 'step';
		$worker  = isset( $_POST['worker'] ) ? min( Thumbs::MAX_WORKERS - 1, absint( $_POST['worker'] ) ) : 0;
		$workers = isset( $_POST['workers'] ) ? max( 1, min( Thumbs::MAX_WORKERS, absint( $_POST['workers'] ) ) ) : 1;
		$delete  = ! empty( $_POST['delete_old'] );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$lock = 'step' === $op ? '_t' . $worker : '_t';
		self::ajax_guard( $lock );
		if ( 'stop' === $op ) {
			Thumbs::stop();
		} elseif ( in_array( $op, array( 'regenerate', 'repair', 'analyze' ), true ) ) {
			$blockers = 'analyze' === $op ? array() : Thumbs::blockers( 'regenerate' === $op && $delete );
			if ( $blockers ) {
				Core::unlock( $lock );
				wp_send_json_error( array( 'message' => implode( ' ', array_unique( $blockers ) ) ) );
			}
			$settings            = Core::settings();
			$settings['workers'] = $workers;
			update_option( 'nwzmc_settings', $settings, false );
			Thumbs::start( $op, $delete, $workers );
		} else {
			Thumbs::step( $worker );
		}
		$job = Thumbs::job();
		Core::unlock( $lock );
		wp_send_json_success(
			array(
				'state'   => $job['state'],
				'done'    => 'running' !== $job['state'] || 'step' !== $op,
				'count'   => (int) $job['done'],
				'total'   => (int) $job['total'],
				'workers' => (int) $job['workers'],
			)
		);
	}

	private static function ajax_guard( string $lock = '' ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'nibwoz-media-cleanup' ) ), 403 );
		}
		check_ajax_referer( 'nwzmc_ajax', 'nonce' );
		if ( ! Core::lock( $lock ) ) {
			wp_send_json_success( array( 'busy' => true ) );
		}
	}

	public static function ajax_scan(): void {
		self::ajax_guard();
		$op = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : 'step'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in ajax_guard().
		if ( 'stop' === $op ) {
			Scanner::stop();
			$job = Scanner::job();
		} else {
			if ( 'start' === $op ) {
				Scanner::start();
			}
			$job = Scanner::step();
		}
		Core::unlock();
		$index = array_search( $job['phase'], Scanner::PHASES, true );
		$dirs  = is_array( $job['dirs'] ) ? count( $job['dirs'] ) : 0;
		$dir   = is_array( $job['cursor'] ) ? (int) $job['cursor'][0] : 0;
		$part  = 'files' === $job['phase'] && $dirs > 0 ? $dir / $dirs : 0;
		wp_send_json_success(
			array(
				'state'   => $job['state'],
				'phase'   => $job['phase'],
				'percent' => 'done' === $job['state'] ? 100 : ( false === $index ? 0 : (int) floor( 100 * ( $index + $part ) / count( Scanner::PHASES ) ) ),
				'stats'   => $job['stats'],
				'done'    => 'running' !== $job['state'],
			)
		);
	}

	public static function ajax_move(): void {
		self::ajax_guard();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified in ajax_guard().
		$class = isset( $_POST['class'] ) ? sanitize_key( wp_unslash( $_POST['class'] ) ) : '';
		$class = in_array( $class, array_merge( Quarantine::CLASSES, array( 'all' ) ), true ) ? $class : '';
		$batch = isset( $_POST['batch'] ) ? preg_replace( '/\D/', '', sanitize_text_field( wp_unslash( $_POST['batch'] ) ) ) : '';
		$ids   = isset( $_POST['ids'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['ids'] ) ) : array();
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$blockers = Quarantine::move_blockers( '' === $class ? self::selection_class( $ids ) : $class );
		if ( $blockers ) {
			Core::unlock();
			wp_send_json_error( array( 'message' => implode( ' ', array_unique( $blockers ) ) ) );
		}
		$result = Quarantine::move( (string) $batch, $class, $ids );
		Core::unlock();
		wp_send_json_success( $result );
	}

	/**
	 * Class to check for a manual selection: "converted" when any selected file is a converted copy.
	 *
	 * @param int[] $ids Selected file ids.
	 */
	private static function selection_class( array $ids ): string {
		global $wpdb;
		$ids = array_values( array_filter( $ids ) );
		if ( ! $ids ) {
			return 'unrelated';
		}
		$found = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE class = 'converted' AND id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Core::table( 'files' ) ), $ids ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table; the IN list contains only %d placeholders.
		return $found > 0 ? 'converted' : 'unrelated';
	}

	public static function ajax_release(): void {
		self::ajax_guard();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified in ajax_guard().
		$batch     = isset( $_POST['batch'] ) ? preg_replace( '/\D/', '', sanitize_text_field( wp_unslash( $_POST['batch'] ) ) ) : '';
		$operation = isset( $_POST['operation'] ) && 'delete' === $_POST['operation'] ? 'delete' : 'restore';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$blockers = Diagnostics::blockers();
		if ( $blockers ) {
			Core::unlock();
			wp_send_json_error( array( 'message' => implode( ' ', $blockers ) ) );
		}
		$result = Quarantine::release( (string) $batch, $operation );
		Core::unlock();
		wp_send_json_success( $result );
	}

	/**
	 * CSV of the orphan files still in place (one class or all).
	 */
	public static function export(): void {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'nibwoz-media-cleanup' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'nwzmc_export' );
		$class = isset( $_GET['class'] ) ? sanitize_key( wp_unslash( $_GET['class'] ) ) : '';
		$class = in_array( $class, Quarantine::CLASSES, true ) ? $class : '';
		$table = Core::table( 'files' );
		$rows  = '' === $class
			? $wpdb->get_results( $wpdb->prepare( "SELECT path, bytes, class, parent FROM %i WHERE status = 'found' ORDER BY bytes DESC", $table ) ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin table export.
			: $wpdb->get_results( $wpdb->prepare( "SELECT path, bytes, class, parent FROM %i WHERE status = 'found' AND class = %s ORDER BY bytes DESC", $table, $class ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin table export.
		$cell  = static function ( $value ): string {
			$value = (string) $value;
			if ( preg_match( '/^[=+\-@\t\r]/', $value ) ) {
				$value = "'" . $value; // Keeps spreadsheet apps from running a file name as a formula.
			}
			return '"' . str_replace( '"', '""', $value ) . '"';
		};
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="nibwoz-media-cleanup-' . ( '' === $class ? 'all' : $class ) . '.csv"' );
		echo "\xEF\xBB\xBF" . implode( ',', array_map( $cell, array( 'path', 'bytes', 'class', 'tied_to' ) ) ) . "\r\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV download, every cell is quoted.
		foreach ( $rows as $row ) {
			echo implode( ',', array_map( $cell, array( $row->path, $row->bytes, $row->class, $row->parent ) ) ) . "\r\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV download, every cell is quoted.
		}
		exit;
	}
}
