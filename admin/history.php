<?php
/**
 * История операций кошелька.
 */
require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_before.php';

use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Sok\ContentStudio\Service\BillingService;

Loc::loadMessages(__FILE__);

$moduleId = 'sok.contentstudio';
$APPLICATION->SetTitle(Loc::getMessage('SOK_CS_HISTORY_TITLE') ?: 'История операций');

if ($APPLICATION->GetGroupRight($moduleId) < 'R') {
	$APPLICATION->AuthForm(GetMessage('ACCESS_DENIED'));
}

Loader::includeModule($moduleId);

$wallet = BillingService::getWalletState();
$history = BillingService::getHistory(200);
$serviceError = BillingService::serviceError();
$stats = BillingService::getHistoryStats($history);
$cabinetUrl = 'https://cs.sok24.ru/cabinet';
$studioUrl = '/bitrix/admin/sok.contentstudio_studio.php?lang=' . LANGUAGE_ID;
$tariffsUrl = '/bitrix/admin/sok.contentstudio_tariffs.php?lang=' . LANGUAGE_ID;
$helpUrl = '/bitrix/admin/sok.contentstudio_help.php?lang=' . LANGUAGE_ID;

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

function sokCsFmtRub($v): string
{
	$n = (float)$v;
	return number_format($n, abs($n - round($n)) < 0.001 ? 0 : 2, '.', ' ') . ' ₽';
}

function sokCsFmtTs(?string $ts): string
{
	$ts = (string)$ts;
	if ($ts === '') {
		return '—';
	}
	$t = strtotime($ts);
	return $t ? date('d.m.Y H:i:s', $t) : htmlspecialcharsbx($ts);
}
?>
<link rel="stylesheet" href="<?= htmlspecialcharsbx($cssSrc) ?>">

<div id="sok-cs-history" class="cs-hist">
	<div class="h-wrap">
		<header class="h-hero">
			<div>
				<p class="h-kicker">Контент-студия</p>
				<h1 class="h-title">История операций</h1>
				<p class="h-lead">
					Баланс и списания приходят из сервиса.
					Пополнение делается в кабинете сервиса, цены моделей — в разделе «Тарифы».
				</p>
			</div>
			<div class="h-actions">
				<a class="h-btn h-btn-primary" href="<?= htmlspecialcharsbx($studioUrl) ?>">К заданиям</a>
				<a class="h-btn" href="<?= htmlspecialcharsbx($tariffsUrl) ?>">Тарифы</a>
				<a class="h-btn" href="<?= htmlspecialcharsbx($helpUrl) ?>">Справка</a>
			</div>
		</header>

		<?php if ($serviceError !== ''): ?>
			<div class="h-flash is-error">
				<?= htmlspecialcharsbx($serviceError) ?>
			</div>
		<?php endif; ?>

		<div class="h-stats">
			<div class="h-stat"><span>Баланс</span><b><?= htmlspecialcharsbx(sokCsFmtRub($wallet['available'])) ?></b></div>
			<div class="h-stat is-neg"><span>Списано всего</span><b><?= htmlspecialcharsbx(sokCsFmtRub($stats['charged_rub'])) ?></b></div>
			<div class="h-stat is-pos"><span>Пополнено всего</span><b><?= htmlspecialcharsbx(sokCsFmtRub($stats['topup_rub'])) ?></b></div>
			<div class="h-stat"><span>Операций</span><b><?= (int)$stats['operations'] ?></b></div>
			<div class="h-stat" title="Служебно / отладка"><span>Токены in · debug</span><b><?= number_format((int)$stats['tokens_in'], 0, '.', ' ') ?></b></div>
			<div class="h-stat" title="Служебно / отладка"><span>Токены out · debug</span><b><?= number_format((int)$stats['tokens_out'], 0, '.', ' ') ?></b></div>
		</div>

		<p class="h-lead" style="margin-top:0">
			<a class="h-btn" href="<?= htmlspecialcharsbx($cabinetUrl) ?>" target="_blank" rel="noopener">Кабинет сервиса</a>
		</p>

			<section class="h-card" id="csh-ops">
				<h2>Журнал</h2>
				<p class="h-card-sub">Списания в ₽. Колонка «Токены» — временно для отладки (не для пользователя сервиса).</p>
				<div class="h-chips">
					<span class="h-chip">списания: <?= (int)$stats['charge_ops'] ?></span>
					<span class="h-chip">пробные: <?= (int)$stats['test_ops'] ?></span>
					<span class="h-chip">пополнения: <?= (int)$stats['topup_ops'] ?></span>
				</div>

				<?php if (!$history): ?>
					<div class="h-empty">Пока нет операций. Они появятся после запуска заданий или пополнения.</div>
				<?php else: ?>
					<div class="h-table-wrap">
						<table class="h-table">
							<thead>
								<tr>
									<th>Когда</th>
									<th>Тип</th>
									<th>Сумма</th>
									<th>Баланс</th>
									<th>Задание</th>
									<th>Модель</th>
									<th title="Служебно / отладка">Токены · debug</th>
								</tr>
							</thead>
							<tbody>
							<?php foreach ($history as $h): ?>
								<?php
								$amount = (float)($h['amount_rub'] ?? 0);
								$type = (string)($h['type'] ?? '');
								$amountClass = ($amount < 0 || $type === 'charge' || $type === 'test')
									? 'h-amt-neg'
									: ($amount > 0 ? 'h-amt-pos' : '');
								$jobId = (int)($h['job_id'] ?? 0);
								$elId = (int)($h['element_id'] ?? 0);
								$modelText = trim((string)($h['model_text'] ?? ''));
								$modelImage = trim((string)($h['model_image'] ?? ''));
								$model = $modelText;
								if ($modelImage !== '') {
									$model .= ($model !== '' ? ' · ' : '') . $modelImage;
								}
								$tokIn = (int)($h['tokens_in'] ?? 0);
								$tokOut = (int)($h['tokens_out'] ?? 0);
								?>
								<tr>
									<td><?= htmlspecialcharsbx(sokCsFmtTs($h['ts'] ?? null)) ?></td>
									<td><span class="h-type is-<?= htmlspecialcharsbx($type) ?>"><?= htmlspecialcharsbx(BillingService::historyTypeLabel($type)) ?></span></td>
									<td class="<?= $amountClass ?>"><?= htmlspecialcharsbx(sokCsFmtRub($amount)) ?></td>
									<td><?= isset($h['balance_after']) ? htmlspecialcharsbx(sokCsFmtRub($h['balance_after'])) : '—' ?></td>
									<td>
										<?php if ($jobId > 0): ?>#<?= $jobId ?><?php endif; ?>
										<?php if ($elId > 0): ?><span class="h-muted"> · el <?= $elId ?></span><?php endif; ?>
										<?php if ($jobId <= 0 && $elId <= 0): ?>—<?php endif; ?>
									</td>
									<td><?= $model !== '' ? '<code>' . htmlspecialcharsbx($model) . '</code>' : '—' ?></td>
									<td><?= ($tokIn || $tokOut) ? ($tokIn . ' / ' . $tokOut) : '—' ?></td>
								</tr>
							<?php endforeach; ?>
							</tbody>
						</table>
					</div>
				<?php endif; ?>
			</section>
	</div>
</div>
<?php
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_admin.php';
