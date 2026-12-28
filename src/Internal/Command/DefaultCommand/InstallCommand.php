<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Internal\Command\DefaultCommand;

use EasySwoole\Command\Console\Console;
use EasySwoole\Command\Contracts\CommandInterface;
use EasySwoole\Command\Definition\CommandDefinition;
use EasySwoole\Command\Definition\Option;
use EasySwoole\Command\Input\Input;
use EasySwoole\Command\Result\CommandResult;
use RuntimeException;
use stdClass;

/** 独立安装命令，项目资源生成后按既有规则保留或覆盖。 */
class InstallCommand implements CommandInterface
{
    public static function createDefinition(): CommandDefinition
    {
        return CommandDefinition::create('install')
            ->description('EasySwoole framework installation')
            ->metadata('runtime', false)
            ->option(Option::flag('with-examples', 'generate missing HTTP example files without prompting'));
    }

    public function definition(): CommandDefinition
    {
        return self::createDefinition();
    }

    public function execute(Input $input, Console $console): CommandResult
    {
        $manifestPath = RUNNING_ROOT . '/composer.json';
        if (!is_file($manifestPath)) {
            throw new RuntimeException("composer.json not found: {$manifestPath}");
        }
        $manifest = file_get_contents($manifestPath);
        if ($manifest === false) {
            return CommandResult::failure('cannot read composer.json');
        }
        // 使用对象模式，避免补写映射时将空对象或连续数字键的对象转成数组。
        $composer = json_decode($manifest, flags: JSON_THROW_ON_ERROR);
        if (!is_object($composer)) {
            return CommandResult::failure('composer.json must contain a JSON object');
        }
        $updatedManifest = null;
        if (!isset($composer->autoload->{'psr-4'}->{'App\\'})) {
            $composer->autoload ??= new stdClass();
            $composer->autoload->{'psr-4'} ??= new stdClass();
            $composer->autoload->{'psr-4'}->{'App\\'} = 'App/';
            $updatedManifest = json_encode($composer, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
        }

        $examples = [
            'App/HttpController/Index.php' => 'Http/Index._php',
            'App/HttpController/Router.php' => 'Http/Router._php',
        ];
        $resources = [
            'easyswoole.php' => 'easyswoole',
            'dev.php' => 'Config._php',
            'produce.php' => 'Config._php',
            'bootstrap.php' => 'bootstrap._php',
            'EasySwooleEvent.php' => 'EasySwooleEvent._php',
        ] + $examples;

        $interactive = $console->interactive();
        $withExamples = $input->provided('with-examples') ? $input->option('with-examples') : null;
        $summary = [];
        $skippedExamples = false;
        foreach ($resources as $file => $template) {
            $destination = RUNNING_ROOT . '/' . $file;
            $exists = file_exists($destination);
            $example = isset($examples[$file]);

            // 项目文件生成后归用户维护，已有入口也按相同覆盖规则保留。
            if ($example && !($withExamples ?? ($exists || ($interactive && $console->confirm("Generate {$file}?"))))) {
                $summary[] = ($exists ? 'Kept: ' : 'Skipped: ') . $file;
                $skippedExamples = $skippedExamples || !$exists;
                continue;
            }
            if ($exists
                && (!$interactive || !$console->confirm("{$file} already exists; replace it?"))) {
                $summary[] = "Kept: {$file}";
                continue;
            }

            $directory = dirname($destination);
            if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
                throw new RuntimeException("cannot create directory {$directory}");
            }
            if (!copy(dirname(__DIR__, 3) . '/Resource/' . $template, $destination)) {
                throw new RuntimeException("cannot write {$file}");
            }
            $summary[] = ($exists ? 'Updated: ' : 'Created: ') . $file;
        }

        if ($updatedManifest !== null) {
            if (file_put_contents($manifestPath, $updatedManifest) === false) {
                return CommandResult::failure(implode(PHP_EOL, [...$summary, 'cannot update composer.json']));
            }
            $summary[] = 'Updated: composer.json';
        }
        if ($skippedExamples && $withExamples === null) {
            $summary[] = 'To generate missing examples, run php vendor/bin/easyswoole.php install --with-examples';
        }

        $exitCode = $this->dumpAutoload();
        if ($exitCode === null) {
            $summary[] = 'Run composer dump-autoload manually to finish installation.';
        } elseif ($exitCode !== 0) {
            return CommandResult::failure(implode(PHP_EOL, [
                'Installation incomplete: composer dump-autoload failed',
                ...$summary,
                'Run composer dump-autoload again after fixing the Composer error.',
            ]));
        } else {
            $summary[] = 'install EasySwoole Success';
            $summary[] = 'Start server: php easyswoole.php server start';
            if (is_dir(RUNNING_ROOT . '/App/HttpController')) {
                $summary[] = 'Check HTTP declarations: php easyswoole.php http check';
                $summary[] = 'Generate documentation: php easyswoole.php http build-doc';
            }
        }

        return CommandResult::success(implode(PHP_EOL, $summary));
    }

    protected function dumpAutoload(): ?int
    {
        if (!function_exists('exec')) {
            return null;
        }
        exec('composer --working-dir=' . escapeshellarg(RUNNING_ROOT) . ' dump-autoload', $output, $exitCode);
        return $exitCode;
    }
}
