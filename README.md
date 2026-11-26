# Stasis Tracker

Stasis Tracker — закрытый локальный таск-менеджер для личной работы и небольшой команды. Сейчас доступны каркас HTTP API на Symfony и проверка подключения к PostgreSQL.

## Требования

- Docker с Compose.

## Запуск

В корне репозитория создайте `.env` из `.env.example` и задайте пароль в `POSTGRES_PASSWORD`. Для нового окружения можно оставить `stasis` в `POSTGRES_DB` и `POSTGRES_USER`. С существующим томом используйте значения, заданные при его первой инициализации.

```sh
docker compose up -d --build --wait
```

Откройте [проверку готовности API](http://127.0.0.1:8080/api/health). Если PostgreSQL доступен, приложение вернёт `{"status":"ok"}`.

## Тесты

```sh
docker compose run --build --rm backend-test php bin/phpunit
```

Тесты используют отдельную временную базу PostgreSQL.

## Остановка

```sh
docker compose --profile test down
```

Compose сохраняет именованный том PostgreSQL и подключает его при следующем запуске.

[План разработки](docs/development-plan.md)
