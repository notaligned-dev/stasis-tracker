<script setup lang="ts">
import { computed, nextTick, onMounted, ref } from 'vue'
import {
  createProjectTaskField, listProjectTaskFields, ProjectRequestError, renameProjectTaskField,
  type TaskFieldDefinition, type TaskFieldType,
} from './projectApi'

const props = defineProps<{ projectId: string; accountId: number; readOnly?: boolean }>()
const emit = defineEmits<{ unavailable: []; unauthenticated: []; 'session-changed': [] }>()
const fields = ref<TaskFieldDefinition[]>([])
const editing = ref<false | 'new' | TaskFieldDefinition>(false)
const name = ref('')
const type = ref<TaskFieldType>('text')
const nameInput = ref<HTMLInputElement | null>(null)
const addButton = ref<HTMLButtonElement | null>(null)
const sourceButton = ref<HTMLButtonElement | null>(null)
const loading = ref(true)
const saving = ref(false)
const loadError = ref('')
const saveError = ref('')
const notice = ref('')
const typeLabels: Record<TaskFieldType, string> = { text: 'Текст', date: 'Дата', number: 'Число', member: 'Участник',
  choice: 'Один из списка', duration: 'Длительность' }
const options = ref<{ id?: string; label: string }[]>([])
const validOptions = computed(() => type.value !== 'choice' || (options.value.length > 0
  && options.value.every(option => option.label.trim())
  && new Set(options.value.map(option => option.label.trim().toLowerCase())).size === options.value.length))

function handleSession(failure: unknown) {
  if (!(failure instanceof ProjectRequestError)) return false
  if (failure.status === 401) emit('unauthenticated')
  else if (failure.code === 'session_changed') emit('session-changed')
  else if (failure.code === 'project_not_found') emit('unavailable')
  else return false
  return true
}

async function load() {
  loading.value = true
  loadError.value = ''
  try {
    fields.value = await listProjectTaskFields(props.projectId)
  } catch (failure) {
    if (!handleSession(failure)) loadError.value = 'Не удалось загрузить поля задач.'
  } finally {
    loading.value = false
  }
}

async function begin(field: 'new' | TaskFieldDefinition, event: MouseEvent) {
  sourceButton.value = field === 'new' ? null : event.currentTarget as HTMLButtonElement
  editing.value = field
  name.value = field === 'new' ? '' : field.name
  type.value = field === 'new' ? 'text' : field.type
  options.value = field === 'new' ? [{ label: '' }] : (field.options ?? [])
    .filter(option => !option.retired).map(({ id, label }) => ({ id, label }))
  saveError.value = ''
  notice.value = ''
  await nextTick()
  nameInput.value?.focus()
}

async function end() {
  editing.value = false
  saveError.value = ''
  await nextTick()
  const button = sourceButton.value ?? addButton.value
  button?.focus()
}

async function save() {
  const action = editing.value
  const nextName = name.value.trim()
  if (!action || saving.value || !nextName || !validOptions.value) return
  const choices = type.value === 'choice' ? options.value : undefined
  saving.value = true
  saveError.value = ''
  try {
    if (action === 'new') {
      fields.value.push(await createProjectTaskField(props.projectId, nextName, type.value, props.accountId, choices))
      notice.value = 'Поле добавлено.'
    } else {
      const updated = await renameProjectTaskField(props.projectId, action.key, nextName, props.accountId, choices)
      fields.value = fields.value.map(field => field.key === updated.key ? updated : field)
      notice.value = 'Поле сохранено.'
    }
  } catch (failure) {
    if (!handleSession(failure)) {
      saveError.value = failure instanceof ProjectRequestError && failure.status === 422
        ? 'Проверьте название и тип поля.'
        : 'Не удалось сохранить поле. Попробуйте ещё раз.'
    }
    return
  } finally {
    saving.value = false
  }
  await end()
}

onMounted(load)
</script>

<template>
  <section class="surface project-fields" aria-labelledby="project-task-fields-title">
    <header class="project-field-heading">
      <h3 id="project-task-fields-title">Поля задач</h3>
      <button v-if="!readOnly && !editing && !loading && !loadError" ref="addButton" type="button" class="button button-primary"
        @click="begin('new', $event)">+ Добавить поле</button>
      <p>Поля доступны во всех задачах проекта.</p>
    </header>
    <p v-if="loading" class="field-state" role="status">Загружаем поля…</p>
    <div v-else-if="loadError" class="field-state">
      <p class="message" role="alert">{{ loadError }}</p>
      <button type="button" class="button" @click="load">Повторить</button>
    </div>
    <template v-else>
      <div v-if="fields.length" class="field-table" role="table" aria-label="Поля проекта">
        <div class="field-table-head field-definition" role="row">
          <span role="columnheader">Название</span>
          <span role="columnheader">Тип</span>
          <span role="columnheader">Ключ CLI</span>
          <span role="columnheader" aria-label="Действия"></span>
        </div>
        <div v-for="field in fields" :key="field.key" class="field-definition field-record"
          :class="{ 'field-selected': editing && editing !== 'new' && editing.key === field.key }" role="row">
          <strong class="field-name" role="cell">{{ field.name }}</strong>
          <span class="field-type" role="cell">{{ typeLabels[field.type] }}</span>
          <span class="field-key" role="cell"><span class="mobile-key-label">Ключ CLI</span> <code>{{ field.key }}</code></span>
          <span class="field-action" role="cell">
            <button v-if="!readOnly" type="button" class="button" :disabled="saving"
              :aria-label="(field.type === 'choice' ? 'Настроить: ' : 'Переименовать: ') + field.name"
              @click="begin(field, $event)">{{ field.type === 'choice' ? 'Настроить' : 'Переименовать' }}</button>
          </span>
        </div>
      </div>
      <p v-else-if="!editing" class="field-state">Пользовательских полей пока нет.</p>
      <form v-if="editing" class="form-stack field-form" aria-labelledby="field-form-title" @submit.prevent="save">
        <h4 id="field-form-title">{{ editing === 'new' ? 'Новое поле' : type === 'choice' ? 'Настроить варианты' : 'Переименовать поле' }}</h4>
        <label>Название <input ref="nameInput" v-model="name" name="name" required :disabled="saving"></label>
        <label v-if="editing === 'new'">Тип
          <select v-model="type" :disabled="saving">
            <option v-for="(label, option) in typeLabels" :key="option" :value="option">{{ label }}</option>
          </select>
        </label>
        <p v-else class="field-key">Ключ CLI <code>{{ editing.key }}</code> · {{ typeLabels[type] }}</p>
        <fieldset v-if="type === 'choice'" :disabled="saving">
          <legend>Варианты</legend>
          <div v-for="(option, index) in options" :key="option.id ?? index" class="choice-option">
            <input v-model="option.label" :aria-label="'Вариант ' + (index + 1)" required maxlength="255">
            <button type="button" class="icon-button" :aria-label="'Убрать вариант ' + (index + 1)"
              :disabled="options.length === 1" @click="options.splice(index, 1)">×</button>
          </div>
          <button type="button" class="button" :disabled="options.length >= 40" @click="options.push({ label: '' })">+ Добавить вариант</button>
        </fieldset>
        <div class="form-actions">
          <button type="button" class="button" :disabled="saving" @click="end">Отмена</button>
          <button type="submit" class="button button-primary" :disabled="saving || !name.trim() || !validOptions">
            {{ editing === 'new' ? 'Создать' : 'Сохранить' }}
          </button>
        </div>
        <p v-if="saveError" class="message" role="alert">{{ saveError }}</p>
      </form>
      <p v-if="notice" class="field-state" role="status">{{ notice }}</p>
    </template>
  </section>
</template>

<style scoped>
.project-fields {
  --settings-gutter: clamp(1rem, 3vw, 1.5rem);
  max-width: 55.625rem;
  min-width: 0;
  padding-bottom: 1.15rem;
}

.project-field-heading {
  display: grid;
  grid-template-columns: minmax(0, 1fr) auto;
  align-items: center;
  gap: 0.6rem 0.5rem;
  padding: 1rem var(--settings-gutter) 1.25rem;
}

h3 { margin: 0; font-size: 1.25rem; }
h4 { margin: 0; font-size: 1rem; }
.project-field-heading p { grid-column: 1 / -1; margin: 0; color: var(--color-muted); font-size: 0.875rem; }
.field-state { margin: 0.85rem var(--settings-gutter) 0; color: var(--color-muted); }

.field-definition {
  display: grid;
  grid-template-columns: minmax(0, 1fr) minmax(4rem, 0.45fr) minmax(5rem, 0.8fr) 8.25rem;
  align-items: center;
  gap: 0.5rem 1rem;
  padding: 0.7rem var(--settings-gutter);
}
.field-table-head { background: var(--color-column); color: var(--color-muted); font-size: 0.82rem; font-weight: 600; }
.field-record { border-top: 1px solid var(--color-border); }
.field-selected { background: var(--color-background); }
.field-name, .field-key { overflow-wrap: anywhere; }
.field-type, .field-key { color: var(--color-muted); font-size: 0.875rem; }
.field-key code { padding: 0.22rem 0.45rem; border-radius: 0.3rem; background: var(--color-selected); color: var(--color-accent); }
.mobile-key-label { display: none; }

.field-form {
  margin: 0 var(--settings-gutter);
  padding: 0.85rem;
  border: 1px solid var(--color-border);
  border-radius: 0.6rem;
  background: var(--color-background);
}
.field-form label { max-width: 22.5rem; }
.field-form fieldset { margin: 0; padding: 0; border: 0; }
.field-form legend { margin-bottom: 0.4rem; color: var(--color-muted); font-size: 0.875rem; }
.choice-option { display: flex; align-items: center; gap: .35rem; max-width: 26rem; margin-block-end: .35rem; }
.choice-option input { min-width: 0; flex: 1; }
.field-form .form-actions { justify-content: flex-end; }

@media (max-width: 46rem) {
  .field-table-head {
    position: absolute;
    width: 1px;
    height: 1px;
    padding: 0;
    overflow: hidden;
    clip-path: inset(50%);
  }
  .field-record {
    grid-template-columns: auto minmax(0, 1fr) auto;
    grid-template-areas: 'name name action' 'type key action';
    column-gap: 0.5rem;
  }
  .field-name { grid-area: name; }
  .field-type { grid-area: type; font-size: 0.75rem; }
  .field-key { grid-area: key; font-size: 0.75rem; }
  .field-action { grid-area: action; }
  .mobile-key-label { display: inline; }
  .project-field-heading .button, .field-action .button { padding-inline: 0.6rem; font-size: 0.78rem; }
}
</style>
