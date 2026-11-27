<?php

if ( !defined( 'YOURLS_ABSPATH' ) ) {
    die();
}

/**
 * Register the plugin settings page under the YOURLS Admin Plugins menu.
 */
function tbg_tgbot_register_admin_page() {
    yourls_register_plugin_page(
        'tbg_telegram_bot',
        'Telegram Bot',
        'tbg_tgbot_display_admin_page'
    );
}

/**
 * Render and process the Telegram Bot configuration form.
 */
function tbg_tgbot_display_admin_page() {
    $notice = '';

    if ( isset( $_POST['tbg_tgbot_save'] ) ) {
        yourls_verify_nonce( 'tbg_tgbot_settings' );
        tbg_tgbot_save_settings();
        $notice = '<p style="color:#0a7d32;font-weight:bold;">Settings saved.</p>';
    }

    $has_token       = trim( (string) yourls_get_option( TBG_TGBOT_OPT_TOKEN, '' ) ) !== '';
    $has_secret      = trim( (string) yourls_get_option( TBG_TGBOT_OPT_SECRET, '' ) ) !== '';
    $allowed_user_id = (string) yourls_get_option( TBG_TGBOT_OPT_USER_ID, '' );
    $notify_enabled  = yourls_get_option( TBG_TGBOT_OPT_NOTIFY, '0' ) === '1';
    $skip_bot_notify = yourls_get_option( TBG_TGBOT_OPT_SKIP_BOT_NOTIFY, '1' ) === '1';
    $show_title      = yourls_get_option( TBG_TGBOT_OPT_SHOW_TITLE, '1' ) === '1';
    $show_clicks     = yourls_get_option( TBG_TGBOT_OPT_SHOW_CLICKS, '1' ) === '1';
    $stats_sort      = (string) yourls_get_option( TBG_TGBOT_OPT_STATS_SORT, 'clicks' );
    $webhook_url     = yourls_link( TBG_TGBOT_WEBHOOK_SLUG );

    $nonce = yourls_create_nonce( 'tbg_tgbot_settings' );

    echo '<h2>YOURLS Telegram Bot Settings</h2>';
    echo $notice;
    echo '<p><strong>Webhook Endpoint URL:</strong> <code>' . yourls_esc_html( $webhook_url ) . '</code></p>';
    echo '<form method="post">';
    echo '<input type="hidden" name="nonce" value="' . yourls_esc_attr( $nonce ) . '" />';

    echo '<table class="form-table" style="border-collapse:separate;border-spacing:0 10px;max-width:720px;">';

    // Bot Token (leave blank to keep existing).
    echo '<tr>';
    echo '<th style="text-align:left;padding-right:16px;"><label for="tbg_tgbot_token">Telegram Bot Token</label></th>';
    echo '<td>';
    echo '<input type="password" id="tbg_tgbot_token" name="tbg_tgbot_token" size="50" autocomplete="new-password" placeholder="' . ( $has_token ? 'Saved — leave blank to keep current' : '123456789:AA...' ) . '" />';
    echo '</td>';
    echo '</tr>';

    // Allowed Telegram User ID(s).
    echo '<tr>';
    echo '<th style="text-align:left;padding-right:16px;vertical-align:top;padding-top:4px;"><label for="tbg_tgbot_user_id">Allowed Telegram User ID(s)</label></th>';
    echo '<td>';
    echo '<input type="text" id="tbg_tgbot_user_id" name="tbg_tgbot_user_id" size="50" value="' . yourls_esc_attr( $allowed_user_id ) . '" placeholder="e.g. 123456789, 987654321" />';
    echo '<br /><small>One or more numeric Telegram User IDs separated by commas or semicolons (e.g. <code>123456789, 987654321</code> or <code>123456789; 987654321</code>). Message <code>@userinfobot</code> on Telegram to find a numeric User ID.<br /><br /><strong>NOTE:</strong> All listed users share access to the same YOURLS link pool (creating, browsing, and searching all links, plus receiving link notifications if enabled), but they do not receive YOURLS admin panel access and cannot change settings, edit, or delete links.</small>';
    echo '</td>';
    echo '</tr>';

    // Webhook Secret Token (leave blank to keep existing).
    echo '<tr>';
    echo '<th style="text-align:left;padding-right:16px;"><label for="tbg_tgbot_secret">Webhook Secret Token</label></th>';
    echo '<td>';
    echo '<input type="password" id="tbg_tgbot_secret" name="tbg_tgbot_secret" size="50" autocomplete="new-password" placeholder="' . ( $has_secret ? 'Saved — leave blank to keep current' : 'Paste secret used in setWebhook' ) . '" />';
    echo '<br /><small>Verified against Telegram\'s <code>X-Telegram-Bot-Api-Secret-Token</code> HTTP header.</small>';
    echo '</td>';
    echo '</tr>';

    // Recent Links & Search Results display options.
    echo '<tr>';
    echo '<th style="text-align:left;padding-right:16px;vertical-align:top;padding-top:4px;">List Display</th>';
    echo '<td>';
    echo '<label><input type="checkbox" name="tbg_tgbot_show_title" value="1"' . ( $show_title ? ' checked="checked"' : '' ) . ' /> Include link title (first 30 characters) in Recent Links and Search Results</label>';
    echo '<br /><br />';
    echo '<label><input type="checkbox" name="tbg_tgbot_show_clicks" value="1"' . ( $show_clicks ? ' checked="checked"' : '' ) . ' /> Show click count row at the bottom of each item in Recent Links and Search Results</label>';
    echo '<br /><small>When unchecked, the click count is appended inline after the short link (e.g. <code>1. https://sho.rt/abc (0 clicks)</code>).</small>';
    echo '</td>';
    echo '</tr>';

    // Stats command sort order.
    echo '<tr>';
    echo '<th style="text-align:left;padding-right:16px;vertical-align:top;padding-top:4px;"><label for="tbg_tgbot_stats_sort">Stats Sort Order</label></th>';
    echo '<td>';
    echo '<select id="tbg_tgbot_stats_sort" name="tbg_tgbot_stats_sort">';
    echo '<option value="clicks"' . ( $stats_sort === 'clicks' ? ' selected="selected"' : '' ) . '>Most clicks</option>';
    echo '<option value="recent"' . ( $stats_sort === 'recent' ? ' selected="selected"' : '' ) . '>Most recent</option>';
    echo '</select>';
    echo '<br /><small>Controls how links are ordered when running <code>/stats</code>.</small>';
    echo '</td>';
    echo '</tr>';

    // Optional insert_link notification toggle.
    echo '<tr>';
    echo '<th style="text-align:left;padding-right:16px;vertical-align:top;padding-top:4px;">Link Notifications</th>';
    echo '<td>';
    echo '<label><input type="checkbox" name="tbg_tgbot_notify" value="1"' . ( $notify_enabled ? ' checked="checked"' : '' ) . ' /> Send Telegram notification on <code>insert_link</code></label>';
    echo '<br /><small>Leave unchecked if you have another Telegram notifier plugin active.</small>';
    echo '<br /><br />';
    echo '<label><input type="checkbox" name="tbg_tgbot_skip_bot_notify" value="1"' . ( $skip_bot_notify ? ' checked="checked"' : '' ) . ' /> Skip duplicate notification when link is created via this bot</label>';
    echo '</td>';
    echo '</tr>';

    echo '</table>';
    echo '<p><input type="submit" name="tbg_tgbot_save" value="Save Settings" class="button primary" /></p>';
    echo '</form>';
}

/**
 * Persist sanitized settings from the admin form into YOURLS options.
 */
function tbg_tgbot_save_settings() {
    $token = isset( $_POST['tbg_tgbot_token'] ) ? trim( (string) $_POST['tbg_tgbot_token'] ) : '';
    if ( $token !== '' ) {
        yourls_update_option( TBG_TGBOT_OPT_TOKEN, $token );
    }

    $raw_ids    = isset( $_POST['tbg_tgbot_user_id'] ) ? (string) $_POST['tbg_tgbot_user_id'] : '';
    $parsed_ids = tbg_tgbot_parse_user_ids( $raw_ids );
    yourls_update_option( TBG_TGBOT_OPT_USER_ID, implode( ', ', $parsed_ids ) );

    $secret = isset( $_POST['tbg_tgbot_secret'] ) ? trim( (string) $_POST['tbg_tgbot_secret'] ) : '';
    if ( $secret !== '' ) {
        yourls_update_option( TBG_TGBOT_OPT_SECRET, $secret );
    }

    $show_title = !empty( $_POST['tbg_tgbot_show_title'] ) ? '1' : '0';
    yourls_update_option( TBG_TGBOT_OPT_SHOW_TITLE, $show_title );

    $show_clicks = !empty( $_POST['tbg_tgbot_show_clicks'] ) ? '1' : '0';
    yourls_update_option( TBG_TGBOT_OPT_SHOW_CLICKS, $show_clicks );

    $stats_sort = isset( $_POST['tbg_tgbot_stats_sort'] ) ? (string) $_POST['tbg_tgbot_stats_sort'] : 'clicks';
    if ( !in_array( $stats_sort, array( 'clicks', 'recent' ), true ) ) {
        $stats_sort = 'clicks';
    }
    yourls_update_option( TBG_TGBOT_OPT_STATS_SORT, $stats_sort );

    $notify = !empty( $_POST['tbg_tgbot_notify'] ) ? '1' : '0';
    yourls_update_option( TBG_TGBOT_OPT_NOTIFY, $notify );

    $skip_bot = !empty( $_POST['tbg_tgbot_skip_bot_notify'] ) ? '1' : '0';
    yourls_update_option( TBG_TGBOT_OPT_SKIP_BOT_NOTIFY, $skip_bot );
}
