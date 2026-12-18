<?php
if (!defined('ABSPATH')) exit;

/** Static public AI discovery documents. PHP 7.4+. */
final class PWE_System_AI_Discovery {
    private const ENABLED = 'pwe_system_ai_discovery_enabled';

    public static function init(): void {
        // Generation is handled by the PWE server cron.
    }

    private static function clean($value): string {
        if (!is_scalar($value)) return '';
        $value = html_entity_decode(wp_strip_all_tags((string) $value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $value = wp_strip_all_tags($value);
        return trim((string) preg_replace('/\s+/u', ' ', $value));
    }

    private static function date($value): string {
        if (!preg_match('~^(\d{4})[-/](\d{1,2})[-/](\d{1,2})(?:[ T]\d{2}:\d{2}(?::\d{2})?)?$~D', self::clean($value), $m)) return '';
        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]) : '';
    }

    private static function md(string $value): string {
        return str_replace(['\\', '[', ']', '<', '>', '*', '_', '`'], ['\\\\', '\\[', '\\]', '&lt;', '&gt;', '\\*', '\\_', '\\`'], $value);
    }

    private static function same_site(string $url, string $home): bool {
        $a = wp_parse_url($url); $b = wp_parse_url($home);
        return is_array($a) && is_array($b) && in_array($a['scheme'] ?? '', ['https','http'], true)
            && strtolower($a['host'] ?? '') === strtolower($b['host'] ?? '')
            && !isset($a['user'], $a['pass']) && !isset($a['user']) && !isset($a['pass']);
    }

    private static function public_page(int $id): bool {
        $p = get_post($id);
        return $p && $p->post_type === 'page' && $p->post_status === 'publish' && $p->post_password === ''
            && (string) get_post_meta($id, '_yoast_wpseo_meta-robots-noindex', true) !== '1'
            && !in_array('noindex', (array) get_post_meta($id, 'rank_math_robots', true), true);
    }

    private static function links(string $home): array {
        $paths = [
            'landing' => 'Oferta dla wystawców', 'zostan-wystawca' => 'Zostań wystawcą',
            'dla-wystawcow' => 'Dla wystawców', 'dla-odwiedzajacych' => 'Dla odwiedzających',
            'katalog-wystawcow' => 'Katalog wystawców', 'rejestracja' => 'Rejestracja odwiedzających',
            'bilety' => 'Bilety', 'wydarzenia' => 'Wydarzenia', 'konferencje' => 'Konferencje',
            'plan-targow' => 'Plan targów', 'dojazd' => 'Dojazd', 'kontakt' => 'Kontakt',
            'exhibitor-catalog' => 'Exhibitor catalog', 'registration' => 'Registration',
            'fair-plan' => 'Trade fair plan', 'tickets' => 'Tickets', 'events' => 'Events',
            'for-exhibitors' => 'For exhibitors', 'for-visitors' => 'For visitors',
        ];
        $result = [];
        $languages = apply_filters('wpml_active_languages', null, ['skip_missing' => 1]);
        foreach ($paths as $slug => $label) {
            $page = get_page_by_path($slug, OBJECT, 'page');
            if (!$page || !self::public_page((int) $page->ID)) continue;
            $ids = [(int) $page->ID];
            foreach (is_array($languages) ? $languages : [] as $code => $language) {
                $translated = apply_filters('wpml_object_id', $page->ID, 'page', false, $code);
                if ($translated) $ids[] = (int) $translated;
            }
            foreach (array_unique($ids) as $id) {
                if (!self::public_page($id)) continue;
                $url = get_permalink($id);
                if (!$url || !self::same_site($url, $home)) continue;
                $title = self::clean(get_post_field('post_title', $id));
                if (!$title || strpos($title, '[') !== false) $title = $label;
                $result[$url] = ['name' => $title, 'url' => $url, '@type' => $slug === 'katalog-wystawcow' || $slug === 'exhibitor-catalog' ? 'CollectionPage' : 'WebPage'];
            }
        }
        return array_values($result);
    }

    private static function statistics(array $fair, string $start): array {
        $out = [];
        foreach (['current', 'previous'] as $suffix) {
            $year = self::clean($fair['fair_year_' . $suffix] ?? '');
            if (!preg_match('/^\d{4}$/D', $year) || (int) $year >= (int) substr($start, 0, 4) || (int) $year < 1900) continue;
            foreach (['visitors' => 'Odwiedzający', 'exhibitors' => 'Wystawcy', 'countries' => 'Kraje', 'area' => 'Powierzchnia (m²)'] as $key => $label) {
                $number = preg_replace('/[\s\x{00a0}\x{202f}]/u', '', self::clean($fair['fair_' . $key . '_' . $suffix] ?? ''));
                if (preg_match('/^\d+$/D', $number) && (int) $number > 0) $out[$year][$label] = (int) $number;
            }
        }
        krsort($out);
        return $out;
    }

    public static function generate(): void {
        if (is_multisite() || !get_option(self::ENABLED, 1)) return;
        $home = trailingslashit((string) get_option('home'));
        $host = wp_parse_url($home, PHP_URL_HOST);
        // ABSPATH is the public root only on root-installed WordPress sites.
        if (!$host || trim((string) wp_parse_url($home, PHP_URL_PATH), '/') !== '' || !is_dir(ABSPATH) || !is_writable(ABSPATH)) return;
        if (!empty($_SERVER['DOCUMENT_ROOT']) && realpath($_SERVER['DOCUMENT_ROOT']) !== realpath(ABSPATH)) return;
        if (is_link(ABSPATH . '.pwe-ai-discovery.lock')) return;
        $lock = @fopen(ABSPATH . '.pwe-ai-discovery.lock', 'c');
        if (!$lock) return;
        if (!flock($lock, LOCK_EX | LOCK_NB)) { fclose($lock); return; }
        try {
            if (!function_exists('get_fair_data')) return;
            $fair = get_fair_data($host);
            if (!is_array($fair) || !$fair) return; // Do not overwrite with incomplete CAP data.
            $name = self::clean($fair['name_pl'] ?? '');
            $desc = self::clean($fair['desc_pl'] ?? '');
            $short = self::clean($fair['short_desc_pl'] ?? '');
            $start = self::date($fair['date_start'] ?? '');
            $end = self::date($fair['date_end'] ?? '');
            if (!$name || !$start || !$end || $end < $start) return;
            $edition = self::clean($fair['edition'] ?? '');
            $links = self::links($home);
            // Only published links are exported; no network probing and no raw CAP dump.
            $stats = self::statistics($fair, $start);
            $report_dir = ABSPATH . 'doc/Post_Report_Show/';
            foreach (glob($report_dir . '*.pdf') ?: [] as $file) {
                if (!is_file($file) || is_link($file) || !preg_match('/(?:^|[_-])(20\d{2})\.pdf$/i', basename($file), $match)) continue;
                if ((int) $match[1] >= (int) substr($start, 0, 4)) continue;
                $links[] = ['@type'=>'Report','name'=>'Raport potargowy ' . $match[1] . ' – ' . self::clean(basename($file)), 'url'=>$home.'doc/Post_Report_Show/'.rawurlencode(basename($file))];
            }
            if (is_file(ABSPATH . 'doc/logo-color.webp')) $logo = $home . 'doc/logo-color.webp';
            $organizer = ['@type'=>'Organization', 'name'=>'Ptak Warsaw Expo Sp. z o.o.', 'url'=>'https://warsawexpo.eu/'];
            $location = ['@type'=>'Place','name'=>'Ptak Warsaw Expo','address'=>['@type'=>'PostalAddress','streetAddress'=>'Al. Katowicka 62','addressLocality'=>'Nadarzyn','postalCode'=>'05-830','addressCountry'=>'PL']];
            $json = ['@context'=>'https://schema.org','@type'=>'ExhibitionEvent','@id'=>$home.'#event-'.$start,'name'=>$name,'url'=>$home,'startDate'=>$start,'endDate'=>$end,'organizer'=>$organizer,'location'=>$location,'eventAttendanceMode'=>'https://schema.org/OfflineEventAttendanceMode'];
            if ($desc || $short) $json['description'] = trim($desc . ' ' . $short);
            if ($links) $json['subjectOf'] = $links;
            if (isset($logo)) $json['image'] = $logo;
            $text = '# ' . self::md($name) . "\n\n> " . self::md($desc ?: ($short ?: 'Oficjalna strona wydarzenia targowego.')) . "\n\n";
            if ($short && $short !== $desc) $text .= self::md($short) . "\n\n";
            $text .= "Kluczowe informacje:\n\n- Termin: $start – $end\n- Miejsce: Ptak Warsaw Expo, Al. Katowicka 62, 05-830 Nadarzyn, Polska\n- Organizator: Ptak Warsaw Expo Sp. z o.o.\n";
            if ($edition) $text .= '- Edycja: ' . self::md($edition) . "\n";
            $english = self::clean($fair['name_en'] ?? '');
            if ($english && $english !== $name) { $text .= '- Nazwa EN: ' . self::md($english) . "\n"; $json['alternateName'] = $english; }
            foreach ($stats as $year => $values) {
                $text .= "\nStatystyki edycji $year (CAP):\n\n";
                $properties = [];
                foreach ($values as $label => $value) {
                    $text .= '- ' . $label . ': ' . $value . "\n";
                    $properties[] = ['@type'=>'PropertyValue','name'=>$label,'value'=>$value];
                }
                $json['subjectOf'][] = ['@type'=>'Dataset','name'=>'Statystyki edycji '.$year,'temporalCoverage'=>(string) $year,'creator'=>$organizer,'variableMeasured'=>$properties];
            }
            $text .= "\n## Oficjalne źródła\n\n- [Strona targów](" . $home . ")\n";
            foreach ($links as $link) $text .= '- [' . self::md($link['name']) . '](' . str_replace(['(',')',' '], ['%28','%29','%20'], $link['url']) . ")\n";
            $text .= "- [Ptak Warsaw Expo](https://warsawexpo.eu/): organizator i centrum targowe\n";
            if (is_file(ABSPATH . 'sitemap.xml')) $text .= "\n## Optional\n\n- [Mapa strony](" . $home . "sitemap.xml)\n";
            $encoded = wp_json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (!is_string($encoded) || !is_array(json_decode($encoded, true))) throw new RuntimeException('JSON encoding failed');
            self::save(ABSPATH . 'llms.txt', $text);
            self::save(ABSPATH . 'ai-catalog.json', $encoded . "\n");
        } catch (\Throwable $e) {
            error_log('[PWE AI Discovery] ' . $e->getMessage());
        } finally { flock($lock, LOCK_UN); fclose($lock); }
    }

    private static function save(string $path, string $content): void {
        if (is_link($path)) throw new RuntimeException('Refusing to overwrite symlink: ' . basename($path));
        if (is_file($path) && hash_file('sha256', $path) === hash('sha256', $content)) return;
        $tmp = tempnam(dirname($path), '.pwe-ai-');
        if (!$tmp) throw new RuntimeException('Cannot create temporary file');
        try {
            if (file_put_contents($tmp, $content) !== strlen($content) || !chmod($tmp, 0644) || !rename($tmp, $path)) throw new RuntimeException('Cannot save ' . basename($path));
        } finally { if (is_file($tmp)) @unlink($tmp); }
    }
}
