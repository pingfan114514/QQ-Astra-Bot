<?php
declare(strict_types=1);

// 每个请求只选一次机器人。空标识专用于旧站长账号。
function bot_id(): string
{
    return defined('CURRENT_BOT_ID') ? CURRENT_BOT_ID : '';
}

function app_config(): array
{
    $id = bot_id();
    if ($id === '') {
        return site_config();
    }
    $master = site_config()['encryption_key'];
    return [
        'encryption_key' => base64_encode(hash_hmac('sha256', 'bot:' . $id, $master, true)),
        'worker_key' => hash_hmac('sha256', 'worker:' . $id, $master),
    ];
}

function account_transaction(callable $change, bool $readOnly = false): mixed
{
    $key = base64_encode(hash_hmac('sha256', 'accounts', site_config()['encryption_key'], true));
    return locked_store(__DIR__ . '/storage', 'accounts', $key, static function (array &$records) use ($change): mixed {
        $records += ['users' => [], 'invites' => []];
        return $change($records);
    }, $readOnly);
}

function account_list(): array
{
    return account_transaction(static fn(array $records): array => $records['users'], true);
}

function select_callback_bot(?string $alias = null): void
{
    if ($alias !== null && array_key_exists('bot', $_GET) && $_GET['bot'] !== $alias) {
        json_response(['error' => '机器人标识不一致'], 400);
    }
    if ($alias === null && !array_key_exists('bot', $_GET)) {
        define('CURRENT_BOT_ID', '');
        return;
    }
    $id = $alias ?? $_GET['bot'];
    if (!is_string($id) || !preg_match('/\A[a-f0-9]{32}\z/', $id) || empty(account_list()[$id]['enabled'])) {
        json_response(['error' => '机器人不可用'], 404);
    }
    define('CURRENT_BOT_ID', $id);
}

function create_invite(int $count = 1): string
{
    return account_transaction(static function (array &$records) use ($count): string {
        $codes = [];
        $records['invites'] = array_filter($records['invites'], static fn(int $expiry): bool => $expiry > time());
        for ($i = 0; $i < max(1, min(20, $count)); $i++) {
            $code = bin2hex(random_bytes(16));
            $codes[] = $code;
            $digest = hash('sha256', $code);
            $records['invites'][$digest] = time() + 86400;
            $records['tails'][$digest] = substr($code, -6);
        }
        $records['tails'] = array_intersect_key($records['tails'], $records['invites']);
        return implode("\n", $codes);
    });
}

function register_account(string $code, string $name, string $password): string
{
    if (!preg_match('/\A[\p{Han}A-Za-z0-9_-]{2,24}\z/u', $name) ||
        in_array(strtolower($name), ['admin', '站长', '管理员'], true)) {
        throw new RuntimeException('请换一个账号名，使用 2 至 24 位汉字、字母、数字、下划线或短横线。');
    }
    if (strlen($password) < 12 || strlen($password) > 72 || str_contains($password, "\0")) {
        throw new RuntimeException('密码长度应为 12 至 72 字节。');
    }
    $digest = hash('sha256', trim($code));
    $hash = password_hash($password, PASSWORD_DEFAULT);
    return account_transaction(static function (array &$records) use ($digest, $name, $hash, $code): string {
        if (($records['invites'][$digest] ?? 0) <= time()) {
            throw new RuntimeException('邀请码无效、已使用或已过期。');
        }
        foreach ($records['users'] as $user) {
            if (strcasecmp($user['name'], $name) === 0) {
                throw new RuntimeException('这个账号名已有人使用，请换一个。');
            }
        }
        $id = bin2hex(random_bytes(16));
        $records['users'][$id] = [
            'name' => $name, 'password_hash' => $hash, 'enabled' => true, 'version' => 1,
            'joined'=>time(), 'invite_tail'=>substr(trim($code), -6),
        ];
        unset($records['invites'][$digest], $records['tails'][$digest]);
        return $id;
    });
}

function set_account_enabled(string $id, bool $enabled): void
{
    account_transaction(static function (array &$records) use ($id, $enabled): void {
        if (!isset($records['users'][$id])) {
            throw new RuntimeException('账号不存在。');
        }
        if ($records['users'][$id]['enabled'] !== $enabled) {
            $records['users'][$id]['enabled'] = $enabled;
            $records['users'][$id]['version']++;
        }
    });
}

function login_account(string $name, string $password): never
{
    $id = '';
    $version = 0;
    $hash = site_config()['admin_password_hash'];
    if ($name !== '' && strcasecmp($name, 'admin') !== 0) {
        foreach (account_list() as $candidate => $user) {
            if ($user['enabled'] && strcasecmp($user['name'], $name) === 0) {
                $id = $candidate;
                $hash = $user['password_hash'];
                $version = $user['version'];
                break;
            }
        }
        if ($id === '') {
            throw new RuntimeException('账号或密码错误，或账号已停用。');
        }
    }
    if (!password_verify($password, $hash)) {
        throw new RuntimeException('账号或密码错误，或账号已停用。');
    }
    start_panel_session($id, $version);
}

function start_panel_session(string $id, int $version): never
{
    session_regenerate_id(true);
    $_SESSION = ['bot_id' => $id, 'version' => $version, 'csrf' => bin2hex(random_bytes(32))];
    header('Location: index.php', true, 303);
    exit;
}

function current_account(): ?string
{
    $id = $_SESSION['bot_id'] ?? null;
    if ($id === null) {
        return null;
    }
    if ($id === '') {
        define('CURRENT_BOT_ID', '');
        return '站长';
    }
    $user = account_list()[$id] ?? null;
    if (empty($user['enabled']) || $user['version'] !== ($_SESSION['version'] ?? null)) {
        $_SESSION = [];
        return null;
    }
    define('CURRENT_BOT_ID', $id);
    return $user['name'];
}
