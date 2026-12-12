<script setup lang="ts">
import { computed } from 'vue'
import TaskActionMenu, { type TaskMenuAction } from './TaskActionMenu.vue'
import type { BoardSection, BoardTask } from './projectApi'
import { fieldDisplayValue } from './taskFieldDisplay'

const props = defineProps<{ sections: BoardSection[]; selectedId?: number; disabled: boolean }>()
const emit = defineEmits<{ open: [taskId: number]; action: [action: TaskMenuAction, taskId: number] }>()

const rows = computed(() => props.sections
  .flatMap((section) => section.tasks.map((task) => ({
    task, sectionName: section.name,
    deadline: deadlineValue(task),
    custom: task.fields?.filter(field => field.key !== 'deadline' && field.value !== null) ?? [],
  })))
  .sort((a, b) => a.task.id - b.task.id))

function deadlineValue(task: BoardTask) {
  const field = task.fields?.find(item => item.key === 'deadline')
  return field ? fieldDisplayValue(field) : ''
}
</script>

<template>
  <div v-if="rows.length" class="task-list surface" role="table" aria-label="Задачи проекта">
    <div class="task-list-header" role="row">
      <span role="columnheader">Ключ / ID</span>
      <span role="columnheader">Название</span>
      <span role="columnheader">Срок</span>
      <span role="columnheader">Колонка</span>
      <span role="columnheader" aria-label="Действия"></span>
    </div>
    <div role="rowgroup">
      <div v-for="{ task, sectionName, deadline, custom } in rows" :key="task.id" class="task-list-row"
        :class="{ 'selected-row': task.id === selectedId, 'clickable-row': !disabled,
          'with-deadline': deadline, 'with-custom-fields': custom.length }"
        role="row" @click="!disabled && emit('open', task.id)">
        <span class="task-list-key" role="cell">{{ task.key ?? 'ID ' + task.id }}</span>
        <div class="task-list-name" role="cell">
          <button :id="'list-task-title-' + task.id" class="task-list-title" type="button" :disabled="disabled"
            :aria-expanded="task.id === selectedId" :aria-controls="task.id === selectedId ? 'task-panel' : undefined">
            {{ task.name }}
          </button>
          <dl v-if="custom.length" class="task-list-fields" aria-label="Поля задачи">
            <div v-for="field in custom" :key="field.key">
              <dt>{{ field.name }}</dt>
              <dd>{{ fieldDisplayValue(field) }}</dd>
            </div>
          </dl>
        </div>
        <div class="task-list-deadline" role="cell">
          <span v-if="deadline" class="mobile-deadline-label">Срок</span>
          <span>{{ deadline || '—' }}</span>
        </div>
        <div class="task-list-column" role="cell">
          <span class="tag task-list-section">{{ sectionName }}</span>
        </div>
        <div class="task-list-actions" role="cell" @click.stop>
          <TaskActionMenu id-prefix="list-task" :task-id="task.id" :task-name="task.name" :disabled="disabled"
            @select="emit('action', $event, task.id)" />
        </div>
      </div>
    </div>
  </div>
  <p v-else class="task-list-empty surface">В проекте пока нет задач.</p>
</template>

<style scoped>
.task-list {
  --list-columns: 5rem minmax(0, 1fr) 6.4rem clamp(6rem, 12vw, 11rem) 2.25rem;
}

.task-list-header, .task-list-row {
  display: grid;
  grid-template-columns: var(--list-columns);
  align-items: center;
  gap: 1rem;
  padding-inline: 1rem;
}

.task-list-header {
  min-height: 2.5rem;
  border-radius: 0.85rem 0.85rem 0 0;
  background: var(--color-column);
  color: var(--color-muted);
  font-size: 0.8125rem;
  font-weight: 600;
}

.task-list-row {
  min-height: 3.25rem;
  border-top: 1px solid var(--color-border);
}

.task-list-row.with-custom-fields {
  row-gap: 0;
  padding-block: 0.4rem 0.55rem;
}

.task-list-deadline {
  color: var(--color-muted);
  font-size: 0.875rem;
  font-variant-numeric: tabular-nums;
}

.mobile-deadline-label { display: none; }

.task-list-fields {
  display: flex;
  flex-wrap: wrap;
  gap: 0.15rem 1rem;
  min-width: 0;
  margin: 0 0 0.3rem;
  font-size: 0.78rem;
}

.task-list-fields > div {
  display: grid;
  grid-template-columns: minmax(0, auto) minmax(0, 1fr);
  gap: 0.45rem;
  overflow-wrap: anywhere;
}

.task-list-fields dt { color: var(--color-muted); }
.task-list-fields dd { margin: 0; font-weight: 600; }

.task-list-row:last-child {
  border-radius: 0 0 0.85rem 0.85rem;
}

.clickable-row {
  cursor: pointer;
}

.clickable-row:hover {
  background: var(--color-hover);
}

.task-list-row.selected-row {
  background: var(--color-selected);
  box-shadow: inset 3px 0 var(--color-accent);
}

.task-list-key, .task-list-section, .task-list-title {
  overflow-wrap: anywhere;
}

.task-list-key {
  color: var(--color-muted);
  font-size: 0.8125rem;
  font-variant-numeric: tabular-nums;
}

.task-list-title {
  display: block;
  width: 100%;
  max-width: 40rem;
  min-height: 2.25rem;
  padding: 0.4rem 0;
  border: 0;
  border-radius: 0.3rem;
  background: transparent;
  color: inherit;
  font: inherit;
  font-size: 0.9375rem;
  font-weight: 600;
  line-height: 1.35;
  text-align: start;
  cursor: inherit;
}

.task-list-title:hover:not(:disabled) {
  color: var(--color-accent);
}

.task-list-section {
  display: inline-block;
  max-width: 100%;
  line-height: 1.3;
}

.task-list-empty {
  margin: 0;
  padding: 1rem;
  color: var(--color-muted);
}

@media (max-width: 46rem) {
  .task-list-header {
    position: absolute;
    width: 1px;
    height: 1px;
    min-height: 0;
    padding: 0;
    overflow: hidden;
    clip-path: inset(50%);
  }

  .task-list-row {
    grid-template-columns: max-content minmax(0, 1fr) 2.75rem;
    grid-template-areas: 'name name actions' 'key section actions';
    gap: 0.25rem 0.55rem;
    min-height: 4rem;
    padding: 0.5rem 0.375rem 0.5rem 0.875rem;
  }

  .task-list-row.with-deadline { grid-template-areas: 'name name actions' 'key section actions' 'due due actions'; }
  .task-list-row.with-custom-fields { grid-template-areas: 'name name actions' 'key section actions' 'fields fields actions'; }
  .task-list-row.with-deadline.with-custom-fields {
    grid-template-areas: 'name name actions' 'key section actions' 'due due actions' 'fields fields actions';
  }
  .task-list-row.with-custom-fields { row-gap: 0.25rem; }

  .task-list-row:first-child {
    border-top: 0;
    border-start-start-radius: 0.85rem;
    border-start-end-radius: 0.85rem;
  }

  .task-list-name { display: contents; }
  .task-list-key { grid-area: key; }
  .task-list-column { grid-area: section; }
  .task-list-actions { grid-area: actions; align-self: start; }
  .task-list-deadline {
    grid-area: due;
    display: none;
    font-size: 0.78rem;
  }
  .with-deadline .task-list-deadline, .task-list-fields > div {
    display: grid;
    grid-template-columns: 6rem minmax(0, 1fr);
  }
  .mobile-deadline-label { display: inline; }
  .task-list-fields { grid-area: fields; flex-direction: column; margin: 0; }
  .task-list-fields > div { gap: 0; }

  .task-list-title {
    grid-area: name;
    min-height: 1.25rem;
    padding: 0;
  }

  .task-list-actions :deep(.icon-button) {
    width: 2.75rem;
    min-height: 2.75rem;
  }
}
</style>
