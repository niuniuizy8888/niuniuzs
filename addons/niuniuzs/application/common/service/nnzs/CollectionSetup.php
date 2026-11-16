<?php
namespace app\common\service\nnzs;

use think\Db;
use think\Session;

/** 分类预览保存在会话中，最终保存只接受分类选择，不接受客户端提供的源地址、名称。 */
class CollectionSetup
{
    private static function local()
    {
        return Db::name('type')->where('type_mid', 1)->field('type_id,type_name,type_pid')->order('type_pid,type_id')->select();
    }

    public static function preview($kind, $key, $fromCode = '')
    {
        $data = Store::data();
        $source = null;
        $hierarchical = false;
        $raw = [];
        $isTemplate = $kind === 'template' && in_array($key, ['v', 'x'], true);
        $categorySource = null;
        if ($kind === 'source' || ($isTemplate && $fromCode !== '')) {
            $code = $kind === 'source' ? $key : $fromCode;
            $categorySource = Store::findApi($code, $data);
            if (!Resource::validApiinfo($code) || !$categorySource || !mac_is_http_url($categorySource['api'] ?? '')) {
                throw new \RuntimeException('资源站不存在，请刷新列表');
            }
            // 只有配置采集的入口可以在保存阶段设置播放器、采集接口与绑定。
            $source = $kind === 'source' ? $categorySource : null;
            $raw = Resource::sourceTypes($categorySource['api'], $hierarchical);
            if (!$raw) {
                throw new \RuntimeException('未读取到源站分类，请检查源站连接后重试；尚未修改本站数据');
            }
        } elseif ($isTemplate) {
            foreach (($data['type'][$key] ?? []) as $parent => $items) {
                foreach ((array)$items as $item) {
                    if (is_array($item)) {
                        $item['type_pid'] = $parent;
                        $raw[] = $item;
                    }
                }
            }
        } else {
            throw new \RuntimeException('分类模板无效');
        }
        $local = self::local();
        $byName = $byId = $byParent = [];
        foreach ($local as $item) {
            $byName[$item['type_name']][] = $item['type_id'];
            $byParent[$item['type_pid']][$item['type_name']][] = $item['type_id'];
            $byId[$item['type_id']] = $item;
        }
        $prefix = $source ? md5($source['api']) . '_' : '';
        $bind = $source ? ConfigFile::read('bind') : [];
        $hasBindings = false;
        foreach ($bind as $id => $value) {
            if ($prefix !== '' && strpos($id, $prefix) === 0) { $hasBindings = true; break; }
        }
        $rows = [];
        foreach ($raw as $item) {
            if (!is_array($item)) { continue; }
            $id = isset($item['type_id']) && is_scalar($item['type_id']) ? (string)$item['type_id'] : '';
            $name = isset($item['type_name']) && is_string($item['type_name']) ? trim($item['type_name']) : '';
            if ($name === '') { continue; }
            if (!preg_match('/^[1-9][0-9]{0,9}$/', $id) || isset($rows[$id])) {
                throw new \RuntimeException('来源分类编号无效或重复');
            }
            $parent = (string)($item['type_pid'] ?? '0');
            if ($hierarchical) {
                // 源站父类已经排在子类之前。父类尚未匹配时，不跨栏目复用同名子类。
                $pid = $parent === '0' ? 0 : ($rows[$parent]['target'] ?: -1);
                $matches = $byParent[$pid][mac_filter_xss($name)] ?? [];
            } else {
                $matches = $byName[$name] ?? [];
            }
            $bound = $source ? (int)($bind[$prefix . $id] ?? 0) : 0;
            $target = isset($byId[$bound]) ? $bound : (count($matches) === 1 ? (int)$matches[0] : 0);
            $rows[$id] = ['id' => $id, 'name' => $name, 'parent' => $parent,
                'parent_name' => $hierarchical && $parent !== '0' ? $rows[$parent]['name'] : '',
                'target' => $target, 'selected' => $kind === 'template' || ($hasBindings ? isset($byId[$bound]) : $target > 0),
                'status' => isset($byId[$bound]) ? '已绑定' : ($target ? '已匹配' : (count($matches) > 1 ? '同名待确认' : '未创建'))];
        }
        if (!$rows || count($rows) > 1000) { throw new \RuntimeException('分类为空或超过 1000 个，请刷新后重试'); }
        $plans = (array)Session::get('nnzs_setup_plans');
        foreach ($plans as $id => $plan) { if (($plan['expires'] ?? 0) < time()) { unset($plans[$id]); } }
        $plans = array_slice($plans, -4, null, true);
        $id = bin2hex(random_bytes(16));
        $plans[$id] = ['kind' => $kind, 'key' => $key, 'source' => $source, 'rows' => $rows,
            'hierarchical' => $hierarchical, 'expires' => time() + 900];
        Session::set('nnzs_setup_plans', $plans);
        $player = $source ? (ConfigFile::read('vodplayer')[$key] ?? []) : [];
        return ['plan' => $id, 'kind' => $kind, 'key' => $key, 'name' => $categorySource['name'] ?? ($key === 'v' ? '影视分类' : 'X 分类'),
            'rows' => array_values($rows), 'hierarchical' => $hierarchical, 'local' => $local, 'has_player' => !empty($player),
            'player_name' => $player['show'] ?? ($source['name'] ?? ''),
            'official_player' => $source && mac_is_http_url($source['play'] ?? '')];
    }

    public static function apply($id, array $choices, $player, $playerName, $run)
    {
        $plans = (array)Session::get('nnzs_setup_plans');
        $plan = $plans[$id] ?? null;
        if (!$plan || $plan['expires'] < time()) { throw new \RuntimeException('预览已过期或已保存，请重新打开向导'); }
        if (!$choices || count($choices) > 1000 || !in_array($player, ['keep', 'official'], true)
            || !in_array($run, ['save', 'day', 'all', 'async_all'], true)) { throw new \RuntimeException('请选择分类并检查采集选项'); }
        foreach ($choices as $sid => $target) {
            if (!isset($plan['rows'][$sid]) || !is_scalar($target) || !preg_match('/^(create|[1-9][0-9]{0,9})$/', (string)$target)) {
                throw new \RuntimeException('分类选择无效，请重新预览');
            }
        }
        $source = $plan['source'];
        $playerName = trim((string)$playerName);
        if ($source && ($playerName === '' || mb_strlen($playerName) > 100 || preg_match('/[\x00-\x1F\x7F]/', $playerName))) {
            throw new \RuntimeException('播放器名称请填写 1～100 个字符，不支持控制字符');
        }
        if ($source && $player === 'official' && !mac_is_http_url($source['play'] ?? '')) { throw new \RuntimeException('该资源没有提供官方播放器'); }
        $lock = @fopen(RUNTIME_PATH . 'nnzs_setup.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX)) { if ($lock) { fclose($lock); } throw new \RuntimeException('无法锁定配置，请检查运行目录权限'); }
        $snapshots = [];
        $newTypes = [];
        $newCollect = 0;
        $groups = [];
        $started = false;
        try {
            if ($source) {
                $files = [APP_PATH . 'extra/bind.php', APP_PATH . 'extra/vodplayer.php',
                    ROOT_PATH . 'static/player/' . $plan['key'] . '.js', ROOT_PATH . 'static/js/playerconfig.js'];
                foreach ($files as $file) {
                    $content = is_file($file) ? file_get_contents($file) : null;
                    if ($content === false) { throw new \RuntimeException('无法读取现有配置，已中止'); }
                    $snapshots[$file] = $content;
                }
            }
            if ($source) {
                $groups = Db::name('group')->where('group_id', 'in', [1, 2, 3])->field('group_id,group_name,group_type,group_popedom')->select();
            }
            Db::startTrans(); $started = true;
            $byId = $byName = $byParent = [];
            foreach (self::local() as $item) {
                $byId[$item['type_id']] = $item;
                $byName[$item['type_name']][] = $item['type_id'];
                $byParent[$item['type_pid']][$item['type_name']][] = $item['type_id'];
            }
            foreach ($choices as $target) {
                if ($target !== 'create' && !isset($byId[$target])) { throw new \RuntimeException('所选本地分类已删除或不是视频分类，请重新预览'); }
            }
            $resolved = $visiting = []; $created = 0;
            $resolve = function ($sid) use (&$resolve, &$resolved, &$visiting, &$created, &$byName, &$byParent, &$newTypes, $byId, $plan, $choices) {
                if (isset($resolved[$sid])) { return $resolved[$sid]; }
                if (isset($visiting[$sid])) { throw new \RuntimeException('来源分类存在循环父级'); }
                $visiting[$sid] = true;
                $row = $plan['rows'][$sid];
                $target = $choices[$sid] ?? ($row['target'] ?: 'create');
                if ($target !== 'create') {
                    if (!isset($byId[$target])) { throw new \RuntimeException('本地分类已删除，请重新预览'); }
                    return $resolved[$sid] = (int)$target;
                }
                $parent = $row['parent'];
                $pid = 0;
                if (!empty($plan['hierarchical'])) {
                    $pid = $parent === '0' ? 0 : $resolve($parent);
                    $matches = $byParent[$pid][mac_filter_xss($row['name'])] ?? [];
                } else {
                    $matches = $byName[$row['name']] ?? [];
                }
                if (count($matches) > 1) { throw new \RuntimeException('存在同名分类，请手动选择绑定目标'); }
                if ($matches) { return $resolved[$sid] = (int)$matches[0]; }
                if (empty($plan['hierarchical']) && isset($choices[$parent])) { $pid = $resolve($parent); }
                $data = TypeImporter::template(1) + ['type_name' => $row['name'], 'type_pid' => $pid];
                $data['type_name'] = mac_filter_xss($data['type_name']);
                if (trim($data['type_name']) === '') { throw new \RuntimeException('来源分类名称无效'); }
                $data['type_en'] = mac_filter_xss(\app\common\util\Pinyin::get($data['type_name']));
                $data['type_extend'] = json_encode($data['type_extend']);
                $data['type_sort'] = 0;
                // 先取得本次插入 ID，再刷新缓存；官方分类表可能为 MyISAM，需要精确补偿删除。
                $localId = (int)Db::name('type')->insertGetId($data);
                if (!$localId) { throw new \RuntimeException('分类未保存成功'); }
                $newTypes[] = $localId;
                $created++; $byName[$row['name']] = [$localId];
                $byParent[$pid][$data['type_name']][] = $localId;
                return $resolved[$sid] = $localId;
            };
            foreach ($choices as $sid => $target) { $resolve($sid); }
            $collectId = 0;
            if ($source) {
                $collectCreated = false;
                $collectId = Resource::addCollect($source['name'], $source['api'], 1, $collectCreated);
                if ($collectCreated) { $newCollect = $collectId; }
                $bind = ConfigFile::read('bind'); $prefix = md5($source['api']) . '_';
                foreach (array_keys($bind) as $key) { if (strpos($key, $prefix) === 0) { unset($bind[$key]); } }
                // 未勾选的父类只负责承载子类，不自动扩大采集范围。
                foreach ($choices as $sid => $target) { $bind[$prefix . $sid] = $resolved[$sid]; }
                ConfigFile::write('bind', $bind);
                Resource::configurePlayer($plan['key'], $playerName, $player, $source['play'] ?? '');
            }
            if ($source) {
                Group::grantAll();
            }
            model('Type')->setCache();
            if (method_exists(model('Type'), 'clearListCache')) { model('Type')->clearListCache(); }
            Log::info('采集设置完成: ' . $plan['kind'] . '/' . $plan['key'] . ' 新建 ' . $created . ' 分类');
            Db::commit(); $started = false;
            unset($plans[$id]); Session::set('nnzs_setup_plans', $plans);
            return ['created' => $created, 'bound' => $source ? count($choices) : 0, 'skipped' => count($plan['rows']) - count($choices),
                'key' => $plan['key'], 'source' => $source, 'run' => $source ? $run : 'save', 'collect_id' => $collectId];
        } catch (\Throwable $e) {
            if ($started) {
                Db::rollback();
                // 对不支持事务的表，仅撤销本次新增记录和本次修改的会员组字段。
                if ($newTypes) { Db::name('type')->where('type_id', 'in', $newTypes)->delete(); }
                if ($newCollect) { Db::name('collect')->where('collect_id', $newCollect)->delete(); }
                foreach ($groups as $group) {
                    $gid = $group['group_id']; unset($group['group_id']);
                    Db::name('group')->where('group_id', $gid)->update($group);
                }
            }
            foreach ($started ? $snapshots : [] as $file => $content) {
                if ($content === null) { if (is_file($file)) { @unlink($file); } }
                else { @file_put_contents($file, $content, LOCK_EX); }
                if (function_exists('opcache_invalidate')) { @opcache_invalidate($file, true); }
            }
            model('Type')->setCache();
            model('Group')->setCache();
            throw $e;
        } finally {
            flock($lock, LOCK_UN); fclose($lock);
        }
    }
}
