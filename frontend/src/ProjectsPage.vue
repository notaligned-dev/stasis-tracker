<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, useTemplateRef } from 'vue'
import ProjectMembers from './ProjectMembers.vue'
import ProjectSectionActions from './ProjectSectionActions.vue'
import ProjectTaskFields from './ProjectTaskFields.vue'
import { announceProjectSectionsChange, groupProjects, projectSectionsChangeKey } from './projectGroups'
import {
  changeProjectArchive, createProjectSection, getProject, getProjectMembers, listProjectSections, listProjects, ProjectRequestError, saveProject,
  type Project, type ProjectChanges, type ProjectMember, type ProjectSection,
} from './projectApi'

const props = defineProps<{ userId: number }>()
const emit = defineEmits<{ unauthenticated: []; 'session-changed': [] }>()
const pathname = window.location.pathname
const isArchive = /^\/projects\/archive\/?$/.test(pathname)
const isDetail = !isArchive && pathname.startsWith('/projects/')
const projectRoute = pathname.match(/^\/projects\/([1-9]\d*)(\/task-fields)?\/?$/)
const projectId = projectRoute?.[1]
const isFieldSettings = !!projectRoute?.[2]

const projects = ref<Project[]>([])
const sections = ref<ProjectSection[]>([])
const projectsTitle = useTemplateRef('projectsTitle')
const project = ref<Project | null>(null)
const members = ref<ProjectMember[]>([])
const name = ref('')
const description = ref('')
const code = ref('')
const sectionId = ref<number | null>(null)
const sectionName = ref('')
const loading = ref(true)
const loadError = ref('')
const unavailable = ref(false)
const saving = ref(false)
const saveError = ref('')
const saved = ref(false)
const creatingSection = ref(false)
const sectionError = ref('')
const sectionCreated = ref(false)
const archiveDialog = useTemplateRef('archiveDialog')
const archiving = ref(false)
const archiveError = ref('')
const nameLimit = 255
const codeHint = 'До 8 латинских букв или цифр. Первый символ — буква.'
const changes = computed<ProjectChanges>(() => {
  const original = project.value
  const nextName = name.value === original?.name ? name.value : name.value.trim()
  const nextCode = code.value.trim() ? code.value.trim() : null
  const fields: ProjectChanges = {}
  if (nextName !== original?.name) fields.name = nextName
  if (description.value !== original?.description) fields.description = description.value
  if (nextCode?.toUpperCase() !== original?.code) fields.code = nextCode
  if (sectionId.value !== (original?.projectSectionId ?? null)) fields.projectSectionId = sectionId.value
  return fields
})
const validCode = computed(() => !code.value.trim() || /^[A-Za-z][A-Za-z0-9]{0,7}$/.test(code.value.trim()))
const nameLength = computed(() => Array.from(changes.value.name ?? '').length)
const isOwner = computed(() => project.value?.ownerId === props.userId)
const canEdit = computed(() => !isDetail || (isOwner.value && !project.value?.archivedAt))
const canSave = computed(() => canEdit.value && !saving.value && validCode.value
  && Object.keys(changes.value).length > 0
  && (changes.value.name === undefined || (nameLength.value > 0 && nameLength.value <= nameLimit)))
const sectionNameLength = computed(() => Array.from(sectionName.value.trim()).length)
const canCreateSection = computed(() => !creatingSection.value
  && sectionNameLength.value > 0 && sectionNameLength.value <= nameLimit)
const ownSections = computed(() => sections.value.filter(({ ownerId }) => ownerId === props.userId))
const groups = computed(() => groupProjects(projects.value, sections.value)
  .filter(group => group.projects.length > 0 || group.ownerId === props.userId))

function fillForm(value?: Project) {
  name.value = value?.name ?? ''
  description.value = value?.description ?? ''
  code.value = value?.code ?? ''
  sectionId.value = value?.projectSectionId ?? null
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
      unavailable.value = false
      if (isFieldSettings) {
        if (details.ownerId === props.userId) project.value = details
        else markUnavailable()
        return
      }
      const [roster, visibleSections] = await Promise.all([
        getProjectMembers(projectId),
        details.ownerId === props.userId ? listProjectSections() : Promise.resolve([]),
      ])
      members.value = roster
      sections.value = visibleSections
      project.value = details
      fillForm(project.value)
    } else if (isDetail) {
      markUnavailable()
    } else {
      const [visibleProjects, visibleSections] = await Promise.all([
        isArchive ? listProjects(true) : listProjects(), isArchive ? Promise.resolve([]) : listProjectSections(),
      ])
      projects.value = visibleProjects
      sections.value = visibleSections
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

async function setArchive(archive: boolean) {
  if (!projectId || !isOwner.value || archiving.value) return
  archiving.value = true
  archiveError.value = ''
  try {
    await changeProjectArchive(projectId, archive, props.userId)
    announceProjectSectionsChange()
    window.location.assign(archive ? '/projects/archive' : '/')
  } catch (failure) {
    if (failure instanceof ProjectRequestError && failure.code === 'session_changed') emit('session-changed')
    else if (failure instanceof ProjectRequestError && failure.status === 401) emit('unauthenticated')
    else archiveError.value = 'Не удалось изменить состояние проекта. Обновите страницу и попробуйте ещё раз.'
  } finally {
    archiving.value = false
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
    const result = await saveProject(changes.value, props.userId, projectId)
    if (isDetail) {
      project.value = result
      fillForm(result)
    } else {
      projects.value.push(result)
      fillForm()
    }
    saved.value = true
  } catch (error) {
    const failure = error instanceof ProjectRequestError ? error : undefined
    if (failure?.code === 'session_changed') {
      emit('session-changed')
    } else if (failure?.status === 401) {
      emit('unauthenticated')
    } else if (failure?.code === 'project_section_not_found') {
      saveError.value = 'Раздел проектов недоступен. Выберите другой или оставьте проект без раздела.'
    } else if (failure?.code === 'project_code_taken') {
      saveError.value = 'Этот код проекта уже занят.'
    } else if (failure?.code === 'invalid_project_code') {
      saveError.value = codeHint
    } else if (failure?.code === 'invalid_project_section') {
      saveError.value = 'Проверьте выбранный раздел проектов.'
    } else if (failure?.status === 404 && isDetail) {
      await load()
    } else if (failure?.status === 400) {
      saveError.value = 'Проверьте название и описание проекта.'
    } else {
      saveError.value = 'Не удалось сохранить проект. Попробуйте ещё раз.'
    }
  } finally {
    saving.value = false
  }
}

async function saveNewSection() {
  if (!canCreateSection.value) return

  creatingSection.value = true
  sectionError.value = ''
  sectionCreated.value = false
  try {
    sections.value.push(await createProjectSection(sectionName.value.trim(), props.userId))
    sectionName.value = ''
    sectionCreated.value = true
  } catch (error) {
    const failure = error instanceof ProjectRequestError ? error : undefined
    if (failure?.code === 'session_changed') {
      emit('session-changed')
    } else if (failure?.status === 401) {
      emit('unauthenticated')
    } else if (failure?.code === 'project_section_name_taken') {
      sectionError.value = 'У вас уже есть раздел с таким названием.'
    } else if (failure?.code === 'invalid_project_section') {
      sectionError.value = 'Проверьте название раздела.'
    } else {
      sectionError.value = 'Не удалось создать раздел. Попробуйте ещё раз.'
    }
  } finally {
    creatingSection.value = false
  }
}

function updateSection(section: ProjectSection) {
  sections.value = sections.value.map(item => item.id === section.id ? section : item)
  announceProjectSectionsChange()
}

async function removeSection(id: number) {
  sections.value = sections.value.filter(section => section.id !== id)
  projects.value = projects.value.map(project => project.projectSectionId === id
    ? { ...project, projectSectionId: undefined }
    : project)
  if (sectionId.value === id) sectionId.value = null
  announceProjectSectionsChange()
  await nextTick()
  projectsTitle.value?.focus({ preventScroll: true })
}

function refreshProjects(event: StorageEvent) {
  if (event.key === projectSectionsChangeKey && !saving.value && !archiving.value) void load()
}

onMounted(() => {
  void load()
  window.addEventListener('storage', refreshProjects)
})
onBeforeUnmount(() => window.removeEventListener('storage', refreshProjects))
</script>

<template>
  <section class="projects">
    <a v-if="isDetail" class="back-link" :href="isFieldSettings ? '/projects/' + projectId : project?.archivedAt ? '/projects/archive' : '/'">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
        <path d="m14 7-5 5 5 5" />
      </svg>
      {{ isFieldSettings ? 'К проекту' : project?.archivedAt ? 'К архиву проектов' : 'К списку проектов' }}
    </a>
    <div v-if="!isDetail || project" class="projects-heading">
      <h2 class="page-title">{{ isDetail ? project?.name : 'Проекты' }}</h2>
      <nav v-if="!isDetail" class="project-heading-actions" aria-label="Список проектов">
        <a class="button" href="/" :aria-current="!isArchive ? 'page' : undefined">Активные</a>
        <a class="button" href="/projects/archive" :aria-current="isArchive ? 'page' : undefined">Архив</a>
      </nav>
      <div v-if="project && projectId && !isFieldSettings" class="project-heading-actions">
        <a class="button project-archive-link" :href="'/projects/' + projectId + '/archive'">Архив задач</a>
        <a v-if="isOwner" class="button" :href="'/projects/' + projectId + '/task-fields'">Поля задач</a>
        <a class="button button-primary" :href="'/projects/' + projectId + '/board'">Открыть доску</a>
      </div>
    </div>
    <p v-if="project?.archivedAt" class="message" role="status">Проект в архиве. Доступен только для чтения.</p>

    <p v-if="loading" role="status">Загрузка…</p>
    <p v-else-if="unavailable" class="message" role="alert">Проект недоступен.</p>
    <template v-else-if="loadError">
      <p class="message" role="alert">{{ loadError }}</p>
      <button class="button" type="button" @click="load">Повторить</button>
    </template>
    <ProjectTaskFields v-else-if="isFieldSettings && projectId" :project-id="projectId" :account-id="userId" :read-only="!!project?.archivedAt"
      @unavailable="markUnavailable" @unauthenticated="emit('unauthenticated')" @session-changed="emit('session-changed')" />
    <div v-else class="projects-grid">
      <section v-if="!isDetail" class="surface project-collection" aria-labelledby="projects-list-title">
        <h3 id="projects-list-title" ref="projectsTitle" class="surface-heading" tabindex="-1">{{ isArchive ? 'Архив проектов' : 'Мои проекты' }}</h3>
        <p v-if="groups.length === 0" class="surface-content">{{ isArchive ? 'В архиве пока нет проектов.' : 'У вас пока нет проектов.' }}</p>
        <section v-for="group in groups" :key="group.id" class="project-group" :aria-labelledby="isArchive ? 'projects-list-title' : 'project-group-' + group.id">
          <div v-if="!isArchive" class="project-group-heading">
            <h4 :id="'project-group-' + group.id">{{ group.name }}</h4>
            <ProjectSectionActions v-if="group.ownerId === userId" :section-id="group.id" :section-name="group.name"
              :account-id="userId" :name-limit="nameLimit" @renamed="updateSection" @removed="removeSection(group.id)"
              @unauthenticated="emit('unauthenticated')" @session-changed="emit('session-changed')" />
          </div>
          <p v-if="group.projects.length === 0" class="empty-group">В разделе пока нет проектов.</p>
          <ul v-else class="project-list">
            <li v-for="item in group.projects" :key="item.id" class="project-item">
              <span class="project-initial" aria-hidden="true">{{ Array.from(item.name)[0]?.toUpperCase() }}</span>
              <div class="project-summary">
                <a :href="'/projects/' + item.id">{{ item.name }}</a>
                <span v-if="item.code" class="tag project-code">{{ item.code }}</span>
                <p v-if="item.description">{{ item.description }}</p>
              </div>
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                <path d="m10 7 5 5-5 5" />
              </svg>
            </li>
          </ul>
        </section>
      </section>

      <section v-if="!isArchive" class="surface" aria-labelledby="project-form-title">
        <h3 id="project-form-title" class="surface-heading">{{ isDetail ? 'О проекте' : 'Новый проект' }}</h3>
        <form v-if="canEdit" class="form-stack surface-content" aria-labelledby="project-form-title"
          @submit.prevent="save" @input="saved = false">
          <label>
            Название
            <input v-model="name" name="name" placeholder="Название проекта" :disabled="saving" required>
          </label>
          <p v-if="nameLength > nameLimit" class="message" role="alert">Название должно содержать не более {{ nameLimit }} символов.</p>
          <label>
            Код проекта
            <input v-model="code" name="code" :disabled="saving" placeholder="Например, SA"
              autocomplete="off" spellcheck="false" aria-describedby="project-code-hint" :aria-invalid="!validCode">
          </label>
          <p id="project-code-hint" class="field-hint" :role="validCode ? undefined : 'alert'">{{ codeHint }}</p>
          <label>
            Раздел проекта
            <select v-model="sectionId" name="projectSectionId" :disabled="saving || ownSections.length === 0">
              <option :value="null">Без раздела</option>
              <option v-for="section in ownSections" :key="section.id" :value="section.id">{{ section.name }}</option>
            </select>
          </label>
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
        <div v-else-if="project" class="surface-content">
          <p v-if="project.code" class="field-hint">Код проекта {{ project.code }}</p>
          <p class="description">{{ project.description || 'Описание не задано.' }}</p>
        </div>
        <div v-if="isDetail && isOwner" class="surface-content form-actions">
          <button v-if="project?.archivedAt" class="button button-primary" type="button" :disabled="archiving" @click="setArchive(false)">Восстановить проект</button>
          <button v-else class="button" type="button" :disabled="saving" @click="archiveError = ''; archiveDialog?.showModal()">Архивировать проект…</button>
          <p v-if="project?.archivedAt && archiveError" class="message" role="alert">{{ archiveError }}</p>
        </div>
        <dialog v-if="isDetail && canEdit" ref="archiveDialog" class="surface project-archive-dialog"
          aria-labelledby="archive-project-title" @cancel.prevent="!archiving && archiveDialog?.close()">
          <form class="form-stack" @submit.prevent="setArchive(true)">
            <h3 id="archive-project-title">Архивировать проект?</h3>
            <p>«{{ project?.name }}» исчезнет из активных проектов. Доска и задачи будут доступны для чтения. Вы сможете восстановить проект из архива.</p>
            <p v-if="archiveError" class="message" role="alert">{{ archiveError }}</p>
            <div class="form-actions">
              <button autofocus class="button" type="button" :disabled="archiving" @click="archiveDialog?.close()">Отмена</button>
              <button class="button button-primary" type="submit" :disabled="archiving">Архивировать проект</button>
            </div>
          </form>
        </dialog>
      </section>

      <section v-if="!isDetail && !isArchive" class="surface" aria-labelledby="project-section-form-title">
        <h3 id="project-section-form-title" class="surface-heading">Новый раздел</h3>
        <form class="form-stack surface-content" aria-labelledby="project-section-form-title"
          @submit.prevent="saveNewSection" @input="sectionCreated = false">
          <label>
            Название раздела
            <input v-model="sectionName" name="sectionName" :disabled="creatingSection" required>
          </label>
          <p v-if="sectionNameLength > nameLimit" class="message" role="alert">
            Название должно содержать не более {{ nameLimit }} символов.
          </p>
          <div class="form-actions">
            <button type="submit" class="button button-primary" :disabled="!canCreateSection">
              {{ creatingSection ? 'Сохранение…' : 'Создать раздел' }}
            </button>
          </div>
          <p v-if="sectionError" class="message" role="alert">{{ sectionError }}</p>
          <p v-else-if="sectionCreated" class="message" role="status">Раздел создан.</p>
        </form>
      </section>

      <ProjectMembers
        v-if="project && projectId"
        :project-id="projectId"
        :account-id="userId"
        :initial-members="members"
        :can-manage="canEdit"
        @unauthenticated="emit('unauthenticated')"
        @session-changed="emit('session-changed')"
        @unavailable="markUnavailable"
      />
    </div>
  </section>
</template>

<style scoped>
.project-archive-dialog { width: min(28rem, calc(100% - 2rem)); padding: 1.25rem; }
.project-archive-dialog::backdrop { background: rgb(0 0 0 / .55); }
.project-heading-actions a[aria-current="page"] { color: var(--color-accent); border-color: currentColor; }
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

.project-heading-actions { display: flex; flex-wrap: wrap; gap: 0.6rem; }

.projects-grid {
  display: grid;
  grid-template-columns: minmax(0, 1.28fr) minmax(0, 1fr);
  gap: 1.4rem;
  align-items: start;
}

.project-collection {
  grid-row: span 2;
}

.project-group + .project-group {
  border-top: 1px solid var(--color-border);
}

.project-group-heading {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: .5rem;
  padding: .65rem 1.6rem 0;
}

.project-group h4, .empty-group {
  margin: 0;
  overflow-wrap: anywhere;
}

.empty-group {
  padding: 0.8rem 1.6rem;
}

.field-hint, .empty-group {
  color: var(--color-muted);
  font-size: 0.875rem;
}

.project-code {
  margin-inline-start: 0.5rem;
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
  .project-heading-actions .button-primary { order: -1; }
  .project-archive-link { order: 1; }
  .projects-grid {
    grid-template-columns: minmax(0, 1fr);
  }

  .project-collection {
    grid-row: auto;
  }
}
</style>
