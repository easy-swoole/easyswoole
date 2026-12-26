<?php

namespace EasySwoole\EasySwoole\Internal\Http;

use EasySwoole\Component\Singleton;
use EasySwoole\Http\Dispatcher as HttpDispatcher;
use EasySwoole\Http\DispatcherConfig;

class Dispatcher extends HttpDispatcher
{
    use Singleton;

    public function __construct()
    {
        parent::__construct(new DispatcherConfig(namespacePrefix: 'App\\HttpController'));
    }
}
