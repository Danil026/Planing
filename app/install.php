<?php
/**
 * install.php — установка локального приложения «Планирование бюджета».
 *
 * При установке создаётся список хранения «Планирование бюджета»
 * с полями для периодов, объектов, трёх JSON-планов и статусов этапов.
 */

declare(strict_types=1);

define('B24_APP', true);
require_once __DIR__ . '/b24.php';
require_once __DIR__ . '/budget.php';

register_shutdown_function(static function (): void {
    $error = error_get_last();
    if (!is_array($error)) return;
    $fatalTypes = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR];
    if (in_array((int)($error['type'] ?? 0), $fatalTypes, true) && function_exists('b24_log')) {
        b24_log('budget install: FATAL', [
            'message' => (string)($error['message'] ?? ''),
            'file'    => (string)($error['file'] ?? ''),
            'line'    => (int)($error['line'] ?? 0),
        ]);
    }
});

b24_log('budget install: старт', [
    'method'    => (string)($_SERVER['REQUEST_METHOD'] ?? ''),
    'has_event' => isset($_POST['event']) ? (string)$_POST['event'] : '',
    'has_auth'  => isset($_POST['auth']) || isset($_POST['AUTH_ID']) || isset($_GET['AUTH_ID']) ? 1 : 0,
]);

/* ==================================================================
 * Режим 1. Callback установки: event=ONAPPINSTALL
 * ================================================================== */

$event = strtoupper(trim((string)($_POST['event'] ?? '')));
$auth = isset($_POST['auth']) && is_array($_POST['auth']) ? $_POST['auth'] : [];

if ($event === 'ONAPPINSTALL') {
    $domain = b24_sanitize_domain((string)($auth['domain'] ?? ''));
    $appToken = (string)($auth['application_token'] ?? '');
    $memberId = (string)($auth['member_id'] ?? '');
    $protocol = b24_protocol_from_auth($auth, $domain);

    if ($domain === '' || empty($auth['access_token'])) {
        b24_log('budget install: в ONAPPINSTALL нет domain или access_token', ['keys' => array_keys($auth)]);
        http_response_code(400);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Missing auth data';
        exit;
    }

    $portal = b24_portal();
    if ($portal !== null && !empty($portal['application_token']) && $appToken !== ''
        && !hash_equals((string)$portal['application_token'], $appToken)) {
        b24_log('budget install: APPLICATION_TOKEN не совпадает', ['domain' => $domain]);
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Forbidden';
        exit;
    }

    if (defined('B24_VERIFY_INSTALL') && B24_VERIFY_INSTALL) {
        $verify = b24_http(b24_endpoint($domain, $protocol) . 'app.info', ['auth' => (string)$auth['access_token']]);
        $code = is_array($verify['json']) ? (string)($verify['json']['result']['CODE'] ?? '') : '';
        if ($code === '' || $code !== (string)B24_CLIENT_ID) {
            b24_log('budget install: app.info не подтвердил приложение', ['code' => $code]);
            http_response_code(403);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Forbidden';
            exit;
        }
    }

    $saved = b24_save_portal([
        'domain'            => $domain,
        'member_id'         => $memberId,
        'application_token' => $appToken,
        'client_endpoint'   => b24_endpoint($domain, $protocol),
        'installed_at'      => (string)($portal['installed_at'] ?? date('c')),
        'updated_at'        => date('c'),
    ]);
    if (!$saved) {
        b24_log('budget install: не удалось записать portal.json');
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Cannot save install data';
        exit;
    }

    b24_save_service_auth($auth, $domain, $protocol);

    $storageCtx = budget_storage_ctx_from_auth($auth, $domain, $protocol);
    $storage = budget_storage_ensure($storageCtx);
    b24_log('budget install: список хранения', [
        'ok'      => !empty($storage['ok']) ? 1 : 0,
        'iblock'  => (int)($storage['iblock_id'] ?? 0),
        'created' => !empty($storage['created']) ? 1 : 0,
        'written' => !empty($storage['written']) ? 1 : 0,
        'errors'  => implode('; ', (array)($storage['errors'] ?? [])),
    ]);

    b24_log('budget install: завершено', ['mode' => 'callback', 'domain' => $domain]);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'OK';
    exit;
}

/* ==================================================================
 * Режим 2. Страница открыта во фрейме (мастер установки)
 * ================================================================== */

$frame = b24_frame_auth();
if ($frame !== null) {
    $portal = b24_portal();
    if ($portal !== null && !b24_application_token_ok($portal, $frame)) {
        b24_page_error(403, 'Запрос пришёл не от Битрикс24', 'Постоянный токен приложения не совпадает с сохранённым.');
        exit;
    }

    $portal = b24_ensure_portal($frame, $portal);
    b24_save_service_auth($frame, (string)$frame['domain'], (int)$frame['protocol']);

    $storageCtx = [
        'domain'        => $frame['domain'],
        'protocol'      => (int)$frame['protocol'],
        'endpoint'      => b24_endpoint($frame['domain'], (int)$frame['protocol']),
        'member_id'     => (string)$frame['member_id'],
        'user_id'       => 0,
        'user_name'     => '',
        'access_token'  => (string)$frame['access_token'],
        'refresh_token' => (string)$frame['refresh_token'],
        'expires_at'    => time() + (int)$frame['expires_in'],
        'key'           => '',
    ];
    $storage = budget_storage_ensure($storageCtx);

    b24_page_head('Установка приложения');
    ?>
<div class="card">
    <h1>Планирование бюджета</h1>
    <p>Портал: <code><?= b24_h($portal['domain']) ?></code></p>
    <?php if (!empty($storage['ok'])): ?>
        <p class="muted small">
            Список хранения «<?= b24_h(B24_BUDGET_LIST_NAME) ?>» — #<?= (int)$storage['iblock_id'] ?>
            (<?= !empty($storage['created']) ? 'создан' : 'найден' ?><?= !empty($storage['written']) ? ', настройки сохранены' : '' ?>).
        </p>
    <?php else: ?>
        <p class="muted small" style="color:#a12626">
            Список хранения не создан:
            <?= b24_h(implode('; ', (array)($storage['errors'] ?? ['неизвестная ошибка']))) ?>
        </p>
    <?php endif; ?>
    <p id="status">Сообщаем Битрикс24, что установка завершена…</p>
    <p class="muted small" id="fallback" style="display:none">
        Если окно не закрылось само, нажмите кнопку ещё раз.
    </p>
    <button type="button" id="finish"
            style="background:#2e5bff;color:#fff;border:0;padding:11px 26px;border-radius:8px;font-size:1rem;cursor:pointer">
        Завершить установку
    </button>
</div>
<script src="https://api.bitrix24.tech/api/v1/"></script>
<script>
(function () {
    var statusEl = document.getElementById('status');
    var fallbackEl = document.getElementById('fallback');
    var button = document.getElementById('finish');

    function finish() {
        if (window.BX24 && typeof BX24.installFinish === 'function') {
            statusEl.textContent = 'Установка завершена, открываем приложение…';
            BX24.installFinish();
        } else {
            statusEl.textContent = 'Не загрузилась библиотека BX24. Перезагрузите страницу.';
            fallbackEl.style.display = '';
        }
    }

    button.addEventListener('click', finish);

    if (window.BX24 && typeof BX24.init === 'function') {
        BX24.init(function () { setTimeout(finish, 300); });
    } else {
        statusEl.textContent = 'Ожидание библиотеки Битрикс24…';
        setTimeout(function () {
            if (window.BX24 && typeof BX24.init === 'function') {
                BX24.init(function () { setTimeout(finish, 300); });
            } else {
                statusEl.textContent = 'Библиотека BX24 не загрузилась.';
                fallbackEl.style.display = '';
            }
        }, 1500);
    }
})();
</script>
    <?php
    b24_page_foot();
    exit;
}

/* ==================================================================
 * Режим 3. Любой другой запрос — информационная страница
 * ================================================================== */

b24_log('budget install: запрос без event и без AUTH_ID', [
    'method' => (string)($_SERVER['REQUEST_METHOD'] ?? ''),
]);

header('Content-Type: text/html; charset=utf-8');
http_response_code(200);
b24_page_head('Установка приложения');
?>
<div class="card">
    <h1>Планирование бюджета</h1>
    <p>Этот адрес используется Битрикс24 только для установки приложения.</p>
    <p class="muted small">
        Если вы попали сюда по прямой ссылке — откройте приложение из левого меню Битрикс24.
        В настройках локального приложения: «Путь для первоначальной установки» → <code>install.php</code>,
        «Путь вашего обработчика» → <code>index.php</code>.
    </p>
</div>
<?php
b24_page_foot();
