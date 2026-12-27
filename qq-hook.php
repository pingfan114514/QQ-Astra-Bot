<?php
declare(strict_types=1);

// 站长复制这个入口并按成员面板提示命名，无须修改代码。
if (!preg_match('/\Aqq-([a-f0-9]{32})\.php\z/', basename(__FILE__), $match)) {
    http_response_code(404);
    exit;
}
define('QQ_WEBHOOK_ALIAS', $match[1]);
require __DIR__ . '/webhook.php';
