<?php

$_SERVER['DOCUMENT_ROOT'] = realpath(__DIR__ . '/../../../..');
$DOCUMENT_ROOT = $_SERVER['DOCUMENT_ROOT'];
$host = basename((string)$_SERVER['DOCUMENT_ROOT']);
$_SERVER['HTTP_HOST'] = $host;
$_SERVER['SERVER_NAME'] = $host;
$_SERVER['SERVER_PORT'] = '443';
$_SERVER['HTTPS'] = 'on';

define('NO_KEEP_STATISTIC', true);
define('NOT_CHECK_PERMISSIONS', true);
define('BX_CRONTAB', true);
define('BX_WITH_ON_AFTER_EPILOG', true);
define('BX_NO_ACCELERATOR_RESET', true);
define('NO_AGENT_CHECK', true);
define('DisableEventsCheck', true);

require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';

@set_time_limit(0);
@ignore_user_abort(true);

use Bitrix\Main\Loader;
use Sok\ContentStudio\Service\JobService;

if (!Loader::includeModule('sok.contentstudio')) {
	fwrite(STDERR, "Модуль sok.contentstudio не установлен\n");
	exit(1);
}

JobService::workerLoop();

CMain::FinalActions();
