
![](easyswoole.png)

[![最新稳定版本](https://poser.pugx.org/easyswoole/easyswoole/v/stable)](https://packagist.org/packages/easyswoole/easyswoole)
[![总下载量](https://poser.pugx.org/easyswoole/easyswoole/downloads)](https://packagist.org/packages/easyswoole/easyswoole)
[![最新开发版本](https://poser.pugx.org/easyswoole/easyswoole/v/unstable)](https://packagist.org/packages/easyswoole/easyswoole)
[![许可证](https://poser.pugx.org/easyswoole/easyswoole/license)](https://packagist.org/packages/easyswoole/easyswoole)
[![月下载量](https://poser.pugx.org/easyswoole/easyswoole/d/monthly)](https://packagist.org/packages/easyswoole/easyswoole)


# EasySwoole —— 高性能 Swoole 框架

[EasySwoole](http://www.easyswoole.com/) 是基于 Swoole 扩展的分布式、常驻内存 PHP 框架，面向 API 等应用场景，减少进程调用与文件加载带来的性能开销。框架封装了 Swoole Server，并保留其原有能力，支持同时监听 HTTP、自定义 TCP 和 UDP 协议，帮助开发者构建多进程、异步和高可用应用。

- 基于 Swoole 扩展
- 内置 HTTP、TCP、WebSocket 和 UDP 协程服务器
- 全局依赖注入容器
- 基于 PSR-7 的 HTTP 消息实现
- 支持 HTTP、TCP、WebSocket 和 UDP 中间件
- 可扩展的高性能 RPC
- 数据库 ORM
- MySQL、Redis、RPC 和 HTTP 协程客户端
- 协程与异步任务投递
- 自定义用户进程
- 支持 RESTful
- 高性能路由
- 快速、灵活的参数校验器
- 日志组件
- 通用连接池
- 支持远程控制台
- 支持 Crontab 规则定时任务

## 文档

- [官方文档](http://www.easyswoole.com)
- [3.x 文档源码](https://github.com/easy-swoole/doc-3.8)

## ab 压力测试

```php
<?php

namespace App\HttpController;

use EasySwoole\HttpAnnotation\AnnotationController;
use EasySwoole\HttpAnnotation\Attributes\Api;


/**
 * 示例首页控制器。
 * @package App\HttpController
 */
class Index extends AnnotationController
{
    #[Api]
    public function index(): void
    {
        $this->response()->write('Hello World');
    }
}
```

### 1 核 CPU、1 GB 内存

> 测试命令：ab -c 100 -n 10000 http://192.168.0.11:9501/

```
Server Software:        EasySwoole
Server Hostname:        192.168.0.11
Server Port:            9501

Document Path:          /
Document Length:        21 bytes

Concurrency Level:      100
Time taken for tests:   0.652 seconds
Complete requests:      10000
Failed requests:        0
Write errors:           0
Total transferred:      1690000 bytes
HTML transferred:       210000 bytes
Requests per second:    15325.16 [#/sec] (mean)
Time per request:       9.685 [ms] (mean)
Time per request:       0.097 [ms] (mean, across all concurrent requests)
Transfer rate:          2592.05 [Kbytes/sec] received
```

### 8 核 CPU、16 GB 内存

> 测试命令：ab -c 100 -n 10000 http://192.168.0.4:9501/

```
Server Software:        EasySwoole
Server Hostname:        192.168.0.4
Server Port:            9501

Document Path:          /
Document Length:        21 bytes

Concurrency Level:      100
Time taken for tests:   0.746 seconds
Complete requests:      10000
Failed requests:        0
Write errors:           0
Total transferred:      1690000 bytes
HTML transferred:       210000 bytes
Requests per second:    66935.97 [#/sec] (mean)
Time per request:       1.149 [ms] (mean)
Time per request:       0.015 [ms] (mean, across all concurrent requests)
Transfer rate:          2265.40 [Kbytes/sec] received
```

## 快速开始
```
composer require easyswoole/easyswoole:4.x-dev
php vendor/bin/easyswoole.php install
php easyswoole.php server start
```

安装时会列出生成、更新、保留和跳过的文件。自动化安装可用 `php vendor/bin/easyswoole.php install --with-examples` 生成缺失的 HTTP 示例。终端中仍会询问是否覆盖已有文件，默认保留。


## 4.x 开发分支

运行要求为 PHP 8.2+、Swoole 6.2.0+，并启用 POSIX 扩展（`ext-posix`）用于 PID 检查及本地服务信号控制；Composer 会检查其余扩展要求。当前分支使用独立发布的 Component 3.x、Process 1.x、Task 3.x、Crontab 2.x、HTTP 4.x 和 HTTP Annotation 5.x。

项目入口只保留 `require __DIR__ . '/vendor/bin/easyswoole.php';`，统一执行框架包内的 `bin/easyswoole.php`，后续框架升级会直接使用新版启动实现。配置、事件、bootstrap 和示例文件由项目维护，安装时已有文件默认保留。

### HTTP 示例与声明检查

控制器固定采用 App\HttpController 命名空间，按项目 App/HttpController 目录约定自动加载。安装 HTTP 示例后，启动服务可访问欢迎页、/hello/world 和 /closure。示例公开接口使用 #[Api]，路由参数使用形参上的 #[Param]。示例 Index 控制器通过 actionNotFound() 展示自带的 404 页面，例如访问 /index/missingAction。

```bash
php http-document.php
```

该独立脚本先检查项目 App/HttpController 中的控制器声明，再生成 http-document.html。主框架不内置 http 指令组；单独检查声明可直接调用 HTTP Annotation 的 AnnotationChecker::check()。PHAR 应在打包前检查声明和生成文档。

事件回调直接使用 `EasySwoole\EasySwoole\Runtime\EventRegister`：框架默认回调在 mainServerCreate 前注册。用户通过 add() 追加，通过 set() 完整替换该事件的全部回调，包括框架默认行为。

### 自定义命令注册

在项目 bootstrap.php 中，通过公开的 CommandRunner 注册组件提供的 $provider：

```php
use EasySwoole\EasySwoole\Ability\CommandRunner;

CommandRunner::getInstance()->addProvider($provider);
```

Provider 和命令继续使用独立 Command 组件已有的接口。

### 进程与运行管理

TaskManager、ProcessRegistry 和 Crontab 三个全局入口统一位于 `EasySwoole\EasySwoole\Ability`。

自定义进程继承独立 Process 组件的 AbstractProcess，在既有的 initialize 或 mainServerCreate 事件中登记：

```php
use EasySwoole\EasySwoole\Ability\ProcessRegistry;

ProcessRegistry::getInstance()->addProcess($process);
```

Task、Crontab 和 Bridge 由框架登记到同一注册器并统一挂载。TaskManager 和 Crontab 单例继续用于业务投递、配置及 Job 注册；无需再自行调用 attachToServer。

```bash
php easyswoole.php process show
php easyswoole.php process kill --pid=12345
php easyswoole.php task show
php easyswoole.php task reload
php easyswoole.php crontab show
php easyswoole.php crontab stop --taskName=demo
```

各层级使用 --help 查看参数。运行管理通过 Bridge 3.x 组件访问已启动的实例，不重复执行应用 initialize。进程列表包含业务 Worker、Task、Crontab、Bridge 和自定义进程；master、manager 由 Swoole 管理，不接入框架进程登记和 process show/kill。心跳延迟用于观察事件循环被同步代码阻塞的情况。Task 业务投递直接使用 Task 组件。

管理协议第 3 版使用 Unix Socket 和长度前缀 JSON。外部工具可根据运行描述直接访问 `BaseService`，查询运行时数据或调用组件接口。`process kill`、`task reload` 和 `crontab reload` 由 CLI 在本机发送信号，需要相应的进程权限。应用命令使用组件的 `CommandInterface` 注册。升级前请先用旧版 CLI 停止旧服务，更新两端后重新启动。详见 [Bridge 通信与扩展](design.md#bridge-通信与扩展)。

内部管理入口在启动或重启期间允许暂不可用，收到错误后可稍后再次查询。变更请求发送后若未收到回复，结果标记为未知，不自动重试。server stop/reload 按运行描述记录的实际 PID 文件控制服务，Bridge 不可用时仍可使用。`server reload` 只重载原生 Worker。

`task reload` 和 `crontab reload` 默认向对应组件的所有登记进程发送 `SIGTERM`，加 `--force` 则发送 `SIGKILL`，可能中断正在执行的任务。命令逐项报告信号发送结果，随后返回。Task 重载期间可能暂时没有 Worker 接单，可用 `task show` 查看接单状态。

### 开发验证

```bash
composer validate --strict
composer check-platform-reqs
php vendor/bin/phpunit
php tests/Integration/run.php
```

集成脚本会创建临时项目，以独立进程启动服务及 CLI，验证 HTTP、Task、Crontab、自定义进程、心跳、Bridge 重启、守护模式和原始 request 接管。成功后清理临时项目，失败时保留日志目录。

## 其他信息

- QQ交流群
    - VIP群 579434607 （本群需要付费599元）
    - EasySwoole官方一群 633921431(已满)
    - EasySwoole官方二群 709134628(已满)
    - EasySwoole官方三群 932625047(已满)
    - EasySwoole官方四群 779897753(已满)
    - EasySwoole官方五群 853946743(已满)
    - EasySwoole官方六群 524475224

- 商业支持：
    - QQ 291323003
    - 邮箱：admin@fosuss.com
