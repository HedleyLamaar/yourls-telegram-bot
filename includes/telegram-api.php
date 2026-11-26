<?php

if ( !defined( 'YOURLS_ABSPATH' ) ) {
    die();
}

/**
 * Escape text safely for Telegram HTML parse_mode.
 *
 * @param string $text Raw string.
 * @return string
 */
function tbg_tgbot_escape_html( $text ) {
    return htmlspecialchars( (string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
}

/**
 * Perform a JSON POST request to the Telegram Bot API.
 *
 * @param string $method  Telegram Bot API method name.
 * @param array  $payload Associative array payload.
 * @return array|false Decoded JSON response or false on failure.
 */
function tbg_tgbot_api_request( $method, $payload ) {
    $token = trim( (string) yourls_get_option( TBG_TGBOT_OPT_TOKEN, '' ) );
    if ( $token === '' ) {
        return false;
    }

    $endpoint = 'https://api.telegram.org/bot' . $token . '/' . $method;
    $json     = json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

    if ( $json === false ) {
        return false;
    }

    if ( function_exists( 'curl_init' ) ) {
        $ch = curl_init( $endpoint );
        curl_setopt_array( $ch, array(
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $json,
            CURLOPT_HTTPHEADER     => array( 'Content-Type: application/json' ),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 10,
        ) );

        $response = curl_exec( $ch );
        curl_close( $ch );
    } else {
        $context = stream_context_create( array(
            'http' => array(
                'method'  => 'POST',
                'header'  => "Content-Type: application/json\r\n",
                'content' => $json,
                'timeout' => 10,
            ),
        ) );
        $response = @file_get_contents( $endpoint, false, $context );
    }

    if ( $response === false ) {
        return false;
    }

    $decoded = json_decode( $response, true );
    return is_array( $decoded ) ? $decoded : false;
}

/**
 * Send a Telegram message with optional inline keyboard.
 *
 * @param string|int $chat_id      Target Telegram chat ID.
 * @param string     $html_text    HTML-formatted message text.
 * @param array|null $reply_markup Optional inline_keyboard markup array.
 * @return array|false
 */
function tbg_tgbot_send_message( $chat_id, $html_text, $reply_markup = null ) {
    $payload = array(
        'chat_id'                  => (string) $chat_id,
        'text'                     => $html_text,
        'parse_mode'               => 'HTML',
        'disable_web_page_preview' => true,
    );

    if ( is_array( $reply_markup ) ) {
        $payload['reply_markup'] = $reply_markup;
    }

    return tbg_tgbot_api_request( 'sendMessage', $payload );
}

/**
 * Edit an existing Telegram message for smooth inline menu transitions.
 *
 * @param string|int $chat_id      Target Telegram chat ID.
 * @param int        $message_id   Message ID to edit.
 * @param string     $html_text    Updated HTML message text.
 * @param array|null $reply_markup Optional updated inline_keyboard markup.
 * @return array|false
 */
function tbg_tgbot_edit_message( $chat_id, $message_id, $html_text, $reply_markup = null ) {
    $payload = array(
        'chat_id'                  => (string) $chat_id,
        'message_id'               => (int) $message_id,
        'text'                     => $html_text,
        'parse_mode'               => 'HTML',
        'disable_web_page_preview' => true,
    );

    if ( is_array( $reply_markup ) ) {
        $payload['reply_markup'] = $reply_markup;
    }

    return tbg_tgbot_api_request( 'editMessageText', $payload );
}

/**
 * Acknowledge a Telegram callback query so the button spinner clears immediately.
 *
 * @param string $callback_query_id Callback query ID.
 * @param string $text              Optional short toast notice.
 * @return array|false
 */
function tbg_tgbot_answer_callback( $callback_query_id, $text = '' ) {
    $payload = array(
        'callback_query_id' => (string) $callback_query_id,
    );

    if ( $text !== '' ) {
        $payload['text'] = $text;
    }

    return tbg_tgbot_api_request( 'answerCallbackQuery', $payload );
}
