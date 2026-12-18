param(
    [ValidateSet('Test', 'Start', 'Stop', 'Token')]
    [string]$Action = 'Test',
    [ValidateSet('board-owner', 'board-member', 'board-outsider')]
    [string]$Login = 'board-owner',
    [string]$BrowserChannel,
    [string]$ArtifactPath,
    [ValidateSet('Board', 'Placement', 'Order', 'Lookup', 'Subtasks', 'Relations', 'Completion', 'Fields')]
    [string]$Stand = 'Board'
)

$ErrorActionPreference = 'Stop'
$isTest = $Action -eq 'Test'
$standPrefix = switch ($Stand) {
    'Relations' { 'stasis-relations' }
    'Completion' { 'stasis-completion' }
    'Fields' { 'stasis-fields' }
    'Subtasks' { 'stasis-subtasks' }
    'Lookup' { 'stasis-lookup' }
    'Order' { 'stasis-order' }
    'Placement' { 'stasis-placement' }
    'Board' { 'stasis-board' }
}
$reviewPort = switch ($Stand) {
    'Relations' { '8097' }
    'Completion' { '8098' }
    'Fields' { '8099' }
    'Subtasks' { '8096' }
    'Lookup' { '8091' }
    'Order' { '8090' }
    'Placement' { '8089' }
    'Board' { '8088' }
}
$project = if ($isTest) { "$standPrefix-e2e-" + [guid]::NewGuid().ToString('N').Substring(0, 8) } else { "$standPrefix-review" }
$password = 'stasis-board-demo'
$variables = @{
    COMPOSE_PROFILES = $null
    POSTGRES_DB = 'stasis_board'
    POSTGRES_USER = 'stasis_board'
    POSTGRES_PASSWORD = 'stasis-board-postgres'
    STASIS_BOARD_PORT = if ($isTest) { '0' } else { $reviewPort }
    STASIS_E2E_URL = $null
    STASIS_E2E_TOKEN = $null
    STASIS_E2E_MEMBER_TOKEN = $null
    STASIS_E2E_OUTSIDER_TOKEN = $null
    STASIS_E2E_COMPOSE_ARGS = $null
    STASIS_E2E_PASSWORD = $password
    STASIS_BROWSER_CHANNEL = $BrowserChannel
    STASIS_ACCESS_ARTIFACTS = $(if ($ArtifactPath) { $ArtifactPath } else { $env:STASIS_ACCESS_ARTIFACTS })
    STASIS_SMTP_DSN = ''
    STASIS_MAIL_FROM = ''
    STASIS_PUBLIC_URL = ''
}
$overlay = if ($isTest) { 'compose.mvp-stand.yaml' } else { 'compose.board-stand.yaml' }
$composeArgs = @('-p', $project, '--env-file', '.env.example', '-f', 'compose.yaml', '-f', $overlay)

function Invoke-StandCompose {
    & docker compose @composeArgs @args
    if ($LASTEXITCODE -ne 0) {
        throw 'Docker Compose failed for the temporary stand.'
    }
}

function Set-StandVariable($name, $value) {
    if ($null -eq $value) {
        [Environment]::SetEnvironmentVariable($name, [NullString]::Value, 'Process')
        return
    }
    [Environment]::SetEnvironmentVariable($name, $value, 'Process')
}

function Initialize-LookupReview($address) {
    $api = "http://$address/api"
    $token = (Invoke-StandCompose exec -T backend php bin/console stasis:token:issue board-owner --no-interaction).Trim()
    $headers = @{ Authorization = "Bearer $token" }

    function New-DemoResource($path, $fields) {
        Invoke-RestMethod -Uri "$api/$path" -Headers $headers -Method Post `
            -ContentType 'application/json; charset=utf-8' -Body (ConvertTo-Json -InputObject $fields -Compress)
    }

    $source = (New-DemoResource 'projects' @{ name = 'Системный анализ'; code = 'SA' }).id
    $target = (New-DemoResource 'projects' @{ name = 'UX-исследования'; code = 'UX' }).id
    $uncoded = (New-DemoResource 'projects' @{ name = 'Проект без кода' }).id
    $sourceColumn = (Invoke-RestMethod -Uri "$api/projects/$source/board" -Headers $headers).sections[0].id
    $targetColumn = (Invoke-RestMethod -Uri "$api/projects/$target/board" -Headers $headers).sections[1].id
    $uncodedColumn = (Invoke-RestMethod -Uri "$api/projects/$uncoded/board" -Headers $headers).sections[0].id

    # This PostgreSQL container starts empty. Use task 13 for the documented acceptance scenario.
    Invoke-StandCompose exec -T postgres psql -U stasis_board -d stasis_board -v ON_ERROR_STOP=1 `
        -c "SELECT setval(pg_get_serial_sequence('task', 'id'), 12)" | Out-Null
    $task = New-DemoResource "projects/$source/tasks" @{
        sectionId = $sourceColumn
        name = 'Согласовать общий сценарий'
        description = 'Сверить шаги и ожидаемый результат на обеих досках.'
    }
    New-DemoResource "projects/$source/tasks/$($task.id)/placements" @{ targetProjectId = $target; sectionId = $targetColumn } | Out-Null
    New-DemoResource "projects/$source/members" @{ login = 'board-member' } | Out-Null
    New-DemoResource "projects/$uncoded/tasks" @{ sectionId = $uncodedColumn; name = 'Задача без ключа' } | Out-Null
    Invoke-StandCompose exec -T backend php bin/console stasis:token:revoke board-owner --no-interaction | Out-Null
}

$previous = @{}
Push-Location (Join-Path $PSScriptRoot '..')
try {
    foreach ($name in $variables.Keys) {
        $previous[$name] = [Environment]::GetEnvironmentVariable($name, 'Process')
        Set-StandVariable $name $variables[$name]
    }

    if ($Action -eq 'Stop') {
        Invoke-StandCompose down
        return
    }
    if ($Action -eq 'Token') {
        Invoke-StandCompose exec -T backend php bin/console stasis:token:issue $Login --no-interaction
        return
    }
    if (!$isTest -and (Invoke-StandCompose ps --all --quiet)) {
        throw "The review stand already exists at http://127.0.0.1:${reviewPort}/. Use -Action Stop for the same stand before a fresh start."
    }

    try {
        Invoke-StandCompose up --build --detach --wait
        Invoke-StandCompose exec -T backend php bin/console doctrine:migrations:migrate --no-interaction
        foreach ($account in @('board-owner', 'board-member', 'board-outsider')) {
            @($password, $password) | & docker compose @composeArgs exec -T backend php bin/console stasis:user:create $account | Out-Null
            if ($LASTEXITCODE -ne 0) {
                throw "Could not create test account $account."
            }
        }
        $address = (Invoke-StandCompose port frontend 80).Trim()
        if (!$isTest) {
            if ($Stand -eq 'Lookup') {
                Initialize-LookupReview $address
            }
            Write-Output "Review stand: http://$address/"
            return
        }

        $env:STASIS_E2E_URL = "http://$address/"
        $env:STASIS_E2E_TOKEN = (Invoke-StandCompose exec -T backend php bin/console stasis:token:issue board-owner --no-interaction).Trim()
        $env:STASIS_E2E_MEMBER_TOKEN = (Invoke-StandCompose exec -T backend php bin/console stasis:token:issue board-member --no-interaction).Trim()
        $env:STASIS_E2E_OUTSIDER_TOKEN = (Invoke-StandCompose exec -T backend php bin/console stasis:token:issue board-outsider --no-interaction).Trim()
        if (@($env:STASIS_E2E_TOKEN, $env:STASIS_E2E_MEMBER_TOKEN, $env:STASIS_E2E_OUTSIDER_TOKEN).Where({ $_ -notmatch '^[0-9a-f]{64}$' }).Count -ne 0) {
            throw 'The test account token could not be issued.'
        }
        $env:STASIS_E2E_COMPOSE_ARGS = ConvertTo-Json -InputObject $composeArgs -Compress
        $playwright = @()
        if ($Stand -eq 'Subtasks') { $playwright = @('--', 'subtasks.e2e.ts', '--workers=1') }
        if ($Stand -eq 'Relations') { $playwright = @('--', 'relations.e2e.ts', '--workers=1') }
        if ($Stand -eq 'Completion') { $playwright = @('--', 'completion.e2e.ts', '--workers=1') }
        if ($Stand -eq 'Fields') { $playwright = @('--', 'task-fields.e2e.ts', '--workers=1') }
        & npm --prefix frontend run test:e2e @playwright
        if ($LASTEXITCODE -ne 0) {
            throw 'The board end-to-end test failed.'
        }
    } finally {
        if ($isTest) {
            $owned = docker network ls --filter "label=com.docker.compose.project=$project" --format '{{.Name}}'
            if ($LASTEXITCODE -ne 0 -or @($owned | Where-Object { $_ -notlike ($project + '_*') }).Count -ne 0) {
                throw 'Could not verify the temporary Compose project before cleanup.'
            }
            Invoke-StandCompose down --volumes --rmi local
        }
    }
} finally {
    foreach ($name in $previous.Keys) {
        Set-StandVariable $name $previous[$name]
    }
    Pop-Location
}
