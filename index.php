<?php
declare(strict_types=1);

require __DIR__ . '/app.php';
if (is_file(__DIR__ . '/app-config.php')) {
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    session_name('QQPanel' . substr(hash('sha256', __DIR__), 0, 16));
    ini_set('session.use_strict_mode', '1');
    session_set_cookie_params([
        'httponly' => true,
        'secure' => $secure,
        'samesite' => 'Lax',
        'path' => '/',
    ]);
    session_start();
} else {
    header('Location: install.php', true, 303);
    exit;
}

$accountName = current_account();
$authenticated = $accountName !== null;
$isAdmin = $authenticated && bot_id() === '';
$register = !$authenticated && isset($_GET['register']);
$invite = '';
$siteActions = ['publish', 'set_limit', 'announcement', 'revoke', 'set_dns'];
if (!isset($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}
$notice = '';
$noticeType = 'success';
$networkReport = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedCsrf = (string)($_POST['csrf'] ?? '');
    if (!hash_equals((string)$_SESSION['csrf'], $postedCsrf)) {
        http_response_code(400);
        exit('请求已过期，请刷新网页后重试。');
    }
    $action = (string)($_POST['action'] ?? '');
    if (!$authenticated && in_array($action, ['login', 'register'], true)) {
        $name = trim((string)($_POST['username'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        $register = $action === 'register';
        try {
            if ($register) {
                $id = register_account((string)($_POST['invite'] ?? ''), $name, $password);
                start_panel_session($id, 1);
            }
            login_account($name, $password);
        } catch (Throwable $error) {
            $notice = $error->getMessage();
            $noticeType = 'error';
        }
    } elseif (!$authenticated) {
        http_response_code(401);
        exit('请先登录。');
    } elseif (in_array($action, ['invite', 'disable', 'enable', 'test_dns', ...$siteActions], true) && !$isAdmin) {
        http_response_code(403);
        exit('仅站长可管理成员。');
    } elseif ($action === 'logout') {
        $_SESSION = [];
        session_destroy();
        header('Location: index.php', true, 303);
        exit;
    } else {
        try {
            if ($action === 'invite') {
                $invite = create_invite((int)($_POST['count'] ?? 1));
            } elseif (in_array($action, $siteActions, true)) {
                $notice = save_site_settings($action, $_POST);
            } elseif ($action === 'features') {
                save_features($_POST);
                $notice = '人设与功能开关已保存。';
            } elseif ($action === 'source' && !$isAdmin) {
                $source = ($_POST['source'] ?? '') === 'shared' ? 'shared' : 'private';
                if ($source === 'shared' && !shared_service()) {
                    throw new RuntimeException('站长尚未开放公共模型。');
                }
                set_setting('source', $source);
                $notice = '模型来源已更新。';
            } elseif ($action === 'disable' || $action === 'enable') {
                set_account_enabled((string)($_POST['member_id'] ?? ''), $action === 'enable');
                $notice = $action === 'enable' ? '账号已启用，请让成员重新登录。' : '账号已停用，已暂停接收新回调。';
            } elseif ($action === 'save') {
                if (array_key_exists('qq_app_id', $_POST)) {
                    $appId = trim((string)$_POST['qq_app_id']);
                    $qqSecretInput = trim((string)($_POST['qq_app_secret'] ?? ''));
                    if ($appId !== '' && !preg_match('/^\d{5,24}$/', $appId)) {
                        throw new RuntimeException('QQ AppID 格式不正确。');
                    }
                    state_transaction(static function (array &$state) use ($appId, $qqSecretInput): void {
                        $settings = &$state['settings'];
                        $changed = $appId !== ($settings['qq_app_id'] ?? '');
                        if ($appId === '' || ($qqSecretInput === '' && ($changed || empty($settings['qq_secret'])))) {
                            throw new RuntimeException('首次配置或更换 AppID 时，请同时填写 AppID 和 AppSecret。');
                        }
                        if ($qqSecretInput !== '') {
                            $settings['qq_app_id'] = $appId;
                            $settings['qq_secret'] = encrypt_value($qqSecretInput);
                            unset($settings['qq_access_token'], $settings['qq_access_token_expires']);
                        }
                    });
                }

                if (array_key_exists('api_base_url', $_POST)) {
                    state_transaction(static function (array &$state): void {
                        $settings = &$state['settings'];
                        if (($_POST['api_base_url'] ?? '') !== ($settings['api_base_url'] ?? '')) {
                            throw new RuntimeException('接口已变更，请刷新后重新选择。');
                        }
                        $models = json_decode($settings['api_models'] ?? '[]', true);
                        $model = (string)($_POST['api_model'] ?? '');
                        $vision = (string)($_POST['vision_model'] ?? $settings['vision_model'] ?? '');
                        if (!in_array($model, $models, true) || ($vision !== '' && !in_array($vision, $models, true))) {
                            throw new RuntimeException('请从模型列表中选择默认模型和识图模型。');
                        }
                        $settings['api_model'] = $model;
                        $settings['vision_model'] = $vision;
                    });
                }
                $notice = '设置已保存。';
            } elseif ($action === 'fetch_models') {
                $baseUrl = normalize_api_base((string)($_POST['api_base_url'] ?? ''));
                $keyInput = trim((string)($_POST['api_key'] ?? ''));
                $settings = state_read(static fn(array $s): array => $s['settings']);
                $key = $keyInput;
                if ($key === '' && $baseUrl === ($settings['api_base_url'] ?? '')) {
                    $key = decrypt_value($settings['api_key'] ?? '');
                }
                $models = fetch_model_ids($baseUrl, $key);
                state_transaction(static function (array &$state) use ($models, $baseUrl, $key): void {
                    $settings = &$state['settings'];
                    $settings['api_base_url'] = $baseUrl;
                    $settings['api_key'] = encrypt_value($key);
                    $settings['api_models'] = json_encode($models, JSON_THROW_ON_ERROR);
                    foreach (['api_model', 'vision_model'] as $field) {
                        if (!in_array($settings[$field] ?? '', $models, true)) {
                            $settings[$field] = '';
                        }
                    }
                    $state['models'] = array_intersect($state['models'], $models);
                });
                $notice = '模型列表已获取，共 ' . count($models) . ' 个模型。请选择默认模型并保存。';
            } elseif ($action === 'test_network' || $action === 'test_dns') {
                $useBackup = $action === 'test_dns' ? ($_POST['dns_mode'] ?? '') === 'backup' : backup_dns_enabled();
                $networkReport = check_site_network($useBackup);
            } elseif ($action === 'test_qq') {
                $token = qq_access_token();
                $notice = $token !== '' ? 'QQ 凭据有效，已成功获取访问令牌。' : 'QQ 访问令牌为空。';
            } elseif ($action === 'generate_code') {
                $code = (string)random_int(100000, 999999);
                set_setting('claim_code', $code);
                set_setting('claim_expires', (string)(time() + 180));
                set_setting('claim_attempts', '8');
                $notice = '绑定码 ' . $code . '，3 分钟内有效。让目标群成员发送 /claim ' . $code . '。';
            } elseif ($action === 'remove_owner') {
                $groupId = trim((string)($_POST['group_openid'] ?? ''));
                state_transaction(static function (array &$state) use ($groupId): void {
                    unset($state['owners'][$groupId], $state['models'][$groupId], $state['shared_models'][$groupId],
                        $state['admin_target'][$groupId], $state['pending_admin'][$groupId]);
                });
                $notice = '群绑定已移除。';
            }
        } catch (Throwable $error) {
            $notice = $error->getMessage();
            $noticeType = 'error';
        }
    }
}

if ($authenticated) {
    $models = json_decode(setting('api_models', '[]'), true);
    $models = is_array($models) ? $models : [];
    $qqSecretSaved = setting('qq_secret') !== '';
    $apiKeySaved = setting('api_key') !== '';
    $ownerRows = all_group_owners();
    $state = state_read(static fn(array $s): array => $s);
    $settings = $state['settings'];
    $site = account_transaction(static fn(array $records): array => $records, true);
    $backupDns = !empty($site['backup_dns']);
    $members = $isAdmin ? $site['users'] : [];
    $shared = $site['shared'] ?? [];
    $usingShared = !$isAdmin && ($settings['source'] ?? '') === 'shared';
    $today = usage_day();
    $csrf = '<input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '">';
    $activeInvites = array_filter($site['invites'], static fn(int $expires): bool => $expires > time());
    $base = ($secure ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? 'your-domain.example')
        . rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    $route = $isAdmin ? [] : ['bot' => bot_id()];
    $webhookUrl = $base . '/webhook.php' . ($route ? '?' . http_build_query($route) : '');
    $workerUrl = $base . '/worker.php?' . http_build_query($route + ['key' => app_config()['worker_key']]);
}
?>
<!doctype html>
<html lang="zh-CN">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Codex QQ 助手</title>
  <link rel="stylesheet" href="assets/app.css">
  <link rel="stylesheet" href="panel.css?v=2">
</head>
<body>
<?php if (!$authenticated): ?>
  <main class="login-shell">
    <section class="login-card">
      <h1><?= $register ? '加入机器人面板' : 'Codex QQ 助手' ?></h1>
      <p class="muted"><?= $register ? '用站长发给你的一次性邀请码创建账号。' : '登录后管理自己的 QQ 机器人。' ?></p>
      <?php if ($notice !== ''): ?><div class="notice <?= h($noticeType) ?>"><?= h($notice) ?></div><?php endif; ?>
      <?php if (isset($_GET['installed'])): ?><div class="notice success">安装完成，请使用刚设置的管理密码登录。</div><?php endif; ?>
      <form method="post">
        <input type="hidden" name="csrf" value="<?= h((string)$_SESSION['csrf']) ?>">
        <input type="hidden" name="action" value="<?= $register ? 'register' : 'login' ?>">
        <?php if ($register): ?>
          <label>邀请码<input name="invite" required autocomplete="off" autofocus></label>
          <label>账号<input name="username" required minlength="2" maxlength="24" autocomplete="username" placeholder="2 至 24 位，可使用汉字"></label>
          <label>设置密码<input type="password" name="password" required minlength="12" maxlength="72" autocomplete="new-password" placeholder="至少 12 位"></label>
          <button type="submit">创建账号并登录</button>
        <?php else: ?>
          <label>账号<input name="username" autocomplete="username" placeholder="站长留空，成员填写账号"></label>
          <label>密码<input type="password" name="password" required autocomplete="current-password"></label>
          <button type="submit">登录</button>
        <?php endif; ?>
      </form>
      <p class="small"><a href="<?= $register ? 'index.php' : 'index.php?register=1' ?>"><?= $register ? '返回登录' : '使用邀请码注册' ?></a></p>
    </section>
  </main>
<?php else: ?>
  <header class="topbar">
    <div class="brand"><span class="brand-mark">Q</span><span>QQ 机器人</span></div>
    <nav><a href="#bot">接入</a><a href="#models">模型</a><a href="#features">对话</a><a href="#groups">群聊</a><a href="#logs">日志</a><?php if ($isAdmin): ?><a href="#members">站长中心</a><?php endif; ?></nav>
    <form method="post">
      <input type="hidden" name="csrf" value="<?= h((string)$_SESSION['csrf']) ?>">
      <input type="hidden" name="action" value="logout">
      <button class="button-quiet" type="submit">退出登录</button>
    </form>
  </header>
  <main class="dashboard">
    <section class="page-heading">
      <div>
        <h1>机器人管理</h1>
        <p class="muted"><?= h($accountName) ?>　·　<?= $usingShared ? '站长公共接口' : '个人接口' ?></p>
      </div>
      <a href="#logs" class="status-pill"><?= !empty($settings['webhook_last_received']) ? '最近回调 ' . gmdate('m-d H:i', (int)$settings['webhook_last_received'] + 28800) : '等待首次回调' ?></a>
    </section>
    <?php if ($notice !== ''): ?><div class="notice <?= h($noticeType) ?>"><?= h($notice) ?></div><?php endif; ?>
    <?php require __DIR__ . '/dashboard.php'; ?>

    <section class="panel-card" id="bot">
      <div class="card-heading"><div><h2>机器人凭据</h2></div></div>
      <div class="webhook-box">
        <span>回调地址</span>
        <code><?= h($webhookUrl) ?></code>
        <p class="small muted">先保存下方凭据，再把完整地址填入自己机器人的回调设置，订阅群 @ 消息和互动事件。<?= $isAdmin ? '' : '请保留地址末尾的 ?bot= 参数。' ?></p>
        <?php if (!$isAdmin): ?>
          <details class="small">
            <summary>回调地址中的参数被网站过滤了？</summary>
            <p>请站长在网站目录内复制一份 qq-hook.php，将副本改成下面的文件名，然后再使用备用地址。</p>
            <code>qq-<?= h(bot_id()) ?>.php</code>
            <code><?= h($base . '/qq-' . bot_id() . '.php') ?></code>
          </details>
        <?php endif; ?>
      </div>
      <form method="post" class="settings-form">
        <input type="hidden" name="csrf" value="<?= h((string)$_SESSION['csrf']) ?>">
        <input type="hidden" name="action" value="save">
        <label>AppID<input name="qq_app_id" inputmode="numeric" value="<?= h(setting('qq_app_id')) ?>" placeholder="QQ 机器人 AppID"></label>
        <label>AppSecret<input type="password" name="qq_app_secret" autocomplete="new-password" placeholder="<?= $qqSecretSaved ? '已保存，留空则保持不变' : 'QQ 机器人 AppSecret' ?>"></label>
        <div class="form-actions">
          <button type="submit">保存配置</button>
        </div>
      </form>
      <form method="post" class="inline-form">
        <input type="hidden" name="csrf" value="<?= h((string)$_SESSION['csrf']) ?>">
        <input type="hidden" name="action" value="test_qq">
        <button class="button-secondary" type="submit">测试 QQ 凭据</button>
      </form>
    </section>

    <section class="panel-card" id="models">
      <div class="card-heading"><h2>模型配置</h2></div>
      <?php if (!$isAdmin):
        $me = $site['users'][bot_id()];
        $used = ($me['usage_day'] ?? '') === $today ? $me['used'] : 0;
      ?>
        <form method="post" class="settings-form">
          <?= $csrf ?>
          <label>模型来源<select name="source">
            <option value="private">个人接口</option>
            <option value="shared" <?= $usingShared ? 'selected' : '' ?> <?= !$shared ? 'disabled' : '' ?>>站长公共接口<?= !$shared ? '（未开放）' : '' ?></option>
          </select></label>
          <button name="action" value="source">切换来源</button>
        </form>
        <?php if ($shared): ?>
          <p>公共模型　<?= h(implode('、', $shared['models'])) ?></p>
          <p class="small muted">今日公共用量 <?= $used ?> / <?= (int)($me['limit'] ?? $shared['limit']) ?> 次，按北京时间零点重置。切换接口后，近期对话和已保存偏好会随下次请求发送给所选服务。</p>
        <?php endif; ?>
        <h3>个人接口<?= $usingShared ? '（备用）' : '' ?></h3>
      <?php endif; ?>
      <form method="post" class="settings-form">
        <input type="hidden" name="csrf" value="<?= h((string)$_SESSION['csrf']) ?>">
        <input type="hidden" name="action" value="fetch_models">
        <label>API 基础地址<input name="api_base_url" type="url" value="<?= h(setting('api_base_url')) ?>" placeholder="https://api.example.com/v1" required></label>
        <label>API Key<input name="api_key" type="password" autocomplete="new-password" placeholder="<?= $apiKeySaved ? '已保存，留空则保持不变' : '可留空的服务无需填写' ?>"></label>
        <div class="form-actions"><button class="button-secondary" type="submit">获取模型列表</button></div>
      </form>
      <form method="post" class="settings-form model-save-form">
        <input type="hidden" name="csrf" value="<?= h((string)$_SESSION['csrf']) ?>">
        <input type="hidden" name="action" value="save">
        <label>默认模型
          <select name="api_model" <?= !$models ? 'disabled' : '' ?>>
            <option value="">选择模型</option>
            <?php foreach ($models as $model): ?>
              <option value="<?= h((string)$model) ?>" <?= ($settings['api_model'] ?? '') === (string)$model ? 'selected' : '' ?>><?= h((string)$model) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label>识图模型<select name="vision_model">
          <option value="">跟随群聊模型</option>
          <?php foreach ($models as $model): ?>
            <option value="<?= h((string)$model) ?>" <?= ($settings['vision_model'] ?? '') === (string)$model ? 'selected' : '' ?>><?= h((string)$model) ?></option>
          <?php endforeach; ?>
        </select></label>
        <input type="hidden" name="api_base_url" value="<?= h(setting('api_base_url')) ?>">
        <div class="form-actions"><button type="submit" <?= !$models ? 'disabled' : '' ?>>保存模型设置</button></div>
      </form>
      <p class="small muted">选择支持图片输入的模型。群里 @机器人，附上图片和问题一起发出即可。发送「识图」查看当前识图模型。</p>
    </section>

    <section class="panel-card" id="groups">
      <div class="card-heading"><h2>群聊与主人</h2></div>
      <div class="webhook-box">绑定后，主人发「@机器人 群管」，点操作，再发「@机器人 @群友」，核对后确认。机器人需设为群管理员，移出成员还需群主授权。</div>
      <p class="muted">生成一次性绑定码，目标群成员需要在群内 @机器人 并发送 <code>/claim 绑定码</code>。</p>
      <form method="post" class="inline-form">
        <input type="hidden" name="csrf" value="<?= h((string)$_SESSION['csrf']) ?>">
        <input type="hidden" name="action" value="generate_code">
        <button type="submit">生成 3 分钟绑定码</button>
      </form>
      <?php if (!$ownerRows): ?>
        <div class="empty-state">还没有绑定群。</div>
      <?php else: ?>
        <div class="table-wrap"><table><thead><tr><th>群 OpenID</th><th>主人 OpenID</th><th>群模型</th><th>操作</th></tr></thead><tbody>
        <?php foreach ($ownerRows as $ownerRow): ?>
          <tr>
            <td><code><?= h((string)$ownerRow['group_openid']) ?></code></td>
            <td><code><?= h((string)$ownerRow['owner_openid']) ?></code></td>
            <td><?= h((string)($ownerRow['model_id'] ?: ($usingShared ? ($shared['default'] ?? '') : setting('api_model')) ?: '默认')) ?></td>
            <td><form method="post" onsubmit="return confirm('移除这个群的绑定？')"><input type="hidden" name="csrf" value="<?= h((string)$_SESSION['csrf']) ?>"><input type="hidden" name="action" value="remove_owner"><input type="hidden" name="group_openid" value="<?= h((string)$ownerRow['group_openid']) ?>"><button class="button-danger" type="submit">解除</button></form></td>
          </tr>
        <?php endforeach; ?>
        </tbody></table></div>
      <?php endif; ?>
    </section>
    <section class="panel-card worker-card" id="logs">
      <div class="card-heading">
        <h2>回调与诊断</h2>
        <form method="post" action="index.php#logs" onsubmit="this.querySelector('button').textContent='正在检测…'">
          <?= $csrf ?>
          <input type="hidden" name="action" value="test_network">
          <button type="submit">检测网站网络</button>
        </form>
      </div>
      <div class="webhook-box">
        <span>全站域名解析</span>
        <p>当前使用<?= $backupDns ? '备用解析（阿里公共 DNS）' : '系统 DNS' ?></p>
        <?php if ($isAdmin): ?>
          <p class="small muted">备用解析通过 HTTPS 向阿里公共 DNS 查询 QQ、图片和模型接口域名。先测试连接，再为全站机器人切换。测试只发送域名，不含密钥或聊天内容。</p>
          <form method="post" action="index.php#logs" class="dns-actions">
            <?= $csrf ?>
            <input type="hidden" name="dns_mode" value="<?= $backupDns ? 'system' : 'backup' ?>">
            <button type="submit" name="action" value="test_dns" class="button-secondary"><?= $backupDns ? '测试系统 DNS' : '测试备用解析' ?></button>
            <button type="submit" name="action" value="set_dns"><?= $backupDns ? '恢复系统 DNS' : '启用备用解析' ?></button>
          </form>
        <?php endif; ?>
      </div>
      <?php if ($networkReport): ?>
        <div class="webhook-box" role="status">
          <span>网站出站连接检测</span>
          <?php foreach ($networkReport as $line): ?>
            <p><?= h($line) ?></p>
          <?php endforeach; ?>
          <p class="small muted">检测只验证网络连接。若多项失败，请让主机服务商检查 PHP 运行环境的 DNS 和出站 TCP 443。连接成功后，在群里 @机器人 发 /ping 和你好。</p>
        </div>
      <?php endif; ?>
      <details><summary>队列定时任务</summary><p class="muted">Webhook 会先确认收到消息，再尝试后台处理。若主机不支持 PHP-FPM 的后台续跑，请在主机面板每分钟调用此地址。</p>
      <code class="worker-url"><?= h($workerUrl) ?></code>
      <p class="small muted">此地址包含任务密钥，请勿转发或公开。</p></details>
      <div class="webhook-box">
        <span>回调诊断</span>
        <p>最近收到：<?= setting('webhook_last_received') !== '' ? date('Y-m-d H:i:s', (int)setting('webhook_last_received')) : '还没有收到有效回调' ?></p>
        <p>最近事件：<?= h(setting('webhook_last_event', '暂无')) ?></p>
        <p>最近处理：<?= setting('webhook_last_processed') !== '' ? date('Y-m-d H:i:s', (int)setting('webhook_last_processed')) : '尚未处理事件' ?></p>
        <p>结果：<?= h(setting('webhook_last_result', '暂无结果')) ?></p>
      </div>
      <label for="diagnostic-log">最近 40 条详细日志</label>
      <textarea id="diagnostic-log" rows="14" readonly spellcheck="false" style="display:block;width:100%;min-height:260px;margin-top:8px;padding:12px;border:1px solid #dbe2eb;border-radius:8px;background:#f8fafc;color:#263449;font:12px/1.55 'IBM Plex Mono',Consolas,monospace;resize:vertical"><?= h(recent_diagnostic_log()) ?></textarea>
      <div class="form-actions"><button type="button" id="copy-diagnostic-log">复制日志</button><span class="small muted" id="diagnostic-copy-status" aria-live="polite"></span></div>
    </section>
    <footer class="footer-note"><?= $isAdmin ? '备份网站时，请同时保留 app-config.php 和整个 storage 目录。' : '机器人配置、聊天记录和诊断日志保存在站长的服务器上。' ?></footer>
  </main>
<?php endif; ?>
<?php if ($authenticated): ?>
<script>
document.querySelector('nav a[href="#members"]')?.addEventListener('click', () => {
  document.getElementById('members').open = true;
});
document.getElementById('copy-invite')?.addEventListener('click', async (event) => {
  const code = document.getElementById('invite-code');
  const button = event.currentTarget;
  try {
    await navigator.clipboard.writeText(code.textContent);
    button.textContent = '已复制';
  } catch {
    window.getSelection().selectAllChildren(code);
    button.textContent = '请手动复制';
  }
});
document.getElementById('copy-diagnostic-log')?.addEventListener('click', async () => {
  const log = document.getElementById('diagnostic-log');
  const status = document.getElementById('diagnostic-copy-status');
  try {
    await navigator.clipboard.writeText(log.value);
    status.textContent = '已复制';
  } catch {
    log.focus();
    log.select();
    status.textContent = '请按 Ctrl+C 复制';
  }
});
</script>
<?php endif; ?>
</body>
</html>
