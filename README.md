# Stasis Tracker

Для нового чата начните с [краткого входа в проект](docs/current-state.md). [Правила разработки](AGENTS.md).

Stasis Tracker — закрытый локальный таск-менеджер для личной работы и небольшой команды. Оператор создаёт учётные записи и управляет их персональными токенами. Владелец проекта управляет общей информацией, составом и колонками. Участники открывают доску, создают и редактируют задачи. Эти операции доступны в браузере и через CLI. Подробнее в [матрице прав проекта](docs/project-access.md).

На доске доступные проекты сгруппированы в боковой панели. Из неё можно перейти на другую доску. На узком экране панель раскрывается кнопкой «Проекты». [Общий макет интерфейса](docs/design/stasis-tracker.fig).

Откройте карточку на доске или страницу `/tasks/{id}` и выберите «История». В ленте видны создание, изменения названия и описания, перемещения и изменения размещений. Для переноса между колонками указаны проект, прежняя и новая позиции. [История задачи и доступ к событиям](docs/task-history-ui.md).

## Запуск

[Первая установка](docs/installation.md).

Для уже настроенной установки запустите Docker, выполните `docker compose up -d --wait` из корня проекта и откройте [Stasis Tracker](http://127.0.0.1:8080/).

## CLI

[Первоначальная настройка CLI](docs/installation.md#первоначальная-настройка-cli).

Клиент читает адрес из `STASIS_API_URL` и действующий персональный токен из `STASIS_TOKEN`. Для рабочей установки используйте `http://127.0.0.1:8080/api`. При подключении к удалённому серверу используйте HTTPS и сохраните путь `/api` в адресе. Проверьте учётную запись из корня репозитория.

```sh
php cli/stasis whoami --json --no-interaction
php cli/stasis whoami --help
```

`whoami --json` выводит объект с числовым `id` и строковым `login` в stdout. При ошибке команда завершится с ненулевым кодом и выведет сообщение в stderr.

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

Команды ниже выполняются из корня проекта с обычными `STASIS_API_URL` и `STASIS_TOKEN`. На рабочей установке адрес API — `http://127.0.0.1:8080/api`. Сценарии публикации тестовых сообщений выполняются во [временном окружении](#тесты).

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

Для тестов веб-клиента вне Docker используйте версию Node.js из [Dockerfile веб-клиента](frontend/Dockerfile).

```sh
npm --prefix frontend ci
npm --prefix frontend test
npm --prefix frontend run typecheck
npm --prefix frontend run build
```

Для сквозной проверки CLI и веб-интерфейса выполните в PowerShell из корня проекта.

```powershell
composer --working-dir=cli install --no-interaction
npm --prefix frontend ci
.\tools\board-stand.ps1 -Stand Order -Action Test -BrowserChannel chrome
```

Команда использует установленный Chrome, поднимает отдельный Compose-проект со свободным портом и тестовыми учётными записями. После прогона скрипт удаляет тестовые контейнеры, сеть и том. Для Chromium предварительно выполните `npm --prefix frontend exec -- playwright install chromium` и опустите `-BrowserChannel chrome`.

## Остановка

Команда ниже приостанавливает основной стенд. Выполните её в корне проекта.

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
