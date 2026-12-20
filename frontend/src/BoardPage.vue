<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, useTemplateRef, watch } from 'vue'
import { projectSectionsChangeKey } from './projectGroups'
import BoardEditor from './BoardEditor.vue'
import ProjectSidebar from './ProjectSidebar.vue'
import TaskCard from './TaskCard.vue'
import TaskList from './TaskList.vue'
import TaskActionMenu, { type TaskMenuAction } from './TaskActionMenu.vue'
import TaskParentLink from './TaskParentLink.vue'
import TaskRelatedPanel from './TaskRelatedPanel.vue'
import TaskRelationships from './TaskRelationships.vue'
import TaskCompletionButton from './TaskCompletionButton.vue'
import TaskCompletionNotice from './TaskCompletionNotice.vue'
import { useTaskCompletion } from './taskCompletionWrites'
import TaskPanel from './TaskPanel.vue'
import TaskArchiveDialog from './TaskArchiveDialog.vue'
import TaskDiscussionTabs from './TaskDiscussionTabs.vue'
import TaskCopyActions from './TaskCopyActions.vue'
import TaskFieldValues from './TaskFieldValues.vue'
import ProjectViewFields from './ProjectViewFields.vue'
import BoardViewTools from './BoardViewTools.vue'
import { boardSortLabel, conditionLabel, defaultSort, taskCount, useBoardSelection } from './boardSelection'
import { taskFieldError, useTaskFieldWrites } from './taskFieldWrites'
import TaskMoveForm from './TaskMoveForm.vue'
import TaskPlacementForm from './TaskPlacementForm.vue'
import { TaskDrafts } from './TaskDrafts'
import {
  createTask, getProject, getProjectBoard, getTask, moveTask, placeTask, ProjectRequestError, saveSection, updateTask,
  getTaskById, type TaskDetails, type BoardTask, type Project, type ProjectBoard, type ProjectFields, type ProjectView, type TaskField, type TaskPlacement,
} from './projectApi'
import { getSession } from './sessionApi'

type InlineEditing = { kind: 'new-section' }
  | { kind: 'rename-section' | 'new-task'; sectionId: number }
type TaskAction = { kind: 'view-task' | 'move-task' | 'place-task'; taskId: number }

const props = defineProps<{ projectId: string; userId: number }>()
const emit = defineEmits<{ unauthenticated: []; 'session-changed': [] }>()
const project = ref<Project | null>(null)
const board = ref<ProjectBoard | null>(null)
const selection = useBoardSelection(props.projectId, props.userId, handleViewError)
const { layout: view, query, filters, sort, saved, localFields, config, temporary, hasCriteria, results, busy, opening, error: selectionError } = selection
const viewTools = useTemplateRef('viewTools')
const readOnly = computed(() => !!project.value?.archivedAt)
const canManage = computed(() => !readOnly.value && project.value?.ownerId === props.userId)
const fieldDisplay = computed(() => board.value?.fieldDisplay)
const boardFieldKeys = computed(() => (temporary.value ? localFields.value.board : undefined) ?? fieldDisplay.value?.views.board ?? ['deadline'])
const listFieldKeys = computed(() => {
  const override = temporary.value ? localFields.value.list : undefined
  // An absent override inherits personal settings. A saved null selects the original list display.
  return override === undefined ? fieldDisplay.value?.views.list ?? null : override
})
const currentFieldKeys = computed(() => view.value === 'board' ? boardFieldKeys.value : listFieldKeys.value)
const fieldPickerKeys = computed(() => currentFieldKeys.value ?? fieldDisplay.value?.definitions.map(field => field.key) ?? [])
const visibleSections = computed(() => (temporary.value ? results.value?.sections : board.value?.sections) ?? [])
const matchingCount = computed(() => visibleSections.value.reduce((sum, section) => sum + section.tasks.length, 0))
const showEmptySelection = computed(() => !opening.value && !!results.value && hasCriteria.value && matchingCount.value === 0)
const showMatchingTasks = computed(() => !opening.value && (temporary.value ? !!results.value : !busy.value))
const selectionChanged = computed(() => {
  const original = saved.value?.config
  if (!original) return false
  return original.layout !== view.value || original.query !== config.value.query || original.sort !== sort.value
    || JSON.stringify(original.filters) !== JSON.stringify(filters.value)
    || JSON.stringify(original.fieldKeys) !== JSON.stringify(currentFieldKeys.value)
})
const loading = ref(true)
const unavailable = ref(false)
const loadError = ref('')
const drafts = new TaskDrafts(props.userId)
const inlineEditing = ref<InlineEditing | null>(null)
const taskAction = ref<TaskAction | null>(null)
const relatedId = ref<number>()
const relationshipDetails = ref<TaskDetails>()
const returnFocusId = ref<number | string>()
let relationshipRequest: AbortController | undefined
const editorInitial = ref<ProjectFields | null>(null)
const editorDraft = ref<Partial<ProjectFields>>()
const checkingEditor = ref(false)
const inlineOrigin = ref('')
const taskOrigin = ref('')
const placementAttempt = ref(0)
const historyRevision = ref(0)
let fieldWriteRevision = 0
let displayWriteRevision = 0
const recentFieldWrites = new Map<number, { revision: number; fields: TaskField[] }>()
const taskFieldWrites = useTaskFieldWrites(props.userId, acceptFieldWrite, failure => {
  if (failure.code === 'session_changed') emit('session-changed')
  else emit('unauthenticated')
})
const completion = useTaskCompletion(props.userId, handleViewError, selection.revalidate)
const pending = ref(false)
const inlineError = ref('')
const taskError = ref('')
const notice = ref<{ text: string; role: 'status' | 'alert'; archiveLink?: boolean; detail?: string; toast?: boolean } | null>(null)
const archiveDialog = ref<{ task: BoardTask; unplace: boolean; origin: string } | null>(null)
const noticeElement = ref<HTMLElement | null>(null)
const viewEditButton = ref<HTMLButtonElement | null>(null)
const draggedTaskId = ref<number | null>(null)
const dropTarget = ref<{ sectionId: number; beforeTaskId: number | null } | null>(null)
const activeTask = computed(() => {
  const action = taskAction.value
  if (!action) return null
  const section = board.value?.sections.find(({ tasks }) => tasks.some(({ id }) => id === action.taskId))
  const task = section?.tasks.find(({ id }) => id === action.taskId)
  return task && section ? { task, section } : null
})
const fieldSaveErrors = computed(() => {
  const action = taskAction.value
  const taskWithVisibleEditor = relatedId.value ?? (action?.kind === 'view-task' && !editorInitial.value ? action.taskId : undefined)
  const errors: { key: string; text: string }[] = []
  for (const [taskId, fields] of taskFieldWrites.failures) {
    if (taskId === taskWithVisibleEditor) continue
    const task = boardTask(taskId)
    if (!task) continue
    for (const [fieldKey, failure] of fields) {
      if (fieldKey === taskFieldWrites.pending.get(taskId)?.key) continue
      errors.push({ key: taskId + ':' + fieldKey, text: 'Задача «' + task.name + '». ' + taskFieldError(failure.name, failure.retryable) })
    }
  }
  return errors
})
const taskActionTitles = {
  'move-task': 'Перемещение задачи',
  'place-task': 'Добавление задачи в другой проект',
}
const panelTitle = computed(() => {
  const action = taskAction.value
  if (!activeTask.value || !action) return ''
  return action.kind === 'view-task' ? activeTask.value.task.name : taskActionTitles[action.kind]
})

function markUnavailable() {
  taskAction.value = null
  inlineEditing.value = null
  project.value = null
  board.value = null
  unavailable.value = true
}

function handleViewError(error: unknown): boolean {
  if (!(error instanceof ProjectRequestError)) return false
  if (error.status === 401) emit('unauthenticated')
  else if (error.code === 'session_changed') emit('session-changed')
  else if (error.code === 'project_not_found') void load()
  else return false
  return true
}

function acceptDisplaySettings(view: ProjectView, keys: string[]) {
  if (temporary.value) {
    localFields.value[view] = keys
    return
  }
  if (!fieldDisplay.value) return
  displayWriteRevision++
  fieldDisplay.value.views[view] = keys
}

async function load({ keepBoard = false, reportError = true } = {}) {
  if (!keepBoard) loading.value = true
  loadError.value = ''
  const startedAt = fieldWriteRevision
  const displayStartedAt = displayWriteRevision
  try {
    const [details, data] = await Promise.all([getProject(props.projectId), getProjectBoard(props.projectId)])
    if (fieldWriteRevision !== startedAt) {
      for (const task of data.sections.flatMap(section => section.tasks)) {
        const write = recentFieldWrites.get(task.id)
        if (write && write.revision > startedAt) task.fields = write.fields
      }
    }
    if (displayWriteRevision !== displayStartedAt && data.fieldDisplay && fieldDisplay.value) {
      data.fieldDisplay.views = fieldDisplay.value.views
    }
    if (details.archivedAt && !project.value?.archivedAt) {
      inlineEditing.value = null
      taskAction.value = null
      archiveDialog.value = null
      resetTaskEditor()
      endDrag()
    }
    project.value = details
    board.value = data
    unavailable.value = false
    selection.refresh()
  } catch (error) {
    if (error instanceof ProjectRequestError && error.status === 401) {
      emit('unauthenticated')
    } else if (error instanceof ProjectRequestError && error.code === 'project_not_found') {
      markUnavailable()
    } else if (reportError) {
      loadError.value = 'Не удалось загрузить доску.'
    }
  } finally {
    loading.value = false
  }
}


async function refreshRelationships(taskId = taskAction.value?.taskId) {
  relationshipRequest?.abort()
  const request = new AbortController()
  relationshipRequest = request
  if (!taskId) return
  try {
    const task = await getTaskById(String(taskId), request.signal)
    if (!request.signal.aborted && taskAction.value?.taskId === taskId) {
      relationshipDetails.value = task.placements.some(p => String(p.projectId) === props.projectId) ? task : undefined
      if (typeof returnFocusId.value === 'number') {
        const id = returnFocusId.value
        returnFocusId.value = undefined
        await nextTick()
        document.getElementById('subtask-' + id)?.focus()
      }
    }
  } catch (failure) {
    if (!request.signal.aborted) handleViewError(failure)
  }
}

function navigateRelationship(id: number, focus?: number | string) {
  if (id === taskAction.value?.taskId) {
    relatedId.value = undefined
    returnFocusId.value = focus
    void refreshRelationships(id)
  } else {
    relatedId.value = id
  }
}

async function relationshipsChanged() {
  await Promise.all([load({ keepBoard: true }), refreshRelationships()])
  historyRevision.value++
}

watch(() => taskAction.value, (action) => {
  relationshipDetails.value = undefined
  returnFocusId.value = undefined
  relatedId.value = undefined
  if (action?.kind === 'view-task') void refreshRelationships(action.taskId)
  else relationshipRequest?.abort()
})

onBeforeUnmount(() => relationshipRequest?.abort())

function beginInline(action: InlineEditing, origin: string) {
  if (pending.value || inlineEditing.value) return
  inlineOrigin.value = origin
  inlineEditing.value = action
  inlineError.value = ''
  notice.value = null
}

function resetTaskEditor() {
  editorInitial.value = null
  editorDraft.value = undefined
  checkingEditor.value = false
  taskError.value = ''
}

function openTask(action: { kind: 'view-task' | TaskMenuAction; taskId: number }, origin: string) {
  if (pending.value) return
  if (action.kind === 'remove-placement' || action.kind === 'archive-task') {
    const task = boardTask(action.taskId)
    if (task) archiveDialog.value = { task, unplace: action.kind === 'remove-placement', origin }
    return
  }
  if (taskAction.value?.kind === action.kind && taskAction.value.taskId === action.taskId) return
  resetTaskEditor()
  taskOrigin.value = origin
  taskAction.value = { kind: action.kind, taskId: action.taskId }
}

async function restoreFocus(id: string, options?: FocusOptions) {
  await nextTick()
  let activeId = id
  let fallbackId = 'board-title'
  if (view.value === 'list' && !id.startsWith('panel-task-')) {
    fallbackId = 'show-task-list'
    activeId = id.startsWith('task-') ? 'list-' + id : fallbackId
  }
  const target = document.getElementById(activeId) ?? document.getElementById(fallbackId)
  target?.focus(options)
}

function cancelInline() {
  if (pending.value) return
  inlineEditing.value = null
  inlineError.value = ''
  void restoreFocus(inlineOrigin.value)
}

function closeTask() {
  if (pending.value) return
  taskAction.value = null
  resetTaskEditor()
  void restoreFocus(taskOrigin.value, { preventScroll: true })
}

async function verifyEditorAccount() {
  const accountId = props.userId
  const session = await getSession()
  if (session?.id !== accountId) throw new ProjectRequestError(409, 'session_changed')
  return accountId
}

async function beginTaskEdit() {
  const action = taskAction.value
  if (pending.value || checkingEditor.value || action?.kind !== 'view-task') return
  checkingEditor.value = true
  taskError.value = ''
  try {
    const task = await getTask(props.projectId, action.taskId)
    if (taskAction.value !== action) return
    await verifyEditorAccount()
    if (taskAction.value !== action) return
    if (!activeTask.value) return
    const fields = { name: task.name, description: task.description }
    Object.assign(activeTask.value.task, fields, { key: task.key })
    editorDraft.value = drafts.read(task.id)
    editorInitial.value = fields
  } catch (error) {
    if (taskAction.value !== action) return
    const failure = error instanceof ProjectRequestError ? error : undefined
    if (failure?.code === 'session_changed') {
      emit('session-changed')
    } else if (failure?.status === 401) {
      emit('unauthenticated')
    } else if (failure?.code === 'project_not_found') {
      await load({ keepBoard: true })
    } else if (failure?.code === 'task_not_found') {
      closeTask()
      notice.value = { text: 'Доска или задача недоступна.', role: 'alert' }
      await load({ keepBoard: true })
    } else {
      taskError.value = 'Не удалось открыть редактор задачи. Попробуйте ещё раз.'
    }
  } finally {
    if (taskAction.value === action) {
      checkingEditor.value = false
      if (taskError.value) {
        await nextTick()
        if (taskAction.value === action) viewEditButton.value?.focus()
      }
    }
  }
}

function updateDraft(taskId: number, draft: Partial<ProjectFields>) {
  editorDraft.value = draft
  drafts.write(taskId, draft)
}

async function cancelTaskEdit(taskId: number) {
  drafts.write(taskId)
  resetTaskEditor()
  await nextTick()
  viewEditButton.value?.focus()
}

async function save(write: () => Promise<string | void>, confirmation: string, scope: 'inline' | 'task' = 'inline') {
  if (pending.value) return

  pending.value = true
  const isTask = scope === 'task'
  const errorMessage = isTask ? taskError : inlineError
  errorMessage.value = ''
  let focus: string | undefined
  try {
    focus = (await write()) ?? (isTask ? taskOrigin.value : inlineOrigin.value)
    if (isTask) {
      taskAction.value = null
      resetTaskEditor()
    } else {
      inlineEditing.value = null
    }
    notice.value = { text: confirmation, role: 'status' }
  } catch (error) {
    const failure = error instanceof ProjectRequestError ? error : undefined
    const action = isTask ? taskAction.value?.kind : undefined
    if (failure?.code === 'session_changed') {
      emit('session-changed')
    } else if (failure?.status === 401) {
      emit('unauthenticated')
    } else if (failure?.code === 'project_not_found' && action === 'place-task') {
      errorMessage.value = 'Доска или задача недоступна.'
      await load({ keepBoard: true, reportError: false })
      placementAttempt.value++
      if (!activeTask.value) {
        taskAction.value = null
        notice.value = { text: errorMessage.value, role: 'alert' }
        focus = taskOrigin.value
      }
    } else if (failure?.code === 'project_not_found') {
      await load({ keepBoard: true })
      if (readOnly.value) notice.value = { text: 'Изменения не сохранены. Проект в архиве.', role: 'alert' }
    } else if (failure?.code === 'task_not_found' && isTask) {
      taskAction.value = null
      resetTaskEditor()
      notice.value = { text: 'Доска или задача недоступна.', role: 'alert' }
      await load({ keepBoard: true })
      focus = taskOrigin.value
    } else if (failure?.code === 'placement_exists') {
      errorMessage.value = 'Задача уже есть на выбранной доске.'
    } else if (failure?.status === 400) {
      errorMessage.value = 'Проверьте заполненные поля.'
    } else {
      errorMessage.value = 'Не удалось сохранить изменения. Попробуйте ещё раз.'
    }
  } finally {
    pending.value = false
  }
  if (focus !== undefined) await restoreFocus(focus)
}

function saveColumn(fields: Partial<ProjectFields>, sectionId?: number) {
  const name = fields.name
  if (name === undefined) return
  void save(async () => {
    const updated = await saveSection(props.projectId, name, props.userId, sectionId)
    const sections = board.value?.sections
    const section = sections?.find(({ id }) => id === updated.id)
    if (section) section.name = updated.name
    else if (sectionId === undefined) sections?.push({ ...updated, tasks: [] })
    await selection.revalidate()
  }, sectionId === undefined ? 'Колонка добавлена.' : 'Название колонки сохранено.')
}

function addTask(sectionId: number, fields: Partial<ProjectFields>) {
  void save(async () => {
    const task = await createTask(props.projectId, { ...fields, sectionId }, props.userId)
    const section = board.value?.sections.find(({ id }) => id === task.sectionId)
    if (section && !section.tasks.some(({ id }) => id === task.id)) section.tasks.push(task)
    await selection.revalidate()
    if (visibleSections.value.some(({ tasks }) => tasks.some(({ id }) => id === task.id))) {
      return 'task-title-' + task.id
    }
  }, 'Задача создана.')
}

function editTask(taskId: number, fields: Partial<ProjectFields>) {
  const savedDraft = editorDraft.value
  void save(async () => {
    const accountId = await verifyEditorAccount()
    const updated = await updateTask(props.projectId, taskId, fields, accountId)
    const task = boardTask(updated.id)
    if (task) Object.assign(task, { name: updated.name, description: updated.description, key: updated.key })
    drafts.clearSaved(taskId, savedDraft)
    await selection.revalidate()
  }, 'Задача сохранена.', 'task')
}

function boardTask(taskId: number) {
  return board.value?.sections.flatMap(section => section.tasks).find(task => task.id === taskId)
}

function updateFieldValues(taskId: number, fields: TaskField[]) {
  const task = boardTask(taskId)
  if (task) task.fields = fields
  const matching = results.value?.sections.flatMap(section => section.tasks).find(task => task.id === taskId)
  if (matching) matching.fields = fields
}

function acceptFieldWrite(taskId: number, fields: TaskField[]) {
  recentFieldWrites.set(taskId, { revision: ++fieldWriteRevision, fields })
  updateFieldValues(taskId, fields)
  selection.revalidate()
  if (taskAction.value?.taskId === taskId || relatedId.value === taskId) historyRevision.value++
}

function addPlacement(taskId: number, targetProjectId: number, sectionId: number) {
  void save(async () => {
    await placeTask(props.projectId, taskId, targetProjectId, sectionId, props.userId)
  }, 'Задача добавлена в другой проект.', 'task')
}

function cancelArchive() {
  const action = archiveDialog.value
  archiveDialog.value = null
  if (action) void restoreFocus(action.origin, { preventScroll: true })
}

async function completeArchive(archived: boolean, remaining: TaskPlacement[]) {
  const action = archiveDialog.value
  if (!action) return
  archiveDialog.value = null
  if (taskAction.value?.taskId === action.task.id) closeTask()
  for (const section of board.value?.sections ?? []) section.tasks = section.tasks.filter(task => task.id !== action.task.id)
  selection.refresh()
  notice.value = archived
    ? { text: 'Задача архивирована.', detail: 'Восстановление доступно из архива.', role: 'status', archiveLink: true, toast: true }
    : { text: 'Задача снята с этой доски.', role: 'status', toast: true,
        detail: remaining.length === 1 ? 'Она остаётся на доске «' + remaining[0]?.projectName + '».' : undefined }
  await load({ keepBoard: true })
  await nextTick()
  noticeElement.value?.focus({ preventScroll: true })
}

async function moveCard(taskId: number, sectionId: number, beforeTaskId: number | null, fromForm = false) {
  if (pending.value) return

  pending.value = true
  notice.value = null
  try {
    await moveTask(props.projectId, taskId, sectionId, beforeTaskId, props.userId)
    if (taskAction.value?.kind === 'view-task' && taskAction.value.taskId === taskId) historyRevision.value++
    notice.value = { text: 'Задача перемещена.', role: 'status' }
  } catch (error) {
    if (handleViewError(error)) return
    const failure = error instanceof ProjectRequestError ? error : undefined
    const messages: Record<string, string> = {
      task_not_found: 'Карточка уже недоступна.',
      section_not_found: 'Колонка уже недоступна. Выберите другую колонку.',
      anchor_not_found: 'Позиция уже недоступна. Выберите другую позицию.',
    }
    notice.value = {
      text: messages[failure?.code ?? ''] ?? 'Не удалось переместить задачу. Попробуйте ещё раз.',
      role: 'alert',
    }
  } finally {
    if (notice.value) {
      if (fromForm) taskAction.value = null
      await load({ keepBoard: true })
    }
    pending.value = false
  }
  if (fromForm) {
    if (notice.value?.role === 'status') {
      await restoreFocus('task-title-' + taskId)
    } else {
      await nextTick()
      noticeElement.value?.focus()
    }
  }
}

function startDrag(event: DragEvent, taskId: number) {
  if (sort.value !== 'manual' || pending.value || inlineEditing.value || !event.dataTransfer) {
    event.preventDefault()
    return
  }
  event.dataTransfer.effectAllowed = 'move'
  event.dataTransfer.setData('text/plain', String(taskId))
  draggedTaskId.value = taskId
}

function endDrag() {
  draggedTaskId.value = null
  dropTarget.value = null
}

function allowDrop(event: DragEvent, sectionId: number, beforeTaskId: number | null) {
  if (draggedTaskId.value === null || pending.value) return
  if (draggedTaskId.value === beforeTaskId) {
    dropTarget.value = null
    return
  }
  event.preventDefault()
  if (event.dataTransfer) event.dataTransfer.dropEffect = 'move'
  if (dropTarget.value?.sectionId !== sectionId || dropTarget.value.beforeTaskId !== beforeTaskId) {
    dropTarget.value = { sectionId, beforeTaskId }
  }
}

function leaveColumns(event: DragEvent) {
  const columns = event.currentTarget as HTMLElement
  if (!(event.relatedTarget instanceof Node) || !columns.contains(event.relatedTarget)) {
    dropTarget.value = null
  }
}

function dropCard(event: DragEvent, sectionId: number, beforeTaskId: number | null) {
  const taskId = draggedTaskId.value
  if (taskId === null || taskId === beforeTaskId) return
  event.preventDefault()
  endDrag()
  void moveCard(taskId, sectionId, beforeTaskId)
}

function refreshArchive() {
  if (readOnly.value && !pending.value) void load({ keepBoard: true, reportError: false })
}

function refreshProjectStorage(event: StorageEvent) {
  if (event.key === projectSectionsChangeKey && !pending.value) void load({ keepBoard: true })
}

onMounted(() => {
  const url = new URL(window.location.href)
  if (url.searchParams.get('restored') === '1') {
    notice.value = { text: 'Задача восстановлена.', detail: 'Задача вернулась в исходные колонки.', role: 'status', toast: true }
    url.searchParams.delete('restored')
    window.history.replaceState(window.history.state, '', url)
  }
  void load()
  window.addEventListener('focus', refreshArchive)
  window.addEventListener('storage', refreshProjectStorage)
})
onBeforeUnmount(() => {
  window.removeEventListener('focus', refreshArchive)
  window.removeEventListener('storage', refreshProjectStorage)
})
</script>

<template>
  <div class="board-layout" :class="{
    'with-project-sidebar': project && !loadError,
  }">
    <ProjectSidebar v-if="project && !loadError" :project-id="project.id" @unauthenticated="emit('unauthenticated')" />
    <section class="board" aria-label="Доска проекта" @keydown.esc="view === 'board' && inlineEditing && cancelInline()">
      <div class="board-toolbar">
        <a class="back-link" :href="'/projects/' + projectId">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
            <path d="m14 7-5 5 5 5" />
          </svg>
          К проекту
        </a>
        <div v-if="notice && !loading && !unavailable && !loadError" ref="noticeElement" tabindex="-1"
          class="message board-notice" :class="{ 'board-notice-toast': notice.toast }">
          <div :role="notice.role">
            <strong v-if="notice.toast">{{ notice.text }}</strong><template v-else>{{ notice.text }}</template>
            <span v-if="notice.detail">{{ notice.detail }}</span>
          </div>
          <a v-if="notice.archiveLink" :href="'/projects/' + projectId + '/archive'">Открыть архив</a>
          <button v-if="notice.toast" class="icon-button" type="button" aria-label="Закрыть уведомление" @click="notice = null">×</button>
        </div>
      </div>
      <p v-if="loading" role="status">Загрузка доски…</p>
      <p v-else-if="unavailable" class="message" role="alert">Проект недоступен.</p>
      <template v-else-if="loadError">
        <p ref="noticeElement" class="message" role="alert" tabindex="-1">{{ notice?.text }} {{ loadError }}</p>
        <button class="button" type="button" @click="load()">Повторить</button>
      </template>
      <template v-else-if="board && project">
        <p v-if="readOnly" class="message" role="status">Проект в архиве. Доступен только для чтения.</p>
        <p v-for="failure in fieldSaveErrors" :key="failure.key" class="message" role="alert">{{ failure.text }}</p>
        <div class="board-header">
          <h2 id="board-title" class="page-title" tabindex="-1">{{ project.name }}</h2>
          <div class="board-view-controls">
            <div class="board-view-options">
              <div class="board-view-switch" role="group" aria-label="Представление проекта">
                <button class="button" type="button" aria-controls="project-kanban"
                  :aria-pressed="view === 'board'" @click="selection.chooseLayout('board')">
                  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" aria-hidden="true">
                    <path d="M5 3v18m7-18v18m7-18v18" />
                  </svg>
                  Доска
                </button>
                <button id="show-task-list" class="button" type="button" aria-controls="project-task-list"
                  :aria-pressed="view === 'list'" @click="endDrag(); selection.chooseLayout('list')">
                  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                    <path d="M9 5h12M9 12h12M9 19h12M3 5h2M3 12h2M3 19h2" />
                  </svg>
                  Список
                </button>
              </div>
              <ProjectViewFields v-if="fieldDisplay && !readOnly" :project-id="projectId" :account-id="userId" :view="view"
                :definitions="fieldDisplay.definitions" :selected-keys="fieldPickerKeys" :can-manage="canManage"
                :temporary="temporary"
                @saved="acceptDisplaySettings" @unavailable="markUnavailable"
                @unauthenticated="emit('unauthenticated')" @session-changed="emit('session-changed')" />
              <BoardViewTools v-if="fieldDisplay" ref="viewTools" :project-id="projectId" :account-id="userId"
                :config="{ ...config, query, fieldKeys: currentFieldKeys }" :sections="board.sections"
                :definitions="fieldDisplay.definitions" :selected="saved" :read-only="readOnly"
                @search="query = $event" @apply="selection.apply" @select="selection.select"
                @ordinary="selection.ordinary" @saved="selection.activate($event)" @shared="saved = $event"
                @failure="handleViewError" />
            </div>
            <button v-if="canManage && view === 'board'" id="add-section" class="button" type="button"
              aria-label="Добавить колонку"
              :disabled="pending || !!inlineEditing" @click="beginInline({ kind: 'new-section' }, 'add-section')">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                <path d="M12 5v14M5 12h14" />
              </svg>
              <span class="add-section-label">Добавить колонку</span>
              <span class="add-section-compact" aria-hidden="true">Колонка</span>
            </button>
          </div>
          <div v-if="temporary || busy" class="selection-summary">
            <span class="selection-count" role="status">{{ busy ? 'Ищем задачи…' : results ? taskCount(matchingCount) : '' }}</span>
            <div v-if="filters.length && fieldDisplay" class="selection-chips">
              <button v-for="(condition, index) in filters" :key="index" type="button" class="button selection-chip"
                :aria-label="'Убрать условие «' + conditionLabel(condition, board.sections, fieldDisplay.definitions) + '»'"
                @click="selection.remove(index)">
                {{ conditionLabel(condition, board.sections, fieldDisplay.definitions) }} <span aria-hidden="true">×</span>
              </button>
            </div>
            <span v-if="sort !== defaultSort(view)" class="selection-sort">
              <span aria-hidden="true">⇅</span> {{ boardSortLabel(sort, fieldDisplay?.definitions ?? []) }}
            </span>
            <span v-if="selectionChanged" class="selection-sort">Изменено для вас</span>
            <button v-if="hasCriteria" class="button selection-reset" type="button" @click="selection.reset">
              <span class="selection-reset-full">{{ filters.length || sort !== defaultSort(view) ? 'Сбросить поиск и фильтры' : 'Очистить поиск' }}</span>
              <span class="selection-reset-short">Сбросить</span>
            </button>
            <button v-if="!readOnly && (!saved || selectionChanged) && results" class="button selection-save" type="button"
              @click="viewTools?.openSave()">＋ {{ saved?.owned === false ? 'Сохранить копию…' : 'Сохранить вид…' }}</button>
          </div>
          <p v-if="selectionError" class="selection-error" role="alert">{{ selectionError }}
            <button v-if="temporary" class="button selection-reset" type="button" @click="selection.refresh">Повторить</button>
          </p>
        </div>
        <BoardEditor v-if="inlineEditing?.kind === 'new-section'" v-show="view === 'board'" class="new-section"
          title="Новая колонка" submit-label="Создать колонку"
          :pending="pending" :error="inlineError" @submit="saveColumn($event)" @cancel="cancelInline" />

        <div v-if="showEmptySelection" class="surface selection-empty">
          <h3>Задачи не найдены</h3>
          <p>Измените запрос или уберите условия поиска.</p>
          <div>
            <button class="button" type="button" @click="viewTools?.openFilters()">Изменить условия</button>
            <button class="button selection-reset" type="button" @click="selection.reset">Сбросить поиск и фильтры</button>
          </div>
        </div>
        <div id="project-kanban" v-show="showMatchingTasks && !showEmptySelection && view === 'board'" class="columns" role="region"
          aria-label="Колонки доски" tabindex="0" @dragleave="leaveColumns">
          <section v-for="section in visibleSections" :key="section.id" class="column"
            :aria-labelledby="'section-' + section.id"
            @dragover="allowDrop($event, section.id, null)" @drop="dropCard($event, section.id, null)">
            <div class="column-header">
              <h3 :id="'section-' + section.id">{{ section.name }}</h3>
              <span class="column-count" :aria-label="'Количество задач: ' + section.tasks.length">{{ section.tasks.length }}</span>
              <button v-if="canManage" :id="'rename-section-' + section.id" class="icon-button column-rename"
                type="button" title="Переименовать колонку" aria-label="Переименовать колонку" :disabled="pending || !!inlineEditing"
                @click="beginInline({ kind: 'rename-section', sectionId: section.id }, 'rename-section-' + section.id)">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true">
                  <path d="M5 16v3h3l10-10-3-3L5 16Zm8-8 3 3" />
                </svg>
              </button>
            </div>
            <BoardEditor v-if="inlineEditing?.kind === 'rename-section' && inlineEditing.sectionId === section.id"
              title="Переименование колонки" submit-label="Сохранить название колонки" :initial="section"
              :pending="pending" :error="inlineError" @submit="saveColumn($event, section.id)" @cancel="cancelInline" />
            <BoardEditor v-if="inlineEditing?.kind === 'new-task' && inlineEditing.sectionId === section.id" class="new-task"
              title="Новая задача" submit-label="Создать задачу" task
              :pending="pending" :error="inlineError" @submit="addTask(section.id, $event)" @cancel="cancelInline" />
            <button v-else-if="!readOnly" :id="'add-task-' + section.id" class="button column-add" type="button" :disabled="pending || !!inlineEditing"
              @click="beginInline({ kind: 'new-task', sectionId: section.id }, 'add-task-' + section.id)">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                <path d="M12 5v14M5 12h14" />
              </svg>
              Добавить задачу
            </button>

            <TaskCard v-for="task in section.tasks" :key="task.id" :task="task" :project-id="board.projectId" :disabled="pending"
              :field-keys="boardFieldKeys" :completion="readOnly ? undefined : completion" :read-only="readOnly"
              :selected="activeTask?.task.id === task.id"
              :class="{ 'drop-before': dropTarget?.beforeTaskId === task.id }"
              :draggable="!readOnly && sort === 'manual' && !pending && !inlineEditing" :show-grip="!readOnly && sort === 'manual'"
              @open="openTask({ kind: 'view-task', taskId: task.id }, 'task-title-' + task.id)"
              @action="openTask({ kind: $event, taskId: task.id }, 'task-actions-' + task.id)"
              @dragstart="startDrag($event, task.id)" @dragend="endDrag"
              @dragover.stop="allowDrop($event, section.id, task.id)" @drop.stop="dropCard($event, section.id, task.id)" />
            <div v-if="draggedTaskId !== null" class="drop-end"
              :class="{ 'drop-end-active': dropTarget?.sectionId === section.id && dropTarget.beforeTaskId === null }">
              В конец колонки
            </div>
          </section>
        </div>
        <div id="project-task-list" v-show="showMatchingTasks && !showEmptySelection && view === 'list'">
          <TaskList v-if="view === 'list'" :sections="visibleSections" :project-id="board.projectId" :selected-id="activeTask?.task.id" :task-order="results?.taskOrder"
            :field-keys="listFieldKeys ?? undefined" :completion="readOnly ? undefined : completion" :definitions="fieldDisplay?.definitions"
            :persist-field="readOnly ? undefined : taskFieldWrites.save" :read-only="readOnly"
            :disabled="pending" @open="(taskId) => openTask({ kind: 'view-task', taskId }, 'task-title-' + taskId)"
            @action="(kind, taskId) => openTask({ kind, taskId }, 'task-actions-' + taskId)" />
        </div>
      </template>
    </section>
    <TaskRelatedPanel v-if="relatedId !== undefined && taskAction" id="task-panel" class="board-task-panel"
      :key="relatedId" :task-id="relatedId" :project-id="projectId" :account-id="userId" :read-only="readOnly"
      :completion="completion" :field-writes="taskFieldWrites" :field-revision="historyRevision"
      @navigate="navigateRelationship" @changed="relationshipsChanged" @dismiss="closeTask"
      @unauthenticated="emit('unauthenticated')" @session-changed="emit('session-changed')" />
    <TaskPanel v-else-if="activeTask && taskAction && board && !loadError" id="task-panel" class="board-task-panel"
      :class="{ 'has-custom-task-fields': activeTask.task.fields?.some(field => field.key !== 'deadline') }"
      :key="taskAction.kind + '-' + taskAction.taskId" :title="panelTitle" :task-name="activeTask.task.name"
      :task-reference="activeTask.task.key ?? 'ID ' + activeTask.task.id" :section="activeTask.section.name" :pending="pending"
      :editing="taskAction.kind === 'view-task' && !!editorInitial" :tabbed="taskAction.kind === 'view-task' && !editorInitial"
      @dismiss="closeTask">
      <template v-if="relationshipDetails?.parent && taskAction.kind === 'view-task' && !editorInitial" #relationship>
        <TaskParentLink :task="relationshipDetails" :project-id="projectId" in-panel @navigate="navigateRelationship" />
      </template>
      <template v-if="taskAction.kind === 'view-task' && !editorInitial" #completion>
        <TaskCompletionButton v-if="!readOnly" :task="activeTask.task" :completion="completion" source="panel" :disabled="pending" />
        <span v-else>{{ activeTask.task.completed ? 'Выполнена' : 'Не выполнена' }}</span>
      </template>
      <template v-if="taskAction.kind === 'view-task' && !editorInitial" #completion-problem>
        <TaskCompletionNotice :task-id="activeTask.task.id" :completion="completion" source="panel" />
      </template>
      <template v-if="taskAction.kind === 'view-task' && !editorInitial" #actions>
        <TaskActionMenu v-if="!readOnly" id-prefix="panel-task" :task-id="activeTask.task.id" :task-name="activeTask.task.name" :disabled="pending"
          @select="kind => openTask({ kind, taskId: activeTask!.task.id }, 'panel-task-actions-' + activeTask!.task.id)" />
      </template>
      <template v-if="taskAction.kind === 'view-task'">
        <BoardEditor v-if="editorInitial"
          title="Редактирование задачи" submit-label="Сохранить задачу" :initial="editorInitial" :draft="editorDraft" task pane
          :pending="pending" :error="taskError" @draft="updateDraft(activeTask.task.id, $event)"
          @submit="editTask(activeTask.task.id, $event)" @cancel="cancelTaskEdit(activeTask.task.id)" />
        <TaskDiscussionTabs v-else in-panel :task-id="activeTask.task.id" :account-id="userId" :history-revision="historyRevision + completion.revision(activeTask.task.id)" :read-only="readOnly"
          @unauthenticated="emit('unauthenticated')">
          <p v-if="activeTask.task.description" class="full-description" tabindex="0">{{ activeTask.task.description }}</p>
          <p v-else class="empty-description">Описание пока не добавлено.</p>
          <TaskFieldValues :task-id="activeTask.task.id" :initial="activeTask.task.fields" :writes="taskFieldWrites" :read-only="readOnly"
            @values="updateFieldValues" @unauthenticated="emit('unauthenticated')" />
          <TaskRelationships v-if="relationshipDetails" :task="relationshipDetails" :account-id="userId" :project-id="projectId" in-panel :focus-relation="typeof returnFocusId === 'string' ? returnFocusId : undefined"
            :completion="completion" :read-only="readOnly" @navigate="navigateRelationship" @changed="relationshipsChanged"
            @unauthenticated="emit('unauthenticated')" @session-changed="emit('session-changed')" />
          <p v-if="taskError" class="message" role="alert">{{ taskError }}</p>
        </TaskDiscussionTabs>
      </template>
      <TaskMoveForm v-else-if="taskAction.kind === 'move-task'" :task="activeTask.task" :sections="board.sections" :pending="pending"
        @submit="(sectionId, beforeTaskId) => activeTask && moveCard(activeTask.task.id, sectionId, beforeTaskId, true)" @cancel="closeTask" />
      <TaskPlacementForm v-else-if="taskAction.kind === 'place-task'" :key="placementAttempt"
        :source-id="projectId" :pending="pending" :error="taskError"
        @submit="(targetId, sectionId) => activeTask && addPlacement(activeTask.task.id, targetId, sectionId)"
        @change="taskError = ''" @cancel="closeTask" @unauthenticated="emit('unauthenticated')" />
      <template v-if="taskAction.kind === 'view-task' && !editorInitial" #footer>
        <button v-if="!readOnly" ref="viewEditButton" class="button button-primary task-edit-button" type="button" :disabled="checkingEditor || pending"
          @click="beginTaskEdit">{{ checkingEditor ? 'Открываем редактор…' : 'Редактировать' }}</button>
        <TaskCopyActions class="board-task-copy" :task-id="activeTask.task.id" compact />
      </template>
    </TaskPanel>
    <TaskArchiveDialog v-if="archiveDialog" :project-id="projectId" :account-id="userId" :task="archiveDialog.task"
      :unplace="archiveDialog.unplace" @cancel="cancelArchive" @complete="completeArchive"
      @unauthenticated="emit('unauthenticated')" @session-changed="emit('session-changed')" />
  </div>
</template>

<style scoped>
.board-task-copy {
  margin-top: 0.6rem;
}

.board-layout {
  position: relative;
  display: grid;
  flex: 1;
  grid-template-columns: minmax(0, 1fr);
  grid-template-rows: minmax(0, 1fr);
  min-width: 0;
  min-height: 0;
}

.board-task-panel {
  /* Use the board's grid area as the containing block, including below the collapsed sidebar. */
  position: absolute;
  grid-area: -2 / -2 / -1 / -1;
  inset-block: 0;
  inset-inline-end: 0;
  inline-size: min(100%, clamp(22rem, 30vw, 27rem));
  z-index: 1;
}

@media (width > 64rem) {
  .with-project-sidebar {
    grid-template-columns: 14rem minmax(0, 1fr);
  }
}

@media (max-width: 64rem) {
  .with-project-sidebar {
    grid-template-rows: auto minmax(0, 1fr);
  }

  .board-layout > .project-sidebar {
    grid-column: 1 / -1;
  }
}

.board {
  min-width: 0;
  min-height: 0;
  padding: clamp(1rem, 2vw, 1.6rem) var(--page-gutter) 1.5rem;
  overflow: auto;
  overscroll-behavior: contain;
}

.board-toolbar {
  display: grid;
  grid-template-columns: max-content minmax(0, 1fr);
  align-items: center;
  gap: 0.65rem;
  min-block-size: 3rem;
}

.board-header {
  display: grid;
  gap: 0.75rem;
  margin-block: 0.65rem 1rem;
}

.board-view-controls {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 0.5rem;
}

.board-view-options {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 0.65rem;
  min-width: 0;
  max-width: 100%;
}

.selection-summary, .selection-chips {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: .4rem;
  min-width: 0;
  font-size: .85rem;
}

.selection-count { font-weight: 600; margin-inline-end: .6rem; }
.selection-sort { color: var(--color-muted); margin-inline: .35rem; }
.selection-summary .button { min-height: 2rem; font-size: .85rem; }
.selection-chip { color: var(--color-accent); background: var(--color-selected); overflow-wrap: anywhere; max-width: 100%; }
.selection-reset { color: var(--color-accent); border-color: transparent; background: transparent; }
.selection-reset-short { display: none; }
.selection-save { margin-inline-start: auto; }
.selection-error { margin: 0; overflow-wrap: anywhere; }
.selection-empty { padding: clamp(2.5rem, 8vw, 5rem) 1rem; text-align: center; }
.selection-empty h3 { margin: 0; }
.selection-empty p { color: var(--color-muted); }
.selection-empty > div { display: flex; flex-wrap: wrap; gap: .5rem; justify-content: center; }

.add-section-compact { display: none; }

.board-header h2 {
  min-width: 0;
}

.board-view-switch {
  display: inline-flex;
  flex-wrap: wrap;
  padding: 0.1875rem;
  border: 1px solid var(--color-border);
  border-radius: 0.55rem;
  background: var(--color-surface);
}

.board-view-switch .button {
  min-width: 5.85rem;
  min-height: 2.25rem;
  padding-inline: 0.6rem;
  border: 0;
  border-radius: 0.375rem;
  color: var(--color-muted);
}

.board-view-switch .button[aria-pressed='true'] {
  background: var(--color-selected);
  color: var(--color-accent);
}

.board-notice {
  justify-self: end;
  max-inline-size: 100%;
  margin: 0;
  padding: 0.3rem 0.6rem;
  font-size: 0.875rem;
  line-height: 1.35;
}
.board-notice span { display: block; color: var(--color-muted); }
.board-notice a { display: inline-block; margin-top: .3rem; color: var(--color-accent); }
.board-notice-toast { position: fixed; inset: 4.65rem var(--page-gutter) auto auto; z-index: 4;
  width: min(24rem, 100% - 2 * var(--page-gutter)); padding: .8rem 3rem .8rem 1rem; box-shadow: var(--shadow-menu); }
.board-notice-toast span { margin-top: .35rem; }
.board-notice-toast .icon-button { position: absolute; inset: .35rem .35rem auto auto; }
@media (max-width: 46rem) {
  .board-notice-toast { inset: auto var(--page-gutter) 1rem; }
}

.columns {
  display: flex;
  align-items: stretch;
  gap: 0.85rem;
  margin-inline: -0.25rem;
  padding: 0.25rem 0.25rem 0.75rem;
  overflow-x: auto;
  scrollbar-color: var(--color-scrollbar) transparent;
}

.column {
  display: grid;
  align-content: start;
  gap: 0.55rem;
  flex: 1 0 min(17rem, 88%);
  min-width: 0;
  max-width: 26rem;
  min-height: 18rem;
  padding: 0.65rem;
  border: 1px solid var(--color-border);
  border-radius: 0.85rem;
  background: var(--color-column);
}

.column-header {
  display: flex;
  align-items: center;
  gap: 0.45rem;
  min-height: 2rem;
  padding-inline-start: 0.2rem;
}

.column-header h3 {
  min-width: 0;
  margin: 0;
  overflow-wrap: anywhere;
  font-size: 1rem;
  line-height: 1.35;
}

.column-count {
  min-width: 1.3rem;
  padding: 0.1rem 0.3rem;
  border-radius: 0.4rem;
  background: var(--color-hover);
  color: var(--color-muted);
  font-size: 0.75rem;
  font-variant-numeric: tabular-nums;
  text-align: center;
}

.column-rename {
  margin-inline-start: auto;
}

.column .column-add {
  justify-content: flex-start;
  min-width: 0;
  border-color: transparent;
  background: transparent;
  color: var(--color-accent);
}

.column .column-add:hover:not(:disabled) {
  background: var(--color-hover);
}

.new-task, .new-section {
  min-width: 0;
  padding: 0.75rem;
  border: 1px solid var(--color-border);
  border-radius: 0.7rem;
  background: var(--color-surface);
}

.new-section {
  max-width: 25rem;
  margin-block: 0 1rem;
}

.drop-end {
  padding: 0.45rem 0.6rem;
  border: 1px dashed var(--color-muted);
  border-radius: 0.5rem;
  color: var(--color-muted);
  font-size: 0.875rem;
}

.drop-end-active {
  outline: 2px solid var(--color-accent);
  color: var(--color-accent);
}

.full-description, .empty-description {
  margin: 0.75rem 0 0;
  overflow-wrap: anywhere;
  line-height: 1.55;
}

.full-description {
  white-space: pre-wrap;
}

.empty-description {
  color: var(--color-muted);
}

@media (max-width: 46rem) {
  .board-view-controls { display: grid; grid-template-columns: max-content max-content minmax(0, 1fr); justify-content: start; }
  .board-view-options { display: contents; }
  .board-view-controls :deep(.board-view-tools) { grid-column: 1 / -1; grid-row: 2; }
  #add-section { grid-column: 3; grid-row: 1; justify-self: end; }
  .selection-summary .button { min-height: 2.5rem; }
  .selection-chips, .selection-reset-full { display: none; }
  .selection-reset-short { display: inline; }

  .board-layout:has(.board-task-panel) > .board {
    padding-block-end: 60dvh;
    scroll-padding-block-end: 60dvh;
  }

  .board-view-switch .button {
    min-width: 5.25rem;
    padding-inline: 0.45rem;
  }

  .board-view-controls > .button {
    padding-inline: 0.5rem;
  }

  .board-task-panel {
    inset-block-start: auto;
    inline-size: 100%;
    block-size: 52.38%;
  }

  .board-task-panel.has-custom-task-fields:has(:deep([data-task-tab="description"][aria-selected="true"])) {
    block-size: min(67%, 31rem);
  }

  .board-task-panel:has(:deep([data-task-tab="comments"][aria-selected="true"])) {
    block-size: 66.83%;
  }

  .board-task-panel:has(:deep([data-task-tab="history"][aria-selected="true"])) {
    block-size: 60%;
  }

  .task-edit-button {
    min-height: 2.25rem;
  }

  .board-task-copy {
    margin-top: 0.4rem;
  }
}

@media (max-width: 28rem) {
  .board-view-controls:has(#add-section),
  .board-view-controls:has(#add-section) .board-view-options {
    column-gap: 0.35rem;
  }

  .board-view-controls:has(#add-section) .board-view-switch .button {
    min-width: 4.7rem;
    padding-inline: 0.25rem;
  }

  #add-section { gap: 0.25rem; padding-inline: 0.35rem; }
  .add-section-label { display: none; }
  .add-section-compact { display: inline; }
}
</style>
