<script setup lang="ts">
import type { TaskCompletionWrites } from './taskCompletionWrites'
import { nextTick, onBeforeUnmount, onMounted, ref, useId, useTemplateRef } from 'vue'
import TaskRelationInput from './TaskRelationInput.vue'
import TaskRelationTarget from './TaskRelationTarget.vue'
import { addTaskRelation, listTaskRelations, ProjectRequestError, removeTaskRelation, type TaskDetails, type TaskRelation, type TaskRelationType } from './projectApi'
import { taskRelationLabels } from './taskRelationLabels'

const props = defineProps<{ task: TaskDetails; accountId: number; projectId?: string; inPanel?: boolean; focusRelation?: string; completion?: TaskCompletionWrites; readOnly?: boolean }>()
const emit = defineEmits<{ navigate: [id: number, returnFocus: string]; changed: []; unauthenticated: []; 'session-changed': [] }>()
const isCompleted = (task: TaskRelation['task']) => props.completion?.isCompleted(task) ?? !!task.completed
const titleId = useId()
const dialogId = useId()
const section = useTemplateRef('section')
const form = useTemplateRef('form')
const dialog = useTemplateRef('dialog')
const turning = ref<TaskRelation>()
const relations = ref<TaskRelation[]>([])
const ready = ref(false)
const pending = ref(false)
const loadError = ref('')
const error = ref('')
const formRevision = ref(0)
let request: AbortController | undefined
let active = true
let restoreLinkFocus = true
let opener: HTMLElement | null = null

function notifySession(failure: unknown) {
  if (!(failure instanceof ProjectRequestError)) return false
  if (failure.code === 'session_changed') emit('session-changed')
  else if (failure.status === 401) emit('unauthenticated')
  else return false
  return true
}

async function load() {
  request?.abort()
  const controller = new AbortController()
  request = controller
  loadError.value = ''
  try {
    const result = await listTaskRelations(props.task.id, controller.signal)
    if (controller.signal.aborted) return
    relations.value = result
    ready.value = true
    if (restoreLinkFocus && props.focusRelation) {
      restoreLinkFocus = false
      await nextTick()
      document.getElementById(props.focusRelation)?.focus()
    }
  } catch (failure) {
    if (controller.signal.aborted) return
    ready.value = false
    relations.value = []
    turning.value = undefined
    if (!notifySession(failure)) {
      loadError.value = failure instanceof ProjectRequestError && failure.status === 404
        ? 'Связанные задачи недоступны.' : 'Не удалось загрузить связанные задачи.'
    }
  }
}

function refreshVisible() {
  if (!pending.value) void load()
}

async function unavailable() {
  form.value?.clearSelection()
  turning.value = undefined
  relations.value = []
  await load()
}

async function save(type: TaskRelationType, taskId: number) {
  if (pending.value) return
  pending.value = true
  error.value = ''
  try {
    await addTaskRelation(props.task.id, taskId, type, props.accountId)
    if (!active) return
    formRevision.value++
    await load()
    emit('changed')
    await nextTick()
    form.value?.focus()
  } catch (failure) {
    if (!active || notifySession(failure)) return
    error.value = failure instanceof ProjectRequestError && failure.status === 404
      ? 'Задача больше недоступна. Выберите другую.'
      : failure instanceof ProjectRequestError && failure.status === 409
        ? 'Связь недоступна. Выберите другой тип или задачу.'
        : 'Не удалось подтвердить создание связи.'
    await unavailable()
  } finally { pending.value = false }
}

function navigate(event: MouseEvent, target: number) {
  if (!props.inPanel || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || event.button !== 0) return
  event.preventDefault()
  emit('navigate', target, 'relation-' + props.task.id)
}

async function ask(relation: TaskRelation, event: MouseEvent) {
  if (pending.value) return
  const details = (event.currentTarget as HTMLElement).closest('details')
  opener = details?.querySelector('summary') ?? null
  if (details) details.open = false
  turning.value = relation
  error.value = ''
  await nextTick()
  dialog.value?.showModal()
}

function escapeMenu(event: KeyboardEvent) {
  const details = event.currentTarget as HTMLDetailsElement
  if (!details.open) return
  event.stopPropagation()
  details.open = false
  details.querySelector('summary')?.focus()
}

async function closeDialog() {
  dialog.value?.close()
  turning.value = undefined
  await nextTick()
  if (opener?.isConnected) opener.focus()
  else section.value?.focus({ preventScroll: true })
}

async function confirmRemoval() {
  if (!turning.value || pending.value) return
  pending.value = true
  try {
    await removeTaskRelation(props.task.id, turning.value.id, props.accountId)
    if (!active) return
    await load()
    await closeDialog()
    emit('changed')
  } catch (failure) {
    if (!active || notifySession(failure)) return
    error.value = 'Не удалось подтвердить снятие связи.'
    await closeDialog()
    await unavailable()
  } finally { pending.value = false }
}

onMounted(() => {
  void load()
  window.addEventListener('focus', refreshVisible)
  window.addEventListener('pageshow', refreshVisible)
})
onBeforeUnmount(() => {
  active = false
  request?.abort()
  window.removeEventListener('focus', refreshVisible)
  window.removeEventListener('pageshow', refreshVisible)
})
</script>

<template>
  <section ref="section" class="task-relations" :aria-labelledby="titleId" tabindex="-1">
    <h3 :id="titleId">Связанные задачи</h3>
    <ul v-if="relations.length" class="relation-list">
      <li v-for="relation in relations" :key="relation.id">
        <span class="relation-type">{{ taskRelationLabels[relation.type] }}</span>
        <a :id="'relation-' + relation.task.id" :href="'/tasks/' + relation.task.id" @click="navigate($event, relation.task.id)">
          <TaskRelationTarget :task="relation.task" :project-id="projectId" />
        </a>
        <small v-if="relation.task.archivedAt" class="relation-archive">В архиве</small>
        <span v-else-if="relation.type === 'waits_for'" class="relation-completion"
          :class="{ 'is-completed': isCompleted(relation.task) }" role="img" :aria-label="isCompleted(relation.task) ? 'Выполнена' : 'Открыта'">
          <svg v-if="isCompleted(relation.task)" viewBox="0 0 16 16" aria-hidden="true" fill="none">
            <path d="m4 8 2.5 2.5L12 5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" />
          </svg>
        </span>
        <details v-if="!readOnly && !task.archivedAt && !relation.task.archivedAt && !relation.task.readOnly" class="relation-menu" @keydown.esc="escapeMenu">
          <summary class="icon-button" :aria-label="'Действия связи с задачей «' + relation.task.name + '»'">⋯</summary>
          <div class="relation-actions">
            <button type="button" :disabled="pending" @click="ask(relation, $event)">Снять связь…</button>
          </div>
        </details>
      </li>
    </ul>
    <p v-else-if="ready && (readOnly || task.archivedAt)" class="relation-note">Связей пока нет.</p>
    <TaskRelationInput v-if="ready && !readOnly && !task.archivedAt" ref="form" :key="formRevision" :task-id="task.id"
      :project-id="projectId" :pending="pending" @save="save" @unavailable="unavailable"
      @unauthenticated="emit('unauthenticated')" />
    <p v-if="error" class="relation-error" role="alert">{{ error }}</p>
    <template v-if="loadError">
      <p class="relation-error" role="alert">{{ loadError }}</p>
      <button class="button" type="button" @click="load()">Повторить</button>
    </template>
    <dialog v-if="turning" ref="dialog" class="surface relation-dialog" :aria-labelledby="dialogId"
      @keydown.esc.stop @cancel.prevent="!pending && closeDialog()">
      <h2 :id="dialogId">Снять связь?</h2>
      <p class="dialog-source">{{ task.name }}</p>
      <div class="dialog-relation">
        <span>{{ taskRelationLabels[turning.type] }}</span>
        <TaskRelationTarget :task="turning.task" :project-id="projectId" />
      </div>
      <p>Обе задачи останутся на месте.</p>
      <div class="relation-dialog-actions">
        <button class="button" autofocus type="button" :disabled="pending" @click="closeDialog">Отмена</button>
        <button class="button button-danger" type="button" :disabled="pending" @click="confirmRemoval">Снять связь</button>
      </div>
    </dialog>
  </section>
</template>

<style scoped>
.task-relations { border-top: 1px solid var(--color-border); margin-top: .75rem; padding-top: .7rem; }
h3 { margin: 0; font-size: 1rem; }
.relation-list { list-style: none; padding: 0; margin: .35rem 0 0; }
.relation-list li, .dialog-relation { display: flex; gap: .4rem; align-items: center; min-width: 0; font-size: .875rem; }
.relation-list li { min-height: 2.35rem; border-bottom: 1px solid var(--color-border); }
.relation-type, .dialog-relation > span:first-child { flex: 0 0 5.55rem; white-space: nowrap; }
.relation-list a { flex: 1; min-width: 0; color: var(--color-accent); text-decoration: none; font-weight: 600; }
.relation-list a:hover { text-decoration: underline; }
.relation-archive { color: var(--color-muted); flex: none; white-space: nowrap; }
.relation-completion { display: grid; place-items: center; flex: none; width: .9rem; height: .9rem;
  border-radius: 50%; border: 1px solid var(--color-completion-outline); }
.relation-completion.is-completed { background: var(--color-completion-check); color: var(--color-completion-check-ink); border-color: transparent; }
.relation-completion svg { width: .78rem; height: .78rem; }
.relation-menu { position: relative; margin-inline-start: auto; }
.relation-menu summary { list-style: none; cursor: pointer; width: 2rem; min-height: 2rem; }
.relation-menu summary::-webkit-details-marker { display: none; }
.relation-actions {
  position: absolute;
  z-index: 3;
  right: 0;
  width: max-content;
  padding: .18rem;
  border: 1px solid var(--color-border);
  border-radius: .5rem;
  background: var(--color-surface);
  box-shadow: var(--shadow-menu);
}
.relation-actions button {
  padding: .45rem .55rem;
  border: 0;
  border-radius: .35rem;
  background: transparent;
  color: var(--color-danger);
  font: inherit;
  cursor: pointer;
}
.relation-actions button:hover { background: var(--color-hover); }
.relation-note, .relation-error { margin: .4rem 0; font-size: .875rem; }
.relation-note { color: var(--color-muted); }
.relation-error { color: var(--color-danger); }
.relation-dialog { width: min(25rem, calc(100vw - 1.5rem)); padding: 1rem; color: var(--color-text); }
.relation-dialog::backdrop { background: rgb(10 16 24 / 58%); }
.relation-dialog h2 { font-size: 1.2rem; margin: 0; }
.dialog-source { margin-bottom: .35rem; overflow-wrap: anywhere; }
.relation-dialog-actions { display: flex; justify-content: flex-end; gap: .55rem; }
</style>
