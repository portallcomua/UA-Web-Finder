<?php
/*
Plugin Name: UA Web Finder 2.7.6
Description: Пошук сайтів за CMS, збір контактів із публічних сторінок, списки, кампанії та керування відписками.
Version: 2.7.6
Requires at least: 5.8
Requires PHP: 7.4
Author: UAServer
Text Domain: ua-web-finder
*/

if (!defined('ABSPATH')) {
    exit;
}

// Версія плагіна та шляхи до його файлів.
define('CMSF_VERSION', '2.7.6');
define('CMSF_DIR', plugin_dir_path(__FILE__));
define('CMSF_URL', plugin_dir_url(__FILE__));

// Підключаємо основні модулі.
require_once CMSF_DIR . 'includes/db.php';
require_once CMSF_DIR . 'includes/detector.php';
require_once CMSF_DIR . 'includes/discover.php';
require_once CMSF_DIR . 'includes/smtp.php';
require_once CMSF_DIR . 'includes/mailer.php';
require_once CMSF_DIR . 'includes/ajax.php';
require_once CMSF_DIR . 'includes/admin.php';
require_once CMSF_DIR . 'includes/pro.php';
require_once CMSF_DIR . 'includes/i18n.php';

// Підключаємо модуль збору контактів.
require_once CMSF_DIR . 'includes/contacts.php';


/* ---------------------------------------------------------
 * ПЕРЕВІРКА НАЯВНОСТІ ТАБЛИЦЬ КОНТАКТНОГО МОДУЛЯ
 * --------------------------------------------------------- */

/**
 * Перевіряє, чи існують усі п'ять таблиць контактного модуля.
 */
function cmsf_contacts_tables_exist() {
    global $wpdb;

    $table_names = [
        'lists',
        'contacts',
        'blacklist',
        'campaigns',
        'recipients'
    ];

    foreach ($table_names as $name) {

        $table = $wpdb->prefix . 'cmsfc_' . $name;

        // Перевіряємо реальну наявність таблиці в базі даних.
        $found = $wpdb->get_var(
            $wpdb->prepare(
                'SHOW TABLES LIKE %s',
                $wpdb->esc_like($table)
            )
        );

        if ($found !== $table) {
            return false;
        }
    }

    return true;
}


/* ---------------------------------------------------------
 * АВТОМАТИЧНЕ ВСТАНОВЛЕННЯ ТАБЛИЦЬ
 * --------------------------------------------------------- */

/**
 * Створює відсутні таблиці або оновлює їхню структуру.
 *
 * Не покладається тільки на записану версію бази:
 * перевіряє, чи таблиці дійсно існують.
 */
function cmsf_contacts_maybe_install() {

    if (!function_exists('cmsf_contacts_install')) {
        return;
    }

    $installed_version = get_option('cmsf_contacts_db_version', '');

    $tables_exist = cmsf_contacts_tables_exist();

    // Якщо версія застаріла або таблиць немає —
    // запускаємо встановлення повторно.
    if ($installed_version !== '1.1' || !$tables_exist) {

        cmsf_contacts_install();

        // Записуємо версію лише після успішної перевірки.
        if (cmsf_contacts_tables_exist()) {

            update_option(
                'cmsf_contacts_db_version',
                '1.1',
                false
            );

        }
    }
}


/* ---------------------------------------------------------
 * АКТИВАЦІЯ ПЛАГІНА
 * --------------------------------------------------------- */

register_activation_hook(__FILE__, function () {

    // Створюємо основні таблиці CMS Web Finder.
    cmsf_install();

    // Створюємо таблиці збору контактів.
    cmsf_contacts_maybe_install();

});


/* ---------------------------------------------------------
 * АВТОМАТИЧНА ПЕРЕВІРКА ПІСЛЯ ОНОВЛЕННЯ
 * --------------------------------------------------------- */

add_action('plugins_loaded', function () {

    // Оновлюємо основну базу, якщо змінилася версія плагіна.
    if (get_option('cmsf_db_version') !== CMSF_VERSION) {

        cmsf_install();

    }

    // Перевіряємо таблиці контактного модуля.
    // Якщо таблиці відсутні, створюємо їх повторно.
    cmsf_contacts_maybe_install();

});


/**
 * GitHub release updater.
 * Publishes updates only when a GitHub Release exists for this repository.
 */
function cmsf_github_release_info($force = false) {
    $cached = get_transient('cmsf_github_release_v4');
    if (!$force && is_array($cached)) return $cached;

    $response = wp_remote_get('https://api.github.com/repos/portallcomua/UA-Web-Finder/releases/latest', [
        'timeout' => 8,
        'headers' => [
            'Accept' => 'application/vnd.github+json',
            'User-Agent' => 'UA-Web-Finder-WordPress-Updater'
        ]
    ]);
    if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
        return is_array($cached) ? $cached : [];
    }

    $release = json_decode(wp_remote_retrieve_body($response), true);
    if (!is_array($release) || !empty($release['draft']) || !empty($release['prerelease'])) return [];

    $tag = ltrim((string)($release['tag_name'] ?? ''), 'v');
    $package = '';
    foreach ((array)($release['assets'] ?? []) as $asset) {
        if (!empty($asset['name']) && $asset['name'] === 'ua-web-finder.zip' && !empty($asset['browser_download_url'])) {
            $package = esc_url_raw($asset['browser_download_url']);
            break;
        }
    }
    // Never use the repository zipball: it has a different root folder and breaks in-place WordPress updates.

    $data = [
        'version' => $tag,
        'package' => $package,
        'url' => esc_url_raw($release['html_url'] ?? ''),
        'requires' => '5.8',
        'tested' => '6.8',
        'requires_php' => '7.4',
    ];
    set_transient('cmsf_github_release_v4', $data, 6 * HOUR_IN_SECONDS);
    return $data;
}

add_filter('pre_set_site_transient_update_plugins', function ($transient) {
    if (!is_object($transient) || empty($transient->checked)) return $transient;
    $plugin_file = plugin_basename(__FILE__);
    if (empty($transient->checked[$plugin_file])) return $transient;

    $release = cmsf_github_release_info();
    if (empty($release['version']) || empty($release['package'])) return $transient;
    if (version_compare($release['version'], CMSF_VERSION, '<=')) return $transient;

    $transient->response[$plugin_file] = (object)[
        'slug' => 'cms-web-finder',
        'plugin' => $plugin_file,
        'new_version' => $release['version'],
        'url' => $release['url'],
        'package' => $release['package'],
        'requires' => $release['requires'],
        'tested' => $release['tested'],
        'requires_php' => $release['requires_php'],
    ];
    return $transient;
});

/**
 * Refresh the WordPress plugin update transient when the Plugins screen is opened.
 * Throttled to avoid repeated GitHub API requests during admin navigation.
 */
add_action('load-plugins.php', function () {
    if (!current_user_can('update_plugins')) return;
    if (get_transient('cmsf_updater_admin_refresh')) return;
    delete_site_transient('update_plugins');
    // Also clear the release metadata cache; otherwise a newly published
    // GitHub Release can remain invisible for up to six hours.
    delete_transient('cmsf_github_release_v4');
    set_transient('cmsf_updater_admin_refresh', 1, 15 * MINUTE_IN_SECONDS);
    if (function_exists('wp_update_plugins')) {
        wp_update_plugins();
    }
});

add_filter('plugins_api', function ($result, $action, $args) {
    if ($action !== 'plugin_information' || empty($args->slug) || $args->slug !== 'cms-web-finder') return $result;
    $release = cmsf_github_release_info();
    if (empty($release['version'])) return $result;
    return (object)[
        'name' => 'UA Web Finder',
        'slug' => 'cms-web-finder',
        'version' => $release['version'],
        'author' => 'UAServer',
        'homepage' => 'https://github.com/portallcomua/UA-Web-Finder',
        'download_link' => $release['package'] ?? '',
        'sections' => ['description' => 'Пошук українських сайтів, визначення CMS та збір контактів.'],
    ];
}, 10, 3);


/**
 * Show UA Project Manager's configured project footer and active advertising banner.
 * The standalone build remains fully usable when Project Manager is not installed.
 */
add_action('admin_footer', function () {
    $page = sanitize_key(wp_unslash($_GET['page'] ?? ''));
    if (!in_array($page, array('cms-checker','cmsf-import','cmsf-lists','cmsf-templates','cmsf-settings','cmsf-contacts'), true)) return;
    if (!class_exists('UAPM_Projects') || !class_exists('UAPM_Advertising')) return;

    $projects = UAPM_Projects::get_all(array('search'=>'Web Finder','limit'=>20,'orderby'=>'name','order'=>'ASC'));
    $project = null;
    foreach ((array)$projects as $candidate) {
        if (!empty($candidate->slug) && (stripos((string)($candidate->name ?? ''), 'Web Finder') !== false || stripos((string)$candidate->slug, 'web-finder') !== false)) {
            $project = $candidate;
            break;
        }
    }
    if (!$project) return;

    $slug = sanitize_title($project->slug);
    $html = do_shortcode('[uapm_project_display project="' . esc_attr($slug) . '"]' . '[uapm_ad project="' . esc_attr($slug) . '"]');
    if (trim($html) === '') return;
    echo '<div class="wrap" style="margin:18px 20px 24px 0;padding:14px 18px;background:#fff;border:1px solid #dcdcde;border-radius:6px">' . wp_kses_post($html) . '</div>';
}, 99);
