<script setup lang="ts">
import { nextTick, onUnmounted, ref } from 'vue'

export type TaskMenuAction = 'move-task' | 'place-task' | 'remove-placement' | 'archive-task'

const props = withDefaults(defineProps<{ taskId: number; taskName: string; disabled: boolean; idPrefix?: string; archived?: boolean }>(), {
  idPrefix: 'task',
})
const emit = defineEmits<{ select: [action: TaskMenuAction]; delete: [] }>()
const actions: { value: TaskMenuAction; label: string; hint?: string }[] = [
  { value: 'move-task', label: 'Переместить' },
  { value: 'place-task', label: 'Добавить в другой проект' },
  { value: 'remove-placement', label: 'Убрать с доски', hint: 'Снять размещение в этом проекте' },
  { value: 'archive-task', label: 'Архивировать задачу', hint: 'Перенести задачу целиком в архив' },
]
const root = ref<HTMLElement | null>(null)
const trigger = ref<HTMLButtonElement | null>(null)
const menu = ref<HTMLElement | null>(null)
const open = ref(false)

function positionMenu() {
  if (!trigger.value || !menu.value) return
  const anchor = trigger.value.getBoundingClientRect()
  const { offsetWidth, offsetHeight } = menu.value
  const gutter = 8
  const viewport = document.documentElement
  const below = anchor.bottom + 4
  const top = below + offsetHeight <= viewport.clientHeight - gutter ? below : anchor.top - offsetHeight - 4
  menu.value.style.left = Math.max(gutter, Math.min(anchor.right - offsetWidth, viewport.clientWidth - offsetWidth - gutter)) + 'px'
  menu.value.style.top = Math.max(gutter, top) + 'px'
}

function removeListeners() {
  document.removeEventListener('pointerdown', dismissOutside)
  window.removeEventListener('scroll', positionMenu, true)
  window.removeEventListener('resize', positionMenu)
}

function close(restoreFocus = false) {
  open.value = false
  removeListeners()
  if (restoreFocus) trigger.value?.focus()
}

function dismissOutside(event: PointerEvent) {
  if (event.target instanceof Node && !root.value?.contains(event.target)) close()
}

function leaveMenu(event: FocusEvent) {
  if (event.relatedTarget instanceof Node && !root.value?.contains(event.relatedTarget)) close()
}

function menuItems() {
  return Array.from(menu.value?.querySelectorAll<HTMLButtonElement>('[role="menuitem"]') ?? [])
}

async function openMenu(last = false) {
  if (props.disabled) return
  open.value = true
  await nextTick()
  if (!open.value || !menu.value) return
  positionMenu()
  document.addEventListener('pointerdown', dismissOutside)
  window.addEventListener('scroll', positionMenu, true)
  window.addEventListener('resize', positionMenu)
  const items = menuItems()
  items[last ? items.length - 1 : 0]?.focus({ preventScroll: true })
}

function handleMenuKey(event: KeyboardEvent) {
  if (event.key === 'Tab') {
    close()
    return
  }
  if (event.key === 'Escape') {
    event.preventDefault()
    close(true)
    return
  }
  const items = menuItems()
  const current = items.indexOf(document.activeElement as HTMLButtonElement)
  const targets: Partial<Record<string, number>> = {
    ArrowDown: (current + 1) % items.length,
    ArrowUp: (current - 1 + items.length) % items.length,
    Home: 0,
    End: items.length - 1,
  }
  const index = targets[event.key]
  if (index !== undefined) {
    event.preventDefault()
    items[index]?.focus()
  }
}

function select(action: TaskMenuAction) {
  close()
  emit('select', action)
}

function selectDelete() {
  close()
  emit('delete')
}

defineExpose({ focusTrigger: () => trigger.value?.focus() })
onUnmounted(removeListeners)
</script>

<template>
  <div ref="root" class="task-menu" :class="{ 'archive-task-menu': archived }" @focusout="leaveMenu">
    <button :id="idPrefix + '-actions-' + taskId" ref="trigger" class="icon-button" type="button" :disabled="disabled"
      :aria-label="'Действия задачи «' + taskName + '»'" aria-haspopup="menu" :aria-expanded="open"
      :aria-controls="open ? idPrefix + '-menu-' + taskId : undefined"
      @click="open ? close(true) : openMenu()" @keydown.down.prevent="openMenu()" @keydown.up.prevent="openMenu(true)">
      <svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
        <circle cx="5" cy="12" r="1.6" />
        <circle cx="12" cy="12" r="1.6" />
        <circle cx="19" cy="12" r="1.6" />
      </svg>
    </button>
    <div v-if="open" :id="idPrefix + '-menu-' + taskId" ref="menu" class="menu-panel" role="menu"
      :aria-labelledby="idPrefix + '-actions-' + taskId" @keydown="handleMenuKey">
      <button v-if="archived" class="delete-item" type="button" role="menuitem" tabindex="-1" @click="selectDelete">
        Удалить навсегда…
      </button>
      <template v-else>
        <button v-for="action in actions" :key="action.value" type="button" role="menuitem" tabindex="-1" :aria-label="action.label"
          :aria-describedby="action.hint ? idPrefix + '-hint-' + taskId + '-' + action.value : undefined" @click="select(action.value)">
          {{ action.label }}{{ action.hint ? '…' : '' }}
          <small v-if="action.hint" :id="idPrefix + '-hint-' + taskId + '-' + action.value">{{ action.hint }}</small>
        </button>
      </template>
    </div>
  </div>
</template>

<style scoped>
.menu-panel {
  position: fixed;
  z-index: 2;
  display: grid;
  width: min(20rem, calc(100vw - 1rem));
  padding: 0.3rem;
  border: 1px solid var(--color-border);
  border-radius: 0.65rem;
  background: var(--color-surface);
  box-shadow: var(--shadow-menu);
}

.menu-panel button {
  min-height: 2.5rem;
  padding: 0.4rem 0.6rem;
  border: 0;
  border-radius: 0.35rem;
  background: transparent;
  color: inherit;
  font: inherit;
  font-size: 0.875rem;
  text-align: start;
  cursor: pointer;
}

.menu-panel button:is(:hover, :focus-visible) {
  background: var(--color-hover);
}
.archive-task-menu > .icon-button {
  width: 2.75rem;
  min-height: 2.75rem;
  border-color: var(--color-border);
  background: var(--color-surface);
}
.archive-task-menu > .icon-button[aria-expanded='true'] { background: var(--color-selected); }
.archive-task-menu .menu-panel { width: min(11.75rem, calc(100vw - 1rem)); }
.menu-panel .delete-item { min-height: 2.75rem; color: var(--color-danger); font-weight: 600; }

.menu-panel small { display: block; margin-top: .25rem; color: var(--color-muted); }
.menu-panel button:has(small) { border-top: 1px solid var(--color-border); min-height: 3.3rem; }
</style>
