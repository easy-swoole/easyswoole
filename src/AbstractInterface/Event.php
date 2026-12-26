<?php


namespace EasySwoole\EasySwoole\AbstractInterface;


use EasySwoole\EasySwoole\Runtime\EventRegister;

interface Event
{
    public static function initialize();

    public static function mainServerCreate(EventRegister $register);

}