<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue'
import { getArchivedTasks, ProjectRequestError, type ArchivedTask } from './projectApi'

const props = defineProps<{ projectId: string }>()
const emit = defineEmits<{ unauthenticated: [] }>()
const archive = ref<{ projectName: string; tasks: ArchivedTask[]; projectArchived?: boolean }>()
const loading = ref(true)
const error = ref('')
const controller = new AbortController()
const date = new Intl.DateTimeFormat('ru-RU', { dateStyle: 'short' })

async function load() {
  error.value = ''
  loading.value = true
  try {
    archive.value = await getArchivedTasks(props.projectId, controller.signal)
  } catch (failure) {
    if (controller.signal.aborted) return
    if (failure instanceof ProjectRequestError && failure.status === 401) emit('unauthenticated')
    error.value = failure instanceof ProjectRequestError && failure.status === 404
      ? 'Проект недоступен.' : 'Не удалось загрузить архив задач.'
  } finally {
    loading.value = false
  }
}

const archiveUrl = new URL(window.location.href)
const deleted = archiveUrl.searchParams.get('deleted') === '1'

onMounted(() => {
  if (deleted) {
    archiveUrl.searchParams.delete('deleted')
    window.history.replaceState(window.history.state, '', archiveUrl)
  }
  void load()
})
onBeforeUnmount(() => controller.abort())
</script>

<template>
  <section class="task-archive" aria-labelledby="archive-title">
    <a v-if="archive" class="back-link" :href="'/projects/' + projectId">‹ {{ archive.projectName }}</a>
    <h2 id="archive-title">Архив задач</h2>
    <p v-if="loading" role="status">Загружаем архив…</p>
    <p v-else-if="error" class="message" role="alert">{{ error }}</p>
    <template v-else-if="archive">
      <p v-if="archive.projectArchived" class="message" role="status">Проект в архиве. Доступен только для чтения.</p>
      <p v-else class="archive-help">Задачи хранятся здесь бессрочно. Откройте задачу, чтобы восстановить её.</p>
      <p v-if="deleted" class="message" role="status">Задача удалена навсегда.</p>
      <p v-if="!archive.tasks.length" class="surface empty-archive">В этом проекте пока нет архивных задач.</p>
      <div v-else class="surface archive-table">
      <div class="archive-table-head" aria-hidden="true"><span>Задача</span><span>Колонка при архивации</span><span>Дата архивации</span><span></span></div>
      <ul class="archive-list">
        <li v-for="task in archive.tasks" :key="task.id">
          <a class="archive-row" :href="'/projects/' + projectId + '/archive/' + task.id">
            <span class="archive-task-name"><strong>{{ task.name }}</strong><small>{{ task.key ?? 'ID ' + task.id }}</small></span>
            <span><small class="archive-column-label">Колонка при архивации</small>{{ task.sectionName }}</span>
            <span><small class="archive-column-label">Дата архивации</small><time :datetime="task.archivedAt">{{ date.format(new Date(task.archivedAt)) }}</time></span>
            <span class="archive-chevron" aria-hidden="true">›</span>
          </a>
        </li>
      </ul>
      </div>
    </template>
  </section>
</template>

<style scoped>
.task-archive { width: min(78rem, 100% - 2 * var(--page-gutter)); margin: clamp(1.25rem, 3vw, 2.5rem) auto; }
.task-archive h2 { margin: .6rem 0; font-size: clamp(1.65rem, 3vw, 2.3rem); }
.archive-help, .archive-row small { color: var(--color-muted); }
.archive-help { margin: 0 0 1.4rem; }
.empty-archive { padding: 1.1rem; }
.archive-list { margin: 0; padding: 0; list-style: none; }
.archive-list li + li { border-top: 1px solid var(--color-border); }
.archive-row, .archive-table-head { display: grid; grid-template-columns: minmax(0, 3fr) repeat(2, minmax(0, 1.2fr)) 1rem;
  align-items: center; gap: .75rem; padding: 1rem 1.2rem; overflow-wrap: anywhere; }
.archive-row { color: var(--color-text); text-decoration: none; }
.archive-table-head { color: var(--color-muted); border-bottom: 1px solid var(--color-border); font-size: .85rem; font-weight: 600; }
.archive-row:is(:hover, :focus-visible) { background: var(--color-hover); }
.archive-row small { display: block; margin-bottom: .15rem; }
.archive-row strong, .archive-chevron { color: var(--color-accent); }
.archive-task-name small { margin: .15rem 0 0; }
.archive-chevron { font-size: 1.35rem; }
@media (min-width: 46.01rem) {
  .archive-column-label { position: absolute; width: 1px; height: 1px; clip-path: inset(50%); overflow: hidden; }
}
@media (max-width: 46rem) {
  .archive-table-head { display: none; }
  .archive-row { grid-template-columns: minmax(0, 1fr) auto; }
  .archive-row > span:not(.archive-chevron) { grid-column: 1; }
  .archive-chevron { grid-area: 1 / 2; }
}
</style>
