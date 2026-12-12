# Первая установка Stasis Tracker

Понадобится запущенный Docker с Compose и поддержкой Linux-контейнеров. Все команды выполняйте из корня репозитория.

1. Создайте `.env` из [`.env.example`](../.env.example) и задайте свой пароль в `POSTGRES_PASSWORD`. Для нового окружения можно оставить `stasis` в `POSTGRES_DB` и `POSTGRES_USER`. При подключении существующего тома используйте значения, заданные при его первой инициализации.

2. Соберите и запустите сервисы, затем примените миграции.

   ```sh
   docker compose up -d --build --wait
   docker compose exec backend php bin/console doctrine:migrations:migrate --no-interaction
   ```

3. Создайте первую учётную запись. Подставьте нужный логин вместо `operator` и дважды введите пароль. Терминал скрывает его при вводе. Для следующих пользователей повторите команду с новым логином.

   ```sh
   docker compose exec backend php bin/console stasis:user:create operator
   ```

4. Откройте [Stasis Tracker](http://127.0.0.1:8080/) и войдите с созданной учётной записью. Готовность API можно проверить по адресу [127.0.0.1:8080/api/health](http://127.0.0.1:8080/api/health).

## Первоначальная настройка CLI

Этот раздел нужен для работы из терминала. Установите PHP 8.2 или новее с расширением `curl` и Composer 2. После запуска приложения и применения миграций установите зависимости клиента из корня репозитория.

```sh
composer --working-dir=cli install --no-interaction
```

Оператор выдаёт персональный токен для существующей учётной записи. В примерах указан логин `operator`. Команда выдачи печатает токен один раз, а оболочка сразу сохраняет его в `STASIS_TOKEN` для текущей сессии.

**Повторная выдача сразу заменяет действующий токен для этого логина.** Выполняйте команду выдачи при первой настройке или когда хотите заменить прежний токен. Если у вас уже есть действующий токен, используйте его в `STASIS_TOKEN` и проверьте доступ через `whoami`.

### PowerShell

```powershell
$env:STASIS_API_URL = 'http://127.0.0.1:8080/api'
$env:STASIS_TOKEN = docker compose exec -T backend php bin/console stasis:token:issue operator --no-interaction
php cli/stasis whoami --json --no-interaction
```

### Bash

```bash
export STASIS_API_URL='http://127.0.0.1:8080/api'
STASIS_TOKEN="$(docker compose exec -T backend php bin/console stasis:token:issue operator --no-interaction)"
export STASIS_TOKEN
./cli/stasis whoami --json --no-interaction
```

При успешной проверке `whoami` выводит числовой `id` и логин учётной записи в JSON. При подключении к удалённому серверу используйте HTTPS и путь `/api` в `STASIS_API_URL`.
