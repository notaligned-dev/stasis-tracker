<script setup lang="ts">
import { computed, nextTick, ref, useId, useTemplateRef, watch } from 'vue'
import { durationPresets, formatDuration, inspectDuration, maxDurationMinutes, minuteAlternative } from './taskDuration'

const props = defineProps<{
  fieldName: string; value: string | null; draftValue?: string | null; triggerId?: string; disabled?: boolean
  persist: (value: string | null) => Promise<boolean>; advance?: () => void
}>()
const id = useId()
const trigger = useTemplateRef('trigger')
const input = useTemplateRef('input')
const editor = useTemplateRef('editor')
const opened = ref(false)
const draft = ref('')
const error = ref('')
const busy = ref(false)
const parsed = computed(() => inspectDuration(draft.value))
const minutes = computed(() => parsed.value.minutes)
const alternative = computed(() => minuteAlternative(draft.value))
const limitLabel = formatDuration(maxDurationMinutes)
const rangeError = computed(() => {
  if (parsed.value.overLimit === 'hours') return 'Слишком много часов. Предел — ' + limitLabel + '.'
  if (parsed.value.overLimit === 'duration') return 'Длительность превышает предел ' + limitLabel + '.'
  return ''
})
const message = computed(() => rangeError.value || error.value)
const saveLabel = computed(() => minutes.value !== null && alternative.value !== null
  ? 'Сохранить ' + formatDuration(minutes.value)
  : 'Сохранить')
const visibleValue = computed(() => props.value === null ? '+ Оценить' : formatDuration(Number(props.value)))

async function open() {
  if (props.disabled || opened.value) return
  draft.value = props.draftValue === undefined
    ? (props.value === null ? '' : formatDuration(Number(props.value)))
    : props.draftValue ?? ''
  error.value = ''
  opened.value = true
  await nextTick()
  input.value?.focus({ preventScroll: true })
  input.value?.select()
}

function position() {
  if (editor.value && trigger.value) {
    const rect = trigger.value.getBoundingClientRect()
    const width = editor.value.offsetWidth
    const maxLeft = document.documentElement.clientWidth - width - 12
    const left = window.innerWidth <= 600 ? (window.innerWidth - width) / 2 : rect.right - width
    editor.value.style.left = Math.max(12, Math.min(left, maxLeft)) + 'px'
    const height = editor.value.offsetHeight
    const fitsBelow = rect.bottom + height + 8 < window.innerHeight
    editor.value.style.top = (fitsBelow ? rect.bottom + 5 : Math.max(8, rect.top - height - 5)) + 'px'
  }
}

watch([opened, draft, error], position, { flush: 'post' })
watch(() => props.draftValue, (value, previous) => {
  if (value === undefined && previous !== undefined) error.value = ''
})
watch(opened, (isOpen, _, onCleanup) => {
  if (!isOpen) return
  window.addEventListener('resize', position)
  window.addEventListener('scroll', position, true)
  onCleanup(() => {
    window.removeEventListener('resize', position)
    window.removeEventListener('scroll', position, true)
  })
})

async function close() {
  if (busy.value) return
  opened.value = false
  await nextTick()
  trigger.value?.focus({ preventScroll: true })
}

async function save(value: number | null, move = false, clearing = false) {
  if (busy.value) return
  if (value === null && !clearing) {
    if (rangeError.value) return
    if (move && !draft.value.trim() && props.value === null) {
      await close()
      props.advance?.()
      return
    }
    error.value = 'Введите длительность, например 1 ч 30 мин.'
    return
  }
  const advance = move ? props.advance : undefined
  error.value = ''
  busy.value = true
  const accepted = (props.draftValue === undefined && String(value) === props.value)
    || await props.persist(value === null ? null : value + 'м')
  busy.value = false
  if (!accepted) {
    error.value = 'Не удалось сохранить оценку. Повторите попытку.'
    return
  }
  await close()
  advance?.()
}

function keydown(event: KeyboardEvent) {
  if (event.key === 'Escape') {
    event.stopPropagation()
    event.preventDefault()
    void close()
  }
  if (event.key === 'Tab' && !event.shiftKey && props.advance && event.target === input.value) {
    event.preventDefault()
    void save(minutes.value, true)
  }
}
</script>

<template>
  <div class="duration-control" @click.stop>
    <button ref="trigger" :id="triggerId" type="button" class="button duration-trigger"
      :class="{ 'unestimated': value === null }" :disabled="disabled" :aria-expanded="opened" :aria-controls="id"
      :aria-label="fieldName + ': ' + visibleValue" @click="opened ? close() : open()"
      @keydown.down.prevent="open">{{ visibleValue }}</button>
    <Teleport to="body">
      <form v-if="opened" :id="id" ref="editor" class="surface duration-editor" :aria-label="fieldName"
        @submit.prevent="save(minutes)" @keydown="keydown" @click.stop>
        <header><strong>{{ fieldName }}</strong><button type="button" class="icon-button" aria-label="Закрыть" :disabled="busy" @click="close">×</button></header>
        <input ref="input" v-model="draft" type="text" :aria-label="fieldName"
          :aria-describedby="id + '-hint' + (message ? ' ' + id + '-error' : '')" :aria-invalid="message ? true : undefined"
          placeholder="Например, 1ч 30м" autocomplete="off" :readonly="busy" @input="error = ''">
        <small :id="id + '-hint'">Без единицы измерения — часы</small>
        <output v-if="minutes !== null" aria-live="polite">{{ formatDuration(minutes) }}</output>
        <p v-if="message" :id="id + '-error'" class="message duration-error" role="alert">{{ message }}</p>
        <button v-if="alternative !== null" type="button" class="duration-link" :disabled="busy"
          @click="save(alternative)">Выбрать {{ alternative }} мин ({{ formatDuration(alternative) }})</button>
        <div class="duration-presets">
          <button v-for="preset in durationPresets" :key="preset" type="button" class="button"
            :disabled="busy" @click="save(preset)">{{ formatDuration(preset) }}</button>
        </div>
        <footer>
          <button v-if="value !== null || draftValue != null" type="button" class="duration-link" :disabled="busy" @click="save(null, false, true)">Очистить</button>
          <button type="submit" class="button button-primary" :disabled="busy || !draft.trim() || !!rangeError">{{ saveLabel }}</button>
        </footer>
        <small v-if="advance" class="duration-keys">Enter — сохранить · Tab — следующая · Esc — отмена</small>
      </form>
    </Teleport>
  </div>
</template>

<style scoped>
.duration-control { min-width: 0; }
.duration-trigger { justify-content: flex-start; min-height: 2.2rem; }
.unestimated { color: var(--color-accent); }
.duration-editor {
  position: fixed; z-index: 20; left: .75rem; top: .75rem;
  display: grid; width: min(20rem, calc(100vw - 1.5rem)); gap: .45rem; padding: .8rem;
  max-height: calc(100dvh - 1rem); overflow: auto; box-shadow: var(--shadow-overlay, 0 8px 26px #0004);
}
.duration-editor header, .duration-editor footer { display: flex; align-items: center; justify-content: space-between; gap: .4rem; }
.duration-editor footer { margin-block-start: .25rem; }
.duration-editor [type=submit] { margin-inline-start: auto; }
.duration-editor input {
  min-width: 0; width: 100%; min-height: 2.4rem; border-radius: .45rem;
  padding: .35rem .65rem; border: 1px solid var(--color-field-border);
  background: var(--color-surface); color: var(--color-text); font: inherit;
}
.duration-editor input:focus { outline: 1px solid var(--color-accent); outline-offset: 0; }
.duration-editor small { color: var(--color-muted); font-size: .75rem; }
.duration-editor output { font-weight: 700; font-size: 1.15rem; }
.duration-error { margin: 0; font-size: .85rem; }
.duration-presets { display: flex; flex-wrap: wrap; gap: .25rem; }
.duration-presets .button { min-height: 2rem; padding: .2rem .48rem; font-size: .75rem; white-space: nowrap; }
.duration-link { border: 0; background: none; padding: .15rem 0; color: var(--color-accent); font: inherit; text-align: start; cursor: pointer; justify-self: start; }
@media (max-width: 600px) {
  .duration-keys { display: none; }
  .duration-presets .button { min-height: 2.5rem; }
}
</style>
