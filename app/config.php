<?php
/**
 * config.php — настройки приложения «Планирование бюджета» (Битрикс24).
 *
 * Приложение самостоятельное: своя папка storage, своя регистрация локального
 * приложения в Битрикс24, свой client_id/client_secret.
 */

declare(strict_types=1);

/* ------------------------------------------------------------------
 * 1. Код и секретный ключ локального приложения
 * ------------------------------------------------------------------
 * Разработчикам → Интеграции → ваше приложение. Нужны для продления токена.
 */
if (!defined('B24_CLIENT_ID')) {
    define('B24_CLIENT_ID', 'local.ВАШ_CLIENT_ID');
}
if (!defined('B24_CLIENT_SECRET')) {
    define('B24_CLIENT_SECRET', 'ВАШ_CLIENT_SECRET');
}

/* ------------------------------------------------------------------
 * 2. Хранилище приложения
 * ------------------------------------------------------------------ */
if (!defined('B24_STORAGE_DIR')) {
    $budgetStorageEnv = getenv('B24_STORAGE_DIR');
    define('B24_STORAGE_DIR', $budgetStorageEnv ? $budgetStorageEnv : __DIR__ . '/storage');
}

$budgetStorageDir = rtrim((string)B24_STORAGE_DIR, "/\\");

// Созданные при установке настройки списка хранения.
$budgetGeneratedStorage = $budgetStorageDir . '/config.storage.php';
if (is_file($budgetGeneratedStorage)) {
    require $budgetGeneratedStorage;
}

// Автоматически найденный локальный адрес портала.
$budgetGeneratedPortal = $budgetStorageDir . '/config.portal.php';
if (is_file($budgetGeneratedPortal)) {
    require $budgetGeneratedPortal;
}

/* ------------------------------------------------------------------
 * 3. Администраторы приложения
 * ------------------------------------------------------------------
 * По умолчанию — сотрудники 21 и 22. Это же значение используется
 * при установке для выдачи прав на список хранения.
 */
if (!defined('B24_ADMIN_IDS')) {
    $budgetAdminEnv = getenv('B24_ADMIN_IDS');
    define(
        'B24_ADMIN_IDS',
        $budgetAdminEnv !== false && trim($budgetAdminEnv) !== ''
            ? array_values(array_filter(array_map('intval', explode(',', $budgetAdminEnv))))
            : [21, 22]
    );
}

/* ------------------------------------------------------------------
 * 4. Подключение к порталу
 * ------------------------------------------------------------------ */
if (!defined('B24_PORTAL_SCHEME')) {
    define('B24_PORTAL_SCHEME', '');
}
if (!defined('B24_PORTAL_HOST')) {
    define('B24_PORTAL_HOST', '');
}
if (!defined('B24_PORTAL_CONNECT_TO')) {
    define('B24_PORTAL_CONNECT_TO', '');
}
if (!defined('B24_PORTAL_PORT')) {
    define('B24_PORTAL_PORT', 0);
}
if (!defined('B24_SSL_VERIFY')) {
    define('B24_SSL_VERIFY', true);
}
if (!defined('B24_DEBUG')) {
    define('B24_DEBUG', false);
}
if (!defined('B24_USERS_CACHE_TTL')) {
    define('B24_USERS_CACHE_TTL', 900);
}

/* ------------------------------------------------------------------
 * 5. Список хранения, создаваемый при установке
 * ------------------------------------------------------------------
 * ID и коды полей записываются установщиком в storage/config.storage.php.
 * Значения ниже используются, пока файла нет.
 */
if (!defined('B24_BUDGET_IBLOCK_TYPE')) {
    define('B24_BUDGET_IBLOCK_TYPE', 'lists');
}
if (!defined('B24_BUDGET_LIST_CODE')) {
    define('B24_BUDGET_LIST_CODE', 'budget_planning');
}
if (!defined('B24_BUDGET_LIST_NAME')) {
    define('B24_BUDGET_LIST_NAME', 'Планирование бюджета');
}
if (!defined('B24_BUDGET_IBLOCK_ID')) {
    $budgetIblockEnv = getenv('B24_BUDGET_IBLOCK_ID');
    define('B24_BUDGET_IBLOCK_ID', $budgetIblockEnv !== false ? (int)$budgetIblockEnv : 0);
}
if (!defined('B24_BUDGET_FIELDS')) {
    define('B24_BUDGET_FIELDS', []);
}

/* ------------------------------------------------------------------
 * 6. Значения приложения по умолчанию
 * ------------------------------------------------------------------ */
if (!defined('B24_BUDGET_APP_TITLE')) {
    define('B24_BUDGET_APP_TITLE', 'Планирование бюджета');
}
if (!defined('B24_BUDGET_LISTS_CACHE_TTL')) {
    define('B24_BUDGET_LISTS_CACHE_TTL', 3600);
}
if (!defined('B24_BUDGET_ARTICLE_CACHE_TTL')) {
    define('B24_BUDGET_ARTICLE_CACHE_TTL', 3600);
}
if (!defined('B24_BUDGET_PLAN_PAGE_LIMIT')) {
    define('B24_BUDGET_PLAN_PAGE_LIMIT', 50);
}
