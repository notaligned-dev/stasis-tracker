<script setup lang="ts">
import { computed, nextTick, ref, useId, useTemplateRef } from 'vue'
import { deleteProjectSection, ProjectRequestError, renameProjectSection, type ProjectSection } from './projectApi'

const props = defineProps<{ sectionId: number; sectionName: string; accountId: number; nameLimit: number }>()
const emit = defineEmits<{
  renamed: [section: ProjectSection]; removed: []; unauthenticated: []; 'session-changed': []
}>()
const menu = useTemplateRef('menu')
const trigger = useTemplateRef('trigger')
const dialog = useTemplateRef('dialog')
const titleId = useId()
const action = ref<'rename' | 'delete'>()
const name = ref('')
const error = ref('')
const pending = ref(false)
const nameLength = computed(() => Array.from(name.value.trim()).length)
const canSubmit = computed(() => !pending.value && (action.value === 'delete'
  || (nameLength.value > 0 && nameLength.value <= props.nameLimit && name.value.trim() !== props.sectionName)))

function closeMenu() {
  if (menu.value) menu.value.open = false
}

function leaveMenu(event: FocusEvent) {
  if (!(event.relatedTarget instanceof Node && menu.value?.contains(event.relatedTarget))) closeMenu()
}

function escapeMenu(event: KeyboardEvent) {
  if (!menu.value?.open) return
  event.stopPropagation()
  closeMenu()
  trigger.value?.focus()
}

async function openDialog(mode: 'rename' | 'delete') {
  closeMenu()
  name.value = props.sectionName
  error.value = ''
  action.value = mode
  await nextTick()
  dialog.value?.showModal()
}

function closeDialog(restoreFocus = true) {
  dialog.value?.close()
  action.value = undefined
  if (restoreFocus) trigger.value?.focus()
}

async function submit() {
  if (!action.value || !canSubmit.value) return
  pending.value = true
  error.value = ''
  try {
    if (action.value === 'rename') {
      const section = await renameProjectSection(props.sectionId, name.value.trim(), props.accountId)
      closeDialog()
      emit('renamed', section)
    } else {
      await deleteProjectSection(props.sectionId, props.accountId)
      closeDialog(false)
      emit('removed')
    }
  } catch (failure) {
    const requestError = failure instanceof ProjectRequestError ? failure : undefined
    if (requestError?.code === 'session_changed') emit('session-changed')
    else if (requestError?.status === 401) emit('unauthenticated')
    else if (requestError?.code === 'project_section_name_taken') error.value = 'У вас уже есть раздел с таким названием.'
    else if (requestError?.code === 'invalid_project_section') error.value = 'Проверьте название раздела.'
    else if (requestError?.status === 404) error.value = 'Раздел недоступен. Обновите страницу.'
    else error.value = 'Не удалось сохранить изменение. Попробуйте ещё раз.'
  } finally {
    pending.value = false
  }
}
</script>

<template>
  <details ref="menu" class="section-menu" @focusout="leaveMenu" @keydown.esc="escapeMenu">
    <summary ref="trigger" class="icon-button" :aria-label="'Действия раздела «' + sectionName + '»'">⋯</summary>
    <div class="section-actions">
      <button type="button" @click="openDialog('rename')">Переименовать…</button>
      <button class="delete-action" type="button" @click="openDialog('delete')">Удалить…</button>
    </div>
  </details>
  <dialog v-if="action" ref="dialog" class="surface section-dialog" :aria-labelledby="titleId"
    @cancel.prevent="!pending && closeDialog()">
    <h2 :id="titleId">{{ action === 'rename' ? 'Переименовать раздел' : 'Удалить раздел?' }}</h2>
    <form class="form-stack" @submit.prevent="submit">
      <template v-if="action === 'rename'">
        <label>
          Название раздела
          <input v-model="name" name="sectionName" autofocus required :disabled="pending">
        </label>
        <p v-if="nameLength > nameLimit" role="alert">Название должно содержать не более {{ nameLimit }} символов.</p>
      </template>
      <template v-else>
        <p class="section-name">«{{ sectionName }}»</p>
        <p>Проекты из этого раздела будут доступны в группе «Без раздела».</p>
      </template>
      <p v-if="error" class="message" role="alert">{{ error }}</p>
      <div class="form-actions">
        <button class="button" type="button" :autofocus="action === 'delete'" :disabled="pending" @click="closeDialog()">Отмена</button>
        <button class="button" :class="action === 'delete' ? 'button-danger' : 'button-primary'" type="submit"
          :disabled="!canSubmit">{{ pending ? 'Сохранение…' : action === 'rename' ? 'Сохранить' : 'Удалить раздел' }}</button>
      </div>
    </form>
  </dialog>
</template>

<style scoped>
.section-menu { position: relative; flex: none; }
.section-menu summary { list-style: none; cursor: pointer; min-width: 2rem; min-height: 2rem; }
.section-menu summary::-webkit-details-marker { display: none; }
.section-actions {
  position: absolute;
  z-index: 3;
  inset-inline-end: 0;
  display: grid;
  width: max-content;
  padding: .18rem;
  border: 1px solid var(--color-border);
  border-radius: .5rem;
  background: var(--color-surface);
  box-shadow: var(--shadow-menu);
}
.section-actions button {
  padding: .5rem .65rem;
  border: 0;
  border-radius: .35rem;
  background: transparent;
  color: var(--color-text);
  font: inherit;
  text-align: start;
  cursor: pointer;
}
.section-actions button:hover { background: var(--color-hover); }
.section-actions .delete-action { color: var(--color-danger); }
.section-dialog {
  width: min(30rem, calc(100vw - 1.5rem));
  max-height: calc(100dvh - 1.5rem);
  padding: 1rem;
  overflow: auto;
  overflow-wrap: anywhere;
  color: var(--color-text);
}
.section-dialog::backdrop { background: rgb(10 16 24 / 58%); }
.section-dialog h2 { margin: 0 0 1rem; font-size: 1.25rem; }
.section-dialog p { margin: 0; }
.section-name { font-weight: 700; }
.form-actions { justify-content: flex-end; flex-wrap: wrap; }
</style>
