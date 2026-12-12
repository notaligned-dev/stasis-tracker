# Проверка доски

> Архив завершённого этапа. Для новой задачи используйте [текущее состояние](../current-state.md).

Команды PowerShell выполняются из корня репозитория. Нужны Docker Compose, PHP с `curl` и зависимости CLI. Команда `Start` поднимает отдельный Docker-проект `stasis-board-review` с PostgreSQL в памяти и веб-сервером на loopback. Для сквозного теста используется отдельный Docker-проект со случайным именем и свободным портом.

```powershell
composer --working-dir=cli install --no-interaction
.\tools\board-stand.ps1 -Action Start
```

Откройте в IAB [временный стенд](http://127.0.0.1:8088/). Тестовые логины — `board-owner`, `board-member` и `board-outsider`. Пароль каждого — `stasis-board-demo`.

В отдельном терминале настройте настоящий CLI. Команда выдачи записывает токен тестового владельца в переменную процесса PowerShell.

```powershell
$env:STASIS_API_URL = 'http://127.0.0.1:8088/api'
$env:STASIS_TOKEN = .\tools\board-stand.ps1 -Action Token
php cli/stasis whoami --json --no-interaction
php cli/stasis projects:create "Проверка доски" --json --no-interaction
php cli/stasis projects:list --json --no-interaction
```

Возьмите ID проекта из списка, а ID колонки «В работе» из `projects:board`. Подставьте оба ID вместо примеров.

```powershell
$projectId = 1
php cli/stasis projects:board $projectId --json --no-interaction
$sectionId = 2
php cli/stasis tasks:create $projectId $sectionId "Собрать прототип" --description="Черновик сцены" --json --no-interaction
```

Войдите как `board-owner`, откройте проект и доску. Найдите карточку в колонке «В работе», измените название и сохраните. Подставьте ID задачи из ответа на создание и проверьте новое название в CLI.

```powershell
$taskId = 1
php cli/stasis tasks:show $projectId $taskId --json --no-interaction
```

Чтобы проверить права в отдельных сессиях, добавьте `board-member` в проект. Владелец может создавать и переименовывать колонки. Участник может добавлять и редактировать задачи, ему доступны те же колонки. Для `board-outsider` прямая ссылка на доску сообщает «Проект недоступен».

```powershell
php cli/stasis projects:members:add $projectId board-member --json --no-interaction
```

После приёмки остановите временный стенд и очистите тестовые переменные в текущем терминале. При остановке данные стенда теряются.

```powershell
.\tools\board-stand.ps1 -Action Stop
Remove-Item Env:STASIS_API_URL, Env:STASIS_TOKEN
```

## Одна задача на двух досках

Для этой проверки используйте отдельный Docker-проект `stasis-placement-review` на порту 8089. Если стенд уже запущен, используйте его с текущими данными.

```powershell
.\tools\board-stand.ps1 -Stand Placement -Action Start
$env:STASIS_API_URL = 'http://127.0.0.1:8089/api'
$env:STASIS_TOKEN = .\tools\board-stand.ps1 -Stand Placement -Action Token
$source = php cli/stasis projects:create "Исходная доска" --json --no-interaction | ConvertFrom-Json
$target = php cli/stasis projects:create "Целевая доска" --json --no-interaction | ConvertFrom-Json
$hidden = php cli/stasis projects:create "Закрытая доска" --json --no-interaction | ConvertFrom-Json
$sourceBoard = php cli/stasis projects:board $source.id --json --no-interaction | ConvertFrom-Json
$targetBoard = php cli/stasis projects:board $target.id --json --no-interaction | ConvertFrom-Json
$hiddenBoard = php cli/stasis projects:board $hidden.id --json --no-interaction | ConvertFrom-Json
$task = php cli/stasis tasks:create $source.id $sourceBoard.sections[0].id "Общая задача" --description="Черновик" --json --no-interaction | ConvertFrom-Json
$member = php cli/stasis projects:members:add $source.id board-member --json --no-interaction | ConvertFrom-Json
php cli/stasis projects:members:add $target.id board-member --json --no-interaction
php cli/stasis tasks:place $source.id $task.id $hidden.id $hiddenBoard.sections[0].id --json --no-interaction
```

1. Войдите на [стенде размещений](http://127.0.0.1:8089/) как `board-member` с паролем `stasis-board-demo`. На исходной доске нажмите на карточке «Добавить в другой проект». В списке должна быть «Целевая доска». «Закрытая доска» доступна владельцу.
2. Добавьте задачу в колонку «В работе» целевой доски. ID в обеих карточках совпадает. Попытка повторить добавление сообщает, что задача уже есть на выбранной доске.
3. Измените описание на целевой доске и откройте исходную. На ней видно новое описание в исходной колонке.
4. На целевой доске нажмите «Убрать с доски» и подтвердите. На исходной карточка сохраняет ID и описание. Попытка убрать исходное размещение сообщает, что должна остаться другая доступная доска с этой задачей.

Тем же CLI можно восстановить целевую карточку, проверить её JSON и отозвать доступ участника. После обновления страницы целевая доска недоступна участнику, исходная остаётся доступна.

```powershell
php cli/stasis tasks:place $source.id $task.id $target.id $targetBoard.sections[1].id --json --no-interaction
php cli/stasis tasks:show $target.id $task.id --json --no-interaction
php cli/stasis projects:members:remove $target.id $member.id --json --no-interaction
```

Используйте `.\tools\board-stand.ps1 -Stand Placement -Action Stop` после приёмки. База стенда хранится в памяти до его остановки.

## Перемещение и порядок

[Стенд перемещения](http://127.0.0.1:8090/) использует Docker-проект `stasis-order-review`. На свежем стенде выполните команды ниже, чтобы подготовить две доски. Если стенд уже запущен, подключите CLI по тому же адресу и получите подготовленные ID через `projects:list` и `projects:board`.

```powershell
.\tools\board-stand.ps1 -Stand Order -Action Start
$env:STASIS_API_URL = 'http://127.0.0.1:8090/api'
$env:STASIS_TOKEN = .\tools\board-stand.ps1 -Stand Order -Action Token
$source = php cli/stasis projects:create 'Порядок карточек' --json | ConvertFrom-Json
$other = php cli/stasis projects:create 'Вторая доска' --json | ConvertFrom-Json
php cli/stasis projects:members:add $source.id board-member --json
php cli/stasis projects:members:add $other.id board-member --json
$todo, $doing, $done = (php cli/stasis projects:board $source.id --json | ConvertFrom-Json).sections
$otherColumn = (php cli/stasis projects:board $other.id --json | ConvertFrom-Json).sections[1]
$first = php cli/stasis tasks:create $source.id $todo.id 'Первая' --json | ConvertFrom-Json
$second = php cli/stasis tasks:create $source.id $todo.id 'Вторая' --json | ConvertFrom-Json
php cli/stasis tasks:create $source.id $todo.id 'Третья' --json
php cli/stasis tasks:create $other.id $otherColumn.id 'Соседняя' --json
php cli/stasis tasks:place $source.id $first.id $other.id $otherColumn.id --json
php cli/stasis projects:list --json
php cli/stasis projects:board $source.id --json
php cli/stasis projects:board $other.id --json
```

Временный пароль для `board-owner`, `board-member` и `board-outsider` — `stasis-board-demo`. Для CLI от имени участника выдайте ему токен командой `.\tools\board-stand.ps1 -Stand Order -Action Token -Login board-member` и сохраните ответ в `STASIS_TOKEN`.

1. Войдите как `board-member`, откройте «Порядок карточек» и перетащите «Третью» на «Первую». Перезагрузите страницу и проверьте порядок «Третья», «Первая», «Вторая».
2. Откройте на «Первой» действие «Переместить». Выберите «Готово» и «В конец колонки». После сохранения и перезагрузки «Первая» должна остаться в колонке «Готово».
3. Выполните через CLI `php cli/stasis tasks:move $source.id $second.id $done.id --before=$($first.id) --json`. После перезагрузки «Вторая» должна быть перед «Первой». На «Второй доске» проверьте, что «Первая» осталась после «Соседней».
4. Откройте действие «Переместить» на «Третьей» и выберите позицию перед «Первой» в «Готово». До сохранения выполните `php cli/stasis tasks:move $source.id $first.id $doing.id --json`. При сохранении браузер покажет, что позиция недоступна, и загрузит фактический порядок.
5. Войдите в отдельной сессии как `board-outsider` и откройте ту же ссылку на доску. Должно появиться сообщение «Проект недоступен».

После приёмки остановите этот стенд командой `.\tools\board-stand.ps1 -Stand Order -Action Stop` и удалите временные переменные терминала. База стенда хранится в памяти до его остановки.

## Автоматическая проверка

Тест запускает Chromium. С установленным Chrome можно передать `-BrowserChannel chrome` и пропустить установку Chromium. Один сценарий пересоздаёт контейнеры через `docker compose down` и `up`, затем сверяет общую задачу и порядок на обеих досках через CLI и браузер. Для сохранения данных между запусками стенд использует собственный именованный том. По завершении скрипт удаляет стенд вместе с этим томом.

```powershell
composer --working-dir=cli install --no-interaction
npm --prefix frontend ci
npm --prefix frontend exec -- playwright install chromium
.\tools\board-stand.ps1 -Stand Order -Action Test
```
