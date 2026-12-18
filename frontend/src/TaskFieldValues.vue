<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, useId, watch } from 'vue'
import { listTaskFields, ProjectRequestError, type TaskField } from './projectApi'
import { fieldDisplayValue } from './taskFieldDisplay'
import type { TaskFieldWrite } from './taskFieldWrites'
import DurationFieldEditor from './DurationFieldEditor.vue'
import MemberFieldEditor from './MemberFieldEditor.vue'

const props = defineProps<{ taskId: number; initial?: TaskField[]; write?: TaskFieldWrite; readOnly?: boolean
  persist?: (taskId: number, field: TaskField, value: string | null) => Promise<boolean> }>()
const emit = defineEmits<{
  values: [taskId: number, fields: TaskField[]]
  save: [taskId: number, field: TaskField, value: string | null]
  unauthenticated: []
}>()
const id = useId()
const fields = ref<TaskField[]>([])
const drafts = ref<Record<string, string>>({})
const loading = ref(false)
const pending = computed(() => loading.value || props.write?.pending === true)
const failed = computed(() => props.write?.pending === false ? props.write : undefined)
const message = ref('')
const loadError = ref('')
const controller = new AbortController()

function show(values: TaskField[]) {
  fields.value = values
  drafts.value = Object.fromEntries(values.map(field => [field.key, field.type === 'number' ? fieldDisplayValue(field) : field.value ?? '']))
  const change = props.write?.change
  if (change) drafts.value[change.field.key] = change.value ?? ''
}

async function load() {
  loadError.value = ''
  loading.value = true
  try {
    const values = await listTaskFields(props.taskId, controller.signal)
    if (controller.signal.aborted) return
    show(values)
    emit('values', props.taskId, values)
  } catch (failure) {
    if (controller.signal.aborted) return
    if (failure instanceof ProjectRequestError && failure.status === 401) emit('unauthenticated')
    loadError.value = 'Не удалось загрузить поля задачи.'
  } finally {
    loading.value = false
  }
}

function save(field: TaskField, value: string | null) {
  if (props.readOnly || pending.value || (field.value === value && failed.value?.change.field.key !== field.key)) return
  emit('save', props.taskId, field, value)
}

function commit(field: TaskField, event: Event) {
  const input = event.target as HTMLInputElement | HTMLSelectElement
  if (input.validity.badInput) return
  save(field, input.value || null)
}

watch(() => props.initial, values => { if (values) show(values) }, { immediate: true })
watch(() => props.write, (write, previous) => {
  if (write) {
    drafts.value[write.change.field.key] = write.change.value ?? ''
    message.value = ''
  } else if (previous?.pending) {
    message.value = 'Значение поля «' + previous.change.field.name + '» сохранено.'
    if (!props.initial) void load()
  }
})
onMounted(() => { if (!props.initial) void load() })
onBeforeUnmount(() => controller.abort())
</script>

<template>
  <section class="task-field-values" :class="{ 'read-only-fields': readOnly }" :aria-labelledby="id" :aria-busy="pending">
    <h3 :id="id">Поля задачи</h3>
    <div v-for="field in fields" :key="field.key" class="task-field-row">
      <component :is="readOnly || field.unavailable ? 'span' : 'label'" class="task-field-label" :for="readOnly || field.unavailable ? undefined : id + '-' + field.key">
        {{ field.name }}
        <small v-if="fields.some(other => other.name === field.name && other.key !== field.key)">{{ field.key }}</small>
      </component>
      <span v-if="readOnly || field.unavailable" class="task-field-value">
        {{ fieldDisplayValue(field) || '—' }}
        <small v-if="field.formerMember">Больше не в проекте</small>
      </span>
      <DurationFieldEditor v-else-if="field.type === 'duration' && persist" :trigger-id="id + '-' + field.key"
        :field-name="field.name" :value="field.value" :disabled="pending" :persist="value => persist!(taskId, field, value)" />
      <div v-else class="task-field-control" :class="{ 'can-clear': field.value !== null, 'date-control': field.type === 'date',
        'choice-control': field.type === 'choice', 'member-control': field.type === 'member' }">
        <MemberFieldEditor v-if="field.type === 'member'" :trigger-id="id + '-' + field.key" :field="field"
          :disabled="pending" @select="save(field, $event)" />
        <select v-else-if="field.type === 'choice'" :id="id + '-' + field.key" :value="field.value ?? ''" :disabled="pending"
          @change="commit(field, $event)">
          <option value="">Не выбрано</option>
          <option v-for="option in field.options?.filter(option => !option.retired || option.id === field.value)"
            :key="option.id" :value="option.id" :disabled="option.retired">{{ option.label }}</option>
        </select>
        <input v-else :id="id + '-' + field.key" v-model="drafts[field.key]" :type="field.type === 'date' ? 'date' : 'text'" lang="ru"
          :inputmode="field.type === 'number' ? 'decimal' : undefined"
          :min="field.type === 'date' ? '0001-01-01' : undefined"
          :max="field.type === 'date' ? '9999-12-31' : undefined"
          :aria-disabled="pending" :readonly="pending" :placeholder="field.type === 'date' ? undefined : field.type === 'number' ? 'Введите число' : 'Введите значение'"
          @change="commit(field, $event)" @keydown.enter.prevent="($event.target as HTMLInputElement).blur()"
          @keydown.esc="($event.target as HTMLInputElement).blur()">
        <button v-if="field.value !== null" class="task-field-clear" type="button" :disabled="pending"
          :aria-label="'Очистить: ' + field.name" @mousedown.prevent @click="save(field, null)">×</button>
      </div>
    </div>
    <p v-if="loadError || failed" class="message" role="alert">{{ loadError || failed?.error }}</p>
    <button v-if="failed?.retryable" type="button" class="button" :disabled="pending"
      @click="save(failed.change.field, failed.change.value)">Повторить сохранение</button>
    <button v-if="loadError && !fields.length" type="button" class="button" @click="load">Повторить</button>
    <p v-if="!fields.length && pending" class="field-load" role="status">Загружаем поля…</p>
    <span v-if="message" class="field-status" role="status">{{ message }}</span>
  </section>
</template>

<style scoped>
.task-field-values {
  --field-label-size: minmax(0, 7rem);
  display: grid;
  gap: 0.55rem;
  margin-top: 1rem;
  padding-block: 0.75rem 0.25rem;
  border-top: 1px solid var(--color-border);
}
.task-field-values.read-only-fields { --field-label-size: minmax(0, 10rem); }

h3 { margin: 0 0 0.25rem; font-size: 1rem; }

.task-field-row {
  display: grid;
  grid-template-columns: var(--field-label-size) minmax(0, 1fr);
  align-items: center;
  gap: 0.55rem;
}

.task-field-label { color: var(--color-muted); font-weight: 600; font-size: 0.875rem; overflow-wrap: anywhere; }
.task-field-label small { display: block; font-weight: normal; }
.task-field-value { font-size: 0.875rem; font-weight: 600; white-space: pre-wrap; }

.task-field-control { position: relative; min-width: 0; width: min(100%, 17.5rem); }

.task-field-value small { display: block; color: var(--color-muted); font-weight: 400; }
.task-field-control select {
  width: 100%; min-height: 2.4rem; border: 1px solid var(--color-field-border);
  border-radius: .45rem; color: var(--color-text); background: var(--color-surface);
  font: inherit; font-size: .875rem; padding-inline: .65rem 2.25rem;
}
.task-field-control input {
  display: block;
  width: 100%;
  min-width: 0;
  min-height: 2.4rem;
  padding: 0.35rem 0.65rem;
  border: 1px solid var(--color-field-border);
  border-radius: 0.45rem;
  background: var(--color-surface);
  color: var(--color-text);
  font: inherit;
  font-size: 0.875rem;
}

input::placeholder { color: var(--color-muted); opacity: 1; }
.can-clear input { padding-inline-end: 2.35rem; }
.date-control.can-clear input { padding-inline-end: 0.65rem; }
.date-control.can-clear input::-webkit-datetime-edit { padding-inline-end: 1.75rem; }

.task-field-clear {
  position: absolute;
  inset: 0 0.12rem 0 auto;
  width: 2rem;
  border: 0;
  background: transparent;
  color: var(--color-muted);
  font: inherit;
  cursor: pointer;
}

.date-control .task-field-clear, .choice-control .task-field-clear { inset-inline-end: 1.35rem; }
.member-control .task-field-clear { inset: 0 1.35rem auto auto; min-height: 2.2rem; }
.task-field-clear:hover:not(:disabled) { color: var(--color-accent); }
.field-load { margin: 0; color: var(--color-muted); }
.field-status { position: absolute; width: 1px; height: 1px; clip-path: inset(50%); overflow: hidden; }

@media (max-width: 46rem) {
  .task-field-values { --field-label-size: minmax(0, 31%); }
  .task-field-values.read-only-fields { --field-label-size: minmax(0, 40%); }
  .task-field-control input, .task-field-control select { min-height: 2.65rem; }
}
</style>
