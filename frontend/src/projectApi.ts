export type ProjectFields = { name: string; description: string }
export type Project = ProjectFields & { id: number; ownerId: number }

export class ProjectRequestError extends Error {
  constructor(readonly status: number) {
    super('Project API returned HTTP ' + status)
  }
}

async function json<T>(response: Response): Promise<T> {
  if (!response.ok) {
    throw new ProjectRequestError(response.status)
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

export async function saveProject(changes: Partial<ProjectFields>, id?: string): Promise<Project> {
  const tokens = await json<{ projects: string }>(await fetch('/api/auth/csrf'))

  return json<Project>(await fetch(id === undefined ? collection : collection + '/' + id, {
    method: id === undefined ? 'POST' : 'PATCH',
    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': tokens.projects },
    body: JSON.stringify(changes),
  }))
}
