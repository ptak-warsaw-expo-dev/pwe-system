<?php

if (!defined('ABSPATH')) {
    exit;
}

final class PWE_System_SEO_Migration {

    private const OPTION_NAME = 'pwe_seo_homepage_migration_v1';

    public static function init(): void {
        add_action('admin_init', [self::class, 'migrate'], 99);
    }

    public static function migrate(): void {

        // Run only once per website.
        if (get_option(self::OPTION_NAME)) {
            return;
        }

        if (!current_user_can('manage_options')) {
            return;
        }

        // Required plugins and shortcodes.
        if (
            !defined('WPSEO_VERSION') ||
            !shortcode_exists('fair_meta_title') ||
            !shortcode_exists('fair_meta_desc')
        ) {
            return;
        }

        // Only static homepages.
        if (get_option('show_on_front') !== 'page') {
            return;
        }

        $homepage_id = (int) get_option('page_on_front');

        if (!$homepage_id) {
            return;
        }

        $page_ids = [$homepage_id];

        // Get all WPML homepage translations.
        if (has_filter('wpml_element_trid')) {

            $trid = apply_filters(
                'wpml_element_trid',
                null,
                $homepage_id,
                'post_page'
            );

            if (!$trid) {
                return;
            }

            $translations = apply_filters(
                'wpml_get_element_translations',
                null,
                $trid,
                'post_page'
            );

            if (empty($translations)) {
                return;
            }

            foreach ($translations as $translation) {
                if (!empty($translation->element_id)) {
                    $page_ids[] = (int) $translation->element_id;
                }
            }
        }

        $page_ids = array_unique($page_ids);

        $fields = [
            '_yoast_wpseo_title' => [
                'old' => '%%sc_pwe_trade_fair_desc%% %%sep%% %%sitename%% %%sc_pwe_trade_fair_year%%',
                'new' => '%%fair_meta_title%%',
            ],
            '_yoast_wpseo_metadesc' => [
                'old' => '%%sc_pwe_trade_fair_full_desc%%',
                'new' => '%%fair_meta_desc%%',
            ],
        ];

        $changes = [];
        $errors = [];

        foreach ($page_ids as $page_id) {

            if (
                get_post_type($page_id) !== 'page' ||
                get_post_status($page_id) !== 'publish'
            ) {
                continue;
            }

            foreach ($fields as $meta_key => $values) {

                $current = trim((string) get_post_meta(
                    $page_id,
                    $meta_key,
                    true
                ));

                // Preserve custom SEO settings.
                if ($current !== '' && $current !== $values['old']) {
                    continue;
                }

                update_post_meta(
                    $page_id,
                    $meta_key,
                    $values['new']
                );

                if (get_post_meta($page_id, $meta_key, true) !== $values['new']) {
                    $errors[] = [
                        'page_id' => $page_id,
                        'field' => $meta_key,
                    ];

                    continue;
                }

                $changes[] = [
                    'page_id' => $page_id,
                    'field' => $meta_key,
                    'old' => $current,
                    'new' => $values['new'],
                ];
            }
        }

        // Clear WP Rocket cache after changes.
        if (!empty($changes) && function_exists('rocket_clean_domain')) {
            rocket_clean_domain();
        }

        // Retry on the next admin visit if any update failed.
        if (!empty($errors)) {
            return;
        }

        // Save migration status.
        update_option(self::OPTION_NAME, [
            'date' => current_time('mysql'),
            'pages' => $page_ids,
            'changes' => $changes,
            'total_changes' => count($changes),
        ], false);
    }
}