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

    // Optional insert_link notification toggle.
    echo '<tr>';
    echo '<th style="text-align:left;padding-right:16px;">Link Notifications</th>';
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

    $notify = !empty( $_POST['tbg_tgbot_notify'] ) ? '1' : '0';
    yourls_update_option( TBG_TGBOT_OPT_NOTIFY, $notify );

    $skip_bot = !empty( $_POST['tbg_tgbot_skip_bot_notify'] ) ? '1' : '0';
    yourls_update_option( TBG_TGBOT_OPT_SKIP_BOT_NOTIFY, $skip_bot );
}
