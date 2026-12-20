import { onScopeDispose, reactive } from 'vue'
import { ProjectRequestError, saveTaskField, type TaskField } from './projectApi'

type FieldDraft = { value: string | null; label?: string }
type FieldFailure = FieldDraft & { name: string; retryable: boolean }
type TaskFailures = Map<string, FieldFailure>
type StoredFailures = [number, [string, FieldFailure][]][]

export type TaskFieldWrites = ReturnType<typeof useTaskFieldWrites>

export function taskFieldError(name: string, retryable: boolean) {
  return retryable
    ? 'Не удалось сохранить поле «' + name + '». Попробуйте ещё раз.'
    : 'Проверьте значение поля «' + name + '».'
}

function readFailures(key: string) {
  try {
    const stored: StoredFailures = JSON.parse(sessionStorage.getItem(key) ?? '[]')
    return new Map<number, TaskFailures>(stored.map(([task, fields]) => [task, new Map(fields)]))
  } catch {
    return new Map<number, TaskFailures>()
  }
}

export function useTaskFieldWrites(
  accountId: number,
  accept: (taskId: number, fields: TaskField[]) => void,
  sessionError: (failure: ProjectRequestError) => void,
) {
  const storageKey = 'stasis.task-field-failures.v1.' + accountId
  const failures = reactive(readFailures(storageKey))
  const pending = reactive(new Map<number, FieldDraft & { key: string; name: string; saved: boolean }>())
  let disposed = false
  onScopeDispose(() => { disposed = true })

  function remember(taskId: number, fieldKey: string, failure?: FieldFailure) {
    const fields = new Map(failures.get(taskId))
    if (failure) fields.set(fieldKey, failure)
    else if (!fields.delete(fieldKey)) return
    if (fields.size) failures.set(taskId, fields)
    else failures.delete(taskId)
    try {
      if (failures.size) {
        const stored = Array.from(failures, ([task, fields]) => [task, Array.from(fields)] as const)
        sessionStorage.setItem(storageKey, JSON.stringify(stored))
      } else {
        sessionStorage.removeItem(storageKey)
      }
    } catch {
      // The current view can still restore drafts when session storage is unavailable.
    }
  }

  async function save(taskId: number, field: TaskField, value: string | null, label?: string) {
    // The response contains all task fields. Apply writes to one task in order.
    if (disposed || pending.has(taskId)) return false
    const write = { key: field.key, name: field.name, value, label, saved: false }
    pending.set(taskId, write)
    try {
      const fields = await saveTaskField(taskId, field.key, value, accountId)
      if (disposed) return false
      accept(taskId, fields)
      remember(taskId, field.key)
      write.saved = true
      return true
    } catch (failure) {
      if (disposed) return false
      if (failure instanceof ProjectRequestError && (failure.status === 401 || failure.code === 'session_changed')) {
        sessionError(failure)
        return false
      }
      remember(taskId, field.key, {
        name: field.name, value, label, retryable: !(failure instanceof ProjectRequestError && failure.status === 422),
      })
      return false
    } finally {
      pending.delete(taskId)
    }
  }

  return { failures, pending, save }
}
