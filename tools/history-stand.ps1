param(
    [ValidateSet('Prepare', 'Start', 'Frontend', 'History', 'Token', 'Stop')]
    [string]$Action = 'Start',
    [ValidateSet('history-owner', 'history-member')]
    [string]$Login = 'history-member',
    [ValidateRange(1, 2147483647)]
    [int]$TaskId = 13
)

$ErrorActionPreference = 'Stop'
$composeArgs = @('-p', 'stasis-history-review', '--env-file', '.env.example', '-f', 'compose.yaml', '-f', 'compose.history-stand.yaml')
$demoPassword = 'stasis-history-demo'
$variables = @{
    COMPOSE_PROFILES = ''
    POSTGRES_DB = 'stasis_history'
    POSTGRES_USER = 'stasis_history'
    POSTGRES_PASSWORD = 'stasis-history-postgres'
}
$previous = @{}

function Invoke-HistoryCompose {
    $input | & docker compose @composeArgs @args
    if ($LASTEXITCODE -ne 0) {
        throw "Docker Compose failed for stasis-history-review ($LASTEXITCODE)."
    }
}

function Set-HistoryVariable([string]$Name, $Value) {
    if ($null -eq $Value) {
        $Value = [NullString]::Value
    }
    [Environment]::SetEnvironmentVariable($Name, $Value, 'Process')
}

function Invoke-HistorySql([string]$Sql) {
    Invoke-HistoryCompose exec -T postgres psql -X -U stasis_history -d stasis_history -Aqt -v ON_ERROR_STOP=1 -c $Sql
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
    foreach ($account in @('history-owner', 'history-member')) {
        @($demoPassword, $demoPassword) | Invoke-HistoryCompose exec -T backend php bin/console stasis:user:create $account | Out-Null
    }
    $priorToken = [Environment]::GetEnvironmentVariable('STASIS_DEMO_TOKEN', 'Process')
    try {
        $env:STASIS_DEMO_TOKEN = (Invoke-HistoryCompose exec -T backend php bin/console stasis:token:issue history-owner --no-interaction).Trim()
        Get-Content -Raw -Encoding UTF8 (Join-Path $PSScriptRoot 'history-stand-seed.php') |
            Invoke-HistoryCompose exec -T -e STASIS_DEMO_TOKEN backend php
    } finally {
        Set-HistoryVariable 'STASIS_DEMO_TOKEN' $priorToken
        Invoke-HistoryCompose exec -T backend php bin/console stasis:token:revoke history-owner --no-interaction | Out-Null
    }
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
            Invoke-HistoryCompose exec -T postgres psql -X -U stasis_history -d stasis_history -P pager=off -v ON_ERROR_STOP=1 -c $sql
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
            }
            if ($Action -ne 'Prepare') {
                if (!(Test-HistorySeed)) {
                    throw 'Run Prepare before building the frontend.'
                }
                Invoke-HistoryCompose up --build --detach --wait --no-deps frontend
                Write-Output 'Review stand: http://127.0.0.1:8094/projects/1/board'
            }
        }
    }
} finally {
    foreach ($name in $previous.Keys) {
        Set-HistoryVariable $name $previous[$name]
    }
    Pop-Location
}
