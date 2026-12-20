<?php
/**
 * budget.php — логика приложения «Планирование бюджета».
 *
 * Список хранения создаётся при установке и хранит один элемент на пару
 * «месяц + объект». Суммы лежат в трёх JSON-полях: План_Исход, План_Конец, Факт.
 * Ключ в JSON — ID элемента списка статей.
 */

declare(strict_types=1);

if (!defined('B24_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/b24.php';

/* ==================================================================
 * Схема списка хранения и установка
 * ================================================================== */

function budget_storage_schema(): array
{
    return [
        'plan_key'       => ['NAME' => 'Ключ плана',                 'TYPE' => 'S',          'CODE' => 'PLAN_KEY',       'SORT' => 10],
        'period'         => ['NAME' => 'Период',                    'TYPE' => 'S',          'CODE' => 'PERIOD',         'SORT' => 20],
        'object_list_id' => ['NAME' => 'ID списка объекта',         'TYPE' => 'S',          'CODE' => 'OBJECT_LIST_ID', 'SORT' => 30],
        'object_name'    => ['NAME' => 'Объект',                    'TYPE' => 'S',          'CODE' => 'OBJECT_NAME',    'SORT' => 40],
        'object_kind'    => ['NAME' => 'Вид объекта',               'TYPE' => 'S',          'CODE' => 'OBJECT_KIND',    'SORT' => 50],
        'step1_users'    => ['NAME' => 'Шаг 1 — пользователи',     'TYPE' => 'S',          'CODE' => 'STEP1_USERS',    'SORT' => 60],
        'step2_users'    => ['NAME' => 'Шаг 2 — пользователи',     'TYPE' => 'S',          'CODE' => 'STEP2_USERS',    'SORT' => 70],
        'plan_initial'   => ['NAME' => 'План_Исход',                'TYPE' => 'S',          'CODE' => 'PLAN_INITIAL',   'SORT' => 100],
        'plan_final'     => ['NAME' => 'План_Конец',                'TYPE' => 'S',          'CODE' => 'PLAN_FINAL',     'SORT' => 110],
        'fact'           => ['NAME' => 'Факт',                      'TYPE' => 'S',          'CODE' => 'FACT',           'SORT' => 120],
        'stage1_status'  => ['NAME' => 'Статус этапа 1',            'TYPE' => 'S',          'CODE' => 'STAGE1_STATUS',  'SORT' => 130],
        'stage2_status'  => ['NAME' => 'Статус этапа 2',            'TYPE' => 'S',          'CODE' => 'STAGE2_STATUS',  'SORT' => 140],
        'stage1_by'      => ['NAME' => 'Этап 1 завершил',           'TYPE' => 'S',          'CODE' => 'STAGE1_BY',      'SORT' => 150],
        'stage1_at'      => ['NAME' => 'Этап 1 завершён',           'TYPE' => 'S:DateTime', 'CODE' => 'STAGE1_AT',      'SORT' => 160],
        'stage2_by'      => ['NAME' => 'Этап 2 завершил',           'TYPE' => 'S',          'CODE' => 'STAGE2_BY',      'SORT' => 170],
        'stage2_at'      => ['NAME' => 'Этап 2 завершён',           'TYPE' => 'S:DateTime', 'CODE' => 'STAGE2_AT',      'SORT' => 180],
        'version'        => ['NAME' => 'Версия',                    'TYPE' => 'N',          'CODE' => 'VERSION',        'SORT' => 190],
        'updated_at'     => ['NAME' => 'Обновлено',                 'TYPE' => 'S:DateTime', 'CODE' => 'UPDATED_AT',     'SORT' => 200],
        'updated_by'     => ['NAME' => 'Обновил',                   'TYPE' => 'S',          'CODE' => 'UPDATED_BY',     'SORT' => 210],
    ];
}

function budget_storage_config_path(): string
{
    return b24_storage_dir() . '/config.storage.php';
}

/**
 * Контекст REST для установки.
 */
function budget_storage_ctx_from_auth(array $auth, string $domain, int $protocol = 1): array
{
    $endpoint = (string)($auth['client_endpoint'] ?? '');
    if ($endpoint === '') {
        $endpoint = b24_endpoint($domain, $protocol);
    }

    return [
        'domain'        => $domain,
        'protocol'      => $protocol,
        'endpoint'      => rtrim($endpoint, '/') . '/',
        'member_id'     => (string)($auth['member_id'] ?? ''),
        'user_id'       => 0,
        'user_name'     => '',
        'access_token'  => (string)($auth['access_token'] ?? ''),
        'refresh_token' => (string)($auth['refresh_token'] ?? ''),
        'expires_at'    => time() + max(60, (int)($auth['expires_in'] ?? 3600)),
        'key'           => '',
    ];
}

function budget_storage_find_by_code(array &$ctx, string $code): int
{
    $res = b24_call($ctx, 'lists.get', [
        'IBLOCK_TYPE_ID' => (string)B24_BUDGET_IBLOCK_TYPE,
        'IBLOCK_CODE'    => $code,
        'start'          => 0,
    ]);

    if (isset($res['error'])) {
        b24_log('budget lists.get (по коду): ошибка', [
            'error' => (string)$res['error'],
            'desc'  => b24_clean($res['error_description'] ?? ''),
        ]);
        return 0;
    }

    $items = budget_result_items($res['result'] ?? []);
    foreach ($items as $list) {
        if (!is_array($list)) continue;
        if (strcasecmp((string)($list['CODE'] ?? ''), $code) === 0) {
            return (int)($list['ID'] ?? 0);
        }
    }
    return 0;
}

function budget_storage_exists(array &$ctx, int $iblockId): bool
{
    if ($iblockId <= 0) return false;

    $res = b24_call($ctx, 'lists.get', [
        'IBLOCK_TYPE_ID' => (string)B24_BUDGET_IBLOCK_TYPE,
        'IBLOCK_ID'      => $iblockId,
        'start'          => 0,
    ]);

    if (isset($res['error'])) return false;
    $items = budget_result_items($res['result'] ?? []);
    return count($items) > 0;
}

function budget_storage_field_ids(array &$ctx, int $iblockId): array
{
    $res = b24_call($ctx, 'lists.field.get', [
        'IBLOCK_TYPE_ID' => (string)B24_BUDGET_IBLOCK_TYPE,
        'IBLOCK_ID'      => $iblockId,
    ]);

    if (isset($res['error'])) {
        b24_log('budget lists.field.get: ошибка', [
            'error' => (string)$res['error'],
            'desc'  => b24_clean($res['error_description'] ?? ''),
        ]);
        return [];
    }

    $map = [];
    $items = budget_result_items($res['result'] ?? []);
    foreach ($items as $fieldId => $field) {
        if (!is_array($field)) continue;
        $code = (string)($field['CODE'] ?? '');
        $id = (string)($field['FIELD_ID'] ?? (is_string($fieldId) ? $fieldId : ''));
        if ($code !== '' && $id !== '') {
            $map[$code] = $id;
        }
    }
    return $map;
}

function budget_storage_ensure_fields(array &$ctx, int $iblockId, array &$errors): array
{
    $existing = budget_storage_field_ids($ctx, $iblockId);
    $schema = budget_storage_schema();

    foreach ($schema as $def) {
        $code = (string)$def['CODE'];
        if (isset($existing[$code])) continue;

        $res = b24_call($ctx, 'lists.field.add', [
            'IBLOCK_TYPE_ID' => (string)B24_BUDGET_IBLOCK_TYPE,
            'IBLOCK_ID'      => $iblockId,
            'FIELDS'         => [
                'NAME'        => (string)$def['NAME'],
                'TYPE'        => (string)$def['TYPE'],
                'CODE'        => $code,
                'SORT'        => (int)$def['SORT'],
                'MULTIPLE'    => 'N',
                'IS_REQUIRED' => 'N',
            ],
        ]);

        if (isset($res['error'])) {
            $errors[] = $def['NAME'] . ': ' . b24_error_hint($res);
            b24_log('budget lists.field.add: ошибка', [
                'code'  => $code,
                'error' => (string)$res['error'],
                'desc'  => b24_clean($res['error_description'] ?? ''),
            ]);
        }
    }

    $fresh = budget_storage_field_ids($ctx, $iblockId);
    $map = ['name' => 'NAME'];
    foreach ($schema as $key => $def) {
        $map[$key] = (string)($fresh[(string)$def['CODE']] ?? '');
    }
    return $map;
}

function budget_storage_write_config(int $iblockId, array $fieldMap): bool
{
    $php = "<?php\n"
        . "/*\n"
        . " * Создано приложением «Планирование бюджета» " . date('d.m.Y H:i') . ".\n"
        . " * Список хранения создан в Битрикс24; его ID и коды полей записаны сюда.\n"
        . " */\n"
        . "define('B24_BUDGET_IBLOCK_ID', " . (int)$iblockId . ");\n"
        . "define('B24_BUDGET_FIELDS', " . var_export($fieldMap, true) . ");\n";

    $path = budget_storage_config_path();
    $tmp = $path . '.tmp' . bin2hex(random_bytes(4));
    if (@file_put_contents($tmp, $php, LOCK_EX) === false) {
        b24_log('budget storage: не удалось записать config.storage.php');
        return false;
    }
    @chmod($tmp, 0600);
    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        b24_log('budget storage: не удалось переименовать config.storage.php');
        return false;
    }
    return true;
}

/**
 * Создаёт (или находит) список хранения и его поля.
 *
 * @return array{ok:bool,iblock_id:int,created:bool,fields:array,written:bool,errors:array}
 */
function budget_storage_ensure(array &$ctx): array
{
    $errors = [];
    $created = false;
    $iblockId = 0;

    $savedId = (int)B24_BUDGET_IBLOCK_ID;
    if ($savedId > 0 && budget_storage_exists($ctx, $savedId)) {
        $iblockId = $savedId;
    }
    if ($iblockId === 0) {
        $iblockId = budget_storage_find_by_code($ctx, (string)B24_BUDGET_LIST_CODE);
    }

    if ($iblockId === 0) {
        $rights = [];
        foreach (b24_ids(B24_ADMIN_IDS) as $adminId) {
            $rights['U' . $adminId] = 'W';
        }

        $res = b24_call($ctx, 'lists.add', [
            'IBLOCK_TYPE_ID' => (string)B24_BUDGET_IBLOCK_TYPE,
            'IBLOCK_CODE'    => (string)B24_BUDGET_LIST_CODE,
            'FIELDS'         => [
                'NAME'        => (string)B24_BUDGET_LIST_NAME,
                'DESCRIPTION' => 'Планы по объектам: План_Исход, План_Конец, Факт. Один элемент — один месяц и один объект.',
                'SORT'        => 700,
            ],
            'MESSAGES'       => [
                'ELEMENTS_NAME'  => 'Планы',
                'ELEMENT_NAME'   => 'План',
                'ELEMENT_ADD'    => 'Добавить план',
                'ELEMENT_EDIT'   => 'Изменить план',
                'ELEMENT_DELETE' => 'Удалить план',
            ],
            'RIGHTS'         => $rights,
        ]);

        if (isset($res['error'])) {
            b24_log('budget lists.add: ошибка', [
                'error' => (string)$res['error'],
                'desc'  => b24_clean($res['error_description'] ?? ''),
            ]);
            return [
                'ok'        => false,
                'iblock_id' => 0,
                'created'   => false,
                'fields'    => [],
                'written'   => false,
                'errors'    => [b24_error_hint($res)],
            ];
        }
        $iblockId = (int)($res['result'] ?? 0);
        $created = true;
    }

    if ($iblockId <= 0) {
        return [
            'ok'        => false,
            'iblock_id' => 0,
            'created'   => false,
            'fields'    => [],
            'written'   => false,
            'errors'    => ['Битрикс24 не вернул ID списка хранения.'],
        ];
    }

    $fieldMap = budget_storage_ensure_fields($ctx, $iblockId, $errors);
    $written = budget_storage_write_config($iblockId, $fieldMap);

    b24_log('budget storage: проверен', [
        'iblock'  => $iblockId,
        'created' => $created ? 1 : 0,
        'written' => $written ? 1 : 0,
    ]);

    return [
        'ok'        => $written,
        'iblock_id' => $iblockId,
        'created'   => $created,
        'fields'    => $fieldMap,
        'written'   => $written,
        'errors'    => $errors,
    ];
}

function budget_field_id(string $key): string
{
    $fields = (array)B24_BUDGET_FIELDS;
    return (string)($fields[$key] ?? '');
}

function budget_storage_configured(): bool
{
    if ((int)B24_BUDGET_IBLOCK_ID <= 0) return false;
    $fields = (array)B24_BUDGET_FIELDS;
    foreach (['plan_key', 'period', 'object_list_id', 'plan_initial', 'plan_final', 'fact', 'stage1_status', 'stage2_status', 'version', 'updated_at'] as $key) {
        if (empty($fields[$key])) return false;
    }
    return true;
}

/* ==================================================================
 * Блокировки и настройки
 * ================================================================== */

function budget_with_lock(string $name, callable $fn)
{
    $dir = b24_storage_dir('locks');
    $file = $dir . '/' . sha1($name) . '.lock';
    $fp = @fopen($file, 'c+');
    if ($fp === false) {
        b24_log('budget lock: не удалось открыть', ['name' => $name]);
        return null;
    }
    if (!@flock($fp, LOCK_EX)) {
        fclose($fp);
        b24_log('budget lock: не удалось заблокировать', ['name' => $name]);
        return null;
    }
    try {
        return $fn();
    } finally {
        @flock($fp, LOCK_UN);
        fclose($fp);
    }
}

function budget_settings_file(): string
{
    return b24_storage_dir() . '/settings.json';
}

function budget_default_settings(): array
{
    return [
        'admin_object_lists'  => [],
        'ops_object_lists'    => [],
        'article_list_id'     => 0,
        'default_step2_users' => [],
        'summary_viewers'     => [],
        'object_assignments'  => [],
    ];
}

function budget_normalize_settings(array $raw): array
{
    $out = budget_default_settings();

    $out['admin_object_lists'] = b24_ids($raw['admin_object_lists'] ?? []);
    $out['ops_object_lists'] = b24_ids($raw['ops_object_lists'] ?? []);
    $out['article_list_id'] = max(0, (int)($raw['article_list_id'] ?? 0));
    $out['default_step2_users'] = b24_ids($raw['default_step2_users'] ?? []);
    $out['summary_viewers'] = b24_ids($raw['summary_viewers'] ?? []);

    $assignments = is_array($raw['object_assignments'] ?? null) ? $raw['object_assignments'] : [];
    $normalized = [];
    foreach ($assignments as $objectId => $row) {
        $objectId = (int)$objectId;
        if ($objectId <= 0 || !is_array($row)) continue;
        $normalized[(string)$objectId] = [
            'step1' => b24_ids($row['step1'] ?? []),
            'step2' => b24_ids($row['step2'] ?? []),
            'block_default_step2' => !empty($row['block_default_step2']),
        ];
    }
    $out['object_assignments'] = $normalized;

    return $out;
}

function budget_settings(): array
{
    $defaults = budget_default_settings();
    $saved = b24_read_json(budget_settings_file());
    if (!is_array($saved)) return $defaults;
    return budget_normalize_settings(array_merge($defaults, $saved));
}

function budget_save_settings(array $settings): bool
{
    $normalized = budget_normalize_settings($settings);
    $result = budget_with_lock('settings', function () use ($normalized) {
        return b24_write_json(budget_settings_file(), $normalized);
    });
    return $result === true;
}

function budget_assignment(array $settings, int $objectId): array
{
    $raw = $settings['object_assignments'][(string)$objectId] ?? [];
    if (!is_array($raw)) {
        return ['step1' => [], 'step2' => [], 'block_default_step2' => false];
    }
    return [
        'step1' => b24_ids($raw['step1'] ?? []),
        'step2' => b24_ids($raw['step2'] ?? []),
        'block_default_step2' => !empty($raw['block_default_step2']),
    ];
}

function budget_is_step1_user(int $userId, int $objectId, array $settings): bool
{
    if ($userId <= 0) return false;
    $assignment = budget_assignment($settings, $objectId);
    return in_array($userId, $assignment['step1'], true);
}

/**
 * Может ли пользователь заполнять шаг 2 у объекта.
 * Пользователи шага 2 по умолчанию работают на всех объектах, кроме
 * объектов, где включён чекбокс запрета (если пользователь не указан
 * дополнительно на этом объекте).
 */
function budget_can_fill_step2(int $userId, int $objectId, array $settings, bool $isAdmin = false): bool
{
    if ($isAdmin && $userId > 0) return true;
    if ($userId <= 0) return false;
    $assignment = budget_assignment($settings, $objectId);
    if (in_array($userId, $assignment['step2'], true)) return true;
    if (empty($assignment['block_default_step2'])) {
        return in_array($userId, $settings['default_step2_users'], true);
    }
    return false;
}

function budget_can_fill_step1(int $userId, int $objectId, array $settings, bool $isAdmin = false): bool
{
    if ($isAdmin && $userId > 0) return true;
    return $userId > 0 && budget_is_step1_user($userId, $objectId, $settings);
}

function budget_object_permissions(int $userId, int $objectId, array $settings, bool $isAdmin = false): array
{
    $canFillStage1 = budget_can_fill_step1($userId, $objectId, $settings, $isAdmin);
    $canFillStage2 = budget_can_fill_step2($userId, $objectId, $settings, $isAdmin);
    return [
        'canFillStage1' => $canFillStage1,
        'canFillStage2' => $canFillStage2,
        'canViewPlan'   => $canFillStage1 || $canFillStage2,
    ];
}

function budget_can_view_summary(int $userId, array $settings, bool $isAdmin = false): bool
{
    if ($isAdmin && $userId > 0) return true;
    if ($userId <= 0) return false;
    if (in_array($userId, $settings['summary_viewers'], true)) return true;
    if (in_array($userId, $settings['default_step2_users'], true)) return true;
    foreach ($settings['object_assignments'] as $row) {
        if (is_array($row) && in_array($userId, b24_ids($row['step2'] ?? []), true)) {
            return true;
        }
    }
    return false;
}

/* ==================================================================
 * REST-вызовы от служебного токена
 * ================================================================== */

function budget_api(array &$ctx, string $method, array $params = []): array
{
    $service = b24_service_ctx();
    if ($service !== null) {
        $res = b24_call($service, $method, $params);
        b24_save_service_ctx($service);
        return $res;
    }

    $res = b24_call($ctx, $method, $params);
    if (!empty($ctx['key'])) {
        b24_save_user($ctx);
    }
    return $res;
}

function budget_result_items($result, string $key = ''): array
{
    if (!is_array($result)) return [];
    if ($key !== '' && isset($result[$key]) && is_array($result[$key])) return $result[$key];
    if (isset($result['elements']) && is_array($result['elements'])) return $result['elements'];
    if (isset($result['sections']) && is_array($result['sections'])) return $result['sections'];
    if (isset($result['lists']) && is_array($result['lists'])) return $result['lists'];
    return $result;
}

/* ==================================================================
 * Сотрудники портала
 * ================================================================== */

function budget_users(array &$ctx, bool $force = false): array
{
    $service = b24_service_ctx();
    if ($service !== null) {
        $users = b24_all_users($service, $force);
        b24_save_service_ctx($service);
    } else {
        $users = b24_all_users($ctx, $force);
        if (!empty($ctx['key'])) b24_save_user($ctx);
    }

    $out = [];
    foreach ($users as $user) {
        $id = (int)($user['ID'] ?? 0);
        if ($id <= 0) continue;
        $out[] = [
            'id'       => $id,
            'name'     => b24_user_name($user),
            'position' => trim((string)($user['WORK_POSITION'] ?? '')),
        ];
    }
    return $out;
}

function budget_users_map(array $users): array
{
    $map = [];
    foreach ($users as $user) {
        $map[(int)($user['id'] ?? 0)] = $user;
    }
    return $map;
}

function budget_user_name_by_id(int $id, array $usersMap): string
{
    if ($id <= 0) return '';
    if (isset($usersMap[$id]['name'])) return (string)$usersMap[$id]['name'];
    return 'Сотрудник #' . $id;
}

/* ==================================================================
 * Списки портала
 * ================================================================== */

function budget_lists_cache_file(): string
{
    return b24_storage_dir('cache') . '/lists.json';
}

/**
 * @return array{items:array,error:string}
 */
function budget_lists_all(array &$ctx, bool $force = false): array
{
    $file = budget_lists_cache_file();
    $cache = b24_read_json($file);
    if (!$force && is_array($cache) && is_array($cache['items'] ?? null)
        && (int)($cache['ts'] ?? 0) + (int)B24_BUDGET_LISTS_CACHE_TTL > time()) {
        return ['items' => $cache['items'], 'error' => ''];
    }

    $items = [];
    $start = 0;
    $error = '';
    for ($page = 0; $page < 100; $page++) {
        $params = [
            'IBLOCK_TYPE_ID' => (string)B24_BUDGET_IBLOCK_TYPE,
            'start'          => $start,
        ];
        $res = budget_api($ctx, 'lists.get', $params);
        if (isset($res['error'])) {
            $error = b24_error_hint($res);
            b24_log('budget lists.get: ошибка', [
                'error' => (string)$res['error'],
                'desc'  => b24_clean($res['error_description'] ?? ''),
            ]);
            break;
        }

        $batch = budget_result_items($res['result'] ?? []);
        foreach ($batch as $list) {
            if (!is_array($list)) continue;
            $id = (int)($list['ID'] ?? 0);
            if ($id <= 0) continue;
            $items[(string)$id] = [
                'id'   => (string)$id,
                'name' => trim((string)($list['NAME'] ?? '')),
                'code' => trim((string)($list['CODE'] ?? '')),
            ];
        }

        $next = $res['next'] ?? null;
        if (!is_numeric($next) || (int)$next <= $start) break;
        $start = (int)$next;
    }

    if ($items || $error === '') {
        uasort($items, static function (array $a, array $b): int {
            return strcasecmp((string)$a['name'], (string)$b['name']);
        });
        b24_write_json($file, ['ts' => time(), 'items' => $items]);
        return ['items' => array_values($items), 'error' => $error];
    }

    if (is_array($cache) && is_array($cache['items'] ?? null)) {
        return ['items' => $cache['items'], 'error' => $error];
    }
    return ['items' => [], 'error' => $error];
}

/**
 * Списки, доступные для выбора источников (без самого списка хранения).
 *
 * @return array{items:array,error:string}
 */
function budget_available_lists(array &$ctx, bool $force = false): array
{
    $result = budget_lists_all($ctx, $force);
    $storageId = (int)B24_BUDGET_IBLOCK_ID;
    $filtered = [];
    foreach ($result['items'] as $list) {
        $id = (int)($list['id'] ?? 0);
        if ($id > 0 && $id === $storageId) continue;
        if (strcasecmp((string)($list['code'] ?? ''), (string)B24_BUDGET_LIST_CODE) === 0) continue;
        $filtered[] = $list;
    }
    return ['items' => $filtered, 'error' => $result['error']];
}

/* ==================================================================
 * Объекты (ссылки на списки Битрикс24)
 * ================================================================== */

function budget_kind_label(string $kind): string
{
    return $kind === 'admin' ? 'Административный' : 'Операционный';
}

function budget_lower(string $value): string
{
    return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
}

function budget_name_cmp(string $a, string $b): int
{
    $a = budget_lower(trim($a));
    $b = budget_lower(trim($b));
    $cmp = strcmp($a, $b);
    if ($cmp !== 0) return $cmp;
    return strcmp($a, $b);
}

/**
 * @return array<int,array{id:string,name:string,kind:string,kindLabel:string,step1Users:int[],step2Users:int[],blockDefaultStep2:bool}>
 */
function budget_build_objects(array $settings, array $lists): array
{
    $listById = [];
    foreach ($lists as $list) {
        if (!is_array($list)) continue;
        $listById[(string)($list['id'] ?? '')] = $list;
    }

    $objects = [];
    $seen = [];
    $sources = [
        ['kind' => 'admin', 'ids' => $settings['admin_object_lists'] ?? []],
        ['kind' => 'ops', 'ids' => $settings['ops_object_lists'] ?? []],
    ];

    foreach ($sources as $source) {
        $kind = (string)$source['kind'];
        foreach ((array)$source['ids'] as $id) {
            $id = (int)$id;
            if ($id <= 0 || isset($seen[$id])) continue;
            $seen[$id] = true;

            $name = '';
            if (isset($listById[(string)$id]['name'])) {
                $name = trim((string)$listById[(string)$id]['name']);
            }
            if ($name === '') $name = 'Список #' . $id;

            $assignment = budget_assignment($settings, $id);
            $objects[] = [
                'id'                 => (string)$id,
                'name'               => $name,
                'kind'               => $kind,
                'kindLabel'          => budget_kind_label($kind),
                'step1Users'         => $assignment['step1'],
                'step2Users'         => $assignment['step2'],
                'blockDefaultStep2'  => (bool)$assignment['block_default_step2'],
            ];
        }
    }

    usort($objects, static function (array $a, array $b): int {
        $order = ['admin' => 0, 'ops' => 1];
        $cmp = ($order[$a['kind']] ?? 9) <=> ($order[$b['kind']] ?? 9);
        if ($cmp !== 0) return $cmp;
        return budget_name_cmp((string)$a['name'], (string)$b['name']);
    });

    return $objects;
}

function budget_object_by_id(array $objects, int $objectId): ?array
{
    foreach ($objects as $object) {
        if ((int)$object['id'] === $objectId) return $object;
    }
    return null;
}

/* ==================================================================
 * Справочник статей из общего списка Битрикс24
 * ================================================================== */

function budget_article_cache_file(): string
{
    return b24_storage_dir('cache') . '/article-tree.json';
}

function budget_scalar_int($value): int
{
    if (is_array($value)) {
        if (array_key_exists('VALUE', $value)) return budget_scalar_int($value['VALUE']);
        foreach ($value as $item) {
            $n = budget_scalar_int($item);
            if ($n > 0) return $n;
        }
        return 0;
    }
    return (int)$value;
}

function budget_element_section_ids(array $element): array
{
    $raw = $element['IBLOCK_SECTION_ID'] ?? null;
    if ($raw === null && isset($element['SECTIONS']) && is_array($element['SECTIONS'])) {
        $raw = $element['SECTIONS'];
    }
    $out = [];
    if (is_array($raw)) {
        foreach ($raw as $item) {
            $id = budget_scalar_int($item);
            if ($id > 0 && !in_array($id, $out, true)) $out[] = $id;
        }
    } else {
        $id = budget_scalar_int($raw);
        if ($id > 0) $out[] = $id;
    }
    return $out;
}

function budget_type_from_names(array $names): string
{
    foreach ($names as $name) {
        $lower = budget_lower((string)$name);
        if (strpos($lower, 'доход') !== false
            || strpos($lower, 'выручк') !== false
            || strpos($lower, 'поступлен') !== false) {
            return 'income';
        }
        if (strpos($lower, 'расход') !== false || strpos($lower, 'затрат') !== false) {
            return 'expense';
        }
    }
    // Пока коды статей не заданы, нераспознанные разделы считаем расходными.
    return 'expense';
}

function budget_section_type(int $sectionId, array $sections, array &$cache): string
{
    if (isset($cache[$sectionId])) return $cache[$sectionId];

    $names = [];
    $cursor = $sectionId;
    $visited = [];
    while ($cursor > 0 && isset($sections[$cursor]) && !isset($visited[$cursor])) {
        $visited[$cursor] = true;
        array_unshift($names, (string)$sections[$cursor]['name']);
        $parent = (int)$sections[$cursor]['parent'];
        if ($parent === $cursor) break;
        $cursor = $parent;
    }

    $type = budget_type_from_names($names);
    $cache[$sectionId] = $type;
    return $type;
}

function budget_fetch_sections_raw(array &$ctx, int $iblockId, string &$error = ''): array
{
    $all = [];
    $start = 0;
    for ($page = 0; $page < 100; $page++) {
        $res = budget_api($ctx, 'lists.section.get', [
            'IBLOCK_TYPE_ID' => (string)B24_BUDGET_IBLOCK_TYPE,
            'IBLOCK_ID'      => $iblockId,
            'start'          => $start,
        ]);
        if (isset($res['error'])) {
            $error = b24_error_hint($res);
            b24_log('budget lists.section.get: ошибка', [
                'iblock' => $iblockId,
                'error'  => (string)$res['error'],
                'desc'   => b24_clean($res['error_description'] ?? ''),
            ]);
            return [];
        }

        $batch = budget_result_items($res['result'] ?? []);
        foreach ($batch as $item) {
            if (is_array($item)) $all[] = $item;
        }

        $next = $res['next'] ?? null;
        if (!is_numeric($next) || (int)$next <= $start) break;
        $start = (int)$next;
    }
    return $all;
}

function budget_fetch_article_elements_raw(array &$ctx, int $iblockId, string &$error = ''): array
{
    $all = [];
    $start = 0;
    $useSelect = true;

    for ($page = 0; $page < 200; $page++) {
        $params = [
            'IBLOCK_TYPE_ID' => (string)B24_BUDGET_IBLOCK_TYPE,
            'IBLOCK_ID'      => $iblockId,
            'start'          => $start,
        ];
        if ($useSelect) {
            $params['SELECT'] = ['ID', 'NAME', 'IBLOCK_SECTION_ID', 'SORT'];
        }

        $res = budget_api($ctx, 'lists.element.get', $params);
        if (isset($res['error']) && $useSelect) {
            // Некоторые порталы не принимают SELECT в этом методе — повторяем без него.
            b24_log('budget lists.element.get: повтор без SELECT', [
                'iblock' => $iblockId,
                'error'  => (string)$res['error'],
            ]);
            $useSelect = false;
            $res = budget_api($ctx, 'lists.element.get', [
                'IBLOCK_TYPE_ID' => (string)B24_BUDGET_IBLOCK_TYPE,
                'IBLOCK_ID'      => $iblockId,
                'start'          => $start,
            ]);
        }

        if (isset($res['error'])) {
            $error = b24_error_hint($res);
            b24_log('budget lists.element.get (статьи): ошибка', [
                'iblock' => $iblockId,
                'error'  => (string)$res['error'],
                'desc'   => b24_clean($res['error_description'] ?? ''),
            ]);
            return [];
        }

        $batch = budget_result_items($res['result'] ?? []);
        foreach ($batch as $item) {
            if (is_array($item)) $all[] = $item;
        }

        $next = $res['next'] ?? null;
        if (!is_numeric($next) || (int)$next <= $start) break;
        $start = (int)$next;
    }

    return $all;
}

/**
 * Строит дерево разделов и статей.
 *
 * @return array{tree:array,articles:array}
 */
function budget_build_article_tree(array $rawSections, array $rawElements): array
{
    $sections = [];
    foreach ($rawSections as $raw) {
        if (!is_array($raw)) continue;
        $id = (int)($raw['ID'] ?? 0);
        if ($id <= 0) continue;
        $name = trim((string)($raw['NAME'] ?? ''));
        if ($name === '') $name = 'Раздел #' . $id;
        $parent = budget_scalar_int($raw['IBLOCK_SECTION_ID'] ?? 0);
        $sections[$id] = [
            'id'     => $id,
            'name'   => $name,
            'parent' => $parent,
            'sort'   => budget_scalar_int($raw['SORT'] ?? 500),
        ];
    }

    $sectionTypes = [];
    foreach (array_keys($sections) as $sectionId) {
        budget_section_type((int)$sectionId, $sections, $sectionTypes);
    }

    $articlesBySection = [];
    $unsectioned = [];
    $articleMap = [];

    foreach ($rawElements as $raw) {
        if (!is_array($raw)) continue;
        $elementId = (int)($raw['ID'] ?? 0);
        if ($elementId <= 0) continue;
        $name = trim((string)($raw['NAME'] ?? ''));
        if ($name === '') $name = 'Статья #' . $elementId;

        $sectionIds = budget_element_section_ids($raw);
        $primarySection = 0;
        foreach ($sectionIds as $sectionId) {
            if (isset($sections[$sectionId])) {
                $primarySection = (int)$sectionId;
                break;
            }
        }

        $type = $primarySection > 0 ? ($sectionTypes[$primarySection] ?? 'expense') : 'expense';
        $sort = budget_scalar_int($raw['SORT'] ?? 500);
        $article = [
            'id'   => (string)$elementId,
            'kind' => 'article',
            'name' => $name,
            'type' => $type,
        ];
        $articleMap[(string)$elementId] = [
            'id'   => (string)$elementId,
            'name' => $name,
            'type' => $type,
        ];

        $row = ['sort' => $sort, 'name' => $name, 'id' => $elementId, 'data' => $article];
        if ($primarySection > 0) {
            $articlesBySection[$primarySection][] = $row;
        } else {
            $unsectioned[] = $row;
        }
    }

    $sortRows = static function (array &$rows): void {
        usort($rows, static function (array $a, array $b): int {
            $cmp = (int)$a['sort'] <=> (int)$b['sort'];
            if ($cmp !== 0) return $cmp;
            return budget_name_cmp((string)$a['name'], (string)$b['name']);
        });
    };

    foreach ($articlesBySection as &$rows) {
        $sortRows($rows);
    }
    unset($rows);
    $sortRows($unsectioned);

    $children = [];
    $roots = [];
    foreach ($sections as $id => $section) {
        $parent = (int)$section['parent'];
        if ($parent > 0 && isset($sections[$parent]) && $parent !== $id) {
            $children[$parent][] = $id;
        } else {
            $roots[] = $id;
        }
    }

    $sortSectionIds = static function (array $ids) use ($sections): array {
        usort($ids, static function (int $a, int $b) use ($sections): int {
            $cmp = (int)$sections[$a]['sort'] <=> (int)$sections[$b]['sort'];
            if ($cmp !== 0) return $cmp;
            return budget_name_cmp((string)$sections[$a]['name'], (string)$sections[$b]['name']);
        });
        return $ids;
    };

    foreach ($children as &$ids) {
        $ids = $sortSectionIds($ids);
    }
    unset($ids);
    $roots = $sortSectionIds($roots);

    $building = [];
    $buildSection = null;
    $buildSection = static function (int $id) use (&$buildSection, &$building, $sections, $children, $articlesBySection, $sectionTypes) {
        if (isset($building[$id])) return null;
        $building[$id] = true;

        $childNodes = [];
        foreach (($children[$id] ?? []) as $childId) {
            $childNode = $buildSection((int)$childId);
            if ($childNode !== null) $childNodes[] = $childNode;
        }

        $articleNodes = [];
        foreach (($articlesBySection[$id] ?? []) as $row) {
            $articleNodes[] = $row['data'];
        }

        return [
            'id'       => 's' . $id,
            'kind'     => 'section',
            'name'     => (string)$sections[$id]['name'],
            'type'     => (string)($sectionTypes[$id] ?? 'expense'),
            'sort'     => (int)$sections[$id]['sort'],
            'children' => $childNodes,
            'articles' => $articleNodes,
        ];
    };

    $tree = [];
    foreach ($roots as $rootId) {
        $node = $buildSection((int)$rootId);
        if ($node !== null) $tree[] = $node;
    }

    if ($unsectioned) {
        $articles = [];
        foreach ($unsectioned as $row) $articles[] = $row['data'];
        $tree[] = [
            'id'       => 's-root',
            'kind'     => 'section',
            'name'     => $sections ? 'Без раздела' : 'Все статьи',
            'type'     => 'expense',
            'sort'     => PHP_INT_MAX,
            'children' => [],
            'articles' => $articles,
        ];
    }

    $prune = null;
    $prune = static function (array $nodes) use (&$prune): array {
        $out = [];
        foreach ($nodes as $node) {
            $node['children'] = $prune((array)($node['children'] ?? []));
            if (!empty($node['articles']) || !empty($node['children'])) {
                $out[] = $node;
            }
        }
        return $out;
    };
    $tree = $prune($tree);

    return ['tree' => $tree, 'articles' => $articleMap];
}

/**
 * Справочник статей с кешем. При ошибке возвращает прошлый кеш, если он есть.
 *
 * @return array{ok:bool,tree:array,articles:array,error:string,cached:bool}
 */
function budget_article_tree_get(array &$ctx, array $settings, bool $force = false): array
{
    $articleListId = (int)($settings['article_list_id'] ?? 0);
    if ($articleListId <= 0) {
        return ['ok' => true, 'tree' => [], 'articles' => [], 'error' => '', 'cached' => false];
    }

    $file = budget_article_cache_file();
    $cache = b24_read_json($file);
    $cacheValid = is_array($cache)
        && (int)($cache['iblock_id'] ?? 0) === $articleListId
        && is_array($cache['tree'] ?? null)
        && (int)($cache['ts'] ?? 0) + (int)B24_BUDGET_ARTICLE_CACHE_TTL > time();

    if (!$force && $cacheValid) {
        return [
            'ok'      => true,
            'tree'    => (array)$cache['tree'],
            'articles' => (array)($cache['articles'] ?? []),
            'error'   => '',
            'cached'  => true,
        ];
    }

    $sectionError = '';
    $rawSections = budget_fetch_sections_raw($ctx, $articleListId, $sectionError);
    $elementError = '';
    $rawElements = budget_fetch_article_elements_raw($ctx, $articleListId, $elementError);

    if ($sectionError !== '' || $elementError !== '') {
        $error = trim($sectionError . ($sectionError !== '' && $elementError !== '' ? '; ' : '') . $elementError);
        if (is_array($cache) && (int)($cache['iblock_id'] ?? 0) === $articleListId && is_array($cache['tree'] ?? null)) {
            return [
                'ok'       => true,
                'tree'     => (array)$cache['tree'],
                'articles' => (array)($cache['articles'] ?? []),
                'error'    => $error,
                'cached'   => true,
            ];
        }
        return ['ok' => false, 'tree' => [], 'articles' => [], 'error' => $error, 'cached' => false];
    }

    $built = budget_build_article_tree($rawSections, $rawElements);
    b24_write_json($file, [
        'ts'       => time(),
        'iblock_id' => $articleListId,
        'tree'     => $built['tree'],
        'articles' => $built['articles'],
    ]);

    return [
        'ok'       => true,
        'tree'     => $built['tree'],
        'articles' => $built['articles'],
        'error'    => '',
        'cached'   => false,
    ];
}

/* ==================================================================
 * Планы: чтение, запись, список хранения
 * ================================================================== */

function budget_value_to_string($value): string
{
    if (is_string($value)) return trim($value);
    if (is_int($value) || is_float($value)) return (string)$value;
    if (is_bool($value)) return $value ? '1' : '';
    if (is_array($value)) {
        if (array_key_exists('VALUE', $value)) return budget_value_to_string($value['VALUE']);
        if (array_key_exists('TEXT', $value)) return budget_value_to_string($value['TEXT']);
        $parts = [];
        foreach ($value as $item) {
            $part = budget_value_to_string($item);
            if ($part !== '' && !in_array($part, $parts, true)) $parts[] = $part;
        }
        return implode(', ', $parts);
    }
    return '';
}

function budget_element_property(array $element, string $fieldId): string
{
    if ($fieldId === '') return '';

    $containers = [];
    if (isset($element['FIELDS']) && is_array($element['FIELDS'])) {
        $containers[] = $element['FIELDS'];
        if (isset($element['FIELDS']['PROPERTIES']) && is_array($element['FIELDS']['PROPERTIES'])) {
            $containers[] = $element['FIELDS']['PROPERTIES'];
        }
    }
    if (isset($element['PROPERTIES']) && is_array($element['PROPERTIES'])) {
        $containers[] = $element['PROPERTIES'];
    }
    $containers[] = $element;

    foreach ($containers as $container) {
        if (array_key_exists($fieldId, $container)) {
            return budget_value_to_string($container[$fieldId]);
        }
    }
    return '';
}

function budget_element_standard(array $element, string $key): string
{
    if (array_key_exists($key, $element)) return budget_value_to_string($element[$key]);
    if (isset($element['FIELDS']) && is_array($element['FIELDS']) && array_key_exists($key, $element['FIELDS'])) {
        return budget_value_to_string($element['FIELDS'][$key]);
    }
    return '';
}

function budget_parse_number($value): ?float
{
    if (is_int($value) || is_float($value)) {
        $number = (float)$value;
        return is_finite($number) ? $number : null;
    }
    if (!is_string($value)) return null;

    $text = trim($value);
    if ($text === '') return null;
    $text = str_replace(["\xC2\xA0", "\xE2\x80\xAF", ' '], '', $text);
    $text = str_replace(',', '.', $text);
    if (!preg_match('~^\d+(?:\.\d+)?$~', $text)) return null;
    $number = (float)$text;
    return is_finite($number) ? $number : null;
}

function budget_decode_amounts($raw): array
{
    if (is_array($raw)) {
        $decoded = $raw;
    } else {
        $text = budget_value_to_string($raw);
        if ($text === '') return [];
        $decoded = json_decode($text, true);
        if (!is_array($decoded)) return [];
    }

    $out = [];
    foreach ($decoded as $articleId => $value) {
        $articleId = (string)$articleId;
        if ($articleId === '') continue;
        $number = budget_parse_number($value);
        if ($number === null || $number < 0) continue;
        $out[$articleId] = round($number, 2);
    }
    return $out;
}

function budget_encode_amounts(array $amounts): string
{
    $object = new stdClass();
    foreach ($amounts as $articleId => $value) {
        if (!is_numeric($value)) continue;
        $number = (float)$value;
        if (!is_finite($number) || $number < 0) continue;
        $object->{(string)$articleId} = round($number, 2);
    }
    $json = json_encode($object, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return is_string($json) ? $json : '{}';
}

function budget_decode_user_ids($raw): array
{
    if (is_array($raw)) return b24_ids($raw);
    $text = budget_value_to_string($raw);
    if ($text === '') return [];
    $decoded = json_decode($text, true);
    if (is_array($decoded) || is_int($decoded) || is_numeric($decoded)) {
        return b24_ids($decoded);
    }
    return b24_ids($text);
}

function budget_encode_user_ids(array $ids): string
{
    $json = json_encode(array_values(array_map('intval', b24_ids($ids))), JSON_UNESCAPED_UNICODE);
    return is_string($json) ? $json : '[]';
}

function budget_stage1_status_norm(string $raw): string
{
    return strtolower(trim($raw)) === 'done' ? 'done' : 'draft';
}

function budget_stage2_status_norm(string $raw, string $stage1Status): string
{
    if ($stage1Status !== 'done') return 'not_started';
    $value = strtolower(trim($raw));
    if ($value === 'done') return 'done';
    if ($value === 'draft') return 'draft';
    return 'not_started';
}

/**
 * @return array|null
 */
function budget_plan_from_element(array $element): ?array
{
    $elementId = (int)($element['ID'] ?? 0);
    if ($elementId <= 0) {
        $elementId = (int)budget_element_standard($element, 'ID');
    }
    if ($elementId <= 0) return null;

    $read = static function (string $key) use ($element): string {
        return budget_element_property($element, budget_field_id($key));
    };

    $period = $read('period');
    $planKey = $read('plan_key');
    $objectId = (int)$read('object_list_id');

    if ($planKey === '' && $period !== '' && $objectId > 0) {
        $planKey = $period . '|' . $objectId;
    }
    if (($period === '' || $objectId <= 0) && preg_match('~^(\d{4}-\d{2})\|(\d+)$~', $planKey, $match)) {
        if ($period === '') $period = $match[1];
        if ($objectId <= 0) $objectId = (int)$match[2];
    }
    if ($planKey === '' && $period !== '' && $objectId > 0) {
        $planKey = $period . '|' . $objectId;
    }
    if ($planKey === '' || $period === '' || $objectId <= 0) return null;

    $stage1Status = budget_stage1_status_norm($read('stage1_status'));
    $stage2Status = budget_stage2_status_norm($read('stage2_status'), $stage1Status);
    $objectName = $read('object_name');
    if ($objectName === '') $objectName = 'Объект #' . $objectId;
    $objectKind = $read('object_kind');
    if ($objectKind !== 'admin' && $objectKind !== 'ops') $objectKind = 'ops';

    return [
        'id'          => (string)$elementId,
        'planKey'     => $planKey,
        'period'      => $period,
        'objectId'    => (string)$objectId,
        'objectName'  => $objectName,
        'objectKind'  => $objectKind,
        'step1Users'  => budget_decode_user_ids($read('step1_users')),
        'step2Users'  => budget_decode_user_ids($read('step2_users')),
        'planInitial' => budget_decode_amounts($read('plan_initial')),
        'planFinal'   => budget_decode_amounts($read('plan_final')),
        'fact'        => budget_decode_amounts($read('fact')),
        'stage1Status' => $stage1Status,
        'stage2Status' => $stage2Status,
        'stage1By'    => (int)$read('stage1_by'),
        'stage1At'    => $read('stage1_at'),
        'stage2By'    => (int)$read('stage2_by'),
        'stage2At'    => $read('stage2_at'),
        'version'     => max(0, (int)$read('version')),
        'updatedAt'   => $read('updated_at'),
        'updatedBy'   => (int)$read('updated_by'),
    ];
}

function budget_plan_meta_sync(array $plan, array $object, array $settings, int $monthObjectId): array
{
    $assignment = budget_assignment($settings, $monthObjectId);
    $plan['objectName'] = (string)$object['name'];
    $plan['objectKind'] = (string)$object['kind'];
    $plan['step1Users'] = $assignment['step1'];
    $plan['step2Users'] = $assignment['step2'];
    return $plan;
}

/**
 * Поля элемента списка хранения.
 */
function budget_plan_payload(array $plan): array
{
    $fieldsMap = (array)B24_BUDGET_FIELDS;
    if (empty($fieldsMap)) return [];

    $fields = ['NAME' => (string)($plan['period'] ?? '') . ' | ' . (string)($plan['objectName'] ?? '')];
    $stringMap = [
        'plan_key'       => (string)($plan['planKey'] ?? ''),
        'period'         => (string)($plan['period'] ?? ''),
        'object_list_id' => (string)($plan['objectId'] ?? ''),
        'object_name'    => (string)($plan['objectName'] ?? ''),
        'object_kind'    => (string)($plan['objectKind'] ?? ''),
        'stage1_status'  => (string)($plan['stage1Status'] ?? 'draft'),
        'stage2_status'  => (string)($plan['stage2Status'] ?? 'not_started'),
    ];

    foreach ($stringMap as $key => $value) {
        $fieldId = (string)($fieldsMap[$key] ?? '');
        if ($fieldId !== '') $fields[$fieldId] = $value;
    }

    $jsonMap = [
        'step1_users' => budget_encode_user_ids((array)($plan['step1Users'] ?? [])),
        'step2_users' => budget_encode_user_ids((array)($plan['step2Users'] ?? [])),
        'plan_initial' => budget_encode_amounts((array)($plan['planInitial'] ?? [])),
        'plan_final'   => budget_encode_amounts((array)($plan['planFinal'] ?? [])),
        'fact'         => budget_encode_amounts((array)($plan['fact'] ?? [])),
    ];
    foreach ($jsonMap as $key => $value) {
        $fieldId = (string)($fieldsMap[$key] ?? '');
        if ($fieldId !== '') $fields[$fieldId] = $value;
    }

    foreach (['stage1_by', 'stage2_by'] as $key) {
        $fieldId = (string)($fieldsMap[$key] ?? '');
        if ($fieldId === '') continue;
        $fields[$fieldId] = (string)(int)($plan[$key === 'stage1_by' ? 'stage1By' : 'stage2By'] ?? 0);
    }
    foreach (['stage1_at', 'stage2_at'] as $key) {
        $fieldId = (string)($fieldsMap[$key] ?? '');
        if ($fieldId === '') continue;
        $value = (string)($plan[$key === 'stage1_at' ? 'stage1At' : 'stage2At'] ?? '');
        if ($value !== '') $fields[$fieldId] = $value;
    }

    $fieldId = (string)($fieldsMap['version'] ?? '');
    if ($fieldId !== '') $fields[$fieldId] = (int)($plan['version'] ?? 0);
    $fieldId = (string)($fieldsMap['updated_at'] ?? '');
    if ($fieldId !== '') $fields[$fieldId] = (string)($plan['updatedAt'] ?? date('Y-m-d H:i:s'));
    $fieldId = (string)($fieldsMap['updated_by'] ?? '');
    if ($fieldId !== '') $fields[$fieldId] = (string)(int)($plan['updatedBy'] ?? 0);

    return $fields;
}

function budget_write_plan_element(array &$ctx, array &$plan, string &$error = ''): int
{
    if (!budget_storage_configured()) {
        $error = 'Список хранения не настроен. Администратор должен создать его при установке.';
        return 0;
    }

    $fields = budget_plan_payload($plan);
    if (empty($fields)) {
        $error = 'Не удалось собрать поля списка хранения.';
        return 0;
    }

    $elementId = (int)($plan['id'] ?? 0);
    if ($elementId > 0) {
        $res = budget_api($ctx, 'lists.element.update', [
            'IBLOCK_TYPE_ID' => (string)B24_BUDGET_IBLOCK_TYPE,
            'IBLOCK_ID'      => (int)B24_BUDGET_IBLOCK_ID,
            'ELEMENT_ID'     => $elementId,
            'FIELDS'         => $fields,
        ]);
        if (isset($res['error'])) {
            $error = b24_error_hint($res);
            b24_log('budget lists.element.update: ошибка', [
                'element' => $elementId,
                'error'   => (string)$res['error'],
                'desc'    => b24_clean($res['error_description'] ?? ''),
            ]);
            return 0;
        }
        return $elementId;
    }

    $params = [
        'IBLOCK_TYPE_ID' => (string)B24_BUDGET_IBLOCK_TYPE,
        'IBLOCK_ID'      => (int)B24_BUDGET_IBLOCK_ID,
        'FIELDS'         => $fields,
    ];
    $code = 'budget_' . str_replace('-', '_', (string)($plan['period'] ?? '')) . '_' . (int)($plan['objectId'] ?? 0);
    if ($code !== 'budget__0') $params['ELEMENT_CODE'] = $code;

    $res = budget_api($ctx, 'lists.element.add', $params);
    if (isset($res['error'])) {
        $error = b24_error_hint($res);
        b24_log('budget lists.element.add: ошибка', [
            'error' => (string)$res['error'],
            'desc'  => b24_clean($res['error_description'] ?? ''),
            'key'   => (string)($plan['planKey'] ?? ''),
        ]);
        return 0;
    }

    $newId = (int)($res['result'] ?? 0);
    if ($newId <= 0) {
        $error = 'Список хранения не вернул ID элемента.';
        return 0;
    }
    $plan['id'] = (string)$newId;
    return $newId;
}

function budget_fetch_storage_elements_raw(array &$ctx, array $filter = [], string &$error = ''): array
{
    $error = '';
    $all = [];
    $start = 0;

    for ($page = 0; $page < 200; $page++) {
        $params = [
            'IBLOCK_TYPE_ID' => (string)B24_BUDGET_IBLOCK_TYPE,
            'IBLOCK_ID'      => (int)B24_BUDGET_IBLOCK_ID,
            'start'          => $start,
        ];
        if ($filter) $params['FILTER'] = $filter;

        $res = budget_api($ctx, 'lists.element.get', $params);
        if (isset($res['error'])) {
            $error = b24_error_hint($res);
            b24_log('budget lists.element.get (планы): ошибка', [
                'filter' => $filter,
                'error'  => (string)$res['error'],
                'desc'   => b24_clean($res['error_description'] ?? ''),
            ]);
            return [];
        }

        $batch = budget_result_items($res['result'] ?? []);
        foreach ($batch as $item) {
            if (is_array($item)) $all[] = $item;
        }

        $next = $res['next'] ?? null;
        if (!is_numeric($next) || (int)$next <= $start) break;
        $start = (int)$next;
    }

    return $all;
}

function budget_filter_elements_by_period(array $elements, string $month): array
{
    $out = [];
    foreach ($elements as $element) {
        if (!is_array($element)) continue;
        $plan = budget_plan_from_element($element);
        if ($plan !== null && $plan['period'] === $month) $out[] = $element;
    }
    return $out;
}

function budget_fetch_month_elements(array &$ctx, string $month, string &$error = ''): array
{
    $error = '';
    $filterError = '';
    $fallbackError = '';
    $filtered = budget_fetch_storage_elements_raw($ctx, ['PROPERTY_PERIOD' => $month], $filterError);
    if ($filterError === '') {
        return budget_filter_elements_by_period($filtered, $month);
    }

    b24_log('budget: отбор планов по периоду не сработал, читаем весь список', [
        'month' => $month,
        'error' => $filterError,
    ]);
    $all = budget_fetch_storage_elements_raw($ctx, [], $fallbackError);
    if ($fallbackError !== '') {
        $error = $fallbackError;
        return [];
    }
    return budget_filter_elements_by_period($all, $month);
}

/**
 * @return array<string,array> карта objectId => план
 */
function budget_fetch_month_plans(array &$ctx, string $month, string &$error = ''): array
{
    $error = '';
    $fetchError = '';
    $elements = budget_fetch_month_elements($ctx, $month, $fetchError);
    if ($fetchError !== '') {
        $error = $fetchError;
        return [];
    }

    $plans = [];
    foreach ($elements as $element) {
        $plan = budget_plan_from_element($element);
        if ($plan === null || $plan['period'] !== $month) continue;
        $key = (string)$plan['objectId'];
        if (!isset($plans[$key])) {
            $plans[$key] = $plan;
            continue;
        }
        if ((int)$plan['version'] > (int)$plans[$key]['version']
            || ((int)$plan['version'] === (int)$plans[$key]['version'] && strcmp((string)$plan['updatedAt'], (string)$plans[$key]['updatedAt']) > 0)) {
            $plans[$key] = $plan;
        }
    }
    return $plans;
}

function budget_find_plan_raw_for_update(array &$ctx, string $month, int $objectId, string &$error = ''): ?array
{
    $error = '';
    $key = $month . '|' . $objectId;
    $keyError = '';
    $monthError = '';

    $byKey = budget_fetch_storage_elements_raw($ctx, ['PROPERTY_PLAN_KEY' => $key], $keyError);
    if ($keyError === '') {
        foreach ($byKey as $element) {
            $plan = budget_plan_from_element($element);
            if ($plan !== null && $plan['planKey'] === $key) return $element;
        }
    } else {
        b24_log('budget: отбор плана по ключу не сработал, читаем месяц', [
            'key'   => $key,
            'error' => $keyError,
        ]);
    }

    $monthElements = budget_fetch_month_elements($ctx, $month, $monthError);
    if ($monthError !== '') {
        $error = $monthError;
        return null;
    }
    foreach ($monthElements as $element) {
        $plan = budget_plan_from_element($element);
        if ($plan !== null && $plan['planKey'] === $key) return $element;
    }
    return null;
}

/**
 * Приводит переданные изменения сумм к безопасному виду.
 * Ключи статей должны существовать в текущем справочнике.
 */
function budget_normalize_changes(array $raw, array $articles, string &$error = ''): array
{
    $error = '';
    $allowed = ['initial', 'final', 'fact'];
    $out = [];

    foreach ($raw as $field => $values) {
        if (!in_array((string)$field, $allowed, true)) {
            $error = 'Неизвестное поле плана: ' . (string)$field;
            return [];
        }
        if (!is_array($values)) {
            $error = 'Некорректный формат изменений.';
            return [];
        }
        if (!$values) continue;

        foreach ($values as $articleId => $value) {
            $articleId = (string)$articleId;
            if ($articleId === '' || !isset($articles[$articleId])) {
                $error = 'Статья не найдена в справочнике: ' . $articleId;
                return [];
            }
            if ($value === null || $value === '') {
                $out[(string)$field][$articleId] = null;
                continue;
            }
            $number = budget_parse_number($value);
            if ($number === null || $number < 0) {
                $error = 'Сумма по статье должна быть неотрицательным числом.';
                return [];
            }
            $out[(string)$field][$articleId] = round($number, 2);
        }
    }

    return $out;
}

function budget_merge_amount_changes(array $current, array $changes): array
{
    foreach ($changes as $articleId => $value) {
        $articleId = (string)$articleId;
        if ($value === null) unset($current[$articleId]);
        else $current[$articleId] = (float)$value;
    }
    return $current;
}

function budget_blank_plan(string $month, int $objectId, array $object, array $settings): array
{
    $assignment = budget_assignment($settings, $objectId);
    return [
        'id'           => '',
        'planKey'      => $month . '|' . $objectId,
        'period'       => $month,
        'objectId'     => (string)$objectId,
        'objectName'   => (string)$object['name'],
        'objectKind'   => (string)$object['kind'],
        'step1Users'   => $assignment['step1'],
        'step2Users'   => $assignment['step2'],
        'planInitial'  => [],
        'planFinal'    => [],
        'fact'         => [],
        'stage1Status' => 'draft',
        'stage2Status' => 'not_started',
        'stage1By'     => 0,
        'stage1At'     => '',
        'stage2By'     => 0,
        'stage2At'     => '',
        'version'      => 0,
        'updatedAt'    => '',
        'updatedBy'    => 0,
    ];
}

/**
 * Общая операция изменения плана.
 *
 * $mode: save | complete | reopen
 * $stage: 1 | 2 (для complete и reopen)
 *
 * @return array|null возвращает обновлённый план или null (текст ошибки в $error)
 */
function budget_apply_plan_change(
    array &$ctx,
    int $userId,
    bool $isAdmin,
    array $settings,
    array $objects,
    string $month,
    int $objectId,
    string $mode,
    int $stage,
    array $changes,
    string &$error = ''
): ?array {
    $error = '';
    if (!preg_match('~^\d{4}-\d{2}$~', $month)) {
        $error = 'Некорректный период.';
        return null;
    }
    if (!budget_storage_configured()) {
        $error = 'Список хранения не настроен. Администратор должен создать его при установке.';
        return null;
    }

    $object = budget_object_by_id($objects, $objectId);
    if ($object === null) {
        $error = 'Объект не найден в настройках. Возможно, его список удалён или отключён.';
        return null;
    }

    $canFillStage1 = budget_can_fill_step1($userId, $objectId, $settings, $isAdmin);
    $canFillStage2 = budget_can_fill_step2($userId, $objectId, $settings, $isAdmin);

    $normalized = [];
    if ($changes) {
        $tree = budget_article_tree_get($ctx, $settings, false);
        if (empty($tree['ok']) || empty($tree['articles'])) {
            $error = (string)($tree['error'] ?? 'Справочник статей не настроен или пуст.');
            return null;
        }
        $normalizeError = '';
        $normalized = budget_normalize_changes($changes, (array)$tree['articles'], $normalizeError);
        if ($normalizeError !== '') {
            $error = $normalizeError;
            return null;
        }
    }

    $lockKey = 'plan:' . $month . ':' . $objectId;
    $result = budget_with_lock($lockKey, function () use (
        &$ctx, $userId, $isAdmin, $settings, $object, $objectId, $month, $mode, $stage,
        $normalized, $canFillStage1, $canFillStage2
    ): array {
        $planError = '';
        $raw = budget_find_plan_raw_for_update($ctx, $month, $objectId, $planError);
        if ($planError !== '') {
            return ['ok' => false, 'error' => $planError, 'plan' => null];
        }

        $plan = $raw !== null ? budget_plan_from_element($raw) : null;
        $existing = $plan !== null;
        if ($plan === null) $plan = budget_blank_plan($month, $objectId, $object, $settings);

        $hasInitial = array_key_exists('initial', $normalized);
        $hasFinal = array_key_exists('final', $normalized);
        $hasFact = array_key_exists('fact', $normalized);
        $write = false;

        if ($mode === 'save') {
            if ($hasInitial && ($hasFinal || $hasFact)) {
                return ['ok' => false, 'error' => 'Нельзя одновременно сохранять шаг 1 и шаг 2.', 'plan' => null];
            }
            if (!$hasInitial && !$hasFinal && !$hasFact) {
                if (!$existing) {
                    return ['ok' => false, 'error' => 'Нет данных для сохранения.', 'plan' => null];
                }
                return ['ok' => true, 'error' => '', 'plan' => $plan];
            }
            if ($hasInitial) {
                if ($plan['stage1Status'] === 'done') {
                    return ['ok' => false, 'error' => 'Этап 1 уже завершён. План_Исход зафиксирован.', 'plan' => null];
                }
                if (!$canFillStage1) {
                    return ['ok' => false, 'error' => 'Нет прав на заполнение шага 1 этого объекта.', 'plan' => null];
                }
                $plan['planInitial'] = budget_merge_amount_changes((array)$plan['planInitial'], $normalized['initial']);
            } else {
                if ($plan['stage1Status'] !== 'done') {
                    return ['ok' => false, 'error' => 'Сначала завершите этап 1.', 'plan' => null];
                }
                if ($plan['stage2Status'] === 'done') {
                    return ['ok' => false, 'error' => 'Этап 2 уже завершён. Запросите заполнение заново.', 'plan' => null];
                }
                if (!$canFillStage2) {
                    return ['ok' => false, 'error' => 'Нет прав на заполнение шага 2 этого объекта.', 'plan' => null];
                }
                if ($hasFinal) {
                    $plan['planFinal'] = budget_merge_amount_changes((array)$plan['planFinal'], $normalized['final']);
                }
                if ($hasFact) {
                    $plan['fact'] = budget_merge_amount_changes((array)$plan['fact'], $normalized['fact']);
                }
                if ($plan['stage2Status'] === 'not_started') $plan['stage2Status'] = 'draft';
            }
            $write = true;
        } elseif ($mode === 'complete') {
            if ($stage === 1) {
                if ($hasFinal || $hasFact) {
                    return ['ok' => false, 'error' => 'На первом этапе заполняется только План_Исход.', 'plan' => null];
                }
                if ($plan['stage1Status'] === 'done') {
                    return ['ok' => false, 'error' => 'Этап 1 уже завершён.', 'plan' => null];
                }
                if (!$canFillStage1) {
                    return ['ok' => false, 'error' => 'Нет прав на завершение шага 1 этого объекта.', 'plan' => null];
                }
                if ($hasInitial) {
                    $plan['planInitial'] = budget_merge_amount_changes((array)$plan['planInitial'], $normalized['initial']);
                }
                if (!$plan['planInitial']) {
                    return ['ok' => false, 'error' => 'Заполните хотя бы одну статью План_Исход перед завершением этапа.', 'plan' => null];
                }
                $now = date('Y-m-d H:i:s');
                $plan['stage1Status'] = 'done';
                $plan['stage1By'] = $userId;
                $plan['stage1At'] = $now;
                $plan['stage2Status'] = 'not_started';
                $plan['planFinal'] = $plan['planInitial'];
                $plan['fact'] = [];
                $write = true;
            } elseif ($stage === 2) {
                if ($hasInitial) {
                    return ['ok' => false, 'error' => 'На втором этапе План_Исход не изменяется.', 'plan' => null];
                }
                if ($plan['stage1Status'] !== 'done') {
                    return ['ok' => false, 'error' => 'Сначала завершите этап 1.', 'plan' => null];
                }
                if ($plan['stage2Status'] === 'done') {
                    return ['ok' => false, 'error' => 'Этап 2 уже завершён.', 'plan' => null];
                }
                if (!$canFillStage2) {
                    return ['ok' => false, 'error' => 'Нет прав на завершение шага 2 этого объекта.', 'plan' => null];
                }
                if ($hasFinal) {
                    $plan['planFinal'] = budget_merge_amount_changes((array)$plan['planFinal'], $normalized['final']);
                }
                if ($hasFact) {
                    $plan['fact'] = budget_merge_amount_changes((array)$plan['fact'], $normalized['fact']);
                }
                if (!$plan['planFinal']) {
                    return ['ok' => false, 'error' => 'Заполните хотя бы одну статью План_Конец перед завершением этапа.', 'plan' => null];
                }
                if (!$plan['fact']) {
                    return ['ok' => false, 'error' => 'Заполните хотя бы одну статью Факт перед завершением этапа.', 'plan' => null];
                }
                $plan['stage2Status'] = 'done';
                $plan['stage2By'] = $userId;
                $plan['stage2At'] = date('Y-m-d H:i:s');
                $write = true;
            } else {
                return ['ok' => false, 'error' => 'Неизвестный этап.', 'plan' => null];
            }
        } elseif ($mode === 'reopen') {
            if ($stage !== 2) {
                return ['ok' => false, 'error' => 'Заново можно открыть только этап 2.', 'plan' => null];
            }
            if (!$existing) {
                return ['ok' => false, 'error' => 'План не найден.', 'plan' => null];
            }
            if ($plan['stage2Status'] !== 'done') {
                return ['ok' => false, 'error' => 'Этап 2 ещё не завершён.', 'plan' => null];
            }
            if (!$canFillStage2) {
                return ['ok' => false, 'error' => 'Нет прав на повторное открытие шага 2 этого объекта.', 'plan' => null];
            }
            $plan['stage2Status'] = 'draft';
            $write = true;
        } else {
            return ['ok' => false, 'error' => 'Неизвестное действие.', 'plan' => null];
        }

        if (!$write) {
            return ['ok' => true, 'error' => '', 'plan' => $plan];
        }

        $plan = budget_plan_meta_sync($plan, $object, $settings, $objectId);
        $plan['version'] = (int)($plan['version'] ?? 0) + 1;
        $plan['updatedAt'] = date('Y-m-d H:i:s');
        $plan['updatedBy'] = $userId;

        $writeError = '';
        $elementId = budget_write_plan_element($ctx, $plan, $writeError);
        if ($elementId <= 0) {
            return ['ok' => false, 'error' => $writeError !== '' ? $writeError : 'Не удалось сохранить план в Битрикс24.', 'plan' => null];
        }

        return ['ok' => true, 'error' => '', 'plan' => $plan];
    });

    if ($result === null) {
        $error = 'Не удалось получить блокировку плана. Попробуйте ещё раз.';
        return null;
    }
    if (empty($result['ok'])) {
        $error = (string)($result['error'] ?? 'Ошибка сохранения.');
        return null;
    }
    return $result['plan'];
}

function budget_save_plan_values(
    array &$ctx,
    int $userId,
    bool $isAdmin,
    array $settings,
    array $objects,
    string $month,
    int $objectId,
    array $changes,
    string &$error = ''
): ?array {
    return budget_apply_plan_change($ctx, $userId, $isAdmin, $settings, $objects, $month, $objectId, 'save', 0, $changes, $error);
}

function budget_complete_plan_stage(
    array &$ctx,
    int $userId,
    bool $isAdmin,
    array $settings,
    array $objects,
    string $month,
    int $objectId,
    int $stage,
    array $changes,
    string &$error = ''
): ?array {
    return budget_apply_plan_change($ctx, $userId, $isAdmin, $settings, $objects, $month, $objectId, 'complete', $stage, $changes, $error);
}

function budget_reopen_plan_stage2(
    array &$ctx,
    int $userId,
    bool $isAdmin,
    array $settings,
    array $objects,
    string $month,
    int $objectId,
    string &$error = ''
): ?array {
    return budget_apply_plan_change($ctx, $userId, $isAdmin, $settings, $objects, $month, $objectId, 'reopen', 2, [], $error);
}

/* ==================================================================
 * Данные для интерфейса
 * ================================================================== */

function budget_filter_available_lists_items(array $items): array
{
    $storageId = (int)B24_BUDGET_IBLOCK_ID;
    $out = [];
    foreach ($items as $list) {
        if (!is_array($list)) continue;
        $id = (int)($list['id'] ?? 0);
        if ($id > 0 && $id === $storageId) continue;
        if (strcasecmp((string)($list['code'] ?? ''), (string)B24_BUDGET_LIST_CODE) === 0) continue;
        $out[] = $list;
    }
    return $out;
}

/**
 * Полный набор данных для текущего пользователя и месяца.
 *
 * @return array
 */
function budget_app_data(array &$ctx, int $userId, string $month, bool $force = false): array
{
    if (!preg_match('~^\d{4}-\d{2}$~', $month)) {
        $month = date('Y-m');
    }

    $settings = budget_settings();
    $isAdmin = $userId > 0 && b24_is_admin($userId);
    $users = budget_users($ctx, $force);
    $usersMap = budget_users_map($users);

    $listsResult = budget_lists_all($ctx, $force);
    $baseObjects = budget_build_objects($settings, $listsResult['items']);
    $objects = [];
    $objectMap = [];
    foreach ($baseObjects as $object) {
        $perm = budget_object_permissions($userId, (int)$object['id'], $settings, $isAdmin);
        $object['canFillStage1'] = $perm['canFillStage1'];
        $object['canFillStage2'] = $perm['canFillStage2'];
        $object['canViewPlan'] = $perm['canViewPlan'];
        $objects[] = $object;
        $objectMap[(string)$object['id']] = $object;
    }

    $canViewSummary = budget_can_view_summary($userId, $settings, $isAdmin);

    $planningObjects = [];
    foreach ($objects as $object) {
        if ($isAdmin || !empty($object['canViewPlan'])) $planningObjects[] = $object;
    }
    $summaryObjects = $canViewSummary ? $objects : [];

    $articleListId = (int)($settings['article_list_id'] ?? 0);
    $treeResult = ['ok' => true, 'tree' => [], 'articles' => [], 'error' => '', 'cached' => false];
    if ($articleListId > 0) {
        $treeResult = budget_article_tree_get($ctx, $settings, $force);
    }

    $warnings = [];
    if ($listsResult['error'] !== '') {
        $warnings[] = 'Не удалось обновить перечень списков портала: ' . $listsResult['error'];
    }
    if ($articleListId <= 0) {
        $warnings[] = 'Список статей бюджета не выбран в настройках.';
    } elseif (empty($treeResult['ok'])) {
        $warnings[] = 'Не удалось загрузить справочник статей: ' . (string)($treeResult['error'] ?? 'ошибка');
    } elseif (!empty($treeResult['error'])) {
        $warnings[] = 'Справочник статей загружен из кеша: ' . (string)$treeResult['error'];
    }
    if (!budget_storage_configured()) {
        $warnings[] = 'Список хранения ещё не создан. Администратор может создать его при установке приложения.';
    }

    $availableLists = [];
    if ($isAdmin) {
        $availableLists = budget_filter_available_lists_items($listsResult['items']);
    }

    $plans = [];
    $planError = '';
    if (budget_storage_configured()) {
        $allPlans = budget_fetch_month_plans($ctx, $month, $planError);
        if ($planError !== '') {
            $warnings[] = 'Не удалось прочитать планы за месяц: ' . $planError;
        }

        $allowed = [];
        foreach ($planningObjects as $object) $allowed[(string)$object['id']] = true;
        foreach ($summaryObjects as $object) $allowed[(string)$object['id']] = true;

        foreach ($allPlans as $objectId => $plan) {
            $objectKey = (string)$objectId;
            if (!isset($allowed[$objectKey])) continue;
            if (isset($objectMap[$objectKey])) {
                $plan['objectName'] = (string)$objectMap[$objectKey]['name'];
                $plan['objectKind'] = (string)$objectMap[$objectKey]['kind'];
            }
            $plans[$objectKey] = $plan;
        }
    }

    $settingsPayload = null;
    if ($isAdmin) {
        $assignmentsPayload = [];
        foreach ((array)$settings['object_assignments'] as $objectId => $row) {
            if (!is_array($row)) continue;
            $assignmentsPayload[(string)$objectId] = [
                'step1' => b24_ids($row['step1'] ?? []),
                'step2' => b24_ids($row['step2'] ?? []),
                'blockDefaultStep2' => !empty($row['block_default_step2']),
            ];
        }
        $settingsPayload = [
            'adminObjectLists'  => $settings['admin_object_lists'],
            'opsObjectLists'    => $settings['ops_object_lists'],
            'articleListId'     => (int)$settings['article_list_id'],
            'defaultStep2Users' => $settings['default_step2_users'],
            'summaryViewers'    => $settings['summary_viewers'],
            'objectAssignments' => $assignmentsPayload,
        ];
    }

    $meName = isset($usersMap[$userId]['name']) ? (string)$usersMap[$userId]['name'] : 'Сотрудник #' . $userId;

    return [
        'appTitle'           => (string)B24_BUDGET_APP_TITLE,
        'adminIds'           => b24_ids(B24_ADMIN_IDS),
        'month'              => $month,
        'me'                 => [
            'id'       => $userId,
            'name'     => $meName,
            'position' => (string)($usersMap[$userId]['position'] ?? ''),
            'isAdmin'  => $isAdmin,
        ],
        'users'              => $users,
        'defaultStep2Users'  => $settings['default_step2_users'],
        'planningObjects'    => $planningObjects,
        'summaryObjects'     => $summaryObjects,
        'allObjects'         => $isAdmin ? $objects : [],
        'articleTree'        => $treeResult['tree'],
        'plans'              => $plans,
        'settings'           => $settingsPayload,
        'availableLists'     => $availableLists,
        'storage'            => [
            'configured' => budget_storage_configured(),
            'iblockId'   => (int)B24_BUDGET_IBLOCK_ID,
            'listName'   => (string)B24_BUDGET_LIST_NAME,
        ],
        'flags'              => [
            'isAdmin'          => $isAdmin,
            'canViewSummary'   => $canViewSummary,
            'hasArticleList'   => $articleListId > 0,
            'hasArticleTree'   => !empty($treeResult['tree']),
            'hasSources'       => count($objects) > 0,
            'canPlan'          => count($planningObjects) > 0,
        ],
        'warnings'           => array_values(array_unique($warnings)),
    ];
}
