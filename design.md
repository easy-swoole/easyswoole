# EasySwoole 4.0 实现设计

本文对应 `4.x` 首版开发实现。版本目标、兼容范围和依赖约束见[设计提案](rfc.md)。

| 要查的问题 | 相关章节 |
| --- | --- |
| 从哪里进入代码，在哪个阶段注册扩展？ | [代码职责](#代码职责) · [Core 主流程与事件](#core-主流程与事件) · [配置阶段](#配置阶段) |
| 命令会加载哪些配置，支持哪些参数？ | [命令入口与初始化](#命令入口与初始化) · [命令清单](#命令清单) |
| 服务部署在哪里，如何停止或重启？ | [运行目录与实例](#运行目录与实例) · [命令与服务控制](#命令与服务控制) |
| 如何判断进程阻塞、换代或恢复接单？ | [进程登记与心跳](#进程登记与心跳) · [Task 与 Crontab](#task-与-crontab) |
| 如何注册管理动作，协议怎样传输数据？ | [Bridge 通信与扩展](#bridge-通信与扩展) · [帧格式与回复](#帧格式与回复) |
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
| [Internal/Bridge](src/Internal/Bridge/) | `Protocol` 编解码，`BridgeProcess` 处理连接，`BaseService` 执行内置动作 |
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
initialize()          模式配置 → 用户 initialize
                      → 运行目录与默认文件路径 → 日志和错误处理
仅命令行启动           应用守护模式与用户设置，输出启动环境
createServer()        实例占用锁 → 主 Server → 默认事件
                      → 用户 mainServerCreate → 登记组件进程 → 统一挂载
start()               命名进程 → 绑定最终事件 → 启动 Swoole
默认 onStart          原子发布运行描述
默认 onShutdown       按 runId 清理本次运行描述，继续持锁
原生 start() 返回     Swoole 已清理 PID 文件，ServerManager 关闭实例锁句柄
```

CLI 在加载 Composer 后、执行 `bootstrap.php` 前调用 `Environment::clearCache()`。直接启动时，Core 构造方法在加载事件文件前调用同一方法。方法通过局部静态变量确保一次启动只清理一次，按顺序调用可用的 `apc_clear_cache()` 和 `opcache_reset()`。

`runId` 在 fork 前生成。Worker 启动后登记自身。各组件按自己的生命周期建立状态。`Core::start()` 和装配后直接调用 `ServerManager::start()` 共用同一套锁释放逻辑。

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

`mainServerCreate()` 执行时主服务已经按配置创建，在这里修改主服务配置或再次调用主 Server 的 `set()` 属于错误用法，框架不会同步两处状态。只登记回调的 [Bridge 动作](#注册自定义动作)可以更早注册。

### 事件与覆盖语义

框架和应用共用 [Runtime\EventRegister](src/Runtime/EventRegister.php)。框架在 `mainServerCreate()` 前登记默认回调。应用可以在该事件中或 `createServer()` 返回后调整列表。

- `add()` 在列表末尾追加回调，所有回调按登记顺序接收原始参数。
- `set()` 替换整个事件列表。例如替换 `onWorkerStart` 会一并替换默认进程登记与心跳。替换 `onRequest` 后由应用负责完整请求流程。

[ServerManager](src/ServerManager.php) 分别绑定主服务与附属监听的最终列表。事件白名单由常量生成，补充了 `beforeShutdown`、`beforeReload`、`afterReload`、`disconnect` 和 `beforeHandshakeResponse`。构造器不再接收 `allowKeys`，旧 `onTimer` 已移除。定时器通过 Swoole Timer API 注册。

### Core 方法索引

| 方法 | 可见性 | 职责 |
| --- | --- | --- |
| `__construct()` | public | 补版本、服务类型、双根目录和 PHAR 常量，加载事件文件。仅在 Phar 扩展可用时检测包环境 |
| `runMode()` | public | 读取或设置模式，初始值为 `dev` |
| `initialize()` | public | 加载模式配置，执行用户初始化，再准备目录和安装错误处理 |
| `loadEnv()` | public | 调用 `Config::loadMode()` 加载全局配置，缺少模式文件时失败 |
| `sysDirectoryInit()` | private | 准备临时目录与日志目录，补充默认 PID 文件和 Swoole 日志路径 |
| `registerErrorHandler()` | private | 配置 Logger、Trigger、PHP 错误处理器与退出回调 |
| `createServer()` | public | 检查主服务配置、取得实例锁、创建服务、安排事件和组件装配 |
| `registerDefaultCallBack()` | private | 登记运行描述、Worker 监控、manager 命名和默认 HTTP 回调 |
| `handleHttpException()` | private | 执行用户异常处理器，必要时准备默认 500 |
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

项目可在 `bootstrap.php` 中通过 `CommandRunner::getInstance()->addProvider(...)` 注册组件命令。构造时依赖数据库等初始化资源的命令使用 `CommandRegistry::register($definition, $factory)`。帮助和输入校验失败都不会调用工厂。一次分发中的 `--watch` 刷新复用同一个实例，下次分发重新调用工厂。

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
| 显式 `--mode=` | 构造命令前报告 `mode cannot be empty`，退出码 2 |
| 指定了模式，但配置文件缺失 | 加载配置失败，退出码 1 |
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
| `{mode}.json` | 默认 `onStart` 发布运行描述 | 默认 `onShutdown` 只在 `runId` 匹配时删除。子进程换代不清理 |
| `pid_file` 指定的文件 | Swoole 写入供普通控制使用的 PID | Swoole 在正常退出时删除。CLI 不改写或删除此文件 |

普通启动用 `acquire()` 尝试非阻塞独占锁，占用中立即失败。完整重启可以用 `acquire($timeout)` 限时等待。`release()` 只关闭本进程的句柄，避免用 `LOCK_UN` 提前解除全服务共用的锁。

Core 在 `createServer()` 时取锁，装配成功后将同一个 `RuntimeInstance` 交给 ServerManager。正常退出时，用户追加的 `onShutdown` 仍在锁内执行，随后 Swoole 清理 PID 文件。`ServerManager::start()` 在 `finally` 中关闭句柄，事件绑定或启动抛出异常时也会释放。应用用 `set()` 接管启动或退出事件时自行负责相应的描述文件操作，锁的释放时机保持不变。

**强杀后，只要最后一个持锁句柄关闭，就能再次启动。** 系统会回收已退出进程的句柄。残留的锁文件、JSON 和 PID 文件可保留排查，直接执行 `server start` 即可重新取锁并发布新描述。若仍有子进程持锁，新实例会被拒绝。

### 运行描述

运行描述保存在 `TEMP_DIR/.easyswoole/{mode}.json`。以外部目录 `/data/demo`、自定义 PID 文件为例。

```json
{
  "runId": "c26dc715f5e34ed3af94ac98b2d47180",
  "protocolVersion": 2,
  "masterPid": 18342,
  "pidFile": "/data/demo/custom.pid",
  "socketPath": "/data/demo/EasySwoole.dev.Bridge.sock",
  "maxPacketSize": 4194304
}
```

`runId` 标识一次完整启动，子进程换代保持不变。`protocolVersion` 和 `maxPacketSize` 约束 [Bridge 通信](#帧格式与回复)。本地控制使用 `pidFile`，Bridge 客户端使用 `socketPath`。描述文件的存在本身不能证明服务存活或管理进程已经就绪。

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
2. `BaseService` 注册内置动作，Core 创建 `BridgeProcess` 并将它加入同一个注册器。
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
| `registeredAt`、`shutdownAt`、`lastHeartbeatAt`、`maxHeartbeatDelayAt` | 毫秒时间戳 |
| `lastHeartbeatDelayMs`、`maxHeartbeatDelayMs` | 超出采样间隔的最近和最大延迟，单位为毫秒 |
| `memoryUsage`、`memoryPeakUsage` | 字节 |
| Task 的 `startUpTime`、Crontab 执行和错误时间 | 秒级时间戳 |

`process show` 对尚未采样的值显示 `-`。心跳延迟反映事件循环的调度情况，可用于发现同步阻塞。`shutdownAt` 只表示 Reporter 已上报关闭，Task 此时仍可能在处理剩余任务。

对已选目标执行 `process kill` 时，Bridge 先用 `runId` 核对服务实例，再按 `processId` 查询记录，逐项核对 `generation` 和 `pid`。确认期间如果 Worker 已换代，旧目标会被拒绝。

## 命令与服务控制

### 命令清单

下表省略 `php easyswoole.php` 前缀。除 `install` 外，所有内置动作都支持 `--mode`，默认 `dev`。每组命令在 `definition()` 中集中声明动作，在 `execute()` 中通过 `Input::action()` 分发。

| 命令 | 其他选项 | 行为 |
| --- | --- | --- |
| `install` | `--with-examples` | [安装项目文件](#项目入口和安装) |
| `server start` | `--d` | 加载应用并启动 |
| `server stop` | `--force`、`--timeout` | 普通停止等待 PID 文件指定的进程退出，强杀只报告逐 PID 结果 |
| `server restart` | `--d`、`--force`、`--timeout` | 等旧实例释放占用锁后启动，默认守护运行 |
| `server reload` | 无 | 只重载原生 Worker |
| `server status` | `--watch` | 查询运行环境和 Swoole 统计 |
| `process show` | `--watch` | 按组展示 Registry 的运行记录 |
| `process kill` | `--pid`、`--group`、`--name`、`--force` | 选择已登记目标，请 Bridge 核对并发送信号 |
| `task show` | `--watch` | 查询接单状态、运行数、本代计数及启动时间 |
| `task reload` | `--force`、`--rolling`、`--timeout` | 批量发送信号或[逐个重启](#task-投递与重载) |
| `crontab show` | `--watch` | 查看规则、暂停状态、次数、执行时间和错误 |
| `crontab stop`、`resume`、`runJobNow` | `--taskName` | 指定任务或交互选择 |
| `crontab stopAll`、`resumeAll` | 无 | 暂停或恢复全部调度 |
| `crontab setCrontabRule` | `--taskName`、`--taskRule` 均必填且非空 | 由组件校验并更新规则 |
| `crontab reload` | `--force` | 重启 Crontab 进程组 |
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

- `server stop` 发送 `SIGTERM` 并等待目标进程退出。进程已不存在时返回错误，CLI 保留 PID 文件。
- `server reload` 发送 `SIGUSR1`，只重载原生 Worker。Task、Crontab 各自有重载命令，父进程配置变更需要完整重启。

普通 `stop` 或 `restart` 等待 PID 退出超时时，CLI 提示服务可能仍在关闭，并给出依赖 Bridge 的 `server stop --force` 命令。仅在用户显式指定 `--mode` 时附上该参数。超时不会自动触发强杀或启动新实例。

本地控制和 Task 滚动等待使用 `posix_kill($pid, 0)` 检查进程，失败立即读取 `posix_get_last_error()`。只有 `ESRCH` 表示不存在。`EPERM` 表示存在但无权发信号，其他错误直接报告。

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
命令中间件执行 initialize(mode) → 定位旧实例 → 普通停止或快照强杀
→ 等待实例锁可获取 → 释放临时句柄
→ 复用当前应用配置 → createServer() 重新取锁 → start()
```

`server restart` 默认使用 `dev`，其他模式需显式传入，如 `--mode=produce`。`stop` 和 `restart` 的 `--timeout` 默认 15 秒，接受大于零的有限秒数，支持小数。重启时，停止阶段和等待旧实例锁释放共用一个 `Deadline`，应用初始化和新服务启动均不占用这段预算。

初始化失败时，旧实例保持运行。运行描述缺失、普通停止缺少 PID 文件、快照失败、部分信号发送失败或等待超时，都会终止重启。旧实例退出后，若创建新服务或 `mainServerCreate()` 失败，异常直接返回，旧实例不会自动恢复。并行运维由调用方协调。

## Task 与 Crontab

[TaskManager](src/Ability/TaskManager.php) 和 [Crontab](src/Ability/Crontab.php) 继承组件实现并提供 `getInstance()`。两者统一设置 `EASYSWOOLE_TEMP_DIR`、`{SERVER_NAME}.{mode}` 和转交给 Trigger 的异常回调。Task 还读取 `MAIN_SERVER.TASK`。

在 `initialize()` 中可修改 `MAIN_SERVER.TASK` 配置。两个组件的构造函数都依赖最终目录常量，所以项目在 `mainServerCreate()` 中首次获取组件实例，设置回调、登记允许投递的 Task 或注册 Job。父进程在 fork 前准备共享表和 Task ID 计数器，Core 负责[最终挂载](#全局-registry-与组件装配)。管理命令只调用 Bridge。

### Task 投递与重载

业务调用 `sync()`、`async()` 直接进入 Task 组件。`task show` 通过 Bridge 读取 `status()`，以 Worker 索引展示 `pid`、`startUpTime`、`accepting`、`running`、`success` 和 `fail`。成功与失败次数只统计当前这一代，换代后重新计算。

[TaskCommand](src/Internal/Command/DefaultCommand/TaskCommand.php) 根据操作选择不同的完成条件。

| 命令 | 运行侧 | CLI 何时继续 |
| --- | --- | --- |
| `task reload` | 按 Task 进程组筛选当前记录，逐项核对后发信号 | 收到逐项发送结果后返回 |
| `task reload --rolling` | 按索引定位单个 Worker，核对组、代次和 PID 后发信号 | 旧 PID 消失，且同一索引出现代次更高、PID 不同、已接单的 Worker |

两种方式默认发送 `SIGTERM`。`--force` 使用 `SIGKILL`，可能中断运行中的任务。运行侧依据 Registry 确认信号目标，接单状态只用于 CLI 判断滚动进度。底层进程和宿主负责退出与拉起。

CLI 按 Worker 索引逐个执行滚动重启。

1. 查询 `taskStatus`，保存服务 `runId` 和各 Worker 的 PID、代次，按索引排序。列表为空直接失败。
2. 向 `taskReload` 提交当前目标及 `expectedRunId`，随后轮询同一实例的 `taskStatus`。
3. 满足表中完成条件后记录旧 PID、新 PID 与信号，再处理下一个 Worker。单 Worker 部署可能暂时无法接单。
4. 请求失败或超时就返回已完成项。中断交给 Command 处理，后续步骤停止，已发送的信号仍生效。

显式 `--timeout` 只与 `--rolling` 一起使用。每个 Worker 默认有 30 秒，发送、查询与等待共用一次 `Deadline`。

### Crontab 调度与立即执行

没有 Job 时不登记 Crontab 进程。有 Job 时登记一个 Scheduler、一个普通 Worker，以及每个特权 Job 各自的 Worker。Scheduler 启动后建立 Job 记录，因此服务刚启动时查询结果可能为空或不完整。

| CLI 操作 | Bridge 动作 | 组件调用或数据来源 |
| --- | --- | --- |
| `show` | `crontabInfo` | `schedulerTable()`，过滤内部标记 `needRestJobTimer` |
| `stop`、`resume` | `stopCrontabRule`、`resumeCrontabRule` | `stop()`、`resume()` |
| `stopAll`、`resumeAll` | `stopAllCrontabRule`、`resumeAllCrontabRule` | `stopAll()`、`resumeAll()` |
| `setCrontabRule` | `setCrontabRule` | `resetJobRule()` 负责校验表达式和更新规则 |
| `runJobNow` | `runCrontabJobNow` | `rightNow()` 等待本次 Job 执行回复 |
| `reload` | `crontabReload` | 按 Registry 中的 Crontab 分组发信号 |

暂停只影响后续调度。正在执行的 Job 会继续运行，用户仍能手动执行。Scheduler 换代沿用同一服务共享表中的暂停状态、动态规则、次数及错误记录。完整服务重启重新准备共享资源。

#### 单项与多选共用 targets

[CrontabCommand](src/Internal/Command/DefaultCommand/CrontabCommand.php) 调用 `stopCrontabRule`、`resumeCrontabRule`、`runCrontabJobNow` 时统一提交非空的 `targets` 列表。直接调用这三个 Bridge 动作的代码也需使用该格式。原来的顶层 `taskName`、`taskNames` 和 `expected` 参数已移除。

- 显式传入 `--taskName=demo` 时直接提交 `['targets' => [['taskName' => 'demo']]]`，无需查询任务列表。
- 交互选择时先查询 `crontabInfo`。确认后一次提交所有目标，即使只选中一项，也携带快照的 `runId` 和该项的 `expected`。

```php
use EasySwoole\EasySwoole\Ability\Bridge;

// 应用初始化后，假设从查询结果中选中了 demo 和 report。
$client = Bridge::getInstance()->client();
$snapshot = $client->call('crontabInfo');
$targets = [];
foreach (['demo', 'report'] as $name) {
    $task = $snapshot->data[$name];
    $targets[] = [
        'taskName' => $name,
        'expected' => ['taskRule' => $task['taskRule'], 'isStop' => $task['isStop']],
    ];
}
$reply = $client->call('stopCrontabRule', ['targets' => $targets], expectedRunId: $snapshot->runId);
```

服务已换代时，Bridge 拒绝整次请求。[BaseService](src/Internal/Bridge/BaseService.php) 按提交顺序逐项处理。若某个目标带有 `expected`，执行前先比对当前规则和暂停状态。任务已消失、状态不符或执行抛出异常时，该项记为 `error` 并继续处理下一项。

Bridge 和命令的 `data` 均按任务名索引，每项包含 `code` 和 `message`。全部为 `ok` 时整体成功。任一项为 `error` 或 `unknown` 时，Bridge 整体返回 `error`，命令退出码为 1，保留各项原始结果。命令行显式指定任务时直接显示该项消息，交互选择时逐行显示任务名与消息。

`stopAllCrontabRule` 和 `resumeAllCrontabRule` 直接操作全部任务。`setCrontabRule` 仍使用单项参数 `taskName` 和 `taskRule`。

`runJobNow` 收到的回复反映 `Job::run()` 的执行结果。组件连接与接收各自有 3 秒等待，CLI 给单项 Bridge 请求 7 秒，多选按目标数累加。超时不会中断已经开始的 Job，结果未知时不自动重试。

## Bridge 通信与扩展

Bridge 是使用 Process 组件 Unix Socket 能力的本机管理进程。服务启动、Bridge 重启或组件换代时，连接可能失败，状态也可能暂时不完整。管理命令报告本次结果，服务启动无需等待所有管理入口就绪。

```text
命令或业务代码
  → BridgeClient.call()       读取描述、连接、发送请求
  → BridgeProcess.onAccept()  校验协议版本和服务实例
  → Bridge.dispatch()         按名称调用 BaseService 或项目回调
  ← BridgeReply               返回业务结果和当前 runId
```

### 注册自定义动作

`register()` 只保存回调，不读取运行目录，也不创建 Socket。组件可以在 `bootstrap.php` 中同时注册 CLI 命令和 Bridge 动作。按模式决定是否提供的动作可在 `EasySwooleEvent::initialize()` 中登记，需要已创建的 Server 时放在 `mainServerCreate()` 中。

下面的动作可以在 `bootstrap.php` 中注册。回调在 Bridge 进程收到请求时执行，此时可以读取最终的运行目录常量。

```php
use EasySwoole\EasySwoole\Ability\Bridge;
use EasySwoole\EasySwoole\Runtime\BridgeReply;

Bridge::getInstance()->register('app.stats', static function (array $arguments): BridgeReply {
    return BridgeReply::success([
        'scope' => $arguments['scope'] ?? 'all',
        'tempDir' => EASYSWOOLE_TEMP_DIR,
        'time' => time(),
    ]);
});
```

[Bridge](src/Ability/Bridge.php) 保存动作名与回调的映射。Core 在 `extraHandler()` 中调用 [BaseService::register()](src/Internal/Bridge/BaseService.php) 登记内置动作。同名注册抛出 `InvalidArgumentException`，未知动作返回失败。

动作表随 fork 继承，启动后在其他进程新增的动作不会同步。回调在 Bridge 进程执行，连接资源应在执行进程获取。读取 Worker 的私有数据需要应用自行通信。

### 客户端如何定位服务

| 调用方式 | 所需上下文 | 目标来源 |
| --- | --- | --- |
| `Bridge::getInstance()->client()` | 应用已初始化 | `EASYSWOOLE_TEMP_DIR` 和 Core 当前模式 |
| `Bridge::getInstance()->client('produce')` | 已定义两个根目录 | 独立 Config 仅读取 `produce.php`，不执行应用事件 |
| `new BridgeClient($tempDir, $mode)` | 已加载 Composer | 调用者直接指定目录和模式 |

框架命令统一使用无参数的 `client()`。显式传入模式只适用于模式文件已能确定目录的场景。如果目录依赖应用动态配置，独立管理脚本可以加载 Composer 后直接传入实际路径和模式。

```php
use EasySwoole\EasySwoole\Runtime\BridgeClient;

require __DIR__ . '/vendor/autoload.php';

$client = new BridgeClient('/data/my-project-runtime', 'produce');
$reply = $client->call('app.stats', ['scope' => 'cache']);
```

客户端构造后固定目录与模式。`--watch` 的每一帧沿用初始化时确定的目录和模式，不再加载配置或执行初始化事件。每次 `call()` 都重读[运行描述](#运行描述)里的 `socketPath` 和 `runId`，因此同一路径下完整重启后能找到新实例。

先查询再操作时，将快照的 `runId` 作为 `expectedRunId` 参数传入。若服务已换代，运行侧拒绝这次操作。协议字段与业务 `arguments` 分开，业务也可以使用 `runId`、`timeout` 等同名键。

### 内置动作与信号

| 动作 | 行为 |
| --- | --- |
| `serverStatus` | 返回 `env` 环境快照与 `runtime` 原生统计 |
| `serverProcessPids` | 返回[强杀快照](#快照强杀)中的 `masterPid`、`managerPid` 和 `pids`，由 CLI 发送信号 |
| `processInfo` | 返回 Registry 当前登记的运行记录 |
| `processTerminate` | 逐项复核已选进程，发送 `SIGTERM` 或 `SIGKILL` |
| `taskStatus`、`taskReload` | [查询 Task 与重载 Worker](#task-投递与重载) |
| Crontab 相关动作 | [调度操作与立即执行](#crontab-调度与立即执行) |

当 `processTerminate` 选中 Bridge 自身时，先回复 `termination accepted`。完整写出回复后，`BaseService::afterReply()` 再核对代次和 PID，向自身发送信号。写出失败则跳过此步骤。自定义动作返回的 `deferred`、`pid` 等字段只作为业务数据传递。

### 帧格式与回复

[Protocol](src/Internal/Bridge/Protocol.php) 使用第 2 版协议。收发双方都以数组作为完整消息，先序列化，再按负载的字节数写入四字节网络序长度头。

```php
$payload = serialize($data);
$packet = pack('N', strlen($payload)) . $payload;
```

| 数据 | 字段与限制 |
| --- | --- |
| 请求 | `version`、`runId`、`action`、`arguments`、`timeout` |
| 回复 | `code`、`message`、`data`、`runId`。服务端填入当前实例标识 |
| 长度 | `BRIDGE.maxPacketSize` 必须为正整数，默认 4 MiB，只计算序列化负载 |
| Socket | 完整路径最多 100 字节，父进程构造 BridgeProcess 时检查路径及大小配置 |

接收端先读满并校验长度，再读满负载。`unserialize($payload, ['allowed_classes' => false])` 禁止还原业务类。解码失败或顶层非数组时抛出 `UnexpectedValueException`。运行描述仍用 JSON，读取时拒绝旧协议版本。Bridge 与 Task 分别维护各自的协议实现。

[BridgeReply](src/Runtime/BridgeReply.php) 的构造器、`success()` 和 `failure()` 将业务 `data` 声明为 `array|string|null`。其中 `null` 仅表示无业务数据。数组可以包含普通标量、二进制字符串和嵌套数组。调用方避免传入对象、资源或闭包，协议层不做递归转换。

`ServerCommand` 启动服务时和 `BaseService` 处理 `serverStatus` 时，各自调用 [Environment::snapshot()](src/Internal/Environment.php) 读取当前配置、运行模式、版本和目录。Core 和 Bridge 均无需加载命令展示类。

以 `package_eof` 为例，Bridge 保留原始字节 `"\xAA\x55"`，命令展示为 `0xAA55`。快照只在 `MAIN_SERVER.SETTING` 的副本中将直接配置的闭包（如 `dispatch_func`）描述为 `Closure`，原配置仍持有回调。

### 超时与错误

[BridgeClient](src/Runtime/BridgeClient.php) 复用当前协程，必要时创建协程调度器。单次请求默认 3 秒，读取运行描述、调度、连接、收发共用 [Deadline](src/Internal/Deadline.php)。它以单调时钟保存截止时间，`remaining()` 在时间耗尽时抛出异常。

跨进程只传剩余秒数。Bridge 最初给接收请求 10 秒，读到请求中的时限后沿用接收起点计算剩余时间。这个时限约束通信，不能撤销已开始的操作。

| 发生阶段 | 调用者得到的结果 |
| --- | --- |
| 定位、连接或完整发送前失败 | 客户端抛出相应异常 |
| 实例不匹配、动作不存在、回调抛出异常 | 运行侧返回 `code=error` 和原因 |
| 动作执行并返回 | `ok` 表示成功，`error` 表示失败，`unknown` 表示结果未知。具体完成条件由动作定义 |
| 请求已发出，回复超时、断连或无法解析 | 客户端报告结果未知，不自动重发，也不改走本地信号 |

只有命令层构造 `CommandResult`、决定退出码和终端展示。Bridge 可供独立管理程序直接使用。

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
| 1 | 创建 `Request`、`Response`，读取钩子 | 构造或读取失败只记录异常并返回，跳过后续步骤 |
| 2 | 调用 `HTTP_GLOBAL_ON_REQUEST` | 返回 `false` 时跳到第 4 步 |
| 3 | `Dispatcher::dispatch()` | 第 2 或第 3 步抛出的未处理异常交给异常处理器，之后进入第 4 步 |
| 4 | 调用 `HTTP_GLOBAL_AFTER_REQUEST` | 注册了就执行一次。抛错时处理异常，继续第 5 步 |
| 5 | 检查响应状态，按需调用 `send()` | 提交失败只记录，不重试或补发 |

Dispatcher 将路由参数写入请求。注解组件处理 `#[OnRequest]`、`onRequest()`、参数绑定和 API 执行。HTTP 控制器负责自身的 `onException()` 和 `afterAction()`。控制器的结束方法和框架的全局结束钩子各自按生命周期执行。

### 异常与提交

控制器处理完异常后，入口继续使用当前响应。未处理的异常或全局钩子异常进入 `Core::handleHttpException()`。

1. 配置了 `HTTP_EXCEPTION_HANDLER` 时先交给它处理。正常返回则保留它生成的响应。
2. 处理器自身抛出时，记录处理器异常并仅在本次请求停用它。随后按默认策略处理原始异常。下次请求仍可使用缓存的处理器。
3. 默认策略记录原始异常，调用 `Response::reset()`。成功后才设置 HTTP 500 并写入 `Internal Server Error`。

`end()` 标记逻辑结束，`send()` 执行实际提交。发生异常时，框架按响应进度决定可执行的操作。

| 响应进度 | 处理方式 |
| --- | --- |
| 尚可重置 | 清除原正文、文件及所有业务响应头，包括 Cookie 和 CORS。若结束钩子尚未运行，它可以重新补充所需字段 |
| 已逻辑结束 | 保留已经准备的内容，提交原响应 |
| 已开始分块 | 保留已发内容，只结束输出 |
| 已实际提交或 `detach` | 跳过最终提交 |

入口最多安排一次最终提交，不预检原生 `isWritable()`。`send()` 返回 `false` 或抛出异常时只交给 Trigger 记录，不再次进入用户异常处理器。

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
| 生命周期 | 主服务与附属监听、事件覆盖、原始请求接管、Worker 心跳及定时器清理 | [Core](tests/Unit/CoreTest.php)、[ServerManager](tests/Unit/ServerManagerTest.php)、[事件](tests/Unit/EventRegisterTest.php) |
| 运行实例 | 动态目录、只读项目、重复启动、跨代清理、PROCESS 与 BASE 模式退出时序 | [定位](tests/Unit/RuntimeLocationTest.php)、[占用与发布](tests/Unit/RuntimeInstanceTest.php)、[真实进程](tests/Integration/run.php) |
| 服务控制 | 自定义 PID、信号错误、快照失败、部分结果、实例锁等待与超时 | [本地信号](tests/Unit/ServerControlServiceTest.php)、[强制停止](tests/Unit/ServerForceStopTest.php)、[重启](tests/Unit/ServerRestartTest.php) |
| Bridge | 动作注册、目标换代、发送后超时、分段读写、包长、回复类型、二进制与闭包 | [客户端](tests/Unit/BridgeClientTest.php)、[协议](tests/Unit/ProtocolTest.php)、[回复](tests/Unit/BridgeReplyTest.php)、[内置动作](tests/Unit/BaseServiceTest.php) |
| 组件管理 | 实时表格翻屏、进程筛选、滚动换代、接单与退出、定时调度操作与立即执行 | [实时视图](tests/Unit/CommandWatchTest.php)、[Process](tests/Unit/ProcessKillTest.php)、[Task](tests/Unit/TaskCommandTest.php)、[Crontab](tests/Unit/CrontabCommandTest.php) |
| HTTP | 延迟初始化、钩子缓存、异常处理、提交次数、示例路由及文档 | [请求](tests/Unit/CoreTest.php)、[工具](tests/Unit/HttpCommandTest.php)、[联调](tests/Integration/run.php) |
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

### 发布前验收范围

PHP 8.2 的依赖安装与运行测试、完整 PHAR 服务部署仍需在相应环境验收。PHAR 服务运行和构建前源码扫描分别检查。

HTTP 验收还应覆盖 404 与 405、JSON、表单、查询参数、上传、鉴权与豁免、并发请求间的 DTO 和上下文隔离。异常路径需分别核对结束钩子和提交次数。已有测试结果只对应上表列出的环境与范围。
