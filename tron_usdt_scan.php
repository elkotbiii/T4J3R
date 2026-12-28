<?php
/**
 * Bounded, CLI-only USDT TRC-20 evidence scanner.
 *
 * It only stores provider events and verifies solidified receipts. It never
 * creates deposits and never changes wallet balances.
 *
 * Example:
 *   php tron_usdt_scan.php --max-pages=3 --max-receipts=40
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/wallet.php';

function tron_usdt_scan_bootstrap(mysqli $db): void
{
    $sql = "CREATE TABLE IF NOT EXISTS tron_usdt_scan_state (
        state_key VARCHAR(32) NOT NULL PRIMARY KEY,
        cursor_value VARCHAR(2048) NULL,
        watermark_timestamp BIGINT UNSIGNED NOT NULL DEFAULT 0,
        window_max_timestamp BIGINT UNSIGNED NULL,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    if (!$db->query($sql)) {
        throw new RuntimeException('تعذر تجهيز مؤشر ماسح TRC20: ' . $db->error);
    }
    foreach ([
        'watermark_timestamp' => 'BIGINT UNSIGNED NOT NULL DEFAULT 0',
        'window_max_timestamp' => 'BIGINT UNSIGNED NULL',
    ] as $column => $definition) {
        $check = $db->prepare("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tron_usdt_scan_state' AND COLUMN_NAME=? LIMIT 1");
        if (!$check) throw new RuntimeException('تعذر فحص مخطط مؤشر TRC20.');
        $check->bind_param('s', $column);
        $check->execute();
        $exists = (bool) $check->get_result()->fetch_assoc();
        $check->close();
        if (!$exists && !$db->query("ALTER TABLE tron_usdt_scan_state ADD COLUMN {$column} {$definition}")) {
            throw new RuntimeException('تعذر تحديث مخطط مؤشر TRC20.');
        }
    }
    // First activation starts near the present; do not crawl the entire USDT
    // contract history or treat old unrelated transfers as current deposits.
    $initialWatermark = (string) max(0, (int) floor(microtime(true) * 1000) - 600000);
    $seed = $db->prepare("INSERT IGNORE INTO tron_usdt_scan_state
        (state_key,cursor_value,watermark_timestamp,window_max_timestamp) VALUES ('events',NULL,?,NULL)");
    if (!$seed) throw new RuntimeException('تعذر تهيئة نقطة بدء ماسح TRC20.');
    $seed->bind_param('s', $initialWatermark);
    if (!$seed->execute()) throw new RuntimeException('تعذر حفظ نقطة بدء ماسح TRC20.');
    $seed->close();

    // Older scanner builds persisted a fingerprint without a fixed time window.
    // Such a cursor cannot safely be resumed with the new query parameters.
    $recover = $db->prepare("UPDATE tron_usdt_scan_state
        SET cursor_value=NULL,watermark_timestamp=GREATEST(watermark_timestamp,?),window_max_timestamp=NULL
        WHERE state_key='events' AND window_max_timestamp IS NULL
            AND (cursor_value IS NOT NULL OR watermark_timestamp=0)");
    if (!$recover) throw new RuntimeException('تعذر فحص مؤشر TRC20 القديم.');
    $recover->bind_param('s', $initialWatermark);
    if (!$recover->execute()) throw new RuntimeException('تعذر إعادة تهيئة مؤشر TRC20 القديم.');
    $recover->close();
}

/** Persist a cursor only after every event in the fetched page was handled. */
function tron_usdt_scan_save_state(mysqli $db, ?string $cursor, int $watermark, ?int $windowMax): void
{
    if ($cursor !== null && (strlen($cursor) > 2048 || preg_match('/[\\r\\n]/', $cursor))) {
        throw new InvalidArgumentException('مؤشر ترقيم TRON غير صالح.');
    }
    if ($watermark < 0 || ($windowMax !== null && $windowMax < $watermark)) {
        throw new InvalidArgumentException('نطاق توقيت ماسح TRON غير صالح.');
    }
    $stmt = $db->prepare("UPDATE tron_usdt_scan_state SET cursor_value=?,watermark_timestamp=?,window_max_timestamp=? WHERE state_key='events'");
    if (!$stmt) throw new RuntimeException('تعذر تجهيز حفظ مؤشر TRON.');
    $watermarkValue = (string) $watermark;
    $windowValue = $windowMax === null ? null : (string) $windowMax;
    $stmt->bind_param('sss', $cursor, $watermarkValue, $windowValue);
    if (!$stmt->execute()) throw new RuntimeException('تعذر حفظ مؤشر TRON.');
    $stmt->close();
}

/** Keep a ten-minute overlap behind the completed fixed scan window. */
function tron_usdt_scan_next_watermark(int $windowMax): int
{
    if ($windowMax < 0) throw new InvalidArgumentException('نهاية نافذة ماسح TRON غير صالحة.');
    return $windowMax > 600000 ? $windowMax - 600000 : 0;
}

/**
 * Run a bounded scan pass. The caller must hold the process-level DB lock.
 * Pagination state is advanced only after the page's events are durably stored.
 */
function tron_usdt_scan_once(mysqli $db, int $maxPages = 3, int $maxReceipts = 40): array
{
    if ($maxPages < 1 || $maxPages > 20 || $maxReceipts < 1 || $maxReceipts > 200) {
        throw new InvalidArgumentException('حدود تشغيل ماسح TRON خارج النطاق.');
    }
    $receivingAddress = trim((string) USDT_TRC20_ADDRESS);
    if ($receivingAddress === '') {
        throw new RuntimeException('USDT_TRC20_ADDRESS غير مضبوط؛ أوقفنا الماسح دون استهلاك API.');
    }
    tron_usdt_scan_bootstrap($db);

    $result = [
        'pages' => 0,
        'stored' => 0,
        'duplicates' => 0,
        'ignored' => 0,
        'conflicts' => 0,
        'verified' => 0,
        'quarantined' => 0,
        'receipt_pending' => 0,
        'matched' => 0,
        'unmatched' => 0,
        'amount_mismatch' => 0,
        'ambiguous' => 0,
        'deposit_closed' => 0,
    ];

    $state = $db->query("SELECT cursor_value,watermark_timestamp,window_max_timestamp FROM tron_usdt_scan_state WHERE state_key='events' LIMIT 1");
    if (!$state) throw new RuntimeException('تعذر قراءة مؤشر ماسح TRON.');
    $stateRow = $state->fetch_assoc();
    $state->free();
    $cursor = isset($stateRow['cursor_value']) && $stateRow['cursor_value'] !== ''
        ? (string) $stateRow['cursor_value'] : null;
    $watermark = max(0, (int) ($stateRow['watermark_timestamp'] ?? 0));
    $windowMax = $stateRow['window_max_timestamp'] === null
        ? (int) floor(microtime(true) * 1000)
        : (int) $stateRow['window_max_timestamp'];

    for ($pageNo = 0; $pageNo < $maxPages; $pageNo++) {
        $page = tron_usdt_fetch_events_page($cursor, $watermark, $windowMax);
        $events = $page['data'];
        foreach ($events as $event) {
            if (!is_array($event)) {
                throw new RuntimeException('صفحة TronGrid تحتوي حدثاً غير صالح؛ لم نحرّك المؤشر.');
            }
            $stored = tron_usdt_store_transfer_event($db, $event, $receivingAddress, true);
            if (!array_key_exists($stored, ['stored'=>1,'duplicate'=>1,'ignored'=>1,'conflict'=>1])) {
                throw new RuntimeException('نتيجة حفظ حدث TRON غير معروفة؛ لم نحرّك المؤشر.');
            }
            $result[$stored === 'stored' ? 'stored' : ($stored === 'duplicate' ? 'duplicates' : ($stored === 'ignored' ? 'ignored' : 'conflicts'))]++;
        }

        $next = $page['fingerprint'];
        if ($next !== null && $next !== '' && $next === $cursor) {
            throw new RuntimeException('TronGrid أعاد مؤشر الصفحة نفسه؛ أوقفنا الماسح لمنع حلقة لا نهائية.');
        }
        $result['pages']++;
        if ($next !== null && $next !== '') {
            // Keep every query parameter fixed while a fingerprint is active.
            tron_usdt_scan_save_state($db, $next, $watermark, $windowMax);
            $cursor = $next;
        } else {
            // Re-scan a ten-minute overlap on the next run to catch indexer lag and
            // events sharing a timestamp; event identity makes overlap safe.
            $watermark = tron_usdt_scan_next_watermark($windowMax);
            tron_usdt_scan_save_state($db, null, $watermark, null);
            $cursor = null;
        }
        if ($cursor === null || count($events) === 0) break;
    }

    // Retry receipts for earlier events too, not only events discovered above.
    $stmt = $db->prepare("SELECT transaction_id,event_index FROM tron_usdt_events
        WHERE status='awaiting_receipt'
            AND (receipt_checked_at IS NULL OR receipt_checked_at < NOW() - INTERVAL 1 MINUTE)
        ORDER BY receipt_checked_at IS NOT NULL ASC,receipt_checked_at ASC,created_at ASC,id ASC LIMIT ?");
    if (!$stmt) throw new RuntimeException('تعذر تجهيز قائمة إيصالات TRON المعلقة.');
    $stmt->bind_param('i', $maxReceipts);
    if (!$stmt->execute()) throw new RuntimeException('تعذر قراءة إيصالات TRON المعلقة.');
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $byTransaction = [];
    foreach ($rows as $row) {
        $txid = strtolower((string) $row['transaction_id']);
        $byTransaction[$txid][] = (int) $row['event_index'];
    }
    foreach ($byTransaction as $txid => $indices) {
        $receipt = tron_usdt_fetch_solidified_receipt($txid);
        if ($receipt === null) {
            $markChecked = $db->prepare("UPDATE tron_usdt_events SET receipt_checked_at=NOW()
                WHERE transaction_id=? AND status='awaiting_receipt'");
            if (!$markChecked) throw new RuntimeException('تعذر تسجيل وقت إعادة محاولة إيصال TRC20.');
            $markChecked->bind_param('s', $txid);
            if (!$markChecked->execute()) throw new RuntimeException('تعذر تسجيل وقت إعادة محاولة إيصال TRC20.');
            $markChecked->close();
            $result['receipt_pending'] += count($indices);
            continue;
        }
        foreach ($indices as $eventIndex) {
            $verified = tron_usdt_verify_stored_event($db, $txid, $eventIndex, $receipt);
            if ($verified === 'verified') $result['verified']++;
            elseif ($verified === 'review_required') {
                $result['quarantined']++;
                continue;
            } elseif ($verified !== 'already_verified') {
                throw new RuntimeException('تغيرت حالة حدث TRON أثناء المراجعة؛ أوقفنا الدورة للفحص.');
            }
            $match = tron_usdt_match_verified_event($db, $txid, $eventIndex, $receivingAddress);
            if ($match === 'matched') $result['matched']++;
            elseif ($match === 'unmatched') $result['unmatched']++;
            elseif ($match === 'amount_mismatch') $result['amount_mismatch']++;
            elseif ($match === 'ambiguous') $result['ambiguous']++;
            elseif ($match === 'deposit_not_pending') $result['deposit_closed']++;
        }
    }

    // A customer may submit the TXID after the chain event was first indexed.
    // Retry verified, still-unmatched events without re-fetching their receipts.
    $retry = $db->prepare("SELECT transaction_id,event_index FROM tron_usdt_events
        WHERE status='pending_review' AND match_status='unmatched'
            AND (match_checked_at IS NULL OR match_checked_at < NOW() - INTERVAL 1 MINUTE)
        ORDER BY match_checked_at IS NOT NULL ASC,match_checked_at ASC,created_at ASC,id ASC LIMIT ?");
    if (!$retry) throw new RuntimeException('تعذر تجهيز قائمة تحويلات TRC20 غير المرتبطة.');
    $retry->bind_param('i', $maxReceipts);
    if (!$retry->execute()) throw new RuntimeException('تعذر قراءة تحويلات TRC20 غير المرتبطة.');
    $retryRows = $retry->get_result()->fetch_all(MYSQLI_ASSOC);
    $retry->close();
    foreach ($retryRows as $row) {
        $match = tron_usdt_match_verified_event(
            $db,
            (string) $row['transaction_id'],
            (int) $row['event_index'],
            $receivingAddress
        );
        if ($match === 'matched') $result['matched']++;
        elseif ($match === 'unmatched') $result['unmatched']++;
        elseif ($match === 'amount_mismatch') $result['amount_mismatch']++;
        elseif ($match === 'ambiguous') $result['ambiguous']++;
        elseif ($match === 'deposit_not_pending') $result['deposit_closed']++;
    }

    return $result;
}

function tron_usdt_scan_main(array $argv): int
{
    if (PHP_SAPI !== 'cli') {
        fwrite(STDERR, "CLI only.\\n");
        return 2;
    }
    $maxPages = 3;
    $maxReceipts = 40;
    foreach (array_slice($argv, 1) as $arg) {
        if (preg_match('/^--max-pages=([0-9]{1,2})$/D', $arg, $m)) $maxPages = (int) $m[1];
        elseif (preg_match('/^--max-receipts=([0-9]{1,3})$/D', $arg, $m)) $maxReceipts = (int) $m[1];
        else {
            fwrite(STDERR, "Usage: php tron_usdt_scan.php [--max-pages=1..20] [--max-receipts=1..200]\\n");
            return 2;
        }
    }

    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $db = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, DB_PORT);
    $db->set_charset('utf8mb4');
    try {
        $lock = $db->query("SELECT GET_LOCK('kilwa_tron_usdt_scanner', 0) AS acquired")->fetch_assoc();
        if ((int) ($lock['acquired'] ?? 0) !== 1) {
            fwrite(STDERR, "Another TRC20 scan is already running.\\n");
            return 3;
        }
        try {
            wallet_bootstrap($db);
            tron_usdt_scan_bootstrap($db);
            $summary = tron_usdt_scan_once($db, $maxPages, $maxReceipts);
            fwrite(STDOUT, json_encode($summary, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL);
        } finally {
            $db->query("SELECT RELEASE_LOCK('kilwa_tron_usdt_scanner')");
        }
        return 0;
    } catch (Throwable $e) {
        fwrite(STDERR, 'TRC20 scan failed: ' . $e->getMessage() . PHP_EOL);
        return 1;
    } finally {
        $db->close();
    }
}

if (isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    exit(tron_usdt_scan_main($argv));
}
