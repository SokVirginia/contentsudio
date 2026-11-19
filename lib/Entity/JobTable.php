<?php
namespace Sok\ContentStudio\Entity;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\TextField;
use Bitrix\Main\Type\DateTime;

class JobTable extends DataManager
{
	public static function getTableName()
	{
		return 'sok_cs_job';
	}

	public static function getMap()
	{
		return [
			new IntegerField('ID', [
				'primary' => true,
				'autocomplete' => true,
			]),
			new StringField('STATUS', [
				'required' => true,
				'default_value' => 'new',
				'size' => 32,
			]),
			new StringField('PROCESSOR', [
				'required' => true,
				'default_value' => 'script_stub',
				'size' => 64,
			]),
			new IntegerField('IBLOCK_ID', [
				'required' => true,
			]),
			new TextField('SCOPE_JSON', [
				'required' => true,
			]),
			new TextField('TARGETS_JSON', [
				'required' => true,
			]),
			new IntegerField('USER_ID', [
				'required' => true,
			]),
			new DatetimeField('DATE_CREATE', [
				'default_value' => static function () {
					return new DateTime();
				},
			]),
			new DatetimeField('DATE_UPDATE', [
				'default_value' => static function () {
					return new DateTime();
				},
			]),
		];
	}
}
