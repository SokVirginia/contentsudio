<?php
namespace Sok\ContentStudio\Entity;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\TextField;
use Bitrix\Main\Type\DateTime;

class JobItemTable extends DataManager
{
	public static function getTableName()
	{
		return 'sok_cs_job_item';
	}

	public static function getMap()
	{
		return [
			new IntegerField('ID', [
				'primary' => true,
				'autocomplete' => true,
			]),
			new IntegerField('JOB_ID', [
				'required' => true,
			]),
			new IntegerField('ELEMENT_ID', [
				'required' => true,
			]),
			new StringField('STATUS', [
				'required' => true,
				'default_value' => 'pending',
				'size' => 32,
			]),
			new TextField('BEFORE_JSON', [
				'required' => false,
			]),
			new TextField('AFTER_JSON', [
				'required' => false,
			]),
			new TextField('ERROR_MESSAGE', [
				'required' => false,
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
