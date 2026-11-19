<?php
namespace Sok\ContentStudio\Service;

use Bitrix\Main\Config\Option;

/**
 * HTTP-клиент сервиса cs.sok24.ru. Ключ площадки, без прокси и без ключа провайдера.
 */
class AiHttpClient
{
	public const CACHE_OPTION = 'OPENAI_MODELS_CACHE_JSON';

	/**
	 * @param string $method 'GET' | 'POST'
	 * @param string $path например '/models', '/chat/completions', '/billing/quote'
	 * @param array|null $payload
	 * @param array{api_key?:string,base_url?:string,timeout?:int,job_id?:int|string,element_id?:int|string,idempotency_key?:string} $overrides
	 * @return array
	 */
	public static function request(
		string $method,
		string $path,
		?array $payload = null,
		array $overrides = []
	): array {
		$body = null;
		$headers = self::headers($overrides, true);
		if ($payload !== null) {
			$headers[] = 'Content-Type: application/json';
			$body = json_encode($payload, JSON_UNESCAPED_UNICODE);
		}
		return self::execute($method, $path, $body, $headers, $overrides);
	}

	/**
	 * Multipart (правка фото). CURLFile должен остаться файловой частью.
	 *
	 * @param array<string, mixed> $fields
	 * @param array{api_key?:string,base_url?:string,timeout?:int,job_id?:int|string,element_id?:int|string,idempotency_key?:string} $overrides
	 */
	public static function requestMultipart(
		string $method,
		string $path,
		array $fields,
		array $overrides = []
	): array {
		$headers = self::headers($overrides, false);
		return self::execute($method, $path, $fields, $headers, $overrides, 30);
	}

	/**
	 * Скачать файл по ссылке. Прокси у модуля нет: сервис сам подставляет b64_json.
	 */
	public static function downloadBinary(string $url, array $overrides = []): string
	{
		if (!function_exists('curl_init')) {
			throw new \RuntimeException('Расширение PHP cURL не установлено');
		}
		$timeout = (int)($overrides['timeout'] ?? Config::getOpenAiTimeout());
		$ch = curl_init($url);
		curl_setopt_array($ch, [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_FOLLOWLOCATION => true,
			CURLOPT_CONNECTTIMEOUT => 15,
			CURLOPT_TIMEOUT => max(20, $timeout),
		]);
		$bin = curl_exec($ch);
		$errno = curl_errno($ch);
		$errStr = curl_error($ch);
		$httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
		curl_close($ch);
		if ($errno !== 0 || $bin === false || $httpCode >= 400) {
			throw new \RuntimeException('Не удалось скачать сгенерированное изображение: ' . ($errStr ?: ('HTTP ' . $httpCode)));
		}
		return (string)$bin;
	}

	/**
	 * Активные тарифы сервиса. Вид берётся из поля kind, не из префикса id.
	 *
	 * @param array{api_key?:string,base_url?:string} $overrides
	 * @return array{text: array<int, array{id:string,label:string}>, image: array<int, array{id:string,label:string}>, source: string, warning?: string, updated_at?: string}
	 */
	public static function getModels(bool $forceRefresh = false, array $overrides = []): array
	{
		if (!$forceRefresh && empty($overrides)) {
			$cached = self::readModelCache();
			if ($cached !== null) {
				return $cached;
			}
		}

		try {
			$resp = self::request('GET', '/models', null, $overrides + ['timeout' => 15]);
			$list = is_array($resp['data'] ?? null) ? $resp['data'] : [];
			$classified = self::classifyModels($list);
			if (empty($overrides)) {
				Option::set(
					Config::MODULE_ID,
					self::CACHE_OPTION,
					json_encode([
						'text' => $classified['text'],
						'image' => $classified['image'],
						'source' => 'api',
						'ts' => time(),
					], JSON_UNESCAPED_UNICODE)
				);
			}
			return [
				'text' => $classified['text'],
				'image' => $classified['image'],
				'source' => 'api',
				'updated_at' => date('d.m.Y H:i'),
			];
		} catch (\Throwable $e) {
			$cachedRaw = (string)Option::get(Config::MODULE_ID, self::CACHE_OPTION, '');
			if ($cachedRaw !== '') {
				$cached = json_decode($cachedRaw, true);
				if (is_array($cached) && isset($cached['text'])) {
					return [
						'text' => $cached['text'],
						'image' => $cached['image'] ?? [],
						'source' => 'cache',
						'warning' => $e->getMessage(),
					];
				}
			}
			return [
				'text' => [],
				'image' => [],
				'source' => 'fallback',
				'warning' => $e->getMessage(),
			];
		}
	}

	/**
	 * @param array<int, array> $rawModels
	 * @return array{text: array<int, array{id:string,label:string}>, image: array<int, array{id:string,label:string}>}
	 */
	protected static function classifyModels(array $rawModels): array
	{
		$textIds = [];
		$imageIds = [];
		foreach ($rawModels as $row) {
			$id = trim((string)($row['id'] ?? ''));
			$kind = (string)($row['kind'] ?? '');
			if ($id === '' || ($kind !== 'text' && $kind !== 'image')) {
				continue;
			}
			if ($kind === 'image') {
				$imageIds[$id] = true;
			} else {
				$textIds[$id] = true;
			}
		}

		return [
			'text' => self::sortModels($textIds, [
				'gpt-4o-mini',
				'gpt-4o',
				'gpt-5.4-mini',
				'gpt-5-mini',
				'gpt-5-nano',
				'gpt-5.4',
				'gpt-5',
				'gpt-4.1-mini',
				'gpt-4.1',
				'gpt-4.1-nano',
				'o3-mini',
				'o4-mini',
				'gpt-4-turbo',
				'gpt-3.5-turbo',
			]),
			'image' => self::sortModels($imageIds, [
				'gpt-image-1-mini',
				'gpt-image-1.5',
				'gpt-image-2',
				'gpt-image-1',
				'dall-e-3',
				'dall-e-2',
			]),
		];
	}

	/**
	 * @param array<string, bool> $ids
	 * @param string[] $priority
	 * @return array<int, array{id:string,label:string}>
	 */
	protected static function sortModels(array $ids, array $priority): array
	{
		$sorted = [];
		foreach ($priority as $pid) {
			if (isset($ids[$pid])) {
				$sorted[] = ['id' => $pid, 'label' => self::formatModelLabel($pid)];
				unset($ids[$pid]);
			}
		}
		ksort($ids);
		foreach (array_keys($ids) as $id) {
			$sorted[] = ['id' => $id, 'label' => self::formatModelLabel($id)];
		}
		return $sorted;
	}

	protected static function formatModelLabel(string $id): string
	{
		$labels = [
			'gpt-4o-mini' => 'gpt-4o-mini (быстрая, рекомендуемая)',
			'gpt-4o' => 'gpt-4o (высокое качество)',
			'gpt-5.4-mini' => 'gpt-5.4-mini (новое поколение GPT-5.4, быстрая)',
			'gpt-5-mini' => 'gpt-5-mini (быстрая GPT-5)',
			'gpt-5-nano' => 'gpt-5-nano (сверхбыстрая GPT-5)',
			'gpt-5.4' => 'gpt-5.4 (флагман GPT-5.4)',
			'gpt-5' => 'gpt-5 (флагман GPT-5)',
			'gpt-4.1-mini' => 'gpt-4.1-mini (быстрая)',
			'gpt-4.1' => 'gpt-4.1 (флагман 4.1)',
			'gpt-4.1-nano' => 'gpt-4.1-nano (сверхбыстрая)',
			'o3-mini' => 'o3-mini (рассуждающая модель)',
			'o4-mini' => 'o4-mini (рассуждающая модель)',
			'gpt-image-1-mini' => 'gpt-image-1-mini (быстрая генерация фото, рекомендуемая)',
			'gpt-image-1.5' => 'gpt-image-1.5 (сбалансированное качество фото)',
			'gpt-image-2' => 'gpt-image-2 (высокая детализация фото)',
			'gpt-image-1' => 'gpt-image-1 (генерация фото OpenAI)',
			'dall-e-3' => 'dall-e-3 (высокая детализация фото)',
			'dall-e-2' => 'dall-e-2 (базовая генерация фото)',
		];
		return $labels[$id] ?? $id;
	}

	/**
	 * @return array{text: array, image: array, source: string, updated_at?: string}|null
	 */
	protected static function readModelCache(): ?array
	{
		$cachedRaw = (string)Option::get(Config::MODULE_ID, self::CACHE_OPTION, '');
		if ($cachedRaw === '') {
			return null;
		}
		$cached = json_decode($cachedRaw, true);
		if (!is_array($cached) || !isset($cached['text']) || empty($cached['ts'])) {
			return null;
		}
		if (time() - (int)$cached['ts'] >= 3600) {
			return null;
		}
		return [
			'text' => $cached['text'],
			'image' => $cached['image'] ?? [],
			'source' => (string)($cached['source'] ?? 'cache'),
			'updated_at' => date('d.m.Y H:i', (int)$cached['ts']),
		];
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return string[]
	 */
	protected static function headers(array $overrides, bool $acceptJson): array
	{
		$apiKey = trim((string)($overrides['api_key'] ?? ''));
		if ($apiKey === '') {
			$apiKey = Config::getServiceApiKey();
		}
		if ($apiKey === '') {
			throw new \RuntimeException('Не указан ключ площадки в настройках модуля');
		}
		$headers = [
			'Authorization: Bearer ' . $apiKey,
		];
		if ($acceptJson) {
			$headers[] = 'Accept: application/json';
		} else {
			$headers[] = 'Accept: application/json';
		}
		$jobId = trim((string)($overrides['job_id'] ?? ''));
		if ($jobId !== '' && $jobId !== '0') {
			$headers[] = 'X-CS-Job-Id: ' . $jobId;
		}
		$elementId = trim((string)($overrides['element_id'] ?? ''));
		if ($elementId !== '' && $elementId !== '0') {
			$headers[] = 'X-CS-Element-Id: ' . $elementId;
		}
		$idempotency = trim((string)($overrides['idempotency_key'] ?? ''));
		if ($idempotency !== '') {
			$headers[] = 'Idempotency-Key: ' . $idempotency;
		}
		return $headers;
	}

	/**
	 * @param string|array|null $body
	 * @param string[] $headers
	 * @param array<string, mixed> $overrides
	 */
	protected static function execute(
		string $method,
		string $path,
		$body,
		array $headers,
		array $overrides,
		int $minTimeout = 15
	): array {
		if (!function_exists('curl_init')) {
			throw new \RuntimeException('Расширение PHP cURL не установлено');
		}
		$baseUrl = rtrim(trim((string)($overrides['base_url'] ?? Config::getServiceBaseUrl())), '/');
		if ($baseUrl === '') {
			$baseUrl = 'https://cs.sok24.ru/v1';
		}
		$timeout = (int)($overrides['timeout'] ?? Config::getOpenAiTimeout());
		$url = $baseUrl . '/' . ltrim($path, '/');
		$ch = curl_init($url);
		$curlOpts = [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_FOLLOWLOCATION => true,
			CURLOPT_CONNECTTIMEOUT => 15,
			CURLOPT_TIMEOUT => max($minTimeout, $timeout),
			CURLOPT_CUSTOMREQUEST => strtoupper($method),
			CURLOPT_HTTPHEADER => $headers,
		];
		if ($body !== null) {
			$curlOpts[CURLOPT_POSTFIELDS] = $body;
		}
		curl_setopt_array($ch, $curlOpts);
		$rawBody = curl_exec($ch);
		$errno = curl_errno($ch);
		$errStr = curl_error($ch);
		$httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
		curl_close($ch);
		if ($errno !== 0 || $rawBody === false) {
			throw new \RuntimeException('Сервис Контент-студии не ответил: ' . ($errStr ?: ('cURL #' . $errno)));
		}
		$decoded = json_decode((string)$rawBody, true);
		if ($httpCode >= 400 || !is_array($decoded)) {
			$apiMsg = is_array($decoded) ? (string)($decoded['error']['message'] ?? '') : '';
			if ($apiMsg !== '') {
				throw new \RuntimeException($apiMsg);
			}
			throw new \RuntimeException('Сервис Контент-студии вернул HTTP ' . $httpCode);
		}
		if (isset($decoded['billing']) && is_array($decoded['billing'])) {
			BillingService::forgetAccountCache();
		}
		return $decoded;
	}
}
