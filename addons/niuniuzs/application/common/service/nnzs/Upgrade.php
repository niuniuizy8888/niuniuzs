<?php
namespace app\common\service\nnzs;

/**
 * 牛牛助手独立插件版（addons/niuniuzs）在线更新服务。
 *
 * 契约：
 *   - 版本查询：/?macapi -> code.macv10（若提供 code.macv10_plugin 则优先）
 *   - 升级包地址：优先 {base}/update/macplugin/{version}.zip，回退 {base}/update/{version}.zip
 *   - 完整性校验：优先响应头 X-Store-SHA256，否则拉取同源 {zipUrl}.sha256（64 位十六进制 SHA256）
 *   - 包内清单：根目录必须含 nnzs_manifest.json：
 *       {"name":"niuniuzs","layout":"addon","version":"2.0.1","files":{"addons/niuniuzs/...":"<sha256>"},"obsolete":[]}
 *   - 安全应用：白名单路径（仅限 addons/niuniuzs/，禁止符号链接与 addons/niuniuzs/data/）、保留 info.ini state/url、
 *              启用状态下自动同步 addons/niuniuzs/application/* 到站点 application/*、全量备份、失败自动回滚、刷新 OPcache 与模板缓存。
 */
class Upgrade
{
    const ADDON_PREFIX = 'addons/niuniuzs/';
    const MAX_FILES = 2000;
    const MAX_BYTES = 20971520; // 20MB
    const VERSION_RE = '/^[0-9]+(\.[0-9]+){0,3}(-[A-Za-z0-9.]+)?$/';

    /** 当前磁盘上实际安装的插件版本（以 info.ini 为准，回退 Config::VERSION） */
    public static function localVersion()
    {
        $ini = ADDON_PATH . 'niuniuzs' . DIRECTORY_SEPARATOR . 'info.ini';
        if (is_file($ini)) {
            $parsed = @parse_ini_file($ini);
            if (is_array($parsed) && !empty($parsed['version']) && preg_match(self::VERSION_RE, trim((string)$parsed['version']))) {
                return trim((string)$parsed['version']);
            }
        }
        $v = (string)Config::get('version', Config::VERSION);
        return preg_match(self::VERSION_RE, $v) ? $v : Config::VERSION;
    }

    /** 检查是否有可升级的新版本（严格比较 remote > local，避免误报降级） */
    public static function check(?array $data = null)
    {
        $data = $data ?: Store::data();
        $code = isset($data['code']) && is_array($data['code']) ? $data['code'] : [];
        $remote = '';
        if (isset($code['macv10_plugin']) && is_scalar($code['macv10_plugin']) && trim((string)$code['macv10_plugin']) !== '') {
            $remote = trim((string)$code['macv10_plugin']);
        } elseif (isset($data['macv10']) && is_scalar($data['macv10'])) {
            $remote = trim((string)$data['macv10']);
        } elseif (isset($code['macv10']) && is_scalar($code['macv10'])) {
            $remote = trim((string)$code['macv10']);
        }
        $local = self::localVersion();
        $valid = $remote !== '' && (bool)preg_match(self::VERSION_RE, $remote);
        $available = $valid && version_compare($remote, $local, '>');
        $newlog = '';
        if (isset($code['newlog']) && is_scalar($code['newlog']) && trim((string)$code['newlog']) !== '') {
            $newlog = (string)$code['newlog'];
        } elseif (isset($code['updatelog']) && is_scalar($code['updatelog'])) {
            $newlog = (string)$code['updatelog'];
        }
        return [
            'local'       => $local,
            'remote'      => $remote,
            'valid'       => $valid,
            'available'   => $available,
            'downloaded'  => $valid && (bool)self::downloaded($remote),
            'updatetime'  => isset($code['updatetime']) && is_scalar($code['updatetime']) ? (string)$code['updatetime'] : '',
            'newlog'      => $newlog,
        ];
    }

    public static function dir()
    {
        return APP_PATH . 'data' . DIRECTORY_SEPARATOR . 'nnzs' . DIRECTORY_SEPARATOR . 'upgrade' . DIRECTORY_SEPARATOR;
    }

    /** 已下载且通过校验的本地升级包路径 */
    public static function downloaded($version)
    {
        $version = trim((string)$version);
        if (!preg_match(self::VERSION_RE, $version)) {
            return false;
        }
        $f = self::dir() . $version . '.zip';
        return is_file($f) && is_file($f . '.sha256') ? $f : false;
    }

    /** 生产环境要求 HTTPS 下载升级包；本地/内网调试地址允许 HTTP */
    private static function isAllowedBaseUrl($base)
    {
        $u = parse_url((string)$base);
        if (!is_array($u) || empty($u['scheme']) || empty($u['host'])) {
            return false;
        }
        $scheme = strtolower($u['scheme']);
        if ($scheme === 'https') {
            return true;
        }
        if ($scheme !== 'http') {
            return false;
        }
        $host = strtolower(trim($u['host'], '[]'));
        if (in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
            return true;
        }
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return !filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
        }
        return false;
    }

    /** @return array ['code'=>1|0, 'msg'=>string, 'file'=>string, 'sha256'=>string] */
    public static function download($version)
    {
        $version = trim((string)$version);
        if (!preg_match(self::VERSION_RE, $version)) {
            return ['code' => 0, 'msg' => '商店返回的版本号不合法'];
        }
        $base = Config::apiUrl();
        if ($base === '') {
            return ['code' => 0, 'msg' => '未配置助手服务端地址'];
        }
        if (!self::isAllowedBaseUrl($base)) {
            return ['code' => 0, 'msg' => '正式环境在线升级要求服务端地址使用 HTTPS'];
        }
        $candidates = [
            $base . '/update/macplugin/' . rawurlencode($version) . '.zip',
            $base . '/update/' . rawurlencode($version) . '.zip',
        ];
        $pickedUrl = '';
        $resp = null;
        $lastErr = '商店没有该版本的独立插件升级包';
        foreach ($candidates as $url) {
            $r = Http::send($url, null, 120000);
            if (!$r['ok']) {
                $lastErr = '下载失败：' . $r['error'];
                continue;
            }
            if ($r['status'] === 200) {
                $pickedUrl = $url;
                $resp = $r;
                break;
            }
            if ($r['status'] === 429) {
                return ['code' => 0, 'msg' => 'HTTP 429 请求过于频繁，请稍后再试'];
            }
            if ($r['status'] !== 404) {
                $j = json_decode($r['body'], true);
                $msg = is_array($j) && isset($j['msg']) && is_scalar($j['msg']) ? (string)$j['msg'] : '';
                $lastErr = 'HTTP ' . $r['status'] . ' ' . mb_substr(strip_tags($msg), 0, 100);
            }
        }
        if ($resp === null) {
            return ['code' => 0, 'msg' => $lastErr];
        }
        if (strlen($resp['body']) > self::MAX_BYTES) {
            return ['code' => 0, 'msg' => '升级包体积超过 20MB 限制，已拒绝'];
        }
        if (substr($resp['body'], 0, 4) !== "PK\x03\x04") {
            return ['code' => 0, 'msg' => '下载内容不是有效的 ZIP 升级包'];
        }

        // SHA256 校验值来源：优先 X-Store-SHA256 响应头，其次同源 .sha256 文件
        $want = strtolower(trim((string)($resp['headers']['x-store-sha256'] ?? '')));
        if (!preg_match('/^[0-9a-f]{64}$/', $want)) {
            $sr = Http::send($pickedUrl . '.sha256', null, 30000);
            if ($sr['ok'] && $sr['status'] === 200 && preg_match('/^\s*([0-9a-f]{64})(?:\s+\S+)?\s*$/i', trim($sr['body']), $m)) {
                $want = strtolower($m[1]);
            }
        }
        if (!preg_match('/^[0-9a-f]{64}$/', $want)) {
            return ['code' => 0, 'msg' => '服务端未提供有效的 SHA256 校验值（X-Store-SHA256 或 .sha256），拒绝保存'];
        }
        $got = hash('sha256', $resp['body']);
        if (!hash_equals($want, $got)) {
            Log::error('升级包 SHA256 不一致：' . $version . ' 期望 ' . $want . ' 实际 ' . $got);
            return ['code' => 0, 'msg' => '升级包 SHA256 校验失败，已丢弃'];
        }

        $dir = self::dir();
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
            return ['code' => 0, 'msg' => '无法创建升级目录 ' . $dir];
        }
        $file = $dir . $version . '.zip';
        $tmp = $file . '.tmp';
        if (@file_put_contents($tmp, $resp['body'], LOCK_EX) === false) {
            @unlink($tmp);
            return ['code' => 0, 'msg' => '写入临时升级包失败'];
        }
        $chk = self::inspect($tmp);
        if ($chk['code'] !== 1) {
            @unlink($tmp);
            return $chk;
        }
        if ($chk['manifest']['version'] !== $version) {
            @unlink($tmp);
            return ['code' => 0, 'msg' => '升级包清单版本 ' . $chk['manifest']['version'] . ' 与请求版本 ' . $version . ' 不一致'];
        }
        if (!@rename($tmp, $file) || @file_put_contents($file . '.sha256', $got, LOCK_EX) === false) {
            @unlink($tmp);
            return ['code' => 0, 'msg' => '保存升级包失败 ' . $file];
        }
        Log::info('已下载并校验独立插件升级包 ' . $version . ' sha256=' . $got);
        return [
            'code'   => 1,
            'msg'    => '升级包 v' . $version . ' 已下载并通过 SHA256 与清单校验，可立即应用升级',
            'file'   => $file,
            'sha256' => $got,
        ];
    }

    /** 仅允许落在 addons/niuniuzs/ 下（禁止用户数据目录、穿越、符号链接与主题可执行脚本） */
    public static function isAllowedPath($path)
    {
        $path = (string)$path;
        if ($path === '' || strlen($path) > 255 || strpos($path, "\0") !== false || strpos($path, '\\') !== false
            || $path[0] === '/' || preg_match('#^[A-Za-z]:#', $path) || preg_match('#(^|/)\.\.?(/|$)#', $path)
            || !preg_match('#^[A-Za-z0-9_./\-]+$#', $path) || substr($path, -1) === '/') {
            return false;
        }
        if (strpos($path, self::ADDON_PREFIX) !== 0) {
            return false;
        }
        $sub = substr($path, strlen(self::ADDON_PREFIX));
        if ($sub === '' || strpos($sub, 'data/') === 0) {
            return false;
        }
        if (strpos($sub, 'application/data/nnzs/theme/') === 0
            && preg_match('/\.(php\d?|phtml|phar|htaccess)$/i', $sub)) {
            return false;
        }
        return true;
    }

    /** 读取 ZIP 文件全部常规条目（优先 ZipArchive，缺扩展时使用内置标准 ZIP 解包） */
    private static function readZip($zipFile)
    {
        if (class_exists('ZipArchive')) {
            $zip = new \ZipArchive();
            if ($zip->open($zipFile) !== true) {
                return ['code' => 0, 'msg' => '升级包无法打开'];
            }
            try {
                if ($zip->numFiles > self::MAX_FILES + 1) {
                    return ['code' => 0, 'msg' => '升级包文件数过多'];
                }
                $files = [];
                $total = 0;
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $st = $zip->statIndex($i);
                    $name = (string)$st['name'];
                    if (substr($name, -1) === '/') {
                        continue;
                    }
                    $opsys = 0;
                    $attr = 0;
                    if ($zip->getExternalAttributesIndex($i, $opsys, $attr) && $opsys === \ZipArchive::OPSYS_UNIX
                        && ((($attr >> 16) & 0170000) === 0120000)) {
                        return ['code' => 0, 'msg' => '升级包包含符号链接：' . $name];
                    }
                    if (isset($files[$name])) {
                        return ['code' => 0, 'msg' => '升级包存在重复条目：' . $name];
                    }
                    $total += (int)$st['size'];
                    if ($total > self::MAX_BYTES) {
                        return ['code' => 0, 'msg' => '升级包解压体积超过限制'];
                    }
                    $data = $zip->getFromIndex($i);
                    if ($data === false) {
                        return ['code' => 0, 'msg' => '读取升级包文件失败：' . $name];
                    }
                    $files[$name] = $data;
                }
                return ['code' => 1, 'files' => $files];
            } finally {
                $zip->close();
            }
        }
        return self::readZipPurePhp((string)@file_get_contents($zipFile));
    }

    /** 纯 PHP 标准 ZIP 解析回退（仅支持 stored/deflate，不依赖 ZipArchive 扩展） */
    private static function readZipPurePhp($raw)
    {
        $len = strlen($raw);
        $end = strrpos($raw, "PK\x05\x06");
        if ($end === false || $end + 22 > $len) {
            return ['code' => 0, 'msg' => 'ZIP 目录损坏'];
        }
        $e = unpack('vdisk/vstart/ventries/vcount/Vsize/Voffset/vcomment', substr($raw, $end + 4, 18));
        if ($e['disk'] || $e['start'] || $e['entries'] !== $e['count'] || $e['count'] < 1
            || $e['count'] > self::MAX_FILES + 1 || $e['offset'] + $e['size'] !== $end || $end + 22 + $e['comment'] !== $len) {
            return ['code' => 0, 'msg' => '不支持的 ZIP 格式'];
        }
        $files = [];
        $offset = $e['offset'];
        $total = 0;
        for ($i = 0; $i < $e['count']; $i++) {
            if (substr($raw, $offset, 4) !== "PK\x01\x02" || $offset + 46 > $end) {
                return ['code' => 0, 'msg' => 'ZIP 条目损坏'];
            }
            $h = unpack('vmade/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcomp/Vsize/vname/vextra/vcomment/vdisk/vinternal/Vexternal/Vlocal', substr($raw, $offset + 4, 42));
            $name = substr($raw, $offset + 46, $h['name']);
            $offset += 46 + $h['name'] + $h['extra'] + $h['comment'];
            if ($offset > $end || $h['disk'] || ($h['flags'] & ~2048) || !in_array($h['method'], [0, 8], true)) {
                return ['code' => 0, 'msg' => '不支持的 ZIP 压缩方式或标志'];
            }
            if ((($h['external'] >> 16) & 0170000) === 0120000) {
                return ['code' => 0, 'msg' => '升级包包含符号链接：' . $name];
            }
            if (substr($name, -1) === '/') {
                continue;
            }
            if (isset($files[$name])) {
                return ['code' => 0, 'msg' => '升级包存在重复条目：' . $name];
            }
            $p = $h['local'];
            if ($p + 30 > $e['offset'] || substr($raw, $p, 4) !== "PK\x03\x04") {
                return ['code' => 0, 'msg' => 'ZIP 本地头损坏'];
            }
            $l = unpack('vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcomp/Vsize/vname/vextra', substr($raw, $p + 4, 26));
            $start = $p + 30 + $l['name'] + $l['extra'];
            if ($start + $h['comp'] > $e['offset'] || substr($raw, $p + 30, $l['name']) !== $name) {
                return ['code' => 0, 'msg' => 'ZIP 文件头不一致'];
            }
            $total += $h['size'];
            if ($total > self::MAX_BYTES) {
                return ['code' => 0, 'msg' => '升级包解压体积超过限制'];
            }
            $chunk = substr($raw, $start, $h['comp']);
            $data = $h['method'] === 0 ? $chunk : @gzinflate($chunk);
            if ($data === false || strlen($data) !== $h['size'] || (int)sprintf('%u', crc32($data)) !== (int)$h['crc']) {
                return ['code' => 0, 'msg' => 'ZIP 文件校验失败：' . $name];
            }
            $files[$name] = $data;
        }
        return ['code' => 1, 'files' => $files];
    }

    /** 校验升级包清单与每个文件的 SHA256 */
    public static function inspect($zipFile)
    {
        $read = self::readZip($zipFile);
        if ($read['code'] !== 1) {
            return $read;
        }
        $files = $read['files'];
        if (!isset($files['nnzs_manifest.json'])) {
            return ['code' => 0, 'msg' => '该升级包缺少 nnzs_manifest.json（仅支持独立插件 layout=addon 格式升级包）'];
        }
        $m = json_decode($files['nnzs_manifest.json'], true);
        unset($files['nnzs_manifest.json']);
        if (!is_array($m) || ($m['name'] ?? '') !== 'niuniuzs' || ($m['layout'] ?? '') !== 'addon'
            || !isset($m['version']) || !is_string($m['version']) || !preg_match(self::VERSION_RE, $m['version'])
            || !isset($m['files']) || !is_array($m['files']) || !$m['files']) {
            return ['code' => 0, 'msg' => 'nnzs_manifest.json 无效（需 name=niuniuzs、layout=addon、version、files）'];
        }
        $bad = [];
        foreach ($files as $name => $bytes) {
            if (!self::isAllowedPath($name)) {
                $bad[] = $name;
            } elseif (!isset($m['files'][$name])) {
                $bad[] = $name . '（清单未列出）';
            }
        }
        foreach ($m['files'] as $name => $sha) {
            if (!self::isAllowedPath($name)) {
                $bad[] = $name . '（非法路径）';
            } elseif (!isset($files[$name])) {
                $bad[] = $name . '（包内缺失）';
            } elseif (!is_string($sha) || !preg_match('/^[0-9a-f]{64}$/i', $sha)
                || !hash_equals(strtolower($sha), hash('sha256', $files[$name]))) {
                $bad[] = $name . '（sha256 不符）';
            }
        }
        $obsolete = [];
        if (isset($m['obsolete']) && is_array($m['obsolete'])) {
            foreach ($m['obsolete'] as $obs) {
                if (!is_string($obs) || !self::isAllowedPath($obs) || isset($files[$obs])) {
                    $bad[] = (string)$obs . '（obsolete 路径无效）';
                } else {
                    $obsolete[] = $obs;
                }
            }
        }
        if ($bad) {
            return ['code' => 0, 'msg' => '升级包校验失败：' . implode('，', array_slice($bad, 0, 8))];
        }
        return ['code' => 1, 'manifest' => $m, 'files' => $files, 'obsolete' => $obsolete];
    }

    /** 合并 info.ini：保留当前站点的启用状态 state 与 url，更新版本号与说明 */
    private static function mergeInfoIni($newContent)
    {
        $curFile = ADDON_PATH . 'niuniuzs' . DIRECTORY_SEPARATOR . 'info.ini';
        if (!is_file($curFile)) {
            return $newContent;
        }
        $cur = @parse_ini_file($curFile);
        if (!is_array($cur)) {
            return $newContent;
        }
        $lines = preg_split('/\r\n|\r|\n/', rtrim((string)$newContent));
        $out = [];
        $hasState = false;
        $hasUrl = false;
        foreach ($lines as $line) {
            if (preg_match('/^\s*state\s*=/i', $line) && isset($cur['state'])) {
                $out[] = 'state = ' . (int)$cur['state'];
                $hasState = true;
            } elseif (preg_match('/^\s*url\s*=/i', $line) && !empty($cur['url'])) {
                $out[] = 'url = ' . trim((string)$cur['url']);
                $hasUrl = true;
            } else {
                $out[] = $line;
            }
        }
        if (!$hasState && isset($cur['state'])) {
            $out[] = 'state = ' . (int)$cur['state'];
        }
        if (!$hasUrl && !empty($cur['url'])) {
            $out[] = 'url = ' . trim((string)$cur['url']);
        }
        return implode("\n", $out) . "\n";
    }

    /** 检查目标文件或最近存在的父目录是否可写，且路径链无符号链接 */
    private static function checkWritable($root, $relPath)
    {
        $parts = explode('/', $relPath);
        $cur = rtrim($root, '/');
        foreach ($parts as $p) {
            $cur .= '/' . $p;
            if (is_link($cur)) {
                return '路径包含符号链接：' . $relPath;
            }
        }
        $dest = rtrim($root, '/') . '/' . $relPath;
        if (is_file($dest)) {
            if (!is_writable($dest) || !is_writable(dirname($dest))) {
                return '文件或目录不可写：' . $relPath;
            }
            return '';
        }
        $parent = dirname($dest);
        while (!is_dir($parent) && strlen($parent) > strlen(rtrim($root, '/'))) {
            $parent = dirname($parent);
        }
        if (!is_dir($parent) || !is_writable($parent)) {
            return '目标目录不可写：' . $relPath;
        }
        return '';
    }

    /** 应用已下载并校验的升级包：备份 → 写入 addons/niuniuzs 并同步 application/ → 失败回滚 → 清缓存 */
    public static function apply($version)
    {
        $version = trim((string)$version);
        $file = self::downloaded($version);
        if ($file === false) {
            return ['code' => 0, 'msg' => '请先下载并校验该版本升级包'];
        }
        $want = strtolower(trim((string)@file_get_contents($file . '.sha256')));
        if (!preg_match('/^[0-9a-f]{64}$/', $want) || !hash_equals($want, (string)hash_file('sha256', $file))) {
            return ['code' => 0, 'msg' => '升级包与下载时的 SHA256 不一致，请重新下载'];
        }

        $lock = @fopen(RUNTIME_PATH . 'nnzs_upgrade.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX)) {
            if ($lock) {
                fclose($lock);
            }
            return ['code' => 0, 'msg' => '无法锁定升级目录，请稍后重试'];
        }
        try {
            $chk = self::inspect($file);
            if ($chk['code'] !== 1) {
                return $chk;
            }
            $m = $chk['manifest'];
            if ($m['version'] !== $version) {
                return ['code' => 0, 'msg' => '清单版本 ' . $m['version'] . ' 与目标版本 ' . $version . ' 不一致'];
            }

            $addonInfo = function_exists('get_addon_info') ? get_addon_info('niuniuzs') : [];
            $isEnabled = !empty($addonInfo['state']) || is_file(APP_PATH . 'admin/controller/Nnzs.php');

            // 构造目标写入映射：addons/niuniuzs/* +（启用时）同步 addons/niuniuzs/application/* -> application/*
            $writes = [];
            foreach ($chk['files'] as $rel => $bytes) {
                if ($rel === 'addons/niuniuzs/info.ini') {
                    $writes[$rel] = self::mergeInfoIni($bytes);
                } else {
                    $writes[$rel] = $bytes;
                }
                if ($isEnabled && strpos($rel, 'addons/niuniuzs/application/') === 0) {
                    $appRel = substr($rel, strlen('addons/niuniuzs/'));
                    $writes[$appRel] = $bytes;
                }
            }

            $deletes = [];
            foreach ($chk['obsolete'] as $obs) {
                $deletes[] = $obs;
                if ($isEnabled && strpos($obs, 'addons/niuniuzs/application/') === 0) {
                    $deletes[] = substr($obs, strlen('addons/niuniuzs/'));
                }
            }

            $root = rtrim(ROOT_PATH, '/\\') . '/';
            foreach (array_keys($writes) as $rel) {
                $err = self::checkWritable($root, $rel);
                if ($err !== '') {
                    return ['code' => 0, 'msg' => $err];
                }
            }
            foreach ($deletes as $rel) {
                if (is_file($root . $rel)) {
                    $err = self::checkWritable($root, $rel);
                    if ($err !== '') {
                        return ['code' => 0, 'msg' => $err];
                    }
                }
            }

            // 入口控制器、插件类与 info.ini 最后写入，确保依赖服务与模板先到位
            $entryOrder = function ($path) {
                if ($path === 'addons/niuniuzs/info.ini' || $path === 'addons/niuniuzs/Niuniuzs.php') {
                    return 2;
                }
                if (preg_match('#/(?:admin|api)/controller/(?:Nnzs|Auto)\.php$#', $path)) {
                    return 1;
                }
                return 0;
            };
            uksort($writes, function ($a, $b) use ($entryOrder) {
                $oa = $entryOrder($a);
                $ob = $entryOrder($b);
                return $oa === $ob ? strcmp($a, $b) : ($oa - $ob);
            });

            $from = self::localVersion();
            $baseDir = APP_PATH . 'data/backup/nnzs/upgrade-' . date('Ymd-His') . '-'
                . preg_replace('/[^0-9A-Za-z.\-]/', '', $from) . '-' . $m['version'];
            $bdir = $baseDir . '/';
            for ($try = 2; is_dir($bdir) && $try <= 20; $try++) {
                $bdir = $baseDir . '-' . $try . '/';
            }
            if (!@mkdir($bdir, 0755, true)) {
                return ['code' => 0, 'msg' => '无法创建升级备份目录'];
            }

            $done = [];      // rel => 'replaced'|'created'|'deleted'
            $newDirs = [];
            try {
                foreach ($writes as $rel => $bytes) {
                    $dest = $root . $rel;
                    if (is_file($dest)) {
                        $bk = $bdir . 'files/' . $rel;
                        if (!is_dir(dirname($bk)) && !@mkdir(dirname($bk), 0755, true)) {
                            throw new \RuntimeException('备份目录创建失败：' . $rel);
                        }
                        if (!@copy($dest, $bk)) {
                            throw new \RuntimeException('备份原文件失败：' . $rel);
                        }
                        $done[$rel] = 'replaced';
                    } else {
                        $done[$rel] = 'created';
                    }
                    $parent = dirname($dest);
                    if (!is_dir($parent)) {
                        $missing = [];
                        $walk = $parent;
                        while (!is_dir($walk) && strlen($walk) > strlen($root)) {
                            $missing[] = $walk;
                            $walk = dirname($walk);
                        }
                        foreach (array_reverse($missing) as $mk) {
                            if (!@mkdir($mk, 0755)) {
                                throw new \RuntimeException('无法创建目录：' . str_replace($root, '', $mk));
                            }
                            $newDirs[] = $mk;
                        }
                    }
                    $tmp = $dest . '.nnzs-tmp';
                    if (@file_put_contents($tmp, $bytes, LOCK_EX) !== strlen($bytes) || !@rename($tmp, $dest)) {
                        @unlink($tmp);
                        throw new \RuntimeException('写入失败：' . $rel);
                    }
                    if (!hash_equals(hash('sha256', $bytes), (string)hash_file('sha256', $dest))) {
                        throw new \RuntimeException('写入复核失败：' . $rel);
                    }
                    if (function_exists('opcache_invalidate') && substr($dest, -4) === '.php') {
                        @opcache_invalidate($dest, true);
                    }
                }
                foreach ($deletes as $rel) {
                    $dest = $root . $rel;
                    if (!is_file($dest)) {
                        continue;
                    }
                    $bk = $bdir . 'files/' . $rel;
                    if (!is_dir(dirname($bk)) && !@mkdir(dirname($bk), 0755, true) || !@copy($dest, $bk)) {
                        throw new \RuntimeException('备份旧文件失败：' . $rel);
                    }
                    if (!@unlink($dest)) {
                        throw new \RuntimeException('清理旧文件失败：' . $rel);
                    }
                    $done[$rel] = 'deleted';
                    if (function_exists('opcache_invalidate') && substr($dest, -4) === '.php') {
                        @opcache_invalidate($dest, true);
                    }
                }
            } catch (\Throwable $e) {
                foreach (array_reverse($done, true) as $rel => $how) {
                    $dest = $root . $rel;
                    if ($how === 'replaced' || $how === 'deleted') {
                        @copy($bdir . 'files/' . $rel, $dest);
                    } else {
                        @unlink($dest);
                    }
                    if (function_exists('opcache_invalidate') && substr($dest, -4) === '.php') {
                        @opcache_invalidate($dest, true);
                    }
                }
                foreach (array_reverse($newDirs) as $mk) {
                    if (is_dir($mk)) {
                        @rmdir($mk);
                    }
                }
                Log::error('在线升级 ' . $m['version'] . ' 失败已回滚：' . $e->getMessage());
                return ['code' => 0, 'msg' => '升级失败，已自动回滚：' . $e->getMessage()];
            }

            @file_put_contents($bdir . 'upgrade.json', json_encode([
                'from'   => $from,
                'to'     => $m['version'],
                'time'   => date('c'),
                'synced' => $isEnabled,
                'count'  => count($done),
                'files'  => $done,
            ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            Config::set(['version' => $m['version']]);
            self::postApplyRefresh();
            Log::info('独立插件在线升级成功 ' . $from . ' -> ' . $m['version'] . '（' . count($done) . ' 个文件），备份 ' . $bdir);
            return [
                'code'   => 1,
                'msg'    => '已成功升级到 v' . $m['version'] . '（更新 ' . count($done) . ' 个文件，保留全部配置与运行状态，备份保存在 '
                    . str_replace($root, '', $bdir) . '）',
                'backup' => $bdir,
                'files'  => $done,
            ];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** 一键在线升级：自动下载校验（复用有效本地包）并应用 */
    public static function oneClick($version)
    {
        $version = trim((string)$version);
        $existing = self::downloaded($version);
        $needDownload = true;
        if ($existing !== false) {
            $want = strtolower(trim((string)@file_get_contents($existing . '.sha256')));
            if (preg_match('/^[0-9a-f]{64}$/', $want) && hash_equals($want, (string)hash_file('sha256', $existing))) {
                $needDownload = false;
            }
        }
        if ($needDownload) {
            $dl = self::download($version);
            if ($dl['code'] !== 1) {
                return $dl;
            }
        }
        return self::apply($version);
    }

    /** 列出最近的在线升级记录（标记备份是否完整可一键回滚） */
    public static function history($limit = 10)
    {
        $files = glob(APP_PATH . 'data/backup/nnzs/upgrade-*/upgrade.json') ?: [];
        rsort($files);
        $out = [];
        foreach (array_slice($files, 0, max(1, (int)$limit)) as $f) {
            $j = json_decode((string)@file_get_contents($f), true);
            if (is_array($j)) {
                $dir = basename(dirname($f));
                $out[] = [
                    'from'         => (string)($j['from'] ?? ''),
                    'to'           => (string)($j['to'] ?? ''),
                    'time'         => (string)($j['time'] ?? ''),
                    'count'        => (int)($j['count'] ?? (is_array($j['files'] ?? null) ? count($j['files']) : 0)),
                    'dir'          => $dir,
                    'can_rollback' => is_dir(dirname($f) . DIRECTORY_SEPARATOR . 'files') && !empty($j['files']) && is_array($j['files']),
                ];
            }
        }
        return $out;
    }

    /** 一键回滚到某次在线升级前的备份快照 */
    public static function rollback($backupDirName)
    {
        $dirName = basename((string)$backupDirName);
        if (!preg_match('/^upgrade-[0-9]{8}-[0-9]{6}-[0-9A-Za-z.\-]+-[0-9A-Za-z.\-]+$/', $dirName)) {
            return ['code' => 0, 'msg' => '无效的升级备份目录名'];
        }
        $bdir = APP_PATH . 'data/backup/nnzs/' . $dirName . '/';
        $metaFile = $bdir . 'upgrade.json';
        if (!is_file($metaFile) || !is_readable($metaFile)) {
            return ['code' => 0, 'msg' => '升级备份记录不存在'];
        }
        $meta = json_decode((string)file_get_contents($metaFile), true);
        if (!is_array($meta) || empty($meta['files']) || !is_array($meta['files']) || empty($meta['from'])) {
            return ['code' => 0, 'msg' => '升级备份元数据无效'];
        }

        $lock = @fopen(RUNTIME_PATH . 'nnzs_upgrade.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX)) {
            if ($lock) {
                fclose($lock);
            }
            return ['code' => 0, 'msg' => '无法锁定升级目录，请稍后重试'];
        }
        try {
            $root = rtrim(ROOT_PATH, '/\\') . '/';
            // 仅允许恢复 addons/niuniuzs/ 或同步到 application/ 下的插件文件
            $allowedTarget = function ($rel) {
                if (self::isAllowedPath($rel)) {
                    return true;
                }
                if (strpos($rel, 'application/') === 0 && self::isAllowedPath('addons/niuniuzs/' . $rel)) {
                    return true;
                }
                return false;
            };
            foreach ($meta['files'] as $rel => $how) {
                if (!is_string($rel) || !$allowedTarget($rel)) {
                    return ['code' => 0, 'msg' => '备份记录包含非法路径：' . (string)$rel];
                }
                if (($how === 'replaced' || $how === 'deleted') && !is_file($bdir . 'files/' . $rel)) {
                    return ['code' => 0, 'msg' => '备份文件缺失，无法完整回滚：' . $rel];
                }
                $err = self::checkWritable($root, $rel);
                if ($err !== '') {
                    return ['code' => 0, 'msg' => $err];
                }
            }

            $restored = 0;
            foreach (array_reverse($meta['files'], true) as $rel => $how) {
                $dest = $root . $rel;
                if ($how === 'replaced' || $how === 'deleted') {
                    $src = $bdir . 'files/' . $rel;
                    $bytes = file_get_contents($src);
                    if ($bytes === false) {
                        return ['code' => 0, 'msg' => '读取备份文件失败：' . $rel];
                    }
                    if (!is_dir(dirname($dest))) {
                        @mkdir(dirname($dest), 0755, true);
                    }
                    $tmp = $dest . '.nnzs-rb-tmp';
                    if (@file_put_contents($tmp, $bytes, LOCK_EX) !== strlen($bytes) || !@rename($tmp, $dest)) {
                        @unlink($tmp);
                        return ['code' => 0, 'msg' => '回滚写入失败：' . $rel];
                    }
                    $restored++;
                } elseif ($how === 'created') {
                    if (is_file($dest) && @unlink($dest)) {
                        $restored++;
                    }
                }
                if (function_exists('opcache_invalidate') && substr($dest, -4) === '.php') {
                    @opcache_invalidate($dest, true);
                }
            }
            $from = (string)$meta['from'];
            if (preg_match(self::VERSION_RE, $from)) {
                Config::set(['version' => $from]);
            }
            self::postApplyRefresh();
            Log::info('已从备份 ' . $dirName . ' 一键回滚到 v' . $from . '（恢复 ' . $restored . ' 个文件）');
            return ['code' => 1, 'msg' => '已回滚到 v' . $from . '（处理 ' . $restored . ' 个文件），保留全部站点配置'];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** 升级后刷新插件钩子、菜单缓存与模板编译缓存 */
    private static function postApplyRefresh()
    {
        try {
            if (class_exists('\think\addons\Service')) {
                \think\addons\Service::refresh();
            }
        } catch (\Throwable $e) {
            Log::info('刷新插件钩子缓存提示：' . $e->getMessage());
        }
        try {
            \think\Cache::rm('__menu__');
        } catch (\Throwable $e) {
        }
        $tempDir = RUNTIME_PATH . 'temp' . DIRECTORY_SEPARATOR;
        if (is_dir($tempDir)) {
            foreach (glob($tempDir . '*.php') ?: [] as $tplCache) {
                @unlink($tplCache);
            }
        }
    }
}
