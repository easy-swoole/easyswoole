<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Internal;

use Closure;
use EasySwoole\EasySwoole\Config;
use EasySwoole\EasySwoole\SysConst;

final class Environment
{
    /** 模式名同时用于配置文件和运行文件，校验时保留原始名称。 */
    public static function isValidMode(string $mode): bool
    {
        return trim($mode) !== '' && basename($mode) === $mode && !str_contains($mode, "\0");
    }

    /** CLI 入口和直接启动 Core 共用，同一次启动只清理一次。 */
    public static function clearCache(): void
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

    /** 启动输出和 Bridge 状态查询共用原始数据，格式化交给命令。 */
    public static function snapshot(Config $config, string $mode): array
    {
        switch ($config->getConf('MAIN_SERVER.SERVER_TYPE')) {
            case EASYSWOOLE_SERVER:
                $serverType = 'SWOOLE_SERVER';
                break;
            case EASYSWOOLE_WEB_SERVER:
                $serverType = 'SWOOLE_WEB';
                break;
            case EASYSWOOLE_WEB_SOCKET_SERVER:
                $serverType = 'SWOOLE_WEB_SOCKET';
                break;
            default:
                $serverType = 'UNKNOWN';
        }

        $settings = $config->getConf('MAIN_SERVER.SETTING');
        // 只在快照中描述闭包，保留服务配置中的实际回调。
        foreach ($settings as $key => $value) {
            if ($value instanceof Closure) {
                $settings[$key] = 'Closure';
            }
        }
        $env = [
            'main server' => $serverType,
            'listen address' => $config->getConf('MAIN_SERVER.LISTEN_ADDRESS'),
            'listen port' => $config->getConf('MAIN_SERVER.PORT'),
        ] + $settings;
        // 缺少用户名时展示有效 UID，不把数字当作用户名写回配置。
        if (empty($env['user'])) {
            $env['user'] = (string) posix_geteuid();
        }
        $env['swoole version'] = phpversion('swoole');
        $env['php version'] = phpversion();
        $env['easyswoole version'] = SysConst::EASYSWOOLE_VERSION;
        $env['run mode'] = $mode;
        $env['temp dir'] = EASYSWOOLE_TEMP_DIR;
        $env['log dir'] = EASYSWOOLE_LOG_DIR;
        return $env;
    }
}
