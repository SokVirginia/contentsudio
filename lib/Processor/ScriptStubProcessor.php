<?php
namespace Sok\ContentStudio\Processor;

use Sok\ContentStudio\Service\Config;
use Sok\ContentStudio\Service\FieldCatalog;
use Sok\ContentStudio\Service\JobService;

class ScriptStubProcessor implements ProcessorInterface
{
	public function process(array $before, array $targets, array $context): array
	{
		$targets = JobService::hydrateTargets($targets);
		$options = is_array($context['options'] ?? null)
			? $context['options']
			: (is_array($targets['options'] ?? null) ? $targets['options'] : []);
		$onlyEmpty = array_key_exists('only_empty', $options)
			? (bool)$options['only_empty']
			: true;
		$maxPreviewChars = isset($options['max_preview_chars']) && $options['max_preview_chars'] !== null
			? (int)$options['max_preview_chars']
			: null;
		if ($maxPreviewChars !== null && $maxPreviewChars <= 0) {
			$maxPreviewChars = null;
		}

		$after = [
			'fields' => [],
			'properties' => [],
			'images' => [],
			'seo' => [],
		];
		$skippedCodes = [];
		$changed = false;
		$name = (string)($context['name'] ?? $before['fields']['NAME'] ?? '');
		$elementId = (int)($context['element_id'] ?? 0);
		$entityType = JobService::normalizeEntityType(
			(string)($context['entity_type'] ?? $targets['entity_type'] ?? 'elements')
		);
		$isSection = $entityType === 'sections';
		$allowedFields = $isSection ? Config::getAllowedSectionFields() : Config::getAllowedFields();
		$allowedSeo = $isSection ? Config::getAllowedSectionSeo() : Config::getAllowedSeo();
		$fieldList = (array)($targets['fields'] ?? []);
		$propList = (array)($targets['properties'] ?? []);
		$imageList = (array)($targets['images'] ?? []);
		$seoList = (array)($targets['seo'] ?? []);

		// prompt / tone are stored on the job for round-trip; stub ignores them.
		unset($context['prompt']);

		foreach ($fieldList as $code) {
			$code = (string)$code;
			if (!in_array($code, $allowedFields, true)) {
				continue;
			}
			$current = trim((string)($before['fields'][$code] ?? ''));
			if ($onlyEmpty && $current !== '') {
				$skippedCodes[] = $code;
				continue;
			}

			$value = null;
			if ($code === 'PREVIEW_TEXT' || $code === 'DETAIL_TEXT' || $code === 'DESCRIPTION') {
				$tpl = Config::getStubPreviewTemplate();
				$value = str_replace('{NAME}', $name, $tpl);
				if ($code === 'PREVIEW_TEXT' && $maxPreviewChars !== null) {
					$value = mb_substr($value, 0, $maxPreviewChars);
				}
			} elseif ($code === 'NAME') {
				$value = $name !== '' ? $name : ('STUB-' . $elementId);
			}

			if ($value === null) {
				continue;
			}
			$after['fields'][$code] = $value;
			$changed = true;
		}

		$iblockId = (int)($context['iblock_id'] ?? 0);
		$metaMap = $iblockId > 0 ? FieldCatalog::getMap($iblockId, $entityType) : [];

		$props = (array)($before['properties'] ?? []);
		foreach ($propList as $code) {
			$code = (string)$code;
			if ($code === '') {
				continue;
			}
			$current = trim((string)($props[$code] ?? ''));
			if ($onlyEmpty && $current !== '') {
				$skippedCodes[] = $code;
				continue;
			}

			$meta = $metaMap[$code] ?? ['data_type' => 'string', 'enums' => []];
			$dataType = (string)($meta['data_type'] ?? 'string');

			if ($code === 'ARTNUMBER' && $elementId > 0) {
				$after['properties'][$code] = 'STUB-' . $elementId;
			} elseif ($dataType === 'number') {
				$after['properties'][$code] = '10';
			} elseif ($dataType === 'date') {
				$after['properties'][$code] = date('d.m.Y');
			} elseif ($dataType === 'datetime') {
				$after['properties'][$code] = date('d.m.Y H:i:s');
			} elseif ($dataType === 'enum') {
				$enums = (array)($meta['enums'] ?? []);
				$after['properties'][$code] = !empty($enums[0]['value']) ? (string)$enums[0]['value'] : '[stub]';
			} else {
				$after['properties'][$code] = '[stub]';
			}
			$changed = true;
		}

		$beforeSeo = (array)($before['seo'] ?? []);
		foreach ($seoList as $code) {
			$code = (string)$code;
			if (!in_array($code, $allowedSeo, true)) {
				continue;
			}
			$current = trim((string)($beforeSeo[$code] ?? ''));
			if ($onlyEmpty && $current !== '') {
				$skippedCodes[] = $code;
				continue;
			}
			if ($code === 'ELEMENT_META_DESCRIPTION' || $code === 'SECTION_META_DESCRIPTION') {
				$after['seo'][$code] = 'SEO stub description for ' . ($name !== '' ? $name : ('#' . $elementId));
			} elseif ($code === 'ELEMENT_META_KEYWORDS' || $code === 'SECTION_META_KEYWORDS') {
				$after['seo'][$code] = 'stub, seo, ' . ($name !== '' ? mb_strtolower($name) : 'item');
			} elseif (strpos($code, '_FILE_NAME') !== false) {
				$after['seo'][$code] = 'stub-image-' . max(1, $elementId);
			} else {
				$after['seo'][$code] = 'SEO stub: ' . ($name !== '' ? $name : ('#' . $elementId));
			}
			$changed = true;
		}

		$imgOpts = is_array($options['images'] ?? null) ? $options['images'] : [];
		$modelImg = trim((string)($options['model_image'] ?? Config::getDefaultImageModel()));
		$mockBySize = [];
		foreach ($imageList as $code) {
			$code = (string)$code;
			if ($code === '') {
				continue;
			}
			$beforeImg = $before['images'][$code] ?? null;
			$hasImage = is_array($beforeImg) && (
				!empty($beforeImg['id']) || !empty($beforeImg['src']) || !empty($beforeImg['tmp'])
			);
			if ($onlyEmpty && $hasImage) {
				$skippedCodes[] = $code;
				continue;
			}

			$size = JobService::imageSizeForCode($imgOpts, $code, $modelImg);
			$sizeKey = $size['width'] . 'x' . $size['height'];
			if (!isset($mockBySize[$sizeKey])) {
				$mockBySize[$sizeKey] = $this->createMockImage(
					$name,
					$elementId,
					$size['width'],
					$size['height']
				);
			}
			$mockPath = $mockBySize[$sizeKey];
			if (!$mockPath) {
				continue;
			}
			$rel = str_replace($_SERVER['DOCUMENT_ROOT'], '', $mockPath);
			$after['images'][$code] = [
				'tmp' => $rel,
				'name' => basename($mockPath),
				'abs' => $mockPath,
			];
			$changed = true;
		}

		if ($skippedCodes) {
			$after['_skipped'] = array_values(array_unique($skippedCodes));
		}

		if (!$changed) {
			// only_empty: nothing to fill → intentional skip («Без изменений»).
			// Otherwise empty output when content was expected → error (same contract for future AI processors).
			if ($onlyEmpty) {
				return [
					'after' => $after,
					'status' => 'skipped',
				];
			}
			return [
				'after' => $after,
				'status' => 'error',
				'error' => 'Процессор не вернул изменений для выбранных полей',
			];
		}

		return [
			'after' => $after,
			'status' => 'ready',
		];
	}

	protected function createMockImage(string $name, int $elementId, int $w = 800, int $h = 800): ?string
	{
		if (!function_exists('imagecreatetruecolor')) {
			return null;
		}

		$w = max(64, min(2048, $w));
		$h = max(64, min(2048, $h));
		$im = imagecreatetruecolor($w, $h);
		$white = imagecolorallocate($im, 255, 255, 255);
		$gray = imagecolorallocate($im, 180, 180, 180);
		$dark = imagecolorallocate($im, 60, 60, 60);
		$accent = imagecolorallocate($im, 100, 120, 140);

		imagefilledrectangle($im, 0, 0, $w, $h, $white);
		imagerectangle($im, 40, 40, $w - 40, $h - 40, $gray);
		imagefilledrectangle($im, 120, 180, $w - 120, $h - 220, $accent);

		$label = $name !== '' ? $name : ('Item #' . $elementId);
		$label = mb_substr($label, 0, 48);
		$lines = $this->wrapText($label, 36);
		$y = (int)($h / 2 - (count($lines) * 18) / 2);
		$font = $this->fontPath();
		foreach ($lines as $line) {
			if ($font !== '') {
				$box = @imagettfbbox(16, 0, $font, $line);
				if ($box) {
					$textW = abs($box[2] - $box[0]);
					$x = (int)(($w - $textW) / 2);
					imagettftext($im, 16, 0, $x, $y, $dark, $font, $line);
					$y += 28;
					continue;
				}
			}
			$ascii = self::toAsciiPreview($line);
			imagestring($im, 5, max(60, (int)(($w - strlen($ascii) * imagefontwidth(5)) / 2)), $y - 10, $ascii, $dark);
			$y += 28;
		}

		$stub = 'STUB IMAGE';
		imagestring($im, 3, (int)(($w - imagefontwidth(3) * strlen($stub)) / 2), $h - 80, $stub, $gray);

		$dir = Config::getTmpDir();
		$file = $dir . '/stub_' . $elementId . '_' . time() . '_' . mt_rand(1000, 9999) . '.jpg';
		$ok = imagejpeg($im, $file, 90);
		imagedestroy($im);

		return $ok ? $file : null;
	}

	protected function fontPath(): string
	{
		$candidates = [
			'/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
			'/usr/share/fonts/truetype/liberation/LiberationSans-Regular.ttf',
			'/usr/share/fonts/truetype/freefont/FreeSans.ttf',
		];
		foreach ($candidates as $path) {
			if (is_file($path)) {
				return $path;
			}
		}
		return '';
	}

	protected function wrapText(string $text, int $width): array
	{
		$words = preg_split('/\s+/u', $text) ?: [];
		$lines = [];
		$current = '';
		foreach ($words as $word) {
			$try = $current === '' ? $word : $current . ' ' . $word;
			if (mb_strlen($try) > $width && $current !== '') {
				$lines[] = $current;
				$current = $word;
			} else {
				$current = $try;
			}
		}
		if ($current !== '') {
			$lines[] = $current;
		}
		return $lines ?: [$text];
	}

	protected static function toAsciiPreview(string $text): string
	{
		$map = [
			'А'=>'A','Б'=>'B','В'=>'V','Г'=>'G','Д'=>'D','Е'=>'E','Ё'=>'E','Ж'=>'Zh','З'=>'Z','И'=>'I','Й'=>'Y',
			'К'=>'K','Л'=>'L','М'=>'M','Н'=>'N','О'=>'O','П'=>'P','Р'=>'R','С'=>'S','Т'=>'T','У'=>'U','Ф'=>'F',
			'Х'=>'H','Ц'=>'C','Ч'=>'Ch','Ш'=>'Sh','Щ'=>'Sch','Ъ'=>'','Ы'=>'Y','Ь'=>'','Э'=>'E','Ю'=>'Yu','Я'=>'Ya',
			'а'=>'a','б'=>'b','в'=>'v','г'=>'g','д'=>'d','е'=>'e','ё'=>'e','ж'=>'zh','з'=>'z','и'=>'i','й'=>'y',
			'к'=>'k','л'=>'l','м'=>'m','н'=>'n','о'=>'o','п'=>'p','р'=>'r','с'=>'s','т'=>'t','у'=>'u','ф'=>'f',
			'х'=>'h','ц'=>'c','ч'=>'ch','ш'=>'sh','щ'=>'sch','ъ'=>'','ы'=>'y','ь'=>'','э'=>'e','ю'=>'yu','я'=>'ya',
			'×'=>'x','Ø'=>'D','ø'=>'d',
		];
		$out = strtr($text, $map);
		$out = preg_replace('/[^\x20-\x7E]/', '?', $out) ?? $out;
		return mb_substr($out, 0, 60);
	}
}
