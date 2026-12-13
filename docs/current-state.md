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

- **Приложение.** В `backend/` находится HTTP API на Symfony и PostgreSQL, в `frontend/` — клиент Vue и TypeScript, в `cli/` — клиент того же API. Название, описание, срок и значения пользовательских полей общие для всех досок задачи. Колонка и позиция относятся к конкретному размещению. Видимость и порядок полей сохраняются отдельно для пользователя, проекта и каждого вида. [Права и API](project-access.md) · [Контракт истории](task-history-ui.md).
- **Рабочие данные.** Основной Compose-проект — `stasis-tracker`, адрес — `http://127.0.0.1:8080/`, том — `stasis-tracker_postgres_data`. [Установка](installation.md) · [Обновление](installation.md#обновление-существующей-установки) · [Резервное копирование и восстановление](backup-and-restore.md).
- **Рабочий интерфейс.** Переключатель «Доска / Список» открывает канбан с ручной раскладкой или список по числовому ID. Кнопка «Поля» настраивает показ срока и полей проекта для текущего вида. До первого сохранения в списке срок находится в отдельной колонке. После сохранения выбранные значения видны под названием задачи. Все значения доступны в панели задачи и по постоянной ссылке. Владелец управляет определениями в разделе «Поля задач». [OpenPencil](design/stasis-tracker.fig) · [Канбан](design/sa-106-release-board-dark.png) · [Исходный список](design/sa-106-release-list-default-dark.png) · [Настроенный список](design/sa-106-release-list-dark.png) · [Настройка на 390 px](design/sa-106-release-mobile-fields-light-390.png) · [Постоянная ссылка](design/task-fields-release-permalink-light.png) · [Определения полей](design/task-fields-release-settings-dark.png).
- **Проверки.** Для сквозного теста используйте временный изолированный Compose-проект. Тестовые данные и порт выделяются на запуск. [Команды в README](../README.md#тесты).

[История выпусков](../CHANGELOG.md) · [Архив планов и приёмки](archive/README.md).
