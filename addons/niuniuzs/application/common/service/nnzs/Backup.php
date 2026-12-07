<?php
namespace app\common\service\nnzs;

use think\Db;

/**
 * 破坏性操作前的数据备份（JSON / JSONL 快照），存放于 application/data/backup/nnzs/。
 * 支持自动轮转清理旧备份与后台手动清理，防止磁盘空间被无限占用。
 */
class Backup
{
    const DEFAULT_KEEP = 30;
    const NAME_RE = '/^[0-9]{8}-[0-9]{6}-[a-z0-9_]+(?:-[a-z0-9_]+)?-[0-9a-f]{6}\.(?:json|jsonl)$/i';

    public static function dir()
    {
        return APP_PATH . 'data/backup/nnzs/';
    }

    /**
     * @param string $table 不含前缀的表名
     * @param array|string $where 查询条件（同 Db::where）
     * @param array|string $fields 字段
     * @return string|false 备份文件路径
     */
    public static function table($table, $where = [], $fields = '*', $tag = '')
    {
        try {
            $dir = self::dir();
            if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
                Log::error('备份目录不可写: ' . $dir);
                return false;
            }
            $q = Db::name($table)->field($fields);
            if (!empty($where)) {
                $q->where($where);
            }
            $rows = $q->select();
            $rows = is_object($rows) ? $rows->toArray() : (array)$rows;
            $file = $dir . date('Ymd-His') . '-' . $table . ($tag !== '' ? '-' . preg_replace('/[^a-z0-9_]/i', '', $tag) : '')
                . '-' . substr(md5(uniqid('', true)), 0, 6) . '.json';
            $json = json_encode(['table' => $table, 'time' => date('c'), 'count' => count($rows), 'rows' => $rows],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($json === false || @file_put_contents($file, $json, LOCK_EX) === false) {
                Log::error('写备份失败: ' . $file);
                return false;
            }
            Log::info('已备份 ' . $table . ' ' . count($rows) . ' 行 -> ' . basename($file));
            self::prune(self::DEFAULT_KEEP);
            return $file;
        } catch (\Throwable $e) {
            Log::error('备份 ' . $table . ' 失败: ' . $e->getMessage());
            return false;
        }
    }

    /** 生成新的流式 JSONL 备份文件路径（供大批量分片替换使用） */
    public static function createStreamPath($table, $tag = '')
    {
        $dir = self::dir();
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
            return false;
        }
        return $dir . date('Ymd-His') . '-' . preg_replace('/[^a-z0-9_]/i', '', (string)$table)
            . ($tag !== '' ? '-' . preg_replace('/[^a-z0-9_]/i', '', $tag) : '')
            . '-' . substr(md5(uniqid('', true)), 0, 6) . '.jsonl';
    }

    /** 最近的备份文件列表（含 .json 与 .jsonl） */
    public static function lists($limit = 50)
    {
        $files = array_merge(glob(self::dir() . '*.json') ?: [], glob(self::dir() . '*.jsonl') ?: []);
        rsort($files);
        $out = [];
        foreach (array_slice($files, 0, max(1, (int)$limit)) as $f) {
            $out[] = ['name' => basename($f), 'size' => (int)@filesize($f), 'time' => (int)@filemtime($f)];
        }
        return $out;
    }

    /** 删除单个数据备份文件（严格文件名白名单，不可越权删除目录或系统文件） */
    public static function delete($name)
    {
        $base = basename((string)$name);
        if (!preg_match(self::NAME_RE, $base)) {
            return ['ok' => false, 'msg' => '无效的备份文件名'];
        }
        $file = self::dir() . $base;
        if (!is_file($file)) {
            return ['ok' => false, 'msg' => '备份文件不存在'];
        }
        if (!@unlink($file)) {
            return ['ok' => false, 'msg' => '删除失败，请检查目录写权限'];
        }
        Log::info('已删除备份文件：' . $base);
        return ['ok' => true, 'msg' => '已删除备份 ' . $base];
    }

    /** 自动/手动清理旧数据备份，仅保留最新 $keep 份（不动升级目录 upgrade-*） */
    public static function prune($keep = self::DEFAULT_KEEP)
    {
        $keep = max(0, (int)$keep);
        $files = array_merge(glob(self::dir() . '*.json') ?: [], glob(self::dir() . '*.jsonl') ?: []);
        rsort($files);
        $removed = 0;
        foreach (array_slice($files, $keep) as $f) {
            if (is_file($f) && @unlink($f)) {
                $removed++;
            }
        }
        return $removed;
    }
}
