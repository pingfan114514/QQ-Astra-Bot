<?php
declare(strict_types=1);

require __DIR__ . '/app.php';
select_callback_bot();
$givenKey = (string)($_GET['key'] ?? '');
$expectedKey = (string)app_config()['worker_key'];
if ($givenKey === '' || !hash_equals($expectedKey, $givenKey)) {
    http_response_code(403);
    exit('Forbidden');
}
if (function_exists('set_time_limit')) {
    @set_time_limit(110);
}
$processed = process_webhook_queue(10);
json_response(['ok' => true, 'processed' => $processed]);
