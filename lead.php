<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
$cfg = require __DIR__ . '/config.php';

function out(array $a, int $c = 200): never { http_response_code($c); echo json_encode($a, JSON_UNESCAPED_UNICODE); exit; }
function bad(string $e): never { out(['ok' => false, 'error' => $e], 400); }
function cut($s, int $n): string { return mb_substr((string)($s ?? ''), 0, $n); }

if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(['ok' => false], 405);
$raw = file_get_contents('php://input', false, null, 0, 10001);
if ($raw === false || strlen($raw) > 10000) bad('Слишком большой запрос');
$b = json_decode($raw, true);
if (!is_array($b)) bad('Некорректный запрос');

if (!empty($b['website'])) out(['ok' => true]);                       // ловушка для ботов
if (empty($b['consent'])) bad('Нужно согласие на обработку персональных данных');

$name = trim(cut($b['name'] ?? '', 60));
if (!preg_match('/^\p{L}[\p{L}\s\'’.-]{1,59}$/u', $name)) bad('Введите имя буквами, от 2 символов');

$phone  = trim(cut($b['phone'] ?? '', 20));
$digits = preg_replace('/\D/', '', $phone);
if (!preg_match('/^(?:7|8)?[2-9]\d{9}$/', $digits) || preg_match('/^(\d)\1+$/', $digits)) bad('Введите телефон в формате +7 900 000-00-00');

$email = trim(cut($b['email'] ?? '', 80));
if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) bad('Проверьте адрес почты');

$date = (string)($b['date'] ?? '');
$tz   = new DateTimeZone('Europe/Moscow');
$dt   = DateTime::createFromFormat('!Y-m-d', $date, $tz);
if (!$dt || $dt->format('Y-m-d') !== $date) bad('Выберите настоящую дату');
$diff = (int)(new DateTime('today', $tz))->diff($dt)->format('%r%a');
if ($diff < 0)  bad('Дата уже прошла');
if ($diff > 60) bad('Записываем не дальше чем на 60 дней вперёд');
if ($dt->format('w') === '0') bad('В воскресенье мы не работаем, выберите другой день');

$times = ['9:00–12:00', '12:00–15:00', '15:00–19:00'];
$bikes = ['Городской', 'Горный', 'Шоссейный', 'Детский'];
$time = in_array($b['time'] ?? '', $times, true) ? $b['time'] : null;
$bike = in_array($b['bike'] ?? '', $bikes, true) ? $b['bike'] : null;
if (!$time || !$bike) bad('Проверьте время и тип велосипеда');

$prices = ['Регулировка тормозов' => 800, 'Замена цепи' => 1500, 'Центровка колеса' => 1200,
           'Замена камеры' => 600, 'Смазка и чистка привода' => 900, 'Полное ТО' => 3500];
$picked = [];
foreach ((array)($b['works'] ?? []) as $w) if (is_string($w) && isset($prices[$w])) $picked[$w] = $prices[$w];
$total = array_sum($picked);

$lines = [
  "Новая заявка с сайта",
  "Имя: $name",
  "Телефон: $phone",
  $email !== '' ? "Email: $email" : null,
  "Когда: $date, $time",
  "Услуга: $bike",
  'Работы: ' . ($picked ? implode(', ', array_keys($picked)) . " (≈ $total ₽)" : 'определим на осмотре'),
  !empty($b['msg']) ? 'Комментарий: ' . str_replace(["\r", "\n"], ' ', cut($b['msg'], 500)) : null,
  !empty($b['call']) ? 'Просит перезвонить для подтверждения' : null,
  'Согласие на обработку персональных данных: получено ' . (new DateTime('now', $tz))->format('d.m.Y H:i') . ' (МСК)',
];
$body = implode("\n", array_filter($lines, fn($l) => $l !== null));

$headers = ['MIME-Version: 1.0', 'Content-Type: text/plain; charset=UTF-8', 'From: ' . $cfg['mail_from']];
if ($email !== '') $headers[] = 'Reply-To: ' . $email;
$ok = mail($cfg['mail_to'], mb_encode_mimeheader('Новая заявка с сайта', 'UTF-8'), $body, implode("\r\n", $headers));
if (!$ok) out(['ok' => false], 500);

// Telegram получает только уведомление без персональных данных
if (!empty($cfg['bot_token']) && !empty($cfg['chat_id']) && function_exists('curl_init')) {
  $ch = curl_init('https://api.telegram.org/bot' . $cfg['bot_token'] . '/sendMessage');
  curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5,
    CURLOPT_POSTFIELDS => http_build_query(['chat_id' => $cfg['chat_id'], 'text' => 'Пришла новая заявка!'])]);
  curl_exec($ch); curl_close($ch);
}
out(['ok' => true]);
