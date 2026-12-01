<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import type { ProjectFields } from './projectApi'

const props = defineProps<{
  title: string
  submitLabel: string
  initial?: Partial<ProjectFields>
  draft?: Partial<ProjectFields>
  task?: boolean
  pane?: boolean
  pending: boolean
  error: string
}>()
const emit = defineEmits<{ submit: [fields: Partial<ProjectFields>]; draft: [fields: Partial<ProjectFields>]; cancel: [] }>()
const initialName = props.initial?.name
const initialDescription = props.initial?.description ?? ''
const name = ref(props.draft?.name ?? initialName ?? '')
const nameInput = ref<HTMLInputElement | null>(null)
const description = ref(props.draft?.description ?? initialDescription)
const nameLimit = 255
const draftFields = computed(() => {
  const fields: Partial<ProjectFields> = {}
  if (name.value !== initialName) fields.name = name.value
  if (props.task && description.value !== initialDescription) fields.description = description.value
  return fields
})
const changes = computed(() => {
  const fields: Partial<ProjectFields> = {}
  const nextName = draftFields.value.name?.trim()
  if (nextName !== undefined && nextName !== initialName) fields.name = nextName
  if (draftFields.value.description !== undefined) fields.description = draftFields.value.description
  return fields
})
const nameLength = computed(() => Array.from(name.value.trim()).length)
const canSubmit = computed(() => !props.pending && nameLength.value > 0 && nameLength.value <= nameLimit
  && Object.keys(changes.value).length > 0)

onMounted(() => nameInput.value?.focus())

watch(draftFields, (fields) => emit('draft', fields), { flush: 'sync' })
</script>

<template>
  <form class="form-stack" :class="{ 'pane-editor': pane }" :aria-label="title" @submit.prevent="canSubmit && emit('submit', changes)">
    <div class="form-stack editor-fields">
      <label>
        {{ task ? 'Название задачи' : 'Название колонки' }}
        <input ref="nameInput" v-model="name" :disabled="pending" required>
      </label>
      <p v-if="nameLength > nameLimit" class="message" role="alert">Название должно содержать не более {{ nameLimit }} символов.</p>
      <label v-if="task">
        Описание задачи
        <textarea v-model="description" :disabled="pending" :rows="initial ? 7 : 3" />
      </label>
    </div>
    <p v-if="error" class="message" role="alert">{{ error }}</p>
    <div class="form-actions">
      <button class="button button-primary" type="submit" :disabled="!canSubmit">{{ pending ? 'Сохранение…' : submitLabel }}</button>
      <button class="button" type="button" :disabled="pending" @click="emit('cancel')">Отмена</button>
    </div>
  </form>
</template>

<style scoped>
.pane-editor {
  grid-template-rows: minmax(0, 1fr) auto auto;
  min-height: 0;
  gap: 0;
}

.pane-editor .editor-fields {
  align-content: start;
  padding: var(--panel-gutter);
  overflow: auto;
  overscroll-behavior: contain;
}

.pane-editor .form-actions {
  padding: 0.75rem var(--panel-gutter);
  border-top: 1px solid var(--color-border);
}

.pane-editor > .message {
  margin: 0 var(--panel-gutter) 0.5rem;
}
</style>
