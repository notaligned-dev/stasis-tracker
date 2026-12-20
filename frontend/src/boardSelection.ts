import { computed, nextTick, onBeforeUnmount, readonly, ref, watch } from 'vue'
import { formatDuration, parseDuration } from './taskDuration'
import {
  getBoardSelection, ProjectRequestError, type BoardFilter, type BoardSection, type BoardSort,
  type ProjectBoard, type ProjectView, type SavedProjectView, type TaskFieldDefinition,
} from './projectApi'

export const defaultSort = (layout: ProjectView): BoardSort => layout === 'board' ? 'manual' : 'id-asc'
export const sortLabels: Record<string, string> = {
  manual: 'Ручной порядок', 'id-asc': 'По ID', 'name-asc': 'По названию',
  'deadline-asc': 'Срок · сначала ближайшие', 'deadline-desc': 'Срок · сначала дальние',
}

export function boardSortLabel(sort: BoardSort, definitions: TaskFieldDefinition[]): string {
  const match = /^(field_[0-9]+)-(asc|desc)$/.exec(sort)
  if (!match) return sortLabels[sort] ?? sort
  const name = definitions.find(definition => definition.key === match[1])?.name ?? match[1]
  return name + (match[2] === 'asc' ? ' ↑' : ' ↓')
}

export function conditionLabel(filter: BoardFilter, sections: BoardSection[], definitions: TaskFieldDefinition[]) {
  if (filter.field === 'completion') return filter.value === 'completed' ? 'Выполненные' : 'Открытые'
  if (filter.field === 'section') return sections.find(section => section.id === filter.value)?.name ?? 'Колонка'
  const field = definitions.find(definition => definition.key === filter.field)
  let value = String(filter.value)
  if (field?.type === 'date') value = value.split('-').reverse().join('.')
  if (field?.type === 'number') value = value.replace('.', ',')
  if (field?.type === 'duration') {
    const minutes = parseDuration(value)
    if (minutes !== null) value = formatDuration(minutes)
  }
  if (field?.type === 'choice') value = field.options?.find(option => option.id === value)?.label ?? 'Вариант'
  if (field?.type === 'member') value = value === 'me' ? 'Я' : (field.members?.find(member => member.id === value)?.label ?? 'Участник')
  const operator = ({ 'on-or-before': '≤', 'on-or-after': '≥', contains: '·', is: '=', lte: '≤', gte: '≥' } as Record<string, string>)[filter.op]
  return [field?.name, operator, value].join(' ')
}

export function taskCount(count: number) {
  const last = count % 10
  const many = count % 100 >= 11 && count % 100 <= 14
  const noun = many ? 'задач' : last === 1 ? 'задача' : last >= 2 && last <= 4 ? 'задачи' : 'задач'
  return count + ' ' + noun
}

export function useBoardSelection(projectId: string, accountId: number, handleError: (error: unknown) => boolean) {
  const layoutKey = 'stasis.ordinary-layout.v1.' + accountId + '.' + projectId
  let ordinaryLayout: ProjectView = 'board'
  try {
    if (window.history.state?.[layoutKey] === 'list') ordinaryLayout = 'list'
  } catch {
    // Keep the default if the browser cannot read history state.
  }
  const layout = ref<ProjectView>(ordinaryLayout)
  const query = ref('')
  const filters = ref<BoardFilter[]>([])
  const chosenSort = ref<BoardSort | null>(null)
  const sort = computed(() => chosenSort.value === 'manual' && layout.value === 'list' ? defaultSort('list')
    : chosenSort.value ?? defaultSort(layout.value))
  const saved = ref<SavedProjectView | null>(null)
  const localFields = ref<Partial<Record<ProjectView, string[] | null>>>({})
  const revision = ref(0)
  const snapshot = ref<{ key: string; revision: number; data: ProjectBoard } | null>(null)
  const requesting = ref(false)
  const opening = ref(false)
  const error = ref('')
  const config = computed(() => ({ layout: layout.value, query: query.value.trim(), filters: filters.value, sort: sort.value }))
  const hasCriteria = computed(() => !!(config.value.query || filters.value.length || sort.value !== defaultSort(layout.value)))
  const temporary = computed(() => hasCriteria.value || !!saved.value)
  const key = computed(() => temporary.value ? JSON.stringify(config.value) : '')
  const results = computed(() => snapshot.value?.key === key.value ? snapshot.value.data : null)
  const busy = computed(() => requesting.value || opening.value || (!!key.value && !results.value && !error.value))
  let openRequest: AbortController | undefined
  let pendingSelection: Promise<void> | undefined

  watch([key, revision], ([requestKey, version], _, onCleanup) => {
    pendingSelection = undefined
    if (snapshot.value?.key !== requestKey) snapshot.value = null
    error.value = ''
    if (!requestKey || snapshot.value?.revision === version) {
      requesting.value = false
      return
    }
    const controller = new AbortController()
    const settings = config.value
    const current = () => !controller.signal.aborted && requestKey === key.value && version === revision.value
    requesting.value = true
    const delay = new Promise<void>(resolve => {
      const timer = window.setTimeout(resolve, 180)
      onCleanup(() => {
        window.clearTimeout(timer)
        controller.abort()
        resolve()
      })
    })
    pendingSelection = delay.then(async () => {
      if (!current()) return
      try {
        const data = await getBoardSelection(projectId, settings, controller.signal)
        if (current()) snapshot.value = { key: requestKey, revision: version, data }
      } catch (failure) {
        if (current()) {
          snapshot.value = null
          if (!handleError(failure)) error.value = 'Не удалось получить результаты поиска.'
        }
      } finally {
        if (current()) requesting.value = false
      }
    })
  })

  function chooseLayout(next: ProjectView) {
    layout.value = next
    if (saved.value || next === ordinaryLayout) return
    ordinaryLayout = next
    try {
      // Reload reuses this entry. A new navigation starts with the usual board.
      window.history.replaceState({ ...window.history.state, [layoutKey]: next }, '')
    } catch {
      // The current page can still restore the ordinary layout from memory.
    }
  }

  function activate(item: SavedProjectView, data?: ProjectBoard) {
    saved.value = item
    layout.value = item.config.layout
    query.value = item.config.query
    chosenSort.value = item.config.sort
    filters.value = item.config.filters
    const { fieldKeys } = item.config
    localFields.value = { [item.config.layout]: fieldKeys === null ? null : [...fieldKeys] }
    if (data) snapshot.value = { key: key.value, revision: revision.value, data }
    error.value = ''
  }

  async function select(item: SavedProjectView) {
    openRequest?.abort()
    const request = new AbortController()
    openRequest = request
    const version = revision.value
    opening.value = true
    try {
      const data = await getBoardSelection(projectId, { savedViewId: item.id }, request.signal)
      if (!request.signal.aborted && data.savedView) activate(data.savedView, version === revision.value ? data : undefined)
    } catch (failure) {
      if (!request.signal.aborted && !handleError(failure)) {
        error.value = failure instanceof ProjectRequestError && failure.code === 'saved_view_not_found'
          ? 'Представление больше недоступно.' : 'Не удалось открыть представление.'
      }
    } finally {
      if (!request.signal.aborted) opening.value = false
    }
  }

  function reset() {
    query.value = ''
    filters.value = []
    chosenSort.value = null
    if (!saved.value) localFields.value = {}
    error.value = ''
  }

  function ordinary() {
    openRequest?.abort()
    opening.value = false
    layout.value = ordinaryLayout
    saved.value = null
    localFields.value = {}
    reset()
  }

  function apply(next: BoardFilter[], order: BoardSort) {
    filters.value = next
    chosenSort.value = order
  }

  function remove(index: number) {
    filters.value = filters.value.filter((_, position) => position !== index)
  }

  function refresh() {
    snapshot.value = null
    revalidate()
  }

  function revalidate() {
    // Keep the selection mounted so focus can return after its membership and order are updated.
    revision.value++
    return nextTick(() => pendingSelection)
  }

  onBeforeUnmount(() => openRequest?.abort())
  return {
    layout: readonly(layout), query, filters, sort, saved, localFields, config, temporary, hasCriteria, results, busy, opening, error,
    chooseLayout, activate, select, reset, ordinary, apply, remove, refresh, revalidate,
  }
}
