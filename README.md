# Stasis Tracker

Stasis Tracker — закрытый локальный таск-менеджер для личной работы и небольшой команды. Сейчас доступно окружение PostgreSQL с сохранением данных между запусками.

## Требования

- Docker с Compose.

## Запуск

В корне репозитория создайте `.env` из `.env.example` и задайте пароль в `POSTGRES_PASSWORD`. Для нового окружения можно оставить `stasis` в `POSTGRES_DB` и `POSTGRES_USER`. С существующим томом используйте значения, заданные при его первой инициализации.

```sh
docker compose up -d --wait
```

## Остановка

```sh
docker compose down
```

Compose сохраняет именованный том PostgreSQL и подключает его при следующем запуске.

[План разработки](docs/development-plan.md)
