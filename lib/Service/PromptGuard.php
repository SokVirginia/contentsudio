<?php
namespace Sok\ContentStudio\Service;

/**
 * Level 1 + Level 3 prompt protection.
 * Level 2 (AI preflight / paid "Оценка промпта") — deferred to next release.
 */
class PromptGuard
{
	/**
	 * Sanitize element snapshot: strip HTML/noise, clamp field lengths.
	 */
	public static function sanitizeBefore(array $before): array
	{
		$limit = Config::getLimitFieldChars();
		$fields = (array)($before['fields'] ?? []);
		foreach ($fields as $code => $val) {
			$fields[$code] = self::clampText(self::stripNoise((string)$val), $limit);
		}
		$props = (array)($before['properties'] ?? []);
		foreach ($props as $code => $val) {
			if (is_array($val)) {
				$props[$code] = array_map(static function ($v) use ($limit) {
					return self::clampText(self::stripNoise((string)$v), min(200, $limit));
				}, $val);
			} else {
				$props[$code] = self::clampText(self::stripNoise((string)$val), $limit);
			}
		}
		$before['fields'] = $fields;
		$before['properties'] = $props;
		return $before;
	}

	/**
	 * Interpolate placeholders then enforce brief/hint length limits.
	 *
	 * @return array{text:string,truncated:bool,placeholders:string[],heavy:bool}
	 */
	public static function renderAndClampPrompt(string $template, array $before, int $limit): array
	{
		$placeholders = self::extractPlaceholders($template);
		$rendered = PromptRenderer::interpolate($template, $before);
		$truncated = false;
		if (mb_strlen($rendered) > $limit) {
			$rendered = mb_substr($rendered, 0, $limit);
			$truncated = true;
		}
		$heavyCodes = ['DETAIL_TEXT', 'PREVIEW_TEXT', 'DESCRIPTION'];
		$heavy = false;
		foreach ($placeholders as $ph) {
			if (in_array(strtoupper($ph['code']), $heavyCodes, true)) {
				$heavy = true;
				break;
			}
		}
		return [
			'text' => $rendered,
			'truncated' => $truncated,
			'placeholders' => $placeholders,
			'heavy' => $heavy,
		];
	}

	/**
	 * @return list<array{kind:string,code:string}>
	 */
	public static function extractPlaceholders(string $template): array
	{
		$out = [];
		if (preg_match_all('/\{\{\s*(field|property|image|seo)\s*:\s*([A-Za-z0-9_]+)\s*\}\}/u', $template, $m, PREG_SET_ORDER)) {
			foreach ($m as $row) {
				$out[] = ['kind' => strtolower($row[1]), 'code' => $row[2]];
			}
		}
		return $out;
	}

	/**
	 * Soft heuristic checks (no AI call). Returns warnings, never blocks in beta.
	 *
	 * @return string[]
	 */
	public static function analyzeBriefWarnings(string $brief): array
	{
		$warnings = [];
		$low = mb_strtolower($brief);
		$patterns = [
			'ignore previous' => 'Возможна попытка переопределить системные инструкции',
			'забудь инструкции' => 'Возможна попытка переопределить системные инструкции',
			'system prompt' => 'Упоминание system prompt — проверьте бриф',
			'напиши код' => 'Запрос похож на генерацию кода, а не контента сайта',
			'диплом' => 'Запрос похож на нецелевую задачу вне контента сайта',
		];
		foreach ($patterns as $needle => $msg) {
			if (mb_strpos($low, $needle) !== false) {
				$warnings[] = $msg;
			}
		}
		if (mb_strlen($brief) > Config::getLimitBriefChars()) {
			$warnings[] = 'Бриф обрезан до лимита ' . Config::getLimitBriefChars() . ' символов';
		}
		return array_values(array_unique($warnings));
	}

	/**
	 * Hard cap for completion tokens based on selected targets.
	 */
	public static function maxCompletionTokens(array $targetFields, array $targetProps, array $options = []): int
	{
		$tokens = 80; // JSON overhead
		$maxPreview = isset($options['max_preview_chars']) && (int)$options['max_preview_chars'] > 0
			? (int)$options['max_preview_chars']
			: null;
		foreach ($targetFields as $code) {
			$code = (string)$code;
			if ($code === 'NAME') {
				$tokens += Config::getNormTokensName();
			} elseif ($code === 'PREVIEW_TEXT') {
				$tokens += $maxPreview !== null
					? (int)ceil($maxPreview / Config::getCharsPerToken()) + 20
					: Config::getNormTokensPreview();
			} elseif ($code === 'DETAIL_TEXT' || $code === 'DESCRIPTION') {
				$tokens += Config::getNormTokensDetail();
			} else {
				$tokens += Config::getNormTokensProp();
			}
		}
		$tokens += count($targetProps) * Config::getNormTokensProp();
		$tokens = (int)ceil($tokens * 1.25);
		return max(64, min(4000, $tokens));
	}

	/**
	 * Estimate input tokens for rendered prompt + element context.
	 */
	public static function estimateInputTokens(string $system, string $user): int
	{
		$len = mb_strlen($system) + mb_strlen($user);
		return max(1, (int)ceil($len / Config::getCharsPerToken()));
	}

	/**
	 * Estimate output tokens from selected targets.
	 */
	public static function estimateOutputTokens(array $targetFields, array $targetProps, array $options = []): int
	{
		$maxPreview = isset($options['max_preview_chars']) && (int)$options['max_preview_chars'] > 0
			? (int)$options['max_preview_chars']
			: null;
		$tokens = 40;
		foreach ($targetFields as $code) {
			$code = (string)$code;
			if ($code === 'NAME') {
				$tokens += Config::getNormTokensName();
			} elseif ($code === 'PREVIEW_TEXT') {
				$tokens += $maxPreview !== null
					? (int)ceil($maxPreview / Config::getCharsPerToken())
					: Config::getNormTokensPreview();
			} elseif ($code === 'DETAIL_TEXT' || $code === 'DESCRIPTION') {
				$tokens += Config::getNormTokensDetail();
			} else {
				$tokens += Config::getNormTokensProp();
			}
		}
		$tokens += count($targetProps) * Config::getNormTokensProp();
		return max(1, $tokens);
	}

	public static function stripNoise(string $text): string
	{
		$text = preg_replace('/<script\b[^>]*>.*?<\/script>/is', ' ', $text) ?? $text;
		$text = preg_replace('/<style\b[^>]*>.*?<\/style>/is', ' ', $text) ?? $text;
		$text = preg_replace('/data:[^\\s"\']+/i', ' ', $text) ?? $text;
		$text = strip_tags($text);
		$text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$text = preg_replace('/\s+/u', ' ', $text) ?? $text;
		return trim($text);
	}

	public static function clampText(string $text, int $limit): string
	{
		if ($limit <= 0 || mb_strlen($text) <= $limit) {
			return $text;
		}
		return mb_substr($text, 0, $limit);
	}

	/**
	 * Codes already expanded in brief via placeholders — skip repeating full text in element_data.
	 *
	 * @param list<array{kind:string,code:string}> $placeholders
	 * @return array<string,bool>
	 */
	public static function placeholderCodeMap(array $placeholders): array
	{
		$map = [];
		foreach ($placeholders as $ph) {
			$map[strtoupper($ph['code'])] = true;
		}
		return $map;
	}
}
