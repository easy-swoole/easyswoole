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
- 对外命令名称和参数保持不变，项目入口改为直接 require Composer bin，内部启动逻辑随框架版本更新。
- 命令按用途初始化；管理正在运行的服务通过固定位置的运行描述找到 Bridge，不重复执行完整应用初始化。
- CLI 承担终端交互和多步骤编排，运行侧承担目标复核和实际操作，职责拆分以实际代码复杂度为依据。
- 保留 Core 现有主流程方法及语义、应用生命周期、对外事件名称、参数形式和触发顺序。EventRegister 类型按目录组织统一归入 Runtime，事件文件引用相应类型；业务迁移重点放在 HTTP Annotation 5.x。
- 默认事件与用户事件统一使用 `EasySwoole\EasySwoole\Runtime\EventRegister`。框架先注册默认回调，再调用 mainServerCreate；用户 set 可完整替换，add 按顺序追加，不设置不可覆盖的内部事件层。
- 旧 Component Process API 不兼容。自定义进程使用新版 Process 组件和全局 ProcessRegistry，不增加旧类型适配、自动迁移或旧定义检测。

内置命令、Bridge 和默认 HTTP 处理统一归入 `Internal`。应用通过公开入口 `EasySwoole\EasySwoole\Ability\CommandRunner` 注册组件命令，继续使用独立 Command 组件已有接口。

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

主服务监听参数及 Swoole 运行配置应在 `Core::createServer()` 前通过配置文件或 `EasySwooleEvent::initialize()` 确定。`mainServerCreate()` 执行时主 Server 已按配置创建，不用于修改这些配置，包括重新写入对应配置项或通过主 Server 的 `set()` 覆盖设置。该阶段继续用于事件注册、附属监听、组件配置和进程登记；框架不为错误阶段修改主服务配置增加同步或回填逻辑。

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

`bootstrap.php` 用于轻量注册和常量定义，可以注册自定义命令，因此帮助仍可能加载项目代码。帮助、安装和远程管理不触发完整应用初始化；服务启动和需要应用环境的命令按实际用途执行初始化。

运行描述固定放在 `RUNNING_ROOT/.easyswoole/{mode}.json`，记录 `runId`、实际 Socket 路径、master PID、实际 `pidFile` 和协议版本。同一运行目录、同一模式只允许一个活实例，服务创建时取得实例占用锁，避免重复实例覆盖描述和 Socket。

运行描述由 master 在既有启动和退出阶段发布、清理，普通 Worker、Task、Crontab 或 Bridge 进程重启不删除它。描述原子更新，发布与清理另用短时文件锁互斥；清理时同时核对当前 master PID 和运行标识。描述用于定位，连接和响应用于确认服务状态。

CLI 使用统一 RuntimeClient 查询或执行短请求。选择、确认、颜色、表格和 watch 刷新留在 CLI，Bridge 返回普通数据和逐项操作结果。启动期间允许暂时连接失败、拿不到状态或状态不完整，直接反馈当前结果，由使用者稍后查询；不增加统一就绪屏障、自动等待或恢复流程。发送后超时保留结果未知语义，不自动重试变更。Task 与 Crontab 重载按 ProcessRegistry 中的进程分组选择目标，统一发送 SIGTERM 或 SIGKILL，返回逐目标的信号发送结果。Bridge 不维护组件重启预留，不依据接单状态拒绝进程操作。Task 滚动重启继续由 CLI 编排，运行侧仅核对目标身份；等待目标退出和接单仍是现有 CLI 显式滚动操作的完成条件。

服务启动以及 Bridge 故障后的本地控制保留独立入口。stop/reload 从运行描述读取实际 `pidFile`，复用现有本地控制实现，支持自定义 PID 路径；无需为读取它执行应用初始化。一次远程变更超时后不自动切换到本地信号重复执行。具体边界见设计文档。

### HTTP 入口与配置

框架固定采用 `App\HttpController` 命名空间和项目 `App/HttpController` 目录，通过 Composer 自动加载控制器；解析深度沿用 HTTP 组件默认值 5。`DispatcherConfig` 仅作为内部接入组件的构造参数，不增加框架 DI 配置入口。框架复用 Dispatcher，每次请求各自创建 Request、Response 和控制器。

Router 使用 `App\HttpController\Router`，路由未匹配时允许按控制器路径解析。路由业务规则在既有 Router 初始化接口中设置，用户请求、结束和异常钩子继续保留。

只对最终采用框架默认 request 入口的服务装配并初始化 Dispatcher。用户显式接管原始 request 时保留既有行为，不额外加载未使用的 Router 或扫描控制器目录。Worker 内加载且未被父进程预加载的路由与控制器代码可随 Worker 重载更新，不新增动态配置生命周期。

### 请求与异常

请求顺序为全局请求钩子、HTTP 分发、全局结束钩子、响应提交。全局请求钩子返回 `false` 时结束分发，结束钩子仍执行。请求对象、响应对象构造或钩子读取失败时只记录异常并返回，不额外发送原生 500。

控制器内部的前置方法、参数绑定、业务执行和 `afterAction` 由 HTTP 组件负责。框架的结束钩子与控制器的 `afterAction` 分别按各自边界执行。

业务可以处理参数错误、请求方法错误和业务异常。未处理的业务异常由框架记录；响应仍可重置时准备通用 500，完整异常及调用栈交给日志。默认响应中的错误详情和调试展示策略见设计文档的待确认事项。

响应提交使用 HTTP 4.x 的 `send()`，默认异常响应通过 `reset()` 放弃尚未发送的旧正文、文件和全部业务响应头，再准备通用 500。逻辑结束、已开始分块、已提交或 detach 时不重置，按组件约定收尾。不预检原生可写性，提交失败按 `send()` 的实际返回或异常记录，不重试或补发。异常处理器再次抛出以及提交失败也必须有可验证的结果。

### 统一进程登记

框架能力入口 CommandRunner、TaskManager、ProcessRegistry 和 Crontab 统一归入 `Ability` 目录。主框架新增全局入口 `EasySwoole\EasySwoole\Ability\ProcessRegistry::getInstance()`，在父进程、用户 initialize 前准备共享资源。应用继续在既有 initialize 或 mainServerCreate 阶段登记自定义进程，不引入新的注册阶段。Task、Crontab 和内置 Bridge 的进程均加入该实例，最后统一调用 `attachToServer()` 一次。

Task 3.0.2 与 Crontab 2.0.2 已统一提供 `attachRegistry(ProcessRegistry $registry)`，该步骤创建并登记各自的进程。独立使用时，由应用创建并传入注册器，选择 Server 挂载或独立监管。全局单例由主框架提供。

原生 worker 在启动回调中使用同一个注册器登记，并在当前进程上报心跳。master 和 manager 的运行管理交给 Swoole，不接入框架注册器、Reporter 或进程终止操作。master 的启动、退出回调仅维护服务运行描述，manager 的默认启动回调保留进程命名。进程列表与运行管理通道覆盖业务 Worker、Task、Crontab、Bridge 和自定义进程，按进程 ID、代次和 PID 核对操作目标；服务整体停止与重载仍使用 server stop/reload。

组件的业务状态继续由组件自身管理，Task 的接单状态和 Crontab 的调度状态分别通过公开接口读取。主框架负责注册顺序、单次挂载和原生进程的生命周期接入。

注册器的进程定义查询与共享运行记录查询分开。运维列表使用 `getProcessInfoList()`，覆盖原生与自定义进程；`getProcessList()` 用于查询已登记的自定义进程对象。全局入口只增加框架单例获取方式，不增加 Task、Crontab、终端交互或信号控制职责。

### Task、Crontab 与命令交互

继续保留 TaskManager 和 Crontab 的 `getInstance()`、配置、业务投递及 Job 注册方式。应用在原有事件中完成配置和注册，Core 内部改用 `attachRegistry()`，不让项目新增一次挂载调用。

Task 业务 `sync()/async()` 直接使用 Task 组件，Bridge 只承担状态查询和 Worker 运维。`task show` 展示接单、运行与本代统计，`task reload` 保留普通和滚动模式；`server reload` 沿用原生 worker 重载语义，不代替自定义 Task 和 Crontab 进程重启。

Crontab 通过组件公开接口暂停、恢复、修改规则和立即执行，框架不直接改内部调度标记。Job 运行状态按 Scheduler 既有生命周期建立，启动初期暂时不完整属于内部管理入口允许的过渡状态，不要求父进程提前填充全部记录。`crontab reload` 重启组件进程，保留当前服务共享调度状态；完整服务重启不承诺动态修改持久化。立即执行等待组件回复，超时可能已产生业务效果，不自动重试。

保留现有 command/action 层级、选项和筛选语义。无参数展示带终端颜色能力的命令列表，只有命令名时展示 action 帮助；需要目标的操作在缺省目标时支持选择和确认，无交互终端则要求显式目标。状态支持 watch 刷新，详细命令清单和操作边界见设计文档。

### 声明检查与文档生成

主框架不内置 http 指令组。声明检查直接使用 HTTP Annotation 的 `AnnotationChecker::check()`，安装生成的独立脚本 `http-document.php` 在生成文档前调用该接口。声明检查和文档生成在打包前的源码项目中完成，不自动解包或增加第二套扫描器。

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

首轮工作覆盖 Core 逐函数职责及兼容边界、Composer 依赖和平台要求、稳定薄入口与按需初始化、固定运行描述、全局 ProcessRegistry、Task/Crontab 管理、内置 Bridge、运行命令适配、HTTP 分发接入、请求生命周期、安装资源、声明检查及对应验收。主流程方法和对外事件保持原有契约，只优化内部实现。命令层参考 3.8.1，按 server、process、task、crontab 分组；每组由一个实现 CommandInterface 的类集中声明操作并分发到组内方法，install 为独立命令。帮助、解析和校验继续由 Command 组件负责，空 action 显示本组帮助；不要求每个 action 单独建类，不为分发、筛选参数或文字标签另设无独立职责的类。

后续结构整理以这次接入中出现的实际重复或职责问题为依据。命令、Task、Crontab 等模块通过回归验证评估新运行环境的影响。

## 验收要求

| 场景 | 验收结果 |
| --- | --- |
| PHP 8.2 和支持的较新 PHP 环境 | 正式依赖可安装，平台检查和相关测试通过 |
| 新项目安装 | 薄入口与 HTTP 示例可运行，参数校验和文档生成可用，已有项目文件默认保留 |
| 命令入口 | 项目入口与 Composer bin 行为一致，改变工作目录不改变显式根目录 |
| Core 与事件 | 程序化启动链、initialize/mainServerCreate 及事件名称、参数形式和顺序保持一致，EventRegister 引用 Runtime 中的类型 |
| 管理初始化 | 查询不触发应用 initialize，自定义命令帮助可通过轻量注册显示 |
| 全局进程入口 | 用户在原有事件登记进程，Task/Crontab/Bridge 共用注册器并只挂载一次 |
| Task 与 Crontab | 业务调用、Job 注册可继续使用，Worker 换代统计和调度状态保留符合组件实际能力 |
| 内部管理可用性 | Task、Crontab、Bridge 启动或重启期间允许暂不可用和状态不完整，框架直接反馈当前结果 |
| 运行描述 | 由 master 发布清理，子进程重启不删除；同一实例身份拒绝重复启动，旧实例不删除新描述 |
| 本地控制 | Bridge 不可用时按记录的实际 pidFile 控制，自定义 PID 路径可用 |
| Router 与控制器路径解析 | 明确验证成功路由、未命中、404、405 与路由参数，原始 request 接管不初始化默认 Dispatcher |
| 配置更新 | 父进程配置经完整重启生效，不把 Worker reload 当作重新加载应用配置 |
| 请求数据 | JSON、表单、查询参数和上传按声明交付 |
| 鉴权与中断 | 前置方法、豁免和返回 `false` 的执行顺序符合组件约定 |
| 异常 | 业务处理、全局处理、处理器抛出和结束钩子抛出各有回归用例 |
| 输出 | 普通正文、提前结束、分块和文件输出正确提交 |
| 并发 | 同一 worker 中的请求、DTO、路由参数和上下文互不串用 |
| 部署 | 应用目录与运行目录分离时可加载运行资源；PHAR 在打包前检查和生成文档，当前不在包内执行源码扫描 |
| 运维 | server、process、task、crontab 通过真实进程联调，验证统一信号操作、目标换代、部分结果、中断和超时语义 |

验收同时包含组件接入测试和独立进程发起的真实 HTTP 请求。每项回归明确结果与执行次数，特别核对结束钩子和响应提交次数。

## 推进顺序

1. 明确稳定入口、双根目录、运行描述位置，以及配置和异常处理选择。
2. 完成薄入口和按需初始化，验证两类命令入口与安装文件归属。
3. 接入已核实的 Process、Task、Crontab 正式版本，完成全局注册器与原生进程心跳，沿用组件既有状态建立时机。
4. 接入运行描述和内置 Bridge，替换运行查询与操作调用，验证独立 CLI 进程。
5. 完成 HTTP 接入、安装资源与独立文档生成脚本，验证从空目录开始的使用流程。
6. 完成异常、并发、部署方式和真实进程联调验收。
7. 根据验收结果准备 alpha、beta、RC 及正式版本，文档仓库同步维护 4.x 内容。
