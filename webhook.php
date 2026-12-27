<?php
declare(strict_types=1);

require __DIR__ . '/app.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['error' => 'method not allowed'], 405);
}
select_callback_bot(defined('QQ_WEBHOOK_ALIAS') ? QQ_WEBHOOK_ALIAS : null);

$rawBody = file_get_contents('php://input');
if (!is_string($rawBody) || $rawBody === '' || strlen($rawBody) > 1048576) {
    json_response(['error' => 'invalid body'], 400);
}
$packet = json_decode($rawBody, true);
if (!is_array($packet)) {
    json_response(['error' => 'invalid json'], 400);
}

try {
    $secret = qq_secret();
    if ($secret === '') {
        json_response(['error' => '请先配置 QQ 机器人凭据'], 503);
    }
    if ((int)($packet['op'] ?? -1) === 13) {
        $data = is_array($packet['d'] ?? null) ? $packet['d'] : [];
        $plainToken = (string)($data['plain_token'] ?? '');
        $eventTimestamp = (string)($data['event_ts'] ?? '');
        if ($plainToken === '' || $eventTimestamp === '') {
            json_response(['error' => 'invalid validation'], 400);
        }
        json_response([
            'plain_token' => $plainToken,
            'signature' => sign_qq_validation($eventTimestamp, $plainToken, $secret),
        ]);
    }

    $timestamp = request_header('X-Signature-Timestamp');
    $signature = request_header('X-Signature-Ed25519');
    if ($timestamp === '' || $signature === '' || !verify_qq_signature($rawBody, $timestamp, $signature, $secret)) {
        json_response(['error' => 'invalid signature'], 401);
    }
    set_setting('webhook_last_received', (string)time());
    set_setting('webhook_last_event', (string)($packet['t'] ?? ('op:' . (int)($packet['op'] ?? -1))));
    write_diagnostic_log('收到QQ回调', ['事件类型' => (string)($packet['t'] ?? ('op:' . (int)($packet['op'] ?? -1))), '事件ID' => (string)($packet['id'] ?? ''), '消息ID' => (string)($packet['d']['id'] ?? '')]);

    $isButton = is_group_button($packet);
    if ((int)($packet['op'] ?? -1) !== 0 || (!$isButton && ($packet['t'] ?? '') !== 'GROUP_AT_MESSAGE_CREATE')) {
        json_response(['op' => 12, 'd' => 0]);
    }
    $eventKey = enqueue_group_message($packet, $rawBody);
    if ($eventKey === null) {
        write_diagnostic_log('跳过重复或无效消息', ['消息ID' => (string)($packet['d']['id'] ?? '')]);
        json_response(['op' => 12, 'd' => 0]);
    }

    ignore_user_abort(true);
    http_response_code(200);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo '{"op":12,"d":0}';
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    } else {
        if (ob_get_level() > 0) {
            ob_end_flush();
        }
        flush();
    }
    if (function_exists('set_time_limit')) {
        @set_time_limit(110);
    }
    if ($isButton) {
        acknowledge_menu_click($packet['d']);
    }
    process_webhook_queue(1, $eventKey);
    exit;
} catch (Throwable $error) {
    write_diagnostic_log('回调处理失败', ['消息ID' => (string)($packet['d']['id'] ?? ''), '错误' => safe_diagnostic_error($error)]);
    if (headers_sent()) {
        exit;
    }
    json_response(['error' => 'webhook processing failed'], 500);
}
