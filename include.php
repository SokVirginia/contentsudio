<?php
use Bitrix\Main\EventManager;
use Bitrix\Main\Loader;

$arClasses = [
	'Sok\\ContentStudio\\Entity\\JobTable' => 'lib/Entity/JobTable.php',
	'Sok\\ContentStudio\\Entity\\JobItemTable' => 'lib/Entity/JobItemTable.php',
	'Sok\\ContentStudio\\Processor\\ProcessorInterface' => 'lib/Processor/ProcessorInterface.php',
	'Sok\\ContentStudio\\Processor\\ScriptStubProcessor' => 'lib/Processor/ScriptStubProcessor.php',
	'Sok\\ContentStudio\\Processor\\OpenAiProcessor' => 'lib/Processor/OpenAiProcessor.php',
	'Sok\\ContentStudio\\Service\\Config' => 'lib/Service/Config.php',
	'Sok\\ContentStudio\\Service\\AiHttpClient' => 'lib/Service/AiHttpClient.php',
	'Sok\\ContentStudio\\Service\\PromptRenderer' => 'lib/Service/PromptRenderer.php',
	'Sok\\ContentStudio\\Service\\PromptGuard' => 'lib/Service/PromptGuard.php',
	'Sok\\ContentStudio\\Service\\BillingService' => 'lib/Service/BillingService.php',
	'Sok\\ContentStudio\\Service\\SnapshotService' => 'lib/Service/SnapshotService.php',
	'Sok\\ContentStudio\\Service\\JobService' => 'lib/Service/JobService.php',
	'Sok\\ContentStudio\\Service\\ApplyService' => 'lib/Service/ApplyService.php',
	'Sok\\ContentStudio\\Service\\CatalogApi' => 'lib/Service/CatalogApi.php',
	'Sok\\ContentStudio\\Service\\FieldCatalog' => 'lib/Service/FieldCatalog.php',
	'Sok\\ContentStudio\\Service\\PromptTemplates' => 'lib/Service/PromptTemplates.php',
	'Sok\\ContentStudio\\Service\\Handlers' => 'lib/Service/Handlers.php',
];

Loader::registerAutoLoadClasses('sok.contentstudio', $arClasses);

$eventManager = EventManager::getInstance();
$eventManager->addEventHandler(
	'main',
	'OnAdminListDisplay',
	['Sok\\ContentStudio\\Service\\Handlers', 'onAdminListDisplay']
);
$eventManager->addEventHandler(
	'main',
	'OnAdminContextMenuShow',
	['Sok\\ContentStudio\\Service\\Handlers', 'onAdminContextMenuShow']
);
