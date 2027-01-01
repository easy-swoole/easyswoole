# EasySwoole 4.0 实现设计

本文对应 `4.x` 首版开发实现。版本目标、兼容范围和依赖约束见[设计提案](rfc.md)。

| 要查的问题 | 相关章节 |
| --- | --- |
| 从哪里进入代码，在哪个阶段注册扩展？ | [代码职责](#代码职责) · [Core 主流程与事件](#core-主流程与事件) · [配置阶段](#配置阶段) |
| 命令会加载哪些配置，支持哪些参数？ | [命令入口与初始化](#命令入口与初始化) · [命令清单](#命令清单) |
| 服务部署在哪里，如何停止或重启？ | [运行目录与实例](#运行目录与实例) · [命令与服务控制](#命令与服务控制) |
| 如何判断进程阻塞、换代或恢复接单？ | [进程登记与心跳](#进程登记与心跳) · [Task 与 Crontab](#task-与-crontab) |
| 如何注册管理命令，协议怎样传输数据？ | [Bridge 通信与扩展](#bridge-通信与扩展) · [帧格式与回复](#帧格式与回复) |
| 请求如何结束，命令怎样生成接口文档？ | [HTTP 请求与响应](#http-请求与响应) · [HTTP 示例与工具命令](#http-示例与工具命令) |
| 如何排查异常、查找回归用例？ | [日志与错误处理](#日志与错误处理) · [验证与当前状态](#验证与当前状态) |

## 代码职责

| 位置 | 主要职责 |
| --- | --- |
| [bin/easyswoole.php](bin/easyswoole.php) | 确定根目录、加载项目、处理本次 CLI 的交互开关并返回退出码 |
| [Core](src/Core.php) | 协调初始化、事件顺序、组件挂载与默认 HTTP 请求流程 |
| [ServerManager](src/ServerManager.php) | 创建主服务及附属监听，绑定最终事件列表并启动，原生启动调用结束后关闭实例锁句柄 |
| [Ability](src/Ability/) | 提供 `CommandRunner`、`Bridge`、`ProcessRegistry`、`TaskManager`、`Crontab` 的全局入口 |
| [Runtime](src/Runtime/) | 提供事件注册器、服务实例文件管理、Bridge 客户端和回复类型 |
| [Internal/Environment](src/Internal/Environment.php) | 入口清理缓存，启动与状态查询共用环境快照逻辑 |
| [Internal/Command](src/Internal/Command/) | 定义内置组命令，组织交互、服务控制和输出 |
| [Internal/Bridge](src/Internal/Bridge/) | `BaseService` 实现组件的命令接口，核对实例、查询运行时数据并转发组件接口 |
| [Internal/Http](src/Internal/Http/) | 提供使用框架默认控制器配置的 Dispatcher 单例 |
| [Resource](src/Resource/) | 安装模板、欢迎页与示例 404 页 |

PHP 类型导入、中文注释和英文命令提示的约定见 [AGENTS.md](AGENTS.md)。

## Core 主流程与事件

### 启动顺序

应用可以通过 `server start` 或直接调用 Core 启动服务。两条路径共用以下调用链。

```php
use EasySwoole\EasySwoole\Core;

Core::getInstance()->initialize($mode)->createServer()->start();
```

```text
首次获取 Core         加载 EasySwooleEvent.php
initialize()          固定运行模式 → 加载模式配置 → 用户 initialize
                      → 运行目录与默认文件路径 → 日志和错误处理
仅命令行启动           应用守护模式与用户设置，输出启动环境
createServer()        取得实例锁 → 清除旧运行描述 → 主 Server → 默认事件
                      → 用户 mainServerCreate → 登记组件进程 → 统一挂载
start()               命名进程 → 绑定最终事件 → 启动 Swoole
默认 onStart          原子发布运行描述
默认 onShutdown       按 runId 清理本次运行描述，继续持锁
原生 start() 返回     Swoole 已清理 PID 文件，ServerManager 关闭实例锁句柄
```

CLI 在加载 Composer 后、执行 `bootstrap.php` 前调用 `Environment::clearCache()`。直接启动时，Core 构造方法在加载事件文件前调用同一方法。方法通过局部静态变量确保一次启动只清理一次，按顺序调用可用的 `apc_clear_cache()` 和 `opcache_reset()`。

`runId` 在 fork 前生成。Worker 启动后登记自身。各组件按自己的生命周期建立状态。`Core::start()` 和装配后直接调用 `ServerManager::start()` 共用同一套锁释放逻辑。

### 运行模式与初始化

应用通过 `Core::getInstance()` 获取单例。运行模式由启动方确定，框架不在多个手工创建的 Core 对象之间同步状态。

- 命令行启动时，[CommandRunner](src/Ability/CommandRunner.php) 校验显式传入的 `--mode`，缺省使用 `dev`。模式名按原字符串传递，`0` 和 `00` 分别加载 `0.php` 和 `00.php`。
- 直接启动时，`runMode()` 和 `runMode(null)` 读取当前模式，初始值为 `dev`。初始化前可用 `runMode($mode)` 预设模式。`initialize()` 沿用当前值，`initialize($mode)` 传入字符串时覆盖预设值。
- `initialize()` 在调用 `loadEnv()` 前将实例的 `$hasInit` 设为 `true`。从这一刻起，任何模式写入（包括写入相同的值）及重复初始化都会抛出 `LogicException`。配置文件和应用初始化事件只能读取模式。

初始化失败时，已执行的配置脚本和应用回调可能留下副作用。Core 保留已选模式和初始化标记，重试需要启动新进程。若只需访问其他模式的运行实例，可使用[显式指定模式的 Bridge 客户端](#客户端如何定位服务)，无需重新初始化 Core。

### 配置阶段

| 时机 | 此时适合做什么 |
| --- | --- |
| `bootstrap.php` | 准备环境，注册 CLI 命令、Provider 或延迟工厂。此时尚未解析 `--mode` |
| `dev.php` 等模式文件 | 提供目录、监听地址、主服务和 Task 参数的默认值 |
| `EasySwooleEvent::initialize()` | 按模式调整目录、服务和 Dispatcher 配置，注册业务依赖 |
| `mainServerCreate(EventRegister $register)` | 配置 Task、注册 Crontab 任务和自定义进程，设置附属监听，追加或替换事件 |
| `onWorkerStart` | 执行 Worker 内的初始化，按需预热 Dispatcher |

用户 `initialize()` 执行时，`RUNNING_ROOT` 和 `EASYSWOOLE_ROOT` 已确定。此时通过 `Config::getInstance()->tempDir()` 和 `logDir()` 读取当前路径，两个方法都不会创建目录。例如，应用可以为每个模式使用独立的可写目录。

```php
public static function initialize()
{
    $config = Config::getInstance();
    $path = '/data/my-app/' . Core::getInstance()->runMode();
    $config->setConf('TEMP_DIR', $path . '/temp');
    $config->setConf('LOG.dir', $path . '/log');
}
```

事件返回后，Core 创建最终目录，把规范化的路径写回配置并定义 `EASYSWOOLE_TEMP_DIR`、`EASYSWOOLE_LOG_DIR`。显式设置的 `pid_file` 和 `log_file` 保持原值。一次 CLI 调用使用一个模式，目录常量在进程内固定。

`mainServerCreate()` 执行时主服务已经按配置创建，在这里修改主服务配置或再次调用主 Server 的 `set()` 属于错误用法，框架不会同步两处状态。[Bridge 命令](#注册自定义命令)可以更早注册。

### 事件与覆盖语义

框架和应用共用 [Runtime\EventRegister](src/Runtime/EventRegister.php)。框架在 `mainServerCreate()` 前登记默认回调。应用可以在该事件中或 `createServer()` 返回后调整列表。

- `add()` 在列表末尾追加回调，所有回调按登记顺序接收原始参数。
- `set()` 替换整个事件列表。例如替换 `onWorkerStart` 会一并替换默认进程登记与心跳。替换 `onRequest` 后由应用负责完整请求流程。

[ServerManager](src/ServerManager.php) 分别绑定主服务与附属监听的最终列表。事件白名单由常量生成，补充了 `beforeShutdown`、`beforeReload`、`afterReload`、`disconnect` 和 `beforeHandshakeResponse`。构造器不再接收 `allowKeys`，旧 `onTimer` 已移除。定时器通过 Swoole Timer API 注册。

### Core 方法索引

| 方法 | 可见性 | 职责 |
| --- | --- | --- |
| `__construct()` | public | 补版本、服务类型、双根目录和 PHAR 常量，加载事件文件。仅在 Phar 扩展可用时检测包环境 |
| `runMode()` | public | 读取当前模式，仅初始化前可写入 |
| `initialize()` | public | 固定模式并加载配置，执行用户初始化，再准备目录和安装错误处理。只允许调用一次 |
| `loadEnv()` | public | 调用 `Config::loadMode()` 加载全局配置，缺少模式文件时失败 |
| `sysDirectoryInit()` | private | 准备临时目录与日志目录，补充默认 PID 文件和 Swoole 日志路径 |
| `registerErrorHandler()` | private | 配置 Logger、Trigger、PHP 错误处理器与退出回调 |
| `createServer()` | public | 检查主服务配置、取得实例锁、清除旧运行描述、创建服务、安排事件和组件装配 |
| `registerDefaultCallBack()` | private | 登记运行描述、Worker 监控、manager 命名和默认 HTTP 回调 |
| `extraHandler()` | private | 登记 Task、Crontab、Bridge，统一挂载 |
| `start()` | public | 命名进程，将事件绑定和服务启动交给 ServerManager |
| `setProcessName()` | protected | 忽略空名称，跳过 Darwin、CYGWIN、WINNT，优先尝试 `cli_set_process_title()`，其次使用 `swoole_set_process_name()` |

框架拒绝原生 `MAIN_SERVER.SETTING.task_worker_num`，Task 进程数使用 `MAIN_SERVER.TASK.workerNum`。未知服务类型由 ServerManager 抛出 `InvalidArgumentException`。初始化或创建服务时抛出的异常向调用方传播，创建或装配失败时 Core 释放已取得的实例锁。

## 命令入口与初始化

### 项目入口和安装

[项目入口模板](src/Resource/easyswoole) 只引入 Composer 代理。入口和 `vendor/bin/easyswoole.php` 最终进入同一个[包内脚本](bin/easyswoole.php)，依赖升级即可更新执行逻辑。

```php
<?php

require __DIR__ . '/vendor/bin/easyswoole.php';
```

[InstallCommand](src/Internal/Command/DefaultCommand/InstallCommand.php) 读取运行根的 `composer.json`，缺失直接抛出 `RuntimeException`。缺少 `App\` 映射时补入 PSR-4 配置。安装生成入口、`dev.php`、`produce.php`、`bootstrap.php` 和 `EasySwooleEvent.php`。`--with-examples` 还会生成[HTTP 示例](#安装示例)。

生成的文件归项目维护。已有文件默认保留，仅在交互确认后覆盖。安装输出各文件的处理结果，尝试执行 `composer dump-autoload`。无法执行时提示手动运行，执行失败则报告安装未完成。

### 注册和执行顺序

```text
确定根目录并加载 Composer → 清理缓存 → 加载 bootstrap.php → 注册命令
→ 解析并校验输入 → 选择模式 → 按 runtime 决定是否初始化
→ 取已注册的实例或调用延迟工厂 → execute()
```

[CommandRunner](src/Ability/CommandRunner.php) 继承 Command 组件的 Application。构造时由 [DefaultCommandProvider](src/Internal/Command/DefaultCommandProvider.php) 通过 `CommandRegistry::add()` 直接注册六个内置命令。同一个 Runner 复用这些实例，管理命令在执行时按当前模式取得 Bridge 客户端。

项目可在 `bootstrap.php` 中通过 `CommandRunner::getInstance()->addProvider(...)` 注册组件命令。构造时依赖数据库等初始化资源的命令使用 `CommandRegistry::register($definition, $factory)`。帮助和输入校验失败都不会调用工厂。一次分发中的 `--watch` 刷新复用同一个实例。在同一进程再次分发需要初始化的命令时，Core 在读取第二份配置和调用命令工厂前拒绝执行，命令返回退出码 1。

`runtime` 元数据的优先级是动作、命令、默认 `true`。命令复用已绑定的 `mode`，缺省取 `dev`。自定义命令如需选择环境，应在定义中声明 `mode` 选项。

| 场景 | 应用初始化 | 创建 Server |
| --- | --- | --- |
| 帮助、输入校验失败、`install`、`runtime=false` | 跳过 | 否 |
| 普通业务命令、`http`、`server status/stop/reload`、`process`、`task`、`crontab` | 延迟工厂和 `--watch` 循环前执行一次 | 否 |
| `server start` | 执行一次 | 是 |
| `server restart` | 停止旧服务前执行一次 | 旧服务退出并释放实例锁后创建 |

例如，`server status --mode=produce` 和 `server start --mode=produce` 都先加载 `produce.php`，再执行应用的 `initialize()`。管理命令从最终目录读取 `.easyswoole/produce.json`。若应用初始化抛出异常，命令返回失败，后续查询和信号发送都不会执行。

### 参数和帮助

| 输入 | 处理结果 |
| --- | --- |
| 无参数或只有组名 | 分别显示命令列表或本组动作和选项 |
| 各层 `--help` | 检查未知选项，跳过必填和值校验。颜色和拼写建议由 Command 提供 |
| 显式 `--mode=` 或模式名仅含空白 | 初始化前报告 `mode cannot be empty`，退出码 2 |
| 显式 `--mode=0` | 加载 `0.php`，默认 PID 文件为 `0.pid`，默认应用日志为 `0.log_YYYYMM.log` |
| 指定了模式，但配置文件缺失 | `Config::loadMode()` 按双根目录规则查找后抛出异常，命令报告失败，退出码 1 |
| `--no-interaction` | 本次调用禁用交互。安装保留已有文件，需要选择目标时须显式传参，与 `--watch` 同用会失败 |

包内脚本只移除一次脚本名，识别 `--` 之前独立出现的 `--no-interaction`，然后传入 `Console(allowInteraction: false)`。`--` 后面的字面参数和选项值内的同名文本保留。该开关没有赋值形式。直接使用 PHP 调用时传入 Console 控制交互或 JSON 输出，目前没有全局 `--json` 选项。

## 运行目录与实例

### 路径归属

CLI 从 Composer 自动加载文件确定项目根目录。普通路径先用 `realpath()` 解析，`phar://` 路径保留包内形式。仓库内直接运行 bin 时默认使用仓库的 `vendor/autoload.php`。外部启动器可预定义两个根目录，程序化启动时，Core 默认使用当前工作目录作为普通项目的根目录。

| 文件或资源 | 定位规则 |
| --- | --- |
| 应用代码、控制器、DTO | `EASYSWOOLE_ROOT`，目录分离时为应用根的 `App/` 注册加载器 |
| `bootstrap.php` | 先应用根，再运行根，只加载首个存在的文件 |
| `{mode}.php`、`EasySwooleEvent.php` | 先运行根 `RUNNING_ROOT`，再应用根 `EASYSWOOLE_ROOT` |
| 安装生成文件和默认文档产物 | `RUNNING_ROOT` |
| 临时目录 | `Config::getInstance()->tempDir()` 读取 `TEMP_DIR`，默认 `RUNNING_ROOT/Temp`，去掉多余尾斜线 |
| PID 文件 | `MAIN_SERVER.SETTING.pid_file`，默认 `TEMP_DIR/{mode}.pid` |
| 日志 | `Config::getInstance()->logDir()` 读取 `LOG.dir`，默认 `RUNNING_ROOT/Log`。Swoole 的 `log_file` 默认位于该目录，文件名为 `{mode}.swoole.log` |
| 模板、欢迎页、示例 404 | 框架包内 `src/Resource/` |

只读项目可把 `TEMP_DIR`、`LOG.dir` 和文档产物指向外部可写目录。PHAR 部署保留包内应用根、包外运行根，源码检查和文档生成在打包前完成。

下面以 `SERVER_NAME=EasySwoole`、`mode=dev`、启用了 Task 和 Crontab 的项目为例。

```text
TEMP_DIR/
├── dev.pid
├── EasySwoole.dev.Bridge.sock
├── EasySwoole.dev.TaskWorker.0.sock
├── EasySwoole.dev.CrontabWorker.normal.sock
└── .easyswoole/
    ├── dev.json
    └── dev.instance.lock
```

每个项目使用独立的 `TEMP_DIR`。运行期间保持目录稳定，迁移前先停旧服务。Bridge Socket 的命名规则为 `{SERVER_NAME}.{mode}.Bridge.sock`。CLI 根据描述中记录的实际路径连接，服务名或 PID 配置后续变更不会改变旧实例的路径。

### 实例占用与文件锁

[RuntimeInstance](src/Runtime/RuntimeInstance.php) 接收 `EASYSWOOLE_TEMP_DIR` 和 Core 当前模式。应用初始化会准备临时目录和日志目录。查询已有实例时不会创建 `.easyswoole` 子目录、实例锁或运行描述。

| 文件 | 作用 | 释放或清理时机 |
| --- | --- | --- |
| `{mode}.instance.lock` | 同目录、同模式只能有一个运行实例。守护化和 fork 后子进程继承句柄 | 各进程只关闭自己的引用，最后一个引用关闭后锁释放 |
| `{mode}.json` | 默认 `onStart` 发布运行描述 | 默认 `onShutdown` 按 `runId` 清理。下次正式启动取得锁后清除残留描述。子进程换代不清理 |
| `pid_file` 指定的文件 | Swoole 写入供普通控制使用的 PID | Swoole 在正常退出时删除。CLI 不改写或删除此文件 |

普通启动用 `acquire()` 尝试非阻塞独占锁，占用中立即失败。`release()` 只关闭本进程的句柄，避免用 `LOCK_UN` 提前解除全服务共用的锁。`waitForRelease($timeout)` 通过 `isOccupied()` 只读轮询，观察到锁已释放时返回 `true`，超时返回 `false`。无法打开或探测锁文件时抛出异常。等待期间不创建锁文件，也不临时取得独占锁。

Core 在 `createServer()` 取得独占锁后立即调用 `clearPreviousDescription()`，删除残留的运行描述，无需解析旧 JSON。删除失败时中止启动并释放锁。单独调用 `acquire()`、重复启动取锁失败或管理命令等待锁释放均不删除描述。新实例从清理旧描述到 `onStart` 发布新描述期间，依赖该文件的命令应报告运行信息不可用。

装配成功后，Core 将同一个 `RuntimeInstance` 交给 ServerManager。正常退出时，用户追加的 `onShutdown` 仍在锁内执行，随后 Swoole 清理 PID 文件。`ServerManager::start()` 在 `finally` 中关闭句柄，事件绑定或启动抛出异常时也会释放。应用用 `set()` 接管启动或退出事件时自行负责相应的描述文件操作，锁的释放时机保持不变。

**强杀后，只要最后一个持锁句柄关闭，就能再次启动。** 系统会回收已退出进程的句柄。残留的锁文件、JSON 和 PID 文件可保留排查，直接执行 `server start` 即可重新取锁并发布新描述。若仍有子进程持锁，新实例会被拒绝。

### 运行描述

运行描述保存在 `TEMP_DIR/.easyswoole/{mode}.json`。以外部目录 `/data/demo`、自定义 PID 文件为例。

```json
{
  "runId": "c26dc715f5e34ed3af94ac98b2d47180",
  "protocolVersion": 3,
  "masterPid": 18342,
  "pidFile": "/data/demo/custom.pid",
  "socketPath": "/data/demo/EasySwoole.dev.Bridge.sock"
}
```

`runId` 标识一次完整启动，子进程换代保持不变。`protocolVersion` 标识 [Bridge 通信](#帧格式与回复)。本地控制使用 `pidFile`，Bridge 客户端使用 `socketPath`。描述文件的存在本身不能证明服务存活或管理进程已经就绪。

`masterPid` 记录执行 `onStart` 的进程，供诊断使用。BASE 模式下 `onStart` 可能在 Worker 0 执行，`onShutdown` 在 manager 执行，PID 文件也可能指向 manager。因此清理只比较 `runId`，普通控制只使用 PID 文件里的值。

发布和清理均在实例独占期间执行。`publish()` 写同目录临时文件，再原子替换描述，读端无需加锁。新建描述目录使用 `0700`，描述文件使用 `0600`。Bridge Socket 沿用进程 `umask` 与部署目录权限。

## 进程登记与心跳

### 全局 Registry 与组件装配

[Ability\ProcessRegistry](src/Ability/ProcessRegistry.php) 继承 Process 组件的注册器，父进程首次调用 `getInstance()` 时创建共享表。若应用没有登记自定义进程，Core 在 `extraHandler()` 中取得注册器。fork 后各进程访问同一份运行记录。独立 CLI 通过 Bridge 查询服务端的表。

| 想要的数据 | 对应接口 | 可见范围 |
| --- | --- | --- |
| 自定义进程对象 | `getProcess()`、`getProcessList()` | 启动前登记的定义，包括组件进程 |
| 实际进程状态 | `getProcessInfo()`、`getProcessInfoList()` | 原生业务 Worker、Task、Crontab、Bridge 和用户进程的共享记录 |
| 任务是否接单、何时再次调度 | Task 的 `status()`、Crontab 的 `schedulerTable()` | 各组件维护的业务状态 |

应用在 `mainServerCreate()` 中调用 `ProcessRegistry::getInstance()->addProcess($process)`。事件返回后，Core 的 `extraHandler()` 按下列顺序装配。

1. Task 和 Crontab 分别调用 `attachRegistry($registry)`，创建内部进程并登记。无 Job 时 Crontab 跳过登记。
2. Core 调用 `Bridge::getInstance()->attachRegistry($registry, $instance)`。门面注册 `BaseService`，由 Bridge 组件登记进程，返回实际监听路径供 Core 发布。
3. `attachToServer($server)` 一次挂载所有自定义进程，此后关闭自定义定义登记。原生 Worker 仍可在启动时调用 `registerCurrent()`。

组件成功接入后禁止重复登记。若中途抛出异常，已加入的部分定义可能仍在内存中。框架终止本次启动，修正后用新进程启动。独立使用组件时，由宿主传入普通注册器，再选择挂载到 Server 或使用 `ProcessSupervisor`。

### 原生 Worker 的心跳

| 阶段 | 默认回调的工作 |
| --- | --- |
| `onWorkerStart` | 命名、重置内存峰值、登记当前 PID，完成首次心跳后创建定时器 |
| 心跳采样 | 采用 `ProcessReporter::HEARTBEAT_INTERVAL_MS`，当前间隔 100 毫秒。`heartBeat()` 返回 `false` 时停止相应定时器 |
| 定时器创建失败 | 记录警告，继续后续用户回调 |
| `onWorkerStop`、`onWorkerExit` | 仅清理自身定时器并关闭 Reporter |
| PHP 退出 | 调用 Reporter 的幂等 `shutdown()` |

Reporter 和定时器 ID 是回调共享的局部变量，每个 Worker 独立持有。首次心跳早于追加的用户回调，因此启动回调中的同步阻塞也可观测。master、manager 由 Swoole 管理，不安装 Reporter。manager 的默认启动回调只负责命名。

### 状态字段与进程身份

| 字段 | 含义 |
| --- | --- |
| `processId`、`generation`、`pid`、`parentPid` | 逻辑 ID、代次、当前 PID 和父 PID。每个 ID 只保留最新代次 |
| `processName`、`processGroup` | 展示名称和分组。Task 使用 Worker 名称作为 ID，Crontab 的 ID 在父进程生成，应读取实际记录 |
| `component` | `processInfo` 根据登记的进程对象类型补充。Task Worker 为 `task`，Crontab Scheduler 和各类 Crontab Worker 为 `crontab`，其余为 `null` |
| `registeredAt`、`shutdownAt`、`lastHeartbeatAt`、`maxHeartbeatDelayAt` | 毫秒时间戳 |
| `lastHeartbeatDelayMs`、`maxHeartbeatDelayMs` | 超出采样间隔的最近和最大延迟，单位为毫秒 |
| `memoryUsage`、`memoryPeakUsage` | 字节 |
| Task 的 `startUpTime`、Crontab 执行和错误时间 | 秒级时间戳 |

`process show` 对尚未采样的值显示 `-`。心跳延迟反映事件循环的调度情况，可用于发现同步阻塞。`shutdownAt` 只表示 Reporter 已上报关闭，Task 此时仍可能在处理剩余任务。

[ProcessCommand](src/Internal/Command/DefaultCommand/ProcessCommand.php) 通过 `processInfo` 读取进程快照。显式指定筛选条件时直接处理该快照。交互确认后，CLI 使用原 `runId` 再查一次，按 `processId` 逐项核对 `generation` 和 `pid`。任一目标缺失或已换代，整批取消。核对与系统调用之间仍可能发生进程退出或 PID 复用。

[ProcessControlService](src/Internal/Command/ProcessControlService.php) 封装本机 PID 探测与信号发送，无需 Bridge 或 Console。批量终止先检查全部目标 PID，再按 PID 去重，分别记录发送结果。默认发送 `SIGTERM`，`--force` 发送 `SIGKILL`。选中 Bridge 时，CLI 已收到完整快照，可以直接发送信号。[ServerControlService](src/Internal/Command/ServerControlService.php) 复用同一套系统调用，自行处理 PID 文件、服务停止顺序和等待。

## 命令与服务控制

### 命令清单

下表省略 `php easyswoole.php` 前缀。除 `install` 外，所有内置动作都支持 `--mode`，默认 `dev`。每组命令在 `definition()` 中集中声明动作，在 `execute()` 中通过 `Input::action()` 分发。

| 命令 | 其他选项 | 行为 |
| --- | --- | --- |
| `install` | `--with-examples` | [安装项目文件](#项目入口和安装) |
| `server start` | `--d` | 加载应用并启动 |
| `server stop` | `--force`、`--timeout` | 普通停止等待受控 PID 退出和实例锁释放，强杀只报告逐 PID 结果 |
| `server restart` | `--d`、`--force`、`--timeout` | 等旧实例释放占用锁后启动，默认守护运行 |
| `server reload` | 无 | 只重载原生 Worker |
| `server status` | `--watch` | 查询运行环境和 Swoole 统计 |
| `process show` | `--watch` | 按组展示 Registry 的运行记录 |
| `process kill` | `--pid`、`--group`、`--name`、`--force` | CLI 选择已登记目标并在本机发送信号 |
| `task show` | `--watch` | 查询接单状态、运行数、本代计数及启动时间 |
| `task reload` | `--force` | CLI 向已登记的 [Task Worker](#task-投递与重载) 批量发送信号 |
| `crontab show` | `--watch` | 查看规则、暂停状态、次数、执行时间和错误 |
| `crontab stop`、`resume`、`runJobNow` | `--taskName` | 指定任务或交互选择 |
| `crontab stopAll`、`resumeAll` | 无 | 暂停或恢复全部调度 |
| `crontab setCrontabRule` | `--taskName`、`--taskRule` 均必填且非空 | 由组件校验并更新规则 |
| `crontab reload` | `--force` | CLI 向已登记的 Crontab 进程发送信号 |
| `http check` | 无 | 检查声明，不生成文件 |
| `http build-doc` | `--output` | 先检查，再[生成 HTML](#声明检查与文档生成) |

### 选择、确认与刷新

- `process kill` 对 PID、组名和名称精确匹配，多个条件取并集。未提供筛选条件时，命令提供多选和确认。Crontab 的 `stop`、`resume`、`runJobNow` 在省略任务名时采用同样的交互。
- 显式指定目标时直接执行。交互确认默认否，非法输入重新询问，取消或 EOF 不提交。多选提交真实目标，批量操作保留逐项结果，部分失败不回滚。

`--watch` 不带值时每 2 秒查询一次，显式间隔须大于零。普通查询保留详情，实时视图用 `TableView` 展示完整快照，每条记录占一行。

| 命令 | 实时视图 |
| --- | --- |
| `server status` | 先展示 Runtime 指标，再展示 Environment 配置 |
| `process show` | PID、进程名、上报状态、内存、心跳距今时间、最近和最大延迟。名称省略当前服务的 `{SERVER_NAME}.{mode}.` 前缀，时间单位为毫秒 |
| `task show` | PID、Worker 下标、接单状态、运行数、成功数、失败数和启动时间 |
| `crontab show` | 任务名、运行状态、次数、上次和下次执行时间 |

超出一屏时，Command 固定表头并提示当前范围。↑ / ↓ 逐行滚动，PgUp / PgDn 翻屏，Home / End 跳到首尾。翻屏和缩放只重绘快照。定时刷新保留浏览位置，记录减少时自动调整。按 q、Esc 或 Ctrl+C 退出并恢复终端。

第三方命令可继续用 `metadata('watch', true)` 展示文本，也可传入闭包。查询成功时，`CommandRunner` 优先显示 `message`，例如空列表提示。`message` 为 `null` 时，闭包接收 `data` 并返回文本或视图。查询失败时结束刷新，退出终端会话后输出错误。成功退出时保留最后一次查询的原始数据。

启动、普通状态和实时表格共用 `Utility::statusRows()`。它将 `package_eof` 字符串、含 NUL 或非 UTF-8 的字符串显示为 `0x` 加大写十六进制。其他控制字符在输出时清洗，普通状态用 `Text::width()` 对齐中英文。

### 启动参数与用户身份

[ServerCommand](src/Internal/Command/DefaultCommand/ServerCommand.php) 按本次输入选择守护模式。程序化启动直接使用调用者提供的配置。

| 输入 | `server start` | `server restart` |
| --- | --- | --- |
| 省略 `--d` | 保留配置的 `daemonize` | 默认守护运行 |
| `--d` 或 `--d=true` | 守护运行 | 守护运行 |
| `--d=false` | 前台运行 | 前台运行 |

已配置 `MAIN_SERVER.SETTING.user` 时沿用该值。否则按 `posix_geteuid()` 和 `posix_getpwuid()` 查找用户名，找到才写入配置。缺少映射时沿用进程身份，启动输出和服务端环境快照显示数字 UID。

### 普通停止与原生重载

普通 `stop`、`reload` 和 `restart` 的停止阶段使用同一条本地控制路径，无需连接 Bridge。

1. [ServerCommand](src/Internal/Command/DefaultCommand/ServerCommand.php) 使用初始化后的 `EASYSWOOLE_TEMP_DIR` 和 Core 当前模式读取运行描述。
2. `isOccupied()` 只读打开已有实例锁，以 `LOCK_SH | LOCK_NB` 探测。取得共享锁说明当前没有独占者，立即关闭句柄并拒绝操作。只有明确的锁冲突才允许继续，打开或探测失败直接报错。
3. [ServerControlService](src/Internal/Command/ServerControlService.php) 按描述中的 `pidFile` 读取正整数 PID。文件缺失或 PID 无效时不发送信号。

占用检查可排除旧实例完全退出后遗留的 PID。若仍有进程继承锁句柄，或检查后目标发生变化，单凭文件锁无法确认进程身份。

- `server stop` 发送 `SIGTERM` 前发现目标进程已不存在时返回错误。发送成功后，ServerControlService 等待该 PID 退出，再由 ServerCommand 调用 `RuntimeInstance::waitForRelease()` 等待实例锁释放。两项均满足才返回成功。CLI 不修改 PID 文件。
- `server reload` 发送 `SIGUSR1`，只重载原生 Worker。Task、Crontab 各自有重载命令，父进程配置变更需要完整重启。

普通 `stop` 和 `restart` 使用同一停止流程，PID 等待和实例锁等待共用一次超时预算。超时返回退出码 1，不会自动强杀或启动新实例。

| 超时阶段 | CLI 提示 |
| --- | --- |
| PID 仍存在 | 提示服务可能仍在关闭，给出依赖 Bridge 的 `server stop --force` 命令。仅在用户显式指定 `--mode` 时附上该参数 |
| PID 已退出，实例锁仍被占用 | 提示可能仍有进程未退出，给出带实际锁文件路径的 `lsof` 命令 |
| 强制重启发送快照信号后，实例锁仍被占用 | 提示锁仍被占用并给出相同的排查命令，不声称目标进程已退出 |

框架只展示排查命令，不依赖或执行 `lsof`。它列出打开锁文件的进程，其中可能包含未持锁的进程。框架不据此发送信号。子进程也可能主动关闭句柄或在 exec 时释放句柄，因此锁释放不保证所有子进程都已退出。

普通 `server stop` 和 `server reload` 使用 `posix_kill($pid, 0)` 检查进程，失败立即读取 `posix_get_last_error()`。只有 `ESRCH` 表示不存在。`EPERM` 表示存在但无权发信号，其他错误直接报告。

### 快照强杀

`server stop --force` 和 `server restart --force` 共用同一流程。**Bridge 只取快照，发信号的是执行命令的 CLI 进程。**

1. CLI 按当前目录和模式读取运行描述，把 `runId` 作为 `expectedRunId` 调用 `serverProcessPids`。Bridge 不可用或查询失败时直接终止，CLI 不会改用 PID 文件单独强杀 master。
2. Bridge 通过 Swoole 的 `getMasterPid()` 和 `getManagerPid()` 获取两个管理进程的 PID，通过 `array_column($registry->getProcessInfoList(), 'pid')` 提取业务 PID 列表。完整进程信息仍通过 `processInfo` 查询。
3. [ServerControlService::forceStop()](src/Internal/Command/ServerControlService.php) 在去重前检查全部 PID。列表缺失或任一 PID 不是整数时，整次操作失败，不发送信号。校验通过后去重，跳过 0 和负值，兼容 BASE 模式没有独立 manager 的情况。
4. CLI 按 manager、Registry 当前 PID、master 的顺序发送 `SIGKILL`。先处理 manager 可减少业务进程被拉起的机会。开始发送后逐项记录结果，某一项失败仍继续处理其余目标。存在失败项时退出码为 1，否则为 0。

`serverProcessPids` 返回的 `data` 示例

```php
[
    'masterPid' => 1000,
    'managerPid' => 1001,
    'pids' => [1002, 1003, 1004, 1005],
]
```

| 结果 | 单项状态 | 回执 |
| --- | --- | --- |
| 发送成功 | `ok` | `SIGKILL sent` |
| `ESRCH` | `ok` | `process already exited` |
| 其他错误 | `error` | `cannot send SIGKILL` 和 POSIX 原因 |

`stop --force` 的 `--timeout` 只限制快照请求。命令不等待退出，也不清除 PID 文件或运行描述。回执中的 `process exit is not confirmed` 提醒操作者自行核查。快照可能遗漏未登记、重载中的旧代次或操作期间新建的进程。

### 完整重启

```text
命令中间件执行 initialize(mode) → 定位旧实例
    普通重启 → 发送 SIGTERM → 等待受控 PID 退出
    强制重启 → 取得 Bridge 快照 → 按快照发送 SIGKILL
→ 只读等待实例锁释放 → 复用当前应用配置 → createServer() 正式取锁 → start()
```

`server restart` 默认使用 `dev`，其他模式需显式传入，如 `--mode=produce`。`stop` 和 `restart` 的 `--timeout` 默认 15 秒，接受大于零的有限秒数，支持小数。普通重启复用完整的普通停止流程，成功后直接进入启动流程。强制重启在快照强杀成功后，用剩余预算等待实例锁释放。应用初始化和新服务启动均不占用这段预算。

初始化失败时，旧实例保持运行。运行描述缺失、普通停止缺少 PID 文件、快照失败、部分信号发送失败或等待超时，都会终止重启。旧实例退出后，若创建新服务或 `mainServerCreate()` 失败，异常直接返回，旧实例不会自动恢复。并行运维由调用方协调。

## Task 与 Crontab

[TaskManager](src/Ability/TaskManager.php) 和 [Crontab](src/Ability/Crontab.php) 继承组件实现并提供 `getInstance()`。两者统一设置 `EASYSWOOLE_TEMP_DIR`、`{SERVER_NAME}.{mode}` 和转交给 Trigger 的异常回调。Task 还读取 `MAIN_SERVER.TASK`。

在 `initialize()` 中可修改 `MAIN_SERVER.TASK` 配置。两个组件的构造函数都依赖最终目录常量，所以项目在 `mainServerCreate()` 中首次获取组件实例，设置回调、登记允许投递的 Task 或注册 Job。父进程在 fork 前准备共享表和 Task ID 计数器，Core 负责[最终挂载](#全局-registry-与组件装配)。CLI 从 Bridge 获取数据，无需创建组件共享表。

### Task 投递与重载

业务调用 `sync()`、`async()` 直接进入 Task 组件。`task show` 通过 Bridge 的 `taskStatus` 查询。Bridge 原样返回 `TaskManager::status()`，保留 Worker 索引和组件字段，不读取 Registry。CLI 展示 `pid`、`startUpTime`、`accepting`、`running`、`success` 和 `fail`。成功与失败次数只统计当前这一代，换代后重新计算。需要 `processId` 或 `generation` 时查询 `processInfo`。

[TaskCommand](src/Internal/Command/DefaultCommand/TaskCommand.php) 与 Crontab 命令共用 [reloadComponent()](src/Internal/Command/DefaultCommand/ControlsProcesses.php)。`task reload` 只查询一次 `processInfo`，选取所有 `component=task` 的登记进程，包括尚未接单的 Worker。没有匹配进程时命令返回失败。

CLI 默认发送 `SIGTERM`，指定 `--force` 时发送 `SIGKILL`。命令逐项报告发送结果后返回，不轮询 Task 状态，也不等待旧进程退出或新进程接单。宿主负责重新拉起进程。批量重载期间可能暂时没有可接单的 Worker，强制重载还可能中断正在执行的任务。

### Crontab 调度与立即执行

没有 Job 时不登记 Crontab 进程。有 Job 时登记一个 Scheduler、一个普通 Worker，以及每个特权 Job 各自的 Worker。Scheduler 启动后建立 Job 记录，因此服务刚启动时查询结果可能为空或不完整。

| CLI 操作 | Bridge 动作 | 组件调用或数据来源 |
| --- | --- | --- |
| `show` | `crontabInfo` | `schedulerTable()`，过滤内部标记 `needRestJobTimer` |
| `stop`、`resume` | `stopCrontabRule`、`resumeCrontabRule` | `stop()`、`resume()` |
| `stopAll`、`resumeAll` | `stopAllCrontabRule`、`resumeAllCrontabRule` | `stopAll()`、`resumeAll()` |
| `setCrontabRule` | `setCrontabRule` | `resetJobRule()` 负责校验表达式和更新规则 |
| `runJobNow` | `runCrontabJobNow` | `rightNow()` 等待本次 Job 执行回复 |
| `reload` | `processInfo` | CLI 选择 `component=crontab` 的进程并在本机发送信号 |

暂停只影响后续调度。正在执行的 Job 会继续运行，用户仍能手动执行。Scheduler 换代沿用同一服务共享表中的暂停状态、动态规则、次数及错误记录。完整服务重启重新准备共享资源。

#### 单项调用与交互多选

[CrontabCommand](src/Internal/Command/DefaultCommand/CrontabCommand.php) 调用 `stopCrontabRule`、`resumeCrontabRule`、`runCrontabJobNow` 时，每个请求只带一个 `taskName`。显式指定 `--taskName=demo` 时直接调用。外部工具也使用相同参数。

```php
use EasySwoole\EasySwoole\Ability\Bridge;

$client = Bridge::getInstance()->client();
$reply = $client->call('stopCrontabRule', ['taskName' => 'demo']);
```

交互多选由 CLI 编排。

1. 从 `crontabInfo` 获取任务列表。用户确认后，带上原 `runId` 刷新一次快照，比较所选任务的 `taskRule` 和 `isStop`。已消失或状态已变的任务记为 `error` 并跳过。快照比较与实际操作之间没有加锁。
2. 按选择顺序逐项请求，每次携带相同的 `expectedRunId`。Bridge 只转发单次调用，通过 `code` 和 `message` 返回结果。组件拒绝非法规则或找不到任务时返回 `error`。
3. 每个 `runJobNow` 请求独享 7 秒预算。组件等待执行回复超时返回 `unknown`，已开始的 Job 可能继续运行。收到明确的单项回复后可以继续下一项。若 Bridge 通信中断或实例更换，CLI 保留已收到的结果并停止提交。任何情况都不自动重发变更。
4. 命令结果的 `data` 按任务名索引，每项含 `code` 和 `message`。存在 `error` 或 `unknown` 时退出码为 1。显式指定任务时直接显示消息，交互选择时逐行显示任务名和消息。

`stopAllCrontabRule` 和 `resumeAllCrontabRule` 各转发一次组件的全量操作。`setCrontabRule` 接收 `taskName` 和 `taskRule`。

## Bridge 通信与扩展

[Ability\Bridge](src/Ability/Bridge.php) 在单例中持有服务端的 `EasySwoole\Bridge\Bridge`。构造时只准备组件和命令容器。`mainServerCreate()` 结束后，框架使用最终的服务名、模式和运行目录配置监听路径，接入 Trigger 并登记内置命令。组件通过同一份 ProcessRegistry 登记进程，进程 ID、名称和组均为 `{SERVER_NAME}.{mode}.Bridge`。服务启动不等待 Bridge 监听就绪。

```text
框架命令 → Ability\Bridge → BridgeClient → 组件客户端 ─┐
外部工具 → 读取运行描述 → Unix Socket ───────────────┤
                                                    ↓
                                       组件 CommandContainer
                                       ├─ BaseService 管理动作
                                       └─ 应用命令
```

### 注册自定义命令

原有 `Bridge::register()` 和 `dispatch()` 已移除。应用在 `bootstrap.php`、`initialize()` 或 `mainServerCreate()` 登记实现组件 `CommandInterface` 的命令。命令名按 ASCII 字母忽略大小写，组件允许后注册的同名命令覆盖旧命令。框架保留 `BaseService`，挂载时发现同名命令即报错。

```php
use EasySwoole\Bridge\CommandInterface;
use EasySwoole\Bridge\Package;
use EasySwoole\EasySwoole\Ability\Bridge;

final class AppStatus implements CommandInterface
{
    public function commandName(): string
    {
        return 'AppStatus';
    }

    public function exec(Package $request, Package $responsePackage): void
    {
        $responsePackage->args = [
            'scope' => $request->args['scope'] ?? 'all',
            'tempDir' => EASYSWOOLE_TEMP_DIR,
        ];
    }
}

Bridge::getInstance()->getCommandContainer()->set(new AppStatus());
```

命令对象随 fork 继承。在进程内多个协程可同时调用同一对象，请求数据保存在局部变量中，连接资源在执行进程获取。启动后修改父进程容器不会同步到子进程。应用命令自行约定参数、返回值和实例校验。

### 客户端如何定位服务

| 调用方式 | 所需上下文 | 目标来源 |
|---|---|---|
| `Bridge::getInstance()->client()` | 应用已初始化 | `EASYSWOOLE_TEMP_DIR` 和 Core 当前模式 |
| `Bridge::getInstance()->client('produce')` | 已定义两个根目录 | 独立 Config 仅读取 `produce.php`，不执行应用事件 |
| `new BridgeClient($tempDir, $mode)` | 已加载 Composer | 调用者直接指定目录和模式 |

[BridgeClient](src/Runtime/BridgeClient.php) 固定目录与模式。每次调用重新读取同一份运行描述中的 `socketPath` 和 `runId`，为本次操作单独创建组件客户端。跨模式调用不修改服务端配置。`--watch` 可跨完整重启找到新实例，也无需逐帧初始化应用。若实际目录依赖初始化事件，请使用无参数入口或直接指定实际目录。

```php
use EasySwoole\EasySwoole\Runtime\BridgeClient;

$client = new BridgeClient('/data/my-project-runtime', 'produce');
$reply = $client->call('processInfo'); // 框架 BridgeReply
$package = $client->callCommand('AppStatus', ['scope' => 'cache']); // 组件 Package
```

先查询再变更时，把快照的 `runId` 作为 `expectedRunId` 传入 `call()`。服务端按本次启动的标识核对。业务字段放在 `arguments` 内，避免与实例标识和截止时间冲突。

### 内置动作与调用方职责

[BaseService](src/Internal/Bridge/BaseService.php) 提供运行时数据并转发组件已有的操作接口。命令选择目标、编排调用、发送本地信号和展示结果。组件管理各自的业务状态及生命周期。新增管理命令优先复用查询，只有需要新增运行时数据或转发组件能力时才扩展内置动作。

| 动作 | 行为 |
| --- | --- |
| `serverStatus` | 返回 `env` 环境快照与 `runtime` 原生统计 |
| `serverProcessPids` | 返回[强杀快照](#快照强杀)中的 `masterPid`、`managerPid` 和 `pids`，由 CLI 发送信号 |
| `processInfo` | 返回 Registry 当前运行记录和组件归属，保留 `processId` 索引 |
| `taskStatus` | [直接返回 Task 组件状态](#task-投递与重载) |
| Crontab 相关动作 | [调度操作与立即执行](#crontab-调度与立即执行) |

外部运维工具和 CLI 使用相同的查询接口。涉及进程控制时，调用方必须能在相同 PID 命名空间中访问目标，并有发送信号的权限。Socket 访问权限只允许调用已注册的命令。框架内置服务不接收进程终止、退出确认或组件重载请求。

### 帧格式与回复

管理协议第 3 版使用 `easyswoole/bridge:^3.0.1` 的标准帧。第 2 版使用 PHP 序列化，两端不兼容。升级前先用旧版本停止服务，升级后重新启动。原 `BRIDGE.maxPacketSize` 和运行描述中的包长字段已移除。组件校验 Socket 路径最长 103 字节，按块收取正文，JSON 编解码仍需要完整数据。

外部运维工具读取 `TEMP_DIR/.easyswoole/{mode}.json`，核对 `protocolVersion` 为 3，连接其中的 `socketPath`。每个连接传输一次请求与回复。双向都是四字节无符号大端整数 N 加 N 字节 UTF-8 JSON，长度不包含头。循环读写直到收齐帧，设置有限超时。通过目录和 Socket 权限限制管理访问，`runId` 只区分实例，不能用于身份认证。

下面的查询使用运行描述中的实例标识。

```json
{"command":"BaseService","args":{"runId":"c26dc715f5e34ed3af94ac98b2d47180","action":"processInfo","arguments":{}}}
```

当登记表为空时，回复示例如下。

```json
{"status":"SUCCESS","msg":null,"args":{"runId":"c26dc715f5e34ed3af94ac98b2d47180","code":"ok","message":null,"data":[]}}
```

先检查组件 `status`。只有 `SUCCESS` 表示命令完成分发，再检查 `args.runId` 与 `args.code`。业务结果为 `ok`、`error` 或 `unknown`。框架将 `args` 转为 [BridgeReply](src/Runtime/BridgeReply.php)，`data` 接受数组、字符串或 `null`。只有命令层构造 `CommandResult` 并决定退出码和展示格式。

`serverStatus` 和服务启动共用 [Environment::snapshot()](src/Internal/Environment.php)。快照把直接配置的闭包描述为 `Closure`。分隔符 `package_eof` 的原始字节只在传输时编码，例如 `0xAA55` 以 `{"base64":"qlU="}` 传输，PHP 管理客户端恢复原值。其他二进制数据由自定义命令约定编码。

### 超时与错误

`BridgeClient` 复用当前协程，必要时创建调度器。读取描述、调度和组件调用共用一次单调时钟预算，默认 3 秒。请求可在 `args.expiresAt` 携带 Unix 秒数形式的绝对截止时间，支持小数。PHP 管理客户端自动填写。服务端在分发前拒绝已过期请求。超时不能撤销已执行的操作。组件独立限制每次读写的时间。

| 情况 | 处理 |
|---|---|
| 定位、连接、发送失败或组件找不到命令 | 报告调用错误 |
| 实例已更换、请求过期、内置动作不存在 | 返回业务失败，不执行操作 |
| 命令处理抛出异常 | 组件清空响应数据并调用 Trigger。未处理的异常继续外抛，监听等生命周期异常由 Process 组件处理 |
| 请求发出后断连、响应不可解析或无法确认执行结果 | 报告结果未知，不自动重发或切换到本地信号 |

## HTTP 请求与响应

### Dispatcher 配置与初始化

[框架 Dispatcher](src/Internal/Http/Dispatcher.php) 持有 HTTP 组件的 `DispatcherConfig`。在 `EasySwooleEvent::initialize()` 中修改 `Dispatcher::getInstance()->getConfig()`，服务和 HTTP 命令就能读取同一套配置。

| 配置 | 默认行为 |
| --- | --- |
| `namespacePrefix` | `App\HttpController`，默认 Router 为该命名空间下的 `Router` |
| `controllerDir` | 为空时运行服务使用 Composer 自动加载，命令扫描使用 `EASYSWOOLE_ROOT/App/HttpController` |
| `maxDepth` | 沿用 HTTP 组件默认值 5 |
| 路由匹配 | 先匹配 Router，未命中时按控制器路径解析 |

HTTP 组件在首次实际调用 `dispatch()` 时初始化 Router 和路由匹配器，并协调并发初始化。接管原始 `onRequest` 或在请求钩子提前中断时，框架跳过这次分发。应用若要预热，可在 `mainServerCreate()` 中追加 `onWorkerStart`，在协程中调用 `Dispatcher::getInstance()->initialize()`。

分发器可以共享路由与定义信息。请求数据、响应对象、控制器、绑定后的 DTO 以及当前用户等状态各自属于当次请求。仅在 Worker 内加载的代码可随 Worker 重载更新，父进程已经加载的配置需完整重启。

### 默认请求顺序

HTTP 与 WebSocket 服务的默认 `onRequest` 回调位于 [Core](src/Core.php)。三个 DI 钩子在启动阶段注册，每个 Worker 在首次请求时读取并缓存，包括未注册的 `null`。运行期间替换 DI 值不会刷新这份缓存。

| 顺序 | 操作 | 发生中断时 |
| --- | --- | --- |
| 1 | 创建 `Request`、`Response`，读取钩子 | 构造或读取失败时用原生响应发送 500 和 `Internal Server Error`，再向 Trigger 上报。跳过所有钩子及后续步骤 |
| 2 | 调用 `HTTP_GLOBAL_ON_REQUEST` | 返回 `false` 时跳到第 4 步。抛错时进入异常处理，跳过第 3、4 步 |
| 3 | `Dispatcher::dispatch()` | 异常传出分发器时进入异常处理，跳过第 4 步 |
| 4 | 调用 `HTTP_GLOBAL_AFTER_REQUEST` | 抛错时进入异常处理，不重复调用 |
| 5 | 在 `finally` 中检查响应状态，按需调用 `send()` | 提交失败交给 Trigger 上报，不重试或补发 |

Dispatcher 将路由参数写入请求。注解组件处理 `#[OnRequest]`、`onRequest()`、参数绑定和 API 执行。HTTP 控制器负责自身的 `onException()` 和 `afterAction()`。如果控制器或分发器已处理异常并正常返回，入口继续执行第 4 步。全局结束钩子属于业务流程，必须释放的资源应由持有者在自己的 `finally` 中清理。

### 异常与提交

第 2 至第 4 步共用一段 `try/catch`。异常传到请求入口时，框架按是否注册 `HTTP_EXCEPTION_HANDLER` 选择一条处理路径。

- **应用接管时**，入口调用一次 `$exceptionHandler($error, $request, $response)`。应用负责响应内容和异常上报。处理器重抛原异常或抛出新异常时，入口不再调用默认处理或将该异常转交 Trigger。
- **未注册处理器时**，入口先调用 `Response::reset()`。重置成功才设置 HTTP 500 并写入 `Internal Server Error`。无论能否重置，都将原异常交给 Trigger 上报。这样即使上报失败，可重置的响应也已准备好通用错误内容。

`end()` 标记逻辑结束，`send()` 执行实际提交。默认异常处理和最终提交按响应进度执行。

| 响应进度 | 处理方式 |
| --- | --- |
| 尚可重置，包括已启用分块但尚未写入 | 清除原正文、待发送文件及业务响应头，包括 Cookie 和 CORS，提交通用 500 |
| 已逻辑结束 | 保留已经准备的内容，提交原响应 |
| 已开始分块 | 保留已发内容，只结束输出 |
| 已实际提交或 `detach` | 跳过最终提交 |

自定义处理器或上报过程中的 Trigger、Logger 抛出异常时，入口仍执行第 5 步，随后异常继续向外传播。异常逃出请求回调可能导致 Worker 退出。自定义处理器若未清理已有响应就抛错，客户端可能收到原状态码、部分正文或待发送文件。需要替换响应时，应用可在处理器中先调用 `reset()` 并检查返回值。

入口最多安排一次最终提交，不预检原生 `isWritable()`。`send()` 返回 `false` 或抛出异常时，入口将这次提交失败单独交给 Trigger 上报，不再调用用户异常处理器。上报本身抛出的异常同样向外传播。

## HTTP 示例与工具命令

### 安装示例

`install --with-examples` 生成的文件展示了路由、控制器和文档之间的对应关系。

| 文件 | 示例行为 |
| --- | --- |
| [Router 模板](src/Resource/Http/Router._php) | 实现 `RouterInterface::initialize()`，将 `GET /hello/{who}` 映射到 `/index/test`，另提供闭包路由 |
| [Index 模板](src/Resource/Http/Index._php) | 欢迎页和测试接口标记 `#[Api]`。`test()` 使用 `#[Param(from: ParamFrom::ROUTE)] string $who` 读取路由参数 |

访问 `/doc` 时，`Index::doc()` 直接用 `new Document(__DIR__)` 扫描当前控制器目录，通过 `setPathMap()` 将 `test` 的文档地址设为 `/hello/{who}`，返回 HTML。这个映射只用于示例页面。默认安装的 `bootstrap.php` 和 `EasySwooleEvent.php` 都不注册文档工厂。

示例控制器将参数校验错误和请求方法错误分别处理为 400、405，其余异常继续抛出。`actionNotFound()` 使用包内 [404 页面](src/Resource/Http/404.html)，设置 404 状态和 HTML 响应头。该行为只属于示例控制器。

### 声明检查与文档生成

```sh
php easyswoole.php http check
php easyswoole.php http build-doc --output=public/api.html
```

[HttpCommand](src/Internal/Command/DefaultCommand/HttpCommand.php) 在应用初始化后读取 `getControllerDir()` 和 `getNamespacePrefix()`。两个命令均不创建 Server，不执行 Router、`mainServerCreate()` 或 Worker 回调，也无需连接 Bridge。

1. 使用实际控制器目录，未指定时按[默认扫描路径](#dispatcher-配置与初始化)处理。`phar://` 路径明确报错，打包前在源码项目中执行检查与构建。
2. 调用 `AnnotationChecker::check()`。`check` 到此结束，成功返回扫描路径和退出码 0。
3. `build-doc` 从 DI 获取 `Document::class`，未注册时使用目录与命名空间构造 Document。先调用 `scan2Html()`，成功后才写文件。声明或 HTML 生成失败会保留旧产物。
4. 默认写入 `RUNNING_ROOT/http-document.html`。`--output` 可用绝对路径或相对 `RUNNING_ROOT` 的路径，值不能为空。HTML 生成成功后，命令递归创建缺失的父目录，再写入文件。已有产物直接覆盖。创建目录失败时，命令提示目标目录并以退出码 1 结束。

`http build-doc` 不执行 `Index::doc()`。默认扫描按控制器和方法名生成地址，示例中 `Index::test` 对应 `/test`。若要在离线文档中展示 `/hello/{who}`，或指定项目名称、Host，可在 `bootstrap.php` 或 `EasySwooleEvent::initialize()` 中用 `Di::getInstance()->factory(Document::class, ...)` 注册工厂，在工厂内设置文档配置。

安装不再生成 `http-document.php`，已有项目脚本仍由项目维护。

## 日志与错误处理

`Core::registerErrorHandler()` 在用户初始化和目录准备完成后安装应用日志、异常与 PHP 错误处理，管理命令也使用同一套配置。

| 入口 | 选择顺序或默认行为 |
| --- | --- |
| Logger | DI 的 `LOGGER_HANDLER` → `LOG.handler` → [DefaultLogger](src/Utility/DefaultLogger.php) |
| Trigger | DI 的 `TRIGGER_HANDLER` → [DefaultTrigger](src/Utility/DefaultTrigger.php) |
| PHP 错误 | `ERROR_REPORT_LEVEL` 默认 `E_ALL`。未指定 `ERROR_HANDLER` 时，默认处理器仅将当前 `error_reporting()` 允许报告的错误及位置交给 Trigger |
| PHP 退出 | 可用 `SHUTDOWN_FUNCTION` 覆盖。默认仅记录 `error_get_last()` 返回的致命错误（`E_ERROR`、`E_PARSE`、`E_CORE_ERROR`、`E_COMPILE_ERROR`、`E_USER_ERROR`） |

[Logger::log()](src/Logger.php) 在过滤前将未指定、`null` 或空字符串分类统一为 `debug`。日志级别和分类均严格匹配，`'0'` 是有效分类，`'01'` 和 `'1'` 是不同分类。过滤通过后依次调用 `onLog()` 监听器、控制台输出和日志实现，三者收到的分类一致。监听器返回值不拦截写入，抛出的异常直接传播。单独调用 `console()` 使用相同的默认分类，不通知监听器。

- **异常摘要**沿 `getPrevious()` 从外层记录到根因，每层保留类型、消息、文件和行号。后续层标记 `Previous`，合并为一条 ERROR 日志。需要完整调用栈时可自定义 Trigger。
- **控制台颜色**由 `Text::supportsColor(STDOUT)` 决定。重定向、设置 `NO_COLOR` 或 `TERM=dumb` 时输出纯文本。
- **文件写入**在协程内显式调用 `Swoole\Coroutine\System::writeFile()`，其他场景使用 `file_put_contents()`。均传入 `FILE_APPEND | LOCK_EX`，按真实结果返回成功或失败。协程等待文件锁不依赖 Hook，句柄关闭后系统释放锁。

## 验证与当前状态

### 执行入口

在仓库根目录分别运行单元测试和真实进程验收。

```sh
php vendor/bin/phpunit
php tests/Integration/run.php
```

[真实进程脚本](tests/Integration/run.php) 在临时项目的回环地址和独立端口启动服务，包含原生 Worker、自定义进程、两个 Task Worker 与 Crontab。另一个进程发起 CLI 和 HTTP 请求。脚本验证 PROCESS 和 BASE 模式下的退出回调、锁释放与文件清理，并在 PROCESS 模式下验证保留强杀现场后重新启动。脚本结束时回收测试进程，失败时保留临时目录与日志。

### 按问题查回归用例

| 场景 | 重点检查 | 测试入口 |
| --- | --- | --- |
| 安装和命令 | 两个入口、工作目录、文件保留、参数错误、延迟构造、真实终端交互 | [安装](tests/Unit/InstallCommandTest.php)、[入口](tests/Unit/CommandBootstrapTest.php)、[初始化](tests/Unit/CommandRuntimeTest.php)、[交互](tests/Unit/CliInteractionTest.php) |
| 生命周期 | 模式固定与重复初始化、主服务与附属监听、事件覆盖、原始请求接管、Worker 心跳及定时器清理 | [运行模式](tests/Unit/RuntimeLocationTest.php)、[Core](tests/Unit/CoreTest.php)、[ServerManager](tests/Unit/ServerManagerTest.php)、[事件](tests/Unit/EventRegisterTest.php) |
| 运行实例 | 动态目录、只读项目、重复启动、跨代清理、PROCESS 与 BASE 模式退出时序 | [定位](tests/Unit/RuntimeLocationTest.php)、[占用与发布](tests/Unit/RuntimeInstanceTest.php)、[真实进程](tests/Integration/run.php) |
| 服务控制 | 自定义 PID、信号错误、快照失败、部分结果、实例锁等待与超时 | [进程信号](tests/Unit/ProcessControlServiceTest.php)、[服务控制](tests/Unit/ServerControlServiceTest.php)、[强制停止](tests/Unit/ServerForceStopTest.php)、[重启](tests/Unit/ServerRestartTest.php) |
| Bridge | 组件装配、实例换代、快照查询、协议互通、二进制与闭包 | [客户端](tests/Unit/BridgeClientTest.php)、[组件装配](tests/Unit/BridgeTest.php)、[回复](tests/Unit/BridgeReplyTest.php)、[内置动作](tests/Unit/BaseServiceTest.php) |
| 组件管理 | 实时表格翻屏、进程筛选、批量重载、接单与退出、定时调度操作与立即执行 | [实时视图](tests/Unit/CommandWatchTest.php)、[Process](tests/Unit/ProcessKillTest.php)、[Task](tests/Unit/TaskCommandTest.php)、[Crontab](tests/Unit/CrontabCommandTest.php) |
| HTTP | 延迟初始化、钩子缓存与中断、异常外抛、默认 500、提交次数、示例路由及文档 | [请求](tests/Unit/CoreTest.php)、[工具](tests/Unit/HttpCommandTest.php)、[联调](tests/Integration/run.php) |
| 日志与输出 | 异常链、文件锁、终端颜色与重定向、数字 UID、中文与二进制展示 | [Trigger](tests/Unit/DefaultTriggerTest.php)、[Logger](tests/Unit/DefaultLoggerTest.php)、[状态](tests/Unit/ServerStatusTest.php) |

### 已记录的验证结果

下表记录首版开发期间的验证结果。Composer 清单与平台检查已在本地通过。

| 环境 | 已验证范围 | 结果 |
| --- | --- | --- |
| macOS，PHP 8.4.27、Swoole 6.2.4、HTTP 4.0.2、Command 3.1.1 | 完整单元回归 | 465 个测试，2715 个断言通过 |
| 同一本机环境，独立测试服务与伪终端 | 四条 `--watch` 命令，10 个进程、4 个 Task Worker、8 个定时任务、42 项服务状态 | 翻屏、刷新保留位置、窗口缩放、跳到首尾及退出恢复终端均通过 |
| 同一本机环境 | 普通启动、守护模式、PROCESS 与 BASE 接管原始请求、只读项目五种真实进程场景 | 237 项检查通过 |
| 同一本机环境，独立临时项目 | PROCESS 和 BASE 下保留强杀现场后直接启动，以及 `server restart --force` | 两种模式均更新 `runId`，7 个业务进程重新登记，HTTP 返回 200 |
| Linux ARM64 Docker，PHP 8.4.29、Swoole 6.2.4 | 默认用户与 `user=www-data` 下强制停止、锁释放与再次启动，Bridge 同步阻塞 | 已验证快照目标退出，查询失败时未退回单杀 master |
| macOS 与上述 Linux 环境 | 真实 TCP 服务使用二进制 `package_eof` 和闭包 `dispatch_func` | 收发正常，原始字节保留，CLI 显示 `0xAA55` 和 `Closure` |
| macOS，PHP 8.5.11、Swoole 6.2.2、HTTP 4.0.2、Command 3.1.1 | HTTP 异常处理、运行模式和实例启停调整后的完整单元回归与五种真实进程场景 | 496 个测试、2899 个断言和 237 项真实进程检查通过 |
| 同一本机环境，独立临时项目 | 父进程先退出，子进程继承锁。另在新服务取锁后、发布运行描述前用信号替身验证重载 | 子进程释放锁后普通停止成功，持续持锁时超时失败。发布新描述前未向旧 PID 发起信号调用 |
| 同一本机环境，临时项目同时运行 `dev` 和 `0` | 分别查询实例并检查 PID、实例锁和应用日志 | 两个模式分别命中对应实例。缺少 `00.php` 时查询 `00` 返回退出码 1 |
| macOS，PHP 8.5.11、Swoole 6.2.2 | Bridge 3.x 接入和命令职责调整后的完整回归，含 CLI 终止 Bridge、Task 重载、Crontab 换代与单项操作 | 481 个测试、2948 个断言和 252 项真实进程检查通过 |
| macOS，PHP 8.5.11、Swoole 6.2.2 | Task 重载简化后的完整回归，覆盖单次快照、普通与强制重载、旧参数拒绝和组件状态直接转发 | 478 个测试、2914 个断言和 252 项真实进程检查通过 |

### 发布前验收范围

PHP 8.2 的依赖安装与运行测试、完整 PHAR 服务部署仍需在相应环境验收。PHAR 服务运行和构建前源码扫描分别检查。

HTTP 验收还应覆盖 404 与 405、JSON、表单、查询参数、上传、鉴权与豁免、并发请求间的 DTO 和上下文隔离。异常路径需分别核对结束钩子和提交次数。已有测试结果只对应上表列出的环境与范围。
