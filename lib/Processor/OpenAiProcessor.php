<?php
namespace Sok\ContentStudio\Processor;

use Sok\ContentStudio\Service\AiHttpClient;
use Sok\ContentStudio\Service\Config;
use Sok\ContentStudio\Service\FieldCatalog;
use Sok\ContentStudio\Service\JobService;
use Sok\ContentStudio\Service\PromptGuard;
use Sok\ContentStudio\Service\PromptRenderer;

/**
 * Real OpenAI processor for text fields, iblock properties (structured JSON) and images.
 */
class OpenAiProcessor implements ProcessorInterface
{
	/** @var int */
	protected $jobId = 0;

	/** @var int */
	protected $elementId = 0;

	public function process(array $before, array $targets, array $context): array
	{
		$targets = JobService::hydrateTargets($targets);
		$options = is_array($context['options'] ?? null)
			? $context['options']
			: (is_array($targets['options'] ?? null) ? $targets['options'] : []);

		$onlyEmpty = array_key_exists('only_empty', $options)
			? (bool)$options['only_empty']
			: true;
		$maxPreviewChars = isset($options['max_preview_chars']) && (int)$options['max_preview_chars'] > 0
			? (int)$options['max_preview_chars']
			: null;

		$iblockId = (int)($context['iblock_id'] ?? 0);
		$elementId = (int)($context['element_id'] ?? 0);
		$this->jobId = (int)($context['job_id'] ?? 0);
		$this->elementId = $elementId;
		$mainPrompt = (string)($context['prompt'] ?? $targets['prompt'] ?? '');
		$entityType = JobService::normalizeEntityType(
			(string)($context['entity_type'] ?? $targets['entity_type'] ?? 'elements')
		);
		$isSection = $entityType === 'sections';
		$metaMap = $iblockId > 0 ? FieldCatalog::getMap($iblockId, $entityType) : [];
		$allowedFields = $isSection ? Config::getAllowedSectionFields() : Config::getAllowedFields();
		$allowedSeo = $isSection ? Config::getAllowedSectionSeo() : Config::getAllowedSeo();

		$fieldList = (array)($targets['fields'] ?? []);
		$propList = (array)($targets['properties'] ?? []);
		$imageList = (array)($targets['images'] ?? []);
		$seoList = (array)($targets['seo'] ?? []);

		$before = PromptGuard::sanitizeBefore($before);
		$skippedCodes = [];

		$fieldsToGenerate = [];
		foreach ($fieldList as $code) {
			$code = (string)$code;
			if (!in_array($code, $allowedFields, true)) {
				continue;
			}
			$cur = trim((string)($before['fields'][$code] ?? ''));
			if ($onlyEmpty && $cur !== '') {
				$skippedCodes[] = $code;
				continue;
			}
			$fieldsToGenerate[] = $code;
		}

		$propsToGenerate = [];
		$beforeProps = (array)($before['properties'] ?? []);
		foreach ($propList as $code) {
			$code = (string)$code;
			if ($code === '') {
				continue;
			}
			$cur = is_scalar($beforeProps[$code] ?? null) ? trim((string)$beforeProps[$code]) : '';
			if ($onlyEmpty && $cur !== '') {
				$skippedCodes[] = $code;
				continue;
			}
			$propsToGenerate[] = $code;
		}

		$seoToGenerate = [];
		$beforeSeo = (array)($before['seo'] ?? []);
		foreach ($seoList as $code) {
			$code = (string)$code;
			if (!in_array($code, $allowedSeo, true)) {
				continue;
			}
			$cur = trim((string)($beforeSeo[$code] ?? ''));
			if ($onlyEmpty && $cur !== '') {
				$skippedCodes[] = $code;
				continue;
			}
			$seoToGenerate[] = $code;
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
				$skippedCodes[] = $code;
				continue;
			}
			$imagesToGenerate[] = $code;
		}

		$after = [
			'fields' => [],
			'properties' => [],
			'images' => [],
			'seo' => [],
		];
		if ($skippedCodes) {
			$after['_skipped'] = array_values(array_unique($skippedCodes));
		}

		$usage = [
			'text_calls' => 0,
			'images_generated' => 0,
			'prompt_tokens' => 0,
			'completion_tokens' => 0,
			'web_search' => 0,
			'realism_checks' => 0,
			'model_text' => '',
			'model_image' => '',
			'element_id' => $elementId,
			'charged_rub' => 0.0,
		];

		if (
			!$fieldsToGenerate
			&& !$propsToGenerate
			&& !$seoToGenerate
			&& !$imagesToGenerate
			&& !$imagesToEdit
		) {
			if ($skippedCodes) {
				$after['_skipped'] = array_values(array_unique($skippedCodes));
			}
			return [
				'after' => $after,
				'status' => 'skipped',
				'usage' => $usage,
			];
		}

		$changed = false;

		if ($fieldsToGenerate || $propsToGenerate || $seoToGenerate) {
			$modelText = trim((string)($options['model_text'] ?? Config::getDefaultTextModel()));
			if ($modelText === '') {
				$modelText = Config::getDefaultTextModel();
			}
			$usage['model_text'] = $modelText;

			// web_search UI removed: do not run the extra fact-enrichment call.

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

			$resp = $this->trackedRequest($usage, 'text', 'POST', '/chat/completions', $payload);
			$usage['text_calls']++;
			self::accumulateUsage($usage, $resp);

			$content = (string)($resp['choices'][0]['message']['content'] ?? '');
			$parsed = self::parseJsonContent($content);

			$outFields = is_array($parsed['fields'] ?? null) ? $parsed['fields'] : [];
			$outProps = is_array($parsed['properties'] ?? null) ? $parsed['properties'] : [];
			$outSeo = is_array($parsed['seo'] ?? null) ? $parsed['seo'] : [];

			foreach ($fieldsToGenerate as $code) {
				$val = isset($outFields[$code]) ? trim((string)$outFields[$code]) : (isset($parsed[$code]) ? trim((string)$parsed[$code]) : '');
				if ($val === '') {
					continue;
				}
				if ($code === 'PREVIEW_TEXT' && $maxPreviewChars !== null && mb_strlen($val) > $maxPreviewChars) {
					$val = mb_substr($val, 0, $maxPreviewChars);
				}
				$prev = trim((string)($before['fields'][$code] ?? ''));
				if ($onlyEmpty && $prev !== '' && $val === $prev) {
					$skippedCodes[] = $code;
					continue;
				}
				$after['fields'][$code] = $val;
				$changed = true;
			}

			foreach ($propsToGenerate as $code) {
				$rawVal = $outProps[$code] ?? ($parsed[$code] ?? null);
				if ($rawVal === null) {
					continue;
				}
				if (is_array($rawVal)) {
					$rawVal = implode(', ', array_map('strval', $rawVal));
				}
				$val = trim((string)$rawVal);
				if ($val === '') {
					continue;
				}
				$prev = is_scalar($beforeProps[$code] ?? null) ? trim((string)$beforeProps[$code]) : '';
				if ($onlyEmpty && $prev !== '' && $val === $prev) {
					$skippedCodes[] = $code;
					continue;
				}
				$after['properties'][$code] = $val;
				$changed = true;
			}

			foreach ($seoToGenerate as $code) {
				$val = isset($outSeo[$code])
					? trim((string)$outSeo[$code])
					: (isset($parsed[$code]) ? trim((string)$parsed[$code]) : '');
				if ($val === '') {
					continue;
				}
				$prev = trim((string)($beforeSeo[$code] ?? ''));
				if ($onlyEmpty && $prev !== '' && $val === $prev) {
					$skippedCodes[] = $code;
					continue;
				}
				$after['seo'][$code] = $val;
				$changed = true;
			}
		}

		if ($skippedCodes) {
			$after['_skipped'] = array_values(array_unique($skippedCodes));
		}

		if ($imagesToGenerate || $imagesToEdit) {
			$modelImg = trim((string)($options['model_image'] ?? Config::getDefaultImageModel()));
			if ($modelImg === '') {
				$modelImg = Config::getDefaultImageModel();
			}
			$usage['model_image'] = $modelImg;
			$imgOpts = is_array($options['images'] ?? null) ? $options['images'] : [];
			$checkRealism = array_key_exists('check_realism', $imgOpts) && !empty($imgOpts['check_realism']);

			$storeImage = function (string $code, string $savedPath) use (&$after, &$changed, &$usage, $checkRealism, $before): void {
				$usage['images_generated']++;
				if ($checkRealism) {
					$this->runRealismCheck($savedPath, $before, $usage, 'realism-' . $code);
				}
				$rel = str_replace($_SERVER['DOCUMENT_ROOT'], '', $savedPath);
				$after['images'][$code] = [
					'tmp' => $rel,
					'name' => basename($savedPath),
					'abs' => $savedPath,
				];
				$changed = true;
			};

			$fieldErrors = [];
			if ($imagesToGenerate) {
				$sizeGroups = [];
				foreach ($imagesToGenerate as $code) {
					$size = JobService::imageSizeForCode($imgOpts, (string)$code, $modelImg);
					$key = (string)($size['api_size'] ?? ($size['width'] . 'x' . $size['height']));
					if (!isset($sizeGroups[$key])) {
						$sizeGroups[$key] = [
							'width' => $size['width'],
							'height' => $size['height'],
							'api_size' => $key,
							'codes' => [],
						];
					}
					$sizeGroups[$key]['codes'][] = (string)$code;
				}
				$imgPrompt = PromptRenderer::buildImagePrompt($before, $mainPrompt, $options);
				$transparentBg = ((string)($imgOpts['background'] ?? '') === 'transparent');
				$imageQuality = $this->imageApiQuality($modelImg, $imgOpts);
				foreach ($sizeGroups as $group) {
					try {
						$savedPath = $this->generateAndSaveImage(
							$modelImg,
							$imgPrompt,
							$elementId,
							(int)$group['width'],
							(int)$group['height'],
							$usage,
							'img-' . implode('-', $group['codes']),
							$transparentBg,
							$imageQuality
						);
						if ($savedPath !== null) {
							// One API image may be shared by several fields of the same size.
							$usage['images_generated']++;
							if ($checkRealism) {
								$this->runRealismCheck($savedPath, $before, $usage, 'realism-' . implode('-', $group['codes']));
							}
							$rel = str_replace($_SERVER['DOCUMENT_ROOT'], '', $savedPath);
							foreach ($group['codes'] as $code) {
								$after['images'][$code] = [
									'tmp' => $rel,
									'name' => basename($savedPath),
									'abs' => $savedPath,
								];
								$changed = true;
							}
						}
					} catch (\Throwable $e) {
						foreach ($group['codes'] as $code) {
							$fieldErrors[] = ['code' => $code, 'message' => $e->getMessage()];
						}
					}
				}
			}

			foreach ($imagesToEdit as $code) {
				try {
					$srcPath = self::resolveExistingImagePath((array)($before['images'][$code] ?? []));
					if ($srcPath === '') {
						$fieldErrors[] = ['code' => $code, 'message' => 'Нет исходной картинки'];
						continue;
					}
					$size = JobService::imageSizeForCode($imgOpts, (string)$code, $modelImg);
					$editPrompt = PromptRenderer::buildImageEditPrompt($before, $mainPrompt, $options, $code);
					$savedPath = $this->editAndSaveImage(
						$modelImg,
						$editPrompt,
						$srcPath,
						$elementId,
						$code,
						$size['width'],
						$size['height'],
						$usage,
						((string)($imgOpts['background'] ?? '') === 'transparent'),
						$this->imageApiQuality($modelImg, $imgOpts)
					);
					if ($savedPath !== null) {
						$storeImage($code, $savedPath);
					}
				} catch (\Throwable $e) {
					$fieldErrors[] = ['code' => $code, 'message' => $e->getMessage()];
				}
			}
			if ($fieldErrors) {
				$after['_field_errors'] = $fieldErrors;
			}
		}

		$errorText = '';
		if (!empty($after['_field_errors'])) {
			$parts = [];
			foreach ($after['_field_errors'] as $row) {
				$parts[] = (string)$row['code'] . ': ' . (string)$row['message'];
			}
			$errorText = implode('; ', $parts);
		}

		if (!$changed) {
			return [
				'after' => $after,
				'status' => 'error',
				'error' => $errorText !== '' ? $errorText : 'ИИ не вернул заполненных значений для выбранных полей',
				'usage' => $usage,
			];
		}

		return [
			'after' => $after,
			'status' => 'ready',
			'error' => $errorText,
			'usage' => $usage,
		];
	}

	/**
	 * Отдельный vision-вызов. Его токены не складываются в локальный usage:
	 * цену этого шага сервис уже вернул в billing.
	 */
	protected function runRealismCheck(string $absPath, array $before, array &$usage, string $step): void
	{
		if (!is_file($absPath)) {
			return;
		}
		$binary = @file_get_contents($absPath);
		if ($binary === false || $binary === '') {
			return;
		}
		// Downscale for Vision to cut provider cost (billing stays flat either way).
		$b64 = self::jpegPreviewBase64($binary, 512, 512);
		if ($b64 === '') {
			$b64 = base64_encode($binary);
		}
		$name = trim((string)($before['fields']['NAME'] ?? 'content'));
		$visionModel = 'gpt-4o-mini';
		$payload = [
			'model' => $visionModel,
			'messages' => [
				[
					'role' => 'user',
					'content' => [
						[
							'type' => 'text',
							'text' => 'Оцени фотореализм изображения для контента сайта «' . PromptGuard::clampText($name, 120)
								. '». Ответь JSON: {"ok":true|false,"score":0-100,"notes":"..."}.',
						],
						[
							'type' => 'image_url',
							'image_url' => [
								'url' => 'data:image/jpeg;base64,' . $b64,
								'detail' => 'low',
							],
						],
					],
				],
			],
			'max_tokens' => 120,
		];
		try {
			$this->trackedRequest($usage, $step, 'POST', '/chat/completions', $payload, ['timeout' => 90]);
			$usage['realism_checks']++;
		} catch (\Throwable $e) {
			// Non-fatal: image already generated
		}
	}

	protected static function jpegPreviewBase64(string $binary, int $maxW, int $maxH): string
	{
		if (!function_exists('imagecreatefromstring') || !function_exists('imagejpeg')) {
			return '';
		}
		$src = @imagecreatefromstring($binary);
		if ($src === false) {
			return '';
		}
		$sw = imagesx($src);
		$sh = imagesy($src);
		if ($sw <= 0 || $sh <= 0) {
			imagedestroy($src);
			return '';
		}
		$scale = min(1.0, $maxW / $sw, $maxH / $sh);
		$dw = max(1, (int)round($sw * $scale));
		$dh = max(1, (int)round($sh * $scale));
		$dst = imagecreatetruecolor($dw, $dh);
		imagecopyresampled($dst, $src, 0, 0, 0, 0, $dw, $dh, $sw, $sh);
		ob_start();
		imagejpeg($dst, null, 72);
		$out = ob_get_clean();
		imagedestroy($src);
		imagedestroy($dst);
		return $out !== false && $out !== '' ? base64_encode($out) : '';
	}

	protected static function accumulateUsage(array &$usage, array $resp): void
	{
		$u = is_array($resp['usage'] ?? null) ? $resp['usage'] : [];
		$usage['prompt_tokens'] = (int)$usage['prompt_tokens'] + max(0, (int)($u['prompt_tokens'] ?? 0));
		$usage['completion_tokens'] = (int)$usage['completion_tokens'] + max(0, (int)($u['completion_tokens'] ?? 0));
	}

	protected static function resolveExistingImagePath(array $img): string
	{
		$src = trim((string)($img['src'] ?? ''));
		if ($src !== '') {
			$path = $src;
			if (preg_match('#^https?://#i', $src)) {
				$path = (string)(parse_url($src, PHP_URL_PATH) ?: '');
			}
			if ($path !== '') {
				$abs = rtrim((string)$_SERVER['DOCUMENT_ROOT'], '/') . '/' . ltrim($path, '/');
				if (is_file($abs)) {
					return $abs;
				}
			}
		}
		$id = (int)($img['id'] ?? 0);
		if ($id > 0 && class_exists('\CFile')) {
			$file = \CFile::GetFileArray($id);
			$rel = is_array($file) ? (string)($file['SRC'] ?? '') : '';
			if ($rel !== '') {
				$abs = rtrim((string)$_SERVER['DOCUMENT_ROOT'], '/') . '/' . ltrim($rel, '/');
				if (is_file($abs)) {
					return $abs;
				}
			}
		}
		return '';
	}

	/**
	 * gpt-image принимает low|medium|high. У dall-e-* эти значения не отправляем.
	 */
	protected function imageApiQuality(string $model, array $imgOpts): ?string
	{
		if (strpos(strtolower($model), 'dall-e-') === 0) {
			return null;
		}
		$quality = strtolower(trim((string)($imgOpts['quality'] ?? 'medium')));
		return in_array($quality, ['low', 'medium', 'high'], true) ? $quality : 'medium';
	}

	/**
	 * Edit an existing image via /images/edits (file upload, not a URL in the prompt).
	 */
	protected function editAndSaveImage(
		string $model,
		string $prompt,
		string $sourceAbs,
		int $elementId,
		string $code,
		int $targetW,
		int $targetH,
		array &$usage,
		bool $transparent = false,
		?string $quality = null
	): ?string {
		if (!is_file($sourceAbs)) {
			throw new \RuntimeException('Нет исходной картинки для поля ' . $code);
		}
		$mime = function_exists('mime_content_type') ? (string)mime_content_type($sourceAbs) : 'image/jpeg';
		if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
			$mime = 'image/jpeg';
		}
		$resolved = \Sok\ContentStudio\Service\Config::resolveImageGenerationSize($model, $targetW, $targetH);
		$fields = [
			'model' => $model,
			'prompt' => mb_substr($prompt, 0, 3800),
			'n' => '1',
			'size' => $resolved['api_size'],
			'image' => new \CURLFile($sourceAbs, $mime, basename($sourceAbs)),
		];
		$lowModel = strtolower($model);
		if ($transparent && strpos($lowModel, 'gpt-image') !== false) {
			$fields['background'] = 'transparent';
		}
		if ($quality !== null && strpos($lowModel, 'dall-e-') !== 0) {
			$fields['quality'] = $quality;
		}
		$resp = $this->trackedMultipart($usage, 'edit-' . $code, '/images/edits', $fields, ['timeout' => 180]);
		return $this->saveImageResponse(
			$resp,
			$elementId . '_' . $code,
			(int)$resolved['output_w'],
			(int)$resolved['output_h'],
			$transparent
		);
	}

	/**
	 * Call OpenAI /images/generations, decode image and resize to requested WxH in tmp dir.
	 */
	protected function generateAndSaveImage(
		string $model,
		string $prompt,
		int $elementId,
		int $targetW,
		int $targetH,
		array &$usage,
		string $step,
		bool $transparent = false,
		?string $quality = null
	): ?string {
		$resolved = \Sok\ContentStudio\Service\Config::resolveImageGenerationSize($model, $targetW, $targetH);
		$lowModel = strtolower($model);
		$payload = [
			'model' => $model,
			'prompt' => mb_substr($prompt, 0, 3800),
			'n' => 1,
			'size' => $resolved['api_size'],
		];
		if (strpos($lowModel, 'dall-e-') === 0) {
			$payload['response_format'] = 'b64_json';
		} elseif ($quality !== null) {
			$payload['quality'] = $quality;
		}
		// gpt-image-* supports explicit transparent background in the API.
		if ($transparent && strpos($lowModel, 'gpt-image') !== false) {
			$payload['background'] = 'transparent';
		}

		$resp = $this->trackedRequest($usage, $step, 'POST', '/images/generations', $payload, ['timeout' => 120]);
		return $this->saveImageResponse(
			$resp,
			(string)$elementId,
			(int)$resolved['output_w'],
			(int)$resolved['output_h'],
			$transparent
		);
	}

	protected function saveImageResponse(
		array $resp,
		string $nameKey,
		int $targetW,
		int $targetH,
		bool $preserveAlpha = false
	): ?string {
		$first = $resp['data'][0] ?? null;
		if (!is_array($first)) {
			throw new \RuntimeException('OpenAI Images API не вернул данные изображения');
		}

		$binary = '';
		if (!empty($first['b64_json'])) {
			$decoded = base64_decode((string)$first['b64_json'], true);
			if ($decoded !== false) {
				$binary = $decoded;
			}
		} elseif (!empty($first['url'])) {
			$binary = AiHttpClient::downloadBinary((string)$first['url']);
		}

		if ($binary === '') {
			throw new \RuntimeException('Не удалось декодировать изображение от OpenAI');
		}

		$dir = Config::getTmpDir();
		$safeKey = preg_replace('/[^A-Za-z0-9_\-]/', '', $nameKey) ?: 'img';
		$ext = $preserveAlpha ? 'png' : 'jpg';
		$file = $dir . '/ai_' . $safeKey . '_' . time() . '_' . mt_rand(1000, 9999) . '.' . $ext;

		if (function_exists('imagecreatefromstring') && function_exists('imagecreatetruecolor')) {
			$srcIm = @imagecreatefromstring($binary);
			if ($srcIm !== false) {
				$srcW = imagesx($srcIm);
				$srcH = imagesy($srcIm);
				$dstIm = imagecreatetruecolor($targetW, $targetH);
				if ($preserveAlpha) {
					imagealphablending($dstIm, false);
					imagesavealpha($dstIm, true);
					$transparent = imagecolorallocatealpha($dstIm, 0, 0, 0, 127);
					imagefilledrectangle($dstIm, 0, 0, $targetW, $targetH, $transparent);
					imagealphablending($dstIm, true);
				} else {
					$white = imagecolorallocate($dstIm, 255, 255, 255);
					imagefilledrectangle($dstIm, 0, 0, $targetW, $targetH, $white);
				}

				$scale = max($targetW / max(1, $srcW), $targetH / max(1, $srcH));
				$cropW = (int)round($targetW / $scale);
				$cropH = (int)round($targetH / $scale);
				$srcX = max(0, (int)round(($srcW - $cropW) / 2));
				$srcY = max(0, (int)round(($srcH - $cropH) / 2));

				imagecopyresampled($dstIm, $srcIm, 0, 0, $srcX, $srcY, $targetW, $targetH, $cropW, $cropH);
				if ($preserveAlpha) {
					imagealphablending($dstIm, false);
					imagesavealpha($dstIm, true);
					$ok = imagepng($dstIm, $file, 6);
				} else {
					$ok = imagejpeg($dstIm, $file, 92);
				}
				imagedestroy($srcIm);
				imagedestroy($dstIm);
				if ($ok) {
					return $file;
				}
			}
		}

		$written = file_put_contents($file, $binary);
		return $written !== false ? $file : null;
	}

	/**
	 * @param array<string, mixed> $extra
	 */
	protected function trackedRequest(array &$usage, string $step, string $method, string $path, ?array $payload, array $extra = []): array
	{
		$resp = AiHttpClient::request($method, $path, $payload, $this->callOverrides($step, $extra));
		self::absorbBilling($usage, $resp);
		return $resp;
	}

	/**
	 * @param array<string, mixed> $fields
	 * @param array<string, mixed> $extra
	 */
	protected function trackedMultipart(array &$usage, string $step, string $path, array $fields, array $extra = []): array
	{
		$resp = AiHttpClient::requestMultipart('POST', $path, $fields, $this->callOverrides($step, $extra));
		self::absorbBilling($usage, $resp);
		return $resp;
	}

	/**
	 * @param array<string, mixed> $extra
	 * @return array<string, mixed>
	 */
	protected function callOverrides(string $step, array $extra = []): array
	{
		if ($this->elementId > 0) {
			$extra['element_id'] = $this->elementId;
		}
		if ($this->jobId > 0) {
			$extra['job_id'] = $this->jobId;
			$safeStep = preg_replace('/[^A-Za-z0-9_\-]/', '-', $step) ?: 'step';
			$extra['idempotency_key'] = 'job-' . $this->jobId . '-el-' . $this->elementId . '-' . $safeStep;
		}
		return $extra;
	}

	protected static function absorbBilling(array &$usage, array $resp): void
	{
		if (!isset($resp['billing']['charged_rub']) || $resp['billing']['charged_rub'] === '') {
			return;
		}
		$usage['charged_rub'] = round((float)($usage['charged_rub'] ?? 0) + (float)$resp['billing']['charged_rub'], 2);
	}

	protected static function parseJsonContent(string $raw): array
	{
		$clean = trim($raw);
		if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/su', $clean, $m)) {
			$clean = trim($m[1]);
		}
		$decoded = json_decode($clean, true);
		return is_array($decoded) ? $decoded : [];
	}
}
