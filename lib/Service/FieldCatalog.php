<?php
namespace Sok\ContentStudio\Service;

use Bitrix\Main\Loader;

/**
 * Dynamic editable targets for an iblock (element fields + properties + images) with data types.
 */
class FieldCatalog
{
	/** Property types shown as text/number/list targets. */
	protected const TEXTISH_TYPES = ['S', 'N', 'L'];

	/** Property types shown as image targets. */
	protected const FILE_TYPES = ['F'];

	/** Allowed user types for S properties (Date / DateTime / HTML). */
	protected const ALLOWED_USER_TYPES = ['Date', 'DateTime', 'HTML'];

	/**
	 * @return array{
	 *   items: array<int, array>,
	 *   defaults: array{fields: string[], properties: string[], images: string[], seo: string[]},
	 *   picture_policy: array{preview_from_detail: bool, update_with_detail: bool, delete_with_detail: bool, scale: bool, width: int, height: int}
	 * }
	 */
	public static function getCatalog(int $iblockId): array
	{
		if ($iblockId <= 0 || !Loader::includeModule('iblock')) {
			return [
				'items' => [],
				'defaults' => [
					'fields' => Config::getDefaultFields(),
					'properties' => [],
					'images' => Config::getDefaultImages(),
					'seo' => Config::getDefaultSeo(),
				],
				'picture_policy' => self::emptyPicturePolicy(),
			];
		}

		$items = [];

		foreach (Config::getAllowedFields() as $code) {
			$dataType = self::elementFieldDataType($code);
			$enums = self::elementFieldEnums($code);
			$items[] = [
				'code' => $code,
				'name' => self::fieldTitle($code),
				'group' => 'field',
				'property_type' => null,
				'user_type' => null,
				'data_type' => $dataType,
				'type_label' => self::typeLabel($dataType),
				'enums' => $enums,
				'enabled' => true,
			];
		}

		foreach (Config::getAllowedSeo() as $code) {
			$items[] = [
				'code' => $code,
				'name' => self::fieldTitle($code),
				'group' => 'seo',
				'property_type' => null,
				'user_type' => null,
				'data_type' => 'string',
				'type_label' => self::typeLabel('string'),
				'enums' => [],
				'enabled' => true,
			];
		}

		foreach (Config::getAllowedImages() as $code) {
			$items[] = [
				'code' => $code,
				'name' => self::fieldTitle($code),
				'group' => 'image',
				'property_type' => null,
				'user_type' => null,
				'data_type' => 'image',
				'type_label' => self::typeLabel('image'),
				'enums' => [],
				'enabled' => true,
			];
		}

		$res = \CIBlockProperty::GetList(
			['SORT' => 'ASC', 'NAME' => 'ASC'],
			['IBLOCK_ID' => $iblockId, 'ACTIVE' => 'Y']
		);
		while ($prop = $res->Fetch()) {
			$code = trim((string)($prop['CODE'] ?? ''));
			if ($code === '') {
				continue;
			}
			$type = (string)($prop['PROPERTY_TYPE'] ?? '');
			$userType = trim((string)($prop['USER_TYPE'] ?? ''));
			if ($userType !== '' && !in_array($userType, self::ALLOWED_USER_TYPES, true)) {
				continue;
			}

			$enums = [];
			if (in_array($type, self::FILE_TYPES, true)) {
				$group = 'image';
				$dataType = 'image';
				$enabled = true;
			} elseif (in_array($type, self::TEXTISH_TYPES, true)) {
				$group = 'property';
				$enabled = true;
				if ($type === 'N') {
					$dataType = 'number';
				} elseif ($type === 'L') {
					$dataType = 'enum';
					$enumRes = \CIBlockPropertyEnum::GetList(
						['SORT' => 'ASC', 'VALUE' => 'ASC'],
						['IBLOCK_ID' => $iblockId, 'PROPERTY_ID' => (int)$prop['ID']]
					);
					while ($er = $enumRes->Fetch()) {
						$enums[] = [
							'id' => (int)$er['ID'],
							'value' => (string)$er['VALUE'],
							'xml_id' => (string)($er['XML_ID'] ?? ''),
						];
					}
				} elseif ($userType === 'Date') {
					$dataType = 'date';
				} elseif ($userType === 'DateTime') {
					$dataType = 'datetime';
				} elseif ($userType === 'HTML') {
					$dataType = 'html';
				} else {
					$dataType = 'string';
				}
			} else {
				continue;
			}

			$items[] = [
				'code' => $code,
				'name' => (string)($prop['NAME'] ?: $code),
				'group' => $group,
				'property_id' => (int)$prop['ID'],
				'property_type' => $type,
				'user_type' => $userType ?: null,
				'data_type' => $dataType,
				'type_label' => self::typeLabel($dataType),
				'enums' => $enums,
				'enabled' => $enabled,
			];
		}

		$defaultPropCodes = Config::getAllowedProperties();
		$availablePropCodes = [];
		foreach ($items as $item) {
			if ($item['group'] === 'property') {
				$availablePropCodes[] = $item['code'];
			}
		}
		$defaultProps = array_values(array_intersect($defaultPropCodes, $availablePropCodes));
		if (!$defaultProps && $availablePropCodes) {
			$defaultProps = array_slice($availablePropCodes, 0, min(4, count($availablePropCodes)));
		}

		return [
			'items' => $items,
			'defaults' => [
				'fields' => Config::getDefaultFields(),
				'properties' => $defaultProps,
				'images' => Config::getDefaultImages(),
				'seo' => Config::getDefaultSeo(),
			],
			'picture_policy' => self::getPicturePolicy($iblockId),
		];
	}

	/**
	 * Iblock PREVIEW_PICTURE field defaults (FROM_DETAIL / UPDATE_WITH_DETAIL / SCALE).
	 *
	 * @return array{preview_from_detail: bool, update_with_detail: bool, delete_with_detail: bool, scale: bool, width: int, height: int}
	 */
	public static function getPicturePolicy(int $iblockId): array
	{
		$empty = self::emptyPicturePolicy();
		if ($iblockId <= 0 || !Loader::includeModule('iblock')) {
			return $empty;
		}
		$fields = \CIBlock::GetFields($iblockId);
		$def = is_array($fields['PREVIEW_PICTURE']['DEFAULT_VALUE'] ?? null)
			? $fields['PREVIEW_PICTURE']['DEFAULT_VALUE']
			: [];
		return [
			'preview_from_detail' => (($def['FROM_DETAIL'] ?? 'N') === 'Y'),
			'update_with_detail' => (($def['UPDATE_WITH_DETAIL'] ?? 'N') === 'Y'),
			'delete_with_detail' => (($def['DELETE_WITH_DETAIL'] ?? 'N') === 'Y'),
			'scale' => (($def['SCALE'] ?? 'N') === 'Y'),
			'width' => max(0, (int)($def['WIDTH'] ?? 0)),
			'height' => max(0, (int)($def['HEIGHT'] ?? 0)),
		];
	}

	/**
	 * @return array{preview_from_detail: bool, update_with_detail: bool, delete_with_detail: bool, scale: bool, width: int, height: int}
	 */
	protected static function emptyPicturePolicy(): array
	{
		return [
			'preview_from_detail' => false,
			'update_with_detail' => false,
			'delete_with_detail' => false,
			'scale' => false,
			'width' => 0,
			'height' => 0,
		];
	}

	/**
	 * Quick map code => item metadata for an iblock.
	 *
	 * @return array<string, array>
	 */
	public static function getMap(int $iblockId, string $entityType = 'elements'): array
	{
		$catalog = $entityType === 'sections'
			? self::getSectionCatalog($iblockId)
			: self::getCatalog($iblockId);
		$map = [];
		foreach ($catalog['items'] as $item) {
			$map[$item['code']] = $item;
		}
		return $map;
	}

	/**
	 * Editable targets for iblock sections (fields + UF + images + SEO).
	 *
	 * @return array{
	 *   items: array<int, array>,
	 *   defaults: array{fields: string[], properties: string[], images: string[], seo: string[]},
	 *   picture_policy: array{preview_from_detail: bool, update_with_detail: bool, delete_with_detail: bool, scale: bool, width: int, height: int}
	 * }
	 */
	public static function getSectionCatalog(int $iblockId): array
	{
		if ($iblockId <= 0 || !Loader::includeModule('iblock')) {
			return [
				'items' => [],
				'defaults' => [
					'fields' => Config::getDefaultSectionFields(),
					'properties' => [],
					'images' => Config::getDefaultSectionImages(),
					'seo' => Config::getDefaultSectionSeo(),
				],
				'picture_policy' => self::emptyPicturePolicy(),
			];
		}

		$items = [];

		foreach (Config::getAllowedSectionFields() as $code) {
			$dataType = $code === 'DESCRIPTION' ? 'html' : 'string';
			$items[] = [
				'code' => $code,
				'name' => self::fieldTitle($code),
				'group' => 'field',
				'property_type' => null,
				'user_type' => null,
				'data_type' => $dataType,
				'type_label' => self::typeLabel($dataType),
				'enums' => [],
				'enabled' => true,
			];
		}

		foreach (Config::getAllowedSectionSeo() as $code) {
			$items[] = [
				'code' => $code,
				'name' => self::fieldTitle($code),
				'group' => 'seo',
				'property_type' => null,
				'user_type' => null,
				'data_type' => 'string',
				'type_label' => self::typeLabel('string'),
				'enums' => [],
				'enabled' => true,
			];
		}

		foreach (Config::getAllowedSectionImages() as $code) {
			$items[] = [
				'code' => $code,
				'name' => self::fieldTitle($code),
				'group' => 'image',
				'property_type' => null,
				'user_type' => null,
				'data_type' => 'image',
				'type_label' => self::typeLabel('image'),
				'enums' => [],
				'enabled' => true,
			];
		}

		global $USER_FIELD_MANAGER;
		$entityId = 'IBLOCK_' . $iblockId . '_SECTION';
		$ufList = is_object($USER_FIELD_MANAGER)
			? $USER_FIELD_MANAGER->GetUserFields($entityId, 0, LANGUAGE_ID)
			: [];
		foreach ($ufList as $uf) {
			$code = trim((string)($uf['FIELD_NAME'] ?? ''));
			if ($code === '' || strncmp($code, 'UF_', 3) !== 0) {
				continue;
			}
			$userType = (string)($uf['USER_TYPE_ID'] ?? '');
			$multiple = ($uf['MULTIPLE'] ?? 'N') === 'Y';
			if ($multiple) {
				continue;
			}

			if ($userType === 'file') {
				$group = 'image';
				$dataType = 'image';
				$propertyType = 'F';
			} elseif (in_array($userType, ['string', 'string_formatted', 'html'], true)) {
				$group = 'property';
				$dataType = $userType === 'html' ? 'html' : 'string';
				$propertyType = 'S';
			} elseif ($userType === 'integer' || $userType === 'double') {
				$group = 'property';
				$dataType = 'number';
				$propertyType = 'N';
			} elseif ($userType === 'enumeration') {
				$group = 'property';
				$dataType = 'enum';
				$propertyType = 'L';
			} elseif ($userType === 'date') {
				$group = 'property';
				$dataType = 'date';
				$propertyType = 'S';
			} elseif ($userType === 'datetime') {
				$group = 'property';
				$dataType = 'datetime';
				$propertyType = 'S';
			} else {
				continue;
			}

			$enums = [];
			if ($dataType === 'enum' && !empty($uf['USER_TYPE']) && is_object($uf['USER_TYPE'])) {
				// Enums resolved lazily in UI if needed; leave empty for v1.
			}

			$label = (string)($uf['EDIT_FORM_LABEL'] ?? $uf['LIST_COLUMN_LABEL'] ?? $code);
			if ($label === '') {
				$label = $code;
			}

			$items[] = [
				'code' => $code,
				'name' => $label . ' (' . $code . ')',
				'group' => $group,
				'property_id' => (int)($uf['ID'] ?? 0),
				'property_type' => $propertyType,
				'user_type' => $userType,
				'data_type' => $dataType,
				'type_label' => self::typeLabel($dataType),
				'enums' => $enums,
				'enabled' => true,
				'is_uf' => true,
			];
		}

		return [
			'items' => $items,
			'defaults' => [
				'fields' => Config::getDefaultSectionFields(),
				'properties' => [],
				'images' => Config::getDefaultSectionImages(),
				'seo' => Config::getDefaultSectionSeo(),
			],
			'picture_policy' => self::emptyPicturePolicy(),
		];
	}

	/**
	 * Coerce/normalize a property value according to its Bitrix property type before saving.
	 *
	 * For enum: empty → false (clear); matched → enum id; unmatched without create → null (skip);
	 * unmatched with create_new → create CIBlockPropertyEnum and return new id.
	 *
	 * @param mixed $rawValue
	 * @param array|null $enumCreated filled with {id,value,xml_id} when a new list value was created
	 * @return mixed|null null = skip write (unmatched enum)
	 */
	public static function coercePropertyForSave(
		array $meta,
		$rawValue,
		bool $allowCreateNew = false,
		?array &$enumCreated = null
	) {
		$enumCreated = null;
		$dataType = (string)($meta['data_type'] ?? 'string');
		$str = is_scalar($rawValue) ? trim((string)$rawValue) : '';

		if ($dataType === 'number') {
			if ($str === '') {
				return '';
			}
			$norm = str_replace([' ', ','], ['', '.'], $str);
			if (preg_match('/-?\d+(?:\.\d+)?/', $norm, $m)) {
				return strpos($m[0], '.') !== false ? (float)$m[0] : (int)$m[0];
			}
			return '';
		}

		if ($dataType === 'enum') {
			if ($str === '') {
				return false;
			}
			$matched = self::matchEnumId($meta, $str);
			if ($matched !== null) {
				return $matched;
			}
			if (!$allowCreateNew) {
				return null;
			}
			$propertyId = (int)($meta['property_id'] ?? 0);
			if ($propertyId <= 0) {
				return null;
			}
			$newId = self::createEnumValue($propertyId, $str);
			if ($newId <= 0) {
				return null;
			}
			$enumCreated = [
				'id' => $newId,
				'value' => $str,
				'xml_id' => '',
			];
			return $newId;
		}

		if ($dataType === 'html') {
			return [
				'VALUE' => [
					'TEXT' => $str,
					'TYPE' => (strpos($str, '<') !== false && strpos($str, '>') !== false) ? 'HTML' : 'TEXT',
				],
			];
		}

		return $str;
	}

	/**
	 * Match raw value to existing enum id by id / xml_id / value (case-insensitive).
	 */
	public static function matchEnumId(array $meta, string $str): ?int
	{
		$str = trim($str);
		if ($str === '') {
			return null;
		}
		$low = mb_strtolower($str);
		foreach ((array)($meta['enums'] ?? []) as $e) {
			$id = (int)($e['id'] ?? 0);
			$value = (string)($e['value'] ?? '');
			$xmlId = (string)($e['xml_id'] ?? '');
			if ($id > 0 && (string)$id === $str) {
				return $id;
			}
			if ($xmlId !== '' && $xmlId === $str) {
				return $id > 0 ? $id : null;
			}
			if ($value !== '' && mb_strtolower($value) === $low) {
				return $id > 0 ? $id : null;
			}
		}
		return null;
	}

	/**
	 * Create a new list variant for property type L. Returns new enum ID or 0.
	 */
	public static function createEnumValue(int $propertyId, string $value): int
	{
		$value = trim($value);
		if ($propertyId <= 0 || $value === '') {
			return 0;
		}
		if (mb_strlen($value) > 255) {
			$value = mb_substr($value, 0, 255);
		}
		if (!Loader::includeModule('iblock')) {
			return 0;
		}
		// Re-check DB (case-insensitive) in case another item already created the same label.
		$low = mb_strtolower($value);
		$existing = \CIBlockPropertyEnum::GetList([], ['PROPERTY_ID' => $propertyId]);
		while ($row = $existing->Fetch()) {
			if (mb_strtolower((string)$row['VALUE']) === $low) {
				return (int)$row['ID'];
			}
		}
		$enum = new \CIBlockPropertyEnum();
		$newId = (int)$enum->Add([
			'PROPERTY_ID' => $propertyId,
			'VALUE' => $value,
			'DEF' => 'N',
			'SORT' => 500,
		]);
		return $newId > 0 ? $newId : 0;
	}

	/**
	 * Split selected codes into fields / properties / images validated against catalog.
	 *
	 * @param string[] $fields
	 * @param string[] $properties
	 * @param string[] $images
	 * @param string[] $seo
	 * @return array{fields: string[], properties: string[], images: string[], seo: string[]}
	 */
	public static function partitionCodes(
		int $iblockId,
		array $fields,
		array $properties,
		array $images,
		array $seo = [],
		string $entityType = 'elements'
	): array {
		$catalog = $entityType === 'sections'
			? self::getSectionCatalog($iblockId)
			: self::getCatalog($iblockId);
		$byCode = [];
		foreach ($catalog['items'] as $item) {
			if (!empty($item['enabled'])) {
				$byCode[$item['code']] = $item;
			}
		}

		$outFields = [];
		$outProps = [];
		$outImages = [];
		$outSeo = [];

		$bucket = static function (array $codes) use ($byCode, &$outFields, &$outProps, &$outImages, &$outSeo): void {
			foreach ($codes as $code) {
				$code = trim((string)$code);
				if ($code === '' || !isset($byCode[$code])) {
					continue;
				}
				$group = (string)$byCode[$code]['group'];
				if ($group === 'field') {
					$outFields[] = $code;
				} elseif ($group === 'property') {
					$outProps[] = $code;
				} elseif ($group === 'image') {
					$outImages[] = $code;
				} elseif ($group === 'seo') {
					$outSeo[] = $code;
				}
			}
		};
		$bucket($fields);
		$bucket($properties);
		$bucket($images);
		$bucket($seo);

		return [
			'fields' => array_values(array_unique($outFields)),
			'properties' => array_values(array_unique($outProps)),
			'images' => array_values(array_unique($outImages)),
			'seo' => array_values(array_unique($outSeo)),
		];
	}

	public static function defaultOptions(): array
	{
		return [
			'tone' => 'neutral',
			'lang' => 'ru',
			'only_empty' => true,
			'web_search' => false,
			'max_preview_chars' => null,
			'model_preset' => 'middle',
			'expert_models' => false,
			'model_text' => Config::getDefaultTextModel(),
			'model_image' => Config::getDefaultImageModel(),
			'prompts' => [
				'text' => '',
				'properties' => '',
				'images' => '',
				/** @var array<string,string> code => per-field refinement */
				'by_code' => [],
			],
			'text' => [
				/** html|text — default format for PREVIEW_TEXT / DETAIL_TEXT / HTML properties */
				'format' => 'html',
				/** @var array<string, array{format?:string}> optional per-field overrides */
				'by_code' => [],
			],
			'properties' => [
				/** @deprecated legacy global flag; prefer by_code[CODE].create_new */
				'create_new' => false,
				/** @var array<string, array{create_new?:bool}> */
				'by_code' => [],
			],
			'images' => [
				'width' => 1024,
				'height' => 1024,
				'check_realism' => false,
				'background' => 'default',
				'quality' => 'medium',
				'modes' => [],
				/** @var array<string, array{width?:int,height?:int}> optional per-field size overrides */
				'by_code' => [],
			],
			/** Runtime flag for trial-first run: '' | running | awaiting_continue */
			'trial_phase' => '',
		];
	}

	protected static function typeLabel(string $dataType): string
	{
		$map = [
			'string' => 'строка',
			'html' => 'текст/HTML',
			'number' => 'число',
			'date' => 'дата',
			'datetime' => 'дата/время',
			'enum' => 'список',
			'image' => 'файл/фото',
		];
		return $map[$dataType] ?? $dataType;
	}

	protected static function elementFieldDataType(string $code): string
	{
		if ($code === 'PREVIEW_TEXT' || $code === 'DETAIL_TEXT') {
			return 'html';
		}
		if ($code === 'ACTIVE') {
			return 'enum';
		}
		if ($code === 'SORT') {
			return 'number';
		}
		if ($code === 'ACTIVE_FROM' || $code === 'ACTIVE_TO') {
			return 'datetime';
		}
		return 'string';
	}

	protected static function elementFieldEnums(string $code): array
	{
		if ($code === 'ACTIVE') {
			return [
				['id' => 'Y', 'value' => 'Да (Y)', 'xml_id' => 'Y'],
				['id' => 'N', 'value' => 'Нет (N)', 'xml_id' => 'N'],
			];
		}
		return [];
	}

	protected static function fieldTitle(string $code): string
	{
		$map = [
			'ID' => 'ID элемента',
			'NAME' => 'Название',
			'ACTIVE' => 'Активность',
			'CODE' => 'Символьный код',
			'XML_ID' => 'Внешний код',
			'SORT' => 'Сортировка',
			'TAGS' => 'Теги',
			'ACTIVE_FROM' => 'Начало активности',
			'ACTIVE_TO' => 'Окончание активности',
			'DATE_CREATE' => 'Дата создания',
			'TIMESTAMP_X' => 'Дата изменения',
			'SHOW_COUNTER' => 'Количество показов',
			'PREVIEW_TEXT' => 'Анонс',
			'DETAIL_TEXT' => 'Детальное описание',
			'PREVIEW_PICTURE' => 'Картинка анонса',
			'DETAIL_PICTURE' => 'Детальная картинка',
			'ELEMENT_META_TITLE' => 'SEO: META TITLE',
			'ELEMENT_META_KEYWORDS' => 'SEO: META KEYWORDS',
			'ELEMENT_META_DESCRIPTION' => 'SEO: META DESCRIPTION',
			'ELEMENT_PAGE_TITLE' => 'SEO: заголовок элемента',
			'ELEMENT_PREVIEW_PICTURE_FILE_ALT' => 'SEO: ALT картинки анонса',
			'ELEMENT_PREVIEW_PICTURE_FILE_TITLE' => 'SEO: TITLE картинки анонса',
			'ELEMENT_PREVIEW_PICTURE_FILE_NAME' => 'SEO: имя файла картинки анонса',
			'ELEMENT_DETAIL_PICTURE_FILE_ALT' => 'SEO: ALT детальной картинки',
			'ELEMENT_DETAIL_PICTURE_FILE_TITLE' => 'SEO: TITLE детальной картинки',
			'ELEMENT_DETAIL_PICTURE_FILE_NAME' => 'SEO: имя файла детальной картинки',
			'DESCRIPTION' => 'Описание раздела',
			'PICTURE' => 'Картинка раздела',
			'SECTION_META_TITLE' => 'SEO: META TITLE раздела',
			'SECTION_META_KEYWORDS' => 'SEO: META KEYWORDS раздела',
			'SECTION_META_DESCRIPTION' => 'SEO: META DESCRIPTION раздела',
			'SECTION_PAGE_TITLE' => 'SEO: заголовок раздела',
			'SECTION_PICTURE_FILE_ALT' => 'SEO: ALT картинки раздела',
			'SECTION_PICTURE_FILE_TITLE' => 'SEO: TITLE картинки раздела',
			'SECTION_DETAIL_PICTURE_FILE_ALT' => 'SEO: ALT детальной картинки раздела',
			'SECTION_DETAIL_PICTURE_FILE_TITLE' => 'SEO: TITLE детальной картинки раздела',
		];
		return ($map[$code] ?? $code) . ' (' . $code . ')';
	}
}
