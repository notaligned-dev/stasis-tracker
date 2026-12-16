import { reactive } from 'vue'
import { ProjectRequestError, setTaskCompletion, type CompletionBlocker, type BoardTask } from './projectApi'

type TaskCompletion = Pick<BoardTask, 'id' | 'completed'>

export function useTaskCompletion(accountId: number, report: (error: ProjectRequestError) => void, onConfirmed?: () => void) {
  const states = reactive(new Map<number, { pending: boolean; source: string; error?: string; blockers?: CompletionBlocker[] }>())

  // Board results, task panels and relationship lists can hold different snapshots of one task.
  const confirmed = reactive(new Map<number, { completed: boolean; revision: number }>())
  const isCompleted = (task: TaskCompletion) => confirmed.get(task.id)?.completed ?? !!task.completed
  const revision = (id: number) => confirmed.get(id)?.revision ?? 0

  async function toggle(task: TaskCompletion, source: string) {
    const { id } = task
    if (states.get(id)?.pending) return
    states.set(id, { pending: true, source })
    try {
      const { completed } = await setTaskCompletion(id, !isCompleted(task), accountId)
      confirmed.set(id, { completed, revision: revision(id) + 1 })
      onConfirmed?.()
    } catch (failure) {
      if (failure instanceof ProjectRequestError) {
        if (failure.status === 401 || failure.code === 'session_changed') {
          report(failure)
          return
        }
        if (failure.code === 'completion_blocked') {
          states.set(id, { pending: false, source, error: 'Не удалось завершить задачу', blockers: failure.blockers ?? [] })
          return
        }
      }
      states.set(id, { pending: false, source, error: 'Не удалось изменить выполнение. Проверьте доступ и попробуйте ещё раз.' })
    } finally {
      if (states.get(id)?.pending) states.delete(id)
    }
  }

  return { states, isCompleted, revision, toggle }
}

export type TaskCompletionWrites = ReturnType<typeof useTaskCompletion>

