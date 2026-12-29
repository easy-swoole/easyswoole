<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Internal\Bridge;

use EasySwoole\Crontab\Protocol\Response;
use EasySwoole\EasySwoole\Ability\Bridge;
use EasySwoole\EasySwoole\Ability\Crontab;
use EasySwoole\EasySwoole\Ability\ProcessRegistry;
use EasySwoole\EasySwoole\Ability\TaskManager;
use EasySwoole\EasySwoole\Config;
use EasySwoole\EasySwoole\Core;
use EasySwoole\EasySwoole\Internal\Environment;
use EasySwoole\EasySwoole\Runtime\BridgeReply;
use RuntimeException;
use Swoole\Process;
use Swoole\Server;
use Throwable;

/** 运行侧显式操作。CLI 的选择、确认和渲染不进入这里。 */
class BaseService
{
    public function __construct(
        private readonly ProcessRegistry $registry,
        private readonly Server $server,
        private readonly TaskManager $task,
        private readonly Crontab $crontab,
    ) {}

    public function register(Bridge $bridge): void
    {
        $actions = [
            'serverStatus' => fn (array $arguments): BridgeReply => BridgeReply::success([
                'env' => Environment::snapshot(Config::getInstance(), Core::getInstance()->runMode()),
                'runtime' => $this->server->stats(),
            ]),
            // 强杀只传 PID，master 和 manager 不加入日常登记或心跳监管。
            'serverProcessPids' => fn (array $arguments): BridgeReply => BridgeReply::success([
                'masterPid' => $this->server->getMasterPid(),
                'managerPid' => $this->server->getManagerPid(),
                'pids' => array_column($this->registry->getProcessInfoList(), 'pid'),
            ]),
            'processInfo' => fn (array $arguments): BridgeReply => BridgeReply::success($this->registry->getProcessInfoList()),
            'processTerminate' => fn (array $arguments): BridgeReply => $this->terminate($arguments['targets'] ?? [], $arguments['signal'] ?? SIGTERM),
            'taskStatus' => fn (array $arguments): BridgeReply => BridgeReply::success($this->taskStatus()),
            'taskReload' => fn (array $arguments): BridgeReply => $this->reloadTask($arguments),
            'crontabInfo' => fn (array $arguments): BridgeReply => BridgeReply::success($this->crontabInfo()),
            'crontabReload' => fn (array $arguments): BridgeReply => $this->reloadCrontab($arguments['signal'] ?? SIGTERM),
            'stopAllCrontabRule' => function (array $arguments): BridgeReply {
                $this->crontab->stopAll();
                return BridgeReply::success(message: 'all crontab jobs stopped');
            },
            'resumeAllCrontabRule' => function (array $arguments): BridgeReply {
                $this->crontab->resumeAll();
                return BridgeReply::success(message: 'all crontab jobs resumed');
            },
            'setCrontabRule' => function (array $arguments): BridgeReply {
                $name = $arguments['taskName'] ?? '';
                if (!is_string($name) || $name === '') {
                    return BridgeReply::failure('taskName is required');
                }
                return $this->crontab->resetJobRule($name, $arguments['taskRule'] ?? '')
                    ? BridgeReply::success(message: "crontab job [{$name}] updated")
                    : BridgeReply::failure("crontab job [{$name}] is not found");
            },
        ];
        foreach ($actions as $action => $handler) {
            $bridge->register($action, $handler);
        }
        foreach (['stopCrontabRule', 'resumeCrontabRule', 'runCrontabJobNow'] as $action) {
            $bridge->register($action, fn (array $arguments): BridgeReply => $this->crontabAction($action, $arguments['targets'] ?? []));
        }
    }

    protected function signal(int $pid, int $signal): bool { return Process::kill($pid, $signal); }

    public function terminate(array $targets, int $signal): BridgeReply
    {
        if (!in_array($signal, [SIGTERM, SIGKILL], true)) {
            return BridgeReply::failure('unsupported process signal');
        }
        $results = [];
        $failed = false;
        foreach ($targets as $target) {
            $current = is_array($target) ? $this->registry->getProcessInfo($target['processId'] ?? '') : null;
            if ($current === null || $current['generation'] !== ($target['generation'] ?? null)
                || $current['pid'] !== ($target['pid'] ?? null) || $current['pid'] <= 0) {
                $results[] = ['target' => $target, 'code' => 'error', 'message' => 'process has exited or changed'];
                $failed = true;
                continue;
            }
            $deferred = false;
            if ($current['processId'] === 'easyswoole.bridge') {
                $deferred = true;
                $sent = true;
            } else {
                $sent = $this->signal($current['pid'], $signal);
            }
            $results[] = $current + ['code' => $sent ? 'ok' : 'error', 'deferred' => $deferred, 'signal' => $signal,
                'message' => $deferred ? 'termination accepted' : ($sent ? 'signal sent' : 'signal failed')];
            $failed = $failed || !$sent;
        }
        return new BridgeReply($failed ? 'error' : 'ok', $failed ? 'some processes could not be signalled' : 'signals sent', $results);
    }

    /** 应答完整写入后才终止 Bridge 自身，避免依赖任意定时延迟。 */
    public function afterReply(BridgeReply $reply): void
    {
        foreach (is_array($reply->data) ? $reply->data : [] as $row) {
            if (!is_array($row) || empty($row['deferred'])) {
                continue;
            }
            $current = $this->registry->getProcessInfo($row['processId']);
            if ($current !== null && $current['generation'] === $row['generation'] && $current['pid'] === $row['pid']) {
                $this->signal($row['pid'], $row['signal']);
            }
        }
    }

    private function taskStatus(): array
    {
        $rows = $this->task->status();
        foreach ($rows as $index => &$row) {
            $id = $this->task->getConfig()->getServerName() . '.TaskWorker.' . $index;
            $process = $this->registry->getProcessInfo($id);
            $row['processId'] = $id;
            $row['generation'] = $process['generation'] ?? 0;
        }
        return $rows;
    }

    private function reloadTask(array $arguments): BridgeReply
    {
        $group = $this->task->getConfig()->getServerName() . '.TaskWorker';
        if ($arguments['rolling'] ?? false) {
            // 滚动编排由 CLI 负责，运行侧只选择目标并核对请求中的进程身份。
            $id = $group . '.' . ($arguments['index'] ?? -1);
            $current = $this->registry->getProcessInfo($id);
            $targets = [];
            if ($current !== null && $current['processGroup'] === $group) {
                $targets = [[
                    'processId' => $id,
                    'pid' => $arguments['pid'] ?? null,
                    'generation' => $arguments['generation'] ?? null,
                ]];
            }
        } else {
            $targets = array_values(array_filter($this->registry->getProcessInfoList(),
                static fn (array $row) => $row['processGroup'] === $group));
        }
        return $targets
            ? $this->terminate($targets, $arguments['signal'] ?? SIGTERM)
            : BridgeReply::failure('No Task processes found for the requested target', []);
    }

    private function reloadCrontab(int $signal): BridgeReply
    {
        $group = $this->crontab->getConfig()->getServerName() . '.Crontab';
        $targets = array_values(array_filter($this->registry->getProcessInfoList(),
            static fn (array $row) => $row['processGroup'] === $group));
        return $targets ? $this->terminate($targets, $signal) : BridgeReply::failure('No crontab processes found in group ' . $group, []);
    }

    private function crontabInfo(): array
    {
        $rows = [];
        foreach ($this->crontab->schedulerTable() as $name => $row) {
            unset($row['needRestJobTimer']);
            $rows[$name] = $row;
        }
        return $rows;
    }

    private function crontabAction(string $action, array $targets): BridgeReply
    {
        if (!$targets) {
            return BridgeReply::failure('targets must not be empty', []);
        }
        $results = [];
        $failed = false;
        foreach ($targets as $target) {
            $name = $target['taskName'] ?? null;
            if (!is_string($name) || $name === '') {
                $results[''] = ['code' => 'error', 'message' => 'taskName is required'];
                $failed = true;
                continue;
            }
            try {
                if (isset($target['expected'])) {
                    $expected = $target['expected'];
                    $current = $this->crontab->schedulerTable()->get($name);
                    if ($current === false || $current['taskRule'] !== $expected['taskRule']
                        || $current['isStop'] !== $expected['isStop']) {
                        throw new RuntimeException('selected task has changed');
                    }
                }

                if ($action === 'runCrontabJobNow') {
                    $response = $this->crontab->rightNow($name);
                    // 超时无法确认任务是否已执行，保留该项的未知状态，不重试。
                    $results[$name] = match ($response?->getStatus()) {
                        null, Response::STATUS_PACKAGE_READ_TIMEOUT => [
                            'code' => 'unknown', 'message' => 'crontab reply timed out; execution result is unknown',
                        ],
                        Response::STATUS_OK => ['code' => 'ok', 'message' => "crontab job [{$name}] completed"],
                        default => [
                            'code' => 'error', 'message' => $response->getMsg() ?? Response::getReasonPhrase($response->getStatus()),
                        ],
                    };
                } else {
                    $done = $action === 'stopCrontabRule' ? $this->crontab->stop($name) : $this->crontab->resume($name);
                    $results[$name] = $done
                        ? ['code' => 'ok', 'message' => "crontab job [{$name}] updated"]
                        : ['code' => 'error', 'message' => "crontab job [{$name}] is not found"];
                }
            } catch (Throwable $error) {
                $results[$name] = ['code' => 'error', 'message' => $error->getMessage()];
            }
            $failed = $failed || $results[$name]['code'] !== 'ok';
        }
        return new BridgeReply($failed ? 'error' : 'ok', 'crontab operations completed', $results);
    }
}
