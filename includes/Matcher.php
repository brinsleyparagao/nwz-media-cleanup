<?php
/**
 * Pure path rules: extraction of upload references from stored content, parent candidates and classification.
 * No WordPress calls here, so the rules can be tested in isolation.
 *
 * @package NIBWOZ\MediaCleanup
 */

namespace NIBWOZ\MediaCleanup;

defined( 'ABSPATH' ) || exit;

/**
 * Path rules shared by the scanner and the tests.
 */
final class Matcher {

	/** Extensions that can be stripped when looking for the source of a derived file. */
	public const IMAGE_EXTENSIONS = array( 'jpg', 'jpeg', 'jpe', 'png', 'gif', 'webp', 'avif', 'bmp', 'tif', 'tiff', 'heic', 'heif', 'jxl', 'svg' );

	/** Formats produced by image converters. */
	public const CONVERTED_EXTENSIONS = array( 'webp', 'avif', 'jxl' );

	/** Files never listed: server and folder protection files. */
	private const IGNORED_NAMES = array( 'index.php', 'index.html', 'index.htm', '.htaccess', 'web.config', '.user.ini', 'php.ini' );

	/**
	 * Every upload path (relative to the uploads folder) referenced in a stored value.
	 *
	 * Handles absolute and root-relative URLs, JSON-escaped slashes (Elementor data), URL encoding,
	 * srcset lists and CSS url() values, plus bare year/month relative paths.
	 *
	 * @param string $text   Stored value: post content, meta value, option value.
	 * @param string $marker Path of the uploads folder below the site root, such as "wp-content/uploads".
	 * @return string[] Unique relative paths.
	 */
	public static function extract( string $text, string $marker ): array {
		if ( '' === $text ) {
			return array();
		}
		$text  = str_replace( array( '\\\\/', '\\/' ), '/', $text );
		$text  = str_replace( array( '\\u002F', '\\u002f', '%2F', '%2f' ), '/', $text );
		$found = array();
		$chars = '[^\s"\'()<>\\\\,;|?#*{}\[\]`]+';
		$marker = trim( $marker, '/' );
		if ( '' !== $marker ) {
			if ( preg_match_all( '~' . preg_quote( $marker, '~' ) . '/(' . $chars . ')~i', $text, $matches ) ) {
				foreach ( $matches[1] as $path ) {
					$found[] = $path;
				}
			}
		}
		if ( preg_match_all( '~(?<![\w/.\-])((?:19|20)\d{2}/[01]\d/' . $chars . '\.[a-z0-9]{2,5})(?![\w])~i', $text, $matches ) ) {
			foreach ( $matches[1] as $path ) {
				$found[] = $path;
			}
		}
		$paths = array();
		foreach ( $found as $path ) {
			$path = self::normalize( rawurldecode( html_entity_decode( $path, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
			if ( '' !== $path ) {
				$paths[ $path ] = true;
			}
		}
		return array_keys( $paths );
	}

	/**
	 * Cleans a relative path: forward slashes, no leading slash, no trailing punctuation, no dot segments.
	 *
	 * @param string $path Raw relative path.
	 * @return string Clean path, or an empty string when it is not usable.
	 */
	public static function normalize( string $path ): string {
		$path = str_replace( '\\', '/', $path );
		$path = preg_replace( '~/{2,}~', '/', $path );
		$path = ltrim( (string) $path, '/' );
		$path = rtrim( $path, ".:&'\"" );
		if ( '' === $path || str_contains( $path, '../' ) || str_starts_with( $path, './' ) || ! str_contains( basename( $path ), '.' ) ) {
			return '';
		}
		return $path;
	}

	/**
	 * Path without its last extension: the key that ties a file to its other formats and sizes.
	 *
	 * @param string $path Relative path.
	 */
	public static function stem( string $path ): string {
		$dot = strrpos( $path, '.' );
		$cut = strrpos( $path, '/' );
		return ( false !== $dot && ( false === $cut || $dot > $cut ) ) ? substr( $path, 0, $dot ) : $path;
	}

	/**
	 * Whether a file name is skipped by the scan.
	 *
	 * @param string $name File name without folder.
	 */
	public static function ignored( string $name ): bool {
		return '' === $name || str_starts_with( $name, '.' ) || in_array( strtolower( $name ), self::IGNORED_NAMES, true );
	}

	/**
	 * Possible sources of a file that is not registered.
	 *
	 * For "2024/05/photo-300x200.jpg.webp": paths ["2024/05/photo-300x200.jpg"] and
	 * stems ["2024/05/photo-300x200.jpg", "2024/05/photo-300x200", "2024/05/photo"].
	 *
	 * @param string $path Relative path of the orphan file.
	 * @return array{paths: string[], stems: string[]} Exact paths to try first, then stems (paths without extension).
	 */
	public static function candidates( string $path ): array {
		$slash = strrpos( $path, '/' );
		$dir   = false === $slash ? '' : substr( $path, 0, $slash + 1 );
		$name  = false === $slash ? $path : substr( $path, $slash + 1 );
		$paths = array();
		$names = array();
		$base  = $name;
		while ( true ) {
			$dot = strrpos( $base, '.' );
			if ( false === $dot || 0 === $dot || ! in_array( strtolower( substr( $base, $dot + 1 ) ), self::IMAGE_EXTENSIONS, true ) ) {
				break;
			}
			$base = substr( $base, 0, $dot );
			if ( str_contains( $base, '.' ) ) {
				$paths[] = $dir . $base;
			}
			$names[] = $base;
		}
		$stems = array();
		foreach ( $names as $stem ) {
			$stems[] = $stem;
			$plain   = self::strip_suffixes( $stem );
			if ( $plain !== $stem ) {
				$stems[] = $plain;
			}
		}
		$stems = array_values( array_unique( array_filter( $stems, static fn( string $stem ): bool => '' !== $stem ) ) );
		return array(
			'paths' => array_values( array_unique( $paths ) ),
			'stems' => array_map( static fn( string $item ): string => $dir . $item, $stems ),
		);
	}

	/**
	 * Removes the suffixes WordPress and editors add to a file name: size (-300x200), -scaled, -rotated, -e1712345678.
	 *
	 * @param string $stem File name without extension.
	 */
	public static function strip_suffixes( string $stem ): string {
		do {
			$before = $stem;
			$stem   = (string) preg_replace( '~-(?:\d{1,5}x\d{1,5}|scaled|rotated|e\d{10,13})$~', '', $stem );
		} while ( $stem !== $before && '' !== $stem );
		return '' === $stem ? $before : $stem;
	}

	/**
	 * Class of an orphan file.
	 *
	 * - converted: another format of a registered image (photo.webp, photo.jpg.webp, photo-300x200.avif);
	 * - old_size: a resized copy in the original format that is no longer in the attachment metadata;
	 * - unrelated: nothing registered explains it.
	 *
	 * @param string      $path   Relative path of the orphan file.
	 * @param string|null $parent Registered path it was tied to, or null.
	 */
	public static function classify( string $path, ?string $parent ): string {
		if ( null === $parent || '' === $parent ) {
			return 'unrelated';
		}
		$name      = basename( $path );
		$extension = strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) );
		$inner     = strtolower( (string) pathinfo( (string) pathinfo( $name, PATHINFO_FILENAME ), PATHINFO_EXTENSION ) );
		$family    = static fn( string $ext ): string => in_array( $ext, array( 'jpg', 'jpeg', 'jpe' ), true ) ? 'jpg' : ( 'tiff' === $ext ? 'tif' : $ext );
		$parentExt = strtolower( (string) pathinfo( $parent, PATHINFO_EXTENSION ) );
		if ( in_array( $extension, self::CONVERTED_EXTENSIONS, true ) || in_array( $inner, self::IMAGE_EXTENSIONS, true ) || $family( $extension ) !== $family( $parentExt ) ) {
			return 'converted';
		}
		$stem = (string) pathinfo( $name, PATHINFO_FILENAME );
		return self::strip_suffixes( $stem ) !== $stem ? 'old_size' : 'converted';
	}
}
