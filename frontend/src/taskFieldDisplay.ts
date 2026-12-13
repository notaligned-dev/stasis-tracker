import type { TaskField } from './projectApi'

export function fieldDisplayValue(field: TaskField): string {
  if (field.value === null) return ''
  return field.type === 'date' ? field.value.split('-').reverse().join('.') : field.value
}

export function orderedFilledFields(fields: TaskField[] = [], keys: readonly string[]): TaskField[] {
  const filled = new Map(fields.filter(field => field.value !== null).map(field => [field.key, field]))
  return keys.flatMap(key => filled.get(key) ?? [])
}
