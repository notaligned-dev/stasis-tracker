<script setup lang="ts">
import { nextTick, ref, useId, useTemplateRef, watch } from 'vue'
import TaskRelationTarget from './TaskRelationTarget.vue'
import { findTaskRelationCandidates, ProjectRequestError, type TaskReference, type TaskRelationType } from './projectApi'
import { taskRelationLabels } from './taskRelationLabels'

const props = defineProps<{ taskId: number; projectId?: string; pending: boolean }>()
const emit = defineEmits<{ save: [type: TaskRelationType, taskId: number]; unauthenticated: []; unavailable: [] }>()
const listId = useId()
const kind = ref<TaskRelationType>()
const selected = ref<{ task: TaskReference; match: string }>()
const query = ref('')
const choices = ref<TaskReference[]>([])
const highlighted = ref(-1)
const searching = ref(false)
const loaded = ref(false)
const searchError = ref('')
const open = ref(false)
const typeMenu = useTemplateRef('typeMenu')
const typeTrigger = useTemplateRef('typeTrigger')
const searchBox = useTemplateRef('searchBox')
const composing = ref(false)

watch([query, open], ([value, visible], _, onCleanup) => {
  choices.value = []
  highlighted.value = -1
  loaded.value = false
  searching.value = false
  searchError.value = ''
  if (!visible || !value.trim()) return

  const controller = new AbortController()
  searching.value = true
  const timer = window.setTimeout(async () => {
    try {
      const result = await findTaskRelationCandidates(props.taskId, value.trim(), controller.signal)
      if (!controller.signal.aborted) {
        choices.value = result
        loaded.value = true
      }
    } catch (failure) {
      if (controller.signal.aborted) return
      if (failure instanceof ProjectRequestError && failure.status === 401) emit('unauthenticated')
      else if (failure instanceof ProjectRequestError && failure.status === 404) emit('unavailable')
      else searchError.value = 'Не удалось найти задачи.'
    } finally {
      if (!controller.signal.aborted) searching.value = false
    }
  }, 180)
  onCleanup(() => { controller.abort(); window.clearTimeout(timer) })
}, { flush: 'sync' })

function showSearch() {
  if (typeMenu.value) typeMenu.value.open = false
  open.value = true
}

function trySave() {
  if (!kind.value || !selected.value || props.pending) return
  const id = selected.value.task.id
  open.value = false
  emit('save', kind.value, id)
}

async function chooseType(value: TaskRelationType) {
  kind.value = value
  if (typeMenu.value) typeMenu.value.open = false
  if (selected.value) trySave()
  else {
    await nextTick()
    searchBox.value?.focus()
  }
}

function chooseTask(task: TaskReference) {
  if (props.pending) return
  selected.value = { task, match: query.value.trim() }
  open.value = false
  query.value = ''
  if (kind.value) trySave()
  else typeTrigger.value?.focus()
}

async function clearTask() {
  selected.value = undefined
  await nextTick()
  searchBox.value?.focus()
}

function closeType(event: KeyboardEvent) {
  if (!typeMenu.value?.open) return
  event.preventDefault()
  event.stopPropagation()
  typeMenu.value.open = false
  typeTrigger.value?.focus()
}

function leaveType(event: FocusEvent) {
  if (typeMenu.value?.open && !(event.relatedTarget instanceof Node && typeMenu.value.contains(event.relatedTarget))) {
    typeMenu.value.open = false
  }
}

async function moveType(event: KeyboardEvent) {
  if (!typeMenu.value || props.pending) return
  event.preventDefault()
  typeMenu.value.open = true
  await nextTick()
  const options = Array.from(typeMenu.value?.querySelectorAll('button') ?? [])
  const current = options.indexOf(document.activeElement as HTMLButtonElement)
  const next = event.key === 'ArrowDown' ? (current + 1) % options.length
    : (current < 0 ? options.length - 1 : (current - 1 + options.length) % options.length)
  options[next]?.focus()
}

function searchKey(event: KeyboardEvent) {
  if (event.isComposing || composing.value) return
  if (event.key === 'Escape' && open.value) {
    event.preventDefault()
    event.stopPropagation()
    open.value = false
  } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
    event.preventDefault()
    if (!open.value) showSearch()
    const length = choices.value.length
    if (!length) return
    const next = event.key === 'ArrowDown' ? (highlighted.value + 1) % length
      : (highlighted.value < 0 ? length - 1 : (highlighted.value - 1 + length) % length)
    highlighted.value = next
    document.getElementById(listId + '-' + choices.value[next]?.id)?.scrollIntoView?.({ block: 'nearest' })
  } else if (event.key === 'Enter' && open.value) {
    event.preventDefault()
    const task = choices.value[highlighted.value]
    if (task) chooseTask(task)
  }
}

defineExpose({
  focus: () => typeTrigger.value?.focus(),
  clearSelection: () => { selected.value = undefined; query.value = ''; open.value = false },
})
</script>

<template>
  <div class="relation-input" :aria-busy="pending">
    <details ref="typeMenu" class="type-picker" @keydown.esc="closeType" @focusout="leaveType"
      @keydown.up="moveType" @keydown.down="moveType">
      <summary ref="typeTrigger" :aria-label="kind ? 'Тип связи: ' + taskRelationLabels[kind] : 'Тип связи'"
        :aria-disabled="pending" @click="pending && $event.preventDefault()">
        {{ kind ? taskRelationLabels[kind] : 'Тип связи' }}
      </summary>
      <div class="type-options">
        <button v-for="(label, value) in taskRelationLabels" :key="value" type="button" :disabled="pending"
          @click="chooseType(value)">{{ label }}</button>
      </div>
    </details>
    <div class="search-picker">
      <div v-if="selected" class="selected-task">
        <TaskRelationTarget :task="selected.task" :project-id="projectId" :matching-key="selected.match" />
        <button type="button" class="clear-task" aria-label="Очистить выбранную задачу" :disabled="pending" @click="clearTask">×</button>
      </div>
      <template v-else>
        <input ref="searchBox" v-model="query" type="text" role="combobox" autocomplete="off" maxlength="255"
          aria-label="Найти связанную задачу" placeholder="Название, ключ или ID" aria-autocomplete="list"
          :aria-expanded="open && !!choices.length" :aria-controls="open && choices.length ? listId : undefined"
          :aria-activedescendant="open && highlighted >= 0 ? listId + '-' + choices[highlighted]?.id : undefined"
          :disabled="pending" @focus="showSearch" @input="showSearch" @blur="open = false" @keydown="searchKey"
          @compositionstart="composing = true" @compositionend="composing = false">
        <div v-if="open && query.trim()" class="search-results">
          <ul v-if="choices.length" :id="listId" role="listbox" aria-label="Найденные задачи">
            <li v-for="(choice, index) in choices" :id="listId + '-' + choice.id" :key="choice.id" role="option"
              :aria-selected="index === highlighted" @pointerdown.prevent @click="chooseTask(choice)">
              <TaskRelationTarget :task="choice" :project-id="projectId" :matching-key="query.trim()" />
            </li>
          </ul>
          <p v-else-if="searchError" role="alert">{{ searchError }}</p>
          <p v-else-if="searching" role="status">Ищем…</p>
          <p v-else-if="loaded" role="status">Совпадений нет.</p>
        </div>
      </template>
    </div>
  </div>
</template>

<style scoped>
.relation-input {
  display: grid;
  grid-template-columns: 6.25rem minmax(0, 1fr);
  gap: .45rem;
  align-items: start;
  margin-top: .55rem;
  font-size: .875rem;
}
.type-picker { position: relative; }
.type-picker summary, .search-picker input, .selected-task {
  min-height: 2.45rem;
  box-sizing: border-box;
  width: 100%;
  border: 1px solid var(--color-border);
  border-radius: .5rem;
  background: var(--color-surface);
  color: var(--color-text);
}
.type-picker summary {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: .45rem .48rem;
  font-size: .8125rem;
  font-weight: 600;
  white-space: nowrap;
  cursor: pointer;
}
.type-picker summary::-webkit-details-marker { display: none; }
.type-picker summary::after {
  content: '';
  border-right: 1px solid currentColor;
  border-bottom: 1px solid currentColor;
  width: .3rem;
  height: .3rem;
  transform: translateY(-.1rem) rotate(45deg);
}
.type-options, .search-results {
  border: 1px solid var(--color-border);
  border-radius: .5rem;
  padding: .18rem;
  margin-top: .22rem;
  background: var(--color-surface);
}
.type-options {
  position: relative;
  z-index: 1;
  width: max-content;
  min-width: 100%;
  box-sizing: border-box;
}
.type-options button {
  display: block;
  width: 100%;
  text-align: start;
  padding: .4rem .5rem;
  border: 0;
  border-radius: .3rem;
  background: transparent;
  color: inherit;
  font: inherit;
  cursor: pointer;
}
.type-options button:hover, .type-options button:focus-visible,
.search-results li:hover, .search-results li[aria-selected="true"] { background: var(--color-hover); }
.search-picker input, .selected-task { padding: .4rem .55rem; font: inherit; }
.search-picker input::placeholder { color: var(--color-muted); }
.selected-task { display: flex; align-items: center; gap: .3rem; }
.selected-task .relation-target { flex: 1; }
.clear-task { flex: none; border: 0; background: transparent; color: var(--color-muted); font: inherit; cursor: pointer; }
.search-results ul { list-style: none; margin: 0; padding: 0; max-height: 10rem; overflow: auto; }
.search-results li { padding: .4rem; border-radius: .3rem; cursor: pointer; color: var(--color-accent); }
.search-results p { margin: 0; padding: .35rem; color: var(--color-muted); }
</style>
