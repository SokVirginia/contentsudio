<?php
use Bitrix\Main\Config\Option;
use Bitrix\Main\HttpApplication;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Sok\ContentStudio\Service\BillingService;
use Sok\ContentStudio\Service\Config;

$module_id = 'sok.contentstudio';
Loc::loadMessages(__FILE__);

if ($APPLICATION->GetGroupRight($module_id) < 'W') {
	$APPLICATION->AuthForm(Loc::getMessage('ACCESS_DENIED'));
}

Loader::includeModule($module_id);
Loader::includeModule('iblock');

$request = HttpApplication::getInstance()->getContext()->getRequest();

$aTabs = [
	[
		'DIV' => 'edit1',
		'TAB' => Loc::getMessage('SOK_CS_OPT_TAB'),
		'TITLE' => Loc::getMessage('SOK_CS_OPT_TAB_TITLE'),
	],
	[
		'DIV' => 'edit2',
		'TAB' => Loc::getMessage('SOK_CS_OPT_TAB_AI'),
		'TITLE' => Loc::getMessage('SOK_CS_OPT_TAB_AI_TITLE'),
	],
];

$tabControl = new CAdminTabControl('tabControl', $aTabs);

if ($request->isPost() && check_bitrix_sessid()) {
	$postedIds = $request->getPost('IBLOCK_IDS');
	if (!is_array($postedIds)) {
		$postedIds = [];
	}
	$postedIds = array_values(array_unique(array_filter(array_map('intval', $postedIds))));
	Option::set($module_id, 'IBLOCK_IDS', implode(',', $postedIds));
	$selectMax = (int)$request->getPost('LIMIT_SELECT_MAX');
	if ($selectMax <= 0) {
		$selectMax = 5000;
	}
	Option::set($module_id, 'LIMIT_SELECT_MAX', (string)max(1, min(50000, $selectMax)));
	Option::set($module_id, 'SERVICE_API_KEY', trim((string)$request->getPost('SERVICE_API_KEY')));
	Option::delete($module_id, ['name' => 'OPENAI_MODELS_CACHE_JSON']);
	if (class_exists(BillingService::class)) {
		BillingService::forgetAccountCache();
	}

	LocalRedirect($APPLICATION->GetCurPageParam('mid=' . urlencode($module_id) . '&lang=' . LANGUAGE_ID, ['mid', 'lang']));
}

$selectedIds = Config::getIblockIds();
$selectedMap = array_fill_keys($selectedIds, true);
$selectMax = Config::getLimitSelectMax();
$serviceKey = Config::getServiceApiKey();
$historyUrl = '/bitrix/admin/sok.contentstudio_history.php?lang=' . LANGUAGE_ID;
$tariffsUrl = '/bitrix/admin/sok.contentstudio_tariffs.php?lang=' . LANGUAGE_ID;
$cabinetUrl = 'https://cs.sok24.ru/cabinet';
$cabinetKeysUrl = 'https://cs.sok24.ru/cabinet/keys';

$iblocks = [];
$rs = CIBlock::GetList(['IBLOCK_TYPE_ID' => 'ASC', 'SORT' => 'ASC', 'NAME' => 'ASC'], ['ACTIVE' => 'Y', 'CHECK_PERMISSIONS' => 'N']);
while ($ib = $rs->Fetch()) {
	$iblocks[] = $ib;
}

$tabControl->Begin();
?>
<form method="post" action="<?= htmlspecialcharsbx($APPLICATION->GetCurPage()) ?>?mid=<?= urlencode($module_id) ?>&lang=<?= LANGUAGE_ID ?>">
	<?= bitrix_sessid_post() ?>
	<?php $tabControl->BeginNextTab(); ?>
	<tr>
		<td width="40%" valign="top"><?= Loc::getMessage('SOK_CS_OPT_IBLOCK_IDS') ?>:<br>
			<small><?= Loc::getMessage('SOK_CS_OPT_IBLOCK_IDS_HINT') ?></small>
		</td>
		<td width="60%">
			<div style="max-height:280px; overflow:auto; border:1px solid #dce1e6; border-radius:6px; padding:10px; background:#fff;">
				<?php if (!$iblocks): ?>
					<span style="color:#6b7280;">Нет активных инфоблоков</span>
				<?php else: ?>
					<?php foreach ($iblocks as $ib): ?>
						<?php
						$id = (int)$ib['ID'];
						$checked = !empty($selectedMap[$id]) ? ' checked' : '';
						$label = '[' . htmlspecialcharsbx($ib['IBLOCK_TYPE_ID']) . '] '
							. htmlspecialcharsbx($ib['NAME']) . ' (ID ' . $id . ')';
						?>
						<label style="display:flex; gap:8px; align-items:flex-start; margin:0 0 8px; font-size:13px; cursor:pointer;">
							<input type="checkbox" name="IBLOCK_IDS[]" value="<?= $id ?>"<?= $checked ?> style="margin-top:2px;">
							<span><?= $label ?></span>
						</label>
					<?php endforeach; ?>
				<?php endif; ?>
			</div>
			<div style="margin-top:8px;">
				<button type="button" class="adm-btn" onclick="document.querySelectorAll('input[name=\'IBLOCK_IDS[]\']').forEach(function(el){el.checked=true;})">Выбрать все</button>
				<button type="button" class="adm-btn" onclick="document.querySelectorAll('input[name=\'IBLOCK_IDS[]\']').forEach(function(el){el.checked=false;})">Снять все</button>
			</div>
		</td>
	</tr>
	<tr>
		<td width="40%" valign="top"><?= Loc::getMessage('SOK_CS_OPT_SELECT_MAX') ?>:<br>
			<small><?= Loc::getMessage('SOK_CS_OPT_SELECT_MAX_HINT') ?></small>
		</td>
		<td width="60%">
			<input type="number" name="LIMIT_SELECT_MAX" value="<?= (int)$selectMax ?>" min="1" max="50000" step="1" style="width:140px;">
		</td>
	</tr>

	<?php $tabControl->BeginNextTab(); ?>
	<tr class="heading">
		<td colspan="2">Подключение к сервису</td>
	</tr>
	<tr>
		<td width="40%" valign="top">Ключ площадки:</td>
		<td width="60%">
			<input type="text" id="sok-cs-opt-key" name="SERVICE_API_KEY" value="<?= htmlspecialcharsbx($serviceKey) ?>" size="72" autocomplete="off" style="font-family:monospace;">
			<div style="margin-top:6px; color:#6b7280; font-size:13px; line-height:1.45;">
				Взять ключ можно в кабинете:
				<a href="<?= htmlspecialcharsbx($cabinetKeysUrl) ?>" target="_blank" rel="noopener">cs.sok24.ru/cabinet/keys</a>
			</div>
			<div style="margin-top:10px;">
				<button type="button" class="adm-btn" onclick="sokCsTestOpenAiConnection()">Проверить ключ</button>
				<span id="sok-cs-test-status" style="margin-left:10px; font-size:13px;"></span>
			</div>
			<div style="margin-top:8px;font-size:13px;">
				<a href="<?= htmlspecialcharsbx($cabinetUrl) ?>" target="_blank" rel="noopener">Кабинет сервиса</a>
				·
				<a href="<?= htmlspecialcharsbx($historyUrl) ?>">История операций</a>
				·
				<a href="<?= htmlspecialcharsbx($tariffsUrl) ?>">Тарифы</a>
			</div>
		</td>
	</tr>

	<?php
	$tabControl->Buttons(['btnApply' => true, 'btnCancel' => false, 'btnSaveAndAdd' => false]);
	$tabControl->End();
	?>
</form>
<script>
function sokCsTestOpenAiConnection() {
	var statusEl = document.getElementById('sok-cs-test-status');
	statusEl.style.color = '#374151';
	statusEl.textContent = 'Проверка ключа...';
	var payload = {
		api_key: document.getElementById('sok-cs-opt-key').value,
		force: 1
	};
	fetch('/bitrix/admin/sok.contentstudio_ajax.php?action=models&sessid=' + encodeURIComponent('<?= bitrix_sessid() ?>'), {
		method: 'POST',
		headers: {'Content-Type': 'application/json'},
		body: JSON.stringify(payload)
	})
	.then(function(r){ return r.json(); })
	.then(function(data){
		if (data && data.ok && data.models && data.models.source === 'api') {
			statusEl.style.color = '#15803d';
			statusEl.textContent = 'Ключ верный, сервис отвечает.';
		} else if (data && data.ok && data.models) {
			statusEl.style.color = '#b45309';
			statusEl.textContent = data.models.warning || 'Ключ принят, но сервис ответил с предупреждением.';
		} else {
			statusEl.style.color = '#b91c1c';
			statusEl.textContent = 'Ошибка: ' + ((data && (data.error || (data.models && data.models.warning))) || 'Не удалось подключиться');
		}
	})
	.catch(function(err){
		statusEl.style.color = '#b91c1c';
		statusEl.textContent = 'Ошибка сети: ' + err.message;
	});
}
</script>
