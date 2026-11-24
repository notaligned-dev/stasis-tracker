# Stasis Tracker

## Локальный PostgreSQL на Windows

Нужен запущенный Docker Desktop в режиме Linux-контейнеров. Когда Docker Desktop ещё не установлен, проверьте системные требования и установите его по [инструкции Docker](https://docs.docker.com/desktop/setup/install/windows-install/) или через WinGet.

```powershell
winget install --exact --id Docker.DockerDesktop
```

Запустите Docker Desktop и проверьте, что `docker version` показывает раздел `Server`.

```powershell
docker desktop start
docker version
docker compose version
```

Из корня репозитория создайте `.env` с локальным паролем. При повторном запуске этот блок сохраняет существующие значения.

```powershell
if (-not (Test-Path -LiteralPath '.env')) {
    $postgresPassword = [guid]::NewGuid().ToString('N')
    (Get-Content -LiteralPath '.env.example' -Encoding UTF8) `
        -replace '^POSTGRES_PASSWORD=.*$', "POSTGRES_PASSWORD=$postgresPassword" |
        Set-Content -LiteralPath '.env' -Encoding ASCII
}

docker compose config --quiet
docker compose up -d --wait --wait-timeout 90
docker compose ps
```

Compose запускает PostgreSQL 17.12. Порт на Windows не публикуется. Подключитесь через `psql` внутри контейнера и убедитесь, что запрос возвращает базу `stasis` и версию сервера. Если изменили `POSTGRES_USER` или `POSTGRES_DB` в `.env`, подставьте их значения в команды.

```powershell
docker compose exec -T postgres psql -X -v ON_ERROR_STOP=1 -U stasis -d stasis -c 'SELECT current_database(), version();'
```

Останавливайте окружение командой `docker compose down`. Она удаляет контейнер и сеть, сохраняя именованный том с данными. Следующий `docker compose up -d --wait --wait-timeout 90` подключит тот же том. PostgreSQL применяет начальные значения из `.env` при первой инициализации пустого тома.

## Проверка сохранности данных

Выполните команды в одном сеансе PowerShell после запуска. Они создают отдельную проверочную базу и проверяют чтение записи после пересоздания контейнера.

```powershell
$checkDb = 'stasis_verify_' + [guid]::NewGuid().ToString('N')
docker compose exec -T postgres createdb -U stasis $checkDb
docker compose exec -T postgres psql -X -v ON_ERROR_STOP=1 -U stasis -d $checkDb -c "CREATE TABLE persistence_check (value text NOT NULL); INSERT INTO persistence_check VALUES ('persisted');"

docker compose down
docker compose up -d --wait --wait-timeout 90
docker compose exec -T postgres psql -X -v ON_ERROR_STOP=1 -U stasis -d $checkDb -At -c 'SELECT value FROM persistence_check;'
```

Последний запрос должен вывести `persisted`. После проверки окружение можно остановить командой `docker compose down`.
