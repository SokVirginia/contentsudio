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
