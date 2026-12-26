<?php
/**
 * 牛牛助手独立插件 CLI 回归验证脚本。
 *
 * 用法（在 MacCMS10 站点容器/主机内执行）：
 *   php scripts/test-plugin.php --site=/var/www/html
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

$siteRoot = '';
foreach (array_slice($argv, 1) as $arg) {
    if (strpos($arg, '--site=') === 0) {
        $siteRoot = rtrim(substr($arg, 7), '/\\');
    }
}
if ($siteRoot === '' || !is_file($siteRoot . '/thinkphp/base.php')) {
    fwrite(STDERR, "Usage: php scripts/test-plugin.php --site=/path/to/maccms10\n");
    exit(1);
}

define('ROOT_PATH', $siteRoot . '/');
define('APP_PATH', $siteRoot . '/application/');
define('MAC_COMM', $siteRoot . '/application/common/common/');
define('MAC_HOME_COMM', $siteRoot . '/application/index/common/');
define('MAC_ADMIN_COMM', $siteRoot . '/application/admin/common/');
define('ENTRANCE', 'admin');
define('IN_FILE', '/macadmin.php');
$_SERVER['SCRIPT_NAME'] = '/macadmin.php';
$_SERVER['HTTP_HOST'] = '127.0.0.1:8089';
$_SERVER['REQUEST_METHOD'] = 'GET';

require $siteRoot . '/thinkphp/base.php';
\think\App::initCommon();
\app\common\service\nnzs\Config::all();
\think\Request::instance()->module('admin')->controller('Nnzs')->action('index');
\think\Session::set('admin_auth', '1');
\think\Session::set('admin_info', ['admin_id' => 1, 'admin_name' => 'admin', 'admin_auth' => '']);
$GLOBALS['config'] = config('maccms');

$pass = 0;
$fail = 0;
$assert = function ($cond, $label) use (&$pass, &$fail) {
    if ($cond) {
        $pass++;
        echo "[PASS] {$label}\n";
    } else {
        $fail++;
        echo "[FAIL] {$label}\n";
    }
};

// 1. nnzs_url 兼容伪静态与 ?s= 模式
$u1 = nnzs_url('nnzs/upgradeapply', ['to' => '2.0.1', 'auto' => 1]);
$assert(strpos($u1, 'to=2.0.1') !== false && substr_count($u1, '?') === 1, 'nnzs_url avoids double query-mark');

// 2. ConfigFile 原子写入与读取
$origBind = \app\common\service\nnzs\ConfigFile::read('bind');
$assert(\app\common\service\nnzs\ConfigFile::write('bind', $origBind) === true, 'ConfigFile atomic write succeeds');
$assert(\app\common\service\nnzs\ConfigFile::read('bind') === $origBind, 'ConfigFile read matches after atomic write');

// 3. Health 体检与 inrule 检测
$health = \app\common\service\nnzs\Health::check();
$assert(is_array($health['items']) && count($health['items']) >= 6, 'Health::check returns diagnostic items');
$inrule = \app\common\service\nnzs\Health::vodInruleStatus();
$assert(array_key_exists('risk', $inrule), 'Health::vodInruleStatus inspects maccms.php');

// 4. Poster 预览（不触发 DNS 阻塞）
$d = \app\common\service\nnzs\Store::data();
$t0 = microtime(true);
$cnt = \app\common\service\nnzs\Poster::matchCount('tophb', $d);
$elapsedMs = (microtime(true) - $t0) * 1000;
$assert(is_int($cnt) && $elapsedMs < 1500, 'Poster::matchCount fast without per-URL DNS (' . round($elapsedMs, 1) . 'ms)');

// 5. Replacer SQL 预览与字段正确性
$sqlPlay = \app\common\service\nnzs\Replacer::sqlPreview('play', 'old.test', 'new.test');
$sqlImg = \app\common\service\nnzs\Replacer::sqlPreview('pic', 'old.img', 'new.img');
$assert(strpos($sqlPlay, '`vod_play_url`') !== false, 'Replacer SQL uses vod_play_url');
$assert(strpos($sqlImg, '`vod_pic`') !== false, 'Replacer SQL normalizes pic -> vod_pic');

// 6. 全量后台页面模板渲染检查
$ctrl = new \app\admin\controller\Nnzs();
foreach (['index', 'resource', 'poster', 'replace', 'crons', 'rsync', 'config', 'news'] as $act) {
    \think\Request::instance()->action($act);
    $html = (string)$ctrl->$act();
    $ok = strlen($html) > 1000
        && strpos($html, '联系TG客服') !== false
        && preg_match('/(?<!联系)TG客服/', $html) !== 1
        && strpos($html, '牛牛助手软件版') !== false
        && strpos($html, 'https://niuniucaiji.com/') !== false
        && strpos($html, '--nnzs-card-bg:#EEF6F3') !== false
        && strpos($html, 'nnzs-topbar') !== false
        && strpos($html, 'nnzs-head-dot') !== false;
    if ($act === 'index') {
        $sd = \app\common\service\nnzs\Store::data();
        $allImgAdsOk = true;
        foreach ($sd['imglist'] ?? [] as $adItem) {
            $adName = trim((string)($adItem['name'] ?? ''));
            $adUrl = trim((string)($adItem['url'] ?? ''));
            if ($adName !== '' && mac_is_http_url($adUrl) && strpos($html, htmlspecialchars($adName)) === false) {
                $allImgAdsOk = false;
            }
        }
        $assert($allImgAdsOk, 'All imglist text ads render even when sharing support URL');
    }
    if ($act === 'replace') {
        $ok = $ok && strpos($html, '/?macapi') === false && strpos($html, 'replist') === false;
    }
    if ($act === 'resource') {
        $firstRow = preg_match('/<tbody[^>]*>\s*<tr\s+data-source-name="([^"]+)"[^>]*class="is-featured">.*?nnzs-source-featured/s', $html, $m) === 1;
        $hasMeta = strpos($html, 'nnzs-src-feat') !== false
            && strpos($html, 'nnzs-src-sn') !== false
            && strpos($html, '>官网</a>') !== false
            && strpos($html, '>群组</a>') !== false
            && strpos($html, '>帮助</a>') !== false;
        $ok = $ok && $firstRow && strpos($m[1], '无尽无水印') !== false && $hasMeta;
    }
    $assert($ok, "Admin page '{$act}' renders cleanly with theme & label");
}
$_GET = ['kind' => 'template', 'key' => 'v'];
\think\Request::instance()->action('setup');
$setupHtml = (string)$ctrl->setup();
$assert(
    strlen($setupHtml) > 1000 && strpos($setupHtml, 'nnzs-topbar') !== false && strpos($setupHtml, '--nnzs-card-bg:#EEF6F3') !== false,
    "Admin page 'setup' renders cleanly with theme & wizard"
);
$view = \think\View::instance();
$tplBase = $siteRoot . '/addons/niuniuzs/tpl/';
$view->assign([
    'nnzs_public_head' => $siteRoot . '/application/admin/view/public/head.html',
    'nnzs_public_foot' => $siteRoot . '/application/admin/view/public/foot.html',
    'nnzs_style' => $tplBase . 'style.html',
    'conf' => ['api_url' => 'https://api.niuniucms.cc', 'report' => '1'],
    'confirm' => ['title' => '测试确认', 'desc' => '说明', 'action' => '/test', 'danger' => true, 'params' => ['a' => '1']],
]);
foreach (['install', 'confirm'] as $tpl) {
    $tplHtml = (string)$view->fetch($tplBase . $tpl . '.html');
    $assert(
        strlen($tplHtml) > 1000 && strpos($tplHtml, '--nnzs-card-bg:#EEF6F3') !== false && strpos($tplHtml, 'nnzs-head-title') !== false,
        "Standalone template '{$tpl}' renders cleanly with theme"
    );
}

// 7. Upgrade 路径白名单校验
$assert(\app\common\service\nnzs\Upgrade::isAllowedPath('addons/niuniuzs/info.ini') === true, 'Upgrade allows addon file');
$assert(\app\common\service\nnzs\Upgrade::isAllowedPath('addons/niuniuzs/data/secret.php') === false, 'Upgrade blocks addon data dir');
$assert(\app\common\service\nnzs\Upgrade::isAllowedPath('addons/niuniuzs/../evil.php') === false, 'Upgrade blocks traversal');
$assert(\app\common\service\nnzs\Upgrade::isAllowedPath('addons/niuniuzs/application/data/nnzs/theme/x.php') === false, 'Upgrade blocks PHP in theme dir');

echo "\nSummary: {$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
