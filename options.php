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
	Option::set($module_id, 'ALLOWED_PROPERTIES', trim((string)$request->getPost('ALLOWED_PROPERTIES')));
	Option::set($module_id, 'STUB_PREVIEW_TEMPLATE', trim((string)$request->getPost('STUB_PREVIEW_TEMPLATE')));

	$proc = trim((string)$request->getPost('DEFAULT_PROCESSOR'));
	Option::set($module_id, 'DEFAULT_PROCESSOR', in_array($proc, ['openai', 'script_stub'], true) ? $proc : 'openai');
	$serviceKey = trim((string)$request->getPost('SERVICE_API_KEY'));
	if ($serviceKey !== '') {
		Option::set($module_id, 'SERVICE_API_KEY', $serviceKey);
	}
	$baseUrl = trim((string)$request->getPost('SERVICE_BASE_URL'));
	Option::set($module_id, 'SERVICE_BASE_URL', $baseUrl !== '' ? $baseUrl : Config::DEFAULT_SERVICE_BASE_URL);
	Option::set($module_id, 'DEFAULT_TEXT_MODEL', trim((string)$request->getPost('DEFAULT_TEXT_MODEL')) ?: 'gpt-4o-mini');
	Option::set($module_id, 'DEFAULT_IMAGE_MODEL', trim((string)$request->getPost('DEFAULT_IMAGE_MODEL')) ?: 'gpt-image-1-mini');
	Option::delete($module_id, ['name' => 'OPENAI_MODELS_CACHE_JSON']);
	if (class_exists(BillingService::class)) {
		BillingService::forgetAccountCache();
	}

	Option::set($module_id, 'CHARS_PER_TOKEN', number_format(max(1.5, min(4, (float)str_replace(',', '.', (string)$request->getPost('CHARS_PER_TOKEN')))), 2, '.', ''));
	Option::set($module_id, 'LIMIT_BRIEF_CHARS', (string)max(200, min(10000, (int)$request->getPost('LIMIT_BRIEF_CHARS'))));
	Option::set($module_id, 'LIMIT_HINT_CHARS', (string)max(100, min(10000, (int)$request->getPost('LIMIT_HINT_CHARS'))));
	Option::set($module_id, 'LIMIT_FIELD_CHARS', (string)max(200, min(20000, (int)$request->getPost('LIMIT_FIELD_CHARS'))));
	Option::set($module_id, 'LIMIT_PRODUCT_CONTEXT_CHARS', (string)max(500, min(20000, (int)$request->getPost('LIMIT_PRODUCT_CONTEXT_CHARS'))));

	LocalRedirect($APPLICATION->GetCurPageParam('mid=' . urlencode($module_id) . '&lang=' . LANGUAGE_ID, ['mid', 'lang']));
}

$selectedIds = Config::getIblockIds();
$selectedMap = array_fill_keys($selectedIds, true);
$allowedProps = Option::get($module_id, 'ALLOWED_PROPERTIES', 'ARTNUMBER,SIZE,STANDARD,WALL_THICKNESS');
$stubTpl = Option::get($module_id, 'STUB_PREVIEW_TEMPLATE', '{NAME}. Поставка со склада.');

$defaultProcessor = Config::getDefaultProcessor();
$serviceKey = Config::getServiceApiKey();
$serviceBaseUrl = Config::getServiceBaseUrl();
$defaultTextModel = Config::getDefaultTextModel();
$defaultImageModel = Config::getDefaultImageModel();
$charsPerToken = Config::getCharsPerToken();
$limitBrief = Config::getLimitBriefChars();
$limitHint = Config::getLimitHintChars();
$limitField = Config::getLimitFieldChars();
$limitCtx = Config::getLimitProductContextChars();
$historyUrl = '/bitrix/admin/sok.contentstudio_history.php?lang=' . LANGUAGE_ID;
$tariffsUrl = '/bitrix/admin/sok.contentstudio_tariffs.php?lang=' . LANGUAGE_ID;
$cabinetUrl = 'https://cs.sok24.ru/cabinet';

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
		<td><?= Loc::getMessage('SOK_CS_OPT_ALLOWED_PROPS') ?>:</td>
		<td>
			<input type="text" name="ALLOWED_PROPERTIES" value="<?= htmlspecialcharsbx($allowedProps) ?>" size="60">
		</td>
	</tr>
	<tr>
		<td><?= Loc::getMessage('SOK_CS_OPT_STUB_TPL') ?>:<br>
			<small><?= Loc::getMessage('SOK_CS_OPT_STUB_TPL_HINT') ?></small>
		</td>
		<td>
			<input type="text" name="STUB_PREVIEW_TEMPLATE" value="<?= htmlspecialcharsbx($stubTpl) ?>" size="60">
		</td>
	</tr>

	<?php $tabControl->BeginNextTab(); ?>
	<tr class="heading">
		<td colspan="2">Подключение к сервису</td>
	</tr>
	<tr>
		<td width="40%"><?= Loc::getMessage('SOK_CS_OPT_PROCESSOR') ?>:</td>
		<td width="60%">
			<select name="DEFAULT_PROCESSOR">
				<option value="openai"<?= $defaultProcessor === 'openai' ? ' selected' : '' ?>>Контент-студия (реальная генерация текста, свойств и фото)</option>
				<option value="script_stub"<?= $defaultProcessor === 'script_stub' ? ' selected' : '' ?>>ScriptStub (тестовая заглушка без запросов в сервис)</option>
			</select>
		</td>
	</tr>
	<tr>
		<td valign="top">URL сервиса:<br>
			<small>Базовый адрес API, без слэша в конце</small>
		</td>
		<td>
			<input type="text" id="sok-cs-opt-baseurl" name="SERVICE_BASE_URL" value="<?= htmlspecialcharsbx($serviceBaseUrl) ?>" size="72" placeholder="https://cs.sok24.ru/v1" style="font-family:monospace;">
		</td>
	</tr>
	<tr>
		<td valign="top">Ключ площадки:<br>
			<small>Берётся в кабинете сервиса. Пустое поле при сохранении не затирает уже заданный ключ.</small>
		</td>
		<td>
			<input type="text" id="sok-cs-opt-key" name="SERVICE_API_KEY" value="<?= htmlspecialcharsbx($serviceKey) ?>" size="72" autocomplete="off" style="font-family:monospace;">
			<div style="margin-top:10px;">
				<button type="button" class="adm-btn" onclick="sokCsTestOpenAiConnection()">Проверить ключ и загрузить тарифы</button>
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
	<tr>
		<td><?= Loc::getMessage('SOK_CS_OPT_DEFAULT_TEXT_MODEL') ?>:</td>
		<td>
			<input type="text" id="sok-cs-opt-text-model" name="DEFAULT_TEXT_MODEL" value="<?= htmlspecialcharsbx($defaultTextModel) ?>" size="36">
			<small style="color:#6b7280; margin-left:6px;">Например: <code>gpt-4o-mini</code>, <code>gpt-5.4-mini</code>, <code>gpt-4o</code></small>
		</td>
	</tr>
	<tr>
		<td><?= Loc::getMessage('SOK_CS_OPT_DEFAULT_IMAGE_MODEL') ?>:</td>
		<td>
			<input type="text" id="sok-cs-opt-img-model" name="DEFAULT_IMAGE_MODEL" value="<?= htmlspecialcharsbx($defaultImageModel) ?>" size="36">
			<small style="color:#6b7280; margin-left:6px;">Например: <code>dall-e-3</code>, <code>gpt-image-1</code></small>
		</td>
	</tr>

	<tr class="heading">
		<td colspan="2">Лимиты длины запроса (после подстановки {{field:…}})</td>
	</tr>
	<tr>
		<td>Бриф, символов:</td>
		<td><input type="number" min="200" max="10000" name="LIMIT_BRIEF_CHARS" value="<?= (int)$limitBrief ?>" size="12"></td>
	</tr>
	<tr>
		<td>Уточнения (hint), символов:</td>
		<td><input type="number" min="100" max="10000" name="LIMIT_HINT_CHARS" value="<?= (int)$limitHint ?>" size="12"></td>
	</tr>
	<tr>
		<td>Одно поле/свойство из плейсхолдера:</td>
		<td><input type="number" min="200" max="20000" name="LIMIT_FIELD_CHARS" value="<?= (int)$limitField ?>" size="12"></td>
	</tr>
	<tr>
		<td>Контекст элемента в запросе:</td>
		<td><input type="number" min="500" max="20000" name="LIMIT_PRODUCT_CONTEXT_CHARS" value="<?= (int)$limitCtx ?>" size="12"></td>
	</tr>
	<tr>
		<td>Коэффициент объёма текста (символов на ед., кириллица):<br>
			<small>Служебно для прогноза ₽; в UI пользователю не показывается</small>
		</td>
		<td><input type="number" step="0.1" min="1.5" max="4" name="CHARS_PER_TOKEN" value="<?= htmlspecialcharsbx(number_format($charsPerToken, 2, '.', '')) ?>" size="12"></td>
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
	statusEl.textContent = 'Проверка ключа, запрос тарифов...';
	var payload = {
		api_key: document.getElementById('sok-cs-opt-key').value,
		base_url: document.getElementById('sok-cs-opt-baseurl').value,
		force: 1
	};
	fetch('/bitrix/admin/sok.contentstudio_ajax.php?action=models&sessid=' + encodeURIComponent('<?= bitrix_sessid() ?>'), {
		method: 'POST',
		headers: {'Content-Type': 'application/json'},
		body: JSON.stringify(payload)
	})
	.then(function(r){ return r.json(); })
	.then(function(data){
		if (data && data.ok && data.models) {
			var tCount = (data.models.text || []).length;
			var iCount = (data.models.image || []).length;
			if (data.models.source === 'api') {
				statusEl.style.color = '#15803d';
				statusEl.textContent = 'Соединение установлено. Текстовых тарифов: ' + tCount + ', графических: ' + iCount + '.';
			} else {
				statusEl.style.color = '#b45309';
				statusEl.textContent = (data.models.warning || 'Сервис не отдал список тарифов.') + ' (текстовых: ' + tCount + ', графических: ' + iCount + ')';
			}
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
