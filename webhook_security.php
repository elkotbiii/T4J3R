<?php
/**
 * Small, dependency-free validation helpers for the Telegram webhook boundary.
 */

function webhook_secret_is_valid($secret): bool
{
    return is_string($secret)
        && strlen($secret) >= 32
        && strlen($secret) <= 256
        && preg_match('/^[A-Za-z0-9_-]{32,256}$/D', $secret) === 1;
}

function webhook_secret_matches($expected, $incoming): bool
{
    return webhook_secret_is_valid($expected)
        && is_string($incoming)
        && hash_equals($expected, $incoming);
}

function webhook_decode_update($raw): ?stdClass
{
    if (!is_string($raw) || $raw === '') {
        return null;
    }
    $decoded = json_decode($raw);
    return json_last_error() === JSON_ERROR_NONE && $decoded instanceof stdClass
        ? $decoded
        : null;
}

function legacy_point_callback_is_blocked(string $data): bool
{
    $action = explode('|', $data, 2)[0];
    $blocked = [
        'member_control', 'coins', 'msfrn', 'member_info', 'member_orders', 'gift_settings',
        'asia_charge_settings', 'stars_charge_settings', 'toggle_asia_status',
        'set_asia_number', 'set_asia_points', 'set_asia_min', 'set_asia_max',
        'toggle_asia_success', 'toggle_asia_fail', 'asia_charge_stats',
        'toggle_stars_status', 'set_stars_points', 'set_stars_min', 'set_stars_max',
        'stars_charge_stats', 'admin_funding_settings', 'admin_funding_panel',
        'query_funding_channel', 'user_funding_main', 'user_active_fundings',
        'view_funding_channel', 'market_sections', 'market_edit', 'add_market_section',
        'product_edit', 'add_product', 'edit_product_price', 'edit_product_desc',
        'delete_product', 'user_market', 'buy_product', 'confirm_buy',
        'user_market_products', 'linkme', 'hdia', 'hdiaa', 'qsmsa', 'selectsrv', 'getapi', 'import',
        'CHANGE', 'setauto', 'setprice', 'setid', 'setmin', 'setmix', 'setdes',
        'setWeb', 'setkey', 'delt', 'edits', 'editss', 'delets', 'jooENT',
        'type', 'YESS', 'ADDMOL', 'skip_channel', 'getv', 'sendblock',
        'deletere', 'deletereblock', 'deysx', 'tobon', 'myrders', 'infotlb',
        'joins', 'onrshq', 'ofrshq', 'onfr', 'offr', 'rshq_toggle',
        'set_currency', 'setshare', 'funding_toggle_on', 'funding_toggle_off',
        'set_funding_terms', 'set_min_funding', 'set_funding_price',
        'set_channel_proof', 'set_join_points', 'set_leave_points', 'set_leave_penalty',
        'stars_charge_user', 'stars_charge_confirm', 'stars_charge_cancel',
        'asia_charge_user', 'asia_charge_confirm', 'asia_charge_cancel',
        'get_member_info', 'user_bot_channels', 'sAKTHAR', 'sCh', 'plus', 'hdiaa', 'coins',
        'hdiamk', 'add_market_section', 'add_product_name', 'set_product_price', 'set_product_desc',
        'query_funding_channel', 'set_min_transfer', 'get_member_orders', 'tmoil-kilwa',
    ];
    // Treat every legacy point/coin action as retired, including names that
    // were not present when the original deny-list was written.
    if (preg_match('/(?:^|_)(?:points?|coins?)(?:_|$)/i', $action)) return true;
    if (preg_match('/^(?:stars_charge|asia_charge)(?:_|$)/i', $action)) return true;
    return in_array($action, $blocked, true);
}

function legacy_point_mode_is_blocked(string $mode): bool
{
    $mode = trim($mode);
    if ($mode === '') return false;
    $blocked = [
        'transer', 'stars_charge', 'asia_charge', 'market_buy', 'buy_product',
        'user_market', 'getapi', 'selectsrv', 'import', 'jooENT', 'type',
        'YESS', 'ADDMOL', 'hdia', 'tmoil-kilwa', 'set_join_points',
        'set_leave_points', 'set_leave_penalty', 'set_daily_points', 'set_referral_points', 'set_rate', 'set_markup',
        'set_currency', 'setshare', 'plus', 'hdiaa', 'coins', 'coins2', 'msfrn', 'hdiMk0', 'hdiMk',
        'SETd', 'MJK', 'PROG', 'add_market_section', 'add_product_name', 'set_product_price',
        'set_product_desc', 'edit_product_price', 'edit_product_desc', 'query_funding_channel',
        'set_min_transfer', 'get_member_orders', 'tmoil-kilwa', 'set_asia_number', 'set_asia_points',
        'set_asia_min', 'set_asia_max', 'set_stars_points', 'set_stars_min',
        'set_stars_max', 'set_funding_terms', 'set_min_funding', 'set_funding_price',
        'get_member_info', 'stars_charge_user', 'asia_charge_user',
    ];
    if (in_array($mode, $blocked, true)) return true;
    if (preg_match('/(?:^|_)(?:points?|coins?)(?:_|$)/i', $mode)) return true;
    return (bool) preg_match('/^(?:transer|stars|asia|market_buy|buy_product|smm_order|service_order|jooENT|YESS|ADDMOL|tmoil-kilwa)(?:[-_]|$)/i', $mode);
}
