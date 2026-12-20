<script setup lang="ts">
import { computed, nextTick, ref, useId } from 'vue'
import { getProjectMembers, type ProjectMember, type TaskField } from './projectApi'

const props = defineProps<{ field: TaskField; disabled: boolean; triggerId: string }>()
const emit = defineEmits<{ select: [id: string, label: string] }>()
const id = useId()
const menu = ref(false)
const input = ref<HTMLInputElement | null>(null)
const trigger = ref<HTMLButtonElement | null>(null)
const query = ref('')
const items = ref<ProjectMember[]>([])
const loading = ref(false)
const failure = ref(false)
const filtered = computed(() => items.value.filter(member => member.login.toLowerCase().includes(query.value.trim().toLowerCase())))
const active = ref(0)

async function open() {
  if (menu.value) {
    close()
    return
  }
  if (!props.field.projectId) return
  menu.value = true
  query.value = ''
  active.value = 0
  failure.value = false
  loading.value = true
  items.value = []
  await nextTick()
  input.value?.focus()
  try {
    items.value = await getProjectMembers(String(props.field.projectId))
  } catch {
    failure.value = true
  } finally {
    loading.value = false
  }
}

function close() {
  menu.value = false
  trigger.value?.focus()
}

function select(member: ProjectMember) {
  emit('select', String(member.id), member.login)
  close()
}

function keydown(event: KeyboardEvent) {
  if (event.key === 'Escape') {
    event.stopPropagation()
    close()
  } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
    event.preventDefault()
    active.value = Math.max(0, Math.min(filtered.value.length - 1, active.value + (event.key === 'ArrowDown' ? 1 : -1)))
    document.getElementById(id + '-' + active.value)?.scrollIntoView({ block: 'nearest' })
  } else if (event.key === 'Enter' && filtered.value[active.value]) {
    event.preventDefault()
    select(filtered.value[active.value]!)
  }
}
</script>

<template>
  <div class="member-editor" @keydown="keydown">
    <button :id="triggerId" ref="trigger" type="button" class="button member-trigger" :disabled="disabled"
      :aria-expanded="menu" :aria-controls="id" @click="open">
      {{ field.label ?? (field.value === null ? 'Выберите участника' : 'Удалённый пользователь') }} <span aria-hidden="true">⌄</span>
    </button>
    <small v-if="field.formerMember">Больше не в проекте</small>
    <div v-if="menu" :id="id" class="member-menu surface">
      <input ref="input" v-model="query" type="search" role="combobox" aria-expanded="true" :aria-controls="id + '-options'"
        :aria-activedescendant="filtered[active] ? id + '-' + active : undefined"
        aria-label="Поиск участника" placeholder="Поиск по логину" @input="active = 0">
      <p v-if="loading" role="status">Загружаем участников…</p>
      <p v-else-if="failure" role="alert">Не удалось загрузить участников.</p>
      <p v-else-if="!filtered.length">Участники не найдены.</p>
      <ul :id="id + '-options'" role="listbox" aria-label="Участники проекта">
        <li v-for="(member,index) in filtered" :id="id + '-' + index" :key="member.id" role="option"
          :aria-selected="index === active" @mousedown.prevent @click="select(member)">{{ member.login }}</li>
      </ul>
    </div>
  </div>
</template>

<style scoped>
.member-editor { min-width: 0; }
.member-trigger { width: 100%; display: flex; justify-content: space-between; padding-inline-end: .65rem; gap: 2rem; }
.member-editor small { display: block; color: var(--color-muted); }
.member-menu { padding: .25rem; margin-block-start: .25rem; }
.member-menu input {
  width: 100%; min-width: 0; min-height: 2.3rem; padding: .35rem .6rem;
  border: 1px solid var(--color-field-border); border-radius: .4rem;
  background: var(--color-surface); color: var(--color-text); font: inherit;
}
.member-menu ul { padding: 0; margin: .25rem 0 0; list-style: none; max-height: 11rem; overflow: auto; }
.member-menu li { border-radius: .25rem; padding: .4rem .55rem; cursor: pointer; overflow-wrap: anywhere; }
.member-menu li:hover, .member-menu li[aria-selected=true] { background: var(--color-selected); color: var(--color-accent); }
</style>
