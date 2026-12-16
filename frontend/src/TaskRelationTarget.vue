<script setup lang="ts">
import { computed } from 'vue'
import type { TaskReference } from './projectApi'

const props = defineProps<{ task: TaskReference; projectId?: string; matchingKey?: string }>()
const reference = computed(() => {
  const match = props.matchingKey?.toUpperCase()
  const placements = props.task.placements
  return (match ? placements.find(item => item.key === match)?.key : undefined)
    ?? placements.find(item => String(item.projectId) === props.projectId && item.key)?.key
    ?? placements.find(item => item.key)?.key
    ?? 'ID ' + props.task.id
})
</script>

<template>
  <span class="relation-target" :title="task.name">
    <span class="relation-key">{{ reference }}</span>
    <span class="relation-name">{{ task.name }}</span>
  </span>
</template>

<style scoped>
.relation-target { display: flex; align-items: baseline; gap: .45rem; min-width: 0; }
.relation-key { flex: none; white-space: nowrap; font-size: .8125rem; }
.relation-name { min-width: 0; overflow: hidden; white-space: nowrap; text-overflow: ellipsis; }
</style>
