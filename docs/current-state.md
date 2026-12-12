# С чего начать разработку Stasis Tracker

Откройте `G:\My Software\Stasis Tracker` и прочитайте [правила проекта](../AGENTS.md). В `master` хранится принятый код. Перед правками проверьте состояние Git и создайте отдельную ветку `codex/...` с ID карточки от актуального `master`.

Доска и карточки Stasis Tracker — единственный источник актуальных задач, статусов, приоритетов и требований. Агент читает их через CLI по навыку `notaligned-stasis-tracker-cli`. Настройте окружение по навыку и выполните в PowerShell команды чтения.

```powershell
$cli = 'G:\My Software\Stasis Tracker\cli\stasis'
php $cli projects:board 1 --json --no-interaction
```

Присвойте `$taskId` фактический числовой ID карточки из поручения владельца или из поля `id` нужной задачи в `sections[].tasks[]` на доске.

```powershell
php $cli tasks:show $taskId --json --no-interaction
```

## Где работать

- **Приложение.** В `backend/` находится HTTP API на Symfony и PostgreSQL, в `frontend/` — клиент Vue и TypeScript, в `cli/` — клиент того же API. Название и описание задачи общие для всех её досок. Колонка и позиция относятся к отдельному размещению в проекте. [Права и модель доступа](project-access.md) · [Контракт истории](task-history-ui.md).
- **Рабочие данные.** Основной Compose-проект — `stasis-tracker`, адрес — `http://127.0.0.1:8080/`, том — `stasis-tracker_postgres_data`. [Установка](installation.md) · [Резервное копирование и восстановление](backup-and-restore.md).
- **Рабочий интерфейс.** На странице проекта переключатель «Доска / Список» открывает канбан с ручной раскладкой или список по числовому ID. Выпущенные экраны находятся на странице «Доска — выпущено» общего макета. [OpenPencil](design/stasis-tracker.fig) · [Десктоп](design/task-list-release-desktop-dark.png) · [390 px](design/task-list-release-mobile-light-390.png).
- **Проверки.** Для сквозного теста используйте временный изолированный Compose-проект. Тестовые данные и порт выделяются на запуск. [Команды в README](../README.md#тесты).

[История выпусков](../CHANGELOG.md) · [Архив планов и приёмки](archive/README.md).
