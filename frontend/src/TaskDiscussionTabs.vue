<script setup lang="ts">
import { nextTick, ref, useId } from 'vue'
import TaskComments from './TaskComments.vue'

defineProps<{ taskId: number; accountId: number }>()
const emit = defineEmits<{ unauthenticated: [] }>()
const id = useId()
const viewingComments = ref(false)
const mountedComments = ref(false)
const descriptionTab = ref<HTMLButtonElement>()
const commentsTab = ref<HTMLButtonElement>()

function select(comments: boolean) {
  viewingComments.value = comments
  if (comments) mountedComments.value = true
}

async function onTabKey(event: KeyboardEvent) {
  const keys = ['ArrowLeft', 'ArrowRight', 'Home', 'End']
  if (!keys.includes(event.key)) return
  event.preventDefault()
  const showComments = event.key === 'End' || (event.key !== 'Home' && !viewingComments.value)
  select(showComments)
  await nextTick()
  const selectedTab = showComments ? commentsTab.value : descriptionTab.value
  selectedTab?.focus()
}
</script>

<template>
  <div class="task-discussion">
    <div class="task-tabs" role="tablist" aria-label="Разделы задачи" @keydown="onTabKey">
      <button ref="descriptionTab" :id="id + '-description'" type="button" role="tab"
        :aria-selected="!viewingComments" :aria-controls="id + '-description-panel'"
        :tabindex="viewingComments ? -1 : 0" @click="select(false)">Описание</button>
      <button ref="commentsTab" :id="id + '-comments'" type="button" role="tab" data-task-comments-tab
        :aria-selected="viewingComments" :aria-controls="id + '-comments-panel'"
        :tabindex="viewingComments ? 0 : -1" @click="select(true)">Комментарии</button>
    </div>
    <div v-show="!viewingComments" :id="id + '-description-panel'" class="task-description-tab" role="tabpanel"
      :aria-labelledby="id + '-description'">
      <slot />
    </div>
    <div v-show="viewingComments" :id="id + '-comments-panel'" class="task-comments-tab" role="tabpanel"
      :aria-labelledby="id + '-comments'">
      <TaskComments v-if="mountedComments" :task-id="taskId" :account-id="accountId" :active="viewingComments" in-panel
        @unauthenticated="emit('unauthenticated')" />
    </div>
  </div>
</template>

<style scoped>
.task-discussion {
  display: grid;
  grid-template-rows: auto minmax(0, 1fr);
  min-height: 0;
  min-width: 0;
  padding: 0 var(--panel-gutter) 0.55rem;
}

.task-tabs {
  display: flex;
  gap: 1.35rem;
  border-bottom: 1px solid var(--color-border);
}

.task-tabs button {
  padding: 0.55rem 0.15rem 0.5rem;
  border: 0;
  border-bottom: 2px solid transparent;
  background: transparent;
  color: var(--color-muted);
  font: inherit;
  font-size: 0.875rem;
  font-weight: 600;
  cursor: pointer;
}

.task-tabs button[aria-selected="true"] {
  border-bottom-color: var(--color-accent);
  color: var(--color-accent);
}

.task-description-tab {
  overflow: auto;
  overscroll-behavior: contain;
}

.task-comments-tab {
  display: grid;
  min-width: 0;
  min-height: 0;
}
</style>
