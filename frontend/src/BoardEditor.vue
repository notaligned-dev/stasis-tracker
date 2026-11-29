<script setup lang="ts">
import { computed, ref } from 'vue'
import type { ProjectFields } from './projectApi'

const props = defineProps<{
  title: string
  submitLabel: string
  initial?: Partial<ProjectFields>
  task?: boolean
  pending: boolean
  error: string
}>()
const emit = defineEmits<{ submit: [fields: Partial<ProjectFields>]; cancel: [] }>()
const name = ref(props.initial?.name ?? '')
const description = ref(props.initial?.description ?? '')
const nameLimit = 255
const changes = computed(() => {
  const fields: Partial<ProjectFields> = {}
  const nextName = name.value === props.initial?.name ? name.value : name.value.trim()
  if (nextName !== props.initial?.name) fields.name = nextName
  if (props.task && description.value !== (props.initial?.description ?? '')) fields.description = description.value
  return fields
})
const nameLength = computed(() => Array.from(name.value.trim()).length)
const canSubmit = computed(() => !props.pending && nameLength.value > 0 && nameLength.value <= nameLimit
  && Object.keys(changes.value).length > 0)
</script>

<template>
  <form :aria-label="title" @submit.prevent="canSubmit && emit('submit', changes)">
    <label>
      {{ task ? 'Название задачи' : 'Название колонки' }}
      <input v-model="name" :disabled="pending" required>
    </label>
    <p v-if="nameLength > nameLimit" role="alert">Название должно содержать не более {{ nameLimit }} символов.</p>
    <label v-if="task">
      Описание задачи
      <textarea v-model="description" :disabled="pending" rows="3" />
    </label>
    <div class="actions">
      <button type="submit" :disabled="!canSubmit">{{ submitLabel }}</button>
      <button type="button" :disabled="pending" @click="emit('cancel')">Отмена</button>
    </div>
    <p v-if="error" role="alert">{{ error }}</p>
  </form>
</template>

<style scoped>
label {
  display: grid;
  gap: 0.25rem;
}

.actions {
  display: flex;
  flex-wrap: wrap;
  gap: 0.5rem;
}

form p {
  margin: 0;
}
</style>
