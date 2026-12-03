<?php
/**
 * Plugin Name:       Monomi – Update Risk Score
 * Description:       Scores the risk (0–100) of applying pending plugin updates on this site, with reasons, so you can decide the order and whether to test first. Uses the AI provider you configured in Settings > Connectors when available; works without AI using rule-based scoring.
 * Version:           0.9.1
 * Requires at least: 7.0
 * Requires PHP:      7.4
 * Author:            mt8
 * Author URI:        https://github.com/mt8
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       monomi
 * Domain Path:       /languages
 *
 * @package MT8\Monomi
 */

namespace MT8\Monomi;

defined( 'ABSPATH' ) || exit;

const VERSION     = '0.9.1';
const PLUGIN_FILE = __FILE__;

require_once __DIR__ . '/includes/autoload.php';

register_activation_hook( __FILE__, array( Plugin::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( Plugin::class, 'deactivate' ) );

add_action( 'plugins_loaded', array( Plugin::class, 'boot' ) );
