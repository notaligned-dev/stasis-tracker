<script setup lang="ts">
import { computed, nextTick, ref, useId } from 'vue'
import TaskComments from './TaskComments.vue'
import TaskHistory from './TaskHistory.vue'

const props = defineProps<{ taskId: number; accountId: number; inPanel?: boolean; historyRevision?: number; readOnly?: boolean }>()
const emit = defineEmits<{ unauthenticated: [] }>()
const id = useId()
const labels = { description: 'Описание', comments: 'Комментарии', history: 'История' }
type Tab = keyof typeof labels
const tabs = computed<Tab[]>(() => props.inPanel ? ['description', 'comments', 'history'] : ['comments', 'history'])
const activeTab = ref<Tab>(props.inPanel ? 'description' : props.readOnly ? 'history' : 'comments')
const mountedComments = ref(activeTab.value === 'comments')
const tabList = ref<HTMLElement>()

function select(tab: Tab) {
  activeTab.value = tab
  if (tab === 'comments') mountedComments.value = true
}

async function onTabKey(event: KeyboardEvent) {
  const available = tabs.value
  const index = available.indexOf(activeTab.value)
  let target: Tab | undefined
  switch (event.key) {
    case 'Home': target = available[0]; break
    case 'End': target = available.at(-1); break
    case 'ArrowLeft': target = available[(index - 1 + available.length) % available.length]; break
    case 'ArrowRight': target = available[(index + 1) % available.length]; break
    default: return
  }
  if (!target) return

  event.preventDefault()
  select(target)
  await nextTick()
  tabList.value?.querySelector<HTMLButtonElement>('[aria-selected="true"]')?.focus()
}
</script>

<template>
  <div class="task-discussion" :class="{ 'in-panel': inPanel }">
    <div ref="tabList" class="task-tabs" role="tablist" aria-label="Разделы задачи" @keydown="onTabKey">
      <button v-for="tab in tabs" :id="id + '-' + tab" :key="tab" type="button" role="tab" :data-task-tab="tab"
        :aria-selected="activeTab === tab" :aria-controls="id + '-' + tab + '-panel'"
        :tabindex="activeTab === tab ? 0 : -1" @click="select(tab)">{{ labels[tab] }}</button>
    </div>
    <div v-if="inPanel" v-show="activeTab === 'description'" :id="id + '-description-panel'"
      class="task-description-tab" role="tabpanel" :aria-labelledby="id + '-description'">
      <slot />
    </div>
    <div v-show="activeTab === 'comments'" :id="id + '-comments-panel'" class="task-comments-tab" role="tabpanel"
      :aria-labelledby="id + '-comments'">
      <TaskComments v-if="mountedComments" :task-id="taskId" :account-id="accountId" :active="activeTab === 'comments'" :in-panel="inPanel" :read-only="readOnly"
        @unauthenticated="emit('unauthenticated')" />
    </div>
    <div v-show="activeTab === 'history'" :id="id + '-history-panel'" class="task-history-tab" role="tabpanel"
      :aria-labelledby="id + '-history'" tabindex="0">
      <TaskHistory v-if="activeTab === 'history'" :key="taskId + '-' + accountId" :task-id="taskId" :revision="historyRevision"
        @unauthenticated="emit('unauthenticated')" />
    </div>
  </div>
</template>

<style scoped>
.task-discussion {
  min-height: 0;
  min-width: 0;
}

.task-discussion.in-panel {
  display: grid;
  grid-template-rows: auto minmax(0, 1fr);
  padding: 0 var(--panel-gutter) 0.55rem;
}

.task-tabs {
  display: flex;
  flex-wrap: wrap;
  gap: 0 clamp(0.65rem, 3.2vw, 1.35rem);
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

.task-description-tab, .task-discussion.in-panel .task-history-tab {
  overflow: auto;
  overscroll-behavior: contain;
  scrollbar-color: var(--color-scrollbar) transparent;
}

.task-comments-tab {
  display: grid;
  min-width: 0;
  min-height: 0;
}
</style>
