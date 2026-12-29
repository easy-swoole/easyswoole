<?php
/**
 * 由 PhpStorm 创建。
 * 作者：yf
 * 日期：2019-01-24
 * 时间：23:24
 */

namespace EasySwoole\EasySwoole\Internal\Command;

use EasySwoole\Command\Console\Text;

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

    /** 启动、状态详情和实时表格共用同一套展示值，保留原始快照。 */
    public static function statusRows(array $values, bool $environment): array
    {
        $rows = [];
        foreach ($values as $key => $value) {
            if (!$environment && $key === 'start_time') {
                $value = self::formatTime($value);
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
            $key = Text::clean((string) $key, colors: false);
            $value = Text::clean((string) $value, colors: false);
            $rows[] = [$key, $value];
        }
        return $rows;
    }

    /** 服务启动和普通状态查询共用的两列输出。 */
    public static function formatStatusSection(array $values, bool $environment): string
    {
        if (!$values) {
            return '  No data available.';
        }
        $lines = [];
        $items = [];
        $paths = [];
        $fields = self::statusRows($values, $environment);
        $keyWidth = max(array_map(Text::width(...), array_column($fields, 0)));
        foreach ($fields as [$key, $value]) {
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
        return Text::clean($task['taskName'], colors: false);
    }

    public static function formatCrontabDetails(array $task): string
    {
        $rule = Text::clean($task['taskRule'] ?? '-', colors: false);
        $state = empty($task['isStop']) ? 'running' : 'stopped';
        return "Rule {$rule}   State {$state}   Next " . self::formatTime($task['taskNextRunTime'] ?? null);
    }
}
