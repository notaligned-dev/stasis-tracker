<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, useTemplateRef } from 'vue'
import { ProjectRequestError, saveFieldDisplay, type ProjectView, type TaskFieldDefinition } from './projectApi'

const props = defineProps<{
  projectId: string
  accountId: number
  view: ProjectView
  definitions: TaskFieldDefinition[]
  selectedKeys: readonly string[]
  canManage: boolean
  temporary?: boolean
}>()
const emit = defineEmits<{
  saved: [view: ProjectView, keys: string[]]
  unauthenticated: []
  'session-changed': []
  unavailable: []
}>()

const trigger = useTemplateRef('trigger')
const dialog = useTemplateRef('dialog')
const draft = ref<string[]>([])
const opened = ref(false)
const saving = ref(false)
const error = ref('')
const onlyDeadline = computed(() => props.definitions.length === 1)
const changed = computed(() => draft.value.length !== props.selectedKeys.length
  || draft.value.some((key, index) => key !== props.selectedKeys[index]))
const rows = computed(() => {
  const byKey = new Map(props.definitions.map(field => [field.key, field]))
  const nameCounts = new Map<string, number>()
  for (const { name } of props.definitions) nameCounts.set(name, (nameCounts.get(name) ?? 0) + 1)
  const selected = draft.value.flatMap(key => byKey.get(key) ?? [])
  const ordered = [...selected, ...props.definitions.filter(field => !draft.value.includes(field.key))]
  return ordered.map((field, index) => {
    const sharedName = (nameCounts.get(field.name) ?? 0) > 1
    const type = field.key === 'deadline' ? 'Встроенное поле · дата' : field.type === 'date' ? 'Дата' : 'Текст'
    return {
      ...field,
      checked: index < selected.length,
      label: sharedName ? field.name + ' (' + field.key + ')' : field.name,
      detail: sharedName ? type + ' · ' + field.key : type,
    }
  })
})

function positionDialog() {
  const panel = dialog.value
  const button = trigger.value
  if (!panel?.open || !button) return
  const rect = button.getBoundingClientRect()
  const left = Math.min(rect.left, document.documentElement.clientWidth - panel.offsetWidth - 8)
  const top = Math.min(rect.bottom + 8, window.innerHeight - panel.offsetHeight - 8)
  panel.style.setProperty('--fields-left', Math.max(8, left) + 'px')
  panel.style.setProperty('--fields-top', Math.max(8, top) + 'px')
}

function open() {
  error.value = ''
  draft.value = [...props.selectedKeys]
  dialog.value?.showModal()
  opened.value = true
  positionDialog()
  window.addEventListener('resize', positionDialog)
}

function close() {
  dialog.value?.close()
  opened.value = false
  window.removeEventListener('resize', positionDialog)
}

function cancel() {
  if (!saving.value) close()
}

function controlId(key: string, control = 'check') {
  return 'field-display-' + key + '-' + control
}

async function toggle(key: string) {
  draft.value = draft.value.includes(key) ? draft.value.filter(item => item !== key) : [...draft.value, key]
  await nextTick()
  document.getElementById(controlId(key))?.focus()
}

async function move(key: string, offset: -1 | 1) {
  const index = draft.value.indexOf(key)
  const target = index + offset
  if (index < 0 || target < 0 || target >= draft.value.length) return
  const next = [...draft.value]
  next[index] = next[target]!
  next[target] = key
  draft.value = next
  await nextTick()
  const id = controlId(key, offset === -1 ? 'up' : 'down')
  const button = document.getElementById(id) as HTMLButtonElement | null
  if (button && !button.disabled) button.focus()
  else document.getElementById(controlId(key))?.focus()
}

async function save() {
  if (saving.value || !changed.value) return
  saving.value = true
  error.value = ''
  const view = props.view
  try {
    const { keys } = props.temporary ? { keys: [...draft.value] } : await saveFieldDisplay(props.projectId, view, draft.value, props.accountId)
    if (!dialog.value) return
    emit('saved', view, keys)
    close()
  } catch (failure) {
    if (!dialog.value) return
    if (failure instanceof ProjectRequestError && failure.status === 401) emit('unauthenticated')
    else if (failure instanceof ProjectRequestError && failure.code === 'session_changed') emit('session-changed')
    else if (failure instanceof ProjectRequestError && failure.code === 'project_not_found') emit('unavailable')
    else {
      error.value = 'Не удалось сохранить поля. Попробуйте ещё раз.'
      await nextTick()
      positionDialog()
    }
  } finally {
    saving.value = false
  }
}

onBeforeUnmount(close)
</script>

<template>
  <button ref="trigger" class="button fields-trigger" type="button" aria-haspopup="dialog"
    aria-controls="project-view-fields" :aria-expanded="opened" @click="open">
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
      <path d="M3 5h18M3 12h18M3 19h18M8 3v4m8 3v4m-5 3v4" stroke-linecap="round" />
    </svg>
    Поля
  </button>
  <dialog id="project-view-fields" ref="dialog" class="fields-dialog surface" aria-labelledby="project-view-fields-title"
    @cancel.prevent="cancel" @click.self="cancel" @keydown.esc.stop>
    <form class="fields-form" @submit.prevent="save">
      <div class="fields-heading">
        <h3 id="project-view-fields-title">{{ view === 'board' ? 'Поля на доске' : 'Поля в списке' }}</h3>
        <button type="button" class="icon-button" aria-label="Закрыть" :disabled="saving" autofocus @click="cancel">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
            <path d="m6 6 12 12M18 6 6 18" />
          </svg>
        </button>
      </div>
      <p class="fields-hint">{{ onlyDeadline
        ? (view === 'board' ? 'Выберите, показывать ли срок на карточках.' : 'Выберите, показывать ли срок в списке.')
        : 'Выберите поля и задайте их порядок.' }}</p>
      <div class="fields-content">
        <ul class="fields-rows">
          <li v-for="(field, index) in rows" :key="field.key" class="fields-row">
            <label class="fields-choice">
              <input :id="controlId(field.key)" type="checkbox" :aria-label="field.label"
                :checked="field.checked" :disabled="saving" @change="toggle(field.key)" />
              <span>
                <strong>{{ field.name }}</strong>
                <small>{{ field.detail }}</small>
              </span>
            </label>
            <template v-if="!onlyDeadline">
              <button :id="controlId(field.key, 'up')" class="button field-order-button" type="button"
                :aria-label="'Поднять «' + field.label + '»'" title="Выше"
                :disabled="saving || !field.checked || index === 0" @click="move(field.key, -1)">
                <span aria-hidden="true">↑</span>
              </button>
              <button :id="controlId(field.key, 'down')" class="button field-order-button" type="button"
                :aria-label="'Опустить «' + field.label + '»'" title="Ниже"
                :disabled="saving || index >= draft.length - 1" @click="move(field.key, 1)">
                <span aria-hidden="true">↓</span>
              </button>
            </template>
          </li>
        </ul>
        <p v-if="onlyDeadline" class="fields-hint fields-empty">В проекте ещё нет пользовательских полей.</p>
        <a v-if="canManage" class="fields-manage" :href="'/projects/' + projectId + '/task-fields'"
          :tabindex="saving ? -1 : undefined" :aria-disabled="saving || undefined" @click="saving && $event.preventDefault()">
          Открыть «Поля задач» <span aria-hidden="true">›</span>
        </a>
        <p v-if="error" class="message fields-error" role="alert">{{ error }}</p>
      </div>
      <div class="fields-actions">
        <button class="button" type="button" :disabled="saving" @click="cancel">Отмена</button>
        <button class="button button-primary" type="submit" :disabled="!changed || saving">
          {{ saving ? 'Сохраняем…' : 'Сохранить' }}
        </button>
      </div>
    </form>
  </dialog>
</template>

<style scoped>
.fields-trigger[aria-expanded='true'] {
  border-color: var(--color-accent);
  background: var(--color-selected);
  color: var(--color-accent);
}

.fields-dialog {
  position: fixed;
  inset: auto;
  top: var(--fields-top, 0.5rem);
  left: var(--fields-left, 0.5rem);
  width: min(24.5rem, calc(100% - 1rem));
  max-width: none;
  max-height: min(36rem, calc(100dvh - 1rem));
  margin: 0;
  padding: 0;
  overflow: auto;
  color: var(--color-text);
}

.fields-dialog::backdrop { background: transparent; }

.fields-form {
  display: flex;
  flex-direction: column;
  max-height: min(36rem, calc(100dvh - 1rem));
}

.fields-heading {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
  padding: 0.65rem 0.75rem 0 1rem;
}

.fields-heading h3 { margin: 0; font-size: 1.25rem; }
.fields-hint { margin: 0.25rem 1rem 0.85rem; color: var(--color-muted); font-size: 0.875rem; }
.fields-content { min-height: 0; padding: 0 1rem; overflow: auto; }
.fields-rows { margin: 0; padding: 0; list-style: none; border-top: 1px solid var(--color-border); }

.fields-row {
  display: flex;
  align-items: center;
  gap: 0.35rem;
  min-height: 3.35rem;
  border-bottom: 1px solid var(--color-border);
}

.fields-choice {
  display: flex;
  align-items: center;
  gap: 0.75rem;
  flex: 1;
  min-width: 0;
  min-height: 3.3rem;
  padding: 0.35rem 0.25rem;
  overflow-wrap: anywhere;
  cursor: pointer;
}

.fields-choice input { flex: none; width: 1.25rem; height: 1.25rem; margin: 0 0.1rem; accent-color: var(--color-primary); }
.fields-choice strong { display: block; font-size: 0.9375rem; font-weight: 600; }
.fields-choice small { display: block; color: var(--color-muted); }
.field-order-button { width: 2.2rem; min-height: 2.2rem; padding: 0; }
.fields-empty { margin: 0.75rem 0 0; }

.fields-manage {
  display: inline-flex;
  align-items: center;
  gap: 0.35rem;
  min-height: 2.75rem;
  margin: 0.2rem 0;
  color: var(--color-accent);
  font-size: 0.875rem;
  font-weight: 600;
}

.fields-error { margin: 0.25rem 0 0.75rem; }

.fields-actions {
  display: flex;
  justify-content: flex-end;
  flex-wrap: wrap;
  gap: 0.5rem;
  padding: 0.65rem 1rem;
  border-top: 1px solid var(--color-border);
}

@media (max-width: 46rem) {
  .fields-dialog {
    inset: auto 0 0;
    width: 100%;
    max-height: 86dvh;
    border-radius: 0.9rem 0.9rem 0 0;
  }
  .fields-dialog::backdrop { background: rgb(12 22 40 / 30%); }
  .fields-form { max-height: 86dvh; }
  .fields-row { min-height: 3.75rem; }
  .field-order-button { width: 2.75rem; min-height: 2.75rem; }
  .fields-heading .icon-button { min-width: 2.75rem; min-height: 2.75rem; }
  .fields-actions { padding-bottom: max(0.75rem, env(safe-area-inset-bottom)); }
  .fields-actions .button { min-height: 2.75rem; }
}
</style>
