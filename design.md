# EasySwoole 4.0 实现设计

状态为首版开发实现，对应 [rfc.md](rfc.md)。下文的现状清单以重构前的 3.x 为基线，4.x 实现按本文说明接入。

## 重构前的接入点

| 文件 | 当前实现 | 接入要求 |
| --- | --- | --- |
| `composer.json` | PHP `^8.1`、Swoole `>=5.1`、Annotation `^4.0` | 按 RFC 调整平台和组件要求 |
| `src/Internal/Http/Dispatcher.php` | HTTP Dispatcher 的单例薄子类 | 接入 `DispatcherConfig` 构造与初始化 |
| `src/Core.php` | 在注册请求回调时调用 Dispatcher 的配置方法 | 改为配置对象装配，明确请求阶段和异常归属 |
| `src/Resource/Http/Router._php` | 继承 `AbstractRouter` | 实现 `RouterInterface` 的静态初始化方法 |
| `src/Resource/Http/Index._php` | `Api::requestParam`、隐式公开方法及旧异常接口 | 显式 API、形参属性及新版异常读取方法 |
| `bin/easyswoole.php`、`src/Resource/easyswoole` | 各自保存完整启动逻辑 | 项目脚本只 require Composer bin，启动逻辑集中在包内 bin |
| `src/Internal/Command/DefaultCommand/InstallCommand.php` | 安装时强制更新项目入口 | 首次生成薄入口，已有项目文件默认保留 |
| `src/Ability/CommandRunner.php` | `runtime` 元数据统一触发完整初始化 | 普通命令默认初始化，组和 action 可显式关闭 |
| `src/Runtime/BridgeClient.php` | 包装外部 Bridge 调用和协程 | 统一通信、超时和公开回复表达 |
| `src/Internal/Bridge` | 依赖外部 Bridge、反射分发、混合进程操作 | 改为内置通道，明确分发和运行侧操作 |
| `src/Internal/Command/DefaultCommandProvider.php` | 延迟注册框架命令 | 保留延迟注册，加入 http check/build-doc |
| `src/SysConst.php` | 版本和现有 HTTP 扩展点 | 版本更新为 4.0.0-dev，保留原有扩展点，不新增 Dispatcher 或文档专用配置键 |

## Core 现有函数与 4.x 职责

以下按重构前的 3.x `src/Core.php` 梳理现状，4.x 一列为内部实现职责。公开主流程方法及语义不变，生命周期和对外事件不随内部拆分改变。

| 方法及可见性 | 当前实际工作 | 4.x 内部承接 |
| --- | --- | --- |
| `__construct()`，public | 补充版本、PHAR、双根目录和服务类型常量；运行根优先、应用根回退加载 EasySwooleEvent.php | 保留直接创建 Core 的行为。命令帮助和远程管理通过不创建 Core 避免这一依赖，不为了薄入口改变构造契约 |
| `runMode(?string $mode = null)`，public | 默认 dev；非空参数更新模式，否则读取当前值 | 保留签名和读写语义，运行描述与组件名称使用同一模式 |
| `initialize(?string $mode = null)`，public | 设置模式，依次加载配置、准备目录、调用用户 initialize、配置日志与错误处理 | 保留顺序；在用户 initialize 前准备全局 Registry，内部不增加用户必须调用的新阶段 |
| `createServer()`，public | 读取 MAIN_SERVER，禁止原生 task_worker_num；创建 TCP/HTTP/WebSocket 服务，调用用户 mainServerCreate，注册框架回调并挂载组件 | 保留公开启动方式、服务类型和附属监听能力；内部先取得占用锁，登记默认回调，再调用用户 mainServerCreate 并挂载组件 |
| `start()`，public | 为当前启动进程命名，再交给 ServerManager 绑定主/附属监听事件并启动 Swoole | 保留职责；运行描述的发布接入既有启动回调，不放在阻塞的 start 返回之后 |
| `sysDirectoryInit()`，private | 创建 Temp/Log，定义对应常量，补默认模式 PID 文件和 Swoole 日志路径 | 保留配置来源和默认值；继续早于用户 initialize，目录配置需在准备前完成 |
| `registerErrorHandler()`，private | 配置 display_errors/error_reporting、Logger、Trigger、PHP 错误处理器与 shutdown 回调 | 保留现有 DI 和配置入口；不因 Bridge 查询修改调用方的全局 PHP 错误处理 |
| `registerDefaultCallBack()`，private | 装配 HTTP 请求入口；登记旧 worker 表、每秒心跳及退出清理；managerStart 仅命名 | HTTP 与 Reporter 默认回调直接登记到 EventRegister，不新增不可覆盖的内部回调层 |
| `loadEnv()`，public | 运行根优先、应用根回退加载模式 PHP 配置到 Config，缺失报错 | 保留入口，复用 Config::loadMode；管理命令使用独立 Config 读取定位信息，不执行 Core 初始化 |
| `extraHandler()`，private | 依次调用 Task.attachToServer、旧 Manager.attachToServer、Bridge.attachServer、Crontab.attachToServer | 改成向全局 Registry 登记 Task、Crontab、Bridge，再由 Registry 统一挂载 |
| `setProcessName(string $processName = '')`，protected | 忽略空名称，跳过 Darwin/CYGWIN/WINNT，优先 cli_set_process_title，再尝试 swoole_set_process_name | 保留平台行为，不把显示名称当作进程实例身份 |

重构前 3.x 的主调用关系如下：

- 首次获取 Core 时，构造函数已经加载事件文件。
- `initialize()`：`loadEnv() → sysDirectoryInit() → EasySwooleEvent::initialize() → registerErrorHandler()`。
- `createServer()`：`ServerManager::createSwooleServer() → EasySwooleEvent::mainServerCreate() → registerDefaultCallBack() → extraHandler()`。
- `start()`：`setProcessName() → ServerManager::start()`。真正的事件绑定和 Swoole 启动位于 ServerManager。

当前 `initialize()` 没有重复调用防护，重复执行会重复运行应用代码和注册错误退出处理。4.x 由调用流程保证完整初始化不进入 watch 循环，不为此增加通用生命周期状态机。

当前 Logger 的选择顺序为 DI 的 LOGGER_HANDLER、LOG.handler、DefaultLogger；随后设置日志级别、忽略分类和控制台输出。Logger::log() 通过级别、分类过滤后，在控制台和日志输出前依次通知 onLog() 中的监听器，参数为消息、日志级别和分类。每次日志通知一次，直接 console() 不通知；监听器返回值不拦截输出，异常直接传播。Trigger 使用 DI 或默认实现，PHP 错误与 shutdown 处理器也允许 DI 指定。默认 shutdown 读取最后一条 PHP 错误，并非只处理致命错误。这些行为与进程 Reporter 清理属于不同职责，重构时分别保留其配置入口。

DefaultLogger::console() 直接复用 Command 的 Text::supportsColor(STDOUT)，只在支持颜色的终端上保留各级日志颜色；重定向、NO_COLOR 或 TERM=dumb 时输出纯文本，不依赖 ServerManager 或服务运行状态。日志正文格式与文件写入逻辑保持不变。

DefaultLogger 在协程内显式调用 Coroutine\System::writeFile()，非协程使用 file_put_contents()，两条路径均使用 FILE_APPEND | LOCK_EX 并按 API 返回值报告成功或失败。协程路径不依赖 Runtime Hook，等待文件锁和写入时让出执行权；文件锁由操作系统随句柄关闭释放，不引入共享协程锁、日志队列或额外进程。

当前原生 worker 的旧记录包含 PID、name、group、秒级启动时间；每秒更新内存与 lastHeartBeat。workerStop/workerExit 会删除记录并执行 Timer::clearAll 和 SwooleEvent::exit；managerStart 只命名，没有完整监控登记。4.x 在相同生命周期阶段接入新记录，Reporter 收尾只清理自己创建的 Timer，不把清空整个进程的 Timer 当作监控清理。

### 主流程与事件兼容边界

继续支持 `Core::getInstance()->initialize($mode)->createServer()->start()`，不改这些公开方法的参数、返回约定和用途。`runMode()`、`loadEnv()`、既有程序化启动及目录默认行为一并保留。

`EasySwooleEvent::initialize()` 和 `mainServerCreate(EventRegister $register)` 的名称、参数形式、触发阶段和顺序不变；EventRegister 类型统一归入 Runtime。现有 EventRegister 事件和用户回调参数保留，用户回调按注册顺序执行；不要求用户增加 configure、registerProcesses 或 workerReady 等新钩子。Task/Crontab 配置和 Job 注册仍写在既有事件中。

框架默认回调在用户 mainServerCreate 前登记，与用户回调使用同一份 EventRegister。用户可在该事件或 createServer 后调用 set 替换整个事件列表，包括默认监控、清理和 HTTP 行为；add 则继续追加。主动接管后不额外补执行被替换的逻辑，不保留通用 before/after 配置或额外保护层。ServerManager 只负责绑定最终列表。

EventRegister 的白名单继续由显式事件常量生成，补齐 beforeShutdown、beforeReload、afterReload、disconnect 和 beforeHandshakeResponse，删除 Swoole 已不支持的 onTimer；定时器使用独立 Timer API。构造器移除未使用的 allowKeys 参数。set/add、回调参数透传、顺序执行以及主/附属监听各自绑定的语义不变，ServerManager 和 Core 主流程无需调整，也不引入动态事件适配层。

Core 继续协调 TCP、HTTP、WebSocket 及附属监听。可按实际长度把 HTTP 或进程装配拆成少量私有方法；默认 HTTP 请求直接在 onRequest 回调中按顺序处理，不为每个启动步骤引入新类。业务迁移重点是 HTTP Annotation 5.x 的控制器和声明写法，主框架内部职责调整不成为重新学习生命周期的理由。

旧 `EasySwoole\Component\Process` 的类型、Manager 登记和控制 API 不兼容，新自定义进程使用独立 Process 组件与全局 Registry。这是已确认的 API 更换，不实现适配器、自动转存、反射检测旧定义或双轨挂载；保留主流程和事件不等于保留旧 Process API。

## 命令入口与安装资源

### 项目入口与包内脚本

安装生成的项目 `easyswoole.php` 只引入 Composer 生成的代理：

```php
<?php

require __DIR__ . '/vendor/bin/easyswoole.php';
```

Composer 代理继续引入框架包内的 `bin/easyswoole.php`。自动加载、基础常量、应用目录与运行目录、bootstrap 加载及 CommandRunner 执行均集中在包内脚本。框架升级后直接执行新的脚本实现，项目入口无需重新生成；不增加额外入口类或另一层启动 API。

| 启动方式 | 执行关系 |
| --- | --- |
| 项目 easyswoole.php | require vendor/bin/easyswoole.php，再进入包内 bin/easyswoole.php |
| Composer bin | 代理提供自动加载路径，进入同一个包内脚本 |
| 仓库内直接执行 bin/easyswoole.php | 使用本仓库的 vendor/autoload.php |
| PHAR 或外部启动器 | 可先指定 EASYSWOOLE_ROOT、RUNNING_ROOT，再引入包内脚本 |

默认项目位置从自动加载文件确定，不依赖当前工作目录。普通自动加载文件先用 realpath 解析真实位置，phar:// 自动加载路径直接取目录，保留包内路径。Core 仅在 Phar 扩展已加载时自动检测打包环境。目录分离部署继续使用既有 EASYSWOOLE_ROOT、RUNNING_ROOT 常量；PHAR 使用包内应用根和包外运行根。包内脚本沿用 App 自动加载、bootstrap 查找和命令装配行为。直接使用 Core 时仍保留其既有目录默认值。

### 安装资源的归属

`src/Resource/easyswoole` 只保留稳定薄入口。首次采用 4.x 时替换旧完整入口；新安装创建缺失入口，之后已有入口默认保留，正常依赖升级无需再次安装覆盖。

配置、`bootstrap.php`、`EasySwooleEvent.php` 和 HTTP 示例生成后归项目维护，覆盖仍需显式的安装选择。安装结果继续列出创建、保留、覆盖及下一步操作。框架启动代码和自带资源留在包内，通过框架自身位置定位，不让生成文件写死框架包的 vendor 路径。

不增加模板版本库、自动合并或 Composer 升级覆盖钩子。包内 `bin/easyswoole.php` 作为管理脚本入口维护。

## 命令初始化策略

包内 `bin/easyswoole.php` 确定基础路径、加载轻量注册并交给 CommandRunner，不统一调用 `Core::initialize()`。命令定义与参数绑定仍由 Command 组件完成，帮助和输入错误不构造业务处理依赖。

| 命令用途 | 初始化范围 |
| --- | --- |
| 帮助、参数检查 | 自动加载和轻量注册，可显示项目自定义命令 |
| 安装 | 基础路径与必要文件操作，不要求已存在事件和业务配置 |
| Bridge 查询与变更 | 组定义 runtime=false，仅读取模式配置确定 TEMP_DIR，再从运行描述定位实例，不重跑应用 initialize |
| 普通业务与 HTTP 工具命令 | 默认执行 Core::initialize(mode)，再构造命令与执行 |
| server start | 配置、应用 initialize、Server 与进程装配 |
| server restart | 仅读取模式配置定位旧实例，停止并确认实例锁释放，再初始化、创建和启动新服务 |

`bootstrap.php` 用于常量定义、命令 Provider 等轻量注册，解析命令前可能执行，因此不承诺帮助完全不加载项目代码。业务连接、进程登记等初始化放在应用初始化阶段，运行管理命令不重新触发。框架内的帮助和安装不依赖 `EasySwooleEvent.php`；项目自己的 bootstrap 应遵守轻量注册约定。

普通命令默认初始化，元数据优先级为 action.runtime、command.runtime、默认 true。框架的安装和运行管理组显式标记 runtime=false，server start 的 action 标记 true；restart 继续在旧实例退出后自行初始化。模式使用已绑定的 mode，未定义或未提供时明确采用 dev，不把 null 交给 Core 沿用上次模式。CommandRunner 根据命令定义读取绑定后的 mode，不重复解析 argv；需要选择环境的自定义命令在定义中声明 mode 选项。完整初始化位于命令工厂和业务执行前、watch 循环外。帮助与输入校验提前返回；需要数据库的业务检查放在 execute，依赖初始化资源的构造使用现有延迟工厂。bootstrap 只注入定义与工厂，不依赖业务连接。PHP 调用者仍自行负责重复初始化边界，不增加 Core 重复调用防护、环境切换重建、通用流水线、策略接口或上下文层。

模式配置读取直接复用现有 Config::loadMode(mode)，查找顺序保持 RUNNING_ROOT 优先、EASYSWOOLE_ROOT 回退；Config::tempDir() 统一处理默认 RUNNING_ROOT/Temp 和尾斜线，不创建目录。Core::loadEnv() 沿用公开入口，加载到全局配置；管理命令使用新的 Config 实例读取，不污染已初始化应用的配置，也不设置 EASYSWOOLE_TEMP_DIR 等全局常量。这里的“只读配置”仍会执行 PHP 配置文件自身代码，配置文件应只组织配置，不依赖用户 initialize 已执行。

运行管理不加载事件文件，不创建日志目录、Registry 或 Task/Crontab 实例，模式配置不存在时直接报告配置缺失。描述或 TEMP_DIR 不存在时查询直接失败，不为了查询创建目录。帮助、安装及非法输入继续提前返回；独立配置读取不引入新生命周期、加载器类或初始化策略枚举。

## 统一进程注册器

主框架提供 `EasySwoole\EasySwoole\Ability\ProcessRegistry`，作为独立 Process 组件注册器的薄子类，使用现有 Singleton 能力提供全局实例。该实例在父进程准备，在所有参与进程中继承同一份共享资源。

独立 Process 组件仍提供普通实例。Task 和 Crontab 接收传入的注册器，全局实例的获取方式属于主框架装配。

### 全局入口与 API

框架新增入口统一命名为 `EasySwoole\EasySwoole\Ability\ProcessRegistry::getInstance()`。薄子类只复用组件实现和现有 Singleton，不复制共享表逻辑，也不增加 kill/restart、Task 调度、Crontab 或 Console 方法。

| API | 用途与使用阶段 |
| --- | --- |
| `getInstance()` | 主框架在父进程准备并共享同一实例，业务在既有事件中获取 |
| `addProcess(AbstractProcess $process)` | 父进程在最终挂载前登记已构造的自定义进程定义 |
| `getProcess()/getProcessList()` | 读取已登记的自定义进程对象，包括组件进程，不是运行状态列表 |
| `registerCurrent()` | 框架在原生 Worker 的启动回调登记当前 PID，返回 ProcessReporter |
| `getProcessInfo()/getProcessInfoList()` | 读取业务 Worker、Task、Crontab、Bridge 和自定义进程的共享运行记录，供运行侧状态查询 |
| `attachToServer()` | Core 最终调用一次，关闭自定义定义登记并挂载；原生 registerCurrent 仍可使用 |

业务仍在 `EasySwooleEvent::initialize()` 或 `mainServerCreate()` 中调用 `ProcessRegistry::getInstance()->addProcess($process)`。Task、Crontab 和 Bridge 由框架登记，项目无需再手动挂载它们。不能在 worker 中首次创建另一份 Registry 代替父进程共享实例；框架也不把 Server 挂载的子进程交给独立 ProcessSupervisor 再次监管。

Task 3.0.2、Crontab 2.0.2 已发布 `attachRegistry()`，是当前已核实的正式接入基线。沿用组件既有运行状态建立时机，不为内部管理在启动阶段暂不可用而要求额外修改或发版。框架全局单例与内置 Bridge 已在首版接入。

```php
use EasySwoole\EasySwoole\Ability\ProcessRegistry;

$registry = ProcessRegistry::getInstance();

$task->attachRegistry($registry);
$crontab->attachRegistry($registry);
$registry->addProcess($bridgeProcess);

// 应用自定义进程也通过同一个注册器登记。
$registry->attachToServer($server);
$server->start();
```

### attachRegistry 的职责

`Task::attachRegistry(ProcessRegistry $registry)` 和 `Crontab::attachRegistry(ProcessRegistry $registry)` 各自创建内部进程，再通过 `addProcess()` 登记。Task 的逻辑 ID 使用 Worker 名称；Crontab 当前在父进程构造定义时生成 ID，本次服务内由相同定义随 fork 继承。主框架以注册器返回的实际 ID、代次和 PID 为准，组件归属通过名称及分组识别。

该步骤只完成登记，最终挂载和启动由注册器及宿主统一安排。同一组件实例成功登记后固定其注册器，重复登记报告错误。组件配置和任务注册在登记前完成，路径、名称等配置在提交前验证。

组件独立使用时，应用先将多个组件登记到同一个普通注册器，再选择 `attachToServer()` 或 `ProcessSupervisor`。新版 Task 和 Crontab 已将最终挂载交给调用方，主框架统一调用注册器的挂载方法。

配置与任务注册应在 `attachRegistry()` 前完成。Task 成功登记后禁止重复登记；Crontab 无任务时直接返回，实际登记成功后禁止重复登记。登记过程中可能已加入部分定义，主框架遇到异常时中止该次启动，修正后以新的进程重新初始化。旧 `createProcesses()`、组件 `attachToServer()` 及组件自有注册器调用从框架接入代码中清理。

### 主框架启动顺序

1. 启动器加载 autoload/bootstrap 并提供根目录；直接使用 Core 时沿用原有目录默认值。首次创建 Core 仍加载事件文件。
2. `Core::initialize($mode)` 按既有顺序设置模式、`loadEnv()`、`sysDirectoryInit()`。
3. 在父进程准备全局 Registry，再调用用户 `EasySwooleEvent::initialize()`，随后执行既有日志与错误处理初始化。业务可在该事件登记进程、配置 Task 和注册 Job。
4. ServerCommand 的 start 设置 daemonize/user 并输出启动信息。daemonize 仅在 Input::provided('d') 为 true 时写入，显式 false 同样覆盖配置；未传则保留原配置或缺省状态，restart 继续在自身流程中设置默认守护模式。未配置 user 时，使用 posix_geteuid() 和 posix_getpwuid() 查询当前有效用户名，有映射才写入配置，无映射时不写入，保留当前进程身份继续启动。启动和 Bridge 的 serverStatus 共用 Utility::generateEnv()，缺少用户名时在展示数据中使用当前有效 UID 的数字字符串，不把数字当作用户名写回配置；状态身份由运行侧读取，显式配置优先。程序化启动继续由调用方提供这些配置。
5. `Core::createServer()` 内部先取得本实例的占用锁，再创建服务、登记默认回调、调用用户 `mainServerCreate()`，最后完成组件装配。用户在该事件仍可配置监听、回调、进程和 Job。
6. 内部 `extraHandler()` 将 Task、Crontab 和 Bridge 登记到同一 Registry，最后调用一次 `attachToServer()`。本次 `runId` 在 fork 前准备，组件运行状态按各自既有生命周期建立。
7. `Core::start()` 命名当前进程，交给 ServerManager 绑定既有主/附属监听事件并启动。在 master 的既有启动和退出阶段发布、清理运行描述，子进程重启不清理该描述；不新增用户生命周期方法。

原生 Worker 在自身启动回调中调用 `registerCurrent()`。注册器在最终挂载后冻结自定义进程定义，Worker 的运行时登记继续使用组件支持的入口。业务进程按 `ProcessReporter::HEARTBEAT_INTERVAL_MS` 采样，退出时停止自身定时器并调用 `shutdown()`。当前间隔为 100ms，框架使用同一采样口径。

原生 worker 的 Reporter 和心跳 Timer ID 使用局部变量，由 WorkerStart、WorkerStop、WorkerExit 的闭包共享，每个 Worker 独立持有；这些运行状态不放入 Core 属性。Worker 首次采样前重置内存峰值；定时器创建失败时记录警告并继续后续业务回调，只有有效 Timer ID 才保存到局部变量。Reporter 返回 false 时清除对应定时器并置空局部 Timer ID。WorkerStop、WorkerExit 和 PHP 退出路径安排幂等收尾，只清理自身 Timer。master、manager 由 Swoole 管理，不登记到 ProcessRegistry，不安装 Reporter、心跳或监控清理回调，也不出现在 process show/kill 中。master 的启动、退出回调只维护运行描述与实例占用，manager 的默认启动回调仅命名。服务整体停止与原生 Worker 重载使用 server stop/reload，完整重启使用 server restart。业务接单状态继续通过组件接口读取。

默认 WorkerStart 在登记进程身份和首拍后，按列表顺序继续执行后续回调，以观测同步阻塞。用户 set 覆盖该事件后，以其自定义列表为准。事件最终绑定集中在现有绑定位置，避免依赖多次 server->on 的覆盖顺序。用户显式接管主 HTTP request 时保留其既有入口，跳过默认 Dispatcher 的装配和初始化；未接管时使用框架默认请求流程。是否启用默认入口以最终 EventRegister 列表为准，TCP/UDP/WebSocket 与附属监听事件保持原有用途。

CLI 是另一个进程，通过运行管理通道读取服务中的注册器记录。CLI 自己创建的注册器具有独立共享表，不能用它查询已经运行的服务。

### 查询与操作

内置 Bridge 的进程列表直接读取全局注册器。CLI 将 `runId`、目标 `processId`、`generation` 和 `pid` 随操作请求发送，运行侧执行前核对当前记录，再按进程角色执行实际操作；CLI 不再先取 PID 后直接向业务进程发信号。

当前 Process 对每个逻辑 ID 保存最新代次，主框架按这一模型实现目标换代识别，不承诺同时展示新旧两代。运维使用组件公开的 `processId/processName/processGroup/generation/pid/parentPid` 和采样字段，替换旧 Manager 的 `name/group/startUpTime/lastHeartBeat` 读取；导出没有旧 `customProcess` 或业务 ready 字段，角色来自框架已知的原生身份和组件登记来源。

进程列表展示最近心跳、最近与最大调度延迟、内存和代次。心跳延迟用于观察事件循环调度与同步阻塞，不等同于业务健康；没有心跳的进程显示未采样，不填成零。时间与统计口径如下：

| 数据 | 口径 |
| --- | --- |
| Registry 的 registeredAt、shutdownAt、lastHeartbeatAt、maxHeartbeatDelayAt | 毫秒时间戳 |
| lastHeartbeatDelayMs、maxHeartbeatDelayMs | 相对组件 100ms 采样间隔的延迟毫秒数 |
| memoryUsage、memoryPeakUsage | 字节 |
| Task.startUpTime、Crontab 的执行和错误时间 | 秒级时间戳，由各组件定义 |

CLI 按字段所属组件格式化，不用同一个秒级时间函数直接处理所有记录。

`shutdownAt` 反映 Reporter 的关闭上报。Task 收到停止请求后可能仍有任务排空，因此等待退出还要结合任务状态与系统进程退出确认。心跳、业务接单、排空和实际退出分别表达。

主框架在服务启动时生成本次 `runId`，运行快照及控制请求包含该标识，以区分整个服务重启前后的目标。固定运行描述用于定位 Bridge，并记录启动时确定的实际 `pidFile`；本地 stop/reload 从中取得路径，复用现有 ServerControlService。描述与 PID 文件都不单独证明进程存活或目标身份，操作结果需要明确实际核对范围。PID 存在性检查使用 posix_kill(pid, 0)，失败后立即读取 posix_get_last_error()：ESRCH 表示不存在，EPERM 仍视为存在，其余错误明确报告。本地服务信号控制也使用 POSIX 调用及其错误码，不与 swoole_errno() 混用；Composer 声明 ext-posix 依赖。

Task 和 Crontab 的业务操作调用组件公开方法。操作目标、代次、受理情况及执行结果通过内置 Bridge 返回，批量操作保留每项结果。

## 命令与运行管理

### 命令清单与执行契约

以下省略 `php easyswoole.php` 前缀，按当前命令定义列出保留与新增操作。除 install 外，各内置操作均提供 `--mode`，默认使用 dev；表中列出其余参数及特殊默认值。既有名称、大小写和筛选语义保持不变。

| command/action | 其余保留参数 | 当前行为与 4.x 执行边界 |
| --- | --- | --- |
| `install` | `--with-examples` | 选择示例、确认覆盖并输出摘要；入口生成策略按薄入口设计调整 |
| `server start` | `--d` | 完整应用初始化、环境输出、创建并启动服务 |
| `server restart` | `--d` 默认 true、`--force`、`--timeout` 默认 15 秒 | 等待旧实例退出和实例锁释放后，初始化并启动同一模式的新服务；--d=false 使用前台模式 |
| `server stop` | `--force`、`--timeout` 默认 15 秒 | 默认 SIGTERM，force 为 SIGKILL，等待退出；保留本地控制 |
| `server reload` | 无 | 向 master 发送 SIGUSR1，沿用原生 worker 重载语义 |
| `server status` | `--watch` | Bridge 查询运行环境和 Swoole stats，本地渲染 |
| `process show` | `--watch` | 展示全局 Registry 的运行记录，包括原生和自定义进程 |
| `process kill` | `--pid`、`--group`、`--name`、`--force` | 显式条件直接选择；缺省则多选并确认；运行侧复核目标和发信号 |
| `task show` | `--watch` | 展示当前 Task Worker 接单状态、运行数、本代成功/失败数及启动时间 |
| `task reload` | `--force`、`--rolling`、`--timeout` | 普通批量或逐个重启；timeout 默认每 Worker 30 秒，显式传入要求 rolling |
| `crontab show` | `--watch` | 展示规则、暂停状态、次数、上下次执行时间及错误 |
| `crontab stop/resume/runJobNow` | `--taskName` | 有名称直接操作；缺省则多选、确认后提交运行侧 |
| `crontab stopAll/resumeAll` | 无 | 调用组件对应公开接口 |
| `crontab setCrontabRule` | 必填非空 `--taskName`、`--taskRule` | 运行侧调用 resetJobRule，由组件校验 Cron 表达式 |
| `crontab reload` | `--force` | 重启本服务的 Crontab 进程组，保留当前共享调度状态 |
| `http check` | 无 | 全局初始化后读取 Dispatcher 配置并检查注解声明；不产出文档或创建服务 |
| `http build-doc` | `--output` | 先检查声明，再构建 HTML；默认 RUNNING_ROOT/http-document.html，可使用原生 Document 工厂定制 |

服务启动及状态查询的两列输出通过 Command 的 Text::width() 计算终端显示宽度，中文字段和路径保持对齐，纯英文布局保留原有输出。控制字符在展示位置清洗；Bridge 的原始 data 不承担颜色、对齐或交互。

`process kill` 的 PID、group、name 沿用 OR 精确匹配，不能整理代码时改成 AND。`--watch` 不带值时使用 2 秒间隔，显式间隔必须大于零。`--force` 的 SIGKILL 不承诺业务排空；普通信号已发送也不代表重启完成。

CommandRunner 的现有执行中间件先检查 Input::provided('mode') 且值为严格空字符串的情况，直接抛出 InputException('mode cannot be empty')，交由 Command 统一转为输入错误退出码 2；该判断早于 Core 初始化、Bridge 连接及延迟工厂构造。未传 mode 的默认行为不变；有值但缺少对应配置仍由 Config::loadMode() 报执行失败，退出码 1。帮助在组件内提前返回，继续跳过值校验，不新增校验类或修改 Command 组件。

无参数显示命令列表，仅传组名显示 action 与选项帮助。各层 `--help` 继续检查未知选项，跳过必填和值校验，使用 Command 自身的帮助、拼写建议和颜色能力。JSON 输出沿用 Console 配置，当前未注册全局 `--json` 参数。主框架在统一 bin 入口识别独立的 `--no-interaction` 开关并从本次参数中移除，向 CommandRunner 传入 Console(allowInteraction: false)；未传开关时保持默认行为。入口遵守 `--` 字面参数边界，不修改选项值中的同名文本，不接受该开关的赋值形式。Command 组件、各组参数定义和解析流程保持不变，PHP 直接调用仍显式传入 Console 控制交互。选择、确认与安装使用既有无交互分支，已有文件保留；实时刷新沿用 Console::live() 的禁用检查，`--watch` 与该开关组合直接失败，不自动降级。

`server restart` 先使用独立 Config 读取指定模式配置确定 TEMP_DIR，再从该目录的运行描述读取旧实例实际 pidFile，复用 ServerControlService::stop() 发送信号和等待 Master 退出，再通过 RuntimeInstance::acquire(timeout) 等待旧服务继承的实例锁句柄全部释放；两步共用由 --timeout 指定的 Deadline，默认 15 秒。普通启动 acquire() 默认不等待，重复启动仍立即拒绝。重启确认锁可获取后释放临时句柄，再清理 OPcache、调用既有 Core::initialize(mode)、createServer()、start()；Core 自己重新获取占用锁。restart 不提前使用 runtime 元数据初始化应用，不增加启动阶段或对外事件。运行描述/PID 缺失、停止或等待失败时直接返回失败，不自动改为 start。默认 --mode=dev、--d=true，不根据旧服务猜测生产模式；可显式指定 --mode=produce，--d=false 覆盖配置进入前台，--force 沿用 SIGKILL。此处等待旧实例退出，不等待新管理入口就绪。stop/restart 的 --timeout 必须为正的有限秒数，支持小数；非法值在命令构造和发信号前拒绝。并行运维操作仍由调用者协调。

### 运行实例的定位

运行描述固定为 `TEMP_DIR/.easyswoole/{mode}.json`，实例占用和发布清理短锁也位于该子目录。同一 TEMP_DIR、同一模式定义一个实例身份，只允许一个活实例。RuntimeInstance 显式接收 tempDir 和 mode，只负责文件占用、发布、读取和清理，不读取项目配置。Core 传入启动阶段已确定的 EASYSWOOLE_TEMP_DIR，管理命令传入独立模式配置解析出的目录。

TEMP_DIR 支持代码目录之外的绝对路径，未配置时默认 RUNNING_ROOT/Temp。不同项目使用各自目录；Task/Crontab 的 Socket 和默认 mode.pid 同样受目录及命名约定约束，不仅对 JSON 做哈希隔离。TEMP_DIR 在模式配置中指定，并在 sysDirectoryInit 阶段确定；用户 initialize 执行时目录已准备，不支持在其中迁移运行目录。TEMP_DIR 在运行期间保持稳定，修改前先停止旧实例，再修改并启动；不在代码目录建立定位索引，不搜索旧目录或自动接管其他目录的实例。

```text
TEMP_DIR/
├── dev.pid
├── EasySwoole.dev.Bridge.sock
├── EasySwoole.dev.TaskWorker.0.sock
├── EasySwoole.dev.CrontabWorker.normal.sock
└── .easyswoole/
    ├── dev.json
    ├── dev.instance.lock
    └── dev.lock
```

Bridge Socket 使用 `{SERVER_NAME}.{mode}.Bridge.sock`，与 Task、Crontab 的服务名与模式规则一致，完整路径继续受 100 字节限制。CLI 仅使用描述中的 socketPath 连接 Bridge，不创建 Task/Crontab 或自行计算其 Socket 地址；Bridge 在运行进程内调用已装配的组件。显式 pid_file 配置继续生效，管理操作使用描述中的实际路径；服务名或 pid_file 后来改变，不会让旧实例定位转而推算新路径。

`Core::createServer()` 在创建 Swoole 服务、挂载和启动组件进程前，对稳定的 `{mode}.instance.lock` 取得非阻塞独占锁；已被占用就直接报告实例正在运行，不覆盖现有描述或 Socket。占用覆盖该次服务的生命周期，守护化及 fork 后继续保持；子进程不主动 LOCK_UN，关闭自己的继承句柄即可，避免一个子进程退出释放仍活跃服务的占用。启动失败或服务结束时关闭所持句柄，锁文件不删除。不为重复启动增加自动停旧实例或改名重试流程。

运行描述包含以下普通数据：

| 字段 | 含义 |
| --- | --- |
| `runId` | 本次完整服务启动的标识，子进程换代不改变它 |
| `socketPath` | 实际 Bridge Unix Socket 路径 |
| `masterPid` | 本次服务的 master PID |
| `pidFile` | 启动时最终确定的 MAIN_SERVER.SETTING.pid_file 路径 |
| `protocolVersion` | 管理协议版本 |

master 在既有启动回调发布描述，在其退出阶段做最终清理；工作进程、Task、Crontab、Bridge 退出不删除该文件。不能把全局描述删除挂到所有 fork 子进程都会执行的通用 PHP shutdown。

发布先写同目录临时文件，再原子替换。发布与清理使用稳定的 `{mode}.lock` 做短时互斥，与实例占用锁分开；清理在锁内同时核对当前 PID 为记录的 `masterPid`、`runId` 匹配后删除。短锁只覆盖文件操作，不持锁等待子进程退出，锁文件也不随 JSON 替换或删除。描述目录和文件仅当前用户可访问，直接使用文件锁，不新增锁管理组件。

描述存在不代表服务存活或 Bridge 已就绪，CLI 仍需连接并核对运行标识与协议版本。描述缺失、连接失败和运行标识变化分别明确报告，不为发现实例执行应用初始化，也不扫描任意目录重试。这里复用必要的文件操作，不另建服务发现组件。

### CLI 交互与操作编排

对外保留 server、process、task、crontab 的命令名称和参数。Command 组件负责解析、帮助、退出码及终端能力；主框架命令负责选择、确认、格式化和多步骤编排，运行侧负责身份与业务条件校验、组件调用及发信号。

Task、Crontab、Bridge 等管理能力统一定位为内部入口。服务启动或组件重启期间，允许连接暂时失败、尚无状态或状态不完整；调用沿用组件当前行为，反馈当前结果，由使用者稍后再次查询或操作。服务启动不等待管理入口和全部组件同时就绪，不增加 ready 接口、统一就绪屏障、自动等待、重试或续接流程。显式 `--watch` 仍按用户指定间隔查询，不扩展为后台恢复机制。

运行命令统一通过 BridgeClient 调用 Bridge，Task 滚动重启直接在 TaskCommand 的 reload 中编排，通过 Ability\Bridge 创建当前模式的客户端。BridgeClient 接收动作、普通业务参数、超时预算和独立的 expectedRunId；处理通信和必要协程环境，返回包含 `code`、`message`、`data` 的简单 BridgeReply 回复。`CommandResult` 只在 CLI 层生成，Bridge 不依赖终端对象和命令退出码。

watch 继续使用 `Console::live()` 轮询普通状态快照，颜色、表格和选择菜单都在本地渲染。查询设置有限超时，避免一次无期限调用占住交互刷新；首轮不增加服务端订阅或推流协议。

交互选择完成后提交明确目标；多选提交批量请求，运行侧逐项返回结果，部分失败保留已完成项，不承诺回滚。交互序号只作展示，不代替进程身份或任务名称。Crontab 交互目标可携带选择时的规则和暂停状态，由运行侧复核，避免确认期间对象已变化。

缺省目标的 process kill 和 crontab stop/resume/runJobNow 使用现有 Console 多选和确认；无交互终端要求显式选择条件，不自动操作全部目标。取消选择或否定确认不提交请求；Ctrl+C 遵循 Command 中断处理。显式选择条件保持既有脚本行为，不额外强加确认。

状态刷新回调返回文本或视图，不在活动视图内部调用普通 line 输出。watch 只重复查询，不重复执行变更；查询失败退出刷新并显示错误，退出时恢复终端。重启流程按步骤显示进度和已完成项，不与选择菜单同时占用终端。

Task 滚动重启由 CLI 按“查询、请求重启一个 Worker、等待旧实例退出与新实例接单、再处理下一个”的顺序编排。运行侧按 Task 分组选取目标：滚动单步直接调用 getProcessInfo(id)，普通批量操作才读取 getProcessInfoList()；核对进程 ID、代次与 PID 后统一发送信号，不读取 Task 接单状态，不保存重启预留或阻止后续普通、强制重载。进程退出与重新拉起由宿主及底层进程实现负责，Bridge 返回信号发送结果。单 Worker 仍可重启，但没有连续接单保证。每个 Worker 使用一个轻量 Deadline 作为总预算，各次 Bridge 请求使用剩余时间。这里的等待是用户显式选择滚动重启的完成条件，不作为服务启动或管理入口可用性的统一要求。CLI 中断或通道失败时停止后续步骤，已经发出的操作继续生效；不建立持久化 Operation 中心。

命令按功能分组，只合并纯转发的小 action；滚动重启、复杂多选等按实际长度独立实现，不要求每个 action 单独建类，也不强制把所有逻辑合进一个命令类。

## Task 与 Crontab 装配及管理

### 框架薄适配与配置

保留 `EasySwoole\EasySwoole\Ability\TaskManager::getInstance()` 和 `EasySwoole\EasySwoole\Ability\Crontab::getInstance()`，继续作为组件的薄单例入口，不替换成新的业务门面。现有用户事件及组件配置回调继续使用。

| 入口 | 现有框架配置职责 | 新版接入 |
| --- | --- | --- |
| TaskManager | 读取 MAIN_SERVER.TASK，设置 EASYSWOOLE_TEMP_DIR、SERVER_NAME.mode、Trigger 异常回调 | 保留配置职责，Core 调用 attachRegistry |
| Crontab | 设置 EASYSWOOLE_TEMP_DIR、SERVER_NAME.mode、Trigger 异常回调 | 保留配置职责，业务 register(JobInterface) 完成后由 Core 调用 attachRegistry |

组件的共享 Table、Task ID 原子计数器和进程定义均在父进程准备。业务可在原有 initialize/mainServerCreate 中设置配置、回调和注册 Job，最终登记前完成。内部替换旧 `attachToServer/attachServer` 调用不要求项目在事件中补一次手动挂载。

### Task 管理

`sync()/async()` 业务投递直接调用 Task 组件，不经过管理 Bridge；TaskInterface 的执行和异常回调由组件负责。管理通道只查询状态和操作 Worker。

`status()` 以 Worker 索引返回 `accepting/running/success/fail/pid/startUpTime`。成功和失败计数是本 Worker 本代统计，重启后重新计数，不能当作整个服务累计值。接单、排空以 Task 状态为准，进程身份和心跳以 Registry 为准。

普通 `task reload` 向选中的当前 Worker 发出重启信号，返回逐项发送结果；`--rolling` 还要确认旧实例实际退出与新代次开始接单。只有发信号或 Reporter shutdown 均不足以判定完成，部分完成和失败分别保留。`--force` 可能中断运行任务。

目标在运行侧通过 Task 当前状态与 Registry 核对，CLI 不创建 TaskManager 来获取运行中服务的配置或 PID。`server reload` 不替代此流程，因为 Task Worker 属于自定义进程。

### Crontab 管理

组件在有 Job 时登记一个 Scheduler、一个普通 Worker，以及每个特权 Job 的 Worker；无 Job 时不登记。主框架使用实际登记的进程 ID 和组件分组，不能根据显示名称推导当前随机 ID。CLI 不创建 Crontab 单例来拼接远端进程组。

Job 状态继续由 Scheduler 子进程 `run()` 按现有流程建立。共享 Table 在父进程创建，不要求其中全部 Job 记录也在父进程提前填充。启动初期暂时查不到任务或状态不完整符合内部管理入口的定位，查询和操作沿用组件当前能力，不为此修改组件或增加就绪判断、等待和自动重试。

| 管理操作 | 运行侧使用的公开接口 | 结果语义 |
| --- | --- | --- |
| show | `schedulerTable()` 读取快照 | 展示业务字段，隐藏 needRestJobTimer 等内部标记 |
| stop / stopAll | `stop()/stopAll()` | 暂停后续调度，由组件维护下一次执行时间和重建标记 |
| resume / resumeAll | `resume()/resumeAll()` | 恢复调度，由组件维护定时器状态 |
| setCrontabRule | `resetJobRule()` | 使用组件校验表达式和更新规则，不自行解析 |
| runJobNow | `rightNow()` | 等待本次 Job 执行回复；超时则结果未知 |
| reload | Registry 中属于该 Crontab 的当前进程定义与运行记录 | 运行侧复核并重启组件进程，返回逐项结果 |

移除旧 BaseService 直接写 `isStop` 的暂停与恢复实现，不绕开组件的调度标记。暂停只影响定时调度，不把手动 `runJobNow` 解释为禁用；正在运行的 Job 也不因修改调度状态被撤回。

`rightNow()` 的 Worker 在 `Job::run()` 返回或抛出后回复，并非只返回受理。当前连接和接收分别使用组件内固定的 3 秒等待，未提供调用方总预算参数；外层超时不能中断已开始的 Job，也不能据此断言任务没有执行。框架转换结果时保留执行失败与等待超时的区别，不自动重试。

Scheduler 进程重启继续使用本服务共享表中的暂停、动态规则、次数和错误记录，不重新用初始 Job 声明覆盖。完整服务重新启动会重新准备共享资源，本轮不引入规则持久化、任务队列或自动补跑系统。

## 内置 Bridge

运行管理通道是内部管理入口，使用 Process 的 Unix Socket 进程，与其他自定义进程登记到同一个全局注册器。Bridge 启动、重启或服务退出期间允许暂不可连接，不承诺持续可用；客户端按本次调用结果返回。客户端、协议处理、服务进程和具体运行操作分别承担明确职责。

请求携带动作名称和普通数据，使用长度头与 JSON 传输，动作通过显式注册表分发。协议设置可配置的包大小上限，客户端和服务端检查完整读写。Unix Socket 位于 TEMP_DIR，Bridge 名称为 SERVER_NAME.mode.Bridge.sock，权限遵从进程现有 umask 与部署目录访问控制；Bridge 不主动 chmod 或调整 umask。父进程构造 BridgeProcess 时校验完整 Socket 路径不超过 100 字节，并校验 BRIDGE.maxPacketSize 为正整数，配置不合法直接报错。CLI 滚动等待、BridgeClient 和协议收发统一使用 Internal\Deadline；以单调时钟记录截止时间，remaining() 只返回正的剩余预算，耗尽直接抛出超时异常。BridgeClient 的定位读取、协程调度、连接、完整读写与结果等待共用一次预算；Bridge 读取请求后确定调用时限时沿用接收起点，不重新开始计时。跨进程仍传输相对超时秒数，不传递 Deadline 对象或单调时钟绝对值。涉及 Bridge 自身退出的操作，需要安排应答与退出顺序。

客户端负责通信，服务进程复用 Process 的 Socket 生命周期，协议代码处理帧，运行方法处理明确的业务操作。以上是职责边界，不预设每项各建一个接口或独立类。旧的反射分发、外部 `Package` 和 `StatusEnum` 调用切换为显式动作映射和公开 BridgeReply 回复，不提供远程执行任意命令或方法的入口。

### 动作注册与公开客户端

- `Ability\Bridge` 是轻量单例，只保存 `动作名称 => callable`，构造时不初始化 Core、Server、Process 或连接资源。
- `BaseService::register()` 在既有 `extraHandler()` 中登记内置动作；`BridgeProcess` 接收同一注册表处理请求。用户仍在原有 initialize 或 mainServerCreate 中注册，不改变事件触发顺序。重复名称直接抛出 InvalidArgumentException，不允许静默覆盖内置动作。
- 回调接收业务数组并返回 `Runtime\BridgeReply`。异常由 BridgeProcess 转成失败回复；未登记动作返回失败，不反射调用任意方法。格式化、颜色和交互继续留在 Command。
- 注册表仅用于服务端，客户端无需注册同名动作或加载业务依赖。启动前的注册随 fork 继承；启动后的注册不自动同步。回调实际在 Bridge 进程执行，连接资源在执行进程获取，读取 Worker 私有状态需由业务自己通信。

在 EasySwooleEvent 的 initialize 或 mainServerCreate 中注册：

```php
use EasySwoole\EasySwoole\Ability\Bridge;
use EasySwoole\EasySwoole\Runtime\BridgeReply;

Bridge::getInstance()->register('app.stats', static function (array $arguments): BridgeReply {
    return BridgeReply::success(['scope' => $arguments['scope'] ?? 'all', 'time' => time()]);
});
```

应用初始化后获取客户端，不代表管理进程已经开始监听：

```php
use EasySwoole\EasySwoole\Ability\Bridge;

$client = Bridge::getInstance()->client();          // Core 当前模式。
$produce = Bridge::getInstance()->client('produce'); // 仅读取该模式配置，不初始化 Core。
$reply = $client->call('app.stats', ['scope' => 'cache']);
```

独立管理程序可在加载 Composer 后直接指定目标，无需加载 EasySwooleEvent 或定义框架目录常量：

```php
use EasySwoole\EasySwoole\Runtime\BridgeClient;

$client = new BridgeClient(tempDir: '/data/my-project-runtime', mode: 'produce');
$reply = $client->call('app.stats');
```

TEMP_DIR 和模式在客户端构造时固定，未提供 setMode()，客户端本身不读取项目配置。Ability\Bridge::client() 无参数时使用已初始化应用的实际 EASYSWOOLE_TEMP_DIR 和 Core 当前模式；显式传模式时使用独立 Config 读取该模式的 TEMP_DIR，不要求应用或事件文件已初始化。Ability\Bridge 不缓存默认客户端或另外保存当前模式。

框架命令按本次只读 Input 的身份复用客户端，同一次 watch 只读取一次模式配置；下一次 dispatch（包括相同模式）重新创建客户端，避免跨调用或跨模式沿用旧目录。显式注入的客户端仍直接使用。每次 BridgeClient::call() 重新读取 `{tempDir}/.easyswoole/{mode}.json` 中的实际 socketPath 和 runId，不按服务名重新推算地址，也不缓存上次实例。独立管理程序直接传目录和模式，无需加载主框架配置、Core 或注册业务动作。

`call(string $action, array $arguments = [], float $timeout = 3, ?string $expectedRunId = null)` 的 arguments 只放业务数据。协议顶层的 runId 默认使用当前描述；操作先前快照时显式传入 expectedRunId，避免操作到重启后的新实例：

```php
$client->call(
    'processTerminate',
    ['targets' => $targets],
    expectedRunId: $snapshot->runId
);
```

业务参数自身可以包含 runId、timeout 等同名字段，原样传给动作。BridgeReply 的 code、message、data 保留原语义，收到的 runId 由服务端填写当前实例。只有合法且已执行的内置 processTerminate 请求在完整写出回复后调用 BaseService::afterReply；自定义动作 data 中的 deferred、pid、generation、signal 等字段不会被解释成信号操作。发送失败不执行该收尾，服务实例不匹配也不执行。

不增加回调上下文、Provider 接口、通用收尾钩子、动态注册传播或客户端注册检查。超时不是撤销已经执行操作的保证；发送后失去回复仍报告结果未知，不自动重试。

初始操作包括服务状态、进程列表及登记进程的实例终止、Task 状态及单步重启、Crontab 状态及任务操作。进程终止由运行侧按运行标识、ID、代次和 PID 重新核对；操作范围只包含业务 Worker、Task、Crontab、Bridge 和自定义进程。master、manager 不参与框架进程管理。信号发送成功只表示操作已发出，等待退出或重新接单由相应流程确认。

业务拒绝通过回复表示，连接和协议错误由 BridgeClient 报告。明确区分请求尚未发送、运行侧拒绝和发送后结果未知；发送后断连或超时不自动重试变更，尤其不能自动重复 `runJobNow`。回复只包含业务数据与消息，不包含 ANSI 颜色、表格或确认提示。

`server start` 保持本地启动，`server stop/reload` 仅读取模式配置确定 TEMP_DIR，再从运行描述读取实际 `pidFile`，复用既有本地控制服务，不强制依赖 Bridge 存活，也不为找 PID 文件执行 Core 初始化。描述或 PID 文件缺失就返回现有失败流程，不扫描目录或自动重建配置。远程变更超时后不自动切成本地信号重复执行。涉及 Bridge 自身退出的请求先回复受理，再按退出顺序处理，不提前返回“已经退出”。

Crontab 操作按前文公开接口映射执行；组件内固定等待不等于 Bridge 总预算。超时保留结果未知状态，由调用方决定后续查询。需要改变组件等待能力时通过组件公开接口处理，不在框架绕过协议或重做一套调度。

主框架的 Composer 直接依赖中移除外部 Bridge；现有 Socket 组件的直接引用核对完成后同步清理。Component 使用独立发布的 3.x 基础能力（当前验证 3.0.1），DI 和 Event 分别使用 Container 与 Event 子命名空间；本次进程接入通过独立 Process 完成，不依赖旧 Component Process。

## HTTP 分发约定

主框架提供以下默认约定：

| 项目 | 默认行为 |
| --- | --- |
| 控制器命名空间 | App\HttpController |
| 控制器目录 | DispatcherConfig.controllerDir 默认空，按 Composer 的 App/ 映射自动加载；命令扫描默认 EASYSWOOLE_ROOT/App/HttpController |
| Router | App\HttpController\Router |
| 最大解析深度 | 沿用 HTTP 组件默认值 5 |
| 默认路由行为 | 先匹配 Router，未匹配时按控制器路径解析 |

命名空间、控制器目录或深度需要定制时，在 EasySwooleEvent::initialize() 中直接设置框架 Dispatcher 实例持有的原生 DispatcherConfig；服务分发和 HTTP 命令读取同一配置。框架不增加 HTTP_DISPATCHER_CONFIG 标量键、另一个 DI 配置对象或控制器目录索引。目录未显式设置时保持现有 Composer 自动加载，HTTP 工具只在扫描侧使用默认目录，不为生成文档改变运行时解析方式。Router::initialize() 继续登记业务路由；HTTP 工具不执行该方法，需要命令复用的配置应放全局 initialize，而非 mainServerCreate 或 WorkerStart。

保留 HTTP_GLOBAL_ON_REQUEST、HTTP_GLOBAL_AFTER_REQUEST 和 HTTP_EXCEPTION_HANDLER，用于用户请求、结束与异常处理。业务生命周期和事件不变。这三个钩子在启动阶段完成注册，运行期间不支持动态修改。默认 onRequest 在每个 Worker 的首次请求中通过 DI 读取一次并缓存，未注册的 null 也一并缓存；不增加 Core 属性、WorkerStart 回调或缓存失效机制。Request、Response 和异常处理器本次请求的停用状态仍逐请求独立，失败处理器的停用不修改缓存。

## Dispatcher 的归属与初始化

继续使用框架的 `Internal\Http\Dispatcher` 薄子类作为默认实例入口，提供默认控制器约定。默认 request 回调直接构造请求和响应、首次读取并缓存用户钩子、调用 dispatch()，应用无需提供配置对象。

Dispatcher 复用 HTTP 4.x 的懒初始化：首次实际执行 dispatch() 时初始化 Router 和路由匹配器，组件自身协调并发初始化。主框架不在 WorkerStart 中提前初始化 Dispatcher，也不额外创建初始化协程。初始化异常进入现有 HTTP 异常与响应提交流程，默认 500、结束钩子和提交规则保持不变。原始 request 被用户接管，或请求钩子提前结束分发时，不创建和初始化未使用的 Dispatcher。

需要提前初始化的应用，可在 mainServerCreate() 中通过 EventRegister::add(EventRegister::onWorkerStart, ...) 自行登记回调，在有效协程环境调用现有 Dispatcher::getInstance()->initialize()。预初始化的时机及异常处理由应用决定。全局 WorkerStart 及其余公开事件的名称、参数和用户回调顺序不变，ServerManager 仍直接绑定最终事件列表。

每个请求独立创建 `Request` 和 `Response`。单例 Dispatcher 及其配置只存放可复用的路由和定义信息。请求数据、响应、业务控制器、绑定后的 DTO 和当前用户等状态由请求对象或请求上下文持有。

## HTTP 请求生命周期

请求入口按下表执行。

| 阶段 | 操作 | 结束条件 |
| --- | --- | --- |
| 创建请求对象 | 封装 Swoole 请求与响应 | 构造失败仅记录异常并返回，不保证错误响应 |
| 全局请求钩子 | 调用 `HTTP_GLOBAL_ON_REQUEST` | 返回 `false` 时跳过 Dispatcher |
| HTTP 分发 | 路由、控制器与注解处理 | 正常返回或产生异常 |
| 全局结束钩子 | 调用 `HTTP_GLOBAL_AFTER_REQUEST` | 每个已进入请求流程的请求执行一次 |
| 提交响应 | 按 HTTP Response 生命周期提交 | 完成后结束该请求 |

路由参数由 HTTP Dispatcher 写入 Request。注解层读取路由结果，负责 `#[OnRequest]`、原生 `onRequest()`、参数绑定和 API 执行顺序。HTTP 控制器的 `__hook()` 负责控制器异常与 `afterAction()`。

全局请求钩子返回 `false` 时，项目可以已经准备好响应。入口继续执行全局结束钩子，并提交当前响应。

## 异常与响应提交

异常处理要区分来源和处理结果，避免重新调用同一个失败的异常处理器。

| 情况 | 拟定处理 |
| --- | --- |
| 控制器 `onException()` 正常处理 | 继续组件生命周期，入口提交当前响应 |
| 全局请求钩子或 Dispatcher 抛出未处理异常 | 请求入口处理异常，随后执行全局结束钩子 |
| 全局结束钩子抛出 | 请求入口记录并处理该异常，结束钩子执行到此结束 |
| 已配置的异常处理器自身抛出 | 记录原始异常与处理器异常，按响应状态决定能否准备默认 500 |
| 响应已逻辑结束 | 按 HTTP 组件约定提交已经准备好的响应 |
| 分块已发送或响应已实际提交 | 记录后续错误，按可用状态结束输出 |
| `send()` 返回失败或抛出 | 记录提交失败及异常，结束此次提交尝试 |

Request、Response 构造或请求钩子读取失败时，入口只记录异常并返回，不执行请求及结束钩子，也不额外尝试原生 500。正常收尾不预检原生 `isWritable()`，以 `send()` 的实际返回或异常为准。

默认 500 的正文使用通用错误消息，异常摘要交给 `Trigger` 和日志。DefaultTrigger::throwable() 直接沿 getPrevious() 从外层遍历到根因，每层记录类型、消息、文件和行号，后续层以 Previous 标记，不调用异常字符串转换或输出调用栈；整条链合并为一次 ERROR 日志，原有默认分类、自定义分类及日志监听器顺序不变。完整堆栈由项目自定义 Trigger 按需记录。业务自定义参数错误、HTTP 状态码和 JSON 结构由控制器或项目异常处理器提供。

框架使用组件默认的异常向外传播行为，统一由请求入口的 HTTP_EXCEPTION_HANDLER 处理。处理器自身抛出时，记录原始异常和处理器异常，然后按响应状态准备通用 500；不再次调用同一个处理器。无需配置对象注入优先级或额外的请求异常标记。

`Response::end()` 是逻辑结束，`send()` 执行实际提交。默认异常处理先调用 `reset()`；成功后设置 500 并写入通用正文，旧正文、文件和全部业务响应头（包括 Cookie、CORS）均清除，所需字段可由结束钩子重新设置。重置被拒绝时保留原响应：已逻辑结束的内容继续提交，已开始的分块只结束输出，已提交或 detach 的响应不再操作。入口只安排一次最终提交，提交返回 false 或抛异常均交给 Trigger，不再次进入用户异常处理器，也不重试或补发 500。

## 安装生成的 HTTP 示例

`Router._php` 改为下面的接口形式。

```php
use EasySwoole\Http\AbstractInterface\RouterInterface;
use EasySwoole\Http\DispatcherConfig;
use FastRoute\RouteCollector;

class Router implements RouterInterface
{
    public static function initialize(
        RouteCollector $routes,
        DispatcherConfig $config,
    ): void {
        $routes->get('/hello/{who}', '/index/test');
    }
}
```

`Index._php` 的欢迎页和测试接口都使用 `#[Api]`。测试接口通过 `#[Param(from: ParamFrom::ROUTE)] string $who` 接收上述路由参数，并演示缺失或非法输入的响应。示例保留 `actionNotFound()`，未找到 action 时设置 404 状态和 HTML Content-Type，读取包内 `Resource/Http/404.html`；与欢迎页使用相同的包路径定位方式，不增加全局 404 接管。

示例的参数异常读取 `getFieldPath()`、`getMessageKey()` 和 `getMessage()`，请求方法错误使用组件对应异常。未处理的异常继续向外传递，由项目或默认全局策略记录。

内置 `http` 组由单个 HttpCommand 实现，支持 check 和 build-doc，两者均默认初始化应用，mode 默认 dev。命令在初始化后读取现有 Internal\Http\Dispatcher::getInstance()->getConfig()，使用其 namespacePrefix 和 controllerDir；目录为空时只在扫描侧沿用 EASYSWOOLE_ROOT/App/HttpController，不为文档修改 Dispatcher 的自动加载行为。命令不调用 Dispatcher::initialize()，不执行 Router、不创建 Server、不触发 mainServerCreate 或 WorkerStart，也不连接 Bridge。

check 调用 AnnotationChecker::check(directory)，成功返回退出码 0 与扫描路径，异常交给 Command 统一失败流程。build-doc 先检查声明，再从 DI 获取原生 Document::class 服务；未登记时用实际目录和命名空间创建 Document，调用 scan2Html() 后写出 HTML。默认文件 RUNNING_ROOT/http-document.html，--output 可指定绝对路径或相对 RUNNING_ROOT 的路径，必须非空；输出父目录由调用者准备。生成成功后覆盖指定产物，不询问覆盖，失败不自动修改配置或切换输出。源码/声明或 HTML 生成失败时不会触碰已有产物。参数校验早于应用初始化，帮助无需加载应用配置。

项目需要名称、Host、规则说明或自定义路由路径时，在全局 initialize 中按已有 DI 接口登记 Document 工厂，直接复用注解组件配置，不增加文档配置接口、额外命令 Provider、--path/--namespace 或 --config 文件。Document 的配置只负责文档，DispatcherConfig 不包含自定义路由 URL；命令不通过反射或执行 Router 猜测映射。Resource/EasySwooleEvent._php 的延迟工厂示范为 Index::test 设置 /hello/{who}，实际执行工厂时读取当前 Dispatcher 配置，保证控制器配置在 initialize 中调整后仍生效。

删除 Resource/http-document._php，安装不再生成 http-document.php，也不删除用户已有脚本；安装成功提示 http check 和 http build-doc。文档默认输出到运行根目录，部署由项目决定。包内源码扫描仍不支持，phar:// 扫描路径明确报错；在打包前的源码项目执行检查和构建，不自动解包，也不改变 PHAR 服务自身的双根目录运行方式。

新安装验收直接使用生成的文件，以真实 HTTP 请求检查欢迎页、路由、参数异常与文档调试请求。

## 根目录与部署

沿用应用根目录 `EASYSWOOLE_ROOT` 和运行根目录 `RUNNING_ROOT` 的职责，由启动器独立提供并在包内统一使用。控制器、DTO 和项目模板来自应用目录，配置仍按运行根优先、应用根回退的既有规则加载；安装生成文件位于运行根；实例描述、锁、默认 PID 和组件 Socket 位于 TEMP_DIR；日志遵从 LOG.dir 与显式 log_file 配置。只读项目部署时将 TEMP_DIR 配置到外部可写目录，并将 LOG.dir 配置到可写位置（例如 TEMP_DIR/Log）；默认 RUNNING_ROOT/Log 不变。文档构建产物仍通过 --output 指定可写位置。框架自带资源从包内定位，自动加载来源由启动器确定，不与两个根目录强制绑定。

HTTP 运行时分发与自动加载按双根目录和 PHAR 路径验证，不因声明扫描受限而禁止包内运行服务。当前 Annotation 包内源码扫描不支持，采用构建前检查和生成文档；待组件修复反射与 PHAR 路径判断并通过回归后，再开放包内检查与文档生成。框架不绕过组件私有实现补一套路径解析。

## 代码组织

框架默认实现集中到 `src/Internal`：BridgeProcess 与 BaseService 负责管理进程和内置运行操作，Command 负责内置命令及其支持逻辑，Http 负责默认请求分发与收尾。应用注册自定义命令使用公开的 `Ability/CommandRunner.php`，通过独立 Command 组件已有的 Provider 接口接入。这里只整理目录和命名空间，继续使用现有具体类。

事件注册和服务实例归入 `src/Runtime`，分别为 `EventRegister.php` 与 `RuntimeInstance.php`。事件接口、安装模板及应用示例统一引用 `EasySwoole\EasySwoole\Runtime\EventRegister`，事件名、参数形式和 set/add 语义保持原样。

CommandRunner、Bridge、TaskManager、ProcessRegistry、Crontab 统一放在 `src/Ability`，命名空间为 `EasySwoole\EasySwoole\Ability`。这些入口承担命令装配、Bridge 动作注册、独立组件接入和全局实例获取；客户端及回复放 Runtime，运行进程与内置服务放 Internal/Bridge。Task、Crontab 仍通过同一个 ProcessRegistry 挂载，Core 主流程和事件调用时机保持原样。

Core 保留现有主流程方法和公开生命周期，协调 TCP、HTTP、WebSocket 服务及附属监听，并装配依赖。默认 HTTP 请求的构造、全局请求钩子、Dispatcher 分发、全局结束钩子和响应提交集中在 Core 的 onRequest 回调中；删除 RequestHandler 及其懒加载缓存。共用异常处理放在 Core 私有方法中，失败的自定义处理器只在本次请求内停用。事件名称、参数形式、触发阶段和用户回调顺序保持原有约定。

请求回调直接呈现执行顺序，构造失败只记录异常并返回，不尝试原生 500；已提交或 detach 后不再提交。入口不预检原生可写性，按 send() 的实际返回或异常记录提交失败。默认控制器约定由框架 Dispatcher 自身提供，业务属性和 DTO 由注解组件管理。文件拆分以最终实现的长度和测试边界判断。

内置命令参考 3.8.1 的组命令组织：ServerCommand、ProcessCommand、TaskCommand、CrontabCommand、HttpCommand 各自集中声明 action 并通过 Input::action() 在组内处理；InstallCommand 直接执行安装。六个类直接实现 CommandInterface，删除 FrameworkCommand、FrameworkAction 和逐 action 的包装类。空 action 由 Command 组件统一展示分组帮助，定义读取不创建业务依赖，也不初始化 Core。BridgeClient 在每次命令分发时按输入模式准备，同次 watch 复用、下一次分发重新定位，本地安装及 server start/stop/reload/restart 不创建它。

ProcessCommand 直接持有列表、筛选和交互逻辑，运行标识来自本次查询快照，不保存在可变操作状态中；标签格式在组内复用。CrontabCommand 共用暂停、恢复和立即执行的选择、确认与批量提交流程。ProcessCommand 与 CrontabCommand 的确认直接复用 Console::confirm()，非法输入重新询问，默认否，EOF 取消。Crontab 的这三个任务操作统一返回按任务名索引的 code/message 结果数组，保留 unknown，不再将展示字符串放入单任务 data。TaskCommand 的滚动 reload 在 Worker 列表为空时明确失败，不等待或自动重试；正常重载直接输出进度并返回本次已完成的 Worker，不额外提供重载器、进度回调或完成结果读取接口。协议收发、运行实例文件和请求生命周期各有完整职责，继续保留；公开的 CommandRunner、Bridge、ProcessRegistry、TaskManager、Crontab 入口及内部 Dispatcher 承担共享实例及组件装配，也予以保留。

入口复用现有 CommandRunner，通信复用 BridgeClient，进程运行复用 Process。运行描述读写和显式动作映射直接在相关实现中处理，不额外建立模板管理、服务发现或通用 RPC 框架；简单结果不要求逐动作 DTO、工厂或策略类。必要约束用于保证正常启动、进程资源归属和协议边界。类型和参数错误交给现有 PHP 或组件校验；调用方重复初始化等错误用法不增加状态机、自动修复或多级回退。

PHP 类型统一通过顶部 use 导入，代码正文使用短类名，规则见 [AGENTS.md](AGENTS.md)。此前省略可见性的方法补齐显式 public，保留参数、返回值和 static 声明，方法语义与对外调用保持不变；README、设计说明和注释采用中文。

## 验证与实施

1. 完成项目 require 入口、包内 bin 脚本、bootstrap 定义/工厂注入和默认初始化策略，验证帮助、错误输入、初始化例外、两类入口及已有项目文件保留。
2. 使用已核实的 Process、Task 3.0.2+、Crontab 2.0.2+ 正式版本接入全局注册器与原生 worker 监控，沿用组件既有生命周期，不兼容旧 Process API。
3. 接入实例占用锁、master 所有的运行描述和内置 Bridge，先验证服务状态与进程查询，再替换本地 PID 定位、进程操作、Task 与 Crontab 命令内部调用。
4. 接入 HTTP 4.x 和 Annotation 5.x，验证 Core、DispatcherConfig、Router 和 Controller 之间的真实请求链路。
5. 用可计数的钩子覆盖请求成功、中断、异常处理器抛出和提交失败。
6. 更新安装资源，以临时项目验证空目录安装后的完整流程，以及形参、DTO、路由、JSON、上传、鉴权和文档。
7. 独立脚本启动框架，再用另一进程执行 CLI，验证心跳阻塞、进程换代、业务排空、Crontab 状态保留及退出码。
8. 在 PHP 8.2 与支持的较新环境执行相关测试，验证并发隔离、目录分离部署及约定的 PHAR 能力。

命令与入口的验收重点如下。

| 场景 | 验收要求 |
| --- | --- |
| 两类命令入口 | 相同参数得到相同结果，参数只去掉一次脚本名，退出码由外层脚本返回 |
| 路径与部署 | 改变 cwd、自定义依赖路径、应用与运行根分离、PHAR 包内外资源定位均正确 |
| Core 主流程 | 原有链式调用可启动 TCP/HTTP/WebSocket；默认事件先注册，用户 mainServerCreate 可 set 完整替换或 add 追加 |
| 用户事件 | 原有 EventRegister 参数和列表顺序不变，显式 request 接管与附属监听仍可用；原始 request 接管不加载默认 Router |
| 配置更新 | Worker reload 不重新加载父进程配置；完整服务重启后重新加载应用配置 |
| PHAR 扫描 | 声明检查和文档生成在打包前完成，当前不在包内执行源码扫描 |
| 命令初始化 | 普通命令默认初始化且先于延迟工厂；action 覆盖组策略；帮助和非法输入不初始化；安装跳过、管理仅读取定位配置；watch 只初始化一次 |
| HTTP 工具 | 复用实际 Dispatcher 目录与命名空间；check 不产出文件；build-doc 使用原生 Document 工厂并保留路由映射；失败保留旧产物；不创建服务 |
| 全局 Registry | 原有事件中登记自定义进程，组件共用父进程实例，只挂载一次；定义列表与运行记录查询区分正确 |
| 原生监控 | 仅业务 Worker 接入 Reporter，采用 100ms 口径，用户同步阻塞可见；只清理自己的心跳 Timer；master、manager 不进入框架进程登记 |
| 运行描述 | 描述与锁遵从实际 TEMP_DIR，外部目录和只读项目可用；只有 master 发布和最终清理，Worker/Task/Crontab/Bridge 重启不删除；旧实例不删除新描述 |
| 实例占用 | 同 TEMP_DIR 和模式的并发启动只允许一个实例；占用锁与描述短锁分开，守护化及子进程退出不提前释放占用 |
| 本地服务控制 | stop/reload 不初始化；Bridge 故障时仍读实际 pidFile；restart 默认 dev/守护模式，stop/restart 的 timeout 默认 15 秒，停止失败不启动，旧实例退出后才初始化 |
| CLI 无交互 | 真实 TTY 中开关强制关闭本次交互；不传保持原行为；-- 后的同名文本保留；安装不覆盖旧文件，watch 组合失败 |
| Bridge 扩展 | 启动前注册、同名报错、客户端无需注册；固定 TEMP_DIR/模式但每次重读实例描述；业务 runId 不占协议字段，自定义 data 不触发信号 |
| HTTP 缓存与日志 | 三个钩子各 Worker 读取一次，包括 null；异常停用不跨请求；无 Hook 的协程文件锁等待不阻塞其他协程，写入失败返回 false |
| 目标换代 | `runId` 或目标代次变化时拒绝旧请求，不把陈旧 PID 当作当前目标 |
| 交互与批量 | 文本和 JSON 输出遵循 Command 组件约定，部分失败保留逐项结果 |
| Task 管理 | sync/async 直接走组件，Worker 接单和本代统计正确，普通重启与 server reload 语义区分 |
| Crontab 管理 | 原有事件注册 Job 可用，按组件当前状态操作；Scheduler 重启保留状态，立即执行超时不误报未执行 |
| 内部管理可用性 | Task、Crontab、Bridge 启动或重启期间暂时无状态或连接失败可接受，不阻塞服务启动，不新增自动等待重试 |
| 滚动重启 | Bridge 只核对目标与发送信号，不保存重启状态；CLI 按剩余预算等待退出与接单，中断不继续发起下一步 |
| 通信与恢复 | 发送后超时显示结果未知，不自动重试变更；Bridge 故障时本地服务控制仍可用 |

运行目录回归覆盖只读项目、外部 TEMP_DIR、模式配置根目录优先级、独立读取不污染全局配置、watch 单次读取与下次分发重新定位，以及 Bridge/Task/Crontab Socket 命名和目录一致性。

测试重点放在组件和主框架的连接位置，复用组件自己的参数与规则测试。真实进程测试使用临时目录、回环地址与独立端口，并在结束时回收测试进程。

## 已确认实现与后续边界

| 事项 | 已实现选择 | 后续边界 |
| --- | --- | --- |
| 命令初始化 | bootstrap 注册，解析与校验后默认初始化，延迟构造和执行；安装跳过，运行管理只读定位配置 | 重复初始化和同进程环境切换由调用者负责，restart 保留自身先停后初始化顺序 |
| 路由与钩子 | Dispatcher 首次分发懒初始化；三个全局钩子在各 Worker 首次请求缓存 | 应用可自行在 WorkerStart 预初始化，运行中不动态替换钩子 |
| 默认 500 正文 | 通用消息，默认日志记录每层异常摘要和 previous 链，不含调用栈 | 当前没有开发期详情开关；如需提供，另行明确方案 |
| 文档生成 | http check/build-doc，读取已初始化的 Dispatcher 配置，可注入原生 Document 工厂 | 安装不再复制文档脚本；自定义路由通过文档 pathMap 显式登记 |
| PHAR | 保留双根目录服务运行，声明检查和文档在构建前完成 | 包内扫描路径明确失败，待组件支持后再开放，不自动解包 |

## 首版实现与验证入口

首版保留 Core 的公开启动链和用户事件，使用 Component 3.x、统一 ProcessRegistry、master 所有的运行描述，以及内置 Unix Socket Bridge。项目入口只 require Composer bin，统一启动实现在 `bin/easyswoole.php`；HTTP 请求边界集中在 Core 默认 onRequest 回调；不新增通用生命周期或运维操作中心。

Bridge 通过启动前显式登记的动作表分发，内置动作与自定义动作共用注册入口，同名直接报错。终止 Bridge 自身时，先完整写出受理回复，再复核代次并发出信号，不用任意定时延迟猜测回复何时完成。master、manager 由 Swoole 管理，框架仅保留服务定位与 server stop/reload/restart。普通查询不等待组件就绪；Task 显式滚动重启仍按单 Worker 总预算等待退出与新实例接单。

单元回归执行 `php vendor/bin/phpunit`。真实进程验收执行 `php tests/Integration/run.php`，测试临时项目内包含原生 Worker、自定义进程、两个 Task Worker 和 Crontab；CLI 在另一进程调用。脚本验证 HTTP 与声明文档、进程心跳、master/manager 不登记与进程操作范围、组件重启、Bridge 自身重启、实际 PID 路径、守护模式、原始 request 接管、mainServerCreate 事件覆盖及直接 ServerManager 启动，失败保留日志。最近一次完整单元回归在 PHP 8.4.27、Swoole 6.2.4、HTTP 4.0.2 上通过 363 个测试（2098 个断言）；真实进程验收最近通过 191 项检查，此前 Composer 清单与平台检查已通过。其中新增回归覆盖默认初始化与元数据覆盖优先级、延迟工厂的业务依赖、HTTP 实际扫描及文档生成、路由映射、真实 TTY 的无交互入口、控制台日志的终端颜色及重定向和 NO_COLOR 行为、无用户名映射时继续启动并在启动和状态中展示数字 UID、start 守护参数覆盖与未传参数保留配置、空 mode 输入错误与配置缺失执行失败的语义区分、restart 默认值及共享退出预算，以及只读项目使用外部 TEMP_DIR 完成启动、查询、组件管理、完整 restart 和 stop。PHP 8.2 与完整 PHAR 服务部署仍需在相应环境补充验收，不以当前机器的测试替代这些部署检查。
