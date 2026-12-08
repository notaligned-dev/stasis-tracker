<script setup lang="ts">
import { ref } from 'vue'

const props = defineProps<{ taskId: number; compact?: boolean }>()
const feedback = ref('')
const manualCopy = ref('')

async function copy(value: string, confirmation: string) {
  manualCopy.value = ''
  feedback.value = ''
  try {
    await navigator.clipboard.writeText(value)
    feedback.value = confirmation
  } catch {
    manualCopy.value = value
    feedback.value = 'Скопируйте текст вручную.'
  }
}

function copyLink() {
  void copy(new URL('/tasks/' + props.taskId, window.location.origin).href, 'Ссылка скопирована.')
}

function copyAgentCommand() {
  const command = `php cli/stasis tasks:show ${props.taskId} --json`
  void copy(`ID задачи: ${props.taskId}\n${command}`, 'Данные для ИИ скопированы.')
}

function selectText(event: FocusEvent) {
  (event.currentTarget as HTMLTextAreaElement).select()
}
</script>

<template>
  <div class="task-copy-actions" :class="{ compact }">
    <button class="button" type="button" @click="copyLink">Скопировать ссылку</button>
    <button class="button" type="button" @click="copyAgentCommand">Скопировать для ИИ</button>
    <p v-show="feedback" class="copy-feedback" role="status">{{ feedback }}</p>
    <textarea v-if="manualCopy" class="copy-field" rows="2" aria-label="Текст для копирования"
      readonly :value="manualCopy" @focus="selectText" />
  </div>
</template>

<style scoped>
.task-copy-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 0.5rem;
}

.copy-feedback, .copy-field {
  flex-basis: 100%;
}

.copy-feedback {
  margin: 0;
  color: var(--color-muted);
  font-size: 0.875rem;
}

@media (max-width: 28rem) {
  .task-copy-actions:not(.compact) > .button {
    flex-basis: 100%;
  }

  .compact > .button {
    min-height: 2.25rem;
  }
}
</style>
