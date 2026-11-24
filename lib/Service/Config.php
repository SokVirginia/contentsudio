<?php
namespace Sok\ContentStudio\Service;

use Bitrix\Main\Config\Option;

class Config
{
	public const MODULE_ID = 'sok.contentstudio';

	public const DEFAULT_SERVICE_BASE_URL = 'https://cs.sok24.ru/v1';

	public static function getIblockIds(): array
	{
		$raw = (string)Option::get(self::MODULE_ID, 'IBLOCK_IDS', '1');
		$ids = array_filter(array_map('intval', preg_split('/[\s,;]+/', $raw)));
		return array_values(array_unique($ids));
	}

	public static function isIblockAllowed(int $iblockId): bool
	{
		return in_array($iblockId, self::getIblockIds(), true);
	}

	/**
	 * Prefill for property checklist. Empty → FieldCatalog берёт первые доступные свойства ИБ.
	 *
	 * @return string[]
	 */
	public static function getAllowedProperties(): array
	{
		return [];
	}

	/**
	 * Content element fields available in Step 2 checklist.
	 * Service fields (ACTIVE, CODE, XML_ID, SORT, dates) are intentionally excluded.
	 */
	public static function getAllowedFields(): array
	{
		return [
			'NAME',
			'TAGS',
			'PREVIEW_TEXT',
			'DETAIL_TEXT',
		];
	}

	/**
	 * Element SEO (IPROPERTY) codes from the «SEO» tab.
	 * Own templates only — empty means inherit section/iblock template.
	 * FILE_NAME templates omitted — too technical for typical AI fill.
	 *
	 * @return string[]
	 */
	public static function getAllowedSeo(): array
	{
		return [
			'ELEMENT_META_TITLE',
			'ELEMENT_META_KEYWORDS',
			'ELEMENT_META_DESCRIPTION',
			'ELEMENT_PAGE_TITLE',
			'ELEMENT_PREVIEW_PICTURE_FILE_ALT',
			'ELEMENT_PREVIEW_PICTURE_FILE_TITLE',
			'ELEMENT_DETAIL_PICTURE_FILE_ALT',
			'ELEMENT_DETAIL_PICTURE_FILE_TITLE',
		];
	}

	/** @return string[] */
	public static function getDefaultSeo(): array
	{
		return [];
	}

	/** Default checked text fields (NAME off by default). */
	public static function getDefaultFields(): array
	{
		return ['PREVIEW_TEXT'];
	}

	/** Image element fields available in Step 2 checklist. */
	public static function getAllowedImages(): array
	{
		return ['PREVIEW_PICTURE', 'DETAIL_PICTURE'];
	}

	public static function getDefaultImages(): array
	{
		return ['PREVIEW_PICTURE', 'DETAIL_PICTURE'];
	}

	/**
	 * Section content fields available in Step 2 (entity_type=sections).
	 *
	 * @return string[]
	 */
	public static function getAllowedSectionFields(): array
	{
		return [
			'NAME',
			'DESCRIPTION',
		];
	}

	/** @return string[] */
	public static function getDefaultSectionFields(): array
	{
		return ['DESCRIPTION'];
	}

	/**
	 * Section SEO (IPROPERTY) codes.
	 *
	 * @return string[]
	 */
	public static function getAllowedSectionSeo(): array
	{
		return [
			'SECTION_META_TITLE',
			'SECTION_META_KEYWORDS',
			'SECTION_META_DESCRIPTION',
			'SECTION_PAGE_TITLE',
			'SECTION_PICTURE_FILE_ALT',
			'SECTION_PICTURE_FILE_TITLE',
			'SECTION_DETAIL_PICTURE_FILE_ALT',
			'SECTION_DETAIL_PICTURE_FILE_TITLE',
		];
	}

	/** @return string[] */
	public static function getDefaultSectionSeo(): array
	{
		return [];
	}

	/** @return string[] */
	public static function getAllowedSectionImages(): array
	{
		return ['PICTURE', 'DETAIL_PICTURE'];
	}

	/** @return string[] */
	public static function getDefaultSectionImages(): array
	{
		return ['PICTURE', 'DETAIL_PICTURE'];
	}

	/**
	 * Supported Images API size presets by model family.
	 * Update when OpenAI / cs.sok24.ru change allowed sizes.
	 *
	 * @return list<array{w:int,h:int,key:string}>
	 */
	public static function getImageApiSizePresets(string $model = ''): array
	{
		$low = strtolower(trim($model));
		if (strpos($low, 'dall-e-2') === 0) {
			return [
				['w' => 256, 'h' => 256, 'key' => '256x256'],
				['w' => 512, 'h' => 512, 'key' => '512x512'],
				['w' => 1024, 'h' => 1024, 'key' => '1024x1024'],
			];
		}
		if (strpos($low, 'dall-e-3') === 0) {
			return [
				['w' => 1024, 'h' => 1024, 'key' => '1024x1024'],
				['w' => 1792, 'h' => 1024, 'key' => '1792x1024'],
				['w' => 1024, 'h' => 1792, 'key' => '1024x1792'],
			];
		}
		// gpt-image-* (1 / 1-mini / 1.5 / 2*): standard trio used by the module.
		// gpt-image-2 allows more sizes; keep the portable set until the service exposes a catalog.
		return [
			['w' => 1024, 'h' => 1024, 'key' => '1024x1024'],
			['w' => 1536, 'h' => 1024, 'key' => '1536x1024'],
			['w' => 1024, 'h' => 1536, 'key' => '1024x1536'],
		];
	}

	/** Max edge (px) among API presets for the model. */
	public static function getImageApiMaxEdge(string $model = ''): int
	{
		$max = 1024;
		foreach (self::getImageApiSizePresets($model) as $row) {
			$max = max($max, (int)$row['w'], (int)$row['h']);
		}
		return $max;
	}

	/**
	 * Clamp requested output size to API limits and pick nearest API preset
	 * by aspect + pixel distance (not orientation-only).
	 *
	 * @return array{
	 *   api_size: string,
	 *   api_w: int,
	 *   api_h: int,
	 *   output_w: int,
	 *   output_h: int,
	 *   requested_w: int,
	 *   requested_h: int,
	 *   clamped: bool,
	 *   max_edge: int
	 * }
	 */
	public static function resolveImageGenerationSize(string $model, int $reqW, int $reqH): array
	{
		$reqW = max(64, $reqW);
		$reqH = max(64, $reqH);
		$presets = self::getImageApiSizePresets($model);
		$maxEdge = self::getImageApiMaxEdge($model);

		// 1) Pick nearest API preset: same orientation first, then closest area.
		$orient = static function (int $w, int $h): string {
			if ($w > (int)round($h * 1.2)) {
				return 'landscape';
			}
			if ($h > (int)round($w * 1.2)) {
				return 'portrait';
			}
			return 'square';
		};
		$reqOrient = $orient($reqW, $reqH);
		$reqArea = (float)$reqW * (float)$reqH;
		$best = $presets[0];
		$bestScore = PHP_FLOAT_MAX;
		foreach ($presets as $row) {
			$apiOrient = $orient((int)$row['w'], (int)$row['h']);
			$orientPenalty = ($apiOrient === $reqOrient) ? 0.0 : 1.0e12;
			$apiArea = (float)$row['w'] * (float)$row['h'];
			$areaDist = abs($apiArea - $reqArea);
			$edgeDist = abs((float)$row['w'] - $reqW) + abs((float)$row['h'] - $reqH);
			$score = $orientPenalty + $areaDist + $edgeDist;
			if ($score < $bestScore) {
				$bestScore = $score;
				$best = $row;
			}
		}

		// 2) Output file size: keep request if it fits in the chosen API box; otherwise scale down.
		$apiW = (int)$best['w'];
		$apiH = (int)$best['h'];
		$clamped = false;
		$outW = $reqW;
		$outH = $reqH;
		if ($reqW > $apiW || $reqH > $apiH) {
			$scale = min($apiW / $reqW, $apiH / $reqH);
			$outW = max(64, (int)round($reqW * $scale));
			$outH = max(64, (int)round($reqH * $scale));
			$clamped = true;
		}

		return [
			'api_size' => (string)$best['key'],
			'api_w' => $apiW,
			'api_h' => $apiH,
			'output_w' => $outW,
			'output_h' => $outH,
			'requested_w' => $reqW,
			'requested_h' => $reqH,
			'clamped' => $clamped,
			'max_edge' => $maxEdge,
		];
	}

	public static function getStubPreviewTemplate(): string
	{
		return '{NAME}. Поставка со склада.';
	}

	public static function getDefaultProcessor(): string
	{
		return 'openai';
	}

	public static function getServiceBaseUrl(): string
	{
		return rtrim(self::DEFAULT_SERVICE_BASE_URL, '/');
	}

	public static function getServiceApiKey(): string
	{
		return trim((string)Option::get(self::MODULE_ID, 'SERVICE_API_KEY', ''));
	}

	public static function getOpenAiTimeout(): int
	{
		$t = (int)Option::get(self::MODULE_ID, 'OPENAI_TIMEOUT', '90');
		return max(15, min(300, $t));
	}

	public static function getDefaultTextModel(): string
	{
		return 'gpt-4o-mini';
	}

	public static function getDefaultImageModel(): string
	{
		return 'gpt-image-1-mini';
	}

	/** Legacy flat price (fallback if model tariff missing). */
	public static function getPriceTextRub(): float
	{
		$v = (float)str_replace(',', '.', (string)Option::get(self::MODULE_ID, 'PRICE_TEXT_RUB', '2.50'));
		return max(0.0, round($v, 2));
	}

	/** Legacy flat image price (fallback). */
	public static function getPriceImageRub(): float
	{
		$v = (float)str_replace(',', '.', (string)Option::get(self::MODULE_ID, 'PRICE_IMAGE_RUB', '12.00'));
		return max(0.0, round($v, 2));
	}

	public static function getPriceWebSearchRub(): float
	{
		$v = (float)str_replace(',', '.', (string)Option::get(self::MODULE_ID, 'PRICE_WEB_SEARCH_RUB', '2.00'));
		return max(0.0, round($v, 2));
	}

	public static function getPriceRealismCheckRub(): float
	{
		$v = (float)str_replace(',', '.', (string)Option::get(self::MODULE_ID, 'PRICE_REALISM_CHECK_RUB', '1.50'));
		return max(0.0, round($v, 2));
	}

	/**
	 * Коэффициент объёма текста (символов на ед.) — со стороны сервиса
	 * (`tariffs.defaults.chars_per_token` в /account). Локальный fallback 2.3.
	 */
	public static function getCharsPerToken(): float
	{
		$fromService = self::charsPerTokenFromServiceCache();
		if ($fromService !== null) {
			return $fromService;
		}
		return 2.3;
	}

	protected static function charsPerTokenFromServiceCache(): ?float
	{
		$raw = (string)Option::get(self::MODULE_ID, 'SERVICE_ACCOUNT_CACHE_JSON', '');
		if ($raw === '') {
			return null;
		}
		$decoded = json_decode($raw, true);
		if (!is_array($decoded) || !is_array($decoded['account'] ?? null)) {
			return null;
		}
		$tariffs = $decoded['account']['tariffs'] ?? null;
		if (!is_array($tariffs)) {
			return null;
		}
		$defaults = is_array($tariffs['defaults'] ?? null) ? $tariffs['defaults'] : [];
		$v = (float)str_replace(',', '.', (string)($defaults['chars_per_token'] ?? ''));
		if ($v < 0.5 || $v > 8.0) {
			return null;
		}
		return max(1.5, min(4.0, $v));
	}

	public static function getReserveBuffer(): float
	{
		$v = (float)str_replace(',', '.', (string)Option::get(self::MODULE_ID, 'RESERVE_BUFFER', '1.15'));
		return max(1.0, min(2.0, $v));
	}

	public static function getLimitBriefChars(): int
	{
		return max(200, min(10000, (int)Option::get(self::MODULE_ID, 'LIMIT_BRIEF_CHARS', '5000')));
	}

	public static function getLimitHintChars(): int
	{
		return max(100, min(10000, (int)Option::get(self::MODULE_ID, 'LIMIT_HINT_CHARS', '5000')));
	}

	public static function getLimitFieldChars(): int
	{
		return max(200, min(20000, (int)Option::get(self::MODULE_ID, 'LIMIT_FIELD_CHARS', '5000')));
	}

	public static function getLimitProductContextChars(): int
	{
		return max(500, min(20000, (int)Option::get(self::MODULE_ID, 'LIMIT_PRODUCT_CONTEXT_CHARS', '5000')));
	}

	/**
	 * Макс. элементов/разделов в одном задании (шаг 1 и выборка ID).
	 * По умолчанию 5000; админ может поднять, если сервер магазина тянет больший объём.
	 */
	public static function getLimitSelectMax(): int
	{
		return max(1, min(50000, (int)Option::get(self::MODULE_ID, 'LIMIT_SELECT_MAX', '5000')));
	}

	public static function getNormTokensName(): int
	{
		return max(10, (int)Option::get(self::MODULE_ID, 'NORM_TOKENS_NAME', '40'));
	}

	public static function getNormTokensPreview(): int
	{
		return max(20, (int)Option::get(self::MODULE_ID, 'NORM_TOKENS_PREVIEW', '150'));
	}

	public static function getNormTokensDetail(): int
	{
		return max(50, (int)Option::get(self::MODULE_ID, 'NORM_TOKENS_DETAIL', '550'));
	}

	public static function getNormTokensProp(): int
	{
		return max(5, (int)Option::get(self::MODULE_ID, 'NORM_TOKENS_PROP', '30'));
	}

	public static function getSystemOverheadTokens(): int
	{
		return max(50, (int)Option::get(self::MODULE_ID, 'NORM_TOKENS_SYSTEM', '180'));
	}

	/**
	 * Model tariffs: text => [input_per_1k, output_per_1k], image => [image_rub].
	 *
	 * @return array{text: array<string, array{input_per_1k:float,output_per_1k:float}>, image: array<string, array{image_rub:float}>, default_text: array{input_per_1k:float,output_per_1k:float}, default_image: array{image_rub:float}}
	 */
	/**
	 * Уже посчитанные рубли с сервиса. Локальная копия для расчёта не используется.
	 *
	 * @return array{text: array, image: array, defaults: array}
	 */
	public static function getModelTariffs(): array
	{
		return BillingService::getTariffs();
	}

	public static function defaultModelTariffs(): array
	{
		return [
			'text' => [
				'gpt-4o-mini' => ['input_per_1k' => 0.03, 'output_per_1k' => 0.12],
				'gpt-4.1-mini' => ['input_per_1k' => 0.04, 'output_per_1k' => 0.16],
				'gpt-4.1-nano' => ['input_per_1k' => 0.02, 'output_per_1k' => 0.08],
				'gpt-5-nano' => ['input_per_1k' => 0.02, 'output_per_1k' => 0.08],
				'gpt-5-mini' => ['input_per_1k' => 0.06, 'output_per_1k' => 0.24],
				'gpt-5.4-mini' => ['input_per_1k' => 0.06, 'output_per_1k' => 0.24],
				'gpt-4o' => ['input_per_1k' => 0.45, 'output_per_1k' => 1.80],
				'gpt-4.1' => ['input_per_1k' => 0.40, 'output_per_1k' => 1.60],
				'gpt-5' => ['input_per_1k' => 0.50, 'output_per_1k' => 2.00],
				'gpt-5.4' => ['input_per_1k' => 0.55, 'output_per_1k' => 2.20],
				'gpt-5-pro' => ['input_per_1k' => 1.50, 'output_per_1k' => 6.00],
				'o3-mini' => ['input_per_1k' => 0.20, 'output_per_1k' => 0.80],
				'o3' => ['input_per_1k' => 1.20, 'output_per_1k' => 4.80],
			],
			'image' => [
				'gpt-image-1-mini' => ['image_rub' => 4.00],
				'gpt-image-1.5' => ['image_rub' => 8.00],
				'gpt-image-2' => ['image_rub' => 15.00],
				'gpt-image-1' => ['image_rub' => 10.00],
				'dall-e-3' => ['image_rub' => 12.00],
			],
			'default_text' => ['input_per_1k' => 0.05, 'output_per_1k' => 0.20],
			'default_image' => ['image_rub' => 10.00],
		];
	}

	/**
	 * @return array{input_per_1k:float,output_per_1k:float}
	 */
	public static function getTextModelTariff(string $modelId): array
	{
		$all = self::getModelTariffs();
		$id = trim($modelId);
		if (isset($all['text'][$id])) {
			return [
				'input_per_1k' => (float)$all['text'][$id]['input_per_1k'],
				'output_per_1k' => (float)$all['text'][$id]['output_per_1k'],
			];
		}
		// fuzzy: gpt-5.4-2026-... → gpt-5.4
		foreach (array_keys($all['text'] ?? []) as $known) {
			if (strpos($id, (string)$known) === 0) {
				return [
					'input_per_1k' => (float)$all['text'][$known]['input_per_1k'],
					'output_per_1k' => (float)$all['text'][$known]['output_per_1k'],
				];
			}
		}
		$def = $all['default_text'] ?? ['input_per_1k' => 0.05, 'output_per_1k' => 0.20];
		return [
			'input_per_1k' => (float)$def['input_per_1k'],
			'output_per_1k' => (float)$def['output_per_1k'],
		];
	}

	public static function getImageModelTariff(string $modelId): float
	{
		$all = self::getModelTariffs();
		$id = trim($modelId);
		if (isset($all['image'][$id]['image_rub'])) {
			return (float)$all['image'][$id]['image_rub'];
		}
		foreach (array_keys($all['image'] ?? []) as $known) {
			if (strpos($id, (string)$known) === 0) {
				return (float)$all['image'][$known]['image_rub'];
			}
		}
		return (float)($all['default_image']['image_rub'] ?? self::getPriceImageRub());
	}

	/**
	 * Quality presets mapped to concrete model ids available in API.
	 *
	 * @return array<string, array{id:string,label:string,model_text:string,model_image:string,hint:string}>
	 */
	public static function getModelPresets(): array
	{
		return [
			'low' => [
				'id' => 'low',
				'label' => 'Эконом',
				'model_text' => 'gpt-4o-mini',
				'model_image' => 'gpt-image-1-mini',
				'hint' => 'Быстро и дёшево — массовые описания и свойства',
			],
			'middle' => [
				'id' => 'middle',
				'label' => 'Оптимальный',
				'model_text' => 'gpt-4.1-mini',
				'model_image' => 'gpt-image-1.5',
				'hint' => 'Баланс качества и цены для карточек контента сайта',
			],
			'high' => [
				'id' => 'high',
				'label' => 'Максимальный',
				'model_text' => 'gpt-4o',
				'model_image' => 'gpt-image-2',
				'hint' => 'Сложные тексты и максимальная детализация фото',
			],
		];
	}

	public static function getTmpDir(): string
	{
		$dir = $_SERVER['DOCUMENT_ROOT'] . '/upload/sok.contentstudio/tmp';
		if (!is_dir($dir)) {
			mkdir($dir, 0775, true);
		}
		return $dir;
	}
}
