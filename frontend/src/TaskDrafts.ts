import type { ProjectFields } from './projectApi'

type Draft = Partial<ProjectFields>

export class TaskDrafts {
  private readonly inMemory = new Map<number, Draft | undefined>()

  constructor(private readonly userId: number) {}

  private key(taskId: number) {
    return 'stasis.task-draft.v1.' + this.userId + '.' + taskId
  }

  read(taskId: number): Draft | undefined {
    if (this.inMemory.has(taskId)) return this.inMemory.get(taskId)
    try {
      const raw = window.localStorage.getItem(this.key(taskId))
      const stored: unknown = raw === null ? null : JSON.parse(raw)
      if (!stored || typeof stored !== 'object') return
      const draft: Draft = {}
      if ('name' in stored && typeof stored.name === 'string') draft.name = stored.name
      if ('description' in stored && typeof stored.description === 'string') draft.description = stored.description
      return Object.keys(draft).length ? draft : undefined
    } catch {
      return undefined
    }
  }

  write(taskId: number, draft?: Draft) {
    const stored = draft && Object.keys(draft).length ? draft : undefined
    try {
      if (stored) {
        window.localStorage.setItem(this.key(taskId), JSON.stringify(stored))
      } else {
        window.localStorage.removeItem(this.key(taskId))
      }
      this.inMemory.delete(taskId)
    } catch {
      this.inMemory.set(taskId, stored)
    }
  }

  clearSaved(taskId: number, savedDraft?: Draft) {
    const current = this.read(taskId)
    if (current?.name === savedDraft?.name && current?.description === savedDraft?.description) {
      this.write(taskId)
    }
  }
}
