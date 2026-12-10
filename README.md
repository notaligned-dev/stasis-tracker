# Stasis Tracker

Stasis Tracker — закрытый локальный таск-менеджер для личной работы и небольшой команды. Оператор создаёт учётные записи и управляет их персональными токенами. Владелец проекта управляет общей информацией, составом и колонками. Участники открывают доску, создают и редактируют задачи. Эти операции доступны в браузере и через CLI. Подробнее в [матрице прав проекта](docs/project-access.md).

На доске доступные проекты сгруппированы в боковой панели. Из неё можно перейти на другую доску. На узком экране панель раскрывается кнопкой «Проекты». [Общий макет интерфейса](docs/design/stasis-tracker.fig) и [план с состоянием выпусков](docs/post-mvp-plan.md) описывают рабочую версию и задачи в разработке.

Откройте карточку на доске или страницу `/tasks/{id}` и выберите «История». В ленте видны создание, изменения названия и описания, перемещения и изменения размещений. Для переноса между колонками указаны проект, прежняя и новая позиции. [История задачи и доступ к событиям](docs/task-history-ui.md).

## Требования

- Docker с Compose.
- PHP 8.2 или новее с расширением `curl` и Composer 2 для CLI.
- Node.js версии из `frontend/Dockerfile` для запуска тестов веб-клиента вне Docker.

## Запуск

### Повседневный запуск на Windows

Откройте двойным щелчком [`local/start-stasis.cmd`](local/start-stasis.cmd). Скрипт использует Linux-контейнеры Docker Desktop, при необходимости запускает Docker Desktop и возобновляет работу существующего стенда с тем же томом PostgreSQL. После проверки API он откроет [Stasis Tracker на 8080](http://127.0.0.1:8080/).

Скрипту нужны контейнеры основного стенда. Для их создания используйте команды ниже.

### Первая установка

В корне репозитория создайте `.env` из `.env.example` и задайте пароль в `POSTGRES_PASSWORD`. Для нового окружения можно оставить `stasis` в `POSTGRES_DB` и `POSTGRES_USER`. С существующим томом используйте значения, заданные при его первой инициализации.

```sh
docker compose up -d --build --wait
docker compose exec backend php bin/console doctrine:migrations:migrate --no-interaction
docker compose exec backend php bin/console stasis:user:create operator
```

Замените `operator` логином первого пользователя и дважды введите пароль в терминале. Символы пароля скрыты. Для следующих пользователей повторите команду создания учётной записи с новым логином.

Откройте [Stasis Tracker](http://127.0.0.1:8080/) и войдите с созданной учётной записью. Проверка готовности API доступна по пути `/api/health` на том же адресе.

## CLI

После запуска приложения и применения миграций установите зависимости клиента из корня репозитория.

```sh
composer --working-dir=cli install --no-interaction
```

Оператор выдаёт персональный токен для существующего логина. В примере это `operator`. Команда выдачи печатает токен один раз, а оболочка сразу передаёт его клиенту через `STASIS_TOKEN`. Задайте `STASIS_API_URL` с путём `/api`. При подключении к удалённому серверу используйте HTTPS.

PowerShell

```powershell
$env:STASIS_API_URL = 'http://127.0.0.1:8080/api'
$env:STASIS_TOKEN = docker compose exec -T backend php bin/console stasis:token:issue operator --no-interaction
php cli/stasis whoami --json --no-interaction
```

Bash

```bash
export STASIS_API_URL='http://127.0.0.1:8080/api'
STASIS_TOKEN="$(docker compose exec -T backend php bin/console stasis:token:issue operator --no-interaction)"
export STASIS_TOKEN
./cli/stasis whoami --json --no-interaction
```

`whoami --json` выводит объект с числовым `id` и строковым `login` в stdout. При ошибке команда завершится с ненулевым кодом и выведет сообщение в stderr. Справка доступна через `php cli/stasis whoami --help`.

После настройки `STASIS_API_URL` и `STASIS_TOKEN` можно работать с проектами.

```sh
php cli/stasis projects:list --json --no-interaction
php cli/stasis projects:create "Локальный проект" --description="Первое описание" --json --no-interaction
php cli/stasis projects:show 1 --json --no-interaction
php cli/stasis projects:update 1 --name="Новое название" --description="Новое описание" --json --no-interaction
```

Подставьте вместо `1` числовой `id` из результата создания или списка. В JSON у проекта есть поля `id`, `name`, `description` и числовой `ownerId`. Список возвращает массив, в том числе `[]`, если проектов пока нет. Для изменения одного поля передайте только соответствующий параметр. Параметр `--description=` очищает описание.

На экране «Проекты» можно создать раздел и выбрать его при создании проекта или в форме «О проекте». Разделы одноуровневые. Владелец проекта может перенести его между своими разделами или выбрать «Без раздела». Проект может иметь короткий код длиной до восьми латинских букв или цифр. Код начинается с буквы, сохраняется в верхнем регистре и уникален во всём трекере.

```sh
php cli/stasis project-sections:create "Студия" --json
php cli/stasis project-sections:list --json
php cli/stasis projects:create "Аналитика" --code=SA --project-section=2 --json
php cli/stasis projects:update 1 --code=ST --project-section=2 --json
php cli/stasis projects:update 1 --project-section=none --json
```

Для `--project-section` подставьте ID из `project-sections:list`. Параметр `--code=` очищает код. При наличии кода и раздела в JSON проекта возвращаются соответственно `code` и `projectSectionId`.

Владелец добавляет пользователя по точному логину. Пользователь может узнать свой логин командой `whoami`. Для удаления возьмите числовой ID участника из результата добавления или просмотра состава.

```sh
php cli/stasis projects:members:add 1 teammate --json --no-interaction
php cli/stasis projects:members:list 1 --json --no-interaction
php cli/stasis projects:members:remove 1 2 --json --no-interaction
```

У каждого проекта своя доска со стартовыми колонками «К работе», «В работе» и «Готово». Откройте её со страницы проекта в браузере или командой `projects:board`. Подставьте ID проекта из `projects:list`, ID колонки из `sections[].id` доски и ID задачи из ответа на её создание. Числа ниже приведены для примера.

```sh
php cli/stasis projects:board 1 --json
php cli/stasis projects:sections:create 1 "Ревью" --json
php cli/stasis projects:sections:rename 1 4 "Проверка" --json
php cli/stasis tasks:create 1 4 "Собрать прототип" --description="Черновик сцены" --json
php cli/stasis tasks:show 1 9 --json
php cli/stasis tasks:update 1 9 --name="Собрать играбельный прототип" --json
```

У задачи может быть по одному размещению в нескольких проектах. На карточке нажмите «Добавить в другой проект» и выберите проект и колонку. Описание и название сохраняются для всех досок. Действие «Убрать с доски» удаляет выбранное размещение, если у вас останется другая доступная доска с этой задачей.

Постоянные ссылки и чтение по глобальному ID доступны на рабочей установке. [Открыть задачу №10](http://127.0.0.1:8080/tasks/10).

На досках с кодами SA и UX одна задача с ID 13 видна как `SA-13` и `UX-13`. В панели доски и на отдельной странице кнопка «Скопировать ссылку» копирует постоянный адрес `/tasks/13`. Он открывает отдельную страницу с ID, названием и описанием задачи. Кнопка «Скопировать для ИИ» копирует числовой ID и команду чтения для запуска из корня репозитория после настройки CLI.

```sh
php cli/stasis tasks:show 13 --json
php cli/stasis tasks:show SA-13 --json
php cli/stasis tasks:show 4 13 --json
```

С одним аргументом CLI выводит задачу и только доступные размещения. Ключ проверяется по текущему коду конкретной доски, регистр кода при поиске не учитывается. При смене кода меняется ключ, а числовой ID и постоянная ссылка сохраняются. Для задачи проекта без кода используйте ID. Форма с двумя аргументами возвращает прежний JSON с колонкой и позицией выбранной доски. Для редактирования и действий с размещениями используйте проектные команды с числовыми ID.

```sh
# Исходный проект 1, задача 9, целевой проект 2, колонка целевого проекта 6
php cli/stasis tasks:place 1 9 2 6 --json --no-interaction
php cli/stasis tasks:show 2 9 --json --no-interaction
php cli/stasis tasks:unplace 2 9 --json --no-interaction
```

Перетащите карточку на другую карточку, чтобы вставить её перед ней, или в свободную часть колонки, чтобы поставить в конец. Действие «Переместить» позволяет выбрать ту же колонку или другую и указать позицию с клавиатуры. Порядок сохраняется для выбранной доски.

```sh
php cli/stasis tasks:move 1 9 4 --before=12 --json --no-interaction
php cli/stasis tasks:move 1 9 4 --json --no-interaction
```

В примере первая команда помещает карточку 9 перед карточкой 12 в колонке 4 проекта 1. Вторая ставит её в конец. ID задач и колонок показывает `projects:board`.

У учётной записи один действующий токен. Повторная выдача заменяет его. Чтобы отозвать токен, выполните команду от имени оператора.

```sh
docker compose exec -T backend php bin/console stasis:token:revoke operator --no-interaction
```

Следующий запрос со старым токеном получит HTTP 401.

### Комментарии к задаче

Команды ниже выполняются из корня проекта с обычными `STASIS_API_URL` и `STASIS_TOKEN`. На рабочей установке адрес API — `http://127.0.0.1:8080/api`. Для тестовых сообщений используйте [отдельный стенд 8093](docs/task-comments-acceptance.md).

Обсуждение задачи открывается на вкладке «Комментарии» в панели доски и после действий на отдельной странице `/tasks/{id}`. Если задача размещена на нескольких досках, лента общая. Читать и писать может владелец или участник хотя бы одного проекта, где есть задача.

```sh
php cli/stasis tasks:comments 13 --json
php cli/stasis tasks:comment 13 "Ссылка открывает нужную задачу" --json
php cli/stasis tasks:comment 13 "Проверка ссылки завершена" --source=ai --json
php cli/stasis tasks:comment --help
```

Команды принимают глобальный числовой ID задачи. `tasks:comments --json` возвращает массив от старого комментария к новому, `tasks:comment --json` — созданный комментарий. Сервер определяет автора и время. В JSON у комментария есть `id`, `author` с `id` и `login`, `createdAt` в UTC, `text` и `source`. Сессия браузера даёт `web`, токен по умолчанию — `api`. При публикации агентом укажите `--source=ai`. В браузере у записей с токеном видны метки «API» или «ИИ». [Методы и коды ошибок](docs/project-access.md#http-api-комментариев).

## Тесты

```sh
docker compose run --build --rm backend-test php bin/phpunit
```

Тесты бэкенда используют отдельную временную базу PostgreSQL.

```sh
php cli/tests/whoami.php
php cli/tests/projects.php
php cli/tests/members.php
php cli/tests/board.php
php cli/tests/comments.php
```

```sh
npm --prefix frontend ci
npm --prefix frontend test
npm --prefix frontend run typecheck
npm --prefix frontend run build
```

Сквозной тест CLI → браузер → CLI запускается на временном стенде. Команды приведены в [инструкции по проверке доски](docs/board-acceptance.md).

## Остановка

Команда ниже приостанавливает основной стенд. Выполните её в корне проекта. Для следующего запуска откройте `local/start-stasis.cmd`.

```sh
docker compose stop postgres backend frontend
```

Следующая команда удаляет контейнеры с сохранением именованного тома PostgreSQL.

```sh
docker compose --profile test down
```

Следующий `docker compose up` создаст контейнеры и подключит прежний том.

## Резервная копия

Команды сохранения базы PostgreSQL и восстановления в отдельную базу приведены в [инструкции по резервному копированию](docs/backup-and-restore.md).
