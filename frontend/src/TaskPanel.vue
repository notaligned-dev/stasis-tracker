<script setup lang="ts">
import { onMounted, ref, useId } from 'vue'

defineProps<{ title: string; taskName: string; taskReference: string; section: string; pending: boolean; editing: boolean; tabbed?: boolean }>()
const emit = defineEmits<{ dismiss: [] }>()
const panel = ref<HTMLElement | null>(null)
const heading = ref<HTMLHeadingElement | null>(null)
const titleId = useId()

onMounted(() => {
  const initialFocus = panel.value?.querySelector<HTMLElement>('[data-panel-focus]') ?? heading.value
  initialFocus?.focus({ preventScroll: true })
})
</script>

<template>
  <aside ref="panel" class="task-panel" :class="{ 'with-tabs': tabbed }" :aria-labelledby="titleId" @keydown.esc.stop="emit('dismiss')">
    <header class="panel-header">
      <div class="panel-top">
        <p class="panel-meta"><span>{{ taskReference }}</span><span v-if="section" class="tag">{{ section }}</span></p>
        <div class="panel-actions">
      <slot name="completion" />
      <slot name="actions" />
      <button class="icon-button" type="button" aria-label="Закрыть" :disabled="pending" @click="emit('dismiss')">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
          <path d="m6 6 12 12M18 6 6 18" />
        </svg>
      </button>
        </div>
      </div>
      <h3 :id="titleId" ref="heading" tabindex="-1" :title="title">{{ title }}</h3>
      <p v-if="title !== taskName" class="panel-task">{{ taskName }}</p>
      <slot name="relationship" />
      <slot name="completion-problem" />
    </header>
    <div class="panel-content" :class="{ 'flush-content': editing || tabbed }">
      <slot />
    </div>
    <footer v-if="$slots.footer" class="panel-footer">
      <slot name="footer" />
    </footer>
  </aside>
</template>

<style scoped>
.task-panel {
  --panel-gutter: clamp(0.85rem, 2vw, 1.5rem);
  display: grid;
  grid-template-rows: auto minmax(0, 1fr) auto;
  min-width: 0;
  min-height: 0;
  border-inline-start: 1px solid var(--color-border);
  background: var(--color-surface);
}

.panel-header, .panel-content, .panel-footer {
  padding: var(--panel-gutter);
}

.panel-header { border-bottom: 1px solid var(--color-border); }

.panel-top {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  gap: 0.25rem 0.6rem;
}

.panel-top > p {
  min-width: 0;
}
.panel-actions { display: flex; flex: none; align-items: flex-start; gap: .35rem; }

.panel-header h3 {
  display: -webkit-box;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 3;
  margin: 0.6rem 0 0;
  overflow: hidden;
  overflow-wrap: anywhere;
  font-size: clamp(1.2rem, 2vw, 1.65rem);
  line-height: 1.2;
}

.panel-header h3:focus {
  outline: none;
}

.panel-meta, .panel-task {
  margin: 0;
  overflow-wrap: anywhere;
  color: var(--color-muted);
  font-size: 0.8125rem;
}

.panel-meta {
  display: flex;
  align-items: baseline;
  flex-wrap: wrap;
  gap: 0.35rem 0.7rem;
}

.panel-task {
  margin-top: 0.4rem;
}

.panel-content {
  min-height: 0;
  overflow: auto;
  overscroll-behavior: contain;
}

.panel-content.flush-content {
  display: grid;
  grid-template-rows: minmax(0, 1fr);
  padding: 0;
  overflow: hidden;
}

.panel-footer {
  padding-block: 0.75rem;
  border-top: 1px solid var(--color-border);
}

@media (max-width: 46rem) {
  .task-panel {
    border-inline-start: 0;
    border-top: 1px solid var(--color-border);
  }

  .with-tabs .panel-header {
    padding-block: 0.6rem;
  }

  .with-tabs .panel-footer {
    padding-block: 0.5rem;
  }
}
</style>
