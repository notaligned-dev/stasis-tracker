<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import type { BoardSection, BoardTask } from './projectApi'

const props = defineProps<{ task: BoardTask; sections: BoardSection[]; pending: boolean }>()
const emit = defineEmits<{ submit: [sectionId: number, beforeTaskId: number | null]; cancel: [] }>()
const sectionId = ref(props.task.sectionId)
const beforeTaskId = ref<number | null>(null)
const sectionSelect = ref<HTMLSelectElement | null>(null)
const neighbors = computed(() => props.sections.find(({ id }) => id === sectionId.value)?.tasks
  .filter(({ id }) => id !== props.task.id) ?? [])

onMounted(() => sectionSelect.value?.focus())
</script>

<template>
  <form aria-label="Перемещение задачи" @submit.prevent="emit('submit', sectionId, beforeTaskId)">
    <label>
      Колонка
      <select ref="sectionSelect" v-model="sectionId" name="sectionId" :disabled="pending" @change="beforeTaskId = null">
        <option v-for="section in sections" :key="section.id" :value="section.id">{{ section.name }} (ID {{ section.id }})</option>
      </select>
    </label>
    <label>
      Позиция
      <select v-model="beforeTaskId" name="beforeTaskId" :disabled="pending">
        <option :value="null">В конец колонки</option>
        <option v-for="neighbor in neighbors" :key="neighbor.id" :value="neighbor.id">
          Перед «{{ neighbor.name }}» (ID {{ neighbor.id }})
        </option>
      </select>
    </label>
    <div class="actions">
      <button type="submit" :disabled="pending">Переместить</button>
      <button type="button" :disabled="pending" @click="emit('cancel')">Отмена</button>
    </div>
  </form>
</template>

<style scoped>
label {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 0.25rem;
}

select {
  padding: 0.5rem;
  font: inherit;
}

.actions {
  display: flex;
  flex-wrap: wrap;
  gap: 0.5rem;
}
</style>
