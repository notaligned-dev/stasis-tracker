export type ProjectFields = { name: string; description: string }
export type Project = ProjectFields & { id: number; ownerId: number }
export type ProjectMember = { id: number; login: string; role: 'owner' | 'member' }

export class ProjectRequestError extends Error {
  constructor(readonly status: number, readonly code?: string) {
    super('Project API returned HTTP ' + status)
  }
}

async function json<T>(response: Response): Promise<T> {
  if (!response.ok) {
    const body = await response.json().catch(() => null)
    throw new ProjectRequestError(response.status, body?.error)
  }
  return response.json()
}

const collection = '/api/projects'

export function listProjects(): Promise<Project[]> {
  return fetch(collection).then(json<Project[]>)
}

export function getProject(id: string): Promise<Project> {
  return fetch(collection + '/' + id).then(json<Project>)
}

export function getProjectMembers(id: string): Promise<ProjectMember[]> {
  return fetch(collection + '/' + id + '/members').then(json<ProjectMember[]>)
}

export function saveProject(changes: Partial<ProjectFields>, id?: string): Promise<Project> {
  return writeProject(id === undefined ? collection : collection + '/' + id,
    id === undefined ? 'POST' : 'PATCH', changes)
}

export function addProjectMember(id: string, login: string): Promise<ProjectMember> {
  return writeProject(collection + '/' + id + '/members', 'POST', { login })
}

export function removeProjectMember(id: string, userId: number): Promise<{ id: number }> {
  return writeProject(collection + '/' + id + '/members/' + userId, 'DELETE')
}

async function writeProject<T>(path: string, method: 'POST' | 'PATCH' | 'DELETE', data?: object): Promise<T> {
  const tokens = await json<{ projects: string }>(await fetch('/api/auth/csrf'))
  const headers: Record<string, string> = { 'X-CSRF-Token': tokens.projects }
  const options: RequestInit = { method, headers }
  if (data !== undefined) {
    headers['Content-Type'] = 'application/json'
    options.body = JSON.stringify(data)
  }

  return json<T>(await fetch(path, options))
}
