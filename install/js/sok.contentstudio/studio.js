(function () {
	'use strict';

	function showBootError(msg) {
		var root = document.getElementById('sok-cs-app');
		if (!root) return;
		root.innerHTML = '<div class="sok-cs-error" style="margin:16px">' +
			String(msg || 'Ошибка загрузки Контент-студии') +
			'</div>';
	}

	function start() {
		if (typeof Vue === 'undefined' || !Vue.createApp) {
			showBootError('Не загрузился Vue. Проверьте /bitrix/js/sok.contentstudio/vue.global.prod.js');
			return;
		}
		if (!document.getElementById('sok-cs-app')) {
			showBootError('Не найден контейнер #sok-cs-app');
			return;
		}

		try {
			bootApp();
		} catch (e) {
			showBootError((e && e.message) ? e.message : e);
			console.error(e);
		}
	}

	function bootApp() {
	const { createApp, ref, computed, onMounted, onUnmounted, watch, nextTick } = Vue;

	function elRoot() {
		return document.getElementById('sok-cs-app');
	}

	try {
		var build = elRoot() && elRoot().getAttribute('data-build');
		if (build && window.console && console.info) {
			console.info('[sok.contentstudio] build', build);
		}
	} catch (e) { /* ignore */ }

	let walletUpdater = null;

	async function api(ajaxUrl, sessid, action, payload = {}, method = 'GET', signal) {
		const url = new URL(ajaxUrl, window.location.origin);
		url.searchParams.set('action', action);
		url.searchParams.set('sessid', sessid);

		const opts = {
			method,
			credentials: 'same-origin',
			headers: {},
		};
		if (signal) {
			opts.signal = signal;
		}

		if (method === 'GET') {
			Object.keys(payload || {}).forEach((k) => {
				const v = payload[k];
				if (v === undefined || v === null || v === '') return;
				if (typeof v === 'boolean') {
					url.searchParams.set(k, v ? '1' : '0');
				} else {
					url.searchParams.set(k, String(v));
				}
			});
		} else {
			opts.headers['Content-Type'] = 'application/json';
			opts.body = JSON.stringify(Object.assign({ sessid }, payload));
		}

		const res = await fetch(url.toString(), opts);
		const rawText = await res.text();
		let data = null;
		try {
			data = JSON.parse(rawText);
		} catch (parseErr) {
			throw new Error('Ошибка ответа сервера (HTTP ' + res.status + ')');
		}
		if (data && data.wallet && typeof walletUpdater === 'function') {
			walletUpdater(data.wallet);
		}
		if (!data || !data.ok) {
			throw new Error((data && data.error) || 'Request failed');
		}
		return data;
	}

			function statusBadge(status, scope) {
		const jobMap = {
			draft: 'job-draft',
			queued: 'job-queued',
			running: 'job-run',
			stopped: 'job-stopped',
			ready: 'job-ready',
			done: 'job-done',
		};
		const itemMap = {
			pending: 'item-pending',
			ready: 'item-ready',
			applied: 'item-applied',
			excluded: 'item-excluded',
			skipped: 'item-skipped',
			rejected: 'item-skipped',
			error: 'item-error',
		};
		if (scope === 'job') return jobMap[status] || 'muted';
		if (scope === 'item') return itemMap[status] || 'muted';
		return itemMap[status] || jobMap[status] || 'muted';
	}

	function imgSrc(img) {
		if (!img) return '';
		if (typeof img === 'string') return img;
		if (img.src) return img.src;
		if (img.tmp) return img.tmp;
		return '';
	}

	const FIELD_LABELS = {
		ID: 'ID элемента (ID)',
		NAME: 'Название (NAME)',
		ACTIVE: 'Активность (ACTIVE)',
		CODE: 'Символьный код (CODE)',
		XML_ID: 'Внешний код (XML_ID)',
		SORT: 'Сортировка (SORT)',
		TAGS: 'Теги (TAGS)',
		ACTIVE_FROM: 'Начало активности (ACTIVE_FROM)',
		ACTIVE_TO: 'Окончание активности (ACTIVE_TO)',
		DATE_CREATE: 'Дата создания (DATE_CREATE)',
		TIMESTAMP_X: 'Дата изменения (TIMESTAMP_X)',
		SHOW_COUNTER: 'Показы (SHOW_COUNTER)',
		PREVIEW_TEXT: 'Анонс (PREVIEW_TEXT)',
		DETAIL_TEXT: 'Детальное описание (DETAIL_TEXT)',
		PREVIEW_PICTURE: 'Картинка анонса (PREVIEW_PICTURE)',
		DETAIL_PICTURE: 'Детальная картинка (DETAIL_PICTURE)',
	};

	function defaultGenOptions() {
		return {
			tone: 'neutral',
			lang: 'ru',
			only_empty: true,
			web_search: false,
			max_preview_chars: '',
			model_preset: 'low',
			model_text: 'gpt-4o-mini',
			model_image: 'gpt-image-1-mini',
			expert_models: false,
			prompts: { text: '', properties: '', images: '', by_code: {} },
			text: { format: 'html', by_code: {} },
			properties: { create_new: false, by_code: {} },
			images: {
				width: 1024,
				height: 1024,
				check_realism: false,
				background: 'default',
				quality: 'medium',
				modes: {},
				by_code: {},
			},
		};
	}

	const DEFAULT_PRESETS = [
		{ id: 'low', label: 'Эконом', model_text: 'gpt-4o-mini', model_image: 'gpt-image-1-mini', hint: 'Быстро и дёшево' },
		{ id: 'middle', label: 'Оптимальный', model_text: 'gpt-4.1-mini', model_image: 'gpt-image-1.5', hint: 'Баланс качества и цены' },
		{ id: 'high', label: 'Максимальный', model_text: 'gpt-4o', model_image: 'gpt-image-2', hint: 'Максимальное качество' },
	];

	function fieldLabel(code, catalog) {
		if (catalog && catalog.length) {
			const hit = catalog.find((i) => i.code === code);
			if (hit && hit.name) return hit.name;
		}
		return FIELD_LABELS[code] || code;
	}

	function buildSectionTree(flat) {
		const nodes = {};
		const roots = [];
		(flat || []).forEach((s) => {
			nodes[s.id] = {
				id: s.id,
				name: s.name,
				parent_id: s.parent_id || 0,
				depth: s.depth || 1,
				code: s.code || '',
				children: [],
			};
		});
		Object.keys(nodes).forEach((key) => {
			const node = nodes[key];
			const parentId = node.parent_id;
			if (parentId && nodes[parentId]) {
				nodes[parentId].children.push(node);
			} else {
				roots.push(node);
			}
		});
		return roots;
	}

	function collectExpandDefaults(nodes, map, depthLimit) {
		(nodes || []).forEach((n) => {
			if (n.children && n.children.length && n.depth < depthLimit) {
				map[n.id] = true;
				collectExpandDefaults(n.children, map, depthLimit);
			}
		});
		return map;
	}

	function collectPathIds(flat, targetId) {
		const byId = {};
		(flat || []).forEach((s) => {
			byId[s.id] = s;
		});
		const path = [];
		let cur = byId[targetId];
		while (cur) {
			path.push(cur.id);
			cur = cur.parent_id ? byId[cur.parent_id] : null;
		}
		return path;
	}

	function checklistFromList(list, checked) {
		const map = {};
		(list || []).forEach((code) => {
			map[code] = !!checked[code];
		});
		return map;
	}

	function selectedCodes(map) {
		return Object.keys(map || {}).filter((k) => map[k]);
	}

	const SectionTreeNode = {
		name: 'SectionTreeNode',
		props: {
			node: { type: Object, required: true },
			sectionId: { type: Number, required: true },
			expanded: { type: Object, required: true },
		},
		emits: ['select', 'toggle'],
		components: {},
		setup(props, { emit }) {
			const hasChildren = computed(
				() => !!(props.node.children && props.node.children.length)
			);
			const isOpen = computed(() => !!props.expanded[props.node.id]);
			const isActive = computed(() => props.sectionId === props.node.id);

			function onSelect() {
				emit('select', props.node.id);
			}
			function onToggle(e) {
				e.stopPropagation();
				emit('toggle', props.node.id);
			}
			function onChildSelect(id) {
				emit('select', id);
			}
			function onChildToggle(id) {
				emit('toggle', id);
			}

			return {
				hasChildren,
				isOpen,
				isActive,
				onSelect,
				onToggle,
				onChildSelect,
				onChildToggle,
			};
		},
		template: `
			<li class="sok-cs-tree-node">
				<div class="sok-cs-tree-row" :class="{ active: isActive }">
					<button
						v-if="hasChildren"
						type="button"
						class="sok-cs-tree-twist"
						:aria-expanded="isOpen ? 'true' : 'false'"
						:title="isOpen ? 'Свернуть' : 'Развернуть'"
						@click="onToggle"
					>{{ isOpen ? '▾' : '▸' }}</button>
					<span v-else class="sok-cs-tree-twist spacer"></span>
					<button type="button" class="sok-cs-tree-label" :class="{ active: isActive }" @click="onSelect">
						{{ node.name }}
					</button>
				</div>
				<ul v-if="hasChildren && isOpen" class="sok-cs-tree-children">
					<section-tree-node
						v-for="child in node.children"
						:key="child.id"
						:node="child"
						:section-id="sectionId"
						:expanded="expanded"
						@select="onChildSelect"
						@toggle="onChildToggle"
					/>
				</ul>
			</li>
		`,
	};
	SectionTreeNode.components = { SectionTreeNode: SectionTreeNode };

	const CS_ICON_PATHS = {
		plus: '<path d="M12 5v14M5 12h14"/>',
		refresh: '<path d="M21 12a9 9 0 1 1-2.6-6.4"/><path d="M21 3v6h-6"/>',
		filter: '<path d="M4 5h16l-6 7v5l-4 2v-7L4 5z"/>',
		save: '<path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/><path d="M17 21v-8H7v8M7 3v5h8"/>',
		play: '<path d="M8 5v14l11-7z"/>',
		test: '<path d="M9 3h6M10 3v6l-5 9a2 2 0 0 0 1.7 3h10.6a2 2 0 0 0 1.7-3l-5-9V3"/><path d="M8.5 14h7"/>',
		check: '<path d="M20 6L9 17l-5-5"/>',
		list: '<path d="M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01"/>',
		fields: '<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/>',
		template: '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6M8 13h8M8 17h6"/>',
		wallet: '<path d="M20 7H5a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h15a1 1 0 0 0 1-1V8a1 1 0 0 0-1-1z"/><path d="M16 3H7a2 2 0 0 0-2 2v2"/><circle cx="16.5" cy="13.5" r="1.5"/>',
		external: '<path d="M14 3h7v7M10 14L21 3M21 14v5a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5"/>',
		stop: '<rect x="6" y="6" width="12" height="12" rx="1"/>',
		arrowRight: '<path d="M5 12h14M13 5l7 7-7 7"/>',
		arrowLeft: '<path d="M19 12H5M11 5l-7 7 7 7"/>',
		search: '<circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/>',
		history: '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
		help: '<circle cx="12" cy="12" r="9"/><path d="M9.1 9a3 3 0 0 1 5.8 1c0 2-3 2.5-3 4.5"/><circle cx="12" cy="17" r=".6" fill="currentColor" stroke="none"/>',
		trash: '<path d="M3 6h18M8 6V4h8v2M19 6l-1 14H6L5 6M10 11v6M14 11v6"/>',
		more: '<circle cx="5" cy="12" r="1.6" fill="currentColor" stroke="none"/><circle cx="12" cy="12" r="1.6" fill="currentColor" stroke="none"/><circle cx="19" cy="12" r="1.6" fill="currentColor" stroke="none"/>',
	};

	const CsIcon = {
		name: 'CsIcon',
		props: {
			name: { type: String, required: true },
			size: { type: [Number, String], default: 14 },
		},
		setup(props) {
			const markup = computed(() => CS_ICON_PATHS[props.name] || '');
			return { markup };
		},
		template: `
			<svg
				class="sok-cs-ico"
				:width="size"
				:height="size"
				viewBox="0 0 24 24"
				fill="none"
				stroke="currentColor"
				stroke-width="2"
				stroke-linecap="round"
				stroke-linejoin="round"
				aria-hidden="true"
				v-html="markup"
			></svg>
		`,
	};

	/** Compact «?» control with a click popover (help text, not permanent muted copy). */
	const CsHelpTip = {
		name: 'CsHelpTip',
		components: { CsIcon },
		props: {
			label: { type: String, default: 'Справка' },
			wide: { type: Boolean, default: false },
		},
		setup(props) {
			const open = ref(false);
			const rootEl = ref(null);
			const popStyle = ref({});

			function placePop() {
				const root = rootEl.value;
				const btn = root && root.querySelector ? root.querySelector('.sok-cs-help-btn') : null;
				if (!btn) return;
				const r = btn.getBoundingClientRect();
				const maxW = props.wide
					? Math.min(380, Math.floor(window.innerWidth * 0.84))
					: Math.min(320, Math.floor(window.innerWidth * 0.78));
				let left = r.left;
				if (left + maxW > window.innerWidth - 12) {
					left = Math.max(12, window.innerWidth - maxW - 12);
				}
				const approxH = 160;
				let top = r.bottom + 6;
				if (top + approxH > window.innerHeight - 8 && r.top > approxH + 8) {
					top = Math.max(8, r.top - approxH - 6);
				}
				popStyle.value = {
					position: 'fixed',
					top: Math.round(top) + 'px',
					left: Math.round(left) + 'px',
					right: 'auto',
					width: maxW + 'px',
					zIndex: '2400',
				};
			}

			function toggle(e) {
				if (e) e.stopPropagation();
				open.value = !open.value;
				if (open.value) {
					nextTick(placePop);
				}
			}
			function close() {
				open.value = false;
			}
			function onDocPointer(e) {
				if (!open.value) return;
				const el = rootEl.value;
				if (el && e.target && el.contains(e.target)) return;
				close();
			}
			function onKey(e) {
				if (e.key === 'Escape') close();
			}
			function onRepositionClose() {
				if (open.value) close();
			}

			onMounted(() => {
				document.addEventListener('pointerdown', onDocPointer, true);
				document.addEventListener('keydown', onKey, true);
				window.addEventListener('scroll', onRepositionClose, true);
				window.addEventListener('resize', onRepositionClose);
			});
			onUnmounted(() => {
				document.removeEventListener('pointerdown', onDocPointer, true);
				document.removeEventListener('keydown', onKey, true);
				window.removeEventListener('scroll', onRepositionClose, true);
				window.removeEventListener('resize', onRepositionClose);
			});

			return { open, rootEl, popStyle, toggle, close };
		},
		template: `
			<span ref="rootEl" class="sok-cs-help-tip" :class="{ open: open }">
				<button
					type="button"
					class="sok-cs-help-btn"
					:aria-label="label"
					:aria-expanded="open ? 'true' : 'false'"
					:title="label"
					@click="toggle"
				>
					<cs-icon name="help" :size="13"></cs-icon>
				</button>
				<span
					v-if="open"
					class="sok-cs-help-pop"
					:class="{ wide: wide }"
					:style="popStyle"
					role="dialog"
					:aria-label="label"
					@click.stop
				>
					<button type="button" class="sok-cs-help-pop-x" aria-label="Закрыть" @click="close">×</button>
					<slot></slot>
				</span>
			</span>
		`,
	};

	const HtmlFieldEditor = {
		name: 'HtmlFieldEditor',
		props: {
			modelValue: { type: String, default: '' },
			readonly: { type: Boolean, default: false },
			rows: { type: [Number, String], default: 3 },
			/** Initial / preferred tab: source (Код) | visual (HTML-редактор) */
			preferredMode: { type: String, default: 'source' },
		},
		emits: ['update:modelValue'],
		setup(props, { emit }) {
			const mode = ref(props.preferredMode === 'visual' ? 'visual' : 'source');
			const expanded = ref(false);
			const visualEl = ref(null);
			const visualElFull = ref(null);
			const syncing = ref(false);

			function emitValue(val) {
				emit('update:modelValue', val == null ? '' : String(val));
			}

			function syncVisualFromModel(el) {
				if (!el) return;
				const next = props.modelValue || '';
				if (el.innerHTML !== next) {
					syncing.value = true;
					el.innerHTML = next;
					syncing.value = false;
				}
			}

			function activeVisualEl() {
				if (expanded.value && visualElFull.value) return visualElFull.value;
				return visualEl.value;
			}

			function setMode(next) {
				if (next === mode.value) return;
				if (next === 'visual') {
					mode.value = 'visual';
					nextTick(() => {
						syncVisualFromModel(visualEl.value);
						syncVisualFromModel(visualElFull.value);
					});
					return;
				}
				const el = activeVisualEl();
				if (mode.value === 'visual' && el) {
					emitValue(el.innerHTML);
				}
				mode.value = 'source';
			}

			function openExpanded() {
				if (mode.value === 'source') {
					setMode('visual');
				}
				expanded.value = true;
				nextTick(() => {
					syncVisualFromModel(visualElFull.value);
					if (visualElFull.value && !props.readonly) {
						visualElFull.value.focus();
					}
				});
			}

			function closeExpanded() {
				if (mode.value === 'visual' && visualElFull.value) {
					emitValue(visualElFull.value.innerHTML);
				}
				expanded.value = false;
				nextTick(() => syncVisualFromModel(visualEl.value));
			}

			function onSourceInput(e) {
				emitValue(e.target.value);
			}

			function onVisualInput(fromFull) {
				if (syncing.value) return;
				const el = fromFull ? visualElFull.value : visualEl.value;
				if (!el) return;
				emitValue(el.innerHTML);
			}

			function runCmd(cmd, value) {
				if (props.readonly) return;
				document.execCommand(cmd, false, value || null);
				onVisualInput(expanded.value);
			}

			function onCreateLink() {
				if (props.readonly) return;
				const url = window.prompt('Адрес ссылки', 'https://');
				if (!url) return;
				runCmd('createLink', url);
			}

			function onOverlayKey(e) {
				if (e.key === 'Escape') {
					e.preventDefault();
					closeExpanded();
				}
			}

			watch(
				() => props.modelValue,
				(val) => {
					if (mode.value !== 'visual' || syncing.value) return;
					const next = val || '';
					[visualEl.value, visualElFull.value].forEach((el) => {
						if (el && el.innerHTML !== next) {
							syncing.value = true;
							el.innerHTML = next;
							syncing.value = false;
						}
					});
				}
			);

			watch(
				() => props.preferredMode,
				(next) => {
					const want = next === 'visual' ? 'visual' : 'source';
					if (want !== mode.value) {
						setMode(want);
					}
				}
			);

			onMounted(() => {
				if (mode.value === 'visual') {
					nextTick(() => {
						syncVisualFromModel(visualEl.value);
						syncVisualFromModel(visualElFull.value);
					});
				}
			});

			watch(expanded, (isOpen) => {
				if (isOpen) {
					document.addEventListener('keydown', onOverlayKey);
					document.body.classList.add('sok-cs-html-ed-modal-open');
				} else {
					document.removeEventListener('keydown', onOverlayKey);
					document.body.classList.remove('sok-cs-html-ed-modal-open');
				}
			});

			onUnmounted(() => {
				document.removeEventListener('keydown', onOverlayKey);
				document.body.classList.remove('sok-cs-html-ed-modal-open');
			});

			return {
				mode,
				expanded,
				visualEl,
				visualElFull,
				setMode,
				openExpanded,
				closeExpanded,
				onSourceInput,
				onVisualInput,
				runCmd,
				onCreateLink,
			};
		},
		template: `
			<div class="sok-cs-html-ed" :class="{ 'is-readonly': readonly }">
				<div class="sok-cs-html-ed-bar">
					<div class="sok-cs-html-ed-modes">
						<button type="button" class="sok-cs-html-ed-tab" :class="{ 'is-on': mode==='source' }" @click="setMode('source')">Код</button>
						<button type="button" class="sok-cs-html-ed-tab" :class="{ 'is-on': mode==='visual' }" @click="setMode('visual')">HTML-редактор</button>
					</div>
					<button type="button" class="sok-cs-disclosure" @click="openExpanded">
						<span class="sok-cs-disclosure-mark" aria-hidden="true">▸</span>
						Развернуть
					</button>
				</div>
				<textarea
					v-if="mode==='source'"
					class="sok-cs-textarea sok-cs-html-ed-source"
					:rows="rows"
					:value="modelValue || ''"
					:readonly="readonly"
					@input="onSourceInput"
				></textarea>
				<div v-else class="sok-cs-html-ed-visual-wrap">
					<div v-if="!readonly" class="sok-cs-html-ed-fmt">
						<button type="button" title="Жирный" @mousedown.prevent="runCmd('bold')"><b>B</b></button>
						<button type="button" title="Курсив" @mousedown.prevent="runCmd('italic')"><i>I</i></button>
						<button type="button" title="Подчёркнутый" @mousedown.prevent="runCmd('underline')"><u>U</u></button>
						<button type="button" title="Список" @mousedown.prevent="runCmd('insertUnorderedList')">• List</button>
						<button type="button" title="Нумерованный список" @mousedown.prevent="runCmd('insertOrderedList')">1. List</button>
						<button type="button" title="Ссылка" @mousedown.prevent="onCreateLink">Link</button>
						<button type="button" title="Убрать форматирование" @mousedown.prevent="runCmd('removeFormat')">Clear</button>
					</div>
					<div
						ref="visualEl"
						class="sok-cs-html-ed-visual"
						:contenteditable="readonly ? 'false' : 'true'"
						@input="onVisualInput(false)"
					></div>
				</div>
				<Teleport to="body">
					<div
						v-if="expanded"
						class="sok-cs-html-ed-overlay"
						role="dialog"
						aria-modal="true"
						aria-label="Редактор HTML"
						@mousedown.self="closeExpanded"
					>
						<div class="sok-cs-html-ed-modal">
							<div class="sok-cs-html-ed-modal-head">
								<div class="sok-cs-html-ed-modes">
									<button type="button" class="sok-cs-html-ed-tab" :class="{ 'is-on': mode==='source' }" @click="setMode('source')">Код</button>
									<button type="button" class="sok-cs-html-ed-tab" :class="{ 'is-on': mode==='visual' }" @click="setMode('visual')">HTML-редактор</button>
								</div>
								<button type="button" class="sok-cs-btn secondary" @click="closeExpanded">Свернуть</button>
							</div>
							<textarea
								v-if="mode==='source'"
								class="sok-cs-textarea sok-cs-html-ed-source sok-cs-html-ed-source-full"
								:value="modelValue || ''"
								:readonly="readonly"
								@input="onSourceInput"
							></textarea>
							<div v-else class="sok-cs-html-ed-visual-wrap sok-cs-html-ed-visual-wrap-full">
								<div v-if="!readonly" class="sok-cs-html-ed-fmt">
									<button type="button" title="Жирный" @mousedown.prevent="runCmd('bold')"><b>B</b></button>
									<button type="button" title="Курсив" @mousedown.prevent="runCmd('italic')"><i>I</i></button>
									<button type="button" title="Подчёркнутый" @mousedown.prevent="runCmd('underline')"><u>U</u></button>
									<button type="button" title="Список" @mousedown.prevent="runCmd('insertUnorderedList')">• List</button>
									<button type="button" title="Нумерованный список" @mousedown.prevent="runCmd('insertOrderedList')">1. List</button>
									<button type="button" title="Ссылка" @mousedown.prevent="onCreateLink">Link</button>
									<button type="button" title="Убрать форматирование" @mousedown.prevent="runCmd('removeFormat')">Clear</button>
								</div>
								<div
									ref="visualElFull"
									class="sok-cs-html-ed-visual sok-cs-html-ed-visual-full"
									:contenteditable="readonly ? 'false' : 'true'"
									@input="onVisualInput(true)"
								></div>
							</div>
						</div>
					</div>
				</Teleport>
			</div>
		`,
	};

	function ensureTitleWalletSlot() {
		var admTitle = document.getElementById('adm-title');
		if (!admTitle) return false;
		admTitle.classList.add('sok-cs-adm-title-bar');
		var slot = document.getElementById('sok-cs-title-wallet-slot');
		if (!slot) {
			slot = document.createElement('div');
			slot.id = 'sok-cs-title-wallet-slot';
			slot.className = 'sok-cs-title-wallet-slot';
			admTitle.appendChild(slot);
		}
		return true;
	}

	const hasTitleWalletSlot = ensureTitleWalletSlot();

	createApp({
		components: {
			SectionTreeNode,
			CsIcon,
			CsHelpTip,
			HtmlFieldEditor,
		},
		setup() {
			const root = elRoot();
			const ajaxUrl = root.dataset.ajax;
			const sessid = ref(root.dataset.sessid);
			const bootIblockId = parseInt(root.dataset.iblockId || '0', 10) || 0;
			const bootSectionId = parseInt(root.dataset.sectionId || '0', 10) || 0;
			const bootIds = String(root.dataset.ids || '')
				.split(',')
				.map((x) => parseInt(x, 10))
				.filter((x) => x > 0);

			const view = ref('jobs'); // jobs | picker | setup | test_wait | job_wait | review
			const editingJobId = ref(0);
			const addingToJobId = ref(0);
			const suppressIblockWatch = ref(false);
			const scopePreview = ref({
				selected: 0,
				included_count: 0,
				excluded_count: 0,
				work_text_count: 0,
				work_image_count: 0,
				excluded: [],
			});
			const scopeWorkSummary = computed(() => {
				const parts = [];
				const textN = Number(scopePreview.value.work_text_count) || 0;
				const imgN = Number(scopePreview.value.work_image_count) || 0;
				if (hasTextTargets.value || hasPropTargets.value) {
					parts.push('текст ' + textN);
				}
				if (hasImageTargets.value) {
					parts.push('фото ' + imgN);
				}
				return parts.join(' · ');
			});
			const scopePreviewOpen = ref(false);
			const jobParamsOpen = ref(false);
			const entityType = ref('elements'); // elements | sections
			const isSectionsMode = computed(() => entityType.value === 'sections');
			const entityNoun = computed(() => (isSectionsMode.value ? 'разделы' : 'элементы'));
			const entityNounOne = computed(() => (isSectionsMode.value ? 'раздел' : 'элемент'));
			const step1TabLabel = computed(() => (isSectionsMode.value ? '1. Разделы' : '1. Элементы'));

			const stepTitle = computed(() => {
				if (view.value === 'jobs') return 'Задания';
				if (view.value === 'picker') {
					if (addingToJobId.value) {
						return isSectionsMode.value ? 'Добавление разделов' : 'Добавление элементов';
					}
					return isSectionsMode.value ? 'Разделы' : 'Элементы';
				}
				if (view.value === 'setup') return 'Параметры задания';
				if (view.value === 'test_wait') return 'Ожидание ИИ';
				if (view.value === 'job_wait') {
					if (job.value && job.value.status === 'queued') return 'В очереди';
					return 'Генерация задания';
				}
				if (view.value === 'review' && isTestPreview.value) {
					return isSectionsMode.value ? 'Проверка на 1 разделе' : 'Проверка на 1 элементе';
				}
				if (view.value === 'review' && isTrialMode.value) {
					return isSectionsMode.value ? 'Проверка на 1 разделе' : 'Проверка на 1 элементе';
				}
				if (view.value === 'review' && job.value && job.value.title) return job.value.title;
				if (view.value === 'review' && job.value) return 'Задание #' + job.value.id;
				return 'Контент-студия';
			});

			const showJobSteps = computed(() => {
				if (isTestPreview.value) return false;
				if (view.value === 'test_wait') return false;
				return (
					view.value === 'picker' ||
					view.value === 'setup' ||
					view.value === 'review' ||
					view.value === 'job_wait'
				);
			});

			const activeJobStatus = computed(() => {
				if (job.value && job.value.status) return job.value.status;
				if (editingJobId.value > 0) return 'draft';
				return '';
			});

			/** Generation already started at least once — element set is locked. */
			const jobStarted = computed(() => {
				const st = activeJobStatus.value;
				return !!st && st !== 'draft';
			});

			const activeJobStep = computed(() => {
				if (view.value === 'picker') return 1;
				if (view.value === 'setup') return 2;
				if (view.value === 'review' || view.value === 'job_wait') return 3;
				return 0;
			});

			const canGoJobStep1 = computed(() => !jobStarted.value);
			const canGoJobStep2 = computed(() => true);
			const canGoJobStep3 = computed(() => jobStarted.value);

			const workspaceTitle = computed(() => {
				if (!showJobSteps.value) return stepTitle.value;
				if (job.value && job.value.title) return job.value.title;
				if (genTitle.value) return genTitle.value;
				if (job.value && job.value.id) return 'Задание #' + job.value.id;
				if (editingJobId.value) return 'Задание #' + editingJobId.value;
				return 'Новое задание';
			});

			const currentJobId = computed(() => {
				if (job.value && job.value.id) return job.value.id;
				if (editingJobId.value) return editingJobId.value;
				if (addingToJobId.value) return addingToJobId.value;
				return 0;
			});
			const loading = ref(false);
			/** Прелоадер «Выбрать все по фильтру». */
			const selectingAllLoading = ref(false);
			/** Прелоадер прогноза стоимости на шаге 2. */
			const scopePreviewLoading = ref(false);
			/** Пока true — первичная загрузка; кнопка «Новое задание» ждёт один стабильный флаг, без мигания loading. */
			const booting = ref(true);
			const error = ref('');
			const info = ref('');
			const sources = ref([]);
			const iblockId = ref(bootIblockId || 0);
			const sections = ref([]);
			const sectionExpanded = ref({});
			const sectionId = ref(bootSectionId || 0);
			const products = ref([]);
			const total = ref(0);
			const page = ref(1);
			const pageSize = ref(20);
			const q = ref('');
			const includeSubsections = ref(true);
			/** Выбранные ID элементов/разделов (только отмеченные, без false-ключей). */
			const selected = ref([]);
			const selectAllPage = ref(false);
			const selectedSet = computed(() => new Set(selected.value));

			const sourceOptions = computed(() => {
				const out = [];
				(sources.value || []).forEach((s) => {
					out.push({
						key: String(s.id) + ':elements',
						iblockId: s.id,
						entityType: 'elements',
						label: s.name + ' — Элементы (#' + s.id + ')',
					});
					out.push({
						key: String(s.id) + ':sections',
						iblockId: s.id,
						entityType: 'sections',
						label: s.name + ' — Разделы (#' + s.id + ')',
					});
				});
				return out;
			});

			const sourceKey = computed({
				get() {
					if (!iblockId.value) return '';
					return String(iblockId.value) + ':' + entityType.value;
				},
				set(key) {
					const parts = String(key || '').split(':');
					const nextIb = parseInt(parts[0], 10) || 0;
					const nextType = parts[1] === 'sections' ? 'sections' : 'elements';
					if (nextIb === iblockId.value && nextType === entityType.value) return;
					iblockId.value = nextIb;
					entityType.value = nextType;
				},
			});

			// Step 1 — Bitrix-like filter + columns
			const LIST_LS_KEY = 'sok_cs_list_cols_v1';
			const DEFAULT_LIST_COLUMNS = [
				{ id: 'photo', label: 'Фото', builtin: true, width: '72px' },
				{ id: 'name', label: 'Название', builtin: true, width: '140px' },
				{ id: 'artnumber', label: 'Артикул', builtin: true, code: 'ARTNUMBER', width: '120px' },
				{
					id: 'filled',
					label: 'Заполненность',
					builtin: true,
					width: '180px',
					hint: 'Есть ли анонс (PREVIEW_TEXT) и картинка анонса (PREVIEW_PICTURE)',
				},
			];
			const DEFAULT_SECTION_LIST_COLUMNS = [
				{ id: 'photo', label: 'Фото', builtin: true, width: '72px' },
				{ id: 'name', label: 'Название', builtin: true, width: '140px' },
				{
					id: 'filled',
					label: 'Заполненность',
					builtin: true,
					width: '200px',
					hint: 'Есть ли описание (DESCRIPTION) и картинка раздела (PICTURE)',
				},
			];
			const listColumns = ref(DEFAULT_LIST_COLUMNS.map((c) => Object.assign({}, c)));
			const listColumnsOpen = ref(false);
			const listColumnsDraft = ref([]);
			const listColDragId = ref('');
			const tableDragColId = ref('');
			const tableDragOverColId = ref('');
			const resizingColId = ref('');
			const filterOpen = ref(false);
			const filterRows = ref([]);
			const filterDraft = ref([]);
			const imageLightbox = ref({ open: false, src: '', title: '', width: 0, height: 0 });

			function defaultListColumnsForMode() {
				const base = isSectionsMode.value ? DEFAULT_SECTION_LIST_COLUMNS : DEFAULT_LIST_COLUMNS;
				return base.map((c) => Object.assign({}, c));
			}

			function listColStyle(col, isHeader) {
				if (!col) return null;
				const width = col.width || (col.id === 'name' ? '140px' : '');
				if (!width && col.id !== 'name') return null;
				const style = {};
				if (width) style.width = width;
				if (col.id === 'name') {
					style.minWidth = '96px';
					style.maxWidth = width || '200px';
				} else if (width && isHeader) {
					style.minWidth = width;
				} else if (width) {
					style.width = width;
				}
				return style;
			}

			function listStorageKey(ib, type) {
				const t = type || entityType.value || 'elements';
				return LIST_LS_KEY + '_' + (ib || 0) + '_' + t;
			}

			function loadListColumnsFromStorage(ib) {
				const defaults = defaultListColumnsForMode();
				try {
					const raw = localStorage.getItem(listStorageKey(ib));
					if (!raw) {
						listColumns.value = defaults;
						return;
					}
					const parsed = JSON.parse(raw);
					if (!Array.isArray(parsed) || !parsed.length) {
						listColumns.value = defaults;
						return;
					}
					const next = [];
					parsed.forEach((row) => {
						if (!row || !row.id) return;
						const builtin = defaults.find((c) => c.id === row.id);
						if (builtin) {
							const copy = Object.assign({}, builtin);
							if (row.width) copy.width = String(row.width);
							next.push(copy);
							return;
						}
						next.push({
							id: String(row.id),
							label: String(row.label || row.id),
							builtin: false,
							code: String(row.code || row.id),
							group: String(row.group || 'property'),
							data_type: String(row.data_type || 'string'),
							width: row.width ? String(row.width) : '',
						});
					});
					if (!next.some((c) => c.id === 'name')) {
						next.unshift(Object.assign({}, defaults.find((c) => c.id === 'name')));
					}
					if (!next.some((c) => c.id === 'photo')) {
						next.unshift(Object.assign({}, defaults.find((c) => c.id === 'photo')));
					}
					listColumns.value = next;
				} catch (e) {
					listColumns.value = defaults;
				}
			}

			function saveListColumnsToStorage(ib) {
				try {
					localStorage.setItem(
						listStorageKey(ib),
						JSON.stringify(
							listColumns.value.map((c) => ({
								id: c.id,
								label: c.label,
								code: c.code || c.id,
								group: c.group || '',
								data_type: c.data_type || '',
								builtin: !!c.builtin,
								width: c.width || '',
							}))
						)
					);
				} catch (e) {
					/* ignore quota */
				}
			}

			function onTableColDragStart(id, ev) {
				if (resizingColId.value) {
					ev.preventDefault();
					return;
				}
				const t = ev && ev.target;
				if (t && t.closest && t.closest('.sok-cs-col-resize')) {
					ev.preventDefault();
					return;
				}
				tableDragColId.value = id;
				if (ev && ev.dataTransfer) {
					ev.dataTransfer.effectAllowed = 'move';
					ev.dataTransfer.setData('text/plain', id);
				}
			}

			function onTableColDragOver(id) {
				if (!tableDragColId.value || tableDragColId.value === id) return;
				tableDragOverColId.value = id;
			}

			function onTableColDragEnd() {
				tableDragColId.value = '';
				tableDragOverColId.value = '';
			}

			function onTableColDrop(targetId) {
				const fromId = tableDragColId.value;
				tableDragColId.value = '';
				tableDragOverColId.value = '';
				if (!fromId || fromId === targetId) return;
				const arr = listColumns.value.slice();
				const fromIdx = arr.findIndex((c) => c.id === fromId);
				const toIdx = arr.findIndex((c) => c.id === targetId);
				if (fromIdx < 0 || toIdx < 0) return;
				const [moved] = arr.splice(fromIdx, 1);
				arr.splice(toIdx, 0, moved);
				listColumns.value = arr;
				saveListColumnsToStorage(iblockId.value);
			}

			function startColResize(col, ev) {
				if (!col || !ev) return;
				ev.preventDefault();
				ev.stopPropagation();
				const th = ev.target && ev.target.closest ? ev.target.closest('th') : null;
				const startX = ev.clientX;
				const startWidth = th ? th.getBoundingClientRect().width : (parseInt(col.width, 10) || 140);
				resizingColId.value = col.id;
				document.body.style.cursor = 'col-resize';
				document.body.style.userSelect = 'none';

				function onMove(moveEv) {
					const delta = moveEv.clientX - startX;
					const nextW = Math.max(56, Math.round(startWidth + delta));
					const idx = listColumns.value.findIndex((c) => c.id === col.id);
					if (idx >= 0) {
						listColumns.value[idx] = Object.assign({}, listColumns.value[idx], {
							width: nextW + 'px',
						});
					}
				}

				function onUp() {
					document.removeEventListener('mousemove', onMove);
					document.removeEventListener('mouseup', onUp);
					document.body.style.cursor = '';
					document.body.style.userSelect = '';
					resizingColId.value = '';
					saveListColumnsToStorage(iblockId.value);
				}

				document.addEventListener('mousemove', onMove);
				document.addEventListener('mouseup', onUp);
			}

			function productFilterPayload() {
				return (filterRows.value || [])
					.filter((r) => r && r.field && r.op)
					.map((r) => ({
						field: r.field,
						op: r.op,
						value: r.value || '',
					}));
			}

			function productColumnsPayload() {
				const codes = [];
				(listColumns.value || []).forEach((col) => {
					if (col.builtin && col.id !== 'artnumber') return;
					const code = col.code || col.id;
					if (code && code !== 'photo' && code !== 'name' && code !== 'filled') {
						codes.push(code);
					}
				});
				(filterRows.value || []).forEach((r) => {
					if (r && r.field) codes.push(r.field);
				});
				return Array.from(new Set(codes));
			}

			const filterActiveCount = computed(() => (filterRows.value || []).length);

			const filterFieldOptions = computed(() => {
				const activeEnum = [
					{ id: 'Y', value: 'Да (активен)', xml_id: 'Y' },
					{ id: 'N', value: 'Нет (неактивен)', xml_id: 'N' },
				];
				let opts;
				if (isSectionsMode.value) {
					opts = [
						{ code: 'ID', name: 'ID раздела', group: 'field', data_type: 'number', enums: [] },
						{ code: 'NAME', name: 'Название', group: 'field', data_type: 'string', enums: [] },
						{
							code: 'ACTIVE',
							name: 'Активность',
							group: 'field',
							data_type: 'enum',
							enums: activeEnum,
						},
						{ code: 'CODE', name: 'Символьный код', group: 'field', data_type: 'string', enums: [] },
						{ code: 'XML_ID', name: 'Внешний код', group: 'field', data_type: 'string', enums: [] },
						{ code: 'SORT', name: 'Сортировка', group: 'field', data_type: 'number', enums: [] },
						{ code: 'DESCRIPTION', name: 'Описание', group: 'field', data_type: 'html', enums: [] },
						{ code: 'PICTURE', name: 'Картинка раздела', group: 'image', data_type: 'image', enums: [] },
						{ code: 'DETAIL_PICTURE', name: 'Детальная картинка', group: 'image', data_type: 'image', enums: [] },
						{ code: 'DATE_CREATE', name: 'Дата создания', group: 'field', data_type: 'datetime', enums: [] },
						{ code: 'TIMESTAMP_X', name: 'Дата изменения', group: 'field', data_type: 'datetime', enums: [] },
					];
				} else {
					opts = [
						{ code: 'ID', name: 'ID элемента', group: 'field', data_type: 'number', enums: [] },
						{ code: 'NAME', name: 'Название', group: 'field', data_type: 'string', enums: [] },
						{
							code: 'ACTIVE',
							name: 'Активность',
							group: 'field',
							data_type: 'enum',
							enums: activeEnum,
						},
						{ code: 'CODE', name: 'Символьный код', group: 'field', data_type: 'string', enums: [] },
						{ code: 'XML_ID', name: 'Внешний код', group: 'field', data_type: 'string', enums: [] },
						{ code: 'SORT', name: 'Сортировка', group: 'field', data_type: 'number', enums: [] },
						{ code: 'TAGS', name: 'Теги', group: 'field', data_type: 'string', enums: [] },
						{ code: 'ACTIVE_FROM', name: 'Начало активности', group: 'field', data_type: 'datetime', enums: [] },
						{ code: 'ACTIVE_TO', name: 'Окончание активности', group: 'field', data_type: 'datetime', enums: [] },
						{ code: 'PREVIEW_TEXT', name: 'Анонс', group: 'field', data_type: 'html', enums: [] },
						{ code: 'DETAIL_TEXT', name: 'Детальное описание', group: 'field', data_type: 'html', enums: [] },
						{ code: 'PREVIEW_PICTURE', name: 'Картинка анонса', group: 'image', data_type: 'image', enums: [] },
						{ code: 'DETAIL_PICTURE', name: 'Детальная картинка', group: 'image', data_type: 'image', enums: [] },
						{ code: 'DATE_CREATE', name: 'Дата создания', group: 'field', data_type: 'datetime', enums: [] },
						{ code: 'TIMESTAMP_X', name: 'Дата изменения', group: 'field', data_type: 'datetime', enums: [] },
						{ code: 'SHOW_COUNTER', name: 'Количество показов', group: 'field', data_type: 'number', enums: [] },
					];
				}
				(fieldCatalog.value || []).forEach((item) => {
					if (!item || !item.code) return;
					if (opts.some((o) => o.code === item.code)) return;
					opts.push({
						code: item.code,
						name: item.name || item.code,
						group: item.group || 'property',
						data_type: item.data_type || 'string',
						enums: item.enums || [],
					});
				});
				return opts;
			});

			const listColumnCatalogOptions = computed(() => {
				const opts = [];
				const baseCols = isSectionsMode.value ? DEFAULT_SECTION_LIST_COLUMNS : DEFAULT_LIST_COLUMNS;
				baseCols.forEach((c) => opts.push(Object.assign({}, c)));
				const extraBuiltinCols = isSectionsMode.value
					? [
							{ id: 'ID', label: 'ID раздела (ID)', code: 'ID', group: 'field', data_type: 'number' },
							{ id: 'ACTIVE', label: 'Активность (ACTIVE)', code: 'ACTIVE', group: 'field', data_type: 'enum' },
							{ id: 'CODE', label: 'Символьный код (CODE)', code: 'CODE', group: 'field', data_type: 'string' },
							{ id: 'XML_ID', label: 'Внешний код (XML_ID)', code: 'XML_ID', group: 'field', data_type: 'string' },
							{ id: 'SORT', label: 'Сортировка (SORT)', code: 'SORT', group: 'field', data_type: 'number' },
							{ id: 'DESCRIPTION', label: 'Описание (DESCRIPTION)', code: 'DESCRIPTION', group: 'field', data_type: 'html' },
							{ id: 'DETAIL_PICTURE', label: 'Детальная картинка (DETAIL_PICTURE)', code: 'DETAIL_PICTURE', group: 'image', data_type: 'image' },
							{ id: 'DATE_CREATE', label: 'Дата создания (DATE_CREATE)', code: 'DATE_CREATE', group: 'field', data_type: 'datetime' },
							{ id: 'TIMESTAMP_X', label: 'Дата изменения (TIMESTAMP_X)', code: 'TIMESTAMP_X', group: 'field', data_type: 'datetime' },
						]
					: [
							{ id: 'ID', label: 'ID элемента (ID)', code: 'ID', group: 'field', data_type: 'number' },
							{ id: 'ACTIVE', label: 'Активность (ACTIVE)', code: 'ACTIVE', group: 'field', data_type: 'enum' },
							{ id: 'CODE', label: 'Символьный код (CODE)', code: 'CODE', group: 'field', data_type: 'string' },
							{ id: 'XML_ID', label: 'Внешний код (XML_ID)', code: 'XML_ID', group: 'field', data_type: 'string' },
							{ id: 'SORT', label: 'Сортировка (SORT)', code: 'SORT', group: 'field', data_type: 'number' },
							{ id: 'TAGS', label: 'Теги (TAGS)', code: 'TAGS', group: 'field', data_type: 'string' },
							{ id: 'ACTIVE_FROM', label: 'Начало активности (ACTIVE_FROM)', code: 'ACTIVE_FROM', group: 'field', data_type: 'datetime' },
							{ id: 'ACTIVE_TO', label: 'Окончание активности (ACTIVE_TO)', code: 'ACTIVE_TO', group: 'field', data_type: 'datetime' },
							{ id: 'DATE_CREATE', label: 'Дата создания (DATE_CREATE)', code: 'DATE_CREATE', group: 'field', data_type: 'datetime' },
							{ id: 'TIMESTAMP_X', label: 'Дата изменения (TIMESTAMP_X)', code: 'TIMESTAMP_X', group: 'field', data_type: 'datetime' },
							{ id: 'SHOW_COUNTER', label: 'Количество показов (SHOW_COUNTER)', code: 'SHOW_COUNTER', group: 'field', data_type: 'number' },
						];
				extraBuiltinCols.forEach((item) => {
					if (opts.some((o) => o.id === item.id || o.code === item.code)) return;
					opts.push({
						id: item.id,
						label: item.label,
						builtin: false,
						code: item.code,
						group: item.group,
						data_type: item.data_type,
					});
				});
				(fieldCatalog.value || []).forEach((item) => {
					if (!item || !item.code) return;
					if (item.code === 'NAME' || item.code === 'PREVIEW_PICTURE' || item.code === 'PICTURE') return;
					if (item.code === 'ARTNUMBER' && opts.some((o) => o.id === 'artnumber')) return;
					if (opts.some((o) => o.id === item.code || o.code === item.code)) return;
					opts.push({
						id: item.code,
						label: item.name || item.code,
						builtin: false,
						code: item.code,
						group: item.group || 'property',
						data_type: item.data_type || 'string',
					});
				});
				return opts;
			});

			function filterFieldMeta(code) {
				return (filterFieldOptions.value || []).find((o) => o.code === code) || null;
			}

			function filterOpsForField(code) {
				const meta = filterFieldMeta(code);
				const dt = meta ? meta.data_type : 'string';
				if (code === 'ACTIVE') {
					return [{ op: 'eq', label: 'равно' }];
				}
				if (dt === 'image') {
					return [
						{ op: 'empty', label: 'не заполнено' },
						{ op: 'not_empty', label: 'заполнено' },
					];
				}
				if (dt === 'enum') {
					return [
						{ op: 'eq', label: 'равно' },
						{ op: 'empty', label: 'не заполнено' },
						{ op: 'not_empty', label: 'заполнено' },
					];
				}
				return [
					{ op: 'empty', label: 'не заполнено' },
					{ op: 'not_empty', label: 'заполнено' },
					{ op: 'contains', label: 'содержит' },
					{ op: 'eq', label: 'равно' },
				];
			}

			function filterNeedsValue(op) {
				return op === 'contains' || op === 'eq';
			}

			function filterFieldLabel(code) {
				const meta = filterFieldMeta(code);
				return meta ? meta.name : code;
			}

			function filterOpLabel(op) {
				const map = {
					empty: 'не заполнено',
					not_empty: 'заполнено',
					contains: 'содержит',
					eq: 'равно',
				};
				return map[op] || op;
			}

			function filterChipLabel(row) {
				const name = filterFieldLabel(row.field);
				const op = filterOpLabel(row.op);
				if (filterNeedsValue(row.op) && row.value) {
					let valText = row.value;
					const meta = filterFieldMeta(row.field);
					if (meta && Array.isArray(meta.enums) && meta.enums.length) {
						const en = meta.enums.find((e) => String(e.id) === String(row.value) || String(e.xml_id) === String(row.value));
						if (en && en.value) valText = en.value;
					}
					return name + ': ' + op + ' «' + valText + '»';
				}
				return name + ': ' + op;
			}

			function openFilterPanel() {
				filterDraft.value = (filterRows.value || []).map((r) => ({
					field: r.field,
					op: r.op,
					value: r.value || '',
				}));
				if (!filterDraft.value.length) {
					filterDraft.value.push({ field: 'PREVIEW_TEXT', op: 'empty', value: '' });
				}
				filterOpen.value = true;
			}

			function closeFilterPanel() {
				filterOpen.value = false;
			}

			function addFilterDraftRow() {
				filterDraft.value.push({ field: 'PREVIEW_TEXT', op: 'empty', value: '' });
			}

			function removeFilterDraftRow(idx) {
				filterDraft.value.splice(idx, 1);
			}

			function onFilterFieldChange(row) {
				const ops = filterOpsForField(row.field).map((o) => o.op);
				if (!ops.includes(row.op)) {
					row.op = ops[0] || 'empty';
				}
				if (!filterNeedsValue(row.op)) {
					row.value = '';
				} else {
					const meta = filterFieldMeta(row.field);
					if (meta && Array.isArray(meta.enums) && meta.enums.length && row.op === 'eq') {
						const valid = meta.enums.some((e) => String(e.id) === String(row.value) || String(e.xml_id) === String(row.value));
						if (!valid) {
							row.value = String(meta.enums[0].id);
						}
					}
				}
			}

			function applyFilterPanel() {
				filterRows.value = (filterDraft.value || [])
					.filter((r) => r && r.field && r.op)
					.filter((r) => !filterNeedsValue(r.op) || String(r.value || '').trim() !== '')
					.map((r) => ({
						field: r.field,
						op: r.op,
						value: String(r.value || '').trim(),
					}));
				filterOpen.value = false;
				page.value = 1;
				loadProducts();
			}

			function clearFilters() {
				filterRows.value = [];
				filterDraft.value = [];
				filterOpen.value = false;
				page.value = 1;
				loadProducts();
			}

			function removeFilterChip(idx) {
				filterRows.value.splice(idx, 1);
				page.value = 1;
				loadProducts();
			}

			function openListColumns() {
				const selectedIds = new Set((listColumns.value || []).map((c) => c.id));
				listColumnsDraft.value = (listColumnCatalogOptions.value || []).map((opt) =>
					Object.assign({}, opt, {
						on: selectedIds.has(opt.id),
						order: (() => {
							const i = (listColumns.value || []).findIndex((c) => c.id === opt.id);
							return i >= 0 ? i : 1000;
						})(),
					})
				);
				listColumnsDraft.value.sort((a, b) => {
					if (a.on !== b.on) return a.on ? -1 : 1;
					return a.order - b.order;
				});
				listColumnsOpen.value = true;
			}

			function closeListColumns() {
				listColumnsOpen.value = false;
				listColDragId.value = '';
			}

			function toggleListColumnDraft(id, on) {
				const row = listColumnsDraft.value.find((c) => c.id === id);
				if (!row) return;
				if ((id === 'photo' || id === 'name') && !on) {
					row.on = true;
					return;
				}
				row.on = !!on;
			}

			function onListColDragStart(id, ev) {
				listColDragId.value = id;
				if (ev && ev.dataTransfer) {
					ev.dataTransfer.effectAllowed = 'move';
					ev.dataTransfer.setData('text/plain', id);
				}
			}

			function onListColDrop(targetId) {
				const fromId = listColDragId.value;
				listColDragId.value = '';
				if (!fromId || fromId === targetId) return;
				const arr = listColumnsDraft.value.slice();
				const fromIdx = arr.findIndex((c) => c.id === fromId);
				const toIdx = arr.findIndex((c) => c.id === targetId);
				if (fromIdx < 0 || toIdx < 0) return;
				const [moved] = arr.splice(fromIdx, 1);
				arr.splice(toIdx, 0, moved);
				listColumnsDraft.value = arr;
			}

			function applyListColumns() {
				const onRows = (listColumnsDraft.value || []).filter((c) => c.on);
				if (!onRows.some((c) => c.id === 'name')) {
					onRows.unshift(Object.assign({}, DEFAULT_LIST_COLUMNS.find((c) => c.id === 'name'), { on: true }));
				}
				if (!onRows.some((c) => c.id === 'photo')) {
					onRows.unshift(Object.assign({}, DEFAULT_LIST_COLUMNS.find((c) => c.id === 'photo'), { on: true }));
				}
				listColumns.value = onRows.map((c) => ({
					id: c.id,
					label: c.label,
					builtin: !!c.builtin,
					code: c.code || c.id,
					group: c.group || '',
					data_type: c.data_type || '',
					width: c.width || '',
					hint: c.hint || '',
				}));
				saveListColumnsToStorage(iblockId.value);
				listColumnsOpen.value = false;
				loadProducts();
			}

			function resetListColumns() {
				listColumns.value = DEFAULT_LIST_COLUMNS.map((c) => Object.assign({}, c));
				saveListColumnsToStorage(iblockId.value);
				listColumnsOpen.value = false;
				loadProducts();
			}

			function cellValue(product, col) {
				if (!product || !col) return '—';
				if (col.id === 'artnumber') return product.artnumber || '—';
				const code = col.code || col.id;
				const values = product.values || {};
				const raw = values[code];
				if (raw === undefined || raw === null || String(raw).trim() === '') return '—';
				const text = String(raw);
				if (code === 'ACTIVE' || (col.data_type === 'enum' && (text === 'Y' || text === 'N'))) {
					if (text === 'Y') return 'Да';
					if (text === 'N') return 'Нет';
				}
				if (col.data_type === 'html' || code === 'PREVIEW_TEXT' || code === 'DETAIL_TEXT') {
					return text.length > 120 ? text.slice(0, 120) + '…' : text;
				}
				return text;
			}

			function filterEnumsForField(code) {
				const meta = filterFieldMeta(code);
				return meta && Array.isArray(meta.enums) ? meta.enums : [];
			}

			function filterUsesEnumSelect(row) {
				return !!(row && row.op === 'eq' && filterEnumsForField(row.field).length);
			}

			const pageRangeLabel = computed(() => {
				const t = total.value || 0;
				if (!t) return 'Нет записей';
				const from = (page.value - 1) * pageSize.value + 1;
				const to = Math.min(t, page.value * pageSize.value);
				return 'Показано ' + from + '–' + to + ' из ' + t;
			});

			const pagerPages = computed(() => {
				const totalPages = pages.value;
				const cur = page.value;
				if (totalPages <= 1) return [1];
				const window = 2;
				const set = new Set([1, totalPages]);
				for (let i = cur - window; i <= cur + window; i++) {
					if (i >= 1 && i <= totalPages) set.add(i);
				}
				const sorted = Array.from(set).sort((a, b) => a - b);
				const out = [];
				let prev = 0;
				sorted.forEach((n) => {
					if (prev && n - prev > 1) out.push('…');
					out.push(n);
					prev = n;
				});
				return out;
			});

			function goToPage(n) {
				const next = Math.max(1, Math.min(pages.value, parseInt(n, 10) || 1));
				if (next === page.value) return;
				page.value = next;
				loadProducts();
			}

			function setPageSize(size) {
				const next = parseInt(size, 10) || 20;
				if (next === pageSize.value) return;
				pageSize.value = next;
				page.value = 1;
				loadProducts();
			}

			function cellImageSrc(product, col) {
				if (!product) return '';
				if (col.id === 'photo') return product.image || '';
				const code = col.code || col.id;
				const values = product.values || {};
				return values[code] || '';
			}

			function openImageLightbox(product, col) {
				const src =
					(col && col.id === 'photo' ? product.image_full || product.image : '') ||
					cellImageSrc(product, col) ||
					product.image_full ||
					product.image ||
					'';
				if (!src) return;
				imageLightbox.value = {
					open: true,
					src: src,
					title: (product && product.name) || '',
					width: 0,
					height: 0,
				};
			}

			function openReviewImageLightbox(img, title) {
				const src = imgSrc(img);
				if (!src) return;
				imageLightbox.value = {
					open: true,
					src: src,
					title: title || 'Фото',
					width: 0,
					height: 0,
				};
			}

			function onLightboxImgLoad(e) {
				const el = e && e.target;
				if (!el || !imageLightbox.value.open) return;
				imageLightbox.value = {
					...imageLightbox.value,
					width: el.naturalWidth || 0,
					height: el.naturalHeight || 0,
				};
			}

			function closeImageLightbox() {
				imageLightbox.value = { open: false, src: '', title: '', width: 0, height: 0 };
			}

			const imageLightboxSizeLabel = computed(() => {
				const w = imageLightbox.value.width | 0;
				const h = imageLightbox.value.height | 0;
				if (!w || !h) return '';
				return w + '×' + h + ' px · 1:1';
			});

			// Step 2 — generation params (full-page view === 'setup')
			const step2Hints = ref(false);
			const step2PerField = ref(false);
			const step2Advanced = ref(false);
			const step2Error = ref('');
			const fieldCatalog = ref([]);
			const fieldCatalogIblock = ref(0);
			const picturePolicy = ref({
				preview_from_detail: false,
				update_with_detail: false,
				delete_with_detail: false,
				scale: false,
				width: 0,
				height: 0,
			});
			const fieldPickerOpen = ref(false);
			const fieldPickerQuery = ref('');
			const fieldPickerDraft = ref({});
			const selectedTargets = ref([]); // [{code, group, name}]
			const fieldPromptOpen = ref({}); // code -> bool (which per-field rows are expanded)
			const genTitle = ref('');
			const genPrompt = ref('');
			const genOptions = ref(defaultGenOptions());

			// Wallet & AI Models state
			const wallet = ref({
				balance: 1000,
				reserved: 0,
				available: 1000,
				price_text_rub: 2.5,
				price_image_rub: 12,
				price_web_search_rub: 2,
				price_realism_check_rub: 1.5,
				currency: 'RUB',
			});
			walletUpdater = (w) => {
				if (w && typeof w === 'object') {
					wallet.value = Object.assign({}, wallet.value, w);
					if (Array.isArray(w.presets) && w.presets.length) {
						modelPresets.value = w.presets;
					}
					if (w.tariffs) {
						modelTariffs.value = w.tariffs;
					}
					if (w.limits) {
						promptLimits.value = Object.assign({}, promptLimits.value, w.limits);
					}
				}
			};
			const aiModels = ref({
				text: [
					{ id: 'gpt-4o-mini', label: 'gpt-4o-mini (быстрая, рекомендуемая)' },
					{ id: 'gpt-4o', label: 'gpt-4o (высокое качество)' },
					{ id: 'gpt-4.1-mini', label: 'gpt-4.1-mini (новое поколение, быстрая)' },
					{ id: 'gpt-4.1', label: 'gpt-4.1 (флагман для сложных описаний)' },
				],
				image: [
					{ id: 'gpt-image-1-mini', label: 'gpt-image-1-mini (эконом)' },
					{ id: 'gpt-image-1.5', label: 'gpt-image-1.5 (оптимальный)' },
					{ id: 'gpt-image-2', label: 'gpt-image-2 (максимальный)' },
					{ id: 'dall-e-3', label: 'dall-e-3 (детализация)' },
				],
				source: 'fallback',
				warning: '',
			});
			const modelsLoading = ref(false);
			const modelPresets = ref(DEFAULT_PRESETS.slice());
			const modelTariffs = ref({ text: {}, image: {} });
			const promptLimits = ref({
				brief_chars: 5000,
				hint_chars: 5000,
				field_chars: 5000,
				product_context_chars: 5000,
				select_max: 5000,
			});
			function selectMaxLimit() {
				const n = parseInt(promptLimits.value.select_max, 10);
				return n > 0 ? n : 5000;
			}

			function selectLimitNoun() {
				return isSectionsMode.value ? 'разделов' : 'элементов';
			}

			/** Обрезает список ID до лимита задания; при обрезке пишет info. */
			function clampIdsToSelectMax(ids, announce) {
				const lim = selectMaxLimit();
				const list = normalizeIdList(ids);
				if (list.length <= lim) return list;
				if (announce !== false) {
					info.value =
						'Лимит задания: не больше ' + lim + ' ' + selectLimitNoun() +
						'. Взято первых ' + lim + '.';
				}
				return list.slice(0, lim);
			}
			const historyUrl = '/bitrix/admin/sok.contentstudio_history.php?lang=' + encodeURIComponent(root.dataset.lang || 'ru');
			const tariffsUrl = '/bitrix/admin/sok.contentstudio_tariffs.php?lang=' + encodeURIComponent(root.dataset.lang || 'ru');

			function formatRub(val) {
				const num = Number(val || 0);
				return num.toLocaleString('ru-RU', {
					minimumFractionDigits: num % 1 === 0 ? 0 : 2,
					maximumFractionDigits: 2,
				}) + ' ₽';
			}

			const shownEstimate = computed(() => {
				const est = (scopePreview.value && scopePreview.value.estimate) || {};
				const text = Number(est.text_rub) || 0;
				const images = Number(est.images_rub) || 0;
				const total = Number(est.total_rub) || 0;
				if (!(total > 0)) {
					return { text: 0, images: 0, total: 0 };
				}
				return {
					text: Math.round(text * 100) / 100,
					images: Math.round(images * 100) / 100,
					total: Math.round(total * 100) / 100,
				};
			});

			function briefCharsLeft() {
				const lim = Number(promptLimits.value.brief_chars || 5000);
				return Math.max(0, lim - String(genPrompt.value || '').length);
			}

			const activePresetHint = computed(() => {
				if (genOptions.value.expert_models) {
					return 'Ручной выбор моделей';
				}
				const preset = (modelPresets.value || []).find((p) => p.id === genOptions.value.model_preset);
				return (preset && preset.hint) || '';
			});

			const selectedTargetsShort = computed(() => {
				const list = selectedTargets.value || [];
				const names = list.slice(0, 6).map((t) => t.name || t.code);
				return names.join(', ') + (list.length > 6 ? '…' : '');
			});

			function pickClosestModel(preferred, list) {
				const rows = list || [];
				if (!rows.length) return preferred;
				if (rows.some((m) => m.id === preferred)) return preferred;
				const hit = rows.find((m) => preferred && String(m.id).indexOf(preferred) === 0);
				if (hit) return hit.id;
				const hit2 = rows.find((m) => preferred && String(preferred).indexOf(m.id) === 0);
				if (hit2) return hit2.id;
				return rows[0].id;
			}

			function applyModelPreset(presetId) {
				const preset = (modelPresets.value || []).find((p) => p.id === presetId) || DEFAULT_PRESETS.find((p) => p.id === presetId);
				if (!preset) return;
				genOptions.value.model_preset = preset.id;
				genOptions.value.expert_models = false;
				genOptions.value.model_text = pickClosestModel(preset.model_text, (aiModels.value && aiModels.value.text) || []);
				genOptions.value.model_image = pickClosestModel(preset.model_image, (aiModels.value && aiModels.value.image) || []);
				refreshScopePreview();
			}

			function enableExpertModels() {
				genOptions.value.expert_models = true;
				genOptions.value.model_preset = 'expert';
			}

			async function refreshAiModels() {
				modelsLoading.value = true;
				try {
					const data = await api(ajaxUrl, sessid.value, 'models', { force: 1 }, 'POST');
					if (data && data.models) {
						aiModels.value = data.models;
						ensureSelectedModelsInList();
					}
				} catch (e) {
					step2Error.value = e.message;
				} finally {
					modelsLoading.value = false;
				}
			}

			function ensureSelectedModelsInList() {
				const tList = (aiModels.value && aiModels.value.text) || [];
				const iList = (aiModels.value && aiModels.value.image) || [];
				if (tList.length) {
					genOptions.value.model_text = pickClosestModel(genOptions.value.model_text, tList);
				}
				if (iList.length) {
					genOptions.value.model_image = pickClosestModel(genOptions.value.model_image, iList);
				}
			}

			function openWalletHistory() {
				window.location.href = historyUrl;
			}

			function openTariffs() {
				window.open(tariffsUrl, '_blank', 'noopener,noreferrer');
			}

			// Prompt templates library
			const templatesOpen = ref(false);
			const templates = ref([]);
			const placeholders = ref([]);
			const templateQuery = ref('');
			const templateApplyTarget = ref('brief');
			const templateSaveOpen = ref(false);
			const templateSaveTarget = ref('brief');
			const templateSaveName = ref('');
			const templateSavePurpose = ref('');
			const templateSaveTags = ref('');
			const promptVarsOpen = ref(false);
			const varsQuery = ref('');
			const lastPromptTarget = ref('brief');
			const lastPromptEl = ref(null);
			const lastPromptElTarget = ref('brief');
			const step2Test = ref(null);
			const step2TestOpen = ref(false);

			const reviewMode = ref('table');
			const reviewFilter = ref('all');
			const reviewSelected = ref({});
			const expandedItemId = ref(0);
			const draftFields = ref({});
			const draftBaselineFields = ref({});
			const draftBaselineProps = ref({});
			const draftBaselineSeo = ref({});
			const draftProps = ref({});
			/** Предложенные ИИ новые значения списков: itemId → code → string[] (живут при смене выбора). */
			const proposedNewEnums = ref({});
			const draftSeo = ref({});
			const fieldApply = ref({});
			const resetConfirmOpen = ref(false);
			const trialConfirmOpen = ref(false);
			const forkModalOpen = ref(false);
			const forkRemoveFromSource = ref(false);
			const deleteConfirmOpen = ref(false);
			const deleteTargetJob = ref(null);
			/** Row overflow menu in jobs list: job id or 0. */
			const jobMenuOpenId = ref(0);
			const jobsList = ref([]);
			const jobsFilter = ref('all'); // all | running | queued | review | draft | done
			const jobsQuery = ref('');
			const highlightedJobId = ref(0);
			const isTestPreview = ref(false);
			const applyingItemId = ref(0);
			const applyingSelected = ref(false);
			const testWait = ref({
				active: false,
				elementId: 0,
				elementName: '',
				elapsedSec: 0,
				error: '',
				phase: '',
			});
			const testWaitTimer = ref(null);
			const testAbort = ref(null);
			const pollTimer = ref(null);

			const job = ref(null);
			const items = ref([]);
			const currentItemId = ref(0);

			const selectedIds = computed(() => selected.value);

			const currentItem = computed(() =>
				items.value.find((i) => i.id === currentItemId.value) || null
			);

			const pages = computed(() => Math.max(1, Math.ceil(total.value / pageSize.value)));

			const progress = computed(() => {
				const counts = {
					ready: 0,
					applied: 0,
					rejected: 0,
					error: 0,
					skipped: 0,
					excluded: 0,
					pending: 0,
					total: 0,
					/** Items that go (or went) through AI — excludes «Не в обработке». */
					processable: 0,
					/** Finished by AI among processable (ready/applied/skipped/error). */
					processed: 0,
				};
				(items.value || []).forEach((it) => {
					let st = it.status || 'pending';
					if (st === 'rejected') st = 'skipped';
					if (counts[st] !== undefined) {
						counts[st]++;
					}
					counts.total++;
				});
				counts.processable = Math.max(0, counts.total - counts.excluded);
				counts.processed = Math.max(0, counts.processable - counts.pending);
				return counts;
			});

			/**
			 * UX rules (params / scenarios A & B):
			 * - canEditJobParams: edit targets/brief/options + Save/Start ONLY in draft.
			 *   Once started (queued, running, stopped, ready, done), Step 2 is read-only.
			 * - Scenario A (canResetToDraft): reset current job back to draft (clears Step 3,
			 *   unlocks Steps 1 & 2). Allowed when not draft/running and applied === 0.
			 * - Scenario B (canForkSelectedToDraft): create a new draft job from checked items
			 *   on Step 3 with copied Step 2 params. Allowed when ≥1 item is checked.
			 */
			const canEditJobParams = computed(() => {
				if (!job.value || !job.value.id) return true;
				return job.value.status === 'draft';
			});

			const jobTrialPhase = computed(() => {
				const opts = (job.value && job.value.options) || {};
				const phase = String(opts.trial_phase || '');
				return phase === 'running' || phase === 'awaiting_continue' ? phase : '';
			});

			const isTrialMode = computed(() => jobTrialPhase.value !== '');

			const isTrialAwaitingContinue = computed(
				() =>
					jobTrialPhase.value === 'awaiting_continue' &&
					!!job.value &&
					job.value.status === 'stopped' &&
					(progress.value.pending || 0) > 0
			);

			const trialFirstElementMeta = computed(() => {
				const included = (scopePreview.value && scopePreview.value.included) || [];
				const firstId = included.length
					? included[0]
					: ((selectedIds.value || [])[0] || 0);
				if (!firstId) {
					return { id: 0, name: '' };
				}
				const fromProducts = (products.value || []).find((p) => p.id === firstId);
				return {
					id: firstId,
					name: (fromProducts && fromProducts.name) || '#' + firstId,
				};
			});

			const canResetToDraft = computed(() => {
				if (!job.value || !job.value.id) return false;
				const st = job.value.status;
				if (st === 'draft' || st === 'running') return false;
				return (progress.value.applied || 0) === 0;
			});

			const canDeleteCurrentJob = computed(() => {
				if (!job.value || !job.value.id) return false;
				return canDeleteJobStatus(job.value.status);
			});

			const reviewCheckedItemIds = computed(() =>
				(items.value || [])
					.filter((i) => i.status !== 'applied' && reviewSelected.value[i.id])
					.map((i) => i.id)
			);

			const reviewCheckedCount = computed(() => reviewCheckedItemIds.value.length);

			const canForkSelectedToDraft = computed(() => {
				if (!job.value || !job.value.id || isTestPreview.value) return false;
				return reviewCheckedCount.value > 0;
			});

			const reviewHasCheckableItems = computed(() =>
				filteredReviewItems.value.some((i) => i.status !== 'applied')
			);

			function canEditItemResult(it) {
				return !!(it && it.status === 'ready');
			}

			const genFieldCodes = computed(() =>
				selectedTargets.value.filter((t) => t.group === 'field').map((t) => t.code)
			);
			const genPropertyCodes = computed(() =>
				selectedTargets.value.filter((t) => t.group === 'property').map((t) => t.code)
			);
			const genImageCodes = computed(() =>
				selectedTargets.value.filter((t) => t.group === 'image').map((t) => t.code)
			);
			const genSeoCodes = computed(() =>
				selectedTargets.value.filter((t) => t.group === 'seo').map((t) => t.code)
			);
			const genHasAny = computed(() => selectedTargets.value.length > 0);
			const hasTextTargets = computed(
				() => genFieldCodes.value.length > 0 || genSeoCodes.value.length > 0
			);
			const hasPropTargets = computed(() => genPropertyCodes.value.length > 0);
			const hasImageTargets = computed(() => genImageCodes.value.length > 0);
			/** Type-level hints only when 2+ targets share the type; otherwise settings live per field. */
			const textTargetCount = computed(
				() => genFieldCodes.value.length + genSeoCodes.value.length
			);
			const showTypeTextHints = computed(() => textTargetCount.value > 1);
			const showTypePropHints = computed(() => genPropertyCodes.value.length > 1);
			const showTypeImageHints = computed(() => genImageCodes.value.length > 1);
			const showTypeHintsSection = computed(
				() =>
					showTypeTextHints.value ||
					showTypePropHints.value ||
					showTypeImageHints.value
			);
			const showPerFieldPanel = computed(() => step2PerField.value);
			watch(showTypeHintsSection, (showTypes) => {
				if (!showTypes && selectedTargets.value.length) {
					step2PerField.value = true;
				}
			});
			watch(
				() => selectedTargets.value.length,
				(n) => {
					if (n > 0 && !showTypeHintsSection.value) {
						step2PerField.value = true;
					}
				}
			);
			/** Soft warning only: empty brief and no type/field hints. Does not block start. */
			const briefEmptyWarning = computed(() => {
				if (!genHasAny.value) return false;
				if (String(genPrompt.value || '').trim()) return false;
				const prompts = (genOptions.value && genOptions.value.prompts) || {};
				if (hasTextTargets.value && String(prompts.text || '').trim()) return false;
				if (hasPropTargets.value && String(prompts.properties || '').trim()) return false;
				if (hasImageTargets.value && String(prompts.images || '').trim()) return false;
				const byCode = prompts.by_code || {};
				const codes = []
					.concat(genFieldCodes.value || [])
					.concat(genPropertyCodes.value || [])
					.concat(genImageCodes.value || [])
					.concat(genSeoCodes.value || []);
				for (let i = 0; i < codes.length; i++) {
					if (String(byCode[codes[i]] || '').trim()) return false;
				}
				return true;
			});
			/** Allowed API size presets for current image model (W×H). */
			const imageApiSizePresets = computed(() => {
				const model = String((genOptions.value && genOptions.value.model_image) || '').toLowerCase();
				if (model.indexOf('dall-e-2') === 0) {
					return [
						{ w: 256, h: 256 },
						{ w: 512, h: 512 },
						{ w: 1024, h: 1024 },
					];
				}
				if (model.indexOf('dall-e-3') === 0) {
					return [
						{ w: 1024, h: 1024 },
						{ w: 1792, h: 1024 },
						{ w: 1024, h: 1792 },
					];
				}
				return [
					{ w: 1024, h: 1024 },
					{ w: 1536, h: 1024 },
					{ w: 1024, h: 1536 },
				];
			});
			const imageMaxEdge = computed(() => {
				let max = 1024;
				imageApiSizePresets.value.forEach((row) => {
					max = Math.max(max, row.w, row.h);
				});
				return max;
			});
			/** All API size presets for help copy, e.g. «1024×1024, 1536×1024, 1024×1536». */
			const imageApiSizesLabel = computed(() =>
				imageApiSizePresets.value.map((row) => row.w + '×' + row.h).join(', ')
			);
			/** Largest single API size (by area; landscape preferred on tie), e.g. «1536×1024». */
			const imageMaxSizeLabel = computed(() => {
				let best = imageApiSizePresets.value[0] || { w: 1024, h: 1024 };
				let bestArea = best.w * best.h;
				imageApiSizePresets.value.forEach((row) => {
					const area = row.w * row.h;
					if (area > bestArea || (area === bestArea && row.w >= row.h && best.w < best.h)) {
						best = row;
						bestArea = area;
					}
				});
				return best.w + '×' + best.h;
			});
			const imageSizeClampNote = computed(() => {
				const img = (genOptions.value && genOptions.value.images) || {};
				const w = parseInt(img.width, 10) || 0;
				const h = parseInt(img.height, 10) || 0;
				const max = imageMaxEdge.value;
				if ((w > max || h > max) && (w > 0 || h > 0)) {
					const model = String((genOptions.value && genOptions.value.model_image) || 'модели');
					return (
						'Размер больше максимального для «' +
						model +
						'» (' +
						imageMaxSizeLabel.value +
						'). При запуске будет уменьшен до допустимого.'
					);
				}
				return '';
			});
			function imageFieldSizeClampNote(code) {
				const row = imageFieldSize(code);
				const w = parseInt(row.width, 10) || 0;
				const h = parseInt(row.height, 10) || 0;
				const max = imageMaxEdge.value;
				if ((w > max || h > max) && (w > 0 || h > 0)) {
					const model = String((genOptions.value && genOptions.value.model_image) || 'модели');
					return (
						'Размер больше максимального для «' +
						model +
						'» (' +
						imageMaxSizeLabel.value +
						'). При запуске будет уменьшен до допустимого.'
					);
				}
				return '';
			}
			const aiRequestPreviewOpen = ref(false);
			const aiRequestPreview = ref(null);
			const aiRequestPreviewLoading = ref(false);
			const hasSeoTargets = computed(() => genSeoCodes.value.length > 0);
			const hasPreviewTextTarget = computed(
				() => genFieldCodes.value.indexOf('PREVIEW_TEXT') >= 0
			);
			const hasHtmlTextTargets = computed(() =>
				selectedTargets.value.some((t) => {
					if (!t) return false;
					if (t.data_type === 'html') return true;
					return t.code === 'PREVIEW_TEXT' || t.code === 'DETAIL_TEXT';
				})
			);

			function isHtmlField(code) {
				const meta = catalogMeta(code) || {};
				if (meta.data_type === 'html') return true;
				return code === 'PREVIEW_TEXT' || code === 'DETAIL_TEXT';
			}

			function isHtmlTarget(t) {
				if (!t) return false;
				if (t.data_type === 'html') return true;
				return isHtmlField(t.code);
			}

			function ensureTextOptions() {
				if (!genOptions.value.text) {
					genOptions.value.text = { format: 'html', by_code: {} };
				}
				if (!genOptions.value.text.by_code) {
					genOptions.value.text.by_code = {};
				}
				if (genOptions.value.text.format !== 'text' && genOptions.value.text.format !== 'html') {
					genOptions.value.text.format = 'html';
				}
			}

			/** Глобальный дефолт всегда HTML; переопределение — только в «Уточнениях по полям». */
			function textDefaultFormat() {
				ensureTextOptions();
				if (genOptions.value.text.format !== 'html') {
					genOptions.value.text.format = 'html';
				}
				return 'html';
			}

			function textFieldFormat(code) {
				ensureTextOptions();
				const row = (genOptions.value.text.by_code || {})[code] || {};
				if (row.format === 'text' || row.format === 'html') return row.format;
				return textDefaultFormat();
			}

			/** Формат поля по сохранённым опциям задания (шаг 3), иначе из формы. */
			function jobTextFieldFormat(code) {
				const jobText =
					(job.value &&
						job.value.targets &&
						job.value.targets.options &&
						job.value.targets.options.text) ||
					null;
				if (jobText) {
					const def = jobText.format === 'text' ? 'text' : 'html';
					const row = (jobText.by_code && jobText.by_code[code]) || {};
					if (row.format === 'text' || row.format === 'html') return row.format;
					return def;
				}
				return textFieldFormat(code);
			}

			/** Вкладка редактора «Стало»: HTML → visual, text → source (Код). */
			function htmlEditorPreferredMode(code) {
				return jobTextFieldFormat(code) === 'html' ? 'visual' : 'source';
			}

			function textFieldHasCustomFormat(code) {
				ensureTextOptions();
				const row = (genOptions.value.text.by_code || {})[code] || {};
				return row.format === 'text' || row.format === 'html';
			}

			function setTextDefaultFormat(format) {
				ensureTextOptions();
				genOptions.value.text = Object.assign({}, genOptions.value.text, {
					format: format === 'text' ? 'text' : 'html',
				});
			}

			function setTextFieldFormat(code, format) {
				ensureTextOptions();
				const byCode = Object.assign({}, genOptions.value.text.by_code || {});
				const fmt = format === 'text' ? 'text' : 'html';
				if (fmt === textDefaultFormat()) {
					delete byCode[code];
				} else {
					byCode[code] = { format: fmt };
				}
				genOptions.value.text = Object.assign({}, genOptions.value.text, { by_code: byCode });
			}

			const hasPreviewPictureTarget = computed(() =>
				genImageCodes.value.indexOf('PREVIEW_PICTURE') >= 0
			);
			const hasDetailPictureTarget = computed(() =>
				genImageCodes.value.indexOf('DETAIL_PICTURE') >= 0
			);
			const previewFromDetailActive = computed(
				() => !!(picturePolicy.value && picturePolicy.value.preview_from_detail)
			);
			const previewPictureConflict = computed(() => {
				if (!previewFromDetailActive.value || !hasPreviewPictureTarget.value) {
					return null;
				}
				const updateWith = !!(picturePolicy.value && picturePolicy.value.update_with_detail);
				if (hasDetailPictureTarget.value) {
					return {
						level: 'warn',
						title: 'Конфликт картинок анонса и детальной',
						text: updateWith
							? 'В этом инфоблоке картинка анонса создаётся и обновляется из детальной. Если генерировать обе, при применении анонс от ИИ будет заменён уменьшенной детальной — лишний расход.'
							: 'В этом инфоблоке картинка анонса может создаваться из детальной. Обычно достаточно генерировать только детальную — анонс появится при сохранении.',
						suggestDropPreview: true,
					};
				}
				return {
					level: 'info',
					title: 'Анонс из детальной картинки',
					text: 'В настройках инфоблока включено создание картинки анонса из детальной. Если генерируете только анонс — ок. Если позже примените новую детальную, анонс может быть пересобран Битрикс.',
					suggestDropPreview: false,
				};
			});

			const perFieldPromptCount = computed(() => {
				const map = (genOptions.value.prompts && genOptions.value.prompts.by_code) || {};
				let n = 0;
				selectedTargets.value.forEach((t) => {
					if (map[t.code] && String(map[t.code]).trim()) n++;
				});
				return n;
			});

			const filteredTemplates = computed(() => {
				const q = String(templateQuery.value || '')
					.trim()
					.toLowerCase();
				const list = templates.value || [];
				if (!q) return list;
				return list.filter((t) => {
					const hay = (
						(t.name || '') +
						' ' +
						(t.purpose || '') +
						' ' +
						((t.tags || []).join(' '))
					).toLowerCase();
					return hay.indexOf(q) !== -1;
				});
			});

			const imageOptsSummary = computed(() => {
				const img = genOptions.value.images || {};
				const qualityLabels = { low: 'низкое', medium: 'среднее', high: 'высокое' };
				const parts = [
					'по умолч. ' + (img.width || 1024) + '×' + (img.height || 1024) + 'px',
					'качество ' + (qualityLabels[img.quality] || 'среднее'),
					img.check_realism ? 'проверка реалистичности' : 'без проверки',
				];
				const overrides = Object.keys(img.by_code || {}).filter((code) => {
					const row = img.by_code[code] || {};
					return !!(row.width || row.height);
				}).length;
				if (overrides) {
					parts.push('свой размер: ' + overrides);
				}
				return parts.join(' · ');
			});

			const pickerFiltered = computed(() => {
				const q = String(fieldPickerQuery.value || '')
					.trim()
					.toLowerCase();
				const items = fieldCatalog.value || [];
				if (!q) return items;
				return items.filter((it) => {
					const hay = (it.name + ' ' + it.code).toLowerCase();
					return hay.indexOf(q) !== -1;
				});
			});
			const pickerFields = computed(() =>
				pickerFiltered.value.filter((i) => i.group === 'field')
			);
			const pickerProperties = computed(() =>
				pickerFiltered.value.filter((i) => i.group === 'property')
			);
			const pickerImages = computed(() =>
				pickerFiltered.value.filter((i) => i.group === 'image')
			);
			const pickerSeo = computed(() =>
				pickerFiltered.value.filter((i) => i.group === 'seo')
			);

			const jobTargetsSummary = computed(() => {
				const t = (job.value && job.value.targets) || {};
				const parts = [];
				(t.fields || []).forEach((c) => parts.push(c));
				(t.properties || []).forEach((c) => parts.push(c));
				(t.images || []).forEach((c) => parts.push(c));
				(t.seo || []).forEach((c) => parts.push(c));
				return parts;
			});

			const varsCatalog = computed(() => {
				const fromCatalog = (fieldCatalog.value || [])
					.map((item) => {
						const group = String(item.group || '');
						const code = String(item.code || '');
						if (!code) return null;
						// В UI «Вставить переменную» текстовый контекст:
						// поля, свойства и SEO. Изображения — цели генерации, не плейсхолдеры.
						let token = '';
						if (group === 'field') {
							token = '{{field:' + code + '}}';
						} else if (group === 'property') {
							token = '{{property:' + code + '}}';
						} else if (group === 'seo') {
							token = '{{seo:' + code + '}}';
						} else {
							return null;
						}
						return {
							token: token,
							label: item.name || code,
							group: group,
							code: code,
						};
					})
					.filter(Boolean);
				if (fromCatalog.length) {
					return fromCatalog;
				}
				return (placeholders.value || []).filter(
					(p) => p && (p.group === 'field' || p.group === 'property' || p.group === 'seo')
				);
			});
			const filteredVars = computed(() => {
				const q = String(varsQuery.value || '')
					.trim()
					.toLowerCase();
				const list = varsCatalog.value || [];
				if (!q) return list;
				return list.filter((p) => {
					const hay = (
						(p.label || '') +
						' ' +
						(p.code || '') +
						' ' +
						(p.token || '')
					).toLowerCase();
					return hay.indexOf(q) !== -1;
				});
			});
			const varsFields = computed(() =>
				filteredVars.value.filter((p) => p.group === 'field')
			);
			const varsSeo = computed(() =>
				filteredVars.value.filter((p) => p.group === 'seo')
			);
			const varsProperties = computed(() =>
				filteredVars.value.filter((p) => p.group === 'property')
			);

			const filteredReviewItems = computed(() => {
				const f = reviewFilter.value;
				if (f === 'all') return items.value || [];
				return (items.value || []).filter((i) => {
					const st = i.status === 'rejected' ? 'skipped' : i.status;
					return st === f;
				});
			});

			const reviewSelectedCount = computed(
				() =>
					(items.value || []).filter(
						(i) => i.status === 'ready' && reviewSelected.value[i.id]
					).length
			);

			const reviewAllChecked = computed(() => {
				const list = filteredReviewItems.value.filter((i) => i.status !== 'applied');
				return list.length > 0 && list.every((i) => reviewSelected.value[i.id]);
			});

			const queuePct = computed(() => {
				const t = progress.value.pending + progress.value.ready + progress.value.applied +
					progress.value.rejected + progress.value.skipped + progress.value.error;
				if (!t) return 0;
				return Math.round(((t - progress.value.pending) / t) * 100);
			});

			function applyDefaultsFromCatalog(defaults) {
				const def = defaults || {};
				const want = {};
				(def.fields || []).forEach((c) => {
					want[c] = true;
				});
				(def.properties || []).forEach((c) => {
					want[c] = true;
				});
				(def.images || []).forEach((c) => {
					want[c] = true;
				});
				const next = [];
				(fieldCatalog.value || []).forEach((item) => {
					if (want[item.code]) {
						next.push({
							code: item.code,
							group: item.group,
							name: item.name,
							data_type: item.data_type || '',
							type_label: item.type_label || '',
						});
					}
				});
				selectedTargets.value = next;
			}

			async function loadFieldCatalog(force) {
				if (!iblockId.value) return;
				const catalogKey = iblockId.value + ':' + entityType.value;
				if (!force && fieldCatalogIblock.value === catalogKey && fieldCatalog.value.length) {
					return;
				}
				const data = await api(ajaxUrl, sessid.value, 'fields', {
					iblock_id: iblockId.value,
					entity_type: entityType.value,
				});
				fieldCatalog.value = data.items || [];
				fieldCatalogIblock.value = catalogKey;
				picturePolicy.value = Object.assign(
					{
						preview_from_detail: false,
						update_with_detail: false,
						delete_with_detail: false,
						scale: false,
						width: 0,
						height: 0,
					},
					data.picture_policy || {}
				);
				// Do not auto-fill targets or overwrite genOptions — operator chooses fields explicitly.
			}

			function mergeGenOptions(cur, d) {
				const promptsIn = (d && d.prompts) || {};
				return {
					tone: (d && d.tone) || cur.tone,
					lang: (d && d.lang) || cur.lang,
					only_empty: !d || d.only_empty !== false,
					web_search: false,
					max_preview_chars: '',
					model_preset: (d && d.model_preset) || cur.model_preset || 'low',
					expert_models: !!(d && d.expert_models),
					model_text: (d && d.model_text) || cur.model_text || 'gpt-4o-mini',
					model_image: (d && d.model_image) || cur.model_image || 'gpt-image-1-mini',
					prompts: {
						text: promptsIn.text || '',
						properties: promptsIn.properties || '',
						images: promptsIn.images || '',
						by_code: Object.assign({}, cur.prompts.by_code || {}, promptsIn.by_code || {}),
					},
					text: Object.assign(
						{ format: 'html', by_code: {} },
						cur.text || {},
						(d && d.text) || {},
						{
							by_code: Object.assign(
								{},
								(cur.text && cur.text.by_code) || {},
								(d && d.text && d.text.by_code) || {}
							),
						}
					),
					properties: Object.assign(
						{ create_new: false, by_code: {} },
						cur.properties || {},
						(d && d.properties) || {},
						{
							by_code: Object.assign(
								{},
								(cur.properties && cur.properties.by_code) || {},
								(d && d.properties && d.properties.by_code) || {}
							),
						}
					),
					images: Object.assign({}, cur.images || {}, (d && d.images) || {}, {
						modes: Object.assign(
							{},
							(cur.images && cur.images.modes) || {},
							(d && d.images && d.images.modes) || {}
						),
						by_code: Object.assign(
							{},
							(cur.images && cur.images.by_code) || {},
							(d && d.images && d.images.by_code) || {}
						),
					}),
				};
			}

			function applyConfigDefaults(cfg) {
				if (cfg && cfg.wallet) {
					wallet.value = Object.assign({}, wallet.value, cfg.wallet);
				}
				if (cfg && Array.isArray(cfg.presets) && cfg.presets.length) {
					modelPresets.value = cfg.presets;
				}
				if (cfg && cfg.tariffs) {
					modelTariffs.value = cfg.tariffs;
				}
				if (cfg && cfg.limits) {
					promptLimits.value = Object.assign({}, promptLimits.value, cfg.limits);
				}
				if (cfg && cfg.models) {
					aiModels.value = cfg.models;
				}
				if (cfg && cfg.default_options) {
					genOptions.value = mergeGenOptions(defaultGenOptions(), cfg.default_options);
				}
				if (!genOptions.value.expert_models && genOptions.value.model_preset && genOptions.value.model_preset !== 'expert') {
					applyModelPreset(genOptions.value.model_preset);
				} else {
					ensureSelectedModelsInList();
				}
			}

			function ensureByCodeMap() {
				if (!genOptions.value.prompts) {
					genOptions.value.prompts = { text: '', properties: '', images: '', by_code: {} };
				}
				if (!genOptions.value.prompts.by_code) {
					genOptions.value.prompts.by_code = {};
				}
			}

			function toggleFieldPrompt(code) {
				const next = Object.assign({}, fieldPromptOpen.value);
				next[code] = !next[code];
				fieldPromptOpen.value = next;
			}

			function setFieldPrompt(code, value) {
				ensureByCodeMap();
				const map = Object.assign({}, genOptions.value.prompts.by_code);
				map[code] = value;
				genOptions.value.prompts.by_code = map;
			}

			function ensureImageOptions() {
				if (!genOptions.value.images) {
					genOptions.value.images = {
						width: 1024,
						height: 1024,
						check_realism: false,
						background: 'default',
						quality: 'medium',
						modes: {},
						by_code: {},
					};
				}
				if (!genOptions.value.images.modes) {
					genOptions.value.images.modes = {};
				}
				if (!genOptions.value.images.by_code) {
					genOptions.value.images.by_code = {};
				}
				if (['low', 'medium', 'high'].indexOf(genOptions.value.images.quality) < 0) {
					genOptions.value.images.quality = 'medium';
				}
			}

			function imageFieldMode(code) {
				const modes = (genOptions.value.images && genOptions.value.images.modes) || {};
				return modes[code] === 'edit' ? 'edit' : 'new';
			}

			function setImageFieldMode(code, mode) {
				ensureImageOptions();
				const modes = Object.assign({}, genOptions.value.images.modes || {});
				modes[code] = mode === 'edit' ? 'edit' : 'new';
				genOptions.value.images = Object.assign({}, genOptions.value.images, { modes: modes });
				scheduleScopePreview();
			}

			function imageFieldSize(code) {
				const row = ((genOptions.value.images && genOptions.value.images.by_code) || {})[code] || {};
				return {
					width: row.width || '',
					height: row.height || '',
				};
			}

			function imageFieldHasCustomSize(code) {
				const row = imageFieldSize(code);
				return !!(row.width || row.height);
			}

			function imageFieldSizeLabel(code) {
				const row = imageFieldSize(code);
				const def = genOptions.value.images || {};
				const w = row.width || def.width || 1024;
				const h = row.height || def.height || 1024;
				return w + '×' + h + 'px';
			}

			function setImageFieldSize(code, key, value) {
				ensureImageOptions();
				const byCode = Object.assign({}, genOptions.value.images.by_code || {});
				const cur = Object.assign({}, byCode[code] || {});
				const num = parseInt(value, 10);
				if (!value && value !== 0) {
					delete cur[key];
				} else if (num > 0) {
					// Soft upper bound only — oversize vs model max is shown as a warning, clamped at launch.
					cur[key] = Math.max(64, Math.min(4096, num));
				} else {
					delete cur[key];
				}
				if (cur.width || cur.height) {
					byCode[code] = cur;
				} else {
					delete byCode[code];
				}
				genOptions.value.images = Object.assign({}, genOptions.value.images, { by_code: byCode });
			}

			async function loadPromptTemplates() {
				const data = await api(ajaxUrl, sessid.value, 'prompt_templates', {
					iblock_id: iblockId.value || '',
				});
				templates.value = data.templates || [];
				placeholders.value = data.placeholders || [];
			}

			function promptBodyForTarget(target) {
				const t = target || 'brief';
				const prompts = (genOptions.value && genOptions.value.prompts) || {};
				if (t === 'brief') return String(genPrompt.value || '');
				if (t === 'text') return String(prompts.text || '');
				if (t === 'properties') return String(prompts.properties || '');
				if (t === 'images') return String(prompts.images || '');
				if (String(t).indexOf('field:') === 0) {
					const code = String(t).slice(6);
					return String((prompts.by_code || {})[code] || '');
				}
				return '';
			}

			function setPromptBodyForTarget(target, body) {
				const t = target || 'brief';
				if (t === 'brief') {
					genPrompt.value = body;
					return;
				}
				if (t === 'text') {
					genOptions.value.prompts.text = body;
					return;
				}
				if (t === 'properties') {
					genOptions.value.prompts.properties = body;
					return;
				}
				if (t === 'images') {
					genOptions.value.prompts.images = body;
					return;
				}
				if (String(t).indexOf('field:') === 0) {
					setFieldPrompt(String(t).slice(6), body);
				}
			}

			function mergePromptBody(cur, body, mode) {
				cur = String(cur || '');
				body = String(body || '');
				if (!body) return cur;
				if (mode === 'replace' || !cur.trim()) return body;
				return cur.replace(/\s*$/, '') + '\n\n' + body;
			}

			function templateTargetLabel(target) {
				const t = target || 'brief';
				if (t === 'brief') return 'общий бриф';
				if (t === 'text') return 'уточнение для текста';
				if (t === 'properties') return 'уточнение для свойств';
				if (t === 'images') return 'уточнение для изображений';
				if (String(t).indexOf('field:') === 0) {
					const code = String(t).slice(6);
					return 'уточнение для «' + (fieldLabel(code, fieldCatalog.value) || code) + '»';
				}
				return 'промпт';
			}

			async function openTemplates(target) {
				if (target) markPromptTarget(target);
				templateApplyTarget.value = lastPromptTarget.value || target || 'brief';
				templateQuery.value = '';
				try {
					await loadPromptTemplates();
					templatesOpen.value = true;
				} catch (e) {
					step2Error.value = e.message;
				}
			}

			function closeTemplates() {
				templatesOpen.value = false;
			}

			function applyTemplate(tpl, mode) {
				const body = (tpl && tpl.body) || '';
				if (!body) return;
				const target = templateApplyTarget.value || lastPromptTarget.value || 'brief';
				const next = mergePromptBody(promptBodyForTarget(target), body, mode);
				setPromptBodyForTarget(target, next);
				templatesOpen.value = false;
				scheduleScopePreview();
			}

			function markPromptTarget(target, evt) {
				lastPromptTarget.value = target || 'brief';
				if (evt && evt.target && typeof evt.target.selectionStart === 'number') {
					lastPromptEl.value = evt.target;
					lastPromptElTarget.value = lastPromptTarget.value;
				}
			}

			async function openVarsPopup(target, evt) {
				if (target) markPromptTarget(target, evt);
				varsQuery.value = '';
				try {
					if (!fieldCatalog.value.length) {
						await loadFieldCatalog(false);
					}
					if (!placeholders.value.length) {
						await loadPromptTemplates();
					}
				} catch (e) {
					/* каталог уже мог быть загружен — попап всё равно откроем */
				}
				promptVarsOpen.value = true;
			}

			function closeVarsPopup() {
				promptVarsOpen.value = false;
			}

			function insertInto(cur, token, el) {
				cur = String(cur || '');
				if (el && typeof el.selectionStart === 'number') {
					const start = el.selectionStart;
					const end = el.selectionEnd;
					return cur.slice(0, start) + token + cur.slice(end);
				}
				const sep = cur && !/\s$/.test(cur) ? ' ' : '';
				return cur + sep + token;
			}

			function insertPlaceholder(token) {
				const target = lastPromptTarget.value || 'brief';
				const el =
					lastPromptElTarget.value === target ? lastPromptEl.value : null;
				if (target === 'brief') {
					genPrompt.value = insertInto(genPrompt.value, token, el);
				} else if (target === 'text') {
					genOptions.value.prompts.text = insertInto(
						genOptions.value.prompts.text,
						token,
						el
					);
				} else if (target === 'properties') {
					genOptions.value.prompts.properties = insertInto(
						genOptions.value.prompts.properties,
						token,
						el
					);
				} else if (target === 'images') {
					genOptions.value.prompts.images = insertInto(
						genOptions.value.prompts.images,
						token,
						el
					);
				} else if (String(target).indexOf('field:') === 0) {
					const code = String(target).slice(6);
					const cur = (genOptions.value.prompts.by_code || {})[code] || '';
					setFieldPrompt(code, insertInto(cur, token, el));
				}
				promptVarsOpen.value = false;
				scheduleScopePreview();
			}

			function openSaveTemplate(target) {
				if (target) markPromptTarget(target);
				templateSaveTarget.value = lastPromptTarget.value || target || 'brief';
				templateSaveName.value = '';
				templateSavePurpose.value = '';
				templateSaveTags.value = '';
				templateSaveOpen.value = true;
			}

			async function saveCurrentAsTemplate() {
				const target = templateSaveTarget.value || 'brief';
				const body = String(promptBodyForTarget(target) || '').trim();
				const name = String(templateSaveName.value || '').trim();
				if (!body) {
					step2Error.value = 'Сначала заполните ' + templateTargetLabel(target);
					templateSaveOpen.value = false;
					return;
				}
				if (!name) {
					step2Error.value = 'Укажите название шаблона';
					return;
				}
				loading.value = true;
				step2Error.value = '';
				try {
					const tags = String(templateSaveTags.value || '')
						.split(/[,;]+/)
						.map((t) => t.trim())
						.filter(Boolean);
					await api(
						ajaxUrl,
						sessid.value,
						'prompt_template_save',
						{
							name: name,
							purpose: templateSavePurpose.value || '',
							tags: tags,
							body: body,
						},
						'POST'
					);
					templateSaveOpen.value = false;
					await loadPromptTemplates();
					info.value = 'Шаблон сохранён: ' + name;
				} catch (e) {
					step2Error.value = e.message;
				} finally {
					loading.value = false;
				}
			}

			async function deleteTemplate(tpl) {
				if (!tpl || !tpl.id || tpl.builtin) return;
				if (!window.confirm('Удалить шаблон «' + tpl.name + '»?')) return;
				try {
					await api(
						ajaxUrl,
						sessid.value,
						'prompt_template_delete',
						{ id: tpl.id },
						'POST'
					);
					await loadPromptTemplates();
				} catch (e) {
					step2Error.value = e.message;
				}
			}

			function removeTarget(code) {
				selectedTargets.value = selectedTargets.value.filter((t) => t.code !== code);
			}

			function dropPreviewPictureTarget() {
				removeTarget('PREVIEW_PICTURE');
			}

			function openFieldPicker() {
				const draft = {};
				(fieldCatalog.value || []).forEach((item) => {
					draft[item.code] = false;
				});
				selectedTargets.value.forEach((t) => {
					draft[t.code] = true;
				});
				fieldPickerDraft.value = draft;
				fieldPickerQuery.value = '';
				fieldPickerOpen.value = true;
			}

			function closeFieldPicker() {
				fieldPickerOpen.value = false;
			}

			function togglePickerGroup(group, on) {
				const draft = Object.assign({}, fieldPickerDraft.value);
				(fieldCatalog.value || []).forEach((item) => {
					if (item.group === group && item.enabled !== false) {
						draft[item.code] = !!on;
					}
				});
				fieldPickerDraft.value = draft;
			}

			function applyFieldPicker() {
				const next = [];
				(fieldCatalog.value || []).forEach((item) => {
					if (fieldPickerDraft.value[item.code]) {
						next.push({
							code: item.code,
							group: item.group,
							name: item.name,
							data_type: item.data_type || '',
							type_label: item.type_label || '',
						});
					}
				});
				selectedTargets.value = next;
				fieldPickerOpen.value = false;
			}

			async function loadSources() {
				const data = await api(ajaxUrl, sessid.value, 'sources');
				sources.value = data.sources || [];
				if (!iblockId.value && sources.value.length) {
					iblockId.value = sources.value[0].id;
				}
			}

			const sectionTree = computed(() => buildSectionTree(sections.value));

			async function loadSections() {
				if (!iblockId.value) return;
				const data = await api(ajaxUrl, sessid.value, 'sections', {
					iblock_id: iblockId.value,
				});
				sections.value = data.sections || [];
				const expanded = {};
				// Tree stays collapsed by default; open only the path to the current section.
				if (sectionId.value > 0) {
					collectPathIds(sections.value, sectionId.value).forEach((id) => {
						expanded[id] = true;
					});
				}
				sectionExpanded.value = expanded;
			}

			function toggleSectionExpand(id) {
				const next = Object.assign({}, sectionExpanded.value);
				next[id] = !next[id];
				sectionExpanded.value = next;
			}

			function selectSection(id) {
				sectionId.value = id;
				page.value = 1;
				if (id > 0) {
					const next = Object.assign({}, sectionExpanded.value);
					next[id] = true;
					sectionExpanded.value = next;
				}
				loadPickerList();
			}

			async function loadProducts() {
				return loadPickerList();
			}

			async function loadPickerList(opts) {
				if (!iblockId.value) return;
				const silent = !!(opts && opts.silent);
				// Не трогаем глобальный loading вне пикера / при silent-preload.
				const showLoading = !silent && view.value === 'picker';
				if (showLoading) loading.value = true;
				error.value = '';
				try {
					const action = isSectionsMode.value ? 'section_list' : 'products';
					const payload = {
						iblock_id: iblockId.value,
						section_id: sectionId.value || '',
						page: page.value,
						page_size: pageSize.value,
						q: q.value,
						filters: productFilterPayload(),
					};
					if (!isSectionsMode.value) {
						payload.columns = productColumnsPayload();
						payload.include_subsections = includeSubsections.value ? 'Y' : 'N';
					} else {
						payload.columns = productColumnsPayload();
					}
					const data = await api(ajaxUrl, sessid.value, action, payload, 'POST');
					products.value = (data.data && data.data.items) || [];
					total.value = (data.data && data.data.total) || 0;
					syncSelectAllPage();
				} catch (e) {
					error.value = e.message;
				} finally {
					if (showLoading) loading.value = false;
				}
			}

			const pickerReady = ref(false);
			let pickerReadyPromise = null;

			/** Каталог/разделы/товары нужны только в пикере — не блокируем список заданий. */
			async function ensurePickerReady() {
				if (pickerReady.value) return;
				if (!iblockId.value && sources.value.length) {
					iblockId.value = sources.value[0].id;
				}
				if (!iblockId.value) return;
				if (pickerReadyPromise) {
					await pickerReadyPromise;
					return;
				}
				const showLoading = view.value === 'picker';
				pickerReadyPromise = (async () => {
					if (showLoading) loading.value = true;
					try {
						loadListColumnsFromStorage(iblockId.value);
						try {
							await loadFieldCatalog(true);
						} catch (e) {
							/* non-fatal */
						}
						await loadSections();
						await loadPickerList({ silent: true });
						pickerReady.value = true;
					} finally {
						if (showLoading) loading.value = false;
						pickerReadyPromise = null;
					}
				})();
				await pickerReadyPromise;
			}

			/** Children map parent_id -> id[] from flat sections tree. */
			function sectionChildrenMap() {
				const byParent = {};
				(sections.value || []).forEach((s) => {
					const id = parseInt(s.id, 10) || 0;
					if (!id) return;
					const pid = parseInt(s.parent_id, 10) || 0;
					if (!byParent[pid]) byParent[pid] = [];
					byParent[pid].push(id);
				});
				return byParent;
			}

			/** sectionId + all descendants (BFS). rootId=0 → all sections. */
			function collectSectionSubtreeIds(rootId) {
				const byParent = sectionChildrenMap();
				const root = parseInt(rootId, 10) || 0;
				const out = [];
				const seen = {};
				const queue = root > 0 ? [root] : (byParent[0] || []).slice();
				while (queue.length) {
					const id = queue.shift();
					if (!id || seen[id]) continue;
					seen[id] = true;
					out.push(id);
					(byParent[id] || []).forEach((cid) => {
						if (!seen[cid]) queue.push(cid);
					});
				}
				return out;
			}

			function normalizeIdList(ids) {
				const out = [];
				const seen = {};
				(ids || []).forEach((id) => {
					const n = parseInt(id, 10) || 0;
					if (n > 0 && !seen[n]) {
						seen[n] = true;
						out.push(n);
					}
				});
				return out;
			}

			function isSelected(id) {
				return selectedSet.value.has(parseInt(id, 10) || 0);
			}

			function toggleSelected(id, on) {
				const n = parseInt(id, 10) || 0;
				if (n <= 0) return;
				const set = new Set(selected.value);
				if (on) {
					if (!set.has(n) && set.size >= selectMaxLimit()) {
						info.value =
							'Лимит задания: не больше ' + selectMaxLimit() + ' ' + selectLimitNoun();
						return;
					}
					set.add(n);
				} else {
					set.delete(n);
				}
				selected.value = Array.from(set);
				syncSelectAllPage();
			}

			function syncSelectAllPage() {
				selectAllPage.value =
					products.value.length > 0 &&
					products.value.every((p) => selectedSet.value.has(p.id));
			}

			function mergeSelectedIds(ids) {
				const set = new Set(selected.value);
				const lim = selectMaxLimit();
				let capped = false;
				normalizeIdList(ids).forEach((id) => {
					if (set.has(id)) return;
					if (set.size >= lim) {
						capped = true;
						return;
					}
					set.add(id);
				});
				selected.value = Array.from(set);
				if (capped) {
					info.value =
						'Лимит задания: не больше ' + lim + ' ' + selectLimitNoun();
				}
				syncSelectAllPage();
			}

			function replaceSelectedIds(ids) {
				selected.value = clampIdsToSelectMax(ids, true);
				syncSelectAllPage();
			}

			/** Current left-nav context: all sections OR sectionId + descendants. */
			function selectEntireSectionTree() {
				if (!iblockId.value) return;
				const root = sectionId.value || 0;
				const ids = collectSectionSubtreeIds(root);
				const before = ids.length;
				replaceSelectedIds(ids);
				const taken = selected.value.length;
				if (before <= selectMaxLimit()) {
					info.value =
						root > 0
							? 'Выбрано дерево раздела: ' + taken
							: 'Выбраны все разделы: ' + taken;
				}
			}

			function clearSelection() {
				selected.value = [];
				selectAllPage.value = false;
				info.value = 'Выбор снят';
			}

			function clampImageDefaultSize() {
				ensureImageOptions();
				const img = Object.assign({}, genOptions.value.images || {});
				let w = parseInt(img.width, 10) || 1024;
				let h = parseInt(img.height, 10) || 1024;
				// Keep oversize values so the warning stays visible; backend clamps at launch.
				w = Math.max(64, Math.min(4096, w));
				h = Math.max(64, Math.min(4096, h));
				genOptions.value.images = Object.assign({}, img, { width: w, height: h });
			}

			async function openAiRequestPreview() {
				const ids = resolveSelectedIds();
				if (!ids.length) {
					error.value = isSectionsMode.value
						? 'Выберите хотя бы один раздел'
						: 'Выберите хотя бы один элемент';
					return;
				}
				if (!genHasAny.value) {
					error.value = 'Сначала выберите поля';
					return;
				}
				aiRequestPreviewLoading.value = true;
				aiRequestPreviewOpen.value = true;
				aiRequestPreview.value = null;
				error.value = '';
				try {
					const data = await api(
						ajaxUrl,
						sessid.value,
						'preview_ai_request',
						{
							iblock_id: iblockId.value,
							element_id: ids[0],
							entity_type: entityType.value,
							title: genTitle.value,
							prompt: genPrompt.value,
							fields: genFieldCodes.value,
							properties: genPropertyCodes.value,
							images: genImageCodes.value,
							seo: genSeoCodes.value,
							options: collectJobOptions(),
						},
						'POST'
					);
					aiRequestPreview.value = data.preview || null;
				} catch (e) {
					error.value = e.message;
					aiRequestPreviewOpen.value = false;
				} finally {
					aiRequestPreviewLoading.value = false;
				}
			}

			function closeAiRequestPreview() {
				aiRequestPreviewOpen.value = false;
			}

			function formatAiRequestPreview() {
				const p = aiRequestPreview.value;
				if (!p) return '';
				return JSON.stringify(p, null, 2);
			}

			function toggleAllPage() {
				const on = selectAllPage.value;
				const set = new Set(selected.value);
				const lim = selectMaxLimit();
				let capped = false;
				products.value.forEach((p) => {
					const id = parseInt(p.id, 10) || 0;
					if (id <= 0) return;
					if (on) {
						if (set.has(id)) return;
						if (set.size >= lim) {
							capped = true;
							return;
						}
						set.add(id);
					} else {
						set.delete(id);
					}
				});
				selected.value = Array.from(set);
				if (capped) {
					info.value =
						'Лимит задания: не больше ' + lim + ' ' + selectLimitNoun();
					syncSelectAllPage();
				}
			}

			async function selectAllByFilter() {
				if (!iblockId.value) return;
				if (isSectionsMode.value) {
					return selectAllSectionsOnLevel();
				}
				selectingAllLoading.value = true;
				loading.value = true;
				error.value = '';
				info.value = '';
				try {
					const lim = selectMaxLimit();
					const data = await api(
						ajaxUrl,
						sessid.value,
						'product_ids',
						{
							iblock_id: iblockId.value,
							section_id: sectionId.value || '',
							page: 1,
							page_size: lim,
							q: q.value,
							filters: productFilterPayload(),
							include_subsections: includeSubsections.value ? 'Y' : 'N',
						},
						'POST'
					);
					const ids = ((data.data && data.data.ids) || []).map((id) => parseInt(id, 10)).filter((id) => id > 0);
					replaceSelectedIds(ids);
					const n = ids.length;
					const capped = !!(data.data && data.data.capped) || n >= lim;
					info.value =
						'Выбрано по фильтру: ' + n +
						(capped ? ' (лимит задания ' + lim + ')' : '');
				} catch (e) {
					error.value = e.message;
				} finally {
					selectingAllLoading.value = false;
					loading.value = false;
				}
			}

			/** Sections on current nav level matching search/filter (same idea as elements «по фильтру»). */
			async function selectAllSectionsOnLevel() {
				if (!iblockId.value) return;
				selectingAllLoading.value = true;
				loading.value = true;
				error.value = '';
				info.value = '';
				try {
					const lim = selectMaxLimit();
					const data = await api(
						ajaxUrl,
						sessid.value,
						'section_ids',
						{
							iblock_id: iblockId.value,
							section_id: sectionId.value || '',
							page: 1,
							page_size: lim,
							q: q.value,
							filters: productFilterPayload(),
						},
						'POST'
					);
					const ids = ((data.data && data.data.ids) || []).map((id) => parseInt(id, 10)).filter((id) => id > 0);
					replaceSelectedIds(ids);
					const n = ids.length;
					const capped = !!(data.data && data.data.capped) || n >= lim;
					info.value =
						'Выбрано по фильтру: ' + n +
						(capped ? ' (лимит задания ' + lim + ')' : '');
				} catch (e) {
					error.value = e.message;
				} finally {
					selectingAllLoading.value = false;
					loading.value = false;
				}
			}

			function resolveSelectedIds() {
				let ids = selectedIds.value.slice();
				if (!ids.length && bootIds.length) {
					ids = bootIds.slice();
				}
				return ids;
			}

			function nextJobNumber() {
				let maxId = 0;
				(jobsList.value || []).forEach((row) => {
					const id = parseInt(row && row.id, 10) || 0;
					if (id > maxId) maxId = id;
				});
				return maxId + 1;
			}

			function suggestJobTitle() {
				return 'Задание №' + nextJobNumber();
			}

			let scopePreviewTimer = null;

			async function refreshScopePreview() {
				const ids = resolveSelectedIds();
				if (!ids.length) {
					scopePreviewLoading.value = false;
					scopePreview.value = {
						selected: 0,
						included_count: 0,
						excluded_count: 0,
						work_text_count: 0,
						work_image_count: 0,
						excluded: [],
						estimate: null,
					};
					return;
				}
				if (!genHasAny.value) {
					// Without targets we cannot classify; show selection only.
					scopePreviewLoading.value = false;
					scopePreview.value = {
						selected: ids.length,
						included_count: 0,
						excluded_count: 0,
						work_text_count: 0,
						work_image_count: 0,
						excluded: [],
						estimate: null,
					};
					return;
				}
				scopePreviewLoading.value = true;
				try {
					const data = await api(
						ajaxUrl,
						sessid.value,
						'preview_scope',
						{
							iblock_id: iblockId.value,
							entity_type: entityType.value,
							selection_mode: 'ids',
							ids: ids,
							title: genTitle.value,
							prompt: genPrompt.value,
							fields: genFieldCodes.value,
							properties: genPropertyCodes.value,
							images: genImageCodes.value,
							seo: genSeoCodes.value,
							options: collectJobOptions(),
						},
						'POST'
					);
					scopePreview.value = {
						selected: data.selected || ids.length,
						included_count: data.included_count || 0,
						excluded_count: data.excluded_count || 0,
						work_text_count: data.work_text_count || 0,
						work_image_count: data.work_image_count || 0,
						excluded: data.excluded || [],
						estimate: data.estimate || null,
					};
				} catch (e) {
					/* non-fatal — keep last known preview */
					console.warn('preview_scope', e);
				} finally {
					scopePreviewLoading.value = false;
				}
			}

			async function flushScopePreview() {
				if (scopePreviewTimer) {
					clearTimeout(scopePreviewTimer);
					scopePreviewTimer = null;
				}
				await refreshScopePreview();
			}

			/** Перед запуском/пробой: актуальный прогноз с текущим брифом; false — старт отменён. */
			async function ensureEstimateBeforeStart() {
				await flushScopePreview();
				const preview = scopePreview.value || {};
				const est = preview.estimate || null;
				if (genOptions.value.only_empty && !(preview.included_count > 0)) {
					step2Error.value = isSectionsMode.value
						? 'Нет разделов с пустыми полями для обработки'
						: 'Нет элементов с пустыми полями для обработки';
					return false;
				}
				if (est && est.error) {
					step2Error.value = String(est.error);
					return false;
				}
				if (est && est.sufficient_balance === false) {
					const available =
						est.available_rub != null ? est.available_rub : wallet.value.available;
					step2Error.value =
						'Недостаточно средств (доступно ' + formatRub(available) + ')';
					return false;
				}
				return true;
			}

			async function openStep2() {
				const ids = resolveSelectedIds();
				if (!ids.length) {
					error.value = isSectionsMode.value ? 'Выберите хотя бы один раздел' : 'Выберите хотя бы один элемент';
					return;
				}
				if (!selectedIds.value.length && ids.length) {
					replaceSelectedIds(ids);
				}
				error.value = '';
				step2Error.value = '';
				loading.value = true;
				try {
					await loadFieldCatalog(false);
					ensureByCodeMap();
					if (!jobsList.value.length) {
						try {
							await loadJobs();
						} catch (e) {
							/* optional for title suggestion */
						}
					}
					if (!String(genTitle.value || '').trim()) {
						genTitle.value = suggestJobTitle();
					}
					try {
						await loadPromptTemplates();
					} catch (e) {
						/* templates optional at open */
					}
					await refreshScopePreview();
					view.value = 'setup';
				} catch (e) {
					error.value = e.message;
				} finally {
					loading.value = false;
				}
			}

			function closeStep2() {
				step2Error.value = '';
				fieldPickerOpen.value = false;
				templatesOpen.value = false;
				templateSaveOpen.value = false;
				promptVarsOpen.value = false;
				step2TestOpen.value = false;
				view.value = 'picker';
			}

			async function startNewJob() {
				editingJobId.value = 0;
				addingToJobId.value = 0;
				selected.value = [];
				selectedTargets.value = [];
				genTitle.value = '';
				genPrompt.value = '';
				genOptions.value = defaultGenOptions();
				scopePreview.value = {
					selected: 0,
					included_count: 0,
					excluded_count: 0,
					excluded: [],
				};
				job.value = null;
				items.value = [];
				isTestPreview.value = false;
				info.value = '';
				error.value = '';
				view.value = 'picker';
				try {
					await ensurePickerReady();
				} catch (e) {
					error.value = e.message;
				}
			}

			function beginAddElements() {
				if (!job.value || job.value.status !== 'draft') return;
				addingToJobId.value = job.value.id;
				selected.value = [];
				selectAllPage.value = false;
				info.value = isSectionsMode.value ? 'Отметьте разделы и нажмите «Добавить в задание».' : 'Отметьте элементы и нажмите «Добавить в задание».';
				error.value = '';
				view.value = 'picker';
			}

			async function confirmAddElements() {
				const jobId = addingToJobId.value;
				const ids = resolveSelectedIds();
				if (!jobId) {
					error.value = 'Нет черновика для добавления';
					return;
				}
				if (!ids.length) {
					error.value = isSectionsMode.value ? 'Выберите разделы для добавления' : 'Выберите элементы для добавления';
					return;
				}
				loading.value = true;
				error.value = '';
				try {
					await api(
						ajaxUrl,
						sessid.value,
						'add_elements',
						{
							job_id: jobId,
							selection_mode: 'ids',
							ids: ids,
						},
						'POST'
					);
					addingToJobId.value = 0;
					info.value = isSectionsMode.value
						? 'Разделы добавлены в черновик.'
						: 'Элементы добавлены в черновик.';
					await openDraftInWizard(jobId);
				} catch (e) {
					error.value = e.message;
				} finally {
					loading.value = false;
				}
			}

			function onStep2Keydown(e) {
				if (e.key !== 'Escape' || loading.value) return;
				if (imageLightbox.value && imageLightbox.value.open) {
					closeImageLightbox();
					return;
				}
				if (listColumnsOpen.value) {
					closeListColumns();
					return;
				}
				if (filterOpen.value) {
					closeFilterPanel();
					return;
				}
				if (promptVarsOpen.value) {
					closeVarsPopup();
					return;
				}
				if (templateSaveOpen.value) {
					templateSaveOpen.value = false;
					return;
				}
				if (templatesOpen.value) {
					closeTemplates();
					return;
				}
				if (fieldPickerOpen.value) {
					closeFieldPicker();
					return;
				}
				if (jobParamsOpen.value) {
					jobParamsOpen.value = false;
					return;
				}
				if (resetConfirmOpen.value) {
					resetConfirmOpen.value = false;
					return;
				}
				if (deleteConfirmOpen.value) {
					deleteConfirmOpen.value = false;
					deleteTargetJob.value = null;
					return;
				}
				if (jobMenuOpenId.value) {
					jobMenuOpenId.value = 0;
					return;
				}
				if (trialConfirmOpen.value) {
					trialConfirmOpen.value = false;
					return;
				}
				if (forkModalOpen.value) {
					forkModalOpen.value = false;
					return;
				}
				if (view.value === 'setup') {
					closeStep2();
				}
			}

			function buildJobPayload(ids) {
				return {
					job_id: editingJobId.value || 0,
					iblock_id: iblockId.value,
					entity_type: entityType.value,
					selection_mode: 'ids',
					ids: ids,
					title: genTitle.value,
					prompt: genPrompt.value,
					fields: genFieldCodes.value,
					properties: genPropertyCodes.value,
					images: genImageCodes.value,
					seo: genSeoCodes.value,
					options: collectJobOptions(),
				};
			}

			function collectJobOptions() {
				const maxCharsRaw = String(genOptions.value.max_preview_chars || '').trim();
				const maxChars = maxCharsRaw === '' ? null : parseInt(maxCharsRaw, 10);
				const img = genOptions.value.images || {};
				const propsOpt = genOptions.value.properties || {};
				const prompts = genOptions.value.prompts || {};
				const byCodeRaw = prompts.by_code || {};
				const byCode = {};
				selectedTargets.value.forEach((t) => {
					const v = String(byCodeRaw[t.code] || '').trim();
					if (v) byCode[t.code] = v;
				});
				return {
					tone: genOptions.value.tone,
					lang: genOptions.value.lang,
					only_empty: !!genOptions.value.only_empty,
					web_search: false,
					max_preview_chars: maxChars && maxChars > 0 ? maxChars : null,
					model_preset: genOptions.value.model_preset || 'low',
					expert_models: !!genOptions.value.expert_models,
					model_text: genOptions.value.model_text || 'gpt-4o-mini',
					model_image: genOptions.value.model_image || 'gpt-image-1-mini',
					prompts: {
						text: prompts.text || '',
						properties: prompts.properties || '',
						images: prompts.images || '',
						by_code: byCode,
					},
					text: {
						format: 'html',
						by_code: (() => {
							const raw = (genOptions.value.text && genOptions.value.text.by_code) || {};
							const out = {};
							selectedTargets.value.forEach((t) => {
								if (!isHtmlTarget(t)) return;
								const row = raw[t.code] || {};
								// Persist only overrides of the global HTML default.
								if (row.format === 'text') {
									out[t.code] = { format: 'text' };
								}
							});
							return out;
						})(),
					},
					properties: {
						create_new: false,
						by_code: (() => {
							const raw = propsOpt.by_code || {};
							const out = {};
							selectedTargets.value.forEach((t) => {
								if (t.group !== 'property' || !isEnumTarget(t)) return;
								const row = raw[t.code] || {};
								if (row.create_new) {
									out[t.code] = { create_new: true };
								}
							});
							return out;
						})(),
					},
					images: {
						width: parseInt(img.width, 10) || 1024,
						height: parseInt(img.height, 10) || 1024,
						check_realism: !!img.check_realism,
						background: img.background || 'default',
						quality: ['low', 'medium', 'high'].indexOf(img.quality) >= 0 ? img.quality : 'medium',
						modes: Object.assign({}, img.modes || {}),
						by_code: (() => {
							const raw = img.by_code || {};
							const out = {};
							selectedTargets.value.forEach((t) => {
								if (t.group !== 'image') return;
								const row = raw[t.code] || {};
								const entry = {};
								const w = parseInt(row.width, 10);
								const h = parseInt(row.height, 10);
								if (w > 0) entry.width = Math.max(64, Math.min(imageMaxEdge.value || 1536, w));
								if (h > 0) entry.height = Math.max(64, Math.min(imageMaxEdge.value || 1536, h));
								if (entry.width || entry.height) out[t.code] = entry;
							});
							return out;
						})(),
					},
				};
			}

			function step2ReadyOrError() {
				const ids = resolveSelectedIds();
				if (!ids.length) {
					step2Error.value = isSectionsMode.value ? 'Выберите хотя бы один раздел' : 'Выберите хотя бы один элемент';
					return null;
				}
				if (!genHasAny.value) {
					step2Error.value = 'Отметьте хотя бы одно поле';
					return null;
				}
				return ids;
			}

			function openTestPreview(test) {
				if (!test) return;
				const targets = test.targets || {
					title: genTitle.value,
					fields: genFieldCodes.value,
					properties: genPropertyCodes.value,
					images: genImageCodes.value,
					prompt: genPrompt.value,
					options: collectJobOptions(),
				};
				stopPolling();
				isTestPreview.value = true;
								fieldPickerOpen.value = false;
				promptVarsOpen.value = false;
				step2TestOpen.value = false;
				step2Test.value = test;
				job.value = {
					id: 0,
					status: test.status || 'ready',
					processor: test.processor || 'script_stub',
					iblock_id: iblockId.value,
					targets: targets,
					title: targets.title || genTitle.value || '',
					prompt: targets.prompt || genPrompt.value || '',
					options: targets.options || {},
					date_create: '',
				};
				items.value = [
					{
						id: 0,
						element_id: test.element_id,
						status: test.status || 'ready',
						before: test.before || {},
						after: test.after || {},
						disabled: [],
						error: test.error || '',
						name: test.name || '#' + test.element_id,
					},
				];
				currentItemId.value = 0;
				expandedItemId.value = 0;
				reviewFilter.value = 'all';
				reviewMode.value = 'cards';
				reviewSelected.value = { 0: true };
				loadItemDraft(items.value[0]);
				view.value = 'review';
				// cards mode already shows detail when currentItemId matches
				info.value =
					'Проверка на 1 товаре #' +
					(test.element_id || '') +
					' · ' +
					(test.duration_ms || 0) +
					' мс · в каталог ничего не записано';
			}

			function resolveTestProductMeta(elementId) {
				const fromProducts = (products.value || []).find((p) => p.id === elementId);
				if (fromProducts) {
					return {
						id: elementId,
						name: fromProducts.name || '#' + elementId,
					};
				}
				return { id: elementId, name: '#' + elementId };
			}

			function stopTestWaitTimer() {
				if (testWaitTimer.value) {
					clearInterval(testWaitTimer.value);
					testWaitTimer.value = null;
				}
			}

			function startTestWaitScreen(elementId) {
				const meta = resolveTestProductMeta(elementId);
				stopTestWaitTimer();
				if (testAbort.value) {
					try {
						testAbort.value.abort();
					} catch (e) {
						/* ignore */
					}
				}
				testAbort.value = typeof AbortController !== 'undefined' ? new AbortController() : null;
				testWait.value = {
					active: true,
					elementId: meta.id,
					elementName: meta.name,
					elapsedSec: 0,
					error: '',
					phase: 'Отправляем запрос в ИИ…',
				};
				isTestPreview.value = false;
				job.value = null;
				items.value = [];
				info.value = '';
				error.value = '';
								fieldPickerOpen.value = false;
				promptVarsOpen.value = false;
				templatesOpen.value = false;
				view.value = 'test_wait';
				const started = Date.now();
				testWaitTimer.value = setInterval(() => {
					const sec = Math.floor((Date.now() - started) / 1000);
					const phases = [
						'Отправляем запрос в ИИ…',
						'Готовим контекст товара…',
						'Генерируем текст и свойства…',
						hasImageTargets.value ? 'Готовим превью изображения…' : 'Проверяем результат…',
						'Почти готово, собираем сравнение…',
					];
					const phaseIdx = Math.min(phases.length - 1, Math.floor(sec / 4));
					testWait.value = Object.assign({}, testWait.value, {
						elapsedSec: sec,
						phase: phases[phaseIdx],
					});
				}, 500);
			}

			function cancelTestWait() {
				stopTestWaitTimer();
				if (testAbort.value) {
					try {
						testAbort.value.abort();
					} catch (e) {
						/* ignore */
					}
					testAbort.value = null;
				}
				testWait.value = Object.assign({}, testWait.value, {
					active: false,
					error: '',
					phase: '',
				});
				view.value = 'setup';
				loading.value = false;
			}

			function delayMs(ms, signal) {
				return new Promise((resolve, reject) => {
					if (signal && signal.aborted) {
						reject(Object.assign(new Error('Aborted'), { name: 'AbortError' }));
						return;
					}
					const t = setTimeout(resolve, ms);
					if (signal) {
						signal.addEventListener(
							'abort',
							() => {
								clearTimeout(t);
								reject(Object.assign(new Error('Aborted'), { name: 'AbortError' }));
							},
							{ once: true }
						);
					}
				});
			}

			function openTrialConfirm() {
				const ids = step2ReadyOrError();
				if (!ids) return;
				step2Error.value = '';
				error.value = '';
				trialConfirmOpen.value = true;
			}

			async function confirmTrialStart() {
				const ids = step2ReadyOrError();
				if (!ids) return;
				trialConfirmOpen.value = false;
				loading.value = true;
				step2Error.value = '';
				error.value = '';
				info.value = '';
				try {
					if (!(await ensureEstimateBeforeStart())) {
						return;
					}
					const saved = await api(
						ajaxUrl,
						sessid.value,
						'save_job',
						buildJobPayload(ids),
						'POST'
					);
					const jobId = saved.job_id || editingJobId.value;
					const data = await api(
						ajaxUrl,
						sessid.value,
						'start_job',
						{
							job_id: jobId,
							background_only: 1,
							trial_first: 1,
						},
						'POST'
					);
					fieldPickerOpen.value = false;
					const createdTitle = String(genTitle.value || '').trim();
					genTitle.value = '';
					editingJobId.value = 0;
					highlightedJobId.value = jobId || 0;
					const st = data.status || 'running';
					if (st === 'queued') {
						info.value =
							(createdTitle ? '«' + createdTitle + '»' : 'Задание #' + jobId) +
							' (проба на 1 элементе) поставлено в очередь.';
						await showJobs(true);
					} else {
						info.value = 'Пробная генерация: обрабатывается первый элемент.';
						await openJob(jobId);
					}
				} catch (e) {
					step2Error.value = e.message;
				} finally {
					loading.value = false;
				}
			}

			async function continueAfterTrial() {
				if (!job.value || !job.value.id) return;
				loading.value = true;
				error.value = '';
				info.value = '';
				try {
					await api(
						ajaxUrl,
						sessid.value,
						'start_job',
						{
							job_id: job.value.id,
							background_only: 1,
							continue_after_trial: 1,
						},
						'POST'
					);
					info.value = 'Генерация продолжена для остальных элементов.';
					await openJob(job.value.id);
				} catch (e) {
					error.value = e.message;
				} finally {
					loading.value = false;
				}
			}

			async function backToParamsFromTrial() {
				if (!job.value || !job.value.id) return;
				loading.value = true;
				error.value = '';
				info.value = '';
				try {
					const jobId = job.value.id;
					if (job.value.status === 'running') {
						await api(ajaxUrl, sessid.value, 'stop_job', { job_id: jobId }, 'POST');
					}
					await api(ajaxUrl, sessid.value, 'reset_to_draft', { job_id: jobId }, 'POST');
					info.value =
						'Пробный результат сброшен. Можно поправить параметры и запустить снова.';
					await openDraftInWizard(jobId, 2);
				} catch (e) {
					error.value = e.message;
				} finally {
					loading.value = false;
				}
			}

			/** @deprecated dry-run path replaced by trial job */
			async function testSingleFromStep2() {
				openTrialConfirm();
			}

			function backToStep2FromTest() {
				stopTestWaitTimer();
				isTestPreview.value = false;
				testWait.value = Object.assign({}, testWait.value, {
					active: false,
					error: '',
					phase: '',
				});
				job.value = null;
				items.value = [];
				info.value = '';
				view.value = 'setup';
			}

			function formatElapsed(sec) {
				const s = Math.max(0, parseInt(sec, 10) || 0);
				const m = Math.floor(s / 60);
				const r = s % 60;
				return m > 0 ? m + ':' + String(r).padStart(2, '0') : r + ' с';
			}

			async function saveJobFromStep2() {
				const ids = step2ReadyOrError();
				if (!ids) return;
				loading.value = true;
				step2Error.value = '';
				error.value = '';
				try {
					const data = await api(
						ajaxUrl,
						sessid.value,
						'save_job',
						buildJobPayload(ids),
						'POST'
					);
					fieldPickerOpen.value = false;
					const createdTitle = String(genTitle.value || '').trim();
					editingJobId.value = data.job_id || editingJobId.value;
					highlightedJobId.value = data.job_id || 0;
					info.value =
						(createdTitle ? '«' + createdTitle + '»' : 'Задание #' + (data.job_id || '')) +
						' сохранено как черновик.';
					await showJobs(true);
				} catch (e) {
					step2Error.value = e.message;
				} finally {
					loading.value = false;
				}
			}

			async function runJobFromStep2() {
				const ids = step2ReadyOrError();
				if (!ids) return;
				loading.value = true;
				step2Error.value = '';
				error.value = '';
				try {
					if (!(await ensureEstimateBeforeStart())) {
						return;
					}
					const saved = await api(
						ajaxUrl,
						sessid.value,
						'save_job',
						buildJobPayload(ids),
						'POST'
					);
					const jobId = saved.job_id || editingJobId.value;
					const data = await api(
						ajaxUrl,
						sessid.value,
						'start_job',
						{ job_id: jobId, background_only: 1 },
						'POST'
					);
					fieldPickerOpen.value = false;
					const createdTitle = String(genTitle.value || '').trim();
					genTitle.value = '';
					editingJobId.value = 0;
					highlightedJobId.value = jobId || 0;
					const st = data.status || 'running';
					if (st === 'queued') {
						info.value =
							(createdTitle ? '«' + createdTitle + '»' : 'Задание #' + jobId) +
							' поставлено в очередь — дождитесь завершения текущего задания.';
						await showJobs(true);
					} else {
						info.value =
							(createdTitle ? '«' + createdTitle + '»' : 'Задание #' + jobId) +
							' запущено в фоне. Страницу можно закрыть — генерация продолжится.';
						await openJob(jobId);
					}
				} catch (e) {
					step2Error.value = e.message;
				} finally {
					loading.value = false;
				}
			}

			function stopPolling() {
				if (pollTimer.value) {
					clearInterval(pollTimer.value);
					pollTimer.value = null;
				}
			}

			function jobsNeedPolling() {
				return (jobsList.value || []).some((row) => {
					const st = row && row.status;
					const pending = (row.stats && row.stats.pending) || 0;
					return st === 'queued' || (st === 'running' && pending > 0);
				});
			}

			function jobPendingCount(jobObj, list) {
				if (jobObj && jobObj.stats && jobObj.stats.pending != null) {
					return jobObj.stats.pending || 0;
				}
				return (list || []).filter((i) => i.status === 'pending').length;
			}

			function jobIsActivelyGenerating(jobObj, list) {
				if (!jobObj) return false;
				const st = String(jobObj.status);
				if (st === 'queued') return true;
				return st === 'running' && jobPendingCount(jobObj, list) > 0;
			}

			async function openDraftInWizard(jobId, preferStep) {
				stopPolling();
				loading.value = true;
				error.value = '';
				try {
					const data = await api(ajaxUrl, sessid.value, 'job', { job_id: jobId });
					const j = data.job || {};
					editingJobId.value = jobId;
					addingToJobId.value = 0;
					isTestPreview.value = false;
					job.value = {
						id: jobId,
						status: j.status || 'draft',
						title: j.title || '',
						prompt: j.prompt || '',
						iblock_id: j.iblock_id || 0,
						targets: j.targets || {},
						options: j.options || {},
						scope: j.scope || {},
						date_create: j.date_create || '',
						stats: j.stats || null,
					};
					items.value = data.items || [];
					const scopeEntity =
						(j.scope && j.scope.entity_type) ||
						(j.targets && j.targets.entity_type) ||
						'elements';
					const rawScopeIds =
						scopeEntity === 'sections'
							? (j.scope && (j.scope.section_ids || j.scope.element_ids)) || []
							: (j.scope && j.scope.element_ids) || [];
					const scopeIds = rawScopeIds.map((id) => parseInt(id, 10)).filter((id) => id > 0);
					const nextIblock = j.iblock_id || iblockId.value;
					suppressIblockWatch.value = true;
					entityType.value = scopeEntity === 'sections' ? 'sections' : 'elements';
					iblockId.value = nextIblock;
					if (job.value) job.value.entity_type = entityType.value;
					genTitle.value = j.title || '';
					genPrompt.value = j.prompt || '';
					const opts = j.options || {};
					genOptions.value = Object.assign({}, defaultGenOptions(), opts, {
						only_empty: !!opts.only_empty,
						prompts: Object.assign(
							{ text: '', properties: '', images: '', by_code: {} },
							opts.prompts || {}
						),
						text: Object.assign(
							{ format: 'html', by_code: {} },
							opts.text || {},
							{
								by_code: Object.assign(
									{},
									(opts.text && opts.text.by_code) || {}
								),
							}
						),
						images: Object.assign(
							{
								width: 1024,
								height: 1024,
								background: 'default',
								quality: 'medium',
								check_realism: false,
								modes: {},
								by_code: {},
							},
							opts.images || {}
						),
						properties: Object.assign(
							{ create_new: false, by_code: {} },
							opts.properties || {},
							{
								by_code: Object.assign(
									{},
									(opts.properties && opts.properties.by_code) || {}
								),
							}
						),
					});
					if (!genOptions.value.text) {
						genOptions.value.text = { format: 'html', by_code: {} };
					}
					if (!genOptions.value.text.format) {
						genOptions.value.text.format = 'html';
					}
					if (!genOptions.value.text.by_code) {
						genOptions.value.text.by_code = {};
					}
					ensurePropOptions();
					await loadFieldCatalog(true);
					ensureByCodeMap();
					const targets = j.targets || {};
					const next = [];
					(targets.fields || []).forEach((code) => {
						const meta = catalogMeta(code);
						next.push({
							code: code,
							group: 'field',
							name: (meta && meta.name) || code,
							type_label: (meta && meta.type_label) || '',
						});
					});
					(targets.properties || []).forEach((code) => {
						const meta = catalogMeta(code);
						next.push({
							code: code,
							group: 'property',
							name: (meta && meta.name) || code,
							type_label: (meta && meta.type_label) || '',
						});
					});
					(targets.images || []).forEach((code) => {
						const meta = catalogMeta(code);
						next.push({
							code: code,
							group: 'image',
							name: (meta && meta.name) || code,
							type_label: (meta && meta.type_label) || '',
						});
					});
					(targets.seo || []).forEach((code) => {
						const meta = catalogMeta(code);
						next.push({
							code: code,
							group: 'seo',
							name: (meta && meta.name) || code,
							type_label: (meta && meta.type_label) || '',
						});
					});
					selectedTargets.value = next;
					await loadSections();
					await loadProducts();
					replaceSelectedIds(scopeIds);
					await refreshScopePreview();
					const step = preferStep === 1 ? 1 : 2;
					view.value = step === 1 ? 'picker' : 'setup';
				} catch (e) {
					error.value = e.message || String(e);
				} finally {
					suppressIblockWatch.value = false;
					loading.value = false;
				}
			}

			async function goJobStep(step) {
				const n = parseInt(step, 10) || 0;
				if (n === activeJobStep.value && !(n === 3 && view.value === 'job_wait')) {
					return;
				}
				if (n === 1) {
					if (!canGoJobStep1.value) return;
					addingToJobId.value = 0;
					const id = currentJobId.value;
					if (id) {
						await openDraftInWizard(id, 1);
						return;
					}
					stopPolling();
					view.value = 'picker';
					return;
				}
				if (n === 2) {
					if (!canGoJobStep2.value) return;
					const id = currentJobId.value;
					if (id) {
						await openDraftInWizard(id, 2);
						return;
					}
					await openStep2();
					return;
				}
				if (n === 3) {
					if (!canGoJobStep3.value) return;
					const id = currentJobId.value;
					if (!id) return;
					if (view.value === 'job_wait') {
						enterReview();
						return;
					}
					await openJob(id);
				}
			}

			async function startDraftJob(jobId) {
				const id = jobId || 0;
				if (!id) return;
				loading.value = true;
				error.value = '';
				info.value = '';
				try {
					const data = await api(
						ajaxUrl,
						sessid.value,
						'start_job',
						{ job_id: id, background_only: 1 },
						'POST'
					);
					highlightedJobId.value = id;
					const st = data.status || 'running';
					if (st === 'queued') {
						info.value = 'Задание #' + id + ' поставлено в очередь.';
						await showJobs(true);
					} else if (st === 'draft') {
						error.value = 'Не удалось запустить задание.';
					} else if ((data.stats && data.stats.pending <= 0) && st !== 'running') {
						info.value = 'Нет элементов для генерации (все «не в обработке» или уже готовы).';
						await openJob(id);
					} else {
						info.value = 'Задание #' + id + ' запущено.';
						await openJob(id);
					}
				} catch (e) {
					error.value = e.message || String(e);
				} finally {
					loading.value = false;
				}
			}

			function startPollingIfNeeded() {
				stopPolling();
				if (
					(view.value === 'review' || view.value === 'job_wait') &&
					job.value &&
					jobIsActivelyGenerating(job.value, items.value)
				) {
					pollTimer.value = setInterval(async () => {
						if (
							(view.value !== 'review' && view.value !== 'job_wait') ||
							!job.value
						) {
							stopPolling();
							return;
						}
						try {
							await refreshJobWait();
							if (view.value === 'job_wait') {
								enterReview();
							}
						} catch (e) {
							/* keep polling */
						}
					}, 3000);
					return;
				}
				if (view.value === 'jobs' && jobsNeedPolling()) {
					pollTimer.value = setInterval(async () => {
						if (view.value !== 'jobs') {
							stopPolling();
							return;
						}
						try {
							await loadJobs();
							if (!jobsNeedPolling()) stopPolling();
						} catch (e) {
							/* keep polling */
						}
					}, 3000);
				}
			}

			function initReviewSelection(list) {
				const map = Object.assign({}, reviewSelected.value);
				(list || []).forEach((it) => {
					if (it.status === 'applied') {
						delete map[it.id];
					} else if (map[it.id] === undefined) {
						map[it.id] = it.status === 'ready';
					}
				});
				reviewSelected.value = map;
			}

			function catalogMeta(code) {
				return (
					(fieldCatalog.value || []).find((i) => i.code === code) || {
						code: code,
						name: code,
						data_type: 'string',
						group: 'field',
						enums: [],
					}
				);
			}

			function ensurePropOptions() {
				if (!genOptions.value.properties) {
					genOptions.value.properties = { create_new: false, by_code: {} };
				}
				if (!genOptions.value.properties.by_code) {
					genOptions.value.properties.by_code = {};
				}
			}

			function isEnumTarget(tOrCode) {
				const code = typeof tOrCode === 'string' ? tOrCode : tOrCode && tOrCode.code;
				if (!code) return false;
				if (tOrCode && typeof tOrCode === 'object' && tOrCode.data_type === 'enum') {
					return true;
				}
				return catalogMeta(code).data_type === 'enum';
			}

			function propsCreateNewForSource(src, code) {
				const props = src || {};
				const byCode = props.by_code || {};
				if (code && byCode[code] && Object.prototype.hasOwnProperty.call(byCode[code], 'create_new')) {
					return !!byCode[code].create_new;
				}
				return !!props.create_new;
			}

			/** UI / step 2: текущие настройки в форме. */
			function propsCreateNewAllowed(code) {
				ensurePropOptions();
				return propsCreateNewForSource(genOptions.value.properties, code);
			}

			/** Step 3 apply: что сохранено в задаче (с запасным чтением из формы). */
			function propsCreateNewInJob(code) {
				const jobProps =
					(job.value &&
						job.value.targets &&
						job.value.targets.options &&
						job.value.targets.options.properties) ||
					null;
				if (jobProps) {
					return propsCreateNewForSource(jobProps, code);
				}
				return propsCreateNewAllowed(code);
			}

			function setPropCreateNew(code, on) {
				ensurePropOptions();
				const byCode = Object.assign({}, genOptions.value.properties.by_code || {});
				if (on) {
					byCode[code] = Object.assign({}, byCode[code] || {}, { create_new: true });
				} else if (byCode[code]) {
					const next = Object.assign({}, byCode[code]);
					delete next.create_new;
					if (Object.keys(next).length) {
						byCode[code] = next;
					} else {
						delete byCode[code];
					}
				}
				genOptions.value.properties = Object.assign({}, genOptions.value.properties, {
					create_new: false,
					by_code: byCode,
				});
			}

			function enumOptionValue(en) {
				if (!en) return '';
				const v = String(en.value || '').trim();
				if (v) return v;
				if (en.xml_id) return String(en.xml_id);
				return en.id != null ? String(en.id) : '';
			}

			function isNewEnumValue(code, value) {
				const meta = catalogMeta(code);
				if (!meta || meta.data_type !== 'enum') return false;
				const v = String(value == null ? '' : value).trim();
				if (!v) return false;
				const low = v.toLowerCase();
				return !(meta.enums || []).some((e) => {
					if (String(e.id) === v) return true;
					if (e.xml_id && String(e.xml_id) === v) return true;
					return String(e.value || '').toLowerCase() === low;
				});
			}

			function rememberProposedEnum(itemId, code, value) {
				const id = parseInt(itemId, 10) || 0;
				const v = String(value == null ? '' : value).trim();
				if (!id || !code || !v || !isNewEnumValue(code, v)) return;
				const byItem = Object.assign({}, proposedNewEnums.value);
				const byCode = Object.assign({}, byItem[id] || {});
				const list = Array.isArray(byCode[code]) ? byCode[code].slice() : [];
				const low = v.toLowerCase();
				if (!list.some((x) => String(x).toLowerCase() === low)) {
					list.push(v);
				}
				byCode[code] = list;
				byItem[id] = byCode;
				proposedNewEnums.value = byItem;
			}

			function proposedEnumsForCode(code) {
				const id = currentItemId.value;
				const raw =
					(id && proposedNewEnums.value[id] && proposedNewEnums.value[id][code]) || [];
				return raw.filter((v) => isNewEnumValue(code, v));
			}

			function enumDraftExistingOptions(code) {
				const meta = catalogMeta(code);
				return (meta.enums || []).map((e) => Object.assign({}, e, { is_new: false }));
			}

			function enumDraftNewOptions(code) {
				const seen = {};
				const news = [];
				proposedEnumsForCode(code).forEach((v) => {
					const low = String(v).toLowerCase();
					if (seen[low]) return;
					seen[low] = true;
					news.push({ id: '__new__:' + v, value: v, xml_id: v, is_new: true });
				});
				const cur = String((draftProps.value && draftProps.value[code]) || '').trim();
				if (cur && isNewEnumValue(code, cur)) {
					const low = cur.toLowerCase();
					if (!seen[low]) {
						news.push({ id: '__new__:' + cur, value: cur, xml_id: cur, is_new: true });
					}
				}
				return news;
			}

			function enumDraftOptions(code) {
				return enumDraftExistingOptions(code).concat(enumDraftNewOptions(code));
			}

			function collectNewEnumLabels(itemIds) {
				const propCodes =
					(job.value && job.value.targets && job.value.targets.properties) || [];
				const labels = [];
				const seen = {};
				(itemIds || []).forEach((id) => {
					const it = (items.value || []).find((i) => i.id === id);
					if (!it || it.status !== 'ready') return;
					const disabled = {};
					itemDisabledList(it).forEach((c) => {
						disabled[String(c)] = true;
					});
					if (id === currentItemId.value) {
						Object.keys(fieldApply.value || {}).forEach((c) => {
							if (fieldApply.value[c] === false) disabled[String(c)] = true;
						});
					}
					propCodes.forEach((code) => {
						if (disabled[String(code)]) return;
						if (!propsCreateNewInJob(code)) return;
						let val = '';
						if (id === currentItemId.value) {
							val = (draftProps.value && draftProps.value[code]) || '';
						} else {
							val =
								(it.after && it.after.properties && it.after.properties[code]) || '';
						}
						if (!isNewEnumValue(code, val)) return;
						const key = code + '::' + String(val).trim().toLowerCase();
						if (seen[key]) return;
						seen[key] = true;
						labels.push(fieldLabel(code) + ': «' + String(val).trim() + '»');
					});
				});
				return labels;
			}

			function confirmNewEnums(itemIds) {
				const labels = collectNewEnumLabels(itemIds);
				if (!labels.length) return true;
				const shown = labels.slice(0, 12);
				const more = labels.length > 12 ? '\n…и ещё ' + (labels.length - 12) : '';
				return window.confirm(
					'Будут созданы новые значения списков:\n• ' +
						shown.join('\n• ') +
						more +
						'\n\nПродолжить применение?'
				);
			}

			function itemDisabledList(item) {
				if (item && Array.isArray(item.disabled)) return item.disabled.slice();
				if (item && item.after && Array.isArray(item.after._disabled)) {
					return item.after._disabled.slice();
				}
				return [];
			}

			/** Хотя бы одно целевое поле снято с применения — в списке галочка «частично». */
			function itemApplyIsPartial(item) {
				if (!item || item.status === 'applied' || item.status === 'pending') {
					return false;
				}
				const targets = jobTargetsSummary.value || [];
				if (!targets.length) return false;
				const disabled = itemDisabledList(item);
				if (!disabled.length) return false;
				const set = {};
				disabled.forEach((c) => {
					set[String(c)] = true;
				});
				return targets.some((c) => set[String(c)]);
			}

			function loadItemDraft(item) {
				if (!item) return;
				const after = item.after || {};
				const before = item.before || {};
				const df = {};
				const dp = {};
				const ds = {};
				const t = (job.value && job.value.targets) || {};
				(t.fields || []).forEach((c) => {
					if (after.fields && after.fields[c] !== undefined) {
						df[c] = after.fields[c];
					} else {
						df[c] = (before.fields && before.fields[c]) || '';
					}
				});
				(t.properties || []).forEach((c) => {
					if (after.properties && after.properties[c] !== undefined) {
						dp[c] = after.properties[c];
					} else {
						dp[c] = (before.properties && before.properties[c]) || '';
					}
				});
				(t.seo || []).forEach((c) => {
					if (after.seo && after.seo[c] !== undefined) {
						ds[c] = after.seo[c];
					} else {
						ds[c] = (before.seo && before.seo[c]) || '';
					}
				});
				draftFields.value = df;
				draftProps.value = dp;
				draftSeo.value = ds;
				Object.keys(dp).forEach((code) => {
					rememberProposedEnum(item.id, code, dp[code]);
				});
				draftBaselineFields.value = Object.assign({}, df);
				draftBaselineProps.value = Object.assign({}, dp);
				draftBaselineSeo.value = Object.assign({}, ds);
				const dis = {};
				itemDisabledList(item).forEach((c) => {
					dis[c] = true;
				});
				const fa = {};
				jobTargetsSummary.value.forEach((c) => {
					fa[c] = !dis[c] && !isTargetFieldSkipped(item, c, targetCodeGroup(c));
				});
				fieldApply.value = fa;
			}

			function draftNorm(val) {
				return val == null ? '' : String(val);
			}

			function draftFieldDirty(code) {
				return draftNorm(draftFields.value[code]) !== draftNorm(draftBaselineFields.value[code]);
			}

			function draftPropDirty(code) {
				return draftNorm(draftProps.value[code]) !== draftNorm(draftBaselineProps.value[code]);
			}

			function draftSeoDirty(code) {
				return draftNorm(draftSeo.value[code]) !== draftNorm(draftBaselineSeo.value[code]);
			}

			const hasDraftChanges = computed(() => {
				const t = (job.value && job.value.targets) || {};
				if ((t.fields || []).some((c) => draftFieldDirty(c))) return true;
				if ((t.properties || []).some((c) => draftPropDirty(c))) return true;
				return (t.seo || []).some((c) => draftSeoDirty(c));
			});

			function markDraftSaved() {
				draftBaselineFields.value = Object.assign({}, draftFields.value);
				draftBaselineProps.value = Object.assign({}, draftProps.value);
				draftBaselineSeo.value = Object.assign({}, draftSeo.value);
			}

			function applyJobPayload(data, resetCursor) {
				job.value = data.job;
				if (job.value) {
					const et =
						job.value.entity_type ||
						(job.value.scope && job.value.scope.entity_type) ||
						(job.value.targets && job.value.targets.entity_type) ||
						'elements';
					const nextType = et === 'sections' ? 'sections' : 'elements';
					if (entityType.value !== nextType) {
						suppressIblockWatch.value = true;
						entityType.value = nextType;
						suppressIblockWatch.value = false;
					}
					job.value.entity_type = nextType;
				}
				// Legacy «rejected/отложено» collapsed into skipped («Без изменений»).
				items.value = (data.items || []).map((it) => {
					if (it && it.status === 'rejected') {
						return Object.assign({}, it, { status: 'skipped' });
					}
					return it;
				});
				if (job.value && job.value.stats && job.value.stats.rejected) {
					const st = Object.assign({}, job.value.stats);
					st.skipped = (st.skipped || 0) + (st.rejected || 0);
					st.rejected = 0;
					job.value = Object.assign({}, job.value, { stats: st });
				}
				if (resetCursor || !currentItemId.value) {
					currentItemId.value = items.value.length ? items.value[0].id : 0;
				} else if (!items.value.find((i) => i.id === currentItemId.value)) {
					currentItemId.value = items.value.length ? items.value[0].id : 0;
				}
				initReviewSelection(items.value);
				const cur = items.value.find((i) => i.id === currentItemId.value);
				if (cur && cur.status !== 'pending' && cur.status !== 'error') loadItemDraft(cur);
			}

			function enterJobWait() {
				// Legacy wait screen → step 3 with live progress.
				enterReview();
				startPollingIfNeeded();
			}

			function enterReview() {
				view.value = 'review';
			}

			function firstPendingItemId() {
				const list = items.value || [];
				for (let i = 0; i < list.length; i++) {
					if (list[i] && list[i].status === 'pending') {
						return list[i].id;
					}
				}
				return 0;
			}

			function itemProcessLabel(it) {
				if (!it) return '';
				if (it.status === 'ready') return 'Готово к проверке';
				if (it.status === 'applied') return 'Применено';
				if (it.status === 'error') return 'Ошибка';
				if (it.status === 'excluded') return 'Не в обработке';
				if (it.status === 'skipped') return 'Без изменений';
				if (it.status === 'pending') {
					if (job.value && job.value.status === 'queued') {
						return 'В очереди задания';
					}
					if (job.value && job.value.status === 'running' && it.id === firstPendingItemId()) {
						return 'Обрабатывается';
					}
					if (job.value && job.value.status === 'running') {
						return 'В очереди';
					}
					if (job.value && job.value.status === 'stopped') {
						return 'Не обработано (остановлено)';
					}
					return 'Ожидает ИИ';
				}
				return jobStatusLabel(it.status);
			}

			function itemIsProcessing(it) {
				return !!(
					it &&
					it.status === 'pending' &&
					job.value &&
					job.value.status === 'running' &&
					it.id === firstPendingItemId()
				);
			}

			async function openJob(jobId) {
				loading.value = true;
				error.value = '';
				info.value = '';
				isTestPreview.value = false;
				highlightedJobId.value = jobId || 0;
				try {
					const data = await api(ajaxUrl, sessid.value, 'job', { job_id: jobId });
					if (data.job && data.job.status === 'draft') {
						loading.value = false;
						await openDraftInWizard(jobId);
						return;
					}
					reviewSelected.value = {};
					expandedItemId.value = 0;
					reviewFilter.value = 'all';
					applyJobPayload(data, true);
					const openJobCatalogKey =
						data.job && data.job.iblock_id
							? data.job.iblock_id +
								':' +
								(data.job.entity_type === 'sections' ? 'sections' : 'elements')
							: '';
					if (data.job && data.job.iblock_id && fieldCatalogIblock.value !== openJobCatalogKey) {
						try {
							const fdata = await api(ajaxUrl, sessid.value, 'fields', {
								iblock_id: data.job.iblock_id,
								entity_type: data.job.entity_type === 'sections' ? 'sections' : 'elements',
							});
							fieldCatalog.value = fdata.items || [];
							fieldCatalogIblock.value = openJobCatalogKey;
							picturePolicy.value = Object.assign(
								{
									preview_from_detail: false,
									update_with_detail: false,
									delete_with_detail: false,
									scale: false,
									width: 0,
									height: 0,
								},
								fdata.picture_policy || {}
							);
						} catch (e) {
							/* optional */
						}
					}
					// Always open step 3 (review): pending rows show queue/processing state.
					enterReview();
					if (jobIsActivelyGenerating(data.job, data.items)) {
						startPollingIfNeeded();
					}
				} catch (e) {
					error.value = e.message;
				} finally {
					loading.value = false;
				}
			}

			async function refreshJob(silent) {
				if (!job.value) return;
				if (!silent) {
					loading.value = true;
					error.value = '';
				}
				try {
					const data = await api(ajaxUrl, sessid.value, 'job', {
						job_id: job.value.id,
					});
					applyJobPayload(data, false);
					if (view.value === 'job_wait' && !jobIsActivelyGenerating(data.job, data.items)) {
						/* stay on wait until operator opens review */
					}
				} catch (e) {
					if (!silent) error.value = e.message;
				} finally {
					if (!silent) loading.value = false;
				}
			}

			async function refreshJobWait() {
				if (!job.value) return;
				const data = await api(ajaxUrl, sessid.value, 'job', {
					job_id: job.value.id,
				});
				applyJobPayload(data, false);
				if (view.value === 'job_wait') {
					view.value = 'review';
				}
				if (!jobIsActivelyGenerating(data.job, data.items)) {
					stopPolling();
					const phase =
						data.job && data.job.options
							? String(data.job.options.trial_phase || '')
							: '';
					if (phase === 'awaiting_continue') {
						info.value =
							'Пробная генерация готова. Оцените результат или продолжите для остальных.';
					} else if (!isTestPreview.value) {
						info.value = 'Генерация завершена — можно проверять готовые позиции.';
					}
				}
			}

			async function stopCurrentJob() {
				if (!job.value) return;
				loading.value = true;
				error.value = '';
				try {
					await api(
						ajaxUrl,
						sessid.value,
						'stop_job',
						{ job_id: job.value.id },
						'POST'
					);
					await refreshJobWait();
					info.value = 'Генерация остановлена. Можно открыть проверку готовых позиций.';
				} catch (e) {
					error.value = e.message;
				} finally {
					loading.value = false;
				}
			}

			async function resumeJob(jobId) {
				const id = jobId || (job.value && job.value.id);
				if (!id) return;
				if (
					job.value &&
					job.value.id === id &&
					jobTrialPhase.value === 'awaiting_continue'
				) {
					await continueAfterTrial();
					return;
				}
				loading.value = true;
				error.value = '';
				try {
					await api(
						ajaxUrl,
						sessid.value,
						'resume_job',
						{ job_id: id },
						'POST'
					);
					await openJob(id);
				} catch (e) {
					error.value = e.message;
				} finally {
					loading.value = false;
				}
			}

			function toggleReviewItem(id, on) {
				const it = (items.value || []).find((i) => i.id === id);
				if (it && it.status === 'applied') return;
				const next = Object.assign({}, reviewSelected.value);
				next[id] = !!on;
				reviewSelected.value = next;
			}

			function toggleReviewAll(on) {
				const next = Object.assign({}, reviewSelected.value);
				filteredReviewItems.value.forEach((it) => {
					if (it.status !== 'applied') {
						next[it.id] = !!on;
					} else {
						delete next[it.id];
					}
				});
				reviewSelected.value = next;
			}

			async function expandItem(id) {
				const it = items.value.find((i) => i.id === id);
				const prevId = currentItemId.value;
				// Persist toggles for the previously edited row before switching.
				if (
					!isTestPreview.value &&
					prevId &&
					prevId !== id &&
					(expandedItemId.value === prevId || reviewMode.value === 'cards')
				) {
					const prev = items.value.find((i) => i.id === prevId);
					if (prev && canEditItemResult(prev)) {
						try {
							syncCurrentDisabledToItem();
							await saveCurrentDraft();
						} catch (e) {
							/* keep going — user can re-toggle */
						}
					}
				}
				if (it && (it.status === 'pending' || it.status === 'error')) {
					currentItemId.value = id;
					if (expandedItemId.value === id) {
						expandedItemId.value = 0;
					} else {
						expandedItemId.value = id;
					}
					return;
				}
				if (expandedItemId.value === id && reviewMode.value === 'table') {
					syncCurrentDisabledToItem();
					expandedItemId.value = 0;
					return;
				}
				expandedItemId.value = id;
				currentItemId.value = id;
				if (it) loadItemDraft(it);
			}

			function selectedReadyIds() {
				return (items.value || [])
					.filter((i) => i.status === 'ready' && reviewSelected.value[i.id])
					.map((i) => i.id);
			}

			function isEditingItemLive(id) {
				return (
					id === currentItemId.value &&
					(expandedItemId.value === id || reviewMode.value === 'cards')
				);
			}

			function disabledByItemMap(ids) {
				const map = {};
				(ids || []).forEach((id) => {
					if (isEditingItemLive(id)) {
						map[id] = jobTargetsSummary.value.filter((c) => fieldApply.value[c] === false);
					} else {
						const it = items.value.find((i) => i.id === id);
						map[id] = itemDisabledList(it);
					}
				});
				return map;
			}

			function syncCurrentDisabledToItem() {
				const item = currentItem.value;
				if (!item || !item.id) return;
				const disabled = jobTargetsSummary.value.filter((c) => fieldApply.value[c] === false);
				const idx = items.value.findIndex((i) => i.id === item.id);
				if (idx < 0) return;
				const after = Object.assign({}, item.after || {}, { _disabled: disabled });
				const next = items.value.slice();
				next[idx] = Object.assign({}, item, { after: after, disabled: disabled });
				items.value = next;
			}

			async function saveCurrentDraft() {
				const item = currentItem.value;
				if (!item || !job.value) return;
				const disabled = jobTargetsSummary.value.filter((c) => !fieldApply.value[c]);
				const fields = {};
				Object.keys(draftFields.value || {}).forEach((c) => {
					if (!isTargetFieldSkipped(item, c, 'field')) fields[c] = draftFields.value[c];
				});
				const properties = {};
				Object.keys(draftProps.value || {}).forEach((c) => {
					if (!isTargetFieldSkipped(item, c, 'property')) properties[c] = draftProps.value[c];
				});
				const seo = {};
				Object.keys(draftSeo.value || {}).forEach((c) => {
					if (!isTargetFieldSkipped(item, c, 'seo')) seo[c] = draftSeo.value[c];
				});
				await api(
					ajaxUrl,
					sessid.value,
					'save_item',
					{
						job_id: job.value.id,
						item_id: item.id,
						fields: fields,
						properties: properties,
						seo: seo,
						disabled: disabled,
					},
					'POST'
				);
			}

			async function saveDraftClicked() {
				if (isTestPreview.value) {
					info.value = 'В пробном прогоне правки в каталог не сохраняются';
					return;
				}
				if (!hasDraftChanges.value) return;
				loading.value = true;
				error.value = '';
				try {
					await saveCurrentDraft();
					markDraftSaved();
					await refreshJob();
					info.value = 'Правка сохранена';
				} catch (e) {
					error.value = e.message;
				} finally {
					loading.value = false;
				}
			}

			async function applyItem(itemId, andNext) {
				if (isTestPreview.value) return;
				const it = (items.value || []).find((i) => i.id === itemId);
				if (!it || it.status !== 'ready') return;
				if (applyingItemId.value || applyingSelected.value) return;
				if (!confirmNewEnums([itemId])) return;
				applyingItemId.value = itemId;
				error.value = '';
				try {
					const editingLive =
						currentItemId.value === itemId &&
						(expandedItemId.value === itemId || reviewMode.value === 'cards');
					if (editingLive) {
						// Keep live fieldApply/drafts — do NOT loadItemDraft (it wiped unchecked photos).
						syncCurrentDisabledToItem();
						await saveCurrentDraft();
					} else {
						currentItemId.value = itemId;
					}
					await api(
						ajaxUrl,
						sessid.value,
						'apply',
						{
							job_id: job.value.id,
							item_ids: [itemId],
							disabled_by_item: disabledByItemMap([itemId]),
						},
						'POST'
					);
					await refreshJob();
					if (andNext) goNextReady();
				} catch (e) {
					error.value = e.message;
				} finally {
					applyingItemId.value = 0;
				}
			}

			async function applyCurrent(andNext) {
				if (!currentItem.value) return;
				await applyItem(currentItem.value.id, andNext);
			}

			async function applySelected() {
				if (isTestPreview.value) return;
				const ids = selectedReadyIds();
				if (!ids.length) {
					error.value = 'Отметьте позиции для применения';
					return;
				}
				if (applyingItemId.value || applyingSelected.value) return;
				if (!confirmNewEnums(ids)) return;
				applyingSelected.value = true;
				error.value = '';
				try {
					if (
						ids.indexOf(currentItemId.value) >= 0 &&
						(expandedItemId.value === currentItemId.value ||
							reviewMode.value === 'cards')
					) {
						await saveCurrentDraft();
					}
					await api(
						ajaxUrl,
						sessid.value,
						'apply',
						{
							job_id: job.value.id,
							item_ids: ids,
							disabled_by_item: disabledByItemMap(ids),
						},
						'POST'
					);
					await refreshJob();
				} catch (e) {
					error.value = e.message;
				} finally {
					applyingSelected.value = false;
				}
			}

			async function applyAllReady() {
				const readyIds = (items.value || [])
					.filter((i) => i.status === 'ready')
					.map((i) => i.id);
				if (!confirmNewEnums(readyIds)) return;
				loading.value = true;
				error.value = '';
				try {
					await api(
						ajaxUrl,
						sessid.value,
						'apply',
						{ job_id: job.value.id, item_ids: [] },
						'POST'
					);
					await refreshJob();
				} catch (e) {
					error.value = e.message;
				} finally {
					loading.value = false;
				}
			}

			async function rollbackItem(id) {
				if (!job.value || !id) return;
				loading.value = true;
				error.value = '';
				try {
					await api(
						ajaxUrl,
						sessid.value,
						'rollback',
						{ job_id: job.value.id, item_ids: [id] },
						'POST'
					);
					await refreshJob();
				} catch (e) {
					error.value = e.message;
				} finally {
					loading.value = false;
				}
			}

			function openResetConfirm() {
				if (!canResetToDraft.value) return;
				resetConfirmOpen.value = true;
			}

			function canDeleteJobStatus(status) {
				const st = String(status || '');
				return st !== 'running' && st !== 'queued';
			}

			function toggleJobMenu(jobId, e) {
				if (e) e.stopPropagation();
				const id = parseInt(jobId, 10) || 0;
				jobMenuOpenId.value = jobMenuOpenId.value === id ? 0 : id;
			}

			function closeJobMenu() {
				jobMenuOpenId.value = 0;
			}

			function onDocPointerForJobMenu(e) {
				if (!jobMenuOpenId.value) return;
				const el = e.target && e.target.closest ? e.target.closest('.sok-cs-job-menu') : null;
				if (el) return;
				closeJobMenu();
			}

			function openDeleteConfirm(rowOrJob) {
				const src = rowOrJob || job.value;
				if (!src || !src.id) return;
				if (!canDeleteJobStatus(src.status)) return;
				closeJobMenu();
				deleteTargetJob.value = {
					id: src.id,
					title: jobDisplayTitle(src),
					status: src.status,
				};
				deleteConfirmOpen.value = true;
			}

			async function confirmDeleteJob() {
				const target = deleteTargetJob.value;
				if (!target || !target.id) return;
				const jobId = target.id;
				deleteConfirmOpen.value = false;
				deleteTargetJob.value = null;
				loading.value = true;
				error.value = '';
				info.value = '';
				try {
					await api(ajaxUrl, sessid.value, 'delete_job', { job_id: jobId }, 'POST');
					info.value = 'Задание #' + jobId + ' удалено.';
					if (job.value && job.value.id === jobId) {
						stopPolling();
					}
					highlightedJobId.value = 0;
					await showJobs(true);
				} catch (e) {
					error.value = e.message || String(e);
				} finally {
					loading.value = false;
				}
			}

			function openForkModal() {
				if (!canForkSelectedToDraft.value) return;
				forkRemoveFromSource.value = false;
				forkModalOpen.value = true;
			}

			async function resetCurrentJobToDraft() {
				if (!job.value || !job.value.id || !canResetToDraft.value) return;
				const jobId = job.value.id;
				resetConfirmOpen.value = false;
				loading.value = true;
				error.value = '';
				info.value = '';
				try {
					await api(
						ajaxUrl,
						sessid.value,
						'reset_to_draft',
						{ job_id: jobId },
						'POST'
					);
					info.value = 'Задание #' + jobId + ' сброшено и возвращено на шаг 2 (в черновик). Теперь можно изменить параметры и элементы.';
					await openDraftInWizard(jobId, 2);
				} catch (e) {
					error.value = e.message || String(e);
				} finally {
					loading.value = false;
				}
			}

			async function forkSelectedToNewDraft() {
				if (!job.value || !job.value.id || !canForkSelectedToDraft.value) return;
				const sourceId = job.value.id;
				const itemIds = reviewCheckedItemIds.value;
				const removeFromSource = !!forkRemoveFromSource.value;
				if (!itemIds.length) return;
				forkModalOpen.value = false;
				loading.value = true;
				error.value = '';
				info.value = '';
				try {
					const data = await api(
						ajaxUrl,
						sessid.value,
						'fork_to_draft',
						{
							job_id: sourceId,
							item_ids: itemIds,
							remove_from_source: removeFromSource ? 1 : 0,
						},
						'POST'
					);
					const newJobId = data.job_id || 0;
					if (newJobId > 0) {
						highlightedJobId.value = newJobId;
						const removedNote =
							removeFromSource && data.removed_from_source
								? ' (удалено из исходного задания #' + sourceId + ': ' + data.removed_from_source + ' шт.)'
								: '';
						info.value =
							'Создано новое задание #' +
							newJobId +
							' из выбранных элементов (' +
							itemIds.length +
							' шт.)' +
							removedNote +
							'. Отредактируйте параметры и запустите генерацию.';
						await openDraftInWizard(newJobId, 2);
					}
				} catch (e) {
					error.value = e.message || String(e);
				} finally {
					loading.value = false;
				}
			}

			async function processNextBatch() {
				if (!job.value) return;
				loading.value = true;
				error.value = '';
				try {
					await api(
						ajaxUrl,
						sessid.value,
						'process_batch',
						{ job_id: job.value.id, limit: 15 },
						'POST'
					);
					if (view.value === 'job_wait') {
						await refreshJobWait();
					} else {
						await refreshJob();
					}
				} catch (e) {
					error.value = e.message;
				} finally {
					loading.value = false;
				}
			}

			async function loadJobs() {
				const data = await api(ajaxUrl, sessid.value, 'jobs', {});
				jobsList.value = data.jobs || [];
			}

			async function showJobs(keepInfo) {
				stopPolling();
				view.value = 'jobs';
				job.value = null;
				items.value = [];
				editingJobId.value = 0;
				addingToJobId.value = 0;
				isTestPreview.value = false;
				error.value = '';
				if (!keepInfo) info.value = '';
				loading.value = true;
				try {
					await loadJobs();
					startPollingIfNeeded();
				} catch (e) {
					error.value = e.message;
				} finally {
					loading.value = false;
				}
			}

			function goNextReady() {
				const idx = items.value.findIndex((i) => i.id === currentItemId.value);
				for (let i = idx + 1; i < items.value.length; i++) {
					if (items.value[i].status === 'ready') {
						currentItemId.value = items.value[i].id;
						expandedItemId.value = items.value[i].id;
						loadItemDraft(items.value[i]);
						return;
					}
				}
			}

			function backToPicker() {
				stopPolling();
				view.value = 'picker';
				job.value = null;
				items.value = [];
				highlightedJobId.value = 0;
				isTestPreview.value = false;
				info.value = '';
				loadProducts();
			}

			function backToJobs() {
				highlightedJobId.value = job.value ? job.value.id : highlightedJobId.value;
				showJobs();
			}

			function clipText(s, n) {
				s = String(s == null ? '' : s);
				n = n || 80;
				return s.length > n ? s.slice(0, n) + '…' : s;
			}

			function fieldErrorList(item) {
				const rows = item && item.after && item.after._field_errors;
				return Array.isArray(rows) ? rows : [];
			}

			function jobOnlyEmptyOn() {
				const opts =
					(job.value && job.value.targets && job.value.targets.options) ||
					(job.value && job.value.options) ||
					{};
				return opts.only_empty !== false;
			}

			function targetCodeGroup(code) {
				const t = (job.value && job.value.targets) || {};
				const c = String(code || '');
				if ((t.fields || []).indexOf(c) >= 0) return 'field';
				if ((t.properties || []).indexOf(c) >= 0) return 'property';
				if ((t.seo || []).indexOf(c) >= 0) return 'seo';
				if ((t.images || []).indexOf(c) >= 0) return 'image';
				return '';
			}

			function normCompareText(val) {
				return String(val == null ? '' : val)
					.replace(/\u00a0/g, ' ')
					.replace(/\s+/g, ' ')
					.trim();
			}

			function itemSkippedCodes(item) {
				const rows = item && item.after && item.after._skipped;
				return Array.isArray(rows) ? rows.map(String) : [];
			}

			/**
			 * Поле в целях, но по сути не менялось из‑за «Только пустые поля».
			 * Сигналы: after._skipped, нет ключа в after, либо after === before при only_empty.
			 */
			function isTargetFieldSkipped(item, code, group) {
				if (!item) return false;
				const c = String(code || '');
				if (itemSkippedCodes(item).indexOf(c) >= 0) return true;
				if (!jobOnlyEmptyOn()) return false;
				const g = group || targetCodeGroup(c);
				const before = item.before || {};
				const after = item.after || {};
				if (g === 'field') {
					const b = normCompareText(before.fields && before.fields[c]);
					if (b === '') return false;
					if (!(after.fields && after.fields[c] !== undefined)) return true;
					return normCompareText(after.fields[c]) === b;
				}
				if (g === 'property') {
					const b = normCompareText(before.properties && before.properties[c]);
					if (b === '') return false;
					if (!(after.properties && after.properties[c] !== undefined)) return true;
					return normCompareText(after.properties[c]) === b;
				}
				if (g === 'seo') {
					const b = normCompareText(before.seo && before.seo[c]);
					if (b === '') return false;
					if (!(after.seo && after.seo[c] !== undefined)) return true;
					return normCompareText(after.seo[c]) === b;
				}
				if (g === 'image') {
					const modes =
						((job.value &&
							job.value.targets &&
							job.value.targets.options &&
							job.value.targets.options.images &&
							job.value.targets.options.images.modes) ||
							{});
					if (modes[c] === 'edit') return false;
					const beforeImg = before.images ? before.images[c] : null;
					const hasImage =
						!!beforeImg &&
						!(!beforeImg.id && !beforeImg.src && !beforeImg.tmp);
					if (!hasImage) return false;
					const afterImg = after.images ? after.images[c] : null;
					if (!afterImg) return true;
					const bSrc = imgSrc(beforeImg);
					const aSrc = imgSrc(afterImg);
					return !!bSrc && !!aSrc && bSrc === aSrc;
				}
				return false;
			}

			function compactChanges(item) {
				const t = (job.value && job.value.targets) || {};
				const rows = [];
				(t.fields || []).forEach((c) => {
					if (isTargetFieldSkipped(item, c, 'field')) return;
					const b = (item.before && item.before.fields && item.before.fields[c]) || '';
					const a =
						item.after && item.after.fields && item.after.fields[c] !== undefined
							? item.after.fields[c]
							: b;
					if (String(a) !== String(b)) {
						rows.push({ code: c, group: 'field', before: b, after: a });
					}
				});
				(t.properties || []).forEach((c) => {
					if (isTargetFieldSkipped(item, c, 'property')) return;
					const b =
						(item.before && item.before.properties && item.before.properties[c]) || '';
					const a =
						item.after && item.after.properties && item.after.properties[c] !== undefined
							? item.after.properties[c]
							: b;
					if (String(a) !== String(b)) {
						rows.push({ code: c, group: 'property', before: b, after: a });
					}
				});
				(t.seo || []).forEach((c) => {
					if (isTargetFieldSkipped(item, c, 'seo')) return;
					const b = (item.before && item.before.seo && item.before.seo[c]) || '';
					const a =
						item.after && item.after.seo && item.after.seo[c] !== undefined
							? item.after.seo[c]
							: b;
					if (String(a) !== String(b)) {
						rows.push({ code: c, group: 'seo', before: b, after: a });
					}
				});
				(t.images || []).forEach((c) => {
					if (isTargetFieldSkipped(item, c, 'image')) return;
					const b = item.before && item.before.images ? item.before.images[c] : null;
					const a = item.after && item.after.images ? item.after.images[c] : null;
					if ((a && a.src) !== (b && b.src)) {
						rows.push({ code: c, group: 'image', before: b, after: a });
					}
				});
				return rows;
			}

			function compactSkipped(item) {
				const t = (job.value && job.value.targets) || {};
				const rows = [];
				(t.fields || []).forEach((c) => {
					if (isTargetFieldSkipped(item, c, 'field')) {
						rows.push({ code: c, group: 'field' });
					}
				});
				(t.properties || []).forEach((c) => {
					if (isTargetFieldSkipped(item, c, 'property')) {
						rows.push({ code: c, group: 'property' });
					}
				});
				(t.seo || []).forEach((c) => {
					if (isTargetFieldSkipped(item, c, 'seo')) {
						rows.push({ code: c, group: 'seo' });
					}
				});
				(t.images || []).forEach((c) => {
					if (isTargetFieldSkipped(item, c, 'image')) {
						rows.push({ code: c, group: 'image' });
					}
				});
				return rows;
			}

			function previewThumb(item) {
				const t = (job.value && job.value.targets && job.value.targets.images) || [];
				for (let i = 0; i < t.length; i++) {
					const img = item.after && item.after.images ? item.after.images[t[i]] : null;
					if (img && img.src) return img;
				}
				return null;
			}

			function setDraftField(code, value) {
				const next = Object.assign({}, draftFields.value);
				next[code] = value;
				draftFields.value = next;
			}

			function setDraftProp(code, value) {
				const next = Object.assign({}, draftProps.value);
				next[code] = value;
				draftProps.value = next;
				if (currentItemId.value) {
					rememberProposedEnum(currentItemId.value, code, value);
				}
			}

			function setDraftSeo(code, value) {
				const next = Object.assign({}, draftSeo.value);
				next[code] = value;
				draftSeo.value = next;
			}

			function setFieldApply(code, on) {
				const next = Object.assign({}, fieldApply.value);
				next[code] = !!on;
				fieldApply.value = next;
				syncCurrentDisabledToItem();
			}

			function jobStatusLabel(st) {
				const map = {
					draft: 'черновик',
					queued: 'в очереди',
					running: 'в работе',
					ready: 'готово к проверке',
					done: 'завершено',
					stopped: 'остановлено',
					pending: 'не обработано',
					applied: 'применено',
					rejected: 'без изменений',
					skipped: 'без изменений',
					excluded: 'не в обработке',
					error: 'ошибка',
				};
				return map[st] || st;
			}

			function jobWaitStats() {
				return jobStatsOf({
					stats: (job.value && job.value.stats) || {
						pending: progress.value.pending,
						ready: progress.value.ready,
						applied: progress.value.applied,
						rejected: progress.value.rejected,
						skipped: progress.value.skipped,
						error: progress.value.error,
						total: (items.value || []).length,
					},
				});
			}

			const applyBusy = computed(
				() => !!applyingItemId.value || !!applyingSelected.value
			);

			function jobStatsOf(row) {
				const s = (row && row.stats) || {};
				const rejected = s.rejected || 0;
				const skipped = (s.skipped || 0) + rejected;
				const excluded = s.excluded || 0;
				return {
					pending: s.pending || 0,
					ready: s.ready || 0,
					applied: s.applied || 0,
					rejected: 0,
					skipped: skipped,
					excluded: excluded,
					error: s.error || 0,
					total:
						s.total ||
						(s.pending || 0) +
							(s.ready || 0) +
							(s.applied || 0) +
							skipped +
							excluded +
							(s.error || 0),
				};
			}

			function jobBarSegments(row) {
				const s = jobStatsOf(row);
				const total = s.total || 0;
				if (!total) {
					return [{ key: 'empty', pct: 100, count: 0 }];
				}
				const keys = ['applied', 'ready', 'pending', 'excluded', 'skipped', 'error'];
				return keys
					.map((key) => ({
						key: key,
						count: s[key] || 0,
						pct: Math.round(((s[key] || 0) / total) * 1000) / 10,
					}))
					.filter((seg) => seg.count > 0);
			}

			function jobDonePct(row) {
				const s = jobStatsOf(row);
				const processable = Math.max(0, (s.total || 0) - (s.excluded || 0));
				if (!processable) return 0;
				return Math.round(((processable - (s.pending || 0)) / processable) * 100);
			}

			function jobTargetsShort(row) {
				if (row && row.target_codes && row.target_codes.length) {
					return row.target_codes.join(', ');
				}
				const t = (row && row.targets) || {};
				const parts = []
					.concat(t.fields || [])
					.concat(t.properties || [])
					.concat(t.images || []);
				return parts.join(', ') || '—';
			}

			function jobDisplayTitle(row) {
				const title = String((row && (row.title || (row.targets && row.targets.title))) || '').trim();
				if (title) return title;
				return 'Задание #' + ((row && row.id) || '');
			}

			function jobSectionKey(row) {
				const st = (row && row.status) || 'ready';
				if (st === 'running') return 'running';
				if (st === 'queued') return 'queued';
				if (st === 'draft') return 'draft';
				if (st === 'done') return 'done';
				return 'review'; // ready | stopped
			}

			const jobsSectionCounts = computed(() => {
				const counts = {
					all: 0,
					running: 0,
					queued: 0,
					review: 0,
					draft: 0,
					done: 0,
				};
				(jobsList.value || []).forEach((row) => {
					counts.all++;
					const sec = jobSectionKey(row);
					if (counts[sec] !== undefined) counts[sec]++;
				});
				return counts;
			});

			const jobsFilteredList = computed(() => {
				const f = jobsFilter.value || 'all';
				const rawQ = String(jobsQuery.value || '')
					.trim()
					.toLowerCase()
					.replace(/^#/, '');
				return (jobsList.value || []).filter((row) => {
					const sec = jobSectionKey(row);
					if (f !== 'all' && sec !== f) return false;
					if (!rawQ) return true;
					const title = jobDisplayTitle(row).toLowerCase();
					const idStr = String(row.id || '');
					const brief = String(row.prompt || '').toLowerCase();
					return (
						title.indexOf(rawQ) !== -1 ||
						idStr.indexOf(rawQ) !== -1 ||
						brief.indexOf(rawQ) !== -1
					);
				});
			});

			const jobsBySection = computed(() => {
				const groups = {
					running: [],
					queued: [],
					review: [],
					draft: [],
					done: [],
				};
				jobsFilteredList.value.forEach((row) => {
					const sec = jobSectionKey(row);
					if (groups[sec]) groups[sec].push(row);
				});
				// Queued jobs ordered FIFO by id ascending for queue position
				groups.queued.sort((a, b) => (a.id || 0) - (b.id || 0));
				return groups;
			});

			function setJobsFilter(next) {
				jobsFilter.value = next || 'all';
			}

			function jobTargetsLabelList(row) {
				const codes = (row && row.target_codes) || [];
				if (!codes.length) return 'поля не выбраны';
				return codes
					.slice(0, 3)
					.map((c) => fieldLabel(c, fieldCatalog.value))
					.join(', ') + (codes.length > 3 ? ' +' + (codes.length - 3) : '');
			}

			function jobProcessedCount(row) {
				const s = jobStatsOf(row);
				// Do not count excluded («Не в обработке») as processed.
				return Math.max(0, (s.total || 0) - (s.excluded || 0) - (s.pending || 0));
			}

			function reviewFieldValue(side, code) {
				const item = currentItem.value;
				if (!item) return '—';
				const after = (item.after && item.after.fields) || {};
				const before = (item.before && item.before.fields) || {};
				if (side === 'after') {
					if (after[code] !== undefined) return after[code] || '—';
					return before[code] || '—';
				}
				return before[code] || '—';
			}

			function reviewSeoValue(side, code) {
				const item = currentItem.value;
				if (!item) return '—';
				const after = (item.after && item.after.seo) || {};
				const before = (item.before && item.before.seo) || {};
				if (side === 'after') {
					if (after[code] !== undefined) return after[code] || '—';
					return before[code] || '—';
				}
				return before[code] || '—';
			}

			function reviewPropValue(side, code) {
				const item = currentItem.value;
				if (!item) return '—';
				const after = (item.after && item.after.properties) || {};
				const before = (item.before && item.before.properties) || {};
				if (side === 'after') {
					if (after[code] !== undefined) return after[code] || '—';
					return before[code] || '—';
				}
				return before[code] || '—';
			}

			function reviewImage(side, code) {
				const item = currentItem.value;
				if (!item) return null;
				const bag = side === 'after' ? item.after : item.before;
				return bag && bag.images ? bag.images[code] : null;
			}

			async function onSourceContextChanged() {
				if (suppressIblockWatch.value) return;
				sectionId.value = 0;
				selected.value = [];
				selectAllPage.value = false;
				page.value = 1;
				filterRows.value = [];
				filterDraft.value = [];
				filterOpen.value = false;
				fieldCatalogIblock.value = 0;
				selectedTargets.value = [];
				pickerReady.value = false;
				loadListColumnsFromStorage(iblockId.value);
				try {
					await loadFieldCatalog(true);
				} catch (e) {
					/* catalog loads again on setup open */
				}
				await loadSections();
				await loadPickerList();
				pickerReady.value = true;
			}

			watch(
				() => [iblockId.value, entityType.value],
				() => {
					onSourceContextChanged();
				}
			);

			function scheduleScopePreview(delayMs) {
				if (view.value !== 'setup') return;
				if (scopePreviewTimer) clearTimeout(scopePreviewTimer);
				const ms = typeof delayMs === 'number' ? delayMs : 350;
				scopePreviewTimer = setTimeout(() => {
					refreshScopePreview();
				}, ms);
			}

			/** Пересчёт прогноза после правки промпта: на blur, не на каждый символ. */
			function onPromptEdited() {
				scheduleScopePreview(0);
			}

			watch(
				() => [
					genOptions.value.only_empty,
					genOptions.value.model_text,
					genOptions.value.model_image,
					genOptions.value.images && genOptions.value.images.quality,
					genOptions.value.images && genOptions.value.images.width,
					genOptions.value.images && genOptions.value.images.height,
					genOptions.value.images && genOptions.value.images.check_realism,
					JSON.stringify((genOptions.value.images && genOptions.value.images.by_code) || {}),
					JSON.stringify((genOptions.value.images && genOptions.value.images.modes) || {}),
					selectedIds.value.join(','),
					genFieldCodes.value.join(','),
					genPropertyCodes.value.join(','),
					genImageCodes.value.join(','),
				],
				() => scheduleScopePreview()
			);

			watch(
				() => [reviewFilter.value, progress.value],
				() => {
					const f = reviewFilter.value;
					if (f === 'all') return;
					if (!(progress.value[f] > 0)) {
						reviewFilter.value = 'all';
					}
				}
			);

			onMounted(async () => {
				document.addEventListener('keydown', onStep2Keydown);
				document.addEventListener('pointerdown', onDocPointerForJobMenu, true);
				suppressIblockWatch.value = true;
				try {
					// Boot для списка заданий: config + источники + jobs.
					// Пикер (fields/sections/products) — лениво в ensurePickerReady().
					const cfg = await api(ajaxUrl, sessid.value, 'config');
					if (cfg.config && cfg.config.sessid) {
						sessid.value = cfg.config.sessid;
					}
					if (cfg.config) {
						applyConfigDefaults(cfg.config);
					}
					await loadSources();
					if (!iblockId.value && sources.value.length) {
						iblockId.value = sources.value[0].id;
					}

					if (bootIds.length) {
						await ensurePickerReady();
						replaceSelectedIds(bootIds);

						const onPage = new Set(products.value.map((p) => p.id));
						const missing = bootIds.filter((id) => !onPage.has(id));
						if (missing.length) {
							error.value =
								'Предвыбрано элементов: ' +
								bootIds.length +
								' (часть вне текущей страницы списка — задание возьмёт все ID из ссылки).';
						}
						view.value = 'picker';
					} else if (view.value === 'jobs') {
						await showJobs(true);
					} else {
						try {
							await loadJobs();
						} catch (e) {
							/* list loads again on «К списку» */
						}
					}
				} catch (e) {
					error.value = e.message;
				} finally {
					suppressIblockWatch.value = false;
					booting.value = false;
				}
			});

			onUnmounted(() => {
				document.removeEventListener('keydown', onStep2Keydown);
				document.removeEventListener('pointerdown', onDocPointerForJobMenu, true);
				stopPolling();
				stopTestWaitTimer();
				if (testAbort.value) {
					try {
						testAbort.value.abort();
					} catch (e) {
						/* ignore */
					}
				}
			});


			function jobEntityType(row) {
				if (!row) return 'elements';
				return row.entity_type === 'sections' ? 'sections' : 'elements';
			}

			function jobEntityBadge(row) {
				return jobEntityType(row) === 'sections' ? 'Разделы' : 'Элементы';
			}

			return {
				view,
				loading,
				booting,
				error,
				info,
				sources,
				sourceOptions,
				sourceKey,
				iblockId,
				entityType,
				isSectionsMode,
				entityNoun,
				entityNounOne,
				step1TabLabel,
								sections,
				sectionTree,
				sectionExpanded,
				sectionId,
				products,
				total,
				page,
				pageSize,
				pages,
				q,
				includeSubsections,
				selected,
				selectAllPage,
				selectedIds,
				isSelected,
				toggleSelected,
				listColumns,
				listColumnsOpen,
				listColumnsDraft,
				filterOpen,
				filterRows,
				filterDraft,
				filterActiveCount,
				filterFieldOptions,
				imageLightbox,
				openFilterPanel,
				closeFilterPanel,
				addFilterDraftRow,
				removeFilterDraftRow,
				onFilterFieldChange,
				applyFilterPanel,
				clearFilters,
				removeFilterChip,
				filterChipLabel,
				filterOpsForField,
				filterNeedsValue,
				filterEnumsForField,
				filterUsesEnumSelect,
				openListColumns,
				closeListColumns,
				toggleListColumnDraft,
				onListColDragStart,
				onListColDrop,
				onTableColDragStart,
				onTableColDragOver,
				onTableColDragEnd,
				onTableColDrop,
				startColResize,
				listColStyle,
				tableDragColId,
				tableDragOverColId,
				resizingColId,
				applyListColumns,
				resetListColumns,
				cellValue,
				cellImageSrc,
				openImageLightbox,
				openReviewImageLightbox,
				onLightboxImgLoad,
				closeImageLightbox,
				imageLightboxSizeLabel,
				pageRangeLabel,
				pagerPages,
				goToPage,
				setPageSize,
				step2Hints,
				step2PerField,
				step2Advanced,
				step2Error,
				selectedTargets,
				fieldPickerOpen,
				fieldPickerQuery,
				fieldPickerDraft,
				fieldPromptOpen,
				pickerFields,
				pickerProperties,
				pickerImages,
				genTitle,
				genPrompt,
				genOptions,
				genHasAny,
				hasTextTargets,
				hasPropTargets,
				hasImageTargets,
				showTypeTextHints,
				showTypePropHints,
				showTypeImageHints,
				showTypeHintsSection,
				showPerFieldPanel,
				briefEmptyWarning,
				hasPreviewTextTarget,
				hasHtmlTextTargets,
				isHtmlField,
				isHtmlTarget,
				textDefaultFormat,
				textFieldFormat,
				jobTextFieldFormat,
				htmlEditorPreferredMode,
				textFieldHasCustomFormat,
				setTextDefaultFormat,
				setTextFieldFormat,
				previewPictureConflict,
				perFieldPromptCount,
				imageOptsSummary,
				templatesOpen,
				templates,
				placeholders,
				templateQuery,
				templateApplyTarget,
				filteredTemplates,
				templateSaveOpen,
				templateSaveTarget,
				templateSaveName,
				templateSavePurpose,
				templateSaveTags,
				templateTargetLabel,
				promptVarsOpen,
				varsQuery,
				varsCatalog,
				filteredVars,
				varsFields,
				varsProperties,
				varsSeo,
				pickerSeo,
				hasSeoTargets,
				genSeoCodes,
				draftSeo,
				draftSeoDirty,
				setDraftSeo,
				reviewSeoValue,
				markPromptTarget,
				openVarsPopup,
				closeVarsPopup,
				step2Test,
				step2TestOpen,
				reviewMode,
				reviewFilter,
				reviewSelected,
				expandedItemId,
				draftFields,
				draftFieldDirty,
				draftPropDirty,
				hasDraftChanges,
				draftProps,
				fieldApply,
				jobsList,
				jobsFilter,
				jobsQuery,
				jobsSectionCounts,
				jobsFilteredList,
				jobsBySection,
				setJobsFilter,
				jobTargetsLabelList,
				jobProcessedCount,
				highlightedJobId,
				filteredReviewItems,
				reviewSelectedCount,
				reviewCheckedCount,
				reviewAllChecked,
				reviewHasCheckableItems,
				resetConfirmOpen,
				trialConfirmOpen,
				forkModalOpen,
				forkRemoveFromSource,
				deleteConfirmOpen,
				deleteTargetJob,
				jobMenuOpenId,
				openResetConfirm,
				openDeleteConfirm,
				confirmDeleteJob,
				toggleJobMenu,
				closeJobMenu,
				canDeleteJobStatus,
				canDeleteCurrentJob,
				openForkModal,
				openTrialConfirm,
				confirmTrialStart,
				continueAfterTrial,
				backToParamsFromTrial,
				jobTrialPhase,
				isTrialMode,
				isTrialAwaitingContinue,
				trialFirstElementMeta,
				queuePct,
				job,
				items,
				currentItemId,
				currentItem,
				progress,
				jobTargetsSummary,
				statusBadge,
				imgSrc,
				fieldLabel: (code) => fieldLabel(code, fieldCatalog.value),
				catalogMeta,
				isEnumTarget,
				propsCreateNewAllowed,
				propsCreateNewInJob,
				setPropCreateNew,
				enumOptionValue,
				isNewEnumValue,
				enumDraftOptions,
				enumDraftNewOptions,
				enumDraftExistingOptions,
				removeTarget,
				dropPreviewPictureTarget,
				picturePolicy,
				openFieldPicker,
				closeFieldPicker,
				togglePickerGroup,
				applyFieldPicker,
				toggleFieldPrompt,
				setFieldPrompt,
				imageFieldMode,
				setImageFieldMode,
				imageFieldSize,
				imageFieldHasCustomSize,
				imageFieldSizeLabel,
				setImageFieldSize,
				openTemplates,
				closeTemplates,
				applyTemplate,
				insertPlaceholder,
				openSaveTemplate,
				saveCurrentAsTemplate,
				deleteTemplate,
				toggleAllPage,
				selectAllByFilter,
				selectAllSectionsOnLevel,
				selectEntireSectionTree,
				clearSelection,
				clampImageDefaultSize,
				imageMaxEdge,
				imageApiSizesLabel,
				imageMaxSizeLabel,
				imageSizeClampNote,
				imageFieldSizeClampNote,
				aiRequestPreviewOpen,
				aiRequestPreview,
				aiRequestPreviewLoading,
				openAiRequestPreview,
				closeAiRequestPreview,
				formatAiRequestPreview,
				toggleSectionExpand,
				selectSection,
				loadProducts,
				loadPickerList,
								openStep2,
				closeStep2,
				stepTitle,
				workspaceTitle,
				showJobSteps,
				activeJobStep,
				canGoJobStep1,
				canGoJobStep2,
				canGoJobStep3,
				goJobStep,
				jobStarted,
				currentJobId,
				startNewJob,
				startDraftJob,
				beginAddElements,
				confirmAddElements,
				saveJobFromStep2,
				runJobFromStep2,
				testSingleFromStep2,
				backToStep2FromTest,
				refreshScopePreview,
				scheduleScopePreview,
				onPromptEdited,
				scopePreview,
				scopeWorkSummary,
				scopePreviewOpen,
				scopePreviewLoading,
				selectingAllLoading,
				editingJobId,
				addingToJobId,
				canEditJobParams,
				canResetToDraft,
				canForkSelectedToDraft,
				resetCurrentJobToDraft,
				forkSelectedToNewDraft,
				canEditItemResult,
				jobParamsOpen,
				openDraftInWizard,
				cancelTestWait,
				formatElapsed,
				testWait,
				openJob,
				enterReview,
				itemProcessLabel,
				itemIsProcessing,
				stopCurrentJob,
				resumeJob,
				jobIsActivelyGenerating,
				jobWaitStats,
				isTestPreview,
				applyingItemId,
				applyingSelected,
				applyBusy,
				applyItem,
				applyCurrent,
				applyAllReady,
				applySelected,
				rollbackItem,
				processNextBatch,
				showJobs,
				backToJobs,
				jobStatsOf,
				jobBarSegments,
				jobDonePct,
				toggleReviewItem,
				toggleReviewAll,
				itemApplyIsPartial,
				expandItem,
				saveCurrentDraft,
				saveDraftClicked,
				setDraftField,
				setDraftProp,
				setFieldApply,
				clipText,
				isTargetFieldSkipped,
				compactChanges,
				compactSkipped,
				fieldErrorList,
				previewThumb,
				jobStatusLabel,
				jobTargetsShort,
				jobDisplayTitle,
				jobEntityType,
				jobEntityBadge,
				backToPicker,
				reviewFieldValue,
				reviewPropValue,
				reviewImage,
				wallet,
				aiModels,
				modelsLoading,
				refreshAiModels,
				formatRub,
				shownEstimate,
				hasTitleWalletSlot,
				modelPresets,
				modelTariffs,
				promptLimits,
				briefCharsLeft,
				activePresetHint,
				selectedTargetsShort,
				applyModelPreset,
				enableExpertModels,
				historyUrl,
				openWalletHistory,
				openTariffs,
			};
		},
		template: `
		<div class="sok-cs-root">
			<div v-if="booting" class="sok-cs-boot-screen" role="status" aria-live="polite">
				<div class="sok-cs-wait-spinner" aria-hidden="true"></div>
				<p>Загрузка Контент-студии…</p>
			</div>
			<template v-else>
			<teleport to="#sok-cs-title-wallet-slot" :disabled="!hasTitleWalletSlot">
				<button
					type="button"
					class="sok-cs-header-wallet"
					:title="'Баланс: ' + formatRub(wallet.available) + ' · Открыть историю операций'"
					@click="openWalletHistory"
				>
					<cs-icon name="wallet" :size="15"></cs-icon>
					<span class="sok-cs-header-wallet-label">Баланс:</span>
					<strong class="sok-cs-header-wallet-val">{{ formatRub(wallet.available) }}</strong>
				</button>
			</teleport>
			<div class="sok-cs-top">
				<div class="sok-cs-top-row sok-cs-top-head">
					<div class="sok-cs-brand">
						<div>
							<div>
								{{ workspaceTitle }}
								<span v-if="showJobSteps && job && job.status" class="sok-cs-badge" :class="statusBadge(job.status, 'job')" style="margin-left:8px;font-weight:600">{{ jobStatusLabel(job.status) }}</span>
								<span v-if="showJobSteps" class="sok-cs-badge" :class="isSectionsMode ? 'warn' : 'muted'" style="margin-left:6px;font-weight:600">{{ isSectionsMode ? 'Разделы' : 'Элементы' }}</span>
							</div>
							<p v-if="view==='jobs' && jobsList.length" class="sok-cs-jl-summary">
								<button type="button" class="sok-cs-jl-sum-chip" @click="setJobsFilter('running')"><b>{{ jobsSectionCounts.running }}</b> в работе</button>
								<span class="sok-cs-jl-dot" aria-hidden="true">·</span>
								<button type="button" class="sok-cs-jl-sum-chip" @click="setJobsFilter('queued')"><b>{{ jobsSectionCounts.queued }}</b> в очереди</button>
								<span class="sok-cs-jl-dot" aria-hidden="true">·</span>
								<button type="button" class="sok-cs-jl-sum-chip" @click="setJobsFilter('review')"><b>{{ jobsSectionCounts.review }}</b> ждут проверки</button>
							</p>
						</div>
					</div>
					<div class="sok-cs-actions">
						<template v-if="showJobSteps">
							<button
								v-if="canDeleteCurrentJob"
								type="button"
								class="sok-cs-btn sok-cs-btn-icon sok-cs-btn-quiet"
								:disabled="loading || applyBusy"
								title="Удалить задание"
								aria-label="Удалить задание"
								@click="openDeleteConfirm()"
							><cs-icon name="trash"></cs-icon></button>
							<button
								type="button"
								class="sok-cs-btn"
								:disabled="loading || applyBusy"
								@click="showJobs()"
							><cs-icon name="list"></cs-icon> К списку</button>
						</template>
						<template v-else-if="view==='jobs'">
							<label class="sok-cs-jl-search">
								<cs-icon name="search" :size="14"></cs-icon>
								<input type="search" v-model="jobsQuery" placeholder="Поиск по названию или #id" autocomplete="off">
							</label>
							<button type="button" class="sok-cs-btn sok-cs-btn-primary" @click="startNewJob"><cs-icon name="plus"></cs-icon> Новое задание</button>
						</template>
					</div>
				</div>
				<div
					class="sok-cs-top-row sok-cs-top-tools"
					v-if="showJobSteps || view==='test_wait'"
				>
					<div class="sok-cs-nav" v-if="showJobSteps">
						<button
							type="button"
							class="sok-cs-nav-btn"
							:class="{active: activeJobStep===1}"
							:disabled="loading || !canGoJobStep1"
							:title="canGoJobStep1 ? (isSectionsMode ? 'Состав разделов задания' : 'Состав элементов задания') : (isSectionsMode ? 'После запуска генерации состав разделов менять нельзя' : 'После запуска генерации состав элементов менять нельзя')"
							@click="goJobStep(1)"
						>{{ step1TabLabel }}</button>
						<button
							type="button"
							class="sok-cs-nav-btn"
							:class="{active: activeJobStep===2}"
							:disabled="loading || !canGoJobStep2"
							title="Параметры и цели генерации"
							@click="goJobStep(2)"
						>2. Параметры</button>
						<button
							type="button"
							class="sok-cs-nav-btn"
							:class="{active: activeJobStep===3}"
							:disabled="loading || !canGoJobStep3"
							:title="canGoJobStep3 ? 'Результаты и ответы ИИ' : 'Доступно после запуска задания'"
							@click="goJobStep(3)"
						>3. Результаты</button>
					</div>
					<div class="sok-cs-actions">
						<template v-if="view==='picker'">
							<span class="sok-cs-badge">выбрано: {{ selectedIds.length }}</span>
							<button v-if="currentJobId" type="button" class="sok-cs-btn" :disabled="loading" @click="goJobStep(2)"><cs-icon name="arrowLeft"></cs-icon> К параметрам</button>
							<button
								v-if="addingToJobId"
								type="button"
								class="sok-cs-btn sok-cs-btn-primary"
								:disabled="loading || !selectedIds.length"
								@click="confirmAddElements"
							><cs-icon name="plus"></cs-icon> Добавить в задание</button>
							<button
								v-else
								class="sok-cs-btn sok-cs-btn-primary"
								:disabled="loading || !selectedIds.length"
								@click="goJobStep(2)"
							>Далее <cs-icon name="arrowRight"></cs-icon></button>
						</template>
						<template v-else-if="view==='setup'">
							<button type="button" class="sok-cs-btn" :disabled="loading || !genHasAny || !canEditJobParams" @click="saveJobFromStep2"><cs-icon name="save"></cs-icon> Сохранить</button>
							<button type="button" class="sok-cs-btn" :disabled="loading || !genHasAny || !canEditJobParams" @click="openTrialConfirm"><cs-icon name="test"></cs-icon> {{ isSectionsMode ? 'Проверить на 1 разделе' : 'Проверить на 1' }}</button>
							<button type="button" class="sok-cs-btn sok-cs-btn-primary" :disabled="loading || !genHasAny || !canEditJobParams" @click="runJobFromStep2"><cs-icon name="play"></cs-icon> Запустить</button>
						</template>
						<template v-else-if="view==='test_wait'">
							<button type="button" class="sok-cs-btn" @click="cancelTestWait">{{ testWait.error ? '← К параметрам' : 'Отменить' }}</button>
						</template>
						<template v-else-if="view==='review' && isTestPreview">
							<button type="button" class="sok-cs-btn" :disabled="loading" @click="backToStep2FromTest"><cs-icon name="arrowLeft"></cs-icon> К параметрам</button>
							<button type="button" class="sok-cs-btn sok-cs-btn-primary" :disabled="loading || !genHasAny" @click="runJobFromStep2"><cs-icon name="play"></cs-icon> Запустить на всех выбранных</button>
						</template>
						<template v-else-if="view==='review' && isTrialAwaitingContinue">
							<button type="button" class="sok-cs-btn" :disabled="loading" @click="backToParamsFromTrial"><cs-icon name="arrowLeft"></cs-icon> К параметрам</button>
							<button type="button" class="sok-cs-btn sok-cs-btn-primary" :disabled="loading" @click="continueAfterTrial"><cs-icon name="play"></cs-icon> Продолжить для остальных</button>
						</template>
						<template v-else-if="view==='review'">
							<button
								v-if="job && job.status==='running' && progress.pending"
								type="button"
								class="sok-cs-btn"
								:disabled="loading"
								@click="stopCurrentJob"
							><cs-icon name="stop"></cs-icon> Остановить генерацию</button>
							<button
								v-if="job && job.status==='stopped' && progress.pending"
								type="button"
								class="sok-cs-btn sok-cs-btn-primary"
								:disabled="loading || applyBusy"
								@click="resumeJob(job.id)"
							><cs-icon name="play"></cs-icon> Продолжить генерацию</button>
							<button
								type="button"
								class="sok-cs-btn"
								:disabled="loading || applyBusy || !canResetToDraft"
								:title="canResetToDraft ? 'Отменить результаты шага 3 и вернуть задание на шаг 2 для изменения параметров и повторного запуска' : 'Недоступно, если есть применённые элементы или идёт генерация'"
								@click="openResetConfirm"
							>↺ Сбросить всё (на шаг 2)</button>
							<button
								type="button"
								class="sok-cs-btn"
								:disabled="loading || applyBusy || !canForkSelectedToDraft"
								:title="canForkSelectedToDraft ? (isSectionsMode ? 'Создать новое задание с выбранными разделами (текущие параметры будут скопированы)' : 'Создать новое задание с выбранными элементами (текущие параметры будут скопированы)') : (isSectionsMode ? 'Отметьте неприменённые разделы галочками для нового задания' : 'Отметьте неприменённые элементы галочками для нового задания')"
								@click="openForkModal"
							><cs-icon name="plus"></cs-icon> В новое задание ({{ reviewCheckedCount }})</button>
							<button
								class="sok-cs-btn sok-cs-btn-ok"
								:class="{ 'is-loading': applyingSelected }"
								:disabled="loading || applyBusy || !reviewSelectedCount || (job && job.status==='running' && progress.pending && !progress.ready)"
								@click="applySelected"
							>
								<span v-if="applyingSelected" class="sok-cs-btn-spinner"></span>
								<cs-icon v-else name="check"></cs-icon>
								Применить отмеченные ({{ reviewSelectedCount }})
							</button>
						</template>
					</div>
				</div>
			</div>

			<div v-if="error" class="sok-cs-error">{{ error }}</div>
			<div v-if="info && !error" class="sok-cs-badge ok" style="margin:0 16px 12px;display:inline-flex">{{ info }}</div>

			<div v-if="view==='picker'" class="sok-cs-layout">
				<aside class="sok-cs-side">
					<p class="sok-cs-label">Источник</p>
					<select class="sok-cs-select" v-model="sourceKey">
						<option v-for="s in sourceOptions" :key="s.key" :value="s.key">{{ s.label }}</option>
					</select>

					<p class="sok-cs-label">{{ isSectionsMode ? 'Навигация' : 'Разделы' }}</p>
					<ul class="sok-cs-tree">
						<li class="sok-cs-tree-node">
							<div class="sok-cs-tree-row" :class="{ active: sectionId===0 }">
								<span class="sok-cs-tree-twist spacer"></span>
								<button type="button" class="sok-cs-tree-label" :class="{active: sectionId===0}" @click="selectSection(0)">{{ isSectionsMode ? 'Разделы верхнего уровня' : 'Все элементы' }}</button>
							</div>
						</li>
						<section-tree-node
							v-for="sec in sectionTree"
							:key="sec.id"
							:node="sec"
							:section-id="sectionId"
							:expanded="sectionExpanded"
							@select="selectSection"
							@toggle="toggleSectionExpand"
						/>
					</ul>
				</aside>

				<main class="sok-cs-main">
					<div class="sok-cs-toolbar sok-cs-list-toolbar">
						<input class="sok-cs-input" v-model="q" placeholder="Поиск по названию" @keyup.enter="page=1; loadProducts()">
						<button
							type="button"
							class="sok-cs-btn"
							:class="{ 'is-active': filterOpen || filterActiveCount }"
							@click="filterOpen ? closeFilterPanel() : openFilterPanel()"
							title="Фильтр по полям"
						>
							<cs-icon name="filter"></cs-icon>
							Фильтр<span v-if="filterActiveCount" class="sok-cs-chip-count">{{ filterActiveCount }}</span>
						</button>
						<label v-if="!isSectionsMode && sectionId > 0" title="Показывать товары из вложенных разделов">
							<input
								type="checkbox"
								v-model="includeSubsections"
								@change="page=1; loadPickerList()"
							> включая подразделы
						</label>
						<button
							type="button"
							class="sok-cs-btn"
							:class="{ 'is-loading': selectingAllLoading }"
							:disabled="loading || selectingAllLoading || (isSectionsMode ? !sections.length && !total : !total)"
							@click="selectAllByFilter"
							:title="isSectionsMode ? 'Выбрать все разделы по текущему фильтру и уровню навигации' : 'Выбрать все элементы по текущему фильтру и разделу'"
						>
							<span v-if="selectingAllLoading" class="sok-cs-btn-spinner" aria-hidden="true"></span>
							{{ selectingAllLoading ? 'Выбираем…' : 'Выбрать все по фильтру' }}
						</button>
						<button
							type="button"
							class="sok-cs-btn"
							:disabled="loading || !selectedIds.length"
							@click="clearSelection"
							title="Снять все галочки выбора"
						>Снять выбор</button>
					</div>

					<div v-if="filterActiveCount && !filterOpen" class="sok-cs-filter-chips">
						<span v-for="(row, idx) in filterRows" :key="'fc'+idx" class="sok-cs-filter-chip">
							{{ filterChipLabel(row) }}
							<button type="button" class="sok-cs-filter-chip-x" @click="removeFilterChip(idx)" title="Снять">×</button>
						</span>
						<button type="button" class="sok-cs-link" @click="clearFilters">Сбросить</button>
					</div>

					<div v-if="filterOpen" class="sok-cs-filter-panel">
						<div class="sok-cs-filter-panel-head">
							<strong>Фильтр</strong>
							<span class="sok-cs-muted">{{ isSectionsMode ? 'поля и условия для разделов' : 'поля и условия — как в списке элементов Битрикс' }}</span>
						</div>
						<div class="sok-cs-filter-rows">
							<div v-for="(row, idx) in filterDraft" :key="'fd'+idx" class="sok-cs-filter-row">
								<select class="sok-cs-select" v-model="row.field" @change="onFilterFieldChange(row)">
									<option v-for="opt in filterFieldOptions" :key="'ff'+opt.code" :value="opt.code">{{ opt.name }}</option>
								</select>
								<select class="sok-cs-select" v-model="row.op" @change="onFilterFieldChange(row)">
									<option v-for="op in filterOpsForField(row.field)" :key="op.op" :value="op.op">{{ op.label }}</option>
								</select>
								<select
									v-if="filterNeedsValue(row.op) && filterUsesEnumSelect(row)"
									class="sok-cs-select"
									v-model="row.value"
								>
									<option v-for="en in filterEnumsForField(row.field)" :key="'fe'+en.id" :value="en.xml_id || en.id">{{ en.value }}</option>
								</select>
								<input
									v-else-if="filterNeedsValue(row.op)"
									class="sok-cs-input"
									v-model="row.value"
									placeholder="Значение"
									@keyup.enter="applyFilterPanel"
								>
								<span v-else class="sok-cs-filter-novalue"></span>
								<button type="button" class="sok-cs-btn sok-cs-btn-icon" @click="removeFilterDraftRow(idx)" title="Удалить условие">×</button>
							</div>
						</div>
						<div class="sok-cs-filter-panel-foot">
							<div class="sok-cs-filter-panel-links">
								<button type="button" class="sok-cs-link" @click="addFilterDraftRow">+ Добавить поле</button>
								<button v-if="filterActiveCount" type="button" class="sok-cs-link" @click="clearFilters">Сбросить фильтр</button>
							</div>
							<div class="sok-cs-filter-panel-actions">
								<button type="button" class="sok-cs-btn" @click="closeFilterPanel">Отменить</button>
								<button type="button" class="sok-cs-btn sok-cs-btn-primary" @click="applyFilterPanel">Найти</button>
							</div>
						</div>
					</div>

					<div v-if="!products.length && !loading" class="sok-cs-empty">{{ isSectionsMode ? (sectionId > 0 ? 'Нет подразделов' : 'Нет разделов верхнего уровня') : 'Нет товаров по фильтру' }}</div>

					<div v-else class="sok-cs-list-wrap">
					<table class="sok-cs-table sok-cs-list-table" :class="{ 'is-resizing': !!resizingColId }">
						<thead>
							<tr>
								<th class="sok-cs-col-check">
									<div class="sok-cs-col-check-tools">
										<input type="checkbox" v-model="selectAllPage" @change="toggleAllPage" title="Выбрать всё на странице">
										<button type="button" class="sok-cs-cols-gear" @click="openListColumns" title="Настройка колонок списка" aria-label="Настройка колонок">
											<svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
												<path d="M19.14 12.94c.04-.31.06-.63.06-.94s-.02-.63-.06-.94l2.03-1.58a.49.49 0 0 0 .12-.61l-1.92-3.32a.49.49 0 0 0-.59-.22l-2.39.96c-.5-.38-1.04-.7-1.63-.94l-.36-2.54A.49.49 0 0 0 13.96 2h-3.92a.49.49 0 0 0-.48.41l-.36 2.54c-.59.24-1.13.56-1.63.94l-2.39-.96a.49.49 0 0 0-.59.22L2.67 8.87a.49.49 0 0 0 .12.61l2.03 1.58c-.04.31-.06.63-.06.94s.02.63.06.94l-2.03 1.58a.49.49 0 0 0-.12.61l1.92 3.32c.12.22.37.29.59.22l2.39-.96c.5.38 1.04.7 1.63.94l.36 2.54c.05.24.24.41.48.41h3.92c.24 0 .44-.17.48-.41l.36-2.54c.59-.24 1.13-.56 1.63-.94l2.39.96c.22.08.47 0 .59-.22l1.92-3.32a.49.49 0 0 0-.12-.61l-2.03-1.58zM12 15.6A3.6 3.6 0 1 1 12 8.4a3.6 3.6 0 0 1 0 7.2z"/>
											</svg>
										</button>
									</div>
								</th>
								<th
									v-for="col in listColumns"
									:key="'th'+col.id"
									class="sok-cs-th"
									:class="{
										'is-dragging': tableDragColId === col.id,
										'is-drag-over': tableDragOverColId === col.id && tableDragColId !== col.id,
										'is-resizing-col': resizingColId === col.id
									}"
									:data-col="col.id"
									:style="listColStyle(col, true)"
									:title="(col.hint || col.label) + ' — перетащите заголовок, чтобы изменить порядок'"
									draggable="true"
									@dragstart="onTableColDragStart(col.id, $event)"
									@dragover.prevent="onTableColDragOver(col.id)"
									@drop.prevent="onTableColDrop(col.id)"
									@dragend="onTableColDragEnd"
								>
									<span class="sok-cs-th-label">{{ col.label }}</span>
									<span
										class="sok-cs-col-resize"
										title="Изменить ширину"
										@mousedown="startColResize(col, $event)"
										@dragstart.prevent
									></span>
								</th>
							</tr>
						</thead>
						<tbody>
							<tr v-for="p in products" :key="p.id">
								<td class="sok-cs-col-check"><input type="checkbox" :checked="isSelected(p.id)" @change="toggleSelected(p.id, $event.target.checked)"></td>
								<td v-for="col in listColumns" :key="'td'+p.id+col.id" :data-col="col.id" :style="listColStyle(col, false)">
									<template v-if="col.id === 'photo' || col.data_type === 'image' || col.group === 'image'">
										<button
											v-if="cellImageSrc(p, col)"
											type="button"
											class="sok-cs-thumb-btn"
											:title="'Увеличить'"
											@click="openImageLightbox(p, col)"
										>
											<img class="sok-cs-thumb" :src="cellImageSrc(p, col)" alt="">
										</button>
										<span v-else class="sok-cs-thumb placeholder">нет</span>
									</template>
									<template v-else-if="col.id === 'name'">
										<div>
											<a
												v-if="p.detail_url"
												class="sok-cs-product-link"
												:href="p.detail_url"
												target="_blank"
												rel="noopener noreferrer"
												:title="(isSectionsMode ? 'Открыть карточку раздела #' : 'Открыть карточку элемента #') + p.id"
												@click.stop
											>{{ p.name }} <cs-icon name="external" :size="12"></cs-icon></a>
											<span v-else>{{ p.name }}</span>
										</div>
										<div class="sok-cs-muted" style="font-size:12px">
											<a
												v-if="p.detail_url"
												class="sok-cs-product-link sok-cs-product-link-id"
												:href="p.detail_url"
												target="_blank"
												rel="noopener noreferrer"
												@click.stop
											>#{{ p.id }}</a>
											<template v-else>#{{ p.id }}</template>
										</div>
									</template>
									<template v-else-if="col.id === 'filled'">
										<span class="sok-cs-badge" :class="p.has_preview_text ? 'ok' : 'warn'" :title="isSectionsMode ? 'Описание (DESCRIPTION)' : 'Анонс (PREVIEW_TEXT)'">{{ p.has_preview_text ? 'текст' : 'нет текста' }}</span>
										<span class="sok-cs-badge" :class="p.has_image ? 'ok' : 'warn'" :title="isSectionsMode ? 'Картинка раздела (PICTURE)' : 'Картинка анонса (PREVIEW_PICTURE)'">{{ p.has_image ? 'фото' : 'нет фото' }}</span>
									</template>
									<template v-else-if="(col.code || col.id) === 'ACTIVE'">
										<span class="sok-cs-badge" :class="cellValue(p, col) === 'Да' ? 'ok' : 'muted'">{{ cellValue(p, col) }}</span>
									</template>
									<template v-else>{{ cellValue(p, col) }}</template>
								</td>
							</tr>
						</tbody>
					</table>
					</div>

					<div class="sok-cs-pager">
						<div class="sok-cs-pager-info">
							<span>{{ pageRangeLabel }}</span>
							<span v-if="selectedIds.length" class="sok-cs-pager-selected">· выбрано {{ selectedIds.length }}</span>
						</div>
						<div class="sok-cs-pager-nav" v-if="pages > 1">
							<button type="button" class="sok-cs-btn sok-cs-pager-btn" :disabled="page<=1 || loading" @click="goToPage(1)" title="Первая страница">«</button>
							<button type="button" class="sok-cs-btn sok-cs-pager-btn" :disabled="page<=1 || loading" @click="goToPage(page-1)" title="Предыдущая">‹</button>
							<template v-for="(p, idx) in pagerPages" :key="'pg'+idx+p">
								<span v-if="p === '…'" class="sok-cs-pager-ellipsis">…</span>
								<button
									v-else
									type="button"
									class="sok-cs-btn sok-cs-pager-btn"
									:class="{ 'is-active': page === p }"
									:disabled="loading"
									@click="goToPage(p)"
								>{{ p }}</button>
							</template>
							<button type="button" class="sok-cs-btn sok-cs-pager-btn" :disabled="page>=pages || loading" @click="goToPage(page+1)" title="Следующая">›</button>
							<button type="button" class="sok-cs-btn sok-cs-pager-btn" :disabled="page>=pages || loading" @click="goToPage(pages)" title="Последняя страница">»</button>
						</div>
						<div class="sok-cs-pager-tools">
							<label class="sok-cs-pager-size">
								<span>На странице</span>
								<select class="sok-cs-select" :value="pageSize" :disabled="loading" @change="setPageSize($event.target.value)">
									<option :value="10">10</option>
									<option :value="20">20</option>
									<option :value="50">50</option>
									<option :value="100">100</option>
								</select>
							</label>
						</div>
					</div>
				</main>
			</div>

			<div v-else-if="view==='test_wait'" class="sok-cs-wait">
				<div class="sok-cs-wait-card" :class="{ 'is-error': !!testWait.error }">
					<div class="sok-cs-wait-spinner" aria-hidden="true"></div>
					<h2>{{ testWait.error ? 'Проверка не выполнена' : 'ИИ обрабатывает товар' }}</h2>
					<p class="sok-cs-wait-product">
						<strong>{{ testWait.elementName }}</strong>
						<span class="sok-cs-muted">#{{ testWait.elementId }}</span>
					</p>
					<p v-if="!testWait.error" class="sok-cs-wait-phase">{{ testWait.phase }}</p>
					<p v-if="!testWait.error" class="sok-cs-wait-timer">Прошло: {{ formatElapsed(testWait.elapsedSec) }}</p>
					<div v-if="testWait.error" class="sok-cs-error" style="margin:12px 0">{{ testWait.error }}</div>
					<ul v-if="!testWait.error" class="sok-cs-wait-hints">
						<li>Это пробный прогон — в каталог ничего не записывается</li>
						<li>После ответа откроется экран сравнения «Было → Стало»</li>
						<li v-if="selectedTargets.length">Поля: {{ selectedTargetsShort }}</li>
					</ul>
					<div class="sok-cs-wait-actions">
						<button type="button" class="sok-cs-btn" @click="cancelTestWait">{{ testWait.error ? '← К параметрам' : 'Отменить проверку' }}</button>
						<button v-if="testWait.error" type="button" class="sok-cs-btn sok-cs-btn-primary" :disabled="loading" @click="testSingleFromStep2">Повторить</button>
					</div>
				</div>
			</div>

			<div v-else-if="view==='jobs'" class="sok-cs-jobs sok-cs-jl">
				<nav v-if="jobsList.length" class="sok-cs-jl-filters" aria-label="Фильтр по статусу">
					<button type="button" class="sok-cs-jl-chip" :class="{ 'is-on': jobsFilter==='all' }" @click="setJobsFilter('all')">Все <span>{{ jobsSectionCounts.all }}</span></button>
					<button v-if="jobsSectionCounts.running" type="button" class="sok-cs-jl-chip" :class="{ 'is-on': jobsFilter==='running' }" @click="setJobsFilter('running')">В работе <span>{{ jobsSectionCounts.running }}</span></button>
					<button v-if="jobsSectionCounts.queued" type="button" class="sok-cs-jl-chip" :class="{ 'is-on': jobsFilter==='queued' }" @click="setJobsFilter('queued')">Очередь <span>{{ jobsSectionCounts.queued }}</span></button>
					<button v-if="jobsSectionCounts.review" type="button" class="sok-cs-jl-chip" :class="{ 'is-on': jobsFilter==='review' }" @click="setJobsFilter('review')">Проверка <span>{{ jobsSectionCounts.review }}</span></button>
					<button v-if="jobsSectionCounts.draft" type="button" class="sok-cs-jl-chip" :class="{ 'is-on': jobsFilter==='draft' }" @click="setJobsFilter('draft')">Черновики <span>{{ jobsSectionCounts.draft }}</span></button>
					<button v-if="jobsSectionCounts.done" type="button" class="sok-cs-jl-chip" :class="{ 'is-on': jobsFilter==='done' }" @click="setJobsFilter('done')">Завершённые <span>{{ jobsSectionCounts.done }}</span></button>
				</nav>

				<div v-if="!jobsList.length" class="sok-cs-jl-empty">
					Пока нет заданий. Нажмите «Новое задание», выберите товары или разделы и запустите обработку.
				</div>
				<div v-else-if="!jobsFilteredList.length" class="sok-cs-jl-empty">
					Ничего не найдено по этому фильтру или поиску.
				</div>

				<div v-else class="sok-cs-jl-body">
					<section v-if="jobsBySection.running.length" class="sok-cs-jl-sec">
						<h2 class="sok-cs-jl-sec-label">Сейчас в работе</h2>
						<article
							v-for="row in jobsBySection.running"
							:key="'run'+row.id"
							class="sok-cs-jl-card sok-cs-jl-card-live"
							:class="{ highlight: highlightedJobId === row.id }"
						>
							<div class="sok-cs-jl-card-head">
								<span class="sok-cs-jl-status sok-cs-jl-status-run" title="В работе">
									<span class="sok-cs-jl-spin" aria-hidden="true"></span>
									В работе
								</span>
								<div class="sok-cs-jl-card-main">
									<strong class="sok-cs-jl-name">{{ jobDisplayTitle(row) }}</strong>
									<span class="sok-cs-badge" :class="jobEntityType(row)==='sections' ? 'warn' : 'muted'" style="margin-left:6px;font-weight:600">{{ jobEntityBadge(row) }}</span>
									<p class="sok-cs-jl-meta">#{{ row.id }} · {{ jobTargetsLabelList(row) }} · {{ row.date_create || '' }}</p>
								</div>
								<div class="sok-cs-jl-card-side">
									<span class="sok-cs-jl-progress-num">{{ jobProcessedCount(row) }} / {{ jobStatsOf(row).total }} · {{ jobDonePct(row) }}%</span>
									<button type="button" class="sok-cs-btn sok-cs-btn-primary" :disabled="loading" @click="openJob(row.id)">Открыть прогресс</button>
								</div>
							</div>
							<div class="sok-cs-jl-bar" aria-hidden="true">
								<span class="sok-cs-jl-bar-fill" :style="{ width: jobDonePct(row) + '%' }"></span>
							</div>
							<div class="sok-cs-jl-live-stats">
								<span v-if="jobStatsOf(row).ready">готово {{ jobStatsOf(row).ready }}</span>
								<span v-if="jobStatsOf(row).applied">применено {{ jobStatsOf(row).applied }}</span>
								<span v-if="jobStatsOf(row).pending">ожидает {{ jobStatsOf(row).pending }}</span>
								<span v-if="jobStatsOf(row).error">ошибки {{ jobStatsOf(row).error }}</span>
							</div>
						</article>
					</section>

					<section v-if="jobsBySection.queued.length" class="sok-cs-jl-sec">
						<h2 class="sok-cs-jl-sec-label">В очереди</h2>
						<ul class="sok-cs-jl-rows">
							<li
								v-for="(row, qIdx) in jobsBySection.queued"
								:key="'q'+row.id"
								class="sok-cs-jl-row"
								:class="{ highlight: highlightedJobId === row.id }"
								@click="openJob(row.id)"
							>
								<span class="sok-cs-jl-queue-pos" title="Позиция в очереди">{{ qIdx + 1 + (jobsSectionCounts.running ? 1 : 0) }}</span>
								<span class="sok-cs-jl-status sok-cs-jl-status-queue">В очереди</span>
								<div class="sok-cs-jl-row-main">
									<strong class="sok-cs-jl-name">{{ jobDisplayTitle(row) }}</strong>
									<span class="sok-cs-badge" :class="jobEntityType(row)==='sections' ? 'warn' : 'muted'" style="margin-left:6px;font-weight:600">{{ jobEntityBadge(row) }}</span>
									<span class="sok-cs-jl-meta">#{{ row.id }} · {{ jobStatsOf(row).total }} поз. · {{ jobTargetsLabelList(row) }} · {{ row.date_create || '' }}</span>
								</div>
								<button type="button" class="sok-cs-btn" :disabled="loading" @click.stop="openJob(row.id)">Открыть</button>
							</li>
						</ul>
					</section>

					<section v-if="jobsBySection.review.length" class="sok-cs-jl-sec">
						<h2 class="sok-cs-jl-sec-label">Ждут проверки <span class="sok-cs-jl-sec-hint">следующий шаг</span></h2>
						<ul class="sok-cs-jl-rows">
							<li
								v-for="row in jobsBySection.review"
								:key="'rev'+row.id"
								class="sok-cs-jl-row sok-cs-jl-row-attention"
								:class="{ highlight: highlightedJobId === row.id }"
								@click="openJob(row.id)"
							>
								<span
									class="sok-cs-jl-status"
									:class="row.status==='stopped' ? 'sok-cs-jl-status-stopped' : 'sok-cs-jl-status-review'"
								>{{ row.status==='stopped' ? 'Остановлено' : 'К проверке' }}</span>
								<div class="sok-cs-jl-row-main">
									<strong class="sok-cs-jl-name">{{ jobDisplayTitle(row) }}</strong>
									<span class="sok-cs-badge" :class="jobEntityType(row)==='sections' ? 'warn' : 'muted'" style="margin-left:6px;font-weight:600">{{ jobEntityBadge(row) }}</span>
									<span class="sok-cs-jl-meta">
										#{{ row.id }}
										<template v-if="jobStatsOf(row).ready"> · {{ jobStatsOf(row).ready }} готово</template>
										<template v-if="jobStatsOf(row).pending"> · {{ jobStatsOf(row).pending }} без ответа</template>
										<template v-if="jobStatsOf(row).error"> · {{ jobStatsOf(row).error }} ошибки</template>
										<template v-if="row.date_create"> · {{ row.date_create }}</template>
									</span>
								</div>
								<span v-if="jobStatsOf(row).error && !jobStatsOf(row).ready" class="sok-cs-jl-attn sok-cs-jl-attn-err">{{ jobStatsOf(row).error }} ошибки</span>
								<span v-else-if="jobStatsOf(row).ready" class="sok-cs-jl-attn">{{ jobStatsOf(row).ready }} ждут</span>
								<button
									v-if="row.status==='stopped' && jobStatsOf(row).pending"
									type="button"
									class="sok-cs-btn"
									:disabled="loading"
									@click.stop="resumeJob(row.id)"
								>Продолжить</button>
								<button type="button" class="sok-cs-btn sok-cs-btn-primary" :disabled="loading" @click.stop="openJob(row.id)">
									{{ jobStatsOf(row).error && !jobStatsOf(row).ready ? 'Разобрать' : 'Проверить' }}
								</button>
								<div class="sok-cs-job-menu" @click.stop>
									<button
										type="button"
										class="sok-cs-btn sok-cs-btn-icon sok-cs-btn-quiet"
										:disabled="loading"
										title="Ещё"
										aria-label="Ещё"
										:aria-expanded="jobMenuOpenId===row.id ? 'true' : 'false'"
										@click="toggleJobMenu(row.id, $event)"
									><cs-icon name="more"></cs-icon></button>
									<div v-if="jobMenuOpenId===row.id" class="sok-cs-job-menu-pop" role="menu">
										<button
											type="button"
											class="sok-cs-job-menu-item is-danger"
											role="menuitem"
											:disabled="loading"
											@click="openDeleteConfirm(row)"
										><cs-icon name="trash" :size="13"></cs-icon> Удалить</button>
									</div>
								</div>
							</li>
						</ul>
					</section>

					<section v-if="jobsBySection.draft.length" class="sok-cs-jl-sec">
						<h2 class="sok-cs-jl-sec-label">Черновики</h2>
						<ul class="sok-cs-jl-rows">
							<li
								v-for="row in jobsBySection.draft"
								:key="'dr'+row.id"
								class="sok-cs-jl-row sok-cs-jl-row-quiet"
								:class="{ highlight: highlightedJobId === row.id }"
								@click="openJob(row.id)"
							>
								<span class="sok-cs-jl-status sok-cs-jl-status-draft">Черновик</span>
								<div class="sok-cs-jl-row-main">
									<strong class="sok-cs-jl-name">{{ jobDisplayTitle(row) }}</strong>
									<span class="sok-cs-badge" :class="jobEntityType(row)==='sections' ? 'warn' : 'muted'" style="margin-left:6px;font-weight:600">{{ jobEntityBadge(row) }}</span>
									<span class="sok-cs-jl-meta">
										#{{ row.id }} · {{ jobStatsOf(row).total }} поз. · {{ clipText(row.prompt, 80) || 'бриф не задан' }}
									</span>
								</div>
								<button type="button" class="sok-cs-btn" :disabled="loading" @click.stop="openJob(row.id)">Открыть</button>
								<button
									type="button"
									class="sok-cs-btn sok-cs-btn-primary"
									:disabled="loading || !(jobStatsOf(row).pending > 0)"
									:title="jobStatsOf(row).pending > 0 ? '' : 'Нет элементов для генерации'"
									@click.stop="startDraftJob(row.id)"
								>Запустить</button>
								<div class="sok-cs-job-menu" @click.stop>
									<button
										type="button"
										class="sok-cs-btn sok-cs-btn-icon sok-cs-btn-quiet"
										:disabled="loading"
										title="Ещё"
										aria-label="Ещё"
										:aria-expanded="jobMenuOpenId===row.id ? 'true' : 'false'"
										@click="toggleJobMenu(row.id, $event)"
									><cs-icon name="more"></cs-icon></button>
									<div v-if="jobMenuOpenId===row.id" class="sok-cs-job-menu-pop" role="menu">
										<button
											type="button"
											class="sok-cs-job-menu-item is-danger"
											role="menuitem"
											:disabled="loading"
											@click="openDeleteConfirm(row)"
										><cs-icon name="trash" :size="13"></cs-icon> Удалить</button>
									</div>
								</div>
							</li>
						</ul>
					</section>

					<section v-if="jobsBySection.done.length" class="sok-cs-jl-sec">
						<h2 class="sok-cs-jl-sec-label">Завершённые</h2>
						<ul class="sok-cs-jl-rows">
							<li
								v-for="row in jobsBySection.done"
								:key="'dn'+row.id"
								class="sok-cs-jl-row sok-cs-jl-row-done"
								:class="{ highlight: highlightedJobId === row.id }"
								@click="openJob(row.id)"
							>
								<span class="sok-cs-jl-status sok-cs-jl-status-done" aria-hidden="true" title="Завершено">
									<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M5 13l4 4L19 7"/></svg>
								</span>
								<div class="sok-cs-jl-row-main">
									<strong class="sok-cs-jl-name">{{ jobDisplayTitle(row) }}</strong>
									<span class="sok-cs-badge" :class="jobEntityType(row)==='sections' ? 'warn' : 'muted'" style="margin-left:6px;font-weight:600">{{ jobEntityBadge(row) }}</span>
									<span class="sok-cs-jl-meta">
										#{{ row.id }} · применено {{ jobStatsOf(row).applied }}/{{ jobStatsOf(row).total }} · {{ row.date_create || '' }}
									</span>
								</div>
								<button type="button" class="sok-cs-btn" :disabled="loading" @click.stop="openJob(row.id)">Открыть</button>
								<div class="sok-cs-job-menu" @click.stop>
									<button
										type="button"
										class="sok-cs-btn sok-cs-btn-icon sok-cs-btn-quiet"
										:disabled="loading"
										title="Ещё"
										aria-label="Ещё"
										:aria-expanded="jobMenuOpenId===row.id ? 'true' : 'false'"
										@click="toggleJobMenu(row.id, $event)"
									><cs-icon name="more"></cs-icon></button>
									<div v-if="jobMenuOpenId===row.id" class="sok-cs-job-menu-pop" role="menu">
										<button
											type="button"
											class="sok-cs-job-menu-item is-danger"
											role="menuitem"
											:disabled="loading"
											@click="openDeleteConfirm(row)"
										><cs-icon name="trash" :size="13"></cs-icon> Удалить</button>
									</div>
								</div>
							</li>
						</ul>
					</section>
				</div>
			</div>

			<div v-else-if="view==='review'" class="sok-cs-review">
				<div v-if="isTestPreview" class="sok-cs-queue sok-cs-test-banner">
					<div class="sok-cs-queue-top">
						<strong>Пробный прогон</strong>
						<span>Один элемент · результат ИИ без записи в каталог</span>
					</div>
					<p class="sok-cs-muted">Оцените «Было → Стало». Если всё ок — вернитесь к параметрам или сразу запустите задание на всех выбранных.</p>
				</div>
				<div v-else-if="isTrialAwaitingContinue" class="sok-cs-queue sok-cs-test-banner sok-cs-trial-done">
					<div class="sok-cs-queue-top">
						<strong>Пробная генерация выполнена</strong>
						<span>1 элемент готов к проверке · ещё {{ progress.pending }} ожидают</span>
					</div>
					<p class="sok-cs-muted" style="margin:8px 0 10px">
						Оцените «Было → Стало» у первого элемента. Если результат устраивает — продолжите для остальных (первый останется «Готово к проверке»). Если нужно поправить бриф или поля — вернитесь к параметрам (пробный результат будет сброшен).
					</p>
					<div class="sok-cs-queue-top" style="gap:8px">
						<button type="button" class="sok-cs-btn sok-cs-btn-primary" :disabled="loading || applyBusy" @click="continueAfterTrial">Продолжить для остальных элементов</button>
						<button type="button" class="sok-cs-btn" :disabled="loading || applyBusy" @click="backToParamsFromTrial">Вернуться к параметрам</button>
					</div>
				</div>
				<div
					v-else-if="job && (job.status==='running' || job.status==='queued') && progress.pending"
					class="sok-cs-queue sok-cs-gen-banner"
				>
					<div class="sok-cs-queue-top">
						<span v-if="job.status==='running'" class="sok-cs-btn-spinner" aria-hidden="true"></span>
						<strong v-if="job.status==='queued'">Задание в очереди</strong>
						<strong v-else-if="jobTrialPhase==='running'">Пробная генерация (1 элемент)</strong>
						<strong v-else>Идёт генерация</strong>
						<span>
							Обработано {{ progress.processed }} из {{ progress.processable }}
							· {{ jobDonePct(job) }}%
							<template v-if="job.job_billing && job.job_billing.spent_rub > 0">
								· списано {{ formatRub(job.job_billing.spent_rub) }}
							</template>
						</span>
						<button
							v-if="job.status==='running'"
							type="button"
							class="sok-cs-btn"
							:disabled="loading"
							@click="stopCurrentJob"
						>Остановить</button>
					</div>
					<div class="sok-cs-progress" style="margin-top:10px">
						<i :style="{width: jobDonePct(job) + '%'}"></i>
					</div>
					<p class="sok-cs-muted" style="margin:8px 0 0">
						<template v-if="jobTrialPhase==='running'">
							Сейчас обрабатывается только первый элемент. После ответа генерация остановится — можно оценить результат.
						</template>
						<template v-else>
							Страницу можно закрыть — генерация продолжится в фоне. Готовые позиции уже можно проверять ниже.
						</template>
					</p>
				</div>
				<div v-else-if="job && job.status==='stopped' && progress.pending" class="sok-cs-queue sok-cs-test-banner">
					<div class="sok-cs-queue-top">
						<strong>Генерация остановлена</strong>
						<span>{{ progress.pending }} без ответа ИИ · {{ progress.ready }} готовы к проверке</span>
						<button type="button" class="sok-cs-btn" :disabled="loading || applyBusy" @click="resumeJob(job.id)">Продолжить генерацию</button>
					</div>
				</div>

				<div class="sok-cs-review-bar">
					<div class="sok-cs-mode">
						<button type="button" class="sok-cs-nav-btn" :class="{active: reviewMode==='table'}" @click="reviewMode='table'">Компактная таблица</button>
						<button type="button" class="sok-cs-nav-btn" :class="{active: reviewMode==='cards'}" @click="reviewMode='cards'">По карточкам</button>
					</div>
					<div v-if="!isTestPreview" class="sok-cs-filters">
						<button type="button" class="sok-cs-chip-filter" :class="{on: reviewFilter==='all'}" @click="reviewFilter='all'">Все ({{ items.length }})</button>
						<button v-if="progress.ready" type="button" class="sok-cs-chip-filter" :class="{on: reviewFilter==='ready'}" @click="reviewFilter='ready'">Ждут проверки ({{ progress.ready }})</button>
						<button v-if="progress.pending" type="button" class="sok-cs-chip-filter" :class="{on: reviewFilter==='pending'}" @click="reviewFilter='pending'">Не обработано ({{ progress.pending }})</button>
						<button v-if="progress.applied" type="button" class="sok-cs-chip-filter" :class="{on: reviewFilter==='applied'}" @click="reviewFilter='applied'">Применено ({{ progress.applied }})</button>
						<button v-if="progress.excluded" type="button" class="sok-cs-chip-filter" :class="{on: reviewFilter==='excluded'}" @click="reviewFilter='excluded'">Не в обработке ({{ progress.excluded }})</button>
						<button v-if="progress.skipped" type="button" class="sok-cs-chip-filter" :class="{on: reviewFilter==='skipped'}" @click="reviewFilter='skipped'">Без изменений ({{ progress.skipped }})</button>
						<button v-if="progress.error" type="button" class="sok-cs-chip-filter" :class="{on: reviewFilter==='error'}" @click="reviewFilter='error'">Ошибки ({{ progress.error }})</button>
					</div>
				</div>

				<p v-if="job && (job.title || job.prompt)" class="sok-cs-brief-line">
					<span v-if="job.title"><b>{{ job.title }}</b><span v-if="job.id"> · #{{ job.id }}</span> · </span>
					<span v-if="job.prompt">Бриф: {{ clipText(job.prompt, 160) }}</span>
				</p>

				<template v-if="reviewMode==='table'">
					<div class="sok-cs-review-table-wrap">
					<table class="sok-cs-table sok-cs-review-table">
						<thead>
							<tr>
								<th class="sok-cs-col-check"><input type="checkbox" :disabled="!reviewHasCheckableItems" :checked="reviewAllChecked" @change="toggleReviewAll($event.target.checked)"></th>
								<th class="sok-cs-col-actions">Действия</th>
								<th>Элемент</th>
								<th>Статус</th>
								<th>Изменения</th>
								<th>Фото</th>
							</tr>
						</thead>
						<tbody>
							<tr v-if="!filteredReviewItems.length">
								<td colspan="6" class="sok-cs-empty">Нет позиций в этом фильтре</td>
							</tr>
							<template v-for="it in filteredReviewItems" :key="it.id">
								<tr :class="{open: expandedItemId===it.id, current: currentItemId===it.id}">
									<td class="sok-cs-col-check">
										<input
											v-if="it.status!=='applied'"
											type="checkbox"
											:checked="!!reviewSelected[it.id]"
											:indeterminate.prop="itemApplyIsPartial(it)"
											:title="itemApplyIsPartial(it) ? 'Будут применены не все поля' : ''"
											@change="toggleReviewItem(it.id, $event.target.checked)"
										>
									</td>
									<td class="sok-cs-col-actions sok-cs-row-actions">
										<button
											v-if="!isTestPreview && it.status==='ready'"
											type="button"
											class="sok-cs-btn sok-cs-btn-ok"
											:class="{ 'is-loading': applyingItemId===it.id }"
											:disabled="loading || applyBusy"
											@click="applyItem(it.id, false)"
										>
											<span v-if="applyingItemId===it.id" class="sok-cs-btn-spinner"></span>
											Применить
										</button>
										<button
											v-if="it.status==='ready' || it.status==='applied'"
											type="button"
											class="sok-cs-btn"
											:disabled="loading || applyBusy || it.status==='pending'"
											@click="expandItem(it.id)"
										>{{ expandedItemId===it.id ? '▾ Свернуть' : 'Детально' }}</button>
										<span v-if="it.status==='pending'" class="sok-cs-muted">
											<span v-if="itemIsProcessing(it)" class="sok-cs-btn-spinner sok-cs-inline-spinner" aria-hidden="true"></span>
											{{ itemProcessLabel(it) }}
										</span>
										<span v-if="it.status==='error'" class="sok-cs-muted">ошибка</span>
									</td>
									<td>
										<div>{{ it.name }}</div>
										<div class="sok-cs-muted">#{{ it.element_id || it.id }}</div>
									</td>
									<td>
										<span class="sok-cs-badge" :class="statusBadge(it.status, 'item')">
											<span v-if="itemIsProcessing(it)" class="sok-cs-btn-spinner sok-cs-inline-spinner" aria-hidden="true"></span>
											{{ itemProcessLabel(it) }}
										</span>
										<span
											v-if="itemApplyIsPartial(it)"
											class="sok-cs-badge warn"
											title="Снята галочка хотя бы у одного поля — при применении оно не запишется"
										>частично</span>
									</td>
									<td>
										<template v-if="it.status==='pending'">
											<span v-if="itemIsProcessing(it)" class="sok-cs-processing-cell">
												<span class="sok-cs-btn-spinner" aria-hidden="true"></span>
												ИИ обрабатывает товар…
											</span>
											<span v-else class="sok-cs-muted">{{ itemProcessLabel(it) }}</span>
										</template>
										<template v-else-if="it.status==='error'">
											<span class="sok-cs-error" style="margin:0">{{ it.error || 'ошибка генерации' }}</span>
										</template>
										<template v-else>
											<div v-for="fe in fieldErrorList(it)" :key="'fe'+it.id+fe.code" class="sok-cs-error" style="margin:0 0 4px">
												{{ fieldLabel(fe.code) }}: {{ fe.message }}
											</div>
											<div v-for="row in compactChanges(it)" :key="it.id+row.code" class="sok-cs-diff">
												<b>{{ fieldLabel(row.code) }}:</b>
												<span v-if="row.group!=='image'">{{ clipText(row.before, 36) || '—' }} → {{ clipText(row.after, 36) || '—' }}</span>
												<span v-else>новое фото</span>
											</div>
											<div v-for="row in compactSkipped(it)" :key="it.id+'skip'+row.code" class="sok-cs-diff sok-cs-diff-skip">
												<b>{{ fieldLabel(row.code) }}:</b>
												<span class="sok-cs-badge muted">пропущено · уже заполнено</span>
											</div>
											<span v-if="!compactChanges(it).length && !compactSkipped(it).length" class="sok-cs-muted">без изменений</span>
										</template>
									</td>
									<td>
										<button
											v-if="previewThumb(it)"
											type="button"
											class="sok-cs-thumb-btn"
											title="Увеличить · реальный размер"
											@click="openReviewImageLightbox(previewThumb(it), (it.name || '') + ' · фото')"
										>
											<img class="sok-cs-thumb" :src="imgSrc(previewThumb(it))" alt="">
										</button>
										<span v-else class="sok-cs-muted">—</span>
									</td>
								</tr>
								<tr v-if="expandedItemId===it.id" class="sok-cs-detail-row">
									<td colspan="6">
										<div class="sok-cs-detail">
											<p v-if="it.status==='pending'" class="sok-cs-processing-cell">
												<span v-if="itemIsProcessing(it)" class="sok-cs-btn-spinner" aria-hidden="true"></span>
												{{ itemProcessLabel(it) }} — править пока нечего.
											</p>
											<p v-else-if="it.status==='error'" class="sok-cs-error">{{ it.error || 'Ошибка генерации' }}</p>
											<template v-else>
											<div v-if="fieldErrorList(it).length" class="sok-cs-error" style="margin:0 0 8px">
												<div v-for="fe in fieldErrorList(it)" :key="'dfe'+fe.code">{{ fieldLabel(fe.code) }}: {{ fe.message }}</div>
											</div>
											<div class="sok-cs-edit-grid">
												<div
													v-for="code in ((job && job.targets && job.targets.fields) || [])"
													:key="'ef'+code"
													class="sok-cs-edit-block"
													:class="{ 'is-skipped': isTargetFieldSkipped(it, code, 'field') }"
												>
													<template v-if="isTargetFieldSkipped(it, code, 'field')">
														<div class="sok-cs-label-row">
															<span class="sok-cs-mini-label">{{ fieldLabel(code) }}</span>
															<span class="sok-cs-badge muted">пропущено · уже заполнено</span>
														</div>
														<p class="sok-cs-skip-hint">Не отправлялось в ИИ: включено «Только пустые поля».</p>
														<div v-if="isHtmlField(code)" class="sok-cs-html-preview" v-html="reviewFieldValue('before', code) || '—'"></div>
														<div v-else class="sok-cs-text">{{ reviewFieldValue('before', code) }}</div>
													</template>
													<template v-else>
													<label v-if="canEditItemResult(it)" class="sok-cs-check">
														<input type="checkbox" :checked="fieldApply[code] !== false" @change="setFieldApply(code, $event.target.checked)">
														<span>Применять это поле · {{ fieldLabel(code) }}</span>
													</label>
													<div v-else class="sok-cs-mini-label">{{ fieldLabel(code) }}</div>
													<div class="sok-cs-compare-mini">
														<div>
															<span class="sok-cs-mini-label">Было</span>
															<div v-if="isHtmlField(code)" class="sok-cs-html-preview" v-html="reviewFieldValue('before', code) || '—'"></div>
															<div v-else class="sok-cs-text">{{ reviewFieldValue('before', code) }}</div>
														</div>
														<div>
															<span class="sok-cs-mini-label">Стало</span>
															<template v-if="canEditItemResult(it)">
																<html-field-editor
																	v-if="isHtmlField(code)"
																	:model-value="draftFields[code] || ''"
																	:preferred-mode="htmlEditorPreferredMode(code)"
																	:rows="3"
																	@update:model-value="setDraftField(code, $event)"
																></html-field-editor>
																<textarea v-else-if="catalogMeta(code).data_type==='string' || !catalogMeta(code).data_type" class="sok-cs-textarea" rows="3" :value="draftFields[code] || ''" @input="setDraftField(code, $event.target.value)"></textarea>
																<input v-else-if="catalogMeta(code).data_type==='number'" class="sok-cs-input" type="number" :value="draftFields[code]" @input="setDraftField(code, $event.target.value)">
																<input v-else-if="catalogMeta(code).data_type==='date'" class="sok-cs-input" type="date" :value="draftFields[code]" @input="setDraftField(code, $event.target.value)">
																<input v-else class="sok-cs-input" :value="draftFields[code] || ''" @input="setDraftField(code, $event.target.value)">
																<div v-if="draftFieldDirty(code)" class="sok-cs-draft-save">
																	<button type="button" class="sok-cs-btn sok-cs-btn-sm" :disabled="loading || applyBusy" @click="saveDraftClicked">Сохранить правку</button>
																</div>
															</template>
															<template v-else>
																<div
																	v-if="isHtmlField(code) && jobTextFieldFormat(code)==='html'"
																	class="sok-cs-html-preview"
																	v-html="draftFields[code] || reviewFieldValue('after', code) || '—'"
																></div>
																<div v-else class="sok-cs-text">{{ draftFields[code] || reviewFieldValue('after', code) || '—' }}</div>
															</template>
														</div>
													</div>
													</template>
												</div>
												<div
													v-for="code in ((job && job.targets && job.targets.properties) || [])"
													:key="'ep'+code"
													class="sok-cs-edit-block"
													:class="{ 'is-skipped': isTargetFieldSkipped(it, code, 'property') }"
												>
													<template v-if="isTargetFieldSkipped(it, code, 'property')">
														<div class="sok-cs-label-row">
															<span class="sok-cs-mini-label">{{ fieldLabel(code) }}</span>
															<span class="sok-cs-badge muted">пропущено · уже заполнено</span>
														</div>
														<p class="sok-cs-skip-hint">Не отправлялось в ИИ: включено «Только пустые поля».</p>
														<div v-if="isHtmlField(code)" class="sok-cs-html-preview" v-html="reviewPropValue('before', code) || '—'"></div>
														<div v-else class="sok-cs-text">{{ reviewPropValue('before', code) }}</div>
													</template>
													<template v-else>
													<label v-if="canEditItemResult(it)" class="sok-cs-check">
														<input type="checkbox" :checked="fieldApply[code] !== false" @change="setFieldApply(code, $event.target.checked)">
														<span>Применять это поле · {{ fieldLabel(code) }}</span>
													</label>
													<div v-else class="sok-cs-mini-label">{{ fieldLabel(code) }}</div>
													<div class="sok-cs-compare-mini">
														<div>
															<span class="sok-cs-mini-label">Было</span>
															<div v-if="isHtmlField(code)" class="sok-cs-html-preview" v-html="reviewPropValue('before', code) || '—'"></div>
															<div v-else class="sok-cs-text">{{ reviewPropValue('before', code) }}</div>
														</div>
														<div>
															<span class="sok-cs-mini-label">Стало</span>
															<template v-if="canEditItemResult(it)">
																<template v-if="catalogMeta(code).data_type==='enum'">
																	<select
																		class="sok-cs-select"
																		:class="{
																			'is-new-enum': isNewEnumValue(code, draftProps[code]) && propsCreateNewInJob(code),
																			'is-missing-enum': isNewEnumValue(code, draftProps[code]) && !propsCreateNewInJob(code),
																		}"
																		:value="draftProps[code]"
																		@change="setDraftProp(code, $event.target.value)"
																	>
																		<option value="">—</option>
																		<optgroup v-if="enumDraftNewOptions(code).length" label="Новые">
																			<option
																				v-for="en in enumDraftNewOptions(code)"
																				:key="en.id"
																				:value="enumOptionValue(en)"
																				class="is-new-enum-option"
																			>{{ en.value }}</option>
																		</optgroup>
																		<optgroup v-if="enumDraftExistingOptions(code).length" label="Из списка">
																			<option
																				v-for="en in enumDraftExistingOptions(code)"
																				:key="en.id"
																				:value="enumOptionValue(en)"
																			>{{ en.value }}</option>
																		</optgroup>
																	</select>
																	<span
																		v-if="isNewEnumValue(code, draftProps[code])"
																		class="sok-cs-badge"
																		:class="propsCreateNewInJob(code) ? 'warn' : 'err'"
																		style="margin-top:6px"
																	>{{ propsCreateNewInJob(code) ? 'новый вариант' : 'нет в списке' }}</span>
																</template>
																<input v-else-if="catalogMeta(code).data_type==='number'" class="sok-cs-input" type="number" :value="draftProps[code]" @input="setDraftProp(code, $event.target.value)">
																<input v-else-if="catalogMeta(code).data_type==='date'" class="sok-cs-input" type="date" :value="draftProps[code]" @input="setDraftProp(code, $event.target.value)">
																<html-field-editor
																	v-else-if="isHtmlField(code)"
																	:model-value="draftProps[code] || ''"
																	:preferred-mode="htmlEditorPreferredMode(code)"
																	:rows="2"
																	@update:model-value="setDraftProp(code, $event)"
																></html-field-editor>
																<textarea v-else class="sok-cs-textarea" rows="2" :value="draftProps[code] || ''" @input="setDraftProp(code, $event.target.value)"></textarea>
																<div v-if="draftPropDirty(code)" class="sok-cs-draft-save">
																	<button type="button" class="sok-cs-btn sok-cs-btn-sm" :disabled="loading || applyBusy" @click="saveDraftClicked">Сохранить правку</button>
																</div>
															</template>
															<template v-else>
																<div
																	v-if="isHtmlField(code) && jobTextFieldFormat(code)==='html'"
																	class="sok-cs-html-preview"
																	v-html="draftProps[code] || reviewPropValue('after', code) || '—'"
																></div>
																<div
																	v-else
																	class="sok-cs-text"
																	:class="{
																		'is-new-enum': isNewEnumValue(code, draftProps[code] || reviewPropValue('after', code)) && propsCreateNewInJob(code),
																		'is-missing-enum': isNewEnumValue(code, draftProps[code] || reviewPropValue('after', code)) && !propsCreateNewInJob(code),
																	}"
																>
																	{{ draftProps[code] || reviewPropValue('after', code) || '—' }}
																	<span
																		v-if="isNewEnumValue(code, draftProps[code] || reviewPropValue('after', code))"
																		class="sok-cs-badge"
																		:class="propsCreateNewInJob(code) ? 'warn' : 'err'"
																		style="margin-left:6px"
																	>{{ propsCreateNewInJob(code) ? 'новый вариант' : 'нет в списке' }}</span>
																</div>
															</template>
														</div>
													</div>
													</template>
												</div>
												<div
													v-for="code in ((job && job.targets && job.targets.seo) || [])"
													:key="'es'+code"
													class="sok-cs-edit-block"
													:class="{ 'is-skipped': isTargetFieldSkipped(it, code, 'seo') }"
												>
													<template v-if="isTargetFieldSkipped(it, code, 'seo')">
														<div class="sok-cs-label-row">
															<span class="sok-cs-mini-label">{{ fieldLabel(code) }}</span>
															<span class="sok-cs-badge muted">пропущено · уже заполнено</span>
														</div>
														<p class="sok-cs-skip-hint">Не отправлялось в ИИ: включено «Только пустые поля».</p>
														<div class="sok-cs-text">{{ reviewSeoValue('before', code) }}</div>
													</template>
													<template v-else>
													<label v-if="canEditItemResult(it)" class="sok-cs-check">
														<input type="checkbox" :checked="fieldApply[code] !== false" @change="setFieldApply(code, $event.target.checked)">
														<span>Применять это поле · {{ fieldLabel(code) }}</span>
													</label>
													<div v-else class="sok-cs-mini-label">{{ fieldLabel(code) }}</div>
													<div class="sok-cs-compare-mini">
														<div>
															<span class="sok-cs-mini-label">Было</span>
															<div class="sok-cs-text">{{ reviewSeoValue('before', code) }}</div>
														</div>
														<div>
															<span class="sok-cs-mini-label">Стало</span>
															<template v-if="canEditItemResult(it)">
																<textarea class="sok-cs-textarea" rows="2" :value="draftSeo[code] || ''" @input="setDraftSeo(code, $event.target.value)"></textarea>
																<div v-if="draftSeoDirty(code)" class="sok-cs-draft-save">
																	<button type="button" class="sok-cs-btn sok-cs-btn-sm" :disabled="loading || applyBusy" @click="saveDraftClicked">Сохранить правку</button>
																</div>
															</template>
															<template v-else>
																<div class="sok-cs-text">{{ draftSeo[code] || reviewSeoValue('after', code) || '—' }}</div>
															</template>
														</div>
													</div>
													</template>
												</div>
												<div
													v-for="code in ((job && job.targets && job.targets.images) || [])"
													:key="'ei'+code"
													class="sok-cs-edit-block"
													:class="{ 'is-skipped': isTargetFieldSkipped(it, code, 'image') }"
												>
													<template v-if="isTargetFieldSkipped(it, code, 'image')">
														<div class="sok-cs-label-row">
															<span class="sok-cs-mini-label">{{ fieldLabel(code) }}</span>
															<span class="sok-cs-badge muted">пропущено · уже заполнено</span>
														</div>
														<p class="sok-cs-skip-hint">Не отправлялось в ИИ: включено «Только пустые поля».</p>
														<button
															v-if="imgSrc(reviewImage('before', code))"
															type="button"
															class="sok-cs-thumb-btn"
															title="Увеличить · реальный размер"
															@click="openReviewImageLightbox(reviewImage('before', code), fieldLabel(code))"
														>
															<img class="sok-cs-thumb" :src="imgSrc(reviewImage('before', code))" alt="">
														</button>
														<span v-else class="sok-cs-muted">—</span>
													</template>
													<template v-else>
													<label v-if="canEditItemResult(it)" class="sok-cs-check">
														<input type="checkbox" :checked="fieldApply[code] !== false" @change="setFieldApply(code, $event.target.checked)">
														<span>Применять это поле · {{ fieldLabel(code) }}</span>
													</label>
													<div v-else class="sok-cs-mini-label">{{ fieldLabel(code) }}</div>
													<div class="sok-cs-compare-mini">
														<div>
															<span class="sok-cs-mini-label">Было</span>
															<button
																v-if="imgSrc(reviewImage('before', code))"
																type="button"
																class="sok-cs-thumb-btn"
																title="Увеличить · реальный размер"
																@click="openReviewImageLightbox(reviewImage('before', code), fieldLabel(code) + ' · было')"
															>
																<img class="sok-cs-thumb" :src="imgSrc(reviewImage('before', code))" alt="">
															</button>
															<span v-else class="sok-cs-muted">—</span>
														</div>
														<div>
															<span class="sok-cs-mini-label">Стало</span>
															<button
																v-if="imgSrc(reviewImage('after', code) || reviewImage('before', code))"
																type="button"
																class="sok-cs-photo-btn"
																title="Увеличить · реальный размер"
																@click="openReviewImageLightbox(reviewImage('after', code) || reviewImage('before', code), fieldLabel(code) + ' · стало')"
															>
																<img class="sok-cs-photo" :src="imgSrc(reviewImage('after', code) || reviewImage('before', code))" alt="">
															</button>
														</div>
													</div>
													</template>
												</div>
											</div>
											<div class="sok-cs-detail-foot" v-if="!isTestPreview && canEditItemResult(it)">
												<button
													type="button"
													class="sok-cs-btn sok-cs-btn-ok"
													:class="{ 'is-loading': applyingItemId===it.id }"
													:disabled="loading || applyBusy"
													@click="applyItem(it.id, false)"
												>
													<span v-if="applyingItemId===it.id" class="sok-cs-btn-spinner"></span>
													Применить
												</button>
											</div>
											<div class="sok-cs-detail-foot" v-else-if="isTestPreview">
												<button type="button" class="sok-cs-btn" :disabled="loading" @click="backToStep2FromTest">← К параметрам</button>
												<button type="button" class="sok-cs-btn sok-cs-btn-primary" :disabled="loading" @click="runJobFromStep2">Запустить на всех</button>
											</div>
											</template>
										</div>
									</td>
								</tr>
							</template>
						</tbody>
					</table>
					</div>
				</template>

				<div v-else class="sok-cs-cards">
					<div v-if="!filteredReviewItems.length" class="sok-cs-empty">Нет позиций в этом фильтре</div>
					<article v-for="it in filteredReviewItems" :key="'c'+it.id" class="sok-cs-card sok-cs-review-card" :class="{current: currentItemId===it.id}" @click="expandItem(it.id)">
						<header class="sok-cs-card-head">
							<label v-if="it.status!=='applied'" class="sok-cs-check" @click.stop>
								<input
									type="checkbox"
									:checked="!!reviewSelected[it.id]"
									:indeterminate.prop="itemApplyIsPartial(it)"
									:title="itemApplyIsPartial(it) ? 'Будут применены не все поля' : ''"
									@change="toggleReviewItem(it.id, $event.target.checked)"
								>
							</label>
							<div>
								<strong>{{ it.name }}</strong>
								<div class="sok-cs-muted">#{{ it.element_id || it.id }}</div>
							</div>
							<span class="sok-cs-badge" :class="statusBadge(it.status, 'item')">
								<span v-if="itemIsProcessing(it)" class="sok-cs-btn-spinner sok-cs-inline-spinner" aria-hidden="true"></span>
								{{ itemProcessLabel(it) }}
							</span>
							<span
								v-if="itemApplyIsPartial(it)"
								class="sok-cs-badge warn"
								title="Снята галочка хотя бы у одного поля — при применении оно не запишется"
							>частично</span>
						</header>
						<p v-if="it.status==='pending'" class="sok-cs-processing-cell" style="margin:8px 12px">
							<span v-if="itemIsProcessing(it)" class="sok-cs-btn-spinner" aria-hidden="true"></span>
							{{ itemProcessLabel(it) }}
						</p>
						<div class="sok-cs-compare" v-if="currentItemId===it.id && it.status!=='pending'">
							<div>
								<h3>Было</h3>
								<div v-for="code in ((job && job.targets && job.targets.fields) || [])" :key="'cbf'+code" class="sok-cs-field" :class="{ 'is-skipped': isTargetFieldSkipped(it, code, 'field') }">
									<div class="k">
										{{ fieldLabel(code) }}
										<span v-if="isTargetFieldSkipped(it, code, 'field')" class="sok-cs-badge muted">пропущено</span>
									</div>
									<div v-if="isHtmlField(code)" class="v sok-cs-html-preview" v-html="reviewFieldValue('before', code) || '—'"></div>
									<div v-else class="v">{{ reviewFieldValue('before', code) }}</div>
								</div>
								<div v-for="code in ((job && job.targets && job.targets.properties) || [])" :key="'cbp'+code" class="sok-cs-field" :class="{ 'is-skipped': isTargetFieldSkipped(it, code, 'property') }">
									<div class="k">
										{{ fieldLabel(code) }}
										<span v-if="isTargetFieldSkipped(it, code, 'property')" class="sok-cs-badge muted">пропущено</span>
									</div>
									<div v-if="isHtmlField(code)" class="v sok-cs-html-preview" v-html="reviewPropValue('before', code) || '—'"></div>
									<div v-else class="v">{{ reviewPropValue('before', code) }}</div>
								</div>
								<div v-for="code in ((job && job.targets && job.targets.seo) || [])" :key="'cbs'+code" class="sok-cs-field" :class="{ 'is-skipped': isTargetFieldSkipped(it, code, 'seo') }">
									<div class="k">
										{{ fieldLabel(code) }}
										<span v-if="isTargetFieldSkipped(it, code, 'seo')" class="sok-cs-badge muted">пропущено</span>
									</div>
									<div class="v">{{ reviewSeoValue('before', code) }}</div>
								</div>
							</div>
							<div>
								<h3>Стало</h3>
								<div
									v-for="code in ((job && job.targets && job.targets.fields) || [])"
									:key="'caf'+code"
									class="sok-cs-edit-block"
									:class="{ 'is-skipped': isTargetFieldSkipped(it, code, 'field') }"
								>
									<template v-if="isTargetFieldSkipped(it, code, 'field')">
										<div class="sok-cs-label-row">
											<span class="sok-cs-mini-label">{{ fieldLabel(code) }}</span>
											<span class="sok-cs-badge muted">пропущено · уже заполнено</span>
										</div>
										<p class="sok-cs-skip-hint">Не отправлялось в ИИ: включено «Только пустые поля».</p>
									</template>
									<template v-else-if="canEditItemResult(it)">
										<label class="sok-cs-check"><input type="checkbox" :checked="fieldApply[code] !== false" @change="setFieldApply(code, $event.target.checked)"><span>{{ fieldLabel(code) }}</span></label>
										<html-field-editor
											v-if="isHtmlField(code)"
											:model-value="draftFields[code] || ''"
											:preferred-mode="htmlEditorPreferredMode(code)"
											:rows="3"
											@update:model-value="setDraftField(code, $event)"
										></html-field-editor>
										<textarea v-else class="sok-cs-textarea" rows="3" :value="draftFields[code] || ''" @input="setDraftField(code, $event.target.value)"></textarea>
										<div v-if="draftFieldDirty(code)" class="sok-cs-draft-save">
											<button type="button" class="sok-cs-btn sok-cs-btn-sm" :disabled="loading || applyBusy" @click="saveDraftClicked">Сохранить правку</button>
										</div>
									</template>
									<template v-else>
										<div class="k">{{ fieldLabel(code) }}</div>
										<div
											v-if="isHtmlField(code) && jobTextFieldFormat(code)==='html'"
											class="sok-cs-html-preview"
											v-html="draftFields[code] || reviewFieldValue('after', code) || '—'"
										></div>
										<div v-else class="sok-cs-text">{{ draftFields[code] || reviewFieldValue('after', code) || '—' }}</div>
									</template>
								</div>
								<div
									v-for="code in ((job && job.targets && job.targets.properties) || [])"
									:key="'cap'+code"
									class="sok-cs-edit-block"
									:class="{ 'is-skipped': isTargetFieldSkipped(it, code, 'property') }"
								>
									<template v-if="isTargetFieldSkipped(it, code, 'property')">
										<div class="sok-cs-label-row">
											<span class="sok-cs-mini-label">{{ fieldLabel(code) }}</span>
											<span class="sok-cs-badge muted">пропущено · уже заполнено</span>
										</div>
										<p class="sok-cs-skip-hint">Не отправлялось в ИИ: включено «Только пустые поля».</p>
									</template>
									<template v-else-if="canEditItemResult(it)">
										<label class="sok-cs-check"><input type="checkbox" :checked="fieldApply[code] !== false" @change="setFieldApply(code, $event.target.checked)"><span>{{ fieldLabel(code) }}</span></label>
										<template v-if="catalogMeta(code).data_type==='enum'">
											<select
												class="sok-cs-select"
												:class="{
													'is-new-enum': isNewEnumValue(code, draftProps[code]) && propsCreateNewInJob(code),
													'is-missing-enum': isNewEnumValue(code, draftProps[code]) && !propsCreateNewInJob(code),
												}"
												:value="draftProps[code]"
												@change="setDraftProp(code, $event.target.value)"
											>
												<option value="">—</option>
												<optgroup v-if="enumDraftNewOptions(code).length" label="Новые">
													<option
														v-for="en in enumDraftNewOptions(code)"
														:key="en.id"
														:value="enumOptionValue(en)"
														class="is-new-enum-option"
													>{{ en.value }}</option>
												</optgroup>
												<optgroup v-if="enumDraftExistingOptions(code).length" label="Из списка">
													<option
														v-for="en in enumDraftExistingOptions(code)"
														:key="en.id"
														:value="enumOptionValue(en)"
													>{{ en.value }}</option>
												</optgroup>
											</select>
											<span
												v-if="isNewEnumValue(code, draftProps[code])"
												class="sok-cs-badge"
												:class="propsCreateNewInJob(code) ? 'warn' : 'err'"
												style="margin-top:6px"
											>{{ propsCreateNewInJob(code) ? 'новый вариант' : 'нет в списке' }}</span>
										</template>
										<html-field-editor
											v-else-if="isHtmlField(code)"
											:model-value="draftProps[code] || ''"
											:preferred-mode="htmlEditorPreferredMode(code)"
											:rows="2"
											@update:model-value="setDraftProp(code, $event)"
										></html-field-editor>
										<input v-else-if="catalogMeta(code).data_type==='number'" class="sok-cs-input" type="number" :value="draftProps[code]" @input="setDraftProp(code, $event.target.value)">
										<input v-else-if="catalogMeta(code).data_type==='date'" class="sok-cs-input" type="date" :value="draftProps[code]" @input="setDraftProp(code, $event.target.value)">
										<textarea v-else class="sok-cs-textarea" rows="2" :value="draftProps[code] || ''" @input="setDraftProp(code, $event.target.value)"></textarea>
										<div v-if="draftPropDirty(code)" class="sok-cs-draft-save">
											<button type="button" class="sok-cs-btn sok-cs-btn-sm" :disabled="loading || applyBusy" @click="saveDraftClicked">Сохранить правку</button>
										</div>
									</template>
									<template v-else>
										<div class="k">{{ fieldLabel(code) }}</div>
										<div
											v-if="isHtmlField(code) && jobTextFieldFormat(code)==='html'"
											class="sok-cs-html-preview"
											v-html="draftProps[code] || reviewPropValue('after', code) || '—'"
										></div>
										<div
											v-else
											class="sok-cs-text"
											:class="{
												'is-new-enum': isNewEnumValue(code, draftProps[code] || reviewPropValue('after', code)) && propsCreateNewInJob(code),
												'is-missing-enum': isNewEnumValue(code, draftProps[code] || reviewPropValue('after', code)) && !propsCreateNewInJob(code),
											}"
										>
											{{ draftProps[code] || reviewPropValue('after', code) || '—' }}
											<span
												v-if="isNewEnumValue(code, draftProps[code] || reviewPropValue('after', code))"
												class="sok-cs-badge"
												:class="propsCreateNewInJob(code) ? 'warn' : 'err'"
												style="margin-left:6px"
											>{{ propsCreateNewInJob(code) ? 'новый вариант' : 'нет в списке' }}</span>
										</div>
									</template>
								</div>
								<div
									v-for="code in ((job && job.targets && job.targets.seo) || [])"
									:key="'cas'+code"
									class="sok-cs-edit-block"
									:class="{ 'is-skipped': isTargetFieldSkipped(it, code, 'seo') }"
								>
									<template v-if="isTargetFieldSkipped(it, code, 'seo')">
										<div class="sok-cs-label-row">
											<span class="sok-cs-mini-label">{{ fieldLabel(code) }}</span>
											<span class="sok-cs-badge muted">пропущено · уже заполнено</span>
										</div>
										<p class="sok-cs-skip-hint">Не отправлялось в ИИ: включено «Только пустые поля».</p>
									</template>
									<template v-else-if="canEditItemResult(it)">
										<label class="sok-cs-check"><input type="checkbox" :checked="fieldApply[code] !== false" @change="setFieldApply(code, $event.target.checked)"><span>{{ fieldLabel(code) }}</span></label>
										<textarea class="sok-cs-textarea" rows="2" :value="draftSeo[code] || ''" @input="setDraftSeo(code, $event.target.value)"></textarea>
										<div v-if="draftSeoDirty(code)" class="sok-cs-draft-save">
											<button type="button" class="sok-cs-btn sok-cs-btn-sm" :disabled="loading || applyBusy" @click="saveDraftClicked">Сохранить правку</button>
										</div>
									</template>
									<template v-else>
										<div class="k">{{ fieldLabel(code) }}</div>
										<div class="sok-cs-text">{{ draftSeo[code] || reviewSeoValue('after', code) || '—' }}</div>
									</template>
								</div>
								<div
									v-for="code in ((job && job.targets && job.targets.images) || [])"
									:key="'cai'+code"
									:class="{ 'sok-cs-edit-block': true, 'is-skipped': isTargetFieldSkipped(it, code, 'image') }"
								>
									<template v-if="isTargetFieldSkipped(it, code, 'image')">
										<div class="sok-cs-label-row">
											<span class="sok-cs-mini-label">{{ fieldLabel(code) }}</span>
											<span class="sok-cs-badge muted">пропущено · уже заполнено</span>
										</div>
										<p class="sok-cs-skip-hint">Не отправлялось в ИИ: включено «Только пустые поля».</p>
									</template>
									<template v-else>
									<label v-if="canEditItemResult(it)" class="sok-cs-check"><input type="checkbox" :checked="fieldApply[code] !== false" @change="setFieldApply(code, $event.target.checked)"><span>{{ fieldLabel(code) }}</span></label>
									<div v-else class="k">{{ fieldLabel(code) }}</div>
									<button
										v-if="imgSrc(reviewImage('after', code) || reviewImage('before', code))"
										type="button"
										class="sok-cs-photo-btn"
										title="Увеличить · реальный размер"
										@click="openReviewImageLightbox(reviewImage('after', code) || reviewImage('before', code), fieldLabel(code))"
									>
										<img class="sok-cs-photo" :src="imgSrc(reviewImage('after', code) || reviewImage('before', code))" alt="">
									</button>
									</template>
								</div>
							</div>
						</div>
						<div class="sok-cs-detail-foot" v-if="currentItemId===it.id && !isTestPreview && canEditItemResult(it)" @click.stop>
							<button
								type="button"
								class="sok-cs-btn sok-cs-btn-ok"
								:class="{ 'is-loading': applyingItemId===it.id }"
								:disabled="loading || applyBusy"
								@click="applyItem(it.id, false)"
							>
								<span v-if="applyingItemId===it.id" class="sok-cs-btn-spinner"></span>
								Применить
							</button>
						</div>
						<div class="sok-cs-detail-foot" v-else-if="currentItemId===it.id && isTestPreview" @click.stop>
							<button type="button" class="sok-cs-btn" :disabled="loading" @click="backToStep2FromTest">← К параметрам</button>
							<button type="button" class="sok-cs-btn sok-cs-btn-primary" :disabled="loading" @click="runJobFromStep2">Запустить на всех</button>
						</div>
					</article>
				</div>
			</div>

			<div v-else-if="view==='setup'" class="sok-cs-setup">
				<div
					v-show="!fieldPickerOpen && !templatesOpen && !templateSaveOpen && !promptVarsOpen"
					class="sok-cs-setup-grid"
				>
					<div class="sok-cs-setup-card">
						<div class="sok-cs-modal-head">
							<div style="width:100%">
								<h2 id="sok-cs-step2-title">Параметры задания</h2>
								<p class="sok-cs-modal-summary">
									Выбрано: <b>{{ selectedIds.length }}</b>
									· в обработку: <b>{{ scopePreview.included_count }}</b>
									· без изменений: <b>{{ scopePreview.excluded_count }}</b>
									<template v-if="scopeWorkSummary">
										· генерация: <b>{{ scopeWorkSummary }}</b>
									</template>
									<button type="button" class="sok-cs-link" :disabled="loading || !canGoJobStep1" @click="closeStep2">Изменить состав</button>
								</p>
								<p v-if="genOptions.only_empty" class="sok-cs-muted" style="margin:6px 0 0">
									«Только пустые»: элемент в обработке, если пуста хотя бы одна выбранная цель. Объём генерации (текст/фото) считает только реально пустые поля.
								</p>
								<p v-if="scopePreview.excluded_count" class="sok-cs-muted" style="margin:6px 0 0">
									<button type="button" class="sok-cs-link" @click="scopePreviewOpen=!scopePreviewOpen">
										{{ scopePreviewOpen ? '▾' : '▸' }} Список без изменений ({{ scopePreview.excluded_count }})
									</button>
								</p>
								<ul v-if="scopePreviewOpen && scopePreview.excluded && scopePreview.excluded.length" class="sok-cs-wait-hints" style="margin-top:8px">
									<li v-for="ex in scopePreview.excluded" :key="'ex'+ex.id">{{ ex.name }} #{{ ex.id }}</li>
								</ul>

								<label class="sok-cs-setup-title-field">
									<span class="sok-cs-mini-label">Название задания</span>
									<input
										class="sok-cs-input"
										style="width:100%;margin-bottom:0"
										v-model="genTitle"
										:disabled="!canEditJobParams"
										maxlength="160"
										placeholder="Например: Анонсы нержавейка · март"
									>
									<span class="sok-cs-muted" style="display:block;margin-top:4px">Чтобы быстро найти запуск в списке заданий</span>
								</label>
							</div>
						</div>

						<div class="sok-cs-modal-body">
							<div v-if="step2Error" class="sok-cs-error" style="margin:0 0 16px">{{ step2Error }}</div>
							<div v-if="!canEditJobParams" class="sok-cs-readonly-banner" style="margin:0 0 16px;display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;padding:10px 12px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px">
								<span class="sok-cs-muted">После запуска генерации параметры доступны только для просмотра. Чтобы изменить поля или «Только пустые», сбросьте результаты шага 3 (если ещё нет применённых позиций) или вынесите нужные элементы в новое задание со вкладки «3. Результаты».</span>
								<button
									v-if="canResetToDraft"
									type="button"
									class="sok-cs-btn"
									:disabled="loading"
									@click="openResetConfirm"
								>↺ Сбросить всё (на шаг 2)</button>
							</div>

							<fieldset class="sok-cs-fieldset" :disabled="!canEditJobParams">
								<section class="sok-cs-setup-section">
									<div class="sok-cs-label-row" style="margin-bottom:10px">
										<p class="sok-cs-label" style="margin:0">Цели</p>
										<button type="button" class="sok-cs-btn" :disabled="loading" @click="openFieldPicker"><cs-icon name="fields"></cs-icon> Выбрать поля</button>
									</div>
									<div class="sok-cs-targets">
										<div class="sok-cs-chips" v-if="selectedTargets.length">
											<span
												v-for="t in selectedTargets"
												:key="t.group+':'+t.code"
												class="sok-cs-chip"
												:class="'sok-cs-chip-' + t.group"
												:title="(t.type_label || '') + (t.code ? ' · ' + t.code : '')"
											>
												{{ t.name || t.code }}
												<em v-if="t.type_label" class="sok-cs-chip-type">{{ t.type_label }}</em>
												<button type="button" class="sok-cs-chip-x" :disabled="loading" @click="removeTarget(t.code)" title="Убрать">×</button>
											</span>
										</div>
										<p v-else class="sok-cs-muted">Ничего не выбрано</p>
									</div>
									<div
										v-if="previewPictureConflict"
										class="sok-cs-policy-banner"
										:class="previewPictureConflict.level === 'warn' ? 'is-warn' : 'is-info'"
									>
										<strong>{{ previewPictureConflict.title }}</strong>
										<p>{{ previewPictureConflict.text }}</p>
										<button
											v-if="previewPictureConflict.suggestDropPreview && canEditJobParams"
											type="button"
											class="sok-cs-btn sok-cs-btn-sm"
											:disabled="loading"
											@click="dropPreviewPictureTarget"
										>Убрать картинку анонса из целей</button>
									</div>
									<label class="sok-cs-check sok-cs-targets-only-empty">
										<input type="checkbox" v-model="genOptions.only_empty" @change="scheduleScopePreview(0)">
										<span><b>Только пустые поля</b> — заполненные поля обновляться не будут</span>
									</label>
								</section>

								<section class="sok-cs-setup-section">
									<div class="sok-cs-label-row" style="margin-bottom:8px">
										<p class="sok-cs-label" style="margin:0">Общий бриф</p>
										<div class="sok-cs-prompt-tools">
											<button type="button" class="sok-cs-link" :disabled="loading" @click="openTemplates('brief')"><cs-icon name="template" :size="13"></cs-icon> Шаблоны</button>
											<button type="button" class="sok-cs-btn sok-cs-btn-var" :disabled="loading" @click="openVarsPopup('brief')">&#123; &#125; Вставить переменную</button>
											<button type="button" class="sok-cs-link" :disabled="loading || !genPrompt.trim()" @click="openSaveTemplate('brief')">Сохранить как шаблон</button>
										</div>
									</div>
									<textarea
										class="sok-cs-textarea"
										v-model="genPrompt"
										rows="4"
										:maxlength="promptLimits.brief_chars || 5000"
										placeholder="Общее задание для всех выбранных полей. Переменные вставляйте кнопкой «Вставить переменную»."
										@focus="markPromptTarget('brief', $event)"
										@blur="onPromptEdited"
									></textarea>
									<div class="sok-cs-brief-meta">
										<span class="sok-cs-muted">Осталось {{ briefCharsLeft() }} из {{ promptLimits.brief_chars || 5000 }} символов (после подстановки переменных длина тоже ограничивается)</span>
									</div>
									<p
										v-if="briefEmptyWarning"
										class="sok-cs-policy-banner is-info"
										style="margin-top:10px"
									>
										Если бриф и уточнения пусты, ИИ опирается только на название.
									</p>
								</section>

								<section class="sok-cs-setup-section sok-cs-setup-section-accordions">
									<template v-if="showTypeHintsSection">
										<button
											type="button"
											class="sok-cs-advanced-toggle"
											@click="step2Hints = !step2Hints"
										>
											{{ step2Hints ? '▾' : '▸' }} Уточнения по типам
											<span class="sok-cs-muted">{{ showTypeImageHints ? imageOptsSummary : 'общее для нескольких полей одного типа' }}</span>
										</button>
										<div v-if="step2Hints" class="sok-cs-advanced">
											<div v-if="showTypeTextHints" class="sok-cs-hint-block">
												<div class="sok-cs-label-row" style="margin-bottom:6px">
													<span class="sok-cs-mini-label" style="margin:0">Текст</span>
													<div class="sok-cs-prompt-tools">
														<button type="button" class="sok-cs-link" :disabled="loading" @click="openTemplates('text')"><cs-icon name="template" :size="13"></cs-icon> Шаблоны</button>
														<button type="button" class="sok-cs-btn sok-cs-btn-var" :disabled="loading" @click="openVarsPopup('text')">&#123; &#125; Вставить переменную</button>
														<button type="button" class="sok-cs-link" :disabled="loading || !(genOptions.prompts.text || '').trim()" @click="openSaveTemplate('text')">Сохранить как шаблон</button>
													</div>
												</div>
												<textarea class="sok-cs-textarea" rows="2" v-model="genOptions.prompts.text" placeholder="Уточнение для всех текстовых полей" @focus="markPromptTarget('text', $event)" @blur="onPromptEdited"></textarea>
												<template v-if="hasPreviewTextTarget">
													<span class="sok-cs-mini-label" style="margin-top:10px;display:block">Макс. длина анонса, символов</span>
													<input
														class="sok-cs-input"
														type="number"
														min="1"
														placeholder="не ограничено"
														v-model="genOptions.max_preview_chars"
														style="max-width:180px"
													>
													<p class="sok-cs-muted" style="margin:6px 0 0">Только для поля «Анонс» (PREVIEW_TEXT). Пусто — без ограничения.</p>
												</template>
											</div>
											<div v-if="showTypePropHints" class="sok-cs-hint-block">
												<div class="sok-cs-label-row" style="margin-bottom:6px">
													<span class="sok-cs-mini-label" style="margin:0">Свойства</span>
													<div class="sok-cs-prompt-tools">
														<button type="button" class="sok-cs-link" :disabled="loading" @click="openTemplates('properties')"><cs-icon name="template" :size="13"></cs-icon> Шаблоны</button>
														<button type="button" class="sok-cs-btn sok-cs-btn-var" :disabled="loading" @click="openVarsPopup('properties')">&#123; &#125; Вставить переменную</button>
														<button type="button" class="sok-cs-link" :disabled="loading || !(genOptions.prompts.properties || '').trim()" @click="openSaveTemplate('properties')">Сохранить как шаблон</button>
													</div>
												</div>
												<textarea class="sok-cs-textarea" rows="2" v-model="genOptions.prompts.properties" placeholder="Уточнение для всех свойств" @focus="markPromptTarget('properties', $event)" @blur="onPromptEdited"></textarea>
											</div>
											<div v-if="showTypeImageHints" class="sok-cs-hint-block">
												<div class="sok-cs-label-row" style="margin-bottom:6px">
													<span class="sok-cs-mini-label" style="margin:0">Изображения</span>
													<div class="sok-cs-prompt-tools">
														<button type="button" class="sok-cs-link" :disabled="loading" @click="openTemplates('images')"><cs-icon name="template" :size="13"></cs-icon> Шаблоны</button>
														<button type="button" class="sok-cs-btn sok-cs-btn-var" :disabled="loading" @click="openVarsPopup('images')">&#123; &#125; Вставить переменную</button>
														<button type="button" class="sok-cs-link" :disabled="loading || !(genOptions.prompts.images || '').trim()" @click="openSaveTemplate('images')">Сохранить как шаблон</button>
													</div>
												</div>
												<textarea class="sok-cs-textarea" rows="2" v-model="genOptions.prompts.images" placeholder="Уточнение для всех фото" @focus="markPromptTarget('images', $event)" @blur="onPromptEdited"></textarea>
												<div class="sok-cs-help-heading" style="margin:10px 0 6px">
													<span class="sok-cs-mini-label" style="margin:0">Размер</span>
													<cs-help-tip label="Справка по размеру изображений" :wide="true">
														<p>Конечный размер файла. По умолчанию <b>1024×1024</b>.</p>
														<p>Модуль подберёт ближайший размер API. Доступные размеры для модели «{{ genOptions.model_image }}»: {{ imageApiSizesLabel }}.</p>
														<p>Если заданный размер отличается от того, что вернёт ИИ, картинка будет обрезана / кадрирована до нужных пропорций.</p>
														<p>Для отдельного поля свой размер — в «Уточнениях по полям».</p>
													</cs-help-tip>
												</div>
												<div class="sok-cs-advanced-grid sok-cs-advanced-grid-2">
													<label>
														<span class="sok-cs-mini-label">Ширина, px</span>
														<input class="sok-cs-input" type="number" min="64" max="4096" v-model.number="genOptions.images.width" @change="clampImageDefaultSize">
													</label>
													<label>
														<span class="sok-cs-mini-label">Высота, px</span>
														<input class="sok-cs-input" type="number" min="64" max="4096" v-model.number="genOptions.images.height" @change="clampImageDefaultSize">
													</label>
												</div>
												<div class="sok-cs-advanced-grid sok-cs-advanced-grid-2" style="margin-top:10px">
													<label>
														<span class="sok-cs-field-label-row">
															<span class="sok-cs-mini-label">Фон</span>
														</span>
														<select class="sok-cs-select" v-model="genOptions.images.background">
															<option value="default">По умолчанию</option>
															<option value="white">Белый</option>
															<option value="neutral">Серый студийный</option>
															<option value="transparent">Прозрачный</option>
														</select>
													</label>
													<label>
														<span class="sok-cs-field-label-row">
															<span class="sok-cs-mini-label">Качество изображения</span>
															<cs-help-tip label="Справка по качеству изображения" :wide="true">
																<p>Параметр качества в запросе к модели картинок: низкое, среднее или высокое.</p>
																<p>Влияет на детализацию и стоимость.</p>
																<p>По умолчанию — среднее.</p>
															</cs-help-tip>
														</span>
														<select class="sok-cs-select" v-model="genOptions.images.quality">
															<option value="low">Низкое</option>
															<option value="medium">Среднее</option>
															<option value="high">Высокое</option>
														</select>
													</label>
												</div>
												<p class="sok-cs-muted" style="margin:0">Фон и качество — общие для всех картинок задания. В «Уточнениях по полям» задаются режим и размер.</p>
												<label class="sok-cs-check" style="margin-top:8px">
													<input type="checkbox" v-model="genOptions.images.check_realism">
													<span class="sok-cs-field-label-row">
														<span>Проверка на реалистичность фото</span>
														<cs-help-tip label="Справка по проверке реалистичности" :wide="true">
															<p>После генерации картинки отдельный запрос к модели оценивает, насколько фото выглядит реалистично.</p>
															<p>Добавляет стоимость по токенам этого запроса. В прогнозе это входит в строку «Текст и свойства».</p>
														</cs-help-tip>
													</span>
												</label>
												<p v-if="imageSizeClampNote" class="sok-cs-estimate-note sok-cs-estimate-err" style="margin-top:8px">{{ imageSizeClampNote }}</p>
											</div>
										</div>
									</template>

									<button
										type="button"
										class="sok-cs-advanced-toggle"
										@click="step2PerField = !step2PerField"
									>
										{{ showPerFieldPanel ? '▾' : '▸' }} Уточнения по полям
										<span class="sok-cs-muted">
											{{
												!selectedTargets.length
													? 'выберите поля'
													: (
														!showTypeHintsSection
															? 'настройки выбранных полей'
															: (perFieldPromptCount ? 'заполнено ' + perFieldPromptCount : 'индивидуально')
													)
											}}
										</span>
									</button>
									<div v-if="showPerFieldPanel" class="sok-cs-advanced">
										<p v-if="!selectedTargets.length" class="sok-cs-muted">Сначала выберите поля</p>
										<div v-for="t in selectedTargets" :key="'pfp'+t.code" class="sok-cs-perfield">
											<button type="button" class="sok-cs-perfield-head" @click="toggleFieldPrompt(t.code)">
												<span>{{ fieldPromptOpen[t.code] ? '▾' : '▸' }} {{ t.name || t.code }}</span>
												<em v-if="t.type_label" class="sok-cs-type-badge">{{ t.type_label }}</em>
												<span v-if="t.group==='image' && imageFieldMode(t.code)==='edit'" class="sok-cs-badge warn">изменить текущую</span>
												<span v-if="t.group==='image' && imageFieldHasCustomSize(t.code)" class="sok-cs-badge info">{{ imageFieldSizeLabel(t.code) }}</span>
												<span v-if="isHtmlTarget(t) && textFieldHasCustomFormat(t.code)" class="sok-cs-badge info">{{ textFieldFormat(t.code)==='html' ? 'HTML' : 'текст' }}</span>
												<span v-if="isEnumTarget(t) && propsCreateNewAllowed(t.code)" class="sok-cs-badge warn">новые значения</span>
												<span v-if="(genOptions.prompts.by_code||{})[t.code]" class="sok-cs-badge muted">есть уточнение</span>
											</button>
											<div v-if="fieldPromptOpen[t.code] || !showTypeHintsSection" class="sok-cs-perfield-body">
												<div class="sok-cs-label-row" style="margin-bottom:6px">
													<span class="sok-cs-mini-label" style="margin:0">Уточнение</span>
													<div class="sok-cs-prompt-tools">
														<button type="button" class="sok-cs-link" :disabled="loading" @click="openTemplates('field:' + t.code)"><cs-icon name="template" :size="13"></cs-icon> Шаблоны</button>
														<button type="button" class="sok-cs-btn sok-cs-btn-var" :disabled="loading" @click="openVarsPopup('field:' + t.code)">&#123; &#125; Вставить переменную</button>
														<button type="button" class="sok-cs-link" :disabled="loading || !((genOptions.prompts.by_code||{})[t.code] || '').trim()" @click="openSaveTemplate('field:' + t.code)">Сохранить как шаблон</button>
													</div>
												</div>
												<textarea
													class="sok-cs-textarea"
													rows="2"
													:value="(genOptions.prompts.by_code||{})[t.code] || ''"
													@input="setFieldPrompt(t.code, $event.target.value)"
													@focus="markPromptTarget('field:' + t.code, $event)"
													@blur="onPromptEdited"
													:placeholder="t.group==='image' && imageFieldMode(t.code)==='edit' ? 'Например: убери фон, оставь объект на белом' : ('Уточнение только для ' + (t.name || t.code) + '. Пусто = только общий бриф.')"
												></textarea>
												<div v-if="isHtmlTarget(t)" class="sok-cs-hint-block" style="margin-top:10px">
													<span class="sok-cs-mini-label">Формат text/HTML</span>
													<div class="sok-cs-radio-row" role="radiogroup" :aria-label="'Формат ' + (t.name || t.code)">
														<label class="sok-cs-radio">
															<input
																type="radio"
																:name="'sok-cs-text-format-' + t.code"
																value="html"
																:checked="textFieldFormat(t.code)==='html'"
																@change="setTextFieldFormat(t.code, 'html')"
															>
															<span>HTML-разметка</span>
														</label>
														<label class="sok-cs-radio">
															<input
																type="radio"
																:name="'sok-cs-text-format-' + t.code"
																value="text"
																:checked="textFieldFormat(t.code)==='text'"
																@change="setTextFieldFormat(t.code, 'text')"
															>
															<span>Обычный текст</span>
														</label>
													</div>
													<p class="sok-cs-muted" style="margin:6px 0 0">
														По умолчанию HTML. Для анонса часто удобнее обычный текст — выберите здесь.
													</p>
												</div>
												<template v-if="!showTypeTextHints && t.code==='PREVIEW_TEXT'">
													<span class="sok-cs-mini-label" style="margin-top:10px;display:block">Макс. длина анонса, символов</span>
													<input
														class="sok-cs-input"
														type="number"
														min="1"
														placeholder="не ограничено"
														v-model="genOptions.max_preview_chars"
														style="max-width:180px"
													>
													<p class="sok-cs-muted" style="margin:6px 0 0">Пусто — без ограничения.</p>
												</template>
												<div v-if="t.group==='image'" class="sok-cs-hint-block" style="margin-top:10px">
													<span class="sok-cs-mini-label">Как получить картинку</span>
													<select class="sok-cs-select" :value="imageFieldMode(t.code)" @change="setImageFieldMode(t.code, $event.target.value)">
														<option value="new">Нарисовать заново</option>
														<option value="edit">Изменить текущую</option>
													</select>
													<p v-if="imageFieldMode(t.code)==='edit'" class="sok-cs-muted" style="margin:6px 0 0">
														Картинка будет сделана на основе текущей, отдельным запросом. Напишите, что изменить, например: убрать фон. Если у элемента этой картинки нет, генерация новой картинки будет пропущена.
													</p>
													<div class="sok-cs-help-heading" style="margin-top:10px;margin-bottom:6px">
														<span class="sok-cs-mini-label" style="margin:0">Размер</span>
														<cs-help-tip label="Справка по размеру поля" :wide="true">
															<p v-if="showTypeImageHints">Если не задавать — возьмётся общий размер из «Уточнений по типам» (сейчас {{ (genOptions.images && genOptions.images.width) || 1024 }}×{{ (genOptions.images && genOptions.images.height) || 1024 }}px).</p>
															<p v-else>Конечный размер файла. По умолчанию <b>1024×1024</b>.</p>
															<p>Доступные размеры API для модели «{{ genOptions.model_image }}»: {{ imageApiSizesLabel }}.</p>
															<p>Если заданный размер отличается от того, что вернёт ИИ, картинка будет обрезана / кадрирована до нужных пропорций.</p>
														</cs-help-tip>
													</div>
													<div class="sok-cs-advanced-grid sok-cs-advanced-grid-2" v-if="!showTypeImageHints">
														<label>
															<span class="sok-cs-mini-label">Ширина, px</span>
															<input class="sok-cs-input" type="number" min="64" max="4096" v-model.number="genOptions.images.width" @change="clampImageDefaultSize">
														</label>
														<label>
															<span class="sok-cs-mini-label">Высота, px</span>
															<input class="sok-cs-input" type="number" min="64" max="4096" v-model.number="genOptions.images.height" @change="clampImageDefaultSize">
														</label>
													</div>
													<div class="sok-cs-advanced-grid" v-else>
														<label>
															<span class="sok-cs-mini-label">Ширина, px</span>
															<input
																class="sok-cs-input"
																type="number"
																min="64"
																max="4096"
																:placeholder="String(genOptions.images.width || 1024)"
																:value="imageFieldSize(t.code).width"
																@input="setImageFieldSize(t.code, 'width', $event.target.value)"
															>
														</label>
														<label>
															<span class="sok-cs-mini-label">Высота, px</span>
															<input
																class="sok-cs-input"
																type="number"
																min="64"
																max="4096"
																:placeholder="String(genOptions.images.height || 1024)"
																:value="imageFieldSize(t.code).height"
																@input="setImageFieldSize(t.code, 'height', $event.target.value)"
															>
														</label>
													</div>
													<template v-if="!showTypeImageHints">
														<div class="sok-cs-advanced-grid sok-cs-advanced-grid-2" style="margin-top:10px">
															<label>
																<span class="sok-cs-mini-label">Фон</span>
																<select class="sok-cs-select" v-model="genOptions.images.background">
																	<option value="default">По умолчанию</option>
																	<option value="white">Белый</option>
																	<option value="neutral">Серый студийный</option>
																	<option value="transparent">Прозрачный</option>
																</select>
															</label>
															<label>
																<span class="sok-cs-field-label-row">
																	<span class="sok-cs-mini-label">Качество изображения</span>
																	<cs-help-tip label="Справка по качеству изображения" :wide="true">
																		<p>Параметр качества в запросе к модели картинок: низкое, среднее или высокое.</p>
																		<p>Влияет на детализацию и стоимость.</p>
																		<p>По умолчанию — среднее.</p>
																	</cs-help-tip>
																</span>
																<select class="sok-cs-select" v-model="genOptions.images.quality">
																	<option value="low">Низкое</option>
																	<option value="medium">Среднее</option>
																	<option value="high">Высокое</option>
																</select>
															</label>
														</div>
														<label class="sok-cs-check" style="margin-top:8px">
															<input type="checkbox" v-model="genOptions.images.check_realism">
															<span class="sok-cs-field-label-row">
																<span>Проверка на реалистичность фото</span>
																<cs-help-tip label="Справка по проверке реалистичности" :wide="true">
																	<p>После генерации картинки отдельный запрос к модели оценивает, насколько фото выглядит реалистично.</p>
																	<p>Добавляет стоимость по токенам этого запроса. В прогнозе это входит в строку «Текст и свойства».</p>
																</cs-help-tip>
															</span>
														</label>
														<p v-if="imageSizeClampNote" class="sok-cs-estimate-note sok-cs-estimate-err" style="margin-top:8px">{{ imageSizeClampNote }}</p>
													</template>
													<p v-else-if="imageFieldSizeClampNote(t.code)" class="sok-cs-estimate-note sok-cs-estimate-err" style="margin-top:8px">{{ imageFieldSizeClampNote(t.code) }}</p>
													<p v-if="showTypeImageHints" class="sok-cs-muted" style="margin:8px 0 0">Фон и качество — в блоке «Уточнения по типам», здесь режим и размер поля.</p>
												</div>
												<div v-if="isEnumTarget(t)" class="sok-cs-hint-block" style="margin-top:10px;margin-bottom:0">
													<label class="sok-cs-check">
														<input
															type="checkbox"
															:checked="propsCreateNewAllowed(t.code)"
															@change="setPropCreateNew(t.code, $event.target.checked)"
														>
														<span>Разрешить новые значения списка</span>
													</label>
													<p class="sok-cs-muted" style="margin:6px 0 0">Если ИИ предложит вариант вне списка — на шаге 3 можно подтвердить создание.</p>
												</div>
											</div>
										</div>
									</div>

									<button
										type="button"
										class="sok-cs-advanced-toggle"
										@click="step2Advanced = !step2Advanced"
									>
										{{ step2Advanced ? '▾' : '▸' }} Дополнительно
									</button>
									<div v-if="step2Advanced" class="sok-cs-advanced">
										<div class="sok-cs-advanced-grid">
											<label>
												<span class="sok-cs-mini-label">Тон / стиль</span>
												<select class="sok-cs-select" v-model="genOptions.tone">
													<option value="neutral">Нейтральный</option>
													<option value="selling">Продающий</option>
													<option value="technical">Технический</option>
												</select>
											</label>
											<label>
												<span class="sok-cs-mini-label">Язык</span>
												<select class="sok-cs-select" v-model="genOptions.lang">
													<option value="ru">Русский (ru)</option>
													<option value="en">English (en)</option>
												</select>
											</label>
										</div>
									</div>
								</section>
							</fieldset>
						</div>

					<div class="sok-cs-modal-foot">
						<button
							type="button"
							class="sok-cs-btn"
							:disabled="loading || !canGoJobStep1"
							:title="canGoJobStep1 ? '' : 'После запуска состав элементов менять нельзя'"
							@click="goJobStep(1)"
						><cs-icon name="arrowLeft"></cs-icon> К элементам</button>
						<button type="button" class="sok-cs-btn" :disabled="loading || !genHasAny || !canEditJobParams" @click="saveJobFromStep2"><cs-icon name="save"></cs-icon> Сохранить</button>
						<button type="button" class="sok-cs-btn" :disabled="loading || !genHasAny || !canEditJobParams" @click="openTrialConfirm"><cs-icon name="test"></cs-icon> {{ isSectionsMode ? 'Проверить на 1 разделе' : 'Проверить на 1 элементе' }}</button>
						<button type="button" class="sok-cs-btn" :disabled="loading || !genHasAny || aiRequestPreviewLoading" @click="openAiRequestPreview" title="Временная отладка: показать тело запросов к ИИ">Показать запрос ИИ</button>
						<button type="button" class="sok-cs-btn sok-cs-btn-primary" :disabled="loading || !genHasAny || !canEditJobParams || (genOptions.only_empty && !scopePreview.included_count) || (scopePreview.estimate && (scopePreview.estimate.error || !scopePreview.estimate.sufficient_balance))" @click="runJobFromStep2"><cs-icon name="play"></cs-icon> Запустить</button>
					</div>
					</div>

					<aside class="sok-cs-setup-side">
						<div
							class="sok-cs-side-card sok-cs-estimate-card"
							:class="{
								'is-ready': !!(scopePreview.estimate && genHasAny && !scopePreviewLoading && scopePreview.estimate.sufficient_balance && !scopePreview.estimate.error),
								'is-insufficient': !!(scopePreview.estimate && genHasAny && !scopePreviewLoading && (scopePreview.estimate.error || !scopePreview.estimate.sufficient_balance)),
								'is-loading': scopePreviewLoading
							}"
						>
							<div class="sok-cs-side-card-head">
								<h3 class="sok-cs-side-card-title">Прогноз стоимости генерации</h3>
							</div>
							<template v-if="scopePreviewLoading">
								<p class="sok-cs-estimate-loading">
									<span class="sok-cs-inline-spinner" aria-hidden="true"></span>
									Считаем прогноз…
								</p>
							</template>
							<template v-else-if="scopePreview.estimate && scopePreview.estimate.error && genHasAny">
								<p class="sok-cs-estimate-note sok-cs-estimate-err">{{ scopePreview.estimate.error }}</p>
								<button type="button" class="sok-cs-disclosure" style="margin-top:6px" @click="openTariffs">
									<span class="sok-cs-disclosure-mark" aria-hidden="true">→</span>
									Тарифы моделей
								</button>
							</template>
							<template v-else-if="scopePreview.estimate && genHasAny">
								<div class="sok-cs-estimate-total">
									<span class="sok-cs-estimate-total-label">Прогноз списания</span>
									<strong class="sok-cs-estimate-total-val">~{{ formatRub(shownEstimate.total) }}</strong>
								</div>
								<div class="sok-cs-estimate-rows">
									<div class="sok-cs-estimate-row">
										<span>Текст и свойства {{ scopePreview.estimate.text_items ? '(' + scopePreview.estimate.text_items + ')' : '' }}</span>
										<b>{{ formatRub(shownEstimate.text) }}</b>
									</div>
									<div class="sok-cs-estimate-row">
										<span>Изображения {{ scopePreview.estimate.image_items ? '(' + scopePreview.estimate.image_items + ')' : '' }}</span>
										<b>{{ formatRub(shownEstimate.images) }}</b>
									</div>
								</div>
								<p v-if="scopePreview.estimate.sufficient_balance" class="sok-cs-estimate-note">
									После генерации спишется фактическая сумма.
								</p>
								<p v-else class="sok-cs-estimate-note sok-cs-estimate-err">
									Недостаточно средств (доступно {{ formatRub(scopePreview.estimate.available_rub != null ? scopePreview.estimate.available_rub : wallet.available) }})
								</p>
								<button type="button" class="sok-cs-disclosure" style="margin-top:6px" @click="openTariffs">
									<span class="sok-cs-disclosure-mark" aria-hidden="true">→</span>
									Тарифы моделей
								</button>
							</template>
							<p v-else class="sok-cs-muted">
								Выберите целевые поля, чтобы рассчитать прогноз стоимости генерации.
							</p>
						</div>

						<fieldset class="sok-cs-fieldset" :disabled="!canEditJobParams">
							<div class="sok-cs-side-card sok-cs-models-card">
								<div class="sok-cs-side-card-head">
									<h3 class="sok-cs-side-card-title">Качество генерации</h3>
									<span class="sok-cs-badge" :class="aiModels.source === 'api' ? 'ok' : 'muted'" style="font-weight:500;margin-right:0">
										{{ aiModels.source === 'api' ? 'тарифы сервиса' : (aiModels.source === 'cache' ? 'кэш сервиса' : 'нет списка') }}
									</span>
								</div>
								<div class="sok-cs-preset-row">
									<button
										v-for="p in modelPresets"
										:key="'preset-'+p.id"
										type="button"
										class="sok-cs-preset-btn"
										:class="{ 'is-active': genOptions.model_preset === p.id && !genOptions.expert_models }"
										:title="p.hint || ''"
										@click="applyModelPreset(p.id)"
									>{{ p.label }}</button>
								</div>
								<p class="sok-cs-muted" style="margin:6px 0 8px;font-size:12px">
									{{ activePresetHint }}
								</p>
								<div v-if="!genOptions.expert_models" class="sok-cs-models-stack">
									<div class="sok-cs-estimate-row"><span>Текст</span><b>{{ genOptions.model_text }}</b></div>
									<div class="sok-cs-estimate-row"><span>Фото</span><b>{{ genOptions.model_image }}</b></div>
									<button type="button" class="sok-cs-disclosure" @click="enableExpertModels">
										<span class="sok-cs-disclosure-mark" aria-hidden="true">▸</span>
										Выбрать модели вручную
									</button>
								</div>
								<div v-else class="sok-cs-models-stack">
									<label class="sok-cs-models-field">
										<span class="sok-cs-mini-label">Модель для текста и свойств</span>
										<select class="sok-cs-select" v-model="genOptions.model_text" @change="refreshScopePreview">
											<option v-for="m in (aiModels.text || [])" :key="'mt'+m.id" :value="m.id">{{ m.label }}</option>
										</select>
									</label>
									<label class="sok-cs-models-field">
										<span class="sok-cs-mini-label">Модель для изображений</span>
										<select class="sok-cs-select" v-model="genOptions.model_image" @change="refreshScopePreview">
											<option v-for="m in (aiModels.image || [])" :key="'mi'+m.id" :value="m.id">{{ m.label }}</option>
										</select>
									</label>
									<button type="button" class="sok-cs-disclosure" @click="applyModelPreset('middle')">
										<span class="sok-cs-disclosure-mark" aria-hidden="true">▾</span>
										Вернуться к пресетам
									</button>
								</div>
								<p v-if="aiModels.warning" class="sok-cs-muted" style="margin:8px 0 0;font-size:12px;color:#b45309">
									{{ aiModels.warning }}
								</p>
							</div>
						</fieldset>
					</aside>
				</div>

				<div
					v-if="fieldPickerOpen"
					class="sok-cs-modal sok-cs-modal-picker"
					role="dialog"
					aria-modal="true"
					aria-labelledby="sok-cs-picker-title"
					@click.stop
				>
					<div class="sok-cs-modal-head">
						<div>
							<h2 id="sok-cs-picker-title">Выбор полей</h2>
							<p class="sok-cs-modal-summary">Поля и свойства текущего инфоблока</p>
						</div>
						<button type="button" class="sok-cs-btn" @click="closeFieldPicker" title="Закрыть">✕</button>
					</div>
					<div class="sok-cs-modal-body">
						<input
							class="sok-cs-input"
							style="width:100%;margin-bottom:12px"
							v-model="fieldPickerQuery"
							placeholder="Поиск по названию или коду"
						>
						<div class="sok-cs-field-groups">
							<div class="sok-cs-field-group" v-if="pickerFields.length">
								<div class="sok-cs-field-group-title">
									Текстовые поля
									<button type="button" class="sok-cs-link" @click="togglePickerGroup('field', true)">все</button>
									<button type="button" class="sok-cs-link" @click="togglePickerGroup('field', false)">сброс</button>
								</div>
								<label v-for="item in pickerFields" :key="'pf'+item.code" class="sok-cs-check">
									<input type="checkbox" v-model="fieldPickerDraft[item.code]">
									<span>{{ item.name }} <em v-if="item.type_label" class="sok-cs-type-badge">{{ item.type_label }}</em></span>
								</label>
							</div>
							<div class="sok-cs-field-group" v-if="pickerProperties.length">
								<div class="sok-cs-field-group-title">
									Свойства
									<button type="button" class="sok-cs-link" @click="togglePickerGroup('property', true)">все</button>
									<button type="button" class="sok-cs-link" @click="togglePickerGroup('property', false)">сброс</button>
								</div>
								<label v-for="item in pickerProperties" :key="'pp'+item.code" class="sok-cs-check">
									<input type="checkbox" v-model="fieldPickerDraft[item.code]">
									<span>{{ item.name }} <code class="sok-cs-code">{{ item.code }}</code> <em v-if="item.type_label" class="sok-cs-type-badge">{{ item.type_label }}</em></span>
								</label>
							</div>
							<div class="sok-cs-field-group" v-if="pickerSeo.length">
								<div class="sok-cs-field-group-title">
									SEO
									<button type="button" class="sok-cs-link" @click="togglePickerGroup('seo', true)">все</button>
									<button type="button" class="sok-cs-link" @click="togglePickerGroup('seo', false)">сброс</button>
								</div>
								<p class="sok-cs-muted" style="margin:0 0 8px">
									Поля вкладки «SEO» элемента. Пустое значение у элемента значит «наследовать шаблон инфоблока/раздела»; при применении ИИ запишет явное переопределение.
								</p>
								<label v-for="item in pickerSeo" :key="'ps'+item.code" class="sok-cs-check">
									<input type="checkbox" v-model="fieldPickerDraft[item.code]">
									<span>{{ item.name }} <em v-if="item.type_label" class="sok-cs-type-badge">{{ item.type_label }}</em></span>
								</label>
							</div>
							<div class="sok-cs-field-group" v-if="pickerImages.length">
								<div class="sok-cs-field-group-title">
									Изображения
									<button type="button" class="sok-cs-link" @click="togglePickerGroup('image', true)">все</button>
									<button type="button" class="sok-cs-link" @click="togglePickerGroup('image', false)">сброс</button>
								</div>
								<p
									v-if="picturePolicy && picturePolicy.preview_from_detail"
									class="sok-cs-muted"
									style="margin:0 0 8px"
								>
									В инфоблоке анонс создаётся из детальной картинки.
									<span v-if="fieldPickerDraft.PREVIEW_PICTURE && fieldPickerDraft.DETAIL_PICTURE"> При выборе обеих анонс от ИИ при применении может быть заменён уменьшенной детальной.</span>
									<span v-else> Обычно достаточно выбрать только детальную.</span>
								</p>
								<label v-for="item in pickerImages" :key="'pi'+item.code" class="sok-cs-check">
									<input type="checkbox" v-model="fieldPickerDraft[item.code]">
									<span>{{ item.name }} <code class="sok-cs-code">{{ item.code }}</code> <em v-if="item.type_label" class="sok-cs-type-badge">{{ item.type_label }}</em></span>
								</label>
							</div>
						</div>
					</div>
					<div class="sok-cs-modal-foot">
						<button type="button" class="sok-cs-btn" @click="closeFieldPicker">Отмена</button>
						<button type="button" class="sok-cs-btn sok-cs-btn-primary" @click="applyFieldPicker">Готово</button>
					</div>
				</div>

				<div
					v-if="templatesOpen"
					class="sok-cs-modal sok-cs-modal-picker"
					role="dialog"
					aria-modal="true"
					aria-labelledby="sok-cs-tpl-title"
					@click.stop
				>
					<div class="sok-cs-modal-head">
						<div>
							<h2 id="sok-cs-tpl-title">Шаблоны промптов</h2>
							<p class="sok-cs-modal-summary">Вставка в {{ templateTargetLabel(templateApplyTarget) }}</p>
						</div>
						<button type="button" class="sok-cs-btn" @click="closeTemplates" title="Закрыть">✕</button>
					</div>
					<div class="sok-cs-modal-body">
						<input
							class="sok-cs-input"
							style="width:100%;margin-bottom:12px"
							v-model="templateQuery"
							placeholder="Поиск по названию, назначению или тегу"
						>
						<div v-if="!filteredTemplates.length" class="sok-cs-empty">Нет шаблонов</div>
						<div v-else class="sok-cs-tpl-list">
							<div v-for="tpl in filteredTemplates" :key="tpl.id" class="sok-cs-tpl-card">
								<div class="sok-cs-tpl-card-top">
									<strong>{{ tpl.name }}</strong>
									<span v-if="tpl.builtin" class="sok-cs-badge muted">готовая</span>
									<span v-for="tag in (tpl.tags||[])" :key="tpl.id+tag" class="sok-cs-badge">{{ tag }}</span>
								</div>
								<p class="sok-cs-muted" v-if="tpl.purpose">{{ tpl.purpose }}</p>
								<pre class="sok-cs-tpl-preview">{{ tpl.body }}</pre>
								<div class="sok-cs-tpl-actions">
									<button type="button" class="sok-cs-btn sok-cs-btn-primary" @click="applyTemplate(tpl, 'replace')">Подставить</button>
									<button type="button" class="sok-cs-btn" @click="applyTemplate(tpl, 'append')">Добавить в конец</button>
									<button
										v-if="!tpl.builtin"
										type="button"
										class="sok-cs-btn"
										@click="deleteTemplate(tpl)"
									>Удалить</button>
								</div>
							</div>
						</div>
					</div>
					<div class="sok-cs-modal-foot">
						<button type="button" class="sok-cs-btn" @click="closeTemplates">Закрыть</button>
					</div>
				</div>

				<div
					v-if="templateSaveOpen"
					class="sok-cs-modal sok-cs-modal-picker"
					role="dialog"
					aria-modal="true"
					aria-labelledby="sok-cs-tpl-save-title"
					@click.stop
				>
					<div class="sok-cs-modal-head">
						<div>
							<h2 id="sok-cs-tpl-save-title">Сохранить шаблон</h2>
							<p class="sok-cs-modal-summary">Сохраняем {{ templateTargetLabel(templateSaveTarget) }}</p>
						</div>
						<button type="button" class="sok-cs-btn" @click="templateSaveOpen=false" title="Закрыть">✕</button>
					</div>
					<div class="sok-cs-modal-body">
						<label class="sok-cs-hint-block">
							<span class="sok-cs-mini-label">Название</span>
							<input class="sok-cs-input" style="width:100%" v-model="templateSaveName" placeholder="Например: Анонс нержавейка">
						</label>
						<label class="sok-cs-hint-block">
							<span class="sok-cs-mini-label">Назначение</span>
							<input class="sok-cs-input" style="width:100%" v-model="templateSavePurpose" placeholder="Для чего этот промпт">
						</label>
						<label class="sok-cs-hint-block">
							<span class="sok-cs-mini-label">Теги через запятую</span>
							<input class="sok-cs-input" style="width:100%" v-model="templateSaveTags" placeholder="товар, анонс">
						</label>
					</div>
					<div class="sok-cs-modal-foot">
						<button type="button" class="sok-cs-btn" @click="templateSaveOpen=false">Отмена</button>
						<button type="button" class="sok-cs-btn sok-cs-btn-primary" :disabled="loading" @click="saveCurrentAsTemplate">Сохранить</button>
					</div>
				</div>

				<div
					v-if="promptVarsOpen"
					class="sok-cs-modal sok-cs-modal-picker"
					role="dialog"
					aria-modal="true"
					aria-labelledby="sok-cs-vars-title"
					@click.stop
				>
					<div class="sok-cs-modal-head">
						<div>
							<h2 id="sok-cs-vars-title">Вставить переменную</h2>
							<p class="sok-cs-modal-summary">Клик по строке вставляет код поля в активный промпт</p>
						</div>
						<button type="button" class="sok-cs-btn" @click="closeVarsPopup" title="Закрыть">✕</button>
					</div>
					<div class="sok-cs-modal-body">
						<input class="sok-cs-input" style="width:100%;margin-bottom:12px" v-model="varsQuery" placeholder="Поиск по названию или коду поля">
						<p v-if="!filteredVars.length" class="sok-cs-muted">{{ fieldCatalog.length ? 'Ничего не найдено' : 'Список полей ещё не загружен' }}</p>
						<template v-if="varsFields.length">
							<p class="sok-cs-label">Поля элемента</p>
							<button v-for="ph in varsFields" :key="ph.token" type="button" class="sok-cs-picker-row" @click="insertPlaceholder(ph.token)">
								<span>{{ ph.label }}</span>
								<code>{{ ph.code }}</code>
							</button>
						</template>
						<template v-if="varsProperties.length">
							<p class="sok-cs-label">Свойства инфоблока</p>
							<button v-for="ph in varsProperties" :key="ph.token" type="button" class="sok-cs-picker-row" @click="insertPlaceholder(ph.token)">
								<span>{{ ph.label }}</span>
								<code>{{ ph.code }}</code>
							</button>
						</template>
						<template v-if="varsSeo.length">
							<p class="sok-cs-label">SEO</p>
							<button v-for="ph in varsSeo" :key="ph.token" type="button" class="sok-cs-picker-row" @click="insertPlaceholder(ph.token)">
								<span>{{ ph.label }}</span>
								<code>{{ ph.code }}</code>
							</button>
						</template>
					</div>
					<div class="sok-cs-modal-foot">
						<button type="button" class="sok-cs-btn" @click="closeVarsPopup">Закрыть</button>
					</div>
				</div>
			</div>

			<div
				v-if="aiRequestPreviewOpen"
				class="sok-cs-modal-backdrop"
				@click.self="closeAiRequestPreview"
			>
				<div class="sok-cs-modal sok-cs-modal-ai-preview" role="dialog" aria-modal="true" aria-labelledby="sok-cs-ai-preview-title">
					<div class="sok-cs-modal-head">
						<div>
							<h2 id="sok-cs-ai-preview-title">Запрос к ИИ (черновик)</h2>
							<p class="sok-cs-modal-summary">Временная отладка: что уйдёт в сервис для первой выбранной сущности. Запрос не отправляется.</p>
						</div>
						<button type="button" class="sok-cs-btn" @click="closeAiRequestPreview">✕</button>
					</div>
					<div class="sok-cs-modal-body">
						<p v-if="aiRequestPreviewLoading" class="sok-cs-muted">Собираем…</p>
						<pre v-else class="sok-cs-ai-preview-pre">{{ formatAiRequestPreview() }}</pre>
					</div>
					<div class="sok-cs-modal-foot">
						<button type="button" class="sok-cs-btn" @click="closeAiRequestPreview">Закрыть</button>
					</div>
				</div>
			</div>

			<div
				v-if="trialConfirmOpen"
				class="sok-cs-modal-backdrop"
				@click.self="trialConfirmOpen=false"
			>
				<div class="sok-cs-modal" role="dialog" aria-modal="true" aria-labelledby="sok-cs-trial-title">
					<div class="sok-cs-modal-head">
						<div>
							<h2 id="sok-cs-trial-title">{{ isSectionsMode ? 'Проверить на 1 разделе' : 'Проверить на 1 элементе' }}</h2>
							<p class="sok-cs-modal-summary">Пробный запуск перед полной генерацией</p>
						</div>
						<button type="button" class="sok-cs-btn" @click="trialConfirmOpen=false">✕</button>
					</div>
					<div class="sok-cs-modal-body">
						<p style="margin:0 0 10px">
							Будет выполнена генерация для <b>первого элемента</b> из списка
							<template v-if="trialFirstElementMeta.id">
								— <b>{{ trialFirstElementMeta.name }}</b> #{{ trialFirstElementMeta.id }}
							</template>.
							Вы сможете оценить результат «Было → Стало» и решить, запускать ли остальных.
						</p>
						<ul class="sok-cs-wait-hints" style="margin:0">
							<li>Откроется шаг «3. Результаты»; обработается только первый элемент, затем генерация остановится.</li>
							<li>Списание — по факту ответа ИИ только за этот элемент; остальные спишутся при продолжении.</li>
							<li>В каталог ничего не записывается, пока вы не нажмёте «Применить».</li>
							<li>После пробной генерации можно «Продолжить для остальных» или «Вернуться к параметрам»</li>
						</ul>
					</div>
					<div class="sok-cs-modal-foot">
						<button type="button" class="sok-cs-btn" @click="trialConfirmOpen=false">Отмена</button>
						<button type="button" class="sok-cs-btn sok-cs-btn-primary" :disabled="loading" @click="confirmTrialStart">Запустить</button>
					</div>
				</div>
			</div>

			<div
				v-if="resetConfirmOpen"
				class="sok-cs-modal-backdrop"
				@click.self="resetConfirmOpen=false"
			>
				<div class="sok-cs-modal" role="dialog" aria-modal="true">
					<div class="sok-cs-modal-head">
						<div>
							<h2>Сбросить всё (на шаг 2)?</h2>
							<p class="sok-cs-modal-summary">Отмена результатов генерации и возврат к редактированию задания</p>
						</div>
						<button type="button" class="sok-cs-btn" @click="resetConfirmOpen=false">✕</button>
					</div>
					<div class="sok-cs-modal-body">
						<p style="margin:0 0 10px">Что произойдёт при сбросе:</p>
						<ul class="sok-cs-wait-hints" style="margin:0">
							<li>Все полученные от ИИ черновые ответы на шаге <b>«3. Результаты»</b> будут очищены, а сам шаг 3 станет недоступен до нового запуска.</li>
							<li>Задание вернётся в статус <b>«Черновик»</b>.</li>
							<li>Откроется вкладка <b>«2. Параметры»</b> (а также разблокируется <b>«1. Элементы»</b>) — вы сможете поменять список полей, промпт или опцию «Только пустые поля» и запустить генерацию заново.</li>
						</ul>
					</div>
					<div class="sok-cs-modal-foot">
						<button type="button" class="sok-cs-btn" @click="resetConfirmOpen=false">Отмена</button>
						<button type="button" class="sok-cs-btn sok-cs-btn-primary" :disabled="loading" @click="resetCurrentJobToDraft">↺ Сбросить всё (на шаг 2)</button>
					</div>
				</div>
			</div>

			<div
				v-if="deleteConfirmOpen && deleteTargetJob"
				class="sok-cs-modal-backdrop"
				@click.self="deleteConfirmOpen=false; deleteTargetJob=null"
			>
				<div class="sok-cs-modal" role="dialog" aria-modal="true" aria-labelledby="sok-cs-delete-job-title">
					<div class="sok-cs-modal-head">
						<div>
							<h2 id="sok-cs-delete-job-title">Удалить задание?</h2>
							<p class="sok-cs-modal-summary">{{ deleteTargetJob.title }} · #{{ deleteTargetJob.id }}</p>
						</div>
						<button type="button" class="sok-cs-btn" @click="deleteConfirmOpen=false; deleteTargetJob=null">✕</button>
					</div>
					<div class="sok-cs-modal-body">
						<p style="margin:0">Задание будет безвозвратно удалено.</p>
					</div>
					<div class="sok-cs-modal-foot">
						<button type="button" class="sok-cs-btn" @click="deleteConfirmOpen=false; deleteTargetJob=null">Отмена</button>
						<button type="button" class="sok-cs-btn sok-cs-btn-primary" :disabled="loading" @click="confirmDeleteJob"><cs-icon name="trash"></cs-icon> Удалить</button>
					</div>
				</div>
			</div>

			<div
				v-if="forkModalOpen"
				class="sok-cs-modal-backdrop"
				@click.self="forkModalOpen=false"
			>
				<div class="sok-cs-modal" role="dialog" aria-modal="true">
					<div class="sok-cs-modal-head">
						<div>
							<h2>В новое задание ({{ reviewCheckedCount }})</h2>
							<p class="sok-cs-modal-summary">Создание нового черновика для повторной генерации выбранных элементов</p>
						</div>
						<button type="button" class="sok-cs-btn" @click="forkModalOpen=false">✕</button>
					</div>
					<div class="sok-cs-modal-body">
						<p style="margin:0 0 12px">
							Создаём новое задание с выбранными элементами (<b>{{ reviewCheckedCount }} шт.</b>). Текущие параметры шага 2 (целевые поля, общий бриф, уточнения и настройки) будут скопированы — после создания сразу откроется вкладка «2. Параметры» нового задания.
						</p>
						<label class="sok-cs-check" style="margin:0;display:flex;align-items:flex-start;gap:8px;padding:10px 12px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px">
							<input type="checkbox" v-model="forkRemoveFromSource">
							<span><b>Удалить выбранные элементы из текущего задания</b> — убрать эти позиции из исходного задания #{{ job && job.id }}, чтобы они остались только в новом</span>
						</label>
					</div>
					<div class="sok-cs-modal-foot">
						<button type="button" class="sok-cs-btn" @click="forkModalOpen=false">Отмена</button>
						<button type="button" class="sok-cs-btn sok-cs-btn-primary" :disabled="loading || !reviewCheckedCount" @click="forkSelectedToNewDraft">Создать новое задание</button>
					</div>
				</div>
			</div>

			<div
				v-if="listColumnsOpen"
				class="sok-cs-modal-backdrop"
				@click.self="closeListColumns"
			>
				<div class="sok-cs-modal sok-cs-modal-picker" role="dialog" aria-modal="true" aria-labelledby="sok-cs-cols-title">
					<div class="sok-cs-modal-head">
						<div>
							<h2 id="sok-cs-cols-title">Настройка списка</h2>
							<p class="sok-cs-modal-summary">Отметьте колонки и перетащите строки, чтобы изменить порядок</p>
						</div>
						<button type="button" class="sok-cs-btn" @click="closeListColumns" title="Закрыть">✕</button>
					</div>
					<div class="sok-cs-modal-body">
						<ul class="sok-cs-cols-list">
							<li
								v-for="col in listColumnsDraft"
								:key="'col'+col.id"
								class="sok-cs-cols-item"
								:class="{ 'is-off': !col.on }"
								draggable="true"
								@dragstart="onListColDragStart(col.id, $event)"
								@dragover.prevent
								@drop.prevent="onListColDrop(col.id)"
							>
								<span class="sok-cs-cols-handle" title="Перетащить">⋮⋮</span>
								<label class="sok-cs-check sok-cs-cols-check">
									<input
										type="checkbox"
										:checked="col.on"
										:disabled="col.id==='photo' || col.id==='name'"
										@change="toggleListColumnDraft(col.id, $event.target.checked)"
									>
									<span>
										{{ col.label }}
										<code v-if="!col.builtin" class="sok-cs-code">{{ col.code || col.id }}</code>
										<em v-if="col.hint" class="sok-cs-muted" style="font-style:normal;display:block;font-size:12px">{{ col.hint }}</em>
									</span>
								</label>
							</li>
						</ul>
					</div>
					<div class="sok-cs-modal-foot">
						<button type="button" class="sok-cs-btn" @click="resetListColumns">По умолчанию</button>
						<button type="button" class="sok-cs-btn" @click="closeListColumns">Отмена</button>
						<button type="button" class="sok-cs-btn sok-cs-btn-primary" @click="applyListColumns">Применить</button>
					</div>
				</div>
			</div>

			<div
				v-if="imageLightbox.open"
				class="sok-cs-modal-backdrop sok-cs-lightbox"
				@click.self="closeImageLightbox"
			>
				<div class="sok-cs-lightbox-card" role="dialog" aria-modal="true">
					<div class="sok-cs-lightbox-head">
						<div class="sok-cs-lightbox-title">
							<strong>{{ imageLightbox.title || 'Фото' }}</strong>
							<span v-if="imageLightboxSizeLabel" class="sok-cs-lightbox-meta">{{ imageLightboxSizeLabel }}</span>
						</div>
						<button type="button" class="sok-cs-btn" @click="closeImageLightbox">✕</button>
					</div>
					<div class="sok-cs-lightbox-body">
						<div class="sok-cs-lightbox-frame" title="Границы файла">
							<img
								class="sok-cs-lightbox-img"
								:src="imageLightbox.src"
								:alt="imageLightbox.title || ''"
								@load="onLightboxImgLoad"
							>
						</div>
					</div>
				</div>
			</div>

			</template>
		</div>
		`,
	}).mount('#sok-cs-app');
	} // bootApp

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', start);
	} else {
		start();
	}
})();
