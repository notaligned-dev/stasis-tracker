<script setup lang="ts">
import { computed } from 'vue'
import type { BoardTask } from './projectApi'

const props = defineProps<{ task: BoardTask; projectId?: number }>()
const parentKey = computed(() => {
  const parent = props.task.parent
  if (!parent) return ''
  const placement = parent.placements.find(p => p.projectId === props.projectId) ?? parent.placements[0]
  return placement?.key ?? 'ID ' + parent.id
})
</script>

<template>
  <span v-if="parentKey || task.subtaskCount" class="relationship-badge"
    :aria-label="parentKey ? 'Родитель: ' + parentKey : 'Доступные подзадачи: ' + task.subtaskCount">
    <svg viewBox="0 0 16 16" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.5">
      <path d="M3 2v12M3 4h7m-7 8h7"/><rect x="10" y="2" width="4" height="4"/><rect x="10" y="10" width="4" height="4"/>
    </svg>
    {{ parentKey || task.subtaskCount }}
  </span>
</template>

<style scoped>
.relationship-badge { display: inline-flex; gap: .35rem; align-items: center; color: var(--color-muted); font-size: .75rem; }
.relationship-badge svg { width: .9rem; height: .9rem; flex: none; }
</style>
