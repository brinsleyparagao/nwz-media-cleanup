<?php
/**
 * Plugin Name:       NIBWOZ Media Cleanup
 * Plugin URI:        https://github.com/brinsleyparagao/nwz-media-cleanup
 * Description:       Finds orphan files in the uploads folder, such as copies left by removed image converters, and removes them safely through a quarantine.
 * Version:           1.2.0
 * Requires at least: 7.0
 * Requires PHP:      8.3
 * Author:            Brinsley Aragão / NIBWOZ
 * Author URI:        https://nibwoz.com/sobre/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       nibwoz-media-cleanup
 * Domain Path:       /languages
 *
 * @package NIBWOZ\MediaCleanup
 */

namespace NIBWOZ\MediaCleanup;

defined( 'ABSPATH' ) || exit;

const VERSION = '1.2.0';
const FILE    = __FILE__;

require_once __DIR__ . '/includes/Core.php';
require_once __DIR__ . '/includes/Matcher.php';
require_once __DIR__ . '/includes/Scanner.php';
require_once __DIR__ . '/includes/Diagnostics.php';
require_once __DIR__ . '/includes/Quarantine.php';
require_once __DIR__ . '/includes/Thumbs.php';
require_once __DIR__ . '/includes/Admin.php';

register_activation_hook( FILE, array( Core::class, 'activate' ) );
register_deactivation_hook( FILE, array( Core::class, 'deactivate' ) );
add_action( 'init', array( Core::class, 'boot' ) );
