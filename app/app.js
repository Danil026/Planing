(function () {
    'use strict';

    const APP = window.APP || {};

    const state = {
        month: '',
        me: {},
        adminIds: [],
        users: [],
        usersById: new Map(),
        planningObjects: [],
        summaryObjects: [],
        allObjects: [],
        articleTree: [],
        allArticles: [],
        sectionMap: new Map(),
        plans: {},
        settings: null,
        availableLists: [],
        defaultStep2Users: [],
        flags: {},
        storage: {},
        warnings: [],
        pageToken: APP.pageToken || '',
        tab: '',
        objectId: '',
        stage: 1,
        search: '',
        collapsed: new Set(),
        dirty: false,
        dirtyChanges: emptyChanges(),
        saving: false,
        settingsDirty: false,
        pickerValues: {},
        modal: null,
        peopleListBuilt: false,
        summaryPrefs: loadSummaryPrefs()
    };

    const dom = {
        monthInput: document.getElementById('monthInput'),
        refreshBtn: document.getElementById('refreshBtn'),
        tabs: Array.prototype.slice.call(document.querySelectorAll('.tab')),
        tabsByName: {},
        panels: {
            planning: document.getElementById('panel-planning'),
            summary: document.getElementById('panel-summary'),
            settings: document.getElementById('panel-settings')
        },
        warnings: document.getElementById('warnings'),
        planningEmpty: document.getElementById('planningEmpty'),
        planningWorkspace: document.getElementById('planningWorkspace'),
        objectSelect: document.getElementById('objectSelect'),
        objectMeta: document.getElementById('objectMeta'),
        stageSwitch: document.getElementById('stageSwitch'),
        stageTitle: document.getElementById('stageTitle'),
        stageHint: document.getElementById('stageHint'),
        searchInput: document.getElementById('searchInput'),
        searchClear: document.getElementById('searchClear'),
        saveState: document.getElementById('saveState'),
        tableContainer: document.getElementById('tableContainer'),
        totalsContainer: document.getElementById('totalsContainer'),
        planActions: document.getElementById('planActions'),
        planCard: document.getElementById('planCard'),
        summaryEmpty: document.getElementById('summaryEmpty'),
        summaryWorkspace: document.getElementById('summaryWorkspace'),
        scenarioSelect: document.getElementById('scenarioSelect'),
        mainObjectSelect: document.getElementById('mainObjectSelect'),
        pinTotalCheckbox: document.getElementById('pinTotalCheckbox'),
        pinMainCheckbox: document.getElementById('pinMainCheckbox'),
        summaryRefreshBtn: document.getElementById('summaryRefreshBtn'),
        summaryKpi: document.getElementById('summaryKpi'),
        summaryMatrix: document.getElementById('summaryMatrix'),
        settingsContent: document.getElementById('settingsContent'),
        footerNote: document.getElementById('footerNote'),
        peopleModal: document.getElementById('peopleModal'),
        peopleModalTitle: document.getElementById('peopleModalTitle'),
        peopleModalSearch: document.getElementById('peopleModalSearch'),
        peopleModalList: document.getElementById('peopleModalList'),
        peopleModalCount: document.getElementById('peopleModalCount'),
        peopleModalSave: document.getElementById('peopleModalSave'),
        peopleModalCancel: document.getElementById('peopleModalCancel'),
        toast: document.getElementById('toast')
    };

    dom.tabs.forEach(function (tab) {
        dom.tabsByName[tab.getAttribute('data-tab')] = tab;
    });

    let toastTimer = null;

    /* ==================================================================
     * Вспомогательные функции
     * ================================================================== */

    function emptyChanges() {
        return { initial: {}, final: {}, fact: {} };
    }

    function loadSummaryPrefs() {
        const defaults = { scenario: 'initial', mainId: '', pinTotal: true, pinMain: false };
        try {
            const raw = localStorage.getItem('budgetAppSummaryPrefs_v1');
            if (!raw) return defaults;
            const parsed = JSON.parse(raw);
            if (!parsed || typeof parsed !== 'object') return defaults;
            if (['initial', 'final', 'fact', 'deviation'].indexOf(parsed.scenario) !== -1) {
                defaults.scenario = parsed.scenario;
            }
            if (typeof parsed.mainId === 'string') defaults.mainId = parsed.mainId;
            defaults.pinTotal = parsed.pinTotal !== false;
            defaults.pinMain = !!parsed.pinMain;
        } catch (e) { /* localStorage может быть недоступен */ }
        return defaults;
    }

    function saveSummaryPrefs() {
        try {
            localStorage.setItem('budgetAppSummaryPrefs_v1', JSON.stringify(state.summaryPrefs));
        } catch (e) { /* ignore */ }
    }

    function esc(value) {
        const map = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' };
        return String(value == null ? '' : value).replace(/[&<>"']/g, function (ch) {
            return map[ch];
        });
    }

    function hasValue(value) {
        return typeof value === 'number' && isFinite(value);
    }

    function getVal(bucket, articleId) {
        if (!bucket) return null;
        const value = bucket[articleId];
        return hasValue(value) ? value : null;
    }

    function hasAnyValue(bucket) {
        if (!bucket) return false;
        return Object.keys(bucket).some(function (key) {
            return hasValue(bucket[key]);
        });
    }

    const numberFormatter = new Intl.NumberFormat('ru-RU', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2
    });

    function fmtAmount(value) {
        return numberFormatter.format(value).replace(/\u00A0/g, ' ');
    }

    function fmtSigned(value) {
        return value > 0 ? '+' + fmtAmount(value) : fmtAmount(value);
    }

    function formatInputValue(value) {
        return hasValue(value) ? fmtAmount(value) : '';
    }

    function parseAmount(raw) {
        const original = String(raw == null ? '' : raw).trim();
        if (original === '') return { ok: true, value: null };
        let normalized = original.replace(/\s+/g, '').replace(',', '.');
        if (!/^\d+(\.\d*)?$/.test(normalized)) return { ok: false, value: null };
        if (normalized.endsWith('.')) normalized += '0';
        const value = Number(normalized);
        if (!isFinite(value)) return { ok: false, value: null };
        return { ok: true, value: Math.round(value * 100) / 100 };
    }

    function roundMoney(value) {
        return Math.round(value * 100) / 100;
    }

    function formatDateTime(value) {
        const text = String(value == null ? '' : value).trim();
        if (text === '') return '';
        const match = text.match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/);
        if (match) {
            return match[3] + '.' + match[2] + '.' + match[1] + ' ' + match[4] + ':' + match[5];
        }
        return text;
    }

    function hasDirtyChanges() {
        return ['initial', 'final', 'fact'].some(function (field) {
            return state.dirtyChanges[field] && Object.keys(state.dirtyChanges[field]).length > 0;
        });
    }

    function clearDirty() {
        state.dirtyChanges = emptyChanges();
        state.dirty = false;
    }

    function userName(id) {
        const numeric = Number(id);
        if (!numeric) return '';
        const user = state.usersById.get(numeric);
        return user ? user.name : 'Сотрудник #' + numeric;
    }

    function userPosition(id) {
        const user = state.usersById.get(Number(id));
        return user ? (user.position || '') : '';
    }

    function namesShort(ids, limit) {
        const list = (ids || []).map(userName).filter(function (name) { return name !== ''; });
        const max = limit || 3;
        if (list.length === 0) return '';
        if (list.length <= max) return list.join(', ');
        return list.slice(0, max).join(', ') + ' +' + (list.length - max);
    }

    function namesFull(ids) {
        return (ids || []).map(userName).filter(function (name) { return name !== ''; }).join(', ');
    }

    function currentObject() {
        return state.planningObjects.find(function (object) {
            return String(object.id) === String(state.objectId);
        }) || null;
    }

    function objectByAnyId(id) {
        const key = String(id);
        return state.allObjects.find(function (object) { return String(object.id) === key; }) ||
            state.summaryObjects.find(function (object) { return String(object.id) === key; }) ||
            state.planningObjects.find(function (object) { return String(object.id) === key; }) ||
            null;
    }

    function normalizeAmountMap(raw) {
        const out = {};
        if (!raw || typeof raw !== 'object') return out;
        Object.keys(raw).forEach(function (key) {
            const value = raw[key];
            if (hasValue(value) && value >= 0) out[String(key)] = roundMoney(value);
        });
        return out;
    }

    function normalizePlan(raw, object) {
        const source = raw && typeof raw === 'object' ? raw : {};
        const obj = object || {};
        const stage1Status = source.stage1Status === 'done' ? 'done' : 'draft';
        let stage2Status = source.stage2Status === 'done'
            ? 'done'
            : (source.stage2Status === 'draft' ? 'draft' : 'not_started');
        if (stage1Status !== 'done') stage2Status = 'not_started';

        return {
            id: source.id ? String(source.id) : '',
            planKey: source.planKey || (state.month + '|' + String(obj.id || source.objectId || '')),
            period: source.period || state.month,
            objectId: String(source.objectId || obj.id || ''),
            objectName: source.objectName || obj.name || '',
            objectKind: source.objectKind || obj.kind || 'ops',
            step1Users: Array.isArray(source.step1Users) ? source.step1Users.map(Number) : [],
            step2Users: Array.isArray(source.step2Users) ? source.step2Users.map(Number) : [],
            planInitial: normalizeAmountMap(source.planInitial),
            planFinal: normalizeAmountMap(source.planFinal),
            fact: normalizeAmountMap(source.fact),
            stage1Status: stage1Status,
            stage2Status: stage2Status,
            stage1By: Number(source.stage1By || 0),
            stage1At: source.stage1At || '',
            stage2By: Number(source.stage2By || 0),
            stage2At: source.stage2At || '',
            version: Number(source.version || 0),
            updatedAt: source.updatedAt || '',
            updatedBy: Number(source.updatedBy || 0)
        };
    }

    function blankPlan(object) {
        return normalizePlan({}, object);
    }

    function getPlanFor(objectId, create) {
        const key = String(objectId);
        if (state.plans[key]) return state.plans[key];
        if (!create) return null;
        const object = objectByAnyId(key);
        if (!object) return null;
        state.plans[key] = blankPlan(object);
        return state.plans[key];
    }

    function planBucket(plan, field) {
        if (field === 'initial') return plan.planInitial || {};
        if (field === 'final') return plan.planFinal || {};
        return plan.fact || {};
    }

    function setPlanBucketValue(plan, field, articleId, value) {
        const property = field === 'initial' ? 'planInitial' : (field === 'final' ? 'planFinal' : 'fact');
        if (!plan[property] || typeof plan[property] !== 'object') plan[property] = {};
        if (value === null) delete plan[property][articleId];
        else plan[property][articleId] = value;
    }

    function stage2EligibleIds(object) {
        const ids = [];
        function add(id) {
            const n = Number(id);
            if (n > 0 && ids.indexOf(n) === -1) ids.push(n);
        }
        if (!object.blockDefaultStep2) {
            (state.defaultStep2Users || []).forEach(add);
        }
        (object.step2Users || []).forEach(add);
        return ids;
    }

    function canEditStage1(object, plan) {
        return !!(object && plan && object.canFillStage1 && plan.stage1Status !== 'done');
    }

    function canEditStage2(object, plan) {
        return !!(object && plan && object.canFillStage2 && plan.stage1Status === 'done' && plan.stage2Status !== 'done');
    }

    function getStatusInfo(plan) {
        if (!plan) return { label: 'Не начат', cls: 'status--empty' };
        if (plan.stage1Status !== 'done') {
            return hasAnyValue(plan.planInitial)
                ? { label: 'Этап 1: черновик', cls: 'status--progress' }
                : { label: 'Не начат', cls: 'status--empty' };
        }
        if (plan.stage2Status === 'done') return { label: 'Закрыт', cls: 'status--done' };
        if (plan.stage2Status === 'draft') return { label: 'Этап 2: заполняется', cls: 'status--progress' };
        return { label: 'Ожидает этап 2', cls: 'status--warn' };
    }

    function completionInfo(byId, at) {
        const who = Number(byId) > 0 ? userName(byId) : '';
        const when = formatDateTime(at);
        if (who && when) return 'Завершил: ' + who + ', ' + when + '.';
        if (who) return 'Завершил: ' + who + '.';
        if (when) return when;
        return '';
    }

    function scenarioLabel(scenario) {
        if (scenario === 'final') return 'План_Конец';
        if (scenario === 'fact') return 'Факт';
        if (scenario === 'deviation') return 'Отклонение';
        return 'План_Исход';
    }

    function showToast(message, isError) {
        if (!dom.toast) return;
        dom.toast.textContent = String(message);
        dom.toast.classList.toggle('is-error', !!isError);
        dom.toast.classList.add('is-visible');
        if (toastTimer) clearTimeout(toastTimer);
        toastTimer = setTimeout(function () {
            dom.toast.classList.remove('is-visible');
        }, 3600);
    }

    async function api(action, params) {
        const body = new FormData();
        body.append('action', action);
        body.append('page_token', state.pageToken);
        Object.keys(params || {}).forEach(function (key) {
            const value = params[key];
            if (value === null || value === undefined) return;
            if (typeof value === 'string') body.append(key, value);
            else body.append(key, JSON.stringify(value));
        });

        let response;
        try {
            response = await fetch('', { method: 'POST', body: body, credentials: 'same-origin' });
        } catch (error) {
            throw new Error('Нет связи с сервером приложения.');
        }

        const text = await response.text();
        let data;
        try {
            data = JSON.parse(text);
        } catch (error) {
            throw new Error('Сервер вернул некорректный ответ.');
        }
        if (!response.ok || (data && data.error)) {
            throw new Error((data && data.error) ? data.error : ('Ошибка ' + response.status));
        }
        return data;
    }

    /* ==================================================================
     * Данные приложения и переключение разделов
     * ================================================================== */

    function indexTree() {
        state.allArticles = [];
        state.sectionMap = new Map();

        function walk(node) {
            if (!node || typeof node !== 'object') return;
            node.children = Array.isArray(node.children) ? node.children : [];
            node.articles = Array.isArray(node.articles) ? node.articles : [];
            node.kind = 'section';
            node._articles = [];
            if (node.id) state.sectionMap.set(String(node.id), node);

            node.children.forEach(walk);

            node.articles.forEach(function (article) {
                article.kind = 'article';
                node._articles.push(article);
                state.allArticles.push(article);
            });

            node.children.forEach(function (child) {
                node._articles = node._articles.concat(child._articles || []);
            });
        }

        state.articleTree.forEach(walk);
    }

    function availableTabs() {
        const canPlanning = state.planningObjects.length > 0;
        const canSummary = !!(state.flags.canViewSummary && state.summaryObjects.length > 0);
        const canSettings = !!state.flags.isAdmin;
        const tabs = { planning: canPlanning, summary: canSummary, settings: canSettings };
        if (!tabs.planning && !tabs.summary && !tabs.settings) tabs.planning = true;
        return tabs;
    }

    function chooseInitialTab() {
        const tabs = availableTabs();
        if (tabs.settings && (!state.storage.configured || !state.flags.hasSources || !state.flags.hasArticleList)) {
            return 'settings';
        }
        if (tabs.planning && state.planningObjects.length > 0) return 'planning';
        if (tabs.summary) return 'summary';
        if (tabs.settings) return 'settings';
        return 'planning';
    }

    function ensureSummaryPrefs() {
        if (['initial', 'final', 'fact', 'deviation'].indexOf(state.summaryPrefs.scenario) === -1) {
            state.summaryPrefs.scenario = 'initial';
        }
        state.summaryPrefs.pinTotal = state.summaryPrefs.pinTotal !== false;

        // Если сводка этому пользователю недоступна, не сбрасываем его
        // сохранённые настройки — они пригодятся, когда доступ появится.
        if (!state.summaryObjects.length) return;

        const ids = state.summaryObjects.map(function (object) { return String(object.id); });
        if (state.summaryPrefs.mainId && ids.indexOf(String(state.summaryPrefs.mainId)) === -1) {
            state.summaryPrefs.mainId = '';
        }
        if (!state.summaryPrefs.mainId) state.summaryPrefs.pinMain = false;
    }

    function ensureSelectionState() {
        const tabs = availableTabs();
        if (!state.tab || !tabs[state.tab]) {
            state.tab = chooseInitialTab();
        }

        if (state.planningObjects.length > 0) {
            const exists = state.planningObjects.some(function (object) {
                return String(object.id) === String(state.objectId);
            });
            if (!exists) state.objectId = String(state.planningObjects[0].id);
        } else {
            state.objectId = '';
        }

        if (state.stage !== 1 && state.stage !== 2) state.stage = 1;
        if (state.stage === 2) {
            const plan = state.plans[String(state.objectId)] || null;
            if (!plan || plan.stage1Status !== 'done') state.stage = 1;
        }

        ensureSummaryPrefs();
    }

    function applyAppData(data, options) {
        const source = data && typeof data === 'object' ? data : {};
        const keepTab = !!(options && options.keepTab);

        state.month = source.month || state.month;
        state.me = source.me || state.me;
        state.adminIds = Array.isArray(source.adminIds) ? source.adminIds : [];
        state.users = Array.isArray(source.users) ? source.users : [];
        state.usersById = new Map();
        state.users.forEach(function (user) {
            state.usersById.set(Number(user.id), user);
        });
        state.planningObjects = Array.isArray(source.planningObjects) ? source.planningObjects : [];
        state.summaryObjects = Array.isArray(source.summaryObjects) ? source.summaryObjects : [];
        state.allObjects = Array.isArray(source.allObjects) ? source.allObjects : [];
        state.articleTree = Array.isArray(source.articleTree) ? source.articleTree : [];
        state.plans = source.plans && typeof source.plans === 'object' ? source.plans : {};
        state.settings = source.settings && typeof source.settings === 'object' ? source.settings : null;
        state.availableLists = Array.isArray(source.availableLists) ? source.availableLists : [];
        state.defaultStep2Users = Array.isArray(source.defaultStep2Users) ? source.defaultStep2Users : [];
        state.flags = source.flags && typeof source.flags === 'object' ? source.flags : {};
        state.storage = source.storage && typeof source.storage === 'object' ? source.storage : {};
        state.warnings = Array.isArray(source.warnings) ? source.warnings : [];
        if (source.pageToken) state.pageToken = source.pageToken;

        state.saving = false;
        state.settingsDirty = false;
        state.pickerValues = {};
        state.dirty = false;
        state.dirtyChanges = emptyChanges();
        state.search = '';
        state.collapsed = new Set();
        state.peopleListBuilt = false;
        state.modal = null;
        if (dom.peopleModal) dom.peopleModal.hidden = true;
        if (dom.searchInput) dom.searchInput.value = '';

        if (!keepTab) state.tab = '';

        indexTree();
        ensureSelectionState();
        renderApp();
    }

    function renderApp() {
        if (dom.monthInput) dom.monthInput.value = state.month;
        renderTabs();
        renderWarnings();
        renderCurrentTab();
        renderFooter();
    }

    function renderTabs() {
        const tabs = availableTabs();
        dom.tabs.forEach(function (button) {
            const name = button.getAttribute('data-tab');
            const visible = !!tabs[name];
            button.hidden = !visible;
            button.classList.toggle('is-active', state.tab === name);
            button.setAttribute('aria-selected', state.tab === name ? 'true' : 'false');
        });
        Object.keys(dom.panels).forEach(function (name) {
            dom.panels[name].classList.toggle('is-active', state.tab === name);
        });
    }

    function renderWarnings() {
        if (!dom.warnings) return;
        if (!state.warnings.length) {
            dom.warnings.hidden = true;
            dom.warnings.innerHTML = '';
            return;
        }
        dom.warnings.hidden = false;
        dom.warnings.innerHTML = state.warnings.map(function (text) {
            return '<div class="warning-item">' + esc(text) + '</div>';
        }).join('');
    }

    function renderFooter() {
        if (!dom.footerNote) return;
        const storage = state.storage && state.storage.configured
            ? 'список хранения #' + (state.storage.iblockId || '?')
            : 'список хранения не настроен';
        dom.footerNote.textContent = 'Вы ID ' + (state.me.id || '?') + ' · ' + storage;
    }

    function renderCurrentTab() {
        if (state.tab === 'planning') renderPlanning();
        else if (state.tab === 'summary') renderSummary();
        else if (state.tab === 'settings') renderSettings();
    }

    /* ==================================================================
     * Планирование
     * ================================================================== */

    function renderPlanning() {
        const hasObjects = state.planningObjects.length > 0;
        dom.planningEmpty.hidden = hasObjects;
        dom.planningWorkspace.hidden = !hasObjects;

        if (!hasObjects) {
            dom.planningEmpty.innerHTML = '<strong>Нет доступных объектов</strong>' +
                '<p>Для вашего профиля пока не назначены объекты и шаги. Обратитесь к администратору приложения.</p>';
            return;
        }

        const object = currentObject();
        if (!object) {
            dom.planningEmpty.hidden = false;
            dom.planningWorkspace.hidden = true;
            dom.planningEmpty.innerHTML = '<strong>Объект не найден</strong><p>Обновите данные приложения.</p>';
            return;
        }

        const plan = getPlanFor(object.id, true);
        if (state.stage === 2 && plan.stage1Status !== 'done') {
            state.stage = 1;
        }

        renderObjectSelect();
        dom.searchInput.value = state.search;
        dom.searchClear.hidden = !state.search;

        renderObjectMeta(object, plan);
        renderStageSwitch(object, plan);
        renderStageHeader(object, plan);
        renderTable();
        renderTotals();
        renderPlanActions();
        updateSaveState();
        dom.planCard.classList.toggle('is-saving', state.saving);
    }

    function renderObjectSelect() {
        function group(label, objects) {
            if (!objects.length) return '';
            return '<optgroup label="' + esc(label) + '">' + objects.map(function (object) {
                return '<option value="' + esc(object.id) + '">' + esc(object.name) + '</option>';
            }).join('') + '</optgroup>';
        }

        const admin = state.planningObjects.filter(function (object) { return object.kind === 'admin'; });
        const ops = state.planningObjects.filter(function (object) { return object.kind === 'ops'; });
        dom.objectSelect.innerHTML = group('Административные объекты', admin) + group('Операционные объекты', ops);
        dom.objectSelect.value = state.objectId;
    }

    function renderObjectMeta(object, plan) {
        const step1 = (object.step1Users || []).map(Number);
        let step2 = stage2EligibleIds(object);
        const step1Full = namesFull(step1);
        const step2Full = namesFull(step2);
        const status = getStatusInfo(plan);

        const step1Html = step1Full
            ? '<span class="meta-responsible" title="' + esc(step1Full) + '. Заполнять может любой из указанных сотрудников."><strong>Шаг 1:</strong> ' + esc(namesShort(step1)) + '</span>'
            : '<span class="meta-responsible"><strong>Шаг 1:</strong> не назначен</span>';
        const step2Html = step2Full
            ? '<span class="meta-responsible" title="' + esc(step2Full) + '. Заполнять может любой из указанных сотрудников."><strong>Шаг 2:</strong> ' + esc(namesShort(step2)) + '</span>'
            : '<span class="meta-responsible"><strong>Шаг 2:</strong> не назначен</span>';

        dom.objectMeta.innerHTML =
            '<span class="badge ' + (object.kind === 'admin' ? 'badge--admin' : 'badge--ops') + '">' + esc(object.kindLabel) + '</span>' +
            step1Html +
            '<span class="meta-sep">·</span>' +
            step2Html +
            '<span class="status-chip ' + status.cls + '">' + esc(status.label) + '</span>';
    }

    function renderStageSwitch(object, plan) {
        const stage1Done = plan.stage1Status === 'done';
        const stage2Done = plan.stage2Status === 'done';
        const stage1Has = hasAnyValue(plan.planInitial);
        const stage1Mark = stage1Done ? 'завершён' : (stage1Has ? 'черновик' : 'не начат');
        let stage2Mark = 'недоступен';
        if (stage1Done) {
            if (stage2Done) stage2Mark = 'завершён';
            else if (plan.stage2Status === 'draft') stage2Mark = 'заполняется';
            else stage2Mark = 'ожидает';
        }

        const active1 = state.stage === 1;
        const active2 = state.stage === 2;

        dom.stageSwitch.innerHTML =
            '<button type="button" class="stage-btn' + (active1 ? ' is-active' : '') + '" data-stage="1" aria-pressed="' + active1 + '">' +
                '<span class="stage-num">1</span><span class="stage-label">План_Исход</span><span class="stage-mark">' + stage1Mark + '</span>' +
            '</button>' +
            '<button type="button" class="stage-btn' + (active2 ? ' is-active' : '') + '" data-stage="2" aria-pressed="' + active2 + '"' +
                (stage1Done ? '' : ' disabled title="Сначала завершите этап 1"') + '>' +
                '<span class="stage-num">2</span><span class="stage-label">Факт и План_Конец</span><span class="stage-mark">' + stage2Mark + '</span>' +
            '</button>';
    }

    function renderStageHeader(object, plan) {
        if (state.stage === 1) {
            dom.stageTitle.textContent = 'Этап 1 · План_Исход';
            dom.stageHint.textContent = plan.stage1Status === 'done'
                ? 'План_Исход зафиксирован. Для второго этапа заполните Факт и План_Конец.'
                : 'Заполните плановые суммы по статьям. После завершения этапа значения План_Исход будут зафиксированы.';
            return;
        }

        dom.stageTitle.textContent = 'Этап 2 · Факт и План_Конец';
        dom.stageHint.textContent = plan.stage2Status === 'done'
            ? 'Этап завершён. План_Исход, План_Конец и Факт показаны для сравнения; при необходимости этап можно открыть заново.'
            : 'Заполните Факт и План_Конец. План_Исход показан для сравнения и не изменяется.';
    }

    function buildPlanTableHtml(stage, plan, object, rawQuery) {
        const stageTwo = stage === 2;
        const query = String(rawQuery || '').trim().toLowerCase();
        const fields = stageTwo ? ['initial', 'final', 'fact'] : ['initial'];
        const labels = { initial: 'План_Исход', final: 'План_Конец', fact: 'Факт' };
        const buckets = {
            initial: plan.planInitial || {},
            final: plan.planFinal || {},
            fact: plan.fact || {}
        };
        const editable1 = canEditStage1(object, plan);
        const editable2 = canEditStage2(object, plan);

        function fieldEditable(field) {
            if (!stageTwo) return field === 'initial' && editable1;
            if (field === 'initial') return false;
            return editable2;
        }

        function nodeMatches(node) {
            if (node.name.toLowerCase().indexOf(query) !== -1) return true;
            if ((node.articles || []).some(function (article) {
                return article.name.toLowerCase().indexOf(query) !== -1;
            })) return true;
            return (node.children || []).some(nodeMatches);
        }

        const headCells = ['<th scope="col">Статья</th>'].concat(fields.map(function (field) {
            return '<th scope="col" class="th-num">' + labels[field] + '</th>';
        }));
        if (stageTwo) {
            headCells.push('<th scope="col" class="th-num">Отклонение<span class="th-sub">Факт − План_Конец</span></th>');
        }

        const widths = stageTwo ? ['38%', '15.5%', '15.5%', '15.5%', '15.5%'] : ['74%', '26%'];
        const colgroup = '<colgroup>' + widths.map(function (width) {
            return '<col style="width:' + width + '">';
        }).join('') + '</colgroup>';

        let rows = '';
        let rowCount = 0;

        function appendRow(html) {
            rows += html;
            rowCount += 1;
        }

        function sectionRow(node, depth, collapsed) {
            const indent = 12 + depth * 20;
            let numericCells = '';

            fields.forEach(function (field) {
                const totals = collectBucketTotals(node._articles, buckets[field]);
                numericCells += '<td class="num-cell"><span class="section-amount" data-section-total="' + esc(node.id) +
                    '" data-section-field="' + field + '">' + (totals.has ? fmtAmount(totals.sum) : '—') + '</span></td>';
            });

            if (stageTwo) {
                const finalTotals = collectBucketTotals(node._articles, buckets.final);
                const factTotals = collectBucketTotals(node._articles, buckets.fact);
                const hasDeviation = finalTotals.has && factTotals.has;
                numericCells += '<td class="dev-cell"><span class="section-amount" data-section-dev="' + esc(node.id) + '">' +
                    (hasDeviation ? fmtSigned(factTotals.sum - finalTotals.sum) : '—') + '</span></td>';
            }

            let caret;
            if (query) {
                caret = '<span class="section-caret-spacer"></span>';
            } else {
                caret = '<button type="button" class="section-toggle" data-section-toggle="' + esc(node.id) +
                    '" aria-expanded="' + (!collapsed) + '" title="' + (collapsed ? 'Развернуть' : 'Свернуть') + '">' +
                    (collapsed ? '▸' : '▾') + '</button>';
            }

            return '<tr class="section-row' + (depth === 0 ? ' section-row--root' : '') + '" data-section-row="' + esc(node.id) + '">' +
                '<td class="name-cell" style="padding-left:' + indent + 'px">' + caret +
                '<span class="section-name">' + esc(node.name) + '</span></td>' + numericCells + '</tr>';
        }

        function articleRow(article, sectionDepth) {
            const indent = 12 + (sectionDepth + 1) * 20;
            let numericCells = '';

            fields.forEach(function (field) {
                const value = getVal(buckets[field], article.id);
                if (fieldEditable(field)) {
                    numericCells += '<td class="num-cell"><input class="amount-input" type="text" inputmode="decimal" autocomplete="off"' +
                        ' data-article-id="' + esc(article.id) + '" data-field="' + field + '"' +
                        ' value="' + esc(formatInputValue(value)) + '" placeholder="0,00"' +
                        ' aria-label="' + esc(labels[field] + ': ' + article.name) + '"></td>';
                } else {
                    numericCells += '<td class="num-cell"><span class="readonly-amount' + (hasValue(value) ? '' : ' is-empty') + '">' +
                        (hasValue(value) ? fmtAmount(value) : '—') + '</span></td>';
                }
            });

            if (stageTwo) {
                const finalValue = getVal(buckets.final, article.id);
                const factValue = getVal(buckets.fact, article.id);
                const hasDeviation = finalValue !== null && factValue !== null;
                numericCells += '<td class="dev-cell"><span class="readonly-amount' + (hasDeviation ? '' : ' is-empty') +
                    '" data-article-dev="' + esc(article.id) + '">' +
                    (hasDeviation ? fmtSigned(factValue - finalValue) : '—') + '</span></td>';
            }

            return '<tr class="article-row" data-article-row="' + esc(article.id) + '">' +
                '<td class="name-cell" style="padding-left:' + indent + 'px">' +
                '<span class="article-bullet" aria-hidden="true"></span>' + esc(article.name) + '</td>' +
                numericCells + '</tr>';
        }

        function renderNode(node, depth, inheritedMatch) {
            const ownMatch = !!query && node.name.toLowerCase().indexOf(query) !== -1;
            const fullMatch = !query || inheritedMatch || ownMatch;

            if (query && !fullMatch && !nodeMatches(node)) return;

            const collapsed = !query && state.collapsed.has(String(node.id));
            appendRow(sectionRow(node, depth, collapsed));
            if (collapsed) return;

            if (query && !fullMatch) {
                (node.children || []).forEach(function (child) { renderNode(child, depth + 1, false); });
                (node.articles || []).forEach(function (article) {
                    if (article.name.toLowerCase().indexOf(query) !== -1) {
                        appendRow(articleRow(article, depth));
                    }
                });
            } else {
                (node.children || []).forEach(function (child) { renderNode(child, depth + 1, fullMatch); });
                (node.articles || []).forEach(function (article) { appendRow(articleRow(article, depth)); });
            }
        }

        state.articleTree.forEach(function (node) { renderNode(node, 0, false); });

        if (!rowCount) {
            rows = '<tr><td colspan="' + (stageTwo ? 5 : 2) + '" class="empty-cell">Ничего не найдено</td></tr>';
        }

        return '<table class="budget-table stage-' + (stageTwo ? '2' : '1') + '">' +
            colgroup +
            '<thead><tr>' + headCells.join('') + '</tr></thead>' +
            '<tbody>' + rows + '</tbody>' +
            '</table>';
    }

    function renderTable() {
        const object = currentObject();
        if (!object) return;
        const plan = getPlanFor(object.id, true);
        if (!plan) return;
        dom.tableContainer.innerHTML = buildPlanTableHtml(state.stage, plan, object, state.search);
    }

    function collectBucketTotals(articles, bucket) {
        let sum = 0;
        let has = false;
        (articles || []).forEach(function (article) {
            const value = getVal(bucket, article.id);
            if (value !== null) {
                sum += value;
                has = true;
            }
        });
        return { sum: sum, has: has };
    }

    function collectTypeTotals(bucket) {
        const result = {
            income: { sum: 0, has: false },
            expense: { sum: 0, has: false }
        };
        state.allArticles.forEach(function (article) {
            const value = getVal(bucket, article.id);
            if (value === null) return;
            const group = article.type === 'income' ? 'income' : 'expense';
            result[group].sum += value;
            result[group].has = true;
        });

        return {
            income: result.income,
            expense: result.expense,
            balance: {
                sum: result.income.sum - result.expense.sum,
                has: result.income.has || result.expense.has
            }
        };
    }

    function diffTypeTotals(fact, final) {
        return {
            income: { sum: fact.income.sum - final.income.sum, has: fact.income.has && final.income.has },
            expense: { sum: fact.expense.sum - final.expense.sum, has: fact.expense.has && final.expense.has },
            balance: { sum: fact.balance.sum - final.balance.sum, has: fact.balance.has && final.balance.has }
        };
    }

    function computeScenarioTotals(plan) {
        const initial = collectTypeTotals(plan && plan.planInitial);
        const final = collectTypeTotals(plan && plan.planFinal);
        const fact = collectTypeTotals(plan && plan.fact);
        return {
            initial: initial,
            final: final,
            fact: fact,
            deviation: diffTypeTotals(fact, final)
        };
    }

    function getPlanBucket(plan, field) {
        if (!plan) return {};
        if (field === 'initial') return plan.planInitial || {};
        if (field === 'final') return plan.planFinal || {};
        return plan.fact || {};
    }

    function totalCardHtml(title, scenario, data, subtitle) {
        const rows = [
            { key: 'income', label: 'Доходы' },
            { key: 'expense', label: 'Расходы' },
            { key: 'balance', label: 'Сальдо' }
        ].map(function (item) {
            const metric = data ? data[item.key] : null;
            const text = metric && metric.has
                ? (scenario === 'deviation' ? fmtSigned(metric.sum) : fmtAmount(metric.sum))
                : '—';
            return '<div class="total-row' + (item.key === 'balance' ? ' total-row--balance' : '') + '">' +
                '<span>' + item.label + '</span>' +
                '<strong data-total-scenario="' + scenario + '" data-total-kind="' + item.key + '">' + text + '</strong>' +
                '</div>';
        }).join('');

        return '<div class="total-card">' +
            '<div class="total-card__title">' + title + (subtitle ? '<span class="total-card__sub">' + subtitle + '</span>' : '') + '</div>' +
            rows + '</div>';
    }

    function renderTotals() {
        const object = currentObject();
        if (!object) return;
        const plan = getPlanFor(object.id, true);
        if (!plan) return;
        const totals = computeScenarioTotals(plan);
        const cards = [totalCardHtml('План_Исход', 'initial', totals.initial)];

        if (state.stage === 2) {
            cards.push(totalCardHtml('План_Конец', 'final', totals.final));
            cards.push(totalCardHtml('Факт', 'fact', totals.fact));
            cards.push(totalCardHtml('Отклонение', 'deviation', totals.deviation, 'Факт − План_Конец'));
        }

        dom.totalsContainer.innerHTML = '<div class="totals-grid' + (state.stage === 1 ? ' is-single' : '') + '">' +
            cards.join('') + '</div>';
    }

    function planActionsHtml(object, plan) {
        const stage = state.stage;
        const stage1Done = plan.stage1Status === 'done';
        const stage2Done = plan.stage2Status === 'done';
        const editable1 = canEditStage1(object, plan);
        const editable2 = canEditStage2(object, plan);
        const disabled = state.saving ? ' disabled' : '';
        let hint = '';
        let buttons = '';

        if (stage === 1) {
            if (editable1) {
                hint = 'Черновик можно заполнять в несколько заходов.';
                buttons = '<button type="button" class="btn btn-secondary" data-action="save-draft"' + disabled + '>Сохранить черновик</button>' +
                    '<button type="button" class="btn" data-action="complete-stage1"' + disabled + '>Завершить этап 1</button>';
            } else if (stage1Done) {
                hint = 'План_Исход зафиксирован. ' + completionInfo(plan.stage1By, plan.stage1At);
                buttons = '<button type="button" class="btn" data-action="go-stage2"' + disabled + '>Перейти к этапу 2</button>';
            } else {
                const names = namesFull(object.step1Users || []);
                hint = names
                    ? 'Шаг 1 заполняют: ' + names + '.'
                    : 'Пользователь шага 1 не назначен. Обратитесь к администратору.';
            }
        } else if (stage2Done) {
            hint = 'Этап 2 завершён. Объект закрыт. ' + completionInfo(plan.stage2By, plan.stage2At);
            if (object.canFillStage2) {
                buttons = '<button type="button" class="btn btn-secondary" data-action="reopen-stage2"' + disabled + '>Запросить заполнение заново</button>';
            }
        } else if (editable2) {
            hint = 'Заполните Факт и План_Конец. План_Исход показан для сравнения.';
            buttons = '<button type="button" class="btn btn-secondary" data-action="save-draft"' + disabled + '>Сохранить черновик</button>' +
                '<button type="button" class="btn" data-action="complete-stage2"' + disabled + '>Завершить этап 2</button>';
        } else {
            const names = namesFull(stage2EligibleIds(object));
            hint = names
                ? 'Шаг 2 заполняют: ' + names + '.'
                : 'Пользователь шага 2 не назначен. Обратитесь к администратору.';
        }

        return '<div class="plan-actions__hint">' + esc(hint) + '</div>' + buttons;
    }

    function renderPlanActions() {
        const object = currentObject();
        if (!object) return;
        const plan = getPlanFor(object.id, true);
        if (!plan) return;
        dom.planActions.innerHTML = planActionsHtml(object, plan);
    }

    function updateSaveState() {
        if (!dom.saveState) return;
        let text = '';
        let cls = '';
        if (state.saving) {
            text = 'Сохранение…';
            cls = 'is-saving';
        } else if (state.dirty) {
            text = 'Есть несохранённые изменения';
            cls = 'is-dirty';
        }
        dom.saveState.textContent = text;
        dom.saveState.className = 'save-state' + (cls ? ' ' + cls : '');
    }

    function refreshPlanningChrome() {
        const object = currentObject();
        if (!object) return;
        const plan = getPlanFor(object.id, false);
        if (!plan) return;
        renderObjectMeta(object, plan);
        renderStageSwitch(object, plan);
        renderStageHeader(object, plan);
        updateSaveState();
    }

    function updatePlanTotalsInPlace() {
        const object = currentObject();
        if (!object) return;
        const plan = getPlanFor(object.id, false);
        if (!plan) return;
        const totals = computeScenarioTotals(plan);

        document.querySelectorAll('[data-total-scenario]').forEach(function (element) {
            const scenario = element.getAttribute('data-total-scenario');
            const kind = element.getAttribute('data-total-kind');
            const metric = totals[scenario] ? totals[scenario][kind] : null;
            if (!metric || !metric.has) {
                element.textContent = '—';
            } else {
                element.textContent = scenario === 'deviation' ? fmtSigned(metric.sum) : fmtAmount(metric.sum);
            }
        });

        document.querySelectorAll('[data-section-total]').forEach(function (element) {
            const node = state.sectionMap.get(String(element.getAttribute('data-section-total')));
            const field = element.getAttribute('data-section-field');
            const metric = node
                ? collectBucketTotals(node._articles, getPlanBucket(plan, field))
                : { sum: 0, has: false };
            element.textContent = metric.has ? fmtAmount(metric.sum) : '—';
        });

        document.querySelectorAll('[data-section-dev]').forEach(function (element) {
            const node = state.sectionMap.get(String(element.getAttribute('data-section-dev')));
            if (!node) return;
            const finalMetric = collectBucketTotals(node._articles, plan.planFinal || {});
            const factMetric = collectBucketTotals(node._articles, plan.fact || {});
            element.textContent = finalMetric.has && factMetric.has
                ? fmtSigned(factMetric.sum - finalMetric.sum)
                : '—';
        });

        document.querySelectorAll('[data-article-dev]').forEach(function (element) {
            const articleId = element.getAttribute('data-article-dev');
            const finalValue = getVal(plan.planFinal, articleId);
            const factValue = getVal(plan.fact, articleId);
            element.textContent = finalValue !== null && factValue !== null
                ? fmtSigned(factValue - finalValue)
                : '—';
        });
    }

    function clearSearchState(silent) {
        state.search = '';
        if (dom.searchInput) dom.searchInput.value = '';
        if (dom.searchClear) dom.searchClear.hidden = true;
        if (!silent) renderTable();
    }

    /* ==================================================================
     * Сводка по организации
     * ================================================================== */

    function summaryValueForArticle(articleId, objectId, scenario) {
        const plan = state.plans[String(objectId)];
        if (!plan) return null;
        if (scenario === 'initial') return getVal(plan.planInitial, articleId);
        if (scenario === 'final') return getVal(plan.planFinal, articleId);
        if (scenario === 'fact') return getVal(plan.fact, articleId);
        if (scenario === 'deviation') {
            const finalValue = getVal(plan.planFinal, articleId);
            const factValue = getVal(plan.fact, articleId);
            return finalValue !== null && factValue !== null ? factValue - finalValue : null;
        }
        return null;
    }

    function summaryNodeObjectMetric(node, objectId, scenario) {
        const articles = node.kind === 'article' ? [node] : (node._articles || []);
        let sum = 0;
        let has = false;
        articles.forEach(function (article) {
            const value = summaryValueForArticle(article.id, objectId, scenario);
            if (value !== null) {
                sum += value;
                has = true;
            }
        });
        return { sum: sum, has: has };
    }

    function summaryNodeOrgMetric(node, scenario) {
        let sum = 0;
        let has = false;
        state.summaryObjects.forEach(function (object) {
            const metric = summaryNodeObjectMetric(node, object.id, scenario);
            if (metric.has) {
                sum += metric.sum;
                has = true;
            }
        });
        return { sum: sum, has: has };
    }

    function summaryTotalsForObjects(objectIds, scenario) {
        const result = {
            income: { sum: 0, has: false },
            expense: { sum: 0, has: false }
        };

        state.allArticles.forEach(function (article) {
            let has = false;
            let sum = 0;
            objectIds.forEach(function (objectId) {
                const value = summaryValueForArticle(article.id, objectId, scenario);
                if (value !== null) {
                    sum += value;
                    has = true;
                }
            });
            if (!has) return;
            const group = article.type === 'income' ? 'income' : 'expense';
            result[group].sum += sum;
            result[group].has = true;
        });

        return {
            income: result.income,
            expense: result.expense,
            balance: {
                sum: result.income.sum - result.expense.sum,
                has: result.income.has || result.expense.has
            }
        };
    }

    function summaryObjectOrder() {
        const mainId = String(state.summaryPrefs.mainId || '');
        const list = state.summaryObjects.slice();
        if (!mainId) return list;
        const index = list.findIndex(function (object) { return String(object.id) === mainId; });
        if (index <= 0) return list;
        const mainObject = list.splice(index, 1)[0];
        list.unshift(mainObject);
        return list;
    }

    function summaryMetricText(metric, scenario) {
        if (!metric || !metric.has) return '—';
        return scenario === 'deviation' ? fmtSigned(metric.sum) : fmtAmount(metric.sum);
    }

    function summaryKpiCardHtml(title, subtitle, totals, scenario) {
        const rows = [
            { key: 'income', label: 'Доходы' },
            { key: 'expense', label: 'Расходы' },
            { key: 'balance', label: 'Сальдо' }
        ].map(function (item) {
            const metric = totals ? totals[item.key] : null;
            return '<div class="kpi-row' + (item.key === 'balance' ? ' kpi-row--balance' : '') + '">' +
                '<span>' + item.label + '</span>' +
                '<strong>' + summaryMetricText(metric, scenario) + '</strong>' +
            '</div>';
        }).join('');

        return '<div class="kpi-card">' +
            '<div class="kpi-card__title">' + esc(title) + '</div>' +
            '<div class="kpi-card__sub">' + esc(subtitle) + '</div>' +
            rows +
        '</div>';
    }

    function summaryNodeClass(node, indent) {
        return ' style="padding-left:' + indent + 'px"';
    }

    function summaryMatrixRows(nodes, depth, mainId, scenario, counts, objects) {
        let html = '';
        nodes.forEach(function (node) {
            const isSection = node.kind === 'section';
            const indent = 12 + depth * 20;
            const orgMetric = summaryNodeOrgMetric(node, scenario);
            html += '<tr class="' + (isSection ? 'matrix-section' : 'matrix-row') + '">';
            html += '<th scope="row" class="m-name m-label' + (isSection ? ' m-label--section' : '') + '"' + summaryNodeClass(node, indent) + '>' +
                (isSection ? '' : '<span class="article-bullet" aria-hidden="true"></span>') +
                esc(node.name) + '</th>';

            counts.total += 1;
            html += '<td class="m-total m-number' + (orgMetric.has ? '' : ' m-empty') + '">' +
                esc(summaryMetricText(orgMetric, scenario)) + '</td>';

            objects.forEach(function (object) {
                const metric = summaryNodeObjectMetric(node, object.id, scenario);
                const isMain = String(object.id) === mainId;
                html += '<td class="m-object m-number' + (isMain ? ' m-main' : '') + (metric.has ? '' : ' m-empty') + '">' +
                    esc(summaryMetricText(metric, scenario)) + '</td>';
            });

            html += '</tr>';

            if (isSection) {
                html += summaryMatrixRows(node.children || [], depth + 1, mainId, scenario, counts, objects);
                (node.articles || []).forEach(function (article) {
                    html += summaryMatrixRows([article], depth + 1, mainId, scenario, counts, objects);
                });
            }
        });
        return html;
    }

    function renderSummary() {
        if (!state.flags.canViewSummary || !state.summaryObjects.length) {
            dom.summaryWorkspace.hidden = true;
            dom.summaryEmpty.hidden = false;
            dom.summaryEmpty.innerHTML = '<strong>Сводка по организации недоступна</strong>' +
                '<p>Для вашей роли не настроен просмотр сводки по всем объектам.</p>';
            return;
        }

        if (!state.articleTree.length) {
            dom.summaryWorkspace.hidden = true;
            dom.summaryEmpty.hidden = false;
            dom.summaryEmpty.innerHTML = '<strong>Нет статей для сводки</strong>' +
                '<p>Администратор ещё не выбрал список статей бюджета.</p>';
            return;
        }

        dom.summaryEmpty.hidden = true;
        dom.summaryWorkspace.hidden = false;

        ensureSummaryPrefs();
        state.summaryPrefs.pinTotal = state.summaryPrefs.pinTotal !== false;
        if (!state.summaryPrefs.mainId) state.summaryPrefs.pinMain = false;

        dom.scenarioSelect.value = state.summaryPrefs.scenario;

        let options = '<option value="">— не выбран —</option>';
        state.summaryObjects.forEach(function (object) {
            options += '<option value="' + esc(object.id) + '">' +
                esc(object.name) + ' (' + esc(object.kindLabel) + ')' +
                '</option>';
        });
        dom.mainObjectSelect.innerHTML = options;
        dom.mainObjectSelect.value = state.summaryPrefs.mainId || '';

        dom.pinTotalCheckbox.checked = !!state.summaryPrefs.pinTotal;
        dom.pinMainCheckbox.checked = !!state.summaryPrefs.pinMain;
        dom.pinMainCheckbox.disabled = !state.summaryPrefs.mainId;

        const scenario = state.summaryPrefs.scenario;
        const mainId = String(state.summaryPrefs.mainId || '');
        const allIds = state.summaryObjects.map(function (object) { return String(object.id); });

        const kpiCards = [summaryKpiCardHtml(
            'Итого по организации',
            scenarioLabel(scenario) + ' · все объекты',
            summaryTotalsForObjects(allIds, scenario),
            scenario
        )];
        if (mainId) {
            const mainObject = state.summaryObjects.find(function (object) { return String(object.id) === mainId; });
            if (mainObject) {
                kpiCards.push(summaryKpiCardHtml(
                    'Главный объект',
                    mainObject.name + ' · ' + scenarioLabel(scenario),
                    summaryTotalsForObjects([mainId], scenario),
                    scenario
                ));
            }
        }
        dom.summaryKpi.innerHTML = kpiCards.join('');

        const objects = summaryObjectOrder();
        const totalColumns = 2 + objects.length;
        let colgroup = '<colgroup><col style="width:300px"><col style="width:170px">';
        objects.forEach(function () { colgroup += '<col style="width:190px">'; });
        colgroup += '</colgroup>';

        let head = '<thead><tr><th class="m-name">Статья</th><th class="m-total">Итого по организации</th>';
        objects.forEach(function (object) {
            const isMain = String(object.id) === mainId;
            head += '<th class="m-object' + (isMain ? ' m-main' : '') + '">' +
                '<span class="m-head-name">' + esc(object.name) + '</span>' +
                (isMain ? '<span class="m-head-note">главный объект</span>' : '') +
                '<span class="badge ' + (object.kind === 'admin' ? 'badge--admin' : 'badge--ops') + ' m-badge">' +
                esc(object.kindLabel) + '</span>' +
            '</th>';
        });
        head += '</tr></thead>';

        const counts = { total: 0 };
        const rows = summaryMatrixRows(state.articleTree, 0, mainId, scenario, counts, objects);

        const pinnedTotal = !!state.summaryPrefs.pinTotal;
        const pinnedMain = !!(state.summaryPrefs.pinMain && mainId);
        dom.summaryMatrix.className = 'matrix-wrap' +
            (pinnedTotal ? ' is-pin-total' : ' is-total-off') +
            (pinnedMain ? ' is-pin-main' : '');

        dom.summaryMatrix.innerHTML =
            '<table class="matrix-table">' + colgroup + head + '<tbody>' + rows + '</tbody></table>';
    }

    /* ==================================================================
     * Настройки
     * ================================================================== */

    function listNameById(id) {
        const list = state.availableLists.find(function (item) { return String(item.id) === String(id); });
        return list ? list.name : 'Список #' + id;
    }

    function availableListsOptionsHtml(selectedIds, includeEmpty) {
        const selected = new Set((selectedIds || []).map(String));
        const found = new Set();
        let html = includeEmpty ? '<option value="">— не выбран —</option>' : '';

        state.availableLists.forEach(function (list) {
            const id = String(list.id);
            found.add(id);
            const label = list.name + (list.code ? ' (' + list.code + ')' : '');
            html += '<option value="' + esc(id) + '"' + (selected.has(id) ? ' selected' : '') + '>' +
                esc(label) + '</option>';
        });

        (selectedIds || []).forEach(function (id) {
            const key = String(id);
            if (found.has(key)) return;
            html += '<option value="' + esc(key) + '" selected>' + esc('Список #' + key + ' (нет в доступных)') + '</option>';
        });
        return html;
    }

    function settingsAssignmentsPayload() {
        const source = state.settings || {};
        return source.objectAssignments || {};
    }

    function settingsPickerValueHtml(key) {
        const ids = (state.pickerValues[key] || []).slice();
        let chips = '';
        ids.forEach(function (id) {
            const name = userName(id);
            chips += '<span class="chip" title="' + esc(name + (userPosition(id) ? ' — ' + userPosition(id) : '')) + '">' +
                '<span class="chip__name">' + esc(name) + '</span>' +
                '<button type="button" class="chip__remove" data-picker-remove="' + esc(id) +
                '" data-picker-key="' + esc(key) + '" title="Убрать" aria-label="Убрать">×</button>' +
            '</span>';
        });

        return '<span class="picker-field__chips">' +
            (chips || '<span class="picker-field__placeholder">Не выбрано</span>') +
            '</span>' +
            '<button type="button" class="picker-field__add" data-picker-open="' + esc(key) + '">' +
            (ids.length ? 'Изменить' : 'Выбрать') +
            '</button>';
    }

    function renderPickerField(key) {
        const fields = document.querySelectorAll('.picker-field[data-picker-key="' + key + '"]');
        fields.forEach(function (field) {
            field.innerHTML = settingsPickerValueHtml(key);
        });
    }

    function renderSettings() {
        if (!state.flags.isAdmin || !state.settings) {
            dom.settingsContent.innerHTML = '<div class="card empty-state"><strong>Настройки недоступны</strong>' +
                '<p>Раздел доступен только администраторам приложения.</p></div>';
            return;
        }

        const settings = state.settings;
        const adminIds = settings.adminObjectLists || [];
        const opsIds = settings.opsObjectLists || [];
        const articleId = Number(settings.articleListId || 0);
        const sourceOptionsAdmin = availableListsOptionsHtml(adminIds, false);
        const sourceOptionsOps = availableListsOptionsHtml(opsIds, false);
        const articleOptions = availableListsOptionsHtml(articleId ? [articleId] : [], true);

        state.pickerValues = {};
        state.pickerValues.default_step2 = (settings.defaultStep2Users || []).map(String);
        state.pickerValues.summary_viewers = (settings.summaryViewers || []).map(String);

        const assignments = settingsAssignmentsPayload();
        state.allObjects.forEach(function (object) {
            const row = assignments[String(object.id)] || {};
            state.pickerValues['step1_' + object.id] = (row.step1 || object.step1Users || []).map(String);
            state.pickerValues['step2_' + object.id] = (row.step2 || object.step2Users || []).map(String);
        });

        const adminList = state.availableLists.length
            ? ''
            : '<div class="warning-item" style="margin-bottom:14px">Списки портала не загружены. Проверьте права приложения ' +
              '(<code>lists</code>) и обновите данные кнопкой «↻» вверху.</div>';

        const usersNote = state.users.length
            ? 'Доступны активные сотрудники портала. По умолчанию пользователи шага 2 могут заполнять этап 2 у всех объектов.'
            : 'Сотрудники портала не загружены. Проверьте права приложения (<code>user</code>).';

        let assignmentHtml = '';
        if (!state.allObjects.length) {
            assignmentHtml = '<div class="assignment-empty">Сначала выберите списки административных и/или операционных объектов ' +
                'и сохраните настройки. После сохранения объекты появятся здесь для назначения шагов 1 и 2.</div>';
        } else {
            assignmentHtml = '<div class="assignment-list">';
            state.allObjects.forEach(function (object) {
                const row = assignments[String(object.id)] || {};
                const blockChecked = !!row.blockDefaultStep2;
                const keyStep1 = 'step1_' + object.id;
                const keyStep2 = 'step2_' + object.id;
                assignmentHtml += '<div class="assignment-row" data-assignment-object="' + esc(object.id) + '">' +
                    '<div class="assignment-head">' +
                        '<span class="badge ' + (object.kind === 'admin' ? 'badge--admin' : 'badge--ops') + '">' + esc(object.kindLabel) + '</span>' +
                        '<span class="assignment-name">' + esc(object.name) + '</span>' +
                    '</div>' +
                    '<div class="assignment-fields">' +
                        '<div class="assignment-field">' +
                            '<div class="assignment-label">Шаг 1 — ответственный</div>' +
                            '<div class="picker-field" data-picker-key="' + esc(keyStep1) + '" data-picker-label="Шаг 1 — ' + esc(object.name) + '">' +
                                settingsPickerValueHtml(keyStep1) +
                            '</div>' +
                        '</div>' +
                        '<div class="assignment-field">' +
                            '<div class="assignment-label">Шаг 2 — дополнительно</div>' +
                            '<div class="picker-field" data-picker-key="' + esc(keyStep2) + '" data-picker-label="Шаг 2 — ' + esc(object.name) + '">' +
                                settingsPickerValueHtml(keyStep2) +
                            '</div>' +
                        '</div>' +
                    '</div>' +
                    '<label class="checkbox assignment-block">' +
                        '<input type="checkbox" data-block-default="' + esc(object.id) + '"' + (blockChecked ? ' checked' : '') + '>' +
                        '<span>Запретить пользователям шага 2 по умолчанию заполнять объект</span>' +
                    '</label>' +
                '</div>';
            });
            assignmentHtml += '</div>';
        }

        const storageOk = !!state.storage.configured;
        const storageText = storageOk
            ? 'Список хранения: <strong>#' + esc(state.storage.iblockId) + '</strong> «' + esc(state.storage.listName || 'Планирование бюджета') + '»'
            : '<strong>Список хранения не создан</strong> — нажмите кнопку справа';
        const adminIdsText = state.adminIds.length
            ? 'Администраторы приложения: ID ' + esc(state.adminIds.join(', ')) + ' (задаются в config.php).'
            : 'Администраторы приложения задаются в config.php.';

        dom.settingsContent.innerHTML =
            '<div class="card settings-section">' +
                '<h2>Источники данных</h2>' +
                '<p class="settings-description">Объект — это сам список Битрикс24, выбранный по названию. ' +
                    'Административные и операционные объекты образуют единый справочник с признаком типа. ' +
                    'Список статей — отдельный общий список: его элементы являются статьями, разделы — группами статей.</p>' +
                adminList +
                '<div class="settings-grid">' +
                    '<div class="field-group">' +
                        '<label for="sourceAdminLists">Административные объекты</label>' +
                        '<select id="sourceAdminLists" class="source-select" multiple size="10">' + sourceOptionsAdmin + '</select>' +
                        '<div class="field-help">Можно выбрать несколько списков. Удерживайте Ctrl (или Cmd), чтобы отметить несколько.</div>' +
                    '</div>' +
                    '<div class="field-group">' +
                        '<label for="sourceOpsLists">Операционные объекты</label>' +
                        '<select id="sourceOpsLists" class="source-select" multiple size="10">' + sourceOptionsOps + '</select>' +
                        '<div class="field-help">Один и тот же список нельзя одновременно выбрать в обоих полях.</div>' +
                    '</div>' +
                    '<div class="field-group field-group--article">' +
                        '<label for="articleListSelect">Список статей бюджета</label>' +
                        '<select id="articleListSelect" class="article-select">' + articleOptions + '</select>' +
                        '<div class="field-help">Коды статей пока не используются. Тип статьи определяется по названию раздела: «Доход» или «Расход».</div>' +
                    '</div>' +
                '</div>' +
                '<p class="admin-note">' + adminIdsText + ' Сохранение источников обновляет списки, статьи и доступные объекты из Битрикс24.</p>' +
            '</div>' +

            '<div class="card settings-section">' +
                '<h2>Доступы к шагам и сводке</h2>' +
                '<p class="settings-description">' + usersNote + '</p>' +
                '<div class="access-grid">' +
                    '<div class="field-group">' +
                        '<label>Пользователи шага 2 по умолчанию</label>' +
                        '<div class="picker-field" data-picker-key="default_step2" data-picker-label="Пользователи шага 2 по умолчанию">' +
                            settingsPickerValueHtml('default_step2') +
                        '</div>' +
                        '<div class="field-help">Эти сотрудники могут заполнять шаг 2 у всех объектов, кроме объектов с включённым запретом ниже.</div>' +
                    '</div>' +
                    '<div class="field-group">' +
                        '<label>Дополнительный доступ к сводке (руководители)</label>' +
                        '<div class="picker-field" data-picker-key="summary_viewers" data-picker-label="Дополнительный доступ к сводке">' +
                            settingsPickerValueHtml('summary_viewers') +
                        '</div>' +
                        '<div class="field-help">Руководители видят сводку по организации, но не редактируют планы.</div>' +
                    '</div>' +
                '</div>' +
                '<div class="settings-subhead">' +
                    '<h3>Ответственные и шаги по объектам</h3>' +
                    '<span class="field-help">Дополнительный пользователь шага 2 выбирается из любых активных сотрудников портала.</span>' +
                '</div>' +
                assignmentHtml +
            '</div>' +

            '<div class="settings-savebar">' +
                '<div class="storage-note' + (storageOk ? '' : ' is-missing') + '">' + storageText + '</div>' +
                '<button type="button" class="btn btn-secondary" data-action="setup-storage">Создать / проверить список хранения</button>' +
                '<button type="button" class="btn" data-action="save-settings">Сохранить настройки</button>' +
            '</div>';

        state.settingsDirty = false;
    }

    /* ==================================================================
     * Выбор сотрудников (общее модальное окно)
     * ================================================================== */

    function buildPeopleList() {
        if (!dom.peopleModalList) return;
        if (!state.users.length) {
            dom.peopleModalList.innerHTML = '<div class="modal__empty">Активные сотрудники портала не загружены.</div>';
            state.peopleListBuilt = true;
            return;
        }
        dom.peopleModalList.innerHTML = state.users.map(function (user) {
            const search = (user.name + ' ' + (user.position || '')).toLowerCase();
            return '<label class="modal__item" data-people-search="' + esc(search) + '">' +
                '<input type="checkbox" data-user-id="' + esc(user.id) + '">' +
                '<span class="modal__name">' + esc(user.name) + '</span>' +
                '<span class="modal__pos">' + esc(user.position || '') + '</span>' +
            '</label>';
        }).join('');
        state.peopleListBuilt = true;
    }

    function updatePeopleModalCount() {
        if (!dom.peopleModalCount) return;
        const selected = state.modal ? state.modal.selected.size : 0;
        dom.peopleModalCount.textContent = 'Выбрано: ' + selected;
    }

    function filterPeopleModal() {
        if (!dom.peopleModalList || !dom.peopleModalSearch) return;
        const query = dom.peopleModalSearch.value.trim().toLowerCase();
        dom.peopleModalList.querySelectorAll('.modal__item').forEach(function (item) {
            const haystack = item.getAttribute('data-people-search') || '';
            item.style.display = (query === '' || haystack.indexOf(query) !== -1) ? '' : 'none';
        });
    }

    function syncPeopleModalChecks() {
        if (!dom.peopleModalList || !state.modal) return;
        const selected = state.modal.selected;
        dom.peopleModalList.querySelectorAll('input[data-user-id]').forEach(function (checkbox) {
            checkbox.checked = selected.has(String(checkbox.getAttribute('data-user-id')));
        });
        updatePeopleModalCount();
    }

    function openPeopleModal(key, label) {
        if (!key) return;
        state.modal = {
            key: key,
            label: label || 'Выбор сотрудников',
            selected: new Set((state.pickerValues[key] || []).map(String))
        };
        if (!state.peopleListBuilt) buildPeopleList();
        if (dom.peopleModalTitle) dom.peopleModalTitle.textContent = state.modal.label;
        if (dom.peopleModalSearch) dom.peopleModalSearch.value = '';
        syncPeopleModalChecks();
        filterPeopleModal();
        dom.peopleModal.hidden = false;
        if (document.body) document.body.classList.add('modal-open');
        if (dom.peopleModalSearch) {
            setTimeout(function () { dom.peopleModalSearch.focus(); }, 0);
        }
    }

    function closePeopleModal() {
        if (dom.peopleModal) dom.peopleModal.hidden = true;
        if (document.body) document.body.classList.remove('modal-open');
        state.modal = null;
    }

    function savePeopleModal() {
        if (!state.modal) return;
        const key = state.modal.key;
        const selected = state.modal.selected;
        state.pickerValues[key] = state.users
            .filter(function (user) { return selected.has(String(user.id)); })
            .map(function (user) { return String(user.id); });
        state.settingsDirty = true;
        renderPickerField(key);
        closePeopleModal();
    }

    /* ==================================================================
     * Действия с планом
     * ================================================================== */

    function isBusy() {
        return !!(state.saving || state.settingsSaving);
    }

    function setSaving(value) {
        state.saving = !!value;
        if (dom.planCard) dom.planCard.classList.toggle('is-saving', state.saving);
        if (dom.tableContainer) {
            dom.tableContainer.querySelectorAll('.amount-input').forEach(function (input) {
                input.readOnly = state.saving;
            });
        }
        if (dom.planActions) {
            dom.planActions.querySelectorAll('button').forEach(function (button) {
                button.disabled = state.saving;
            });
        }
        updateSaveState();
    }

    function setSettingsBusy(value) {
        state.settingsSaving = !!value;
        if (!dom.settingsContent) return;
        dom.settingsContent.classList.toggle('is-saving', state.settingsSaving);
        dom.settingsContent.querySelectorAll('[data-action="save-settings"], [data-action="setup-storage"]').forEach(function (button) {
            button.disabled = state.settingsSaving;
        });
    }

    function dirtyChangesPayload() {
        const payload = {};
        ['initial', 'final', 'fact'].forEach(function (field) {
            const changes = state.dirtyChanges[field];
            if (changes && Object.keys(changes).length) {
                payload[field] = changes;
            }
        });
        return payload;
    }

    async function withSaved(fn) {
        if (isBusy()) return false;
        if (state.dirty) {
            const saved = await saveDraft(true);
            if (!saved) return false;
        }
        try {
            await fn();
            return true;
        } catch (error) {
            showToast(error && error.message ? error.message : 'Ошибка действия.', true);
            return false;
        }
    }

    async function saveDraft(silent) {
        if (state.saving || state.settingsSaving) return false;
        if (!state.dirty) {
            if (!silent) showToast('Изменений для сохранения нет.');
            return true;
        }

        const object = currentObject();
        if (!object) return false;
        const changes = dirtyChangesPayload();
        if (!Object.keys(changes).length) {
            clearDirty();
            updateSaveState();
            return true;
        }

        setSaving(true);
        try {
            const data = await api('save_plan', {
                month: state.month,
                object_id: String(object.id),
                values: changes
            });
            state.plans[String(object.id)] = normalizePlan(data.plan, object);
            clearDirty();
            if (!silent) showToast('Черновик сохранён.');
            return true;
        } catch (error) {
            showToast(error && error.message ? error.message : 'Не удалось сохранить черновик.', true);
            return false;
        } finally {
            setSaving(false);
            if (state.tab === 'planning') renderPlanning();
        }
    }

    async function completeStage(stage) {
        if (isBusy()) return;
        const object = currentObject();
        if (!object) return;
        const plan = getPlanFor(object.id, true);
        if (!plan) return;

        if (stage === 1) {
            if (!canEditStage1(object, plan)) {
                showToast('Нет прав на завершение этапа 1.', true);
                return;
            }
            if (!hasAnyValue(plan.planInitial)) {
                showToast('Заполните хотя бы одну статью План_Исход перед завершением этапа.', true);
                return;
            }
            if (!window.confirm('Завершить этап 1? После этого План_Исход нельзя будет изменить.')) return;
        } else {
            if (!canEditStage2(object, plan)) {
                showToast('Нет прав на завершение этапа 2.', true);
                return;
            }
            if (!hasAnyValue(plan.planFinal)) {
                showToast('Заполните хотя бы одну статью План_Конец перед завершением этапа.', true);
                return;
            }
            if (!hasAnyValue(plan.fact)) {
                showToast('Заполните хотя бы одну статью Факт перед завершением этапа.', true);
                return;
            }
            if (!window.confirm('Завершить этап 2 и закрыть объект? Значения можно будет открыть заново.')) return;
        }

        const changes = dirtyChangesPayload();
        setSaving(true);
        try {
            const data = await api('complete_stage', {
                month: state.month,
                object_id: String(object.id),
                stage: String(stage),
                values: changes
            });
            state.plans[String(object.id)] = normalizePlan(data.plan, object);
            clearDirty();
            if (stage === 1) state.stage = 2;
            clearSearchState(true);
            showToast(stage === 1 ? 'Этап 1 завершён. План_Исход зафиксирован.' : 'Этап 2 завершён. Объект закрыт.');
        } catch (error) {
            showToast(error && error.message ? error.message : 'Не удалось завершить этап.', true);
        } finally {
            setSaving(false);
            if (state.tab === 'planning') renderPlanning();
        }
    }

    async function reopenStage2() {
        if (isBusy()) return;
        const object = currentObject();
        if (!object) return;
        const plan = getPlanFor(object.id, true);
        if (!plan || !object.canFillStage2 || plan.stage2Status !== 'done') {
            showToast('Повторное открытие этапа 2 недоступно.', true);
            return;
        }
        if (!window.confirm('Запросить заполнение этапа 2 заново? План_Исход не изменится.')) return;

        setSaving(true);
        try {
            const data = await api('reopen_stage2', {
                month: state.month,
                object_id: String(object.id)
            });
            state.plans[String(object.id)] = normalizePlan(data.plan, object);
            clearDirty();
            state.stage = 2;
            clearSearchState(true);
            showToast('Этап 2 открыт на повторное заполнение. План_Исход не изменился.');
        } catch (error) {
            showToast(error && error.message ? error.message : 'Не удалось открыть этап 2 заново.', true);
        } finally {
            setSaving(false);
            if (state.tab === 'planning') renderPlanning();
        }
    }

    async function switchStage(stage) {
        if (stage !== 1 && stage !== 2) return;
        if (state.saving || state.settingsSaving) return;
        const object = currentObject();
        if (!object) return;
        const plan = getPlanFor(object.id, true);
        if (stage === 2 && (!plan || plan.stage1Status !== 'done')) {
            showToast('Сначала завершите этап 1.', true);
            return;
        }
        if (state.stage === stage) return;

        await withSaved(function () {
            state.stage = stage;
            clearSearchState(true);
            if (state.tab === 'planning') renderPlanning();
        });
    }

    /* ==================================================================
     * Обновление данных, вкладки, месяц
     * ================================================================== */

    async function refreshSummaryData(silent) {
        if (isBusy()) return false;
        if (!state.flags.canViewSummary) return false;
        try {
            const data = await api('app_data', { month: state.month, force: '0' });
            applyAppData(data.app, { keepTab: true });
            if (!silent) showToast('Сводка обновлена.');
            return true;
        } catch (error) {
            showToast(error && error.message ? error.message : 'Не удалось обновить сводку.', true);
            return false;
        }
    }

    async function switchTab(tab) {
        if (!tab || state.tab === tab || isBusy()) return;
        const tabs = availableTabs();
        if (!tabs[tab]) return;

        if (state.tab === 'settings' && state.settingsDirty) {
            if (!window.confirm('В настройках есть несохранённые изменения. Перейти на другую вкладку без сохранения?')) {
                return;
            }
        }

        await withSaved(async function () {
            if (state.tab === 'settings') state.settingsDirty = false;
            state.tab = tab;
            renderApp();
            if (tab === 'summary') {
                await refreshSummaryData(true);
            }
        });
    }

    async function handleMonthChange() {
        const value = dom.monthInput.value;
        if (!/^\d{4}-\d{2}$/.test(value)) {
            dom.monthInput.value = state.month;
            return;
        }
        if (value === state.month) return;
        if (isBusy()) {
            dom.monthInput.value = state.month;
            return;
        }

        if (state.tab === 'settings' && state.settingsDirty) {
            if (!window.confirm('В настройках есть несохранённые изменения. Сменить период без сохранения?')) {
                dom.monthInput.value = state.month;
                return;
            }
        }

        dom.monthInput.disabled = true;
        try {
            if (state.dirty) {
                const saved = await saveDraft(true);
                if (!saved) {
                    dom.monthInput.value = state.month;
                    return;
                }
            }
            const data = await api('app_data', { month: value, force: '0' });
            applyAppData(data.app, { keepTab: true });
            showToast('Данные за период загружены.');
        } catch (error) {
            dom.monthInput.value = state.month;
            showToast(error && error.message ? error.message : 'Не удалось загрузить период.', true);
        } finally {
            dom.monthInput.disabled = false;
        }
    }

    async function handleGlobalRefresh() {
        if (isBusy()) return;
        if (state.tab === 'settings' && state.settingsDirty) {
            if (!window.confirm('В настройках есть несохранённые изменения. Обновить данные без сохранения?')) return;
        }

        dom.refreshBtn.disabled = true;
        try {
            const ok = await withSaved(async function () {
                const data = await api('app_data', { month: state.month, force: '1' });
                applyAppData(data.app, { keepTab: true });
                showToast('Данные обновлены.');
            });
            if (!ok) {
                /* withSaved уже показал ошибку */
            }
        } finally {
            dom.refreshBtn.disabled = false;
        }
    }

    async function handleSummaryRefresh() {
        if (isBusy()) return;
        if (!state.flags.canViewSummary) return;
        dom.summaryRefreshBtn.disabled = true;
        try {
            await refreshSummaryData(false);
        } finally {
            dom.summaryRefreshBtn.disabled = false;
        }
    }

    /* ==================================================================
     * Настройки: сохранение
     * ================================================================== */

    function selectedValues(select) {
        if (!select) return [];
        return Array.prototype.slice.call(select.selectedOptions || []).map(function (option) {
            return String(option.value);
        });
    }

    function collectSettingsPayload() {
        const adminSelect = document.getElementById('sourceAdminLists');
        const opsSelect = document.getElementById('sourceOpsLists');
        const articleSelect = document.getElementById('articleListSelect');
        const adminIds = selectedValues(adminSelect).map(Number).filter(function (id) { return id > 0; });
        const opsIds = selectedValues(opsSelect).map(Number).filter(function (id) { return id > 0; });
        const assignments = {};

        state.allObjects.forEach(function (object) {
            const key = String(object.id);
            const row = dom.settingsContent.querySelector('[data-assignment-object="' + key + '"]');
            const block = row ? row.querySelector('[data-block-default]') : null;
            assignments[key] = {
                step1: (state.pickerValues['step1_' + key] || []).map(Number).filter(Boolean),
                step2: (state.pickerValues['step2_' + key] || []).map(Number).filter(Boolean),
                blockDefaultStep2: !!(block && block.checked)
            };
        });

        return {
            admin_object_lists: adminIds,
            ops_object_lists: opsIds,
            article_list_id: articleSelect ? (articleSelect.value || '') : '',
            default_step2_users: (state.pickerValues.default_step2 || []).map(Number).filter(Boolean),
            summary_viewers: (state.pickerValues.summary_viewers || []).map(Number).filter(Boolean),
            assignments: assignments,
            month: state.month
        };
    }

    async function saveSettings() {
        if (isBusy()) return;
        if (!state.flags.isAdmin) return;
        const payload = collectSettingsPayload();
        const overlap = payload.admin_object_lists.filter(function (id) {
            return payload.ops_object_lists.indexOf(id) !== -1;
        });
        if (overlap.length) {
            showToast('Один и тот же список нельзя одновременно выбрать административным и операционным объектом.', true);
            return;
        }

        setSettingsBusy(true);
        try {
            const beforeIds = new Set(state.allObjects.map(function (object) { return String(object.id); }));
            const data = await api('save_settings', payload);
            const newIds = ((data.app && data.app.allObjects) || []).filter(function (object) {
                return !beforeIds.has(String(object.id));
            });
            applyAppData(data.app, { keepTab: true });
            showToast(newIds.length
                ? 'Настройки сохранены. Для новых объектов назначьте ответственных и шаг 2.'
                : 'Настройки сохранены.');
        } catch (error) {
            showToast(error && error.message ? error.message : 'Не удалось сохранить настройки.', true);
        } finally {
            setSettingsBusy(false);
        }
    }

    async function setupStorage() {
        if (isBusy()) return;
        if (state.tab === 'settings' && state.settingsDirty) {
            if (!window.confirm('В настройках есть несохранённые изменения. Продолжить создание списка хранения без их сохранения?')) {
                return;
            }
        }

        setSettingsBusy(true);
        try {
            const result = await api('setup_storage', { month: state.month });
            try {
                const data = await api('app_data', { month: state.month, force: '1' });
                applyAppData(data.app, { keepTab: true });
                showToast('Список хранения готов. Данные обновлены.');
            } catch (refreshError) {
                showToast('Список хранения создан, но данные не обновились: ' +
                    (refreshError && refreshError.message ? refreshError.message : 'ошибка обновления'), true);
            }
        } catch (error) {
            showToast(error && error.message ? error.message : 'Не удалось создать список хранения.', true);
        } finally {
            setSettingsBusy(false);
        }
    }

    /* ==================================================================
     * События таблицы и планирования
     * ================================================================== */

    function onTableInput(event) {
        if (state.saving || state.settingsSaving) return;
        const input = event.target.closest ? event.target.closest('.amount-input') : null;
        if (!input) return;

        const object = currentObject();
        if (!object) return;
        const plan = getPlanFor(object.id, true);
        if (!plan) return;

        const field = input.getAttribute('data-field');
        const articleId = input.getAttribute('data-article-id');
        if (!articleId) return;

        if (state.stage === 1) {
            if (field !== 'initial' || !canEditStage1(object, plan)) return;
        } else {
            if ((field !== 'final' && field !== 'fact') || !canEditStage2(object, plan)) return;
        }

        const parsed = parseAmount(input.value);
        if (!parsed.ok) {
            input.classList.add('is-invalid');
            input.setAttribute('aria-invalid', 'true');
            return;
        }
        input.classList.remove('is-invalid');
        input.removeAttribute('aria-invalid');

        const value = parsed.value;
        setPlanBucketValue(plan, field, articleId, value);
        state.dirtyChanges[field][articleId] = value;
        state.dirty = hasDirtyChanges();
        if (field !== 'initial' && plan.stage2Status === 'not_started') {
            plan.stage2Status = 'draft';
        }

        updatePlanTotalsInPlace();
        refreshPlanningChrome();
    }

    function onTableFocusIn(event) {
        const input = event.target.closest ? event.target.closest('.amount-input') : null;
        if (input && !input.readOnly) input.select();
    }

    function onTableFocusOut(event) {
        const input = event.target.closest ? event.target.closest('.amount-input') : null;
        if (!input) return;

        const object = currentObject();
        const plan = object ? getPlanFor(object.id, false) : null;

        if (input.classList.contains('is-invalid')) {
            const field = input.getAttribute('data-field');
            const articleId = input.getAttribute('data-article-id');
            const value = plan ? getVal(planBucket(plan, field), articleId) : null;
            input.value = formatInputValue(value);
            input.classList.remove('is-invalid');
            input.removeAttribute('aria-invalid');
            showToast('Введите неотрицательное число, например 1 250,50.', true);
            return;
        }

        const parsed = parseAmount(input.value);
        if (parsed.ok) input.value = formatInputValue(parsed.value);
    }

    function onTableClick(event) {
        const button = event.target.closest ? event.target.closest('[data-section-toggle]') : null;
        if (!button || state.saving) return;
        const sectionId = button.getAttribute('data-section-toggle');
        if (state.collapsed.has(sectionId)) state.collapsed.delete(sectionId);
        else state.collapsed.add(sectionId);
        renderTable();

        const nextButton = dom.tableContainer.querySelector('[data-section-toggle="' + sectionId + '"]');
        if (nextButton) nextButton.focus();
    }

    function onSearchInput() {
        state.search = dom.searchInput.value;
        dom.searchClear.hidden = !state.search;
        renderTable();
    }

    function onSearchClear() {
        clearSearchState(true);
        renderTable();
        dom.searchInput.focus();
    }

    function handlePlanAction(action) {
        if (!action || isBusy()) return;
        if (action === 'save-draft') saveDraft(false);
        else if (action === 'complete-stage1') completeStage(1);
        else if (action === 'complete-stage2') completeStage(2);
        else if (action === 'go-stage2') switchStage(2);
        else if (action === 'reopen-stage2') reopenStage2();
    }

    async function handleObjectChange() {
        if (isBusy()) {
            dom.objectSelect.value = state.objectId;
            return;
        }
        const target = dom.objectSelect.value;
        if (!target || target === state.objectId) return;

        const ok = await withSaved(function () {
            state.objectId = target;
            const plan = getPlanFor(target, true);
            if (state.stage === 2 && (!plan || plan.stage1Status !== 'done')) {
                state.stage = 1;
            }
            clearSearchState(true);
            state.collapsed.clear();
            renderApp();
        });
        if (!ok) {
            dom.objectSelect.value = state.objectId;
            if (state.tab === 'planning') renderPlanning();
        }
    }

    function handleStageClick(event) {
        const button = event.target.closest ? event.target.closest('[data-stage]') : null;
        if (!button || button.disabled || isBusy()) return;
        const stage = Number(button.getAttribute('data-stage'));
        if (stage === state.stage) return;
        switchStage(stage);
    }

    /* ==================================================================
     * Сводка: элементы управления
     * ================================================================== */

    function onScenarioChange() {
        state.summaryPrefs.scenario = dom.scenarioSelect.value;
        saveSummaryPrefs();
        renderSummary();
    }

    function onMainObjectChange() {
        state.summaryPrefs.mainId = dom.mainObjectSelect.value || '';
        if (!state.summaryPrefs.mainId) state.summaryPrefs.pinMain = false;
        saveSummaryPrefs();
        renderSummary();
    }

    function onPinTotalChange() {
        state.summaryPrefs.pinTotal = !!dom.pinTotalCheckbox.checked;
        saveSummaryPrefs();
        renderSummary();
    }

    function onPinMainChange() {
        if (!state.summaryPrefs.mainId) {
            dom.pinMainCheckbox.checked = false;
            state.summaryPrefs.pinMain = false;
        } else {
            state.summaryPrefs.pinMain = !!dom.pinMainCheckbox.checked;
        }
        saveSummaryPrefs();
        renderSummary();
    }

    /* ==================================================================
     * Настройки и модальное окно
     * ================================================================== */

    function onSettingsClick(event) {
        if (isBusy()) return;

        const actionButton = event.target.closest ? event.target.closest('[data-action]') : null;
        if (actionButton) {
            const action = actionButton.getAttribute('data-action');
            if (action === 'save-settings') saveSettings();
            else if (action === 'setup-storage') setupStorage();
            return;
        }

        const openButton = event.target.closest ? event.target.closest('[data-picker-open]') : null;
        if (openButton) {
            const key = openButton.getAttribute('data-picker-open');
            const field = openButton.closest('.picker-field');
            const label = field ? (field.getAttribute('data-picker-label') || 'Выбор сотрудников') : 'Выбор сотрудников';
            openPeopleModal(key, label);
            return;
        }

        const removeButton = event.target.closest ? event.target.closest('[data-picker-remove]') : null;
        if (removeButton) {
            const key = removeButton.getAttribute('data-picker-key');
            const id = String(removeButton.getAttribute('data-picker-remove'));
            state.pickerValues[key] = (state.pickerValues[key] || []).filter(function (value) {
                return String(value) !== id;
            });
            state.settingsDirty = true;
            renderPickerField(key);
        }
    }

    function onPeopleModalListChange(event) {
        if (!state.modal) return;
        const checkbox = event.target.closest ? event.target.closest('input[data-user-id]') : null;
        if (!checkbox) return;
        const id = String(checkbox.getAttribute('data-user-id'));
        if (checkbox.checked) state.modal.selected.add(id);
        else state.modal.selected.delete(id);
        updatePeopleModalCount();
    }

    /* ==================================================================
     * Привязка событий и запуск
     * ================================================================== */

    function bindEvents() {
        dom.tabs.forEach(function (button) {
            button.addEventListener('click', function () {
                switchTab(button.getAttribute('data-tab'));
            });
        });

        dom.monthInput.addEventListener('change', handleMonthChange);
        dom.refreshBtn.addEventListener('click', handleGlobalRefresh);

        dom.objectSelect.addEventListener('change', handleObjectChange);
        dom.stageSwitch.addEventListener('click', handleStageClick);

        dom.tableContainer.addEventListener('input', onTableInput);
        dom.tableContainer.addEventListener('focusin', onTableFocusIn);
        dom.tableContainer.addEventListener('focusout', onTableFocusOut);
        dom.tableContainer.addEventListener('click', onTableClick);

        dom.searchInput.addEventListener('input', onSearchInput);
        dom.searchClear.addEventListener('click', onSearchClear);

        dom.planActions.addEventListener('click', function (event) {
            const button = event.target.closest ? event.target.closest('[data-action]') : null;
            if (!button) return;
            handlePlanAction(button.getAttribute('data-action'));
        });

        dom.scenarioSelect.addEventListener('change', onScenarioChange);
        dom.mainObjectSelect.addEventListener('change', onMainObjectChange);
        dom.pinTotalCheckbox.addEventListener('change', onPinTotalChange);
        dom.pinMainCheckbox.addEventListener('change', onPinMainChange);
        dom.summaryRefreshBtn.addEventListener('click', handleSummaryRefresh);

        dom.settingsContent.addEventListener('click', onSettingsClick);
        dom.settingsContent.addEventListener('change', function () {
            state.settingsDirty = true;
        });

        dom.peopleModal.addEventListener('click', function (event) {
            if (event.target.closest ? event.target.closest('[data-modal-close]') : null) {
                closePeopleModal();
            }
        });
        dom.peopleModalCancel.addEventListener('click', closePeopleModal);
        dom.peopleModalSave.addEventListener('click', savePeopleModal);
        dom.peopleModalSearch.addEventListener('input', filterPeopleModal);
        dom.peopleModalList.addEventListener('change', onPeopleModalListChange);

        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && !dom.peopleModal.hidden) closePeopleModal();
        });

        window.addEventListener('beforeunload', function (event) {
            if (state.settingsDirty || (state.dirty && state.tab === 'planning')) {
                event.preventDefault();
                event.returnValue = '';
            }
        });
    }

    function init() {
        bindEvents();

        if (!window.APP || !window.APP.pageToken) {
            showToast('Не удалось инициализировать приложение. Переоткройте его из Битрикс24.', true);
        }

        applyAppData(APP, { keepTab: false });
    }

    init();
})();
