<?php
namespace Sok\ContentStudio\Service;

use Bitrix\Main\Config\Option;

/**
 * Prompt template library (inspired by despi.aiconnector «Коллекция промптов»).
 * Stored as JSON in module options. Built-ins are seeded on first read.
 *
 * Placeholders (rendered later by AI processor):
 *   {{field:NAME}}, {{field:PREVIEW_TEXT}}, {{property:ARTNUMBER}}
 *
 * UI «Вставить переменную» отдаёт только field/property — изображения не включаются
 * (это цели генерации, а не текстовый контекст брифа).
 */
class PromptTemplates
{
	public const OPTION_KEY = 'PROMPT_TEMPLATES_JSON';

	/**
	 * @return array<int, array{id:string,name:string,purpose:string,tags:string[],body:string,builtin:bool,updated:string}>
	 */
	public static function listAll(): array
	{
		$raw = (string)Option::get(Config::MODULE_ID, self::OPTION_KEY, '');
		$items = [];
		if ($raw !== '') {
			$decoded = json_decode($raw, true);
			if (is_array($decoded)) {
				$items = $decoded;
			}
		}
		if (!$items) {
			$items = self::builtIns();
			self::persist($items);
		}
		return array_values($items);
	}

	/**
	 * @param array{id?:string,name:string,purpose?:string,tags?:string[],body:string} $input
	 */
	public static function save(array $input): array
	{
		$name = trim((string)($input['name'] ?? ''));
		$body = trim((string)($input['body'] ?? ''));
		if ($name === '' || $body === '') {
			throw new \InvalidArgumentException('Укажите название и текст шаблона');
		}

		$items = self::listAll();
		$id = trim((string)($input['id'] ?? ''));
		$now = date('c');
		$tags = [];
		foreach ((array)($input['tags'] ?? []) as $t) {
			$t = trim((string)$t);
			if ($t !== '') {
				$tags[] = $t;
			}
		}
		$purpose = trim((string)($input['purpose'] ?? ''));

		if ($id !== '') {
			$found = false;
			foreach ($items as $i => $row) {
				if ((string)$row['id'] === $id) {
					$items[$i]['name'] = $name;
					$items[$i]['purpose'] = $purpose;
					$items[$i]['tags'] = array_values(array_unique($tags));
					$items[$i]['body'] = $body;
					$items[$i]['updated'] = $now;
					// keep builtin flag if was builtin
					$found = true;
					break;
				}
			}
			if (!$found) {
				throw new \RuntimeException('Шаблон не найден');
			}
		} else {
			$id = 'u_' . bin2hex(random_bytes(6));
			$items[] = [
				'id' => $id,
				'name' => $name,
				'purpose' => $purpose,
				'tags' => array_values(array_unique($tags)),
				'body' => $body,
				'builtin' => false,
				'updated' => $now,
			];
		}

		self::persist($items);
		foreach ($items as $row) {
			if ((string)$row['id'] === $id) {
				return $row;
			}
		}
		throw new \RuntimeException('Save failed');
	}

	public static function delete(string $id): bool
	{
		$id = trim($id);
		if ($id === '') {
			return false;
		}
		$items = self::listAll();
		$next = [];
		$removed = false;
		foreach ($items as $row) {
			if ((string)$row['id'] === $id) {
				$removed = true;
				continue;
			}
			$next[] = $row;
		}
		if ($removed) {
			self::persist($next);
		}
		return $removed;
	}

	/**
	 * Available placeholder chips for UI (from field catalog of iblock).
	 * Only text context: element fields and iblock properties. Image targets are excluded.
	 *
	 * @return array<int, array{token:string,label:string,group:string,code:string}>
	 */
	public static function placeholdersForIblock(int $iblockId): array
	{
		$catalog = FieldCatalog::getCatalog($iblockId);
		$out = [];
		foreach ($catalog['items'] as $item) {
			$group = (string)$item['group'];
			$code = (string)$item['code'];
			if ($group === 'field') {
				$token = '{{field:' . $code . '}}';
			} elseif ($group === 'property') {
				$token = '{{property:' . $code . '}}';
			} else {
				// group=image и прочее — не в UI-пикере переменных
				continue;
			}
			$out[] = [
				'token' => $token,
				'label' => (string)$item['name'],
				'group' => $group,
				'code' => $code,
			];
		}
		return $out;
	}

	protected static function persist(array $items): void
	{
		Option::set(
			Config::MODULE_ID,
			self::OPTION_KEY,
			json_encode(array_values($items), JSON_UNESCAPED_UNICODE)
		);
	}

	protected static function builtIns(): array
	{
		$now = date('c');
		return [
			[
				'id' => 'b_preview',
				'name' => 'Элемент: анонс',
				'purpose' => 'Короткое описание для PREVIEW_TEXT',
				'tags' => ['элемент', 'анонс'],
				'body' => "Напиши краткий анонс для «{{field:NAME}}» — карточка контента на сайте.\nУкажи суть и 2–3 ключевых пункта. Без воды, 2–3 предложения.",
				'builtin' => true,
				'updated' => $now,
			],
			[
				'id' => 'b_detail',
				'name' => 'Элемент: детальное описание',
				'purpose' => 'Подробное описание DETAIL_TEXT',
				'tags' => ['элемент', 'описание'],
				'body' => "Напиши подробное описание для «{{field:NAME}}» (контент сайта).\nСтруктура: суть, ключевые факты/характеристики, кому полезно, важные детали.\nСтиль нейтральный, без маркетинговой воды.",
				'builtin' => true,
				'updated' => $now,
			],
			[
				'id' => 'b_props',
				'name' => 'Элемент: заполнить свойства',
				'purpose' => 'Общий бриф для набора характеристик',
				'tags' => ['элемент', 'свойства'],
				'body' => "По названию «{{field:NAME}}» и известным данным заполни выбранные свойства элемента.\nЕсли данных недостаточно — оставь поле пустым, не выдумывай.\nАртикул/код (если выбран): опирайся на {{property:ARTNUMBER}} если уже есть.",
				'builtin' => true,
				'updated' => $now,
			],
			[
				'id' => 'b_seo_meta',
				'name' => 'SEO: meta description',
				'purpose' => '150–160 символов',
				'tags' => ['SEO'],
				'body' => "Составь meta description (150–160 символов) для «{{field:NAME}}».\nБез кавычек и лишней пунктуации в конце.",
				'builtin' => true,
				'updated' => $now,
			],
			[
				'id' => 'b_plain',
				'name' => 'Формат: чистый текст',
				'purpose' => 'Дополнение: без Markdown/HTML',
				'tags' => ['системный', 'формат'],
				'body' => 'Ответ выдай чистым текстом без Markdown и HTML-разметки.',
				'builtin' => true,
				'updated' => $now,
			],
		];
	}
}
