<?php
declare(strict_types=1);

final class NetworkFailure extends RuntimeException {}

function public_ipv4(string $ip): bool
{
    return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE) !== false
        && (int)explode('.', $ip)[0] < 224;
}

function backup_dns_enabled(): bool
{
    return account_transaction(static fn(array $records): bool => !empty($records['backup_dns']), true);
}

function recent_address(string $host, int $port, bool $backup = false): string
{
    $key = ($backup ? 'doh:' : '') . $host . ':' . $port;
    $entry = state_read(static fn(array $s): array => $s['network'][$key] ?? []);
    $ip = (string)($entry['ip'] ?? '');
    return ($entry['until'] ?? 0) > time() && public_ipv4($ip) ? $ip : '';
}

function remember_address(string $host, int $port, string $ip, ?int $dnsExpiry = null): void
{
    // 只记录经过 HTTPS 校验的公网 IPv4。使用备用地址时不延长有效期。
    $until = min(time() + 300, $dnsExpiry ?? PHP_INT_MAX);
    if ($until <= time() || !public_ipv4($ip) || filter_var($host, FILTER_VALIDATE_IP)) {
        return;
    }
    try {
        $key = ($dnsExpiry === null ? '' : 'doh:') . $host . ':' . $port;
        $previous = state_read(static fn(array $s): array => $s['network'][$key] ?? []);
        if (($previous['ip'] ?? '') === $ip && ($previous['until'] ?? 0) > time() + 240) {
            return;
        }
        state_transaction(static function (array &$state) use ($key, $ip, $until): void {
            $state['network'] = array_filter($state['network'] ?? [], static fn(array $item): bool => $item['until'] > time());
            unset($state['network'][$key]);
            $state['network'][$key] = ['ip'=>$ip, 'until'=>$until];
            $state['network'] = array_slice($state['network'], -16, null, true);
        });
    } catch (Throwable $ignored) {
        // 请求已经发出，缓存写入失败不能导致再次发送。
        error_log('QQ network cache write failed.');
    }
}

// 只向解析服务提交域名。两个入口都固定连接地址，证书仍按 dns.alidns.com 校验。
function backup_dns_lookup(string $host, string $endpoint, int $budget): array
{
    $host = strtolower(rtrim($host, '.'));
    if (!filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) || !str_contains($host, '.')) {
        throw new NetworkFailure($endpoint . ' 备用解析需要有效的公网域名。', 6);
    }
    $url = 'https://dns.alidns.com/resolve?name=' . rawurlencode($host) . '&type=A';
    $deadline = microtime(true) + $budget / 1000;
    $reason = '超出请求时限';
    foreach (['223.5.5.5', '223.6.6.6'] as $server) {
        $timeout = min(1600, (int)(($deadline - microtime(true)) * 1000));
        if ($timeout < 100) {
            break;
        }
        $curl = curl_init($url);
        if (!$curl || !curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => $timeout,
            CURLOPT_RESOLVE => ['dns.alidns.com:443:' . $server],
            CURLOPT_HTTPHEADER => ['Accept: application/dns-json'],
            CURLOPT_PROXY => '', CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_SSL_VERIFYPEER => true,
        ])) {
            throw new NetworkFailure($endpoint . ' 无法配置备用解析。');
        }
        $raw = curl_exec($curl);
        $code = curl_errno($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        if ($raw === false || $status !== 200) {
            $reason = $code ? "cURL $code" : "HTTP $status";
            continue;
        }
        $data = json_decode($raw, true);
        $question = $data['Question'][0] ?? $data['Question'] ?? [];
        if (($data['Status'] ?? null) !== 0 || !empty($data['TC']) || ($question['type'] ?? null) !== 1 ||
            strtolower(rtrim((string)($question['name'] ?? ''), '.')) !== $host || !is_array($data['Answer'] ?? null)) {
            $reason = '解析服务未返回有效记录';
            continue;
        }

        // 仅接受所查域名及其别名链上的公网 IPv4，缓存不得超过链上最短有效期。
        $names = [$host => 300];
        foreach ($data['Answer'] as $record) {
            $name = strtolower(rtrim((string)($record['name'] ?? ''), '.'));
            if (!isset($names[$name])) {
                continue;
            }
            $value = (string)($record['data'] ?? '');
            $ttl = min($names[$name], max(0, (int)($record['TTL'] ?? 0)));
            if (($record['type'] ?? null) === 5) {
                $names[strtolower(rtrim($value, '.'))] = $ttl;
            } elseif (($record['type'] ?? null) === 1 && public_ipv4($value)) {
                return [$value, time() + $ttl];
            }
        }
        $reason = '没有可用的公网 IPv4 地址';
    }
    throw new NetworkFailure("$endpoint 备用解析失败（{$reason}），请检查域名及主机到阿里公共 DNS 的 HTTPS 连接。", 6);
}

function validate_member_api(string $url): void
{
    $parts = parse_url($url);
    $host = $parts['host'] ?? '';
    if (($parts['scheme'] ?? '') !== 'https' || ($parts['port'] ?? 443) < 1 ||
        isset($parts['user']) || isset($parts['pass']) ||
        !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) ||
        preg_match('/[\x00-\x20\\\\]/', $url)) {
        throw new RuntimeException('成员请使用公网 HTTPS 模型接口。');
    }
    if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        if (!public_ipv4($host)) {
            throw new RuntimeException('模型接口需要能解析到公网 IPv4 地址。');
        }
    } elseif (!preg_match('/\.[a-z][a-z0-9-]*\z/i', $host)) {
        throw new RuntimeException('请填写有效的公网域名或 IPv4 地址。');
    }
}

function member_system_address(string $host, int $port, string $endpoint, bool $probe, bool &$cached): string
{
    $addresses = @gethostbynamel($host);
    if (!$addresses) {
        $ip = $probe ? '' : recent_address($host, $port);
        if ($ip === '') {
            throw new NetworkFailure($endpoint . ' DNS 解析失败，网站未取得 IPv4 地址。', 6);
        }
        $cached = true;
        write_diagnostic_log('DNS 解析失败，使用近期地址', ['接口'=>$endpoint]);
        return $ip;
    }
    foreach ($addresses as $address) {
        if (public_ipv4($address)) {
            return $address;
        }
    }
    throw new RuntimeException('模型接口需要能解析到公网 IPv4 地址。');
}

function network_request(
    string $url, array $options, string $label, bool $memberApi = false,
    bool $hideHost = false, bool $probe = false, ?bool $backupDns = null
): array {
    if (!function_exists('curl_init')) {
        throw new RuntimeException('主机未启用 PHP cURL 扩展。');
    }
    $host = (string)parse_url($url, PHP_URL_HOST);
    $https = strtolower((string)parse_url($url, PHP_URL_SCHEME)) === 'https';
    $port = (int)(parse_url($url, PHP_URL_PORT) ?? ($https ? 443 : 80));
    $endpoint = $hideHost ? '站长公共模型' : $label . '（' . $host . '）';
    $cached = false;
    $started = microtime(true);
    $budget = $options[CURLOPT_TIMEOUT_MS];
    $dnsExpiry = null;
    $domain = $https && str_contains($host, '.') && !filter_var($host, FILTER_VALIDATE_IP);
    $backup = $domain && ($backupDns ?? backup_dns_enabled());
    if ($memberApi) {
        validate_member_api($url);
    }
    if ($memberApi || $backup) {
        $options[CURLOPT_PROXY] = '';
        $options[CURLOPT_FOLLOWLOCATION] = false;
        if ($domain) {
            if ($backup) {
                $address = $probe ? '' : recent_address($host, $port, true);
                $cached = $address !== '';
                if (!$cached) {
                    [$address, $dnsExpiry] = backup_dns_lookup($host, $endpoint, $budget - 500);
                }
            } else {
                $address = member_system_address($host, $port, $endpoint, $probe, $cached);
            }
            $options[CURLOPT_RESOLVE] = [$host . ':' . $port . ':' . $address];
            $options[CURLOPT_IPRESOLVE] = CURL_IPRESOLVE_V4;
        }
    }
    $retried = false;
    do {
        $remaining = $budget - (int)((microtime(true) - $started) * 1000);
        if ($remaining <= 0) {
            throw new NetworkFailure($endpoint . ' 域名解析耗时过长，已超出请求时限。', 28);
        }
        $options[CURLOPT_TIMEOUT_MS] = $remaining;
        $curl = curl_init($url);
        if ($curl === false || !curl_setopt_array($curl, $options)) {
            throw new RuntimeException($endpoint . ' 无法配置网络请求。');
        }
        $raw = curl_exec($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $code = curl_errno($curl);
        $error = curl_error($curl);
        $sent = curl_getinfo($curl, CURLINFO_REQUEST_SIZE);
        $ip = (string)curl_getinfo($curl, CURLINFO_PRIMARY_IP);
        curl_close($curl);
        $elapsed = (int)round((microtime(true) - $started) * 1000);
        if ($raw !== false) {
            if ($https && !$cached && ($probe || ($status >= 200 && $status < 300))) {
                remember_address($host, $port, $ip, $dnsExpiry);
            }
            if ($retried) {
                write_diagnostic_log('DNS 重试已连通', ['接口'=>$endpoint, '总耗时毫秒'=>$elapsed]);
            }
            return [$raw, $status];
        }

        $dns = $code === 6 || ($code === 28 && preg_match('/resolving timed out|resolve timeout|name lookup timed out/i', $error));
        $reason = match (true) {
            $dns => $code === 28 ? 'DNS 域名解析超时' : 'DNS 域名解析失败',
            $code === 5 => '代理服务器域名解析失败',
            $code === 7 => '连接失败，请检查网站出站网络及目标端口',
            $code === 28 => $sent > 0 ? '等待接口响应超时' : '建立连接超时',
            in_array($code, [35,51,60,77], true) => '安全连接或证书校验失败',
            $code === 23 && $label === 'QQ 图片下载' => '图片过大或写入失败',
            default => '网络传输失败',
        };
        $stage = $backup ? ($cached ? '使用备用缓存，' : '备用解析成功，') : '';
        $failure = "$endpoint {$stage}{$reason}（cURL {$code}，耗时 $elapsed 毫秒）";
        // 解析阶段失败且未发出任何 HTTP 数据才重试。读取超时不能重放聊天、发言或群管请求。
        if ($probe || $backup || !$dns || $sent !== 0 || $status !== 0 || $retried || $memberApi || $budget - $elapsed < 500) {
            throw new NetworkFailure($failure . ($retried ? '，已重试一次' : ''), $code);
        }
        $retried = true;
        $address = $https ? recent_address($host, $port) : '';
        if ($address !== '') {
            $cached = true;
            $options[CURLOPT_RESOLVE] = [$host . ':' . $port . ':' . $address];
        }
        $options[CURLOPT_IPRESOLVE] = CURL_IPRESOLVE_V4;
        write_diagnostic_log('DNS 解析重试', [
            '原因'=>$failure, '方式'=>$cached ? '近期成功地址' : '重新解析 IPv4',
        ]);
    } while (true);
}

function check_site_network(bool $backupDns): array
{
    if (!function_exists('curl_init')) {
        throw new RuntimeException('主机未启用 PHP cURL 扩展。');
    }
    $targets = ['QQ 获取访问令牌'=>'https://bots.qq.com/', 'QQ 群消息发送'=>'https://api.sgroup.qq.com/'];
    $shared = bot_id() !== '' && setting('source') === 'shared';
    $targets['模型接口'] = $shared ? (shared_service()['base'] ?? '') : setting('api_base_url');
    $report = [$backupDns ? '本次检测使用备用解析（阿里公共 DNS）' : '本次检测使用系统 DNS'];
    foreach ($targets as $label => $url) {
        if ($url === '') {
            $report[] = "$label 尚未配置或已关闭";
            continue;
        }
        $model = $label === '模型接口';
        $hideHost = $model && $shared;
        $started = microtime(true);
        try {
            // 仅建立连接，不传凭据、不生成回复。诊断始终使用当前解析结果。
            network_request($url, [
                CURLOPT_CONNECT_ONLY=>true, CURLOPT_RETURNTRANSFER=>true,
                CURLOPT_CONNECTTIMEOUT=>4, CURLOPT_TIMEOUT_MS=>4500,
            ], $label, $model && bot_id() !== '', $hideHost, true, $backupDns);
            $ms = (int)round((microtime(true) - $started) * 1000);
            $name = $hideHost ? '站长公共模型' : $label . '（' . parse_url($url, PHP_URL_HOST) . '）';
            $report[] = "$name 连接成功，耗时 $ms 毫秒";
        } catch (Throwable $e) {
            $report[] = $e instanceof NetworkFailure ? $e->getMessage() : $label . ' ' . safe_diagnostic_error($e);
        }
    }
    write_diagnostic_log('网站网络检测', ['结果'=>implode(' / ', $report)]);
    return $report;
}
