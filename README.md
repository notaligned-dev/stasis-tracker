# Stasis Tracker

Stasis Tracker — закрытый локальный таск-менеджер для личной работы и небольшой команды. Сейчас доступны начальная страница приложения и проверка готовности API.

## Требования

- Docker с Compose.

## Запуск

В корне репозитория создайте `.env` из `.env.example` и задайте пароль в `POSTGRES_PASSWORD`. Для нового окружения можно оставить `stasis` в `POSTGRES_DB` и `POSTGRES_USER`. С существующим томом используйте значения, заданные при его первой инициализации.

```sh
docker compose up -d --build --wait
```

Откройте [Stasis Tracker](http://127.0.0.1:8080/). Проверка готовности API доступна по пути `/api/health` на том же адресе.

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
