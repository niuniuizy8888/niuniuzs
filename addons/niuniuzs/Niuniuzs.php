<?php

namespace addons\niuniuzs;

use think\Addons;

/**
 * 牛牛助手 · MacCMS10 独立插件版。
 *
 * 不修改任何核心文件：
 *   - 后台页面与对外接口由 addons/niuniuzs/application/ 下的新文件提供，「启用」时由插件框架
 *     （think\addons\Service::enable）复制到站点 application/，「禁用」时由框架删除；
 *     这些文件在官方 MacCMS10 中都不存在（admin/controller/Nnzs.php、admin/controller/Auto.php、
 *     api/controller/Auto.php、common/service/nnzs/*、data/nnzs/theme/*），框架的冲突检测保证不覆盖已有文件；
 *   - 后台一级菜单「牛牛助手」（紧跟「首页」）通过 view_filter 钩子在渲染后台首页时注入，
 *     不改 application/admin/common/auth.php；
 *   - 配置保存在 addons/niuniuzs/data/config.php，卸载即删除。
 */
class Niuniuzs extends Addons
{
    /** 菜单项：动作 => 名称 */
    const MENU = [
        'index'    => '牛牛助手',
        'resource' => '资源推荐',
        'news'     => '资讯采集',
        'poster'   => '影视海报',
        'replace'  => '批量替换',
        'crons'    => '采集任务',
        'rsync'    => '异步采集',
        'config'   => '助手设置',
        'service'  => '在线客服',
    ];

    private static $rendering = false;

    public function install()
    {
        return true;
    }

    public function enable()
    {
        $dir = ADDON_PATH . 'niuniuzs' . DS . 'data' . DS;
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        \think\Cache::rm('__menu__');
        return true;
    }

    public function disable()
    {
        // 框架会删除复制到 application/ 的文件；配置与异步采集状态保留，重新启用后继续可用
        \think\Cache::rm('__menu__');
        return true;
    }

    /**
     * 卸载：删除复制到站点的全部文件、运行状态与配置。
     * 保留：采集接口、播放器、分类绑定、定时采集任务（都是标准 MacCMS 数据，不依赖本插件也能用），
     * 以及破坏性操作前的数据备份 application/data/backup/nnzs/（便于事后恢复）。
     */
    public function uninstall()
    {
        $root = ROOT_PATH;
        $src = ADDON_PATH . 'niuniuzs' . DS . 'application' . DS;
        $dirs = [];
        if (is_dir($src)) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if ($f->isFile()) {
                    $rel = substr($f->getPathname(), strlen(ADDON_PATH . 'niuniuzs' . DS));
                    $dst = $root . $rel;
                    if (is_file($dst)) {
                        @unlink($dst);
                    }
                    $dirs[dirname($dst)] = 1;
                }
            }
        }
        // 运行状态（rsync.json、升级包下载目录、资讯模板源）
        self::rmdir(APP_PATH . 'data' . DS . 'nnzs');
        // 心跳定时任务（插件版不会创建，整合版迁移过来的站点可能有）
        $tf = APP_PATH . 'extra' . DS . 'timming.php';
        if (is_file($tf)) {
            $list = @include $tf;
            if (is_array($list) && isset($list['牛牛助手-异步采集心跳'])) {
                unset($list['牛牛助手-异步采集心跳']);
                if (function_exists('mac_arr2file')) {
                    mac_arr2file($tf, $list);
                }
            }
        }
        foreach (glob(RUNTIME_PATH . 'nnzs_*') ?: [] as $f) {
            @unlink($f);
        }
        krsort($dirs);
        foreach (array_keys($dirs) as $d) {
            while (strlen($d) > strlen(APP_PATH) && is_dir($d) && count(scandir($d)) === 2) {
                @rmdir($d);
                $d = dirname($d);
            }
        }
        \think\Cache::rm('__menu__');
        return true;
    }

    private static function rmdir($dir)
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }

    /** 当前管理员能否使用牛牛助手（与 Nnzs::check_auth 同口径） */
    private static function allowed()
    {
        $a = session('admin_info');
        if (!is_array($a)) {
            return false;
        }
        if ((string)($a['admin_id'] ?? '') === '1') {
            return true;
        }
        $auth = ',' . strtolower((string)($a['admin_auth'] ?? '')) . ',';
        return strpos($auth, ',addon/index,') !== false || strpos($auth, ',nnzs/index,') !== false;
    }

    /**
     * Hook: view_filter —— 后台首页渲染完成后，把「牛牛助手」插入 $menus（紧跟「首页」）并重新渲染。
     * 只在 admin 模块 index/index 生效；读不到菜单数据时原样返回，不影响后台。
     */
    public function viewFilter(&$content)
    {
        if (self::$rendering) {
            return;
        }
        $req = \think\Request::instance();
        if (strtolower((string)$req->module()) !== 'admin' || strtolower((string)$req->controller()) !== 'index'
            || strtolower((string)$req->action()) !== 'index') {
            return;
        }
        $info = get_addon_info('niuniuzs');
        if (empty($info['state']) || !self::allowed() || !is_file(APP_PATH . 'admin' . DS . 'controller' . DS . 'Nnzs.php')) {
            return;
        }
        $view = \think\View::instance();
        $get = function () { return [$this->data, $this->engine]; };
        list($data, $engine) = \Closure::bind($get, $view, \think\View::class)();
        $menus = $data['menus'] ?? null;
        if (!is_array($menus) || empty($menus)) {
            return;
        }
        foreach ($menus as $m) {
            if (is_array($m) && ($m['name'] ?? '') === '牛牛助手') {
                return;   // 已有（整合版）
            }
        }
        $sub = [];
        $i = 0;
        foreach (self::MENU as $act => $name) {
            $sub['99' . (++$i)] = ['show' => 1, 'name' => $name, 'controller' => 'nnzs', 'action' => $act,
                'url' => url('admin/nnzs/' . $act), 'icon' => ''];
        }
        $item = ['name' => '牛牛助手', 'icon' => 'xe62e', 'sub' => $sub];
        $new = [];
        $done = false;
        foreach ($menus as $k => $m) {
            $new[$k] = $m;
            if (!$done) {
                $new['99'] = $item;   // 第一个一级菜单（首页）之后
                $done = true;
            }
        }
        // 用同一个后台首页模板重新渲染
        $vp = '';
        try {
            $vp = (string)$engine->config('view_path');
        } catch (\Throwable $e) {
        }
        $cands = [];
        if ($vp !== '' && strpos($vp, 'view_new') !== false) {
            $cands[] = APP_PATH . 'admin' . DS . 'view_new' . DS . 'index' . DS . 'index.html';
        }
        $cands[] = APP_PATH . 'admin' . DS . 'view' . DS . 'index' . DS . 'index.html';
        $cands[] = APP_PATH . 'admin' . DS . 'view_new' . DS . 'index' . DS . 'index.html';
        $tpl = '';
        foreach ($cands as $c) {
            if (is_file($c)) {
                $tpl = $c;
                break;
            }
        }
        if ($tpl === '') {
            return;
        }
        self::$rendering = true;
        try {
            $content = $view->fetch($tpl, ['menus' => $new]);
        } catch (\Throwable $e) {
            \think\Log::error('niuniuzs menu inject: ' . $e->getMessage());
        } finally {
            self::$rendering = false;
        }
    }
}
