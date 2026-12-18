import type { TaskField } from './projectApi'
import { formatDuration } from './taskDuration'

export function fieldDisplayValue(field: TaskField): string {
  if (field.unavailable) return 'Недоступно'
  if (field.value === null) return ''
  switch (field.type) {
    case 'date': return field.value.split('-').reverse().join('.')
    case 'duration': return formatDuration(Number(field.value))
    case 'number': return field.value.replace('.', ',')
    case 'choice': return field.label ?? field.options?.find(option => option.id === field.value)?.label ?? ''
    case 'member': return field.label ?? 'Удалённый пользователь'
    default: return field.value
  }
}

export function orderedFilledFields(fields: TaskField[] = [], keys: readonly string[]): TaskField[] {
  const filled = new Map(fields.filter(field => field.value !== null).map(field => [field.key, field]))
  return keys.flatMap(key => filled.get(key) ?? [])
}
