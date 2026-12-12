<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue'
import { getTaskById, ProjectRequestError, type TaskDetails, type TaskField } from './projectApi'
import TaskCopyActions from './TaskCopyActions.vue'
import TaskDiscussionTabs from './TaskDiscussionTabs.vue'
import TaskFieldValues from './TaskFieldValues.vue'
import { useTaskFieldWrites } from './taskFieldWrites'

const props = defineProps<{ taskId: string; accountId: number }>()
const emit = defineEmits<{ unauthenticated: []; 'session-changed': [] }>()
const task = ref<TaskDetails | null>(null)
const loading = ref(true)
const missing = ref(false)
const historyRevision = ref(0)
const taskFields = ref<TaskField[]>()
const fieldWrites = useTaskFieldWrites(props.accountId, (taskId, fields) => {
  acceptFields(taskId, fields)
  historyRevision.value++
}, failure => {
  if (failure.code === 'session_changed') emit('session-changed')
  else emit('unauthenticated')
})
const controller = new AbortController()

function acceptFields(taskId: number, fields: TaskField[]) {
  if (task.value?.id === taskId) taskFields.value = fields
}

async function loadTask() {
  loading.value = true
  try {
    task.value = await getTaskById(props.taskId, controller.signal)
  } catch (error) {
    if (controller.signal.aborted) return
    if (error instanceof ProjectRequestError) {
      if (error.status === 401) emit('unauthenticated')
      if (error.status === 404) missing.value = true
    }
  } finally {
    loading.value = false
  }
}

onMounted(loadTask)
onBeforeUnmount(() => controller.abort())
</script>

<template>
  <article class="surface task-page">
    <p v-if="loading" class="task-state" role="status">Загружаем задачу…</p>
    <template v-else-if="task">
      <header>
        <p class="task-id">ID {{ task.id }}</p>
        <h2>{{ task.name }}</h2>
      </header>
      <h3>Описание</h3>
      <p v-if="task.description" class="task-description">{{ task.description }}</p>
      <p v-else class="task-description empty">Описание пока не добавлено.</p>
      <TaskFieldValues :task-id="task.id" :initial="taskFields" :write="fieldWrites.states.get(task.id)"
        @values="acceptFields" @save="fieldWrites.save" @unauthenticated="emit('unauthenticated')" />
      <footer>
        <TaskCopyActions :task-id="task.id" />
      </footer>
      <TaskDiscussionTabs class="page-discussion" :task-id="task.id" :account-id="accountId" :history-revision="historyRevision"
        @unauthenticated="emit('unauthenticated')" />
    </template>
    <p v-else-if="missing" class="message task-state" role="alert">Задача недоступна.</p>
    <template v-else>
      <p class="message task-state" role="alert">Не удалось загрузить задачу.</p>
      <button class="button" type="button" @click="loadTask">Повторить</button>
    </template>
  </article>
</template>

<style scoped>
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

@media (max-width: 50rem) {
  .task-page {
    margin: 1rem var(--page-gutter) 2rem;
  }

  .task-page h3 {
    margin-top: 1rem;
  }

  .task-page footer, .page-discussion {
    margin-top: 1rem;
  }
}
</style>
