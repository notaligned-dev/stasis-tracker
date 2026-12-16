<script setup lang="ts">
import { nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { listTaskHistory, ProjectRequestError, type TaskHistoryEvent, type TaskHistoryValues } from './projectApi'
import { fieldDisplayValue } from './taskFieldDisplay'
import { taskRelationLabels } from './taskRelationLabels'

const props = defineProps<{ taskId: number; revision?: number }>()
const emit = defineEmits<{ unauthenticated: [] }>()
const dateFormat = new Intl.DateTimeFormat('ru-RU', { dateStyle: 'medium', timeStyle: 'short' })
const events = ref<TaskHistoryEvent[]>([])
const nextCursor = ref<string | null>(null)
const loading = ref(false)
const loadingMore = ref(false)
const error = ref('')
const errorMore = ref('')
const list = ref<HTMLOListElement>()
let request: AbortController | undefined

async function load(cursor?: string) {
  request?.abort()
  const controller = new AbortController()
  request = controller
  loading.value = !cursor
  loadingMore.value = !!cursor
  errorMore.value = ''
  if (!cursor) {
    events.value = []
    nextCursor.value = null
    error.value = ''
  }

  try {
    const page = await listTaskHistory(props.taskId, controller.signal, cursor)
    if (controller.signal.aborted) return
    const index = events.value.length
    events.value = cursor ? [...events.value, ...page.events] : page.events
    nextCursor.value = page.nextCursor
    if (cursor) {
      await nextTick()
      if (!controller.signal.aborted) {
        const firstNewRow = list.value?.children[index] as HTMLElement | undefined
        if (firstNewRow) firstNewRow.focus()
        else list.value?.focus({ preventScroll: true })
      }
    }
  } catch (failure) {
    if (controller.signal.aborted) return
    const http = failure instanceof ProjectRequestError ? failure : undefined
    if (http?.status === 404 || http?.status === 401) {
      events.value = []
      nextCursor.value = null
      error.value = 'История задачи недоступна.'
      if (http.status === 401) emit('unauthenticated')
    } else if (cursor) {
      errorMore.value = 'Не удалось загрузить более ранние события.'
    } else {
      error.value = 'Не удалось загрузить историю.'
    }
  } finally {
    if (request === controller) {
      request = undefined
      loading.value = false
      loadingMore.value = false
    }
  }
}

function sameColumn(event: TaskHistoryEvent): boolean {
  return event.operation === 'moved' && event.oldValues?.sectionId === event.newValues?.sectionId
}

function title(event: TaskHistoryEvent): string {
  switch (event.operation) {
    case 'completion_changed': return event.newValues?.completed ? 'Задача выполнена' : 'Задача возвращена в работу'
    case 'relation_added': return 'Добавлена связь'
    case 'relation_removed': return 'Снята связь'
    case 'subtask_created': return 'Создание подзадачи'
    case 'subtask_linked': return 'Добавлена подзадача'
    case 'subtask_unlinked': return 'Подзадача отсоединена'
    case 'created': return 'Создание задачи'
    case 'moved': return sameColumn(event) ? 'Изменение порядка в колонке' : 'Перемещение задачи'
    case 'placement_added': return 'Добавление размещения'
    case 'placement_removed': return 'Удаление размещения'
    case 'archived': return 'Задача архивирована'
    case 'restored': return 'Задача восстановлена'
    case 'updated': {
      const fields = event.newValues
      if (fields?.field) return 'Изменение поля «' + fields.field.name + '»'
      if (fields?.name !== undefined && fields.description !== undefined) return 'Изменение названия и описания'
      return fields?.name !== undefined ? 'Изменение названия' : 'Изменение описания'
    }
  }
}

function position(values: TaskHistoryValues): string {
  const index = values.index ?? values.position
  return index === undefined ? '' : (index + 1) + '-е место'
}

function placement(values: TaskHistoryValues, withColumn = true): string {
  const column = withColumn ? values.sectionName ?? 'Колонка недоступна' : ''
  return [column, position(values)].filter(Boolean).join(' · ')
}

function relationLabel(event: TaskHistoryEvent): string {
  const type = event.newValues?.relationType ?? event.oldValues?.relationType
  return type ? taskRelationLabels[type] : ''
}

const labels = { name: 'Название', description: 'Описание' }
const fields = ['name', 'description'] as const
const hasBothFields = (event: TaskHistoryEvent) =>
  event.newValues?.name !== undefined && event.newValues.description !== undefined

watch(() => [props.taskId, props.revision], () => void load(), { immediate: true })
onBeforeUnmount(() => request?.abort())
</script>

<template>
  <div class="history" :aria-busy="loading || loadingMore">
    <p v-if="loading" class="history-state" role="status">Загружаем историю…</p>
    <template v-else-if="error">
      <p class="message" role="alert">{{ error }}</p>
      <button class="button" type="button" @click="load()">Повторить</button>
    </template>
    <p v-else-if="!events.length" class="history-state">Изменений пока нет</p>
    <template v-else>
      <ol ref="list" aria-label="Лента истории" tabindex="-1">
        <li v-for="(event, index) in events" :key="index" class="history-event" tabindex="-1">
          <h3>{{ title(event) }}</h3>
          <span v-if="relationLabel(event)" class="history-relation-type">{{ relationLabel(event) }}</span>
          <a v-if="event.relatedTask" :href="'/tasks/' + event.relatedTask.id">ID {{ event.relatedTask.id }} · {{ event.relatedTask.name }}</a>
          <div class="history-meta">
            <span>{{ event.author.login ?? 'Пользователь #' + event.author.id }}</span>
            <span aria-hidden="true">·</span>
            <time :datetime="event.createdAt">{{ dateFormat.format(new Date(event.createdAt)) }}</time>
          </div>
          <template v-if="event.project">
            <p class="history-project">{{ event.project.name }}</p>
            <p class="history-placement">
              <span v-if="event.oldValues">{{ placement(event.oldValues) }}</span>
              <template v-if="event.operation === 'moved'"><span class="sr-only">После</span><span class="history-arrow" aria-hidden="true">→</span></template>
              <span v-if="event.newValues">{{ placement(event.newValues, !sameColumn(event)) }}</span>
            </p>
          </template>
          <div v-else-if="event.newValues?.field" class="history-values">
            <dl :aria-label="event.newValues.field.name">
              <dt>До</dt>
              <dd>{{ (event.oldValues?.field && fieldDisplayValue(event.oldValues.field)) || 'Пусто' }}</dd>
              <dt><span class="sr-only">После</span><span class="history-arrow" aria-hidden="true">→</span></dt>
              <dd>{{ fieldDisplayValue(event.newValues.field) || 'Пусто' }}</dd>
            </dl>
          </div>
          <template v-else-if="event.operation === 'updated'">
            <template v-for="field in fields" :key="field">
              <div v-if="event.newValues?.[field] !== undefined" class="history-values">
                <p v-if="hasBothFields(event)" class="history-field">{{ labels[field] }}</p>
                <dl :aria-label="labels[field]">
                  <dt>До</dt>
                  <dd>{{ event.oldValues?.[field] || 'Пусто' }}</dd>
                  <dt><span class="sr-only">После</span><span class="history-arrow" aria-hidden="true">→</span></dt>
                  <dd>{{ event.newValues[field] || 'Пусто' }}</dd>
                </dl>
              </div>
            </template>
          </template>
        </li>
      </ol>
      <p v-if="errorMore" class="message" role="alert">{{ errorMore }}</p>
      <button v-if="nextCursor" class="button history-more" type="button" :aria-disabled="loadingMore"
        @click="!loadingMore && load(nextCursor)">
        {{ loadingMore ? 'Загружаем…' : errorMore ? 'Повторить' : 'Показать более ранние события' }}
      </button>
    </template>
  </div>
</template>

<style scoped>
.history-relation-type { margin-inline-end: .35rem; }
.history {
  min-width: 0;
  padding-block: 0.6rem 0.35rem;
  overflow-wrap: anywhere;
}

.history-state {
  margin: 0.35rem 0;
}

.history ol {
  margin: 0;
  padding: 0;
  list-style: none;
}

.history-event {
  position: relative;
  margin-left: 1rem;
  padding: 0.75rem 0;
  border-bottom: 1px solid var(--color-border);
}

.history-event::before {
  position: absolute;
  top: 1.2rem;
  left: -1rem;
  width: 0.38rem;
  height: 0.38rem;
  border-radius: 50%;
  background: var(--color-accent);
  content: '';
}

.history-event h3 {
  margin: 0;
  font-size: 0.9375rem;
  line-height: 1.3;
}

.history-meta, .history-placement {
  display: flex;
  flex-wrap: wrap;
  gap: 0 0.4rem;
  align-items: baseline;
}

.history-meta {
  margin-top: 0.25rem;
  color: var(--color-muted);
  font-size: 0.75rem;
}

.history-project, .history-placement {
  margin: 0.27rem 0 0;
  font-size: 0.8125rem;
}

.history-project, .history-field {
  font-weight: 600;
}

.history-values {
  margin: 0.45rem 0 0;
  padding: 0.5rem;
  border-radius: 0.36rem;
  background: var(--color-background);
  font-size: 0.8125rem;
}

.history-values dl {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr);
  align-items: baseline;
  gap: 0.4rem 0.65rem;
  margin: 0;
}

.history-values dt {
  color: var(--color-muted);
}

.history-values dd {
  min-width: 0;
  margin: 0;
  white-space: pre-wrap;
}

.history-values .history-field {
  margin: 0 0 0.4rem;
  color: inherit;
}

.history-arrow {
  color: var(--color-accent);
}

.history-more {
  margin: 0.75rem 0 0 1rem;
}
.sr-only {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip-path: inset(50%);
  white-space: nowrap;
}
</style>
