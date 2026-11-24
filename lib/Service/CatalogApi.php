<?php
namespace Sok\ContentStudio\Service;

use Bitrix\Main\Loader;

class CatalogApi
{
	/** Element fields that can appear as list columns / filters. */
	protected const ELEMENT_FIELDS = [
		'ID',
		'NAME',
		'ACTIVE',
		'CODE',
		'XML_ID',
		'SORT',
		'TAGS',
		'ACTIVE_FROM',
		'ACTIVE_TO',
		'PREVIEW_TEXT',
		'DETAIL_TEXT',
		'PREVIEW_PICTURE',
		'DETAIL_PICTURE',
		'DATE_CREATE',
		'TIMESTAMP_X',
		'SHOW_COUNTER',
	];

	protected const IMAGE_FIELDS = ['PREVIEW_PICTURE', 'DETAIL_PICTURE'];

	protected const TEXT_FIELDS = ['NAME', 'CODE', 'PREVIEW_TEXT', 'DETAIL_TEXT'];

	/** Section fields usable in list filters / columns. */
	protected const SECTION_FIELDS = [
		'ID',
		'NAME',
		'ACTIVE',
		'CODE',
		'XML_ID',
		'SORT',
		'DESCRIPTION',
		'PICTURE',
		'DETAIL_PICTURE',
		'DATE_CREATE',
		'TIMESTAMP_X',
	];

	protected const SECTION_IMAGE_FIELDS = ['PICTURE', 'DETAIL_PICTURE'];

	public static function getSources(): array
	{
		if (!Loader::includeModule('iblock')) {
			return [];
		}
		$out = [];
		foreach (Config::getIblockIds() as $id) {
			$ib = \CIBlock::GetByID($id)->Fetch();
			if (!$ib) {
				continue;
			}
			$out[] = [
				'id' => (int)$ib['ID'],
				'name' => (string)$ib['NAME'],
				'code' => (string)$ib['CODE'],
			];
		}
		return $out;
	}

	public static function getSections(int $iblockId): array
	{
		if (!Config::isIblockAllowed($iblockId) || !Loader::includeModule('iblock')) {
			return [];
		}
		$out = [];
		$res = \CIBlockSection::GetList(
			['LEFT_MARGIN' => 'ASC'],
			['IBLOCK_ID' => $iblockId, 'ACTIVE' => 'Y'],
			false,
			['ID', 'NAME', 'IBLOCK_SECTION_ID', 'DEPTH_LEVEL', 'CODE']
		);
		while ($s = $res->Fetch()) {
			$out[] = [
				'id' => (int)$s['ID'],
				'name' => (string)$s['NAME'],
				'parent_id' => (int)$s['IBLOCK_SECTION_ID'],
				'depth' => (int)$s['DEPTH_LEVEL'],
				'code' => (string)$s['CODE'],
			];
		}
		return $out;
	}

	/**
	 * Only element IDs for «Выбрать все по фильтру» (без карточек/свойств).
	 *
	 * @return array{ids:int[],total:int,page:int,page_size:int,capped:bool}
	 */
	public static function listElementIds(int $iblockId, array $params): array
	{
		$empty = ['ids' => [], 'total' => 0, 'page' => 1, 'page_size' => 20, 'capped' => false];
		if (!Config::isIblockAllowed($iblockId) || !Loader::includeModule('iblock')) {
			return $empty;
		}

		$ctx = self::buildElementListContext($iblockId, $params);
		$total = (int)\CIBlockElement::GetList([], $ctx['filter'], []);
		$ids = [];
		$res = \CIBlockElement::GetList(
			['SORT' => 'ASC', 'ID' => 'DESC'],
			$ctx['filter'],
			false,
			['nPageSize' => $ctx['page_size'], 'iNumPage' => $ctx['page']],
			['ID']
		);
		while ($row = $res->Fetch()) {
			$id = (int)($row['ID'] ?? 0);
			if ($id > 0) {
				$ids[] = $id;
			}
		}

		return [
			'ids' => $ids,
			'total' => $total,
			'page' => $ctx['page'],
			'page_size' => $ctx['page_size'],
			'capped' => $total > count($ids),
		];
	}

	public static function getProducts(int $iblockId, array $params): array
	{
		if (!Config::isIblockAllowed($iblockId) || !Loader::includeModule('iblock')) {
			return ['items' => [], 'total' => 0, 'page' => 1, 'page_size' => 20];
		}

		$ctx = self::buildElementListContext($iblockId, $params);
		$page = $ctx['page'];
		$pageSize = $ctx['page_size'];
		$filter = $ctx['filter'];
		$propCodes = $ctx['prop_codes'];

		$select = [
			'ID',
			'NAME',
			'ACTIVE',
			'CODE',
			'XML_ID',
			'SORT',
			'TAGS',
			'ACTIVE_FROM',
			'ACTIVE_TO',
			'PREVIEW_TEXT',
			'DETAIL_TEXT',
			'PREVIEW_PICTURE',
			'DETAIL_PICTURE',
			'IBLOCK_SECTION_ID',
			'DATE_CREATE',
			'TIMESTAMP_X',
			'SHOW_COUNTER',
		];
		foreach ($propCodes as $code) {
			$select[] = 'PROPERTY_' . $code;
		}

		$total = (int)\CIBlockElement::GetList([], $filter, []);
		$items = [];
		$iblockType = '';
		$ib = \CIBlock::GetByID($iblockId)->Fetch();
		if (is_array($ib)) {
			$iblockType = (string)($ib['IBLOCK_TYPE_ID'] ?? '');
		}
		$res = \CIBlockElement::GetList(
			['SORT' => 'ASC', 'ID' => 'DESC'],
			$filter,
			false,
			['nPageSize' => $pageSize, 'iNumPage' => $page],
			$select
		);
		while ($row = $res->GetNext()) {
			$previewSrc = '';
			if (!empty($row['PREVIEW_PICTURE'])) {
				$previewSrc = (string)\CFile::GetPath($row['PREVIEW_PICTURE']);
			}
			$detailSrc = '';
			if (!empty($row['DETAIL_PICTURE'])) {
				$detailSrc = (string)\CFile::GetPath($row['DETAIL_PICTURE']);
			}

			$values = [
				'ID' => (string)(int)$row['ID'],
				'NAME' => (string)$row['NAME'],
				'ACTIVE' => (string)($row['ACTIVE'] ?? 'Y'),
				'CODE' => (string)($row['CODE'] ?? ''),
				'XML_ID' => (string)($row['XML_ID'] ?? ''),
				'SORT' => (string)($row['SORT'] ?? ''),
				'TAGS' => (string)($row['TAGS'] ?? ''),
				'ACTIVE_FROM' => (string)($row['ACTIVE_FROM'] ?? ''),
				'ACTIVE_TO' => (string)($row['ACTIVE_TO'] ?? ''),
				'PREVIEW_TEXT' => self::plainText((string)$row['~PREVIEW_TEXT']),
				'DETAIL_TEXT' => self::plainText((string)$row['~DETAIL_TEXT']),
				'PREVIEW_PICTURE' => $previewSrc,
				'DETAIL_PICTURE' => $detailSrc,
				'DATE_CREATE' => (string)($row['DATE_CREATE'] ?? ''),
				'TIMESTAMP_X' => (string)($row['TIMESTAMP_X'] ?? ''),
				'SHOW_COUNTER' => (string)(int)($row['SHOW_COUNTER'] ?? 0),
			];
			$filePropCodes = self::filePropertyCodes($iblockId, $propCodes);
			foreach ($propCodes as $code) {
				$key = 'PROPERTY_' . $code . '_VALUE';
				$raw = $row[$key] ?? ($row['~' . $key] ?? '');
				if (in_array($code, $filePropCodes, true)) {
					$values[$code] = self::fileValueToSrc($raw);
					continue;
				}
				if (is_array($raw)) {
					$raw = implode(', ', array_map('strval', $raw));
				}
				$values[$code] = trim((string)$raw);
			}

			$artnumber = (string)($values['ARTNUMBER'] ?? '');
			$elementId = (int)$row['ID'];
			$sectionId = (int)$row['IBLOCK_SECTION_ID'];
			$detailUrl = trim((string)($row['DETAIL_PAGE_URL'] ?? ''));
			if ($detailUrl === '') {
				$detailUrl = '/bitrix/admin/iblock_element_edit.php?' . http_build_query([
					'IBLOCK_ID' => $iblockId,
					'type' => $iblockType,
					'lang' => LANGUAGE_ID,
					'ID' => $elementId,
					'find_section_section' => $sectionId,
				]);
			}

			$items[] = [
				'id' => $elementId,
				'name' => (string)$row['NAME'],
				'section_id' => $sectionId,
				'preview_text' => (string)$row['~PREVIEW_TEXT'],
				'has_preview_text' => trim(self::plainText((string)$row['~PREVIEW_TEXT'])) !== '',
				'has_image' => $previewSrc !== '',
				'image' => $previewSrc,
				'image_full' => $previewSrc ?: $detailSrc,
				'artnumber' => $artnumber,
				'detail_url' => $detailUrl,
				'values' => $values,
			];
		}

		return [
			'items' => $items,
			'total' => $total,
			'page' => $page,
			'page_size' => $pageSize,
		];
	}

	public static function resolveElementIds(int $iblockId, array $params): array
	{
		$mode = (string)($params['selection_mode'] ?? 'ids');
		if ($mode === 'ids') {
			return array_values(array_unique(array_filter(array_map('intval', (array)($params['ids'] ?? [])))));
		}

		$params['page'] = 1;
		$params['page_size'] = Config::getLimitSelectMax();
		$data = self::listElementIds($iblockId, $params);
		return array_values(array_map('intval', (array)($data['ids'] ?? [])));
	}

	/**
	 * @return array{filter:array,page:int,page_size:int,prop_codes:string[]}
	 */
	protected static function buildElementListContext(int $iblockId, array $params): array
	{
		$page = max(1, (int)($params['page'] ?? 1));
		$pageSize = min(Config::getLimitSelectMax(), max(1, (int)($params['page_size'] ?? 20)));
		$sectionId = (int)($params['section_id'] ?? 0);
		$q = trim((string)($params['q'] ?? ''));
		$includeSubsections = !isset($params['include_subsections'])
			|| $params['include_subsections'] === true
			|| $params['include_subsections'] === 1
			|| $params['include_subsections'] === '1'
			|| $params['include_subsections'] === 'Y'
			|| $params['include_subsections'] === 'y'
			|| $params['include_subsections'] === 'true';

		$filters = self::normalizeFilters($params);
		$extraCodes = self::normalizeColumnCodes($params['columns'] ?? null);
		$propCodes = self::propertyCodesNeeded($iblockId, $filters, $extraCodes);

		$filter = [
			'IBLOCK_ID' => $iblockId,
			'CHECK_PERMISSIONS' => 'N',
		];
		if ($sectionId > 0) {
			$filter['SECTION_ID'] = $sectionId;
			$filter['INCLUDE_SUBSECTIONS'] = $includeSubsections ? 'Y' : 'N';
		}
		if ($q !== '') {
			$filter['%NAME'] = $q;
		}
		self::applyFiltersToBitrix($filter, $filters);

		return [
			'filter' => $filter,
			'page' => $page,
			'page_size' => $pageSize,
			'prop_codes' => $propCodes,
		];
	}

	/**
	 * List direct child sections of a parent (or top-level when parent_id=0).
	 * Does not flatten the tree — include_subsections is for scope expansion only.
	 *
	 * @return array{items: array<int, array>, total: int, page: int, page_size: int}
	 */
	public static function getSectionList(int $iblockId, array $params): array
	{
		if (!Config::isIblockAllowed($iblockId) || !Loader::includeModule('iblock')) {
			return ['items' => [], 'total' => 0, 'page' => 1, 'page_size' => 20];
		}

		$page = max(1, (int)($params['page'] ?? 1));
		$pageSize = min(Config::getLimitSelectMax(), max(1, (int)($params['page_size'] ?? 20)));
		$parentId = (int)($params['section_id'] ?? $params['parent_id'] ?? 0);
		$q = trim((string)($params['q'] ?? ''));

		$filter = [
			'IBLOCK_ID' => $iblockId,
			'CHECK_PERMISSIONS' => 'N',
		];
		if ($parentId > 0) {
			$filter['SECTION_ID'] = $parentId;
		} else {
			$filter['SECTION_ID'] = false;
		}
		if ($q !== '') {
			$filter['%NAME'] = $q;
		}
		$filters = self::normalizeFilters($params);
		self::applySectionFiltersToBitrix($filter, $filters);

		$iblockType = '';
		$ib = \CIBlock::GetByID($iblockId)->Fetch();
		if (is_array($ib)) {
			$iblockType = (string)($ib['IBLOCK_TYPE_ID'] ?? '');
		}

		$select = [
			'ID',
			'NAME',
			'CODE',
			'XML_ID',
			'ACTIVE',
			'SORT',
			'IBLOCK_SECTION_ID',
			'DEPTH_LEVEL',
			'DESCRIPTION',
			'PICTURE',
			'DETAIL_PICTURE',
			'DATE_CREATE',
			'TIMESTAMP_X',
		];
		foreach ($filters as $row) {
			$field = (string)($row['field'] ?? '');
			if ($field !== '' && strncmp($field, 'UF_', 3) === 0 && !in_array($field, $select, true)) {
				$select[] = $field;
			}
		}
		$extraCodes = self::normalizeColumnCodes($params['columns'] ?? null);
		foreach ($extraCodes as $code) {
			if (strncmp($code, 'UF_', 3) === 0 && !in_array($code, $select, true)) {
				$select[] = $code;
			}
		}

		$items = [];
		$res = \CIBlockSection::GetList(
			['SORT' => 'ASC', 'NAME' => 'ASC', 'ID' => 'ASC'],
			$filter,
			false,
			$select,
			['nPageSize' => $pageSize, 'iNumPage' => $page]
		);
		$total = (int)($res->NavRecordCount ?? 0);
		while ($row = $res->GetNext()) {
			$pictureSrc = '';
			if (!empty($row['PICTURE'])) {
				$pictureSrc = (string)\CFile::GetPath($row['PICTURE']);
			}
			$detailSrc = '';
			if (!empty($row['DETAIL_PICTURE'])) {
				$detailSrc = (string)\CFile::GetPath($row['DETAIL_PICTURE']);
			}
			$description = self::plainText((string)($row['~DESCRIPTION'] ?? $row['DESCRIPTION'] ?? ''));
			$sectionId = (int)$row['ID'];
			$detailUrl = '/bitrix/admin/iblock_section_edit.php?' . http_build_query([
				'IBLOCK_ID' => $iblockId,
				'type' => $iblockType,
				'lang' => LANGUAGE_ID,
				'ID' => $sectionId,
				'find_section_section' => (int)($row['IBLOCK_SECTION_ID'] ?? 0),
			]);

			$values = [
				'ID' => (string)$sectionId,
				'NAME' => (string)$row['NAME'],
				'ACTIVE' => (string)($row['ACTIVE'] ?? 'Y'),
				'CODE' => (string)($row['CODE'] ?? ''),
				'XML_ID' => (string)($row['XML_ID'] ?? ''),
				'SORT' => (string)($row['SORT'] ?? ''),
				'DESCRIPTION' => $description,
				'PICTURE' => $pictureSrc,
				'DETAIL_PICTURE' => $detailSrc,
				'DATE_CREATE' => (string)($row['DATE_CREATE'] ?? ''),
				'TIMESTAMP_X' => (string)($row['TIMESTAMP_X'] ?? ''),
			];
			foreach ($select as $code) {
				if (strncmp($code, 'UF_', 3) !== 0) {
					continue;
				}
				$raw = $row[$code] ?? ($row['~' . $code] ?? '');
				if (is_array($raw)) {
					$raw = implode(', ', array_map('strval', $raw));
				}
				$values[$code] = trim((string)$raw);
			}

			$items[] = [
				'id' => $sectionId,
				'name' => (string)$row['NAME'],
				'section_id' => (int)($row['IBLOCK_SECTION_ID'] ?? 0),
				'depth' => (int)($row['DEPTH_LEVEL'] ?? 0),
				'preview_text' => (string)($row['~DESCRIPTION'] ?? ''),
				'has_preview_text' => $description !== '',
				'has_image' => $pictureSrc !== '',
				'image' => $pictureSrc,
				'image_full' => $pictureSrc ?: $detailSrc,
				'artnumber' => '',
				'detail_url' => $detailUrl,
				'values' => $values,
			];
		}

		return [
			'items' => $items,
			'total' => $total,
			'page' => $page,
			'page_size' => $pageSize,
		];
	}

	/**
	 * @param array $filter
	 * @param array<int, array{field:string,op:string,value:string}> $filters
	 */
	protected static function applySectionFiltersToBitrix(array &$filter, array $filters): void
	{
		foreach ($filters as $row) {
			$field = $row['field'];
			$op = $row['op'];
			$value = $row['value'];
			$isSection = in_array($field, self::SECTION_FIELDS, true);
			$isUf = strncmp($field, 'UF_', 3) === 0;
			if (!$isSection && !$isUf) {
				continue;
			}
			$key = $field;

			if ($op === 'empty') {
				$filter[$key] = false;
				continue;
			}
			if ($op === 'not_empty') {
				$filter['!' . $key] = false;
				continue;
			}
			if ($value === '') {
				continue;
			}
			if ($op === 'contains') {
				if (in_array($field, self::SECTION_IMAGE_FIELDS, true)) {
					continue;
				}
				$filter['%' . $key] = $value;
				continue;
			}
			if ($op === 'eq') {
				if ($field === 'ACTIVE') {
					$low = mb_strtolower($value);
					if (in_array($low, ['y', 'да', '1', 'true', 'active', 'активен'], true)) {
						$value = 'Y';
					} elseif (in_array($low, ['n', 'нет', '0', 'false', 'inactive', 'неактивен'], true)) {
						$value = 'N';
					}
				}
				$filter[$key] = $value;
			}
		}
	}

	/**
	 * Resolve section IDs for a job scope.
	 * UI sends the final id list (already expanded via «Выбрать всё дерево» / «+ вложенные»).
	 * include_subsections is ignored for mode=ids — kept only as a legacy no-op.
	 *
	 * @return int[]
	 */
	/**
	 * Only section IDs for «Выбрать все по фильтру» (без описаний/картинок).
	 *
	 * @return array{ids:int[],total:int,page:int,page_size:int,capped:bool}
	 */
	public static function listSectionIds(int $iblockId, array $params): array
	{
		$empty = ['ids' => [], 'total' => 0, 'page' => 1, 'page_size' => 20, 'capped' => false];
		if (!Config::isIblockAllowed($iblockId) || !Loader::includeModule('iblock')) {
			return $empty;
		}

		$page = max(1, (int)($params['page'] ?? 1));
		$pageSize = min(Config::getLimitSelectMax(), max(1, (int)($params['page_size'] ?? 20)));
		$parentId = (int)($params['section_id'] ?? $params['parent_id'] ?? 0);
		$q = trim((string)($params['q'] ?? ''));

		$filter = [
			'IBLOCK_ID' => $iblockId,
			'CHECK_PERMISSIONS' => 'N',
		];
		if ($parentId > 0) {
			$filter['SECTION_ID'] = $parentId;
		} else {
			$filter['SECTION_ID'] = false;
		}
		if ($q !== '') {
			$filter['%NAME'] = $q;
		}
		$filters = self::normalizeFilters($params);
		self::applySectionFiltersToBitrix($filter, $filters);

		$select = ['ID'];
		foreach ($filters as $row) {
			$field = (string)($row['field'] ?? '');
			if ($field !== '' && strncmp($field, 'UF_', 3) === 0 && !in_array($field, $select, true)) {
				$select[] = $field;
			}
		}

		$ids = [];
		$res = \CIBlockSection::GetList(
			['SORT' => 'ASC', 'NAME' => 'ASC', 'ID' => 'ASC'],
			$filter,
			false,
			$select,
			['nPageSize' => $pageSize, 'iNumPage' => $page]
		);
		$total = (int)($res->NavRecordCount ?? 0);
		while ($row = $res->Fetch()) {
			$id = (int)($row['ID'] ?? 0);
			if ($id > 0) {
				$ids[] = $id;
			}
		}

		return [
			'ids' => $ids,
			'total' => $total,
			'page' => $page,
			'page_size' => $pageSize,
			'capped' => $total > count($ids),
		];
	}

	public static function resolveSectionIds(int $iblockId, array $params): array
	{
		$mode = (string)($params['selection_mode'] ?? 'ids');

		if ($mode === 'ids') {
			return array_values(array_unique(array_filter(array_map('intval', (array)($params['ids'] ?? [])))));
		}

		$params['page'] = 1;
		$params['page_size'] = Config::getLimitSelectMax();
		$data = self::listSectionIds($iblockId, $params);
		return array_values(array_map('intval', (array)($data['ids'] ?? [])));
	}

	/**
	 * @param int[] $sectionIds
	 * @return int[]
	 */
	public static function expandSectionDescendants(int $iblockId, array $sectionIds): array
	{
		$sectionIds = array_values(array_unique(array_filter(array_map('intval', $sectionIds))));
		if (!$sectionIds || !Loader::includeModule('iblock')) {
			return $sectionIds;
		}

		$all = self::getSections($iblockId);
		$byParent = [];
		foreach ($all as $s) {
			$pid = (int)($s['parent_id'] ?? 0);
			$byParent[$pid][] = (int)$s['id'];
		}

		$out = [];
		$queue = $sectionIds;
		$seen = [];
		while ($queue) {
			$id = (int)array_shift($queue);
			if ($id <= 0 || isset($seen[$id])) {
				continue;
			}
			$seen[$id] = true;
			$out[] = $id;
			foreach ($byParent[$id] ?? [] as $childId) {
				if (!isset($seen[$childId])) {
					$queue[] = $childId;
				}
			}
		}

		return $out;
	}

	/**
	 * Count selected + expanded descendants without building full list twice on UI.
	 *
	 * @param int[] $sectionIds
	 * @return array{selected: int, expanded: int}
	 */
	public static function countSectionScope(int $iblockId, array $sectionIds, bool $includeSubsections): array
	{
		$sectionIds = array_values(array_unique(array_filter(array_map('intval', $sectionIds))));
		$selected = count($sectionIds);
		if (!$includeSubsections) {
			return ['selected' => $selected, 'expanded' => $selected];
		}
		$expanded = count(self::expandSectionDescendants($iblockId, $sectionIds));
		return ['selected' => $selected, 'expanded' => $expanded];
	}

	protected static function truthy($value): bool
	{
		return $value === true
			|| $value === 1
			|| $value === '1'
			|| $value === 'Y'
			|| $value === 'y'
			|| $value === 'true';
	}

	/**
	 * @param array $params
	 * @return array<int, array{field:string,op:string,value:string}>
	 */
	protected static function normalizeFilters(array $params): array
	{
		$out = [];
		$raw = $params['filters'] ?? null;
		if (is_array($raw)) {
			foreach ($raw as $row) {
				if (!is_array($row)) {
					continue;
				}
				$field = trim((string)($row['field'] ?? ''));
				$op = strtolower(trim((string)($row['op'] ?? '')));
				$value = trim((string)($row['value'] ?? ''));
				if ($field === '' || $op === '') {
					continue;
				}
				if (!in_array($op, ['empty', 'not_empty', 'contains', 'eq'], true)) {
					continue;
				}
				$out[] = [
					'field' => $field,
					'op' => $op,
					'value' => $value,
				];
			}
		}

		// Legacy checkboxes from older UI.
		if (!empty($params['empty_preview'])) {
			$out[] = ['field' => 'PREVIEW_TEXT', 'op' => 'empty', 'value' => ''];
		}
		if (!empty($params['empty_image'])) {
			$out[] = ['field' => 'PREVIEW_PICTURE', 'op' => 'empty', 'value' => ''];
		}

		return $out;
	}

	/**
	 * @param mixed $raw
	 * @return string[]
	 */
	protected static function normalizeColumnCodes($raw): array
	{
		if (!is_array($raw)) {
			return [];
		}
		$out = [];
		foreach ($raw as $code) {
			$code = trim((string)$code);
			if ($code === '' || $code === 'photo' || $code === 'name' || $code === 'filled') {
				continue;
			}
			if ($code === 'artnumber') {
				$code = 'ARTNUMBER';
			}
			$out[] = $code;
		}
		return array_values(array_unique($out));
	}

	/**
	 * @param array<int, array{field:string,op:string,value:string}> $filters
	 * @param string[] $extraCodes
	 * @return string[]
	 */
	protected static function propertyCodesNeeded(int $iblockId, array $filters, array $extraCodes): array
	{
		$codes = ['ARTNUMBER'];
		foreach ($extraCodes as $code) {
			if (!in_array($code, self::ELEMENT_FIELDS, true)) {
				$codes[] = $code;
			}
		}
		foreach ($filters as $row) {
			$field = $row['field'];
			if (!in_array($field, self::ELEMENT_FIELDS, true)) {
				$codes[] = $field;
			}
		}

		// Keep only real properties of this iblock (plus ARTNUMBER if present).
		$map = FieldCatalog::getMap($iblockId);
		$out = [];
		foreach (array_unique($codes) as $code) {
			if ($code === 'ARTNUMBER' || (isset($map[$code]) && ($map[$code]['group'] ?? '') === 'property')) {
				$out[] = $code;
			} elseif (!in_array($code, self::ELEMENT_FIELDS, true) && isset($map[$code])) {
				$out[] = $code;
			}
		}
		return array_values(array_unique($out));
	}

	/**
	 * @param array $filter
	 * @param array<int, array{field:string,op:string,value:string}> $filters
	 */
	protected static function applyFiltersToBitrix(array &$filter, array $filters): void
	{
		foreach ($filters as $row) {
			$field = $row['field'];
			$op = $row['op'];
			$value = $row['value'];
			$isElement = in_array($field, self::ELEMENT_FIELDS, true);
			$key = $isElement ? $field : ('PROPERTY_' . $field);

			if ($op === 'empty') {
				$filter[$key] = false;
				continue;
			}
			if ($op === 'not_empty') {
				$filter['!' . $key] = false;
				continue;
			}
			if ($value === '') {
				continue;
			}
			if ($op === 'contains') {
				if (in_array($field, self::IMAGE_FIELDS, true)) {
					continue;
				}
				$filter['%' . $key] = $value;
				continue;
			}
			if ($op === 'eq') {
				if ($field === 'ACTIVE') {
					$low = mb_strtolower($value);
					if (in_array($low, ['y', 'да', '1', 'true', 'active', 'активен'], true)) {
						$value = 'Y';
					} elseif (in_array($low, ['n', 'нет', '0', 'false', 'inactive', 'неактивен'], true)) {
						$value = 'N';
					}
				}
				$filter[$key] = $value;
			}
		}
	}

	protected static function plainText(string $html): string
	{
		$text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$text = preg_replace('/\s+/u', ' ', $text) ?? $text;
		return trim($text);
	}

	/**
	 * @param string[] $propCodes
	 * @return string[]
	 */
	protected static function filePropertyCodes(int $iblockId, array $propCodes): array
	{
		if (!$propCodes) {
			return [];
		}
		$map = FieldCatalog::getMap($iblockId);
		$out = [];
		foreach ($propCodes as $code) {
			$meta = $map[$code] ?? null;
			if ($meta && (($meta['data_type'] ?? '') === 'image' || ($meta['property_type'] ?? '') === 'F')) {
				$out[] = $code;
			}
		}
		return $out;
	}

	/**
	 * @param mixed $raw
	 */
	protected static function fileValueToSrc($raw): string
	{
		$fileId = 0;
		if (is_array($raw)) {
			$first = reset($raw);
			$fileId = (int)$first;
		} else {
			$fileId = (int)$raw;
		}
		if ($fileId <= 0) {
			return '';
		}
		$path = (string)\CFile::GetPath($fileId);
		return $path ?: '';
	}
}
