<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Internal\Bridge;

use EasySwoole\Bridge\CommandInterface;
use EasySwoole\Bridge\Package;
use EasySwoole\Crontab\Exception\Exception as CrontabException;
use EasySwoole\Crontab\Protocol\Response;
use EasySwoole\Crontab\Scheduler as CrontabScheduler;
use EasySwoole\Crontab\Worker as CrontabWorker;
use EasySwoole\EasySwoole\Ability\Crontab;
use EasySwoole\EasySwoole\Ability\ProcessRegistry;
use EasySwoole\EasySwoole\Ability\TaskManager;
use EasySwoole\EasySwoole\Config;
use EasySwoole\EasySwoole\Core;
use EasySwoole\EasySwoole\Internal\Environment;
use EasySwoole\EasySwoole\Runtime\BridgeReply;
use EasySwoole\Task\Worker as TaskWorker;
use Swoole\Server;

/** 只提供运行时快照和组件接口转发。进程控制与多选编排由调用方完成。 */
class BaseService implements CommandInterface
{
    public const NAME = 'BaseService';

    public function __construct(
        private readonly ProcessRegistry $registry,
        private readonly Server $server,
        private readonly TaskManager $task,
        private readonly Crontab $crontab,
        private readonly string $runId,
    ) {}

    public function commandName(): string
    {
        return self::NAME;
    }

    public function exec(Package $request, Package $responsePackage): void
    {
        $args = $request->args;
        $expiresAt = $args['expiresAt'] ?? null;
        if (($args['runId'] ?? null) !== $this->runId) {
            $reply = BridgeReply::failure('service instance changed');
        } elseif (!is_string($args['action'] ?? null) || !is_array($args['arguments'] ?? [])) {
            $reply = BridgeReply::failure('invalid management request');
        } elseif ($expiresAt !== null && ((!is_int($expiresAt) && !is_float($expiresAt))
            || !is_finite($expiresAt) || $expiresAt <= microtime(true))) {
            // 客户端和外部工具都可携带 Unix 截止时间，接收途中已过期的操作不能再执行。
            $reply = BridgeReply::failure('management request expired');
        } else {
            $reply = $this->dispatch($args['action'], $args['arguments'] ?? []);
        }
        $responsePackage->args = [
            'runId' => $this->runId, 'code' => $reply->code, 'message' => $reply->message, 'data' => $reply->data,
        ];
    }

    private function dispatch(string $action, array $arguments): BridgeReply
    {
        return match ($action) {
            'serverStatus' => $this->serverStatus(),
            // 强杀只传 PID，master 和 manager 不加入日常登记或心跳监管。
            'serverProcessPids' => BridgeReply::success([
                'masterPid' => $this->server->getMasterPid(),
                'managerPid' => $this->server->getManagerPid(),
                'pids' => array_column($this->registry->getProcessInfoList(), 'pid'),
            ]),
            'processInfo' => BridgeReply::success($this->processInfo()),
            'taskStatus' => BridgeReply::success($this->task->status()),
            'crontabInfo' => BridgeReply::success($this->crontabInfo()),
            'stopAllCrontabRule', 'resumeAllCrontabRule' => $this->changeAllJobs($action),
            'setCrontabRule', 'stopCrontabRule', 'resumeCrontabRule', 'runCrontabJobNow' =>
                $this->crontabAction($action, $arguments),
            default => BridgeReply::failure('unknown Bridge action: ' . $action),
        };
    }

    private function serverStatus(): BridgeReply
    {
        $env = Environment::snapshot(Config::getInstance(), Core::getInstance()->runMode());
        // 仅在传输副本中编码二进制分隔符，避免改变 Swoole 配置和命令展示。
        if (isset($env['package_eof'])) {
            $env['package_eof'] = ['base64' => base64_encode($env['package_eof'])];
        }
        return BridgeReply::success(['env' => $env, 'runtime' => $this->server->stats()]);
    }

    private function processInfo(): array
    {
        $rows = $this->registry->getProcessInfoList();
        foreach ($rows as &$row) {
            // 进程组名可由用户指定，组件归属取自父进程登记的定义。
            $process = $this->registry->getProcess($row['processId']);
            $row['component'] = match (true) {
                $process instanceof TaskWorker => 'task',
                $process instanceof CrontabScheduler, $process instanceof CrontabWorker => 'crontab',
                default => null,
            };
        }
        return $rows;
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

    private function changeAllJobs(string $action): BridgeReply
    {
        $stop = $action === 'stopAllCrontabRule';
        $done = $stop ? $this->crontab->stopAll() : $this->crontab->resumeAll();
        return $done
            ? BridgeReply::success(message: $stop ? 'all crontab jobs stopped' : 'all crontab jobs resumed')
            : BridgeReply::failure('cannot update all crontab jobs');
    }

    private function crontabAction(string $action, array $arguments): BridgeReply
    {
        $name = $arguments['taskName'] ?? null;
        if (!is_string($name) || $name === '') {
            return BridgeReply::failure('taskName is required');
        }
        if ($action === 'setCrontabRule' && !is_string($arguments['taskRule'] ?? null)) {
            return BridgeReply::failure('taskRule is required');
        }

        try {
            if ($action === 'runCrontabJobNow') {
                $response = $this->crontab->rightNow($name);
                return match ($response?->getStatus()) {
                    null, Response::STATUS_PACKAGE_READ_TIMEOUT =>
                        new BridgeReply('unknown', 'crontab reply timed out; execution result is unknown'),
                    Response::STATUS_OK => BridgeReply::success(message: "crontab job [{$name}] completed"),
                    default => BridgeReply::failure($response->getMsg() ?? Response::getReasonPhrase($response->getStatus())),
                };
            }
            $done = match ($action) {
                'stopCrontabRule' => $this->crontab->stop($name),
                'resumeCrontabRule' => $this->crontab->resume($name),
                'setCrontabRule' => $this->crontab->resetJobRule($name, $arguments['taskRule']),
            };
        } catch (CrontabException $error) {
            return BridgeReply::failure($error->getMessage());
        }
        return $done
            ? BridgeReply::success(message: "crontab job [{$name}] updated")
            : BridgeReply::failure("crontab job [{$name}] is not found");
    }
}
