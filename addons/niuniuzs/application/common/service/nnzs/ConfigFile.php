<?php
namespace app\common\service\nnzs;

/**
 * application/extra/*.php 数组配置的并发安全原子读写（排他锁 + 临时文件 rename + OPcache 失效）。
 * 绕开请求内 config() 缓存，写后立即可读，杜绝并发写入导致的配置文件截断/损坏。
 */
class ConfigFile
{
    public static function read($name)
    {
        $file = self::path($name);
        if (!is_file($file)) {
            return [];
        }
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($file, true);
        }
        $arr = include $file;
        return is_array($arr) ? $arr : [];
    }

    public static function write($name, array $arr)
    {
        $file = self::path($name);
        $lock = @fopen(RUNTIME_PATH . 'nnzs_cfg_' . $name . '.lock', 'c');
        if ($lock) {
            flock($lock, LOCK_EX);
        }
        try {
            $content = "<?php\nreturn " . var_export($arr, true) . ";\n";
            $tmp = $file . '.nnzs-tmp.' . getmypid();
            if (@file_put_contents($tmp, $content, LOCK_EX) !== strlen($content) || !@rename($tmp, $file)) {
                @unlink($tmp);
                if (mac_arr2file($file, $arr) === false) {
                    throw new \RuntimeException('无法保存配置：' . $name);
                }
            }
            if (function_exists('opcache_invalidate')) {
                @opcache_invalidate($file, true);
            }
            \think\Config::set($name, $arr);
            return true;
        } finally {
            if ($lock) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    private static function path($name)
    {
        if (!preg_match('/^[a-z_]+$/', $name)) {
            throw new \InvalidArgumentException('bad config name');
        }
        return APP_PATH . 'extra/' . $name . '.php';
    }
}
