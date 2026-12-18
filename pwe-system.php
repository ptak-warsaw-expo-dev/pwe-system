<?php
/**
 * Plugin Name: PWE System
 * Plugin URI: https://github.com/ptak-warsaw-expo-dev/pwe-system
 * Description: Central system for PWE tools and modules, including administration, integrations, data management and automation.
 * Version: 1.2.5
 * Requires PHP: 7.4
 * Author: PWE Web Developers
 * Co-author: Anton Melnychuk, Piotr Krupniewski, Jakub Choła
 * Author URI: https://github.com/ptak-warsaw-expo-dev
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Update URI: https://github.com/ptak-warsaw-expo-dev/pwe-system/releases/latest
 * Text Domain: pwe-system
 */

if (!defined('ABSPATH')) {
    exit;
}

define('PWE_SYSTEM_VERSION', '1.2.5');
define('PWE_SYSTEM_FILE', __FILE__);
define('PWE_SYSTEM_PATH', plugin_dir_path(__FILE__));
define('PWE_SYSTEM_URL', plugin_dir_url(__FILE__));

if (!defined('PWE_LANG')) {
    define('PWE_LANG', substr(determine_locale(), 0, 2));
}

require_once PWE_SYSTEM_PATH . 'core/class-pwe-system-functions.php';
require_once PWE_SYSTEM_PATH . 'core/class-pwe-system.php';

require_once PWE_SYSTEM_PATH . 'core/class-pwe-system-updater.php';
require_once PWE_SYSTEM_PATH . 'api/plugins-info/handler.php';

new PWE_System_Updater();

register_activation_hook(__FILE__, ['PWE_System', 'activate']);
add_action('plugins_loaded', ['PWE_System', 'init'], 20);








// BEGIN TEMPORARY: One-time gallery replacement. <-------------------------------------------------------------<
add_action('wp_loaded', static function (): void {
    $option = 'pwe_system_gallery_replacement_done_v1';

    // Skip all further checks after successful completion.
    if (get_option($option) === '1') {
        return;
    }

    // Run only during regular frontend requests.
    if (
        is_admin()
        || wp_doing_ajax()
        || wp_doing_cron()
        || (defined('WP_CLI') && WP_CLI)
        || (defined('REST_REQUEST') && REST_REQUEST)
        || (defined('XMLRPC_REQUEST') && XMLRPC_REQUEST)
    ) {
        return;
    }

    // Wait until the replacement module and gallery shortcode are available.
    if (
        !class_exists('PWE_System_Replace_Content_Config')
        || !class_exists('PWE_System_Replace_Content_Service')
        || !shortcode_exists('pwe-elements-auto-switch-page-gallery')
    ) {
        return;
    }

    global $wpdb;

    $lock_name = 'pwe_auto_gallery_' . md5(DB_NAME . '|' . $wpdb->prefix);
    $locked = false;

    try {
        // Prevent simultaneous requests from running the same migration.
        $acquired = $wpdb->get_var(
            $wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock_name)
        );

        if ((string) $acquired !== '1') {
            return;
        }

        $locked = true;

        // Read directly in case another request has just completed the migration.
        $completed = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT option_value
                 FROM {$wpdb->options}
                 WHERE option_name = %s",
                $option
            )
        );

        if ((string) $completed === '1') {
            return;
        }

        // Select only gallery entries from the replacement map.
        $map = array_filter(
            PWE_System_Replace_Content_Config::get_map(),
            static function ($content): bool {
                return $content === '[pwe-elements-auto-switch-page-gallery]';
            }
        );

        if (empty($map)) {
            return;
        }

        // Update only non-compliant pages, including their WPML translations.
        $plan = PWE_System_Replace_Content_Service::build_plan($map);
        $result = PWE_System_Replace_Content_Service::execute($plan);

        foreach ((array) ($result['errors'] ?? []) as $error) {
            error_log(
                '[PWE System] Automatic gallery replacement: ' . (string) $error
            );
        }

        // Mark completed only when all pages were processed successfully.
        if (empty($result['failed']) && empty($result['errors'])) {
            update_option($option, '1', true);
        }
    } catch (Throwable $error) {
        error_log(
            '[PWE System] Automatic gallery replacement failed: '
            . $error->getMessage()
        );
    } finally {
        if ($locked) {
            $wpdb->get_var(
                $wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock_name)
            );
        }
    }
}, 31);
// END TEMPORARY: One-time gallery replacement. <-------------------------------------------------------------<