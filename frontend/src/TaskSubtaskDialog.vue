<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, useId, useTemplateRef, watch } from 'vue'
import TaskPlacementForm from './TaskPlacementForm.vue'
import {
  createSubtask, detachSubtask, findSubtaskCandidates, linkSubtask, placeSubtask, ProjectRequestError,
  type SubtaskCandidate, type SubtaskTarget, type TaskReference,
} from './projectApi'

const props = defineProps<{
  action: 'create' | 'link' | 'place' | 'detach'
  task: TaskReference
  parentId: number
  accountId: number
}>()
const emit = defineEmits<{ cancel: []; saved: []; unauthenticated: []; 'session-changed': [] }>()
const dialog = useTemplateRef('dialog')
const firstInput = useTemplateRef('firstInput')
const cancelButton = useTemplateRef('cancelButton')
const titleId = useId()
const fieldName = ref('')
const description = ref('')
const query = ref('')
const candidates = ref<SubtaskCandidate[]>([])
const selected = ref<number>()
const loading = ref(false)
const pending = ref(false)
const error = ref('')
const retry = ref(0)
const requiresPlacement = computed(() => props.action === 'place' || (props.action === 'detach' && !props.task.placements.length))
const titles = { create: 'Создать подзадачу', link: 'Привязать задачу', place: 'Добавить на доску', detach: 'Отсоединить подзадачу' }
const buttons = { create: 'Создать', link: 'Привязать', place: 'Добавить', detach: 'Отсоединить' }
let active = true

watch([query, retry], ([search], _, onCleanup) => {
  const request = new AbortController()
  selected.value = undefined
  candidates.value = []
  error.value = ''
  loading.value = !!search.trim()
  if (!loading.value) return
  const timer = window.setTimeout(async () => {
    try {
      const results = await findSubtaskCandidates(props.parentId, search.trim(), request.signal)
      if (!request.signal.aborted) candidates.value = results
    } catch (failure) {
      if (!request.signal.aborted) report(failure, 'Не удалось найти задачи. Попробуйте ещё раз.')
    } finally {
      if (!request.signal.aborted) loading.value = false
    }
  }, 180)
  onCleanup(() => { request.abort(); window.clearTimeout(timer) })
})

function report(failure: unknown, fallback: string) {
  const http = failure instanceof ProjectRequestError ? failure : undefined
  if (http?.code === 'session_changed') emit('session-changed')
  else if (http?.status === 401) emit('unauthenticated')
  else error.value = http?.code === 'section_not_found' ? 'Колонка недоступна. Выберите другую.'
    : http?.code === 'subtask_placement_required' ? 'Выберите проект и колонку перед отсоединением.'
    : fallback
}

async function submit(target?: SubtaskTarget) {
  if (pending.value) return
  error.value = ''
  if (props.action === 'create' && !fieldName.value.trim()) {
    error.value = 'Введите название подзадачи.'
    firstInput.value?.focus()
    return
  }
  if (props.action === 'link' && selected.value === undefined) return
  if (requiresPlacement.value && !target) return

  pending.value = true
  try {
    switch (props.action) {
      case 'create':
        await createSubtask(props.parentId, { name: fieldName.value, description: description.value }, props.accountId)
        break
      case 'link':
        await linkSubtask(props.parentId, selected.value!, props.accountId)
        break
      case 'place':
        await placeSubtask(props.task.id, target!, props.accountId)
        break
      case 'detach':
        await detachSubtask(props.parentId, props.task.id, props.accountId, target)
        break
    }
    if (active) emit('saved')
  } catch (failure) {
    if (!active) return
    if (props.action === 'link') {
      selected.value = undefined
      candidates.value = []
      report(failure, 'Не удалось привязать задачу. Обновите результаты и попробуйте снова.')
    } else {
      report(failure, 'Не удалось выполнить действие. Проверьте текущее состояние задачи.')
    }
  } finally {
    pending.value = false
  }
}

function cancel() {
  if (!pending.value) emit('cancel')
}

onMounted(async () => {
  dialog.value?.showModal()
  await nextTick()
  if (props.action === 'detach') cancelButton.value?.focus()
  else firstInput.value?.focus()
})
onBeforeUnmount(() => { active = false })
</script>

<template>
  <dialog ref="dialog" class="surface subtask-dialog" :aria-labelledby="titleId" @keydown.esc.stop @cancel.prevent="cancel">
    <header>
      <h2 :id="titleId">{{ titles[action] }}{{ action === 'detach' && !requiresPlacement ? '?' : '' }}</h2>
      <button class="icon-button" type="button" aria-label="Закрыть" :disabled="pending" @click="cancel">×</button>
    </header>
    <p class="task-label">{{ task.placements[0]?.key ?? 'ID ' + task.id }} · {{ task.name }}</p>
    <template v-if="requiresPlacement">
      <p>{{ action === 'place' ? 'Задача появится на доске и останется подзадачей.' : 'После отсоединения задача появится в выбранной колонке.' }}</p>
      <TaskPlacementForm :pending="pending" :error="error" :submit-label="buttons[action]" :safe-focus="action === 'detach'"
        @submit="(projectId, sectionId) => submit({ projectId, sectionId })" @change="error = ''"
        @cancel="cancel" @unauthenticated="emit('unauthenticated')" />
    </template>
    <form v-else class="form-stack" novalidate @submit.prevent="submit()">
      <template v-if="action === 'create'">
        <label>Название <input ref="firstInput" v-model="fieldName" required maxlength="255" :disabled="pending"
          :aria-invalid="!!error && !fieldName.trim()" @input="error = ''" /></label>
        <label>Описание <textarea v-model="description" rows="3" :disabled="pending"></textarea></label>
        <p class="task-label">Подзадача появится в карточке родителя.</p>
      </template>
      <template v-else-if="action === 'link'">
        <label>Название, ключ или ID <input ref="firstInput" v-model="query" type="search" maxlength="255" :disabled="pending" /></label>
        <p v-if="loading" role="status">Ищем задачи…</p>
        <fieldset v-else-if="candidates.length" class="candidates" aria-label="Доступные задачи">
          <label v-for="candidate in candidates" :key="candidate.id" :class="{ selected: selected === candidate.id }">
            <span>
              <strong>{{ candidate.name }}</strong>
              <small>{{ candidate.placement.key ?? 'ID ' + candidate.id }} · {{ candidate.placement.projectName }} · {{ candidate.placement.sectionName }}</small>
            </span>
            <input v-model="selected" type="radio" name="candidate" :value="candidate.id" :disabled="pending" />
          </label>
        </fieldset>
        <p v-else-if="query.trim() && !error" role="status">Нет задач, которые можно привязать.</p>
        <p v-if="selected !== undefined" class="task-label">Существующие размещения сохранятся.</p>
      </template>
      <p v-else>Задача останется на своих досках.</p>
      <div v-if="error" class="message" role="alert">
        {{ error }}
        <button v-if="action === 'link'" type="button" class="button" @click="retry++">Обновить результаты</button>
      </div>
      <footer>
        <button ref="cancelButton" class="button" type="button" :disabled="pending" @click="cancel">Отмена</button>
        <button class="button button-primary" type="submit" :disabled="pending || (action === 'link' && selected === undefined)">
          {{ pending ? 'Сохранение…' : buttons[action] }}
        </button>
      </footer>
    </form>
  </dialog>
</template>

<style scoped>
.subtask-dialog {
  width: min(29.125rem, calc(100vw - 1rem));
  max-width: calc(100vw - 1rem);
  max-height: calc(100dvh - 1.5rem);
  padding: 1.125rem;
  color: var(--color-text);
  overflow: auto;
  overflow-wrap: anywhere;
}
.subtask-dialog::backdrop { background: rgb(10 16 24 / 58%); }
header, footer { display: flex; align-items: center; gap: .55rem; }
header { justify-content: space-between; }
header h2 { font-size: 1.25rem; margin: 0; }
footer { justify-content: flex-end; flex-wrap: wrap; border-top: 1px solid var(--color-border); padding-top: .75rem; }
.task-label { color: var(--color-muted); font-size: .875rem; }
.candidates { display: grid; gap: .4rem; border: 0; padding: 0; margin: 0; }
.candidates label {
  grid-template-columns: minmax(0, 1fr) auto;
  align-items: center; padding: .6rem .75rem; border: 1px solid var(--color-field-border);
  border-radius: .5rem; cursor: pointer;
}
.candidates label.selected { background: var(--color-selected); border-color: var(--color-accent); }
.candidates small { display: block; color: var(--color-muted); font-weight: 400; }
.form-stack .candidates input { min-height: 0; width: auto; accent-color: var(--color-primary); }
.message .button { display: block; margin-top: .6rem; }
</style>
