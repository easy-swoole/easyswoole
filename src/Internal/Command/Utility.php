<?php
/**
 * 由 PhpStorm 创建。
 * 作者：yf
 * 日期：2019-01-24
 * 时间：23:24
 */

namespace EasySwoole\EasySwoole\Internal\Command;



use Closure;
use EasySwoole\Command\Console\Text;
use EasySwoole\EasySwoole\Config;
use EasySwoole\EasySwoole\SysConst;

class Utility
{
    public static function easySwooleLog()
    {
        return <<<LOGO
  ______                          _____                              _
 |  ____|                        / ____|                            | |
 | |__      __ _   ___   _   _  | (___   __      __   ___     ___   | |   ___
 |  __|    / _` | / __| | | | |  \___ \  \ \ /\ / /  / _ \   / _ \  | |  / _ \
 | |____  | (_| | \__ \ | |_| |  ____) |  \ V  V /  | (_) | | (_) | | | |  __/
 |______|  \__,_| |___/  \__, | |_____/    \_/\_/    \___/   \___/  |_|  \___|
                          __/ |
                         |___/

LOGO;
    }

    public static function generateEnv(Config $conf,string $runMode)
    {
        $serverType = $conf->getConf('MAIN_SERVER.SERVER_TYPE');
        $displayItem = [];
        switch ($serverType) {
            case EASYSWOOLE_SERVER:
            {
                $serverType = 'SWOOLE_SERVER';
                break;
            }
            case EASYSWOOLE_WEB_SERVER:
            {
                $serverType = 'SWOOLE_WEB';
                break;
            }
            case EASYSWOOLE_WEB_SOCKET_SERVER:
            {
                $serverType = 'SWOOLE_WEB_SOCKET';
                break;
            }
            default:
            {
                $serverType = 'UNKNOWN';
            }
        }
        $displayItem['main server'] = $serverType;
        $displayItem['listen address'] = $conf->getConf('MAIN_SERVER.LISTEN_ADDRESS');
        $displayItem['listen port'] = $conf->getConf('MAIN_SERVER.PORT');
        $data = $conf->getConf('MAIN_SERVER.SETTING');
        // 状态接口只描述闭包回调，不传递可执行对象，也不修改真实配置。
        foreach ($data as $key => $value) {
            if ($value instanceof Closure) {
                $data[$key] = 'Closure';
            }
        }
        $displayItem = $displayItem + $data;
        // 启动和运行侧状态展示共用当前有效 UID，不把数字当作用户名写回配置。
        if (empty($displayItem['user'])) {
            $displayItem['user'] = (string) posix_geteuid();
        }
        $displayItem['swoole version'] = phpversion('swoole');
        $displayItem['php version'] = phpversion();
        $displayItem['easyswoole version'] = SysConst::EASYSWOOLE_VERSION;
        $displayItem['run mode'] = $runMode;
        $displayItem['temp dir'] = EASYSWOOLE_TEMP_DIR;
        $displayItem['log dir'] = EASYSWOOLE_LOG_DIR;
        return $displayItem;
    }

    /** CLI 入口和直接启动 Core 共用，同一次启动只清理一次。 */
    public static function opCacheClear(): void
    {
        static $cleared = false;
        if ($cleared) {
            return;
        }
        $cleared = true;

        if (function_exists('apc_clear_cache')) {
            apc_clear_cache();
        }
        if (function_exists('opcache_reset')) {
            opcache_reset();
        }
    }

    public static function formatMemory(mixed $bytes): string
    {
        if ((!is_int($bytes) && !is_float($bytes)) || !is_finite((float)$bytes) || $bytes < 0) {
            return '-';
        }
        $units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
        $unit = 0;
        while ($bytes >= 1024 && $unit < count($units) - 1) {
            $bytes /= 1024;
            ++$unit;
        }
        return rtrim(rtrim(number_format($bytes, 2, '.', ''), '0'), '.') . ' ' . $units[$unit];
    }

    public static function formatMilliseconds(?int $timestamp): string
    {
        return $timestamp !== null && $timestamp > 0 ? date('Y-m-d H:i:s', intdiv($timestamp, 1000)) : '-';
    }

    public static function formatTime(mixed $timestamp): string
    {
        return is_int($timestamp) && $timestamp > 0 ? date('Y-m-d H:i:s', $timestamp) : '-';
    }

    /** 服务启动和状态查询共用的两列输出。 */
    public static function formatStatusSection(array $values, bool $environment): string
    {
        $lines = [];
        if (!$values) {
            $lines[] = '  No data available.';
        }
        $items = [];
        $paths = [];
        $keyWidth = $values ? max(array_map(
            static fn ($key) => Text::width(preg_replace('/[\x00-\x1f\x7f]/', '?', (string) $key)),
            array_keys($values)
        )) : 28;
        foreach ($values as $key => $value) {
            if (!$environment && $key === 'start_time') {
                $value = is_int($value) && $value > 0 ? date('Y-m-d H:i:s', $value) : '-';
            }
            // 二进制仅在 Command 展示时转十六进制，Bridge 和结果数据保留原始字节。
            if (is_string($value) && (($environment && $key === 'package_eof')
                || !mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0"))) {
                $value = '0x' . strtoupper(bin2hex($value));
            }
            if (is_bool($value)) {
                $value = $value ? 'true' : 'false';
            } elseif ($value === null) {
                $value = '-';
            } elseif (is_array($value) || is_object($value)) {
                $value = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            }
            $key = preg_replace('/[\x00-\x1f\x7f]/', '?', (string) $key);
            $value = preg_replace('/[\x00-\x1f\x7f]/', '?', (string) $value);
            $item = $key . str_repeat(' ', $keyWidth - Text::width($key)) . ' : ' . $value;
            if ($environment && in_array($key, ['pid_file', 'log_file', 'temp dir', 'log dir'], true)) {
                $paths[] = $item;
            } else {
                $items[] = $item;
            }
        }
        if ($items) {
            $rows = array_chunk($items, 2);
            $leftWidth = max(array_map(static fn (array $row) => Text::width($row[0]), $rows)) + 4;
            foreach ($rows as $row) {
                $lines[] = '  ' . (isset($row[1])
                    ? $row[0] . str_repeat(' ', $leftWidth - Text::width($row[0])) . $row[1]
                    : $row[0]);
            }
        }
        foreach ($paths as $path) {
            $lines[] = '  ' . $path;
        }
        return implode(PHP_EOL, $lines);
    }

    public static function formatCrontabLabel(array $task): string
    {
        return preg_replace('/[\x00-\x1f\x7f]/', '?', $task['taskName']);
    }

    public static function formatCrontabDetails(array $task): string
    {
        $rule = preg_replace('/[\x00-\x1f\x7f]/', '?', $task['taskRule'] ?? '-');
        $state = empty($task['isStop']) ? 'running' : 'stopped';
        return "Rule {$rule}   State {$state}   Next " . self::formatTime($task['taskNextRunTime'] ?? null);
    }
}
