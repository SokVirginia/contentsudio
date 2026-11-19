<?php
/**
 * Design mock: redesigned jobs list for Content Studio.
 * Static prototype — no API, no real jobs.
 */
require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_before.php';

use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;

Loc::loadMessages(__FILE__);

$moduleId = 'sok.contentstudio';
$APPLICATION->SetTitle('Задания — макет интерфейса');

if ($APPLICATION->GetGroupRight($moduleId) < 'R') {
	$APPLICATION->AuthForm(GetMessage('ACCESS_DENIED'));
}

Loader::includeModule($moduleId);

require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_after.php';

$cssPath = $_SERVER['DOCUMENT_ROOT'] . '/bitrix/js/sok.contentstudio/jobs_mock.css';
$cssVer = @is_file($cssPath) ? substr(md5_file($cssPath), 0, 12) : (string)time();
$cssSrc = '/bitrix/js/sok.contentstudio/jobs_mock.css?v=' . $cssVer;

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
?>
<link rel="stylesheet" href="<?= htmlspecialcharsbx($cssSrc) ?>">

<div id="sok-cs-jobs-mock" class="csjm">
	<div class="csjm-banner">
		<strong>Макет интерфейса</strong>
		<span>Статический прототип нового списка заданий. Данные вымышленные — на рабочую студию не влияет.</span>
		<a class="csjm-banner-link" href="/bitrix/admin/sok.contentstudio_studio.php?lang=<?= htmlspecialcharsbx(LANGUAGE_ID) ?>">← К рабочей студии</a>
	</div>

	<header class="csjm-top">
		<div class="csjm-top-main">
			<h1 class="csjm-title">Задания</h1>
			<p class="csjm-summary" id="csjm-summary">
				<button type="button" class="csjm-sum-chip" data-filter="running"><b>1</b> в работе</button>
				<span class="csjm-dot" aria-hidden="true">·</span>
				<button type="button" class="csjm-sum-chip" data-filter="queued"><b>2</b> в очереди</button>
				<span class="csjm-dot" aria-hidden="true">·</span>
				<button type="button" class="csjm-sum-chip" data-filter="review"><b>3</b> ждут проверки</button>
			</p>
		</div>
		<div class="csjm-top-actions">
			<label class="csjm-search">
				<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/></svg>
				<input type="search" id="csjm-q" placeholder="Поиск по названию или #id" autocomplete="off">
			</label>
			<button type="button" class="csjm-btn csjm-btn-primary">Новое задание</button>
		</div>
	</header>

	<nav class="csjm-filters" aria-label="Фильтр по статусу">
		<button type="button" class="csjm-chip is-on" data-filter="all">Все <span>9</span></button>
		<button type="button" class="csjm-chip" data-filter="running">В работе <span>1</span></button>
		<button type="button" class="csjm-chip" data-filter="queued">Очередь <span>2</span></button>
		<button type="button" class="csjm-chip" data-filter="review">Проверка <span>3</span></button>
		<button type="button" class="csjm-chip" data-filter="draft">Черновики <span>1</span></button>
		<button type="button" class="csjm-chip" data-filter="done">Завершённые <span>2</span></button>
	</nav>

	<div class="csjm-body" id="csjm-body">

		<section class="csjm-sec" data-section="running">
			<h2 class="csjm-sec-label">Сейчас в работе</h2>
			<article class="csjm-card csjm-card-live" data-status="running" data-title="SEO-описания кроссовок" data-id="142">
				<div class="csjm-card-head">
					<span class="csjm-status csjm-status-run" title="В работе">
						<span class="csjm-spin" aria-hidden="true"></span>
						В работе
					</span>
					<div class="csjm-card-main">
						<strong class="csjm-name">SEO-описания кроссовок</strong>
						<p class="csjm-meta">#142 · название, анонс · сегодня, 14:02</p>
					</div>
					<div class="csjm-card-side">
						<span class="csjm-progress-num">18 / 40 · 45%</span>
						<button type="button" class="csjm-btn csjm-btn-primary">Открыть прогресс</button>
					</div>
				</div>
				<div class="csjm-bar" aria-hidden="true">
					<span class="csjm-bar-fill" style="width:45%"></span>
				</div>
				<div class="csjm-live-stats">
					<span>готово 12</span>
					<span>применено 6</span>
					<span>ошибки 1</span>
					<span class="csjm-muted">осталось ~12 мин</span>
				</div>
			</article>
		</section>

		<section class="csjm-sec" data-section="queued">
			<h2 class="csjm-sec-label">В очереди</h2>
			<ul class="csjm-rows">
				<li class="csjm-row" data-status="queued" data-title="Рерайт анонсов весна" data-id="143" tabindex="0">
					<span class="csjm-queue-pos" title="Позиция в очереди">2</span>
					<span class="csjm-status csjm-status-queue">В очереди</span>
					<div class="csjm-row-main">
						<strong class="csjm-name">Рерайт анонсов весна</strong>
						<span class="csjm-meta">#143 · 56 товаров · после текущего</span>
					</div>
					<button type="button" class="csjm-btn">Открыть</button>
				</li>
				<li class="csjm-row" data-status="queued" data-title="Картинки новинок" data-id="144" tabindex="0">
					<span class="csjm-queue-pos">3</span>
					<span class="csjm-status csjm-status-queue">В очереди</span>
					<div class="csjm-row-main">
						<strong class="csjm-name">Картинки новинок</strong>
						<span class="csjm-meta">#144 · 18 товаров · 3-м</span>
					</div>
					<button type="button" class="csjm-btn">Открыть</button>
				</li>
			</ul>
		</section>

		<section class="csjm-sec" data-section="review">
			<h2 class="csjm-sec-label">Ждут проверки <span class="csjm-sec-hint">следующий шаг</span></h2>
			<ul class="csjm-rows">
				<li class="csjm-row csjm-row-attention" data-status="review" data-title="Описания категории «Обувь»" data-id="138" tabindex="0">
					<span class="csjm-status csjm-status-review">К проверке</span>
					<div class="csjm-row-main">
						<strong class="csjm-name">Описания категории «Обувь»</strong>
						<span class="csjm-meta">#138 · 12 готово · 2 ошибки · сегодня, 11:40</span>
					</div>
					<span class="csjm-attn">12 ждут</span>
					<button type="button" class="csjm-btn csjm-btn-primary">Проверить</button>
				</li>
				<li class="csjm-row csjm-row-attention" data-status="review" data-title="Пробный прогон карточек" data-id="140" tabindex="0">
					<span class="csjm-status csjm-status-review">К проверке</span>
					<div class="csjm-row-main">
						<strong class="csjm-name">Пробный прогон карточек</strong>
						<span class="csjm-meta">#140 · 3 ошибки · вчера, 18:12</span>
					</div>
					<span class="csjm-attn csjm-attn-err">3 ошибки</span>
					<button type="button" class="csjm-btn csjm-btn-primary">Разобрать</button>
				</li>
				<li class="csjm-row csjm-row-attention" data-status="review" data-title="Характеристики рюкзаков" data-id="135" tabindex="0">
					<span class="csjm-status csjm-status-stopped">Остановлено</span>
					<div class="csjm-row-main">
						<strong class="csjm-name">Характеристики рюкзаков</strong>
						<span class="csjm-meta">#135 · 8 готово · 22 без ответа · вчера</span>
					</div>
					<button type="button" class="csjm-btn">Продолжить</button>
					<button type="button" class="csjm-btn csjm-btn-primary">Проверить</button>
				</li>
			</ul>
		</section>

		<section class="csjm-sec" data-section="draft">
			<h2 class="csjm-sec-label">Черновики</h2>
			<ul class="csjm-rows">
				<li class="csjm-row csjm-row-quiet" data-status="draft" data-title="Задание №18" data-id="145" tabindex="0">
					<span class="csjm-status csjm-status-draft">Черновик</span>
					<div class="csjm-row-main">
						<strong class="csjm-name">Задание №18</strong>
						<span class="csjm-meta">#145 · 24 товара · бриф не задан</span>
					</div>
					<button type="button" class="csjm-btn csjm-btn-primary">Запустить</button>
				</li>
			</ul>
		</section>

		<section class="csjm-sec" data-section="done">
			<h2 class="csjm-sec-label">Завершённые</h2>
			<ul class="csjm-rows">
				<li class="csjm-row csjm-row-done" data-status="done" data-title="Баннеры хитов" data-id="130" tabindex="0">
					<span class="csjm-status csjm-status-done" aria-hidden="true">
						<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M5 13l4 4L19 7"/></svg>
					</span>
					<div class="csjm-row-main">
						<strong class="csjm-name">Баннеры хитов</strong>
						<span class="csjm-meta">#130 · применено 40/40 · вчера</span>
					</div>
					<button type="button" class="csjm-btn">Открыть</button>
				</li>
				<li class="csjm-row csjm-row-done" data-status="done" data-title="A/B заголовков" data-id="128" tabindex="0">
					<span class="csjm-status csjm-status-done" aria-hidden="true">
						<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M5 13l4 4L19 7"/></svg>
					</span>
					<div class="csjm-row-main">
						<strong class="csjm-name">A/B заголовков</strong>
						<span class="csjm-meta">#128 · завершено · 4 ноя</span>
					</div>
					<button type="button" class="csjm-btn">Открыть</button>
				</li>
			</ul>
		</section>

		<p class="csjm-empty" id="csjm-empty" hidden>Ничего не найдено по этому фильтру или поиску.</p>
	</div>

	<aside class="csjm-notes">
		<h3>Что показано в макете</h3>
		<ul>
			<li>Секции по состоянию вместо одинаковых карточек</li>
			<li>Живая карточка только у текущего запуска</li>
			<li>Очередь и история — компактные строки</li>
			<li>«Ждут проверки» выделены как инбокс</li>
			<li>Одно главное действие на строку</li>
			<li>Сводка и чипы работают как фильтры</li>
		</ul>
	</aside>
</div>

<script>
(function () {
	var root = document.getElementById('sok-cs-jobs-mock');
	if (!root) return;

	var filter = 'all';
	var q = '';
	var chips = root.querySelectorAll('.csjm-chip');
	var sumChips = root.querySelectorAll('.csjm-sum-chip');
	var empty = document.getElementById('csjm-empty');
	var input = document.getElementById('csjm-q');

	function setFilter(next) {
		filter = next || 'all';
		chips.forEach(function (btn) {
			btn.classList.toggle('is-on', btn.getAttribute('data-filter') === filter);
		});
		apply();
	}

	function apply() {
		var sections = root.querySelectorAll('.csjm-sec');
		var any = false;
		sections.forEach(function (sec) {
			var key = sec.getAttribute('data-section');
			var items = sec.querySelectorAll('[data-status]');
			var visibleInSec = 0;
			items.forEach(function (el) {
				var st = el.getAttribute('data-status');
				var title = (el.getAttribute('data-title') || '').toLowerCase();
				var id = String(el.getAttribute('data-id') || '');
				var matchFilter = filter === 'all' || filter === st;
				var matchQ = !q || title.indexOf(q) !== -1 || id.indexOf(q) !== -1;
				var show = matchFilter && matchQ;
				el.hidden = !show;
				if (show) visibleInSec++;
			});
			sec.hidden = visibleInSec === 0;
			if (visibleInSec) any = true;
		});
		empty.hidden = any;
	}

	chips.forEach(function (btn) {
		btn.addEventListener('click', function () {
			setFilter(btn.getAttribute('data-filter'));
		});
	});
	sumChips.forEach(function (btn) {
		btn.addEventListener('click', function () {
			setFilter(btn.getAttribute('data-filter'));
		});
	});
	if (input) {
		input.addEventListener('input', function () {
			q = String(input.value || '').trim().toLowerCase().replace(/^#/, '');
			apply();
		});
	}

	root.querySelectorAll('.csjm-row').forEach(function (row) {
		row.addEventListener('click', function (e) {
			if (e.target.closest('button')) return;
			row.classList.add('is-flash');
			setTimeout(function () { row.classList.remove('is-flash'); }, 450);
		});
	});
})();
</script>
<?php
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_admin.php';
