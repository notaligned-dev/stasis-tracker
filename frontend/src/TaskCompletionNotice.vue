<script setup lang="ts">
import { computed } from 'vue'
import type { TaskCompletionWrites } from './taskCompletionWrites'

const props = defineProps<{ taskId: number; completion: TaskCompletionWrites; source: string }>()
const error = computed(() => {
  const state = props.completion.states.get(props.taskId)
  return state?.source === props.source && state.error ? state : undefined
})
</script>

<template>
  <div v-if="error" class="completion-notice" role="alert">
    <strong>{{ error.error }}</strong>
    <ul v-if="error.blockers?.length">
      <li v-for="task in error.blockers" :key="task.id">
        <a :href="'/tasks/' + task.id">{{ task.key ?? 'ID ' + task.id }} {{ task.name }}</a>
      </li>
    </ul>
    <p v-else-if="error.blockers">Сначала должны быть выполнены зависимости.</p>
  </div>
</template>

<style scoped>
.completion-notice { margin: .45rem 0; border: 1px solid var(--color-completion-alert-border); border-radius: .5rem;
  padding: .5rem .7rem; color: var(--color-completion-alert-text); background: var(--color-completion-alert-bg);
  font-size: .875rem; overflow-wrap: anywhere; cursor: auto; }
.completion-notice p, .completion-notice ul { margin: .25rem 0 0; }
.completion-notice ul { list-style: none; padding: 0; }
.completion-notice a { color: var(--color-accent); }
.completion-notice li + li { margin-top: .2rem; }
</style>

