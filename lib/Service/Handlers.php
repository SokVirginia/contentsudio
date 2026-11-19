<?php
namespace Sok\ContentStudio\Service;

use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Page\Asset;

class Handlers
{
	public static function onAdminListDisplay(&$list): void
	{
		global $APPLICATION, $USER;

		if (!is_object($list) || !is_object($USER) || !$USER->IsAuthorized()) {
			return;
		}
		if ($APPLICATION->GetGroupRight(Config::MODULE_ID) < 'R') {
			return;
		}
		if (!Loader::includeModule(Config::MODULE_ID)) {
			return;
		}

		$iblockId = self::resolveIblockIdFromRequest();
		if ($iblockId <= 0 || !Config::isIblockAllowed($iblockId)) {
			return;
		}

		if (!self::isProductAdminList($list)) {
			return;
		}

		Loc::loadMessages(__DIR__ . '/../../lang/ru/lib/handlers.php');
		$title = Loc::getMessage('SOK_CS_ADMIN_ACTION') ?: 'Контент-студия';

		Asset::getInstance()->addJs('/bitrix/js/sok.contentstudio/admin_bridge.js');

		$tableId = (string)($list->table_id ?? '');
		$jsOpen = 'BX.SokContentStudio && BX.SokContentStudio.openFromAdminList('
			. (int)$iblockId . ', '
			. \CUtil::PhpToJSObject($tableId)
			. ');';

		// Group action (dropdown + Apply)
		if (!is_array($list->arActions)) {
			$list->arActions = [];
		}
		$list->arActions['sok_contentstudio'] = [
			'name' => $title,
			'value' => 'sok_contentstudio',
			'action' => $jsOpen,
		];

		// Also a visible footer button
		$list->arActions['sok_contentstudio_btn'] = [
			'type' => 'button',
			'name' => $title,
			'action' => $jsOpen,
			'title' => $title,
			'value' => 'sok_contentstudio',
		];

		// Row actions
		if (!empty($list->aRows) && is_array($list->aRows)) {
			foreach ($list->aRows as $row) {
				$id = self::extractElementId($row);
				if ($id <= 0) {
					continue;
				}
				$url = '/bitrix/admin/sok.contentstudio_studio.php?lang=' . LANGUAGE_ID
					. '&iblock_id=' . $iblockId
					. '&ids=' . $id;
				if (!is_array($row->aActions)) {
					$row->aActions = [];
				}
				$row->aActions[] = [
					'ICON' => '',
					'TEXT' => $title,
					'TITLE' => $title,
					'ACTION' => "jsUtils.Redirect([], '" . \CUtil::JSEscape($url) . "');",
					'DEFAULT' => false,
				];
			}
		}
	}

	public static function onAdminContextMenuShow(&$items): void
	{
		global $APPLICATION, $USER;

		if (!is_array($items) || !is_object($USER) || !$USER->IsAuthorized()) {
			return;
		}
		if ($APPLICATION->GetGroupRight(Config::MODULE_ID) < 'R') {
			return;
		}
		if (!Loader::includeModule(Config::MODULE_ID)) {
			return;
		}

		$page = (string)($APPLICATION->GetCurPage() ?? '');
		$allowPages = [
			'/bitrix/admin/iblock_element_admin.php',
			'/bitrix/admin/iblock_list_admin.php',
			'/bitrix/admin/cat_product_list.php',
			'/bitrix/admin/cat_product_admin.php',
		];
		$ok = false;
		foreach ($allowPages as $p) {
			if (strpos($page, $p) !== false) {
				$ok = true;
				break;
			}
		}
		if (!$ok) {
			return;
		}

		$iblockId = self::resolveIblockIdFromRequest();
		if ($iblockId <= 0 || !Config::isIblockAllowed($iblockId)) {
			return;
		}

		Loc::loadMessages(__DIR__ . '/../../lang/ru/lib/handlers.php');
		$title = Loc::getMessage('SOK_CS_ADMIN_ACTION') ?: 'Контент-студия';
		$url = '/bitrix/admin/sok.contentstudio_studio.php?lang=' . LANGUAGE_ID . '&iblock_id=' . $iblockId;

		$items[] = [
			'TEXT' => $title,
			'TITLE' => Loc::getMessage('SOK_CS_ADMIN_ACTION_TITLE') ?: 'Открыть Контент-студию для этого инфоблока',
			'LINK' => $url,
			'ICON' => 'btn_green',
		];
	}

	protected static function isProductAdminList($list): bool
	{
		$tableId = (string)($list->table_id ?? '');
		if ($tableId !== '' && preg_match(
			'/^(tbl_iblock_element_|tbl_product_admin_|tbl_product_list|tbl_catalog_product|tbl_iblock_list_)/',
			$tableId
		)) {
			return true;
		}

		// fallback by current admin script
		$script = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
		return in_array($script, [
			'iblock_element_admin.php',
			'iblock_list_admin.php',
			'cat_product_list.php',
			'cat_product_admin.php',
		], true);
	}

	protected static function resolveIblockIdFromRequest(): int
	{
		$request = \Bitrix\Main\Context::getCurrent()->getRequest();
		foreach (['IBLOCK_ID', 'iblock_id', 'type'] as $key) {
			// type is not iblock
		}
		$id = (int)$request->get('IBLOCK_ID');
		if ($id <= 0) {
			$id = (int)$request->get('iblock_id');
		}
		if ($id <= 0 && isset($_REQUEST['IBLOCK_ID'])) {
			$id = (int)$_REQUEST['IBLOCK_ID'];
		}
		return $id;
	}

	protected static function extractElementId($row): int
	{
		if (!empty($row->id)) {
			$id = (string)$row->id;
			if (preg_match('/(\d+)$/', $id, $m)) {
				return (int)$m[1];
			}
		}
		if (!empty($row->arRes['ID'])) {
			return (int)$row->arRes['ID'];
		}
		return 0;
	}
}
