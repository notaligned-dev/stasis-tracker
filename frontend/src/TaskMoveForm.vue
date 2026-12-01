<script setup lang="ts">
import { computed, ref } from 'vue'
import type { BoardSection, BoardTask } from './projectApi'

const props = defineProps<{ task: BoardTask; sections: BoardSection[]; pending: boolean }>()
const emit = defineEmits<{ submit: [sectionId: number, beforeTaskId: number | null]; cancel: [] }>()
const sectionId = ref(props.task.sectionId)
const beforeTaskId = ref<number | null>(null)
const neighbors = computed(() => props.sections.find(({ id }) => id === sectionId.value)?.tasks
  .filter(({ id }) => id !== props.task.id) ?? [])
</script>

<template>
  <form class="form-stack" aria-label="Перемещение задачи" @submit.prevent="emit('submit', sectionId, beforeTaskId)">
    <label>
      Колонка
      <select v-model="sectionId" name="sectionId" :disabled="pending" data-panel-focus @change="beforeTaskId = null">
        <option v-for="section in sections" :key="section.id" :value="section.id">{{ section.name }} (ID {{ section.id }})</option>
      </select>
    </label>
    <label>
      Позиция
      <select v-model="beforeTaskId" name="beforeTaskId" :disabled="pending">
        <option :value="null">В конец колонки</option>
        <option v-for="neighbor in neighbors" :key="neighbor.id" :value="neighbor.id">
          Перед «{{ neighbor.name }}» ({{ neighbor.key ?? 'ID ' + neighbor.id }})
        </option>
      </select>
    </label>
    <div class="form-actions">
      <button class="button button-primary" type="submit" :disabled="pending">{{ pending ? 'Перемещение…' : 'Переместить' }}</button>
      <button class="button" type="button" :disabled="pending" @click="emit('cancel')">Отмена</button>
    </div>
  </form>
</template>
