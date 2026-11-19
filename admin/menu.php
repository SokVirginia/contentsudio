<?php
use Bitrix\Main\Localization\Loc;

AddEventHandler('main', 'OnBuildGlobalMenu', ['SokContentStudioMenu', 'createParent']);
AddEventHandler('main', 'OnBuildGlobalMenu', ['SokContentStudioMenu', 'buildMenu']);

class SokContentStudioMenu
{
	public static function createParent(&$arGlobalMenu, &$arModuleMenu)
	{
		if (!array_key_exists('global_menu_sok', $arGlobalMenu)) {
			Loc::loadMessages(__FILE__);
			$arGlobalMenu['global_menu_sok'] = [
				'menu_id' => 'sok',
				'text' => 'SOK',
				'title' => 'SOK',
				'sort' => 1000,
				'items_id' => 'global_menu_sok_items',
				'items' => [],
			];
		}
	}

	public static function buildMenu(&$arGlobalMenu, &$arModuleMenu)
	{
		Loc::loadMessages(__FILE__);
		$moduleId = 'sok.contentstudio';

		if ($GLOBALS['APPLICATION']->GetGroupRight($moduleId) < 'R') {
			return;
		}

		$arModuleMenu[] = [
			'parent_menu' => 'global_menu_sok',
			'section' => 'sok_contentstudio',
			'sort' => 200,
			'text' => Loc::getMessage('SOK_CS_MENU_TITLE'),
			'title' => Loc::getMessage('SOK_CS_MENU_TITLE'),
			'items_id' => 'menu_sok_contentstudio',
			'items' => [
				[
					'sort' => 100,
					'text' => Loc::getMessage('SOK_CS_MENU_STUDIO'),
					'title' => Loc::getMessage('SOK_CS_MENU_STUDIO'),
					'url' => 'sok.contentstudio_studio.php?lang=' . LANGUAGE_ID,
					'more_url' => ['sok.contentstudio_studio.php'],
				],
				[
					'sort' => 110,
					'text' => Loc::getMessage('SOK_CS_MENU_HISTORY') ?: 'История операций',
					'title' => Loc::getMessage('SOK_CS_MENU_HISTORY') ?: 'История операций',
					'url' => 'sok.contentstudio_history.php?lang=' . LANGUAGE_ID,
					'more_url' => ['sok.contentstudio_history.php'],
				],
				[
					'sort' => 115,
					'text' => Loc::getMessage('SOK_CS_MENU_TARIFFS') ?: 'Тарифы',
					'title' => Loc::getMessage('SOK_CS_MENU_TARIFFS') ?: 'Тарифы',
					'url' => 'sok.contentstudio_tariffs.php?lang=' . LANGUAGE_ID,
					'more_url' => ['sok.contentstudio_tariffs.php'],
				],
				[
					'sort' => 120,
					'text' => Loc::getMessage('SOK_CS_MENU_HELP') ?: 'Справка',
					'title' => Loc::getMessage('SOK_CS_MENU_HELP') ?: 'Справка',
					'url' => 'sok.contentstudio_help.php?lang=' . LANGUAGE_ID,
					'more_url' => ['sok.contentstudio_help.php'],
				],
				[
					'sort' => 200,
					'text' => Loc::getMessage('SOK_CS_MENU_SETTINGS'),
					'title' => Loc::getMessage('SOK_CS_MENU_SETTINGS'),
					'url' => 'settings.php?lang=' . LANGUAGE_ID . '&mid=' . $moduleId,
				],
			],
		];
	}
}
