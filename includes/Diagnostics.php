<?php
/**
 * Environment checks that decide whether files may be moved.
 *
 * @package NIBWOZ\MediaCleanup
 */

namespace NIBWOZ\MediaCleanup;

defined( 'ABSPATH' ) || exit;

/**
 * Safety checks.
 */
final class Diagnostics {

	/**
	 * Plugins that create other formats next to the originals or deliver them by rewrite rules.
	 * While one is active, its files may be in use even though no database row points to them.
	 */
	public const CONVERTERS = array(
		'webp-express/webp-express.php'                         => 'WebP Express',
		'ewww-image-optimizer/ewww-image-optimizer.php'         => 'EWWW Image Optimizer',
		'shortpixel-image-optimiser/wp-shortpixel.php'          => 'ShortPixel Image Optimizer',
		'imagify/imagify.php'                                   => 'Imagify',
		'webp-converter-for-media/webp-converter-for-media.php' => 'Converter for Media',
		'wp-smushit/wp-smush.php'                               => 'Smush',
		'wp-smush-pro/wp-smush.php'                             => 'Smush Pro',
		'wp-optimize/wp-optimize.php'                           => 'WP-Optimize',
		'litespeed-cache/litespeed-cache.php'                   => 'LiteSpeed Cache',
		'tiny-compress-images/tiny-compress-images.php'         => 'TinyPNG',
		'robin-image-optimizer/robin-image-optimizer.php'       => 'Robin Image Optimizer',
		'optimole-wp/optimole-wp.php'                           => 'Optimole',
	);

	/** Plugins that move media to external storage: local files may be missing or be the only copy. */
	public const OFFLOAD = array(
		'amazon-s3-and-cloudfront/wordpress-s3.php'                       => 'WP Offload Media Lite',
		'amazon-s3-and-cloudfront-pro/amazon-s3-and-cloudfront-pro.php'   => 'WP Offload Media',
		'wp-stateless/wp-stateless-media.php'                             => 'WP-Stateless',
		'ilab-media-tools/ilab-media-tools.php'                           => 'Media Cloud',
		'ilab-media-tools-premium/ilab-media-tools.php'                   => 'Media Cloud Premium',
		'advanced-media-offloader/advanced-media-offloader.php'           => 'Advanced Media Offloader',
	);

	/**
	 * Names of the active plugins from a list.
	 *
	 * @param array<string, string> $list Plugin file => name.
	 * @return string[]
	 */
	public static function active( array $list ): array {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$names = array();
		foreach ( $list as $file => $name ) {
			if ( is_plugin_active( $file ) ) {
				$names[] = $name;
			}
		}
		return $names;
	}

	/**
	 * .htaccess files with rewrite rules that mention WebP or AVIF (often left behind by a removed converter).
	 *
	 * @return string[] Paths relative to the site root.
	 */
	public static function rewrite_rules(): array {
		$uploads = Core::uploads();
		$files   = array( ABSPATH . '.htaccess' );
		if ( null !== $uploads ) {
			$files[] = $uploads['dir'] . '/.htaccess';
		}
		$found = array();
		foreach ( $files as $file ) {
			if ( is_file( $file ) && is_readable( $file ) && filesize( $file ) < 1048576 ) {
				$body = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads a small local file; WP_Filesystem may require credentials just to read.
				if ( preg_match( '/^\s*Rewrite(?:Rule|Cond)\b.*\b(?:webp|avif)\b/im', $body ) ) {
					$found[] = str_replace( wp_normalize_path( ABSPATH ), '', wp_normalize_path( $file ) );
				}
			}
		}
		return $found;
	}

	/**
	 * Whether WordPress writes files directly (no FTP credentials needed).
	 */
	public static function direct_filesystem(): bool {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		return 'direct' === get_filesystem_method( array(), WP_CONTENT_DIR, true );
	}

	/**
	 * Reasons that block every file move. Empty when moving is allowed.
	 *
	 * @return string[] Translated messages.
	 */
	public static function blockers(): array {
		$messages = array();
		if ( is_multisite() ) {
			$messages[] = __( 'Multisite networks are not supported: each site keeps its uploads in a different folder.', 'nibwoz-media-cleanup' );
		}
		$uploads = Core::uploads();
		if ( null === $uploads ) {
			$messages[] = __( 'The uploads folder is not available.', 'nibwoz-media-cleanup' );
		} elseif ( ! wp_is_writable( $uploads['dir'] ) ) {
			$messages[] = __( 'The uploads folder is not writable by WordPress.', 'nibwoz-media-cleanup' );
		}
		if ( ! self::direct_filesystem() ) {
			$messages[] = __( 'WordPress cannot write files directly on this server (it asks for FTP credentials). Files cannot be moved safely.', 'nibwoz-media-cleanup' );
		}
		$offload = self::active( self::OFFLOAD );
		if ( $offload ) {
			/* translators: %s: list of plugin names. */
			$messages[] = sprintf( __( 'Media offload is active (%s). Local files may be the only copy or may be expected by the offload plugin.', 'nibwoz-media-cleanup' ), implode( ', ', $offload ) );
		}
		return $messages;
	}

	/**
	 * Reason that blocks moving files of the "converted" class, or an empty string.
	 */
	public static function converted_blocker(): string {
		$active = self::active( self::CONVERTERS );
		/* translators: %s: list of plugin names. */
		return $active ? sprintf( __( 'An image converter is active (%s). Its files may be delivered to visitors without any database reference. Deactivate it before moving converted files.', 'nibwoz-media-cleanup' ), implode( ', ', $active ) ) : '';
	}
}
