<?php
namespace Sok\ContentStudio\Service;

use Bitrix\Main\Type\DateTime;
use Sok\ContentStudio\Entity\JobItemTable;
use Sok\ContentStudio\Entity\JobTable;
use Sok\ContentStudio\Processor\OpenAiProcessor;
use Sok\ContentStudio\Processor\ProcessorInterface;
use Sok\ContentStudio\Processor\ScriptStubProcessor;

class JobService
{
	/** Items handled inside the start request. 0 so nginx does not wait on the model. */
	public const IMMEDIATE_BATCH_LIMIT = 0;
	/** One element per worker step, so stop and the trial run are seen before the next item. */
	public const WORKER_BATCH_LIMIT = 1;

	/**
	 * Dry-run generation on a single element/section without saving a Job or writing to Bitrix.
	 */
	public static function testSingle(
		int $iblockId,
		int $elementId,
		array $targets,
		string $processorCode = ''
	): array {
		if ($processorCode === '') {
			$processorCode = Config::getDefaultProcessor();
		}
		$entityType = self::normalizeEntityType((string)($targets['entity_type'] ?? 'elements'));
		if ($iblockId <= 0 || $elementId <= 0) {
			throw new \InvalidArgumentException(
				$entityType === 'sections'
					? 'Укажите инфоблок и раздел для теста'
					: 'Укажите инфоблок и элемент для теста'
			);
		}
		if (!Config::isIblockAllowed($iblockId)) {
			throw new \InvalidArgumentException('Инфоблок не разрешён в настройках Контент-студии');
		}

		$targets['entity_type'] = $entityType;
		$targets = self::normalizeTargets($targets, $iblockId, $entityType);
		if (
			empty($targets['fields'])
			&& empty($targets['properties'])
			&& empty($targets['images'])
			&& empty($targets['seo'])
		) {
			throw new \InvalidArgumentException('Выберите хотя бы одно поле для теста');
		}

		$before = $entityType === 'sections'
			? SnapshotService::captureSection(
				$iblockId,
				$elementId,
				$targets['properties'] ?? [],
				$targets['images'] ?? []
			)
			: SnapshotService::capture(
				$iblockId,
				$elementId,
				$targets['properties'] ?? [],
				$targets['images'] ?? []
			);
		if (!$before) {
			throw new \RuntimeException(
				($entityType === 'sections' ? 'Раздел #' : 'Элемент #') . $elementId . ' не найден'
			);
		}

		$processor = self::resolveProcessor($processorCode);
		$startedAt = microtime(true);
		$out = $processor->process($before, $targets, [
			'iblock_id' => $iblockId,
			'element_id' => $elementId,
			'entity_type' => $entityType,
			'name' => $before['fields']['NAME'] ?? '',
			'prompt' => $targets['prompt'] ?? '',
			'options' => $targets['options'] ?? [],
		]);
		$durationMs = (int)round((microtime(true) - $startedAt) * 1000);

		$after = (array)($out['after'] ?? []);
		if (!empty($after['images']) && is_array($after['images'])) {
			foreach ($after['images'] as $k => $img) {
				if (!empty($img['tmp'])) {
					$after['images'][$k]['src'] = $img['tmp'];
				}
			}
		}

		$status = (string)($out['status'] ?? 'ready');
		$usage = is_array($out['usage'] ?? null) ? $out['usage'] : [
			'text_calls' => (!empty($after['fields']) || !empty($after['properties']) || !empty($after['seo'])) ? 1 : 0,
			'images_generated' => !empty($after['images']) ? 1 : 0,
		];
		$costRub = ($status === 'ready') ? BillingService::chargeSingleTest($usage) : 0.0;

		return [
			'element_id' => $elementId,
			'entity_type' => $entityType,
			'name' => (string)($before['fields']['NAME'] ?? ('#' . $elementId)),
			'status' => $status,
			'duration_ms' => $durationMs,
			'processor' => $processorCode,
			'cost_rub' => $costRub,
			'targets' => $targets,
			'before' => $before,
			'after' => $after,
			'error' => (string)($out['error'] ?? ''),
		];
	}

	/**
	 * Split selection into processable vs already-filled (when only_empty).
	 *
	 * @param int[] $elementIds
	 * @return array{included:int[],excluded:list<array{id:int,name:string,reason:string}>}
	 */
	public static function classifyScope(int $iblockId, array $elementIds, array $targets): array
	{
		$analysis = self::analyzeScope($iblockId, $elementIds, $targets);
		return [
			'included' => $analysis['included'],
			'excluded' => $analysis['excluded'],
		];
	}

	/**
	 * Один проход по ID: included/excluded + счётчики для компактного прогноза.
	 *
	 * @return array{
	 *   included:int[],
	 *   excluded:list<array{id:int,name:string,reason:string}>,
	 *   text_count:int,
	 *   image_groups:array<string,array{quality:string,size:string,count:int}>,
	 *   sample_before:?array,
	 *   field_list:string[],
	 *   prop_list:string[],
	 *   seo_list:string[],
	 *   options:array,
	 *   main_prompt:string,
	 *   entity_type:string
	 * }
	 */
	public static function analyzeScope(int $iblockId, array $elementIds, array $targets): array
	{
		$entityType = self::normalizeEntityType(
			(string)($targets['entity_type'] ?? ($targets['options']['entity_type'] ?? 'elements'))
		);
		$targets = self::normalizeTargets($targets, $iblockId, $entityType);
		$elementIds = array_values(array_unique(array_filter(array_map('intval', $elementIds))));
		$onlyEmpty = !empty($targets['options']['only_empty']);
		$options = is_array($targets['options'] ?? null) ? $targets['options'] : [];
		$fieldList = array_values(array_map('strval', (array)($targets['fields'] ?? [])));
		$propList = array_values(array_map('strval', (array)($targets['properties'] ?? [])));
		$imageList = array_values(array_map('strval', (array)($targets['images'] ?? [])));
		$seoList = array_values(array_map('strval', (array)($targets['seo'] ?? [])));
		$hasTextOrProps = $fieldList || $propList || $seoList;
		$hasImages = (bool)$imageList;
		$modelImage = trim((string)($options['model_image'] ?? Config::getDefaultImageModel())) ?: Config::getDefaultImageModel();
		$loadSeo = (bool)$seoList;
		$snapOpts = ['load_seo' => $loadSeo];

		$included = [];
		$excluded = [];
		$textCount = 0;
		$imageGroups = [];
		$sampleBefore = null;

		$addImageCalls = static function (array $codes) use (&$imageGroups, $options, $modelImage): void {
			foreach (BillingService::forecastImageCalls($codes, $options, $modelImage) as $call) {
				$size = (string)($call['size'] ?? '1024x1024');
				$quality = (string)($call['quality'] ?? 'medium');
				$key = $quality . '|' . $size;
				if (!isset($imageGroups[$key])) {
					$imageGroups[$key] = ['quality' => $quality, 'size' => $size, 'count' => 0];
				}
				$imageGroups[$key]['count']++;
			}
		};

		if (!$onlyEmpty) {
			$included = $elementIds;
			$n = count($elementIds);
			if ($hasTextOrProps) {
				$textCount = $n;
			}
			if ($hasImages && $n > 0) {
				foreach (BillingService::forecastImageCalls($imageList, $options, $modelImage) as $call) {
					$size = (string)($call['size'] ?? '1024x1024');
					$quality = (string)($call['quality'] ?? 'medium');
					$key = $quality . '|' . $size;
					if (!isset($imageGroups[$key])) {
						$imageGroups[$key] = [
							'quality' => $quality,
							'size' => $size,
							'count' => 0,
						];
					}
					$imageGroups[$key]['count'] += $n;
				}
			}
			if ($elementIds) {
				$firstId = (int)$elementIds[0];
				$sampleBefore = $entityType === 'sections'
					? SnapshotService::captureSection($iblockId, $firstId, $propList, $imageList)
					: SnapshotService::capture($iblockId, $firstId, $propList, $imageList, $snapOpts);
			}
		} else {
			// SEO templates нельзя надёжно батчить — оставляем поэлементный capture.
			$useBatch = !$seoList;
			$peekMap = [];
			if ($useBatch) {
				$peekMap = $entityType === 'sections'
					? SnapshotService::batchPeekSections($iblockId, $elementIds, $fieldList, $propList, $imageList)
					: SnapshotService::batchPeekElements($iblockId, $elementIds, $fieldList, $propList, $imageList);
			}

			foreach ($elementIds as $elementId) {
				if ($useBatch) {
					$before = $peekMap[$elementId] ?? null;
				} else {
					$before = $entityType === 'sections'
						? SnapshotService::captureSection($iblockId, $elementId, $propList, $imageList)
						: SnapshotService::capture($iblockId, $elementId, $propList, $imageList, $snapOpts);
				}
				$name = $before
					? (string)($before['fields']['NAME'] ?? ('#' . $elementId))
					: ('#' . $elementId);

				if (!$before) {
					$included[] = $elementId;
					if ($hasTextOrProps) {
						$textCount++;
					}
					if ($hasImages) {
						$addImageCalls($imageList);
					}
					continue;
				}

				if (!self::hasEmptyTarget($before, $targets)) {
					$excluded[] = [
						'id' => $elementId,
						'name' => $name,
						'reason' => 'already_filled',
					];
					continue;
				}

				$included[] = $elementId;

				$fieldsForItem = [];
				foreach ($fieldList as $code) {
					if (trim((string)($before['fields'][$code] ?? '')) === '') {
						$fieldsForItem[] = $code;
					}
				}
				$propsForItem = [];
				foreach ($propList as $code) {
					$val = $before['properties'][$code] ?? '';
					if (trim(is_scalar($val) ? (string)$val : '') === '') {
						$propsForItem[] = $code;
					}
				}
				$seoForItem = [];
				foreach ($seoList as $code) {
					if (trim((string)($before['seo'][$code] ?? '')) === '') {
						$seoForItem[] = $code;
					}
				}
				$imagesForItem = [];
				$imageModes = is_array($options['images']['modes'] ?? null) ? $options['images']['modes'] : [];
				foreach ($imageList as $code) {
					$editMode = ((string)($imageModes[(string)$code] ?? 'new') === 'edit');
					$img = $before['images'][$code] ?? null;
					$has = is_array($img) && (!empty($img['id']) || !empty($img['src']) || !empty($img['tmp']));
					if ($editMode) {
						if ($has) {
							$imagesForItem[] = $code;
						}
						continue;
					}
					if (!$has) {
						$imagesForItem[] = $code;
					}
				}

				$needText = $fieldsForItem || $propsForItem || $seoForItem;
				$needImage = (bool)$imagesForItem;
				if ($needText) {
					$textCount++;
					if ($sampleBefore === null) {
						$sampleBefore = $before;
					}
				}
				if ($needImage) {
					$addImageCalls($imagesForItem);
				}
			}
		}

		if ($sampleBefore === null && $included && $hasTextOrProps) {
			$firstId = (int)$included[0];
			$sampleBefore = $entityType === 'sections'
				? SnapshotService::captureSection($iblockId, $firstId, $propList, $imageList)
				: SnapshotService::capture($iblockId, $firstId, $propList, $imageList, $snapOpts);
		}

		return [
			'included' => $included,
			'excluded' => $excluded,
			'text_count' => $textCount,
			'image_groups' => $imageGroups,
			'sample_before' => $sampleBefore,
			'field_list' => $fieldList,
			'prop_list' => $propList,
			'seo_list' => $seoList,
			'options' => $options,
			'main_prompt' => (string)($targets['prompt'] ?? ''),
			'entity_type' => $entityType,
		];
	}

	public static function normalizeEntityType(string $type): string
	{
		return $type === 'sections' ? 'sections' : 'elements';
	}

	/**
	 * @param int[] $ids
	 */
	public static function encodeScopeJson(string $entityType, array $ids): string
	{
		$entityType = self::normalizeEntityType($entityType);
		$ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
		if ($entityType === 'sections') {
			return json_encode([
				'entity_type' => 'sections',
				'section_ids' => $ids,
				'element_ids' => [],
			], JSON_UNESCAPED_UNICODE);
		}
		return json_encode([
			'entity_type' => 'elements',
			'element_ids' => $ids,
			'section_ids' => [],
		], JSON_UNESCAPED_UNICODE);
	}

	/**
	 * @param array $scope
	 * @return array{entity_type: string, ids: int[]}
	 */
	public static function parseScope(array $scope): array
	{
		$entityType = self::normalizeEntityType((string)($scope['entity_type'] ?? 'elements'));
		if ($entityType === 'sections') {
			$ids = $scope['section_ids'] ?? $scope['element_ids'] ?? [];
		} else {
			$ids = $scope['element_ids'] ?? [];
		}
		return [
			'entity_type' => $entityType,
			'ids' => array_values(array_unique(array_filter(array_map('intval', (array)$ids)))),
		];
	}

	/**
	 * True if at least one selected target field/property/image is empty.
	 */
	public static function hasEmptyTarget(array $before, array $targets): bool
	{
		foreach ((array)($targets['fields'] ?? []) as $code) {
			$code = (string)$code;
			if ($code === '') {
				continue;
			}
			$current = trim((string)($before['fields'][$code] ?? ''));
			if ($current === '') {
				return true;
			}
		}
		foreach ((array)($targets['properties'] ?? []) as $code) {
			$code = (string)$code;
			if ($code === '') {
				continue;
			}
			$current = trim((string)($before['properties'][$code] ?? ''));
			if ($current === '') {
				return true;
			}
		}
		foreach ((array)($targets['images'] ?? []) as $code) {
			$code = (string)$code;
			if ($code === '') {
				continue;
			}
			$img = $before['images'][$code] ?? null;
			$hasImage = is_array($img) && (
				!empty($img['id']) || !empty($img['src']) || !empty($img['tmp'])
			);
			if (!$hasImage) {
				return true;
			}
		}
		foreach ((array)($targets['seo'] ?? []) as $code) {
			$code = (string)$code;
			if ($code === '') {
				continue;
			}
			$current = trim((string)($before['seo'][$code] ?? ''));
			if ($current === '') {
				return true;
			}
		}
		// No targets at all → treat as empty (caller should validate targets earlier).
		$any = !empty($targets['fields'])
			|| !empty($targets['properties'])
			|| !empty($targets['images'])
			|| !empty($targets['seo']);
		return !$any;
	}

	/**
	 * Create or update a draft job (no generation).
	 *
	 * @param int[] $elementIds entity ids (elements or sections depending on entity_type)
	 */
	public static function saveJob(
		int $iblockId,
		array $elementIds,
		array $targets,
		int $userId,
		int $jobId = 0,
		string $processorCode = '',
		string $entityType = 'elements'
	): array {
		if ($processorCode === '') {
			$processorCode = Config::getDefaultProcessor();
		}
		$entityType = self::normalizeEntityType(
			(string)($targets['entity_type'] ?? $entityType)
		);
		$elementIds = array_values(array_unique(array_filter(array_map('intval', $elementIds))));
		if ($iblockId <= 0 || empty($elementIds)) {
			throw new \InvalidArgumentException(
				$entityType === 'sections'
					? 'Укажите инфоблок и разделы'
					: 'Укажите инфоблок и элементы'
			);
		}
		$selectMax = Config::getLimitSelectMax();
		if (count($elementIds) > $selectMax) {
			throw new \InvalidArgumentException(
				'В одном задании можно обработать не больше ' . $selectMax . ' '
				. ($entityType === 'sections' ? 'разделов' : 'элементов')
			);
		}
		if (!Config::isIblockAllowed($iblockId)) {
			throw new \InvalidArgumentException('Инфоблок не разрешён в настройках Контент-студии');
		}

		$targets['entity_type'] = $entityType;
		$targets = self::normalizeTargets($targets, $iblockId, $entityType);
		if (
			empty($targets['fields'])
			&& empty($targets['properties'])
			&& empty($targets['images'])
			&& empty($targets['seo'])
		) {
			throw new \InvalidArgumentException('Выберите хотя бы одно поле');
		}

		$classified = self::classifyScope($iblockId, $elementIds, $targets);
		$scopeJson = self::encodeScopeJson($entityType, $elementIds);

		if ($jobId > 0) {
			$job = self::getJob($jobId);
			if (!$job) {
				throw new \RuntimeException('Job not found');
			}
			$st = (string)$job['STATUS'];
			if ($st !== 'draft') {
				throw new \RuntimeException('Параметры можно менять только у черновика');
			}
			JobTable::update($jobId, [
				'IBLOCK_ID' => $iblockId,
				'PROCESSOR' => $processorCode,
				'SCOPE_JSON' => $scopeJson,
				'TARGETS_JSON' => json_encode($targets, JSON_UNESCAPED_UNICODE),
				'DATE_UPDATE' => new DateTime(),
			]);
			self::replaceJobItems($jobId, $iblockId, $elementIds, $targets, $classified);
		} else {
			$result = JobTable::add([
				'STATUS' => 'draft',
				'PROCESSOR' => $processorCode,
				'IBLOCK_ID' => $iblockId,
				'SCOPE_JSON' => $scopeJson,
				'TARGETS_JSON' => json_encode($targets, JSON_UNESCAPED_UNICODE),
				'USER_ID' => $userId,
				'DATE_CREATE' => new DateTime(),
				'DATE_UPDATE' => new DateTime(),
			]);
			if (!$result->isSuccess()) {
				throw new \RuntimeException(implode('; ', $result->getErrorMessages()));
			}
			$jobId = (int)$result->getId();
			self::replaceJobItems($jobId, $iblockId, $elementIds, $targets, $classified);
		}

		return [
			'job_id' => $jobId,
			'status' => (string)(self::getJob($jobId)['STATUS'] ?? 'draft'),
			'stats' => self::getJobStats($jobId),
			'included' => $classified['included'],
			'excluded' => $classified['excluded'],
			'entity_type' => $entityType,
		];
	}

	/**
	 * Start a draft/stopped/queued job. At most one job is running globally.
	 *
	 * @param array{trial_first?:bool,continue_after_trial?:bool} $startOpts
	 */
	public static function startJob(int $jobId, bool $backgroundOnly = false, array $startOpts = []): array
	{
		$job = self::getJob($jobId);
		if (!$job) {
			throw new \RuntimeException('Job not found');
		}
		$st = (string)$job['STATUS'];
		if (!in_array($st, ['draft', 'stopped', 'queued', 'ready'], true)) {
			if ($st === 'running') {
				self::wakeWorker();
				return [
					'job_id' => $jobId,
					'status' => 'running',
					'stats' => self::getJobStats($jobId),
					'trial_phase' => self::getTrialPhaseFromJob($job),
				];
			}
			throw new \RuntimeException('Нельзя запустить задание в статусе «' . $st . '»');
		}

		$stats = self::getJobStats($jobId);
		if ($stats['pending'] <= 0) {
			self::setJobTrialPhase($jobId, '');
			BillingService::releaseJobReserve($jobId);
			ApplyService::refreshJobStatus($jobId);
			$job = self::getJob($jobId);
			return [
				'job_id' => $jobId,
				'status' => (string)($job['STATUS'] ?? 'ready'),
				'stats' => self::getJobStats($jobId),
				'job_billing' => BillingService::getJobBilling($jobId),
				'trial_phase' => '',
			];
		}

		$phase = self::getTrialPhaseFromJob($job);
		$quoteLimit = 0;
		if (!empty($startOpts['trial_first'])) {
			self::setJobTrialPhase($jobId, 'running');
			$phase = 'running';
			$quoteLimit = 1;
		} elseif (!empty($startOpts['continue_after_trial']) || $phase === 'awaiting_continue') {
			self::setJobTrialPhase($jobId, '');
			$phase = '';
			$quoteLimit = 0;
		} elseif ($phase === 'running') {
			$quoteLimit = 1;
		}

		$job = self::getJob($jobId);
		BillingService::prepareJobBilling(
			$jobId,
			(int)$job['IBLOCK_ID'],
			(array)$job['TARGETS'],
			$quoteLimit
		);

		$activeId = self::findRunningJobId($jobId);
		if ($activeId > 0) {
			JobTable::update($jobId, [
				'STATUS' => 'queued',
				'DATE_UPDATE' => new DateTime(),
			]);
			self::wakeWorker();
			return [
				'job_id' => $jobId,
				'status' => 'queued',
				'stats' => self::getJobStats($jobId),
				'queued_behind' => $activeId,
				'job_billing' => BillingService::getJobBilling($jobId),
				'trial_phase' => $phase,
			];
		}

		JobTable::update($jobId, [
			'STATUS' => 'running',
			'DATE_UPDATE' => new DateTime(),
		]);

		// Generation runs in a detached CLI worker. This request only quotes balance and marks the job.
		$processed = 0;
		$stats = self::getJobStats($jobId);
		if (!$backgroundOnly && self::IMMEDIATE_BATCH_LIMIT > 0) {
			$batchResult = self::processBatch($jobId, self::IMMEDIATE_BATCH_LIMIT);
			$processed = (int)($batchResult['processed'] ?? 0);
			$stats = $batchResult['stats'];
			$phase = (string)($batchResult['trial_phase'] ?? $phase);
			if (($stats['pending'] ?? 0) <= 0) {
				BillingService::releaseJobReserve($jobId);
				self::promoteNextQueuedJob();
			}
		}
		self::wakeWorker();

		$job = self::getJob($jobId);
		return [
			'job_id' => $jobId,
			'status' => (string)($job['STATUS'] ?? 'running'),
			'stats' => $stats,
			'processed' => $processed,
			'background' => true,
			'job_billing' => BillingService::getJobBilling($jobId),
			'trial_phase' => self::getTrialPhaseFromJob($job),
		];
	}

	/**
	 * Save (create draft) then start — convenience for «Запустить» from wizard.
	 */
	public static function createAndRun(
		int $iblockId,
		array $elementIds,
		array $targets,
		int $userId,
		string $processorCode = '',
		bool $backgroundOnly = false
	): array {
		if ($processorCode === '') {
			$processorCode = Config::getDefaultProcessor();
		}
		$saved = self::saveJob($iblockId, $elementIds, $targets, $userId, 0, $processorCode);
		$started = self::startJob((int)$saved['job_id'], $backgroundOnly);
		return array_merge($saved, $started);
	}

	/**
	 * Add elements to a draft job only.
	 *
	 * @param int[] $elementIds
	 */
	public static function addElementsToDraft(int $jobId, array $elementIds): array
	{
		$job = self::getJob($jobId);
		if (!$job) {
			throw new \RuntimeException('Job not found');
		}
		if ((string)$job['STATUS'] !== 'draft') {
			throw new \RuntimeException('Добавлять элементы можно только в черновик');
		}
		$iblockId = (int)$job['IBLOCK_ID'];
		$targets = (array)$job['TARGETS'];
		$elementIds = array_values(array_unique(array_filter(array_map('intval', $elementIds))));
		if (!$elementIds) {
			return [
				'job_id' => $jobId,
				'stats' => self::getJobStats($jobId),
				'added' => 0,
			];
		}

		$existing = [];
		$res = JobItemTable::getList([
			'filter' => ['JOB_ID' => $jobId],
			'select' => ['ELEMENT_ID'],
		]);
		while ($row = $res->fetch()) {
			$existing[(int)$row['ELEMENT_ID']] = true;
		}

		$newIds = array_values(array_filter($elementIds, static function ($id) use ($existing) {
			return empty($existing[$id]);
		}));
		$selectMax = Config::getLimitSelectMax();
		$wouldTotal = count($existing) + count($newIds);
		if ($wouldTotal > $selectMax) {
			$room = max(0, $selectMax - count($existing));
			if ($room <= 0) {
				throw new \InvalidArgumentException(
					'В задании уже максимум элементов для обработки (' . $selectMax . ')'
				);
			}
			$newIds = array_slice($newIds, 0, $room);
		}
		$classified = self::classifyScope($iblockId, $newIds, $targets);
		$excludedMap = [];
		foreach ($classified['excluded'] as $ex) {
			$excludedMap[(int)$ex['id']] = true;
		}
		$added = 0;
		foreach ($newIds as $elementId) {
			$status = !empty($excludedMap[$elementId]) ? 'excluded' : 'pending';
			JobItemTable::add([
				'JOB_ID' => $jobId,
				'ELEMENT_ID' => $elementId,
				'STATUS' => $status,
				'BEFORE_JSON' => '{}',
				'AFTER_JSON' => '{}',
				'ERROR_MESSAGE' => $status === 'excluded' ? 'already_filled' : '',
			]);
			$added++;
		}

		$scopeIds = array_keys($existing);
		foreach ($newIds as $id) {
			$scopeIds[] = $id;
		}
		$scopeIds = array_values(array_unique($scopeIds));
		$parsed = self::parseScope(is_array($job['SCOPE'] ?? null) ? $job['SCOPE'] : []);
		JobTable::update($jobId, [
			'SCOPE_JSON' => self::encodeScopeJson($parsed['entity_type'], $scopeIds),
			'DATE_UPDATE' => new DateTime(),
		]);

		return [
			'job_id' => $jobId,
			'stats' => self::getJobStats($jobId),
			'added' => $added,
			'excluded' => $classified['excluded'],
		];
	}

	/**
	 * @param array{included:int[],excluded:list<array{id:int,name:string,reason:string}>} $classified
	 * @param int[] $elementIds
	 */
	protected static function replaceJobItems(
		int $jobId,
		int $iblockId,
		array $elementIds,
		array $targets,
		array $classified
	): void {
		$res = JobItemTable::getList(['filter' => ['JOB_ID' => $jobId], 'select' => ['ID']]);
		while ($row = $res->fetch()) {
			JobItemTable::delete((int)$row['ID']);
		}
		$excludedMap = [];
		foreach ($classified['excluded'] as $ex) {
			$excludedMap[(int)$ex['id']] = true;
		}
		foreach ($elementIds as $elementId) {
			$status = !empty($excludedMap[$elementId]) ? 'excluded' : 'pending';
			JobItemTable::add([
				'JOB_ID' => $jobId,
				'ELEMENT_ID' => $elementId,
				'STATUS' => $status,
				'BEFORE_JSON' => '{}',
				'AFTER_JSON' => '{}',
				'ERROR_MESSAGE' => $status === 'excluded' ? 'already_filled' : '',
			]);
		}
	}

	protected static function reclassifyOpenItems(int $jobId, int $iblockId, array $targets): void
	{
		$onlyEmpty = !empty($targets['options']['only_empty']);
		$entityType = self::normalizeEntityType((string)($targets['entity_type'] ?? 'elements'));
		$res = JobItemTable::getList([
			'filter' => [
				'JOB_ID' => $jobId,
				'STATUS' => ['pending', 'excluded'],
			],
		]);
		while ($row = $res->fetch()) {
			$elementId = (int)$row['ELEMENT_ID'];
			$before = $entityType === 'sections'
				? SnapshotService::captureSection(
					$iblockId,
					$elementId,
					$targets['properties'] ?? [],
					$targets['images'] ?? []
				)
				: SnapshotService::capture(
					$iblockId,
					$elementId,
					$targets['properties'] ?? [],
					$targets['images'] ?? []
				);
			$exclude = $onlyEmpty && $before && !self::hasEmptyTarget($before, $targets);
			JobItemTable::update((int)$row['ID'], [
				'STATUS' => $exclude ? 'excluded' : 'pending',
				'ERROR_MESSAGE' => $exclude ? 'already_filled' : '',
				'DATE_UPDATE' => new DateTime(),
			]);
		}
	}

	protected static function findRunningJobId(int $exceptJobId = 0): int
	{
		$res = JobTable::getList([
			'filter' => ['STATUS' => 'running'],
			'select' => ['ID'],
			'order' => ['ID' => 'ASC'],
			'limit' => 5,
		]);
		while ($row = $res->fetch()) {
			$id = (int)$row['ID'];
			if ($id > 0 && $id !== $exceptJobId) {
				return $id;
			}
		}
		return 0;
	}

	public static function promoteNextQueuedJob(): ?array
	{
		if (self::findRunningJobId() > 0) {
			return null;
		}
		$res = JobTable::getList([
			'filter' => ['STATUS' => 'queued'],
			'order' => ['ID' => 'ASC'],
			'limit' => 1,
		]);
		$row = $res->fetch();
		if (!$row) {
			return null;
		}
		return self::startJob((int)$row['ID'], true);
	}

	/**
	 * Process up to $limit pending items for a job.
	 */
	public static function processBatch(int $jobId, int $limit = 10): array
	{
		$job = self::getJob($jobId);
		if (!$job) {
			throw new \RuntimeException('Job not found');
		}
		$st = (string)$job['STATUS'];
		$trialPhase = self::getTrialPhaseFromJob($job);
		if ($st === 'stopped' || $st === 'draft' || $st === 'queued') {
			return [
				'job_id' => $jobId,
				'processed' => 0,
				'stats' => self::getJobStats($jobId),
				'stopped' => $st === 'stopped',
				'status' => $st,
				'trial_phase' => $trialPhase,
			];
		}
		if ($st !== 'running') {
			return [
				'job_id' => $jobId,
				'processed' => 0,
				'stats' => self::getJobStats($jobId),
				'status' => $st,
				'trial_phase' => $trialPhase,
			];
		}
		$iblockId = (int)$job['IBLOCK_ID'];
		$targets = (array)$job['TARGETS'];
		$processor = self::resolveProcessor((string)$job['PROCESSOR']);

		$limit = max(0, min(100, $limit));
		if ($trialPhase === 'running') {
			$limit = min($limit, 1);
		}
		if ($limit <= 0) {
			return [
				'job_id' => $jobId,
				'processed' => 0,
				'stats' => self::getJobStats($jobId),
				'status' => 'running',
				'trial_phase' => $trialPhase,
			];
		}

		$res = JobItemTable::getList([
			'filter' => ['JOB_ID' => $jobId, 'STATUS' => 'pending'],
			'order' => ['ID' => 'ASC'],
			'limit' => $limit,
		]);

		$processed = 0;
		while ($row = $res->fetch()) {
			$itemId = (int)$row['ID'];
			$elementId = (int)$row['ELEMENT_ID'];
			self::processOneItem($itemId, $iblockId, $elementId, $targets, $processor, $jobId);
			$processed++;
		}

		ApplyService::refreshJobStatus($jobId);
		$stats = self::getJobStats($jobId);

		if ($trialPhase === 'running' && $processed > 0) {
			if (($stats['pending'] ?? 0) > 0) {
				self::setJobTrialPhase($jobId, 'awaiting_continue');
				$trialPhase = 'awaiting_continue';
				JobTable::update($jobId, [
					'STATUS' => 'stopped',
					'DATE_UPDATE' => new DateTime(),
				]);
			} else {
				self::setJobTrialPhase($jobId, '');
				$trialPhase = '';
			}
			BillingService::releaseJobReserve($jobId);
			self::promoteNextQueuedJob();
		} elseif ($stats['pending'] <= 0) {
			self::setJobTrialPhase($jobId, '');
			$trialPhase = '';
			BillingService::releaseJobReserve($jobId);
			self::promoteNextQueuedJob();
		}

		$job = self::getJob($jobId);
		return [
			'job_id' => $jobId,
			'processed' => $processed,
			'stats' => self::getJobStats($jobId),
			'status' => (string)($job['STATUS'] ?? ''),
			'job_billing' => BillingService::getJobBilling($jobId),
			'trial_phase' => $trialPhase !== '' ? $trialPhase : self::getTrialPhaseFromJob($job),
			'trial_done' => $trialPhase === 'awaiting_continue',
		];
	}

	/**
	 * Stop background generation. Pending items stay pending (no AI content yet).
	 */
	public static function stopJob(int $jobId): array
	{
		$job = self::getJob($jobId);
		if (!$job) {
			throw new \RuntimeException('Job not found');
		}
		$phase = self::getTrialPhaseFromJob($job);
		$stats = self::getJobStats($jobId);
		if ($phase === 'running') {
			if (($stats['ready'] ?? 0) > 0 && ($stats['pending'] ?? 0) > 0) {
				self::setJobTrialPhase($jobId, 'awaiting_continue');
				$phase = 'awaiting_continue';
			} else {
				self::setJobTrialPhase($jobId, '');
				$phase = '';
			}
		}
		JobTable::update($jobId, [
			'STATUS' => 'stopped',
			'DATE_UPDATE' => new DateTime(),
		]);
		BillingService::releaseJobReserve($jobId);
		self::promoteNextQueuedJob();
		return [
			'job_id' => $jobId,
			'status' => 'stopped',
			'stats' => self::getJobStats($jobId),
			'job_billing' => BillingService::getJobBilling($jobId),
			'trial_phase' => $phase,
		];
	}

	/**
	 * Resume a stopped job via the global queue (may become queued).
	 */
	public static function resumeJob(int $jobId): array
	{
		return self::startJob($jobId, false);
	}

	/**
	 * Scenario A: Reset a finished/stopped/queued job back to draft (clears step 3 results)
	 * so operator can freely edit Step 1 (elements) & Step 2 (parameters) and run again.
	 * Disallowed while running or when at least one item is already applied to catalog.
	 */
	public static function resetJobToDraft(int $jobId): array
	{
		$job = self::getJob($jobId);
		if (!$job) {
			throw new \RuntimeException('Задание не найдено');
		}
		$st = (string)$job['STATUS'];
		if ($st === 'running') {
			throw new \RuntimeException('Сначала остановите генерацию');
		}
		$stats = self::getJobStats($jobId);
		if (($stats['applied'] ?? 0) > 0) {
			throw new \RuntimeException('В задании уже есть применённые элементы. Используйте «В новое задание» для выбранных позиций.');
		}

		$iblockId = (int)$job['IBLOCK_ID'];
		$targets = (array)$job['TARGETS'];
		$parsed = self::parseScope(is_array($job['SCOPE'] ?? null) ? $job['SCOPE'] : []);
		$entityType = $parsed['entity_type'];
		$elementIds = $parsed['ids'];
		if (empty($elementIds)) {
			$res = JobItemTable::getList([
				'filter' => ['JOB_ID' => $jobId],
				'select' => ['ELEMENT_ID'],
				'order' => ['ID' => 'ASC'],
			]);
			while ($r = $res->fetch()) {
				$eid = (int)$r['ELEMENT_ID'];
				if ($eid > 0) {
					$elementIds[] = $eid;
				}
			}
			$elementIds = array_values(array_unique($elementIds));
		}

		BillingService::releaseJobReserve($jobId);
		BillingService::forgetJobResults($jobId);

		$targets['entity_type'] = $entityType;
		$classified = self::classifyScope($iblockId, $elementIds, $targets);
		if (is_array($targets['options'] ?? null)) {
			$targets['options']['trial_phase'] = '';
			$targets['options'] = self::normalizeOptions($targets['options']);
		}
		JobTable::update($jobId, [
			'STATUS' => 'draft',
			'TARGETS_JSON' => json_encode($targets, JSON_UNESCAPED_UNICODE),
			'SCOPE_JSON' => self::encodeScopeJson($entityType, $elementIds),
			'DATE_UPDATE' => new DateTime(),
		]);
		self::replaceJobItems($jobId, $iblockId, $elementIds, $targets, $classified);

		self::promoteNextQueuedJob();

		return [
			'job_id' => $jobId,
			'status' => 'draft',
			'stats' => self::getJobStats($jobId),
			'job_billing' => BillingService::getJobBilling($jobId),
		];
	}

	/**
	 * Permanently delete a job and its items.
	 * Disallowed while generation is active (running) or waiting in the global queue (queued).
	 */
	public static function deleteJob(int $jobId): array
	{
		$job = self::getJob($jobId);
		if (!$job) {
			throw new \RuntimeException('Задание не найдено');
		}
		$st = (string)$job['STATUS'];
		if ($st === 'running') {
			throw new \RuntimeException('Сначала остановите генерацию');
		}
		if ($st === 'queued') {
			throw new \RuntimeException('Задание в очереди. Сначала остановите его или дождитесь запуска и остановите генерацию');
		}

		$stats = self::getJobStats($jobId);
		self::cleanupJobTempFiles($jobId);
		BillingService::releaseJobReserve($jobId);
		BillingService::forgetJobResults($jobId);
		BillingService::forgetJobLedger($jobId);

		$res = JobItemTable::getList([
			'filter' => ['JOB_ID' => $jobId],
			'select' => ['ID'],
		]);
		while ($row = $res->fetch()) {
			JobItemTable::delete((int)$row['ID']);
		}
		JobTable::delete($jobId);

		return [
			'job_id' => $jobId,
			'deleted' => true,
			'had_applied' => ((int)($stats['applied'] ?? 0) > 0),
		];
	}

	/**
	 * Best-effort remove tmp AI images referenced by job items.
	 */
	protected static function cleanupJobTempFiles(int $jobId): void
	{
		$tmpRoot = '';
		try {
			$tmpRoot = rtrim(str_replace('\\', '/', Config::getTmpDir()), '/');
		} catch (\Throwable $e) {
			return;
		}
		if ($tmpRoot === '') {
			return;
		}
		$docRoot = rtrim(str_replace('\\', '/', (string)($_SERVER['DOCUMENT_ROOT'] ?? '')), '/');
		$res = JobItemTable::getList([
			'filter' => ['JOB_ID' => $jobId],
			'select' => ['AFTER_JSON'],
		]);
		while ($row = $res->fetch()) {
			$after = json_decode((string)($row['AFTER_JSON'] ?? ''), true);
			if (!is_array($after)) {
				continue;
			}
			$images = is_array($after['images'] ?? null) ? $after['images'] : [];
			foreach ($images as $img) {
				if (!is_array($img)) {
					continue;
				}
				$candidates = [];
				$abs = trim((string)($img['abs'] ?? ''));
				$tmp = trim((string)($img['tmp'] ?? ''));
				if ($abs !== '') {
					$candidates[] = $abs;
				}
				if ($tmp !== '') {
					if ($tmp[0] === '/' || (strlen($tmp) > 2 && $tmp[1] === ':')) {
						$candidates[] = $tmp;
					} elseif ($docRoot !== '') {
						$candidates[] = $docRoot . '/' . ltrim($tmp, '/');
					}
				}
				foreach ($candidates as $path) {
					$norm = str_replace('\\', '/', $path);
					if ($norm === '' || strpos($norm, $tmpRoot . '/') !== 0) {
						continue;
					}
					if (is_file($norm)) {
						@unlink($norm);
					}
				}
			}
		}
	}

	/**
	 * Scenario B: Create a new draft job from selected non-applied items of an existing job,
	 * copying all Step 2 targets/prompts/options. Optionally removes those items from the source job.
	 *
	 * @param int[] $itemIds
	 * @param int[] $elementIds
	 */
	public static function forkJobToDraft(
		int $sourceJobId,
		array $itemIds = [],
		array $elementIds = [],
		int $userId = 0,
		bool $removeFromSource = false
	): array {
		$job = self::getJob($sourceJobId);
		if (!$job) {
			throw new \RuntimeException('Исходное задание не найдено');
		}
		$iblockId = (int)$job['IBLOCK_ID'];
		$resolvedElementIds = [];
		$matchedItemIds = [];

		$itemIds = array_values(array_unique(array_filter(array_map('intval', $itemIds))));
		$elementIds = array_values(array_unique(array_filter(array_map('intval', $elementIds))));

		$filter = [
			'JOB_ID' => $sourceJobId,
			'!=STATUS' => 'applied',
		];
		if (!empty($itemIds)) {
			$filter['ID'] = $itemIds;
		} elseif (!empty($elementIds)) {
			$filter['ELEMENT_ID'] = $elementIds;
		}

		$res = JobItemTable::getList([
			'filter' => $filter,
			'select' => ['ID', 'ELEMENT_ID', 'STATUS'],
			'order' => ['ID' => 'ASC'],
		]);
		while ($r = $res->fetch()) {
			$eid = (int)$r['ELEMENT_ID'];
			if ($eid > 0) {
				$resolvedElementIds[] = $eid;
				$matchedItemIds[] = (int)$r['ID'];
			}
		}
		$resolvedElementIds = array_values(array_unique($resolvedElementIds));

		if (empty($resolvedElementIds)) {
			throw new \InvalidArgumentException('Отметьте хотя бы один неприменённый элемент для нового задания');
		}

		$targets = (array)$job['TARGETS'];
		$forkParsed = self::parseScope(is_array($job['SCOPE'] ?? null) ? $job['SCOPE'] : []);
		$targets['entity_type'] = $forkParsed['entity_type'];
		$baseTitle = trim((string)($targets['title'] ?? ''));
		if ($baseTitle === '') {
			$baseTitle = 'Задание #' . $sourceJobId;
		}
		$targets['title'] = mb_substr($baseTitle . ' (повтор)', 0, 160);

		$created = self::saveJob(
			$iblockId,
			$resolvedElementIds,
			$targets,
			$userId > 0 ? $userId : (int)$job['USER_ID'],
			0,
			(string)($job['PROCESSOR'] ?: 'script_stub'),
			$forkParsed['entity_type']
		);

		$removedCount = 0;
		if ($removeFromSource && !empty($matchedItemIds)) {
			foreach ($matchedItemIds as $delId) {
				JobItemTable::delete((int)$delId);
				$removedCount++;
			}
			$remainingElementIds = [];
			$remRes = JobItemTable::getList([
				'filter' => ['JOB_ID' => $sourceJobId],
				'select' => ['ELEMENT_ID'],
				'order' => ['ID' => 'ASC'],
			]);
			while ($remRow = $remRes->fetch()) {
				$reid = (int)$remRow['ELEMENT_ID'];
				if ($reid > 0) {
					$remainingElementIds[] = $reid;
				}
			}
			$remainingElementIds = array_values(array_unique($remainingElementIds));
			$srcParsed = self::parseScope(is_array($job['SCOPE'] ?? null) ? $job['SCOPE'] : []);
			JobTable::update($sourceJobId, [
				'SCOPE_JSON' => self::encodeScopeJson($srcParsed['entity_type'], $remainingElementIds),
				'DATE_UPDATE' => new DateTime(),
			]);
			ApplyService::refreshJobStatus($sourceJobId);
		}

		$created['removed_from_source'] = $removedCount;
		return $created;
	}

	/**
	 * Re-run generation for selected items (or all non-applied items if $itemIds empty), optionally updating prompt/options.
	 *
	 * @param int[] $itemIds
	 */
	public static function rerunItems(
		int $jobId,
		array $itemIds = [],
		?string $newPrompt = null,
		?array $newOptions = null
	): array {
		$job = self::getJob($jobId);
		if (!$job) {
			throw new \RuntimeException('Job not found');
		}
		$iblockId = (int)$job['IBLOCK_ID'];
		$targets = (array)$job['TARGETS'];

		$targetsChanged = false;
		if ($newPrompt !== null) {
			$targets['prompt'] = trim($newPrompt);
			$targetsChanged = true;
		}
		if (is_array($newOptions)) {
			$mergedOpts = array_replace_recursive((array)($targets['options'] ?? []), $newOptions);
			$targets['options'] = self::normalizeOptions($mergedOpts);
			$targetsChanged = true;
		}
		if ($targetsChanged) {
			JobTable::update($jobId, [
				'TARGETS_JSON' => json_encode($targets, JSON_UNESCAPED_UNICODE),
				'DATE_UPDATE' => new DateTime(),
			]);
		}

		$itemIds = array_values(array_unique(array_filter(array_map('intval', $itemIds))));
		$filter = ['JOB_ID' => $jobId];
		if ($itemIds) {
			$filter['ID'] = $itemIds;
		} else {
			$filter['!=STATUS'] = 'applied';
		}

		$res = JobItemTable::getList(['filter' => $filter, 'order' => ['ID' => 'ASC']]);
		$toProcess = [];
		while ($row = $res->fetch()) {
			$toProcess[] = $row;
		}

		$processor = self::resolveProcessor((string)$job['PROCESSOR']);
		$processed = 0;
		foreach ($toProcess as $idx => $row) {
			$itemId = (int)$row['ID'];
			$elementId = (int)$row['ELEMENT_ID'];
			if ($idx < self::IMMEDIATE_BATCH_LIMIT) {
				self::processOneItem($itemId, $iblockId, $elementId, $targets, $processor, $jobId);
				$processed++;
			} else {
				JobItemTable::update($itemId, [
					'STATUS' => 'pending',
					'ERROR_MESSAGE' => '',
					'DATE_UPDATE' => new DateTime(),
				]);
			}
		}

		ApplyService::refreshJobStatus($jobId);
		$stats = self::getJobStats($jobId);
		if ($stats['pending'] > 0) {
			self::wakeWorker();
		}

		return [
			'job_id' => $jobId,
			'processed' => $processed,
			'stats' => $stats,
		];
	}

	protected static function processOneItem(
		int $itemId,
		int $iblockId,
		int $elementId,
		array $targets,
		ProcessorInterface $processor,
		int $jobId = 0
	): void {
		$entityType = self::normalizeEntityType((string)($targets['entity_type'] ?? 'elements'));
		$before = $entityType === 'sections'
			? SnapshotService::captureSection(
				$iblockId,
				$elementId,
				$targets['properties'] ?? [],
				$targets['images'] ?? []
			)
			: SnapshotService::capture(
				$iblockId,
				$elementId,
				$targets['properties'] ?? [],
				$targets['images'] ?? []
			);
		if (!$before) {
			if ($jobId > 0) {
				BillingService::settleItemStep($jobId, [], true);
			}
			JobItemTable::update($itemId, [
				'STATUS' => 'error',
				'BEFORE_JSON' => '{}',
				'AFTER_JSON' => '{}',
				'ERROR_MESSAGE' => $entityType === 'sections' ? 'Section not found' : 'Element not found',
				'DATE_UPDATE' => new DateTime(),
			]);
			return;
		}

		try {
			$out = $processor->process($before, $targets, [
				'iblock_id' => $iblockId,
				'element_id' => $elementId,
				'job_id' => $jobId,
				'entity_type' => $entityType,
				'name' => $before['fields']['NAME'] ?? '',
				'prompt' => $targets['prompt'] ?? '',
				'options' => $targets['options'] ?? [],
			]);
			$status = (string)($out['status'] ?? 'ready');
			$afterData = is_array($out['after'] ?? null) ? $out['after'] : [];
			$usage = is_array($out['usage'] ?? null) ? $out['usage'] : [
				'text_calls' => (!empty($afterData['fields']) || !empty($afterData['properties'])) ? 1 : 0,
				'images_generated' => !empty($afterData['images']) ? 1 : 0,
			];
			$isError = ($status === 'error');
			$stepCost = $jobId > 0 ? BillingService::settleItemStep($jobId, $usage, $isError) : 0.0;
			$afterData['_cost_rub'] = $stepCost;

			JobItemTable::update($itemId, [
				'STATUS' => $status,
				'BEFORE_JSON' => json_encode($before, JSON_UNESCAPED_UNICODE),
				'AFTER_JSON' => json_encode($afterData, JSON_UNESCAPED_UNICODE),
				'ERROR_MESSAGE' => (string)($out['error'] ?? ''),
				'DATE_UPDATE' => new DateTime(),
			]);
		} catch (\Throwable $e) {
			if ($jobId > 0) {
				BillingService::settleItemStep($jobId, [], true);
			}
			JobItemTable::update($itemId, [
				'STATUS' => 'error',
				'BEFORE_JSON' => json_encode($before, JSON_UNESCAPED_UNICODE),
				'AFTER_JSON' => '{}',
				'ERROR_MESSAGE' => $e->getMessage(),
				'DATE_UPDATE' => new DateTime(),
			]);
		}
	}

	/**
	 * Leftover Bitrix agent: hand the queue to the worker and unregister.
	 * An empty return makes Bitrix delete the agent row.
	 */
	public static function agentTick(): string
	{
		try {
			self::wakeWorker();
		} catch (\Throwable $e) {
			self::workerLog('agentTick: ' . $e->getMessage());
		}

		return '';
	}

	/**
	 * Start the CLI worker when a job is running or waiting, unless one is already alive.
	 */
	public static function wakeWorker(): void
	{
		self::removeLegacyAgent();
		if (self::findRunningJobId() <= 0 && !self::hasQueuedJob()) {
			return;
		}
		self::ensureWorkerRunning();
	}

	/**
	 * Drain running and queued jobs, one element at a time. Exits when the queue is empty.
	 * A second process exits immediately because the lock is already held.
	 */
	public static function workerLoop(): void
	{
		$lock = self::acquireWorkerLock(true);
		if ($lock === null) {
			self::workerLog('worker already running');
			return;
		}

		self::workerLog('worker start pid ' . getmypid());
		$idle = 0;
		try {
			while ($idle < 3) {
				$runningId = self::findRunningJobId();
				if ($runningId <= 0) {
					self::promoteNextQueuedJob();
					$runningId = self::findRunningJobId();
				}
				if ($runningId <= 0) {
					break;
				}

				try {
					$result = self::processBatch($runningId, self::WORKER_BATCH_LIMIT);
				} catch (\Throwable $e) {
					self::workerLog('job ' . $runningId . ': ' . $e->getMessage());
					$idle++;
					usleep(500000);
					continue;
				}

				if ((int)($result['processed'] ?? 0) > 0) {
					$idle = 0;
					continue;
				}

				if (self::findRunningJobId() <= 0) {
					self::promoteNextQueuedJob();
					if (self::findRunningJobId() <= 0) {
						break;
					}
					$idle = 0;
					continue;
				}

				$idle++;
				usleep(300000);
			}
		} finally {
			self::workerLog('worker exit pid ' . getmypid());
			self::releaseWorkerLock($lock);
		}
	}

	public static function ensureWorkerRunning(): void
	{
		$lock = self::acquireWorkerLock(true);
		if ($lock === null) {
			return;
		}
		self::releaseWorkerLock($lock);

		$php = self::phpBinary();
		$script = dirname(__DIR__, 2) . '/tools/worker.php';
		if (!is_file($script)) {
			self::workerLog('worker script missing: ' . $script);
			return;
		}
		$log = self::workerLogPath();
		$cmd = 'nohup ' . escapeshellarg($php) . ' ' . escapeshellarg($script)
			. ' >> ' . escapeshellarg($log) . ' 2>&1 &';
		@exec($cmd);
	}

	private static function removeLegacyAgent(): void
	{
		if (!class_exists('\\CAgent')) {
			return;
		}
		\CAgent::RemoveAgent('\\Sok\\ContentStudio\\Service\\JobService::agentTick();', Config::MODULE_ID);
	}

	private static function hasQueuedJob(): bool
	{
		$row = JobTable::getList([
			'filter' => ['STATUS' => 'queued'],
			'select' => ['ID'],
			'limit' => 1,
		])->fetch();

		return (int)($row['ID'] ?? 0) > 0;
	}

	/**
	 * @return resource|null
	 */
	private static function acquireWorkerLock(bool $nonBlocking)
	{
		$path = self::workerLockPath();
		$fh = @fopen($path, 'c');
		if (!$fh) {
			self::workerLog('cannot open lock ' . $path);
			return null;
		}
		@chmod($path, 0666);
		$flags = LOCK_EX;
		if ($nonBlocking) {
			$flags |= LOCK_NB;
		}
		if (!flock($fh, $flags)) {
			fclose($fh);
			return null;
		}

		return $fh;
	}

	/**
	 * @param resource $lock
	 */
	private static function releaseWorkerLock($lock): void
	{
		flock($lock, LOCK_UN);
		fclose($lock);
	}

	private static function workerLockPath(): string
	{
		$root = (string)($_SERVER['DOCUMENT_ROOT'] ?? '');

		return rtrim(sys_get_temp_dir(), '/') . '/sok-cs-worker-' . substr(md5($root), 0, 12) . '.lock';
	}

	private static function workerLogPath(): string
	{
		$root = (string)($_SERVER['DOCUMENT_ROOT'] ?? '');

		return rtrim(sys_get_temp_dir(), '/') . '/sok-cs-worker-' . substr(md5($root), 0, 12) . '.log';
	}

	private static function phpBinary(): string
	{
		foreach (['/opt/php82/bin/php', PHP_BINARY, '/usr/bin/php'] as $bin) {
			if (is_string($bin) && $bin !== '' && @is_executable($bin)) {
				return $bin;
			}
		}

		return 'php';
	}

	private static function workerLog(string $message): void
	{
		$path = self::workerLogPath();
		if (is_file($path) && filesize($path) > 1048576) {
			@file_put_contents($path, '');
		}
		@file_put_contents(
			$path,
			date('Y-m-d H:i:s') . ' ' . $message . "\n",
			FILE_APPEND
		);
	}

	/**
	 * @return array{pending:int,ready:int,applied:int,rejected:int,error:int,skipped:int,excluded:int,total:int}
	 */
	public static function getJobStats(int $jobId): array
	{
		$counts = [
			'pending' => 0,
			'ready' => 0,
			'applied' => 0,
			'rejected' => 0,
			'error' => 0,
			'skipped' => 0,
			'excluded' => 0,
			'total' => 0,
		];
		$res = JobItemTable::getList([
			'filter' => ['JOB_ID' => $jobId],
			'select' => ['STATUS'],
		]);
		while ($row = $res->fetch()) {
			$st = (string)$row['STATUS'];
			if (isset($counts[$st])) {
				$counts[$st]++;
			}
			$counts['total']++;
		}
		return $counts;
	}

	/**
	 * List recent jobs with item counts for the Jobs Journal view.
	 */
	public static function listJobs(int $iblockId = 0, int $limit = 40): array
	{
		$filter = [];
		if ($iblockId > 0) {
			$filter['IBLOCK_ID'] = $iblockId;
		}
		$res = JobTable::getList([
			'filter' => $filter,
			'order' => ['ID' => 'DESC'],
			'limit' => max(1, min(100, $limit)),
		]);

		$jobs = [];
		while ($row = $res->fetch()) {
			$jid = (int)$row['ID'];
			$targets = self::hydrateTargets(json_decode((string)$row['TARGETS_JSON'], true) ?: []);
			$stats = self::getJobStats($jid);
			$codes = array_merge(
				$targets['fields'] ?? [],
				$targets['properties'] ?? [],
				$targets['images'] ?? [],
				$targets['seo'] ?? []
			);
			$scope = json_decode((string)$row['SCOPE_JSON'], true) ?: [];
			$parsedScope = self::parseScope(is_array($scope) ? $scope : []);
			$jobs[] = [
				'id' => $jid,
				'status' => (string)$row['STATUS'],
				'processor' => (string)$row['PROCESSOR'],
				'iblock_id' => (int)$row['IBLOCK_ID'],
				'entity_type' => $parsedScope['entity_type'],
				'title' => (string)($targets['title'] ?? ''),
				'prompt' => (string)($targets['prompt'] ?? ''),
				'target_codes' => array_values($codes),
				'stats' => $stats,
				'job_billing' => BillingService::getJobBilling($jid),
				'date_create' => (string)$row['DATE_CREATE'],
				'date_update' => (string)$row['DATE_UPDATE'],
			];
		}

		return $jobs;
	}

	/**
	 * Normalize Step 2 payload into persisted TARGETS_JSON.
	 */
	public static function normalizeTargets(array $input, int $iblockId = 0, string $entityType = 'elements'): array
	{
		$entityType = self::normalizeEntityType(
			(string)($input['entity_type'] ?? $entityType)
		);
		$rawFields = self::asCodeList($input['fields'] ?? null);
		$rawProps = self::asCodeList($input['properties'] ?? null);
		$rawImages = self::asCodeList($input['images'] ?? null);
		$rawSeo = self::asCodeList($input['seo'] ?? null);

		$legacy = $input;
		if (isset($input['targets']) && is_array($input['targets'])) {
			$legacy = array_merge($legacy, $input['targets']);
		}

		if ($rawFields === null) {
			if (!empty($legacy['text'])) {
				$rawFields = $entityType === 'sections'
					? Config::getDefaultSectionFields()
					: Config::getDefaultFields();
			} else {
				$rawFields = [];
			}
		}
		if ($rawProps === null) {
			if (!empty($legacy['properties']) && !is_array($legacy['properties'])) {
				$rawProps = $entityType === 'sections' ? [] : Config::getAllowedProperties();
			} else {
				$rawProps = [];
			}
		}
		if ($rawImages === null) {
			if (!empty($legacy['images']) && !is_array($legacy['images'])) {
				$rawImages = $entityType === 'sections'
					? Config::getDefaultSectionImages()
					: Config::getDefaultImages();
			} else {
				$rawImages = [];
			}
		}
		if ($rawSeo === null) {
			$rawSeo = [];
		}

		if ($iblockId > 0) {
			$part = FieldCatalog::partitionCodes(
				$iblockId,
				$rawFields,
				$rawProps,
				$rawImages,
				$rawSeo,
				$entityType
			);
			$fields = $part['fields'];
			$properties = $part['properties'];
			$images = $part['images'];
			$seo = $part['seo'];
		} elseif ($entityType === 'sections') {
			$fields = self::filterCodes($rawFields, Config::getAllowedSectionFields()) ?? [];
			$properties = [];
			$images = self::filterCodes($rawImages, Config::getAllowedSectionImages()) ?? [];
			$seo = self::filterCodes($rawSeo, Config::getAllowedSectionSeo()) ?? [];
		} else {
			$fields = self::filterCodes($rawFields, Config::getAllowedFields()) ?? [];
			// Свойства не режем жёстким allowlist модуля — список задаёт оператор / FieldCatalog.
			$properties = is_array($rawProps)
				? array_values(array_unique(array_filter(array_map(
					static fn ($c) => trim((string)$c),
					$rawProps
				))))
				: [];
			$images = self::filterCodes($rawImages, Config::getAllowedImages()) ?? [];
			$seo = self::filterCodes($rawSeo, Config::getAllowedSeo()) ?? [];
		}

		$options = self::normalizeOptions(
			is_array($input['options'] ?? null) ? $input['options'] : []
		);

		$prompt = trim((string)($input['prompt'] ?? ''));
		$title = trim((string)($input['title'] ?? ''));
		if (mb_strlen($title) > 160) {
			$title = mb_substr($title, 0, 160);
		}

		return [
			'title' => $title,
			'prompt' => $prompt,
			'entity_type' => $entityType,
			'fields' => array_values($fields),
			'properties' => array_values($properties),
			'images' => array_values($images),
			'seo' => array_values($seo),
			'options' => $options,
			'text' => !empty($fields) || !empty($seo),
		];
	}

	public static function normalizeOptions(array $optionsIn): array
	{
		$defaults = FieldCatalog::defaultOptions();

		$maxChars = $optionsIn['max_preview_chars'] ?? null;
		$maxChars = ($maxChars === '' || $maxChars === null) ? null : (int)$maxChars;
		if ($maxChars !== null && $maxChars <= 0) {
			$maxChars = null;
		}

		$promptsIn = is_array($optionsIn['prompts'] ?? null) ? $optionsIn['prompts'] : [];
		$imagesIn = is_array($optionsIn['images'] ?? null) ? $optionsIn['images'] : [];
		$propsIn = is_array($optionsIn['properties'] ?? null) ? $optionsIn['properties'] : [];
		$textIn = is_array($optionsIn['text'] ?? null) ? $optionsIn['text'] : [];
		$textFormat = strtolower(trim((string)($textIn['format'] ?? ($defaults['text']['format'] ?? 'html'))));
		if (!in_array($textFormat, ['html', 'text'], true)) {
			$textFormat = 'html';
		}

		$width = (int)($imagesIn['width'] ?? $defaults['images']['width']);
		$height = (int)($imagesIn['height'] ?? $defaults['images']['height']);
		if ($width <= 0) {
			$width = (int)$defaults['images']['width'];
		}
		if ($height <= 0) {
			$height = (int)$defaults['images']['height'];
		}
		$modelImageEarly = trim((string)($optionsIn['model_image'] ?? $defaults['model_image'] ?? Config::getDefaultImageModel()));
		if ($modelImageEarly === '') {
			$modelImageEarly = Config::getDefaultImageModel();
		}
		$maxEdge = Config::getImageApiMaxEdge($modelImageEarly);
		if ($width > $maxEdge || $height > $maxEdge) {
			$resolved = Config::resolveImageGenerationSize($modelImageEarly, $width, $height);
			$width = (int)$resolved['output_w'];
			$height = (int)$resolved['output_h'];
		}
		$width = max(64, min($maxEdge, $width));
		$height = max(64, min($maxEdge, $height));

		$bg = (string)($imagesIn['background'] ?? $defaults['images']['background'] ?? 'default');
		if ($bg === '') {
			$bg = 'default';
		}
		// default = no forced background; neutral kept as «серый студийный» (incl. legacy jobs).
		if (!in_array($bg, ['default', 'neutral', 'white', 'transparent', 'context'], true)) {
			$bg = 'default';
		}
		$quality = strtolower(trim((string)($imagesIn['quality'] ?? ($defaults['images']['quality'] ?? 'medium'))));
		if (!in_array($quality, ['low', 'medium', 'high'], true)) {
			$quality = 'medium';
		}

		$modelText = trim((string)($optionsIn['model_text'] ?? $defaults['model_text'] ?? Config::getDefaultTextModel()));
		if ($modelText === '') {
			$modelText = Config::getDefaultTextModel();
		}
		$modelImage = trim((string)($optionsIn['model_image'] ?? $defaults['model_image'] ?? Config::getDefaultImageModel()));
		if ($modelImage === '') {
			$modelImage = Config::getDefaultImageModel();
		}

		return [
			'tone' => self::normalizeTone((string)($optionsIn['tone'] ?? $defaults['tone'])),
			'lang' => (string)($optionsIn['lang'] ?? $defaults['lang']) ?: 'ru',
			'only_empty' => array_key_exists('only_empty', $optionsIn)
				? (bool)$optionsIn['only_empty']
				: (bool)$defaults['only_empty'],
			'web_search' => false,
			'max_preview_chars' => $maxChars,
			'model_text' => $modelText,
			'model_image' => $modelImage,
			'prompts' => [
				'text' => trim((string)($promptsIn['text'] ?? '')),
				'properties' => trim((string)($promptsIn['properties'] ?? '')),
				'images' => trim((string)($promptsIn['images'] ?? '')),
				'by_code' => self::normalizePromptByCode($promptsIn['by_code'] ?? []),
			],
			'text' => [
				'format' => $textFormat,
				'by_code' => self::normalizeTextByCode($textIn['by_code'] ?? []),
			],
			'properties' => [
				/** @deprecated legacy global; use by_code[CODE].create_new */
				'create_new' => array_key_exists('create_new', $propsIn)
					? (bool)$propsIn['create_new']
					: (bool)$defaults['properties']['create_new'],
				'by_code' => self::normalizePropertiesByCode($propsIn['by_code'] ?? []),
			],
			'images' => [
				'width' => $width,
				'height' => $height,
				'check_realism' => array_key_exists('check_realism', $imagesIn)
					? (bool)$imagesIn['check_realism']
					: (bool)$defaults['images']['check_realism'],
				'background' => $bg,
				'quality' => $quality,
				'modes' => self::normalizeImageModes($imagesIn['modes'] ?? []),
				'by_code' => self::normalizeImageByCode($imagesIn['by_code'] ?? []),
			],
			/** '' | running | awaiting_continue — trial run on first element */
			'trial_phase' => self::normalizeTrialPhase((string)($optionsIn['trial_phase'] ?? '')),
		];
	}

	protected static function normalizeTrialPhase(string $phase): string
	{
		$phase = strtolower(trim($phase));
		return in_array($phase, ['running', 'awaiting_continue'], true) ? $phase : '';
	}

	protected static function getTrialPhaseFromJob(array $job): string
	{
		$targets = is_array($job['TARGETS'] ?? null) ? $job['TARGETS'] : [];
		$options = is_array($targets['options'] ?? null) ? $targets['options'] : [];
		return self::normalizeTrialPhase((string)($options['trial_phase'] ?? ''));
	}

	/**
	 * Persist trial_phase into TARGETS_JSON without rewriting other options.
	 */
	protected static function setJobTrialPhase(int $jobId, string $phase): void
	{
		$job = self::getJob($jobId);
		if (!$job) {
			return;
		}
		$targets = is_array($job['TARGETS'] ?? null) ? $job['TARGETS'] : [];
		$options = is_array($targets['options'] ?? null) ? $targets['options'] : [];
		$options['trial_phase'] = self::normalizeTrialPhase($phase);
		$targets['options'] = self::normalizeOptions($options);
		JobTable::update($jobId, [
			'TARGETS_JSON' => json_encode($targets, JSON_UNESCAPED_UNICODE),
			'DATE_UPDATE' => new DateTime(),
		]);
	}

	/**
	 * Whether new list (enum) values may be created for a property code.
	 * Per-field properties.by_code[CODE].create_new, else legacy properties.create_new.
	 */
	public static function propertyCreateNewForCode(array $propsOpts, string $code): bool
	{
		$row = is_array($propsOpts['by_code'][$code] ?? null) ? $propsOpts['by_code'][$code] : [];
		if (array_key_exists('create_new', $row)) {
			return (bool)$row['create_new'];
		}
		return !empty($propsOpts['create_new']);
	}

	/**
	 * Resolve text/html format for a field or property code.
	 * Per-field override in text.by_code[CODE].format, else text.format default.
	 */
	public static function textFormatForCode(array $textOpts, string $code): string
	{
		$def = strtolower(trim((string)($textOpts['format'] ?? 'html')));
		if ($def !== 'text') {
			$def = 'html';
		}
		$row = is_array($textOpts['by_code'][$code] ?? null) ? $textOpts['by_code'][$code] : [];
		$fmt = strtolower(trim((string)($row['format'] ?? '')));
		if ($fmt === 'text' || $fmt === 'html') {
			return $fmt;
		}
		return $def;
	}

	/**
	 * Поля картинки, которые боевой запрос добавляет к model/prompt/n/size.
	 * У dall-e нет low|medium|high: туда уходит response_format.
	 *
	 * @return array<string, string>
	 */
	public static function imageRequestExtras(string $model, array $imgOpts): array
	{
		$extras = [];
		$lowModel = strtolower($model);
		if (strpos($lowModel, 'dall-e-') === 0) {
			$extras['response_format'] = 'b64_json';
			return $extras;
		}
		$quality = strtolower(trim((string)($imgOpts['quality'] ?? 'medium')));
		if (!in_array($quality, ['low', 'medium', 'high'], true)) {
			$quality = 'medium';
		}
		$extras['quality'] = $quality;
		if (strpos($lowModel, 'gpt-image') !== false && ((string)($imgOpts['background'] ?? '') === 'transparent')) {
			$extras['background'] = 'transparent';
		}
		return $extras;
	}

	/**
	 * Resolve target image size for a field code (optional per-field override).
	 *
	 * @return array{width:int,height:int,api_size:string,clamped:bool,max_edge:int}
	 */
	public static function imageSizeForCode(array $imgOpts, string $code, string $modelImage = ''): array
	{
		if ($modelImage === '') {
			$modelImage = Config::getDefaultImageModel();
		}
		$maxEdge = Config::getImageApiMaxEdge($modelImage);
		$defW = max(64, min($maxEdge, (int)($imgOpts['width'] ?? 1024) ?: 1024));
		$defH = max(64, min($maxEdge, (int)($imgOpts['height'] ?? 1024) ?: 1024));
		$row = is_array($imgOpts['by_code'][$code] ?? null) ? $imgOpts['by_code'][$code] : [];
		$w = (int)($row['width'] ?? 0);
		$h = (int)($row['height'] ?? 0);
		$reqW = $w > 0 ? max(64, $w) : $defW;
		$reqH = $h > 0 ? max(64, $h) : $defH;
		$resolved = Config::resolveImageGenerationSize($modelImage, $reqW, $reqH);
		return [
			'width' => (int)$resolved['output_w'],
			'height' => (int)$resolved['output_h'],
			'api_size' => (string)$resolved['api_size'],
			'clamped' => !empty($resolved['clamped']) || $reqW !== (int)$resolved['output_w'] || $reqH !== (int)$resolved['output_h'],
			'max_edge' => (int)$resolved['max_edge'],
		];
	}

	/**
	 * Build payloads that would be sent to the AI for one entity (no HTTP to the model).
	 * Temporary debug helper for step 2 «Показать запрос».
	 *
	 * @return array{entity_type:string,element_id:int,name:string,calls:array<int,array>}
	 */
	public static function previewAiRequest(int $iblockId, int $elementId, array $targets): array
	{
		$entityType = self::normalizeEntityType((string)($targets['entity_type'] ?? 'elements'));
		if ($iblockId <= 0 || $elementId <= 0) {
			throw new \InvalidArgumentException('Укажите инфоблок и сущность');
		}
		$targets = self::normalizeTargets($targets, $iblockId, $entityType);
		$targets['entity_type'] = $entityType;
		$before = $entityType === 'sections'
			? SnapshotService::captureSection(
				$iblockId,
				$elementId,
				$targets['properties'] ?? [],
				$targets['images'] ?? []
			)
			: SnapshotService::capture(
				$iblockId,
				$elementId,
				$targets['properties'] ?? [],
				$targets['images'] ?? []
			);
		if (!$before) {
			throw new \RuntimeException(
				($entityType === 'sections' ? 'Раздел #' : 'Элемент #') . $elementId . ' не найден'
			);
		}

		$options = is_array($targets['options'] ?? null) ? $targets['options'] : [];
		$mainPrompt = (string)($targets['prompt'] ?? '');
		$metaMap = FieldCatalog::getMap($iblockId, $entityType);
		$calls = [];

		$fieldList = (array)($targets['fields'] ?? []);
		$propList = (array)($targets['properties'] ?? []);
		$seoList = (array)($targets['seo'] ?? []);
		$imageList = (array)($targets['images'] ?? []);
		$onlyEmpty = array_key_exists('only_empty', $options) ? (bool)$options['only_empty'] : true;

		$fieldsToGenerate = [];
		foreach ($fieldList as $code) {
			$code = (string)$code;
			$cur = trim((string)($before['fields'][$code] ?? ''));
			if ($onlyEmpty && $cur !== '') {
				continue;
			}
			$fieldsToGenerate[] = $code;
		}
		$propsToGenerate = [];
		foreach ($propList as $code) {
			$code = (string)$code;
			$cur = is_scalar($before['properties'][$code] ?? null)
				? trim((string)$before['properties'][$code])
				: '';
			if ($onlyEmpty && $cur !== '') {
				continue;
			}
			$propsToGenerate[] = $code;
		}
		$seoToGenerate = [];
		foreach ($seoList as $code) {
			$code = (string)$code;
			$cur = trim((string)($before['seo'][$code] ?? ''));
			if ($onlyEmpty && $cur !== '') {
				continue;
			}
			$seoToGenerate[] = $code;
		}

		if ($fieldsToGenerate || $propsToGenerate || $seoToGenerate) {
			$modelText = trim((string)($options['model_text'] ?? Config::getDefaultTextModel()))
				?: Config::getDefaultTextModel();
			$messages = PromptRenderer::buildTextAndPropsMessages(
				$before,
				$fieldsToGenerate,
				$propsToGenerate,
				$metaMap,
				$mainPrompt,
				$options,
				$seoToGenerate
			);
			$maxTokens = PromptGuard::maxCompletionTokens(
				array_merge($fieldsToGenerate, $seoToGenerate),
				$propsToGenerate,
				$options
			);
			$payload = [
				'model' => $modelText,
				'messages' => [
					['role' => 'system', 'content' => $messages['system']],
					['role' => 'user', 'content' => $messages['user']],
				],
				'response_format' => ['type' => 'json_object'],
			];
			if (!preg_match('/^(o[134]|gpt-5)/i', $modelText)) {
				$payload['temperature'] = 0.4;
				$payload['max_tokens'] = $maxTokens;
			} else {
				$payload['max_completion_tokens'] = $maxTokens;
			}
			$calls[] = [
				'kind' => 'chat/completions',
				'endpoint' => '/chat/completions',
				'payload' => $payload,
			];
		}

		$imageModes = is_array($options['images']['modes'] ?? null) ? $options['images']['modes'] : [];
		$imagesToGenerate = [];
		$imagesToEdit = [];
		foreach ($imageList as $code) {
			$code = (string)$code;
			if ($code === '') {
				continue;
			}
			$beforeImg = $before['images'][$code] ?? null;
			$hasImage = is_array($beforeImg) && (
				!empty($beforeImg['id']) || !empty($beforeImg['src']) || !empty($beforeImg['tmp'])
			);
			$editMode = (($imageModes[$code] ?? 'new') === 'edit');
			if ($editMode) {
				$imagesToEdit[] = $code;
				continue;
			}
			if ($onlyEmpty && $hasImage) {
				continue;
			}
			$imagesToGenerate[] = $code;
		}

		$modelImg = trim((string)($options['model_image'] ?? Config::getDefaultImageModel()))
			?: Config::getDefaultImageModel();
		$imgOpts = is_array($options['images'] ?? null) ? $options['images'] : [];
		if ($imagesToGenerate) {
			$imgPrompt = PromptRenderer::buildImagePrompt($before, $mainPrompt, $options);
			$sizeGroups = [];
			foreach ($imagesToGenerate as $code) {
				$size = self::imageSizeForCode($imgOpts, $code, $modelImg);
				$key = (string)($size['api_size'] ?? ($size['width'] . 'x' . $size['height']));
				if (!isset($sizeGroups[$key])) {
					$sizeGroups[$key] = [
						'codes' => [],
						'size' => $size,
					];
				}
				$sizeGroups[$key]['codes'][] = $code;
			}
			foreach ($sizeGroups as $group) {
				$size = $group['size'];
				$resolved = Config::resolveImageGenerationSize(
					$modelImg,
					(int)$size['width'],
					(int)$size['height']
				);
				$calls[] = [
					'kind' => 'images/generations',
					'endpoint' => '/images/generations',
					'fields' => $group['codes'],
					'payload' => array_merge([
						'model' => $modelImg,
						'prompt' => mb_substr($imgPrompt, 0, 3800),
						'n' => 1,
						'size' => $resolved['api_size'],
					], self::imageRequestExtras($modelImg, $imgOpts)),
					'output_resize' => [
						'width' => (int)$resolved['output_w'],
						'height' => (int)$resolved['output_h'],
						'clamped' => !empty($resolved['clamped']),
						'max_edge' => (int)$resolved['max_edge'],
					],
				];
			}
		}
		foreach ($imagesToEdit as $code) {
			$editPrompt = PromptRenderer::buildImageEditPrompt($before, $mainPrompt, $options, $code);
			$size = self::imageSizeForCode($imgOpts, $code, $modelImg);
			$resolved = Config::resolveImageGenerationSize(
				$modelImg,
				(int)$size['width'],
				(int)$size['height']
			);
			$calls[] = [
				'kind' => 'images/edits',
				'endpoint' => '/images/edits',
				'fields' => [$code],
				'payload' => array_merge([
					'model' => $modelImg,
					'prompt' => mb_substr($editPrompt, 0, 3800),
					'n' => 1,
					'size' => $resolved['api_size'],
					'image' => '(файл с диска — исходная картинка поля ' . $code . ')',
				], self::imageRequestExtras($modelImg, $imgOpts)),
				'output_resize' => [
					'width' => (int)$resolved['output_w'],
					'height' => (int)$resolved['output_h'],
					'clamped' => !empty($resolved['clamped']),
					'max_edge' => (int)$resolved['max_edge'],
				],
			];
		}

		return [
			'entity_type' => $entityType,
			'element_id' => $elementId,
			'name' => (string)($before['fields']['NAME'] ?? ''),
			'calls' => $calls,
			'note' => 'Черновик запроса без обращения к модели. Временная отладка шага 2.',
		];
	}

	/**
	 * @param mixed $raw
	 * @return array<string, string>
	 */
	/**
	 * @param mixed $raw
	 * @return array<string, string> code => new|edit
	 */
	protected static function normalizeImageModes($raw): array
	{
		if (!is_array($raw)) {
			return [];
		}
		$out = [];
		foreach ($raw as $code => $mode) {
			$code = trim((string)$code);
			if ($code === '') {
				continue;
			}
			$out[$code] = ((string)$mode === 'edit') ? 'edit' : 'new';
		}
		return $out;
	}

	/**
	 * @param mixed $raw
	 * @return array<string, array{width?:int,height?:int}>
	 */
	protected static function normalizeImageByCode($raw): array
	{
		if (!is_array($raw)) {
			return [];
		}
		$out = [];
		foreach ($raw as $code => $row) {
			$code = trim((string)$code);
			if ($code === '' || !is_array($row)) {
				continue;
			}
			$entry = [];
			$w = (int)($row['width'] ?? 0);
			$h = (int)($row['height'] ?? 0);
			if ($w > 0) {
				$entry['width'] = max(64, min(4096, $w));
			}
			if ($h > 0) {
				$entry['height'] = max(64, min(4096, $h));
			}
			if ($entry) {
				$out[$code] = $entry;
			}
		}
		return $out;
	}

	/**
	 * @param mixed $raw
	 * @return array<string, array{create_new:bool}>
	 */
	protected static function normalizePropertiesByCode($raw): array
	{
		if (!is_array($raw)) {
			return [];
		}
		$out = [];
		foreach ($raw as $code => $row) {
			$code = trim((string)$code);
			if ($code === '' || !is_array($row)) {
				continue;
			}
			if (empty($row['create_new'])) {
				continue;
			}
			$out[$code] = ['create_new' => true];
		}
		return $out;
	}

	/**
	 * @param mixed $raw
	 * @return array<string, array{format:string}>
	 */
	protected static function normalizeTextByCode($raw): array
	{
		if (!is_array($raw)) {
			return [];
		}
		$out = [];
		foreach ($raw as $code => $row) {
			$code = trim((string)$code);
			if ($code === '' || !is_array($row)) {
				continue;
			}
			$fmt = strtolower(trim((string)($row['format'] ?? '')));
			if ($fmt !== 'html' && $fmt !== 'text') {
				continue;
			}
			$out[$code] = ['format' => $fmt];
		}
		return $out;
	}

	protected static function normalizePromptByCode($raw): array
	{
		if (!is_array($raw)) {
			return [];
		}
		$out = [];
		foreach ($raw as $code => $text) {
			$code = trim((string)$code);
			$text = trim((string)$text);
			if ($code === '' || $text === '') {
				continue;
			}
			$out[$code] = $text;
		}
		return $out;
	}

	/**
	 * @param mixed $value
	 * @return string[]|null
	 */
	protected static function asCodeList($value): ?array
	{
		if ($value === null) {
			return null;
		}
		if (!is_array($value)) {
			return null;
		}
		$out = [];
		foreach ($value as $code) {
			$code = trim((string)$code);
			if ($code !== '') {
				$out[] = $code;
			}
		}
		return array_values(array_unique($out));
	}

	/**
	 * @param mixed $value
	 * @return string[]|null
	 */
	protected static function filterCodes($value, array $allowed): ?array
	{
		if ($value === null) {
			return null;
		}
		if (!is_array($value)) {
			return null;
		}
		$out = [];
		foreach ($value as $code) {
			$code = trim((string)$code);
			if ($code !== '' && in_array($code, $allowed, true)) {
				$out[] = $code;
			}
		}
		return array_values(array_unique($out));
	}

	protected static function normalizeTone(string $tone): string
	{
		$allowed = ['neutral', 'selling', 'technical', 'expert', 'concise'];
		return in_array($tone, $allowed, true) ? $tone : 'neutral';
	}

	public static function getJob(int $jobId): ?array
	{
		$row = JobTable::getById($jobId)->fetch();
		if (!$row) {
			return null;
		}
		$row['SCOPE'] = json_decode((string)$row['SCOPE_JSON'], true) ?: [];
		$row['TARGETS'] = self::hydrateTargets(json_decode((string)$row['TARGETS_JSON'], true) ?: []);
		return $row;
	}

	public static function hydrateTargets(array $targets): array
	{
		if (
			isset($targets['fields'])
			|| isset($targets['properties'])
			|| isset($targets['images'])
			|| isset($targets['seo'])
		) {
			$fields = is_array($targets['fields'] ?? null) ? $targets['fields'] : [];
			$properties = is_array($targets['properties'] ?? null)
				? $targets['properties']
				: (!empty($targets['properties']) ? Config::getAllowedProperties() : []);
			$images = is_array($targets['images'] ?? null)
				? $targets['images']
				: (!empty($targets['images']) ? Config::getDefaultImages() : []);
			$seo = is_array($targets['seo'] ?? null) ? $targets['seo'] : [];
			if (empty($fields) && !empty($targets['text'])) {
				$fields = Config::getDefaultFields();
			}
			$options = self::normalizeOptions(
				is_array($targets['options'] ?? null) ? $targets['options'] : []
			);
			return [
				'entity_type' => self::normalizeEntityType((string)($targets['entity_type'] ?? 'elements')),
				'title' => (string)($targets['title'] ?? ''),
				'prompt' => (string)($targets['prompt'] ?? ''),
				'fields' => array_values($fields),
				'properties' => array_values($properties),
				'images' => array_values($images),
				'seo' => array_values($seo),
				'options' => $options,
				'text' => !empty($fields) || !empty($seo),
			];
		}

		$fields = !empty($targets['text']) ? Config::getDefaultFields() : [];
		$properties = !empty($targets['properties']) ? Config::getAllowedProperties() : [];
		$images = !empty($targets['images']) ? Config::getDefaultImages() : [];
		return [
			'title' => (string)($targets['title'] ?? ''),
			'prompt' => '',
			'fields' => $fields,
			'properties' => $properties,
			'images' => $images,
			'seo' => [],
			'options' => self::normalizeOptions([]),
			'text' => !empty($fields),
		];
	}

	public static function getItems(int $jobId): array
	{
		$items = [];
		$res = JobItemTable::getList([
			'filter' => ['JOB_ID' => $jobId],
			'order' => ['ID' => 'ASC'],
		]);
		while ($row = $res->fetch()) {
			$row['BEFORE'] = json_decode((string)$row['BEFORE_JSON'], true) ?: [];
			$row['AFTER'] = json_decode((string)$row['AFTER_JSON'], true) ?: [];
			$items[] = $row;
		}
		return $items;
	}

	protected static function resolveProcessor(string $code): ProcessorInterface
	{
		$code = trim($code);
		if ($code === '') {
			$code = Config::getDefaultProcessor();
		}
		if ($code === 'openai') {
			return new OpenAiProcessor();
		}
		return new ScriptStubProcessor();
	}
}
