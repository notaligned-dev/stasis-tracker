import type { TaskRelationType } from './projectApi'

export const taskRelationLabels: Record<TaskRelationType, string> = {
  blocks: 'Блокирует',
  waits_for: 'Ждёт',
  related: 'Связана с',
}
