<script setup lang="ts">
import { computed, nextTick, ref, shallowRef, useId } from 'vue'
import TaskCompletionButton from './TaskCompletionButton.vue'
import TaskCompletionNotice from './TaskCompletionNotice.vue'
import type { TaskCompletionWrites } from './taskCompletionWrites'
import TaskSubtaskDialog from './TaskSubtaskDialog.vue'
import TaskRelationsSection from './TaskRelationsSection.vue'
import type { TaskDetails, TaskReference } from './projectApi'

const props = defineProps<{ task: TaskDetails; accountId: number; projectId?: string; inPanel?: boolean; focusRelation?: string; completion?: TaskCompletionWrites; readOnly?: boolean }>()
const emit = defineEmits<{ navigate: [id: number, returnFocus?: number | string]; changed: []; unauthenticated: []; 'session-changed': [] }>()
const titleId = useId()
const menu = ref<HTMLDetailsElement>()
const dialog = ref<{ kind: 'create' | 'link' | 'detach' | 'place'; task: TaskReference; parentId: number }>()
const opener = shallowRef<HTMLElement>()
const children = computed(() => props.task.subtasks ?? [])
const isCompleted = (task: TaskReference) => props.completion?.isCompleted(task) ?? !!task.completed
const completed = computed(() => children.value.filter(isCompleted).length)
const showPlacement = computed(() => !props.inPanel || !!props.task.parent || !props.task.placements.length)
const viewOnly = computed(() => !!(props.readOnly || props.task.readOnly || props.task.archivedAt))

function placement(task: TaskReference) {
  return task.placements.find(p => String(p.projectId) === props.projectId) ?? task.placements[0]
}

function reference(task: TaskReference) {
  return placement(task)?.key ?? 'ID ' + task.id
}

function navigate(event: MouseEvent, task: TaskReference, returnFocus?: number | string) {
  if (!props.inPanel || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || event.button !== 0) return
  event.preventDefault()
  emit('navigate', task.id, returnFocus)
}

function start(kind: NonNullable<typeof dialog.value>['kind'], task: TaskReference, parentId: number, event: MouseEvent) {
  const details = (event.currentTarget as HTMLElement).closest('details')
  opener.value = details?.querySelector('summary') ?? (event.currentTarget as HTMLElement)
  if (details) details.open = false
  dialog.value = { kind, task, parentId }
}

function escapeMenu(event: KeyboardEvent) {
  const details = event.currentTarget as HTMLDetailsElement
  if (!details.open) return
  event.stopPropagation()
  event.preventDefault()
  details.open = false
  details.querySelector('summary')?.focus()
}

async function close(changed = false) {
  dialog.value = undefined
  if (changed) emit('changed')
  await nextTick()
  if (opener.value?.isConnected) opener.value.focus()
  else menu.value?.querySelector('summary')?.focus()
}
</script>

<template>
  <section v-if="showPlacement" class="relationships placements" :aria-labelledby="titleId + '-placements'">
    <h3 :id="titleId + '-placements'">{{ task.archivedAt && task.placements.length ? 'Размещение при архивации' : 'Размещения' }}</h3>
    <ul v-if="task.placements.length" class="placement-grid">
      <li v-for="item in task.placements" :key="item.projectId">
        <a :href="'/projects/' + item.projectId + '/board'">{{ item.projectName }}</a>
        <small>{{ item.key ? item.key + ' · ' : '' }}{{ item.sectionName }}{{ item.projectArchived ? ' · Проект в архиве' : '' }}</small>
      </li>
    </ul>
    <p v-else class="relationship-meta">Только у родителя.</p>
    <button v-if="!task.placements.length && !viewOnly && task.parent" class="button" type="button"
      @click="start('place', task, task.parent.id, $event)">Добавить на доску</button>
    <button v-if="task.parent && !task.parent.archivedAt && !task.parent.readOnly && !viewOnly" class="button secondary-action" type="button"
      @click="start('detach', task, task.parent.id, $event)">Отсоединить…</button>
  </section>
  <section v-if="!task.parent && (!task.archivedAt || children.length)" class="relationships" :aria-labelledby="titleId">
    <header>
      <div class="subtasks-heading"><h3 :id="titleId">Подзадачи</h3>
        <small v-if="children.length" class="relationship-meta">{{ completed }} из {{ children.length }} {{ completed === 1 ? 'выполнена' : 'выполнены' }}</small>
      </div>
      <details v-if="!viewOnly" ref="menu" class="options" @keydown.esc="escapeMenu">
        <summary class="button" aria-label="Добавить подзадачу">+ Добавить</summary>
        <div class="options-items">
          <button type="button" @click="start('create', task, task.id, $event)">Создать подзадачу…</button>
          <button type="button" @click="start('link', task, task.id, $event)">Привязать задачу…</button>
        </div>
      </details>
    </header>
    <p v-if="!children.length" class="relationship-meta">Подзадач пока нет.</p>
    <ul v-else class="subtasks">
      <li v-for="child in children" :key="child.id" :class="{ 'completed-child': isCompleted(child) }">
        <TaskCompletionButton v-if="completion && !viewOnly && !child.archivedAt && !child.readOnly" :task="child" :completion="completion" source="subtask" short />
        <span v-else-if="isCompleted(child)" class="child-completed-status" title="Выполнена" aria-label="Выполнена">✓</span>
        <a :id="'subtask-' + child.id" :href="'/tasks/' + child.id" class="subtask-link" @click="navigate($event, child)">
          <strong>{{ child.name }}</strong>
          <small>{{ reference(child) }}<template v-if="placement(child)"> · {{ placement(child)?.projectName }} · {{ placement(child)?.sectionName }}</template>
            <template v-if="child.archivedAt"> · В архиве</template>
            <template v-else-if="!child.placements.length"> · Только у родителя</template>
          </small>
        </a>
        <details v-if="!viewOnly && !child.archivedAt && !child.readOnly" class="options" @keydown.esc="escapeMenu">
          <summary class="icon-button" :aria-label="'Действия подзадачи «' + child.name + '»'">⋯</summary>
          <div class="options-items">
            <button v-if="!child.placements.length" type="button" @click="start('place', child, task.id, $event)">Добавить на доску…</button>
            <button type="button" @click="start('detach', child, task.id, $event)">Отсоединить…</button>
          </div>
        </details>
        <TaskCompletionNotice v-if="completion" class="child-notice" :task-id="child.id" :completion="completion" source="subtask" />
      </li>
    </ul>
  </section>
  <TaskRelationsSection :key="task.id + ':' + accountId" :task="task" :account-id="accountId" :project-id="projectId"
    :in-panel="inPanel" :focus-relation="focusRelation" :completion="completion" :read-only="viewOnly" @navigate="(id, focus) => emit('navigate', id, focus)"
    @changed="emit('changed')" @unauthenticated="emit('unauthenticated')" @session-changed="emit('session-changed')" />
  <TaskSubtaskDialog v-if="dialog" :action="dialog.kind" :task="dialog.task" :parent-id="dialog.parentId" :account-id="accountId"
    @cancel="close()" @saved="close(true)" @unauthenticated="emit('unauthenticated')" @session-changed="emit('session-changed')" />
</template>

<style scoped>
.relationships { border-top: 1px solid var(--color-border); margin-top: .75rem; padding-top: .7rem; }
.relationships header { display: flex; justify-content: space-between; gap: .5rem; align-items: center; }
.relationships h3 { margin: 0; font-size: 1rem; }
.relationship-meta { color: var(--color-muted); margin: .55rem 0; font-size: .875rem; }
.secondary-action { margin-inline-start: .45rem; }
.placements .button { margin-top: .45rem; }
.subtasks, .placement-grid { display: grid; gap: .45rem; padding: 0; margin: .55rem 0 0; list-style: none; }
.placement-grid { grid-template-columns: repeat(auto-fit, minmax(min(14rem, 100%), 1fr)); }
.placement-grid li, .subtasks li {
  border: 1px solid var(--color-border); border-radius: .5rem; min-width: 0;
  overflow-wrap: anywhere;
}
.placement-grid li { background: var(--color-column); padding: .55rem .7rem; }
.placement-grid a { color: var(--color-text); font-weight: 700; }
.subtasks li { display: flex; flex-wrap: wrap; padding: .25rem .4rem; align-items: flex-start; }
.subtasks-heading { display: flex; gap: .35rem .65rem; flex-wrap: wrap; align-items: baseline; }
.subtasks-heading .relationship-meta { margin: 0; }
.subtasks .completed-child { background: var(--color-completed-surface); }
.completed-child strong { color: var(--color-completed-title); }
.child-notice { flex: 0 0 100%; }
.child-completed-status { color: var(--color-success); padding: .35rem; }
.subtask-link { display: block; flex: 1; min-width: 0; border-radius: .3rem; padding: .35rem; color: var(--color-accent); text-decoration: none; }
.subtask-link:hover { background: var(--color-hover); }
.subtask-link strong { font-size: .875rem; font-weight: 600; }
.subtask-link small, .placement-grid small { display: block; margin-top: .12rem; font-size: .8125rem; color: var(--color-muted); }
.options { position: relative; }
.options summary { list-style: none; white-space: nowrap; }
.options summary::-webkit-details-marker { display: none; }
.options-items {
  position: absolute; z-index: 3; right: 0; top: calc(100% + .2rem); width: max-content;
  max-width: 15rem; display: grid; gap: .15rem; padding: .25rem;
  border: 1px solid var(--color-border); border-radius: .5rem;
  background: var(--color-surface); box-shadow: var(--shadow-menu);
}
.options-items button {
  padding: .6rem .7rem; border: 0; border-radius: .35rem; background: transparent;
  text-align: left; color: var(--color-text); font: inherit; font-size: .875rem; cursor: pointer;
}
.options-items button:hover, .options-items button:focus-visible { background: var(--color-selected); }
</style>
