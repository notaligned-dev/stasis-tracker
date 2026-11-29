# Резервная копия PostgreSQL

Выполняйте команды из корня запущенной установки. В примере `stasis` — имя пользователя PostgreSQL и исходной базы. Если в конфигурации заданы другие `POSTGRES_USER` и `POSTGRES_DB`, подставьте их в параметры `-U` и `-d` команды `pg_dump`. В остальных командах подставьте пользователя в `-U`. При запуске установки с параметрами Docker Compose передавайте те же параметры в каждой команде.

## Сохранение

Выберите свободное имя для файла вне репозитория. Дамп содержит данные приложения, включая хеши паролей и токенов.

```sh
docker compose exec -T postgres pg_dump -U stasis -d stasis -Fc -f /tmp/stasis-backup.dump
docker compose cp postgres:/tmp/stasis-backup.dump ../stasis-backup.dump
docker compose exec -T postgres rm /tmp/stasis-backup.dump
```

Копируйте файл после успешного завершения `pg_dump`. Удаляйте временный файл из контейнера после успешного копирования.

## Проверка восстановления

Создайте отдельную пустую базу в том же экземпляре PostgreSQL. Если `stasis_restore` уже существует, выберите новое имя и используйте его в следующих командах.

```sh
docker compose exec -T postgres createdb -U stasis -T template0 stasis_restore
docker compose cp ../stasis-backup.dump postgres:/tmp/stasis-restore.dump
docker compose exec -T postgres pg_restore -U stasis -d stasis_restore --no-owner --exit-on-error --single-transaction /tmp/stasis-restore.dump
docker compose exec -T postgres rm /tmp/stasis-restore.dump
```

Сверьте данные с состоянием на момент копирования, включая владельцев и участников проектов, задачи и порядок карточек по колонкам. Для просмотра размещений выполните команду ниже. У общей задачи один `task_id` и по строке на каждую доску.

```sh
docker compose exec -T postgres psql -U stasis -d stasis_restore -v ON_ERROR_STOP=1 -c 'SELECT project_id, section_id, position, task_id FROM task_placement ORDER BY project_id, section_id, position'
```
