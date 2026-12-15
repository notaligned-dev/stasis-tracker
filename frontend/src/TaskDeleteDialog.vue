<script setup lang="ts">
import { nextTick, onBeforeUnmount, onMounted, ref, useId, useTemplateRef } from 'vue'
import { deleteArchivedTask, getTaskById, ProjectRequestError, type TaskDetails } from './projectApi'

const props = defineProps<{ taskId: number; projectId: number; accountId: number }>()
const emit = defineEmits<{ cancel: []; invalidated: []; refresh: []; complete: []; unauthenticated: []; 'session-changed': [] }>()
const dialog = useTemplateRef('dialog')
const safeAction = useTemplateRef('safeAction')
const titleId = useId()
const controller = new AbortController()
const plan = ref<{ task: TaskDetails; key: string; confirmation: string }>()
const pending = ref(false)
const denied = ref(false)

async function reject(failure?: unknown) {
  if (controller.signal.aborted) return
  if (failure instanceof ProjectRequestError && failure.code === 'session_changed') {
    emit('session-changed')
    return
  }
  if (failure instanceof ProjectRequestError && failure.status === 401) {
    emit('unauthenticated')
    return
  }
  plan.value = undefined
  denied.value = true
  emit('invalidated')
  await nextTick()
  safeAction.value?.focus()
}

async function prepare() {
  try {
    const task = await getTaskById(String(props.taskId), controller.signal)
    const origin = task.placements.find(({ projectId }) => projectId === props.projectId)
    if (!task.archivedAt || !task.deleteConfirmation || !origin) {
      await reject()
      return
    }
    plan.value = { task, key: origin.key ?? 'ID ' + task.id, confirmation: task.deleteConfirmation }
  } catch (failure) {
    await reject(failure)
  }
}

async function confirm() {
  if (!plan.value || pending.value) return
  pending.value = true
  try {
    await deleteArchivedTask(props.taskId, props.accountId, plan.value.confirmation)
    if (!controller.signal.aborted) emit('complete')
  } catch (failure) {
    pending.value = false
    await reject(failure)
  }
}

function cancel() {
  if (pending.value) return
  if (denied.value) emit('refresh')
  else emit('cancel')
}

onMounted(() => {
  dialog.value?.showModal()
  void prepare()
})
onBeforeUnmount(() => controller.abort())
</script>

<template>
  <dialog ref="dialog" class="surface delete-dialog" :aria-labelledby="titleId" @cancel.prevent="cancel">
    <header>
      <h2 :id="titleId">{{ denied ? 'Действие недоступно' : 'Удалить задачу навсегда?' }}</h2>
      <button v-if="!denied" class="icon-button" type="button" aria-label="Закрыть" :disabled="pending" @click="cancel">×</button>
    </header>
    <form @submit.prevent="confirm">
      <div v-if="denied" role="alert">
        <p class="delete-error">Не удалось удалить задачу.</p>
        <p>Обновите карточку, чтобы увидеть её текущее состояние.</p>
      </div>
      <template v-else-if="plan">
        <div class="delete-task">
          <strong>{{ plan.task.name }}</strong>
          <small>{{ plan.key }}</small>
        </div>
        <p>Задача исчезнет со всех досок и из их архивов вместе с полями, комментариями и историей. Восстановить её будет нельзя.</p>
        <ul class="delete-placements">
          <li v-for="placement in plan.task.placements" :key="placement.projectId">
            <strong>{{ placement.projectName }}</strong><span>{{ placement.sectionName }}</span>
          </li>
        </ul>
        <template v-if="plan.task.deleteSubtasks?.length">
          <p><strong>Внутренние подзадачи, которые будут удалены</strong></p>
          <ul class="delete-placements">
            <li v-for="child in plan.task.deleteSubtasks" :key="child.id">ID {{ child.id }} · {{ child.name }}</li>
          </ul>
          <p>Чтобы сохранить подзадачу, отмените удаление, восстановите родителя и добавьте её на доску.</p>
        </template>
        <p>Подзадачи со своим размещением останутся на досках. Связь с этой задачей будет удалена.</p>
      </template>
      <p v-else role="status">Проверяем доступность удаления…</p>
      <footer>
        <button ref="safeAction" class="button" type="button" autofocus :disabled="pending" @click="cancel">
          {{ denied ? 'Обновить карточку' : 'Отмена' }}
        </button>
        <button v-if="plan" class="button button-danger" type="submit" :disabled="pending">
          {{ pending ? 'Удаляем…' : 'Удалить навсегда' }}
        </button>
      </footer>
    </form>
  </dialog>
</template>

<style scoped>
.delete-dialog {
  color: var(--color-text);
  width: min(34rem, calc(100vw - 1.5rem));
  max-width: calc(100vw - 1.5rem);
  max-height: calc(100dvh - 1.5rem);
  padding: 1rem;
  overflow: auto;
  overflow-wrap: anywhere;
}
.delete-dialog::backdrop { background: rgb(10 16 24 / 58%); }
header, footer { display: flex; align-items: center; gap: .65rem; }
header { justify-content: space-between; min-height: 2.25rem; }
h2 { font-size: 1.25rem; margin: 0; }
p { margin: .8rem 0; color: var(--color-muted); line-height: 1.45; }
.delete-task { display: grid; gap: .25rem; margin-top: .75rem; }
.delete-task small, .delete-placements span { color: var(--color-muted); }
.delete-placements { display: grid; gap: .4rem; margin: 0; padding: 0; list-style: none; }
.delete-placements li {
  display: grid;
  gap: .15rem;
  padding: .45rem .75rem;
  background: var(--color-column);
  border: 1px solid var(--color-border);
  border-radius: .45rem;
  font-size: .9rem;
  line-height: 1.4;
}
.delete-error { color: var(--color-danger); margin-bottom: .35rem; }
.delete-error + p { margin-top: 0; }
footer { justify-content: flex-end; flex-wrap: wrap; margin-top: 1.1rem; padding-top: .85rem; border-top: 1px solid var(--color-border); }
footer .button { min-height: 2.75rem; }
</style>
