<?php
namespace app\common\service\nnzs;

use think\Db;

/**
 * 自动替换 & 批量替换视频封面 / 播放地址。
 *
 * 共用入口：
 *   - 商店推送与远程接口：api.php/auto/replace（GET/POST）
 *   - 定时自动拉取同步：api.php/auto/autoreplace（GET/POST）
 *   - 后台「自动替换」页面：一键替换、一键执行全部待替换、手动替换、命中预览、历史记录与备份回滚
 *
 * 所有数据库写操作均使用参数绑定，执行前自动备份受影响行到 application/data/backup/nnzs/。
 */
class Replacer
{
    const FIELDS = ['img' => 'vod_pic', 'play' => 'vod_play_url'];
    const HISTORY_LIMIT = 100;
    const LARGE_VOD_THRESHOLD = 50000;
    const CHUNK_THRESHOLD = 2000;
    const CHUNK_SIZE = 500;

    /** @var bool|null */
    private static $largeCache = null;

    /** 影片表是否超过大库阈值（超过时列表页跳过全表 LIKE 扫描，按需检测） */
    public static function isLargeVodTable()
    {
        if (self::$largeCache !== null) {
            return self::$largeCache;
        }
        $table = self::table();
        if ($table === false) {
            return self::$largeCache = false;
        }
        try {
            $rows = Db::query('SELECT COUNT(*) AS cnt FROM `' . $table . '`');
            $cnt = isset($rows[0]['cnt']) ? (int)$rows[0]['cnt'] : 0;
            return self::$largeCache = ($cnt > self::LARGE_VOD_THRESHOLD);
        } catch (\Throwable $e) {
            return self::$largeCache = false;
        }
    }

    public static function table()
    {
        $table = config('database.prefix') . 'vod';
        return preg_match('/^[A-Za-z0-9_]+$/', $table) ? $table : false;
    }

    /** 归一化替换类型（兼容商店/旧接口 pic → img） */
    public static function normalizeType($type)
    {
        $t = strtolower(trim((string)$type));
        if ($t === 'pic' || $t === 'img') {
            return 'img';
        }
        if ($t === 'play' || $t === 'vod') {
            return 'play';
        }
        return '';
    }

    /** 检查是否允许自动/远程替换对应类型（默认开启） */
    public static function isEnabled($type)
    {
        $norm = self::normalizeType($type);
        if ($norm === 'img') {
            return (string)Config::get('auto_replace_img', '1') === '1';
        }
        if ($norm === 'play') {
            return (string)Config::get('auto_replace_play', '1') === '1';
        }
        return false;
    }

    /** 统计本站影片中命中原字符串的条数 */
    public static function matchCount($type, $old)
    {
        $norm = self::normalizeType($type);
        $old = (string)$old;
        if ($norm === '' || $old === '') {
            return 0;
        }
        $table = self::table();
        if ($table === false) {
            return 0;
        }
        $col = self::FIELDS[$norm];
        $rows = Db::query(
            'SELECT COUNT(*) AS cnt FROM `' . $table . '` WHERE `' . $col . '` LIKE ?',
            ['%' . self::escapeLike($old) . '%']
        );
        return isset($rows[0]['cnt']) ? (int)$rows[0]['cnt'] : 0;
    }

    /** 生成标准 SQL 预览（使用实际表前缀和正确字段 vod_play_url / vod_pic） */
    public static function sqlPreview($type, $old, $new)
    {
        $norm = self::normalizeType($type);
        $table = self::table();
        if ($norm === '' || $table === false) {
            return '';
        }
        $col = self::FIELDS[$norm];
        $esc = function ($s) {
            return str_replace(['\\', "'"], ['\\\\', "\\'"], (string)$s);
        };
        return "UPDATE `{$table}` SET `{$col}` = REPLACE(`{$col}`, '" . $esc($old) . "', '" . $esc($new) . "')"
            . " WHERE `{$col}` LIKE '%" . $esc(self::escapeLike($old)) . "%';";
    }

    /** 规则唯一指纹，用于判定是否已执行过（幂等） */
    public static function ruleKey($type, $old, $new, $sid = '')
    {
        return sha1(self::normalizeType($type) . "\0" . (string)$old . "\0" . (string)$new . "\0" . (string)$sid);
    }

    /**
     * 规范化服务端 replist 规则，并补充本站命中数、SQL 预览与执行状态。
     * 大库（> 5 万部影片）默认延迟统计命中数，避免打开页面长时间全表扫描。
     */
    public static function normalizeRules(array $replist, $forceCount = false)
    {
        $applied = self::appliedMap();
        $defer = !$forceCount && self::isLargeVodTable();
        $out = [];
        foreach ($replist as $row) {
            if (!is_array($row)) {
                continue;
            }
            $type = self::normalizeType($row['type'] ?? '');
            $old = trim((string)($row['old'] ?? ($row['old_domain'] ?? '')));
            $new = trim((string)($row['new'] ?? ($row['new_domain'] ?? '')));
            if ($type === '' || $old === '' || $old === $new) {
                continue;
            }
            $sid = trim((string)($row['sid'] ?? ($row['id'] ?? '')));
            $key = self::ruleKey($type, $old, $new, $sid);
            $pairKey = self::ruleKey($type, $old, $new, '');
            $last = $applied[$key] ?? ($applied[$pairKey] ?? null);
            $match = $defer ? -1 : self::matchCount($type, $old);
            $out[] = [
                'sid'            => $sid,
                'apiinfo'        => trim((string)($row['apiinfo'] ?? ($row['source_name'] ?? ''))),
                'typename'       => trim((string)($row['typename'] ?? ($row['code'] ?? ''))),
                'sitename'       => trim((string)($row['sitename'] ?? ($row['remark'] ?? ''))),
                'type'           => $type,
                'type_label'     => $type === 'img' ? '封面图片' : '播放地址',
                'old'            => $old,
                'new'            => $new,
                'addtime'        => trim((string)($row['addtime'] ?? '')),
                'match_count'    => $match,
                'match_deferred' => $defer,
                'sql'            => self::sqlPreview($type, $old, $new),
                'rule_key'       => $key,
                'enabled'        => self::isEnabled($type),
                'applied'        => $last !== null,
                'applied_at'     => $last ? (int)($last['time'] ?? 0) : 0,
                'applied_rows'   => $last ? (int)($last['affected'] ?? 0) : 0,
            ];
        }
        return $out;
    }

    /**
     * 兼容旧签名的替换方法。
     * @return int|false 受影响行数；类型非法返回 false
     */
    public static function replace($type, $old, $new)
    {
        $res = self::execute($type, $old, $new, ['via' => 'manual']);
        return $res['ok'] ? (int)$res['affected'] : false;
    }

    /**
     * 执行一次替换：统计命中 → 有命中则备份原值 → 参数绑定 REPLACE → 记录历史。
     * @return array{ok:bool,msg:string,affected:int,matched:int,backup:string,type:string}
     */
    public static function execute($type, $old, $new, array $meta = [])
    {
        $norm = self::normalizeType($type);
        $old = (string)$old;
        $new = (string)$new;
        if ($norm === '' || !isset(self::FIELDS[$norm])) {
            return ['ok' => false, 'msg' => '替换类型错误', 'affected' => 0, 'matched' => 0, 'backup' => '', 'type' => ''];
        }
        if ($old === '') {
            return ['ok' => false, 'msg' => '原字符串不能为空', 'affected' => 0, 'matched' => 0, 'backup' => '', 'type' => $norm];
        }
        if ($old === $new) {
            return ['ok' => false, 'msg' => '原字符串与新字符串相同，无需替换', 'affected' => 0, 'matched' => 0, 'backup' => '', 'type' => $norm];
        }
        $table = self::table();
        if ($table === false) {
            return ['ok' => false, 'msg' => '数据表前缀不合法', 'affected' => 0, 'matched' => 0, 'backup' => '', 'type' => $norm];
        }
        $col = self::FIELDS[$norm];
        $like = '%' . self::escapeLike($old) . '%';
        $matched = self::matchCount($norm, $old);
        $backupName = '';
        $affected = 0;
        if ($matched > 0 && $matched <= self::CHUNK_THRESHOLD) {
            $bk = Backup::table('vod', [$col => ['like', $like]], 'vod_id,' . $col, 'replace_' . $norm);
            $backupName = is_string($bk) ? basename($bk) : '';
            $affected = (int)Db::execute(
                'UPDATE `' . $table . '` SET `' . $col . '` = REPLACE(`' . $col . '`, ?, ?) WHERE `' . $col . '` LIKE ?',
                [$old, $new, $like]
            );
        } elseif ($matched > self::CHUNK_THRESHOLD) {
            // 大批量替换：按 vod_id 分片流式写入 JSONL 备份并分片 UPDATE，防止 PHP 内存溢出或锁表超时
            if (function_exists('set_time_limit')) {
                @set_time_limit(300);
            }
            $streamPath = Backup::createStreamPath('vod', 'replace_' . $norm);
            $fh = $streamPath ? @fopen($streamPath, 'wb') : false;
            if ($fh) {
                $backupName = basename($streamPath);
                fwrite($fh, json_encode(['table' => 'vod', 'type' => $norm, 'time' => date('c'), 'format' => 'jsonl'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
            }
            $lastId = 0;
            try {
                while (true) {
                    $chunk = Db::query(
                        'SELECT `vod_id`, `' . $col . '` FROM `' . $table . '` WHERE `vod_id` > ? AND `' . $col . '` LIKE ? ORDER BY `vod_id` ASC LIMIT ' . self::CHUNK_SIZE,
                        [$lastId, $like]
                    );
                    if (empty($chunk)) {
                        break;
                    }
                    $ids = [];
                    foreach ($chunk as $row) {
                        $vid = (int)$row['vod_id'];
                        $ids[] = $vid;
                        $lastId = $vid;
                        if ($fh) {
                            fwrite($fh, json_encode(['vod_id' => $vid, $col => (string)($row[$col] ?? '')], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
                        }
                    }
                    $placeholders = implode(',', array_fill(0, count($ids), '?'));
                    $params = array_merge([$old, $new], $ids);
                    $affected += (int)Db::execute(
                        'UPDATE `' . $table . '` SET `' . $col . '` = REPLACE(`' . $col . '`, ?, ?) WHERE `vod_id` IN (' . $placeholders . ')',
                        $params
                    );
                }
            } finally {
                if ($fh) {
                    fclose($fh);
                    Backup::prune(Backup::DEFAULT_KEEP);
                }
            }
        }
        $sid = trim((string)($meta['sid'] ?? ''));
        $via = trim((string)($meta['via'] ?? 'manual')) ?: 'manual';
        $label = trim((string)($meta['label'] ?? ''));
        self::appendHistory([
            'time'      => time(),
            'via'       => $via,
            'sid'       => $sid,
            'label'     => $label,
            'type'      => $norm,
            'old'       => $old,
            'new'       => $new,
            'matched'   => $matched,
            'affected'  => $affected,
            'backup'    => $backupName,
            'rule_key'  => self::ruleKey($norm, $old, $new, $sid),
            'pair_key'  => self::ruleKey($norm, $old, $new, ''),
        ]);
        Log::info('自动替换[' . $via . '] ' . $col . ' (' . $old . ' -> ' . $new . ')：影响 ' . $affected . ' 行');
        return [
            'ok'       => true,
            'msg'      => ($norm === 'img' ? '封面图片' : '播放地址') . '替换完成，影响 ' . $affected . ' 条'
                . ($backupName !== '' ? '（已备份 ' . $backupName . '）' : '（当前无命中记录）'),
            'affected' => $affected,
            'matched'  => $matched,
            'backup'   => $backupName,
            'type'     => $norm,
        ];
    }

    /**
     * 批量执行服务端下发的替换规则（尊重开关与幂等记录）。
     * @return array{applied:int,affected:int,skipped:int,disabled:int,zero:int,details:array}
     */
    public static function applyRules(array $replist, $force = false, $via = 'batch')
    {
        $rules = self::normalizeRules($replist, true);
        $applied = 0;
        $affected = 0;
        $skipped = 0;
        $disabled = 0;
        $zero = 0;
        $details = [];
        foreach ($rules as $rule) {
            if (!$rule['enabled']) {
                $disabled++;
                continue;
            }
            if (!$force && $rule['applied'] && $rule['match_count'] === 0) {
                $skipped++;
                continue;
            }
            if ($rule['match_count'] <= 0) {
                $zero++;
                continue;
            }
            $label = $rule['apiinfo'] !== '' ? $rule['apiinfo'] : $rule['sitename'];
            $r = self::execute($rule['type'], $rule['old'], $rule['new'], [
                'sid'   => $rule['sid'],
                'via'   => $via,
                'label' => $label,
            ]);
            if ($r['ok']) {
                $applied++;
                $affected += $r['affected'];
                $details[] = [
                    'sid'      => $rule['sid'],
                    'type'     => $rule['type'],
                    'old'      => $rule['old'],
                    'new'      => $rule['new'],
                    'affected' => $r['affected'],
                    'backup'   => $r['backup'],
                ];
            }
        }
        return [
            'applied'  => $applied,
            'affected' => $affected,
            'skipped'  => $skipped,
            'disabled' => $disabled,
            'zero'     => $zero,
            'details'  => $details,
        ];
    }

    /** 从 replace_img / replace_play 备份快照（支持 .json 与大库流式 .jsonl）恢复受影响影片原值 */
    public static function restore($backupName)
    {
        $name = basename((string)$backupName);
        if (!preg_match('/^[0-9]{8}-[0-9]{6}-vod-replace_(img|play)-[0-9a-f]{6}\.(json|jsonl)$/', $name, $m)) {
            return ['ok' => false, 'msg' => '仅允许恢复自动替换生成的备份文件', 'restored' => 0];
        }
        $type = $m[1];
        $ext = $m[2];
        $col = self::FIELDS[$type];
        $file = Backup::dir() . $name;
        if (!is_file($file) || !is_readable($file)) {
            return ['ok' => false, 'msg' => '备份文件不存在或不可读', 'restored' => 0];
        }
        $table = self::table();
        if ($table === false) {
            return ['ok' => false, 'msg' => '数据表前缀不合法', 'restored' => 0];
        }
        $restored = 0;
        $totalRows = 0;
        if ($ext === 'jsonl') {
            $fh = @fopen($file, 'rb');
            if (!$fh) {
                return ['ok' => false, 'msg' => '无法打开流式备份文件', 'restored' => 0];
            }
            $header = json_decode((string)fgets($fh), true);
            if (!is_array($header) || ($header['table'] ?? '') !== 'vod') {
                fclose($fh);
                return ['ok' => false, 'msg' => '流式备份文件头格式无效', 'restored' => 0];
            }
            if (function_exists('set_time_limit')) {
                @set_time_limit(300);
            }
            Db::startTrans();
            try {
                while (($line = fgets($fh)) !== false) {
                    $row = json_decode($line, true);
                    if (!is_array($row) || !isset($row['vod_id']) || !array_key_exists($col, $row)) {
                        continue;
                    }
                    $id = (int)$row['vod_id'];
                    if ($id <= 0) {
                        continue;
                    }
                    $totalRows++;
                    $n = Db::execute(
                        'UPDATE `' . $table . '` SET `' . $col . '` = ? WHERE `vod_id` = ?',
                        [(string)$row[$col], $id]
                    );
                    if ($n > 0) {
                        $restored += (int)$n;
                    }
                }
                Db::commit();
            } catch (\Throwable $e) {
                Db::rollback();
                fclose($fh);
                Log::error('回滚流式备份失败 ' . $name . '：' . $e->getMessage());
                return ['ok' => false, 'msg' => '回滚失败：' . $e->getMessage(), 'restored' => 0];
            }
            fclose($fh);
        } else {
            $data = json_decode((string)file_get_contents($file), true);
            if (!is_array($data) || ($data['table'] ?? '') !== 'vod' || !isset($data['rows']) || !is_array($data['rows'])) {
                return ['ok' => false, 'msg' => '备份文件格式无效', 'restored' => 0];
            }
            $totalRows = count($data['rows']);
            Db::startTrans();
            try {
                foreach ($data['rows'] as $row) {
                    if (!is_array($row) || !isset($row['vod_id']) || !array_key_exists($col, $row)) {
                        continue;
                    }
                    $id = (int)$row['vod_id'];
                    if ($id <= 0) {
                        continue;
                    }
                    $n = Db::execute(
                        'UPDATE `' . $table . '` SET `' . $col . '` = ? WHERE `vod_id` = ?',
                        [(string)$row[$col], $id]
                    );
                    if ($n > 0) {
                        $restored += (int)$n;
                    }
                }
                Db::commit();
            } catch (\Throwable $e) {
                Db::rollback();
                Log::error('回滚备份失败 ' . $name . '：' . $e->getMessage());
                return ['ok' => false, 'msg' => '回滚失败：' . $e->getMessage(), 'restored' => 0];
            }
        }
        self::appendHistory([
            'time'     => time(),
            'via'      => 'restore',
            'sid'      => '',
            'label'    => $name,
            'type'     => $type,
            'old'      => '',
            'new'      => '',
            'matched'  => $totalRows,
            'affected' => $restored,
            'backup'   => $name,
            'rule_key' => '',
            'pair_key' => '',
        ]);
        Log::info('已从备份 ' . $name . ' 恢复 ' . $restored . ' 条影片记录');
        return ['ok' => true, 'msg' => '已从 ' . $name . ' 恢复 ' . $restored . ' 条记录', 'restored' => $restored];
    }

    /** 仅列出自动替换相关的备份文件 */
    public static function backups($limit = 20)
    {
        $all = Backup::lists(200);
        $out = [];
        foreach ($all as $b) {
            if (preg_match('/-vod-replace_(img|play)-[0-9a-f]{6}\.(?:json|jsonl)$/', $b['name'], $m)) {
                $b['type'] = $m[1];
                $b['type_label'] = $m[1] === 'img' ? '封面图片' : '播放地址';
                $out[] = $b;
                if (count($out) >= $limit) {
                    break;
                }
            }
        }
        return $out;
    }

    /** 读取最近替换执行记录 */
    public static function history($limit = 30)
    {
        $file = self::historyFile();
        if (!is_file($file)) {
            return [];
        }
        $rows = json_decode((string)@file_get_contents($file), true);
        if (!is_array($rows)) {
            return [];
        }
        return array_slice($rows, 0, max(1, (int)$limit));
    }

    /** 已执行规则索引（rule_key / pair_key => 最新一条记录） */
    public static function appliedMap()
    {
        $map = [];
        foreach (self::history(self::HISTORY_LIMIT) as $row) {
            if (!is_array($row) || ($row['via'] ?? '') === 'restore') {
                continue;
            }
            foreach (['rule_key', 'pair_key'] as $k) {
                $v = (string)($row[$k] ?? '');
                if ($v !== '' && !isset($map[$v])) {
                    $map[$v] = $row;
                }
            }
        }
        return $map;
    }

    private static function historyFile()
    {
        return APP_PATH . 'data' . DIRECTORY_SEPARATOR . 'nnzs' . DIRECTORY_SEPARATOR . 'replace_history.json';
    }

    private static function appendHistory(array $entry)
    {
        try {
            $file = self::historyFile();
            $dir = dirname($file);
            if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
                return;
            }
            $lock = @fopen(RUNTIME_PATH . 'nnzs_replace.lock', 'c');
            if ($lock) {
                flock($lock, LOCK_EX);
            }
            try {
                $rows = is_file($file) ? json_decode((string)@file_get_contents($file), true) : [];
                if (!is_array($rows)) {
                    $rows = [];
                }
                array_unshift($rows, $entry);
                $rows = array_slice($rows, 0, self::HISTORY_LIMIT);
                $tmp = $file . '.tmp';
                $json = json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if ($json !== false && @file_put_contents($tmp, $json, LOCK_EX) !== false) {
                    @rename($tmp, $file);
                } else {
                    @unlink($tmp);
                }
            } finally {
                if ($lock) {
                    flock($lock, LOCK_UN);
                    fclose($lock);
                }
            }
        } catch (\Throwable $e) {
            Log::error('写入自动替换记录失败：' . $e->getMessage());
        }
    }

    private static function escapeLike($s)
    {
        return addcslashes((string)$s, '\\%_');
    }
}
