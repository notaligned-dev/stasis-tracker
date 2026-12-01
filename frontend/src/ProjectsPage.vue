<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import ProjectMembers from './ProjectMembers.vue'
import {
  getProject, getProjectMembers, listProjects, ProjectRequestError, saveProject,
  type Project, type ProjectFields, type ProjectMember,
} from './projectApi'

const props = defineProps<{ userId: number }>()
const emit = defineEmits<{ unauthenticated: [] }>()
const pathname = window.location.pathname
const isDetail = pathname.startsWith('/projects/')
const projectId = pathname.match(/^\/projects\/([1-9]\d*)\/?$/)?.[1]

const projects = ref<Project[]>([])
const project = ref<Project | null>(null)
const members = ref<ProjectMember[]>([])
const name = ref('')
const description = ref('')
const loading = ref(true)
const loadError = ref('')
const unavailable = ref(false)
const saving = ref(false)
const saveError = ref('')
const saved = ref(false)
const nameLimit = 255
const changes = computed<Partial<ProjectFields>>(() => {
  const original = project.value
  const nextName = name.value === original?.name ? name.value : name.value.trim()
  const fields: Partial<ProjectFields> = {}
  if (nextName !== original?.name) fields.name = nextName
  if (description.value !== original?.description) fields.description = description.value
  return fields
})
const nameLength = computed(() => Array.from(changes.value.name ?? '').length)
const canEdit = computed(() => !isDetail || project.value?.ownerId === props.userId)
const canSave = computed(() => canEdit.value && !saving.value
  && Object.keys(changes.value).length > 0
  && (changes.value.name === undefined || (nameLength.value > 0 && nameLength.value <= nameLimit)))

function fillForm(value?: Project) {
  name.value = value?.name ?? ''
  description.value = value?.description ?? ''
}

function markUnavailable() {
  project.value = null
  members.value = []
  fillForm()
  unavailable.value = true
}

async function load() {
  loading.value = true
  loadError.value = ''
  try {
    if (projectId !== undefined) {
      const details = await getProject(projectId)
      members.value = await getProjectMembers(projectId)
      project.value = details
      fillForm(project.value)
    } else if (isDetail) {
      markUnavailable()
    } else {
      projects.value = await listProjects()
    }
  } catch (error) {
    if (error instanceof ProjectRequestError && error.status === 401) {
      emit('unauthenticated')
    } else if (error instanceof ProjectRequestError && error.status === 404 && isDetail) {
      markUnavailable()
    } else {
      loadError.value = isDetail ? 'Не удалось загрузить проект.' : 'Не удалось загрузить проекты.'
    }
  } finally {
    loading.value = false
  }
}

async function save() {
  if (!canSave.value) {
    return
  }

  saving.value = true
  saveError.value = ''
  saved.value = false
  try {
    const result = await saveProject(changes.value, projectId)
    if (isDetail) {
      project.value = result
      fillForm(result)
    } else {
      projects.value.push(result)
      fillForm()
    }
    saved.value = true
  } catch (error) {
    if (error instanceof ProjectRequestError && error.status === 401) {
      emit('unauthenticated')
    } else if (error instanceof ProjectRequestError && error.status === 404 && isDetail) {
      markUnavailable()
    } else if (error instanceof ProjectRequestError && error.status === 400) {
      saveError.value = 'Проверьте название и описание проекта.'
    } else {
      saveError.value = 'Не удалось сохранить проект. Попробуйте ещё раз.'
    }
  } finally {
    saving.value = false
  }
}

onMounted(load)
</script>

<template>
  <section class="projects">
    <a v-if="isDetail" class="back-link" href="/">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
        <path d="m14 7-5 5 5 5" />
      </svg>
      К списку проектов
    </a>
    <div v-if="!isDetail || project" class="projects-heading">
      <h2 class="page-title">{{ isDetail ? project?.name : 'Проекты' }}</h2>
      <a v-if="project && projectId" class="button button-primary" :href="'/projects/' + projectId + '/board'">Открыть доску</a>
    </div>

    <p v-if="loading" role="status">Загрузка…</p>
    <p v-else-if="unavailable" class="message" role="alert">Проект недоступен.</p>
    <template v-else-if="loadError">
      <p class="message" role="alert">{{ loadError }}</p>
      <button class="button" type="button" @click="load">Повторить</button>
    </template>
    <div v-else class="projects-grid">
      <section v-if="!isDetail" class="surface" aria-labelledby="projects-list-title">
        <h3 id="projects-list-title" class="surface-heading">Мои проекты</h3>
        <p v-if="projects.length === 0" class="surface-content">У вас пока нет проектов.</p>
        <ul v-else class="project-list">
          <li v-for="item in projects" :key="item.id" class="project-item">
            <span class="project-initial" aria-hidden="true">{{ Array.from(item.name)[0]?.toUpperCase() }}</span>
            <div class="project-summary">
              <a :href="'/projects/' + item.id">{{ item.name }}</a>
              <p v-if="item.description">{{ item.description }}</p>
            </div>
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
              <path d="m10 7 5 5-5 5" />
            </svg>
          </li>
        </ul>
      </section>

      <section class="surface" aria-labelledby="project-form-title">
        <h3 id="project-form-title" class="surface-heading">{{ isDetail ? 'О проекте' : 'Новый проект' }}</h3>
        <form v-if="canEdit" class="form-stack surface-content" @submit.prevent="save" @input="saved = false">
          <label>
            Название
            <input v-model="name" name="name" placeholder="Название проекта" :disabled="saving" required>
          </label>
          <p v-if="nameLength > nameLimit" class="message" role="alert">Название должно содержать не более {{ nameLimit }} символов.</p>
          <label>
            Описание
            <textarea v-model="description" name="description" placeholder="Коротко опишите проект" :disabled="saving" rows="5" />
          </label>
          <div class="form-actions">
            <button class="button button-primary" type="submit" :disabled="!canSave">
              {{ saving ? 'Сохранение…' : isDetail ? 'Сохранить изменения' : 'Создать проект' }}
            </button>
          </div>
          <p v-if="saveError" class="message" role="alert">{{ saveError }}</p>
          <p v-else-if="saved" class="message" role="status">{{ isDetail ? 'Изменения сохранены.' : 'Проект создан.' }}</p>
        </form>
        <p v-else-if="project" class="description surface-content">{{ project.description || 'Описание не задано.' }}</p>
      </section>

      <ProjectMembers
        v-if="project && projectId"
        :project-id="projectId"
        :initial-members="members"
        :can-manage="canEdit"
        @unauthenticated="emit('unauthenticated')"
        @unavailable="markUnavailable"
      />
    </div>
  </section>
</template>

<style scoped>
.projects {
  max-width: 82rem;
  margin-inline: auto;
  padding: clamp(1.5rem, 3.2vw, 3rem) var(--page-gutter) 3rem;
}

.projects-heading {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  flex-wrap: wrap;
  gap: 1rem;
  margin-block: 0.55rem 1.65rem;
}

.projects-grid {
  display: grid;
  grid-template-columns: minmax(0, 1.28fr) minmax(0, 1fr);
  gap: 1.4rem;
  align-items: start;
}

.project-list {
  display: grid;
  gap: 0.4rem;
  margin: 0;
  padding: 0.75rem;
  list-style: none;
}

.project-item {
  position: relative;
  display: grid;
  grid-template-columns: auto minmax(0, 1fr) auto;
  align-items: center;
  gap: 0.8rem;
  padding: 0.85rem;
  border-radius: 0.6rem;
}

.project-item:is(:hover, :focus-within) {
  background: var(--color-selected);
}

.project-initial {
  display: grid;
  place-items: center;
  width: 2.75rem;
  height: 2.75rem;
  border-radius: 0.6rem;
  background: var(--color-hover);
  color: var(--color-accent);
  font-weight: 700;
}

.project-summary a {
  color: var(--color-text);
  font-weight: 700;
  overflow-wrap: anywhere;
  text-decoration: none;
}

.project-summary a::after {
  position: absolute;
  inset: 0;
  content: '';
}

.project-summary p {
  display: -webkit-box;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 2;
  margin: 0.25rem 0 0;
  overflow: hidden;
  overflow-wrap: anywhere;
  color: var(--color-muted);
  font-size: 0.875rem;
}

.project-item svg {
  width: 1.1rem;
  color: var(--color-muted);
}

.description {
  margin: 0;
  overflow-wrap: anywhere;
  white-space: pre-wrap;
}

@media (max-width: 46rem) {
  .projects-grid {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
