<script setup lang="ts">
import type { TaskField } from './projectApi'
import { fieldDisplayValue } from './taskFieldDisplay'

defineProps<{ fields: TaskField[] }>()
</script>

<template>
  <dl v-if="fields.length" class="field-preview" aria-label="Поля задачи">
    <div v-for="field in fields" :key="field.key">
      <dt>{{ field.name }}</dt>
      <dd>{{ fieldDisplayValue(field) }}</dd>
    </div>
  </dl>
</template>

<style scoped>
.field-preview {
  display: flex;
  flex-flow: var(--field-preview-flow, row wrap);
  gap: 0.15rem 1rem;
  min-width: 0;
  margin: 0;
  font-size: 0.8125rem;
}

.field-preview > div {
  display: grid;
  grid-template-columns: var(--field-preview-columns, minmax(0, auto) minmax(0, 1fr));
  gap: 0.45rem;
  max-width: 100%;
  overflow-wrap: anywhere;
}

.field-preview dt { color: var(--color-muted); }
.field-preview dd { margin: 0; font-weight: 600; }
</style>
