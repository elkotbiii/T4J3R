<?php
/**
 * Register the Telegram webhook for this deployment.
 *
 * Usage (Railway shell or any CLI):
 *   php set_webhook.php
 *   php set_webhook.php https://my-app.up.railway.app/Khadamti.php
 *
 * Needs BOT_TOKEN (env). Uses RAILWAY_PUBLIC_DOMAIN automatically when no
 * URL is given, and WEBHOOK_SECRET as Telegram secret_token.
 */
require __DIR__ . '/config.php';
require_once __DIR__ . '/webhook_security.php';

$token = BOT_TOKEN;
if ($token === '' || $token === 'توكنك') {
    fwrite(STDERR, "BOT_TOKEN is not set.\n");
    exit(1);
}

if (!defined('WEBHOOK_SECRET') || !webhook_secret_is_valid(WEBHOOK_SECRET)) {
    fwrite(STDERR, "WEBHOOK_SECRET must be 32-256 characters using only letters, numbers, underscore, or hyphen.\n");
    exit(1);
}

$url = $argv[1] ?? '';
if ($url === '') {
    $domain = getenv('RAILWAY_PUBLIC_DOMAIN') ?: '';
    if ($domain === '') {
        fwrite(STDERR, "Pass the webhook URL: php set_webhook.php https://your-app.up.railway.app/Khadamti.php\n");
        exit(1);
    }
    $url = 'https://' . $domain . '/Khadamti.php';
}

$parsedUrl = filter_var($url, FILTER_VALIDATE_URL) ? parse_url($url) : false;
if (!is_array($parsedUrl)
    || strtolower((string) ($parsedUrl['scheme'] ?? '')) !== 'https'
    || empty($parsedUrl['host'])
    || isset($parsedUrl['user'])
    || isset($parsedUrl['pass'])
    || isset($parsedUrl['fragment'])) {
    fwrite(STDERR, "Webhook URL must be a valid HTTPS URL without embedded credentials or fragments.\\n");
    exit(1);
}

$payload = ['url' => $url, 'drop_pending_updates' => false, 'max_connections' => 40];
if (defined('WEBHOOK_SECRET') && WEBHOOK_SECRET !== '') {
    $payload['secret_token'] = WEBHOOK_SECRET;
}

$ch = curl_init("https://api.telegram.org/bot{$token}/setWebhook");
if ($ch === false) {
    fwrite(STDERR, "Could not initialize Telegram API connection.\\n");
    exit(1);
}
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => $payload,
    CURLOPT_TIMEOUT => 20,
]);
$raw = curl_exec($ch);
$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
curl_close($ch);

$json = json_decode((string) $raw, true);
if ($status === 200 && ($json['ok'] ?? false) === true) {
    echo "Webhook set: {$url}\n";
    if (!empty($json['result']['secret_token'])) {
        echo "Secret token enabled.\n";
    }
    exit(0);
}

fwrite(STDERR, "Failed ({$status}): " . (string) $raw . "\n");
exit(1);
