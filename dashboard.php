<?php
declare(strict_types=1);
if (empty($authenticated)) {
    exit;
}
$stats = [];
for ($offset = 6; $offset >= 0; $offset--) {
    $day = gmdate('Y-m-d', time() + 28800 - 86400 * $offset);
    $stats[$day] = $state['usage'][$day] ?? 0;
}
$peak = max(1, max($stats));
?>
<?php if (!empty($site['announcement'])): ?>
  <aside class="announcement"><strong>站点公告</strong> <?= nl2br(h($site['announcement'])) ?></aside>
<?php endif; ?>
<section class="metrics">
  <div><span>今日互动</span><strong><?= (int)($state['received'][$today] ?? 0) ?></strong></div>
  <div><span>今日请求</span><strong><?= $stats[$today] ?></strong></div>
  <div><span>已绑定群聊</span><strong><?= count($ownerRows) ?></strong></div>
  <div class="trend">
    <span>近 7 天模型请求</span>
    <div class="bars">
    <?php foreach ($stats as $day => $amount): ?>
      <div title="<?= h($day) ?> · <?= $amount ?> 次">
        <b><?= $amount ?></b><i style="height:<?= 3 + (int)(24 * $amount / $peak) ?>px"></i>
        <small><?= substr($day, 5) ?></small>
      </div>
    <?php endforeach; ?>
    </div>
  </div>
</section>
<?php if ($isAdmin): ?>
  <details id="members" class="panel-card" <?= $invite !== '' || in_array($action ?? '', ['enable','disable', ...$siteActions], true) ? 'open' : '' ?>>
    <summary>站长中心 <span><?= count($members) ?> 名成员　·　<?= count($activeInvites) ?> 个有效邀请</span></summary>
    <h3>成员管理</h3>
    <form method="post" class="row">
      <?= $csrf ?>
      <label>生成数量 <input class="count" name="count" type="number" min="1" max="20" value="1"></label>
      <button name="action" value="invite">生成邀请码</button>
      <span class="small muted">每人一个，24 小时内有效</span>
    </form>
    <?php if ($invite !== ''): ?>
      <div class="notice row">
        <code id="invite-code"><?= h($invite) ?></code>
        <button type="button" class="button-secondary" id="copy-invite">复制邀请码</button>
      </div>
    <?php endif; ?>
    <?php if ($activeInvites): ?>
      <details>
        <summary>待使用的邀请码</summary>
        <?php foreach ($activeInvites as $digest => $expires): ?>
          <form method="post" class="row">
            <?= $csrf ?>
            <input type="hidden" name="digest" value="<?= h((string)$digest) ?>">
            <span>尾号 <?= h($site['tails'][$digest] ?? '旧版') ?>　<?= gmdate('m-d H:i', $expires + 28800) ?> 到期</span>
            <button class="button-danger" name="action" value="revoke">撤销</button>
          </form>
        <?php endforeach; ?>
      </details>
    <?php endif; ?>
    <?php foreach ($members as $memberId => $member): ?>
      <div class="member">
        <div>
          <strong><?= h($member['name']) ?></strong>
          <span class="small"><?= $member['enabled'] ? '使用中' : '已停用' ?></span>
          <p class="small muted">今日公共用量 <?= ($member['usage_day'] ?? '') === $today ? $member['used'] : 0 ?> 次
            <?php if (isset($member['invite_tail'])): ?> · 邀请尾号 <?= h($member['invite_tail']) ?> · <?= gmdate('Y-m-d', $member['joined'] + 28800) ?> 加入<?php endif; ?>
          </p>
        </div>
        <form method="post" class="row">
          <?= $csrf ?>
          <input type="hidden" name="member_id" value="<?= h($memberId) ?>">
          <label>每日额度 <input name="limit" class="count" type="number" min="0" max="999999" placeholder="<?= (int)($shared['limit'] ?? 0) ?>" value="<?= h((string)($member['limit'] ?? '')) ?>"></label>
          <button name="action" value="set_limit" class="button-secondary">保存额度</button>
          <?php if ($member['enabled']): ?>
            <button name="action" value="disable" class="button-danger" onclick="return confirm('确认暂停该成员的登录、回调和任务？')">停用</button>
          <?php else: ?>
            <button name="action" value="enable">启用</button>
          <?php endif; ?>
        </form>
      </div>
    <?php endforeach; ?>
    <h3>公共模型</h3>
    <form method="post">
      <?= $csrf ?>
      <div class="row">
        <label class="check"><input type="checkbox" name="share" <?= $shared ? 'checked' : '' ?>>开放站长接口</label>
        <label>每人每日额度 <input class="count" type="number" min="0" max="999999" name="limit" value="<?= (int)($shared['limit'] ?? 30) ?>"></label>
      </div>
      <p class="small muted">发布当前个人接口的默认模型和识图模型。更改接口或密钥后需重新发布。成员额度留空跟随默认值，填 0 暂停使用公共接口。</p>
      <p>当前已发布　<?= $shared ? h(implode('、', $shared['models'])) : '未开放' ?></p>
      <details>
        <summary>选择额外开放的模型</summary>
        <div class="choices">
        <?php foreach ($models as $model): ?>
          <label class="check"><input type="checkbox" name="publish_models[]" value="<?= h((string)$model) ?>" <?= in_array($model, $shared['models'] ?? [], true) ? 'checked' : '' ?>><?= h((string)$model) ?></label>
        <?php endforeach; ?>
        </div>
      </details>
      <p class="small muted">每次提交聊天或识图计 1 次，失败也计入，自动重试合并计算。北京时间零点重置，费用由站长接口承担。</p>
      <button name="action" value="publish">更新公共设置</button>
    </form>
    <h3>站点公告</h3>
    <form method="post">
      <?= $csrf ?>
      <textarea name="announcement" rows="3" maxlength="500" placeholder="成员登录后可见，留空清除公告"><?= h($site['announcement'] ?? '') ?></textarea>
      <button name="action" value="announcement">保存公告</button>
    </form>
  </details>
<?php endif; ?>
<section class="panel-card" id="features">
  <div class="card-heading"><h2>对话与功能</h2><span class="small muted">适用于我的机器人</span></div>
  <form method="post">
    <?= $csrf ?>
    <div class="switches">
    <?php foreach (BOT_FEATURES as $key => $label): ?>
      <label><?= $label ?><input type="checkbox" name="feature_<?= $key ?>" <?= ($settings['feature_' . $key] ?? 'on') === 'on' ? 'checked' : '' ?>></label>
    <?php endforeach; ?>
    </div>
    <div class="persona">
      <label>默认人设
        <select name="persona">
          <?php foreach (PERSONAS as $id => $style): ?>
            <option value="<?= h($id) ?>" <?= ($settings['persona'] ?? 'natural') === $id ? 'selected' : '' ?>><?= h($style[0]) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label>自定义人设
        <textarea rows="3" name="custom_prompt" maxlength="1500" placeholder="例如：叫我小林，回答先说结论，尽量用两句话说清楚。"><?= h($settings['custom_prompt'] ?? '') ?></textarea>
      </label>
    </div>
    <p class="small muted">群主人可以单独切换人设和开关。网页关闭的功能对所有群生效。群友发「记住 我喜欢简短回答」保存偏好，发 /clear 清除。</p>
    <div class="row">
      <button name="action" value="features">保存对话设置</button>
      <label class="check"><input type="checkbox" name="reset_groups">同时重置各群的人设和开关</label>
    </div>
  </form>
</section>
