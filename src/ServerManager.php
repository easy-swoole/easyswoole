<?php
/**
 * Created by PhpStorm.
 * User: yf
 * Date: 2018/7/28
 * Time: 下午5:36
 */

namespace EasySwoole\EasySwoole;


use EasySwoole\Component\Singleton;
use EasySwoole\EasySwoole\Runtime\EventRegister;
use EasySwoole\EasySwoole\Runtime\RuntimeInstance;
use InvalidArgumentException;
use RuntimeException;
use Swoole\Http\Server as HttpServer;
use Swoole\Server;
use Swoole\Server\Port;
use Swoole\WebSocket\Server as WebSocketServer;

class ServerManager
{
    use Singleton;

    private Server $swooleServer;
    private ?RuntimeInstance $runtimeInstance = null;
    private EventRegister $mainServerEventRegister;

    /** @var array<string, array{port: Port, eventRegister: EventRegister}> */
    private array $subServer = [];

    private bool $isStart = false;
    private bool $daemonize = false;

    public function __construct()
    {
        $this->mainServerEventRegister = new EventRegister();
    }

    /** @return Server|HttpServer|WebSocketServer|Port|null */
    public function getSwooleServer(?string $serverName = null)
    {
        if ($serverName === null) {
            return $this->swooleServer;
        }
        return $this->subServer[$serverName]['port'] ?? null;
    }

    public function createSwooleServer($port,$type ,$address = '0.0.0.0',array $setting = [],...$args):bool
    {
        switch ($type){
            case EASYSWOOLE_SERVER:{
                $this->swooleServer = new Server($address,$port,...$args);
                break;
            }
            case EASYSWOOLE_WEB_SERVER:{
                $this->swooleServer = new HttpServer($address,$port,...$args);
                break;
            }
            case EASYSWOOLE_WEB_SOCKET_SERVER:{
                $this->swooleServer = new WebSocketServer($address,$port,...$args);
                break;
            }
            default:{
                throw new InvalidArgumentException("unknown server type :{$type}");
            }
        }
        $this->swooleServer->set($setting);
        return true;
    }

    public function addServer(string $serverName, int $port, int $type = SWOOLE_TCP, string $listenAddress = '0.0.0.0', array $setting = []): EventRegister
    {
        $subPort = $this->swooleServer->addlistener($listenAddress, $port, $type);
        if ($subPort === false) {
            $code = swoole_last_error();
            throw new RuntimeException(
                "Failed to listen on {$listenAddress}:{$port} for server '{$serverName}': " . swoole_strerror($code),
                $code
            );
        }
        if (!empty($setting)) {
            $subPort->set($setting);
        }
        $eventRegister = new EventRegister();
        $this->subServer[$serverName] = [
            'port' => $subPort,
            'eventRegister' => $eventRegister,
        ];
        return $eventRegister;
    }

    public function getEventRegister(?string $serverName = null): ?EventRegister
    {
        if ($serverName === null) {
            return $this->mainServerEventRegister;
        }
        return $this->subServer[$serverName]['eventRegister'] ?? null;
    }

    /** @internal 由 Core 在服务装配完成后交给两个启动入口共用。 */
    public function setRuntimeInstance(RuntimeInstance $instance): void
    {
        $this->runtimeInstance = $instance;
    }

    public function start()
    {
        try {
            // 直接绑定最终列表，不额外区分框架内部事件与用户事件。
            foreach ($this->getEventRegister()->all() as $event => $callbacks) {
                $this->getSwooleServer()->on($event, static function (...$args) use ($callbacks): void {
                    foreach ($callbacks as $callback) {
                        $callback(...$args);
                    }
                });
            }
            foreach ($this->subServer as ['port' => $subPort, 'eventRegister' => $register]) {
                foreach ($register->all() as $event => $callbacks) {
                    $subPort->on($event, static function (...$args) use ($callbacks): void {
                        foreach ($callbacks as $callback) {
                            $callback(...$args);
                        }
                    });
                }
            }
            $this->isStart = true;
            $this->daemonize = !empty($this->getSwooleServer()->setting['daemonize']);
            if (!$this->getSwooleServer()->start()) {
                throw new RuntimeException('Failed to start Swoole server');
            }
        } finally {
            $this->isStart = false;
            // Swoole 在 onShutdown 返回后才删除 PID 文件，期间仍需阻止新实例启动。
            $this->runtimeInstance?->release();
        }
    }

    public function isStart():bool
    {
        return $this->isStart;
    }

    public function isDaemonize():bool
    {
        return $this->daemonize;
    }
}
