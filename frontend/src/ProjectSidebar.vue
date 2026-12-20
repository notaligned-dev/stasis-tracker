<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, useId } from 'vue'
import { groupProjects, projectSectionsChangeKey, type ProjectGroup } from './projectGroups'
import { listProjectSections, listProjects, ProjectRequestError } from './projectApi'

defineProps<{ projectId: number }>()
const emit = defineEmits<{ unauthenticated: [] }>()
const groups = ref<ProjectGroup[]>([])
const loading = ref(true)
const loadFailed = ref(false)
const expanded = ref(false)
const toggle = ref<HTMLButtonElement | null>(null)
const navigationId = useId()
let refreshing = false
let refreshQueued = false

async function load(refresh = false) {
  if (refreshing) {
    refreshQueued ||= refresh
    return
  }
  refreshing = true
  if (!refresh) {
    loading.value = true
    loadFailed.value = false
  }
  try {
    const [projects, sections] = await Promise.all([listProjects(), listProjectSections()])
    groups.value = groupProjects(projects, sections).filter(group => group.projects.length > 0)
    loadFailed.value = false
  } catch (error) {
    if (error instanceof ProjectRequestError && error.status === 401) {
      emit('unauthenticated')
    } else if (!refresh) {
      loadFailed.value = true
    }
  } finally {
    loading.value = false
    refreshing = false
    if (refreshQueued) {
      refreshQueued = false
      void load(true)
    }
  }
}

function refreshVisible() {
  if (!document.hidden) void load(true)
}

function refreshRestored(event: PageTransitionEvent) {
  if (event.persisted) refreshVisible()
}

function refreshSections(event: StorageEvent) {
  if (event.key === projectSectionsChangeKey) void load(true)
}

function close() {
  expanded.value = false
  toggle.value?.focus()
}

function toggleNavigation() {
  if (expanded.value) close()
  else expanded.value = true
}

function escape(event: KeyboardEvent) {
  if (!expanded.value || !toggle.value?.getClientRects().length) return
  event.preventDefault()
  event.stopPropagation()
  close()
}

onMounted(() => {
  void load()
  window.addEventListener('focus', refreshVisible)
  window.addEventListener('pageshow', refreshRestored)
  window.addEventListener('storage', refreshSections)
})
onBeforeUnmount(() => {
  refreshQueued = false
  window.removeEventListener('focus', refreshVisible)
  window.removeEventListener('pageshow', refreshRestored)
  window.removeEventListener('storage', refreshSections)
})
</script>

<template>
  <div class="project-sidebar" :class="{ 'is-expanded': expanded }" @keydown.esc="escape">
    <button ref="toggle" class="button sidebar-toggle" type="button" :aria-expanded="expanded"
      :aria-controls="navigationId" @click="toggleNavigation">
      Проекты
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
        <path d="m6 9 6 6 6-6" />
      </svg>
    </button>
    <nav :id="navigationId" class="project-navigation" aria-label="Проекты">
      <h2 class="sidebar-title">Проекты</h2>
      <p v-if="loading" class="sidebar-status" role="status">Загрузка проектов…</p>
      <template v-else-if="loadFailed">
        <p class="sidebar-status" role="alert">Не удалось загрузить проекты.</p>
        <button class="button" type="button" @click="load()">Повторить</button>
      </template>
      <p v-else-if="!groups.length" class="sidebar-status">Нет доступных проектов.</p>
      <div v-for="group in groups" :key="group.id" class="sidebar-group" role="group"
        :aria-labelledby="navigationId + '-group-' + group.id">
        <h3 :id="navigationId + '-group-' + group.id">{{ group.name }}</h3>
        <ul>
          <li v-for="project in group.projects" :key="project.id">
            <a class="project-link" :href="'/projects/' + project.id + '/board'"
              :aria-current="project.id === projectId ? 'page' : undefined">{{ project.name }}</a>
          </li>
        </ul>
      </div>
    </nav>
  </div>
</template>

<style scoped>
.project-sidebar {
  min-width: 0;
  min-height: 0;
  background: var(--color-surface);
  border-inline-end: 1px solid var(--color-border);
  overflow: auto;
  overscroll-behavior: contain;
  scrollbar-color: var(--color-scrollbar) transparent;
}

.sidebar-toggle {
  display: none;
}

.sidebar-title {
  margin: 0 0 1rem;
  font-size: 1rem;
}

.project-navigation {
  padding: 1.1875rem 0.5rem 1rem 1.125rem;
}

.sidebar-group + .sidebar-group {
  margin-block-start: 0.75rem;
}

.sidebar-group h3 {
  margin: 0 0 0.125rem;
  overflow-wrap: anywhere;
  color: var(--color-text);
  font-size: 1.125rem;
  font-weight: 700;
  line-height: 1.4;
}

.sidebar-group ul {
  display: grid;
  gap: 0.125rem;
  margin: 0;
  padding: 0;
  padding-inline-start: 0.75rem;
  list-style: none;
}

.project-link {
  position: relative;
  display: block;
  min-height: 2.375rem;
  padding: 0.5rem 0.75rem;
  border-radius: 0.45rem;
  overflow-wrap: anywhere;
  color: var(--color-text);
  font-size: 0.9375rem;
  font-weight: 400;
  line-height: 1.4;
  text-decoration: none;
}

.project-link:hover {
  background: var(--color-hover);
}

.project-link[aria-current='page'] {
  background: var(--color-selected);
  font-weight: 600;
}

.project-link[aria-current='page']::before {
  position: absolute;
  inset-block: 0.5rem;
  inset-inline-start: 0;
  width: 3px;
  border-radius: 2px;
  background: var(--color-accent);
  content: '';
}

.sidebar-status {
  margin: 0.25rem 0 0.65rem;
  padding-inline: 0.75rem;
  font-size: 0.875rem;
}

@media (max-width: 64rem) {
  .project-sidebar {
    overflow: visible;
    padding-block: 0.4rem;
    border-inline-end: 0;
    border-block-end: 1px solid var(--color-border);
  }

  .sidebar-toggle {
    display: inline-flex;
    margin-inline: var(--page-gutter);
  }

  .is-expanded .sidebar-toggle svg {
    transform: rotate(180deg);
  }

  .project-navigation {
    display: none;
    max-height: 44dvh;
    padding: 0.25rem var(--page-gutter) 0.5rem;
    overflow: auto;
    overscroll-behavior: contain;
    scrollbar-color: var(--color-scrollbar) transparent;
  }

  .is-expanded .project-navigation {
    display: block;
  }

  .sidebar-title {
    display: none;
  }
}
</style>
