# YOURLS Telegram Bot

An interactive Telegram bot plugin for self-hosted [YOURLS](https://yourls.org/) instances. Create generic or custom short links, browse your 10 most recent links, copy short URLs with one tap, and optionally receive `insert_link` notifications—all stored natively in the YOURLS database with no external services or extra containers required.

## Features

* **Interactive Inline Menu (`/newlink` / `/start`):** Choose between **Make Generic Link**, **Make Custom Link**, or **Last 10 Links**.
* **Custom Keyword Retry Loop:** Automatically checks `yourls_keyword_is_reserved()` and `yourls_keyword_is_taken()` before creating a custom link. If a keyword is taken or reserved, the bot keeps you in a retry loop until you enter an available keyword or send `/cancel`.
* **One-Tap Copy Button:** Uses Telegram's native `copy_text` inline button on created links so you can copy the short URL directly to your clipboard.
* **Recent Links (`/recent` / `/last10`):** Fetches the 10 most recent links with click counts using `yourls_get_stats( 'last', 10 )`.
* **Optional Link Notifications:** Built-in toggle to send Telegram notifications on `insert_link` (with an option to skip duplicate notifications for links created via the bot itself).
* **Zero External Dependencies:** Stores settings and conversation state in the YOURLS `options` table using `yourls_get_option()` and `yourls_update_option()`.
* **Secured Webhook:** Verifies Telegram's `X-Telegram-Bot-Api-Secret-Token` header in constant time (`hash_equals`) and ignores updates from any Telegram User ID other than the configured owner.

## Requirements

* YOURLS 1.9+ (tested on YOURLS 1.10.6 / PHP 8.x)
* Public HTTPS URL for your YOURLS instance (required by Telegram webhooks)
* PHP `curl` extension (recommended; falls back to `file_get_contents`)

## Installation

1. Download or clone this repository into your YOURLS `user/plugins/` directory:
   ```bash
   cd /path/to/yourls/user/plugins
   git clone [https://github.com/HedleyLamaar/yourls-telegram-bot.git](https://github.com/HedleyLamaar/yourls-telegram-bot.git)
   ```
2. Log in to your YOURLS Admin Panel → **Manage Plugins** and click **Activate** next to **YOURLS Telegram Bot**.

## Setup

### 1. Create Your Bot in `@BotFather`
1. Message `@BotFather` on Telegram and run `/newbot` to get your **Bot Token**.
2. Run `/setcommands`, select your bot, and paste:
   ```text
   newlink - Open the new short link menu
   recent - Show the last 10 short links
   cancel - Cancel the current link creation flow
   start - Show the main menu
   ```
3. Run `/setmenubutton`, select your bot, and confirm the default **Commands** menu button.
4. Message `@userinfobot` (or `@RawDataBot`) to get your numeric **Telegram User ID**.

### 2. Generate a Webhook Secret Token
Generate a random secret token (letters, digits, `_`, or `-`):
```bash
openssl rand -hex 32
```

### 3. Configure the Plugin in YOURLS
1. Open **YOURLS Admin → Plugins → Telegram Bot**.
2. Enter your **Telegram Bot Token**, **Allowed Telegram User ID**, and **Webhook Secret Token**.
3. Click **Save Settings**.

### 4. Register the Webhook with Telegram
Replace the three placeholders below and run:
```bash
BOT_TOKEN="YOUR_BOT_TOKEN"
WEBHOOK_SECRET="YOUR_WEBHOOK_SECRET"
YOURLS_DOMAIN="[https://sho.rt](https://sho.rt)"

curl -sS -X POST "[https://api.telegram.org/bot$](https://api.telegram.org/bot$){BOT_TOKEN}/setWebhook" \
  -H "Content-Type: application/json" \
  -d "{\"url\":\"${YOURLS_DOMAIN}/telegram-webhook\",\"secret_token\":\"${WEBHOOK_SECRET}\",\"allowed_updates\":[\"message\",\"callback_query\"],\"drop_pending_updates\":true}" ; echo ""
```

Verify the webhook status:
```bash
curl -sS "[https://api.telegram.org/bot$](https://api.telegram.org/bot$){BOT_TOKEN}/getWebhookInfo" ; echo ""
```

## Troubleshooting

* **Cloudflare Free Plan (403 / Managed Challenge):** Cloudflare's Free-plan **Bot Fight Mode** can challenge automated webhook/API requests and cannot be bypassed with WAF Skip rules. If `getWebhookInfo` or `curl` shows a Cloudflare challenge, disable **Bot Fight Mode** under **Security → Bots**.
* **Fallback / 404 Redirect Plugins:** This plugin hooks `pre_load_template` at priority `1` and reserves the `telegram-webhook` slug so fallback URL plugins do not intercept webhook requests.

## License

MIT — see [LICENSE](LICENSE).
