<?php

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

if (is_multisite()) {
    foreach (get_sites(['fields' => 'ids']) as $ziiz_consent_site_id) {
        switch_to_blog((int) $ziiz_consent_site_id);
        delete_option('ziiz_consent_settings');
        restore_current_blog();
    }
} else {
    delete_option('ziiz_consent_settings');
}
