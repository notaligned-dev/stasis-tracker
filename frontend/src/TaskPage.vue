<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, useTemplateRef } from 'vue'
import { getTaskById, editTaskById, ProjectRequestError, restoreTask, type ProjectFields, type TaskDetails, type TaskField } from './projectApi'
import TaskParentLink from './TaskParentLink.vue'
import BoardEditor from './BoardEditor.vue'
import TaskRelationships from './TaskRelationships.vue'
import TaskCompletionButton from './TaskCompletionButton.vue'
import TaskCompletionNotice from './TaskCompletionNotice.vue'
import { useTaskCompletion } from './taskCompletionWrites'
import TaskActionMenu from './TaskActionMenu.vue'
import TaskCopyActions from './TaskCopyActions.vue'
import TaskDeleteDialog from './TaskDeleteDialog.vue'
import TaskDiscussionTabs from './TaskDiscussionTabs.vue'
import TaskFieldValues from './TaskFieldValues.vue'
import { useTaskFieldWrites } from './taskFieldWrites'

const props = defineProps<{ taskId: string; accountId: number; archiveProjectId?: string }>()
const emit = defineEmits<{ unauthenticated: []; 'session-changed': [] }>()
const task = ref<TaskDetails | null>(null)
const loading = ref(true)
const missing = ref(false)
const restoring = ref(false)
const restoreError = ref('')
const editing = ref(false)
const saving = ref(false)
const editError = ref('')
const deleteDialog = ref<{ taskId: number; projectId: number }>()
const deleteMenu = useTemplateRef('deleteMenu')
const article = useTemplateRef('article')
const origin = computed(() => task.value?.placements.find(placement => String(placement.projectId) === props.archiveProjectId)
  ?? task.value?.placements[0])
const projectReadOnly = computed(() => !!(task.value?.readOnly || (props.archiveProjectId && origin.value?.projectArchived)))
const readOnly = computed(() => projectReadOnly.value || !!task.value?.archivedAt)
const cannotRestore = computed(() => projectReadOnly.value || !!task.value?.placements.some(placement => placement.projectArchived))
const historyRevision = ref(0)
const taskFields = ref<TaskField[]>()
const fieldWrites = useTaskFieldWrites(props.accountId, (taskId, fields) => {
  acceptFields(taskId, fields)
  historyRevision.value++
}, failure => {
  if (failure.code === 'session_changed') emit('session-changed')
  else emit('unauthenticated')
})
const completion = useTaskCompletion(props.accountId, failure => {
  if (failure.code === 'session_changed') emit('session-changed')
  else emit('unauthenticated')
})
const controller = new AbortController()

function acceptFields(taskId: number, fields: TaskField[]) {
  if (task.value?.id === taskId) taskFields.value = fields
}

async function loadTask(showLoading = true) {
  loading.value = showLoading
  if (showLoading) taskFields.value = undefined
  missing.value = false
  try {
    const result = await getTaskById(props.taskId, controller.signal)
    task.value = props.archiveProjectId && !result.placements.some(placement => String(placement.projectId) === props.archiveProjectId)
      ? null : result
    missing.value = task.value === null
  } catch (error) {
    if (controller.signal.aborted) return
    task.value = null
    if (error instanceof ProjectRequestError) {
      if (error.status === 401) emit('unauthenticated')
      if (error.status === 404) missing.value = true
    }
  } finally {
    loading.value = false
  }
}

async function restore() {
  if (!task.value?.archivedAt || !origin.value || restoring.value || cannotRestore.value) return
  restoring.value = true
  restoreError.value = ''
  try {
    await restoreTask(task.value.id, props.accountId)
    if (!controller.signal.aborted) {
      window.location.assign('/projects/' + origin.value.projectId + '/board?restored=1')
    }
  } catch (failure) {
    if (failure instanceof ProjectRequestError && failure.code === 'session_changed') emit('session-changed')
    else if (failure instanceof ProjectRequestError && failure.status === 401) emit('unauthenticated')
    else {
      restoreError.value = 'Не удалось выполнить действие. Обновите страницу и попробуйте ещё раз.'
      await loadTask()
    }
  } finally {
    restoring.value = false
  }
}

function openDelete() {
  if (task.value?.deleteConfirmation && origin.value && !restoring.value) {
    deleteDialog.value = { taskId: task.value.id, projectId: origin.value.projectId }
  }
}

async function cancelDelete() {
  deleteDialog.value = undefined
  await nextTick()
  deleteMenu.value?.focusTrigger()
}

function invalidateTask() {
  task.value = null
  taskFields.value = undefined
  restoreError.value = ''
}

async function refreshAfterDeleteFailure() {
  deleteDialog.value = undefined
  await loadTask()
  await nextTick()
  article.value?.focus()
}

function returnAfterDelete() {
  if (!deleteDialog.value) return
  const { projectId } = deleteDialog.value
  invalidateTask()
  window.location.replace('/projects/' + projectId + '/archive?deleted=1')
}


async function saveTask(fields: Partial<ProjectFields>) {
  if (!task.value || saving.value) return
  const id = task.value.id
  saving.value = true
  editError.value = ''
  try {
    const updated = await editTaskById(id, fields, props.accountId)
    if (!controller.signal.aborted && task.value?.id === id) {
      Object.assign(task.value, updated)
      historyRevision.value++
      editing.value = false
      await nextTick()
      article.value?.focus({ preventScroll: true })
    }
  } catch (failure) {
    if (controller.signal.aborted) return
    if (failure instanceof ProjectRequestError && failure.code === 'session_changed') emit('session-changed')
    else if (failure instanceof ProjectRequestError && failure.status === 401) emit('unauthenticated')
    else if (failure instanceof ProjectRequestError && failure.status === 404) await loadTask()
    else editError.value = 'Не удалось сохранить задачу. Попробуйте ещё раз.'
  } finally {
    saving.value = false
  }
}

async function relationshipsChanged() {
  await loadTask(false)
  historyRevision.value++
}

async function focusReturnedSubtask() {
  await loadTask()
  const id = window.location.hash.match(/^#subtask-[1-9]\d*$/)?.[0].slice(1)
  if (id) {
    await nextTick()
    document.getElementById(id)?.focus()
  }
}

onMounted(focusReturnedSubtask)
onBeforeUnmount(() => controller.abort())
</script>

<template>
  <div class="task-page-shell" :class="{ 'archive-task-shell': task?.archivedAt }">
  <a v-if="task?.archivedAt && origin" class="back-link archive-back" :href="'/projects/' + origin.projectId + '/archive'">‹ Архив задач</a>
  <article v-if="task || !deleteDialog" ref="article" class="surface task-page" tabindex="-1"
    :class="{ 'archive-task-page': task?.archivedAt, 'with-delete-menu': task?.deleteConfirmation }">
    <p v-if="loading" class="task-state" role="status">Загружаем задачу…</p>
    <template v-else-if="task">
      <header>
        <TaskParentLink v-if="task.parent" class="direct-parent" :task="task" :project-id="archiveProjectId" />
        <div class="task-page-meta">
        <p class="task-id">{{ task.archivedAt ? origin?.key ?? 'ID ' + task.id : 'ID ' + task.id }}
          <span v-if="task.archivedAt" class="tag archive-tag">В архиве</span>
          <span v-if="projectReadOnly" class="tag archive-tag">Проект в архиве · Только чтение</span>
          <span v-if="readOnly" class="archived-completion">
            <span class="archived-mark" :class="{ 'is-completed': completion.isCompleted(task) }" aria-hidden="true">{{ completion.isCompleted(task) ? '✓' : '' }}</span>
            {{ completion.isCompleted(task) ? 'Выполнена' : 'Не выполнена' }}
          </span>
        </p>
        <TaskCompletionButton v-if="!readOnly && !editing" :task="task" :completion="completion" source="page" />
        </div>
        <h2>{{ task.name }}</h2>
        <TaskCompletionNotice v-if="!readOnly && !editing" :task-id="task.id" :completion="completion" source="page" />
      </header>
      <BoardEditor v-if="editing && !readOnly" title="Редактирование задачи" submit-label="Сохранить задачу"
        :initial="task" task :pending="saving" :error="editError" @cancel="editing = false" @submit="saveTask" />
      <template v-else>
      <h3 v-if="!task.archivedAt">Описание</h3>
      <p v-if="task.description" class="task-description">{{ task.description }}</p>
      <p v-else class="task-description empty">Описание пока не добавлено.</p>
      <p v-if="restoreError" class="message" role="alert">{{ restoreError }}</p>
      <TaskFieldValues :task-id="task.id" :initial="taskFields" :writes="fieldWrites" :read-only="readOnly"
        @values="acceptFields" @unauthenticated="emit('unauthenticated')" />
      <TaskRelationships :task="task" :account-id="accountId" :project-id="archiveProjectId"
        :completion="completion" :read-only="readOnly" @changed="relationshipsChanged" @unauthenticated="emit('unauthenticated')" @session-changed="emit('session-changed')" />
      <footer v-if="!task.archivedAt">
        <button v-if="!readOnly" class="button button-primary direct-edit" type="button" @click="editError = ''; editing = true">Редактировать</button>
        <TaskCopyActions :task-id="task.id" />
      </footer>
      <TaskDiscussionTabs class="page-discussion" :task-id="task.id" :account-id="accountId" :history-revision="historyRevision + completion.revision(task.id)" :read-only="readOnly"
        @unauthenticated="emit('unauthenticated')" />
      <div v-if="task.archivedAt && origin && !cannotRestore" class="archive-restore">
        <button class="button button-primary" type="button" :disabled="restoring" @click="restore">
          {{ restoring ? 'Восстанавливаем…' : 'Восстановить' }}
        </button>
        <TaskActionMenu v-if="task.deleteConfirmation" ref="deleteMenu" :task-id="task.id" :task-name="task.name"
          :disabled="restoring" id-prefix="archive-task" archived @delete="openDelete" />
      </div>
      </template>
    </template>
    <p v-else-if="missing" class="message task-state" role="alert">Задача недоступна.</p>
    <template v-else>
      <p class="message task-state" role="alert">Не удалось загрузить задачу.</p>
      <button class="button" type="button" @click="loadTask()">Повторить</button>
    </template>
  </article>
  <TaskDeleteDialog v-if="deleteDialog" :task-id="deleteDialog.taskId" :project-id="deleteDialog.projectId"
    :account-id="accountId" @cancel="cancelDelete" @invalidated="invalidateTask" @refresh="refreshAfterDeleteFailure"
    @complete="returnAfterDelete" @unauthenticated="emit('unauthenticated')" @session-changed="emit('session-changed')" />
  </div>
</template>

<style scoped>
.direct-edit, .direct-parent { margin-bottom: .6rem; }
.task-page {
  max-width: 48rem;
  margin: clamp(1.5rem, 3.5vw, 3rem) auto 2rem;
  padding: clamp(1.25rem, 3vw, 2rem);
  overflow-wrap: anywhere;
}

.task-id, .empty {
  color: var(--color-muted);
}

.task-id {
  margin: 0 0 0.6rem;
  font-size: 0.875rem;
}

.task-page-meta { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .5rem; margin-block-end: .6rem; }
.task-page-meta .task-id { margin: 0; }
.archived-completion { display: inline-flex; gap: .3rem; align-items: center; margin-inline-start: .45rem; }
.archived-mark { display: inline-grid; place-items: center; border: 1px solid var(--color-completion-outline); border-radius: 50%; width: .9rem; height: .9rem; line-height: 1; }
.archived-mark.is-completed { color: var(--color-completion-check-ink); background: var(--color-completion-check); border-color: transparent; }
.task-page h2 {
  margin: 0;
  font-size: clamp(1.7rem, 3vw, 2.25rem);
  line-height: 1.15;
}

.task-page h3 {
  margin: 1.5rem 0 0.45rem;
  font-size: 1rem;
}

.task-description {
  margin: 0;
  white-space: pre-wrap;
  line-height: 1.5;
}

.task-page footer {
  margin-top: 1.5rem;
  padding-top: 0.85rem;
  border-top: 1px solid var(--color-border);
}

.page-discussion {
  margin-top: 1.4rem;
}

.task-state {
  margin-top: 0;
}

.archive-task-shell { width: min(54rem, 100% - 2 * var(--page-gutter)); margin: clamp(1.25rem, 3vw, 2.5rem) auto; }
.archive-task-page { position: relative; max-width: none; margin: .85rem 0 0; }
.archive-task-page .task-description { margin-top: .75rem; color: var(--color-muted); }
.archive-tag { display: inline-block; margin-inline-start: .6rem; }
.archive-restore { display: flex; align-items: center; gap: .5rem; }
.archive-restore .button { min-height: 2.75rem; }
@media (min-width: 46.01rem) {
  .archive-task-page header { padding-inline-end: 10rem; }
  .archive-task-page.with-delete-menu header { padding-inline-end: 12rem; }
  .archive-restore { position: absolute; inset: clamp(1.25rem, 3vw, 2rem) clamp(1.25rem, 3vw, 2rem) auto auto; }
}
@media (max-width: 46rem) {
  .archive-restore { position: sticky; bottom: 0; margin-top: 1rem; padding-block: .7rem; background: var(--color-surface);
    border-top: 1px solid var(--color-border); }
  .archive-restore .button { flex: 1; }
}

@media (max-width: 50rem) {
  .task-page {
    margin: 1rem var(--page-gutter) 2rem;
  }
  .archive-task-page { margin: .85rem 0 0; }

  .task-page h3 {
    margin-top: 1rem;
  }

  .task-page footer, .page-discussion {
    margin-top: 1rem;
  }
}
</style>
