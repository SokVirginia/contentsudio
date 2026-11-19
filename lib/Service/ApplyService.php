<?php
namespace Sok\ContentStudio\Service;

use Bitrix\Main\Loader;
use Bitrix\Main\Type\DateTime;
use Sok\ContentStudio\Entity\JobItemTable;
use Sok\ContentStudio\Entity\JobTable;

class ApplyService
{
	/**
	 * Save manual edits and per-field checkboxes into item's AFTER_JSON.
	 *
	 * @param array $fields ['PREVIEW_TEXT' => '...']
	 * @param array $properties ['SIZE' => '...']
	 * @param array $seo ['ELEMENT_META_TITLE' => '...']
	 * @param string[] $disabledCodes codes unchecked by operator (e.g. ['PREVIEW_PICTURE', 'SIZE'])
	 */
	public static function saveItemDraft(
		int $jobId,
		int $itemId,
		array $fields = [],
		array $properties = [],
		?array $disabledCodes = null,
		array $seo = []
	): array {
		$row = JobItemTable::getById($itemId)->fetch();
		if (!$row || (int)$row['JOB_ID'] !== $jobId) {
			throw new \RuntimeException('Item not found');
		}

		$after = json_decode((string)$row['AFTER_JSON'], true) ?: [];
		if (!isset($after['fields']) || !is_array($after['fields'])) {
			$after['fields'] = [];
		}
		if (!isset($after['properties']) || !is_array($after['properties'])) {
			$after['properties'] = [];
		}
		if (!isset($after['images']) || !is_array($after['images'])) {
			$after['images'] = [];
		}
		if (!isset($after['seo']) || !is_array($after['seo'])) {
			$after['seo'] = [];
		}

		foreach ($fields as $code => $val) {
			$code = trim((string)$code);
			if ($code !== '') {
				$after['fields'][$code] = (string)$val;
			}
		}
		foreach ($properties as $code => $val) {
			$code = trim((string)$code);
			if ($code !== '') {
				$after['properties'][$code] = (string)$val;
			}
		}
		$allowedSeo = array_values(array_unique(array_merge(
			Config::getAllowedSeo(),
			Config::getAllowedSectionSeo()
		)));
		foreach ($seo as $code => $val) {
			$code = trim((string)$code);
			if ($code !== '' && in_array($code, $allowedSeo, true)) {
				$after['seo'][$code] = (string)$val;
			}
		}
		if ($disabledCodes !== null) {
			$clean = [];
			foreach ($disabledCodes as $c) {
				$c = trim((string)$c);
				if ($c !== '') {
					$clean[] = $c;
				}
			}
			$after['_disabled'] = array_values(array_unique($clean));
		}

		$newStatus = (string)$row['STATUS'];
		if ($newStatus === 'skipped' || $newStatus === 'rejected') {
			$newStatus = 'ready';
		}

		JobItemTable::update($itemId, [
			'STATUS' => $newStatus,
			'AFTER_JSON' => json_encode($after, JSON_UNESCAPED_UNICODE),
			'DATE_UPDATE' => new DateTime(),
		]);

		self::refreshJobStatus($jobId);

		return [
			'id' => $itemId,
			'status' => $newStatus,
			'after' => $after,
		];
	}

	/**
	 * Apply ready items (all or specified itemIds). Respects per-field _disabled list and optional overrides.
	 *
	 * @param int[] $itemIds
	 * @param array<int, string[]> $disabledByItem optional map itemId => disabled codes
	 */
	public static function applyItems(int $jobId, array $itemIds = [], array $disabledByItem = []): array
	{
		$job = JobService::getJob($jobId);
		if (!$job) {
			throw new \RuntimeException('Job not found');
		}

		$iblockId = (int)$job['IBLOCK_ID'];
		$targets = (array)($job['TARGETS'] ?? []);
		$entityType = JobService::normalizeEntityType(
			(string)($targets['entity_type'] ?? (
				is_array($job['SCOPE'] ?? null)
					? JobService::parseScope($job['SCOPE'])['entity_type']
					: 'elements'
			))
		);
		$metaMap = FieldCatalog::getMap($iblockId, $entityType);
		$propsOpts = is_array($targets['options']['properties'] ?? null)
			? $targets['options']['properties']
			: [];

		$itemIds = array_values(array_unique(array_filter(array_map('intval', $itemIds))));
		$filter = ['JOB_ID' => $jobId, 'STATUS' => 'ready'];
		if ($itemIds) {
			$filter['ID'] = $itemIds;
		}

		$applied = 0;
		$errors = [];
		$res = JobItemTable::getList(['filter' => $filter, 'order' => ['ID' => 'ASC']]);
		while ($row = $res->fetch()) {
			$itemId = (int)$row['ID'];
			try {
				$overrideDisabled = isset($disabledByItem[$itemId]) && is_array($disabledByItem[$itemId])
					? $disabledByItem[$itemId]
					: null;
				if ($entityType === 'sections') {
					self::applyOneSection($iblockId, $row, $metaMap, $overrideDisabled, $propsOpts);
				} else {
					self::applyOne($iblockId, $row, $metaMap, $overrideDisabled, $propsOpts);
				}
				JobItemTable::update($itemId, [
					'STATUS' => 'applied',
					'DATE_UPDATE' => new DateTime(),
					'ERROR_MESSAGE' => '',
				]);
				$applied++;
			} catch (\Throwable $e) {
				JobItemTable::update($itemId, [
					'STATUS' => 'error',
					'DATE_UPDATE' => new DateTime(),
					'ERROR_MESSAGE' => $e->getMessage(),
				]);
				$errors[] = [
					'item_id' => $itemId,
					'element_id' => (int)$row['ELEMENT_ID'],
					'error' => $e->getMessage(),
				];
			}
		}

		self::refreshJobStatus($jobId);

		return ['applied' => $applied, 'errors' => $errors];
	}

	public static function rejectItems(int $jobId, array $itemIds = []): array
	{
		$itemIds = array_values(array_unique(array_filter(array_map('intval', $itemIds))));
		$filter = ['JOB_ID' => $jobId, 'STATUS' => 'ready'];
		if ($itemIds) {
			$filter['ID'] = $itemIds;
		}

		$rejected = 0;
		$res = JobItemTable::getList(['filter' => $filter]);
		while ($row = $res->fetch()) {
			JobItemTable::update((int)$row['ID'], [
				'STATUS' => 'rejected',
				'DATE_UPDATE' => new DateTime(),
			]);
			$rejected++;
		}

		self::refreshJobStatus($jobId);
		return ['rejected' => $rejected];
	}

	/**
	 * Rollback applied items back to BEFORE_JSON values (fields + properties) and return status to ready.
	 *
	 * @param int[] $itemIds
	 */
	public static function rollbackItems(int $jobId, array $itemIds): array
	{
		if (!Loader::includeModule('iblock')) {
			throw new \RuntimeException('iblock module missing');
		}
		$job = JobService::getJob($jobId);
		if (!$job) {
			throw new \RuntimeException('Job not found');
		}
		$iblockId = (int)$job['IBLOCK_ID'];
		$targets = (array)($job['TARGETS'] ?? []);
		$entityType = JobService::normalizeEntityType(
			(string)($targets['entity_type'] ?? (
				is_array($job['SCOPE'] ?? null)
					? JobService::parseScope($job['SCOPE'])['entity_type']
					: 'elements'
			))
		);
		$metaMap = FieldCatalog::getMap($iblockId, $entityType);

		$itemIds = array_values(array_unique(array_filter(array_map('intval', $itemIds))));
		if (!$itemIds) {
			return ['rolled_back' => 0];
		}

		$rolledBack = 0;
		$res = JobItemTable::getList([
			'filter' => ['JOB_ID' => $jobId, 'ID' => $itemIds, 'STATUS' => 'applied'],
		]);
		while ($row = $res->fetch()) {
			$entityId = (int)$row['ELEMENT_ID'];
			$before = json_decode((string)$row['BEFORE_JSON'], true) ?: [];
			$beforeFields = (array)($before['fields'] ?? []);
			$beforeProps = (array)($before['properties'] ?? []);
			$beforeImages = (array)($before['images'] ?? []);
			$beforeSeo = (array)($before['seo'] ?? []);

			if ($entityType === 'sections') {
				$update = [];
				foreach ((array)($targets['fields'] ?? []) as $code) {
					$code = (string)$code;
					if (!in_array($code, Config::getAllowedSectionFields(), true)) {
						continue;
					}
					if (!array_key_exists($code, $beforeFields)) {
						continue;
					}
					$update[$code] = $beforeFields[$code];
					if ($code === 'DESCRIPTION') {
						$val = (string)$beforeFields[$code];
						$isHtml = strpos($val, '<') !== false && strpos($val, '>') !== false;
						$update['DESCRIPTION_TYPE'] = $isHtml ? 'html' : 'text';
					}
				}
				foreach ((array)($targets['properties'] ?? []) as $code) {
					$code = (string)$code;
					if (strncmp($code, 'UF_', 3) !== 0 || !array_key_exists($code, $beforeProps)) {
						continue;
					}
					$meta = $metaMap[$code] ?? ['data_type' => 'string'];
					$coerced = FieldCatalog::coercePropertyForSave($meta, $beforeProps[$code]);
					if ($coerced !== null) {
						$update[$code] = $coerced;
					}
				}
				foreach ((array)($targets['images'] ?? []) as $code) {
					$code = (string)$code;
					if (empty($beforeImages[$code]) || !is_array($beforeImages[$code])) {
						continue;
					}
					$fileId = (int)($beforeImages[$code]['id'] ?? 0);
					if ($fileId > 0) {
						$update[$code] = \CFile::MakeFileArray($fileId);
					}
				}
				if ($update) {
					$sec = new \CIBlockSection();
					$sec->Update($entityId, $update);
				}
				$seoUpdate = [];
				foreach ((array)($targets['seo'] ?? []) as $code) {
					$code = (string)$code;
					if (!in_array($code, Config::getAllowedSectionSeo(), true)) {
						continue;
					}
					if (array_key_exists($code, $beforeSeo)) {
						$seoUpdate[$code] = (string)$beforeSeo[$code];
					}
				}
				if ($seoUpdate) {
					$iprop = new \Bitrix\Iblock\InheritedProperty\SectionTemplates($iblockId, $entityId);
					$iprop->set($seoUpdate);
				}
			} else {
				$update = [];
				foreach ((array)($targets['fields'] ?? []) as $code) {
					if (array_key_exists($code, $beforeFields)) {
						$update[$code] = $beforeFields[$code];
						if ($code === 'PREVIEW_TEXT' || $code === 'DETAIL_TEXT') {
							$update[$code . '_TYPE'] = 'text';
						}
					}
				}
				if ($update) {
					$el = new \CIBlockElement();
					// 5th arg bResizePictures=true — honor iblock FROM_DETAIL / SCALE for pictures
					$el->Update($entityId, $update, false, true, true);
				}

				$propUpdate = [];
				foreach ((array)($targets['properties'] ?? []) as $code) {
					if (array_key_exists($code, $beforeProps)) {
						$meta = $metaMap[$code] ?? ['data_type' => 'string'];
						$propUpdate[$code] = FieldCatalog::coercePropertyForSave($meta, $beforeProps[$code]);
					}
				}
				if ($propUpdate) {
					\CIBlockElement::SetPropertyValuesEx($entityId, $iblockId, $propUpdate);
				}
			}

			JobItemTable::update((int)$row['ID'], [
				'STATUS' => 'ready',
				'DATE_UPDATE' => new DateTime(),
			]);
			$rolledBack++;
		}

		self::refreshJobStatus($jobId);
		return ['rolled_back' => $rolledBack];
	}

	/**
	 * @param array<string, array> $metaMap
	 * @param string[]|null $overrideDisabled
	 * @param array $propsOpts job options.properties (create_new / by_code)
	 */
	protected static function applyOneSection(
		int $iblockId,
		array $row,
		array &$metaMap,
		?array $overrideDisabled = null,
		array $propsOpts = []
	): void {
		if (!Loader::includeModule('iblock')) {
			throw new \RuntimeException('iblock module missing');
		}

		$sectionId = (int)$row['ELEMENT_ID'];
		$after = json_decode((string)$row['AFTER_JSON'], true) ?: [];
		$fields = (array)($after['fields'] ?? []);
		$properties = (array)($after['properties'] ?? []);
		$images = (array)($after['images'] ?? []);
		$seo = (array)($after['seo'] ?? []);

		$disabledList = $overrideDisabled !== null
			? $overrideDisabled
			: (is_array($after['_disabled'] ?? null) ? $after['_disabled'] : []);
		$disabled = [];
		foreach ($disabledList as $c) {
			$disabled[trim((string)$c)] = true;
		}
		if ($overrideDisabled !== null) {
			$after['_disabled'] = array_keys($disabled);
			JobItemTable::update((int)$row['ID'], [
				'AFTER_JSON' => json_encode($after, JSON_UNESCAPED_UNICODE),
			]);
		}
		// Поля, пропущенные из‑за «Только пустые», не пишем в каталог.
		foreach ((array)($after['_skipped'] ?? []) as $c) {
			$c = trim((string)$c);
			if ($c !== '') {
				$disabled[$c] = true;
			}
		}

		$update = [];
		$tmpAbsPaths = [];
		foreach (Config::getAllowedSectionFields() as $code) {
			if (!empty($disabled[$code]) || !array_key_exists($code, $fields)) {
				continue;
			}
			$val = trim((string)$fields[$code]);
			$update[$code] = $val;
			if ($code === 'DESCRIPTION') {
				$isHtml = strpos($val, '<') !== false && strpos($val, '>') !== false;
				$update['DESCRIPTION_TYPE'] = $isHtml ? 'html' : 'text';
			}
		}

		$sectionPics = Config::getAllowedSectionImages();
		foreach ($images as $picField => $img) {
			$picField = (string)$picField;
			if (!empty($disabled[$picField]) || !is_array($img)) {
				continue;
			}
			$abs = (string)($img['abs'] ?? '');
			if ($abs === '' && !empty($img['tmp'])) {
				$abs = $_SERVER['DOCUMENT_ROOT'] . $img['tmp'];
			}
			if ($abs === '' || !is_file($abs)) {
				continue;
			}
			$file = \CFile::MakeFileArray($abs);
			$file['MODULE_ID'] = 'iblock';
			$tmpAbsPaths[$abs] = true;
			if (in_array($picField, $sectionPics, true) || strncmp($picField, 'UF_', 3) === 0) {
				$update[$picField] = $file;
			}
		}

		foreach ($properties as $code => $rawVal) {
			$code = (string)$code;
			if ($code === '' || strncmp($code, 'UF_', 3) !== 0 || !empty($disabled[$code])) {
				continue;
			}
			$meta = $metaMap[$code] ?? ['data_type' => 'string'];
			$allowCreateNew = JobService::propertyCreateNewForCode($propsOpts, $code);
			$enumCreated = null;
			$coerced = FieldCatalog::coercePropertyForSave($meta, $rawVal, $allowCreateNew, $enumCreated);
			if ($coerced === null) {
				continue;
			}
			if (is_array($enumCreated) && isset($metaMap[$code])) {
				$metaMap[$code]['enums'][] = $enumCreated;
			}
			$update[$code] = $coerced;
		}

		if ($update) {
			$sec = new \CIBlockSection();
			$ok = $sec->Update($sectionId, $update);
			if (!$ok) {
				throw new \RuntimeException($sec->LAST_ERROR ?: 'Section update failed');
			}
		}

		$seoUpdate = [];
		foreach (Config::getAllowedSectionSeo() as $code) {
			if (!empty($disabled[$code]) || !array_key_exists($code, $seo)) {
				continue;
			}
			$seoUpdate[$code] = trim((string)$seo[$code]);
		}
		if ($seoUpdate) {
			$iprop = new \Bitrix\Iblock\InheritedProperty\SectionTemplates($iblockId, $sectionId);
			$iprop->set($seoUpdate);
		}

		self::cleanupTmpFiles(array_keys($tmpAbsPaths));
	}

	/**
	 * @param array<string, array> $metaMap
	 * @param string[]|null $overrideDisabled
	 * @param array $propsOpts job options.properties (create_new / by_code)
	 */
	protected static function applyOne(
		int $iblockId,
		array $row,
		array &$metaMap,
		?array $overrideDisabled = null,
		array $propsOpts = []
	): void {
		if (!Loader::includeModule('iblock')) {
			throw new \RuntimeException('iblock module missing');
		}

		$elementId = (int)$row['ELEMENT_ID'];
		$after = json_decode((string)$row['AFTER_JSON'], true) ?: [];
		$fields = (array)($after['fields'] ?? []);
		$properties = (array)($after['properties'] ?? []);
		$images = (array)($after['images'] ?? []);
		$seo = (array)($after['seo'] ?? []);

		$disabledList = $overrideDisabled !== null
			? $overrideDisabled
			: (is_array($after['_disabled'] ?? null) ? $after['_disabled'] : []);
		$disabled = [];
		foreach ($disabledList as $c) {
			$disabled[trim((string)$c)] = true;
		}
		if ($overrideDisabled !== null) {
			$after['_disabled'] = array_keys($disabled);
			JobItemTable::update((int)$row['ID'], [
				'AFTER_JSON' => json_encode($after, JSON_UNESCAPED_UNICODE),
			]);
		}
		foreach ((array)($after['_skipped'] ?? []) as $c) {
			$c = trim((string)$c);
			if ($c !== '') {
				$disabled[$c] = true;
			}
		}

		$update = [];
		$tmpAbsPaths = [];
		foreach (Config::getAllowedFields() as $code) {
			if (!empty($disabled[$code])) {
				continue;
			}
			if (array_key_exists($code, $fields)) {
				$val = trim((string)$fields[$code]);
				if ($code === 'ACTIVE') {
					$low = mb_strtolower($val);
					if (in_array($low, ['y', 'да', '1', 'true', 'active', 'активен'], true)) {
						$val = 'Y';
					} elseif (in_array($low, ['n', 'нет', '0', 'false', 'inactive', 'неактивен'], true)) {
						$val = 'N';
					} else {
						$val = 'Y';
					}
				} elseif ($code === 'SORT') {
					$val = max(0, (int)$val ?: 500);
				}
				$update[$code] = $val;
				if ($code === 'PREVIEW_TEXT' || $code === 'DETAIL_TEXT') {
					$isHtml = strpos((string)$val, '<') !== false && strpos((string)$val, '>') !== false;
					$update[$code . '_TYPE'] = $isHtml ? 'html' : 'text';
				}
			}
		}

		$elementPics = ['PREVIEW_PICTURE', 'DETAIL_PICTURE'];
		$fileProps = [];
		foreach ($images as $picField => $img) {
			if (!empty($disabled[$picField]) || !is_array($img)) {
				continue;
			}
			$abs = (string)($img['abs'] ?? '');
			if ($abs === '' && !empty($img['tmp'])) {
				$abs = $_SERVER['DOCUMENT_ROOT'] . $img['tmp'];
			}
			if ($abs === '' || !is_file($abs)) {
				continue;
			}
			$file = \CFile::MakeFileArray($abs);
			$file['MODULE_ID'] = 'iblock';
			$tmpAbsPaths[$abs] = true;
			if (in_array($picField, $elementPics, true)) {
				$update[$picField] = $file;
			} else {
				$fileProps[$picField] = $file;
			}
		}

		if ($update) {
			$el = new \CIBlockElement();
			// bResizePictures=true: apply iblock field rules (FROM_DETAIL → PREVIEW_PICTURE,
			// SCALE/watermarks on PREVIEW/DETAIL). Without it Bitrix skips those defaults.
			$ok = $el->Update($elementId, $update, false, true, true);
			if (!$ok) {
				throw new \RuntimeException($el->LAST_ERROR ?: 'Update failed');
			}
		}

		$propUpdate = [];
		foreach ($properties as $code => $rawVal) {
			if (!empty($disabled[$code])) {
				continue;
			}
			$meta = $metaMap[$code] ?? ['data_type' => 'string'];
			$allowCreateNew = JobService::propertyCreateNewForCode($propsOpts, (string)$code);
			$enumCreated = null;
			$coerced = FieldCatalog::coercePropertyForSave($meta, $rawVal, $allowCreateNew, $enumCreated);
			if ($coerced === null) {
				// Unmatched enum without create_new — leave property unchanged.
				continue;
			}
			if (is_array($enumCreated) && isset($metaMap[$code])) {
				$metaMap[$code]['enums'][] = $enumCreated;
			}
			$propUpdate[$code] = $coerced;
		}
		foreach ($fileProps as $code => $file) {
			if (empty($disabled[$code])) {
				$propUpdate[$code] = $file;
			}
		}
		if ($propUpdate) {
			\CIBlockElement::SetPropertyValuesEx($elementId, $iblockId, $propUpdate);
		}

		$seoUpdate = [];
		foreach (Config::getAllowedSeo() as $code) {
			if (!empty($disabled[$code]) || !array_key_exists($code, $seo)) {
				continue;
			}
			$seoUpdate[$code] = trim((string)$seo[$code]);
		}
		if ($seoUpdate) {
			$iprop = new \Bitrix\Iblock\InheritedProperty\ElementTemplates($iblockId, $elementId);
			$iprop->set($seoUpdate);
		}

		self::cleanupTmpFiles(array_keys($tmpAbsPaths));
	}

	/**
	 * Remove stub mock images from module tmp after successful CFile save.
	 *
	 * @param string[] $absPaths
	 */
	protected static function cleanupTmpFiles(array $absPaths): void
	{
		$tmpRoot = realpath(Config::getTmpDir());
		if ($tmpRoot === false) {
			return;
		}
		foreach ($absPaths as $abs) {
			$real = realpath($abs);
			if ($real === false || !is_file($real)) {
				continue;
			}
			if (strpos($real, $tmpRoot) !== 0) {
				continue;
			}
			@unlink($real);
		}
	}

	public static function refreshJobStatus(int $jobId): void
	{
		$current = JobTable::getById($jobId)->fetch();
		$currentStatus = $current ? (string)$current['STATUS'] : '';

		// Draft / queued are controlled by save/start/promote — do not rewrite from item counts.
		if ($currentStatus === 'draft' || $currentStatus === 'queued') {
			JobTable::update($jobId, [
				'DATE_UPDATE' => new DateTime(),
			]);
			return;
		}

		$counts = [
			'pending' => 0,
			'ready' => 0,
			'applied' => 0,
			'rejected' => 0,
			'error' => 0,
			'skipped' => 0,
			'excluded' => 0,
		];
		$res = JobItemTable::getList([
			'filter' => ['JOB_ID' => $jobId],
			'select' => ['STATUS'],
		]);
		while ($row = $res->fetch()) {
			$status = (string)$row['STATUS'];
			if (isset($counts[$status])) {
				$counts[$status]++;
			}
		}

		// Manual stop must stick while pending leftovers remain.
		if ($currentStatus === 'stopped' && $counts['pending'] > 0) {
			$status = 'stopped';
		} elseif ($counts['pending'] > 0) {
			$status = 'running';
		} elseif ($counts['ready'] > 0) {
			$status = 'ready';
		} elseif (
			($counts['applied'] + $counts['rejected'] + $counts['skipped'] + $counts['error'] + $counts['excluded']) > 0
		) {
			$status = 'done';
		} else {
			$status = 'ready';
		}

		JobTable::update($jobId, [
			'STATUS' => $status,
			'DATE_UPDATE' => new DateTime(),
		]);
	}
}
