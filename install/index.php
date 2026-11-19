<?php
use Bitrix\Main\Application;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ModuleManager;

Loc::loadMessages(__FILE__);

class sok_contentstudio extends CModule
{
	public $MODULE_ID = 'sok.contentstudio';
	public $MODULE_NAME;
	public $MODULE_DESCRIPTION;
	public $MODULE_VERSION;
	public $MODULE_VERSION_DATE;
	public $MODULE_GROUP_RIGHTS = 'Y';
	public $PARTNER_NAME;
	public $PARTNER_URI;
	protected $INSTALLDIR;

	public function __construct()
	{
		$arModuleVersion = [];
		include __DIR__ . '/version.php';

		$this->MODULE_VERSION = $arModuleVersion['VERSION'];
		$this->MODULE_VERSION_DATE = $arModuleVersion['VERSION_DATE'];
		$this->MODULE_NAME = Loc::getMessage('SOK_CS_INSTALL_NAME');
		$this->MODULE_DESCRIPTION = Loc::getMessage('SOK_CS_INSTALL_DESCRIPTION');
		$this->PARTNER_NAME = Loc::getMessage('SOK_CS_PARTNER_NAME');
		$this->PARTNER_URI = Loc::getMessage('SOK_CS_PARTNER_URI');
		$this->INSTALLDIR = __DIR__;
	}

	public function DoInstall()
	{
		global $APPLICATION;

		$this->InstallFiles();
		$this->InstallDB();
		$this->InstallEvents();
		$APPLICATION->IncludeAdminFile(
			Loc::getMessage('SOK_CS_INSTALL_TITLE'),
			$this->INSTALLDIR . '/step.php'
		);
	}

	public function DoUninstall()
	{
		global $APPLICATION, $step;
		$step = (int)$step;

		if ($step < 2) {
			$APPLICATION->IncludeAdminFile(
				Loc::getMessage('SOK_CS_UNINSTALL_TITLE'),
				$this->INSTALLDIR . '/unstep1.php'
			);
			return;
		}

		$this->UnInstallEvents();
		$this->UnInstallDB(['savedata' => ($_REQUEST['savedata'] ?? 'N') === 'Y']);
		$this->UnInstallFiles();
		$APPLICATION->IncludeAdminFile(
			Loc::getMessage('SOK_CS_UNINSTALL_TITLE'),
			$this->INSTALLDIR . '/unstep2.php'
		);
	}

	public function InstallEvents()
	{
		$this->UnInstallEvents();
		RegisterModuleDependences(
			'main',
			'OnAdminListDisplay',
			$this->MODULE_ID,
			'Sok\\ContentStudio\\Service\\Handlers',
			'onAdminListDisplay'
		);
		RegisterModuleDependences(
			'main',
			'OnAdminContextMenuShow',
			$this->MODULE_ID,
			'Sok\\ContentStudio\\Service\\Handlers',
			'onAdminContextMenuShow'
		);
		return true;
	}

	public function UnInstallEvents()
	{
		UnRegisterModuleDependences(
			'main',
			'OnAdminListDisplay',
			$this->MODULE_ID,
			'Sok\\ContentStudio\\Service\\Handlers',
			'onAdminListDisplay'
		);
		UnRegisterModuleDependences(
			'main',
			'OnAdminContextMenuShow',
			$this->MODULE_ID,
			'Sok\\ContentStudio\\Service\\Handlers',
			'onAdminContextMenuShow'
		);
		// cleanup accidental alternate registrations
		UnRegisterModuleDependences(
			'main',
			'OnAdminListDisplay',
			$this->MODULE_ID,
			'Sok\\ContentStudio\\Handlers',
			'OnAdminListDisplay'
		);
		UnRegisterModuleDependences(
			'main',
			'OnAdminContextMenuShow',
			$this->MODULE_ID,
			'Sok\\ContentStudio\\Handlers',
			'OnAdminContextMenuShow'
		);
		return true;
	}

	public function InstallDB()
	{
		ModuleManager::registerModule($this->MODULE_ID);
		\COption::SetOptionString($this->MODULE_ID, 'GROUP_DEFAULT_RIGHT', 'W');
		\COption::SetOptionString($this->MODULE_ID, 'IBLOCK_IDS', '1');
		\COption::SetOptionString(
			$this->MODULE_ID,
			'STUB_PREVIEW_TEMPLATE',
			'{NAME}. Поставка со склада.'
		);
		\COption::SetOptionString(
			$this->MODULE_ID,
			'ALLOWED_PROPERTIES',
			'ARTNUMBER,SIZE,STANDARD,WALL_THICKNESS'
		);

		if (!Loader::includeModule($this->MODULE_ID)) {
			return false;
		}

		$connection = Application::getConnection();
		if (!$connection->isTableExists(\Sok\ContentStudio\Entity\JobTable::getTableName())) {
			\Sok\ContentStudio\Entity\JobTable::getEntity()->createDbTable();
		}
		if (!$connection->isTableExists(\Sok\ContentStudio\Entity\JobItemTable::getTableName())) {
			\Sok\ContentStudio\Entity\JobItemTable::getEntity()->createDbTable();
		}

		return true;
	}

	public function UnInstallDB(array $arParams = [])
	{
		if (!($arParams['savedata'] ?? false)) {
			$connection = Application::getConnection();
			foreach (['sok_cs_job_item', 'sok_cs_job'] as $table) {
				if ($connection->isTableExists($table)) {
					$connection->dropTable($table);
				}
			}
			\COption::RemoveOption($this->MODULE_ID);
		}

		ModuleManager::unRegisterModule($this->MODULE_ID);
		return true;
	}

	public function InstallFiles()
	{
		CopyDirFiles(
			$this->INSTALLDIR . '/admin/',
			$_SERVER['DOCUMENT_ROOT'] . '/bitrix/admin',
			true,
			true
		);
		CopyDirFiles(
			$this->INSTALLDIR . '/js/',
			$_SERVER['DOCUMENT_ROOT'] . '/bitrix/js',
			true,
			true
		);
		return true;
	}

	public function UnInstallFiles()
	{
		DeleteDirFiles(
			$this->INSTALLDIR . '/admin/',
			$_SERVER['DOCUMENT_ROOT'] . '/bitrix/admin'
		);
		DeleteDirFilesEx('/bitrix/js/sok.contentstudio');
		return true;
	}
}
