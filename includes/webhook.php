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

    // Authorize sender against configured Telegram User ID(s).
    $sender_id = tbg_tgbot_extract_sender_id( $update );

    if ( !tbg_tgbot_is_allowed_user( $sender_id ) ) {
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
 * Load all per-chat conversation states from the YOURLS options table.
 *
 * @return array
 */
function tbg_tgbot_get_all_states() {
    $raw = yourls_get_option( TBG_TGBOT_OPT_STATE, '' );
    if ( !is_string( $raw ) || $raw === '' ) {
        return array();
    }

    $decoded = json_decode( $raw, true );
    if ( !is_array( $decoded ) || isset( $decoded['step'] ) ) {
        // Ignore invalid JSON or legacy single-user flat state format.
        return array();
    }

    return $decoded;
}

/**
 * Load conversation state for a specific chat ID.
 *
 * @param string $chat_id Telegram chat ID.
 * @return array
 */
function tbg_tgbot_get_state( $chat_id ) {
    $default = array(
        'step'         => 'idle',
        'url'          => '',
        'search_query' => '',
        'updated_at'   => 0,
    );

    $key = (string) $chat_id;
    $all = tbg_tgbot_get_all_states();

    if ( !isset( $all[ $key ] ) || !is_array( $all[ $key ] ) ) {
        return $default;
    }

    return array_merge( $default, $all[ $key ] );
}

/**
 * Persist conversation state for a specific chat ID in the YOURLS options table.
 *
 * @param string $chat_id      Telegram chat ID.
 * @param string $step         State machine step.
 * @param string $url          Validated destination URL (for custom link flow).
 * @param string $search_query Active search term for paginated search results.
 */
function tbg_tgbot_set_state( $chat_id, $step, $url = '', $search_query = '' ) {
    $key         = (string) $chat_id;
    $all         = tbg_tgbot_get_all_states();
    $all[ $key ] = array(
        'step'         => (string) $step,
        'url'          => (string) $url,
        'search_query' => (string) $search_query,
        'updated_at'   => time(),
    );

    yourls_update_option( TBG_TGBOT_OPT_STATE, json_encode( $all ) );
}

/**
 * Reset conversation state for a specific chat ID back to idle.
 *
 * @param string $chat_id Telegram chat ID.
 */
function tbg_tgbot_reset_state( $chat_id ) {
    tbg_tgbot_set_state( $chat_id, 'idle', '', '' );
}

/**
 * Safely truncate UTF-8 text to a maximum character count, appending "..." when exceeded.
 *
 * @param string $text    Raw text string.
 * @param int    $max_len Maximum characters before ellipsis.
 * @return string
 */
function tbg_tgbot_truncate_text( $text, $max_len ) {
    $text    = trim( (string) $text );
    $max_len = (int) $max_len;

    if ( function_exists( 'mb_strlen' ) && function_exists( 'mb_substr' ) ) {
        if ( mb_strlen( $text, 'UTF-8' ) > $max_len ) {
            return rtrim( mb_substr( $text, 0, $max_len, 'UTF-8' ) ) . '...';
        }
        return $text;
    }

    if ( strlen( $text ) > $max_len ) {
        return rtrim( substr( $text, 0, $max_len ) ) . '...';
    }

    return $text;
}

/**
 * Inline keyboard: top-level Make New Link, Recent Links, Search Links, and Stats buttons.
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
                    'text'          => 'Recent Links',
                    'callback_data' => 'tbg_recent_page:1',
                ),
            ),
            array(
                array(
                    'text'          => 'Search Links',
                    'callback_data' => 'tbg_menu_search',
                ),
                array(
                    'text'          => 'Stats',
                    'callback_data' => 'tbg_stats_page:1',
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
            'text'          => 'Recent Links',
            'callback_data' => 'tbg_recent_page:1',
        ),
    );

    $rows[] = array(
        array(
            'text'          => 'Search Links',
            'callback_data' => 'tbg_menu_search',
        ),
        array(
            'text'          => 'Stats',
            'callback_data' => 'tbg_stats_page:1',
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
 * Inline keyboard: Previous 10 / Next 10 pagination controls plus quick actions.
 *
 * @param string $callback_prefix Callback data prefix ('tbg_recent_page', 'tbg_search_page', or 'tbg_stats_page').
 * @param int    $page            Current 1-based page number.
 * @param int    $total_pages     Total number of pages.
 * @return array
 */
function tbg_tgbot_keyboard_paginated( $callback_prefix, $page, $total_pages ) {
    $rows    = array();
    $nav_row = array();

    if ( $page > 1 ) {
        $nav_row[] = array(
            'text'          => '« Previous 10',
            'callback_data' => $callback_prefix . ':' . ( $page - 1 ),
        );
    }

    if ( $page < $total_pages ) {
        $nav_row[] = array(
            'text'          => 'Next 10 »',
            'callback_data' => $callback_prefix . ':' . ( $page + 1 ),
        );
    }

    if ( !empty( $nav_row ) ) {
        $rows[] = $nav_row;
    }

    if ( $callback_prefix === 'tbg_search_page' ) {
        $rows[] = array(
            array(
                'text'          => 'New Search',
                'callback_data' => 'tbg_menu_search',
            ),
            array(
                'text'          => 'Recent Links',
                'callback_data' => 'tbg_recent_page:1',
            ),
        );
    } elseif ( $callback_prefix === 'tbg_stats_page' ) {
        $rows[] = array(
            array(
                'text'          => 'Recent Links',
                'callback_data' => 'tbg_recent_page:1',
            ),
            array(
                'text'          => 'Search Links',
                'callback_data' => 'tbg_menu_search',
            ),
        );
    } else {
        $rows[] = array(
            array(
                'text'          => 'Make New Link',
                'callback_data' => 'tbg_menu_new_link',
            ),
            array(
                'text'          => 'Search Links',
                'callback_data' => 'tbg_menu_search',
            ),
        );
    }

    return array(
        'inline_keyboard' => $rows,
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

    // Handle paginated recent links callbacks (tbg_recent_page:<n>).
    if ( strpos( $data, 'tbg_recent_page:' ) === 0 ) {
        $page = max( 1, (int) substr( $data, strlen( 'tbg_recent_page:' ) ) );
        tbg_tgbot_reset_state( $chat_id );
        tbg_tgbot_send_recent_links( $chat_id, $page, $message_id );
        return;
    }

    // Handle paginated stats callbacks (tbg_stats_page:<n>).
    if ( strpos( $data, 'tbg_stats_page:' ) === 0 ) {
        $page = max( 1, (int) substr( $data, strlen( 'tbg_stats_page:' ) ) );
        tbg_tgbot_reset_state( $chat_id );
        tbg_tgbot_send_stats( $chat_id, $page, $message_id );
        return;
    }

    // Handle paginated search callbacks (tbg_search_page:<n>).
    if ( strpos( $data, 'tbg_search_page:' ) === 0 ) {
        $page  = max( 1, (int) substr( $data, strlen( 'tbg_search_page:' ) ) );
        $state = tbg_tgbot_get_state( $chat_id );
        $query = trim( (string) ( $state['search_query'] ?? '' ) );

        if ( $query === '' ) {
            tbg_tgbot_send_message(
                $chat_id,
                "That search session has expired. Send /search or tap <b>Search Links</b> to run a new search.",
                tbg_tgbot_keyboard_main()
            );
            return;
        }

        tbg_tgbot_send_search_results( $chat_id, $query, $page, $message_id );
        return;
    }

    switch ( $data ) {
        case 'tbg_menu_new_link':
            tbg_tgbot_reset_state( $chat_id );
            $text = "Choose how you want to shorten your link:";
            if ( $message_id > 0 ) {
                tbg_tgbot_edit_message( $chat_id, $message_id, $text, tbg_tgbot_keyboard_link_types() );
            } else {
                tbg_tgbot_send_message( $chat_id, $text, tbg_tgbot_keyboard_link_types() );
            }
            break;

        case 'tbg_recent_links':
            // Backwards compatibility for previously sent menu buttons.
            tbg_tgbot_reset_state( $chat_id );
            tbg_tgbot_send_recent_links( $chat_id, 1, $message_id );
            break;

        case 'tbg_menu_search':
            tbg_tgbot_set_state( $chat_id, 'awaiting_search_query' );
            tbg_tgbot_send_message(
                $chat_id,
                "<b>Search Links</b>\nSend a keyword, URL fragment, or title to search for, or send /cancel to abort."
            );
            break;

        case 'tbg_mode_generic':
            tbg_tgbot_set_state( $chat_id, 'awaiting_url_generic' );
            tbg_tgbot_send_message(
                $chat_id,
                "<b>Make Generic Link</b>\nSend the destination URL (starting with <code>http://</code> or <code>https://</code>), or send /cancel to abort."
            );
            break;

        case 'tbg_mode_custom':
            tbg_tgbot_set_state( $chat_id, 'awaiting_url_custom' );
            tbg_tgbot_send_message(
                $chat_id,
                "<b>Make Custom Link</b>\nStep 1 of 2: Send the destination URL (starting with <code>http://</code> or <code>https://</code>), or send /cancel to abort."
            );
            break;

        case 'tbg_cancel':
            tbg_tgbot_reset_state( $chat_id );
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
        $state = tbg_tgbot_get_state( $chat_id );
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
        tbg_tgbot_reset_state( $chat_id );
        tbg_tgbot_send_message( $chat_id, "Action cancelled.", tbg_tgbot_keyboard_main() );
        return;
    }

    if ( $command === '/start' || $command === '/newlink' ) {
        tbg_tgbot_reset_state( $chat_id );
        tbg_tgbot_send_message(
            $chat_id,
            "<b>YOURLS Link Shortener</b>\nTap below to create a new short link, browse recent links, search, or view stats:",
            tbg_tgbot_keyboard_main()
        );
        return;
    }

    if ( $command === '/recent' || $command === '/last10' ) {
        tbg_tgbot_reset_state( $chat_id );
        tbg_tgbot_send_recent_links( $chat_id, 1 );
        return;
    }

    if ( $command === '/stats' ) {
        tbg_tgbot_reset_state( $chat_id );
        tbg_tgbot_send_stats( $chat_id, 1 );
        return;
    }

    if ( $command === '/search' || $command === '/find' ) {
        $query = trim( (string) preg_replace( '/^\/\S+\s*/', '', $text ) );
        if ( $query !== '' ) {
            tbg_tgbot_set_state( $chat_id, 'idle', '', $query );
            tbg_tgbot_send_search_results( $chat_id, $query, 1 );
        } else {
            tbg_tgbot_set_state( $chat_id, 'awaiting_search_query' );
            tbg_tgbot_send_message(
                $chat_id,
                "<b>Search Links</b>\nSend a keyword, URL fragment, or title to search for, or send /cancel to abort."
            );
        }
        return;
    }

    $state = tbg_tgbot_get_state( $chat_id );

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

        case 'awaiting_search_query':
            tbg_tgbot_set_state( $chat_id, 'idle', '', $text );
            tbg_tgbot_send_search_results( $chat_id, $text, 1 );
            break;

        default:
            tbg_tgbot_send_message(
                $chat_id,
                "Use /newlink, /recent, /search, /stats, or tap a button below.",
                tbg_tgbot_keyboard_main()
            );
            break;
    }
}

/**
 * Format a page of YOURLS link rows with hyperlinked short URLs and optional title/click rows.
 *
 * @param string $escaped_header Pre-escaped HTML header label.
 * @param array  $rows           Array of DB row objects (keyword, url, title, clicks).
 * @param int    $offset         Zero-based SQL offset.
 * @param int    $total          Total matching rows.
 * @param int    $page           Current 1-based page number.
 * @param int    $total_pages    Total pages.
 * @return string
 */
function tbg_tgbot_format_links_list( $escaped_header, $rows, $offset, $total, $page, $total_pages ) {
    $show_title  = yourls_get_option( TBG_TGBOT_OPT_SHOW_TITLE, '1' ) === '1';
    $show_clicks = yourls_get_option( TBG_TGBOT_OPT_SHOW_CLICKS, '1' ) === '1';

    $start = $offset + 1;
    $end   = $offset + count( $rows );
    $lines = array(
        "<b>" . $escaped_header . "</b> (" . $start . "–" . $end . " of " . $total . " · Page " . $page . "/" . $total_pages . ")",
    );

    $index = $start;
    foreach ( $rows as $row ) {
        $short_url   = yourls_link( (string) $row->keyword );
        $long_url    = (string) $row->url;
        $title       = isset( $row->title ) ? trim( (string) $row->title ) : '';
        $clicks      = (int) $row->clicks;
        $safe_short  = tbg_tgbot_escape_html( $short_url );
        $display_url = strlen( $long_url ) > 70 ? substr( $long_url, 0, 67 ) . '...' : $long_url;
        $click_label = $clicks === 1 ? '1 click' : $clicks . ' clicks';

        $first_line = $index . '. <a href="' . $safe_short . '">' . $safe_short . '</a>';
        if ( !$show_clicks ) {
            $first_line .= ' (' . $click_label . ')';
        }

        $entry_lines = array( $first_line );

        if ( $show_title ) {
            $short_title   = $title !== '' ? tbg_tgbot_truncate_text( $title, 30 ) : '[untitled]';
            $entry_lines[] = '   <i>' . tbg_tgbot_escape_html( $short_title ) . '</i>';
        }

        $entry_lines[] = '   ' . tbg_tgbot_escape_html( $display_url );

        if ( $show_clicks ) {
            $entry_lines[] = '   Clicks: ' . $clicks;
        }

        $lines[] = implode( "\n", $entry_lines );
        $index++;
    }

    return implode( "\n\n", $lines );
}

/**
 * Format a compact paginated stats list: numbered short link followed by "(X clicks)".
 *
 * @param array $rows        Array of DB row objects (keyword, clicks).
 * @param int   $offset      Zero-based SQL offset.
 * @param int   $total       Total rows.
 * @param int   $page        Current 1-based page number.
 * @param int   $total_pages Total pages.
 * @return string
 */
function tbg_tgbot_format_stats_list( $rows, $offset, $total, $page, $total_pages ) {
    $start = $offset + 1;
    $end   = $offset + count( $rows );
    $lines = array(
        "<b>Link Stats</b> (" . $start . "–" . $end . " of " . $total . " · Page " . $page . "/" . $total_pages . ")",
    );

    $index = $start;
    foreach ( $rows as $row ) {
        $short_url   = yourls_link( (string) $row->keyword );
        $clicks      = (int) $row->clicks;
        $safe_short  = tbg_tgbot_escape_html( $short_url );
        $click_label = $clicks === 1 ? '1 click' : $clicks . ' clicks';

        $lines[] = $index . '. <a href="' . $safe_short . '">' . $safe_short . '</a> (' . $click_label . ')';
        $index++;
    }

    return implode( "\n\n", $lines );
}

/**
 * Send or update a paginated list of the most recently created links in YOURLS.
 *
 * @param string $chat_id    Telegram chat ID.
 * @param int    $page       1-based page number.
 * @param int    $message_id Optional existing message ID to edit in place.
 */
function tbg_tgbot_send_recent_links( $chat_id, $page = 1, $message_id = 0 ) {
    $table    = YOURLS_DB_TABLE_URL;
    $per_page = 10;

    $total = (int) yourls_get_db( 'read-tgbot_recent_count' )->fetchValue(
        "SELECT COUNT(*) FROM `{$table}`"
    );

    if ( $total === 0 ) {
        $empty_text = "No short links found in the database yet.";
        if ( $message_id > 0 ) {
            tbg_tgbot_edit_message( $chat_id, $message_id, $empty_text, tbg_tgbot_keyboard_main() );
        } else {
            tbg_tgbot_send_message( $chat_id, $empty_text, tbg_tgbot_keyboard_main() );
        }
        return;
    }

    $total_pages = max( 1, (int) ceil( $total / $per_page ) );
    $page        = max( 1, min( (int) $page, $total_pages ) );
    $offset      = ( $page - 1 ) * $per_page;

    $rows = yourls_get_db( 'read-tgbot_recent' )->fetchObjects(
        "SELECT `keyword`, `url`, `title`, `clicks`
         FROM `{$table}`
         ORDER BY `timestamp` DESC, `keyword` DESC
         LIMIT {$per_page} OFFSET {$offset}"
    );

    $text     = tbg_tgbot_format_links_list( 'Recent Links', is_array( $rows ) ? $rows : array(), $offset, $total, $page, $total_pages );
    $keyboard = tbg_tgbot_keyboard_paginated( 'tbg_recent_page', $page, $total_pages );

    if ( $message_id > 0 ) {
        tbg_tgbot_edit_message( $chat_id, $message_id, $text, $keyboard );
    } else {
        tbg_tgbot_send_message( $chat_id, $text, $keyboard );
    }
}

/**
 * Send or update a paginated list of link stats ordered by the configured sort option.
 *
 * @param string $chat_id    Telegram chat ID.
 * @param int    $page       1-based page number.
 * @param int    $message_id Optional existing message ID to edit in place.
 */
function tbg_tgbot_send_stats( $chat_id, $page = 1, $message_id = 0 ) {
    $table    = YOURLS_DB_TABLE_URL;
    $per_page = 10;

    $total = (int) yourls_get_db( 'read-tgbot_stats_count' )->fetchValue(
        "SELECT COUNT(*) FROM `{$table}`"
    );

    if ( $total === 0 ) {
        $empty_text = "No short links found in the database yet.";
        if ( $message_id > 0 ) {
            tbg_tgbot_edit_message( $chat_id, $message_id, $empty_text, tbg_tgbot_keyboard_main() );
        } else {
            tbg_tgbot_send_message( $chat_id, $empty_text, tbg_tgbot_keyboard_main() );
        }
        return;
    }

    $total_pages = max( 1, (int) ceil( $total / $per_page ) );
    $page        = max( 1, min( (int) $page, $total_pages ) );
    $offset      = ( $page - 1 ) * $per_page;

    $stats_sort = (string) yourls_get_option( TBG_TGBOT_OPT_STATS_SORT, 'clicks' );
    $order_by   = $stats_sort === 'recent'
        ? '`timestamp` DESC, `keyword` DESC'
        : '`clicks` DESC, `timestamp` DESC, `keyword` DESC';

    $rows = yourls_get_db( 'read-tgbot_stats' )->fetchObjects(
        "SELECT `keyword`, `clicks`
         FROM `{$table}`
         ORDER BY {$order_by}
         LIMIT {$per_page} OFFSET {$offset}"
    );

    $text     = tbg_tgbot_format_stats_list( is_array( $rows ) ? $rows : array(), $offset, $total, $page, $total_pages );
    $keyboard = tbg_tgbot_keyboard_paginated( 'tbg_stats_page', $page, $total_pages );

    if ( $message_id > 0 ) {
        tbg_tgbot_edit_message( $chat_id, $message_id, $text, $keyboard );
    } else {
        tbg_tgbot_send_message( $chat_id, $text, $keyboard );
    }
}

/**
 * Search YOURLS links by keyword, destination URL, or title with 10-per-page pagination.
 *
 * @param string $chat_id    Telegram chat ID.
 * @param string $query      Raw search string.
 * @param int    $page       1-based page number.
 * @param int    $message_id Optional existing message ID to edit in place.
 */
function tbg_tgbot_send_search_results( $chat_id, $query, $page = 1, $message_id = 0 ) {
    $query    = trim( (string) $query );
    $table    = YOURLS_DB_TABLE_URL;
    $per_page = 10;

    if ( $query === '' ) {
        tbg_tgbot_send_message(
            $chat_id,
            "Please provide a search term, e.g. <code>/search github</code>.",
            tbg_tgbot_keyboard_main()
        );
        return;
    }

    // Escape SQL LIKE wildcards so literal % and _ match as characters.
    $escaped_like = '%' . str_replace( array( '\\', '%', '_' ), array( '\\\\', '\\%', '\\_' ), $query ) . '%';
    $binds        = array(
        'like1' => $escaped_like,
        'like2' => $escaped_like,
        'like3' => $escaped_like,
    );
    $where = "WHERE `keyword` LIKE :like1 OR `url` LIKE :like2 OR `title` LIKE :like3";

    $total = (int) yourls_get_db( 'read-tgbot_search_count' )->fetchValue(
        "SELECT COUNT(*) FROM `{$table}` {$where}",
        $binds
    );

    if ( $total === 0 ) {
        $empty_text = "No links matched <code>" . tbg_tgbot_escape_html( $query ) . "</code>.";
        if ( $message_id > 0 ) {
            tbg_tgbot_edit_message( $chat_id, $message_id, $empty_text, tbg_tgbot_keyboard_main() );
        } else {
            tbg_tgbot_send_message( $chat_id, $empty_text, tbg_tgbot_keyboard_main() );
        }
        return;
    }

    $total_pages = max( 1, (int) ceil( $total / $per_page ) );
    $page        = max( 1, min( (int) $page, $total_pages ) );
    $offset      = ( $page - 1 ) * $per_page;

    $rows = yourls_get_db( 'read-tgbot_search' )->fetchObjects(
        "SELECT `keyword`, `url`, `title`, `clicks`
         FROM `{$table}`
         {$where}
         ORDER BY `timestamp` DESC, `keyword` DESC
         LIMIT {$per_page} OFFSET {$offset}",
        $binds
    );

    $header   = 'Search: "' . tbg_tgbot_escape_html( $query ) . '"';
    $text     = tbg_tgbot_format_links_list( $header, is_array( $rows ) ? $rows : array(), $offset, $total, $page, $total_pages );
    $keyboard = tbg_tgbot_keyboard_paginated( 'tbg_search_page', $page, $total_pages );

    if ( $message_id > 0 ) {
        tbg_tgbot_edit_message( $chat_id, $message_id, $text, $keyboard );
    } else {
        tbg_tgbot_send_message( $chat_id, $text, $keyboard );
    }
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

    tbg_tgbot_reset_state( $chat_id );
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

    tbg_tgbot_set_state( $chat_id, 'awaiting_keyword_custom', $url );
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

    tbg_tgbot_reset_state( $chat_id );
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
