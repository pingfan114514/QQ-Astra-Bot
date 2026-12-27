<?php
declare(strict_types=1);

$configFile = __DIR__ . '/app-config.php';
if (is_file($configFile)) {
    header('Location: index.php', true, 303);
    exit;
}

session_set_cookie_params(['httponly' => true, 'secure' => !empty($_SERVER['HTTPS']), 'samesite' => 'Lax']);
session_start();
$_SESSION['setup_csrf'] ??= bin2hex(random_bytes(32));
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!hash_equals((string)$_SESSION['setup_csrf'], (string)($_POST['csrf'] ?? ''))) {
            throw new RuntimeException('页面已过期，请刷新后重试。');
        }
        if (!extension_loaded('sodium') || !function_exists('curl_init')) {
            throw new RuntimeException('主机需要启用 PHP Sodium 和 cURL 扩展。');
        }
        $password = (string)($_POST['admin_password'] ?? '');
        if (strlen($password) < 12) {
            throw new RuntimeException('管理密码至少需要 12 个字符。');
        }
        $directory = __DIR__ . '/storage';
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('无法创建 storage 目录，请检查网站目录写入权限。');
        }
        $storageProbe = $directory . '/write-test.tmp';
        if (file_put_contents($storageProbe, 'ok', LOCK_EX) === false) {
            throw new RuntimeException('PHP 无法写入 storage 目录，请调整目录权限后重试。');
        }
        @unlink($storageProbe);
        $lock = fopen(__DIR__ . '/setup.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new RuntimeException('无法锁定初始化过程，请检查目录权限。');
        }
        try {
            if (is_file($configFile)) {
                header('Location: index.php', true, 303);
                exit;
            }
            $config = [
                'admin_password_hash' => password_hash($password, PASSWORD_DEFAULT),
                'encryption_key' => base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)),
                'worker_key' => bin2hex(random_bytes(32)),
            ];
            $written = file_put_contents($configFile, "<?php\nreturn " . var_export($config, true) . ";\n", LOCK_EX);
            if ($written === false) {
                throw new RuntimeException('无法保存配置，请检查网站目录写入权限。');
            }
            @chmod($configFile, 0600);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        header('Location: index.php?installed=1', true, 303);
        exit;
    } catch (Throwable $exception) {
        $error = $exception->getMessage();
    }
}
?>
<!doctype html>
<html lang="zh-CN">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>首次设置 · QQ Codex 助手</title>
  <link rel="stylesheet" href="assets/app.css">
</head>
<body class="install-page">
  <main class="install-card">
    <p class="eyebrow">PHP 8.2 · 文件存储</p>
    <h1>首次设置</h1>
    <p class="muted">无需数据库。设置网页登录密码后，就能进入机器人配置面板。</p>
    <?php if ($error !== ''): ?><div class="notice error"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
    <form method="post" autocomplete="off">
      <input type="hidden" name="csrf" value="<?= htmlspecialchars((string)$_SESSION['setup_csrf'], ENT_QUOTES, 'UTF-8') ?>">
      <label>网页管理密码<input type="password" name="admin_password" minlength="12" required autocomplete="new-password"></label>
      <button type="submit">打开管理面板</button>
    </form>
    <p class="small muted">主机需要 PHP Sodium 和 cURL 扩展，并允许网站目录写入配置和 storage 文件。</p>
  </main>
</body>
</html>
