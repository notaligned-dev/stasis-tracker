# Проверка доски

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

## Автоматическая проверка

Тест запускает Chromium. С установленным Chrome можно передать `-BrowserChannel chrome` и пропустить установку Chromium. Стенд теста удаляется по завершении.

```powershell
composer --working-dir=cli install --no-interaction
npm --prefix frontend ci
npm --prefix frontend exec -- playwright install chromium
.\tools\board-stand.ps1 -Action Test
```
