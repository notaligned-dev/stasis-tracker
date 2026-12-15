param(
    [ValidateSet('Test', 'Demo', 'Stop')]
    [string]$Action = 'Test',
    [string]$Project,
    [string]$BrowserChannel,
    [string]$Artifacts
)

$ErrorActionPreference = 'Stop'
if ($Action -eq 'Stop') {
    if ($Project -cnotmatch '^stasis-sa3-(demo|e2e)-[a-f0-9]{8}$') {
        throw 'Pass the exact project name printed by the account stand.'
    }
} elseif ($Project) {
    throw 'The account stand chooses a fresh project name.'
} else {
    $kind = if ($Action -eq 'Demo') { 'demo' } else { 'e2e' }
    $Project = "stasis-sa3-$kind-" + [guid]::NewGuid().ToString('N').Substring(0, 8)
}

$composeArgs = @('-p', $Project, '--env-file', '.env.example', '-f', 'compose.account-stand.yaml')
$demoPassword = 'stasis-sa3-demo-password'
$envOverrides = @{
    STASIS_ACCESS_HTTP_PORT = '0'
    STASIS_ACCESS_MAIL_PORT = '0'
    STASIS_E2E_URL = $null
    STASIS_ACCESS_MAIL_URL = $null
    STASIS_ACCESS_ARTIFACTS = $Artifacts
    STASIS_ACCESS_COMPOSE_ARGS = $null
    STASIS_E2E_PASSWORD = $demoPassword
    STASIS_BROWSER_CHANNEL = $BrowserChannel
}
$previous = @{}

function Invoke-Compose {
    & docker compose @composeArgs @args
    if ($LASTEXITCODE -ne 0) { throw 'Compose failed for the isolated account stand.' }
}

function Select-LoopbackPorts {
    $listeners = foreach ($index in 1..2) { [Net.Sockets.TcpListener]::new([Net.IPAddress]::Loopback, 0) }
    try {
        foreach ($listener in $listeners) { $listener.Start() }
        foreach ($listener in $listeners) { $listener.LocalEndpoint.Port }
    } finally {
        foreach ($listener in $listeners) { $listener.Stop() }
    }
}

function Invoke-ConsoleWithInput([string[]]$Answer, [string[]]$Arguments) {
    $Answer | & docker compose @composeArgs exec -T backend php bin/console @Arguments | Out-Null
    if ($LASTEXITCODE -ne 0) { throw 'A synthetic account command failed.' }
}

function New-Account($login, [switch]$Bind) {
    Invoke-ConsoleWithInput @($demoPassword, $demoPassword) @('stasis:user:create', $login)
    if ($Bind) {
        Invoke-ConsoleWithInput @('yes') @('stasis:user:bind-email', $login, "$login@example.com")
    }
}

function New-Invite($name) {
    Invoke-Compose exec -T backend php bin/console stasis:user:invite "$name@example.com" --no-interaction | Out-Null
}

function New-Recovery($name) {
    $csrf = Invoke-RestMethod -Uri "$($env:STASIS_E2E_URL)api/auth/csrf" -SessionVariable recoverySession
    $result = Invoke-RestMethod -Uri "$($env:STASIS_E2E_URL)api/auth/recovery/request" -Method Post -WebSession $recoverySession -Body @{email = "$name@example.com"; _csrf_token = $csrf.accountAccess}
    if ($result.status -ne 'accepted') { throw 'The synthetic recovery request was not accepted.' }
}

function Wait-Mail([string]$name, [string]$subject) {
    $deadline = [DateTime]::UtcNow.AddSeconds(25)
    do {
        $messages = (Invoke-RestMethod -Uri "$($env:STASIS_ACCESS_MAIL_URL)api/v1/messages").messages
        foreach ($message in $messages) {
            if ($message.Subject -eq $subject -and "$name@example.com" -in @($message.To | ForEach-Object Address)) { return }
        }
        Start-Sleep -Milliseconds 500
    } while ([DateTime]::UtcNow -lt $deadline)
    throw 'Expected synthetic mail did not arrive in the local mailbox.'
}

function Expire-Links($prefix) {
    if ($prefix -cnotmatch '^sa3-(technical|iab|owner|e2e)$') { throw 'Invalid fixture prefix.' }
    $sql = "UPDATE account_link SET expires_at = clock_timestamp() - interval '1 minute' WHERE email = '$prefix-old-invite@example.com' OR user_id IN (SELECT id FROM app_user WHERE login = '$prefix-old-reset')"
    Invoke-Compose exec -T postgres psql -v ON_ERROR_STOP=1 -U stasis_access -d stasis_access -c $sql | Out-Null
}

function Remove-Stand {
    $containers = @(docker ps -a --filter "label=com.docker.compose.project=$Project" --format '{{.Names}} {{.Label "com.docker.compose.project"}}')
    $networks = @(docker network ls --filter "label=com.docker.compose.project=$Project" --format '{{.Name}}')
    $volumes = @(docker volume ls --filter "label=com.docker.compose.project=$Project" --format '{{.Name}}')
    if ($LASTEXITCODE -ne 0) { throw 'Could not verify ownership of temporary resources.' }
    Write-Output "Containers: $($containers -join ', '); networks: $($networks -join ', '); volumes: $($volumes -join ', ')"
    Invoke-Compose down --volumes
    foreach ($image in @("$Project-backend", "$Project-frontend")) {
        if (docker image ls --quiet $image) {
            & docker image rm $image
            if ($LASTEXITCODE -ne 0) { throw 'Could not remove a project image.' }
        }
    }
    if ((docker ps -aq --filter "label=com.docker.compose.project=$Project") -or
        (docker network ls -q --filter "label=com.docker.compose.project=$Project") -or
        (docker volume ls -q --filter "label=com.docker.compose.project=$Project")) {
        throw 'The isolated account stand still has Docker resources.'
    }
    Write-Output "Removed the isolated project $Project."
}

Push-Location (Join-Path $PSScriptRoot '..')
try {
    foreach ($key in $envOverrides.Keys) {
        $previous[$key] = [Environment]::GetEnvironmentVariable($key, 'Process')
        [Environment]::SetEnvironmentVariable($key, $envOverrides[$key], 'Process')
    }

    if ($Action -eq 'Stop') {
        Remove-Stand
        return
    }

    if ((docker ps -aq --filter "label=com.docker.compose.project=$Project") -or
        (docker network ls -q --filter "label=com.docker.compose.project=$Project") -or
        (docker image ls --quiet "$Project-backend") -or (docker image ls --quiet "$Project-frontend")) {
        throw 'The generated account stand identifier is already in use.'
    }

    $env:STASIS_ACCESS_HTTP_PORT, $env:STASIS_ACCESS_MAIL_PORT = Select-LoopbackPorts
    $env:STASIS_E2E_URL = "http://127.0.0.1:$($env:STASIS_ACCESS_HTTP_PORT)/"
    $env:STASIS_ACCESS_MAIL_URL = "http://127.0.0.1:$($env:STASIS_ACCESS_MAIL_PORT)/"
    $env:STASIS_ACCESS_COMPOSE_ARGS = ConvertTo-Json -InputObject $composeArgs -Compress
    Write-Output "Account stand $Project"
    $keep = $false
    try {
        Invoke-Compose build backend frontend
        Invoke-Compose up --detach --wait postgres backend frontend mailbox
        Invoke-Compose exec -T backend php bin/console doctrine:migrations:migrate --no-interaction
        Invoke-Compose up --detach mail-worker
        Invoke-RestMethod -Uri "$($env:STASIS_E2E_URL)api/health" | Out-Null

        $prefixes = if ($Action -eq 'Demo') { @('sa3-technical', 'sa3-iab', 'sa3-owner') } else { @('sa3-e2e') }
        foreach ($prefix in $prefixes) {
            New-Account "$prefix-legacy" -Bind
            New-Account "$prefix-manual"
            New-Account "$prefix-old-reset" -Bind
            New-Invite "$prefix-invite"
            New-Invite "$prefix-old-invite"
            New-Recovery "$prefix-old-reset"
            Wait-Mail "$prefix-old-reset" 'Восстановление доступа к Stasis Tracker'
            Expire-Links $prefix
            if ($Action -eq 'Demo') {
                New-Recovery "$prefix-legacy"
                Wait-Mail "$prefix-legacy" 'Восстановление доступа к Stasis Tracker'
            }
        }

        if ($Action -eq 'Demo') {
            $keep = $true
            Write-Output "App $env:STASIS_E2E_URL"
            Write-Output "Mailbox $env:STASIS_ACCESS_MAIL_URL"
        } else {
            & npm --prefix frontend run test:e2e -- account-access.e2e.ts
            if ($LASTEXITCODE -ne 0) { throw 'The account access E2E suite failed.' }
        }
    } finally {
        if (!$keep) { Remove-Stand }
    }
} finally {
    foreach ($key in $previous.Keys) {
        [Environment]::SetEnvironmentVariable($key, $previous[$key], 'Process')
    }
    Pop-Location
}

