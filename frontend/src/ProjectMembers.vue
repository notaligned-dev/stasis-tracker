<script setup lang="ts">
import { ref } from 'vue'
import { addProjectMember, ProjectRequestError, removeProjectMember, type ProjectMember } from './projectApi'

const props = defineProps<{ projectId: string; accountId: number; initialMembers: ProjectMember[]; canManage: boolean }>()
const emit = defineEmits<{ unauthenticated: []; 'session-changed': []; unavailable: [] }>()

const members = ref([...props.initialMembers])
const login = ref('')
const pending = ref(false)
const error = ref('')
const errorMessages: Record<string, string> = {
  user_not_found: 'Пользователь с таким логином не найден.',
  project_owner: 'Владелец уже входит в состав проекта.',
  invalid_project_member: 'Проверьте логин пользователя.',
}

async function changeMembership(change: () => Promise<void>) {
  if (!props.canManage || pending.value) return

  error.value = ''
  pending.value = true
  try {
    await change()
  } catch (failure) {
    const requestError = failure instanceof ProjectRequestError ? failure : undefined
    if (requestError?.status === 401) {
      emit('unauthenticated')
    } else if (requestError?.code === 'session_changed') {
      emit('session-changed')
    } else if (requestError?.code === 'project_not_found') {
      emit('unavailable')
    } else {
      error.value = errorMessages[requestError?.code ?? ''] ?? 'Не удалось изменить состав проекта. Попробуйте ещё раз.'
    }
  } finally {
    pending.value = false
  }
}

function addMember() {
  const exactLogin = login.value.trim()
  if (exactLogin === '') return

  return changeMembership(async () => {
    const member = await addProjectMember(props.projectId, exactLogin, props.accountId)
    if (!members.value.some(({ id }) => id === member.id)) members.value.push(member)
    login.value = ''
  })
}

function removeMember(member: ProjectMember) {
  return changeMembership(async () => {
    const { id } = await removeProjectMember(props.projectId, member.id, props.accountId)
    members.value = members.value.filter((entry) => entry.id !== id)
  })
}

function initials(login: string) {
  return login.split(/[-_.]/).filter(Boolean).map((part) => Array.from(part)[0]).join('').slice(0, 2).toUpperCase()
}
</script>

<template>
  <section class="surface" aria-labelledby="project-members-heading">
    <h3 id="project-members-heading" class="surface-heading">Участники</h3>
    <ul class="member-list surface-content">
      <li v-for="member in members" :key="member.id">
        <span class="member-avatar" aria-hidden="true">{{ initials(member.login) }}</span>
        <span class="member-name"><strong>{{ member.login }}</strong><span> — {{ member.role === 'owner' ? 'владелец' : 'участник' }}</span></span>
        <button
          v-if="canManage && member.role === 'member'"
          class="button"
          type="button"
          :aria-label="'Удалить ' + member.login"
          :disabled="pending"
          @click="removeMember(member)"
        >Удалить</button>
      </li>
    </ul>

    <form v-if="canManage" class="form-stack surface-content member-form" @submit.prevent="addMember">
      <label>
        Логин пользователя
        <input v-model="login" name="member-login" placeholder="Например, board-reviewer" :disabled="pending" required>
      </label>
      <div class="form-actions">
        <button class="button button-primary" type="submit" :disabled="pending || !login.trim()">Добавить участника</button>
      </div>
      <p v-if="error" class="message" role="alert">{{ error }}</p>
    </form>
  </section>
</template>

<style scoped>
.member-list {
  display: grid;
  gap: 1rem;
  margin: 0;
  list-style: none;
}

.member-list li {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr) auto;
  align-items: center;
  gap: 0.65rem;
}

.member-avatar {
  display: grid;
  place-items: center;
  width: 2.4rem;
  height: 2.4rem;
  border-radius: 50%;
  background: var(--color-selected);
  color: var(--color-accent);
  font-size: 0.75rem;
  font-weight: 700;
}

.member-name {
  overflow-wrap: anywhere;
}

.member-name span {
  color: var(--color-muted);
  font-size: 0.875rem;
}

.member-list .button {
  min-height: 2.15rem;
}

.member-form {
  border-top: 1px solid var(--color-border);
}
</style>
