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
    <a v-if="isDetail" href="/">К списку проектов</a>
    <h2 v-if="!isDetail">Проекты</h2>
    <h2 v-else-if="project">{{ project.name }}</h2>

    <p v-if="loading" role="status">Загрузка…</p>
    <p v-else-if="unavailable" role="alert">Проект недоступен.</p>
    <template v-else-if="loadError">
      <p role="alert">{{ loadError }}</p>
      <button type="button" @click="load">Повторить</button>
    </template>
    <template v-else>
      <template v-if="!isDetail">
        <p v-if="projects.length === 0">У вас пока нет проектов.</p>
        <ul v-else>
          <li v-for="item in projects" :key="item.id">
            <a :href="'/projects/' + item.id">{{ item.name }}</a>
          </li>
        </ul>
        <h3>Новый проект</h3>
      </template>

      <p v-if="project && projectId">
        <a :href="'/projects/' + projectId + '/board'">Открыть доску</a>
      </p>

      <form v-if="canEdit" @submit.prevent="save" @input="saved = false">
        <label for="project-name">Название</label>
        <input id="project-name" v-model="name" name="name" :disabled="saving" required>
        <p v-if="nameLength > nameLimit" role="alert">Название должно содержать не более {{ nameLimit }} символов.</p>

        <label for="project-description">Описание</label>
        <textarea id="project-description" v-model="description" name="description" :disabled="saving" rows="5" />

        <button type="submit" :disabled="!canSave">
          {{ isDetail ? 'Сохранить изменения' : 'Создать проект' }}
        </button>
        <p v-if="saveError" role="alert">{{ saveError }}</p>
        <p v-else-if="saved" role="status">{{ isDetail ? 'Изменения сохранены.' : 'Проект создан.' }}</p>
      </form>
      <p v-else-if="project" class="description">{{ project.description || 'Описание не задано.' }}</p>

      <ProjectMembers
        v-if="project && projectId"
        :project-id="projectId"
        :initial-members="members"
        :can-manage="canEdit"
        @unauthenticated="emit('unauthenticated')"
        @unavailable="markUnavailable"
      />
    </template>
  </section>
</template>

<style scoped>
.projects {
  border-block-start: 1px solid color-mix(in srgb, currentColor 25%, transparent);
  margin-block-start: 1rem;
  padding-block-start: 1rem;
  overflow-wrap: anywhere;
}

li + li {
  margin-block-start: 0.5rem;
}

textarea {
  resize: vertical;
}

.description {
  white-space: pre-wrap;
}

form p {
  margin: 0;
}
</style>
