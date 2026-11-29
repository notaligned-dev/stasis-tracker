<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import BoardEditor from './BoardEditor.vue'
import TaskPlacementForm from './TaskPlacementForm.vue'
import {
  createTask, getProject, getProjectBoard, placeTask, ProjectRequestError, removePlacement, saveSection, updateTask,
  type BoardSection, type BoardTask, type Project, type ProjectBoard, type ProjectFields,
} from './projectApi'

type Editing = { kind: 'new-section' }
  | { kind: 'rename-section' | 'new-task'; sectionId: number }
  | { kind: 'edit-task' | 'place-task' | 'remove-placement'; taskId: number }

const props = defineProps<{ projectId: string; userId: number }>()
const emit = defineEmits<{ unauthenticated: [] }>()
const project = ref<Project | null>(null)
const board = ref<ProjectBoard | null>(null)
const canManage = computed(() => project.value?.ownerId === props.userId)
const loading = ref(true)
const unavailable = ref(false)
const loadError = ref('')
const editing = ref<Editing | null>(null)
const pending = ref(false)
const saveError = ref('')
const notice = ref<{ text: string; role: 'status' | 'alert' } | null>(null)

function markUnavailable() {
  project.value = null
  board.value = null
  unavailable.value = true
}

async function load() {
  loading.value = true
  loadError.value = ''
  try {
    const [details, data] = await Promise.all([getProject(props.projectId), getProjectBoard(props.projectId)])
    project.value = details
    board.value = data
  } catch (error) {
    if (error instanceof ProjectRequestError && error.status === 401) {
      emit('unauthenticated')
    } else if (error instanceof ProjectRequestError && error.code === 'project_not_found') {
      markUnavailable()
    } else {
      loadError.value = 'Не удалось загрузить доску.'
    }
  } finally {
    loading.value = false
  }
}

function edit(action: Editing | null) {
  if (!pending.value) {
    editing.value = action
    saveError.value = ''
    notice.value = null
  }
}

async function save(write: () => Promise<void>) {
  if (pending.value) return

  pending.value = true
  saveError.value = ''
  try {
    await write()
    editing.value = null
  } catch (error) {
    const failure = error instanceof ProjectRequestError ? error : undefined
    const action = editing.value?.kind
    if (failure?.status === 401) {
      emit('unauthenticated')
    } else if (failure?.code === 'project_not_found' && action === 'place-task') {
      saveError.value = 'Доска или задача недоступна.'
      await load()
    } else if (failure?.code === 'project_not_found') {
      markUnavailable()
    } else if (failure?.code === 'task_not_found' && (action === 'place-task' || action === 'remove-placement')) {
      editing.value = null
      notice.value = { text: 'Доска или задача недоступна.', role: 'alert' }
      await load()
    } else if (failure?.code === 'placement_exists') {
      saveError.value = 'Задача уже есть на выбранной доске.'
    } else if (failure?.code === 'last_accessible_placement') {
      saveError.value = 'У вас должна остаться другая доступная доска с этой задачей.'
    } else if (failure?.status === 400) {
      saveError.value = 'Проверьте заполненные поля.'
    } else {
      saveError.value = 'Не удалось сохранить изменения. Попробуйте ещё раз.'
    }
  } finally {
    pending.value = false
  }
}

function addSection(fields: Partial<ProjectFields>) {
  const name = fields.name
  if (name === undefined) return
  void save(async () => {
    const section = await saveSection(props.projectId, name)
    board.value?.sections.push({ ...section, tasks: [] })
  })
}

function renameSection(section: BoardSection, fields: Partial<ProjectFields>) {
  const name = fields.name
  if (name === undefined) return
  void save(async () => {
    section.name = (await saveSection(props.projectId, name, section.id)).name
  })
}

function addTask(section: BoardSection, fields: Partial<ProjectFields>) {
  void save(async () => {
    section.tasks.push(await createTask(props.projectId, { ...fields, sectionId: section.id }))
  })
}

function editTask(task: BoardTask, fields: Partial<ProjectFields>) {
  void save(async () => {
    Object.assign(task, await updateTask(props.projectId, task.id, fields))
  })
}

function addPlacement(taskId: number, targetProjectId: number, sectionId: number) {
  void save(async () => {
    await placeTask(props.projectId, taskId, targetProjectId, sectionId)
    notice.value = { text: 'Задача добавлена в другой проект.', role: 'status' }
  })
}

function unplaceTask(section: BoardSection, taskId: number) {
  void save(async () => {
    await removePlacement(props.projectId, taskId)
    section.tasks = section.tasks.filter(({ id }) => id !== taskId)
    notice.value = { text: 'Размещение убрано с доски.', role: 'status' }
  })
}

onMounted(load)
</script>

<template>
  <section class="board">
    <a :href="'/projects/' + projectId">К проекту</a>
    <p v-if="loading" role="status">Загрузка доски…</p>
    <p v-else-if="unavailable" role="alert">Проект недоступен.</p>
    <template v-else-if="loadError">
      <p role="alert">{{ loadError }}</p>
      <button type="button" @click="load">Повторить</button>
    </template>
    <template v-else-if="board && project">
      <div class="board-header">
        <h2>Доска проекта «{{ project.name }}»</h2>
        <button v-if="canManage && editing?.kind !== 'new-section'" type="button" :disabled="pending"
          @click="edit({ kind: 'new-section' })">Добавить колонку</button>
      </div>
      <p v-if="notice" :role="notice.role">{{ notice.text }}</p>
      <BoardEditor v-if="editing?.kind === 'new-section'" class="new-section"
        title="Новая колонка" submit-label="Создать колонку"
        :pending="pending" :error="saveError" @submit="addSection" @cancel="edit(null)" />
      <div class="columns">
        <section v-for="section in board.sections" :key="section.id" class="column"
          :aria-labelledby="'section-' + section.id">
          <h3 :id="'section-' + section.id">{{ section.name }}</h3>
          <BoardEditor v-if="editing?.kind === 'rename-section' && editing.sectionId === section.id"
            title="Переименование колонки" submit-label="Сохранить название колонки" :initial="section"
            :pending="pending" :error="saveError" @submit="renameSection(section, $event)" @cancel="edit(null)" />
          <button v-else-if="canManage" type="button" :disabled="pending"
            @click="edit({ kind: 'rename-section', sectionId: section.id })">Переименовать колонку</button>

          <article v-for="task in section.tasks" :key="task.id" class="task">
            <h4>{{ task.name }}</h4>
            <small>ID {{ task.id }}</small>
            <BoardEditor v-if="editing?.kind === 'edit-task' && editing.taskId === task.id"
              title="Редактирование задачи" submit-label="Сохранить задачу" :initial="task" task
              :pending="pending" :error="saveError" @submit="editTask(task, $event)" @cancel="edit(null)" />
            <template v-else>
              <p v-if="task.description">{{ task.description }}</p>
              <TaskPlacementForm v-if="editing?.kind === 'place-task' && editing.taskId === task.id"
                :source-id="projectId" :pending="pending" :error="saveError"
                @submit="(targetId, sectionId) => addPlacement(task.id, targetId, sectionId)"
                @change="saveError = ''" @cancel="edit(null)" @unauthenticated="emit('unauthenticated')" />
              <form v-else-if="editing?.kind === 'remove-placement' && editing.taskId === task.id"
                aria-label="Удаление размещения задачи" @submit.prevent="unplaceTask(section, task.id)">
                <p>Убрать задачу с этой доски?</p>
                <div class="task-actions">
                  <button type="submit" :disabled="pending">Убрать размещение</button>
                  <button type="button" :disabled="pending" @click="edit(null)">Отмена</button>
                </div>
                <p v-if="saveError" role="alert">{{ saveError }}</p>
              </form>
              <div v-else class="task-actions">
                <button type="button" :disabled="pending" :aria-label="'Редактировать задачу «' + task.name + '»'"
                  @click="edit({ kind: 'edit-task', taskId: task.id })">Редактировать</button>
                <button type="button" :disabled="pending"
                  @click="edit({ kind: 'place-task', taskId: task.id })">Добавить в другой проект</button>
                <button type="button" :disabled="pending"
                  @click="edit({ kind: 'remove-placement', taskId: task.id })">Убрать с доски</button>
              </div>
            </template>
          </article>

          <BoardEditor v-if="editing?.kind === 'new-task' && editing.sectionId === section.id"
            title="Новая задача" submit-label="Создать задачу" task
            :pending="pending" :error="saveError" @submit="addTask(section, $event)" @cancel="edit(null)" />
          <button v-else type="button" :disabled="pending"
            @click="edit({ kind: 'new-task', sectionId: section.id })">Добавить задачу</button>
        </section>
      </div>
    </template>
  </section>
</template>

<style scoped>
.board {
  border-block-start: 1px solid color-mix(in srgb, currentColor 25%, transparent);
  margin-block-start: 1rem;
  padding-block-start: 1rem;
}

.board-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 0.5rem;
  margin-block: 1rem;
}

.columns {
  display: flex;
  align-items: flex-start;
  gap: 0.75rem;
  overflow-x: auto;
  padding: 0.25rem 0.25rem 0.75rem;
}

.column {
  display: grid;
  gap: 0.75rem;
  flex: 1 0 min(16rem, 80%);
  min-width: 0;
  padding: 0.75rem;
  border-radius: 0.5rem;
  background: color-mix(in srgb, currentColor 6%, Canvas);
}

.task {
  display: grid;
  justify-items: start;
  gap: 0.5rem;
  padding: 0.75rem;
  min-width: 0;
  border-radius: 0.375rem;
  background: Canvas;
}

.board h2, .column h3, .task h4, .task p {
  margin: 0;
  overflow-wrap: anywhere;
}

.task p {
  white-space: pre-wrap;
}

.task-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 0.5rem;
}

.task form {
  width: 100%;
  min-width: 0;
}

.new-section {
  max-width: 20rem;
  margin-block: 1rem;
}
</style>
