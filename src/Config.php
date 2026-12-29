<?php
/**
 * Created by PhpStorm.
 * User: yf
 * Date: 2018/5/28
 * Time: 下午5:46
 */

namespace EasySwoole\EasySwoole;


use EasySwoole\Component\Singleton;
use EasySwoole\Config\AbstractConfig;
use EasySwoole\Config\SplArrayConfig;
use EasySwoole\EasySwoole\Internal\Environment;
use FilesystemIterator;
use InvalidArgumentException;
use RuntimeException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class Config
{
    private $conf;

    use Singleton;

    public function __construct(AbstractConfig|null $config = null)
    {
        if($config == null){
            $config = new SplArrayConfig();
        }
        $this->conf = $config;
    }

    public function storageHandler(AbstractConfig|null $config = null):AbstractConfig
    {
        if($config){
            $this->conf = $config;
        }
        return $this->conf;
    }


    /**
     * 获取配置项
     * @param string $keyPath 配置项名称 支持点语法
     * @return array|mixed|null
     */
    public function getConf($keyPath = '')
    {
        if ($keyPath == '') {
            return $this->toArray();
        }
        return $this->conf->getConf($keyPath);
    }


    public function setConf($keyPath, $data): bool
    {
        return $this->conf->setConf($keyPath, $data);
    }


    public function toArray(): array
    {
        return $this->conf->getConf();
    }


    public function load(array $conf): bool
    {
        return $this->conf->load($conf);
    }

    /**
     * Recursively overwrite matching keys, preserving unspecified keys.
     * Numeric array keys are merged by index as well.
     */
    public function merge(array $conf):bool
    {
        return $this->conf->load(array_replace_recursive($this->toArray(), $conf));
    }

    /**
     * 载入一个文件的配置项
     * @param string $filePath 配置文件路径
     */
    public function loadFile(string $filePath, bool $merge = true):bool
    {
        if (file_exists($filePath)) {
            $confData = require $filePath;
            if(is_array($confData)){
                if($merge){
                    $this->merge($confData);
                }else{
                    $this->conf->load($confData);
                }
                return true;
            }
        }
        return false;
    }

    /**
     * 递归载入目录中扩展名为 .php 的配置文件
     * @param string $dirPath 配置文件夹
     * @param bool $merge 是否将内容合并入主配置
     */
    public function loadDir (string $dirPath, bool $merge = true):bool
    {
        if(is_dir($dirPath)){
            $files = [];
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dirPath, FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if ($file->isFile() && $file->getExtension() === 'php') {
                    $files[] = $file->getPathname();
                }
            }
            sort($files, SORT_STRING);
            foreach ($files as $filePath){
                 $this->loadFile($filePath,$merge);
            }
            return true;
        }
        return false;
    }

    public function loadEnv(string $file,bool $merge = true):bool
    {
        if(file_exists($file)){
            $data = parse_ini_file($file,true);
            if(is_array($data)){
                if($merge){
                    $this->merge($data);
                }else{
                    $this->conf->load($data);
                }
                return true;
            }
        }
        return false;
    }

    /** 只读取模式配置；不加载事件、不准备目录，也不改变 Core 的运行模式。 */
    public function loadMode(string $mode): bool
    {
        if (!Environment::isValidMode($mode)) {
            throw new InvalidArgumentException('invalid run mode');
        }
        $file = RUNNING_ROOT . "/{$mode}.php";
        if (!file_exists($file)) {
            $file = EASYSWOOLE_ROOT . "/{$mode}.php";
            if (!file_exists($file)) {
                throw new RuntimeException("can not load config file {$mode}.php");
            }
        }
        if (!$this->loadFile($file)) {
            throw new RuntimeException("Invalid configuration file: {$file}");
        }
        return true;
    }

    /** 启动与管理入口共用目录约定，读取本身不创建目录。 */
    public function tempDir(): string
    {
        $directory = $this->getConf('TEMP_DIR') ?: RUNNING_ROOT . '/Temp';
        return rtrim($directory, '/') ?: '/';
    }

    /** 初始化期间可读取当前日志路径，目录由 Core 在事件返回后创建。 */
    public function logDir(): string
    {
        $directory = $this->getConf('LOG.dir') ?: RUNNING_ROOT . '/Log';
        return rtrim($directory, '/') ?: '/';
    }

    public function clear():bool
    {
        return $this->conf->clear();
    }
}
