<script setup lang="ts">
import { ref } from 'vue'
import { addProjectMember, ProjectRequestError, removeProjectMember, type ProjectMember } from './projectApi'

const props = defineProps<{ projectId: string; initialMembers: ProjectMember[]; canManage: boolean }>()
const emit = defineEmits<{ unauthenticated: []; unavailable: [] }>()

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
    const member = await addProjectMember(props.projectId, exactLogin)
    if (!members.value.some(({ id }) => id === member.id)) members.value.push(member)
    login.value = ''
  })
}

function removeMember(member: ProjectMember) {
  return changeMembership(async () => {
    const { id } = await removeProjectMember(props.projectId, member.id)
    members.value = members.value.filter((entry) => entry.id !== id)
  })
}
</script>

<template>
  <section aria-labelledby="project-members-heading">
    <h3 id="project-members-heading">Участники</h3>
    <ul>
      <li v-for="member in members" :key="member.id">
        <span>{{ member.login }} — {{ member.role === 'owner' ? 'владелец' : 'участник' }}</span>
        <button
          v-if="canManage && member.role === 'member'"
          type="button"
          :aria-label="'Удалить ' + member.login"
          :disabled="pending"
          @click="removeMember(member)"
        >Удалить</button>
      </li>
    </ul>

    <form v-if="canManage" @submit.prevent="addMember">
      <label for="member-login">Логин пользователя</label>
      <input id="member-login" v-model="login" name="member-login" :disabled="pending" required>
      <button type="submit" :disabled="pending || !login.trim()">Добавить участника</button>
    </form>
    <p v-if="error" role="alert">{{ error }}</p>
  </section>
</template>

<style scoped>
section {
  margin-block-start: 2rem;
}

li + li {
  margin-block-start: 0.5rem;
}

li button {
  margin-inline-start: 0.5rem;
}
</style>
