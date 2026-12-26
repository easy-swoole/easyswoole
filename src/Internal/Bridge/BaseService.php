<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Internal\Bridge;

use EasySwoole\EasySwoole\Internal\Command\Utility;
use EasySwoole\EasySwoole\Config;
use EasySwoole\EasySwoole\Core;
use EasySwoole\EasySwoole\Ability\Crontab;
use EasySwoole\EasySwoole\Ability\ProcessRegistry;
use EasySwoole\EasySwoole\Ability\TaskManager;
use EasySwoole\Crontab\Protocol\Response;
use Swoole\Process;
use Swoole\Server;

/** 运行侧显式操作。CLI 的选择、确认和渲染不进入这里。 */
class BaseService
{
    private ?array $restartingTask = null;

    public function __construct(
        private readonly ProcessRegistry $registry,
        private readonly Server $server,
        private readonly TaskManager $task,
        private readonly Crontab $crontab,
    ) {}

    public function dispatch(string $action, array $arguments = []): Reply
    {
        return match ($action) {
            'serverStatus' => Reply::success([
                'env' => Utility::generateEnv(Config::getInstance(), Core::getInstance()->runMode()),
                'runtime' => $this->server->stats(),
            ]),
            'processInfo' => Reply::success($this->registry->getProcessInfoList()),
            'processTerminate' => $this->terminate($arguments['targets'] ?? [], $arguments['signal'] ?? SIGTERM),
            'taskStatus' => Reply::success($this->taskStatus()),
            'taskReload' => $this->reloadTask($arguments),
            'crontabInfo' => Reply::success($this->crontabInfo()),
            'crontabReload' => $this->reloadCrontab($arguments['signal'] ?? SIGTERM),
            'stopCrontabRule', 'resumeCrontabRule', 'runCrontabJobNow',
            'setCrontabRule', 'stopAllCrontabRule', 'resumeAllCrontabRule' => $this->crontabAction($action, $arguments),
            default => Reply::failure('unknown Bridge action: ' . $action),
        };
    }

    protected function signal(int $pid, int $signal): bool { return Process::kill($pid, $signal); }

    public function terminate(array $targets, int $signal): Reply
    {
        if (!in_array($signal, [SIGTERM, SIGKILL], true)) { return Reply::failure('unsupported process signal'); }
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
            if ($current['processId'] === 'easyswoole.manager') {
                $results[] = $current + ['code' => 'error', 'message' => 'use server stop/reload to manage the manager process'];
                $failed = true;
                continue;
            }
            $deferred = false;
            if (in_array($current['processId'], ['easyswoole.master', 'easyswoole.bridge'], true)) {
                $deferred = true;
                $sent = true;
            } else {
                $sent = $this->signal($current['pid'], $signal);
            }
            $results[] = $current + ['code' => $sent ? 'ok' : 'error', 'deferred' => $deferred, 'signal' => $signal,
                'message' => $deferred ? 'termination accepted' : ($sent ? 'signal sent' : 'signal failed')];
            $failed = $failed || !$sent;
        }
        return new Reply($failed ? 'error' : 'ok', $failed ? 'some processes could not be signalled' : 'signals sent', $results);
    }

    /** 应答完整写入后才终止 Bridge 自身或 master，避免依赖任意定时延迟。 */
    public function afterReply(Reply $reply): void
    {
        foreach (is_array($reply->data) ? $reply->data : [] as $row) {
            if (!is_array($row) || empty($row['deferred'])) { continue; }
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

    private function reloadTask(array $arguments): Reply
    {
        $signal = $arguments['signal'] ?? SIGTERM;
        $workers = $this->task->status();
        $rolling = $arguments['rolling'] ?? false;
        if ($this->restartingTask !== null) {
            $old = $this->restartingTask;
            $replacement = $workers[$old['index']] ?? null;
            if (!$replacement || $replacement['pid'] === $old['pid'] || !$replacement['accepting']
                || Process::kill($old['pid'], 0)) {
                return Reply::failure('another Task worker restart is still in progress');
            }
            $this->restartingTask = null;
        }
        $indexes = $rolling ? [$arguments['index'] ?? -1] : array_keys($workers);
        $targets = [];
        foreach ($indexes as $index) {
            $worker = $workers[$index] ?? null;
            $id = $this->task->getConfig()->getServerName() . '.TaskWorker.' . $index;
            $process = $this->registry->getProcessInfo($id);
            if ($worker === null || $process === null || $process['pid'] !== $worker['pid']) {
                return Reply::failure('Task worker is unavailable');
            }
            if ($rolling) {
                if (!$worker['accepting'] || $worker['pid'] !== ($arguments['pid'] ?? null)
                    || $process['generation'] !== ($arguments['generation'] ?? null)) {
                    return Reply::failure('Task worker has changed or is not accepting');
                }
                if ($this->task->getConfig()->getWorkerNum() > 1 && !array_filter($workers,
                    static fn (array $row) => $row['pid'] !== $worker['pid'] && $row['accepting'])) {
                    return Reply::failure('no other Task worker is accepting');
                }
                // 检查和预留都不让出协程，互斥覆盖旧实例退出与新实例接单整个步骤。
                $this->restartingTask = ['index' => $index, 'pid' => $worker['pid']];
            }
            $targets[] = $process;
        }
        $result = $this->terminate($targets, $signal);
        if (!$result->isSuccess() && $rolling) { $this->restartingTask = null; }
        return $result;
    }

    private function reloadCrontab(int $signal): Reply
    {
        $group = $this->crontab->getConfig()->getServerName() . '.Crontab';
        $targets = array_values(array_filter($this->registry->getProcessInfoList(),
            static fn (array $row) => $row['processGroup'] === $group));
        return $targets ? $this->terminate($targets, $signal) : Reply::failure('No crontab processes found in group ' . $group, []);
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

    private function crontabAction(string $action, array $arguments): Reply
    {
        if ($action === 'stopAllCrontabRule') { $this->crontab->stopAll(); return Reply::success(message: 'all crontab jobs stopped'); }
        if ($action === 'resumeAllCrontabRule') { $this->crontab->resumeAll(); return Reply::success(message: 'all crontab jobs resumed'); }
        if (isset($arguments['taskNames'])) {
            $results = []; $failed = false;
            foreach ($arguments['taskNames'] as $name) {
                try {
                    $single = $arguments;
                    unset($single['taskNames']);
                    $single['taskName'] = $name;
                    $reply = $this->crontabAction($action, $single);
                } catch (\Throwable $error) { $reply = Reply::failure($error->getMessage()); }
                $results[$name] = ['code' => $reply->code, 'message' => $reply->message];
                $failed = $failed || !$reply->isSuccess();
            }
            return new Reply($failed ? 'error' : 'ok', 'crontab operations completed', $results);
        }
        $name = $arguments['taskName'] ?? '';
        if (!is_string($name) || $name === '') { return Reply::failure('taskName is required'); }
        $expected = $arguments['expected'][$name] ?? null;
        if ($expected !== null) {
            $current = $this->crontab->schedulerTable()->get($name);
            if ($current === false || $current['taskRule'] !== $expected['taskRule'] || $current['isStop'] !== $expected['isStop']) {
                return Reply::failure('selected task has changed');
            }
        }
        if ($action === 'runCrontabJobNow') {
            $response = $this->crontab->rightNow($name);
            if (!$response instanceof Response || $response->getStatus() === Response::STATUS_PACKAGE_READ_TIMEOUT) {
                return new Reply('unknown', 'crontab reply timed out; execution result is unknown');
            }
            return $response->getStatus() === Response::STATUS_OK
                ? Reply::success(message: "crontab job [{$name}] completed")
                : Reply::failure($response->getMsg() ?? Response::getReasonPhrase($response->getStatus()));
        }
        $done = match ($action) {
            'stopCrontabRule' => $this->crontab->stop($name),
            'resumeCrontabRule' => $this->crontab->resume($name),
            'setCrontabRule' => $this->crontab->resetJobRule($name, $arguments['taskRule'] ?? ''),
        };
        return $done ? Reply::success(message: "crontab job [{$name}] updated") : Reply::failure("crontab job [{$name}] is not found");
    }
}
