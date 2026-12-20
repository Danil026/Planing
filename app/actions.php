<?php
/**
 * actions.php — AJAX-обработчики приложения «Планирование бюджета».
 *
 * Каждый запрос несёт page_token — случайный ключ страницы, по которому
 * сервер находит токены открывшего сотрудника. Все права проверяются
 * заново на сервере.
 */

declare(strict_types=1);

if (!defined('B24_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

function budget_action_ctx(): array
{
    $token = (string)($_POST['page_token'] ?? '');
    $ctx = b24_page_ctx($token);
    if ($ctx === null) {
        b24_json(['error' => 'Сессия приложения истекла. Закройте и снова откройте приложение из Битрикс24.'], 401);
    }
    return $ctx;
}

function budget_action_json_field(string $name, $default = [])
{
    if (!array_key_exists($name, $_POST)) return $default;
    $raw = $_POST[$name];
    if (is_array($raw)) return $raw;
    $raw = (string)$raw;
    if ($raw === '') return $default;
    $decoded = json_decode($raw, true);
    return $decoded === null ? $default : $decoded;
}

function budget_action_month(): string
{
    $month = trim((string)($_POST['month'] ?? ''));
    if (!preg_match('~^\d{4}-\d{2}$~', $month)) {
        b24_json(['error' => 'Некорректный период.'], 422);
    }
    return $month;
}

/**
 * @return array{settings:array,objects:array}
 */
function budget_action_plan_context(array &$ctx): array
{
    $settings = budget_settings();
    $lists = budget_lists_all($ctx, false);
    return [
        'settings' => $settings,
        'objects'  => budget_build_objects($settings, $lists['items']),
    ];
}

function budget_action_app_data(): void
{
    $ctx = budget_action_ctx();
    $userId = (int)($ctx['user_id'] ?? 0);
    if ($userId <= 0) {
        b24_json(['error' => 'Сессия приложения истекла. Переоткройте приложение.'], 401);
    }

    $month = trim((string)($_POST['month'] ?? ''));
    if (!preg_match('~^\d{4}-\d{2}$~', $month)) $month = date('Y-m');
    $force = !empty($_POST['force']);

    $app = budget_app_data($ctx, $userId, $month, $force);
    b24_json(['app' => $app]);
}

function budget_action_save_settings(): void
{
    $ctx = budget_action_ctx();
    $userId = (int)($ctx['user_id'] ?? 0);
    if (!b24_is_admin($userId)) {
        b24_json(['error' => 'Настройки доступны только администраторам приложения.'], 403);
    }

    $existing = budget_settings();

    $adminLists = b24_ids(budget_action_json_field('admin_object_lists', []));
    $opsLists = b24_ids(budget_action_json_field('ops_object_lists', []));
    $articleListId = max(0, (int)($_POST['article_list_id'] ?? 0));

    $overlap = array_values(array_intersect($adminLists, $opsLists));
    if ($overlap) {
        b24_json(['error' => 'Один и тот же список нельзя одновременно выбрать административным и операционным объектом.'], 422);
    }

    $settings = $existing;
    $settings['admin_object_lists'] = $adminLists;
    $settings['ops_object_lists'] = $opsLists;
    $settings['article_list_id'] = $articleListId;
    $settings['default_step2_users'] = b24_ids(budget_action_json_field('default_step2_users', []));
    $settings['summary_viewers'] = b24_ids(budget_action_json_field('summary_viewers', []));

    $assignmentsInput = budget_action_json_field('assignments', []);
    $assignments = $existing['object_assignments'];
    if (is_array($assignmentsInput)) {
        foreach ($assignmentsInput as $objectId => $row) {
            $objectId = (int)$objectId;
            if ($objectId <= 0 || !is_array($row)) continue;
            $assignments[(string)$objectId] = [
                'step1' => b24_ids($row['step1'] ?? []),
                'step2' => b24_ids($row['step2'] ?? []),
                'block_default_step2' => !empty($row['block_default_step2']) || !empty($row['blockDefaultStep2']),
            ];
        }
    }
    $settings['object_assignments'] = $assignments;

    if (!budget_save_settings($settings)) {
        b24_json(['error' => 'Не удалось сохранить настройки. Проверьте права на папку storage.'], 500);
    }

    // После сохранения источников принудительно обновляем списки, статьи и планы.
    $month = trim((string)($_POST['month'] ?? ''));
    if (!preg_match('~^\d{4}-\d{2}$~', $month)) $month = date('Y-m');
    $app = budget_app_data($ctx, $userId, $month, true);

    b24_json(['success' => true, 'app' => $app]);
}

function budget_action_setup_storage(): void
{
    $ctx = budget_action_ctx();
    $userId = (int)($ctx['user_id'] ?? 0);
    if (!b24_is_admin($userId)) {
        b24_json(['error' => 'Создавать список хранения может только администратор приложения.'], 403);
    }

    $service = b24_service_ctx();
    if ($service !== null) {
        $result = budget_storage_ensure($service);
        b24_save_service_ctx($service);
    } else {
        $result = budget_storage_ensure($ctx);
    }

    if (empty($result['ok'])) {
        $errors = (array)($result['errors'] ?? []);
        b24_json(['error' => $errors ? implode('; ', $errors) : 'Не удалось создать список хранения.'], 422);
    }

    b24_json([
        'success'   => true,
        'iblock_id' => (int)($result['iblock_id'] ?? 0),
        'created'   => !empty($result['created']),
        'reload'    => true,
    ]);
}

function budget_action_save_plan(): void
{
    $ctx = budget_action_ctx();
    $userId = (int)($ctx['user_id'] ?? 0);
    if ($userId <= 0) {
        b24_json(['error' => 'Сессия приложения истекла. Переоткройте приложение.'], 401);
    }

    $month = budget_action_month();
    $objectId = (int)($_POST['object_id'] ?? 0);
    if ($objectId <= 0) b24_json(['error' => 'Не выбран объект.'], 422);

    $values = budget_action_json_field('values', []);
    if (!is_array($values)) $values = [];

    $context = budget_action_plan_context($ctx);
    $isAdmin = b24_is_admin($userId);
    $error = '';
    $plan = budget_save_plan_values(
        $ctx,
        $userId,
        $isAdmin,
        $context['settings'],
        $context['objects'],
        $month,
        $objectId,
        $values,
        $error
    );

    if ($plan === null) {
        b24_json(['error' => $error !== '' ? $error : 'Не удалось сохранить значения.'], 422);
    }

    b24_json(['success' => true, 'plan' => $plan]);
}

function budget_action_complete_stage(): void
{
    $ctx = budget_action_ctx();
    $userId = (int)($ctx['user_id'] ?? 0);
    if ($userId <= 0) {
        b24_json(['error' => 'Сессия приложения истекла. Переоткройте приложение.'], 401);
    }

    $month = budget_action_month();
    $objectId = (int)($_POST['object_id'] ?? 0);
    $stage = (int)($_POST['stage'] ?? 0);
    if ($objectId <= 0) b24_json(['error' => 'Не выбран объект.'], 422);
    if ($stage !== 1 && $stage !== 2) b24_json(['error' => 'Неизвестный этап.'], 422);

    $values = budget_action_json_field('values', []);
    if (!is_array($values)) $values = [];

    $context = budget_action_plan_context($ctx);
    $isAdmin = b24_is_admin($userId);
    $error = '';
    $plan = budget_complete_plan_stage(
        $ctx,
        $userId,
        $isAdmin,
        $context['settings'],
        $context['objects'],
        $month,
        $objectId,
        $stage,
        $values,
        $error
    );

    if ($plan === null) {
        b24_json(['error' => $error !== '' ? $error : 'Не удалось завершить этап.'], 422);
    }

    b24_json(['success' => true, 'plan' => $plan]);
}

function budget_action_reopen_stage2(): void
{
    $ctx = budget_action_ctx();
    $userId = (int)($ctx['user_id'] ?? 0);
    if ($userId <= 0) {
        b24_json(['error' => 'Сессия приложения истекла. Переоткройте приложение.'], 401);
    }

    $month = budget_action_month();
    $objectId = (int)($_POST['object_id'] ?? 0);
    if ($objectId <= 0) b24_json(['error' => 'Не выбран объект.'], 422);

    $context = budget_action_plan_context($ctx);
    $isAdmin = b24_is_admin($userId);
    $error = '';
    $plan = budget_reopen_plan_stage2(
        $ctx,
        $userId,
        $isAdmin,
        $context['settings'],
        $context['objects'],
        $month,
        $objectId,
        $error
    );

    if ($plan === null) {
        b24_json(['error' => $error !== '' ? $error : 'Не удалось открыть этап 2 заново.'], 422);
    }

    b24_json(['success' => true, 'plan' => $plan]);
}
