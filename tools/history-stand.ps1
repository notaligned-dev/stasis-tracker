param(
    [ValidateSet('Prepare', 'Start', 'Frontend', 'History', 'Token', 'Stop')]
    [string]$Action = 'Start',
    [ValidateSet('history-owner', 'history-member')]
    [string]$Login = 'history-member',
    [ValidateRange(1, 2147483647)]
    [int]$TaskId = 13,
    [switch]$VisibleHistory
)

$ErrorActionPreference = 'Stop'
$project = if ($VisibleHistory) { 'stasis-visible-history-review' } else { 'stasis-history-review' }
$composeArgs = @('-p', $project, '--env-file', '.env.example', '-f', 'compose.yaml', '-f', 'compose.history-stand.yaml')
$demoPassword = if ($VisibleHistory) { 'stasis-visible-history-demo' } else { 'stasis-history-demo' }
$port = if ($VisibleHistory) { 8095 } else { 8094 }
$variables = @{
    COMPOSE_PROFILES = ''
    POSTGRES_DB = 'stasis_history'
    POSTGRES_USER = 'stasis_history'
    POSTGRES_PASSWORD = 'stasis-history-postgres'
    STASIS_HISTORY_PORT = '8094'
    STASIS_DEMO_MEMBER_SCOPE = 'both'
}
if ($VisibleHistory) {
    $variables.POSTGRES_DB = 'stasis_visible_history'
    $variables.POSTGRES_USER = 'stasis_visible_history'
    $variables.POSTGRES_PASSWORD = 'stasis-visible-history-postgres'
    $variables.STASIS_HISTORY_PORT = '8095'
    $variables.STASIS_HISTORY_SUBNET = '10.77.95.0/28'
    $variables.STASIS_DEMO_MEMBER_SCOPE = 'first'
}
$previous = @{}

function Invoke-HistoryCompose {
    $input | & docker compose @composeArgs @args
    if ($LASTEXITCODE -ne 0) {
        throw "Docker Compose failed for $project ($LASTEXITCODE)."
    }
}

function Set-HistoryVariable([string]$Name, $Value) {
    if ($null -eq $Value) {
        $Value = [NullString]::Value
    }
    [Environment]::SetEnvironmentVariable($Name, $Value, 'Process')
}

function Invoke-HistorySql([string]$Sql) {
    Invoke-HistoryCompose exec -T postgres psql -X -U $variables.POSTGRES_USER -d $variables.POSTGRES_DB -Aqt -v ON_ERROR_STOP=1 -c $Sql
}

function Test-HistorySeed {
    (Invoke-HistorySql 'SELECT EXISTS (SELECT 1 FROM task_comment WHERE task_id = 13 AND author_id = 1)') -eq 't'
}

function Initialize-HistoryDemo {
    if (Test-HistorySeed) {
        return
    }
    if ((Invoke-HistorySql 'SELECT count(*) FROM app_user') -ne '0') {
        throw 'Expected an empty demo database. This instance has no completed seed.'
    }
    $accounts = @('history-owner', 'history-member')
    if ($VisibleHistory) {
        $accounts += 'history-outsider'
    }
    foreach ($account in $accounts) {
        @($demoPassword, $demoPassword) | Invoke-HistoryCompose exec -T backend php bin/console stasis:user:create $account | Out-Null
    }
    $priorToken = [Environment]::GetEnvironmentVariable('STASIS_DEMO_TOKEN', 'Process')
    try {
        $env:STASIS_DEMO_TOKEN = (Invoke-HistoryCompose exec -T backend php bin/console stasis:token:issue history-owner --no-interaction).Trim()
        Get-Content -Raw -Encoding UTF8 (Join-Path $PSScriptRoot 'history-stand-seed.php') |
            Invoke-HistoryCompose exec -T -e STASIS_DEMO_TOKEN -e STASIS_DEMO_MEMBER_SCOPE backend php
    } finally {
        Set-HistoryVariable 'STASIS_DEMO_TOKEN' $priorToken
        Invoke-HistoryCompose exec -T backend php bin/console stasis:token:revoke history-owner --no-interaction | Out-Null
    }
}

function Initialize-VisibleEmptyHistory {
    $sql = @'
WITH legacy_task AS (
    INSERT INTO task (name, description)
    SELECT 'Задача до появления журнала', 'У задачи есть размещение и пустая история.'
    WHERE NOT EXISTS (SELECT 1 FROM task WHERE id = 14)
    RETURNING id
)
INSERT INTO task_placement (project_id, section_id, task_id, position)
SELECT 1, column_id, legacy_task.id,
    COALESCE((SELECT max(position) + 1 FROM task_placement WHERE project_id = 1 AND section_id = column_id), 0)
FROM legacy_task CROSS JOIN LATERAL (
    SELECT id AS column_id FROM board_section WHERE project_id = 1 ORDER BY position, id LIMIT 1
) first_column;
'@
    Invoke-HistorySql $sql | Out-Null
}

Push-Location (Join-Path $PSScriptRoot '..')
try {
    $OutputEncoding = [System.Text.UTF8Encoding]::new($false)
    foreach ($name in $variables.Keys) {
        $previous[$name] = [Environment]::GetEnvironmentVariable($name, 'Process')
        Set-HistoryVariable $name $variables[$name]
    }

    switch ($Action) {
        'History' {
            $sql = @'
SELECT h.id, h.task_id, h.created_at, h.author_id, u.login AS author, h.operation,
       h.project_id, h.old_values, h.new_values
FROM task_history AS h LEFT JOIN app_user AS u ON u.id = h.author_id
WHERE h.task_id = {0} ORDER BY h.id;
'@ -f $TaskId
            Invoke-HistoryCompose exec -T postgres psql -X -U $variables.POSTGRES_USER -d $variables.POSTGRES_DB -P pager=off -v ON_ERROR_STOP=1 -c $sql
        }
        'Token' {
            Invoke-HistoryCompose exec -T backend php bin/console stasis:token:issue $Login --no-interaction
        }
        'Stop' {
            Invoke-HistoryCompose down
        }
        default {
            if ($Action -ne 'Frontend') {
                Invoke-HistoryCompose up --build --detach --wait backend
                Invoke-HistoryCompose exec -T backend php bin/console doctrine:migrations:migrate --no-interaction
                Initialize-HistoryDemo
                if ($VisibleHistory) { Initialize-VisibleEmptyHistory }
            }
            if ($Action -ne 'Prepare') {
                if (!(Test-HistorySeed)) {
                    throw 'Run Prepare before building the frontend.'
                }
                Invoke-HistoryCompose up --build --detach --wait --no-deps frontend
                Write-Output "Review stand: http://127.0.0.1:$port/projects/1/board"
            }
        }
    }
} finally {
    foreach ($name in $previous.Keys) {
        Set-HistoryVariable $name $previous[$name]
    }
    Pop-Location
}
