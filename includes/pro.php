<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * UA Pay Box license integration.
 * Only the canonical service slug and this installation's domain are sent.
 */
function cmsf_paybox_domain() {
    $host = wp_parse_url(home_url('/'), PHP_URL_HOST);
    $host = strtolower(trim((string) $host));
    $host = preg_replace('/^www\./i', '', $host);
    return rtrim(sanitize_text_field($host), '.');
}

/**
 * Return cached/live Pay Box status.
 * A confirmed active license remains usable for up to 24 hours during a
 * temporary central-server outage; new activations/revocations use short cache.
 */
function cmsf_paybox_license_status($force = false) {
    $domain = cmsf_paybox_domain();
    if ($domain === '') {
        return array('valid' => false, 'status' => 'invalid_domain', 'checked_at' => time(), 'stale' => false);
    }

    $cache_key = 'cmsf_paybox_license_' . md5($domain);
    $cached = get_transient($cache_key);
    if (!$force && is_array($cached) && !empty($cached['checked_at']) && (time() - (int) $cached['checked_at']) < 10 * MINUTE_IN_SECONDS) {
        return $cached;
    }

    $url = add_query_arg(
        array('service' => 'ua-web-finder', 'domain' => $domain),
        'https://uaserver.pp.ua/wp-json/upb/v1/license/status'
    );

    $response = wp_remote_get($url, array(
        'timeout' => 8,
        'redirection' => 0,
        'limit_response_size' => 16384,
        'headers' => array(
            'Accept' => 'application/json',
            'User-Agent' => 'UA-Web-Finder/' . (defined('CMSF_VERSION') ? CMSF_VERSION : 'unknown'),
        ),
    ));

    if (is_wp_error($response) || 200 !== (int) wp_remote_retrieve_response_code($response)) {
        if (is_array($cached) && !empty($cached['valid']) && !empty($cached['checked_at']) && (time() - (int) $cached['checked_at']) <= DAY_IN_SECONDS) {
            $cached['stale'] = true;
            set_transient($cache_key, $cached, 5 * MINUTE_IN_SECONDS);
            return $cached;
        }
        $failure = array('valid' => false, 'status' => 'unavailable', 'checked_at' => time(), 'stale' => false);
        set_transient($cache_key, $failure, MINUTE_IN_SECONDS);
        return $failure;
    }

    $data = json_decode(wp_remote_retrieve_body($response), true);
    if (!is_array($data) || !array_key_exists('valid', $data)) {
        $failure = array('valid' => false, 'status' => 'invalid_response', 'checked_at' => time(), 'stale' => false);
        set_transient($cache_key, $failure, MINUTE_IN_SECONDS);
        return $failure;
    }

    $status = sanitize_key((string) ($data['status'] ?? ''));
    $valid = !empty($data['valid']) && ($status === '' || $status === 'active');
    $result = array(
        'valid' => $valid,
        'status' => $status !== '' ? $status : ($valid ? 'active' : 'inactive'),
        'environment' => sanitize_key((string) ($data['environment'] ?? '')),
        'expires' => absint($data['expires'] ?? 0),
        'method' => sanitize_key((string) ($data['method'] ?? 'domain')),
        'checked_at' => time(),
        'stale' => false,
    );

    set_transient($cache_key, $result, $valid ? 10 * MINUTE_IN_SECONDS : 3 * MINUTE_IN_SECONDS);
    return $result;
}

/** Force a fresh central check from the WordPress admin. */
add_action('admin_init', function () {
    if (!isset($_GET['cmsf_refresh_license']) || !current_user_can('manage_options')) {
        return;
    }
    $nonce = sanitize_text_field(wp_unslash($_GET['cmsf_refresh_license']));
    if (!wp_verify_nonce($nonce, 'cmsf_refresh_license')) {
        return;
    }
    $domain = cmsf_paybox_domain();
    if ($domain !== '') {
        delete_transient('cmsf_paybox_license_' . md5($domain));
    }
    wp_safe_redirect(remove_query_arg('cmsf_refresh_license'));
    exit;
}, 20);

function cmsf_pro_is_active($force = false) {
    $status = cmsf_paybox_license_status($force);
    return !empty($status['valid']);
}

/** Compatibility helper used by AJAX guards; the former trial is retired. */
function cmsf_feature_access_allowed() {
    return cmsf_pro_is_active();
}

/** Keep saved data readable; gate only paid resource-consuming actions. */
function cmsf_license_blocks_action($action) {
    if (cmsf_feature_access_allowed()) {
        return false;
    }
    $blocked = array(
        'list_create', 'add_domains', 'zone_step', 'zone_take', 'search',
        'inspect', 'next_queued', 'send', 'requeue', 'row_failed',
        'cmsfc_start', 'cmsfc_start_batch', 'cmsfc_step',
        'cmsfc_campaign_start', 'cmsfc_campaign_step',
    );
    return in_array((string) $action, $blocked, true);
}

/** Show license status on UA Web Finder screens only. */
add_action('admin_notices', function () {
    if (
        !is_admin() ||
        empty($_GET['page']) ||
        !in_array(sanitize_key(wp_unslash($_GET['page'])), array('cms-checker', 'cmsf-import', 'cmsf-lists', 'cmsf-templates', 'cmsf-settings', 'cmsf-contacts'), true) ||
        cmsf_pro_is_active()
    ) {
        return;
    }

    $status = cmsf_paybox_license_status();
    $page = sanitize_key(wp_unslash($_GET['page']));
    $refresh_url = add_query_arg(
        'cmsf_refresh_license',
        wp_create_nonce('cmsf_refresh_license'),
        admin_url('admin.php?page=' . $page)
    );

    if (in_array($status['status'] ?? '', array('unavailable', 'invalid_response'), true)) {
        $message = 'Не вдалося перевірити ліцензію на UA Pay Box. Перевірте доступність uaserver.pp.ua та повторіть перевірку.';
    } else {
        $message = 'Для запуску пошуку, перевірок, збору контактів і розсилок потрібна активна ліцензія UA Web Finder Pro.';
    }

    echo '<div class="notice notice-warning"><p><strong>UA Web Finder:</strong> ' . esc_html($message) . ' <a href="' . esc_url($refresh_url) . '">Перевірити ліцензію</a></p></div>';
});

/** Redirect old bookmarks away from the retired local activation screen. */
add_action('admin_init', function () {
    if (is_admin() && isset($_GET['page']) && sanitize_key(wp_unslash($_GET['page'])) === 'cmsf-pro' && current_user_can('manage_options')) {
        wp_safe_redirect(admin_url('admin.php?page=cms-checker'));
        exit;
    }
}, 1);
