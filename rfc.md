# EasySwoole 4.0 设计提案

`4.x` 已完成首版开发，尚未正式发布。4.0 将 HTTP 处理升级到 HTTP 4.x 和 HTTP Annotation 5.x，统一进程登记与运行管理，保留应用原有的启动链和全局事件调用顺序。

本文说明设计取舍和验收范围。维护代码时可直接查阅[实现设计](design.md)和[命令清单](design.md#命令清单)。

[兼容边界](#兼容边界) · [职责划分](#职责划分) · [设计决策](#设计决策) · [依赖基线](#依赖基线) · [发布与验收](#发布与验收)

## 兼容边界

应用仍可用同一条调用链启动 TCP、HTTP 或 WebSocket 服务，并配置附属监听。

```php
use EasySwoole\EasySwoole\Core;

Core::getInstance()->initialize($mode)->createServer()->start();
```

| 范围 | 4.x 约定 |
| --- | --- |
| 全局事件 | 保留 `EasySwooleEvent::initialize()` 和 `mainServerCreate($register)` 的调用顺序及参数形式。事件类型改用 `EasySwoole\EasySwoole\Runtime\EventRegister` |
| 事件覆盖 | 默认回调先登记。`add()` 追加，`set()` 替换整个事件列表，应用接管相应职责 |
| 命令 | 延续组命令和已有参数。增加 `server restart`、`http check`、`http build-doc` 以及服务停止和重启的 `--timeout` |
| 业务组件 | 保留 `TaskManager` 与 `Crontab` 的单例和使用方式，约定在 `mainServerCreate()` 中配置 Task、注册 Job |
| 自定义进程 | 改用独立 Process 组件及全局 `ProcessRegistry`。移除旧 `EasySwoole\Component\Process` 的登记和控制接口 |
| HTTP 应用 | 使用新版控制器、`#[Api]`、形参 `#[Param]` 和 `RouterInterface`。安装示例保留欢迎页和 404 页 |
| 项目入口 | 首次采用 4.x 时将旧管理脚本换为只加载 Composer bin 的入口。以后升级由依赖包提供新实现 |

## 职责划分

| 归属 | 负责的决策或数据 | 实现说明 |
| --- | --- | --- |
| 主框架 | 加载配置、启动服务、安排事件顺序、装配组件、管理实例文件 | [Core 生命周期](design.md#core-主流程与事件) |
| 独立 Command 组件 | 命令定义、解析、参数校验、帮助和终端交互能力 | [命令入口](design.md#命令入口与初始化) |
| 主框架命令 | 选择运行模式、确认目标、在本机发信号、编排多步操作、呈现结果 | [服务控制](design.md#命令与服务控制) |
| Bridge 3.x | 通过本机 Unix Socket 调用管理服务和应用命令 | [通信与扩展](design.md#bridge-通信与扩展) |
| 框架 `BaseService` | 提供运行时快照，转发组件已有的操作接口 | [内置动作](design.md#内置动作与调用方职责) |
| Process | 自定义进程运行、进程定义、共享运行记录和心跳 | [登记与心跳](design.md#进程登记与心跳) |
| Task、Crontab | 各自的进程定义、任务执行和调度状态 | [组件管理](design.md#task-与-crontab) |
| HTTP、HTTP Annotation | 路由、控制器生命周期、请求和响应、参数绑定、校验与文档生成 | [请求与响应](design.md#http-请求与响应) |
| 应用 | 业务依赖、权限、路由规则、错误响应和自定义命令 | [扩展时机](design.md#配置阶段) |

框架复用组件公开接口。组件独立使用时，调用者可自行创建注册器并决定如何启动进程。框架负责提供全局入口和一次性装配。

## 设计决策

### 命令统一初始化

CLI 入口和 Core 构造方法共用 [Environment::clearCache()](src/Internal/Environment.php)。CLI 在加载 `bootstrap.php` 前清理缓存，直接启动 Core 时在加载事件文件前清理。一次启动只清理一次，帮助、安装等跳过应用初始化的命令也执行这一步。

启动和管理同一个服务时，必须能找到同一份运行描述。应用可以在 `EasySwooleEvent::initialize()` 中动态设置 `TEMP_DIR`，因此 `server stop` 等管理命令也要执行这个事件。业务命令和 HTTP 工具同时获得应用注册的依赖与配置。

CommandRunner 直接注册六个轻量的内置命令实例。第三方命令可在 `bootstrap.php` 中注册实例或延迟工厂。内置管理命令在执行时按当前模式取得 Bridge 客户端。

输入校验通过后，需要运行环境的命令先按模式调用一次 `Core::initialize()`，再执行命令。使用延迟工厂时，工厂在初始化完成后才创建命令实例。`--watch` 只重复查询。帮助、安装、无效输入和显式声明 `runtime=false` 的命令跳过应用初始化。

启动方指定运行模式。命令行由 CommandRunner 校验 `--mode`，缺省使用 `dev`，显式指定的 `0` 原样保留。Config 负责定位和读取模式文件，文件缺失或内容无效时抛出异常，命令报告失败，不回退到其他模式。

应用通过 `Core::getInstance()` 获取单例。Core 在加载模式文件前固定运行模式，配置文件和 `EasySwooleEvent::initialize()` 均可读取模式，但不能再修改。每个 Core 实例只允许开始一次初始化，失败后也不能重试。需要再次初始化时应启动新进程。详见[运行模式与初始化](design.md#运行模式与初始化)。

普通查询输出详细信息。`server status`、`process show`、`task show`、`crontab show` 加上 `--watch` 后，每个指标、进程或任务占一行。主框架提供完整表格，Command 负责分屏、按键和终端恢复。翻屏与调整窗口大小只重绘当前快照，不请求 Bridge。详见[选择、确认与刷新](design.md#选择确认与刷新)。

`dev.php` 等模式文件提供默认值。用户 `initialize()` 返回后，Core 才创建运行目录、定义 `EASYSWOOLE_TEMP_DIR` 和 `EASYSWOOLE_LOG_DIR`，再补齐默认 PID 和日志文件路径。初始化期间通过 `Config` 读取和修改目录。动态路径须在同一模式的各次调用中保持一致。

任一阶段抛出异常即中止本次操作。`server restart` 先初始化应用，成功后才停止旧实例，等实例锁释放再使用同一份配置创建新服务。初始化失败时旧服务继续运行。

### 运行文件统一放在 TEMP_DIR

应用显式配置 `TEMP_DIR`、`LOG.dir`、`MAIN_SERVER.SETTING.pid_file` 或 `MAIN_SERVER.SETTING.log_file` 时，**必须使用绝对路径**。守护进程和管理命令的工作目录可能不同，同一相对路径可能指向不同的文件。调用者负责保证路径正确，框架不校验或转换相对路径。

同一 `TEMP_DIR` 和模式只允许一个实例占用。`createServer()` 取得独占锁后，先清除上一实例的运行描述，再创建服务。锁句柄随 fork 继承。用户的 `onShutdown` 回调执行期间仍持锁，`ServerManager::start()` 在原生 `start()` 返回后关闭本进程的句柄。最后一个持锁句柄关闭时，实例才释放占用。

默认 `onStart` 发布本次运行描述，记录实际 PID 文件和 Bridge Socket 路径。在此之前，依赖运行描述的管理命令可暂时不可用。默认 `onShutdown` 按 `runId` 清理本次描述。BASE 模式下这两个事件可能在不同进程执行。PID 文件由 Swoole 创建和删除，CLI 仅读取。强杀后可保留现场排查，实例锁释放后可直接重新启动。

项目目录可以只读。运行描述、锁、默认 PID、Bridge、Task 和 Crontab 的 Socket 都位于 `TEMP_DIR`。日志和文档产物可单独指定可写位置。保留应用根与运行根分离的部署方式。迁移目录前先停止旧服务，详见[运行目录与实例](design.md#运行目录与实例)。

### 进程登记与业务状态

在 `mainServerCreate()` 中配置 Task、注册 Crontab 任务和自定义进程。全局 `ProcessRegistry` 在父进程首次使用时创建，Core 在 fork 前统一挂载。管理命令通过 Bridge 查询运行中的服务，无需在 CLI 创建这些共享表。

`Ability\Bridge` 组合 Bridge 组件。应用在 `bootstrap.php`、`initialize()` 或 `mainServerCreate()` 中调用 `Bridge::getInstance()->getCommandContainer()->set($command)` 登记组件命令。框架保留命令名 `BaseService`，装配时发现同名命令会拒绝启动。CLI 在初始化后通过 `Bridge::getInstance()->client()` 连接当前模式的服务。详见[Bridge 通信与扩展](design.md#bridge-通信与扩展)。

**Bridge 负责查询运行时数据和转发已有组件接口。** Command 负责目标选择、操作编排、进程信号、等待和展示。组件自身负责业务语义和生命周期。新增管理命令应先复用现有查询和组件操作。

原生业务 Worker 启动后登记自身并上报心跳。master、manager 由 Swoole 管理，日常列表和单进程操作不包含它们。

心跳延迟可以揭示同步阻塞。`taskStatus` 直接返回 Task 组件的 `status()`，接单能力由 `accepting` 表示。进程身份和代次通过 `processInfo` 查询。Crontab 的暂停、规则和执行记录由调度器维护，Scheduler 换代后可复用同一服务的调度状态。完整服务重启会重建共享资源。

### 管理命令的完成条件

Bridge、Task 和 Crontab 属于内部管理入口，服务启动和组件换代期间可以暂时不可用。普通查询返回当时的结果。命令成功时能确认的结果取决于具体操作。

| 操作 | 成功回执的含义 |
| --- | --- |
| `server reload` | 已向 Swoole PID 文件指定的进程发送重载原生 Worker 的信号 |
| `server stop` | 已确认 Swoole PID 文件指定的进程退出，并观察到实例锁释放 |
| `server stop --force` | CLI 对快照中的每个目标成功发送 SIGKILL 或确认该 PID 已不存在。仍需另行确认服务整体退出 |
| `server restart` | 普通停止成功后执行启动流程，默认 dev、守护运行 |
| `server restart --force` | 快照强杀成功并等到实例锁释放后执行启动流程 |
| `process kill` | CLI 取得进程快照后直接发信号，逐项报告发送结果。选中 Bridge 也遵循相同流程 |
| `task reload`、`crontab reload` | CLI 按 `processInfo` 的 `component` 筛选进程，发送信号后返回，不等待换代 |
| `crontab runJobNow` | 收到本次执行的回复。等待超时时结果未知，框架不会自动重试 |

Task 和 Crontab 的重载用于批量恢复进程。CLI 从一次进程快照确定目标，即使 Worker 无法接单也可以发信号。默认使用 `SIGTERM`，`--force` 使用 `SIGKILL`，可能中断在途任务。Task 重载期间可能短暂无法投递，应用自行处理投递失败。

Crontab 的 `stop`、`resume`、`runJobNow` 通过 `taskName` 单项调用。交互多选由 CLI 在确认后重新查询规则和暂停状态，按顺序逐项提交并保留结果。单项业务失败可继续，失去通信或实例更换时停止提交。组件原生的 `stopAll()` 和 `resumeAll()` 各转发一次。详见[Crontab 调度与立即执行](design.md#crontab-调度与立即执行)。

普通停止、重载和普通重启的停止阶段无需 Bridge。CLI 先检查实例占用，再读取 PID 文件。锁已释放或检查失败时拒绝发信号。占用检查本身无法证明 PID 身份，也不能判断服务是否就绪。

普通 `stop` 和 `restart` 共用停止流程。等待 PID 退出和等待实例锁释放共用一次 `--timeout` 预算，默认 15 秒。若 PID 已退出但锁仍被占用，等待超时后命令返回失败，提示可能还有进程未退出，并给出 `lsof` 排查命令。框架不扫描或自动终止残留进程。实例锁释放只能确认持锁句柄已释放，不能证明所有派生进程都已退出。并行运维由调用方协调。

强制停止通过 Bridge 的 `serverProcessPids` 获取一次只读快照。快照只包含 master、manager 和 Registry 已登记进程的 PID。进程详情仍由 `processInfo` 提供。master 和 manager 不参与日常登记与心跳监管。

CLI 先检查全部 PID 的类型，再按 manager、业务进程、master 的顺序发送信号。Bridge 不可用、查询失败或 PID 类型错误时，CLI 不发送任何信号。未登记、旧代次或并发创建的进程可能残留，需人工确认。详见[快照强杀](design.md#快照强杀)及[完整重启](design.md#完整重启)。

### Bridge 管理协议与外部工具

框架命令通过 `BaseService` 调用内置动作。外部工具可以直连 Socket 查询快照和调用组件接口。进程控制由调用者在本机完成，需要与服务共享 PID 命名空间，并具备向目标发信号的权限。应用自定义命令使用组件的 `CommandInterface` 和 `Package`，自行约定参数和实例校验。每次请求重新读取运行描述，操作先前选中的目标时携带预期实例标识。请求发出后丢失回复意味着结果未知，框架不会自动重试变更。

服务启动和 Bridge 的 `serverStatus` 都通过 `Environment::snapshot()` 采集当前环境。快照保留二进制分隔符，将直接配置的闭包描述为 `Closure`。十六进制、颜色和表格只在命令展示时生成。

管理协议第 3 版采用 Bridge 3.x 的四字节网络序长度头和 UTF-8 JSON 正文。外部工具读取运行描述后可直接连接 `socketPath`，无需加载框架。部署方限制目录和 Socket 的访问权限，`runId` 仅用于识别实例。组件的 `status` 和业务的 `args.code` 分开判断。二进制 `package_eof` 在传输时编码为 Base64，PHP 管理客户端还原原始字节。升级前用原版本停止旧实例，升级后重新启动服务并更新外部工具。详见[帧格式与回复](design.md#帧格式与回复)。

### HTTP 请求和工具共用配置

服务、`http check` 和 `http build-doc` 都使用应用初始化后 Dispatcher 的原生配置。默认按 `App\HttpController` 自动加载。实际分发时才初始化 Router，工具命令直接扫描源码。

安装模板不注册文档工厂。示例控制器在访问 `/doc` 时直接创建 `Document`。项目需要自定义离线文档时，可在 `bootstrap.php` 或 `EasySwooleEvent::initialize()` 中注册 `Document` 工厂供 `http build-doc` 使用。详见[HTTP 示例与工具命令](design.md#http-示例与工具命令)。

### HTTP 异常处理与响应提交

默认请求入口依次执行请求钩子、分发和结束钩子。请求钩子返回 `false` 只跳过分发，仍会执行结束钩子。任一阶段的异常传到入口后，后续业务步骤停止，异常处理结束后也不补跑。

应用注册 `HTTP_EXCEPTION_HANDLER` 后，接管错误响应和异常上报。处理器重抛原异常或抛出新异常时，框架不再转交默认处理。未注册处理器时，框架先将可重置的响应改为通用 500，再通过 Trigger 上报。上报期间 Trigger 或 Logger 抛出的异常继续向外传播。

请求初始化成功后，入口在 `finally` 中按需提交当前响应。自定义处理器即使抛错，先前写入的内容也可能发给客户端。应用应自行决定如何处理已有响应。详见[异常与提交](design.md#异常与提交)和[日志与错误处理](design.md#日志与错误处理)。

## 依赖基线

安装约束以 [composer.json](composer.json) 为准。下表列出主框架直接依赖。

| 范围 | 依赖与约束 |
| --- | --- |
| 运行环境 | PHP `^8.2`、`ext-swoole` `>=6.2.0`、`ext-json`、`ext-posix` |
| HTTP | `easyswoole/http` `^4.0`、`easyswoole/http-annotation` `^5.0` |
| 进程 | `easyswoole/process` `^1.0.3`、`easyswoole/task` `^3.0.2`、`easyswoole/crontab` `^2.0.2` |
| 命令与管理通信 | `easyswoole/command` `^3.1`、`easyswoole/bridge` `^3.0.1` |
| 基础组件 | `easyswoole/component` `^3.0`、`easyswoole/config` `^1.1`、`easyswoole/spl` `^2.2.1` |

Task 3.0.2 和 Crontab 2.0.2 已提供 `attachRegistry()`。Component 3.x 提供容器、事件和单例。Bridge 组件负责进程登记和通信。DOM、libxml、SimpleXML、mbstring 和 tokenizer 等扩展由相关组件的清单约束。PHPUnit 由 Composer 按 PHP 版本在 `^11.5 || ^12.5 || ^13.4` 中选择。

## 发布与验收

`4.x` 分支从 3.x 的 `b75eb43`（`3.8.4-dev`）创建。文档仓库使用对应的 `4.x` 分支，经 alpha、beta 和 RC 验收后，正式版本从 `4.0.0` 开始。

发布前重点验证新项目从安装到 HTTP 文档生成的完整流程、事件覆盖与并发隔离、独立进程发起的管理操作，以及只读项目和外部运行目录。PHP 8.2 和完整 PHAR 服务部署仍待相应环境验收。测试命令、范围和已有结果统一记录在[验证与当前状态](design.md#验证与当前状态)。
