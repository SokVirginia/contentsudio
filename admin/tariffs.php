<?php
/**
 * Тарифы моделей, которые сервис уже посчитал в рублях.
 */
require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_before.php';

use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Sok\ContentStudio\Service\BillingService;
use Sok\ContentStudio\Service\Config;

Loc::loadMessages(__FILE__);

$moduleId = 'sok.contentstudio';
$APPLICATION->SetTitle(Loc::getMessage('SOK_CS_TARIFFS_TITLE') ?: 'Тарифы');

if ($APPLICATION->GetGroupRight($moduleId) < 'R') {
	$APPLICATION->AuthForm(GetMessage('ACCESS_DENIED'));
}

Loader::includeModule($moduleId);

$wallet = BillingService::getWalletState();
$serviceError = BillingService::serviceError();
$tariffs = $wallet['tariffs'] ?? ['text' => [], 'image' => [], 'defaults' => []];
$textTariffs = (array)($tariffs['text'] ?? []);
$imageTariffs = (array)($tariffs['image'] ?? []);
$defaults = (array)($tariffs['defaults'] ?? []);
$cabinetUrl = 'https://cs.sok24.ru/cabinet';
$historyUrl = '/bitrix/admin/sok.contentstudio_history.php?lang=' . LANGUAGE_ID;
$studioUrl = '/bitrix/admin/sok.contentstudio_studio.php?lang=' . LANGUAGE_ID;

$charsPerToken = (float)($defaults['chars_per_token'] ?? 0);
if ($charsPerToken < 0.5) {
	$charsPerToken = Config::getCharsPerToken();
}
$tokensPerThousandChars = max(1, (int)ceil(1000 / $charsPerToken));
$textQuotes = [];
foreach ($textTariffs as $id => $row) {
	if (!is_array($row)) {
		continue;
	}
	$textQuotes[] = [
		'model' => (string)$id,
		'input' => (float)($row['input_per_1k'] ?? 0) * $tokensPerThousandChars / 1000,
		'output' => (float)($row['output_per_1k'] ?? 0) * $tokensPerThousandChars / 1000,
	];
}

$imageQuotes = [];
foreach ($imageTariffs as $id => $row) {
	foreach ((array)($row['prices'] ?? []) as $price) {
		if (!is_array($price)) {
			continue;
		}
		$imageQuotes[] = [
			'model' => (string)$id,
			'quality' => (string)($price['quality'] ?? ''),
			'size' => (string)($price['size'] ?? ''),
			'rub' => (float)($price['rub'] ?? 0),
		];
	}
}

$cssPath = $_SERVER['DOCUMENT_ROOT'] . '/bitrix/js/sok.contentstudio/history.css';
	$installCss = dirname(__DIR__) . '/install/js/sok.contentstudio/history.css';
if (!is_file($cssPath) && is_file($installCss)) {
	@copy($installCss, $cssPath);
}
$cssVer = @is_file($cssPath) ? substr(md5_file($cssPath), 0, 12) : (string)time();
$cssSrc = '/bitrix/js/sok.contentstudio/history.css?v=' . $cssVer;

require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_after.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

function sokCsTariffMoney($value): string
{
	$n = (float)$value;
	$decimals = (abs($n) > 0 && abs($n) < 0.01) ? 4 : 2;
	return number_format($n, $decimals, '.', ' ');
}

function sokCsTariffQuality(string $quality): string
{
	$map = [
		'low' => 'Низкое',
		'medium' => 'Среднее',
		'high' => 'Высокое',
		'auto' => 'Авто',
	];
	return $map[$quality] ?? ($quality !== '' ? $quality : '—');
}
?>
<link rel="stylesheet" href="<?= htmlspecialcharsbx($cssSrc) ?>">

<div id="sok-cs-history" class="cs-hist">
	<div class="h-wrap">
		<header class="h-hero">
			<div>
				<p class="h-kicker">Контент-студия</p>
				<h1 class="h-title">Тарифы</h1>
				<p class="h-lead">
					Прогноз текста — в рублях за 1000 символов запроса и ответа.
					Картинка — по качеству и размеру.
				</p>
			</div>
			<div class="h-actions">
				<a class="h-btn h-btn-primary" href="<?= htmlspecialcharsbx($studioUrl) ?>">К заданиям</a>
				<a class="h-btn" href="<?= htmlspecialcharsbx($historyUrl) ?>">История операций</a>
			</div>
		</header>

		<?php if ($serviceError !== ''): ?>
			<div class="h-flash is-error">
				<?= htmlspecialcharsbx($serviceError) ?>
			</div>
		<?php endif; ?>

		<?php if ($textQuotes === [] && $imageQuotes === []): ?>
			<div class="h-empty">Сервис не отдал тарифы. Проверьте ключ площадки в настройках модуля.</div>
		<?php else: ?>
		<div class="h-tariff-stack">
			<section class="h-card">
				<h2>Прогнозная стоимость за 1000 символов текста</h2>
				<p class="h-card-sub">Рубли за 1000 символов запроса и ответа.</p>
				<div class="h-table-wrap">
					<table class="h-table is-compact">
						<thead>
							<tr>
								<th>Модель</th>
								<th>Запрос</th>
								<th>Ответ</th>
							</tr>
						</thead>
						<tbody>
						<?php if ($textQuotes === []): ?>
							<tr><td colspan="3" class="h-muted">Нет текстовых тарифов.</td></tr>
						<?php endif; ?>
						<?php foreach ($textQuotes as $quote): ?>
							<tr>
								<td><code><?= htmlspecialcharsbx($quote['model']) ?></code></td>
								<td><?= htmlspecialcharsbx(sokCsTariffMoney($quote['input'])) ?></td>
								<td><?= htmlspecialcharsbx(sokCsTariffMoney($quote['output'])) ?></td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			</section>
		</div>
		<?php endif; ?>

		<?php if ($imageQuotes !== []): ?>
			<section class="h-card">
				<h2>Прогноз картинки</h2>
				<p class="h-card-sub">₽ за одну картинку выбранного качества и размера. Эту сумму студия берёт в прогноз, пока ответ модели ещё не пришёл.</p>
				<div class="h-table-wrap">
					<table class="h-table is-compact">
						<thead>
							<tr>
								<th>Модель</th>
								<th>Качество</th>
								<th>Размер</th>
								<th>₽</th>
							</tr>
						</thead>
						<tbody>
						<?php foreach ($imageQuotes as $quote): ?>
							<tr>
								<td><code><?= htmlspecialcharsbx($quote['model']) ?></code></td>
								<td><?= htmlspecialcharsbx(sokCsTariffQuality($quote['quality'])) ?></td>
								<td><?= $quote['size'] !== '' ? htmlspecialcharsbx($quote['size']) : '—' ?></td>
								<td><?= htmlspecialcharsbx(sokCsTariffMoney($quote['rub'])) ?></td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			</section>
		<?php endif; ?>

		<p class="h-lead" style="margin-top:16px">
			<a class="h-btn" href="<?= htmlspecialcharsbx($cabinetUrl) ?>" target="_blank" rel="noopener">Кабинет сервиса</a>
		</p>
	</div>
</div>
<?php
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_admin.php';
