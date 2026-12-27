# EasySwoole 4.0 设计提案

状态为首版开发实现。本文记录版本目标、职责和验收要求，具体实现与验证入口见 [design.md](design.md)。尚未发布正式 4.0 版本。

## 版本目标

4.0 接入 EasySwoole HTTP 4.x 和 HTTP Annotation 5.x，提供从安装到 HTTP 请求、声明校验、接口文档生成的完整使用流程。主框架负责应用启动和组件装配，各组件继续承担自己的路由、请求处理、校验和终端交互职责。

本地 `4.x` 分支从主框架 `3.x` 的 `b75eb43` 创建，该提交的框架版本为 `3.8.4-dev`。设计以当前 HTTP、HTTP Annotation、Process、Task、Crontab 和 Command 的公开接口为依据，正式依赖版本在接入时核实。

## 已确认的方向

- 主框架使用 `4.x` 分支，正式版本从 `4.0.0` 开始。
- 文档仓库建立对应的 `4.x` 分支，直接描述新版安装和用法。
- 新版 HTTP 路由、注解和控制器按所依赖组件的公开接口接入。
- 延续现有命令管理、Task、Crontab、自定义进程，以及应用根目录与运行目录分离的部署能力。
- Task 和 Crontab 通过 `attachRegistry()` 加入同一注册器，主框架以全局单例持有它，在 Server 启动前统一挂载。
- Bridge 作为主框架内置的运行管理通道实现，使用 Process 的 Unix Socket 进程能力。Task、Crontab、Bridge 等管理能力属于内部入口，允许启动和重启期间暂时不可用或状态不完整，不要求持续可用和实时完整状态。
- 保留既有命令名称和参数，新增 server restart、http check/build-doc，以及 stop/restart 的 --timeout；项目入口直接 require Composer bin，内部实现随框架版本更新。
- 普通业务与 HTTP 工具命令默认在参数校验后初始化应用，bootstrap 仅注册定义和延迟工厂；安装及已有服务的管理命令显式跳过，restart 保持先停后初始化。
- CLI 承担终端交互和多步骤编排，运行侧承担目标复核和实际操作，职责拆分以实际代码复杂度为依据。
- 保留 Core 现有主流程方法及语义、应用生命周期、对外事件名称、参数形式和触发顺序。EventRegister 类型按目录组织统一归入 Runtime，事件文件引用相应类型；业务迁移重点放在 HTTP Annotation 5.x。
- 默认事件与用户事件统一使用 `EasySwoole\EasySwoole\Runtime\EventRegister`。框架先注册默认回调，再调用 mainServerCreate；用户 set 可完整替换，add 按顺序追加，不设置不可覆盖的内部事件层。
- EventRegister 按当前支持的 Swoole 原生事件校准：补充 beforeShutdown、beforeReload、afterReload、disconnect、beforeHandshakeResponse，移除不受支持的 timer；定时器通过 Swoole Timer API 独立注册。新增事件仅提供注册入口，不增加框架回调或改变生命周期顺序。
- 旧 Component Process API 不兼容。自定义进程使用新版 Process 组件和全局 ProcessRegistry，不增加旧类型适配、自动迁移或旧定义检测。

内置命令、Bridge 进程与服务实现、默认 HTTP 处理归入 `Internal`；公开 `Ability\Bridge` 提供动作注册和客户端入口，`Runtime\BridgeClient` 与 `Runtime\BridgeReply` 直接复用原客户端和回复实现。应用通过公开入口 `EasySwoole\EasySwoole\Ability\CommandRunner` 注册组件命令，继续使用独立 Command 组件已有接口。

## Core 职责与重构范围

重构前的 3.x `Core.php` 包含 11 个方法，承担 TCP、HTTP、WebSocket 主服务及附属监听的启动协调，并不只是 HTTP 入口。职责按下表承接，逐函数现状和调用关系见设计文档。

| 现有方法 | 当前职责 | 4.x 承接方式 |
| --- | --- | --- |
| `__construct()`、`runMode()` | 补充基础常量、确定默认目录、加载事件文件、读取或设置模式 | 保留直接使用 Core 的行为；命令薄入口可预先提供路径 |
| `initialize()`、`loadEnv()`、`sysDirectoryInit()` | 模式配置、Temp/Log 与默认 PID/日志路径、应用 initialize | 保留主流程和顺序，运行查询通过不调用完整初始化减少副作用 |
| `registerErrorHandler()` | Logger、Trigger、PHP 错误和退出处理 | 保留配置入口与选择规则，仅在需要完整应用环境时安装 |
| `createServer()`、`start()`、`setProcessName()` | 创建服务、用户 mainServerCreate、命名、绑定事件及启动 | 保留既有调用方式；默认回调先注册，用户 mainServerCreate 可替换，随后统一挂载组件 |
| `registerDefaultCallBack()` | HTTP 请求处理和原生 worker/manager 生命周期回调 | 使用新版 HTTP 和 ProcessReporter，默认回调与用户回调共用 EventRegister，允许完整覆盖 |
| `extraHandler()` | Task、旧进程 Manager、Bridge、Crontab 分别挂载 | 内部改为统一登记 ProcessRegistry，再挂载一次 |

继续支持 `Core::getInstance()->initialize($mode)->createServer()->start()`。`EasySwooleEvent::initialize()`、`mainServerCreate(EventRegister $register)` 使用 Runtime 中的 EventRegister，事件名称、参数形式和使用方式保持原有约定，不新增项目必须实现的生命周期钩子。Task、Crontab 的既有业务单例入口继续保留。

主服务监听参数及 Swoole 运行配置应在 `Core::createServer()` 前通过配置文件或 `EasySwooleEvent::initialize()` 确定。`mainServerCreate()` 执行时主 Server 已按配置创建，不用于修改这些配置，包括重新写入对应配置项或通过主 Server 的 `set()` 覆盖设置。该阶段继续用于事件注册、附属监听、组件配置和进程登记；框架不为错误阶段修改主服务配置增加同步或回填逻辑。需要由业务命令、HTTP 检查和文档构建复用的注册及 Dispatcher 配置放在 initialize 中；这些命令不执行 mainServerCreate 或 WorkerStart。

## 依赖约束

| 项目 | 4.0 约束 | 依据 |
| --- | --- | --- |
| PHP | `^8.2` | HTTP 4.x 和 HTTP Annotation 5.x 的最低要求 |
| Swoole 扩展 | `>=6.2.0` | 两个 HTTP 组件的最低要求 |
| POSIX 扩展 | `ext-posix` | PID 存在性检查及本地服务信号控制，使用 POSIX 保存的错误码 |
| `easyswoole/http` | `^4.0` | 主框架直接使用 Dispatcher、Request、Response |
| `easyswoole/http-annotation` | `^5.0` | 新版控制器、参数绑定和文档能力 |
| `easyswoole/component` | `^3.0` | 独立发布的新版 DI、Singleton、Event，当前验证版本 3.0.1 |
| `easyswoole/spl` | `^2.2.1` | HTTP 4.x 的依赖要求 |
| `easyswoole/command` | `^3.0` | 已接入的命令组件 |
| `easyswoole/process` | `^1.0.3` | 进程登记、心跳和 Socket 进程运行 |
| `easyswoole/task` | `^3.0.2` | 正式提供调用方注册器接入接口 |
| `easyswoole/crontab` | `^2.0.2` | 正式提供调用方注册器接入接口 |

Task 3.0.2 与 Crontab 2.0.2 的发布代码已核实，均公开 `attachRegistry(ProcessRegistry $registry): void`，上表以此作为已确认的正式接入基线。主框架按组件既有生命周期接入，不为启动阶段管理状态暂未建立而要求额外修改或发版。Component 采用独立发布的 3.x，容器与事件引用对应调整到 Container 和 Event 子命名空间，不保留旧 Process API。

JSON 等主框架直接依赖的扩展在主清单声明。DOM、libxml、SimpleXML、mbstring、tokenizer 等扩展由相关组件的 Composer 清单约束，安装验收执行平台检查。

开发依赖允许在 PHP 8.2 上运行测试。使用 PHPUnit `^11.5 || ^12.5 || ^13.4`，由 Composer 根据 PHP 版本选择可用版本。

## 用户可见行为

### 安装与默认项目

用户使用现有 `install` 命令创建项目。选择 `--with-examples` 后，生成与 4.0 配套的控制器和 Router。生成结果能直接访问欢迎页、调用带类型校验的接口，并按照配套文档生成 HTML 接口文档。

示例控制器公开方法显式标记 `#[Api]`，参数在形参上声明 `#[Param]`，类型与默认值使用 PHP 签名表达。Router 实现 HTTP 4.x 的 `RouterInterface`。HTTP Annotation 自身的 DTO、登录检查等进阶用法通过组件文档说明。

安装完成时显示实际写入和保留的文件，以及下一步可执行的命令。项目入口只 require vendor/bin/easyswoole.php；配置、事件、bootstrap 和示例生成后由项目维护，已有文件默认保留，显式覆盖仍按安装交互处理。

首次采用 4.x 时需要用薄入口替换旧的完整管理脚本；此后安装只创建缺失入口，普通框架升级无需再次覆盖它。框架启动逻辑和框架自带资源保留在依赖包中，不通过每次升级覆盖项目文件来同步，也不引入模板版本或自动合并系统。

### 命令入口与运行管理

项目 `easyswoole.php` 只通过 `require __DIR__ . '/vendor/bin/easyswoole.php';` 转入 Composer 代理，再进入框架包内的 `bin/easyswoole.php`。自动加载、目录常量、bootstrap 和命令执行统一由包内脚本处理，直接使用现有 CommandRunner，不增加启动类。普通项目的两个根目录相同，目录分离和 PHAR 部署可由启动器预先指定既有根目录常量。

`bootstrap.php` 用于轻量注册和常量定义，注册命令定义与延迟工厂，因此帮助仍可能加载项目代码。默认执行顺序为：注册、解析与校验、确定 mode（默认 dev）、Core::initialize(mode)、延迟构造命令并 execute。CommandRunner 复用 runtime 元数据，按 action、command、默认 true 的优先级决定是否初始化，初始化放在 watch 循环外。安装及已有服务的运行管理命令在组定义中显式声明 false；server start 覆盖为 true，restart 保留停止和确认退出后自行初始化。帮助和非法输入不执行全局初始化；参数定义、校验和提前 new 出的命令对象不依赖本次初始化，数据库业务检查放 execute，需业务依赖的构造使用延迟工厂。不新增初始化接口、生命周期事件、Core 幂等状态或跨模式单例重建。

`--no-interaction` 属于实际 CLI 调用策略，由统一 bin 入口识别后传入禁用交互的 Console，不下沉为 Command 组件全局选项。只识别 `--` 分隔符之前的独立开关；字面参数、业务选项值和其余输入校验保持原有行为。选择、确认、安装和实时刷新沿用已有 Console 与命令分支，不新增自动确认或刷新降级机制。

运行描述与锁文件统一放在 `TEMP_DIR/.easyswoole/`，描述为 `{mode}.json`，占用锁为 `{mode}.instance.lock`，发布清理短锁为 `{mode}.lock`。TEMP_DIR 允许位于代码目录之外；未配置时默认 RUNNING_ROOT/Temp。同一 TEMP_DIR、同一模式只允许一个活实例，服务创建时取得实例占用锁，避免重复实例覆盖描述和 Socket。描述记录 runId、实际 Socket 路径、master PID、实际 pidFile 和协议版本；独立配置 pid_file 时保留实际路径。

管理命令在参数校验后只读取指定模式的 PHP 配置，以确定 TEMP_DIR，不执行 Core::initialize()。模式文件仍以 RUNNING_ROOT 优先、EASYSWOOLE_ROOT 回退，查找和默认目录规则由现有 Config 复用；读取使用独立配置实例，不修改全局 Config，不加载事件、不准备日志目录或 Registry，也不在 CLI 创建 Task、Crontab。帮助与安装不读取模式配置，runtime=false 继续表示跳过完整初始化，不增加新的初始化策略层。

Bridge、Task 和 Crontab 的 Socket 同属 TEMP_DIR；Bridge 文件名统一为 `{SERVER_NAME}.{mode}.Bridge.sock`，与组件已有的服务名及模式命名规则一致。各项目使用独立 TEMP_DIR，实例运行期间保持该目录稳定；移动目录前先停止旧实例，不增加旧目录索引、搜索或跨目录重启。项目目录可只读，日志另按 LOG.dir 配置到可写位置，默认日志目录 RUNNING_ROOT/Log 不变。

运行描述由 master 在既有启动和退出阶段发布、清理，普通 Worker、Task、Crontab 或 Bridge 进程重启不删除它。描述原子更新，发布与清理另用短时文件锁互斥；清理时同时核对当前 master PID 和运行标识。描述用于定位，连接和响应用于确认服务状态。

CLI 使用统一 BridgeClient 查询或执行短请求。选择、确认、颜色、表格和 watch 刷新留在 CLI，Bridge 返回普通数据和逐项操作结果。启动期间允许暂时连接失败、拿不到状态或状态不完整，直接反馈当前结果，由使用者稍后查询；不增加统一就绪屏障、自动等待或恢复流程。发送后超时保留结果未知语义，不自动重试变更。Task 与 Crontab 重载按 ProcessRegistry 中的进程分组选择目标，统一发送 SIGTERM 或 SIGKILL，返回逐目标的信号发送结果。Bridge 不维护组件重启预留，不依据接单状态拒绝进程操作。Task 滚动重启继续由 CLI 编排，运行侧仅核对目标身份；等待目标退出和接单仍是现有 CLI 显式滚动操作的完成条件。

Bridge 提供公开的 Ability\Bridge 单例，允许在原有 initialize 或 mainServerCreate 中按名称登记 callable；内置服务在原 extraHandler 阶段使用同一入口登记，名称冲突直接报错，不调整主流程和事件顺序。回调随 fork 进入 Bridge 进程，启动后不自动传播注册变更。客户端不要求本地注册目标动作，不加载业务服务。Ability\Bridge::client() 无参数时使用已初始化应用的 EASYSWOOLE_TEMP_DIR 与 Core 当前模式；显式传入模式时，使用独立 Config 读取该模式配置。BridgeClient 直接接收 TEMP_DIR 和模式，不读取项目配置。CLI 在一次分发中复用定位结果，watch 不重复读取配置；后续 dispatch 即使模式相同也重新定位。每次请求重新读取运行描述，不缓存 socket 或 runId，也不新增一份默认模式状态。

协议实例标识 expectedRunId 与业务 arguments 分开，业务参数中的 runId 不影响实例核对。只有内置 processTerminate 动作在完整发送回复后执行延迟终止收尾，自定义动作的 data 不参与信号判断。回调异常转为失败回复，通信失败沿用现有异常和发送后结果未知语义，不增加重试、动态注册协议或就绪等待。

服务启动以及 Bridge 故障后的本地控制保留独立入口。stop/reload 仅读取模式配置确定 TEMP_DIR，再从运行描述读取实际 `pidFile`，复用现有本地控制实现，支持自定义 PID 路径；无需为读取它执行应用初始化。一次远程变更超时后不自动切换到本地信号重复执行。具体边界见设计文档。

`server restart` 由 server 组直接编排，仅读取模式配置定位旧实例，先停止旧服务并等待实例锁释放，再执行原有初始化与启动链。退出阶段共用 --timeout 指定的预算，默认 15 秒，失败时不继续启动；默认 dev 模式、守护运行，其他运行模式必须显式传入 --mode，--d=false 可选择前台，--force 复用既有强制停止语义。server stop 同样支持 --timeout，两个操作均要求正的有限秒数并支持小数；未指定仍为 15 秒。停止或退出等待失败后不继续启动，也不在运行描述或 PID 文件缺失时自动降级为 start。帮助与输入校验不初始化应用，主流程和对外事件保持原有顺序。

主框架命令入口在初始化及构造业务命令前检查显式传入的 mode：空字符串明确报告“mode cannot be empty”，退出码为 2；未传参数沿用现有默认值，模式有值但配置不存在时继续报告配置加载失败，退出码为 1。帮助请求继续跳过值校验，不增加环境变量回退或改变其他模式名称校验。

`server start` 未传 --d 时保留配置文件中的 daemonize 原值；显式 --d 或 --d=true 开启守护模式，--d=false 覆盖为前台模式。直接使用 Input::provided() 判断参数是否传入，不改变 restart 默认守护运行的约定。

启动未显式配置 MAIN_SERVER.SETTING.user 时，通过 posix_geteuid()/posix_getpwuid() 查询有效用户名；有映射才写入 user 配置，无映射时不写入，让服务沿用当前进程身份。启动和状态展示共用 generateEnv()，缺少用户名时仅在展示数据中使用数字 UID；状态数据在运行侧生成，显式用户配置保留。中文状态列按终端显示宽度对齐，Bridge 继续返回未经终端格式化的业务数据。

### HTTP 入口与配置

HTTP_GLOBAL_ON_REQUEST、HTTP_GLOBAL_AFTER_REQUEST 和 HTTP_EXCEPTION_HANDLER 在启动阶段注册，运行期间不支持动态替换。默认请求回调在每个 Worker 首次请求时缓存三个 DI 值（包括 null），后续请求复用；请求响应对象和单次异常处理状态保持独立，主流程和对外事件不变。

框架默认采用 `App\HttpController` 命名空间，通过 Composer 自动加载项目 `App/HttpController` 中的控制器；解析深度沿用 HTTP 组件默认值 5。需要定制时，在全局 initialize 中直接调整现有 Dispatcher 实例的原生 DispatcherConfig，HTTP 命令读取同一份配置，不增加 HTTP_DISPATCHER_CONFIG 等框架配置键或新的 DI 配置入口。框架复用 Dispatcher，每次请求各自创建 Request、Response 和控制器。

默认 Router 为 `App\HttpController\Router`，实际 Router 跟随 Dispatcher 的命名空间约定，路由未匹配时允许按控制器路径解析。路由业务规则在既有 Router 初始化接口中设置，用户请求、结束和异常钩子继续保留。

框架默认 request 在实际分发请求时获取 Dispatcher，首次 dispatch() 由 HTTP 组件懒初始化 Router 和路由匹配器，并协调并发初始化。框架不在 WorkerStart 中预初始化或额外创建协程；需要提前初始化的应用，可自行注册 WorkerStart 回调并在有效协程中调用 initialize()。初始化异常进入现有 HTTP 异常及响应收尾流程。用户显式接管原始 request 时保留既有行为，不额外加载未使用的 Router 或扫描控制器目录。Worker 内加载且未被父进程预加载的路由与控制器代码可随 Worker 重载更新，不新增动态配置生命周期。

### 请求与异常

请求顺序为全局请求钩子、HTTP 分发、全局结束钩子、响应提交。全局请求钩子返回 `false` 时结束分发，结束钩子仍执行。请求对象、响应对象构造或钩子读取失败时只记录异常并返回，不额外发送原生 500。

控制器内部的前置方法、参数绑定、业务执行和 `afterAction` 由 HTTP 组件负责。框架的结束钩子与控制器的 `afterAction` 分别按各自边界执行。

业务可以处理参数错误、请求方法错误和业务异常。未处理的业务异常由框架记录；响应仍可重置时准备通用 500。默认日志从外层到根因记录 previous 异常链，每层仅包含异常类型、消息、文件和行号，不输出调用栈，整条链作为一次 ERROR 日志写入；完整堆栈可由项目自定义 Trigger 按需记录。当前默认正文固定为通用 Internal Server Error，不提供开发期详情开关。默认控制台日志按标准输出的终端能力决定颜色，遵守 NO_COLOR，重定向输出纯文本；颜色判断不依赖服务状态。

响应提交使用 HTTP 4.x 的 `send()`，默认异常响应通过 `reset()` 放弃尚未发送的旧正文、文件和全部业务响应头，再准备通用 500。逻辑结束、已开始分块、已提交或 detach 时不重置，按组件约定收尾。不预检原生可写性，提交失败按 `send()` 的实际返回或异常记录，不重试或补发。异常处理器再次抛出以及提交失败也必须有可验证的结果。

默认日志在协程内显式使用 Coroutine\System::writeFile()，不依赖是否开启 Hook；非协程沿用原生文件写入，两条路径都用 FILE_APPEND | LOCK_EX 并返回真实写入结果。日志监听器的调用顺序与异常传播维持原有行为，不引入日志进程、队列或共享协程锁。

### 统一进程登记

框架能力入口 CommandRunner、Bridge、TaskManager、ProcessRegistry 和 Crontab 统一归入 `Ability` 目录。主框架新增全局入口 `EasySwoole\EasySwoole\Ability\ProcessRegistry::getInstance()`，在父进程、用户 initialize 前准备共享资源。应用继续在既有 initialize 或 mainServerCreate 阶段登记自定义进程，不引入新的注册阶段。Task、Crontab 和内置 Bridge 的进程均加入该实例，最后统一调用 `attachToServer()` 一次。

Task 3.0.2 与 Crontab 2.0.2 已统一提供 `attachRegistry(ProcessRegistry $registry)`，该步骤创建并登记各自的进程。独立使用时，由应用创建并传入注册器，选择 Server 挂载或独立监管。全局单例由主框架提供。

原生 worker 在启动回调中使用同一个注册器登记，并在当前进程上报心跳。master 和 manager 的运行管理交给 Swoole，不接入框架注册器、Reporter 或进程终止操作。master 的启动、退出回调仅维护服务运行描述，manager 的默认启动回调保留进程命名。进程列表与运行管理通道覆盖业务 Worker、Task、Crontab、Bridge 和自定义进程，按进程 ID、代次和 PID 核对操作目标；服务整体停止与原生 Worker 重载使用 server stop/reload，完整重启使用 server restart。

组件的业务状态继续由组件自身管理，Task 的接单状态和 Crontab 的调度状态分别通过公开接口读取。主框架负责注册顺序、单次挂载和原生进程的生命周期接入。

注册器的进程定义查询与共享运行记录查询分开。运维列表使用 `getProcessInfoList()`，覆盖原生与自定义进程；`getProcessList()` 用于查询已登记的自定义进程对象。全局入口只增加框架单例获取方式，不增加 Task、Crontab、终端交互或信号控制职责。

### Task、Crontab 与命令交互

继续保留 TaskManager 和 Crontab 的 `getInstance()`、配置、业务投递及 Job 注册方式。应用在原有事件中完成配置和注册，Core 内部改用 `attachRegistry()`，不让项目新增一次挂载调用。

Task 业务 `sync()/async()` 直接使用 Task 组件，Bridge 只承担状态查询和 Worker 运维。`task show` 展示接单、运行与本代统计，`task reload` 保留普通和滚动模式；`server reload` 沿用原生 worker 重载语义，不代替自定义 Task 和 Crontab 进程重启。

Crontab 通过组件公开接口暂停、恢复、修改规则和立即执行，框架不直接改内部调度标记。Job 运行状态按 Scheduler 既有生命周期建立，启动初期暂时不完整属于内部管理入口允许的过渡状态，不要求父进程提前填充全部记录。`crontab reload` 重启组件进程，保留当前服务共享调度状态；完整服务重启不承诺动态修改持久化。立即执行等待组件回复，超时可能已产生业务效果，不自动重试。

保留现有 command/action 层级、选项和筛选语义。无参数展示带终端颜色能力的命令列表，只有命令名时展示 action 帮助；需要目标的操作在缺省目标时支持选择和确认，无交互终端则要求显式目标。状态支持 watch 刷新，详细命令清单和操作边界见设计文档。

### 声明检查与文档生成

主框架内置 `http check` 与 `http build-doc`。两个命令按普通业务命令先执行既有 Core::initialize(mode)，再读取框架 Dispatcher 实例的配置；不创建 Server，不触发 mainServerCreate，不初始化路由匹配器。控制器扫描目录使用 getControllerDir()，为空时采用 EASYSWOOLE_ROOT/App/HttpController，命名空间读取 getNamespacePrefix()。check 直接调用 AnnotationChecker::check()；build-doc 先检查，再使用 Document::scan2Html() 生成 HTML。mode 默认 dev，默认输出 RUNNING_ROOT/http-document.html；--output 可指定绝对路径或相对运行根目录的文件，必须非空，输出父目录由调用者准备。已有文件作为构建产物覆盖，源码声明或 HTML 生成失败时不写入产物。

删除 http-document._php，安装不再生成项目执行脚本，已有项目脚本保持归用户维护。项目可在全局 initialize 中通过 DI 的原生 Document::class 工厂配置项目名称、Host 和自定义路径映射；默认不要求额外文档配置文件。安装模板的延迟工厂保留示例 /hello/{who} 映射，不在主框架解析 FastRoute 私有数据猜测 URL。包内源码扫描仍不受支持，在打包前执行检查和生成，包内路径明确失败，不自动解包或增加第二套扫描器。

## 组件职责

| 层次 | 职责 |
| --- | --- |
| 主框架 | 既有主流程与事件、TCP/HTTP/WebSocket 启动协调、按需初始化、运行目录与实例描述、运行操作、组件装配、全局钩子、日志与安装资源 |
| HTTP 4.x | 路由、控制器解析、控制器生命周期、请求与响应封装 |
| HTTP Annotation 5.x | API 准入、形参和 DTO 绑定、前置方法、校验、声明检查、文档生成 |
| Process 1.x | 进程运行、统一登记、共享运行记录与心跳 |
| Task 3.x、Crontab 2.x | 创建并登记内部进程，维护各自业务状态 |
| 内置 Bridge | 本机运行管理请求、结果传输和明确的操作分发 |
| Command 3.x | 命令定义、解析、执行、帮助、终端交互 |
| 项目 | 业务路由、权限、错误响应结构和服务依赖 |

主框架通过公开接口接入组件。发现组件公开能力不足时，先明确所需能力及所属组件，再确定修改位置。职责划分不要求每项各建接口、工厂或独立类；复用现有代码，只对实际复杂流程进行提取。框架处理正常生命周期、资源归属和通信边界，不为调用方重复初始化、旧 API 或任意错误调用增加自动修复流程。

## 实施范围

首轮工作覆盖 Core 逐函数职责及兼容边界、Composer 依赖和平台要求、稳定薄入口与按需初始化、固定运行描述、全局 ProcessRegistry、Task/Crontab 管理、内置 Bridge、运行命令适配、HTTP 分发接入、请求生命周期、安装资源、声明检查及对应验收。主流程方法和对外事件保持原有契约，只优化内部实现。命令层参考 3.8.1，按 server、process、task、crontab、http 分组；每组由一个实现 CommandInterface 的类集中声明操作并在组内处理，install 为独立命令。帮助、解析和校验继续由 Command 组件负责，空 action 显示本组帮助；不要求每个 action 单独建类，不为分发、筛选参数或文字标签另设无独立职责的类。

后续结构整理以这次接入中出现的实际重复或职责问题为依据。命令、Task、Crontab 等模块通过回归验证评估新运行环境的影响。

## 验收要求

| 场景 | 验收结果 |
| --- | --- |
| PHP 8.2 和支持的较新 PHP 环境 | 正式依赖可安装，平台检查和相关测试通过 |
| 新项目安装 | 薄入口与 HTTP 示例可运行，参数校验和文档生成可用，已有项目文件默认保留 |
| 命令入口 | 项目入口与 Composer bin 行为一致，改变工作目录不改变显式根目录 |
| Core 与事件 | 程序化启动链、initialize/mainServerCreate 及事件名称、参数形式和顺序保持一致，EventRegister 引用 Runtime 中的类型 |
| 命令初始化 | 普通命令默认初始化，先于延迟工厂；action 覆盖组策略；安装跳过、管理仅读取定位配置，帮助和错误输入不初始化，watch 只初始化一次 |
| HTTP 工具 | check/build-doc 使用初始化后的 Dispatcher 配置及原生 Document 工厂，不创建服务；扫描或生成失败保留已有产物 |
| CLI 交互策略 | --no-interaction 在主框架入口生效，保留 -- 字面参数边界，安装保留旧文件，watch 组合沿用失败流程 |
| 全局进程入口 | 用户在原有事件登记进程，Task/Crontab/Bridge 共用注册器并只挂载一次 |
| Task 与 Crontab | 业务调用、Job 注册可继续使用，Worker 换代统计和调度状态保留符合组件实际能力 |
| 内部管理可用性 | Task、Crontab、Bridge 启动或重启期间允许暂不可用和状态不完整，框架直接反馈当前结果 |
| 运行描述 | 描述与锁位于 TEMP_DIR，Bridge Socket 使用 SERVER_NAME.mode.Bridge.sock；由 master 发布清理，子进程重启不删除；同一实例身份拒绝重复启动，旧实例不删除新描述 |
| 本地控制 | Bridge 不可用时读取实际 pidFile；stop/restart 支持 timeout 默认 15 秒，restart 等待旧实例退出后才初始化新服务，默认 dev/守护模式 |
| Bridge 扩展 | 启动前登记动作，客户端无需本地注册；TEMP_DIR 与模式目标固定、描述逐次读取；业务 runId 与 expectedRunId 分离，自定义回复不触发信号收尾 |
| Router 与控制器路径解析 | 明确验证成功路由、未命中、404、405 与路由参数，原始 request 接管不初始化默认 Dispatcher |
| 配置更新 | 父进程配置经完整重启生效，不把 Worker reload 当作重新加载应用配置 |
| 请求数据 | JSON、表单、查询参数和上传按声明交付 |
| 鉴权与中断 | 前置方法、豁免和返回 `false` 的执行顺序符合组件约定 |
| 异常 | 业务处理、全局处理、处理器抛出和结束钩子抛出各有回归用例 |
| 输出 | 普通正文、提前结束、分块和文件输出正确提交 |
| 并发 | 同一 worker 中的请求、DTO、路由参数和上下文互不串用 |
| 部署 | 支持只读项目及外部 TEMP_DIR，日志配置到可写目录；应用目录与运行目录分离时可加载运行资源；PHAR 在打包前检查和生成文档，当前不在包内执行源码扫描 |
| 运维 | server、process、task、crontab 通过真实进程联调，验证统一信号操作、目标换代、部分结果、中断和超时语义 |

验收同时包含组件接入测试和独立进程发起的真实 HTTP 请求。每项回归明确结果与执行次数，特别核对结束钩子和响应提交次数。

## 推进顺序

1. 明确稳定入口、双根目录、运行描述位置，以及配置和异常处理选择。
2. 完成薄入口、bootstrap 命令注入和默认初始化策略，验证初始化例外、两类入口及安装文件归属。
3. 接入已核实的 Process、Task、Crontab 正式版本，完成全局注册器与原生进程心跳，沿用组件既有状态建立时机。
4. 接入运行描述和内置 Bridge，替换运行查询与操作调用，验证独立 CLI 进程。
5. 完成 HTTP 接入、安装资源和 http check/build-doc；移除文档脚本模板，以默认和自定义 Dispatcher 配置验证从空目录开始的流程。
6. 完成异常、并发、部署方式和真实进程联调验收。
7. 根据验收结果准备 alpha、beta、RC 及正式版本，文档仓库同步维护 4.x 内容。

## 当前实现与验证记录

上述默认初始化、HTTP 指令组、脚本模板移除、restart/timeout、调用层无交互开关、Bridge 扩展、HTTP 钩子缓存、日志改进、TEMP_DIR 统一定位和 Bridge Socket 命名均已在本地 4.x 实现，具体代码职责见 design.md。Core 的公开启动链、全局事件参数与服务事件顺序保持不变。最近一次完整单元回归为 363 个测试、2098 个断言；真实进程验收最近通过 191 项检查，环境与验证范围见设计文档。
