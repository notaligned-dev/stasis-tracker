<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, useId, useTemplateRef } from 'vue'
import { archiveTask, getTaskById, prepareArchiveAction, ProjectRequestError, removePlacement, type BoardTask, type TaskArchiveAction, type TaskPlacement } from './projectApi'

const props = defineProps<{ projectId: string; accountId: number; task: BoardTask; unplace: boolean }>()
const emit = defineEmits<{
  cancel: []; complete: [archived: boolean, remaining: TaskPlacement[]]; unauthenticated: []; 'session-changed': []
}>()
const dialog = useTemplateRef('dialog')
const titleId = useId()
const plan = ref<{ action: TaskArchiveAction; placements: TaskPlacement[] }>()
const loading = ref(true)
const pending = ref(false)
const error = ref(false)
const controller = new AbortController()
const isRemoval = computed(() => plan.value ? plan.value.action === 'unplace' : props.unplace)
const destinations = computed(() => (plan.value?.placements ?? [])
  .filter(placement => !isRemoval.value || String(placement.projectId) !== props.projectId))
const source = computed(() => plan.value?.placements.find(placement => String(placement.projectId) === props.projectId))

function failed(failure: unknown) {
  if (controller.signal.aborted) return
  if (failure instanceof ProjectRequestError && failure.code === 'session_changed') emit('session-changed')
  else if (failure instanceof ProjectRequestError && failure.status === 401) emit('unauthenticated')
  else {
    plan.value = undefined
    error.value = true
  }
}

async function prepare() {
  try {
    plan.value = await prepareArchiveAction(props.projectId, props.task.id, props.unplace, controller.signal)
  } catch (failure) {
    failed(failure)
  } finally {
    loading.value = false
  }
}

async function confirm() {
  if (!plan.value || pending.value) return
  const archived = !isRemoval.value
  pending.value = true
  try {
    let remaining: TaskPlacement[] = []
    if (archived) await archiveTask(props.task.id, props.accountId, plan.value.placements)
    else {
      await removePlacement(props.projectId, props.task.id, props.accountId)
      const current = await getTaskById(String(props.task.id), controller.signal).catch(() => undefined)
      remaining = current?.archivedAt ? [] : current?.placements ?? []
    }
    if (!controller.signal.aborted) emit('complete', archived, remaining)
  } catch (failure) {
    failed(failure)
  } finally {
    pending.value = false
  }
}

function cancel() {
  if (!pending.value) emit('cancel')
}

onMounted(() => {
  dialog.value?.showModal()
  void prepare()
})
onBeforeUnmount(() => controller.abort())
</script>

<template>
  <dialog ref="dialog" class="surface archive-dialog" :aria-labelledby="titleId" @cancel.prevent="cancel">
    <header>
      <h2 :id="titleId">{{ error ? 'Действие недоступно' : isRemoval ? 'Убрать задачу с доски?' : 'Архивировать задачу?' }}</h2>
      <button class="icon-button" type="button" aria-label="Закрыть" :disabled="pending" @click="cancel">×</button>
    </header>
    <form @submit.prevent="confirm">
      <p v-if="loading" role="status">Проверяем размещение задачи…</p>
      <div v-else-if="error" role="alert" class="archive-error">
        <p>Не удалось выполнить действие. Обновите страницу и попробуйте ещё раз.</p>
      </div>
      <template v-else-if="plan">
        <p class="archive-task-title">{{ task.name }}</p>
        <p v-if="isRemoval">Снимем размещение на доске «{{ source?.projectName }}». Задача останется активной на другой доске.</p>
        <p v-else-if="plan.action === 'archive-last'">Это единственная доска задачи. Задачу можно будет восстановить из архива в ту же колонку.</p>
        <p v-else>Задача исчезнет из активных видов. Поля, комментарии и история останутся в архиве.</p>
        <p v-if="!isRemoval">Подзадачи без своего размещения уйдут в архив вместе с ней. Задачи на досках сохранят своё состояние и связь.</p>
        <ul class="archive-destinations">
          <li v-for="placement in destinations" :key="placement.projectId">
            <strong>{{ placement.projectName }}</strong><span>{{ placement.sectionName }}</span>
          </li>
        </ul>
      </template>
      <footer>
        <button class="button" type="button" autofocus :disabled="pending" @click="cancel">{{ error ? 'Закрыть' : 'Отмена' }}</button>
        <button v-if="plan" class="button button-primary" type="submit" :disabled="pending">
          {{ pending ? 'Сохранение…' : isRemoval ? 'Убрать с доски' : 'Архивировать' }}
        </button>
      </footer>
    </form>
  </dialog>
</template>

<style scoped>
.archive-dialog { color: var(--color-text); width: min(34rem, calc(100vw - 1.5rem)); max-height: calc(100dvh - 1.5rem);
  padding: 1rem; overflow: auto; overflow-wrap: anywhere; }
.archive-dialog::backdrop { background: rgb(10 16 24 / 58%); }
header, footer { display: flex; align-items: center; gap: .65rem; }
header { justify-content: space-between; }
h2 { font-size: 1.25rem; margin: 0; }
p { color: var(--color-muted); line-height: 1.45; }
.archive-task-title { margin-bottom: .35rem; color: var(--color-text); font-weight: 700; }
.archive-error p { color: var(--color-danger); }
.archive-destinations { display: grid; gap: .4rem; margin: 0; padding: 0; list-style: none; }
.archive-destinations li { display: grid; gap: .2rem; padding: .6rem .75rem; background: var(--color-column);
  border: 1px solid var(--color-border); border-radius: .45rem; font-size: .9rem; }
.archive-destinations span { color: var(--color-muted); }
footer { justify-content: flex-end; flex-wrap: wrap; margin-top: 1.2rem; padding-top: .85rem; border-top: 1px solid var(--color-border); }
footer .button { min-height: 2.75rem; }
</style>
