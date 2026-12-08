<?php

declare(strict_types=1);

$token = getenv('STASIS_DEMO_TOKEN');
if (false === $token || 1 !== preg_match('/^[0-9a-f]{64}$/D', $token)) {
    throw new RuntimeException('Expected an isolated demo token.');
}

function demoRequest(string $method, string $path, string $token, ?array $payload = null): array
{
    $context = stream_context_create(['http' => [
        'method' => $method,
        'header' => "Authorization: Bearer $token\r\nContent-Type: application/json",
        'content' => null === $payload ? '' : json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        'timeout' => 10,
        'ignore_errors' => true,
    ]]);
    $reply = file_get_contents('http://127.0.0.1/api'.$path, false, $context);
    $status = http_get_last_response_headers()[0] ?? '';
    if (false === $reply || 1 !== preg_match('/^HTTP\/\S+ 2\d\d /', $status)) {
        throw new RuntimeException("$method $path failed ($status): $reply");
    }

    return json_decode($reply, true, flags: JSON_THROW_ON_ERROR);
}

$group = demoRequest('POST', '/project-sections', $token, ['name' => 'Демонстрационные проекты']);
$first = demoRequest('POST', '/projects', $token, [
    'name' => 'Системный анализ', 'code' => 'SA', 'projectSectionId' => $group['id'],
])['id'];
$second = demoRequest('POST', '/projects', $token, ['name' => 'UX-исследования', 'code' => 'UX'])['id'];
if ([1, 2] !== [$first, $second]) {
    throw new RuntimeException('Expected fresh project IDs 1 and 2.');
}

$visibleHistory = 'first' === getenv('STASIS_DEMO_MEMBER_SCOPE');
$memberProjects = $visibleHistory ? [$first] : [$first, $second];
foreach ($memberProjects as $project) {
    demoRequest('POST', "/projects/$project/members", $token, ['login' => 'history-member']);
}
$columns = array_column(demoRequest('GET', "/projects/$first/board", $token)['sections'], 'id');
$otherColumns = demoRequest('GET', "/projects/$second/board", $token)['sections'];
foreach (['Исследование', 'Сценарии', 'Прототип', 'Ревью', 'Проверка', 'Выпуск', 'Наблюдение'] as $name) {
    $columns[] = demoRequest('POST', "/projects/$first/sections", $token, ['name' => $name])['id'];
}
for ($index = 0; $index < 12; ++$index) {
    $number = $index + 1;
    demoRequest('POST', "/projects/$first/tasks", $token, [
        'sectionId' => $columns[$index % count($columns)],
        'name' => "Демонстрационная карточка $number",
        'description' => 'Карточка для проверки прокрутки, панели и перетаскивания.',
    ]);
}
$shared = demoRequest('POST', "/projects/$first/tasks", $token, [
    'sectionId' => $columns[0],
    'name' => 'Согласовать общий сценарий',
    'description' => 'Сверить шаги и ожидаемый результат на обеих досках.',
])['id'];
if (13 !== $shared) {
    throw new RuntimeException('Expected shared task 13.');
}
demoRequest('POST', "/projects/$first/tasks/$shared/placements", $token, [
    'targetProjectId' => $second, 'sectionId' => $otherColumns[1]['id'],
]);
if ($visibleHistory) {
    demoRequest('PATCH', "/projects/$first/tasks/$shared", $token, [
        'name' => 'Согласовать сценарий проверки постоянной ссылки на обеих досках',
    ]);
    demoRequest('PATCH', "/projects/$second/tasks/$shared/placement", $token, [
        'sectionId' => $otherColumns[2]['id'],
    ]);
}
demoRequest('POST', "/tasks/$shared/comments", $token, ['text' => 'Это обсуждение видно с обеих досок.']);

echo "Seeded projects 1 and 2, shared task 13 and 10 columns on project 1.\n";
