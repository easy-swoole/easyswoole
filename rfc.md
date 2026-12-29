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
| 主框架命令 | 选择运行模式、确认目标、编排多步操作、呈现结果 | [服务控制](design.md#命令与服务控制) |
| 内置 Bridge | 连接本机服务，按已注册动作查询状态或操作目标，返回原始数据 | [通信与扩展](design.md#bridge-通信与扩展) |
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

普通查询输出详细信息。`server status`、`process show`、`task show`、`crontab show` 加上 `--watch` 后，每个指标、进程或任务占一行。主框架提供完整表格，Command 负责分屏、按键和终端恢复。翻屏与调整窗口大小只重绘当前快照，不请求 Bridge。详见[选择、确认与刷新](design.md#选择确认与刷新)。

`dev.php` 等模式文件提供默认值。用户 `initialize()` 返回后，Core 才创建运行目录、定义 `EASYSWOOLE_TEMP_DIR` 和 `EASYSWOOLE_LOG_DIR`，再补齐默认 PID 和日志文件路径。初始化期间通过 `Config` 读取和修改目录。动态路径须在同一模式的各次调用中保持一致。

任一阶段抛出异常即中止本次操作。`server restart` 先初始化应用，成功后才停止旧实例，等实例锁释放再使用同一份配置创建新服务。初始化失败时旧服务继续运行。

### 运行文件统一放在 TEMP_DIR

应用显式配置 `TEMP_DIR`、`LOG.dir`、`MAIN_SERVER.SETTING.pid_file` 或 `MAIN_SERVER.SETTING.log_file` 时，**必须使用绝对路径**。守护进程和管理命令的工作目录可能不同，同一相对路径可能指向不同的文件。调用者负责保证路径正确，框架不校验或转换相对路径。

同一 `TEMP_DIR` 和模式只允许一个活实例。`createServer()` 取得唯一的实例锁，`ServerManager::start()` 等原生 `start()` 返回后再关闭锁句柄。用户的 `onShutdown` 回调执行期间，旧实例仍持有锁。

默认 `onStart` 发布运行描述，记录实际 PID 文件和 Bridge Socket 路径。默认 `onShutdown` 按 `runId` 清理本次描述。BASE 模式下这两个事件可能在不同进程执行。PID 文件由 Swoole 创建和删除，CLI 仅读取。强杀后可以保留现场，最后一个持锁进程退出后即可直接执行 `server start`。

项目目录可以只读。运行描述、锁、默认 PID、Bridge、Task 和 Crontab 的 Socket 都位于 `TEMP_DIR`。日志和文档产物可单独指定可写位置。保留应用根与运行根分离的部署方式。迁移目录前先停止旧服务，详见[运行目录与实例](design.md#运行目录与实例)。

### 进程登记与业务状态

在 `mainServerCreate()` 中配置 Task、注册 Crontab 任务和自定义进程。全局 `ProcessRegistry` 在父进程首次使用时创建，Core 在 fork 前统一挂载。管理命令通过 Bridge 查询运行中的服务，无需在 CLI 创建这些共享表。

`Bridge::getInstance()->register()` 只保存动作和回调，允许在 `bootstrap.php`、`initialize()` 或 `mainServerCreate()` 中调用。应用初始化完成后，使用 `Bridge::getInstance()->client()` 连接当前模式的服务。详见[Bridge 通信与扩展](design.md#bridge-通信与扩展)。

原生业务 Worker 启动后登记自身并上报心跳。master、manager 由 Swoole 管理，日常列表和单进程操作不包含它们。

心跳延迟可以揭示同步阻塞。判断 Task 能否接单要看组件状态，判断旧 Worker 是否退出还要检查 PID。Crontab 的暂停、规则和执行记录由调度器维护，Scheduler 换代后可复用同一服务的调度状态。完整服务重启会重建共享资源。

### 管理命令的完成条件

Bridge、Task 和 Crontab 属于内部管理入口，服务启动和组件换代期间可以暂时不可用。普通查询返回当时的结果。命令成功时能确认的结果取决于具体操作。

| 操作 | 成功回执的含义 |
| --- | --- |
| `server reload` | 已向 Swoole PID 文件指定的进程发送重载原生 Worker 的信号 |
| `server stop` | 已等到 Swoole PID 文件指定的进程退出 |
| `server stop --force` | CLI 对快照中的每个目标成功发送 SIGKILL 或确认该 PID 已不存在。仍需另行确认服务整体退出 |
| `server restart` | 停止阶段成功且旧实例锁已释放后，执行新服务启动链。默认 dev、守护运行 |
| `task reload --rolling` | 逐个确认旧 PID 消失和新一代 Worker 开始接单 |
| `crontab runJobNow` | 收到本次执行的回复。等待超时时结果未知，框架不会自动重试 |

Crontab 的 `stop`、`resume` 和 `runJobNow` 保留命令行参数 `--taskName`。单项和多选统一通过 Bridge 的 `targets` 列表提交，一次请求可以操作多个任务。交互选择时，Bridge 先核对服务实例，再按目标复核规则和暂停状态。单项失败不影响后续任务，已完成的操作不回滚。详见[Crontab 调度与立即执行](design.md#crontab-调度与立即执行)。

普通停止、重载和重启的停止阶段无需 Bridge。CLI 先检查实例占用，再读取 PID 文件。锁已释放或检查失败时拒绝发信号，避免使用残留 PID。占用检查本身无法证明 PID 身份。

强制停止通过 Bridge 的 `serverProcessPids` 获取一次只读快照。快照只包含 master、manager 和 Registry 已登记进程的 PID。进程详情仍由 `processInfo` 提供。master 和 manager 不参与日常登记与心跳监管。

CLI 先检查全部 PID 的类型，再按 manager、业务进程、master 的顺序发送信号。Bridge 不可用、查询失败或 PID 类型错误时，CLI 不发送任何信号。未登记、旧代次或并发创建的进程可能残留，需人工确认。详见[快照强杀](design.md#快照强杀)及[完整重启](design.md#完整重启)。

### Bridge 保留原始数据

业务可在启动前登记动作，客户端按目录与模式调用。每次请求重新读取运行描述，操作先前选中的目标时携带预期实例标识。请求发出后丢失回复意味着结果未知，框架不会自动重试变更。

服务启动和 Bridge 的 `serverStatus` 都通过 `Environment::snapshot()` 采集当前环境。快照保留二进制分隔符，将直接配置的闭包描述为 `Closure`。十六进制、颜色和表格只在命令展示时生成。

协议第 2 版用四字节网络序长度头加 PHP 序列化保留二进制。回复中的业务数据只接受数组或字符串，`null` 表示没有数据。详见[帧格式与回复](design.md#帧格式与回复)。

### HTTP 请求和工具共用配置

服务、`http check` 和 `http build-doc` 都使用应用初始化后 Dispatcher 的原生配置。默认按 `App\HttpController` 自动加载。实际分发时才初始化 Router，工具命令直接扫描源码。

安装模板不注册文档工厂。示例控制器在访问 `/doc` 时直接创建 `Document`。项目需要自定义离线文档时，可在 `bootstrap.php` 或 `EasySwooleEvent::initialize()` 中注册 `Document` 工厂供 `http build-doc` 使用。详见[HTTP 示例与工具命令](design.md#http-示例与工具命令)。

默认请求入口按顺序执行请求钩子、分发、结束钩子和提交。每个 Worker 缓存三个全局钩子，每次请求独立保存响应与异常处理状态。默认 500 使用通用正文。日志保留 previous 异常链的关键字段，详细堆栈交给应用自定义 Trigger。详见[异常与提交](design.md#异常与提交)和[日志与错误处理](design.md#日志与错误处理)。

## 依赖基线

安装约束以 [composer.json](composer.json) 为准。下表列出主框架直接依赖。

| 范围 | 依赖与约束 |
| --- | --- |
| 运行环境 | PHP `^8.2`、`ext-swoole` `>=6.2.0`、`ext-json`、`ext-posix` |
| HTTP | `easyswoole/http` `^4.0`、`easyswoole/http-annotation` `^5.0` |
| 进程 | `easyswoole/process` `^1.0.3`、`easyswoole/task` `^3.0.2`、`easyswoole/crontab` `^2.0.2` |
| 命令 | `easyswoole/command` `^3.1` |
| 基础组件 | `easyswoole/component` `^3.0`、`easyswoole/config` `^1.1`、`easyswoole/spl` `^2.2.1` |

Task 3.0.2 和 Crontab 2.0.2 已提供 `attachRegistry()`。Component 3.x 提供容器、事件和单例。Bridge 随主框架发布。DOM、libxml、SimpleXML、mbstring 和 tokenizer 等扩展由相关组件的清单约束。PHPUnit 由 Composer 按 PHP 版本在 `^11.5 || ^12.5 || ^13.4` 中选择。

## 发布与验收

`4.x` 分支从 3.x 的 `b75eb43`（`3.8.4-dev`）创建。文档仓库使用对应的 `4.x` 分支，经 alpha、beta 和 RC 验收后，正式版本从 `4.0.0` 开始。

发布前重点验证新项目从安装到 HTTP 文档生成的完整流程、事件覆盖与并发隔离、独立进程发起的管理操作，以及只读项目和外部运行目录。PHP 8.2 和完整 PHAR 服务部署仍待相应环境验收。测试命令、范围和已有结果统一记录在[验证与当前状态](design.md#验证与当前状态)。
