<?php
declare(strict_types=1);

function is_group_button(array $packet): bool
{
    $d = $packet['d'] ?? [];
    return ($packet['t'] ?? '') === 'INTERACTION_CREATE'
        && (int)($d['type'] ?? 0) === 11
        && ($d['scene'] ?? 'group') === 'group'
        && (int)($d['chat_type'] ?? 1) === 1
        && !empty($d['group_openid']) && !empty($d['group_member_openid'])
        && !empty($d['id']) && !empty($d['data']['resolved']['button_data']);
}

function menu_allowed(string $group, string $user, string $input): bool
{
    if (preg_match('~^/(?:help|ping|clear|memory(?: on| off)?|remember(?: .+)?|image(?: .+)?)$~i', $input)) {
        return true;
    }
    return $user !== '' && group_owner($group) === $user;
}

function acknowledge_menu_click(array $d): void
{
    $input = trim((string)$d['data']['resolved']['button_data']);
    $allowed = menu_allowed($d['group_openid'], $d['group_member_openid'], $input);
    try {
        http_json('https://api.sgroup.qq.com/interactions/' . rawurlencode($d['id']),
            qq_access_token(), ['code' => $allowed ? 0 : 4], 5000, 'PUT', 'QQBot');
    } catch (Throwable $error) {
        write_diagnostic_log('按钮应答失败', ['互动ID' => $d['id'], '错误' => safe_diagnostic_error($error)]);
    }
}

function process_menu_click(array $packet): void
{
    $d = $packet['d'];
    $group = $d['group_openid'];
    $user = $d['group_member_openid'];
    $input = trim((string)$d['data']['resolved']['button_data']);
    if (!menu_allowed($group, $user, $input)) {
        write_diagnostic_log('拒绝越权按钮', ['互动ID' => $d['id']]);
        return;
    }
    $event = (string)($packet['id'] ?? '');
    $menu = new GroupMenu($group, $user, $event !== '' ? $event : $d['id'], true);
    $menu->handle($input, []);
}

final class GroupMenu
{
    private const LEVELS = ['auto'=>'自动', 'low'=>'低', 'medium'=>'中', 'high'=>'高', 'xhigh'=>'极高'];
    private const ACTIONS = [
        'mute10'=>'禁言10分钟', 'mute60'=>'禁言1小时', 'mute1440'=>'禁言1天',
        'unmute'=>'解除禁言', 'kick'=>'移出群聊',
    ];
    public readonly string $model;
    public readonly array $models;
    public readonly bool $remember;
    public readonly string $effort;
    private readonly string $owner;
    private readonly string $defaultModel;
    private readonly string $memoryKey;
    private readonly array $settings;
    public readonly array $provider;
    public readonly string $visionModel;
    public readonly string $persona;
    public readonly string $note;

    public function __construct(
        private string $group,
        private string $user,
        private string $id,
        private bool $interaction
    ) {
        $state = state_read(static fn(array $state) => $state);
        $settings = $state['settings'];
        $this->owner = (string)($state['owners'][$group] ?? '');
        $this->memoryKey = 'memory_' . hash('sha256', $group . "\0" . $user);
        $this->settings = $settings;
        $this->provider = active_provider($settings);
        $this->remember = $this->enabled('memory') && ($settings[$this->memoryKey] ?? 'on') === 'on';
        $this->note = $this->remember ? ($state['notes'][$group][$user] ?? '') : '';
        $persona = $settings['persona_' . $group] ?? $settings['persona'] ?? 'natural';
        $this->persona = isset(PERSONAS[$persona]) ? $persona : 'natural';
        $level = $settings['effort_' . $group] ?? 'auto';
        $this->effort = isset(self::LEVELS[$level]) ? $level : 'auto';
        $this->models = $this->provider['models'];
        $this->defaultModel = $this->provider['default'];
        $key = $this->provider['shared'] ? 'shared_models' : 'models';
        $selected = (string)($state[$key][$group] ?? '');
        $this->model = in_array($selected, $this->models, true) ? $selected : $this->defaultModel;
        $vision = $this->provider['vision'];
        $this->visionModel = in_array($vision, $this->models, true) ? $vision : $this->model;
    }

    public function enabled(string $key): bool
    {
        return feature_enabled($this->settings, $this->group, $key);
    }

    private function say(string $text): void
    {
        send_group_reply($this->group, $this->id, $text, $this->interaction);
    }

    private function card(string $title, string $body, array $buttons): void
    {
        $items = [];
        $commands = [];
        foreach ($buttons as $label => $command) {
            $items[] = [
                'id' => 'menu_' . count($items),
                'render_data' => ['label' => mb_safe_substr((string)$label, 10), 'style' => 1],
                'action' => [
                    'type' => 1,
                    'permission' => ['type' => 0, 'specify_user_ids' => [$this->user]],
                    'data' => $command,
                ],
            ];
            $commands[] = $label . '  ' . $command;
        }
        $rows = array_map(static fn(array $row) => ['buttons' => $row], array_chunk($items, 3));
        $payload = [
            'msg_type' => 2, 'markdown' => ['content' => "## $title\n\n$body"],
            'keyboard' => ['content' => ['rows' => $rows]],
            ($this->interaction ? 'event_id' : 'msg_id') => $this->id, 'msg_seq' => 1,
        ];
        try {
            $response = $this->groupApi('messages', $payload);
            write_diagnostic_log('菜单发送成功', ['消息ID'=>$this->id, '菜单'=>$title, 'QQ回复ID'=>$response['id'] ?? '']);
        } catch (RuntimeException $e) {
            if (!in_array($e->getCode(), [400,403,11253,22006,304036,304061,305007,40034011,40034029,40034124,40034127], true)) {
                throw $e;
            }
            write_diagnostic_log('菜单转文字', ['消息ID'=>$this->id, '错误'=>safe_diagnostic_error($e)]);
            $this->say("$title\n$body\n@我发送以下指令\n" . implode("\n", $commands));
        }
    }

    private function groupApi(string $path, ?array $payload = null): array
    {
        $url = 'https://api.sgroup.qq.com/v2/groups/' . rawurlencode($this->group) . '/' . $path;
        return http_json($url, qq_access_token(), $payload ?? [], 15000, $payload === null ? 'GET' : 'POST', 'QQBot');
    }

    public function handle(string $input, array $mentions): bool
    {
        $input = match (strtolower($input)) {
            'codex','菜单'=>'/menu', '群管','群管理'=>'/admin', '图片识别','识图'=>'/image',
            '人设'=>'/persona', '功能开关'=>'/features', '记忆'=>'/memory', '忘记我'=>'/clear',
            default=>$input,
        };
        if (preg_match('/^记住\s*(.+)$/u', $input, $note)) {
            $input = '/remember ' . $note[1];
        }
        if (preg_match('/^(禁言|解除禁言|解禁|移出群聊|踢出)(?=\s|@|\d|$)/u', $input)) {
            $operation = preg_replace('/\s+/u', '', explode('@', $input, 2)[0]);
            $commands = array_flip(self::ACTIONS) + ['解禁'=>'unmute', '踢出'=>'kick'];
            $input = isset($commands[$operation]) ? '/admin ' . $commands[$operation] : '/admin';
        }
        if ($this->user === $this->owner && $this->enabled('admin') && $mentions && !str_starts_with($input, '/')) {
            $waiting = state_read(fn(array $s) => $s['admin_target'][$this->group] ?? []);
            if (($waiting['owner'] ?? '') === $this->user && $waiting['expires'] > time()) {
                $input = '/admin ' . $waiting['action'];
            }
        }
        if ($input === '') {
            $this->say('请在 @我 时写上问题，或发送「群管」选择操作。');
            return true;
        }
        if (!preg_match('~^/(menu|ping|help|status|image|memory|clear|think|model|admin|features|persona|remember)(?:\s+([\s\S]*))?$~i', $input, $match)) {
            return false;
        }
        if (!menu_allowed($this->group, $this->user, $input)) {
            $this->say('这项操作仅限本群机器人主人使用。');
            return true;
        }
        $arg = trim($match[2] ?? '');
        switch (strtolower($match[1])) {
            case 'menu':
                $this->card('主人菜单', $this->summary() . "\n按钮无响应时，请检查互动事件订阅。", [
                    '切换模型'=>'/model list', '思考程度'=>'/think', '群管理'=>'/admin',
                    '聊天记忆'=>'/memory', '运行状态'=>'/status', '图片识别'=>'/image',
                    '当前模型'=>'/model', '恢复默认'=>'/model reset', '连通测试'=>'/ping',
                    '使用说明'=>'/help', '切换人设'=>'/persona', '功能开关'=>'/features',
                ]);
                break;
            case 'help':
                $this->card('使用说明', "@我发送文字或图片即可聊天。\n每人在每个群独立记忆，发送 /clear 清空自己的上下文。\n主人发送 codex 打开管理菜单。", [
                    '聊天记忆'=>'/memory', '图片识别'=>'/image', '连通测试'=>'/ping',
                ]);
                break;
            case 'ping':
                $this->say('收到！QQ 官方机器人的群消息收发正常。');
                break;
            case 'status':
                $this->status();
                break;
            case 'image':
                $this->imageMenu($arg);
                break;
            case 'features':
                $this->features($arg);
                break;
            case 'persona':
                $this->personas($arg);
                break;
            case 'remember':
                if (!$this->remember) {
                    $this->say('请先开启聊天记忆。');
                } elseif ($arg === '') {
                    $this->say('示例：@我 记住 我喜欢简短回答。新内容会替换旧偏好，发送 /clear 可清除。');
                } else {
                    state_transaction(function (array &$state) use ($arg): void {
                        $state['notes'][$this->group][$this->user] = mb_safe_substr($arg, 300);
                    });
                    $this->say('已保存本群个人偏好，最多 300 字。用「记住 新偏好」替换，/clear 清除。');
                }
                break;
            case 'memory':
            case 'clear':
                $this->memory(strtolower($match[1]) === 'clear' ? 'clear' : $arg);
                break;
            case 'think':
                $this->thinking($arg);
                break;
            case 'model':
                $this->changeModel($arg);
                break;
            case 'admin':
                $this->admin($arg, $mentions);
                break;
        }
        return true;
    }

    private function summary(): string
    {
        $model = $this->model === '' ? '未配置' : $this->model;
        return "本群人设　" . PERSONAS[$this->persona][0] . "\n本群模型　$model\n思考程度　" . self::LEVELS[$this->effort] . "\n我的记忆　" . ($this->remember ? '开启' : '关闭');
    }

    private function status(): void
    {
        $last = setting('chat_status_' . $this->group, '本群暂无请求记录');
        try {
            if ($this->provider['shared']) {
                $result = $this->models ? '使用站长公共模型' : '站长已关闭公共模型';
            } else {
                $models = fetch_model_ids(setting('api_base_url'), decrypt_value(setting('api_key')));
                $result = in_array($this->model, $models, true) ? '模型列表连通，当前模型在列' : '接口连通，当前模型未列出';
            }
        } catch (Throwable $e) {
            $result = '模型列表访问失败，错误码 ' . $e->getCode();
            write_diagnostic_log('状态查询失败', ['错误'=>safe_diagnostic_error($e)]);
        }
        $this->card('运行状态', $this->summary() . "\n$result\n$last", ['刷新'=>'/status','主人菜单'=>'/menu']);
    }

    private function memory(string $arg): void
    {
        if (!$this->enabled('memory') && !in_array($arg, ['clear','off'], true)) {
            $this->say('聊天记忆已由主人关闭。发送 /clear 仍可清除你的历史和偏好。');
            return;
        }
        $enabled = $this->remember;
        $notice = '';
        if (in_array($arg, ['clear','off','on'], true)) {
            $enabled = $arg === 'clear' ? $enabled : $arg === 'on';
            state_transaction(function (array &$state) use ($arg, $enabled): void {
                $state['settings'][$this->memoryKey] = $enabled ? 'on' : 'off';
                if ($arg !== 'on') {
                    unset($state['history'][$this->group][$this->user], $state['notes'][$this->group][$this->user]);
                }
            });
            $notice = $arg === 'on' ? "记忆已开启。\n" : "你的本群上下文已清空。\n";
        }
        $rounds = count(chat_history($this->group, $this->user)) / 2;
        $saved = $this->note !== '' && !in_array($arg, ['clear','off'], true) ? '已保存' : '未设置';
        $this->card('我的聊天记忆', $notice . ($enabled ? '开启' : '关闭') . " · 已记住 $rounds / 4 轮\n长期偏好　$saved\n发送「记住 我喜欢简短回答」保存偏好。关闭或清空将删除个人偏好和本群上下文。", [
            '开启记忆'=>'/memory on', '关闭并清空'=>'/memory off', '清空记忆'=>'/clear',  '如何记住'=>'/remember',
        ]);
    }

    private function thinking(string $arg): void
    {
        if ($arg !== '' && !isset(self::LEVELS[$arg])) {
            $this->say('请发送 /think 选择思考程度。');
            return;
        }
        if ($arg !== '') {
            set_setting('effort_' . $this->group, $arg);
        }
        $level = self::LEVELS[$arg === '' ? $this->effort : $arg];
        $buttons = [];
        foreach (self::LEVELS as $value => $label) {
            $buttons[$label] = '/think ' . $value;
        }
        $buttons['主人菜单'] = '/menu';
        $this->card('思考程度', "本群当前设置为「{$level}」。自动使用模型默认值，其他档位取决于模型支持。", $buttons);
    }

    private function changeModel(string $arg): void
    {
        if (!$this->models || $this->defaultModel === '') {
            $this->say('请先在网页面板配置接口并选择默认模型。');
            return;
        }
        if (preg_match('~^list(?: (\d+))?$~i', $arg, $match)) {
            $pages = (int)ceil(count($this->models) / 6);
            $page = max(1, min($pages, (int)($match[1] ?? 1)));
            $buttons = [];
            $lines = ["当前模型　$this->model"];
            foreach (array_slice($this->models, 6 * ($page - 1), 6) as $i => $name) {
                $number = $i + 1;
                $lines[] = "$number. $name";
                $buttons["$number " . mb_safe_substr($name, 8)] = '/model select ' . substr(hash('sha256', $name), 0, 20);
            }
            if ($page > 1) {
                $buttons['上一页'] = '/model list ' . ($page - 1);
            }
            if ($page < $pages) {
                $buttons['下一页'] = '/model list ' . ($page + 1);
            }
            $buttons['主人菜单'] = '/menu';
            $this->card("选择模型 $page / $pages", implode("\n", $lines), $buttons);
            return;
        }
        $notice = "当前模型　$this->model";
        if (strcasecmp($arg, 'reset') === 0) {
            delete_group_model($this->group, $this->provider['shared']);
            $notice = "已恢复默认模型　$this->defaultModel";
        } elseif ($arg !== '') {
            if (preg_match('~^select ([a-f0-9]{20})$~', $arg, $match)) {
                $arg = '';
                foreach ($this->models as $name) {
                    if (substr(hash('sha256', $name), 0, 20) === $match[1]) {
                        $arg = $name;
                        break;
                    }
                }
            }
            if (!in_array($arg, $this->models, true)) {
                $this->say('模型已失效，请发送 /model list 重新选择。');
                return;
            }
            set_group_model($this->group, $arg, $this->provider['shared']);
            $notice = "本群已切换到　$arg";
        }
        $this->card('本群模型', $notice, ['模型列表'=>'/model list','恢复默认'=>'/model reset','主人菜单'=>'/menu']);
    }

    private function imageMenu(string $arg): void
    {
        if (!$this->enabled('chat') || !$this->enabled('image')) {
            $this->say('识图需要开启群聊回复和图片识别，请主人检查网页及本群功能开关。');
            return;
        }
        if ($this->visionModel === '') {
            $this->say('请先在网页「模型配置」里选择支持图片输入的模型。');
            return;
        }
        if (isset(IMAGE_TASKS[$arg]) || $arg === 'cancel') {
            state_transaction(function (array &$state) use ($arg): void {
                $pending = &$state['image_tasks'][$this->group];
                $pending = array_filter($pending ?? [], static fn(array $task): bool => $task['expires'] > time());
                unset($pending[$this->user]);
                if ($arg !== 'cancel') {
                    $pending[$this->user] = ['task'=>$arg, 'expires'=>time() + 120];
                }
            });
            if ($arg === 'cancel') {
                $this->say('已取消图片任务。');
                return;
            }
            $this->card(IMAGE_TASKS[$arg][0], "请在 2 分钟内 @我 并附上图片一起发送。只对你在本群的下一条图片消息生效。\n附带问题时优先回答你的问题。", ['取消任务'=>'/image cancel']);
            return;
        }
        $this->card('图片识别', "识图模型　$this->visionModel\n点选用途后，@我 和图片一起发。也可以直接 @我 发图片和问题。\n每次最多 3 张，图片会交给模型服务。", [
            '提取文字'=>'/image ocr', '翻译图片'=>'/image translate', '描述图片'=>'/image describe',
            '使用说明'=>'/help', '聊天记忆'=>'/memory',
        ]);
    }

    private function features(string $arg): void
    {
        $settings = $this->settings;
        if (preg_match('/^(chat|image|admin|memory) (on|off)$/', $arg, $match)) {
            [, $key, $value] = $match;
            $settings = state_transaction(function (array &$state) use ($key, $value): array {
                $state['settings']['group_' . $this->group . '_' . $key] = $value;
                if ($key === 'admin' && $value === 'off') {
                    unset($state['pending_admin'][$this->group], $state['admin_target'][$this->group]);
                }
                if (in_array($key, ['chat','image'], true) && $value === 'off') {
                    unset($state['image_tasks'][$this->group]);
                }
                return $state['settings'];
            });
        }
        $buttons = [];
        $lines = [];
        foreach (BOT_FEATURES as $key => $name) {
            if (($settings['feature_' . $key] ?? 'on') !== 'on') {
                $lines[] = "$name　网页已关闭";
                continue;
            }
            $on = feature_enabled($settings, $this->group, $key);
            $lines[] = $name . ($on ? '　开启' : '　关闭');
            $buttons[($on ? '关闭' : '开启') . $name] = "/features $key " . ($on ? 'off' : 'on');
        }
        $buttons['主人菜单'] = '/menu';
        $this->card('本群功能', implode("\n", $lines), $buttons);
    }

    private function personas(string $arg): void
    {
        $options = PERSONAS;
        if (empty($this->settings['custom_prompt'])) {
            unset($options['custom']);
        }
        $current = $this->persona;
        if (isset($options[$arg])) {
            set_setting('persona_' . $this->group, $arg);
            $current = $arg;
        }
        $buttons = [];
        foreach ($options as $id => $style) {
            $buttons[$style[0]] = '/persona ' . $id;
        }
        $buttons['主人菜单'] = '/menu';
        $this->card('本群人设', '当前人设　' . PERSONAS[$current][0] . "\n自定义内容请在网页填写。", $buttons);
    }

    private function admin(string $arg, array $mentions): void
    {
        if (!$this->enabled('admin')) {
            $this->say('群管理已关闭。请在网页和本群「功能开关」中开启。');
            return;
        }
        if ($arg === 'stop') {
            state_transaction(function (array &$state): void {
                unset($state['admin_target'][$this->group], $state['pending_admin'][$this->group]);
            });
            $this->say('已取消群管操作。');
            return;
        }
        if ($arg === '') {
            $this->card('群管理', "先选操作，再发「@我 @群友」，最后点确认。\n也可以直接发「@我 禁言10分钟 @群友」。请在 QQ 中点选成员。\n第一次使用请先查看权限。", [
                '查看权限'=>'/admin role', '禁言状态'=>'/admin muted', '主人菜单'=>'/menu',
                '禁言10分钟'=>'/admin mute10', '禁言1小时'=>'/admin mute60', '禁言1天'=>'/admin mute1440',
                '解除禁言'=>'/admin unmute', '移出群聊'=>'/admin kick',
            ]);
            return;
        }
        if (preg_match('~^(confirm|cancel) ([a-f0-9]{24})$~', $arg, $match)) {
            $this->finishAdmin($match[1], $match[2]);
            return;
        }
        if ($arg === 'role' || $arg === 'muted') {
            try {
                $info = $this->groupApi('bot_state');
                $role = ['admin'=>'管理员', 'owner'=>'群主', 'member'=>'普通成员'][$info['member_role'] ?? ''] ?? '未知';
                $text = "机器人身份　$role\n群主授权移出成员　" . ($this->canRemove($info) ? '已授权' : '未授权');
                if ($arg === 'muted') {
                    $data = $this->groupApi('restrict_chat_setting');
                    $mode = ['none'=>'关闭', 'always'=>'开启', 'schedule'=>'定时'][$data['global_rule']['mode'] ?? ''] ?? '未知';
                    $members = $data['members'] ?? [];
                    $text = "全员禁言　$mode\n禁言中　" . count($members) . ' 人';
                    foreach (array_slice($members, 0, 10) as $member) {
                        $text .= "\n" . $this->memberName($member) . ' 至 ' . ($member['mute_expire_at'] ?? '');
                    }
                    if (count($members) > 10) {
                        $text .= "\n仅显示前十位";
                    }
                }
            } catch (Throwable $e) {
                $text = $this->adminError($e);
            }
            $this->card('群管理查询', $text, ['返回群管'=>'/admin', '主人菜单'=>'/menu']);
            return;
        }
        $action = preg_split('/[\s@]/u', $arg, 2)[0];
        if (isset(self::ACTIONS[$action]) && !$mentions) {
            try {
                $info = $this->groupApi('bot_state');
                if (!in_array($info['member_role'] ?? '', ['admin','owner'], true)) {
                    $this->say('请先让群主把机器人设为群管理员。');
                    return;
                }
                if ($action === 'kick' && !$this->canRemove($info)) {
                    $this->say('请群主先为机器人开启「移除群成员」权限。');
                    return;
                }
            } catch (Throwable $e) {
                $this->say($this->adminError($e));
                return;
            }
            state_transaction(function (array &$state) use ($action): void {
                unset($state['pending_admin'][$this->group]);
                $state['admin_target'][$this->group] = [
                    'action'=>$action, 'owner'=>$this->user, 'expires'=>time() + 90,
                ];
            });
            $this->card('选择成员', '准备' . self::ACTIONS[$action] . "。请在 90 秒内发一条消息：\n@我 @目标群友\n用 QQ 的 @ 功能依次选择我和一位普通群友。下一步会让你确认。", [
                '取消操作'=>'/admin stop',
            ]);
            return;
        }
        if (!isset(self::ACTIONS[$action]) || count($mentions) !== 1) {
            $this->say('请从 /admin 选择操作，并在同一条指令中 @一位普通成员。');
            return;
        }
        $target = $mentions[0] ?? [];
        $member = (string)($target['member_openid'] ?? $target['id'] ?? '');
        if ($member !== '' && empty($target['member_role']) && empty($target['bot']) && ($target['scope'] ?? 'single') === 'single') {
            try {
                $profile = $this->groupApi('members/' . rawurlencode($member));
                if (($profile['member_openid'] ?? '') === $member) {
                    $target = $profile + $target;
                }
            } catch (Throwable $error) {
                write_diagnostic_log('无法核对成员身份', ['错误'=>safe_diagnostic_error($error)]);
                $this->say('QQ 未返回成员身份，机器人也无法查询。请检查成员信息接口权限，再用 QQ 的 @ 功能选择普通成员。');
                return;
            }
        }
        $target['member_openid'] = $member;
        if ($member === '' || $member === $this->owner || !empty($target['bot']) || !empty($target['is_you'])
            || ($target['scope'] ?? 'single') !== 'single' || ($target['member_role'] ?? '') !== 'member') {
            $this->say('仅可选择身份明确的普通群成员，请检查 @ 的对象。');
            return;
        }
        $name = $this->memberName($target);
        $nonce = bin2hex(random_bytes(12));
        state_transaction(function (array &$state) use ($action, $member, $nonce, $name): void {
            unset($state['admin_target'][$this->group]);
            $state['pending_admin'][$this->group] = [
                'owner'=>$this->user, 'nonce'=>$nonce, 'member'=>$member, 'name'=>$name,
                'action'=>$action, 'expires'=>time() + 90,
            ];
        });
        $this->card('确认群管操作', "成员　$name\n操作　" . self::ACTIONS[$action] . "\n90 秒内有效，每次只保留最新操作。", [
            '确认执行'=>"/admin confirm $nonce", '取消'=>"/admin cancel $nonce",
        ]);
    }

    private function memberName(array $member): string
    {
        $label = ($member['member_nickname'] ?? '') ?: ($member['username'] ?? '群成员');
        $safe = preg_replace('/[^\p{L}\p{N} _-]/u', '', (string)$label);
        return mb_safe_substr($safe ?: '群成员', 20) . '（尾号 ' . substr((string)($member['member_openid'] ?? ''), -6) . '）';
    }

    private function canRemove(array $info): bool
    {
        foreach ($info['admin_permissions'] ?? [] as $item) {
            if (($item['permission'] ?? '') === 'remove_member' && ($item['group_authorized'] ?? false) === true) {
                return true;
            }
        }
        return false;
    }

    private function adminError(Throwable $error): string
    {
        write_diagnostic_log('群管接口失败', ['消息ID'=>$this->id, '错误'=>safe_diagnostic_error($error)]);
        return match ($error->getCode()) {
            40103011 => '请在 QQ 机器人管理后台开启移除群成员权限。',
            40103012 => '请群主给机器人开启移除群成员权限。',
            11253, 403 => '机器人缺少接口权限，请检查开放平台授权和群内管理员身份。',
            default => '群管请求未获成功确认，请先核对群内状态。错误码 ' . $error->getCode(),
        };
    }

    private function finishAdmin(string $choice, string $nonce): void
    {
        // 先一次性取走确认记录。网络超时或回调重投都不能重复执行群管。
        $pending = state_transaction(function (array &$state) use ($nonce): ?array {
            $pending = $state['pending_admin'][$this->group] ?? null;
            if (!$pending || $pending['owner'] !== $this->user || ($state['owners'][$this->group] ?? '') !== $this->user
                || !hash_equals($pending['nonce'], $nonce)) {
                return null;
            }
            unset($state['pending_admin'][$this->group]);
            return $pending['expires'] > time() ? $pending : null;
        });
        if (!$pending || $choice === 'cancel') {
            $this->say($pending ? '已取消。' : '确认已失效或已处理，请重新打开群管理。');
            return;
        }
        $action = $pending['action'];
        $member = $pending['member'];
        try {
            $info = $this->groupApi('bot_state');
            if (!in_array($info['member_role'] ?? '', ['admin','owner'], true)) {
                $text = '请先将机器人设为群管理员。';
            } elseif ($member === ($info['member_openid'] ?? '') || group_owner($this->group) !== $this->user) {
                $text = '成员或主人身份异常，操作已取消。';
            } elseif ($action === 'kick' && !$this->canRemove($info)) {
                $text = '请群主给机器人开启移除群成员权限。';
            } else {
                $this->applyAdmin($action, $member);
                $text = '已执行「' . self::ACTIONS[$action] . '」　' . $pending['name'];
                write_diagnostic_log('群管执行成功', ['消息ID'=>$this->id,'操作'=>self::ACTIONS[$action],'成员'=>$pending['name']]);
            }
        } catch (Throwable $e) {
            $text = $this->adminError($e);
        }
        $this->say($text);
    }

    private function applyAdmin(string $action, string $member): void
    {
        if ($action === 'kick') {
            $result = $this->groupApi('batch_remove_members', ['member_openids'=>[$member]]);
            if (($result['remove_members_result'] ?? '') !== 'success') {
                throw new RuntimeException('移出成员未返回成功结果。');
            }
            return;
        }
        $op = 'del';
        $expires = '';
        if ($action !== 'unmute') {
            $minutes = (int)substr($action, 4);
            $status = $this->groupApi('restrict_chat_setting');
            $muted = array_column($status['members'] ?? [], 'member_openid');
            $op = in_array($member, $muted, true) ? 'update' : 'add';
            $expires = gmdate(DATE_RFC3339, time() + $minutes * 60);
        }
        $this->groupApi('restrict_chat_setting', ['members'=>[[
            'op'=>$op, 'member_openid'=>$member, 'mute_expire_at'=>$expires,
        ]]]);
    }
}
