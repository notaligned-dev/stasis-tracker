<script setup lang="ts">
import { onMounted, ref, watch } from 'vue'
import { getProjectBoard, listProjects, ProjectRequestError, type BoardSection, type Project } from './projectApi'

const props = defineProps<{ sourceId?: string; submitLabel?: string; safeFocus?: boolean; pending: boolean; error: string }>()
const emit = defineEmits<{ submit: [projectId: number, sectionId: number]; change: []; cancel: []; unauthenticated: [] }>()
const projects = ref<Project[]>([])
const sections = ref<Pick<BoardSection, 'id' | 'name'>[]>([])
const projectId = ref<number | ''>('')
const sectionId = ref<number | ''>('')
const loadingProjects = ref(true)
const loadingSections = ref(false)
const projectsError = ref('')
const sectionsError = ref('')

async function loadProjects() {
  loadingProjects.value = true
  projectsError.value = ''
  try {
    projects.value = (await listProjects()).filter(({ id }) => id !== Number(props.sourceId))
  } catch (error) {
    if (error instanceof ProjectRequestError && error.status === 401) {
      emit('unauthenticated')
    } else {
      projectsError.value = 'Не удалось загрузить список проектов.'
    }
  } finally {
    loadingProjects.value = false
  }
}

watch(projectId, async (id, _, onCleanup) => {
  let stale = false
  onCleanup(() => { stale = true })
  sections.value = []
  sectionId.value = ''
  loadingSections.value = id !== ''
  if (id === '') return

  try {
    const board = await getProjectBoard(String(id))
    if (!stale) sections.value = board.sections.map(({ id, name }) => ({ id, name }))
  } catch (error) {
    if (stale) return
    if (error instanceof ProjectRequestError && error.status === 401) {
      emit('unauthenticated')
    } else if (error instanceof ProjectRequestError && error.code === 'project_not_found') {
      projects.value = projects.value.filter((project) => project.id !== id)
      projectId.value = ''
      sectionsError.value = 'Проект недоступен.'
    } else {
      sectionsError.value = 'Не удалось загрузить колонки. Выберите проект ещё раз.'
    }
  } finally {
    if (!stale) loadingSections.value = false
  }
})

function submit() {
  if (!props.pending && !loadingSections.value && projectId.value !== '' && sectionId.value !== '') {
    emit('submit', projectId.value, sectionId.value)
  }
}

function changeSelection() {
  sectionsError.value = ''
  emit('change')
}

onMounted(loadProjects)
</script>

<template>
  <form class="form-stack" :aria-label="submitLabel ?? 'Добавление задачи в другой проект'" @submit.prevent="submit">
    <p v-if="loadingProjects" role="status">Загрузка проектов…</p>
    <template v-else-if="projectsError">
      <p class="message" role="alert">{{ projectsError }}</p>
      <button class="button" type="button" @click="loadProjects">Повторить</button>
    </template>

    <template v-else-if="projects.length">
      <label>
        Проект
        <select v-model="projectId" :disabled="pending" required @change="changeSelection">
          <option value="">Выберите проект</option>
          <option v-for="project in projects" :key="project.id" :value="project.id">{{ project.name }}{{ submitLabel ? '' : ' (ID ' + project.id + ')' }}</option>
        </select>
      </label>
      <label>
        Колонка
        <select v-model="sectionId" :disabled="pending || !sections.length" required @change="changeSelection">
          <option value="">Выберите колонку</option>
          <option v-for="section in sections" :key="section.id" :value="section.id">{{ section.name }}{{ submitLabel ? '' : ' (ID ' + section.id + ')' }}</option>
        </select>
      </label>
      <p v-if="loadingSections" role="status">Загрузка колонок…</p>
    </template>

    <p v-else>{{ sourceId ? 'Нет других доступных проектов.' : 'Нет доступных проектов.' }}</p>
    <p v-if="error || sectionsError" class="message" role="alert">{{ error || sectionsError }}</p>
    <div class="form-actions" :class="{ 'subtask-placement-actions': submitLabel }">
      <button v-if="submitLabel" class="button" type="button" :autofocus="safeFocus" :disabled="pending" @click="emit('cancel')">Отмена</button>
      <button class="button button-primary" type="submit" :disabled="pending || loadingSections || sectionId === '' || (!!submitLabel && !!error)">
        {{ pending ? 'Сохранение…' : (submitLabel ?? 'Добавить задачу') }}
      </button>
      <button v-if="!submitLabel" class="button" type="button" :disabled="pending" @click="emit('cancel')">Отмена</button>
    </div>
  </form>
</template>

<style scoped>
.subtask-placement-actions { justify-content: flex-end; border-top: 1px solid var(--color-border); padding-top: .75rem; }
</style>
