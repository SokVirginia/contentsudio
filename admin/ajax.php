<?php
define('NO_KEEP_STATISTIC', true);
define('NO_AGENT_STATISTIC', true);
define('NO_AGENT_CHECK', true);
define('DisableEventsCheck', true);

require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_before.php';

use Bitrix\Main\Loader;
use Bitrix\Main\Web\Json;
use Sok\ContentStudio\Service\AiHttpClient;
use Sok\ContentStudio\Service\ApplyService;
use Sok\ContentStudio\Service\BillingService;
use Sok\ContentStudio\Service\CatalogApi;
use Sok\ContentStudio\Service\Config;
use Sok\ContentStudio\Service\FieldCatalog;
use Sok\ContentStudio\Service\JobService;
use Sok\ContentStudio\Service\PromptTemplates;

header('Content-Type: application/json; charset=UTF-8');

function sokCsJson($data, int $code = 200): void
{
	while (ob_get_level()) {
		ob_end_clean();
	}
	if (is_array($data) && !empty($data['ok']) && !isset($data['wallet']) && class_exists(BillingService::class)) {
		$data['wallet'] = BillingService::getWalletState();
	}
	http_response_code($code);
	header('Content-Type: application/json; charset=UTF-8');
	echo Json::encode($data, JSON_UNESCAPED_UNICODE);
	\CMain::FinalActions();
	die();
}

function sokCsError(string $message, int $code = 400): void
{
	sokCsJson(['ok' => false, 'error' => $message], $code);
}

global $APPLICATION, $USER;

if (!$USER->IsAuthorized()) {
	sokCsError('Unauthorized', 401);
}

$moduleId = 'sok.contentstudio';
if ($APPLICATION->GetGroupRight($moduleId) < 'R') {
	sokCsError('Access denied', 403);
}

if (!check_bitrix_sessid()) {
	sokCsError('Invalid sessid', 403);
}

if (!Loader::includeModule($moduleId) || !Loader::includeModule('iblock')) {
	sokCsError('Module not loaded', 500);
}

$action = (string)($_REQUEST['action'] ?? '');
$input = [];
$raw = file_get_contents('php://input');
if ($raw) {
	$decoded = json_decode($raw, true);
	if (is_array($decoded)) {
		$input = $decoded;
	}
}
$input = array_merge($_REQUEST, $input);

try {
	switch ($action) {
		case 'sources':
			sokCsJson(['ok' => true, 'sources' => CatalogApi::getSources()]);

		case 'sections':
			$iblockId = (int)($input['iblock_id'] ?? 0);
			sokCsJson(['ok' => true, 'sections' => CatalogApi::getSections($iblockId)]);

		case 'products':
			$iblockId = (int)($input['iblock_id'] ?? 0);
			sokCsJson(['ok' => true, 'data' => CatalogApi::getProducts($iblockId, $input)]);

		case 'product_ids':
			$iblockId = (int)($input['iblock_id'] ?? 0);
			$selectMax = Config::getLimitSelectMax();
			$input['page'] = 1;
			$input['page_size'] = min($selectMax, max(1, (int)($input['page_size'] ?? $selectMax)));
			sokCsJson(['ok' => true, 'data' => CatalogApi::listElementIds($iblockId, $input)]);

		case 'section_list':
			$iblockId = (int)($input['iblock_id'] ?? 0);
			sokCsJson(['ok' => true, 'data' => CatalogApi::getSectionList($iblockId, $input)]);

		case 'section_ids':
			$iblockId = (int)($input['iblock_id'] ?? 0);
			$selectMax = Config::getLimitSelectMax();
			$input['page'] = 1;
			$input['page_size'] = min($selectMax, max(1, (int)($input['page_size'] ?? $selectMax)));
			sokCsJson(['ok' => true, 'data' => CatalogApi::listSectionIds($iblockId, $input)]);

		case 'section_scope_count':
			$iblockId = (int)($input['iblock_id'] ?? 0);
			$ids = array_values(array_unique(array_filter(array_map('intval', (array)($input['ids'] ?? [])))));
			$include = !empty($input['include_subsections'])
				&& $input['include_subsections'] !== 'N'
				&& $input['include_subsections'] !== '0'
				&& $input['include_subsections'] !== false;
			$count = CatalogApi::countSectionScope($iblockId, $ids, $include);
			sokCsJson(['ok' => true] + $count);

		case 'test_single':
			$iblockId = (int)($input['iblock_id'] ?? 0);
			$elementId = (int)($input['element_id'] ?? 0);
			$entityType = JobService::normalizeEntityType((string)($input['entity_type'] ?? 'elements'));
			$targets = [
				'title' => (string)($input['title'] ?? ''),
				'prompt' => (string)($input['prompt'] ?? ''),
				'entity_type' => $entityType,
				'fields' => $input['fields'] ?? null,
				'properties' => $input['properties'] ?? null,
				'images' => $input['images'] ?? null,
				'options' => is_array($input['options'] ?? null) ? $input['options'] : [],
			];
			$result = JobService::testSingle($iblockId, $elementId, $targets);
			sokCsJson(['ok' => true, 'test' => $result]);

		case 'jobs':
			$iblockId = (int)($input['iblock_id'] ?? 0);
			sokCsJson([
				'ok' => true,
				'jobs' => JobService::listJobs($iblockId, 50),
			]);

		case 'preview_scope':
			$iblockId = (int)($input['iblock_id'] ?? 0);
			$entityType = JobService::normalizeEntityType((string)($input['entity_type'] ?? 'elements'));
			$targets = [
				'title' => (string)($input['title'] ?? ''),
				'prompt' => (string)($input['prompt'] ?? ''),
				'entity_type' => $entityType,
				'fields' => $input['fields'] ?? null,
				'properties' => $input['properties'] ?? null,
				'images' => $input['images'] ?? null,
				'seo' => $input['seo'] ?? null,
				'options' => is_array($input['options'] ?? null) ? $input['options'] : [],
			];
			$ids = $entityType === 'sections'
				? CatalogApi::resolveSectionIds($iblockId, $input)
				: CatalogApi::resolveElementIds($iblockId, $input);
			$analysis = JobService::analyzeScope($iblockId, $ids, $targets);
			$estimate = BillingService::estimateFromAnalysis($analysis);
			$excluded = is_array($analysis['excluded'] ?? null) ? $analysis['excluded'] : [];
			$imageCount = 0;
			foreach ((array)($analysis['image_groups'] ?? []) as $group) {
				$imageCount += max(0, (int)($group['count'] ?? 0));
			}
			// UI нужен только count + короткий список; полный included[] на 5k+ раздувает ответ.
			sokCsJson([
				'ok' => true,
				'selected' => count($ids),
				'included' => [],
				'excluded' => array_slice($excluded, 0, 100),
				'included_count' => count($analysis['included'] ?? []),
				'excluded_count' => count($excluded),
				'work_text_count' => (int)($analysis['text_count'] ?? 0),
				'work_image_count' => $imageCount,
				'estimate' => $estimate,
				'entity_type' => $entityType,
			]);

		case 'preview_ai_request':
			$iblockId = (int)($input['iblock_id'] ?? 0);
			$elementId = (int)($input['element_id'] ?? 0);
			$entityType = JobService::normalizeEntityType((string)($input['entity_type'] ?? 'elements'));
			$targets = [
				'title' => (string)($input['title'] ?? ''),
				'prompt' => (string)($input['prompt'] ?? ''),
				'entity_type' => $entityType,
				'fields' => $input['fields'] ?? null,
				'properties' => $input['properties'] ?? null,
				'images' => $input['images'] ?? null,
				'seo' => $input['seo'] ?? null,
				'options' => is_array($input['options'] ?? null) ? $input['options'] : [],
			];
			$preview = JobService::previewAiRequest($iblockId, $elementId, $targets);
			sokCsJson(['ok' => true, 'preview' => $preview]);

		case 'save_job':
			if ($APPLICATION->GetGroupRight($moduleId) < 'W') {
				sokCsError('Write access required', 403);
			}
			$iblockId = (int)($input['iblock_id'] ?? 0);
			$jobId = (int)($input['job_id'] ?? 0);
			$entityType = JobService::normalizeEntityType((string)($input['entity_type'] ?? 'elements'));
			$targets = [
				'title' => (string)($input['title'] ?? ''),
				'prompt' => (string)($input['prompt'] ?? ''),
				'entity_type' => $entityType,
				'fields' => $input['fields'] ?? null,
				'properties' => $input['properties'] ?? null,
				'images' => $input['images'] ?? null,
				'options' => is_array($input['options'] ?? null) ? $input['options'] : [],
				'targets' => (array)($input['targets'] ?? []),
			];
			if (
				$targets['fields'] === null
				&& $targets['properties'] === null
				&& $targets['images'] === null
				&& !empty($input['targets'])
			) {
				$targets = array_merge($targets, (array)$input['targets']);
				$targets['entity_type'] = $entityType;
			}
			$ids = $entityType === 'sections'
				? CatalogApi::resolveSectionIds($iblockId, $input)
				: CatalogApi::resolveElementIds($iblockId, $input);
			$result = JobService::saveJob(
				$iblockId,
				$ids,
				$targets,
				(int)$USER->GetID(),
				$jobId,
				Config::getDefaultProcessor(),
				$entityType
			);
			sokCsJson(['ok' => true] + $result);

		case 'start_job':
			if ($APPLICATION->GetGroupRight($moduleId) < 'W') {
				sokCsError('Write access required', 403);
			}
			$jobId = (int)($input['job_id'] ?? 0);
			$bgOnly = !empty($input['background_only']);
			$startOpts = [];
			if (!empty($input['trial_first'])) {
				$startOpts['trial_first'] = true;
			}
			if (!empty($input['continue_after_trial'])) {
				$startOpts['continue_after_trial'] = true;
			}
			$result = JobService::startJob($jobId, $bgOnly, $startOpts);
			sokCsJson(['ok' => true] + $result);

		case 'add_elements':
			if ($APPLICATION->GetGroupRight($moduleId) < 'W') {
				sokCsError('Write access required', 403);
			}
			$jobId = (int)($input['job_id'] ?? 0);
			$job = JobService::getJob($jobId);
			if (!$job) {
				sokCsError('Job not found', 404);
			}
			$iblockId = (int)$job['IBLOCK_ID'];
			$jobEntity = JobService::parseScope(is_array($job['SCOPE'] ?? null) ? $job['SCOPE'] : []);
			$ids = $jobEntity['entity_type'] === 'sections'
				? CatalogApi::resolveSectionIds($iblockId, $input)
				: CatalogApi::resolveElementIds($iblockId, $input);
			$result = JobService::addElementsToDraft($jobId, $ids);
			sokCsJson(['ok' => true] + $result);

		case 'create_job':
			if ($APPLICATION->GetGroupRight($moduleId) < 'W') {
				sokCsError('Write access required', 403);
			}
			$iblockId = (int)($input['iblock_id'] ?? 0);
			$targets = [
				'title' => (string)($input['title'] ?? ''),
				'prompt' => (string)($input['prompt'] ?? ''),
				'fields' => $input['fields'] ?? null,
				'properties' => $input['properties'] ?? null,
				'images' => $input['images'] ?? null,
				'options' => is_array($input['options'] ?? null) ? $input['options'] : [],
				'targets' => (array)($input['targets'] ?? []),
			];
			if (
				$targets['fields'] === null
				&& $targets['properties'] === null
				&& $targets['images'] === null
				&& !empty($input['targets'])
			) {
				$targets = array_merge($targets, (array)$input['targets']);
			}
			$ids = CatalogApi::resolveElementIds($iblockId, $input);
			$bgOnly = !empty($input['background_only']);
			$result = JobService::createAndRun(
				$iblockId,
				$ids,
				$targets,
				(int)$USER->GetID(),
				Config::getDefaultProcessor(),
				$bgOnly
			);
			sokCsJson(['ok' => true] + $result);

		case 'process_batch':
			if ($APPLICATION->GetGroupRight($moduleId) < 'W') {
				sokCsError('Write access required', 403);
			}
			$jobId = (int)($input['job_id'] ?? 0);
			$limit = (int)($input['limit'] ?? 10);
			$result = JobService::processBatch($jobId, $limit);
			sokCsJson(['ok' => true] + $result);

		case 'stop_job':
			if ($APPLICATION->GetGroupRight($moduleId) < 'W') {
				sokCsError('Write access required', 403);
			}
			$jobId = (int)($input['job_id'] ?? 0);
			$result = JobService::stopJob($jobId);
			sokCsJson(['ok' => true] + $result);

		case 'resume_job':
			if ($APPLICATION->GetGroupRight($moduleId) < 'W') {
				sokCsError('Write access required', 403);
			}
			$jobId = (int)($input['job_id'] ?? 0);
			$result = JobService::resumeJob($jobId);
			sokCsJson(['ok' => true] + $result);

		case 'rerun':
			if ($APPLICATION->GetGroupRight($moduleId) < 'W') {
				sokCsError('Write access required', 403);
			}
			$jobId = (int)($input['job_id'] ?? 0);
			$itemIds = is_array($input['item_ids'] ?? null) ? $input['item_ids'] : [];
			$newPrompt = array_key_exists('prompt', $input) ? (string)$input['prompt'] : null;
			$newOptions = is_array($input['options'] ?? null) ? $input['options'] : null;
			$result = JobService::rerunItems($jobId, $itemIds, $newPrompt, $newOptions);
			sokCsJson(['ok' => true] + $result);

		case 'reset_to_draft':
			if ($APPLICATION->GetGroupRight($moduleId) < 'W') {
				sokCsError('Write access required', 403);
			}
			$jobId = (int)($input['job_id'] ?? 0);
			$result = JobService::resetJobToDraft($jobId);
			sokCsJson(['ok' => true] + $result);

		case 'delete_job':
			if ($APPLICATION->GetGroupRight($moduleId) < 'W') {
				sokCsError('Write access required', 403);
			}
			$jobId = (int)($input['job_id'] ?? 0);
			$result = JobService::deleteJob($jobId);
			sokCsJson(['ok' => true] + $result);

		case 'fork_to_draft':
			if ($APPLICATION->GetGroupRight($moduleId) < 'W') {
				sokCsError('Write access required', 403);
			}
			$jobId = (int)($input['job_id'] ?? 0);
			$itemIds = is_array($input['item_ids'] ?? null) ? $input['item_ids'] : [];
			$elementIds = is_array($input['element_ids'] ?? null) ? $input['element_ids'] : [];
			$removeFromSource = !empty($input['remove_from_source']);
			$result = JobService::forkJobToDraft($jobId, $itemIds, $elementIds, (int)$USER->GetID(), $removeFromSource);
			sokCsJson(['ok' => true] + $result);

		case 'save_item':
			if ($APPLICATION->GetGroupRight($moduleId) < 'W') {
				sokCsError('Write access required', 403);
			}
			$jobId = (int)($input['job_id'] ?? 0);
			$itemId = (int)($input['item_id'] ?? 0);
			$fields = is_array($input['fields'] ?? null) ? $input['fields'] : [];
			$properties = is_array($input['properties'] ?? null) ? $input['properties'] : [];
			$seo = is_array($input['seo'] ?? null) ? $input['seo'] : [];
			$disabled = is_array($input['disabled'] ?? null) ? $input['disabled'] : null;
			$result = ApplyService::saveItemDraft($jobId, $itemId, $fields, $properties, $disabled, $seo);
			sokCsJson(['ok' => true, 'item' => $result]);

		case 'job':
			$jobId = (int)($input['job_id'] ?? 0);
			$job = JobService::getJob($jobId);
			if (!$job) {
				sokCsError('Job not found', 404);
			}
			$items = JobService::getItems($jobId);
			$parsedScope = JobService::parseScope(is_array($job['SCOPE'] ?? null) ? $job['SCOPE'] : []);
			sokCsJson([
				'ok' => true,
				'job' => [
					'id' => (int)$job['ID'],
					'status' => $job['STATUS'],
					'processor' => $job['PROCESSOR'],
					'iblock_id' => (int)$job['IBLOCK_ID'],
					'entity_type' => $parsedScope['entity_type'],
					'targets' => $job['TARGETS'],
					'title' => (string)($job['TARGETS']['title'] ?? ''),
					'prompt' => (string)($job['TARGETS']['prompt'] ?? ''),
					'options' => (array)($job['TARGETS']['options'] ?? []),
					'scope' => $job['SCOPE'],
					'date_create' => (string)$job['DATE_CREATE'],
					'stats' => JobService::getJobStats($jobId),
					'job_billing' => BillingService::getJobBilling($jobId),
				],
				'items' => array_map(static function ($item) {
					$afterImages = $item['AFTER']['images'] ?? [];
					foreach ($afterImages as $k => $img) {
						if (!empty($img['tmp'])) {
							$afterImages[$k]['src'] = $img['tmp'];
						}
					}
					if (!empty($item['AFTER']['images'])) {
						$item['AFTER']['images'] = $afterImages;
					}
					return [
						'id' => (int)$item['ID'],
						'element_id' => (int)$item['ELEMENT_ID'],
						'status' => $item['STATUS'],
						'before' => $item['BEFORE'],
						'after' => $item['AFTER'],
						'cost_rub' => isset($item['AFTER']['_cost_rub']) ? (float)$item['AFTER']['_cost_rub'] : 0.0,
						'disabled' => is_array($item['AFTER']['_disabled'] ?? null)
							? array_values($item['AFTER']['_disabled'])
							: [],
						'error' => (string)$item['ERROR_MESSAGE'],
						'name' => (string)($item['BEFORE']['fields']['NAME'] ?? ('#' . $item['ELEMENT_ID'])),
					];
				}, $items),
			]);

		case 'apply':
			if ($APPLICATION->GetGroupRight($moduleId) < 'W') {
				sokCsError('Write access required', 403);
			}
			$jobId = (int)($input['job_id'] ?? 0);
			$itemIds = (array)($input['item_ids'] ?? []);
			$disabledByItem = is_array($input['disabled_by_item'] ?? null) ? $input['disabled_by_item'] : [];
			$result = ApplyService::applyItems($jobId, $itemIds, $disabledByItem);
			sokCsJson(['ok' => true] + $result);

		case 'reject':
			if ($APPLICATION->GetGroupRight($moduleId) < 'W') {
				sokCsError('Write access required', 403);
			}
			$jobId = (int)($input['job_id'] ?? 0);
			$itemIds = (array)($input['item_ids'] ?? []);
			$result = ApplyService::rejectItems($jobId, $itemIds);
			sokCsJson(['ok' => true] + $result);

		case 'rollback':
			if ($APPLICATION->GetGroupRight($moduleId) < 'W') {
				sokCsError('Write access required', 403);
			}
			$jobId = (int)($input['job_id'] ?? 0);
			$itemIds = (array)($input['item_ids'] ?? []);
			$result = ApplyService::rollbackItems($jobId, $itemIds);
			sokCsJson(['ok' => true] + $result);

		case 'config':
			sokCsJson([
				'ok' => true,
				'config' => [
					'iblock_ids' => Config::getIblockIds(),
					'allowed_fields' => Config::getAllowedFields(),
					'default_fields' => Config::getDefaultFields(),
					'allowed_properties' => Config::getAllowedProperties(),
					'allowed_images' => Config::getAllowedImages(),
					'default_images' => Config::getDefaultImages(),
					'default_options' => FieldCatalog::defaultOptions(),
					'default_processor' => Config::getDefaultProcessor(),
					'default_text_model' => Config::getDefaultTextModel(),
					'default_image_model' => Config::getDefaultImageModel(),
					'models' => AiHttpClient::getModels(false),
					'wallet' => BillingService::getWalletState(),
					'presets' => array_values(Config::getModelPresets()),
					'tariffs' => Config::getModelTariffs(),
					'limits' => [
						'brief_chars' => Config::getLimitBriefChars(),
						'hint_chars' => Config::getLimitHintChars(),
						'field_chars' => Config::getLimitFieldChars(),
						'product_context_chars' => Config::getLimitProductContextChars(),
						'select_max' => Config::getLimitSelectMax(),
					],
					'prompt_eval_enabled' => false,
					'stub_template' => Config::getStubPreviewTemplate(),
					'sessid' => bitrix_sessid(),
				],
			]);

		case 'wallet_history':
			sokCsJson([
				'ok' => true,
				'history' => BillingService::getHistory(max(1, min(100, (int)($input['limit'] ?? 40)))),
				'wallet' => BillingService::getWalletState(),
			]);

		case 'models':
			$force = !empty($input['force']);
			$overrides = [];
			if (!empty($input['api_key'])) {
				$overrides['api_key'] = (string)$input['api_key'];
			}
			if (array_key_exists('proxy', $input)) {
				$overrides['proxy'] = (string)$input['proxy'];
			}
			$models = AiHttpClient::getModels($force, $overrides);
			sokCsJson([
				'ok' => true,
				'models' => $models,
			]);

		case 'fields':
			$iblockId = (int)($input['iblock_id'] ?? 0);
			if ($iblockId <= 0 || !Config::isIblockAllowed($iblockId)) {
				sokCsError('Iblock is not allowed', 400);
			}
			$entityType = JobService::normalizeEntityType((string)($input['entity_type'] ?? 'elements'));
			$catalog = $entityType === 'sections'
				? FieldCatalog::getSectionCatalog($iblockId)
				: FieldCatalog::getCatalog($iblockId);
			sokCsJson([
				'ok' => true,
				'entity_type' => $entityType,
				'items' => $catalog['items'],
				'defaults' => $catalog['defaults'],
				'picture_policy' => $catalog['picture_policy'] ?? (
					$entityType === 'sections'
						? [
							'preview_from_detail' => false,
							'update_with_detail' => false,
							'delete_with_detail' => false,
							'scale' => false,
							'width' => 0,
							'height' => 0,
						]
						: FieldCatalog::getPicturePolicy($iblockId)
				),
				'default_options' => FieldCatalog::defaultOptions(),
			]);

		case 'prompt_templates':
			$iblockId = (int)($input['iblock_id'] ?? 0);
			sokCsJson([
				'ok' => true,
				'templates' => PromptTemplates::listAll(),
				'placeholders' => $iblockId > 0
					? PromptTemplates::placeholdersForIblock($iblockId)
					: [],
			]);

		case 'prompt_template_save':
			if ($APPLICATION->GetGroupRight($moduleId) < 'W') {
				sokCsError('Write access required', 403);
			}
			$saved = PromptTemplates::save([
				'id' => (string)($input['id'] ?? ''),
				'name' => (string)($input['name'] ?? ''),
				'purpose' => (string)($input['purpose'] ?? ''),
				'tags' => is_array($input['tags'] ?? null) ? $input['tags'] : [],
				'body' => (string)($input['body'] ?? ''),
			]);
			sokCsJson(['ok' => true, 'template' => $saved]);

		case 'prompt_template_delete':
			if ($APPLICATION->GetGroupRight($moduleId) < 'W') {
				sokCsError('Write access required', 403);
			}
			$id = (string)($input['id'] ?? '');
			$ok = PromptTemplates::delete($id);
			if (!$ok) {
				sokCsError('Template not found', 404);
			}
			sokCsJson(['ok' => true]);

		default:
			sokCsError('Unknown action', 404);
	}
} catch (\Throwable $e) {
	sokCsError($e->getMessage(), 500);
}
