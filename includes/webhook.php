<?php

if ( !defined( 'YOURLS_ABSPATH' ) ) {
    die();
}

/**
 * Handle incoming requests before YOURLS routes short URLs.
 *
 * Hook signature: yourls_do_action( 'pre_load_template', $request );
 *
 * @param array $args Hook arguments array.
 */
function tbg_tgbot_handle_loader_failed( $args ) {
    $request = isset( $args[0] ) ? trim( (string) $args[0], '/' ) : '';
    if ( $request !== TBG_TGBOT_WEBHOOK_SLUG ) {
        return;
    }

    // Only accept POST requests from Telegram.
    if ( strtoupper( $_SERVER['REQUEST_METHOD'] ?? '' ) !== 'POST' ) {
        tbg_tgbot_http_exit( 405, 'Method Not Allowed' );
    }

    // Verify X-Telegram-Bot-Api-Secret-Token header in constant time.
    $expected_secret = trim( (string) yourls_get_option( TBG_TGBOT_OPT_SECRET, '' ) );
    $received_secret = tbg_tgbot_get_secret_header();

    if ( $expected_secret === '' || $received_secret === '' || !hash_equals( $expected_secret, $received_secret ) ) {
        tbg_tgbot_http_exit( 403, 'Forbidden' );
    }

    // Parse Telegram update payload.
    $raw_body = file_get_contents( 'php://input' );
    $update   = json_decode( (string) $raw_body, true );

    if ( !is_array( $update ) ) {
        tbg_tgbot_http_exit( 400, 'Bad Request' );
    }

    // Authorize sender against configured Telegram User ID.
    $allowed_user_id = trim( (string) yourls_get_option( TBG_TGBOT_OPT_USER_ID, '' ) );
    $sender_id       = tbg_tgbot_extract_sender_id( $update );

    if ( $allowed_user_id === '' || $sender_id === '' || !hash_equals( $allowed_user_id, $sender_id ) ) {
        // Silently acknowledge unauthorized updates with 200 OK so Telegram does not retry.
        tbg_tgbot_http_exit( 200, 'OK' );
    }

    // Mark request as verified so shunt_check_IP_flood allows rapid link creation.
    $GLOBALS['tbg_tgbot_in_webhook'] = true;

    if ( isset( $update['callback_query'] ) && is_array( $update['callback_query'] ) ) {
        tbg_tgbot_process_callback( $update['callback_query'] );
    } elseif ( isset( $update['message'] ) && is_array( $update['message'] ) ) {
        tbg_tgbot_process_message( $update['message'] );
    }

    $GLOBALS['tbg_tgbot_in_webhook'] = false;

    tbg_tgbot_http_exit( 200, 'OK' );
}

/**
 * Send an HTTP status response using YOURLS core header helpers and halt execution.
 *
 * @param int    $status_code HTTP status code.
 * @param string $body        Plain-text response body.
 */
function tbg_tgbot_http_exit( $status_code, $body ) {
    yourls_status_header( (int) $status_code );
    yourls_no_cache_headers();
    yourls_content_type_header( 'text/plain' );
    echo $body;
    die();
}

/**
 * Retrieve the X-Telegram-Bot-Api-Secret-Token header across Apache/FPM SAPIs.
 *
 * @return string
 */
function tbg_tgbot_get_secret_header() {
    if ( !empty( $_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ) ) {
        return trim( (string) $_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] );
    }

    if ( function_exists( 'getallheaders' ) ) {
        foreach ( getallheaders() as $name => $value ) {
            if ( strtolower( (string) $name ) === 'x-telegram-bot-api-secret-token' ) {
                return trim( (string) $value );
            }
        }
    }

    return '';
}

/**
 * Extract the Telegram user ID from a message or callback_query update.
 *
 * @param array $update Decoded Telegram update.
 * @return string
 */
function tbg_tgbot_extract_sender_id( $update ) {
    if ( isset( $update['callback_query']['from']['id'] ) ) {
        return (string) $update['callback_query']['from']['id'];
    }

    if ( isset( $update['message']['from']['id'] ) ) {
        return (string) $update['message']['from']['id'];
    }

    return '';
}

/**
 * Load conversation state from the YOURLS options table.
 *
 * @return array
 */
function tbg_tgbot_get_state() {
    $default = array(
        'step'       => 'idle',
        'url'        => '',
        'updated_at' => 0,
    );

    $raw = yourls_get_option( TBG_TGBOT_OPT_STATE, '' );
    if ( !is_string( $raw ) || $raw === '' ) {
        return $default;
    }

    $decoded = json_decode( $raw, true );
    if ( !is_array( $decoded ) ) {
        return $default;
    }

    return array_merge( $default, $decoded );
}

/**
 * Persist conversation state in the YOURLS options table.
 *
 * @param string $step State machine step.
 * @param string $url  Validated destination URL (for custom link flow).
 */
function tbg_tgbot_set_state( $step, $url = '' ) {
    $state = array(
        'step'       => (string) $step,
        'url'        => (string) $url,
        'updated_at' => time(),
    );

    yourls_update_option( TBG_TGBOT_OPT_STATE, json_encode( $state ) );
}

/**
 * Reset conversation state back to idle.
 */
function tbg_tgbot_reset_state() {
    tbg_tgbot_set_state( 'idle', '' );
}

/**
 * Inline keyboard: top-level Make New Link and Last 10 Links buttons.
 *
 * @return array
 */
function tbg_tgbot_keyboard_main() {
    return array(
        'inline_keyboard' => array(
            array(
                array(
                    'text'          => 'Make New Link',
                    'callback_data' => 'tbg_menu_new_link',
                ),
                array(
                    'text'          => 'Last 10 Links',
                    'callback_data' => 'tbg_recent_links',
                ),
            ),
        ),
    );
}

/**
 * Inline keyboard: one-tap Copy Link button plus main menu actions.
 *
 * @param string $short_url Short URL to copy to clipboard.
 * @return array
 */
function tbg_tgbot_keyboard_link_result( $short_url ) {
    $rows = array();

    // Telegram copy_text supports 1-256 characters.
    $copy_value = (string) $short_url;
    if ( $copy_value !== '' && strlen( $copy_value ) <= 256 ) {
        $rows[] = array(
            array(
                'text'      => 'Copy Link',
                'copy_text' => array(
                    'text' => $copy_value,
                ),
            ),
        );
    }

    $rows[] = array(
        array(
            'text'          => 'Make New Link',
            'callback_data' => 'tbg_menu_new_link',
        ),
        array(
            'text'          => 'Last 10 Links',
            'callback_data' => 'tbg_recent_links',
        ),
    );

    return array(
        'inline_keyboard' => $rows,
    );
}

/**
 * Inline keyboard: link type selector (Generic vs Custom).
 *
 * @return array
 */
function tbg_tgbot_keyboard_link_types() {
    return array(
        'inline_keyboard' => array(
            array(
                array(
                    'text'          => 'Make Generic Link',
                    'callback_data' => 'tbg_mode_generic',
                ),
                array(
                    'text'          => 'Make Custom Link',
                    'callback_data' => 'tbg_mode_custom',
                ),
            ),
            array(
                array(
                    'text'          => 'Cancel',
                    'callback_data' => 'tbg_cancel',
                ),
            ),
        ),
    );
}

/**
 * Handle inline keyboard button clicks.
 *
 * @param array $callback Telegram callback_query object.
 */
function tbg_tgbot_process_callback( $callback ) {
    $callback_id = (string) ( $callback['id'] ?? '' );
    $data        = (string) ( $callback['data'] ?? '' );
    $chat_id     = (string) ( $callback['message']['chat']['id'] ?? $callback['from']['id'] );
    $message_id  = isset( $callback['message']['message_id'] ) ? (int) $callback['message']['message_id'] : 0;

    tbg_tgbot_answer_callback( $callback_id );

    switch ( $data ) {
        case 'tbg_menu_new_link':
            tbg_tgbot_reset_state();
            $text = "Choose how you want to shorten your link:";
            if ( $message_id > 0 ) {
                tbg_tgbot_edit_message( $chat_id, $message_id, $text, tbg_tgbot_keyboard_link_types() );
            } else {
                tbg_tgbot_send_message( $chat_id, $text, tbg_tgbot_keyboard_link_types() );
            }
            break;

        case 'tbg_recent_links':
            tbg_tgbot_reset_state();
            tbg_tgbot_send_recent_links( $chat_id );
            break;

        case 'tbg_mode_generic':
            tbg_tgbot_set_state( 'awaiting_url_generic' );
            tbg_tgbot_send_message(
                $chat_id,
                "<b>Make Generic Link</b>\nSend the destination URL (starting with <code>http://</code> or <code>https://</code>), or send /cancel to abort."
            );
            break;

        case 'tbg_mode_custom':
            tbg_tgbot_set_state( 'awaiting_url_custom' );
            tbg_tgbot_send_message(
                $chat_id,
                "<b>Make Custom Link</b>\nStep 1 of 2: Send the destination URL (starting with <code>http://</code> or <code>https://</code>), or send /cancel to abort."
            );
            break;

        case 'tbg_cancel':
            tbg_tgbot_reset_state();
            tbg_tgbot_send_message(
                $chat_id,
                "Action cancelled.",
                tbg_tgbot_keyboard_main()
            );
            break;
    }
}

/**
 * Handle text messages and bot commands.
 *
 * @param array $message Telegram message object.
 */
function tbg_tgbot_process_message( $message ) {
    $chat_id = (string) ( $message['chat']['id'] ?? '' );
    $text    = isset( $message['text'] ) ? trim( (string) $message['text'] ) : '';

    if ( $chat_id === '' ) {
        return;
    }

    if ( $text === '' ) {
        $state = tbg_tgbot_get_state();
        if ( $state['step'] !== 'idle' ) {
            tbg_tgbot_send_message( $chat_id, "Please send a plain text reply, or send /cancel to abort." );
        }
        return;
    }

    // Normalize slash commands (strip optional @botusername suffix).
    $command = '';
    if ( strpos( $text, '/' ) === 0 ) {
        $parts   = preg_split( '/\s+/', $text );
        $command = strtolower( preg_replace( '/@.*$/', '', (string) $parts[0] ) );
    }

    if ( $command === '/cancel' ) {
        tbg_tgbot_reset_state();
        tbg_tgbot_send_message( $chat_id, "Action cancelled.", tbg_tgbot_keyboard_main() );
        return;
    }

    if ( $command === '/start' || $command === '/newlink' ) {
        tbg_tgbot_reset_state();
        tbg_tgbot_send_message(
            $chat_id,
            "<b>YOURLS Link Shortener</b>\nTap below to create a new short link or view recent links:",
            tbg_tgbot_keyboard_main()
        );
        return;
    }

    if ( $command === '/recent' || $command === '/last10' ) {
        tbg_tgbot_reset_state();
        tbg_tgbot_send_recent_links( $chat_id );
        return;
    }

    $state = tbg_tgbot_get_state();

    switch ( $state['step'] ) {
        case 'awaiting_url_generic':
            tbg_tgbot_handle_generic_url( $chat_id, $text );
            break;

        case 'awaiting_url_custom':
            tbg_tgbot_handle_custom_url( $chat_id, $text );
            break;

        case 'awaiting_keyword_custom':
            tbg_tgbot_handle_custom_keyword( $chat_id, $text, $state['url'] );
            break;

        default:
            tbg_tgbot_send_message(
                $chat_id,
                "Use /newlink, /recent, or tap a button below.",
                tbg_tgbot_keyboard_main()
            );
            break;
    }
}

/**
 * Fetch and send the 10 most recently created links in YOURLS.
 *
 * @param string $chat_id Telegram chat ID.
 */
function tbg_tgbot_send_recent_links( $chat_id ) {
    $stats = yourls_get_stats( 'last', 10 );
    $links = isset( $stats['links'] ) && is_array( $stats['links'] ) ? $stats['links'] : array();

    if ( empty( $links ) ) {
        tbg_tgbot_send_message(
            $chat_id,
            "No short links found in the database yet.",
            tbg_tgbot_keyboard_main()
        );
        return;
    }

    $lines = array( "<b>Last " . count( $links ) . " Links</b>" );
    $index = 1;

    foreach ( $links as $item ) {
        $short_url = (string) ( $item['shorturl'] ?? '' );
        $long_url  = (string) ( $item['url'] ?? '' );
        $clicks    = (int) ( $item['clicks'] ?? 0 );

        // Keep long destination URLs compact so 10 entries stay well within Telegram's 4096-char limit.
        $display_url = strlen( $long_url ) > 70 ? substr( $long_url, 0, 67 ) . '...' : $long_url;
        $click_label = $clicks === 1 ? '1 click' : $clicks . ' clicks';

        $lines[] = $index . ". <code>" . tbg_tgbot_escape_html( $short_url ) . "</code> (" . $click_label . ")\n"
            . "   " . tbg_tgbot_escape_html( $display_url );
        $index++;
    }

    $lines[] = "\n<i>Tip: Tap any short URL above to copy it.</i>";

    tbg_tgbot_send_message( $chat_id, implode( "\n", $lines ), tbg_tgbot_keyboard_main() );
}

/**
 * Validate and sanitize an incoming destination URL.
 *
 * @param string $raw_url Raw user text.
 * @return string|false Clean URL on success, false if invalid.
 */
function tbg_tgbot_validate_url( $raw_url ) {
    $url = trim( (string) $raw_url );
    if ( $url === '' ) {
        return false;
    }

    $sanitized = yourls_sanitize_url( $url );
    $protocol  = strtolower( yourls_get_protocol( $sanitized ) );

    if ( !in_array( $protocol, array( 'http://', 'https://' ), true ) ) {
        return false;
    }

    if ( filter_var( $sanitized, FILTER_VALIDATE_URL ) === false ) {
        return false;
    }

    return $sanitized;
}

/**
 * Step handler: receive URL and create a generic short link.
 *
 * @param string $chat_id Telegram chat ID.
 * @param string $text    User-supplied URL.
 */
function tbg_tgbot_handle_generic_url( $chat_id, $text ) {
    $url = tbg_tgbot_validate_url( $text );
    if ( $url === false ) {
        tbg_tgbot_send_message(
            $chat_id,
            "That doesn't look like a valid URL. Please send a full <code>http://</code> or <code>https://</code> link, or send /cancel."
        );
        return;
    }

    $GLOBALS['tbg_tgbot_suppress_notify'] = true;
    $result                               = yourls_add_new_link( $url );
    $GLOBALS['tbg_tgbot_suppress_notify'] = false;

    tbg_tgbot_reset_state();
    tbg_tgbot_send_creation_result( $chat_id, $result, $url );
}

/**
 * Step handler: receive URL for a custom short link and prompt for keyword.
 *
 * @param string $chat_id Telegram chat ID.
 * @param string $text    User-supplied URL.
 */
function tbg_tgbot_handle_custom_url( $chat_id, $text ) {
    $url = tbg_tgbot_validate_url( $text );
    if ( $url === false ) {
        tbg_tgbot_send_message(
            $chat_id,
            "That doesn't look like a valid URL. Please send a full <code>http://</code> or <code>https://</code> link, or send /cancel."
        );
        return;
    }

    tbg_tgbot_set_state( 'awaiting_keyword_custom', $url );
    tbg_tgbot_send_message(
        $chat_id,
        "Step 2 of 2: Send your desired custom keyword (without the leading slash), or send /cancel to abort."
    );
}

/**
 * Step handler: check custom keyword availability/reservation and retry until free or cancelled.
 *
 * @param string $chat_id Telegram chat ID.
 * @param string $text    User-supplied keyword.
 * @param string $url     Previously validated destination URL.
 */
function tbg_tgbot_handle_custom_keyword( $chat_id, $text, $url ) {
    $raw_keyword = ltrim( trim( (string) $text ), '/' );
    $keyword     = yourls_sanitize_keyword( $raw_keyword );

    // Reject empty keywords or keywords containing characters stripped by YOURLS charset rules.
    if ( $keyword === '' || $keyword !== $raw_keyword ) {
        tbg_tgbot_send_message(
            $chat_id,
            "Invalid keyword. Use only characters allowed by your YOURLS charset (no spaces or special symbols). Please try another keyword, or send /cancel."
        );
        return;
    }

    // Check if reserved by YOURLS or this plugin.
    if ( yourls_keyword_is_reserved( $keyword ) ) {
        tbg_tgbot_send_message(
            $chat_id,
            "The keyword <code>" . tbg_tgbot_escape_html( $keyword ) . "</code> is reserved. Please try a different keyword, or send /cancel."
        );
        return;
    }

    // Check directly against the database (bypass cache) if already taken.
    if ( yourls_keyword_is_taken( $keyword, false ) ) {
        tbg_tgbot_send_message(
            $chat_id,
            "The keyword <code>" . tbg_tgbot_escape_html( $keyword ) . "</code> is already taken. Please try a different keyword, or send /cancel."
        );
        return;
    }

    $GLOBALS['tbg_tgbot_suppress_notify'] = true;
    $result                               = yourls_add_new_link( $url, $keyword );
    $GLOBALS['tbg_tgbot_suppress_notify'] = false;

    // If a race condition or another plugin rejected the keyword, stay in the retry loop.
    if ( ( $result['status'] ?? '' ) !== 'success' && ( $result['code'] ?? '' ) === 'error:keyword' ) {
        tbg_tgbot_send_message(
            $chat_id,
            "The keyword <code>" . tbg_tgbot_escape_html( $keyword ) . "</code> could not be used. Please try another keyword, or send /cancel."
        );
        return;
    }

    tbg_tgbot_reset_state();
    tbg_tgbot_send_creation_result( $chat_id, $result, $url );
}

/**
 * Format and send the result of yourls_add_new_link() back to Telegram.
 *
 * @param string $chat_id Telegram chat ID.
 * @param array  $result  Return array from yourls_add_new_link().
 * @param string $url     Destination URL.
 */
function tbg_tgbot_send_creation_result( $chat_id, $result, $url ) {
    $status    = (string) ( $result['status'] ?? '' );
    $short_url = (string) ( $result['shorturl'] ?? '' );
    $message   = (string) ( $result['message'] ?? 'Unknown error' );

    if ( $status === 'success' && $short_url !== '' ) {
        $reply = "<b>Short Link Created</b>\n"
            . tbg_tgbot_escape_html( $short_url ) . "\n"
            . "Target: " . tbg_tgbot_escape_html( $url );
        $keyboard = tbg_tgbot_keyboard_link_result( $short_url );
    } elseif ( $short_url !== '' ) {
        // Handles YOURLS_UNIQUE_URLS=true when the long URL already exists.
        $reply = "<b>Existing Link Found</b>\n"
            . tbg_tgbot_escape_html( $short_url ) . "\n"
            . "<i>" . tbg_tgbot_escape_html( $message ) . "</i>";
        $keyboard = tbg_tgbot_keyboard_link_result( $short_url );
    } else {
        $reply = "<b>Could Not Create Link</b>\n"
            . tbg_tgbot_escape_html( $message );
        $keyboard = tbg_tgbot_keyboard_main();
    }

    tbg_tgbot_send_message( $chat_id, $reply, $keyboard );
}
