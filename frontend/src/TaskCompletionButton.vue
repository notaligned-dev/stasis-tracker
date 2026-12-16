<script setup lang="ts">
import { computed } from 'vue'
import type { BoardTask } from './projectApi'
import type { TaskCompletionWrites } from './taskCompletionWrites'

const props = defineProps<{
  task: Pick<BoardTask, 'id' | 'name' | 'completed'>
  completion: TaskCompletionWrites
  source: string
  short?: boolean
  disabled?: boolean
}>()
const completed = computed(() => props.completion.isCompleted(props.task))
const pending = computed(() => props.completion.states.get(props.task.id)?.pending ?? false)
const label = computed(() => completed.value ? 'Вернуть в работу' : 'Готово')

function change() {
  if (!props.disabled && !pending.value) void props.completion.toggle(props.task, props.source)
}
</script>

<template>
  <button type="button" class="button completion-button" :class="{ 'completion-short': short, 'is-completed': completed }"
    :disabled="disabled" :aria-disabled="pending || undefined"
    :aria-label="short ? (completed ? 'Вернуть в работу' : 'Отметить выполненной') + ' «' + task.name + '»' : undefined"
    :title="short ? label : undefined" @click.stop="change">
    <span class="completion-circle" aria-hidden="true">
      <svg v-if="completed" viewBox="0 0 16 16" fill="none">
        <path d="m4 8 2.5 2.5L12 5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" />
      </svg>
    </span>
    <span v-if="!short">{{ label }}</span>
  </button>
</template>

<style scoped>
.completion-button { display: inline-flex; flex: none; align-items: center; justify-content: flex-start; gap: .45rem;
  inline-size: 10.1rem; min-block-size: 2.35rem; padding: .38rem .55rem; white-space: nowrap; font-size: .875rem; }
.completion-button[aria-disabled=true] { cursor: progress; }
.completion-button.is-completed { color: var(--color-success); background: var(--color-completed-surface); border-color: var(--color-completed-border); }
.completion-button.completion-short { inline-size: 2rem; min-block-size: 2rem; justify-content: center;
  padding: 0; border-color: transparent; background: transparent; }
.completion-short:hover:not(:disabled) { background: var(--color-hover); }
.completion-circle { display: grid; place-items: center; flex: none; box-sizing: border-box;
  width: 1.15rem; height: 1.15rem; border: 1px solid var(--color-completion-outline); border-radius: 50%; }
.is-completed .completion-circle { background: var(--color-completion-check); color: var(--color-completion-check-ink); border-color: transparent; }
.completion-circle svg { width: .9rem; height: .9rem; }
</style>

