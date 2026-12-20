<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import BoardEditor from './BoardEditor.vue'
import TaskCopyActions from './TaskCopyActions.vue'
import TaskDiscussionTabs from './TaskDiscussionTabs.vue'
import TaskFieldValues from './TaskFieldValues.vue'
import TaskParentLink from './TaskParentLink.vue'
import TaskPanel from './TaskPanel.vue'
import TaskRelationships from './TaskRelationships.vue'
import TaskCompletionButton from './TaskCompletionButton.vue'
import TaskCompletionNotice from './TaskCompletionNotice.vue'
import type { TaskCompletionWrites } from './taskCompletionWrites'
import { editTaskById, getTaskById, ProjectRequestError, type ProjectFields, type TaskDetails } from './projectApi'
import type { TaskFieldWrites } from './taskFieldWrites'

const props = defineProps<{ taskId: number; projectId: string; accountId: number; completion: TaskCompletionWrites
  fieldWrites: TaskFieldWrites; fieldRevision: number; readOnly?: boolean }>()
const emit = defineEmits<{
  dismiss: []; navigate: [id: number, returnFocus?: number | string]; changed: []; unauthenticated: []; 'session-changed': []
}>()
const task = ref<TaskDetails>()
const editing = ref(false)
const pending = ref(false)
const error = ref('')
const notice = ref('')
const revision = ref(0)
const controller = new AbortController()
const placement = computed(() => task.value?.placements.find(item => String(item.projectId) === props.projectId) ?? task.value?.placements[0])
const viewOnly = computed(() => !!(props.readOnly || task.value?.readOnly || task.value?.archivedAt))

function report(failure: unknown) {
  if (failure instanceof ProjectRequestError && failure.code === 'session_changed') emit('session-changed')
  else if (failure instanceof ProjectRequestError && failure.status === 401) emit('unauthenticated')
  else error.value = 'Не удалось сохранить задачу. Попробуйте ещё раз.'
}

async function load() {
  error.value = ''
  try {
    task.value = await getTaskById(String(props.taskId), controller.signal)
  } catch (failure) {
    if (controller.signal.aborted) return
    task.value = undefined
    if (failure instanceof ProjectRequestError && failure.status === 401) emit('unauthenticated')
    else error.value = failure instanceof ProjectRequestError && failure.status === 404
      ? 'Задача недоступна.' : 'Не удалось загрузить задачу.'
  }
}

async function edit(fields: Partial<ProjectFields>) {
  if (pending.value) return
  pending.value = true
  error.value = ''
  try {
    const saved = await editTaskById(props.taskId, fields, props.accountId)
    if (!controller.signal.aborted && task.value) {
      Object.assign(task.value, saved)
      editing.value = false
      revision.value++
      emit('changed')
    }
  } catch (failure) {
    if (!controller.signal.aborted) report(failure)
  } finally { pending.value = false }
}

async function relationshipsChanged() {
  await load()
  revision.value++
  notice.value = 'Связи и размещения обновлены.'
  emit('changed')
}

onMounted(load)
onBeforeUnmount(() => controller.abort())
</script>

<template>
  <TaskPanel :title="task?.name ?? 'Задача'" :task-name="task?.name ?? 'Задача'"
    :task-reference="placement?.key ?? 'ID ' + taskId"
    :section="task?.archivedAt ? 'В архиве' : (placement?.sectionName ?? (task ? 'Только у родителя' : ''))"
    :pending="pending" :editing="editing" :tabbed="!!task && !editing" @dismiss="!pending && emit('dismiss')">
    <template v-if="task && !editing" #completion>
      <TaskCompletionButton v-if="!viewOnly" :task="task" :completion="completion" source="related-panel" :disabled="pending" />
      <span v-else>{{ task.completed ? 'Выполнена' : 'Не выполнена' }}</span>
    </template>
    <template v-if="task && !viewOnly && !editing" #completion-problem>
      <TaskCompletionNotice :task-id="task.id" :completion="completion" source="related-panel" />
    </template>
    <template v-if="task?.parent && !editing" #relationship>
      <TaskParentLink :task="task" :project-id="projectId" in-panel @navigate="(id, focus) => emit('navigate', id, focus)" />
    </template>
    <BoardEditor v-if="task && editing && !viewOnly" title="Редактирование задачи" submit-label="Сохранить задачу"
      :initial="task" task pane :pending="pending" :error="error" @cancel="editing = false" @submit="edit" />
    <TaskDiscussionTabs v-else-if="task" in-panel :task-id="taskId" :account-id="accountId" :history-revision="revision + fieldRevision + completion.revision(taskId)"
      :read-only="viewOnly" @unauthenticated="emit('unauthenticated')">
      <p class="related-description">{{ task.description || 'Описание пока не добавлено.' }}</p>
      <TaskFieldValues :task-id="taskId" :writes="fieldWrites" :read-only="viewOnly"
        @unauthenticated="emit('unauthenticated')" />
      <TaskRelationships :task="task" :project-id="projectId" :account-id="accountId" in-panel
        :completion="completion" :read-only="viewOnly" @navigate="(id, focus) => emit('navigate', id, focus)" @changed="relationshipsChanged"
        @unauthenticated="emit('unauthenticated')" @session-changed="emit('session-changed')" />
      <p v-if="notice" class="relationship-message" role="status">{{ notice }}</p>
    </TaskDiscussionTabs>
    <p v-else-if="error" class="message" role="alert">{{ error }}</p>
    <p v-else role="status">Загружаем задачу…</p>
    <template v-if="task && !editing" #footer>
      <button v-if="!viewOnly" type="button" class="button button-primary" @click="editing = true">Редактировать</button>
      <TaskCopyActions class="related-copy" :task-id="taskId" compact />
    </template>
  </TaskPanel>
</template>

<style scoped>
.related-description { margin: 0 0 .65rem; white-space: pre-wrap; overflow-wrap: anywhere; }
.related-copy { margin-top: .55rem; }
.relationship-message { font-size: .875rem; color: var(--color-success); }
</style>
