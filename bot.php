<?php
/**
 * Bulk File Number Extractor & Cleaner Bot (With Cross-File Deduplication)
 * - Accepts multiple files (.txt, .csv, .json, .log, etc.) or pasted text
 * - Keeps entries with ONLY 1 valid 10-digit number (removes if > 1 numbers in an entry)
 * - Removes duplicate 10-digit numbers across all bulk files/texts (keeps only 1 copy)
 * - Exports clean unique 10-digit numbers into a single .txt file with exact counts
 */

define('BOT_TOKEN', '9027514020:AAEIGJhp-1z4iMzwHEWgtDf2nNG2seVYIlU');
define('API_BASE', 'https://api.telegram.org/bot' . BOT_TOKEN . '/');
define('DATA_DIR', __DIR__ . '/extractor_data');

@mkdir(DATA_DIR, 0755, true);
ignore_user_abort(true);
set_time_limit(0);
@ini_set('memory_limit', '-1');

// Acknowledge Telegram webhook immediately
if (!defined('BOT_LIB_ONLY')) {
    header('Content-Type: application/json');
    echo '{"ok":true}';
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    } else {
        while (ob_get_level()) ob_end_flush();
        flush();
    }
}

function tg($method, $params = []) {
    static $ch = null;
    if ($ch === null) $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => API_BASE . $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($params),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_TIMEOUT => 20,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_SSL_VERIFYPEER => false,
    ]);
    $res = curl_exec($ch);
    return json_decode((string)$res, true);
}

function sendMsg($chatId, $text, $keyboard = null) {
    $params = [
        'chat_id' => $chatId,
        'text' => $text,
        'parse_mode' => 'HTML',
        'disable_web_page_preview' => true,
    ];
    if ($keyboard !== null) {
        $params['reply_markup'] = $keyboard;
    }
    return tg('sendMessage', $params);
}

function sendTxtDocument($chatId, $filePath, $caption = '') {
    $ch = curl_init(API_BASE . 'sendDocument');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => [
            'chat_id' => $chatId,
            'document' => new CURLFile($filePath, 'text/plain', basename($filePath)),
            'caption' => $caption,
            'parse_mode' => 'HTML',
        ],
        CURLOPT_TIMEOUT => 60,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => false,
    ]);
    $res = curl_exec($ch);
    curl_close($ch);
    return json_decode((string)$res, true);
}

function mainMenuKb() {
    return [
        'keyboard' => [
            [['text' => '📦 EXPORT FILE'], ['text' => '📊 CURRENT COUNT']],
            [['text' => '🗑️ CLEAR SESSION']],
        ],
        'resize_keyboard' => true,
    ];
}

function sessionFile($uid) {
    return DATA_DIR . '/session_' . (int)$uid . '.json';
}

function loadSession($uid) {
    $path = sessionFile($uid);
    $default = [
        'numbers' => [],
        'files_count' => 0,
        'entries_checked' => 0,
        'skipped_multi' => 0,
        'skipped_duplicate' => 0,
        'skipped_invalid' => 0,
    ];
    if (!file_exists($path)) return $default;
    $fp = @fopen($path, 'r');
    if (!$fp) return $default;
    flock($fp, LOCK_SH);
    $raw = stream_get_contents($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    $data = json_decode((string)$raw, true);
    if (!is_array($data)) return $default;

    $merged = array_merge($default, $data);
    // Ensure unique list even if an older session file is loaded
    $merged['numbers'] = array_values(array_unique(array_map('strval', $merged['numbers'])));
    return $merged;
}

function saveSession($uid, $data) {
    $path = sessionFile($uid);
    $fp = @fopen($path, 'c+');
    if (!$fp) return false;
    flock($fp, LOCK_EX);
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    return true;
}

function clearSession($uid) {
    $path = sessionFile($uid);
    if (file_exists($path)) @unlink($path);
}

/**
 * Extracts 10-digit mobile numbers from a single line/chunk.
 * Rule: If MORE than 1 number is found in the entry, returns multi (removed/ignored).
 * If EXACTLY 1 valid 10-digit number is found, returns single + phone.
 */
function extractSingleTenDigitFromEntry($entry) {
    $text = (string)$entry;
    if (trim($text) === '') {
        return ['status' => 'empty', 'phone' => null];
    }

    // Match optional +91 / 91 / 0 followed by 10-digit mobile starting with 6-9
    preg_match_all('/(?<!\d)(?:\+91[\s\-]?|91[\s\-]?|0)?([6-9]\d{9})(?!\d)/', $text, $matches);
    $found = $matches[1] ?? [];

    $count = count($found);
    if ($count === 0) {
        return ['status' => 'none', 'phone' => null];
    }
    if ($count > 1) {
        // Rule: 1 se zyada number dikhe to remove kar dena
        return ['status' => 'multi', 'phone' => null];
    }

    $phone = $found[0];
    if (strlen($phone) === 10 && preg_match('/^[6-9]\d{9}$/', $phone)) {
        return ['status' => 'single', 'phone' => $phone];
    }

    return ['status' => 'none', 'phone' => null];
}

function processRawContentIntoSession($uid, $content, $isFile = false) {
    $session = loadSession($uid);
    if ($isFile) {
        $session['files_count']++;
    }

    // Fast O(1) lookup map for already saved unique numbers across all bulk files
    $seenMap = array_fill_keys($session['numbers'], true);

    // Normalize line endings and split line-by-line
    $normalized = str_replace(["\r\n", "\r"], "\n", (string)$content);
    $lines = explode("\n", $normalized);

    $addedNow = 0;
    $dupRemovedNow = 0;
    $multiRemovedNow = 0;
    $checkedNow = 0;

    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed === '') continue;

        $checkedNow++;
        $session['entries_checked']++;

        $res = extractSingleTenDigitFromEntry($trimmed);
        if ($res['status'] === 'single' && $res['phone'] !== null) {
            $phone = $res['phone'];
            if (isset($seenMap[$phone])) {
                // Duplicate across bulk files/entries -> keep only 1 copy
                $dupRemovedNow++;
                $session['skipped_duplicate']++;
            } else {
                $seenMap[$phone] = true;
                $session['numbers'][] = $phone;
                $addedNow++;
            }
        } elseif ($res['status'] === 'multi') {
            $multiRemovedNow++;
            $session['skipped_multi']++;
        } else {
            $session['skipped_invalid']++;
        }
    }

    saveSession($uid, $session);

    return [
        'added_now' => $addedNow,
        'dup_removed_now' => $dupRemovedNow,
        'multi_removed_now' => $multiRemovedNow,
        'checked_now' => $checkedNow,
        'total_saved' => count($session['numbers']),
        'files_count' => $session['files_count'],
    ];
}

function downloadTelegramFileContent($fileId) {
    $info = tg('getFile', ['file_id' => $fileId]);
    $filePath = $info['result']['file_path'] ?? '';
    if ($filePath === '') return null;

    $url = 'https://api.telegram.org/file/bot' . BOT_TOKEN . '/' . ltrim($filePath, '/');
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 45,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => false,
    ]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($code !== 200 || $body === false) return null;
    return (string)$body;
}

function exportNumbersFile($uid, $chatId) {
    $session = loadSession($uid);
    $numbers = array_values(array_unique($session['numbers'] ?? []));
    $totalCount = count($numbers);

    if ($totalCount === 0) {
        sendMsg(
            $chatId,
            "⚠️ <b>Koi valid 10-digit number nahi mila!</b>\n\nPehle files ya numbers bhejein (dhyaan rahe ek line mein 1 se zyada number wali line remove ho jaati hai aur duplicates mein se sirf 1 hi rakha jaata hai).",
            mainMenuKb()
        );
        return;
    }

    $tmpPath = DATA_DIR . '/numbers_' . (int)$uid . '_' . time() . '.txt';
    file_put_contents($tmpPath, implode("\n", $numbers) . "\n");

    $caption = "✅ <b>Unique Numbers Export Complete!</b>\n\n"
        . "🔢 <b>Total Unique Numbers in File:</b> <code>{$totalCount}</code>\n"
        . "📁 <b>Files Scanned:</b> <code>{$session['files_count']}</code>\n"
        . "📝 <b>Lines Checked:</b> <code>{$session['entries_checked']}</code>\n"
        . "👯 <b>Duplicates Removed:</b> <code>{$session['skipped_duplicate']}</code>\n"
        . "🚫 <b>Removed (&gt;1 Numbers):</b> <code>{$session['skipped_multi']}</code>";

    sendTxtDocument($chatId, $tmpPath, $caption);
    @unlink($tmpPath);
}

$rawInput = file_get_contents('php://input');
$update = json_decode((string)$rawInput, true);
if (!is_array($update) || !isset($update['message'])) {
    exit;
}

$msg = $update['message'];
$uid = $msg['from']['id'] ?? 0;
$chatId = $msg['chat']['id'] ?? 0;
$text = trim((string)($msg['text'] ?? ''));
$doc = $msg['document'] ?? null;

if (!$uid || !$chatId) exit;

// Commands & Menu Buttons
if ($text === '/start') {
    sendMsg(
        $chatId,
        "👋 <b>Bulk Unique 10-Digit Number Extractor Bot</b>\n\n"
        . "1️⃣ Ek ya zyada bulk files (<code>.txt</code>, <code>.csv</code>, etc.) ya text bhejein.\n"
        . "2️⃣ Agar kisi line mein <b>1 se zyada numbers</b> honge to us line ko <b>remove</b> kar diya jayega.\n"
        . "3️⃣ Agar koi number <b>duplicate</b> hoga (kisi bhi file mein repeat ho), to usmein se <b>sirf 1 number</b> rakha jayega.\n"
        . "4️⃣ Jab kaam ho jaye to <b>EXPORT FILE</b> ya <code>/export</code> dabayein.",
        mainMenuKb()
    );
    exit;
}

if ($text === '/count' || $text === '📊 CURRENT COUNT') {
    $s = loadSession($uid);
    sendMsg(
        $chatId,
        "📊 <b>Current Session Stats</b>\n\n"
        . "🔢 <b>Unique 10-Digit Numbers:</b> <code>" . count($s['numbers']) . "</code>\n"
        . "📁 <b>Files Scanned:</b> <code>{$s['files_count']}</code>\n"
        . "📝 <b>Lines Checked:</b> <code>{$s['entries_checked']}</code>\n"
        . "👯 <b>Duplicates Removed:</b> <code>{$s['skipped_duplicate']}</code>\n"
        . "🚫 <b>Removed (&gt;1 Numbers):</b> <code>{$s['skipped_multi']}</code>",
        mainMenuKb()
    );
    exit;
}

if ($text === '/export' || $text === '📦 EXPORT FILE') {
    exportNumbersFile($uid, $chatId);
    exit;
}

if ($text === '/clear' || $text === '🗑️ CLEAR SESSION') {
    clearSession($uid);
    sendMsg($chatId, "🧹 <b>Session clear ho gaya!</b> Ab nayi files ya text bhej sakte hain.", mainMenuKb());
    exit;
}

// Handle uploaded file
if (!empty($doc['file_id'])) {
    $fileName = htmlspecialchars((string)($doc['file_name'] ?? 'file'), ENT_QUOTES, 'UTF-8');
    $content = downloadTelegramFileContent($doc['file_id']);
    if ($content === null) {
        sendMsg($chatId, "❌ File download nahi ho paayi: <code>{$fileName}</code>", mainMenuKb());
        exit;
    }

    $stats = processRawContentIntoSession($uid, $content, true);
    sendMsg(
        $chatId,
        "✅ <b>File Scanned:</b> <code>{$fileName}</code>\n"
        . "➕ <b>Added (New Unique):</b> <code>{$stats['added_now']}</code>\n"
        . "👯 <b>Duplicates Skipped:</b> <code>{$stats['dup_removed_now']}</code>\n"
        . "🚫 <b>Removed (&gt;1 numbers):</b> <code>{$stats['multi_removed_now']}</code>\n"
        . "🔢 <b>Total Unique Saved So Far:</b> <code>{$stats['total_saved']}</code>\n\n"
        . "Aur files bhejein ya <b>EXPORT FILE</b> dabayein.",
        mainMenuKb()
    );
    exit;
}

// Handle pasted text
if ($text !== '') {
    $stats = processRawContentIntoSession($uid, $text, false);
    sendMsg(
        $chatId,
        "✅ <b>Text Processed</b>\n"
        . "➕ <b>Added (New Unique):</b> <code>{$stats['added_now']}</code>\n"
        . "👯 <b>Duplicates Skipped:</b> <code>{$stats['dup_removed_now']}</code>\n"
        . "🚫 <b>Removed (&gt;1 numbers):</b> <code>{$stats['multi_removed_now']}</code>\n"
        . "🔢 <b>Total Unique Saved So Far:</b> <code>{$stats['total_saved']}</code>\n\n"
        . "Aur text/files bhejein ya <b>EXPORT FILE</b> dabayein.",
        mainMenuKb()
    );
    exit;
}
