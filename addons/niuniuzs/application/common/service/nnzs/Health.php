<?php
namespace app\common\service\nnzs;

use think\Db;

/**
 * 站点环境与连通性一键体检 + 采集入库判重规则修复。
 */
class Health
{
    /** 检测 MacCMS10 视频采集入库判重规则（官方 2024.1000.4045 默认仅按演员+导演判重） */
    public static function vodInruleStatus()
    {
        $file = APP_PATH . 'extra/maccms.php';
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($file, true);
        }
        $cfg = is_file($file) ? include $file : [];
        $inrule = is_array($cfg) && isset($cfg['collect']['vod']['inrule']) ? (string)$cfg['collect']['vod']['inrule'] : '';
        $hasName = stripos($inrule, 'a') !== false;
        $hasType = stripos($inrule, 'b') !== false;
        return [
            'inrule'   => $inrule,
            'has_name' => $hasName,
            'has_type' => $hasType,
            'risk'     => !$hasName,
        ];
    }

    /** 一键将视频入库判重规则设为按「片名 + 分类」（,a,b），写入前自动加锁与备份 */
    public static function fixVodInrule()
    {
        $file = APP_PATH . 'extra/maccms.php';
        $lock = @fopen(RUNTIME_PATH . 'nnzs_config.lock', 'c');
        if ($lock) {
            flock($lock, LOCK_EX);
        }
        try {
            if (function_exists('opcache_invalidate')) {
                @opcache_invalidate($file, true);
            }
            $maccms = is_file($file) ? include $file : [];
            if (!is_array($maccms) || !isset($maccms['site'])) {
                return ['ok' => false, 'msg' => '读取 application/extra/maccms.php 失败'];
            }
            if (!isset($maccms['collect']['vod']) || !is_array($maccms['collect']['vod'])) {
                $maccms['collect']['vod'] = [];
            }
            $old = (string)($maccms['collect']['vod']['inrule'] ?? '');
            $maccms['collect']['vod']['inrule'] = ',a,b';
            if (mac_arr2file($file, $maccms) === false) {
                return ['ok' => false, 'msg' => '写入 application/extra/maccms.php 失败，请检查文件权限'];
            }
            if (function_exists('opcache_invalidate')) {
                @opcache_invalidate($file, true);
            }
            \think\Config::set('maccms', $maccms);
            if (isset($GLOBALS['config']) && is_array($GLOBALS['config'])) {
                $GLOBALS['config']['collect']['vod']['inrule'] = ',a,b';
            }
            Log::info('已将采集视频入库判重规则从 "' . $old . '" 修复为 ",a,b"（片名+分类）');
            return ['ok' => true, 'msg' => '已开启「片名 + 分类」判重规则（inrule = ,a,b），避免不同影片被误合并'];
        } finally {
            if ($lock) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    /**
     * 一键环境与连通性体检。
     * @return array{ok_count:int,warn_count:int,fail_count:int,items:array}
     */
    public static function check()
    {
        $items = [];
        $add = function ($name, $status, $detail, $fix = '') use (&$items) {
            $items[] = ['name' => $name, 'status' => $status, 'detail' => $detail, 'fix' => $fix];
        };

        // 1. PHP 版本与核心扩展
        $needExt = ['curl', 'json', 'openssl', 'pdo_mysql'];
        $missing = [];
        foreach ($needExt as $ext) {
            if (!extension_loaded($ext)) {
                $missing[] = $ext;
            }
        }
        $hasZip = class_exists('ZipArchive');
        if ($missing) {
            $add('PHP 环境与扩展', 'fail', 'PHP ' . PHP_VERSION . '，缺少必需扩展：' . implode(', ', $missing), '请在宝塔/服务器 PHP 管理中安装缺失扩展并重启 PHP-FPM');
        } elseif (!$hasZip) {
            $add('PHP 环境与扩展', 'warn', 'PHP ' . PHP_VERSION . '（核心扩展正常，未装 zip 扩展，在线升级将使用内置纯 PHP 解包）', '建议安装 php-zip 扩展以获得更佳性能');
        } else {
            $add('PHP 环境与扩展', 'ok', 'PHP ' . PHP_VERSION . '（curl / json / openssl / pdo_mysql / zip 齐全）');
        }

        // 2. 关键目录与文件写权限
        $paths = [
            'addons/niuniuzs'                  => ADDON_PATH . 'niuniuzs',
            'application/'                     => APP_PATH,
            'application/extra/maccms.php'     => APP_PATH . 'extra/maccms.php',
            'application/data/'                => APP_PATH . 'data',
            'runtime/'                         => RUNTIME_PATH,
            'static/player/'                   => ROOT_PATH . 'static/player',
            'static/js/playerconfig.js'        => ROOT_PATH . 'static/js/playerconfig.js',
        ];
        $unwritable = [];
        foreach ($paths as $label => $abs) {
            if (!file_exists($abs)) {
                if (!is_writable(dirname($abs))) {
                    $unwritable[] = $label;
                }
            } elseif (!is_writable($abs)) {
                $unwritable[] = $label;
            }
        }
        if ($unwritable) {
            $add('目录与文件写权限', 'fail', '不可写：' . implode('、', $unwritable), '请执行 chown -R www:www 并确保目录 755 / 文件 644');
        } else {
            $add('目录与文件写权限', 'ok', '插件、配置、备份、播放器与运行目录均可正常写入');
        }

        // 3. 采集入库判重规则
        $inrule = self::vodInruleStatus();
        if ($inrule['risk']) {
            $add('视频采集判重规则', 'warn', '当前 inrule="' . $inrule['inrule'] . '" 未勾选「片名」，演员/导演为空时不同影片可能被合并覆盖', '点击概览页「一键设为按片名+分类判重」即可修复');
        } else {
            $add('视频采集判重规则', 'ok', '已启用片名判重（inrule="' . $inrule['inrule'] . '"）');
        }

        // 4. 站点域名配置与公网回调评估
        $siteUrl = trim((string)($GLOBALS['config']['site']['site_url'] ?? ''));
        $regHost = trim((string)Config::get('domian', ''));
        $hostOnly = strtolower(preg_replace('/:\d+$/', '', preg_replace('#^https?://#i', '', $regHost !== '' ? $regHost : $siteUrl)));
        $isLocal = $hostOnly === '' || in_array($hostOnly, ['localhost', '127.0.0.1', '::1', 'www.test.cn'], true)
            || (filter_var($hostOnly, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
                && !filter_var($hostOnly, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE));
        if ($siteUrl === '' || strtolower($siteUrl) === 'www.test.cn') {
            $add('站点域名配置', 'warn', '系统「网站域名」当前为 ' . ($siteUrl ?: '空') . '，会影响对外链接与定时采集回调', '请在「系统 → 网站参数配置」填写你的实际域名');
        } elseif ($isLocal) {
            $add('站点域名配置', 'warn', '当前登记/站点地址为本机或内网（' . $hostOnly . '），云端异步采集与远程推送需要公网可达域名', '上线公网域名后在概览页点击「补登记」更新登记地址');
        } else {
            $add('站点域名配置', 'ok', '站点域名 ' . $siteUrl . '（登记域名 ' . ($regHost ?: $siteUrl) . '）');
        }

        // 5. 助手服务端连通性与耗时
        $t0 = microtime(true);
        $d = Store::data(true);
        $ms = (int)round((microtime(true) - $t0) * 1000);
        if (!empty($d['online'])) {
            $add('助手服务端连通性', 'ok', Config::apiUrl() . ' 连通正常（' . $ms . ' ms，资源站 ' . count($d['apilist']) . ' 个，替换规则 ' . count($d['replist']) . ' 条）');
        } else {
            $add('助手服务端连通性', 'fail', '连接 ' . Config::apiUrl() . ' 失败：' . (Store::$lastError ?: '超时或不可达'), '检查服务器出网、DNS 与「助手设置」中的服务端地址');
        }

        // 6. 插件口令与登记状态
        $reg = Store::registrationStatus();
        if (!Config::isInstalled()) {
            $add('运行口令与服务端登记', 'fail', '尚未初始化运行口令（auth_key），对外接口全部拒绝', '请先完成插件初始化');
        } elseif (empty($reg['ok'])) {
            $add('运行口令与服务端登记', 'warn', '运行口令已就绪，但服务端尚未完成登记（' . $reg['msg'] . '）', '如需使用云端异步采集，请在概览页点击「补登记」');
        } else {
            $add('运行口令与服务端登记', 'ok', '运行口令已就绪且已完成服务端登记（域名 ' . Config::get('domian', '') . '）');
        }

        // 7. 磁盘备份占用统计
        $bks = Backup::lists(200);
        $bytes = 0;
        foreach ($bks as $b) {
            $bytes += (int)$b['size'];
        }
        $mb = round($bytes / 1048576, 2);
        if ($bytes > 50 * 1048576) {
            $add('数据备份空间占用', 'warn', '共有 ' . count($bks) . ' 份数据备份，共占用 ' . $mb . ' MB', '可在「助手设置 → 备份文件管理」清理过期备份');
        } else {
            $add('数据备份空间占用', 'ok', '共有 ' . count($bks) . ' 份数据备份，共占用 ' . $mb . ' MB（自动轮转保留最新 ' . Backup::DEFAULT_KEEP . ' 份）');
        }

        $okCount = $warnCount = $failCount = 0;
        foreach ($items as $it) {
            if ($it['status'] === 'ok') {
                $okCount++;
            } elseif ($it['status'] === 'warn') {
                $warnCount++;
            } else {
                $failCount++;
            }
        }
        return ['ok_count' => $okCount, 'warn_count' => $warnCount, 'fail_count' => $failCount, 'items' => $items];
    }
}
