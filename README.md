# Stasis Tracker

Stasis Tracker — закрытый локальный таск-менеджер для личной работы и небольшой команды. Сейчас оператор может создать учётные записи, а пользователи могут войти через браузер, увидеть свой логин и завершить сессию.

## Требования

- Docker с Compose.
- Node.js версии из `frontend/Dockerfile` для запуска тестов веб-клиента вне Docker.

## Запуск

В корне репозитория создайте `.env` из `.env.example` и задайте пароль в `POSTGRES_PASSWORD`. Для нового окружения можно оставить `stasis` в `POSTGRES_DB` и `POSTGRES_USER`. С существующим томом используйте значения, заданные при его первой инициализации.

```sh
docker compose up -d --build --wait
docker compose exec backend php bin/console doctrine:migrations:migrate --no-interaction
docker compose exec backend php bin/console stasis:user:create operator
```

Замените `operator` логином первого пользователя и дважды введите пароль в терминале. Символы пароля скрыты. Для следующих пользователей повторите команду создания учётной записи с новым логином.

Откройте [Stasis Tracker](http://127.0.0.1:8080/) и войдите с созданной учётной записью. Проверка готовности API доступна по пути `/api/health` на том же адресе.

## Тесты

```sh
docker compose run --build --rm backend-test php bin/phpunit
```

Тесты бэкенда используют отдельную временную базу PostgreSQL.

```sh
npm --prefix frontend ci
npm --prefix frontend test
npm --prefix frontend run typecheck
npm --prefix frontend run build
```

## Остановка

```sh
docker compose --profile test down
```

Compose сохраняет именованный том PostgreSQL и подключает его при следующем запуске.
