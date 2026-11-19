<?php
require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_before.php';

use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;

Loc::loadMessages(__FILE__);

$moduleId = 'sok.contentstudio';
$APPLICATION->SetTitle(Loc::getMessage('SOK_CS_STUDIO_TITLE') ?: 'Контент-студия');

if ($APPLICATION->GetGroupRight($moduleId) < 'R') {
	$APPLICATION->AuthForm(GetMessage('ACCESS_DENIED'));
}

Loader::includeModule($moduleId);

require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_after.php';

$sessid = bitrix_sessid();
$ajaxUrl = '/bitrix/admin/sok.contentstudio_ajax.php';
$bootIblockId = (int)($_REQUEST['iblock_id'] ?? $_REQUEST['IBLOCK_ID'] ?? 0);
$bootIds = trim((string)($_REQUEST['ids'] ?? $_REQUEST['IDS'] ?? ''));
$bootSectionId = (int)($_REQUEST['section_id'] ?? $_REQUEST['find_section_section'] ?? 0);

$cssPath = $_SERVER['DOCUMENT_ROOT'] . '/bitrix/js/sok.contentstudio/studio.css';
$jsPath = $_SERVER['DOCUMENT_ROOT'] . '/bitrix/js/sok.contentstudio/studio.js';
// Content hash busts nginx 24h static cache even if mtime looks stale in the browser.
$cssVer = @is_file($cssPath) ? substr(md5_file($cssPath), 0, 12) : (string)time();
$jsVer = @is_file($jsPath) ? substr(md5_file($jsPath), 0, 12) : (string)time();
$vueSrc = '/bitrix/js/sok.contentstudio/vue.global.prod.js';
$cssSrc = '/bitrix/js/sok.contentstudio/studio.css?v=' . $cssVer;
$appSrc = '/bitrix/js/sok.contentstudio/studio.js?v=' . $jsVer;

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
?>
<link rel="stylesheet" href="<?= htmlspecialcharsbx($cssSrc) ?>">
<div id="sok-cs-app"
	data-sessid="<?= htmlspecialcharsbx($sessid) ?>"
	data-ajax="<?= htmlspecialcharsbx($ajaxUrl) ?>"
	data-lang="<?= htmlspecialcharsbx(LANGUAGE_ID) ?>"
	data-iblock-id="<?= $bootIblockId ?>"
	data-ids="<?= htmlspecialcharsbx($bootIds) ?>"
	data-section-id="<?= $bootSectionId ?>"
	data-build="<?= htmlspecialcharsbx($jsVer) ?>">
	<div class="sok-cs-boot">Загрузка Контент-студии…</div>
</div>
<script src="<?= htmlspecialcharsbx($vueSrc) ?>"></script>
<script src="<?= htmlspecialcharsbx($appSrc) ?>"></script>
<?php
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_admin.php';
