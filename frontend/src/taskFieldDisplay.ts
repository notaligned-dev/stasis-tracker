import type { TaskField } from './projectApi'

export function fieldDisplayValue(field: TaskField): string {
  if (field.value === null) return ''
  return field.type === 'date' ? field.value.split('-').reverse().join('.') : field.value
}
