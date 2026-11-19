(function () {
	'use strict';

	BX.namespace('BX.SokContentStudio');

	function normalizeIds(ids) {
		return (ids || []).map(function (v) {
			var s = String(v);
			var m = s.match(/(\d+)/);
			return m ? parseInt(m[1], 10) : 0;
		}).filter(function (v) { return v > 0; });
	}

	function studioUrl(iblockId, ids) {
		var lang = (BX.message && BX.message('LANGUAGE_ID')) || 'ru';
		var url = '/bitrix/admin/sok.contentstudio_studio.php?lang=' + encodeURIComponent(lang);
		url += '&IBLOCK_ID=' + encodeURIComponent(iblockId);
		if (ids && ids.length) {
			url += '&IDS=' + encodeURIComponent(ids.join(','));
		}
		return url;
	}

	function getSelectedIds(tableId) {
		var ids = [];
		try {
			if (BX.Main && BX.Main.gridManager) {
				var grid = BX.Main.gridManager.getInstanceById(tableId);
				if (grid && grid.getRows) {
					ids = grid.getRows().getSelectedIds() || [];
				}
			}
		} catch (e) {}

		if (!ids.length) {
			var form = document.forms['form_' + tableId]
				|| document.getElementById('form_' + tableId)
				|| document.querySelector('form[name="form_' + tableId + '"]');
			if (form) {
				var checks = form.querySelectorAll(
					'input[type="checkbox"][name="ID[]"]:checked, input[type="checkbox"][name="ID"]:checked'
				);
				checks.forEach(function (el) {
					if (el.value && el.value !== 'Y' && el.value !== 'on') {
						ids.push(el.value);
					}
				});
			}
		}

		return normalizeIds(ids);
	}

	BX.SokContentStudio.openIds = function (iblockId, ids) {
		window.location.href = studioUrl(parseInt(iblockId, 10) || 0, normalizeIds(ids || []));
	};

	BX.SokContentStudio.openFromGrid = function (tableId, iblockId) {
		var ids = getSelectedIds(tableId);
		if (!ids.length) {
			alert('Выберите хотя бы один товар');
			return;
		}
		BX.SokContentStudio.openIds(iblockId, ids);
	};

	// alias used by Service\\Handlers
	BX.SokContentStudio.openFromAdminList = function (iblockId, tableId) {
		BX.SokContentStudio.openFromGrid(tableId, iblockId);
	};
})();
