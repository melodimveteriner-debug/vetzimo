<?php
declare(strict_types=1);
// Testler için sahte Netgsm v3 + WhatsApp Cloud API sunucusu (php -S ile çalışır). Gerçek API'nin davranışını taklit eder:
// her token yenilemesi yeni refresh token döner ve öncekini (ve önceki erişim belirtecini) geçersiz kılar.
// Durum MOCK_STATE dosyasında, kilitle tutulur (eşzamanlı istekler için).
$file = getenv('MOCK_STATE') ?: sys_get_temp_dir().'/netgsm-mock.json';
$fh = fopen($file, 'c+'); flock($fh, LOCK_EX);
$state = json_decode((string)stream_get_contents($fh), true) ?: ['refresh' => 'test-api-key-0000000000000001', 'access' => '', 'sent' => [], 'wa' => [], 'refreshes' => 0, 'badRefresh' => 0, 'mode' => ''];
$save = function () use (&$state, $fh) { ftruncate($fh, 0); rewind($fh); fwrite($fh, json_encode($state, JSON_UNESCAPED_UNICODE)); fflush($fh); flock($fh, LOCK_UN); fclose($fh); };
$out = function (int $code, array $body) use ($save) { $save(); http_response_code($code); header('Content-Type: application/json'); echo json_encode($body, JSON_UNESCAPED_UNICODE); exit; };
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$in = json_decode((string)file_get_contents('php://input'), true) ?: [];
$auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
if ($path === '/auth/v3/token/refresh') {
    usleep(50000);
    if (($in['refresh_token'] ?? '') !== $state['refresh']) { $state['badRefresh']++; $out(401, ['error' => 'invalid_refresh_token']); }
    $state['refreshes']++;
    $state['access'] = 'acc-'.bin2hex(random_bytes(8));
    $state['refresh'] = 'ref-'.bin2hex(random_bytes(12));
    $out(200, ['access_token' => $state['access'], 'token_type' => 'Bearer', 'expires_in' => 86400, 'refresh_token' => $state['refresh']]);
}
if (str_starts_with($path, '/sms/v3/')) {
    if ($auth !== 'Bearer '.$state['access'] || $state['access'] === '') $out(401, ['code' => 'UNAUTHENTICATED']);
    if ($path === '/sms/v3/send') {
        if ($state['mode'] === '503') { $state['mode'] = ''; $out(503, ['code' => 'UNAVAILABLE']); }
        if ($state['mode'] === '429') { $state['mode'] = ''; $out(429, ['code' => 'RATE_LIMITED']); }
        if (($in['sender'] ?? '') !== 'VETZIMO') $out(422, ['code' => 'REJECTED_HEADER']);
        $m = $in['messages'][0] ?? [];
        if (str_ends_with((string)($m['recipient'] ?? ''), '99')) {
            $out(202, ['jobId' => 'J'.count($state['sent']).'r', 'status' => 'QUEUED', 'accepted' => 0, 'rejected' => 1, 'rejectedItems' => [['index' => 0, 'recipient' => $m['recipient'], 'reason' => 'INVALID_NUMBER']]]);
        }
        $job = 'J'.(count($state['sent']) + 1);
        $state['sent'][] = ['job' => $job, 'to' => $m['recipient'] ?? '', 'text' => $m['text'] ?? '', 'encoding' => $in['encoding'] ?? '', 'ref' => $in['referenceId'] ?? '', 'iys' => $in['iysFilter'] ?? ''];
        $out(202, ['jobId' => $job, 'status' => 'QUEUED', 'accepted' => 1, 'rejected' => 0, 'rejectedItems' => [], 'referenceId' => $in['referenceId'] ?? null]);
    }
    if ($path === '/sms/v3/balance') $out(200, ['code' => '00', 'balance' => (string)(5000 - count($state['sent'])), 'type' => 'AdetSMS']);
    if ($path === '/sms/v3/senders') $out(200, ['senders' => [['name' => 'VETZIMO', 'type' => 'STANDARD', 'usable' => true, 'reason' => ''], ['name' => 'ESKIBASLIK', 'type' => 'STANDARD', 'usable' => false, 'reason' => 'EXPIRED']]]);
    if ($path === '/sms/v3/report') {
        $jobs = explode(',', (string)($_GET['jobIds'] ?? ''));
        $out(200, ['count' => count($jobs), 'page' => 1, 'reports' => array_map(static fn($j) => ['jobId' => $j, 'status' => str_ends_with($j, '3') ? 'NOT_DELIVERED' : 'DELIVERED', 'failReason' => str_ends_with($j, '3') ? 'Kapsama dışı' : null], $jobs)]);
    }
    $out(404, ['code' => 'NOT_FOUND']);
}
if (preg_match('~^/v\d+\.\d/(\d+)/messages$~', $path, $mm)) {
    if ($auth !== 'Bearer wa-test-token-0123456789-abcdefghijklmnop') $out(401, ['error' => ['message' => 'Invalid OAuth access token']]);
    $state['wa'][] = ['phoneId' => $mm[1], 'to' => $in['to'] ?? '', 'template' => $in['template']['name'] ?? '', 'param' => $in['template']['components'][0]['parameters'][0]['text'] ?? ''];
    $out(200, ['messaging_product' => 'whatsapp', 'contacts' => [['wa_id' => $in['to'] ?? '']], 'messages' => [['id' => 'wamid.'.count($state['wa'])]]]);
}
if ($path === '/__state') $out(200, $state);
if ($path === '/__mode') { $state['mode'] = (string)($_GET['m'] ?? ''); $out(200, ['ok' => true]); }
$out(404, ['error' => 'yok']);
