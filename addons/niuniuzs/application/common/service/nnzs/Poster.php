<?php
namespace app\common\service\nnzs;

use think\Db;

/**
 * 按豆瓣 ID 批量设置轮播海报与推荐等级（数据来自商店 hb[mode]）。
 * 优化：不再对每张海报 URL 做实时 DNS 解析，支持匹配预览、定时自动同步与备份一键回滚。
 */
class Poster
{
    /**
     * @return int|false 更新条数；该模式无数据返回 false
     */
    public static function apply($mode, $level, ?array $data = null)
    {
        $data = $data === null ? Store::data() : $data;
        $mode = (string)$mode;
        $level = max(0, min(9, (int)$level));
        if (!isset($data['hb'][$mode]) || !is_array($data['hb'][$mode])) {
            return false;
        }
        $table = Replacer::table();
        if ($table === false) {
            return false;
        }
        $items = self::items($mode, $data);
        if (empty($items)) {
            return 0;
        }
        if (Backup::table('vod', ['vod_douban_id' => ['in', array_keys($items)]], 'vod_id,vod_douban_id,vod_pic_slide,vod_level', 'poster') === false) {
            throw new \RuntimeException('备份失败，已中止海报更新');
        }
        $num = 0;
        Db::startTrans();
        try {
            foreach ($items as $dbid => $img) {
                $num += (int)Db::name('vod')->where('vod_douban_id', $dbid)->update([
                    'vod_pic_slide' => $img, 'vod_level' => $level,
                ]);
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            Log::error('海报更新失败，已回滚: ' . $e->getMessage());
            throw $e;
        }
        return $num;
    }

    /** 本站可匹配到的影片数（展示用） */
    public static function matchCount($mode, array $data)
    {
        $ids = array_keys(self::items($mode, $data));
        return $ids ? (int)Db::name('vod')->where('vod_douban_id', 'in', $ids)->count() : 0;
    }

    /** 预览将命中的本站影片与新海报缩略图 */
    public static function preview($mode, array $data, $limit = 12)
    {
        $items = self::items($mode, $data);
        if (empty($items)) {
            return [];
        }
        $rows = Db::name('vod')
            ->where('vod_douban_id', 'in', array_keys($items))
            ->field('vod_id,vod_name,vod_douban_id,vod_pic_slide,vod_level')
            ->order('vod_id desc')
            ->limit(max(1, (int)$limit))
            ->select();
        $out = [];
        foreach ($rows as $row) {
            $r = is_object($row) ? $row->toArray() : (array)$row;
            $dbid = (int)($r['vod_douban_id'] ?? 0);
            if (!isset($items[$dbid])) {
                continue;
            }
            $out[] = [
                'vod_id'        => (int)$r['vod_id'],
                'vod_name'      => (string)($r['vod_name'] ?? ''),
                'vod_douban_id' => $dbid,
                'vod_level'     => (int)($r['vod_level'] ?? 0),
                'old_pic'       => (string)($r['vod_pic_slide'] ?? ''),
                'new_pic'       => $items[$dbid],
            ];
        }
        return $out;
    }

    /** 列出最近海报更新备份 */
    public static function backups($limit = 15)
    {
        $out = [];
        foreach (Backup::lists(100) as $b) {
            if (preg_match('/-vod-poster-[0-9a-f]{6}\.json$/', $b['name'])) {
                $out[] = $b;
                if (count($out) >= $limit) {
                    break;
                }
            }
        }
        return $out;
    }

    /** 从海报备份快照一键回滚 vod_pic_slide 与 vod_level */
    public static function restore($backupName)
    {
        $name = basename((string)$backupName);
        if (!preg_match('/^[0-9]{8}-[0-9]{6}-vod-poster-[0-9a-f]{6}\.json$/', $name)) {
            return ['ok' => false, 'msg' => '仅允许恢复海报更新生成的备份文件', 'restored' => 0];
        }
        $file = Backup::dir() . $name;
        if (!is_file($file) || !is_readable($file)) {
            return ['ok' => false, 'msg' => '备份文件不存在或不可读', 'restored' => 0];
        }
        $data = json_decode((string)file_get_contents($file), true);
        if (!is_array($data) || ($data['table'] ?? '') !== 'vod' || !isset($data['rows']) || !is_array($data['rows'])) {
            return ['ok' => false, 'msg' => '备份文件格式无效', 'restored' => 0];
        }
        $table = Replacer::table();
        if ($table === false) {
            return ['ok' => false, 'msg' => '数据表前缀不合法', 'restored' => 0];
        }
        $restored = 0;
        Db::startTrans();
        try {
            foreach ($data['rows'] as $row) {
                if (!is_array($row) || !isset($row['vod_id'])) {
                    continue;
                }
                $id = (int)$row['vod_id'];
                if ($id <= 0) {
                    continue;
                }
                $n = Db::execute(
                    'UPDATE `' . $table . '` SET `vod_pic_slide` = ?, `vod_level` = ? WHERE `vod_id` = ?',
                    [(string)($row['vod_pic_slide'] ?? ''), (int)($row['vod_level'] ?? 0), $id]
                );
                if ($n > 0) {
                    $restored += (int)$n;
                }
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            Log::error('海报回滚失败 ' . $name . '：' . $e->getMessage());
            return ['ok' => false, 'msg' => '回滚失败：' . $e->getMessage(), 'restored' => 0];
        }
        Log::info('已从海报备份 ' . $name . ' 恢复 ' . $restored . ' 条影片记录');
        return ['ok' => true, 'msg' => '已从 ' . $name . ' 恢复 ' . $restored . ' 条影片海报与推荐等级', 'restored' => $restored];
    }

    /** 展示与写入使用同一份有效海报，空或畸形豆瓣 ID 不参与查询（无需逐条做 DNS 解析）。 */
    private static function items($mode, array $data)
    {
        if (empty($data['hb'][$mode]) || !is_array($data['hb'][$mode])) {
            return [];
        }
        $items = [];
        foreach ($data['hb'][$mode] as $v) {
            if (!is_array($v) || !isset($v['dbid'], $v['image_url'])
                || (!is_int($v['dbid']) && !is_string($v['dbid'])) || !is_string($v['image_url'])) {
                continue;
            }
            $id = trim((string)$v['dbid']);
            $dbid = ctype_digit($id) ? filter_var(ltrim($id, '0'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
            $img = trim($v['image_url']);
            if ($dbid !== false && $img !== '' && mac_is_http_url($img) && !preg_match('/[\x00-\x1F\x7F"\'<>]/', $img)) {
                $items[$dbid] = $img;
            }
        }
        return $items;
    }
}
