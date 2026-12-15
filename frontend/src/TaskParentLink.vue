<script setup lang="ts">
import { computed } from 'vue'
import type { TaskDetails } from './projectApi'

const props = defineProps<{ task: TaskDetails; projectId?: string; inPanel?: boolean }>()
const emit = defineEmits<{ navigate: [id: number, returnFocus: number] }>()
const placement = computed(() => props.task.parent?.placements.find(p => String(p.projectId) === props.projectId) ?? props.task.parent?.placements[0])

function navigate(event: MouseEvent) {
  if (!props.inPanel || !props.task.parent || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || event.button !== 0) return
  event.preventDefault()
  emit('navigate', props.task.parent.id, props.task.id)
}
</script>

<template>
  <a v-if="task.parent" class="parent-link" :href="'/tasks/' + task.parent.id + '#subtask-' + task.id"
    @click="navigate">‹ {{ placement?.key ?? 'ID ' + task.parent.id }} · {{ task.parent.name }}</a>
</template>

<style scoped>
.parent-link {
  display: inline-block; margin: .55rem 0 0; color: var(--color-accent);
  font-size: .875rem; font-weight: 600; overflow-wrap: anywhere;
}
</style>
