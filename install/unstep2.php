<?php
use Bitrix\Main\Localization\Loc;

if (!check_bitrix_sessid()) {
	return;
}

echo CAdminMessage::ShowNote(Loc::getMessage('SOK_CS_UNINSTALL_OK'));
?>
<form action="<?= htmlspecialcharsbx($APPLICATION->GetCurPage()) ?>">
	<input type="hidden" name="lang" value="<?= LANG ?>">
	<input type="submit" name="" value="<?= Loc::getMessage('SOK_CS_MOD_BACK') ?>">
</form>
