<?php
/**
 * 牛牛助手插件版：兼容函数。
 * 整合版依赖的几个辅助函数在官方 MacCMS10 里不存在，这里按需补齐（已存在则不重复定义）。
 */

// 以下 4 个函数与整合版 application/common.php 中的实现逐字一致
if (!function_exists('mac_is_http_url')) {
    function mac_is_http_url($url)
    {
        $parts = @parse_url((string)$url);
        if (empty($parts['scheme']) || empty($parts['host'])) {
            return false;
        }
        return in_array(strtolower($parts['scheme']), array('http', 'https'), true);
    }
}

if (!function_exists('mac_ip_is_public')) {
    function mac_ip_is_public($ip)
    {
        $ip = trim((string)$ip);
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }
        // CGNAT 100.64.0.0/10（FILTER_FLAG_NO_PRIV_RANGE 不覆盖）
        if (preg_match('/^100\.(6[4-9]|[7-9][0-9]|1[0-2][0-9])\./', $ip)) {
            return false;
        }
        return true;
    }
}

if (!function_exists('mac_ip_in_list')) {
    function mac_ip_in_list($ip, $list)
    {
        $ip = trim((string)$ip);
        $list = trim((string)$list);
        if ($ip === '' || $list === '') {
            return false;
        }
        foreach (explode(',', $list) as $item) {
            $item = trim($item);
            if ($item === '') {
                continue;
            }
            if (strpos($item, '/') === false) {
                if ($item === $ip) {
                    return true;
                }
                continue;
            }
            list($net, $bits) = array_pad(explode('/', $item, 2), 2, '');
            $bits = intval($bits);
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) || !filter_var($net, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                continue;
            }
            if ($bits <= 0) {
                $mask = 0;
            } elseif ($bits >= 32) {
                $mask = 0xFFFFFFFF;
            } else {
                $mask = (~((1 << (32 - $bits)) - 1)) & 0xFFFFFFFF;
            }
            if ((ip2long($ip) & $mask) === (ip2long($net) & $mask)) {
                return true;
            }
        }
        return false;
    }
}

if (!function_exists('mac_safe_url')) {
    function mac_safe_url($url, $allow_private = false)
    {
        if (!mac_is_http_url($url)) {
            return false;
        }
        $parts = @parse_url((string)$url);
        $host = isset($parts['host']) ? trim($parts['host'], '[]') : '';
        if ($host === '') {
            return false;
        }
        $ips = array();
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $ips[] = $host;
        } else {
            // gethostbyname 只返回单条 A 记录，攻击者可用"多条 A 记录（先公网后内网）"
            // 或 DNS rebinding 绕过校验；改为取全部 A/AAAA 记录并逐条校验，任一为内网即拒绝。
            if (function_exists('dns_get_record')) {
                foreach (array(DNS_A, DNS_AAAA) as $rtype) {
                    $records = @dns_get_record($host, $rtype);
                    if (is_array($records)) {
                        foreach ($records as $rec) {
                            if (!empty($rec['ip'])) {
                                $ips[] = $rec['ip'];
                            } elseif (!empty($rec['ipv6'])) {
                                $ips[] = $rec['ipv6'];
                            }
                        }
                    }
                }
            }
            if (empty($ips)) {
                $resolved = @gethostbyname($host);
                if (!empty($resolved) && $resolved !== $host) {
                    $ips[] = $resolved;
                }
            }
            if (empty($ips)) {
                return false;   // 无法解析
            }
        }
        foreach ($ips as $ip) {
            if (!mac_ip_is_public($ip) && !$allow_private) {
                return false;
            }
        }
        return true;
    }
}

// 3023 没有此函数，沿用新版 CMS 对分类名和别名的处理。
if (!function_exists('mac_filter_xss')) {
    function mac_filter_xss($str)
    {
        return trim(htmlspecialchars(strip_tags($str), ENT_QUOTES, 'UTF-8'));
    }
}

if (!function_exists('nnzs_csrf_token')) {
    /** 后台表单令牌：优先用 MacCMS 自带的会话级令牌（与核心 CsrfGuard 一致），旧版本无此能力时用插件自己的 */
    function nnzs_csrf_token()
    {
        if (function_exists('mac_admin_csrf_token')) {
            return (string)mac_admin_csrf_token();
        }
        if (function_exists('mac_csrf_token')) {
            return (string)mac_csrf_token();
        }
        $t = \think\Session::get('nnzs_csrf');
        if (!is_string($t) || $t === '') {
            $t = bin2hex(random_bytes(16));
            \think\Session::set('nnzs_csrf', $t);
        }
        return $t;
    }
}

if (!function_exists('nnzs_csrf_check')) {
    function nnzs_csrf_check($token)
    {
        if (!is_string($token) || $token === '') {
            return false;
        }
        foreach (['admin_csrf', 'nnzs_csrf', '__csrf__', 'mac_csrf'] as $k) {
            $v = \think\Session::get($k);
            if (is_string($v) && $v !== '' && hash_equals($v, $token)) {
                return true;
            }
        }
        return hash_equals(nnzs_csrf_token(), $token);
    }
}

if (!function_exists('nnzs_url')) {
    /** 兼容伪静态与 ?s= 模式的 URL 拼参，避免出现双问号 */
    function nnzs_url($route, array $params = [])
    {
        $base = (string)url($route);
        if (empty($params)) {
            return $base;
        }
        $qs = http_build_query($params);
        if ($qs === '') {
            return $base;
        }
        return $base . (strpos($base, '?') === false ? '?' : '&') . $qs;
    }
}
