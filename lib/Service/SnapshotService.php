<?php
namespace Sok\ContentStudio\Service;

use Bitrix\Main\Loader;

class SnapshotService
{
	/**
	 * @param string[]|null $propertyCodes null = no properties (caller should pass target codes)
	 * @param string[] $imageCodes element picture fields and/or file property codes
	 */
	/**
	 * @param array{load_seo?:bool} $options load_seo=false пропускает InheritedProperty (для classify/estimate)
	 */
	public static function capture(
		int $iblockId,
		int $elementId,
		?array $propertyCodes = null,
		?array $imageCodes = null,
		array $options = []
	): ?array {
		if (!Loader::includeModule('iblock')) {
			return null;
		}

		$res = \CIBlockElement::GetList(
			[],
			['IBLOCK_ID' => $iblockId, 'ID' => $elementId],
			false,
			false,
			[
				'ID',
				'NAME',
				'ACTIVE',
				'CODE',
				'XML_ID',
				'SORT',
				'TAGS',
				'ACTIVE_FROM',
				'ACTIVE_TO',
				'DATE_CREATE',
				'TIMESTAMP_X',
				'PREVIEW_TEXT',
				'DETAIL_TEXT',
				'PREVIEW_PICTURE',
				'DETAIL_PICTURE',
			]
		);
		$f = $res->GetNext();
		if (!$f) {
			return null;
		}

		if ($propertyCodes === null) {
			$propertyCodes = Config::getAllowedProperties();
		}
		$propertyCodes = array_values(array_unique(array_filter(array_map('strval', $propertyCodes))));

		$properties = [];
		foreach ($propertyCodes as $code) {
			$propRes = \CIBlockElement::GetProperty($iblockId, $elementId, ['sort' => 'asc'], ['CODE' => $code]);
			$values = [];
			while ($prop = $propRes->Fetch()) {
				$raw = $prop['VALUE'] ?? null;
				if ($raw === '' || $raw === null || $raw === false) {
					continue;
				}
				if (($prop['PROPERTY_TYPE'] ?? '') === 'L' && !empty($prop['VALUE_ENUM'])) {
					$values[] = (string)$prop['VALUE_ENUM'];
				} elseif (is_array($raw) && array_key_exists('TEXT', $raw)) {
					$values[] = (string)$raw['TEXT'];
				} elseif (is_array($raw)) {
					$values[] = implode(', ', $raw);
				} else {
					$values[] = (string)$raw;
				}
			}
			$properties[$code] = $values ? implode(', ', $values) : '';
		}

		$elementImageCodes = ['PREVIEW_PICTURE', 'DETAIL_PICTURE'];
		if ($imageCodes === null) {
			$imageCodes = $elementImageCodes;
		}
		$imageCodes = array_values(array_unique(array_filter(array_map('strval', $imageCodes))));

		$images = [];
		foreach ($imageCodes as $code) {
			if (in_array($code, $elementImageCodes, true)) {
				$fileId = (int)($f[$code] ?? 0);
				$images[$code] = [
					'id' => $fileId,
					'src' => $fileId ? (string)\CFile::GetPath($fileId) : '',
				];
				continue;
			}
			// File property
			$propRes = \CIBlockElement::GetProperty($iblockId, $elementId, ['sort' => 'asc'], ['CODE' => $code]);
			$fileId = 0;
			if ($prop = $propRes->Fetch()) {
				$fileId = (int)($prop['VALUE'] ?? 0);
			}
			$images[$code] = [
				'id' => $fileId,
				'src' => $fileId ? (string)\CFile::GetPath($fileId) : '',
			];
		}

		$seo = [];
		foreach (Config::getAllowedSeo() as $code) {
			$seo[$code] = '';
		}
		$loadSeo = !array_key_exists('load_seo', $options) || !empty($options['load_seo']);
		if ($loadSeo) {
			try {
				$iprop = new \Bitrix\Iblock\InheritedProperty\ElementTemplates($iblockId, $elementId);
				$stored = $iprop->get();
				foreach ($seo as $code => $_) {
					if (isset($stored[$code]['TEMPLATE'])) {
						$seo[$code] = (string)$stored[$code]['TEMPLATE'];
					}
				}
			} catch (\Throwable $e) {
				// SEO optional if IPROPERTY API unavailable
			}
		}

		return [
			'fields' => [
				'ID' => (string)(int)$f['ID'],
				'NAME' => (string)$f['NAME'],
				'ACTIVE' => (string)($f['ACTIVE'] ?? 'Y'),
				'CODE' => (string)($f['CODE'] ?? ''),
				'XML_ID' => (string)($f['XML_ID'] ?? ''),
				'SORT' => (string)($f['SORT'] ?? ''),
				'TAGS' => (string)($f['TAGS'] ?? ''),
				'ACTIVE_FROM' => (string)($f['ACTIVE_FROM'] ?? ''),
				'ACTIVE_TO' => (string)($f['ACTIVE_TO'] ?? ''),
				'DATE_CREATE' => (string)($f['DATE_CREATE'] ?? ''),
				'TIMESTAMP_X' => (string)($f['TIMESTAMP_X'] ?? ''),
				'PREVIEW_TEXT' => (string)$f['~PREVIEW_TEXT'],
				'DETAIL_TEXT' => (string)$f['~DETAIL_TEXT'],
			],
			'properties' => $properties,
			'images' => $images,
			'seo' => $seo,
		];
	}

	/**
	 * Пакетный лёгкий peek для only_empty / прогноза (без SEO и без CFile::GetPath).
	 *
	 * @param int[] $elementIds
	 * @param string[] $fieldCodes
	 * @param string[] $propertyCodes
	 * @param string[] $imageCodes
	 * @return array<int, array> elementId => before-like
	 */
	public static function batchPeekElements(
		int $iblockId,
		array $elementIds,
		array $fieldCodes,
		array $propertyCodes,
		array $imageCodes
	): array {
		if (!Loader::includeModule('iblock') || $iblockId <= 0 || !$elementIds) {
			return [];
		}

		$elementIds = array_values(array_unique(array_filter(array_map('intval', $elementIds))));
		$fieldCodes = array_values(array_unique(array_filter(array_map('strval', $fieldCodes))));
		$propertyCodes = array_values(array_unique(array_filter(array_map('strval', $propertyCodes))));
		$imageCodes = array_values(array_unique(array_filter(array_map('strval', $imageCodes))));
		$elementImageCodes = ['PREVIEW_PICTURE', 'DETAIL_PICTURE'];
		$filePropCodes = [];
		foreach ($imageCodes as $code) {
			if (!in_array($code, $elementImageCodes, true)) {
				$filePropCodes[] = $code;
			}
		}
		$propFetchCodes = array_values(array_unique(array_merge($propertyCodes, $filePropCodes)));

		$select = ['ID', 'NAME'];
		$textFields = ['PREVIEW_TEXT', 'DETAIL_TEXT', 'NAME', 'CODE', 'TAGS'];
		foreach ($fieldCodes as $code) {
			if (in_array($code, $textFields, true) && !in_array($code, $select, true)) {
				$select[] = $code;
			}
		}
		foreach ($imageCodes as $code) {
			if (in_array($code, $elementImageCodes, true) && !in_array($code, $select, true)) {
				$select[] = $code;
			}
		}
		if (!in_array('PREVIEW_TEXT', $select, true) && in_array('PREVIEW_TEXT', $fieldCodes, true)) {
			$select[] = 'PREVIEW_TEXT';
		}
		if (!in_array('DETAIL_TEXT', $select, true) && in_array('DETAIL_TEXT', $fieldCodes, true)) {
			$select[] = 'DETAIL_TEXT';
		}

		$out = [];
		foreach (array_chunk($elementIds, 500) as $chunk) {
			$res = \CIBlockElement::GetList(
				[],
				['IBLOCK_ID' => $iblockId, 'ID' => $chunk, 'CHECK_PERMISSIONS' => 'N'],
				false,
				false,
				$select
			);
			$chunkProps = [];
			if ($propFetchCodes) {
				try {
					\CIBlockElement::GetPropertyValuesArray(
						$chunkProps,
						$iblockId,
						['ID' => $chunk],
						['CODE' => $propFetchCodes],
						['USE_PROPERTY_ID' => 'N']
					);
				} catch (\Throwable $e) {
					$chunkProps = [];
				}
			}
			while ($f = $res->Fetch()) {
				$id = (int)($f['ID'] ?? 0);
				if ($id <= 0) {
					continue;
				}
				$fields = [
					'ID' => (string)$id,
					'NAME' => (string)($f['NAME'] ?? ''),
					'PREVIEW_TEXT' => (string)($f['PREVIEW_TEXT'] ?? ''),
					'DETAIL_TEXT' => (string)($f['DETAIL_TEXT'] ?? ''),
				];
				foreach ($fieldCodes as $code) {
					if (!array_key_exists($code, $fields) && array_key_exists($code, $f)) {
						$fields[$code] = is_scalar($f[$code]) ? (string)$f[$code] : '';
					}
				}

				$properties = [];
				$propRow = is_array($chunkProps[$id] ?? null) ? $chunkProps[$id] : [];
				foreach ($propertyCodes as $code) {
					$properties[$code] = self::flattenPropertyPeek($propRow[$code] ?? null);
				}

				$images = [];
				foreach ($imageCodes as $code) {
					$fileId = 0;
					if (in_array($code, $elementImageCodes, true)) {
						$fileId = (int)($f[$code] ?? 0);
					} else {
						$fileId = self::fileIdFromPropertyPeek($propRow[$code] ?? null);
					}
					$images[$code] = ['id' => $fileId, 'src' => ''];
				}

				$out[$id] = [
					'fields' => $fields,
					'properties' => $properties,
					'images' => $images,
					'seo' => [],
				];
			}
		}

		return $out;
	}

	/**
	 * @param mixed $prop
	 */
	protected static function flattenPropertyPeek($prop): string
	{
		if ($prop === null || $prop === '' || $prop === false) {
			return '';
		}
		if (!is_array($prop)) {
			return trim((string)$prop);
		}
		// GetPropertyValuesArray: CODE => ['VALUE' => ...] or list of values
		if (array_key_exists('VALUE', $prop) || array_key_exists('VALUE_ENUM', $prop)) {
			$raw = $prop['VALUE_ENUM'] ?? $prop['VALUE'] ?? '';
			if (is_array($raw) && array_key_exists('TEXT', $raw)) {
				return trim((string)$raw['TEXT']);
			}
			if (is_array($raw)) {
				return trim(implode(', ', array_map('strval', $raw)));
			}
			return trim((string)$raw);
		}
		$parts = [];
		foreach ($prop as $row) {
			if (!is_array($row)) {
				$v = trim((string)$row);
				if ($v !== '') {
					$parts[] = $v;
				}
				continue;
			}
			$raw = $row['VALUE_ENUM'] ?? $row['VALUE'] ?? '';
			if (is_array($raw) && array_key_exists('TEXT', $raw)) {
				$v = trim((string)$raw['TEXT']);
			} elseif (is_array($raw)) {
				$v = trim(implode(', ', array_map('strval', $raw)));
			} else {
				$v = trim((string)$raw);
			}
			if ($v !== '') {
				$parts[] = $v;
			}
		}
		return $parts ? implode(', ', $parts) : '';
	}

	/**
	 * @param mixed $prop
	 */
	protected static function fileIdFromPropertyPeek($prop): int
	{
		if ($prop === null || $prop === '' || $prop === false) {
			return 0;
		}
		if (!is_array($prop)) {
			return (int)$prop;
		}
		if (array_key_exists('VALUE', $prop)) {
			return (int)$prop['VALUE'];
		}
		foreach ($prop as $row) {
			if (!is_array($row)) {
				$id = (int)$row;
				if ($id > 0) {
					return $id;
				}
				continue;
			}
			$id = (int)($row['VALUE'] ?? 0);
			if ($id > 0) {
				return $id;
			}
		}
		return 0;
	}

	/**
	 * @param int[] $sectionIds
	 * @param string[] $fieldCodes
	 * @param string[] $ufCodes
	 * @param string[] $imageCodes
	 * @return array<int, array>
	 */
	public static function batchPeekSections(
		int $iblockId,
		array $sectionIds,
		array $fieldCodes,
		array $ufCodes,
		array $imageCodes
	): array {
		if (!Loader::includeModule('iblock') || $iblockId <= 0 || !$sectionIds) {
			return [];
		}

		$sectionIds = array_values(array_unique(array_filter(array_map('intval', $sectionIds))));
		$fieldCodes = array_values(array_unique(array_filter(array_map('strval', $fieldCodes))));
		$ufCodes = array_values(array_unique(array_filter(array_map('strval', $ufCodes))));
		$imageCodes = array_values(array_unique(array_filter(array_map('strval', $imageCodes))));
		$sectionImageCodes = ['PICTURE', 'DETAIL_PICTURE'];

		$select = ['ID', 'NAME', 'DESCRIPTION'];
		foreach ($imageCodes as $code) {
			if (in_array($code, $sectionImageCodes, true) && !in_array($code, $select, true)) {
				$select[] = $code;
			}
			if (strncmp($code, 'UF_', 3) === 0 && !in_array($code, $select, true)) {
				$select[] = $code;
			}
		}
		foreach ($ufCodes as $code) {
			if (strncmp($code, 'UF_', 3) === 0 && !in_array($code, $select, true)) {
				$select[] = $code;
			}
		}

		$out = [];
		foreach (array_chunk($sectionIds, 500) as $chunk) {
			$res = \CIBlockSection::GetList(
				[],
				['IBLOCK_ID' => $iblockId, 'ID' => $chunk, 'CHECK_PERMISSIONS' => 'N'],
				false,
				$select
			);
			while ($f = $res->Fetch()) {
				$id = (int)($f['ID'] ?? 0);
				if ($id <= 0) {
					continue;
				}
				$fields = [
					'ID' => (string)$id,
					'NAME' => (string)($f['NAME'] ?? ''),
					'DESCRIPTION' => (string)($f['DESCRIPTION'] ?? ''),
				];
				foreach ($fieldCodes as $code) {
					if (!array_key_exists($code, $fields) && array_key_exists($code, $f)) {
						$fields[$code] = is_scalar($f[$code]) ? (string)$f[$code] : '';
					}
				}
				$properties = [];
				foreach ($ufCodes as $code) {
					$raw = $f[$code] ?? '';
					if (is_array($raw)) {
						$raw = implode(', ', array_map('strval', $raw));
					}
					$properties[$code] = trim((string)$raw);
				}
				$images = [];
				foreach ($imageCodes as $code) {
					$fileId = (int)($f[$code] ?? 0);
					$images[$code] = ['id' => $fileId, 'src' => ''];
				}
				$out[$id] = [
					'fields' => $fields,
					'properties' => $properties,
					'images' => $images,
					'seo' => [],
					'entity_type' => 'sections',
				];
			}
		}

		return $out;
	}

	/**
	 * Snapshot of an iblock section for «Было» / only_empty classify.
	 *
	 * @param string[]|null $ufCodes section UF_* codes treated as properties
	 * @param string[]|null $imageCodes PICTURE / DETAIL_PICTURE / UF file fields
	 */
	public static function captureSection(
		int $iblockId,
		int $sectionId,
		?array $ufCodes = null,
		?array $imageCodes = null
	): ?array {
		if (!Loader::includeModule('iblock') || $sectionId <= 0) {
			return null;
		}

		$select = [
			'ID',
			'NAME',
			'ACTIVE',
			'CODE',
			'XML_ID',
			'SORT',
			'DESCRIPTION',
			'PICTURE',
			'DETAIL_PICTURE',
			'IBLOCK_SECTION_ID',
			'DEPTH_LEVEL',
			'TIMESTAMP_X',
			'DATE_CREATE',
		];
		if ($ufCodes === null) {
			$ufCodes = [];
		}
		$ufCodes = array_values(array_unique(array_filter(array_map('strval', $ufCodes))));
		foreach ($ufCodes as $code) {
			if (strncmp($code, 'UF_', 3) === 0) {
				$select[] = $code;
			}
		}

		$sectionImageCodes = ['PICTURE', 'DETAIL_PICTURE'];
		if ($imageCodes === null) {
			$imageCodes = $sectionImageCodes;
		}
		$imageCodes = array_values(array_unique(array_filter(array_map('strval', $imageCodes))));
		foreach ($imageCodes as $code) {
			if (strncmp($code, 'UF_', 3) === 0 && !in_array($code, $select, true)) {
				$select[] = $code;
			}
		}

		$res = \CIBlockSection::GetList(
			[],
			['IBLOCK_ID' => $iblockId, 'ID' => $sectionId, 'CHECK_PERMISSIONS' => 'N'],
			false,
			$select
		);
		$f = $res->GetNext();
		if (!$f) {
			return null;
		}

		$properties = [];
		foreach ($ufCodes as $code) {
			$raw = $f[$code] ?? ($f['~' . $code] ?? '');
			if (is_array($raw)) {
				$raw = implode(', ', array_map('strval', $raw));
			}
			$properties[$code] = trim((string)$raw);
		}

		$images = [];
		foreach ($imageCodes as $code) {
			$fileId = (int)($f[$code] ?? 0);
			$images[$code] = [
				'id' => $fileId,
				'src' => $fileId ? (string)\CFile::GetPath($fileId) : '',
			];
		}

		$seo = [];
		foreach (Config::getAllowedSectionSeo() as $code) {
			$seo[$code] = '';
		}
		try {
			$iprop = new \Bitrix\Iblock\InheritedProperty\SectionTemplates($iblockId, $sectionId);
			$stored = $iprop->get();
			foreach ($seo as $code => $_) {
				if (isset($stored[$code]['TEMPLATE'])) {
					$seo[$code] = (string)$stored[$code]['TEMPLATE'];
				}
			}
		} catch (\Throwable $e) {
			// SEO optional
		}

		return [
			'fields' => [
				'ID' => (string)(int)$f['ID'],
				'NAME' => (string)$f['NAME'],
				'ACTIVE' => (string)($f['ACTIVE'] ?? 'Y'),
				'CODE' => (string)($f['CODE'] ?? ''),
				'XML_ID' => (string)($f['XML_ID'] ?? ''),
				'SORT' => (string)($f['SORT'] ?? ''),
				'DESCRIPTION' => (string)($f['~DESCRIPTION'] ?? $f['DESCRIPTION'] ?? ''),
				'DATE_CREATE' => (string)($f['DATE_CREATE'] ?? ''),
				'TIMESTAMP_X' => (string)($f['TIMESTAMP_X'] ?? ''),
			],
			'properties' => $properties,
			'images' => $images,
			'seo' => $seo,
			'entity_type' => 'sections',
		];
	}
}
