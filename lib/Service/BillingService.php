<?php
namespace Sok\ContentStudio\Service;

use Bitrix\Main\Config\Option;
use Sok\ContentStudio\Entity\JobItemTable;

/**
 * Прогноз и факт через cs.sok24.ru. Локально хранится только оценка и факт задания.
 * Резерв перед стартом не создаётся: проверка баланса — по quote, списание — по каждому ответу ИИ.
 */
class BillingService
{
	public const OPT_LEDGER = 'WALLET_JOB_LEDGER_JSON';
	public const OPT_ACCOUNT_CACHE = 'SERVICE_ACCOUNT_CACHE_JSON';
	public const ACCOUNT_CACHE_TTL = 20;

	/** @var string */
	protected static $serviceError = '';

	public static function serviceError(): string
	{
		return self::$serviceError;
	}

	/**
	 * Current wallet balance and tariffs.
	 *
	 * @return array
	 */
	public static function getWalletState(): array
	{
		$account = self::account();
		$balance = round((float)($account['balance_rub'] ?? 0), 2);
		$reserved = round((float)($account['reserved_rub'] ?? 0), 2);
		$available = isset($account['available_rub'])
			? round((float)$account['available_rub'], 2)
			: round(max(0, $balance - $reserved), 2);
		return [
			'balance' => $balance,
			'reserved' => $reserved,
			'available' => $available,
			'currency' => 'RUB',
			'presets' => array_values(Config::getModelPresets()),
			'tariffs' => self::tariffsFromAccount($account),
			'limits' => [
				'brief_chars' => Config::getLimitBriefChars(),
				'hint_chars' => Config::getLimitHintChars(),
				'field_chars' => Config::getLimitFieldChars(),
				'product_context_chars' => Config::getLimitProductContextChars(),
			],
			'service_error' => self::$serviceError !== '' ? self::$serviceError : null,
		];
	}

	/**
	 * @return array{text: array, image: array, defaults: array}
	 */
	public static function getTariffs(): array
	{
		return self::tariffsFromAccount(self::account());
	}

	public static function forgetAccountCache(): void
	{
		Option::delete(Config::MODULE_ID, ['name' => self::OPT_ACCOUNT_CACHE]);
	}

	/**
	 * Estimate generation cost in RUB for a list of element IDs with given targets (token model).
	 *
	 * @param int $iblockId
	 * @param int[] $includedElementIds
	 * @param array $targets
	 * @return array
	 */
	public static function estimateScope(int $iblockId, array $includedElementIds, array $targets): array
	{
		$targets = JobService::hydrateTargets($targets);
		$onlyEmpty = !empty($targets['options']['only_empty']);
		$fieldList = (array)($targets['fields'] ?? []);
		$propList = (array)($targets['properties'] ?? []);
		$imageList = (array)($targets['images'] ?? []);
		$seoList = (array)($targets['seo'] ?? []);
		$options = is_array($targets['options'] ?? null) ? $targets['options'] : [];
		$mainPrompt = (string)($targets['prompt'] ?? '');

		$hasTextOrPropsSelected = !empty($fieldList) || !empty($propList) || !empty($seoList);
		$hasImagesSelected = !empty($imageList);

		$textItems = 0;
		$imageItems = 0;
		$quoteItems = [];
		$needsTextModel = false;
		$sampleItem = null;

		$entityType = JobService::normalizeEntityType((string)($targets['entity_type'] ?? 'elements'));
		$modelImage = trim((string)($options['model_image'] ?? Config::getDefaultImageModel())) ?: Config::getDefaultImageModel();

		foreach ($includedElementIds as $elementId) {
			$elementId = (int)$elementId;
			if ($elementId <= 0) {
				continue;
			}

			$before = $entityType === 'sections'
				? SnapshotService::captureSection($iblockId, $elementId, $propList, $imageList)
				: SnapshotService::capture($iblockId, $elementId, $propList, $imageList);
			if (!$before) {
				continue;
			}

			$needText = false;
			$needImage = false;
			$fieldsForItem = $fieldList;
			$propsForItem = $propList;
			$imagesForItem = $imageList;
			$seoForItem = $seoList;

			if ($onlyEmpty) {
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
			} else {
				$needText = $hasTextOrPropsSelected;
				$needImage = $hasImagesSelected;
			}

			if (!$needText && !$needImage) {
				continue;
			}

			$itemEst = self::estimateOneItem(
				$before,
				$needText ? array_merge($fieldsForItem, $seoForItem) : [],
				$needText ? $propsForItem : [],
				$needImage ? $imagesForItem : [],
				$mainPrompt,
				$options
			);

			$calls = $needImage ? self::forecastImageCalls($imagesForItem, $options, $modelImage) : [];
			$imageCalls = count($calls);
			$quoteItem = [
				'prompt_chars' => (int)($itemEst['prompt_chars'] ?? 0),
				'fields' => array_values(array_map('strval', (array)($itemEst['fields'] ?? []))),
				'properties' => (int)($itemEst['properties'] ?? 0),
				'images' => 0,
				'realism' => !empty($itemEst['check_realism']),
			];
			$maxPreview = isset($options['max_preview_chars']) ? (int)$options['max_preview_chars'] : 0;
			if ($maxPreview > 0) {
				$quoteItem['max_preview_chars'] = $maxPreview;
			}
			self::pushForecastItems($quoteItems, $quoteItem, $calls);
			if ($needText) {
				$textItems++;
			}
			if ($needText || !empty($quoteItem['realism'])) {
				$needsTextModel = true;
			}
			if ($needImage) {
				$imageItems += $imageCalls;
			}
			if ($sampleItem === null) {
				$sampleItem = $itemEst;
			}
		}

		$modelText = trim((string)($options['model_text'] ?? Config::getDefaultTextModel())) ?: Config::getDefaultTextModel();
		$modelImage = trim((string)($options['model_image'] ?? Config::getDefaultImageModel())) ?: Config::getDefaultImageModel();
		$base = [
			'billable_items' => $textItems + $imageItems,
			'text_items' => $textItems,
			'image_items' => $imageItems,
			'model_text' => $modelText,
			'model_image' => $modelImage,
			'tokens_in' => 0,
			'tokens_out' => 0,
			'sample' => $sampleItem,
			'billing_mode' => 'service',
			'error' => null,
		];

		if (Config::getDefaultProcessor() === 'script_stub') {
			$wallet = self::getWalletState();
			return $base + [
				'text_rub' => 0.0,
				'images_rub' => 0.0,
				'total_rub' => 0.0,
				'reserve_rub' => 0.0,
				'sufficient_balance' => true,
				'available_rub' => $wallet['available'],
				'balance_rub' => $wallet['balance'],
				'reserved_rub' => $wallet['reserved'],
				'billing_mode' => 'stub',
			];
		}

		if (!$quoteItems) {
			$wallet = self::getWalletState();
			return $base + [
				'text_rub' => 0.0,
				'images_rub' => 0.0,
				'total_rub' => 0.0,
				'reserve_rub' => 0.0,
				'sufficient_balance' => self::$serviceError === '',
				'available_rub' => $wallet['available'],
				'balance_rub' => $wallet['balance'],
				'reserved_rub' => $wallet['reserved'],
				'error' => self::$serviceError !== '' ? self::$serviceError : null,
			];
		}

		$payload = [
			'items' => $quoteItems,
		];
		if ($needsTextModel) {
			$payload['model_text'] = $modelText;
		}
		if ($imageItems > 0) {
			$payload['model_image'] = $modelImage;
		}

		try {
			$quote = AiHttpClient::request('POST', '/billing/quote', $payload, ['timeout' => 20]);
		} catch (\Throwable $e) {
			return $base + [
				'text_rub' => 0.0,
				'images_rub' => 0.0,
				'total_rub' => 0.0,
				'reserve_rub' => 0.0,
				'sufficient_balance' => false,
				'available_rub' => 0.0,
				'balance_rub' => 0.0,
				'reserved_rub' => 0.0,
				'error' => $e->getMessage(),
			];
		}

		if (!isset($quote['total_rub'])) {
			return $base + [
				'text_rub' => 0.0,
				'images_rub' => 0.0,
				'total_rub' => 0.0,
				'reserve_rub' => 0.0,
				'sufficient_balance' => false,
				'available_rub' => (float)($quote['available_rub'] ?? 0),
				'balance_rub' => (float)($quote['balance_rub'] ?? 0),
				'reserved_rub' => (float)($quote['reserved_rub'] ?? 0),
				'error' => 'Сервис не вернул прогноз стоимости',
			];
		}

		$base['tokens_in'] = (int)($quote['tokens_in'] ?? 0);
		$base['tokens_out'] = (int)($quote['tokens_out'] ?? 0);

		$totalRub = round((float)$quote['total_rub'], 2);
		$availableRub = round((float)($quote['available_rub'] ?? 0), 2);
		$sufficient = array_key_exists('sufficient', $quote)
			? !empty($quote['sufficient'])
			: ($availableRub + 0.0001 >= $totalRub);

		return $base + [
			'text_rub' => round((float)$quote['text_rub'], 2),
			'images_rub' => round((float)$quote['images_rub'], 2),
			'total_rub' => $totalRub,
			'reserve_rub' => $totalRub,
			'sufficient_balance' => $sufficient,
			'available_rub' => $availableRub,
			'balance_rub' => round((float)($quote['balance_rub'] ?? 0), 2),
			'reserved_rub' => round((float)($quote['reserved_rub'] ?? 0), 2),
		];
	}

	/**
	 * Token + tariff estimate for one product snapshot.
	 *
	 * @return array
	 */
	public static function estimateOneItem(
		array $before,
		array $fields,
		array $props,
		array $images,
		string $mainPrompt,
		array $options
	): array {
		$before = PromptGuard::sanitizeBefore($before);
		$modelText = trim((string)($options['model_text'] ?? Config::getDefaultTextModel())) ?: Config::getDefaultTextModel();
		$modelImage = trim((string)($options['model_image'] ?? Config::getDefaultImageModel())) ?: Config::getDefaultImageModel();
		$webSearch = !empty($options['web_search']);
		$imgOpts = is_array($options['images'] ?? null) ? $options['images'] : [];
		$checkRealism = array_key_exists('check_realism', $imgOpts)
			? !empty($imgOpts['check_realism'])
			: false;

		$promptChars = 0;
		$warnings = [];

		if ($fields || $props) {
			$messages = PromptRenderer::buildTextAndPropsMessages(
				$before,
				$fields,
				$props,
				[],
				$mainPrompt,
				$options
			);
			$promptChars = mb_strlen((string)$messages['system']) + mb_strlen((string)$messages['user']);
			$warnings = array_merge($warnings, PromptGuard::analyzeBriefWarnings($mainPrompt));
			if (!empty($messages['truncated'])) {
				$warnings[] = 'Бриф или контекст обрезан по лимиту длины';
			}
		}

		$imageCount = self::countImageCalls($images, $options);

		return [
			'text_rub' => 0.0,
			'images_rub' => 0.0,
			'total_rub' => 0.0,
			'prompt_chars' => $promptChars,
			'fields' => array_values(array_map('strval', $fields)),
			'properties' => count($props),
			'tokens_in' => 0,
			'tokens_out' => 0,
			'model_text' => $modelText,
			'model_image' => $modelImage,
			'web_search' => $webSearch,
			'check_realism' => $checkRealism && $imageCount > 0,
			'image_calls' => $imageCount,
			'warnings' => array_values(array_unique($warnings)),
		];
	}

	/**
	 * Качество из задания. В OpenAI уходит low, medium или high.
	 */
	public static function imageQuality(array $options): string
	{
		$img = is_array($options['images'] ?? null) ? $options['images'] : [];
		$quality = strtolower(trim((string)($img['quality'] ?? 'medium')));
		return in_array($quality, ['low', 'medium', 'high'], true) ? $quality : 'medium';
	}

	/**
	 * Вызовы картинки с размером, который уйдёт в OpenAI, а не с размером файла после обрезки.
	 * Новые картинки одного API-размера делят один вызов. Каждая правка — отдельный вызов.
	 *
	 * @param string[] $images
	 * @return list<array{quality:string,size:string}>
	 */
	public static function forecastImageCalls(array $images, array $options, string $model): array
	{
		$imgOpts = is_array($options['images'] ?? null) ? $options['images'] : [];
		$modes = is_array($imgOpts['modes'] ?? null) ? $imgOpts['modes'] : [];
		$quality = self::imageQuality($options);
		$fresh = [];
		$calls = [];
		foreach ($images as $code) {
			$size = JobService::imageSizeForCode($imgOpts, (string)$code, $model);
			$api = (string)($size['api_size'] ?? '');
			if ($api === '') {
				$api = '1024x1024';
			}
			if (((string)($modes[(string)$code] ?? 'new')) === 'edit') {
				$calls[] = ['quality' => $quality, 'size' => $api];
				continue;
			}
			$fresh[$api] = true;
		}
		foreach (array_keys($fresh) as $api) {
			$calls[] = ['quality' => $quality, 'size' => $api];
		}
		return $calls;
	}

	/**
	 * @param list<array<string, mixed>> $quoteItems
	 * @param array<string, mixed> $base
	 * @param list<array{quality:string,size:string}> $calls
	 */
	private static function pushForecastItems(array &$quoteItems, array $base, array $calls): void
	{
		if (!$calls) {
			$base['images'] = 0;
			$quoteItems[] = $base;
			return;
		}
		$groups = [];
		foreach ($calls as $call) {
			$size = (string)$call['size'];
			$groups[$size] = ($groups[$size] ?? 0) + 1;
		}
		$quality = (string)$calls[0]['quality'];
		$first = true;
		foreach ($groups as $size => $count) {
			$row = $first ? $base : [
				'prompt_chars' => 0,
				'fields' => [],
				'properties' => 0,
				'realism' => !empty($base['realism']),
			];
			$row['images'] = $count;
			$row['image_quality'] = $quality;
			$row['image_size'] = $size;
			$quoteItems[] = $row;
			$first = false;
		}
	}

	/**
	 * New images share one generation call. Each "edit current" field is its own edits call.
	 *
	 * @param string[] $images
	 */
	public static function countImageCalls(array $images, array $options): int
	{
		if (!$images) {
			return 0;
		}
		$modes = is_array($options['images']['modes'] ?? null) ? $options['images']['modes'] : [];
		$edit = 0;
		$fresh = 0;
		foreach ($images as $code) {
			if (((string)($modes[(string)$code] ?? 'new')) === 'edit') {
				$edit++;
			} else {
				$fresh = 1;
			}
		}
		return $edit + $fresh;
	}

	/**
	 * Compute RUB from actual OpenAI usage payload.
	 *
	 * @param array{
	 *   text_calls?:int,
	 *   images_generated?:int,
	 *   prompt_tokens?:int,
	 *   completion_tokens?:int,
	 *   model_text?:string,
	 *   model_image?:string,
	 *   web_search?:bool|int,
	 *   realism_checks?:int
	 * } $usage
	 */
	public static function costFromUsage(array $usage): float
	{
		return round((float)($usage['charged_rub'] ?? 0), 2);
	}

	/**
	 * Quote pending items before start/queue and store the estimate on the local job card.
	 * Does not create a service-side hold: balance is checked via quote, charged per AI response.
	 * When $maxPendingItems > 0, only the first N pending items are quoted (trial run).
	 */
	public static function prepareJobBilling(int $jobId, int $iblockId, array $targets, int $maxPendingItems = 0): array
	{
		$pendingElementIds = [];
		$res = JobItemTable::getList([
			'filter' => ['JOB_ID' => $jobId, 'STATUS' => 'pending'],
			'select' => ['ELEMENT_ID'],
			'order' => ['ID' => 'ASC'],
		]);
		while ($row = $res->fetch()) {
			$pendingElementIds[] = (int)$row['ELEMENT_ID'];
		}
		if ($maxPendingItems > 0 && count($pendingElementIds) > $maxPendingItems) {
			$pendingElementIds = array_slice($pendingElementIds, 0, $maxPendingItems);
		}

		$ledger = self::getLedger();
		$existingEntry = $ledger[$jobId] ?? [
			'estimated' => 0.0,
			'reserved' => 0.0,
			'spent' => 0.0,
		];

		$est = self::estimateScope($iblockId, $pendingElementIds, $targets);
		if (!empty($est['error'])) {
			throw new \RuntimeException((string)$est['error']);
		}
		if (empty($est['sufficient_balance']) && Config::getDefaultProcessor() !== 'script_stub') {
			$need = round((float)($est['total_rub'] ?? 0), 2);
			$available = round((float)($est['available_rub'] ?? 0), 2);
			throw new \RuntimeException(
				'Недостаточно средств: нужно ~' . number_format($need, 2, '.', '')
				. ' ₽, доступно ' . number_format($available, 2, '.', '') . ' ₽.'
			);
		}

		$ledger[$jobId] = [
			'estimated' => round((float)($existingEntry['spent'] ?? 0.0) + (float)($est['total_rub'] ?? 0), 2),
			'reserved' => 0.0,
			'spent' => round((float)($existingEntry['spent'] ?? 0.0), 2),
			'billing_mode' => 'service',
			'model_text' => $est['model_text'] ?? '',
			'model_image' => $est['model_image'] ?? '',
		];
		self::saveLedger($ledger);
		self::forgetAccountCache();

		return self::getJobBilling($jobId);
	}

	/**
	 * @deprecated Use prepareJobBilling(); kept as an alias for old call sites.
	 */
	public static function reserveForJob(int $jobId, int $iblockId, array $targets, int $maxPendingItems = 0): array
	{
		return self::prepareJobBilling($jobId, $iblockId, $targets, $maxPendingItems);
	}

	/**
	 * Capture step cost after processing 1 item (local «Списано» only; wallet charge is on the service).
	 *
	 * @param array $usage
	 */
	public static function settleItemStep(int $jobId, array $usage, bool $isError = false): float
	{
		$ledger = self::getLedger();
		$entry = $ledger[$jobId] ?? [
			'estimated' => 0.0,
			'reserved' => 0.0,
			'spent' => 0.0,
		];

		$stepCost = !$isError ? self::costFromUsage($usage) : 0.0;
		if ($stepCost > 0) {
			$entry['spent'] = round((float)($entry['spent'] ?? 0.0) + $stepCost, 2);
			$entry['reserved'] = 0.0;
		}
		$ledger[$jobId] = $entry;
		self::saveLedger($ledger);

		return $stepCost;
	}

	/**
	 * Charge single dry-run test directly from available balance.
	 *
	 * @param array $usage
	 */
	public static function chargeSingleTest(array $usage): float
	{
		$cost = self::costFromUsage($usage);
		if ($cost > 0) {
			self::forgetAccountCache();
		}
		return $cost;
	}

	/**
	 * Drop stored service replies for this job so the next run generates again.
	 * Local "spent" on the job card is cleared; the service ledger keeps past charges.
	 */
	public static function forgetJobResults(int $jobId): void
	{
		if (Config::getDefaultProcessor() !== 'script_stub') {
			AiHttpClient::request('POST', '/billing/forget', [
				'external_job_id' => (string)$jobId,
			], ['timeout' => 20]);
			self::forgetAccountCache();
		}

		$ledger = self::getLedger();
		if (!isset($ledger[$jobId])) {
			return;
		}
		$ledger[$jobId]['spent'] = 0.0;
		$ledger[$jobId]['reserved'] = 0.0;
		self::saveLedger($ledger);
	}

	/**
	 * Best-effort cleanup of a leftover service-side hold (legacy jobs). No-op if none is open.
	 */
	public static function releaseJobReserve(int $jobId): void
	{
		if (Config::getDefaultProcessor() !== 'script_stub') {
			try {
				AiHttpClient::request('POST', '/billing/release', [
					'external_job_id' => (string)$jobId,
				], ['timeout' => 20]);
				self::forgetAccountCache();
			} catch (\Throwable $e) {
				self::$serviceError = $e->getMessage();
			}
		}
		$ledger = self::getLedger();
		if (!isset($ledger[$jobId])) {
			return;
		}
		$ledger[$jobId]['reserved'] = 0.0;
		self::saveLedger($ledger);
	}

	/**
	 * @return array{estimated_rub:float,reserved_rub:float,spent_rub:float}
	 */
	public static function getJobBilling(int $jobId): array
	{
		$ledger = self::getLedger();
		$entry = $ledger[$jobId] ?? null;
		return [
			'estimated_rub' => round((float)($entry['estimated'] ?? 0.0), 2),
			'reserved_rub' => round((float)($entry['reserved'] ?? 0.0), 2),
			'spent_rub' => round((float)($entry['spent'] ?? 0.0), 2),
		];
	}

	/**
	 * Drop local billing ledger entry after a job is permanently deleted.
	 */
	public static function forgetJobLedger(int $jobId): void
	{
		$ledger = self::getLedger();
		if (!isset($ledger[$jobId])) {
			return;
		}
		unset($ledger[$jobId]);
		self::saveLedger($ledger);
	}

	/**
	 * @return list<array>
	 */
	public static function getHistory(int $limit = 50): array
	{
		$limit = max(1, min(200, $limit));
		try {
			$resp = AiHttpClient::request('GET', '/billing/history?limit=' . $limit, null, ['timeout' => 20]);
		} catch (\Throwable $e) {
			self::$serviceError = $e->getMessage();
			return [];
		}
		self::$serviceError = '';
		$rows = is_array($resp['data'] ?? null) ? $resp['data'] : [];
		$out = [];
		foreach ($rows as $row) {
			if (!is_array($row)) {
				continue;
			}
			$out[] = [
				'ts' => (string)($row['created_at'] ?? ''),
				'type' => (string)($row['type'] ?? ''),
				'amount_rub' => (float)($row['amount_rub'] ?? 0),
				'balance_after' => isset($row['balance_after']) ? (float)$row['balance_after'] : null,
				'job_id' => (int)($row['external_job_id'] ?? 0),
				'element_id' => (int)($row['external_element_id'] ?? 0),
				'model_text' => (string)($row['model'] ?? ''),
				'model_image' => '',
				'tokens_in' => (int)($row['tokens_in'] ?? 0),
				'tokens_out' => (int)($row['tokens_out'] ?? 0),
			];
		}
		return $out;
	}

	/**
	 * Aggregate spend / topup stats from wallet history.
	 *
	 * @return array{
	 *   operations:int,
	 *   charged_rub:float,
	 *   topup_rub:float,
	 *   reserved_ops:int,
	 *   charge_ops:int,
	 *   test_ops:int,
	 *   release_ops:int,
	 *   topup_ops:int,
	 *   tokens_in:int,
	 *   tokens_out:int
	 * }
	 */
	public static function getHistoryStats(?array $history = null): array
	{
		$rows = $history !== null ? $history : self::getHistory(200);
		$stats = [
			'operations' => count($rows),
			'charged_rub' => 0.0,
			'topup_rub' => 0.0,
			'reserved_ops' => 0,
			'charge_ops' => 0,
			'test_ops' => 0,
			'release_ops' => 0,
			'topup_ops' => 0,
			'tokens_in' => 0,
			'tokens_out' => 0,
		];
		foreach ($rows as $row) {
			$type = (string)($row['type'] ?? '');
			$amount = (float)($row['amount_rub'] ?? 0);
			$stats['tokens_in'] += max(0, (int)($row['tokens_in'] ?? 0));
			$stats['tokens_out'] += max(0, (int)($row['tokens_out'] ?? 0));
			if ($type === 'charge' || $type === 'test') {
				$stats['charged_rub'] += abs($amount);
				if ($type === 'charge') {
					$stats['charge_ops']++;
				} else {
					$stats['test_ops']++;
				}
			} elseif ($type === 'topup') {
				if ($amount > 0) {
					$stats['topup_rub'] += $amount;
				}
				$stats['topup_ops']++;
			} elseif ($type === 'reserve') {
				$stats['reserved_ops']++;
			} elseif ($type === 'release') {
				$stats['release_ops']++;
			}
		}
		$stats['charged_rub'] = round($stats['charged_rub'], 2);
		$stats['topup_rub'] = round($stats['topup_rub'], 2);
		return $stats;
	}

	public static function historyTypeLabel(string $type): string
	{
		$map = [
			'reserve' => 'Резерв',
			'charge' => 'Списание',
			'release' => 'Возврат резерва',
			'test' => 'Пробный прогон',
			'topup' => 'Пополнение',
			'adjustment' => 'Корректировка',
		];
		return $map[$type] ?? ($type !== '' ? $type : '—');
	}

	/**
	 * @return array<int, array>
	 */
	protected static function getLedger(): array
	{
		$raw = (string)Option::get(Config::MODULE_ID, self::OPT_LEDGER, '');
		if ($raw === '') {
			return [];
		}
		$decoded = json_decode($raw, true);
		return is_array($decoded) ? $decoded : [];
	}

	protected static function saveLedger(array $ledger): void
	{
		Option::set(Config::MODULE_ID, self::OPT_LEDGER, json_encode($ledger, JSON_UNESCAPED_UNICODE));
	}

	/**
	 * @return array<string, mixed>
	 */
	protected static function account(): array
	{
		$cached = self::readAccountCache();
		if ($cached !== null) {
			self::$serviceError = '';
			return $cached;
		}
		try {
			$data = AiHttpClient::request('GET', '/account', null, ['timeout' => 15]);
			self::$serviceError = '';
			self::writeAccountCache($data);
			return $data;
		} catch (\Throwable $e) {
			self::$serviceError = $e->getMessage();
			return [
				'balance_rub' => '0.00',
				'reserved_rub' => '0.00',
				'available_rub' => '0.00',
				'currency' => 'RUB',
				'tariffs' => ['text' => [], 'image' => [], 'defaults' => []],
			];
		}
	}

	/**
	 * @param array<string, mixed> $account
	 * @return array{text: array, image: array, defaults: array}
	 */
	protected static function tariffsFromAccount(array $account): array
	{
		$tariffs = is_array($account['tariffs'] ?? null) ? $account['tariffs'] : [];
		return [
			'text' => is_array($tariffs['text'] ?? null) ? $tariffs['text'] : [],
			'image' => is_array($tariffs['image'] ?? null) ? $tariffs['image'] : [],
			'defaults' => is_array($tariffs['defaults'] ?? null) ? $tariffs['defaults'] : [],
		];
	}

	/**
	 * @return array<string, mixed>|null
	 */
	protected static function readAccountCache(): ?array
	{
		$raw = (string)Option::get(Config::MODULE_ID, self::OPT_ACCOUNT_CACHE, '');
		if ($raw === '') {
			return null;
		}
		$decoded = json_decode($raw, true);
		if (!is_array($decoded) || empty($decoded['ts']) || !is_array($decoded['account'] ?? null)) {
			return null;
		}
		if (time() - (int)$decoded['ts'] >= self::ACCOUNT_CACHE_TTL) {
			return null;
		}
		return $decoded['account'];
	}

	/**
	 * @param array<string, mixed> $account
	 */
	protected static function writeAccountCache(array $account): void
	{
		Option::set(Config::MODULE_ID, self::OPT_ACCOUNT_CACHE, json_encode([
			'ts' => time(),
			'account' => $account,
		], JSON_UNESCAPED_UNICODE));
	}
}
