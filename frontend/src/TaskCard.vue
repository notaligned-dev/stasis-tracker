<script setup lang="ts">
import { computed } from 'vue'
import TaskCompletionButton from './TaskCompletionButton.vue'
import TaskCompletionNotice from './TaskCompletionNotice.vue'
import type { TaskCompletionWrites } from './taskCompletionWrites'
import TaskActionMenu, { type TaskMenuAction } from './TaskActionMenu.vue'
import TaskRelationshipBadge from './TaskRelationshipBadge.vue'
import TaskFieldPreview from './TaskFieldPreview.vue'
import type { BoardTask } from './projectApi'
import { orderedFilledFields } from './taskFieldDisplay'

const props = withDefaults(defineProps<{ task: BoardTask; projectId?: number; disabled: boolean; selected: boolean; fieldKeys: readonly string[]; showGrip?: boolean; completion?: TaskCompletionWrites; readOnly?: boolean }>(), { showGrip: true })
const emit = defineEmits<{
  open: []
  action: [action: TaskMenuAction]
  dragstart: [event: DragEvent]
}>()
let pointerGesture: 'card' | 'menu' | 'drag' = 'card'

function startDrag(event: DragEvent) {
  // The draggable article receives dragstart even when the press began on its menu.
  if (pointerGesture === 'menu') {
    event.preventDefault()
    return
  }
  emit('dragstart', event)
  if (!event.defaultPrevented) pointerGesture = 'drag'
}

function openCard(event: MouseEvent) {
  if (!props.disabled && (pointerGesture === 'card' || event.detail === 0)) emit('open')
}

const preview = computed(() => {
  const limit = 160
  const description = Array.from(props.task.description.slice(0, 2 * limit + 1))
  return description.length > limit ? description.slice(0, limit).join('').trimEnd() + '…' : props.task.description
})
const fields = computed(() => orderedFilledFields(props.task.fields, props.fieldKeys))
</script>

<template>
  <article class="task-card" :class="{ 'selected-card': selected, 'clickable-card': !disabled, 'completed-card': completion?.isCompleted(task) ?? task.completed }"
    @pointerdown="pointerGesture = 'card'" @click="openCard" @dragstart="startDrag">
    <div class="task-header" :class="{ 'without-grip': !showGrip, 'with-completion': completion }">
      <svg v-if="showGrip" class="drag-grip" viewBox="0 0 12 16" aria-hidden="true">
        <path d="M3 3h0m6 0h0M3 8h0m6 0h0M3 13h0m6 0h0" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" />
      </svg>
      <TaskCompletionButton v-if="completion" :task="task" :completion="completion" source="card" short :disabled="disabled"
        @pointerdown.stop="pointerGesture = 'menu'" @dragstart.prevent.stop />
      <h4>
        <button :id="'task-title-' + task.id" type="button" :disabled="disabled"
          :aria-expanded="selected" :aria-controls="selected ? 'task-panel' : undefined">{{ task.name }}</button>
      </h4>
      <TaskActionMenu v-if="!readOnly" :task-id="task.id" :task-name="task.name" :disabled="disabled"
        @pointerdown.stop="pointerGesture = 'menu'" @click.stop @select="emit('action', $event)" />
    </div>
    <TaskCompletionNotice v-if="completion" :task-id="task.id" :completion="completion" source="card" @click.stop />
    <p v-if="preview" class="task-preview">{{ preview }}</p>
    <div class="task-meta"><small class="task-id">{{ task.key ?? 'ID ' + task.id }}</small>
      <TaskRelationshipBadge :task="task" :project-id="projectId" /></div>
    <TaskFieldPreview :fields="fields" class="task-card-fields" />
  </article>
</template>

<style scoped>
.task-meta { display: flex; justify-content: space-between; gap: .4rem; flex-wrap: wrap; }
.task-card {
  display: grid;
  gap: 0.45rem;
  min-width: 0;
  padding: 0.65rem 0.75rem;
  border: 1px solid var(--color-border);
  border-radius: 0.7rem;
  background: var(--color-surface);
  box-shadow: 0 1px 2px rgb(22 28 44 / 6%);
}

.task-card.clickable-card {
  cursor: pointer;
}

.task-card.selected-card {
  border-color: var(--color-accent);
  box-shadow: inset 2px 0 var(--color-accent);
}

.task-card.drop-before {
  box-shadow: 0 -3px var(--color-accent);
}

.task-header {
  display: grid;
  grid-template-columns: 0.65rem minmax(0, 1fr) auto;
  align-items: start;
  gap: 0.25rem;
}

.task-header.without-grip { grid-template-columns: minmax(0, 1fr) auto; }

.task-header.with-completion { grid-template-columns: 0.65rem auto minmax(0, 1fr) auto; }
.task-header.without-grip.with-completion { grid-template-columns: auto minmax(0, 1fr) auto; }
.completed-card { background: var(--color-completed-surface); }
.completed-card h4 { color: var(--color-completed-title); }

.drag-grip {
  width: 0.625rem;
  height: 1rem;
  margin-top: 0.45rem;
  color: var(--color-muted);
}

.task-header h4 {
  margin: 0;
}

.task-header h4 button {
  display: -webkit-box;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 2;
  max-width: 100%;
  padding: 0.3rem 0;
  overflow: hidden;
  overflow-wrap: anywhere;
  border: 0;
  border-radius: 0.2rem;
  background: transparent;
  color: inherit;
  font: inherit;
  font-size: 0.9375rem;
  line-height: 1.35;
  text-align: start;
  cursor: pointer;
}

.task-header h4 button:hover:not(:disabled) {
  color: var(--color-accent);
  text-decoration: underline;
  text-underline-offset: 0.15em;
}

.task-preview {
  display: -webkit-box;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 2;
  max-height: 2.9em;
  margin: 0;
  overflow: hidden;
  overflow-wrap: anywhere;
  color: var(--color-muted);
  font-size: 0.875rem;
  line-height: 1.45;
}

.task-id {
  color: var(--color-muted);
  font-size: 0.75rem;
  font-variant-numeric: tabular-nums;
}

.task-card-fields {
  --field-preview-flow: column;
  --field-preview-columns: minmax(0, 6.25rem) minmax(0, 1fr);
}
</style>
