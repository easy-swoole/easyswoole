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
use InvalidArgumentException;
use Swoole\Http\Server as HttpServer;
use Swoole\Server;
use Swoole\Server\Port;
use Swoole\WebSocket\Server as WebSocketServer;

class ServerManager
{
    use Singleton;
    /**
     * @var Server $swooleServer
     */
    private Server $swooleServer;
    private EventRegister $mainServerEventRegister;
    private array $subServer = [];
    private array $subServerRegister = [];
    private bool $isStart = false;

    private bool $daemonize = false;

    public function __construct()
    {
        $this->mainServerEventRegister = new EventRegister();
    }
    /**
     * @param string $serverName
     * @return null|Server|Port|WebSocketServer|HttpServer
     */
    public function getSwooleServer(string|null $serverName = null)
    {
        if($serverName === null){
            return $this->swooleServer;
        }else{
            if(isset($this->subServer[$serverName])){
                return $this->subServer[$serverName];
            }
            return null;
        }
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
        if($this->swooleServer){
            $this->swooleServer->set($setting);
        }
        return true;
    }


    public function addServer(string $serverName,int $port,int $type = SWOOLE_TCP,string $listenAddress = '0.0.0.0',array $setting = []):EventRegister
    {
        $eventRegister = new EventRegister();
        $subPort = $this->swooleServer->addlistener($listenAddress,$port,$type);
        if(!empty($setting)){
            $subPort->set($setting);
        }
        $this->subServer[$serverName] = $subPort;
        $this->subServerRegister[$serverName] = [
            'port'=>$port,
            'listenAddress'=>$listenAddress,
            'type'=>$type,
            'setting'=>$setting,
            'eventRegister'=>$eventRegister
        ];
        return $eventRegister;
    }

    public function getEventRegister(string|null $serverName = null):?EventRegister
    {
        if($serverName === null){
            return $this->mainServerEventRegister;
        }else if(isset($this->subServerRegister[$serverName])){
            return $this->subServerRegister[$serverName]['eventRegister'];
        }
        return null;
    }

    public function start()
    {
        // 直接绑定最终列表，不额外区分框架内部事件与用户事件。
        foreach ($this->getEventRegister()->all() as $event => $callbacks) {
            $this->getSwooleServer()->on($event, static function (...$args) use ($callbacks): void {
                foreach ($callbacks as $callback) {
                    $callback(...$args);
                }
            });
        }
        foreach ($this->subServer as $serverName => $subPort) {
            foreach ($this->subServerRegister[$serverName]['eventRegister']->all() as $event => $callbacks) {
                $subPort->on($event, static function (...$args) use ($callbacks): void {
                    foreach ($callbacks as $callback) {
                        $callback(...$args);
                    }
                });
            }
        }
        $this->isStart = true;
        $this->daemonize = !empty($this->getSwooleServer()->setting['daemonize']);
        $this->getSwooleServer()->start();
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
