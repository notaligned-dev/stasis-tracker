param(
    [ValidateSet('Test', 'Start', 'Stop', 'Token')]
    [string]$Action = 'Test',
    [ValidateSet('board-owner', 'board-member', 'board-outsider')]
    [string]$Login = 'board-owner',
    [string]$BrowserChannel,
    [ValidateSet('Board', 'Placement', 'Order')]
    [string]$Stand = 'Board'
)

$ErrorActionPreference = 'Stop'
$isTest = $Action -eq 'Test'
$standPrefix = switch ($Stand) {
    'Order' { 'stasis-order' }
    'Placement' { 'stasis-placement' }
    'Board' { 'stasis-board' }
}
$reviewPort = switch ($Stand) {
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
    STASIS_E2E_COMPOSE_ARGS = $null
    STASIS_E2E_PASSWORD = $password
    STASIS_BROWSER_CHANNEL = $BrowserChannel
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
            Write-Output "Review stand: http://$address/"
            return
        }

        $env:STASIS_E2E_URL = "http://$address/"
        $env:STASIS_E2E_TOKEN = (Invoke-StandCompose exec -T backend php bin/console stasis:token:issue board-owner --no-interaction).Trim()
        $env:STASIS_E2E_MEMBER_TOKEN = (Invoke-StandCompose exec -T backend php bin/console stasis:token:issue board-member --no-interaction).Trim()
        if ($env:STASIS_E2E_TOKEN -notmatch '^[0-9a-f]{64}$' -or $env:STASIS_E2E_MEMBER_TOKEN -notmatch '^[0-9a-f]{64}$') {
            throw 'The test account token could not be issued.'
        }
        $env:STASIS_E2E_COMPOSE_ARGS = ConvertTo-Json -InputObject $composeArgs -Compress
        & npm --prefix frontend run test:e2e
        if ($LASTEXITCODE -ne 0) {
            throw 'The board end-to-end test failed.'
        }
    } finally {
        if ($isTest) {
            Invoke-StandCompose down --volumes
        }
    }
} finally {
    foreach ($name in $previous.Keys) {
        Set-StandVariable $name $previous[$name]
    }
    Pop-Location
}
