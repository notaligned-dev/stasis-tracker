export type ProjectFields = { name: string; description: string }
export type ProjectChanges = Partial<ProjectFields & { code: string | null; projectSectionId: number | null }>
export type Project = ProjectFields & { id: number; ownerId: number; code?: string; projectSectionId?: number; archivedAt?: string }
export type ProjectSection = { id: number; name: string; ownerId: number }
export type ProjectMember = { id: number; login: string; role: 'owner' | 'member' }
export type TaskFieldType = 'text' | 'date' | 'number' | 'member' | 'choice' | 'duration'
export type TaskFieldOption = { id: string; label: string; retired?: boolean }
export type TaskFieldDefinition = { key: string; name: string; type: TaskFieldType; options?: TaskFieldOption[]; members?: TaskFieldOption[] }
export type TaskField = TaskFieldDefinition & { value: string | null; label?: string | null; projectId?: number; unavailable?: boolean; formerMember?: boolean }
export type BoardTask = ProjectFields & { id: number; sectionId: number; position: number; key?: string; completed?: boolean; fields?: TaskField[]; subtaskCount?: number; parent?: TaskReference }
export type TaskPlacement = {
  projectId: number
  projectName: string
  sectionId: number
  sectionName: string
  position: number
  key?: string
  projectArchived?: boolean
}
export type TaskReference = { id: number; name: string; placements: TaskPlacement[]; completed?: boolean; archivedAt?: string; readOnly?: boolean }
export type CompletionBlocker = { id: number; name: string; key?: string }
export type TaskRelationType = 'blocks' | 'waits_for' | 'related'
export type TaskRelation = { id: string; type: TaskRelationType; task: TaskReference }
export type TaskDetails = TaskReference & {
  description: string
  deleteConfirmation?: string
  deleteSubtasks?: Pick<TaskReference, 'id' | 'name'>[]
  parent?: TaskReference
  subtasks?: TaskReference[]
}
export type SubtaskCandidate = { id: number; name: string; placement: TaskPlacement }
export type SubtaskTarget = Pick<TaskPlacement, 'projectId' | 'sectionId'>
export type ArchivedTask = { id: number; name: string; key?: string; sectionName: string; archivedAt: string }
export type TaskArchiveAction = 'archive' | 'archive-last' | 'unplace'
export type TaskComment = {
  id: number
  author: { id: number; login: string }
  createdAt: string
  text: string
  source: 'web' | 'api' | 'ai'
}
export type TaskHistoryValues = {
  name?: string
  description?: string
  sectionId?: number
  sectionName?: string | null
  position?: number
  index?: number
  field?: TaskField
  relationType?: TaskRelationType
  completed?: boolean
}
export type TaskHistoryEvent = {
  operation: 'created' | 'updated' | 'completion_changed' | 'moved' | 'placement_added' | 'placement_removed' | 'archived' | 'restored' | 'subtask_created' | 'subtask_linked' | 'subtask_unlinked' | 'relation_added' | 'relation_removed'
  relatedTask?: Pick<TaskReference, 'id' | 'name'>
  author: { id: number; login: string | null }
  createdAt: string
  project: { id: number; name: string } | null
  oldValues: TaskHistoryValues | null
  newValues: TaskHistoryValues | null
}
export type TaskHistoryPage = { events: TaskHistoryEvent[]; nextCursor: string | null }
export type BoardSection = { id: number; name: string; tasks: BoardTask[] }
export type ProjectView = 'board' | 'list'
export type FieldDisplaySettings = {
  definitions: TaskFieldDefinition[]
  views: Record<ProjectView, string[] | null>
}
export type BoardSort = 'manual' | 'id-asc' | 'name-asc' | 'deadline-asc' | 'deadline-desc' | `field_${number}-${'asc' | 'desc'}`
export type BoardFilter = { field: string; op: string; value: string | number }
export type BoardSelection = { layout: ProjectView; query: string; sort: BoardSort; filters: BoardFilter[] }
export type SavedViewConfig = BoardSelection & { fieldKeys: string[] | null }
export type SavedProjectView = { id: number; name: string; author: string; owned: boolean; shared: boolean; config: SavedViewConfig }
export type ProjectBoard = {
  projectId: number; sections: BoardSection[]; fieldDisplay?: FieldDisplaySettings
  taskOrder?: number[]; savedView?: SavedProjectView; layout?: ProjectView
}

export class ProjectRequestError extends Error {
  constructor(readonly status: number, readonly code?: string, readonly blockers?: CompletionBlocker[]) {
    super('Project API returned HTTP ' + status)
  }
}

async function json<T>(response: Response): Promise<T> {
  if (!response.ok) {
    const body = await response.json().catch(() => null)
    throw new ProjectRequestError(response.status, body?.error, body?.blockers)
  }
  return response.json()
}

const collection = '/api/projects'
const projectSections = '/api/project-sections'

export function listProjectSections(): Promise<ProjectSection[]> {
  return fetch(projectSections).then(json<ProjectSection[]>)
}

export function createProjectSection(name: string, accountId: number): Promise<ProjectSection> {
  return writeProject(projectSections, 'POST', { name }, accountId)
}

export function renameProjectSection(id: number, name: string, accountId: number): Promise<ProjectSection> {
  return writeProject(projectSections + '/' + id, 'PATCH', { name }, accountId)
}

export function deleteProjectSection(id: number, accountId: number): Promise<{ id: number }> {
  return writeProject(projectSections + '/' + id, 'DELETE', undefined, accountId)
}

export function listProjects(archived = false): Promise<Project[]> {
  return fetch(archived ? collection + '/archive' : collection).then(json<Project[]>)
}

export function changeProjectArchive(id: string, archive: boolean, accountId: number): Promise<Project> {
  return writeProject(collection + '/' + id + '/archive', archive ? 'POST' : 'DELETE', undefined, accountId)
}

export function getProject(id: string): Promise<Project> {
  return fetch(collection + '/' + id).then(json<Project>)
}

export function getProjectMembers(id: string): Promise<ProjectMember[]> {
  return fetch(collection + '/' + id + '/members').then(json<ProjectMember[]>)
}

export function saveProject(changes: ProjectChanges, accountId: number, id?: string): Promise<Project> {
  return writeProject(id === undefined ? collection : collection + '/' + id,
    id === undefined ? 'POST' : 'PATCH', changes, accountId)
}

export function addProjectMember(id: string, login: string, accountId: number): Promise<ProjectMember> {
  return writeProject(collection + '/' + id + '/members', 'POST', { login }, accountId)
}

export function removeProjectMember(id: string, userId: number, accountId: number): Promise<{ id: number }> {
  return writeProject(collection + '/' + id + '/members/' + userId, 'DELETE', undefined, accountId)
}

export function getProjectBoard(id: string): Promise<ProjectBoard> {
  return fetch(collection + '/' + id + '/board?include=fields', { cache: 'no-store' }).then(json<ProjectBoard>)
}

export function getBoardSelection(id: string, selection: BoardSelection | { savedViewId: number }, signal?: AbortSignal): Promise<ProjectBoard> {
  const params = new URLSearchParams({ include: 'fields' })
  if ('savedViewId' in selection) {
    params.set('savedViewId', String(selection.savedViewId))
  } else {
    const { layout, sort, query, filters } = selection
    for (const [key, value] of Object.entries({ layout, sort, query, filters: JSON.stringify(filters) })) params.set(key, value)
  }
  return fetch(collection + '/' + id + '/board?' + params, { cache: 'no-store', signal }).then(json<ProjectBoard>)
}

export function listSavedViews(id: string, signal?: AbortSignal): Promise<SavedProjectView[]> {
  return fetch(collection + '/' + id + '/views', { cache: 'no-store', signal }).then(json<SavedProjectView[]>)
}

export function createSavedView(id: string, name: string, shared: boolean, config: SavedViewConfig, accountId: number): Promise<SavedProjectView> {
  return writeProject(collection + '/' + id + '/views', 'POST', { name, shared, config }, accountId)
}

export function shareSavedView(id: string, viewId: number, shared: boolean, accountId: number): Promise<SavedProjectView> {
  return writeProject(collection + '/' + id + '/views/' + viewId, 'PATCH', { shared }, accountId)
}

export function saveFieldDisplay(id: string, view: ProjectView, keys: string[], accountId: number): Promise<{ keys: string[] }> {
  return writeProject(collection + '/' + id + '/board/fields/' + view, 'PATCH', { keys }, accountId)
}

export function listProjectTaskFields(id: string): Promise<TaskFieldDefinition[]> {
  return fetch(collection + '/' + id + '/task-fields', { cache: 'no-store' }).then(json<TaskFieldDefinition[]>)
}

export function createProjectTaskField(id: string, name: string, type: TaskFieldType, accountId: number, options?: { id?: string; label: string }[]): Promise<TaskFieldDefinition> {
  return writeProject(collection + '/' + id + '/task-fields', 'POST', { name, type, options }, accountId)
}

export function renameProjectTaskField(id: string, key: string, name: string, accountId: number, options?: { id?: string; label: string }[]): Promise<TaskFieldDefinition> {
  return writeProject(collection + '/' + id + '/task-fields/' + encodeURIComponent(key), 'PATCH', { name, options }, accountId)
}

export function listTaskFields(id: number, signal: AbortSignal): Promise<TaskField[]> {
  return fetch('/api/tasks/' + id + '/fields', { cache: 'no-store', signal }).then(json<TaskField[]>)
}

export function saveTaskField(id: number, key: string, value: string | null, accountId: number): Promise<TaskField[]> {
  return writeProject('/api/tasks/' + id + '/fields/' + encodeURIComponent(key), 'PATCH', { value }, accountId)
}

export function saveSection(projectId: string, name: string, accountId: number, sectionId?: number): Promise<Omit<BoardSection, 'tasks'>> {
  const sections = collection + '/' + projectId + '/sections'
  return sectionId === undefined
    ? writeProject(sections, 'POST', { name }, accountId)
    : writeProject(sections + '/' + sectionId, 'PATCH', { name }, accountId)
}

export function createTask(projectId: string, fields: Partial<ProjectFields> & { sectionId: number }, accountId: number): Promise<BoardTask> {
  return writeProject(collection + '/' + projectId + '/tasks', 'POST', fields, accountId)
}

export function getTask(projectId: string, taskId: number): Promise<BoardTask> {
  return fetch(collection + '/' + projectId + '/tasks/' + taskId, { cache: 'no-store' }).then(json<BoardTask>)
}

export function getTaskById(taskId: string, signal: AbortSignal): Promise<TaskDetails> {
  return fetch('/api/tasks/' + taskId, { cache: 'no-store', signal }).then(json<TaskDetails>)
}

export function createSubtask(taskId: number, fields: ProjectFields, accountId: number): Promise<{ id: number }> {
  return writeProject('/api/tasks/' + taskId + '/subtasks', 'POST', fields, accountId)
}

export function listTaskRelations(taskId: number, signal: AbortSignal): Promise<TaskRelation[]> {
  return fetch('/api/tasks/' + taskId + '/relations', { signal }).then(json<TaskRelation[]>)
}

export function findTaskRelationCandidates(taskId: number, query: string, signal: AbortSignal): Promise<TaskReference[]> {
  return fetch('/api/tasks/' + taskId + '/relations/candidates?query=' + encodeURIComponent(query), { signal })
    .then(json<TaskReference[]>)
}

export function addTaskRelation(taskId: number, targetId: number, type: TaskRelationType, accountId: number): Promise<TaskRelation> {
  return writeProject('/api/tasks/' + taskId + '/relations', 'POST', { taskId: targetId, type }, accountId)
}

export function removeTaskRelation(taskId: number, relationId: string, accountId: number): Promise<{ id: string }> {
  return writeProject('/api/tasks/' + taskId + '/relations/' + relationId, 'DELETE', undefined, accountId)
}

export function findSubtaskCandidates(taskId: number, query: string, signal: AbortSignal): Promise<SubtaskCandidate[]> {
  return fetch('/api/tasks/' + taskId + '/subtask-candidates?query=' + encodeURIComponent(query), { signal })
    .then(json<SubtaskCandidate[]>)
}

export function linkSubtask(parentId: number, childId: number, accountId: number): Promise<{ id: number }> {
  return writeProject('/api/tasks/' + parentId + '/subtasks/' + childId, 'PUT', undefined, accountId)
}

export function detachSubtask(parentId: number, childId: number, accountId: number, target?: SubtaskTarget): Promise<{ id: number }> {
  return writeProject('/api/tasks/' + parentId + '/subtasks/' + childId, 'DELETE', target, accountId)
}

export function placeSubtask(taskId: number, target: SubtaskTarget, accountId: number): Promise<{ id: number }> {
  return writeProject('/api/tasks/' + taskId + '/placements', 'POST', target, accountId)
}

export function editTaskById(taskId: number, fields: Partial<ProjectFields>, accountId: number): Promise<ProjectFields> {
  return writeProject('/api/tasks/' + taskId, 'PATCH', fields, accountId)
}

export function getArchivedTasks(projectId: string, signal: AbortSignal): Promise<{ projectName: string; tasks: ArchivedTask[]; projectArchived?: boolean }> {
  return fetch(collection + '/' + projectId + '/archived-tasks', { cache: 'no-store', signal })
    .then(json<{ projectName: string; tasks: ArchivedTask[] }>)
}

export function prepareArchiveAction(projectId: string, taskId: number, unplace: boolean, signal: AbortSignal): Promise<{ action: TaskArchiveAction; placements: TaskPlacement[] }> {
  return fetch(collection + '/' + projectId + '/tasks/' + taskId + '/archive-options?intent=' + (unplace ? 'unplace' : 'archive'),
    { cache: 'no-store', signal }).then(json<{ action: TaskArchiveAction; placements: TaskPlacement[] }>)
}

export function archiveTask(taskId: number, accountId: number, placements: TaskPlacement[]): Promise<{ id: number }> {
  return writeProject('/api/tasks/' + taskId + '/archive', 'POST', { projectIds: placements.map(({ projectId }) => projectId) }, accountId)
}

export function setTaskCompletion(taskId: number, completed: boolean, accountId: number): Promise<{ id: number; completed: boolean }> {
  return writeProject('/api/tasks/' + taskId + '/completion', 'PUT', { completed }, accountId)
}

export function restoreTask(taskId: number, accountId: number): Promise<{ id: number }> {
  return writeProject('/api/tasks/' + taskId + '/archive', 'DELETE', undefined, accountId)
}

export function deleteArchivedTask(taskId: number, accountId: number, confirmation: string): Promise<{ id: number }> {
  return writeProject('/api/tasks/' + taskId, 'DELETE', { confirmation }, accountId)
}

export function listTaskComments(taskId: number, signal: AbortSignal): Promise<TaskComment[]> {
  return fetch('/api/tasks/' + taskId + '/comments', { cache: 'no-store', signal }).then(json<TaskComment[]>)
}

export function listTaskHistory(taskId: number, signal: AbortSignal, cursor?: string): Promise<TaskHistoryPage> {
  const page = cursor ? '?cursor=' + encodeURIComponent(cursor) : ''
  return fetch('/api/tasks/' + taskId + '/history' + page, { cache: 'no-store', signal }).then(json<TaskHistoryPage>)
}

export function addTaskComment(taskId: number, text: string, accountId: number): Promise<TaskComment> {
  return writeProject('/api/tasks/' + taskId + '/comments', 'POST', { text }, accountId)
}

export function updateTask(projectId: string, taskId: number, changes: Partial<ProjectFields>, accountId: number): Promise<BoardTask> {
  return writeProject(collection + '/' + projectId + '/tasks/' + taskId, 'PATCH', changes, accountId)
}

export function placeTask(projectId: string, taskId: number, targetProjectId: number, sectionId: number, accountId: number): Promise<BoardTask> {
  return writeProject(collection + '/' + projectId + '/tasks/' + taskId + '/placements', 'POST', { targetProjectId, sectionId }, accountId)
}

export function removePlacement(projectId: string, taskId: number, accountId?: number): Promise<{ id: number }> {
  return writeProject(collection + '/' + projectId + '/tasks/' + taskId + '/placement', 'DELETE', undefined, accountId)
}

export function moveTask(projectId: string, taskId: number, sectionId: number, beforeTaskId: number | null, accountId: number): Promise<BoardTask> {
  return writeProject(collection + '/' + projectId + '/tasks/' + taskId + '/placement', 'PATCH', { sectionId, beforeTaskId }, accountId)
}

async function writeProject<T>(path: string, method: 'POST' | 'PATCH' | 'PUT' | 'DELETE', data?: object, accountId?: number): Promise<T> {
  const tokens = await json<{ projects: string }>(await fetch('/api/auth/csrf'))
  const headers: Record<string, string> = { 'X-CSRF-Token': tokens.projects }
  if (accountId !== undefined) headers['X-Stasis-Account-Id'] = String(accountId)
  const projectContext = window.location.pathname.match(/^\/projects\/([1-9]\d*)\/(?:board|archive)(?:\/|$)/)?.[1]
  if (projectContext && path.startsWith('/api/tasks/')) headers['X-Stasis-Project-Id'] = projectContext
  const options: RequestInit = { method, headers }
  if (data !== undefined) {
    headers['Content-Type'] = 'application/json'
    options.body = JSON.stringify(data)
  }

  return json<T>(await fetch(path, options))
}
