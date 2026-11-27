<?php
/*
Plugin Name: Telegram Bot
Plugin URI: https://github.com/HedleyLamaar/yourls-telegram-bot
Description: Interactive Telegram bot for creating generic and custom short links, browsing/searching links and stats, and receiving optional insert_link notifications.
Version: 1.3.0
Author: HedleyLamaar
Author URI: https://github.com/HedleyLamaar
*/

// Prevent direct script execution outside YOURLS.
if ( !defined( 'YOURLS_ABSPATH' ) ) {
    die();
}

define( 'TBG_TGBOT_DIR', dirname( __FILE__ ) );
define( 'TBG_TGBOT_WEBHOOK_SLUG', 'telegram-webhook' );

// Option keys stored in the YOURLS database.
define( 'TBG_TGBOT_OPT_TOKEN', 'tbg_tgbot_bot_token' );
define( 'TBG_TGBOT_OPT_USER_ID', 'tbg_tgbot_allowed_user_id' );
define( 'TBG_TGBOT_OPT_SECRET', 'tbg_tgbot_webhook_secret' );
define( 'TBG_TGBOT_OPT_NOTIFY', 'tbg_tgbot_notify_insert_link' );
define( 'TBG_TGBOT_OPT_SKIP_BOT_NOTIFY', 'tbg_tgbot_skip_bot_notify' );
define( 'TBG_TGBOT_OPT_SHOW_TITLE', 'tbg_tgbot_show_title' );
define( 'TBG_TGBOT_OPT_SHOW_CLICKS', 'tbg_tgbot_show_clicks' );
define( 'TBG_TGBOT_OPT_STATS_SORT', 'tbg_tgbot_stats_sort' );
define( 'TBG_TGBOT_OPT_STATE', 'tbg_tgbot_conversation_state' );

// Runtime flags scoped to the current PHP request.
$GLOBALS['tbg_tgbot_in_webhook']      = false;
$GLOBALS['tbg_tgbot_suppress_notify'] = false;

require_once TBG_TGBOT_DIR . '/includes/telegram-api.php';
require_once TBG_TGBOT_DIR . '/includes/admin.php';
require_once TBG_TGBOT_DIR . '/includes/webhook.php';

// Register admin settings page.
yourls_add_action( 'plugins_loaded', 'tbg_tgbot_register_admin_page' );

// Intercept webhook requests before YOURLS routes short URLs or fallback plugins.
yourls_add_action( 'pre_load_template', 'tbg_tgbot_handle_loader_failed', 1 );

// Reserve the webhook slug so it cannot be claimed as a custom short keyword.
yourls_add_filter( 'keyword_is_reserved', 'tbg_tgbot_reserve_webhook_slug' );

// Bypass YOURLS IP flood cooldown only during verified Telegram webhook requests.
yourls_add_filter( 'shunt_check_IP_flood', 'tbg_tgbot_shunt_ip_flood' );

// Optional notification hook for newly created links.
yourls_add_action( 'insert_link', 'tbg_tgbot_on_insert_link' );

// Clean up transient conversation state on plugin deactivation.
yourls_add_action( 'deactivated_' . yourls_plugin_basename( __FILE__ ), 'tbg_tgbot_on_deactivate' );

/**
 * Parse a comma- or semicolon-separated string of numeric Telegram User IDs.
 *
 * Accepts ";", "; ", ",", ", " (and mixed separators).
 *
 * @param string $raw Raw user ID input string.
 * @return array Unique list of numeric Telegram User ID strings.
 */
function tbg_tgbot_parse_user_ids( $raw ) {
    $parts = preg_split( '/[;,]+/', (string) $raw );
    if ( !is_array( $parts ) ) {
        return array();
    }

    $ids = array();
    foreach ( $parts as $part ) {
        $clean = preg_replace( '/[^0-9]/', '', trim( (string) $part ) );
        if ( $clean !== '' && !in_array( $clean, $ids, true ) ) {
            $ids[] = $clean;
        }
    }

    return $ids;
}

/**
 * Retrieve all configured allowed Telegram User IDs.
 *
 * @return array
 */
function tbg_tgbot_get_allowed_user_ids() {
    $raw = (string) yourls_get_option( TBG_TGBOT_OPT_USER_ID, '' );
    return tbg_tgbot_parse_user_ids( $raw );
}

/**
 * Check whether an incoming Telegram sender ID is authorized using constant-time comparison.
 *
 * @param string $sender_id Incoming Telegram user ID.
 * @return bool
 */
function tbg_tgbot_is_allowed_user( $sender_id ) {
    $sender_id = trim( (string) $sender_id );
    if ( $sender_id === '' ) {
        return false;
    }

    $allowed_ids = tbg_tgbot_get_allowed_user_ids();
    $matched     = false;

    foreach ( $allowed_ids as $allowed_id ) {
        if ( hash_equals( $allowed_id, $sender_id ) ) {
            $matched = true;
        }
    }

    return $matched;
}

/**
 * Reserve the webhook path as a protected keyword.
 *
 * @param bool   $reserved Current reserved status.
 * @param string $keyword  Sanitized keyword being checked.
 * @return bool
 */
function tbg_tgbot_reserve_webhook_slug( $reserved, $keyword ) {
    if ( strtolower( (string) $keyword ) === TBG_TGBOT_WEBHOOK_SLUG ) {
        return true;
    }

    return $reserved;
}

/**
 * Short-circuit IP flood throttling only while handling an authenticated Telegram webhook update.
 *
 * @param mixed $original_value Default shunt sentinel value.
 * @return mixed
 */
function tbg_tgbot_shunt_ip_flood( $original_value ) {
    if ( !empty( $GLOBALS['tbg_tgbot_in_webhook'] ) ) {
        return true;
    }

    return $original_value;
}

/**
 * Remove transient conversation state when the plugin is deactivated.
 * Saved bot credentials remain intact unless manually cleared.
 */
function tbg_tgbot_on_deactivate() {
    yourls_delete_option( TBG_TGBOT_OPT_STATE );
}

/**
 * Send a Telegram notification whenever a new link is inserted into YOURLS
 * (if enabled in plugin settings).
 *
 * @param array $args Hook arguments array from insert_link.
 */
function tbg_tgbot_on_insert_link( $args ) {
    if ( yourls_get_option( TBG_TGBOT_OPT_NOTIFY, '0' ) !== '1' ) {
        return;
    }

    $skip_bot = yourls_get_option( TBG_TGBOT_OPT_SKIP_BOT_NOTIFY, '1' ) === '1';
    if ( $skip_bot && !empty( $GLOBALS['tbg_tgbot_suppress_notify'] ) ) {
        return;
    }

    $inserted = isset( $args[0] ) ? (bool) $args[0] : false;
    $url      = isset( $args[1] ) ? (string) $args[1] : '';
    $keyword  = isset( $args[2] ) ? (string) $args[2] : '';
    $title    = isset( $args[3] ) ? (string) $args[3] : '';

    if ( !$inserted || $keyword === '' ) {
        return;
    }

    $chat_ids = tbg_tgbot_get_allowed_user_ids();
    if ( empty( $chat_ids ) ) {
        return;
    }

    $short_url = yourls_link( $keyword );
    $message   = "<b>New YOURLS Link Created</b>\n"
        . "Short: " . tbg_tgbot_escape_html( $short_url ) . "\n"
        . "Target: " . tbg_tgbot_escape_html( $url );

    if ( $title !== '' ) {
        $message .= "\nTitle: " . tbg_tgbot_escape_html( $title );
    }

    foreach ( $chat_ids as $chat_id ) {
        tbg_tgbot_send_message( $chat_id, $message );
    }
}
