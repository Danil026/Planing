<?php
/**
 * index.php — приложение «Планирование бюджета» для Битрикс24.
 */

declare(strict_types=1);

ob_start();

define('B24_APP', true);
require_once __DIR__ . '/b24.php';
require_once __DIR__ . '/budget.php';
require_once __DIR__ . '/actions.php';

/* ==================================================================
 * AJAX
 * ================================================================== */

$requestMethod = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$action = (string)($_POST['action'] ?? '');

if ($requestMethod === 'POST' && $action !== '') {
    try {
        switch ($action) {
            case 'app_data':
                budget_action_app_data();
                break;
            case 'save_settings':
                budget_action_save_settings();
                break;
            case 'setup_storage':
                budget_action_setup_storage();
                break;
            case 'save_plan':
                budget_action_save_plan();
                break;
            case 'complete_stage':
                budget_action_complete_stage();
                break;
            case 'reopen_stage2':
                budget_action_reopen_stage2();
                break;
        }
    } catch (Throwable $e) {
        b24_log('budget action: исключение', [
            'action'  => $action,
            'message' => $e->getMessage(),
            'file'    => $e->getFile(),
            'line'    => $e->getLine(),
        ]);
        b24_json(['error' => 'Внутренняя ошибка приложения. Обновите страницу или обратитесь к администратору.'], 500);
    }
    b24_json(['error' => 'Неизвестное действие.'], 400);
}

/* ==================================================================
 * Открытие приложения
 * ================================================================== */

$frame = b24_frame_auth();
if ($frame === null) {
    b24_page_head('Планирование бюджета');
    ?>
<div class="card">
    <h1>Планирование бюджета</h1>
    <p>Этот адрес — обработчик локального приложения Битрикс24. Страница работает только внутри Битрикс24:
        она получает токены сотрудника в момент открытия приложения.</p>
    <div class="hint">
        <ul>
            <li>Откройте приложение из левого меню Битрикс24 — оно откроется во фрейме.</li>
            <li>Если открыть адрес напрямую в браузере, токенов нет и данные недоступны.</li>
            <li>Установка приложения: <code>install.php</code>.</li>
        </ul>
    </div>
    <p class="muted small">Права приложения: <code>lists</code>, <code>user</code>.</p>
</div>
    <?php
    b24_page_foot();
    exit;
}

$portal = b24_portal();
if ($portal !== null && !b24_application_token_ok($portal, $frame)) {
    b24_log('budget open: отклонён запрос с чужим APPLICATION_TOKEN');
    b24_page_error(403, 'Запрос пришёл не от Битрикс24', 'Постоянный токен приложения не совпадает с сохранённым.');
    exit;
}
$portal = b24_ensure_portal($frame, $portal);

$boot = b24_bootstrap_user($frame);
if (isset($boot['error'])) {
    $error = $boot['error'];
    b24_log('budget open: не удалось получить сотрудника', [
        'error' => (string)($error['error'] ?? ''),
        'desc'  => b24_clean($error['error_description'] ?? ''),
    ]);
    b24_page_error(
        502,
        'Не удалось подключиться к Битрикс24',
        b24_error_hint($error),
        [
            'Код ошибки: ' . (string)($error['error'] ?? 'неизвестен'),
            'Портал: ' . ($portal['domain'] ?? ''),
            'Проверьте права приложения: lists, user.',
        ]
    );
    exit;
}

$ctx = $boot['ctx'];
if (!is_file(b24_user_file((string)$ctx['key']))) {
    b24_page_error(
        500,
        'Нет прав на запись',
        'Приложение не может сохранить токены сотрудника в папку storage.',
        [
            'Проверьте права на папку: ' . b24_storage_dir(),
            'Хранилище можно вынести за пределы сайта: B24_STORAGE_DIR в config.php.',
        ]
    );
    exit;
}

$userId = (int)$ctx['user_id'];
$isAdmin = b24_is_admin($userId);
$month = date('Y-m');
$requestedMonth = trim((string)($_GET['month'] ?? ''));
if (preg_match('~^\d{4}-\d{2}$~', $requestedMonth)) {
    $month = $requestedMonth;
}

try {
    $app = budget_app_data($ctx, $userId, $month, false);
} catch (Throwable $e) {
    b24_log('budget open: ошибка данных', [
        'message' => $e->getMessage(),
        'file'    => $e->getFile(),
        'line'    => $e->getLine(),
    ]);
    b24_page_error(500, 'Ошибка приложения', 'Не удалось собрать данные для интерфейса. Проверьте права приложения и доступ к спискам.');
    exit;
}

$app['pageToken'] = b24_page_token_create((string)$ctx['key']);
b24_save_user($ctx);

$appJson = json_encode(
    $app,
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
    | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
);
if (!is_string($appJson)) $appJson = '{}';

$cssVersion = (string)(@filemtime(__DIR__ . '/style.css') ?: '1');
$jsVersion = (string)(@filemtime(__DIR__ . '/app.js') ?: '1');
$userName = trim((string)($ctx['user_name'] ?? '')) !== '' ? (string)$ctx['user_name'] : 'Сотрудник';
$userInitial = function_exists('mb_substr') ? mb_strtoupper(mb_substr($userName, 0, 1, 'UTF-8'), 'UTF-8') : strtoupper(substr($userName, 0, 1));
$storageId = (int)B24_BUDGET_IBLOCK_ID;
?>
<!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light">
<title><?= b24_h((string)B24_BUDGET_APP_TITLE) ?></title>
<link rel="stylesheet" href="style.css?v=<?= b24_h($cssVersion) ?>">
</head>
<body class="budget-body">
<div class="app-shell">
    <header class="topbar">
        <div>
            <div class="brand-kicker">Битрикс24 · универсальные списки</div>
            <h1><?= b24_h((string)B24_BUDGET_APP_TITLE) ?></h1>
            <p class="subtitle">Планирование по объектам, План_Исход → План_Конец и Факт</p>
        </div>
        <div class="topbar-right">
            <div class="user-chip" title="Вы вошли под этим сотрудником">
                <span class="avatar"><?= b24_h($userInitial) ?></span>
                <span class="user-chip__text">
                    <span class="user-chip__name"><?= b24_h($userName) ?></span>
                    <span class="user-chip__meta">ID <?= (int)$userId ?><?= $isAdmin ? ' · администратор' : '' ?></span>
                </span>
            </div>
            <button type="button" class="icon-btn" id="refreshBtn" title="Обновить данные из Битрикс24" aria-label="Обновить данные из Битрикс24">↻</button>
        </div>
    </header>

    <div class="month-bar card">
        <label class="control" for="monthInput">
            <span>Период</span>
            <input id="monthInput" type="month" value="<?= b24_h($month) ?>">
        </label>
        <div class="month-bar__note">Планы хранятся в списке «Планирование бюджета»<?= $storageId > 0 ? ' #' . $storageId : '' ?>.</div>
    </div>

    <div class="tabs" role="tablist" aria-label="Разделы приложения">
        <button type="button" class="tab" role="tab" data-tab="planning" hidden>Планирование</button>
        <button type="button" class="tab" role="tab" data-tab="summary" hidden>Сводка</button>
        <button type="button" class="tab" role="tab" data-tab="settings" hidden>Настройки</button>
    </div>

    <div id="warnings" class="warnings" hidden></div>

    <section id="panel-planning" class="panel" role="tabpanel" aria-label="Планирование">
        <div id="planningEmpty" class="card empty-state" hidden></div>
        <div id="planningWorkspace" hidden>
            <div class="card control-card">
                <div class="object-row">
                    <label class="control object-select" for="objectSelect">
                        <span>Объект</span>
                        <select id="objectSelect"></select>
                    </label>
                </div>
                <div class="object-meta" id="objectMeta"></div>
                <div class="stage-switch" id="stageSwitch"></div>
            </div>

            <div class="card plan-card" id="planCard">
                <div class="plan-card__head">
                    <div>
                        <div class="plan-card__title" id="stageTitle"></div>
                        <div class="plan-card__hint" id="stageHint"></div>
                    </div>
                    <div class="search">
                        <span class="search__icon" aria-hidden="true">⌕</span>
                        <input id="searchInput" type="search" placeholder="Поиск по статье или разделу" autocomplete="off" aria-label="Поиск по статье или разделу">
                        <button type="button" id="searchClear" class="search__clear" title="Очистить поиск" aria-label="Очистить поиск" hidden>×</button>
                    </div>
                </div>
                <div class="save-state" id="saveState"></div>
                <div class="table-wrap" id="tableContainer"></div>
                <div class="totals" id="totalsContainer"></div>
                <div class="plan-actions" id="planActions"></div>
            </div>

            <p class="footnote">План_Исход фиксируется после завершения этапа 1. На втором этапе заполняются План_Конец и Факт;
                этап 2 можно запросить заново.</p>
        </div>
    </section>

    <section id="panel-summary" class="panel" role="tabpanel" aria-label="Сводка по организации">
        <div id="summaryEmpty" class="card empty-state" hidden></div>
        <div id="summaryWorkspace" hidden>
            <div class="card summary-controls">
                <label class="control">
                    <span>Показатель</span>
                    <select id="scenarioSelect">
                        <option value="initial">План_Исход</option>
                        <option value="final">План_Конец</option>
                        <option value="fact">Факт</option>
                        <option value="deviation">Отклонение (Факт − План_Конец)</option>
                    </select>
                </label>
                <label class="control">
                    <span>Главный объект</span>
                    <select id="mainObjectSelect"></select>
                </label>
                <label class="checkbox summary-check">
                    <input type="checkbox" id="pinTotalCheckbox" checked>
                    <span>Закрепить итог по организации</span>
                </label>
                <label class="checkbox summary-check">
                    <input type="checkbox" id="pinMainCheckbox">
                    <span>Закрепить главный объект</span>
                </label>
                <button type="button" class="btn btn-secondary btn-small summary-refresh" id="summaryRefreshBtn">Обновить</button>
            </div>
            <div id="summaryKpi" class="summary-kpi"></div>
            <div class="card summary-matrix-card">
                <div id="summaryMatrix" class="matrix-wrap"></div>
                <p class="matrix-hint">Колонка «Статья» закреплена всегда. Итог по организации и главный объект закрепляются чекбоксами.</p>
            </div>
        </div>
    </section>

    <section id="panel-settings" class="panel" role="tabpanel" aria-label="Настройки">
        <div id="settingsContent"></div>
    </section>

    <footer class="footer">
        <span>Планирование бюджета · Битрикс24</span>
        <span id="footerNote">Вы ID <?= (int)$userId ?></span>
    </footer>
</div>

<div class="modal" id="peopleModal" hidden>
    <div class="modal__backdrop" data-modal-close></div>
    <div class="modal__dialog" role="dialog" aria-modal="true" aria-labelledby="peopleModalTitle">
        <div class="modal__head">
            <h2 id="peopleModalTitle">Выбор сотрудников</h2>
            <button type="button" class="modal__close" data-modal-close aria-label="Закрыть">×</button>
        </div>
        <div class="modal__search">
            <input id="peopleModalSearch" type="search" placeholder="Поиск по имени или должности" autocomplete="off">
        </div>
        <div class="modal__list" id="peopleModalList"></div>
        <div class="modal__footer">
            <span class="muted" id="peopleModalCount">Выбрано: 0</span>
            <button type="button" class="btn btn-secondary" id="peopleModalCancel">Отмена</button>
            <button type="button" class="btn" id="peopleModalSave">Готово</button>
        </div>
    </div>
</div>

<div id="toast" class="toast" role="status" aria-live="polite"></div>
<noscript><div class="card">Для работы приложения нужен JavaScript.</div></noscript>

<script>
window.APP = <?= $appJson ?>;
</script>
<script src="app.js?v=<?= b24_h($jsVersion) ?>"></script>
</body>
</html>
<?php
ob_end_flush();
