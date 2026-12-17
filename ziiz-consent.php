<?php
/**
 * Plugin Name: ZiiZ Consent
 * Plugin URI: https://ziiz.app/consent
 * Description: Connects WordPress to ZiiZ Consent: puts the cookie banner script first in <head>, blocks tracking until consent, adds shortcodes for the cookie policy page.
 * Version: 1.0.0
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * Author: Ziiz
 * Author URI: https://ziiz.app
 * License: GPL-2.0-or-later
 * Text Domain: ziiz-consent
 */

if (!defined('ABSPATH')) {
    exit;
}

final class ZiizConsent {
    public const OPTION_KEY = 'ziiz_consent_settings';
    public const DEFAULT_URL = 'https://api.consent.ziiz.app';
    private const MENU_SLUG = 'ziiz-consent';
    private const SAVE_ACTION = 'ziiz_consent_save_settings';
    private const TEST_ACTION = 'ziiz_consent_test_connection';
    private const NONCE_ACTION = 'ziiz_consent_save';
    private const NOTICE_TRANSIENT_PREFIX = 'ziiz_consent_notice_';
    private const CATEGORIES = ['analytics', 'marketing', 'preferences', 'necessary'];

    /**
     * Well-known tracking scripts. A <script src> in the page HTML is fetched by the browser before any script can stop it,
     * so these are printed as type="text/plain" (inert) and only run after consent for the category.
     * Google Tag Manager's container (gtm.js) is NOT listed: it reads Consent Mode and holds its own tags back.
     */
    private const KNOWN_TRACKERS = [
        ['googletagmanager.com', '/gtag/js', 'analytics'],
        ['google-analytics.com', '', 'analytics'],
        ['clarity.ms', '', 'analytics'],
        ['hotjar.com', '', 'analytics'],
        ['connect.facebook.net', '', 'marketing'],
        ['googleadservices.com', '', 'marketing'],
        ['googlesyndication.com', '', 'marketing'],
        ['doubleclick.net', '', 'marketing'],
        ['snap.licdn.com', '', 'marketing'],
        ['analytics.tiktok.com', '', 'marketing'],
    ];

    /** Other consent plugins: two banners at once break both, so the admin is warned. */
    private const CONFLICTS = [
        'complianz-gdpr/complianz-gpl.php' => 'Complianz',
        'complianz-gdpr-premium/complianz-gpl-premium.php' => 'Complianz Premium',
        'cookie-law-info/cookie-law-info.php' => 'CookieYes',
        'cookie-notice/cookie-notice.php' => 'Cookie Notice',
        'borlabs-cookie/borlabs-cookie.php' => 'Borlabs Cookie',
        'real-cookie-banner/index.php' => 'Real Cookie Banner',
        'gdpr-cookie-compliance/moove-gdpr.php' => 'GDPR Cookie Compliance',
        'cookiebot/cookiebot.php' => 'Cookiebot',
        'iubenda-cookie-law-solution/iubenda_cookie_solution.php' => 'iubenda',
    ];

    public function __construct() {
        add_action('admin_menu', [$this, 'registerMenu']);
        add_action('admin_post_' . self::SAVE_ACTION, [$this, 'handleSettingsSave']);
        add_action('admin_post_' . self::TEST_ACTION, [$this, 'handleTestConnection']);
        add_action('admin_notices', [$this, 'renderAdminNotice']);
        add_filter('plugin_action_links_' . plugin_basename(__FILE__), [$this, 'actionLinks']);
        // Priority 0: before wp_enqueue_scripts / wp_print_scripts (priority 1) and before every plugin's tracking code (10 and later).
        // The theme prints <meta charset> before wp_head(), so this is the first script after it.
        add_action('wp_head', [$this, 'injectSnippet'], 0);
        add_filter('script_loader_tag', [$this, 'markManagedScripts'], 10, 3);
        add_shortcode('ziiz_declaration', [$this, 'shortcodeDeclaration']);
        add_shortcode('ziiz_settings_link', [$this, 'shortcodeSettingsLink']);
    }

    /* ------------------------------------------------------------ lifecycle */

    public static function activate($networkWide): void {
        if (is_multisite() && $networkWide) {
            foreach (get_sites(['fields' => 'ids']) as $siteId) {
                switch_to_blog((int) $siteId);
                self::ensureDefaultSettings();
                restore_current_blog();
            }
            return;
        }
        self::ensureDefaultSettings();
    }

    public static function defaults(): array {
        return [
            'cmp_url' => self::DEFAULT_URL,
            'site_id' => '',
            'record_path' => '1',
            'auto_block' => '1',
            'pinned_src' => '',
            'pinned_integrity' => '',
            'managed_scripts' => '',
        ];
    }

    public static function ensureDefaultSettings(): void {
        if (get_option(self::OPTION_KEY) === false) {
            add_option(self::OPTION_KEY, self::defaults(), '', false);
        }
    }

    public function actionLinks(array $links): array {
        array_unshift($links, '<a href="' . esc_url(admin_url('options-general.php?page=' . self::MENU_SLUG)) . '">' . esc_html__('Settings', 'ziiz-consent') . '</a>');
        return $links;
    }

    /* ----------------------------------------------------------- front end */

    private function shouldOutput(): bool {
        if (is_admin() || is_feed() || is_customize_preview() || wp_doing_ajax() || (defined('REST_REQUEST') && REST_REQUEST)) {
            return false;
        }
        // Page-builder editors load the front end inside an iframe: no banner there.
        foreach (['elementor-preview', 'et_fb', 'fl_builder', 'brizy-edit', 'ct_builder', 'vc_editable'] as $param) {
            if (isset($_GET[$param])) { // phpcs:ignore WordPress.Security.NonceVerification
                return false;
            }
        }
        return true;
    }

    public function injectSnippet(): void {
        if (!$this->shouldOutput()) {
            return;
        }
        $s = $this->getSettings();
        if (!$this->isConfigured($s)) {
            return;
        }

        // Synchronous on purpose (no async / defer): blocking and Google Consent Mode must run before other scripts.
        // Printed directly at wp_head priority 0 rather than enqueued, so it comes before every enqueued script.
        wp_print_script_tag($this->scriptAttributes($s));
    }

    /** Attributes of the banner script tag; also shown on the settings page. */
    private function scriptAttributes(array $s): array {
        $pinned = $s['pinned_src'] !== '' && $s['pinned_integrity'] !== '';
        $attributes = ['src' => esc_url($pinned ? $s['pinned_src'] : trailingslashit($s['cmp_url']) . 'sdk.js')];
        if ($pinned) {
            $attributes['integrity'] = $s['pinned_integrity'];
            $attributes['crossorigin'] = 'anonymous';
        }
        $attributes['data-site-id'] = $s['site_id'];
        if ($s['record_path'] !== '1') {
            $attributes['data-record-path'] = 'false';
        }
        return $attributes;
    }

    /**
     * Settings -> "Scripts to hold back": one "script handle = category" per line. Scripts registered with wp_enqueue_script()
     * under these handles are printed as type="text/plain" and only run after consent for that category.
     */
    public function markManagedScripts(string $tag, string $handle, string $src = ''): string {
        if (is_admin()) {
            return $tag;
        }
        $s = $this->getSettings();
        if (!$this->isConfigured($s) || strpos($tag, 'data-cmp-category') !== false) {
            return $tag;
        }
        $map = $this->parseManaged($s['managed_scripts']);
        $category = $map[$handle] ?? null;
        if ($category === null && $s['auto_block'] === '1') {
            $category = $this->knownTrackerCategory($src);
        }
        if ($category === null) {
            return $tag;
        }
        $tag = preg_replace('/\stype=(["\'])[^"\']*\1/i', '', $tag, 1) ?? $tag;
        return preg_replace('/<script\b/i', '<script type="text/plain" data-cmp-category="' . esc_attr($category) . '"', $tag, 1) ?? $tag;
    }

    private function knownTrackerCategory(string $src): ?string {
        $parts = wp_parse_url($src);
        $host = strtolower((string) ($parts['host'] ?? ''));
        $path = strtolower((string) ($parts['path'] ?? ''));
        if ($host === '') {
            return null;
        }
        foreach (self::KNOWN_TRACKERS as [$trackerHost, $trackerPath, $category]) {
            if (($host === $trackerHost || substr($host, -strlen('.' . $trackerHost)) === '.' . $trackerHost) && strpos($path, $trackerPath) === 0) {
                return $category;
            }
        }
        return null;
    }

    public function shortcodeDeclaration($atts): string {
        $atts = shortcode_atts(['mode' => 'all'], is_array($atts) ? $atts : [], 'ziiz_declaration');
        $mode = in_array($atts['mode'], ['all', 'table', 'status'], true) ? $atts['mode'] : 'all';
        return '<div data-cmp-declaration' . ($mode === 'all' ? '' : '="' . esc_attr($mode) . '"') . '></div>';
    }

    public function shortcodeSettingsLink($atts, $content = ''): string {
        $label = trim((string) $content) !== '' ? $content : __('Cookie settings', 'ziiz-consent');
        return '<a href="#cmp-settings" data-cmp-open>' . esc_html(wp_strip_all_tags($label)) . '</a>';
    }

    /* ---------------------------------------------------------------- admin */

    public function registerMenu(): void {
        add_options_page(
            __('ZiiZ Consent', 'ziiz-consent'),
            __('ZiiZ Consent', 'ziiz-consent'),
            'manage_options',
            self::MENU_SLUG,
            [$this, 'renderSettingsPage']
        );
    }

    private function activeConflicts(): array {
        if (!function_exists('is_plugin_active')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $found = [];
        foreach (self::CONFLICTS as $file => $name) {
            if (is_plugin_active($file)) {
                $found[] = $name;
            }
        }
        return $found;
    }

    public function renderSettingsPage(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to manage these settings.', 'ziiz-consent'));
        }
        $s = $this->getSettings();
        $conflicts = $this->activeConflicts();
        ?>
        <div class="wrap">
            <h1><?php echo esc_html__('ZiiZ Consent', 'ziiz-consent'); ?></h1>

            <?php if ($conflicts) : ?>
                <div class="notice notice-warning inline"><p>
                    <?php
                    printf(
                        /* translators: %s: list of plugin names */
                        esc_html__('Another consent plugin is active (%s). Two banners at once break both: deactivate the other one.', 'ziiz-consent'),
                        esc_html(implode(', ', $conflicts))
                    );
                    ?>
                </p></div>
            <?php endif; ?>

            <ol>
                <li>
                    <?php
                    printf(
                        /* translators: %s: link to the sign-up page */
                        esc_html__('Create a free ZiiZ Consent account and add this website there: %s', 'ziiz-consent'),
                        '<a href="https://consent.ziiz.app/signup" target="_blank" rel="noopener">consent.ziiz.app/signup</a>'
                    );
                    ?>
                </li>
                <li><?php echo esc_html__('In the ZiiZ Consent console (consent.ziiz.app) open your site and copy the Site ID (or the whole code) from the setup guide.', 'ziiz-consent'); ?></li>
                <li><?php echo esc_html__('Paste it below and save. The banner script is then added as the first script in <head>.', 'ziiz-consent'); ?></li>
                <li><?php echo esc_html__('Press "Test connection". Publish the site in the console if the test says it is not published yet.', 'ziiz-consent'); ?></li>
                <li><?php echo esc_html__('On your cookie policy page add the shortcode [ziiz_declaration]; link to the settings with [ziiz_settings_link].', 'ziiz-consent'); ?></li>
            </ol>

            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="<?php echo esc_attr(self::SAVE_ACTION); ?>" />
                <?php wp_nonce_field(self::NONCE_ACTION); ?>

                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="site_id"><?php echo esc_html__('Site ID', 'ziiz-consent'); ?></label></th>
                        <td>
                            <input name="site_id" id="site_id" class="regular-text code" type="text" required placeholder="00000000-0000-0000-0000-000000000000" value="<?php echo esc_attr($s['site_id']); ?>" />
                            <p class="description"><?php echo esc_html__('In the console: your site, "Setup guide" or "Installation". Paste the Site ID, or simply the whole code from there: the plugin takes the ID out of it.', 'ziiz-consent'); ?></p>
                        </td>
                    </tr>
                </table>

                <details<?php echo $this->hasAdvancedChanges($s) ? ' open' : ''; // phpcs:ignore WordPress.Security.EscapeOutput -- fixed string. ?> style="margin:8px 0 16px">
                    <summary style="cursor:pointer;font-weight:600"><?php echo esc_html__('Advanced settings', 'ziiz-consent'); ?></summary>
                    <p class="description"><?php echo esc_html__('Most websites need nothing here: the defaults are the recommended setup.', 'ziiz-consent'); ?></p>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="cmp_url"><?php echo esc_html__('Consent manager address', 'ziiz-consent'); ?></label></th>
                        <td>
                            <input name="cmp_url" id="cmp_url" class="regular-text" type="url" placeholder="https://api.consent.ziiz.app" value="<?php echo esc_attr($s['cmp_url']); ?>" />
                            <p class="description"><?php echo esc_html__('The address where your consent manager runs (no path).', 'ziiz-consent'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php echo esc_html__('Page address', 'ziiz-consent'); ?></th>
                        <td>
                            <label>
                                <input type="checkbox" name="record_path" value="1" <?php checked($s['record_path'], '1'); ?> />
                                <?php echo esc_html__('Send the page address (path) with consent records', 'ziiz-consent'); ?>
                            </label>
                            <p class="description"><?php echo esc_html__('Turn off if your site has private links (order or download pages with a secret in the address). Then no page address is sent at all.', 'ziiz-consent'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php echo esc_html__('Tracking scripts', 'ziiz-consent'); ?></th>
                        <td>
                            <label>
                                <input type="checkbox" name="auto_block" value="1" <?php checked($s['auto_block'], '1'); ?> />
                                <?php echo esc_html__('Hold back well-known tracking scripts automatically (recommended)', 'ziiz-consent'); ?>
                            </label>
                            <p class="description"><?php echo esc_html__('Google Analytics (gtag), Microsoft Clarity, Hotjar, Meta Pixel, Google Ads / AdSense, DoubleClick, LinkedIn and TikTok scripts that WordPress or a plugin adds to the page are printed inert and run only after consent. Scripts that a plugin prints by hand (not through WordPress) cannot be caught: add them to your theme as type="text/plain" data-cmp-category="analytics", and check the cookie scan for "before consent" warnings.', 'ziiz-consent'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="managed_scripts"><?php echo esc_html__('Scripts to hold back until consent', 'ziiz-consent'); ?></label></th>
                        <td>
                            <textarea name="managed_scripts" id="managed_scripts" class="large-text code" rows="4" placeholder="my-analytics = analytics&#10;pixel-script = marketing"><?php echo esc_textarea($s['managed_scripts']); ?></textarea>
                            <p class="description"><?php echo esc_html__('Optional. One per line: the script handle (as registered with wp_enqueue_script), "=", and the category (analytics, marketing, preferences). Google Tag Manager and gtag are recognised automatically.', 'ziiz-consent'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php echo esc_html__('Locked version (advanced)', 'ziiz-consent'); ?></th>
                        <td>
                            <p>
                                <input name="pinned_src" class="regular-text code" type="url" placeholder="https://api.consent.ziiz.app/sdk/v/0.1.0-…js" value="<?php echo esc_attr($s['pinned_src']); ?>" />
                            </p>
                            <p>
                                <input name="pinned_integrity" class="regular-text code" type="text" placeholder="sha384-…" value="<?php echo esc_attr($s['pinned_integrity']); ?>" />
                            </p>
                            <p class="description"><?php echo esc_html__('Optional, for strict security policies: copy both lines from the console (Installation, "Pinned version"). Leave empty to receive updates automatically.', 'ziiz-consent'); ?></p>
                        </td>
                    </tr>
                </table>
                </details>

                <?php submit_button(__('Save', 'ziiz-consent')); ?>
            </form>

            <?php if ($this->isConfigured($s)) : ?>
                <hr />
                <h2><?php echo esc_html__('Connection', 'ziiz-consent'); ?></h2>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="<?php echo esc_attr(self::TEST_ACTION); ?>" />
                    <?php wp_nonce_field(self::NONCE_ACTION); ?>
                    <?php submit_button(__('Test connection', 'ziiz-consent'), 'secondary', 'submit', false); ?>
                </form>
                <p class="description">
                    <?php
                    printf(
                        /* translators: %s: the script tag shown on the page */
                        esc_html__('The page contains: %s', 'ziiz-consent'),
                        '<code>' . esc_html($this->previewTag($s)) . '</code>'
                    );
                    ?>
                </p>
            <?php endif; ?>
        </div>
        <?php
    }

    private function previewTag(array $s): string {
        return trim(wp_get_script_tag($this->scriptAttributes($s)));
    }

    public function handleSettingsSave(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to update these settings.', 'ziiz-consent'));
        }
        check_admin_referer(self::NONCE_ACTION);

        $url = untrailingslashit(esc_url_raw(trim((string) wp_unslash($_POST['cmp_url'] ?? '')))); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        if ($url === '') {
            $url = self::DEFAULT_URL;
        }
        // The field takes the Site ID or the whole code copied from the console (<script src="…/sdk.js" data-site-id="…">):
        // only the ID and the address are taken out of it, nothing else is stored.
        $rawSiteId = (string) wp_unslash($_POST['site_id'] ?? ''); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        $siteId = preg_match('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', $rawSiteId, $idMatch) === 1 ? strtolower($idMatch[0]) : strtolower(sanitize_text_field($rawSiteId));
        if (preg_match('#src\s*=\s*["\'](https?://[^/"\']+)/sdk\.js#i', $rawSiteId, $srcMatch) === 1) {
            $url = untrailingslashit(esc_url_raw($srcMatch[1]));
        }
        $pinnedSrc = esc_url_raw(trim((string) wp_unslash($_POST['pinned_src'] ?? ''))); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        $pinnedIntegrity = sanitize_text_field(wp_unslash($_POST['pinned_integrity'] ?? '')); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput

        $error = '';
        $parts = wp_parse_url($url);
        // http is accepted only for local development (localhost, 127.0.0.1, *.test, *.localhost).
        $host = (string) ($parts['host'] ?? '');
        $local = $host !== '' && (in_array($host, ['localhost', '127.0.0.1'], true) || preg_match('/\.(test|localhost)$/', $host) === 1);
        if (!$url || empty($parts['host']) || (($parts['scheme'] ?? '') !== 'https' && !$local)) {
            $error = __('The consent manager address must be a full https:// address.', 'ziiz-consent');
        } elseif (!empty($parts['path']) && $parts['path'] !== '/') {
            $error = __('The consent manager address must not contain a path, only the host (https://api.consent.ziiz.app).', 'ziiz-consent');
        } elseif (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $siteId)) {
            $error = __('The Site ID looks wrong: it is a 36-character code like 2deaf643-9751-4ed2-bbd4-571bbb1a28ac.', 'ziiz-consent');
        } elseif (($pinnedSrc !== '') !== ($pinnedIntegrity !== '')) {
            $error = __('Locked version: fill in both the address and the integrity value, or neither.', 'ziiz-consent');
        } elseif ($pinnedIntegrity !== '' && !preg_match('/^sha(256|384|512)-[A-Za-z0-9+\/=]+$/', $pinnedIntegrity)) {
            $error = __('The integrity value must look like sha384-… (copy it from the console).', 'ziiz-consent');
        } elseif ($pinnedSrc !== '' && strpos($pinnedSrc, $url . '/') !== 0) {
            $error = __('The locked version address must be on the same consent manager address.', 'ziiz-consent');
        }
        if ($error !== '') {
            $this->setAdminNotice('error', $error);
            $this->redirectToSettings();
        }

        update_option(
            self::OPTION_KEY,
            [
                'cmp_url' => $url,
                'site_id' => $siteId,
                'record_path' => !empty($_POST['record_path']) ? '1' : '0',
                'auto_block' => !empty($_POST['auto_block']) ? '1' : '0',
                'pinned_src' => $pinnedSrc,
                'pinned_integrity' => $pinnedIntegrity,
                'managed_scripts' => $this->normalizeManaged((string) wp_unslash($_POST['managed_scripts'] ?? '')), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
            ],
            false
        );
        $saved = $this->getSettings();
        $this->setAdminNotice(
            'info',
            __('Saved: the code is now on your site. Next, in the ZiiZ Consent console: in the setup guide press "I added the code", then "Publish". Then come back here and press "Test connection".', 'ziiz-consent'),
            $this->consoleUrl($saved)
        );
        $this->redirectToSettings();
    }

    /** Checks what a visitor's browser would get: the site's published config, asked with this site's own origin. */
    public function handleTestConnection(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to update these settings.', 'ziiz-consent'));
        }
        check_admin_referer(self::NONCE_ACTION);
        $s = $this->getSettings();
        if (!$this->isConfigured($s)) {
            $this->setAdminNotice('error', __('Save the address and the Site ID first.', 'ziiz-consent'));
            $this->redirectToSettings();
        }

        $home = wp_parse_url(home_url());
        $origin = ($home['scheme'] ?? 'https') . '://' . ($home['host'] ?? '') . (isset($home['port']) ? ':' . $home['port'] : '');
        $response = wp_remote_get($s['cmp_url'] . '/public/sites/' . rawurlencode($s['site_id']) . '/config', [
            'headers' => ['Origin' => $origin, 'Accept' => 'application/json'],
            'timeout' => 10,
        ]);
        if (is_wp_error($response)) {
            $this->setAdminNotice('error', sprintf(
                /* translators: %s: technical error */
                __('Cannot reach the consent manager: %s', 'ziiz-consent'),
                $response->get_error_message()
            ));
            $this->redirectToSettings();
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        $body = json_decode((string) wp_remote_retrieve_body($response), true);
        if ($code === 200 && is_array($body)) {
            $this->setAdminNotice('success', sprintf(
                /* translators: 1: site name, 2: published version number */
                __('Connected: "%1$s" (version %2$s) is live on this site. Back in the console the next steps tick by themselves: "Wait until the system sees the code" within a minute, the domain is verified automatically (usually within 10 minutes), and then the cookie scan can run.', 'ziiz-consent'),
                sanitize_text_field((string) ($body['siteName'] ?? '')),
                (int) ($body['publishedVersion'] ?? 0)
            ), $this->consoleUrl($s));
        } elseif ($code === 404) {
            $this->setAdminNotice('info', __('Almost there: the site is not published yet. In the console, setup guide, press "Publish the first version". Then come back here and press "Test connection" again. (If you did publish, check that the Site ID is the one from this site.)', 'ziiz-consent'), $this->consoleUrl($s));
        } elseif ($code === 403) {
            $this->setAdminNotice('error', sprintf(
                /* translators: %s: this site's address */
                __('The consent manager refuses this website (%s). Add this address under "Installation → Domains" for the site in the console.', 'ziiz-consent'),
                $origin
            ), $this->consoleUrl($s));
        } else {
            $this->setAdminNotice('error', sprintf(
                /* translators: %d: HTTP status */
                __('Unexpected answer from the consent manager (HTTP %d).', 'ziiz-consent'),
                $code
            ));
        }
        $this->redirectToSettings();
    }

    public function renderAdminNotice(): void {
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if ($page !== self::MENU_SLUG) {
            return;
        }
        $notice = get_transient($this->getNoticeTransientKey());
        if (!$notice || empty($notice['type']) || empty($notice['message'])) {
            return;
        }
        delete_transient($this->getNoticeTransientKey());
        $classes = ['success' => 'notice notice-success', 'info' => 'notice notice-info', 'error' => 'notice notice-error'];
        $link = !empty($notice['link'])
            ? ' <a class="button button-primary" href="' . esc_url($notice['link']) . '" target="_blank" rel="noopener">' . esc_html__('Open the ZiiZ Consent console', 'ziiz-consent') . '</a>'
            : '';
        printf(
            '<div class="%1$s"><p>%2$s%3$s</p></div>',
            esc_attr($classes[$notice['type']] ?? 'notice notice-error'),
            esc_html($notice['message']),
            $link // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above.
        );
    }

    /* -------------------------------------------------------------- helpers */

    /** Advanced settings differ from the defaults: show them open so nothing changed stays hidden. */
    private function hasAdvancedChanges(array $s): bool {
        $d = self::defaults();
        foreach (['cmp_url', 'record_path', 'auto_block', 'pinned_src', 'pinned_integrity', 'managed_scripts'] as $key) {
            if (trim((string) $s[$key]) !== trim((string) $d[$key])) {
                return true;
            }
        }
        return false;
    }

    private function isConfigured(array $s): bool {
        return $s['cmp_url'] !== '' && $s['site_id'] !== '';
    }

    private function getSettings(): array {
        $stored = get_option(self::OPTION_KEY, []);
        $stored = is_array($stored) ? $stored : [];
        $s = wp_parse_args($stored, self::defaults());
        foreach (array_keys(self::defaults()) as $key) {
            $s[$key] = is_string($s[$key]) ? $s[$key] : '';
        }
        return $s;
    }

    private function parseManaged(string $text): array {
        $map = [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            if (!preg_match('/^\s*([A-Za-z0-9_.\-]+)\s*=\s*([a-z]+)\s*$/', $line, $m)) {
                continue;
            }
            if (in_array($m[2], self::CATEGORIES, true)) {
                $map[$m[1]] = $m[2];
            }
        }
        return $map;
    }

    private function normalizeManaged(string $text): string {
        $lines = [];
        foreach ($this->parseManaged($text) as $handle => $category) {
            $lines[] = $handle . ' = ' . $category;
        }
        return implode("\n", $lines);
    }

    /** $link: a button to the console after the message, so it is always clear when to switch windows. */
    private function setAdminNotice(string $type, string $message, string $link = ''): void {
        set_transient($this->getNoticeTransientKey(), ['type' => $type, 'message' => $message, 'link' => $link], MINUTE_IN_SECONDS);
    }

    private function consoleUrl(array $s): string {
        return 'https://consent.ziiz.app/sites/' . rawurlencode($s['site_id']);
    }

    private function getNoticeTransientKey(): string {
        return self::NOTICE_TRANSIENT_PREFIX . get_current_user_id();
    }

    private function redirectToSettings(): void {
        wp_safe_redirect(admin_url('options-general.php?page=' . self::MENU_SLUG));
        exit;
    }
}

register_activation_hook(__FILE__, ['ZiizConsent', 'activate']);

ZiizConsent::ensureDefaultSettings();
new ZiizConsent();
