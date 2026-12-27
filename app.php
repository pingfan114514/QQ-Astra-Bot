<?php
declare(strict_types=1);

require_once __DIR__ . '/menu.php';
require_once __DIR__ . '/accounts.php';
require_once __DIR__ . '/features.php';
require_once __DIR__ . '/network.php';

function site_config(): array
{
    static $config;
    if ($config === null) {
        $file = __DIR__ . '/app-config.php';
        if (!is_file($file)) {
            throw new RuntimeException('尚未完成首次设置，请打开 install.php。');
        }
        $config = require $file;
    }
    return $config;
}

function storage_directory(): string
{
    $root = __DIR__ . '/storage';
    return bot_id() === '' ? $root : $root . '/bots/' . bot_id();
}

function locked_store(string $directory, string $name, string $key, callable $mutator, bool $readOnly): mixed
{
    if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('无法创建 storage 目录，请检查网站目录写入权限。');
    }
    $lock = fopen($directory . '/' . $name . '.lock', 'c');
    $canMigrate = $name === 'state' && bot_id() === '';
    if ($lock === false || !flock($lock, $readOnly && !$canMigrate ? LOCK_SH : LOCK_EX)) {
        throw new RuntimeException('无法锁定本地状态文件。');
    }
    try {
        $path = $directory . '/' . $name . '.json';
        clearstatcache(true, $path);
        $state = [];
        $legacy = false;
        if (is_file($path)) {
            $contents = file_get_contents($path);
            if (!is_string($contents) || $contents === '') {
                throw new RuntimeException('无法读取本地数据，请检查文件权限和备份。');
            }
            // 旧站长数据在原锁内原子升级，保留消息去重记录和队列。
            $legacy = $canMigrate && !str_starts_with($contents, 'v1:');
            if (!$legacy) {
                if (!str_starts_with($contents, 'v1:')) {
                    throw new RuntimeException('本地数据格式无效。');
                }
                $contents = decrypt_value(substr($contents, 3), $key);
            }
            $state = json_decode($contents, true);
            if (!is_array($state)) {
                throw new RuntimeException('本地数据损坏，请检查 storage 备份。');
            }
        }
        $result = $mutator($state);
        if ($readOnly && !$legacy) {
            return $result;
        }
        $json = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_string($json)) {
            throw new RuntimeException('无法保存本地状态。');
        }
        $temporaryPath = $path . '.tmp';
        $sealed = 'v1:' . encrypt_value($json, $key);
        if (file_put_contents($temporaryPath, $sealed, LOCK_EX) !== strlen($sealed) || !rename($temporaryPath, $path)) {
            @unlink($temporaryPath);
            throw new RuntimeException('无法写入本地数据，请检查 storage 目录写入权限。');
        }
        @chmod($path, 0600);
        return $result;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function state_transaction(callable $mutator, bool $readOnly = false): mixed
{
    return locked_store(storage_directory(), 'state', app_config()['encryption_key'], static function (array &$state) use ($mutator): mixed {
        $state += ['settings' => [], 'owners' => [], 'models' => [], 'history' => [], 'events' => []];
        return $mutator($state);
    }, $readOnly);
}

function state_read(callable $reader): mixed
{
    return state_transaction(static fn(array &$state): mixed => $reader($state), true);
}

function setting(string $key, string $default = ''): string
{
    return state_read(static fn(array &$state): string => (string)($state['settings'][$key] ?? $default));
}

function set_setting(string $key, string $value): void
{
    state_transaction(static function (array &$state) use ($key, $value): void {
        $state['settings'][$key] = $value;
    });
}

function group_owner(string $groupOpenid): string
{
    return state_read(static fn(array &$state): string => (string)($state['owners'][$groupOpenid] ?? ''));
}

function bind_group_owner(string $groupOpenid, string $userOpenid): bool
{
    return state_transaction(static function (array &$state) use ($groupOpenid, $userOpenid): bool {
        if (isset($state['owners'][$groupOpenid])) {
            return false;
        }
        $state['owners'][$groupOpenid] = $userOpenid;
        return true;
    });
}

function get_group_model(string $groupOpenid): string
{
    return state_read(static fn(array &$state): string => (string)($state['models'][$groupOpenid] ?? ''));
}

function set_group_model(string $groupOpenid, string $model, bool $shared = false): void
{
    state_transaction(static function (array &$state) use ($groupOpenid, $model, $shared): void {
        $state[$shared ? 'shared_models' : 'models'][$groupOpenid] = $model;
    });
}

function delete_group_model(string $groupOpenid, bool $shared = false): void
{
    state_transaction(static function (array &$state) use ($groupOpenid, $shared): void {
        unset($state[$shared ? 'shared_models' : 'models'][$groupOpenid]);
    });
}

function all_group_owners(): array
{
    return state_read(static function (array &$state): array {
        $rows = [];
        $key = ($state['settings']['source'] ?? '') === 'shared' ? 'shared_models' : 'models';
        foreach ($state['owners'] as $groupId => $ownerId) {
            $rows[] = ['group_openid' => $groupId, 'owner_openid' => $ownerId, 'model_id' => $state[$key][$groupId] ?? ''];
        }
        return $rows;
    });
}

function enqueue_group_message(array $packet, string $payload): ?string
{
    $groupId = (string)($packet['d']['group_openid'] ?? '');
    $messageId = (string)($packet['d']['id'] ?? '');
    if ($groupId === '' || $messageId === '') {
        write_diagnostic_log('缺少群或消息标识', ['消息ID' => $messageId]);
        return null;
    }
    // 同一条群消息的重投可能有不同的外层事件 ID。
    $kind = $packet['t'] === 'INTERACTION_CREATE' ? "button\0" : '';
    $eventKey = hash('sha256', $kind . $groupId . "\0" . $messageId);
    $eventId = (string)($packet['id'] ?? '');
    $legacyKey = hash('sha256', $eventId !== '' ? $eventId : $messageId . $payload);
    return state_transaction(static function (array &$state) use ($eventKey, $legacyKey, $payload): ?string {
        if (isset($state['events'][$eventKey]) ||
            in_array($state['events'][$legacyKey]['state'] ?? '', ['done', 'processing'], true)) {
            return null;
        }
        $day = usage_day();
        $state['received'][$day] = ($state['received'][$day] ?? 0) + 1;
        $state['received'] = array_slice($state['received'], -30, null, true);
        $state['events'][$eventKey] = [
            'payload' => $payload, 'state' => 'queued', 'attempts' => 0,
            'received_at' => time(), 'updated_at' => time(),
        ];
        return $eventKey;
    });
}

function chat_history(string $group, string $user): array
{
    $saved = state_read(static fn(array $state) => $state['history'][$group][$user] ?? []);
    if (is_string($saved)) {
        $saved = json_decode(decrypt_value($saved), true);
    }
    $messages = [];
    foreach (is_array($saved) ? $saved : [] as $item) {
        if (!is_array($item) || !is_string($item['content'] ?? null)) {
            continue;
        }
        $role = count($messages) % 2 === 0 ? 'user' : 'assistant';
        if (($item['role'] ?? '') === $role) {
            $messages[] = ['role' => $role, 'content' => mb_safe_substr($item['content'], 2000)];
        }
    }
    if (count($messages) % 2 !== 0) {
        array_pop($messages);
    }
    return array_slice($messages, -8);
}

function store_chat_history(string $group, string $user, array $history): void
{
    $text = json_encode(array_slice($history, -8), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $encrypted = encrypt_value($text);
    state_transaction(static function (array &$state) use ($group, $user, $encrypted): void {
        $state['history'][$group][$user] = $encrypted;
    });
}

function encrypt_value(string $value, ?string $encodedKey = null): string
{
    if ($value === '') {
        return '';
    }
    $key = base64_decode($encodedKey ?? app_config()['encryption_key'], true);
    if (!is_string($key) || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
        throw new RuntimeException('服务器密钥配置无效。');
    }
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    return base64_encode($nonce . sodium_crypto_secretbox($value, $nonce, $key));
}

function decrypt_value(string $encoded, ?string $encodedKey = null): string
{
    if ($encoded === '') {
        return '';
    }
    $raw = base64_decode($encoded, true);
    $nonceLength = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
    if (!is_string($raw) || strlen($raw) <= $nonceLength) {
        throw new RuntimeException('本地文件中的加密凭据格式无效。');
    }
    $key = base64_decode($encodedKey ?? app_config()['encryption_key'], true);
    if (!is_string($key) || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
        throw new RuntimeException('服务器密钥配置无效。');
    }
    $plain = sodium_crypto_secretbox_open(substr($raw, $nonceLength), substr($raw, 0, $nonceLength), $key);
    if (!is_string($plain)) {
        throw new RuntimeException('无法解密本地文件中的凭据。');
    }
    return $plain;
}

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function json_response(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function request_header(string $name): string
{
    $serverName = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
    if (isset($_SERVER[$serverName])) {
        return trim((string)$_SERVER[$serverName]);
    }
    if (function_exists('getallheaders')) {
        foreach (getallheaders() as $header => $value) {
            if (strcasecmp($header, $name) === 0) {
                return trim((string)$value);
            }
        }
    }
    return '';
}

function qq_secret(): string
{
    return decrypt_value(setting('qq_secret'));
}

function qq_access_token(): string
{
    $cachedToken = decrypt_value(setting('qq_access_token'));
    $expiresAt = (int)setting('qq_access_token_expires', '0');
    if ($cachedToken !== '' && $expiresAt > time() + 120) {
        return $cachedToken;
    }

    $appId = setting('qq_app_id');
    $secret = qq_secret();
    if ($appId === '' || $secret === '') {
        throw new RuntimeException('请先在网页面板保存 QQ AppID 和 AppSecret。');
    }
    $response = http_json('https://bots.qq.com/app/getAppAccessToken', '', [
        'appId' => $appId,
        'clientSecret' => $secret,
    ], 15000);
    $token = (string)($response['access_token'] ?? '');
    if ($token === '') {
        throw new RuntimeException('QQ 官方接口没有返回 access_token。');
    }
    $expiresIn = max(300, (int)($response['expires_in'] ?? 7200));
    set_setting('qq_access_token', encrypt_value($token));
    set_setting('qq_access_token_expires', (string)(time() + $expiresIn));
    return $token;
}

function http_json(
    string $url,
    string $authToken,
    array $payload,
    int $timeoutMs = 30000,
    string $method = 'POST',
    string $authScheme = 'Bearer',
    bool $shared = false
): array
{
    if (!function_exists('curl_init')) {
        throw new RuntimeException('主机未启用 PHP cURL 扩展。');
    }
    $memberApi = bot_id() !== '' && $authScheme === 'Bearer' && $url !== 'https://bots.qq.com/app/getAppAccessToken';
    $headers = ['Accept: application/json', 'Content-Type: application/json'];
    if ($authToken !== '') {
        $headers[] = 'Authorization: ' . $authScheme . ' ' . $authToken;
    }
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT_MS => $timeoutMs,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
    ];
    if ($method !== 'GET') {
        $options[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
    [$raw, $status] = network_request($url, $options, http_endpoint_label($url), $memberApi, $shared);
    if ($authScheme === 'QQBot' && $status >= 200 && $status < 300 && trim($raw) === '') {
        return [];
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        throw new RuntimeException('接口（' . http_endpoint_label($url) . '）返回了无效 JSON。');
    }
    $qqCode = $authScheme === 'QQBot' ? (int)($data['code'] ?? 0) : 0;
    if ($status < 200 || $status >= 300 || $qqCode !== 0) {
        $detail = (string)($data['error']['message'] ?? $data['message'] ?? '');
        foreach (array_filter([$authToken]) as $sensitiveValue) {
            $detail = str_replace($sensitiveValue, '[已隐藏]', $detail);
        }
        $codeLabel = $qqCode !== 0 ? '，QQ 错误码 ' . $qqCode : '';
        throw new RuntimeException('接口（' . http_endpoint_label($url) . '）HTTP ' . $status . $codeLabel . ($detail !== '' ? '：' . mb_safe_substr($detail, 300) : '。'), $qqCode ?: $status);
    }
    return $data;
}

function http_endpoint_label(string $url): string
{
    $path = (string)(parse_url($url, PHP_URL_PATH) ?? '');
    if (str_ends_with($path, '/app/getAppAccessToken')) {
        return 'QQ 获取访问令牌';
    }
    if (str_contains($path, '/interactions/')) {
        return 'QQ 按钮应答';
    }
    if (str_contains($path, '/v2/groups/')) {
        return str_ends_with($path, '/messages') ? 'QQ 群消息发送' : 'QQ 群管理';
    }
    if (preg_match('~/chat/completions$~', $path)) {
        return '模型聊天 API';
    }
    if (preg_match('~/models$~', $path)) {
        return '模型列表 API';
    }
    return 'HTTPS 请求';
}

function normalize_api_base(string $value): string
{
    $value = trim($value);
    if ($value === '' || strlen($value) > 2048) {
        throw new RuntimeException('请填写 OpenAI 兼容 API 基础地址。');
    }
    $parts = parse_url($value);
    if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) ||
        !in_array(strtolower($parts['scheme']), ['https', 'http'], true) ||
        isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
        throw new RuntimeException('API 地址格式不正确。');
    }
    if (strtolower($parts['scheme']) === 'http' && !in_array(strtolower($parts['host']), ['localhost', '127.0.0.1'], true)) {
        throw new RuntimeException('远程 API 地址必须使用 HTTPS。');
    }
    if (bot_id() !== '' && strtolower($parts['scheme']) !== 'https') {
        throw new RuntimeException('成员请使用公网 HTTPS 模型接口。');
    }
    $path = rtrim((string)($parts['path'] ?? ''), '/');
    $path = preg_replace('~/(?:chat/completions|models)$~i', '', $path) ?? $path;
    if ($path === '') {
        $path = '/v1';
    }
    $port = isset($parts['port']) ? ':' . $parts['port'] : '';
    return strtolower($parts['scheme']) . '://' . $parts['host'] . $port . $path;
}

function fetch_model_ids(string $baseUrl, string $apiKey): array
{
    $data = http_json(rtrim($baseUrl, '/') . '/models', $apiKey, [], 25000, 'GET');
    if (!isset($data['data']) || !is_array($data['data'])) {
        throw new RuntimeException('模型接口没有返回 data 模型列表。');
    }
    $models = [];
    foreach ($data['data'] as $item) {
        $id = is_array($item) ? trim((string)($item['id'] ?? '')) : '';
        if ($id !== '' && strlen($id) <= 200 && !preg_match('/[\x00-\x1F\x7F]/', $id)) {
            $models[$id] = true;
        }
    }
    $models = array_keys($models);
    sort($models, SORT_NATURAL | SORT_FLAG_CASE);
    if (!$models) {
        throw new RuntimeException('该接口没有返回可选择的模型。');
    }
    return array_slice($models, 0, 1000);
}

function complete_chat(
    string $model, string $prompt, array $history, array $images, string $effort,
    string $system, string $baseUrl, string $apiKey, bool $shared
): string {

    if ($baseUrl === '') {
        throw new RuntimeException('请先在网页面板配置自定义 API。');
    }
    $content = $images ? [['type' => 'text', 'text' => $prompt], ...$images] : $prompt;
    $payload = [
        'model' => $model,
        'messages' => [
            ['role' => 'system', 'content' => $system],
            ...$history,
            ['role' => 'user', 'content' => $content],
        ],
        'stream' => false,
    ];
    if ($effort !== 'auto') {
        $payload['reasoning_effort'] = $effort;
    }
    $data = http_json(rtrim($baseUrl, '/') . '/chat/completions', $apiKey, $payload, 90000, shared: $shared);
    $content = $data['choices'][0]['message']['content'] ?? '';
    if (is_array($content)) {
        $content = implode('', array_map(static fn($part) => is_array($part) ? (string)($part['text'] ?? '') : '', $content));
    }
    $content = trim((string)$content);
    if ($content === '') {
        throw new RuntimeException('所选模型没有返回文字回复。');
    }
    return $content;
}

function mb_safe_substr(string $value, int $length): string
{
    if (function_exists('mb_substr')) {
        return mb_substr($value, 0, $length, 'UTF-8');
    }
    $characters = preg_split('//u', $value, -1, PREG_SPLIT_NO_EMPTY);
    if (!is_array($characters)) {
        return substr($value, 0, $length);
    }
    return implode('', array_slice($characters, 0, $length));
}

function safe_diagnostic_error(Throwable $error): string
{
    return mb_safe_substr(redact_diagnostic_text($error->getMessage()), 300);
}

function redact_diagnostic_text(string $value): string
{
    static $secrets = null;
    try {
        if ($secrets === null) {
            $settings = state_read(static fn(array $state): array => $state['settings']);
            $secrets = [
                decrypt_value($settings['qq_secret'] ?? ''), decrypt_value($settings['api_key'] ?? ''),
                decrypt_value($settings['qq_access_token'] ?? ''), $settings['claim_code'] ?? '',
                app_config()['worker_key'] ?? '', app_config()['encryption_key'] ?? '',
            ];
        }
        foreach ($secrets as $secret) {
            if ($secret !== '') {
                $value = str_replace($secret, '[已隐藏]', $value);
            }
        }
    } catch (Throwable $ignored) {
        return '[凭据读取异常，已隐藏]';
    }
    $value = preg_replace('~(?:https?://[^\s]+|data:image/[^\s]+)~i', '[链接已隐藏]', $value) ?? '';
    return preg_replace('~(/claim\s+|/admin (?:confirm|cancel) |Bearer\s+|QQBot\s+|[?&](?:r?key|auth_token)=)\S+~i', '$1[已隐藏]', $value) ?? '[已隐藏]';
}

function write_diagnostic_log(string $stage, array $details = []): void
{
    try {
        $directory = storage_directory();
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            return;
        }
        $lock = fopen($directory . '/diagnostic.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            if (is_resource($lock)) {
                fclose($lock);
            }
            return;
        }
        try {
            foreach ($details as $key => $value) {
                if (is_string($value)) {
                    $details[$key] = mb_safe_substr(redact_diagnostic_text(str_replace(["\r", "\n"], ' ', $value)), 300);
                }
            }
            $record = ['时间' => date('Y-m-d H:i:s'), '阶段' => $stage] + $details;
            $line = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            if (!is_string($line)) {
                return;
            }
            $path = $directory . '/diagnostic.enc';
            if (is_file($path) && filesize($path) > 1048576) {
                @unlink($directory . '/diagnostic.previous.enc');
                @rename($path, $directory . '/diagnostic.previous.enc');
            }
            $logFile = fopen($path, 'ab');
            if ($logFile !== false) {
                fwrite($logFile, encrypt_value($line) . PHP_EOL);
                fclose($logFile);
                @chmod($path, 0600);
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    } catch (Throwable $ignored) {
        error_log('QQ diagnostic log write failed.');
    }
}

function recent_diagnostic_log(int $limit = 40): string
{
    $path = storage_directory() . '/diagnostic.enc';
    if (!is_file($path)) {
        return '还没有诊断记录。';
    }
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!is_array($lines)) {
        return '无法读取诊断记录。';
    }
    $recent = array_slice($lines, -max(1, min(100, $limit)));
    $decoded = [];
    foreach ($recent as $line) {
        try {
            $decoded[] = redact_diagnostic_text(decrypt_value($line));
        } catch (Throwable $error) {
            $decoded[] = '此条日志暂时无法解密。';
        }
    }
    return implode(PHP_EOL, $decoded);
}

function sign_qq_validation(string $eventTimestamp, string $plainToken, string $secret): string
{
    if ($secret === '') {
        throw new RuntimeException('请先保存 QQ 机器人密钥。');
    }
    if (!function_exists('sodium_crypto_sign_seed_keypair')) {
        throw new RuntimeException('主机未启用 PHP Sodium 扩展。');
    }
    $seedText = $secret;
    while (strlen($seedText) < SODIUM_CRYPTO_SIGN_SEEDBYTES) {
        $seedText .= $seedText;
    }
    $seed = substr($seedText, 0, SODIUM_CRYPTO_SIGN_SEEDBYTES);
    $pair = sodium_crypto_sign_seed_keypair($seed);
    $signature = sodium_crypto_sign_detached($eventTimestamp . $plainToken, sodium_crypto_sign_secretkey($pair));
    return bin2hex($signature);
}

function verify_qq_signature(string $rawBody, string $timestamp, string $signatureHex, string $secret): bool
{
    if (!function_exists('sodium_crypto_sign_seed_keypair')) {
        throw new RuntimeException('主机未启用 PHP Sodium 扩展。');
    }
    if ($secret === '' || !preg_match('/\A[0-9a-f]{128}\z/i', $signatureHex)) {
        return false;
    }
    $signature = hex2bin($signatureHex);
    if (!is_string($signature) || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
        return false;
    }
    $seedText = $secret;
    while (strlen($seedText) < SODIUM_CRYPTO_SIGN_SEEDBYTES) {
        $seedText .= $seedText;
    }
    $seed = substr($seedText, 0, SODIUM_CRYPTO_SIGN_SEEDBYTES);
    $pair = sodium_crypto_sign_seed_keypair($seed);
    return sodium_crypto_sign_verify_detached(
        $signature,
        $timestamp . $rawBody,
        sodium_crypto_sign_publickey($pair)
    );
}

function send_group_reply(string $groupOpenid, string $messageId, string $content, bool $interaction = false): string
{
    $url = 'https://api.sgroup.qq.com/v2/groups/' . rawurlencode($groupOpenid) . '/messages';
    $token = qq_access_token();
    $sent = '';
    // 预留第五段末尾的截断提示，序号在同一条消息内递增。
    $limited = mb_safe_substr($content, 7000);
    if ($content !== $limited) {
        $limited = mb_safe_substr($limited, 6970) . "\n（篇幅较长，可继续追问）";
    }
    preg_match_all('/.{1,1400}/us', $limited, $chunks);
    foreach ($chunks[0] as $index => $chunk) {
        $payload = [
            'content' => $chunk,
            'msg_type' => 0,
            ($interaction ? 'event_id' : 'msg_id') => $messageId,
            'msg_seq' => $index + 1,
        ];
        $response = http_json($url, $token, $payload, 25000, 'POST', 'QQBot');
        $sent .= $chunk;
        write_diagnostic_log('QQ发送成功', [
            '消息ID' => $messageId, '序号' => $index + 1,
            'QQ回复ID' => (string)($response['id'] ?? ''), '回复' => $chunk,
        ]);
    }
    return $sent;
}

function process_group_message(array $packet): void
{
    if (($packet['t'] ?? '') !== 'GROUP_AT_MESSAGE_CREATE' || !is_array($packet['d'] ?? null)) {
        return;
    }
    $message = $packet['d'];
    $groupOpenid = (string)($message['group_openid'] ?? '');
    $messageId = (string)($message['id'] ?? '');
    $author = is_array($message['author'] ?? null) ? $message['author'] : [];
    $userOpenid = (string)($author['member_openid'] ?? '');
    if ($groupOpenid === '' || $messageId === '' || $userOpenid === '' || !empty($author['bot'])) {
        return;
    }
    $input = trim((string)($message['content'] ?? ''));
    $input = trim((string)preg_replace('/<@!?[A-Za-z0-9_-]+>/u', ' ', $input));
    $mentions = array_values(array_filter((array)($message['mentions'] ?? []),
        static fn($target): bool => is_array($target) && empty($target['is_you'])));
    $attachments = message_files($message);
    $images = group_images($attachments);
    if (!$images && array_filter($attachments, 'image_attachment')) {
        send_group_reply($groupOpenid, $messageId, '没有读到可用的图片链接，请用 QQ 相册选择 JPG 或 PNG 原图并和 @我 一起发出。');
        return;
    }
    if ($images && preg_match('~^(?:/image|识图|图片识别)(?:\s+([\s\S]+))?$~iu', $input, $match)) {
        $input = trim($match[1] ?? '');
    }
    if ($input === '' && !$mentions && !$images) {
        return;
    }
    write_diagnostic_log('收到群消息', ['消息ID' => $messageId, '群ID' => $groupOpenid, '发送者ID' => $userOpenid, '内容' => $input]);

    $owner = group_owner($groupOpenid);

    if (preg_match('/^\/claim\s+(\d{6})$/i', $input, $match)) {
        if ($owner !== '') {
            return;
        }
        $claimCode = setting('claim_code');
        $claimExpiry = (int)setting('claim_expires', '0');
        $attempts = (int)setting('claim_attempts', '0');
        if ($claimCode === '' || time() >= $claimExpiry || $attempts <= 0) {
            return;
        }
        set_setting('claim_attempts', (string)($attempts - 1));
        if (!hash_equals($claimCode, $match[1])) {
            return;
        }
        if (!bind_group_owner($groupOpenid, $userOpenid)) {
            return;
        }
        set_setting('claim_code', '');
        send_group_reply($groupOpenid, $messageId, '已绑定本群主人。群成员 @我 就能聊天。主人发送「@我 codex」打开菜单。');
        return;
    }

    if (preg_match('/^\/ping$/i', $input)) {
        send_group_reply($groupOpenid, $messageId, '收到！QQ 官方机器人的群消息收发正常。');
        return;
    }
    if (preg_match('/^\/echo(?:\s+([\s\S]*))?$/i', $input, $match)) {
        $echoText = trim((string)($match[1] ?? ''));
        send_group_reply($groupOpenid, $messageId, $echoText === '' ? '用法：/echo 你要测试的文字' : '回显：' . mb_safe_substr($echoText, 500));
        return;
    }
    if ($owner === '') {
        send_group_reply($groupOpenid, $messageId, '请由管理员在网页面板生成绑定码，再由本群成员发送 /claim 绑定码。');
        return;
    }

    $menu = new GroupMenu($groupOpenid, $userOpenid, $messageId, false);
    if (!$images && $menu->handle($input, $mentions)) {
        return;
    }
    if (preg_match('/^\/task(?:\s|$)/i', $input)) {
        send_group_reply($groupOpenid, $messageId, '项目任务需要本机 Codex CLI，网页版本暂未启用。');
        return;
    }
    if (!$menu->enabled('chat') || ($images && !$menu->enabled('image'))) {
        send_group_reply($groupOpenid, $messageId, !$menu->enabled('chat') ? '本群已暂停聊天，主人可用 /features 恢复。' : '图片识别已关闭，请主人检查功能开关。');
        return;
    }
    $model = $images ? $menu->visionModel : $menu->model;
    if ($model === '' || !in_array($model, $menu->models, true)) {
        $notice = $menu->provider['shared'] ? '公共模型暂不可用，请联系站长或切换到个人接口。' : '请先在网页面板获取模型列表并设置默认模型。';
        send_group_reply($groupOpenid, $messageId, $notice);
        return;
    }
    $remember = $menu->remember;
    if ($images) {
        $task = state_transaction(static function (array &$state) use ($groupOpenid, $userOpenid): string {
            $task = $state['image_tasks'][$groupOpenid][$userOpenid] ?? [];
            unset($state['image_tasks'][$groupOpenid][$userOpenid]);
            return ($task['expires'] ?? 0) > time() ? $task['task'] : 'describe';
        });
        if ($input === '') {
            $input = IMAGE_TASKS[$task][1] ?? IMAGE_TASKS['describe'][1];
        }
    }
    $history = $remember ? chat_history($groupOpenid, $userOpenid) : [];
    $prompt = mb_safe_substr($input, 4000);
    $effort = $menu->effort;
    $fallback = false;
    $started = microtime(true);
    try {
        [$baseUrl, $apiKey] = reserve_chat($menu->provider, $model);
        $system = chat_system_prompt($menu->persona, $menu->note);
        state_transaction(static function (array &$state): void {
            $today = usage_day();
            $state['usage'][$today] = ($state['usage'][$today] ?? 0) + 1;
            $state['usage'] = array_slice($state['usage'], -30, null, true);
        });
        write_diagnostic_log('请求模型', [
            '消息ID' => $messageId, '模型' => $model, '提问' => $prompt,
            '上下文轮数' => count($history) / 2, '图片数' => count($images), '思考程度' => $effort,
        ]);
        $embedded = false;
        while (true) {
            try {
                $reply = complete_chat($model, $prompt, $history, $images, $effort, $system, $baseUrl, $apiKey, $menu->provider['shared']);
                break;
            } catch (RuntimeException $e) {
                if ($effort !== 'auto' && in_array($e->getCode(), [400, 422], true)
                    && preg_match('/reasoning[ _-]?effort/i', $e->getMessage())) {
                    $effort = 'auto';
                    $fallback = true;
                    continue;
                }
                if ($images && !$embedded && in_array($e->getCode(), [400, 403, 422, 502], true)
                    && preg_match('/download|fetch|image.?url|invalid.image|access.*image|下载|图片链接/i', $e->getMessage())) {
                    $embedded = true;
                    write_diagnostic_log('图片链接被拒，改用内嵌图片', ['消息ID'=>$messageId]);
                    $images = array_map('inline_qq_image', $images);
                    continue;
                }
                throw $e;
            }
        }
        $elapsed = (int)round((microtime(true) - $started) * 1000);
        write_diagnostic_log('模型返回', ['消息ID' => $messageId, '回复' => $reply, '耗时毫秒' => $elapsed, '自动回退' => $fallback]);
        set_setting('chat_status_' . $groupOpenid, '上次请求成功，耗时 ' . $elapsed . ' 毫秒' . ($fallback ? '，已回退自动思考' : ''));
    } catch (Throwable $error) {
        $reason = $menu->provider['shared'] && !($error instanceof NetworkFailure || $error instanceof ServiceUnavailable)
            ? '公共模型错误码 ' . $error->getCode() : safe_diagnostic_error($error);
        write_diagnostic_log('聊天处理失败', ['消息ID' => $messageId, '错误' => $reason]);
        set_setting('webhook_last_result', '处理失败：' . $reason);
        set_setting('chat_status_' . $groupOpenid, '上次请求失败，错误码 ' . $error->getCode());
        $notice = $images ? '读图失败，请在网页「模型配置」选择支持图片输入的识图模型，再发送一次原图。' : '模型请求失败，请检查网页面板中的接口配置和诊断日志。';
        if ($error instanceof NetworkFailure) {
            $notice = '网站连接外部服务失败，请稍后再试。管理员可在网页「回调与诊断」检测网站网络。';
        } elseif ($error instanceof ServiceUnavailable) {
            $notice = $error->getMessage();
        }
        send_group_reply($groupOpenid, $messageId, $notice);
        return;
    }
    if ($fallback) {
        set_setting('effort_' . $groupOpenid, 'auto');
        $reply .= "\n（当前接口拒绝该思考档位，本群已恢复自动。）";
    }
    try {
        $sent = send_group_reply($groupOpenid, $messageId, $reply);
        if ($remember) {
            $history[] = ['role' => 'user', 'content' => ($images ? '（附图）' : '') . $prompt];
            $history[] = ['role' => 'assistant', 'content' => $sent];
            store_chat_history($groupOpenid, $userOpenid, $history);
        }
    } catch (Throwable $error) {
        $reason = safe_diagnostic_error($error);
        write_diagnostic_log('回复发送或保存失败', ['消息ID' => $messageId, '错误' => $reason]);
        set_setting('webhook_last_result', '处理失败：' . $reason);
    }
}

function process_webhook_queue(int $limit = 5, ?string $priorityEventKey = null): int
{
    $lockPath = storage_directory() . '/worker.lock';
    $lock = fopen($lockPath, 'c');
    if ($lock === false) {
        throw new RuntimeException('无法创建队列工作锁文件。');
    }
    if (!flock($lock, LOCK_EX)) {
        fclose($lock);
        throw new RuntimeException('无法锁定消息队列。');
    }
    try {
        return process_webhook_queue_locked($limit, $priorityEventKey);
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function process_webhook_queue_locked(int $limit, ?string $priorityEventKey = null): int
{
    $processed = 0;
    $events = state_transaction(static function (array &$state) use ($limit, $priorityEventKey): array {
        $now = time();
        foreach ($state['events'] as &$queuedEvent) {
            if (($queuedEvent['state'] ?? '') === 'processing' && (int)($queuedEvent['attempts'] ?? 0) < 3 &&
                (int)($queuedEvent['updated_at'] ?? 0) < $now - 300) {
                $queuedEvent['state'] = 'queued';
            }
        }
        unset($queuedEvent);
        $keys = [];
        if ($priorityEventKey !== null) {
            if (($state['events'][$priorityEventKey]['state'] ?? '') === 'queued') {
                $keys[] = $priorityEventKey;
            }
        } else {
            foreach ($state['events'] as $key => $event) {
                if (($event['state'] ?? '') === 'queued') {
                    $keys[] = $key;
                }
            }
        }
        $keys = array_slice($keys, 0, max(1, min(20, $limit)));
        $claimed = [];
        foreach ($keys as $key) {
            $state['events'][$key]['state'] = 'processing';
            $state['events'][$key]['attempts'] = (int)($state['events'][$key]['attempts'] ?? 0) + 1;
            $state['events'][$key]['updated_at'] = $now;
            $claimed[] = ['event_key' => $key, 'payload' => $state['events'][$key]['payload'], 'attempts' => $state['events'][$key]['attempts']];
        }
        return $claimed;
    });
    foreach ($events as $event) {
        try {
            $packet = json_decode((string)$event['payload'], true);
            if (!is_array($packet)) {
                throw new RuntimeException('队列中的事件 JSON 无效。');
            }
            write_diagnostic_log('开始处理事件', ['事件键' => $event['event_key'], '事件类型' => (string)($packet['t'] ?? ''), '消息ID' => (string)($packet['d']['id'] ?? '')]);
            set_setting('webhook_last_result', '处理中');
            if (($packet['t'] ?? '') === 'INTERACTION_CREATE') {
                process_menu_click($packet);
            } else {
                process_group_message($packet);
            }
            state_transaction(static function (array &$state) use ($event): void {
                $state['events'][$event['event_key']]['state'] = 'done';
                unset($state['events'][$event['event_key']]['payload']);
                $state['events'][$event['event_key']]['last_error'] = '';
                $state['events'][$event['event_key']]['updated_at'] = time();
            });
            set_setting('webhook_last_processed', (string)time());
            write_diagnostic_log('事件处理完成', ['事件键' => $event['event_key'], '消息ID' => (string)($packet['d']['id'] ?? '')]);
            if (setting('webhook_last_result') === '处理中') {
                set_setting('webhook_last_result', '事件已处理');
            }
        } catch (Throwable $error) {
            $isCommand = preg_match('~^\s*(?:群管|禁言|解禁|解除禁言|移出|踢出|/admin|/model|/think|/clear|/memory|/remember|/persona|/features)(?:\s|$)~i', (string)($packet['d']['content'] ?? ''));
            $canRetry = !($error instanceof NetworkFailure) && !$isCommand && ($packet['t'] ?? '') !== 'INTERACTION_CREATE' && (int)$event['attempts'] < 3;
            $nextState = $canRetry ? 'queued' : 'failed';
            $reason = safe_diagnostic_error($error);
            state_transaction(static function (array &$state) use ($event, $nextState, $reason): void {
                $state['events'][$event['event_key']]['state'] = $nextState;
                $state['events'][$event['event_key']]['last_error'] = $reason;
                $state['events'][$event['event_key']]['updated_at'] = time();
            });
            set_setting('webhook_last_processed', (string)time());
            set_setting('webhook_last_result', '处理失败：' . $reason);
            write_diagnostic_log('事件处理失败', ['事件键' => (string)$event['event_key'], '消息ID' => $packet['d']['id'] ?? '', '错误' => $reason]);
        }
        $processed++;
    }
    return $processed;
}
