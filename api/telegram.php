<?php
// Обработчик заявок с сайта expert-clinic.kz: проверяет данные и отправляет заявку в Telegram.
// Токен бота и chat id здесь НЕ хранятся. Они лежат в приватном файле ВНЕ папки httpdocs:
//   <папка домена>/private/telegram-config.php   (недоступен по HTTP)
// Персональные данные нигде не записываются в логи.

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function out($code, $ok) { http_response_code($code); echo json_encode(['ok' => $ok]); exit; }

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') out(405, false);

// 1. Запрос должен идти с самого сайта
$norm = function ($h) { return preg_replace('/^www\./i', '', strtolower((string)$h)); };
$host = $norm(preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? ''));
$origin = $_SERVER['HTTP_ORIGIN'] ?? ($_SERVER['HTTP_REFERER'] ?? '');
if ($origin !== '') {
    $oh = $norm(parse_url($origin, PHP_URL_HOST) ?: '');
    if ($oh !== $host) out(403, false);
}

// 2. Секретные настройки: приватный файл вне httpdocs (или переменные окружения)
$token = getenv('TELEGRAM_BOT_TOKEN') ?: '';
$chat  = getenv('TELEGRAM_CHAT_ID') ?: '';
if (!$token || !$chat) {
    $root = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/\\');          // .../httpdocs
    $candidates = [dirname($root) . '/private/telegram-config.php', dirname(__DIR__, 2) . '/private/telegram-config.php'];
    foreach ($candidates as $f) {
        if (is_file($f)) { $cfg = include $f; if (is_array($cfg)) { $token = (string)($cfg['token'] ?? ''); $chat = (string)($cfg['chat_id'] ?? ''); } break; }
    }
}
if (!$token || !$chat) out(500, false);

$d = json_decode(file_get_contents('php://input'), true);
if (!is_array($d)) $d = $_POST;

// 3. Скрытое поле-ловушка (honeypot): человек его не видит, боты заполняют
if (trim((string)($d['website'] ?? '')) !== '') out(200, true);

// 4. Слишком быстрая отправка (быстрее 3 секунд) — бот
$ms = $d['ms'] ?? null;
if (!is_numeric($ms) || (float)$ms < 3000) out(200, true);

// 5. Ограничение частоты: не больше 3 заявок за 10 минут с одного адреса (счётчик без персональных данных)
$WINDOW = 600; $MAX = 3; $now = time();
$dir = rtrim(sys_get_temp_dir(), '/\\') . '/expert_clinic_rl';
if (!is_dir($dir)) @mkdir($dir, 0700, true);
$file = $dir . '/ip_' . md5(($_SERVER['REMOTE_ADDR'] ?? 'unknown') . $token);
$times = is_file($file) ? array_values(array_filter(array_map('intval', explode(',', (string)@file_get_contents($file))), function ($t) use ($now, $WINDOW) { return $now - $t < $WINDOW; })) : [];
if (count($times) >= $MAX) out(429, false);

// 6. Проверка данных на сервере
if (empty($d['consent'])) out(400, false);                                    // согласие обязательно
$ALLOWED = ['Косметология', 'Дерматология', 'Лазерные процедуры', 'Диагностика кожи и волос', 'Омоложение', 'Трихология', 'Пептидная терапия', 'Другое'];
$topic = (string)($d['topic'] ?? '');
if (!in_array($topic, $ALLOWED, true)) out(400, false);                       // произвольный текст не пропускаем

$name = trim(preg_replace('/\s+/u', ' ', (string)($d['name'] ?? '')));
if ($name === '' || mb_strlen($name) > 60 || !preg_match('/^[\p{L}\p{M}][\p{L}\p{M}\s.\'’-]*$/u', $name)) out(400, false);

$rawPhone = (string)($d['phone'] ?? '');
if (mb_strlen($rawPhone) > 30 || !preg_match('/^[0-9+\-()\s]+$/', $rawPhone)) out(400, false);
$digits = preg_replace('/\D/', '', $rawPhone);
if (strlen($digits) < 10 || strlen($digits) > 15) out(400, false);
$phone = '+' . $digits;

// 7. Повтор того же телефона — не чаще раза в 10 минут
$pf = $dir . '/ph_' . md5($digits . $token);
if (is_file($pf) && $now - (int)@file_get_contents($pf) < $WINDOW) out(200, true);

// 8. Сообщение в Telegram (обычный текст, без разметки)
$dt = new DateTime('now', new DateTimeZone('Asia/Almaty'));
$text = "НОВАЯ ЗАЯВКА — EXPERT CLINIC\n\n" .
        "Имя: $name\n" .
        "Телефон: $phone\n" .
        "Направление: $topic\n" .
        "Дата и время: " . $dt->format('d.m.Y H:i') . " (Алматы)\n" .
        "Источник: expert-clinic.kz";
$payload = json_encode(['chat_id' => $chat, 'text' => $text, 'disable_web_page_preview' => true], JSON_UNESCAPED_UNICODE);
$url = 'https://api.telegram.org/bot' . $token . '/sendMessage';
$code = 0;
if (function_exists('curl_init')) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $payload, CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_CONNECTTIMEOUT => 5]);
    curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
} else {
    $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => "Content-Type: application/json\r\n", 'content' => $payload, 'timeout' => 10, 'ignore_errors' => true]]);
    @file_get_contents($url, false, $ctx);
    if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) $code = (int)$m[1];
}
if ($code !== 200) out(502, false);   // подробности ошибки посетителю не показываем

$times[] = $now; @file_put_contents($file, implode(',', $times), LOCK_EX);
@file_put_contents($pf, (string)$now, LOCK_EX);
out(200, true);
