<?php
namespace app\common\service\nnzs;

use think\Db;

/**
 * 会员组权限管理：为游客/默认会员/VIP会员（及已有启用组）开放分类访问权限。
 * 保留站长自定义的会员组名称与状态，不硬编码覆盖 group_name；执行前自动备份 mac_group。
 */
class Group
{
    /**
     * @param bool $resetAll true=强制全开 1..5 权限（手动点击「重置会员组权限」）；false=保留已有分类权限，仅为缺失分类补全权限
     */
    public static function grantAll($resetAll = false)
    {
        $types = Db::name('type')->order('type_pid ASC, type_sort ASC, type_id ASC')->column('type_id');
        $defaults = [1 => '游客', 2 => '默认会员', 3 => 'VIP会员'];
        $existingRows = Db::name('group')->where('group_id', 'in', [1, 2, 3])->select();
        $existing = [];
        foreach ($existingRows as $row) {
            $existing[(int)$row['group_id']] = is_object($row) ? $row->toArray() : (array)$row;
        }
        Backup::table('group', [], '*', 'grant');
        Db::startTrans();
        try {
            foreach ($defaults as $gid => $fallbackName) {
                $cur = $existing[$gid] ?? [];
                $gname = !empty($cur['group_name']) ? (string)$cur['group_name'] : $fallbackName;
                $curPop = [];
                if (!$resetAll && !empty($cur['group_popedom'])) {
                    $decoded = is_array($cur['group_popedom'])
                        ? $cur['group_popedom']
                        : json_decode((string)$cur['group_popedom'], true);
                    if (is_array($decoded)) {
                        $curPop = $decoded;
                    }
                }
                $g = [
                    'group_id'      => $gid,
                    'group_name'    => $gname,
                    'group_status'  => isset($cur['group_status']) ? (int)$cur['group_status'] : 1,
                    'group_type'    => [],
                    'group_popedom' => [],
                ];
                foreach (['group_points_day', 'group_points_week', 'group_points_month', 'group_points_year', 'group_points_free'] as $f) {
                    if (isset($cur[$f])) {
                        $g[$f] = $cur[$f];
                    }
                }
                foreach ($types as $tid) {
                    $g['group_type'][] = $tid;
                    if (!$resetAll && isset($curPop[$tid]) && is_array($curPop[$tid]) && !empty($curPop[$tid])) {
                        $g['group_popedom'][$tid] = $curPop[$tid];
                    } else {
                        $g['group_popedom'][$tid] = ['1' => 1, '2' => 2, '3' => 3, '4' => 4, '5' => 5];
                    }
                }
                $res = model('Group')->saveData($g);
                if (!is_array($res) || (int)$res['code'] !== 1) {
                    throw new \RuntimeException('保存会员组「' . $gname . '」失败：' . (is_array($res) ? $res['msg'] : ''));
                }
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            Log::error('设置会员组权限失败，已回滚: ' . $e->getMessage());
            throw $e;
        }
        return count($defaults);
    }
}
