import { onScopeDispose, reactive } from 'vue'
import { ProjectRequestError, saveTaskField, type TaskField } from './projectApi'

type FieldChange = { field: TaskField; value: string | null }
export type TaskFieldWrite =
  | { change: FieldChange; pending: true }
  | { change: FieldChange; pending: false; error: string; retryable: boolean }

export function useTaskFieldWrites(
  accountId: number,
  accept: (taskId: number, fields: TaskField[]) => void,
  sessionError: (failure: ProjectRequestError) => void,
) {
  const states = reactive(new Map<number, TaskFieldWrite>())
  let disposed = false
  onScopeDispose(() => { disposed = true })

  async function save(taskId: number, field: TaskField, value: string | null) {
    if (states.get(taskId)?.pending) return false
    const change = { field, value }
    states.set(taskId, { change, pending: true })
    try {
      const fields = await saveTaskField(taskId, field.key, value, accountId)
      if (disposed) return false
      accept(taskId, fields)
      states.delete(taskId)
      return true
    } catch (failure) {
      if (disposed) return false
      if (failure instanceof ProjectRequestError && (failure.status === 401 || failure.code === 'session_changed')) {
        sessionError(failure)
      }
      const invalid = failure instanceof ProjectRequestError && failure.status === 422
      const error = invalid
        ? 'Проверьте значение поля «' + field.name + '».'
        : 'Не удалось сохранить поле «' + field.name + '». Попробуйте ещё раз.'
      states.set(taskId, { change, pending: false, error, retryable: !invalid })
      return false
    }
  }

  return { states, save }
}
