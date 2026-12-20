<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, useTemplateRef } from 'vue'
import { boardSortLabel, defaultSort, sortLabels } from './boardSelection'
import {
  createSavedView, listSavedViews, ProjectRequestError, shareSavedView, type BoardFilter, type BoardSection,
  type BoardSort, type SavedProjectView, type SavedViewConfig, type TaskFieldDefinition,
} from './projectApi'

const props = defineProps<{
  readOnly?: boolean
  projectId: string; accountId: number; config: SavedViewConfig
  sections: BoardSection[]; definitions: TaskFieldDefinition[]; selected: SavedProjectView | null
}>()
const emit = defineEmits<{
  search: [value: string]
  apply: [filters: BoardFilter[], sort: BoardSort]
  select: [item: SavedProjectView]
  ordinary: []
  saved: [item: SavedProjectView]
  shared: [item: SavedProjectView]
  failure: [error: unknown]
}>()
const search = useTemplateRef('search')
const filtersButton = useTemplateRef('filtersButton')
const viewsButton = useTemplateRef('viewsButton')
const dialog = useTemplateRef('dialog')
const mode = ref<'filters' | 'views' | 'save' | 'share'>('filters')
const draft = ref<BoardFilter[]>([])
const draftSort = ref<BoardSort>('manual')
const views = ref<SavedProjectView[]>([])
const viewSearch = ref('')
const name = ref('')
const shared = ref(false)
const pending = ref(false)
const fetching = ref(false)
const error = ref('')
let viewRequest: AbortController | undefined
let anchor: HTMLElement | null = null
const filterFields = computed(() => [{ key: 'section', name: 'Колонка', type: 'section' }, ...props.definitions])
const operatorNames: Record<string, string> = {
  is: 'Равно', contains: 'Содержит', 'on-or-before': 'Не позднее', 'on-or-after': 'Не раньше',
  lte: 'Не больше', gte: 'Не меньше',
}
const fieldByKey = (key: string) => filterFields.value.find(field => field.key === key)
const operations = (key: string) => {
  switch (fieldByKey(key)?.type) {
    case 'section':
    case 'member':
    case 'choice': return ['is']
    case 'number':
    case 'duration': return ['is', 'lte', 'gte']
    case 'date': return ['is', 'on-or-before', 'on-or-after']
    default: return ['contains', 'is']
  }
}
const title = computed(() => ({
  filters: 'Фильтры и сортировка', views: 'Представления', save: 'Сохранить представление', share: 'Доступ к представлению',
})[mode.value])
const filteredViews = computed(() => views.value.filter(item => item.name.toLocaleLowerCase().includes(viewSearch.value.trim().toLocaleLowerCase())))
const mine = computed(() => filteredViews.value.filter(item => item.owned))
const team = computed(() => filteredViews.value.filter(item => !item.owned))
const shownFields = computed(() => props.config.fieldKeys?.map(key => fieldByKey(key)?.name).filter(Boolean).join(', '))
const completion = ref<'all' | 'open' | 'completed'>('all')
const maxConditions = computed(() => completion.value === 'all' ? 20 : 19)
const validDraft = computed(() => draft.value.length <= maxConditions.value
  && draft.value.every(filter => typeof filter.value === 'number' || filter.value.trim() !== ''))
const sorts = computed(() => [
  ...Object.entries(sortLabels).filter(([key]) => key !== 'manual' || props.config.layout === 'board'),
  ...props.definitions.filter(field => ['number', 'member', 'choice', 'duration'].includes(field.type)).flatMap(field => (['asc', 'desc'] as const).map(direction => {
    const key = (field.key + '-' + direction) as BoardSort
    return [key, boardSortLabel(key, props.definitions)]
  })),
])

function relationOptions(key: string) {
  const field = props.definitions.find(item => item.key === key)
  return field?.type === 'member' ? [{ id: 'me', label: 'Я' }, ...(field.members ?? [])] : field?.options ?? []
}

function alignDialog() {
  if (!anchor || !dialog.value?.open) return
  const { left, bottom } = anchor.getBoundingClientRect()
  const maxLeft = document.documentElement.clientWidth - dialog.value.offsetWidth - 12
  dialog.value.style.setProperty('--tool-left', Math.max(12, Math.min(left, maxLeft)) + 'px')
  dialog.value.style.setProperty('--tool-top', Math.max(12, Math.min(bottom + 8, window.innerHeight - dialog.value.offsetHeight - 12)) + 'px')
}

function open(next: typeof mode.value, from: HTMLElement | null = null) {
  mode.value = next
  error.value = ''
  anchor = from
  if (!dialog.value?.open) dialog.value?.showModal()
  requestAnimationFrame(alignDialog)
  void nextTick(() => {
    if (next === 'views' || next === 'save') dialog.value?.querySelector('input')?.focus()
  })
}

function close() {
  if (pending.value) return
  viewRequest?.abort()
  dialog.value?.close()
}

function openFilters() {
  const status = props.config.filters.find(filter => filter.field === 'completion')?.value
  completion.value = status === 'open' || status === 'completed' ? status : 'all'
  draft.value = props.config.filters.filter(filter => filter.field !== 'completion').map(filter => ({ ...filter }))
  draftSort.value = props.config.sort
  open('filters', filtersButton.value)
}

async function openViews() {
  viewRequest?.abort()
  const request = new AbortController()
  viewRequest = request
  views.value = []
  viewSearch.value = ''
  fetching.value = true
  open('views', viewsButton.value)
  try {
    const items = await listSavedViews(props.projectId, request.signal)
    if (!request.signal.aborted) views.value = items
  } catch (failure) {
    if (!request.signal.aborted) {
      error.value = 'Не удалось загрузить представления.'
      emit('failure', failure)
    }
  } finally {
    if (!request.signal.aborted) {
      fetching.value = false
      requestAnimationFrame(alignDialog)
    }
  }
}

function openSave() {
  name.value = ''
  shared.value = false
  open('save')
}

function openSharing() {
  if (!props.selected?.owned) return
  shared.value = props.selected.shared
  open('share')
}

function condition(field: string): BoardFilter {
  return { field, op: operations(field)[0]!, value: field === 'section' ? (props.sections[0]?.id ?? '') : (relationOptions(field).find(item => !item.retired)?.id ?? '') }
}

function setField(index: number, event: Event) {
  draft.value[index] = condition((event.target as HTMLSelectElement).value)
}

function apply() {
  if (!validDraft.value) return
  const filters = completion.value === 'all' ? draft.value : [...draft.value, { field: 'completion', op: 'is', value: completion.value }]
  emit('apply', filters, draftSort.value)
  close()
}

async function save() {
  if (pending.value || (mode.value === 'save' && !name.value.trim())) return
  pending.value = true
  error.value = ''
  try {
    if (mode.value === 'share' && props.selected?.owned) {
      const item = await shareSavedView(props.projectId, props.selected.id, shared.value, props.accountId)
      emit('shared', item)
    } else {
      const item = await createSavedView(props.projectId, name.value.trim(), shared.value, props.config, props.accountId)
      emit('saved', item)
    }
    dialog.value?.close()
  } catch (failure) {
    error.value = failure instanceof ProjectRequestError && failure.code === 'saved_view_name_taken'
      ? 'У вас уже есть представление с таким именем.' : 'Не удалось сохранить представление.'
    emit('failure', failure)
  } finally {
    pending.value = false
  }
}

function pick(item: SavedProjectView) {
  emit('select', item)
  close()
}

defineExpose({ openFilters, openSave })
onBeforeUnmount(() => viewRequest?.abort())
</script>

<template>
  <div class="board-view-tools">
    <label class="board-search" title="Поиск по названию, описанию или ID">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true">
        <circle cx="10.5" cy="10.5" r="6.5" /><path d="m15.5 15.5 4.5 4.5" />
      </svg>
      <input ref="search" type="text" aria-label="Поиск по названию, описанию или ID"
        placeholder="Название, описание или ID" maxlength="255" :value="config.query"
        @input="emit('search', ($event.target as HTMLInputElement).value)" />
      <button v-if="config.query" type="button" class="icon-button" aria-label="Очистить поиск"
        @click="emit('search', ''); search?.focus()">×</button>
    </label>
    <button ref="filtersButton" class="button tools-filter" type="button" aria-haspopup="dialog"
      :class="{ 'tools-active': config.filters.length }" @click="openFilters">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><path d="M3 5h18M6 11h12m-9 6h6" /></svg>
      Фильтры <span v-if="config.filters.length" class="tools-counter">{{ config.filters.length }}</span>
    </button>
    <button ref="viewsButton" class="button tools-views" type="button" aria-haspopup="dialog"
      :class="{ 'tools-active': selected }" :title="selected?.name" @click="openViews">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><path d="M3 5h18v14H3zm0 5h18m-12 0v9" /></svg>
      <span>{{ selected?.name ?? 'Представления' }}</span><span class="tools-chevron" aria-hidden="true">⌄</span>
    </button>
  </div>

  <dialog ref="dialog" class="surface tool-dialog" :class="'tool-dialog-' + mode" aria-labelledby="board-tool-title"
    @cancel.prevent="close" @click.self="close" @keydown.esc.stop>
    <div class="tool-dialog-content">
      <header class="tool-dialog-heading">
        <h3 id="board-tool-title">{{ title }}</h3>
        <button type="button" class="icon-button" aria-label="Закрыть" :disabled="pending" @click="close">×</button>
      </header>
      <form v-if="mode === 'filters'" class="tools-filter-form" @submit.prevent="apply">
        <p>Задача должна подходить под все условия.</p>
        <fieldset class="completion-filters">
          <legend>Выполнение</legend>
          <label><input v-model="completion" type="radio" name="completion" value="all" /> Все</label>
          <label><input v-model="completion" type="radio" name="completion" value="open" /> Открытые</label>
          <label><input v-model="completion" type="radio" name="completion" value="completed" /> Выполненные</label>
        </fieldset>
        <div v-for="(filter, index) in draft" :key="index" class="tools-condition">
          <select :aria-label="'Поле условия ' + (index + 1)" :value="filter.field" @change="setField(index, $event)">
            <option v-for="field in filterFields" :key="field.key" :value="field.key">{{ field.name }}</option>
          </select>
          <select v-model="filter.op" :aria-label="'Оператор условия ' + (index + 1)">
            <option v-for="op in operations(filter.field)" :key="op" :value="op">{{ filter.field === 'section' ? 'Равна' : operatorNames[op] }}</option>
          </select>
          <select v-if="filter.field === 'section'" v-model="filter.value" :aria-label="'Значение условия ' + (index + 1)" required>
            <option v-for="section in sections" :key="section.id" :value="section.id">{{ section.name }}</option>
          </select>
          <select v-else-if="fieldByKey(filter.field)?.type === 'member' || fieldByKey(filter.field)?.type === 'choice'"
            v-model="filter.value" :aria-label="'Значение условия ' + (index + 1)" required>
            <option v-if="filter.value && !relationOptions(filter.field).some(item => item.id === filter.value)"
              :value="filter.value">Больше не в проекте</option>
            <option v-for="item in relationOptions(filter.field).filter(item => !item.retired || item.id === filter.value)"
              :key="item.id" :value="item.id">{{ item.label }}</option>
          </select>
          <input v-else v-model="filter.value" :aria-label="'Значение условия ' + (index + 1)"
            :type="fieldByKey(filter.field)?.type === 'date' ? 'date' : 'text'"
            :inputmode="fieldByKey(filter.field)?.type === 'number' ? 'decimal' : undefined"
            :placeholder="fieldByKey(filter.field)?.type === 'duration' ? '1 ч 30 мин' : undefined" maxlength="255" required />
          <button type="button" class="icon-button tools-remove" :aria-label="'Убрать условие ' + (index + 1)" @click="draft.splice(index, 1)">×</button>
        </div>
        <button type="button" class="button tool-link" :disabled="draft.length >= maxConditions" @click="draft.push(condition('section'))">＋ Добавить условие</button>
        <label class="tools-sort">Сортировка
          <select v-model="draftSort">
            <option v-for="[key, label] in sorts" :key="key" :value="key">{{ label }}</option>
          </select>
        </label>
        <div class="tool-actions">
          <button type="button" class="button tool-link" @click="draft = []; completion = 'all'; draftSort = defaultSort(config.layout)">Сбросить фильтры</button>
          <button type="submit" class="button button-primary" :disabled="!validDraft">Применить</button>
        </div>
      </form>

      <div v-else-if="mode === 'views'" class="tools-chooser">
        <input v-model="viewSearch" type="search" aria-label="Найти представление по имени" placeholder="Найти по имени" />
        <button type="button" class="tools-view-item" @click="emit('ordinary'); close()">
          <strong>Обычный вид</strong><small>Личные настройки проекта</small>
        </button>
        <p v-if="fetching">Загружаем представления…</p>
        <p v-else-if="viewSearch.trim() && !filteredViews.length">Представления не найдены.</p>
        <template v-for="group in [{ label: 'Мои', items: mine }, { label: 'Открыты команде', items: team }]" :key="group.label">
          <h4 v-if="group.items.length">{{ group.label }}</h4>
          <button v-for="item in group.items" :key="item.id" type="button" class="tools-view-item"
            :aria-current="selected?.id === item.id ? 'true' : undefined" @click="pick(item)">
            <strong>{{ item.name }}</strong>
            <small>{{ item.owned ? (item.shared ? 'Командное' : 'Личное') : item.author }} · {{ item.config.layout === 'board' ? 'Доска' : 'Список' }}</small>
          </button>
        </template>
        <p v-if="error" class="tool-error" role="alert">{{ error }}</p>
        <div v-if="!readOnly" class="tool-actions">
          <button v-if="selected?.owned" type="button" class="button" @click="openSharing">Доступ…</button>
          <button type="button" class="button" @click="openSave()">{{ selected?.owned === false ? 'Сохранить копию…' : 'Сохранить как новое…' }}</button>
        </div>
      </div>

      <form v-else class="tools-save" @submit.prevent="save">
        <template v-if="mode === 'save'">
          <label class="tools-name">Название<input v-model="name" maxlength="100" required /></label>
          <div class="tools-save-summary">
            <strong>{{ config.layout === 'board' ? 'Доска' : 'Список' }} · {{ boardSortLabel(config.sort, definitions) }}</strong>
            <span v-if="config.query">Поиск «{{ config.query }}»</span>
            <span v-if="config.filters.length">Условий {{ config.filters.length }}</span>
            <span v-if="config.fieldKeys === null">Поля по умолчанию</span>
            <span v-else>Поля по порядку · {{ shownFields || 'скрыты' }}</span>
          </div>
        </template>
        <p v-else>{{ selected?.name }}</p>
        <label class="tools-sharing">
          <input v-model="shared" type="checkbox" :disabled="pending" />
          <span><strong>Открыть команде проекта</strong>
            <small>{{ shared ? 'Участники смогут открыть представление' : 'Доступно только вам' }}</small>
          </span>
        </label>
        <p v-if="mode === 'share'">Участники увидят задачи в пределах своих прав.</p>
        <p v-if="error" class="tool-error" role="alert">{{ error }}</p>
        <div class="tool-actions">
          <button type="button" class="button" :disabled="pending" @click="close">Отмена</button>
          <button type="submit" class="button button-primary" :disabled="pending || (mode === 'save' && !name.trim())">Сохранить</button>
        </div>
      </form>
    </div>
  </dialog>
</template>

<style scoped>
.completion-filters { border: 0; padding: 0; margin: 0; display: flex; flex-wrap: wrap; gap: .35rem; }
.completion-filters legend { margin-bottom: .35rem; font-weight: 600; }
.completion-filters label { display: inline-flex; align-items: center; min-height: 2rem; gap: .25rem;
  border: 1px solid var(--color-border); border-radius: .4rem; padding: .25rem .5rem; cursor: pointer; }
.completion-filters label:has(:checked) { background: var(--color-hover); color: var(--color-accent); }
.completion-filters input[type=radio] { width: auto; min-width: 0; min-height: 0; margin: 0; accent-color: var(--color-accent); }
.board-view-tools { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; min-width: 0; max-width: 100%; }
.board-search { display: flex; align-items: center; gap: .5rem; padding-inline: .65rem .15rem; width: min(100%, 16rem); min-height: 2.75rem;
  border: 1px solid var(--color-border); background: var(--color-surface); border-radius: .5rem; }
.board-search:focus-within { border-color: var(--color-accent); }
.board-search svg { width: 1rem; flex: none; color: var(--color-muted); }
.board-search input { font: inherit; color: inherit; background: transparent; padding: 0; border: 0; width: 100%; min-width: 0; outline: none; }
.board-search input::placeholder { color: var(--color-muted); }
.board-search .icon-button { min-width: 2rem; }
.board-view-tools > button { min-height: 2.75rem; }
.tools-views { max-width: min(15rem, 100%); }
.tools-views > span:first-of-type { overflow: hidden; white-space: nowrap; text-overflow: ellipsis; }
.tools-chevron { margin-inline-start: auto; }
.tools-active { color: var(--color-accent); background: var(--color-selected); border-color: var(--color-accent); }
.tools-counter { padding-inline: .35rem; border-radius: .25rem; background: var(--color-surface); }
.tool-dialog { position: fixed; padding: 0; color: var(--color-text); width: min(30rem, calc(100vw - 1.5rem)); max-height: calc(100dvh - 1.5rem); }
.tool-dialog-filters { width: min(35.625rem, calc(100vw - 1.5rem)); }
.tool-dialog-views { width: min(23rem, calc(100vw - 1.5rem)); }
.tool-dialog-filters, .tool-dialog-views { inset: var(--tool-top, 10vh) auto auto var(--tool-left, 1rem); margin: 0;
  max-height: calc(100dvh - var(--tool-top, 10vh) - .75rem); }
.tool-dialog::backdrop { background: rgb(10 16 24 / 50%); }
.tool-dialog-filters::backdrop, .tool-dialog-views::backdrop { background: transparent; }
.tool-dialog-content { padding: .8rem 1rem 1rem; }
.tool-dialog-heading { display: flex; justify-content: space-between; gap: .75rem; align-items: center; }
.tool-dialog-heading h3 { margin: 0; font-size: 1.2rem; }
.tool-dialog-heading .icon-button, .tools-remove { min-width: 2.4rem; min-height: 2.5rem; font-size: 1.3rem; }
.tool-dialog form, .tools-chooser, .tools-name { display: grid; gap: .6rem; }
.tool-dialog p, .tool-dialog h4 { margin: .15rem 0; font-size: .88rem; color: var(--color-muted); }
.tool-dialog :is(input:not([type='checkbox']), select) { min-width: 0; width: 100%; min-height: 2.55rem; padding: .5rem .65rem; font: inherit;
  color: var(--color-text); background: var(--color-surface); border: 1px solid var(--color-border); border-radius: .45rem; }
.tools-condition { display: grid; grid-template-columns: minmax(0, 1.2fr) minmax(0, 1fr) minmax(0, 1.4fr) 2.4rem; gap: .4rem; }
.tools-sort { display: grid; align-items: center; gap: .5rem; grid-template-columns: minmax(6rem, 1fr) minmax(0, 2fr);
  border-top: 1px solid var(--color-border); padding-top: .6rem; }
.tool-actions { display: flex; flex-wrap: wrap; align-items: center; justify-content: flex-end; gap: .5rem; border-top: 1px solid var(--color-border); padding-top: .65rem; }
.tools-filter-form .tool-actions { justify-content: space-between; }
.tool-dialog .tool-link { justify-self: start; color: var(--color-accent); background: transparent; border-color: transparent; }
.tools-view-item { display: grid; gap: .2rem; padding: .55rem .65rem; min-width: 0; overflow-wrap: anywhere; text-align: left;
  background: transparent; border: 1px solid transparent; border-radius: .45rem; font: inherit; color: inherit; cursor: pointer; }
.tools-view-item:hover, .tools-view-item[aria-current] { background: var(--color-selected); }
.tools-view-item small, .tools-sharing small { color: var(--color-muted); }
.tools-name { min-width: 0; }
.tools-save-summary, .tools-sharing { border: 1px solid var(--color-border); background: var(--color-column); padding: .65rem; border-radius: .5rem; }
.tools-save-summary { display: grid; gap: .25rem; overflow-wrap: anywhere; font-size: .875rem; }
.tools-sharing { display: flex; align-items: start; gap: .55rem; cursor: pointer; }
.tools-sharing span { display: grid; gap: .25rem; }
.tool-dialog p.tool-error { color: var(--color-danger); }
@media (max-width: 44rem) {
  .board-view-tools { display: grid; grid-template-columns: max-content minmax(0, 1fr); width: 100%; }
  .board-search { grid-column: 1 / -1; width: 100%; }
  .tools-views { max-width: none; justify-content: start; }
  .tool-dialog { inset: auto 0 0; width: 100%; max-width: none; margin: 0; border-radius: .9rem .9rem 0 0; max-height: 90dvh; }
  .tool-dialog-filters::backdrop, .tool-dialog-views::backdrop { background: rgb(10 16 24 / 32%); }
  .tool-dialog :is(input:not([type='checkbox']), select), .tool-actions .button { min-height: 2.75rem; }
  .tools-condition { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr) 2.5rem; }
  .tools-condition > :first-child { grid-column: 1 / 3; }
  .tools-condition > :nth-child(3) { grid-column: 2 / 4; }
  .tools-condition .tools-remove { grid-column: 3; grid-row: 1; }
  .tool-actions { position: sticky; bottom: -.2rem; background: var(--color-surface); }
}
</style>
