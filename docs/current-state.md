# Техническая карта Stasis Tracker

- **Код.** `backend/` — HTTP API на Symfony с PostgreSQL. `frontend/` — Vue и TypeScript. `cli/` — клиент того же API. [Права и API](project-access.md) · [История задачи](task-history-ui.md)
- **Рабочая установка.** Compose-проект `stasis-tracker`, адрес `http://127.0.0.1:8080/`, том `stasis-tracker_postgres_data`. [Установка и обновление](installation.md) · [Резервное копирование и восстановление](backup-and-restore.md)
- **Данные задач.** Название, описание, срок и значения полей общие для всех досок задачи. Колонка и позиция относятся к размещению. [Поля задач](../README.md#поля-задач) · [Канбан, список, поиск и представления](../README.md#поиск-фильтры-и-представления)
- **Архив.** Открывается со страницы проекта. Архивация убирает задачу из активных видов и сохраняет размещения для восстановления. Владелец всех проектов задачи может удалить её навсегда из архива. [Сценарии, права и CLI](task-archive.md) · [Архивация и восстановление SA-103](design/sa-103-release.md) · [Удаление из архива SA-1](design/sa-1-release.md)
- **Дизайн и проверка.** [OpenPencil](design/stasis-tracker.fig) · [Превью доски и списка](design/sa-12-release.md) · [Карточка по постоянной ссылке](design/task-fields-release-permalink-light.png) · [Определения полей](design/task-fields-release-settings-dark.png) · [Тесты в изолированном Compose](../README.md#тесты)

[История выпусков](../CHANGELOG.md)
