<?php

declare(strict_types=1);

use Swoole\Process;
use EasySwoole\EasySwoole\Runtime\RuntimeInstance;

/**
 * 真实多进程验收：服务进程与 CLI 分别启动，所有文件写入临时项目。
 * 执行：php tests/Integration/run.php。失败时保留临时目录和日志。
 */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

final class RuntimeIntegration
{
    private string $root;
    private string $tempDir;
    private int $port;
    private mixed $server = null;
    private int $assertions = 0;

    public function __construct(
        private readonly string $framework,
        private readonly bool $daemon = false,
        private readonly bool $raw = false,
        private readonly bool $readOnly = false,
        private readonly int $mode = SWOOLE_PROCESS,
    ) {
        $this->root = '/tmp/es4-test-' . bin2hex(random_bytes(5));
        $this->tempDir = $this->root . '-runtime';
        mkdir($this->tempDir, 0700);
        mkdir($this->root . '/App/HttpController', 0700, true);
        mkdir($this->root . '/vendor/bin', 0700, true);
        $autoload = var_export($framework . '/vendor/autoload.php', true);
        file_put_contents($this->root . '/vendor/autoload.php', "<?php return require {$autoload};");
        $binary = var_export($framework . '/bin/easyswoole.php', true);
        // Composer 代理只提供自动加载路径并转入框架包内脚本。
        file_put_contents($this->root . '/vendor/bin/easyswoole.php', "<?php\n"
            . "\$GLOBALS['_composer_autoload_path'] = __DIR__ . '/../autoload.php';\n"
            . "require {$binary};\n");
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        if ($socket === false) { throw new RuntimeException($errorMessage); }
        $this->port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        $fixture = dirname(__DIR__) . '/Fixtures/Runtime';
        foreach (['EasySwooleEvent.php', 'query.php', 'manager-start.php'] as $file) { copy($fixture . '/' . $file, $this->root . '/' . $file); }
        copy($fixture . '/FixtureCommand.php', $this->root . '/App/FixtureCommand.php');
        copy($daemon ? $framework . '/src/Resource/Http/Index._php' : $fixture . '/Index.php', $this->root . '/App/HttpController/Index.php');
        copy($framework . '/src/Resource/Http/Router._php', $this->root . '/App/HttpController/Router.php');
        copy($framework . '/src/Resource/easyswoole', $this->root . '/easyswoole.php');
        file_put_contents($this->root . '/bootstrap.php', <<<'PHP'
            <?php
            use EasySwoole\EasySwoole\Ability\Bridge;
            use App\FixtureCommand;

            $loader = require __DIR__ . '/vendor/autoload.php';
            $loader->addPsr4('App\\', __DIR__ . '/App', true);
            Bridge::getInstance()->getCommandContainer()->set(new FixtureCommand('fixture.bootstrap',
                static fn (): array => [EASYSWOOLE_TEMP_DIR, EASYSWOOLE_LOG_DIR, getmypid()]));
            PHP);
        if (!$this->daemon && !$this->raw && !$this->readOnly) {
            // 仅模拟用户名映射缺失，真实服务仍以当前有效 UID 启动并接受管理查询。
            file_put_contents($this->root . '/identity.php', <<<'PHP'
                <?php
                namespace EasySwoole\EasySwoole\Internal\Command\DefaultCommand;
                function posix_getpwuid(int $uid): array|false { return false; }
                PHP);
            file_put_contents($this->root . '/bootstrap.php', "\nrequire __DIR__ . '/identity.php';", FILE_APPEND);
        }
        file_put_contents($this->root . '/secret', 'PRIVATE FILE CONTENT');
        $config = [
            'SERVER_NAME' => 'RuntimeTest',
            'TEST_REPLACE_EVENTS' => $raw,
            // 只有应用 initialize() 知道最终目录，管理命令仅读取模式文件会找不到实例。
            'TEST_RUNTIME_DIR' => $this->tempDir,
            'LOG' => ['displayConsole' => false],
            'MAIN_SERVER' => [
                'LISTEN_ADDRESS' => '127.0.0.1', 'PORT' => $this->port,
                'SERVER_TYPE' => 2, 'RUN_MODEL' => $mode, 'SOCK_TYPE' => SWOOLE_TCP,
                'SETTING' => ['worker_num' => 1, 'reload_async' => true, 'max_wait_time' => 2,
                    'enable_coroutine' => true, 'enable_deadlock_check' => false, 'pid_file' => $this->tempDir . '/custom.pid'],
                'TASK' => ['workerNum' => 2, 'maxRunningNum' => 4, 'pushTimeOut' => 2],
            ],
        ];
        file_put_contents($this->root . '/dev.php', '<?php return ' . var_export($config, true) . ';');
        if ($raw) {
            // 原始 request 接管后不得装配默认 Dispatcher，故意放入无法使用的 Router。
            file_put_contents($this->root . '/App/HttpController/Router.php', '<?php throw new RuntimeException("Router must not be loaded");');
        }
        if ($this->readOnly) { $this->makeReadOnly($this->root); }
    }

    public function run(): int
    {
        $success = false;
        try {
            if ($this->readOnly) { $this->check(!is_writable($this->root), '项目目录实际只读'); }
            $this->server = proc_open([PHP_BINARY, $this->root . ($this->raw ? '/manager-start.php' : '/easyswoole.php'), 'server', 'start', ...($this->daemon ? ['--d'] : [])],
                [0 => ['file', '/dev/null', 'r'], 1 => ['file', $this->tempDir . '/service.log', 'a'], 2 => ['file', $this->tempDir . '/service.log', 'a']], $pipes, $this->root);
            if (!is_resource($this->server)) { throw new RuntimeException('cannot launch service'); }
            $this->wait(fn () => is_file($this->descriptionPath()), 'runtime description');
            $description = $this->description();
            $this->check(!is_dir($this->root . '/Temp') && !is_dir($this->root . '/Log')
                && !is_dir($this->root . '/.easyswoole') && is_file($this->descriptionPath())
                && is_file($this->tempDir . '/.easyswoole/dev.instance.lock')
                && !file_exists($this->tempDir . '/.easyswoole/dev.lock'), '外部 TEMP_DIR 只需运行描述和实例锁');
            $this->check($description['protocolVersion'] === 3 && !isset($description['maxPacketSize']), '运行描述使用管理协议 3');
            $this->check($description['socketPath'] === $this->tempDir . '/RuntimeTest.dev.Bridge.sock', 'Bridge Socket 使用服务名和模式');
            $this->check($description['pidFile'] === $this->tempDir . '/custom.pid', '自定义 PID 文件');
            $rows = $this->wait(function (): array|false {
                $reply = $this->query('processInfo');
                return $reply['code'] === 'ok' && count($reply['data']) === ($this->raw ? 6 : 7) ? $reply['data'] : false;
            }, 'all fixture processes');
            $this->check(count($rows) === ($this->raw ? 6 : 7), '业务 Worker、Task、Crontab、Bridge 和自定义进程统一登记');
            $this->wait(fn () => count(glob($this->tempDir . '/RuntimeTest.dev.TaskWorker.*.sock')) === 2
                && file_exists($this->tempDir . '/RuntimeTest.dev.CrontabWorker.normal.sock'), 'component sockets');
            $this->check(true, 'Task 和 Crontab Socket 位于同一个 TEMP_DIR');
            $this->check(!isset($rows['easyswoole.master']) && !isset($rows['easyswoole.manager']), 'master 和 manager 不进入框架进程登记');
            $this->wait(fn () => $this->http('/')[0] === 200, 'HTTP');
            if (!$this->daemon && !$this->raw && !$this->readOnly) {
                $uid = (string) posix_geteuid();
                $this->check(preg_match('/user +: ' . preg_quote($uid, '/') . '(?:\s|$)/',
                    file_get_contents($this->tempDir . '/service.log')) === 1, '无用户名映射仍启动，启动输出展示数字 UID');
                $identity = $this->query('serverStatus');
                $this->check($identity['code'] === 'ok' && $identity['data']['env']['user'] === $uid,
                    'Bridge 状态使用运行侧数字 UID');
                $status = $this->command(['server', 'status']);
                $this->check($status['code'] === 0 && preg_match('/user +: ' . preg_quote($uid, '/') . '(?:\s|$)/', $status['output']) === 1,
                    'server status 展示数字 UID');
            }
            if ($this->raw) {
                $this->check($this->http('/')[1] === 'raw request', '原始 request 接管不加载 Router');
                $this->check(is_file($this->tempDir . '/replaced-manager-start'), 'mainServerCreate 可覆盖 ManagerStart 默认回调');
                $this->check(is_file($this->tempDir . '/replaced-worker-start'), 'createServer 后可覆盖 WorkerStart 默认回调');
                $this->check(!isset($rows['easyswoole.worker.0']), '用户 set 完整替换框架默认监控');
            } elseif ($this->daemon) {
                $this->check(str_contains($this->http('/')[1], 'EasySwoole'), '安装示例欢迎页');
                $notFound = file_get_contents($this->framework . '/src/Resource/Http/404.html');
                foreach (['/index/missingAction', '/missingAction'] as $path) {
                    [$status, $body, $headers] = $this->http($path);
                    $this->check($status === 404 && $body === $notFound
                        && preg_match('/^Content-Type:\s*text\/html;\s*charset=utf-8$/mi', implode("\n", $headers)),
                        $path . ' 返回示例 404 页面和 HTML 响应头');
                }
                $greeting = json_decode($this->http('/hello/world')[1], true, flags: JSON_THROW_ON_ERROR);
                $this->check(($greeting['result']['greeting'] ?? null) === '你好，world', '安装示例路由接口');
                [$status, $body, $headers] = $this->http('/doc');
                $this->check($status === 200 && preg_match('/^Content-Type:\s*text\/html;\s*charset=utf-8$/mi', implode("\n", $headers)),
                    '示例文档返回 HTML 页面');
                $route = json_encode('/hello/{who}', JSON_THROW_ON_ERROR);
                $this->check(str_contains($body, $route) && !str_contains($body, 'FixtureOfflineDocs'),
                    '示例控制器直接生成文档，使用本地路由映射');
                $this->check($this->command(['http', 'check'])['code'] === 0 && $this->command(['http', 'build-doc', '--output=' . $this->tempDir . '/http-document.html'])['code'] === 0, '安装示例声明与文档生成');
                $html = file_get_contents($this->tempDir . '/http-document.html');
                $this->check(str_contains($html, $route) && str_contains($html, 'FixtureOfflineDocs'),
                    '离线文档使用项目工厂指定的名称和路由映射');
            } else {
                $this->check(str_contains($this->http('/hello/world')[1], '"hello":"world"'), 'HTTP Annotation 路由参数');
                $this->check(str_contains($this->http('/task')[1], '"value":"done"'), '真实 Task 同步投递');
                foreach (['/failure', '/fileFailure'] as $path) {
                    [$status, $body, $headers] = $this->http($path);
                    $this->check($status === 500 && $body === 'Internal Server Error', $path . ' 异常响应不泄漏内容');
                    if ($path === '/fileFailure') {
                        $this->check(!preg_match('/^(?:Content-Disposition|Content-Encoding|Set-Cookie):/mi', implode("\n", $headers))
                            && !in_array('Content-Length: 999', $headers, true)
                            && !in_array('Content-Type: application/octet-stream', $headers, true), '默认 500 清除旧文件响应头与 Cookie');
                    }
                }
                foreach (['/intercept' => 'intercepted', '/logicalEnd' => 'ended', '/chunk' => 'part-apart-b', '/download' => 'PRIVATE FILE CONTENT'] as $path => $expected) {
                    [$status, $body] = $this->http($path);
                    $this->check($status === 200 && $body === $expected, $path . ' 正确提交');
                    $hooks = file_get_contents($this->tempDir . '/http-hooks');
                    $this->check(substr_count($hooks, "before:{$path}\n") === 1 && substr_count($hooks, "after:{$path}\n") === 1, $path . ' 前后钩子各执行一次');
                }
                [$status, $body] = $this->http('/afterFailure');
                $this->check($status === 500 && $body === 'Internal Server Error', '结束钩子抛错时默认 500 替换已有正文');
                [$status, $body] = $this->http('/doubleFailure');
                $hooks = file_get_contents($this->tempDir . '/http-hooks');
                $this->check($status === 500 && $body === 'Internal Server Error' && !str_contains($hooks, "after:/doubleFailure\n"),
                    '分发异常直接进入默认处理，跳过结束钩子');
                $this->check(substr_count($hooks, "after:/afterFailure\n") === 1, '结束钩子抛错后不再调用');
                foreach (['/chunkFailure' => [200, 'part'], '/emptyChunkFailure' => [500, 'Internal Server Error'], '/logicalEndFailure' => [200, 'chosen']] as $path => $expected) {
                    [$status, $body] = $this->http($path);
                    $this->check([$status, $body] === $expected, $path . ' 按实际发送进度收尾');
                }
                $this->http('/block');
                $worker = $this->row($this->query('processInfo')['data'], 'easyswoole.worker.0');
                $this->check($worker['maxHeartbeatDelayMs'] >= 150, '同步阻塞反映为心跳延迟');
                if (!$this->daemon) { $this->exerciseManagement($description); }
            }
            $duplicate = $this->command(['server', 'start']);
            $this->check($duplicate['code'] !== 0 && str_contains($duplicate['output'], 'already running'), '重复启动拒绝占用实例');
            $this->check($this->description()['runId'] === $description['runId'], '重复启动不覆盖运行描述');
            if (!$this->raw) { $this->exerciseRestart($description); }
            if (!$this->raw && !$this->daemon && !$this->readOnly) { $this->exerciseForceStop(); }
            $shutdowns = substr_count(file_get_contents($this->tempDir . '/events'), "beforeShutdown\n");
            $this->check($this->command(['server', 'stop'])['code'] === 0, '独立 CLI 停止服务');
            $this->wait(fn () => !is_file($this->descriptionPath()), 'runtime cleanup');
            $this->check(!is_file($description['pidFile']), 'Swoole 正常退出后删除 PID 文件');
            $events = file_get_contents($this->tempDir . '/events');
            $this->check(substr_count($events, "shutdown-lock:occupied\n") === $shutdowns + 1
                && !(new RuntimeInstance($this->tempDir, 'dev'))->isOccupied(), '用户 onShutdown 执行期间持锁，退出后释放');
            $this->check(substr_count($events, "beforeShutdown\n") === $shutdowns + 1
                && strrpos($events, "beforeShutdown\n") < strrpos($events, "shutdown\n"),
                '原生 beforeShutdown 在 shutdown 前执行，默认退出清理仍生效');
            $this->check(str_starts_with($events, "initialize\nmainServerCreate\nworkerStart:0\n"), '应用生命周期顺序保留');
            $success = true;
            echo ($this->mode === SWOOLE_BASE ? 'BASE ' : 'PROCESS ')
                . ($this->readOnly ? '只读项目与外部 TEMP_DIR' : ($this->daemon ? '守护模式' : ($this->raw ? '原始 request' : '默认 HTTP'))) . "：{$this->assertions} 项验收通过\n";
            return $this->assertions;
        } finally {
            $this->cleanupService();
            if ($success) { $this->remove($this->root); $this->remove($this->tempDir); }
            else { fwrite(STDERR, '失败项目与日志保留：' . $this->root . ' / ' . $this->tempDir . "\n"); }
        }
    }

    private function exerciseForceStop(): void
    {
        $before = $this->description();
        $snapshot = $this->query('serverProcessPids');
        $this->check($snapshot['code'] === 'ok' && $snapshot['data']['masterPid'] === $before['masterPid']
            && $snapshot['data']['managerPid'] > 0, '强杀快照读取当前 Swoole master 和 manager');
        $registered = array_column($this->query('processInfo')['data'], 'pid');
        $targets = $snapshot['data']['pids'];
        sort($registered);
        sort($targets);
        $this->check(count($targets) === 7 && $targets === $registered, '强杀快照中的业务 PID 与 Registry 当前登记一致');
        $pids = array_unique([$snapshot['data']['masterPid'], $snapshot['data']['managerPid'], ...$targets]);
        $stop = $this->command(['server', 'stop', '--force']);
        $this->check($stop['code'] === 0 && str_contains($stop['output'], 'process exit is not confirmed'),
            'CLI 强杀回执只声明逐 PID 发送结果');
        foreach ($pids as $pid) {
            $this->check(str_contains($stop['output'], "PID {$pid}: "), '强杀回执保留 PID ' . $pid . ' 的结果');
        }
        // 本场景无重载并发，确认这些实际目标退出；这不是强杀命令对任意场景的保证。
        $this->wait(function () use ($pids): bool {
            if (is_resource($this->server)) { proc_get_status($this->server); }
            foreach ($pids as $pid) {
                if (Process::kill($pid, 0)) { return false; }
            }
            return true;
        }, 'snapshot targets exit');
        $instance = new RuntimeInstance($this->tempDir, 'dev');
        $this->check(!$instance->isOccupied(), '强杀目标退出后实例锁已释放');
        $this->check($this->description()['runId'] === $before['runId'] && is_file($before['pidFile']),
            '强杀不主动删除运行描述或 PID 文件');
        $this->check($this->command(['server', 'start', '--d'])['code'] === 0, '强杀后沿原有入口重新启动');
        $this->wait(fn () => is_file($this->descriptionPath()) && $this->description()['runId'] !== $before['runId'], 'start after force stop');
        $this->wait(fn () => count($this->query('processInfo')['data']) === 7, 'processes after force stop');
        $before = $this->description();
        $restart = $this->command(['server', 'restart', '--force']);
        $this->check($restart['code'] === 0 && str_contains($restart['output'], 'process exit is not confirmed')
            && str_contains($restart['output'], 'restarting'), '强制重启先发送快照信号，再等待实例退出后启动');
        $this->wait(fn () => is_file($this->descriptionPath()) && $this->description()['runId'] !== $before['runId'], 'forced restart generation');
        $this->wait(fn () => count($this->query('processInfo')['data']) === 7, 'processes after forced restart');
        $this->check(true, '强制重启创建新实例且各组件重新登记');
    }

    private function exerciseManagement(array $description): void
    {
        $before = substr_count(file_get_contents($this->tempDir . '/events'), "initialize\n");
        $creations = substr_count(file_get_contents($this->tempDir . '/events'), "mainServerCreate\n");
        $bridge = $this->row($this->query('processInfo')['data'], 'RuntimeTest.dev.Bridge');
        $external = $this->directRequest($description, 'processInfo');
        $this->check($external['status'] === 'SUCCESS' && $external['args']['code'] === 'ok'
            && $external['args']['runId'] === $description['runId']
            && $external['args']['data'][$bridge['processId']]['pid'] === $bridge['pid'], '外部工具直连 Socket 查询运行实例');
        $expired = $this->directRequest($description, 'processInfo', expiresAt: microtime(true) - 1);
        $this->check($expired['args']['code'] === 'error' && $expired['args']['message'] === 'management request expired',
            '接收过期管理请求后拒绝分发');
        $this->check($this->query('fixture.bootstrap')['args'] === [$this->tempDir, $this->tempDir . '/Log', $bridge['pid']],
            'bootstrap 提前注册的命令在 Bridge 进程中读取最终目录');
        $custom = $this->query('fixture.echo', ['runId' => 'business-run', 'store' => '中文']);
        $this->check($custom['status'] === 'SUCCESS' && $custom['args']['arguments'] === ['runId' => 'business-run', 'store' => '中文'], '自定义命令保留业务 runId 和原始数据');
        $this->check($custom['args']['pid'] === $bridge['pid']
            && $custom['args']['mode'] === 'dev', '命令继承启动前注册并在 Bridge 进程执行');
        $this->check($this->query('fixture.main')['args'] === 'mainServerCreate', 'mainServerCreate 中注册的命令可调用');
        $this->check($this->query('fixture.fail')['status'] === 'COMMAND_EXEC_ERROR', '自定义命令异常走失败回复');
        $this->check($this->query('fixture.missing')['status'] === 'COMMAND_NOT_FOUND', '未注册命令走失败回复');
        $control = $this->query('fixture.control');
        $this->check($control['args'][0]['deferred'] && $control['args'][0]['signal'] === SIGKILL, '自定义回复的控制同名字段原样返回');
        $this->check($this->row($this->query('processInfo')['data'], 'RuntimeTest.dev.Bridge')['pid'] === $bridge['pid'], '自定义回复不触发 Bridge 终止信号');
        $masterSelection = $this->command(['process', 'kill', '--pid=' . $description['masterPid']]);
        $this->check($masterSelection['code'] === 0 && str_contains($masterSelection['output'], 'No processes matched'), 'process kill 不匹配 master');
        foreach ([['server', 'status'], ['process', 'show'], ['task', 'show'], ['crontab', 'show']] as $tokens) {
            $result = $this->command($tokens);
            $this->check($result['code'] === 0, implode(' ', $tokens));
        }
        $events = file_get_contents($this->tempDir . '/events');
        $this->check(substr_count($events, "initialize\n") === $before + 5
            && substr_count($events, "mainServerCreate\n") === $creations, '五次管理命令各初始化一次，不创建服务');
        $before = substr_count($events, "initialize\n");
        $checked = $this->command(['http', 'check']);
        $this->check($checked['code'] === 0, 'http check: ' . $checked['output']);
        $document = $this->command(['http', 'build-doc', '--output=' . $this->tempDir . '/http-document.html']);
        $this->check($document['code'] === 0 && is_file($this->tempDir . '/http-document.html'), '声明检查与 HTML 文档生成: ' . $document['output']);
        $this->check(str_contains(file_get_contents($this->tempDir . '/http-document.html'), json_encode('/hello/{who}', JSON_THROW_ON_ERROR)), 'HTTP 文档使用初始化中注册的路由映射');
        $this->check(substr_count(file_get_contents($this->tempDir . '/events'), "initialize\n") === $before + 2
            && substr_count(file_get_contents($this->tempDir . '/events'), "mainServerCreate\n") === $creations, '两个 HTTP 工具各初始化一次，不创建服务');
        $components = array_count_values(array_filter(array_column($this->query('processInfo')['data'], 'component')));
        $this->check(($components['task'] ?? 0) === 2 && ($components['crontab'] ?? 0) === 2, '按登记类型识别 Task 和 Crontab 进程');
        foreach ([['task', 'reload'], ['task', 'reload', '--force']] as $tokens) {
            $previous = $this->query('taskStatus')['data'];
            $this->check(count($previous) === 2, '重载前可查询两个 Task Worker');
            $result = $this->command($tokens);
            $this->check($result['code'] === 0, implode(' ', $tokens) . ': ' . $result['output']);
            // 仅测试等待宿主拉起新 Worker，命令发送完信号即返回。
            $this->wait(function () use ($previous): bool {
                $current = $this->query('taskStatus')['data'];
                foreach ($previous as $index => $worker) {
                    if (empty($current[$index]['accepting']) || $current[$index]['pid'] === $worker['pid']) {
                        return false;
                    }
                }
                return true;
            }, 'Task workers after ' . implode(' ', $tokens));
        }
        $this->wait(fn () => isset($this->query('crontabInfo')['data']['demo']), 'Crontab state');
        $crontab = array_filter($this->query('processInfo')['data'], static fn (array $row) => $row['component'] === 'crontab');
        foreach ([['crontab', 'runJobNow', '--taskName=demo'], ['crontab', 'stop', '--taskName=demo'],
            ['crontab', 'resumeAll'], ['crontab', 'stopAll'], ['crontab', 'resume', '--taskName=demo'], ['crontab', 'stop', '--taskName=demo'],
            ['crontab', 'setCrontabRule', '--taskName=demo', '--taskRule=*/2 * * * *'], ['crontab', 'reload']] as $tokens) {
            $result = $this->command($tokens);
            $this->check($result['code'] === 0, implode(' ', $tokens) . ': ' . $result['output']);
        }
        $this->check(is_file($this->tempDir . '/jobs'), 'Crontab 任务真实执行');
        $this->wait(function () use ($crontab): bool {
            $current = $this->query('processInfo')['data'];
            foreach ($crontab as $id => $row) {
                if (($current[$id]['generation'] ?? 0) <= $row['generation'] || $current[$id]['pid'] === $row['pid']) {
                    return false;
                }
            }
            $job = $this->query('crontabInfo')['data']['demo'] ?? null;
            return $job !== null && $job['isStop'] === 1 && $job['taskRule'] === '*/2 * * * *';
        }, 'Crontab replacement state');
        $this->check(true, 'Crontab 重启保留暂停和规则');
        $snapshot = $this->query('crontabInfo');
        $reply = $this->query('resumeCrontabRule', ['taskName' => 'missing'], $snapshot['runId']);
        $this->check($reply['code'] === 'error', 'Crontab 返回单项失败');
        $reply = $this->query('resumeCrontabRule', ['taskName' => 'demo'], $snapshot['runId']);
        $this->check($reply['code'] === 'ok' && $this->query('crontabInfo')['data']['demo']['isStop'] === 0,
            'Crontab 转发单项恢复');
        $reply = $this->query('stopCrontabRule', ['taskName' => 'demo'], expectedRunId: 'expired-run');
        $this->check($reply['code'] === 'error' && $this->query('crontabInfo')['data']['demo']['isStop'] === 0,
            '旧 runId 不能控制当前实例');
        $bridge = $this->row($this->query('processInfo')['data'], 'RuntimeTest.dev.Bridge');
        $rejected = $this->directRequest($description, 'processTerminate', ['targets' => [$bridge]]);
        $this->check($rejected['args']['code'] === 'error', '直连工具不能要求 Bridge 发送信号');
        $this->check($this->command(['process', 'kill', '--pid=' . $bridge['pid']])['code'] === 0, 'CLI 直接向 Bridge 发送信号');
        $this->wait(function () use ($bridge): bool {
            $current = $this->row($this->query('processInfo')['data'], 'RuntimeTest.dev.Bridge');
            return $current['generation'] > $bridge['generation'] && $current['pid'] !== $bridge['pid'];
        }, 'Bridge replacement');
        $this->check($this->description()['runId'] === $description['runId'], 'Bridge 重启不删除运行描述');
        $worker = $this->row($this->query('processInfo')['data'], 'easyswoole.worker.0');
        $offset = strlen(file_get_contents($this->tempDir . '/events'));
        $this->check($this->command(['server', 'reload'])['code'] === 0, '原生 Worker reload');
        $this->wait(fn () => $this->row($this->query('processInfo')['data'], 'easyswoole.worker.0')['generation'] > $worker['generation'], 'native Worker replacement');
        $this->wait(fn () => str_contains(substr(file_get_contents($this->tempDir . '/events'), $offset), "afterReload\n"), 'native reload events');
        $reloadEvents = substr(file_get_contents($this->tempDir . '/events'), $offset);
        $this->check(substr_count($reloadEvents, "beforeReload\n") === 1
            && substr_count($reloadEvents, "afterReload\n") === 1
            && strpos($reloadEvents, "beforeReload\n") < strpos($reloadEvents, "afterReload\n"),
            '原生 beforeReload/afterReload 各执行一次且顺序不变');
        $this->check($this->description()['runId'] === $description['runId'], 'Worker 重启不删除运行描述');
    }

    private function exerciseRestart(array $old): void
    {
        $before = file_get_contents($this->tempDir . '/events');
        $initializations = substr_count($before, "initialize\n");
        $creations = substr_count($before, "mainServerCreate\n");
        $expectedName = $this->readOnly ? 'RuntimeTest' : 'RestartedRuntime';
        if (!$this->readOnly) {
            $config = require $this->root . '/dev.php';
            $config['SERVER_NAME'] = $expectedName;
            // 首次启动验证默认异常处理，完整重启后验证用户接管。
            $config['TEST_HTTP_EXCEPTION_HANDLER'] = !$this->daemon;
            $config['MAIN_SERVER']['SETTING']['daemonize'] = false;
            file_put_contents($this->root . '/dev.php', '<?php return ' . var_export($config, true) . ';');
        }
        $result = $this->command(['server', 'restart']);
        $this->check($result['code'] === 0, '完整重启默认使用 dev 和守护模式: ' . $result['output']);
        $this->wait(fn () => is_file($this->descriptionPath()) && $this->description()['runId'] !== $old['runId'], 'new service runtime');
        $current = $this->description();
        $this->check($current['masterPid'] !== $old['masterPid'] && !posix_kill($old['masterPid'], 0), '旧 Master 退出后启动新的服务实例');
        $status = $this->wait(function (): array|false {
            $reply = $this->query('serverStatus');
            return $reply['code'] === 'ok' ? $reply['data'] : false;
        }, 'restarted Bridge');
        $this->check($status['env']['run mode'] === 'dev' && $status['env']['daemonize'] === true, '重启默认守护模式覆盖配置中的 false');
        $worker = $this->wait(function (): array|false {
            return $this->query('processInfo')['data']['easyswoole.worker.0'] ?? false;
        }, 'restarted Worker');
        $this->check($worker['processGroup'] === $expectedName . '.dev.Worker', '重启重新读取配置并登记新进程');
        $this->wait(fn () => $this->http('/')[0] === 200, 'restarted HTTP');
        if (!$this->readOnly && !$this->daemon) {
            [$status, $body] = $this->http('/handledFailure');
            $hooks = file_get_contents($this->tempDir . '/http-hooks');
            $this->check($status === 409 && $body === 'handled', '自定义全局异常处理');
            $this->check(substr_count($hooks, "exception:/handledFailure\n") === 1
                && !str_contains($hooks, "after:/handledFailure\n"), '处理器接管一次，返回后不补跑结束钩子');
        }
        $this->check(substr_count(file_get_contents($this->tempDir . '/events'), "initialize\n") === $initializations + 1
            && substr_count(file_get_contents($this->tempDir . '/events'), "mainServerCreate\n") === $creations + 1, '完整重启按原有生命周期初始化一次');
    }

    private function command(array $tokens, string $script = 'easyswoole.php'): array
    {
        $process = proc_open([PHP_BINARY, $this->root . '/' . $script, ...$tokens],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->root);
        foreach ($pipes as $pipe) { stream_set_blocking($pipe, false); }
        $output = '';
        $deadline = microtime(true) + 40;
        do {
            foreach ($pipes as $pipe) { $output .= stream_get_contents($pipe); }
            // 回收已退出的前台服务，模拟正常 shell，防止测试父进程保留僵尸 PID。
            if (is_resource($this->server)) { proc_get_status($this->server); }
            $status = proc_get_status($process);
            if (!$status['running']) { break; }
            if (microtime(true) > $deadline) { proc_terminate($process, SIGKILL); throw new RuntimeException('CLI timed out: ' . implode(' ', $tokens)); }
            usleep(5000);
        } while (true);
        foreach ($pipes as $pipe) { $output .= stream_get_contents($pipe); fclose($pipe); }
        $closed = proc_close($process);
        return ['code' => $status['exitcode'] >= 0 ? $status['exitcode'] : $closed, 'output' => $output];
    }

    /** 只使用运行描述和标准流，模拟未加载框架客户端的外部运维工具。 */
    private function directRequest(array $description, string $action, array $arguments = [], ?float $expiresAt = null): array
    {
        $stream = stream_socket_client('unix://' . $description['socketPath'], $errno, $error, 2);
        if (!$stream) { throw new RuntimeException($error, $errno); }
        try {
            stream_set_timeout($stream, 2);
            $body = json_encode(['command' => 'BaseService', 'args' => [
                'runId' => $description['runId'], 'action' => $action,
                'arguments' => $arguments, 'expiresAt' => $expiresAt ?? microtime(true) + 2,
            ]], JSON_THROW_ON_ERROR);
            $packet = pack('N', strlen($body)) . $body;
            if (fwrite($stream, $packet) !== strlen($packet)) { throw new RuntimeException('Incomplete write'); }
            $reply = stream_get_contents($stream);
            if (strlen($reply) < 4 || unpack('N', $reply)[1] !== strlen($reply) - 4) {
                throw new RuntimeException('Incomplete Bridge response');
            }
            return json_decode(substr($reply, 4), true, flags: JSON_THROW_ON_ERROR);
        } finally {
            fclose($stream);
        }
    }

    private function query(string $action, array $arguments = [], ?string $expectedRunId = null): array
    {
        $result = $this->command([$action, json_encode($arguments, JSON_THROW_ON_ERROR), ...($expectedRunId === null ? [] : [$expectedRunId])], 'query.php');
        if ($result['code'] !== 0) { throw new RuntimeException($result['output']); }
        return json_decode($result['output'], true, flags: JSON_THROW_ON_ERROR);
    }

    private function http(string $path): array
    {
        $body = @file_get_contents('http://127.0.0.1:' . $this->port . $path, false,
            stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 3]]));
        preg_match('/^HTTP\/\S+ (\d+)/', $http_response_header[0] ?? '', $match);
        return [(int) ($match[1] ?? 0), $body, $http_response_header ?? []];
    }

    private function row(array $rows, string $id): array
    {
        foreach ($rows as $row) { if ($row['processId'] === $id) { return $row; } }
        throw new RuntimeException('missing process ' . $id);
    }

    private function check(bool $condition, string $message): void
    {
        if (!$condition) { throw new RuntimeException($message); }
        $this->assertions++;
    }

    /** 测试中等待子进程启动；产品启动流程不增加就绪等待。 */
    private function wait(callable $condition, string $message): mixed
    {
        $deadline = microtime(true) + 10;
        do {
            try { if ($result = $condition()) { return $result; } }
            catch (RuntimeException) {}
            usleep(50000);
        } while (microtime(true) < $deadline);
        throw new RuntimeException('timed out waiting for ' . $message);
    }

    private function descriptionPath(): string { return $this->tempDir . '/.easyswoole/dev.json'; }
    private function description(): array { return json_decode(file_get_contents($this->descriptionPath()), true, flags: JSON_THROW_ON_ERROR); }

    private function cleanupService(): void
    {
        if (is_file($this->descriptionPath()) && (new RuntimeInstance($this->tempDir, 'dev'))->isOccupied()) {
            $pid = (int) @file_get_contents($this->description()['pidFile']);
            if ($pid > 0) {
                Process::kill($pid, SIGTERM);
            }
        }
        if (is_resource($this->server)) {
            for ($i = 0; $i < 150 && proc_get_status($this->server)['running']; $i++) { usleep(20000); }
            if (proc_get_status($this->server)['running']) { proc_terminate($this->server, SIGKILL); }
            proc_close($this->server);
        }
    }

    private function makeReadOnly(string $path): void
    {
        if (is_dir($path)) {
            foreach (new DirectoryIterator($path) as $entry) {
                if (!$entry->isDot()) { $this->makeReadOnly($entry->getPathname()); }
            }
            chmod($path, 0555);
        } else {
            chmod($path, 0444);
        }
    }

    private function remove(string $path): void
    {
        if (is_link($path) || !is_dir($path)) { unlink($path); return; }
        chmod($path, 0700);
        foreach (new DirectoryIterator($path) as $entry) { if (!$entry->isDot()) { $this->remove($entry->getPathname()); } }
        rmdir($path);
    }
}

$framework = dirname(__DIR__, 2);
try {
    $count = (new RuntimeIntegration($framework))->run();
    $count += (new RuntimeIntegration($framework, daemon: true))->run();
    $count += (new RuntimeIntegration($framework, raw: true))->run();
    $count += (new RuntimeIntegration($framework, raw: true, mode: SWOOLE_BASE))->run();
    $count += (new RuntimeIntegration($framework, readOnly: true))->run();
    echo "共 {$count} 项真实进程验收通过\n";
} catch (Throwable $error) {
    fwrite(STDERR, $error . "\n");
    exit(1);
}
