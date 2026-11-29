<script setup lang="ts">
import { onMounted, onUnmounted, ref } from 'vue'
import BoardPage from './BoardPage.vue'
import ProjectsPage from './ProjectsPage.vue'

type User = { id: number; login: string }

const user = ref<User | null>(null)
const sessionReady = ref(false)
const pending = ref(false)
const login = ref('')
const password = ref('')
const error = ref('')
const boardProjectId = window.location.pathname.match(/^\/projects\/([1-9]\d*)\/board\/?$/)?.[1]

async function checkSession() {
  pending.value = true
  error.value = ''

  try {
    const response = await fetch('/api/auth/me')
    if (response.status === 401) {
      user.value = null
    } else if (response.ok) {
      user.value = await response.json()
    } else {
      throw new Error('Session check failed')
    }
    sessionReady.value = true
  } catch {
    error.value = 'Не удалось проверить сессию. Попробуйте ещё раз.'
  } finally {
    pending.value = false
  }
}

async function submitSessionAction(action: 'login' | 'logout', fields: Record<string, string> = {}) {
  const response = await fetch('/api/auth/csrf')
  if (!response.ok) {
    throw new Error('CSRF token request failed')
  }
  const tokens = await response.json()

  return fetch('/api/auth/' + action, {
    method: 'POST',
    body: new URLSearchParams({ ...fields, _csrf_token: tokens[action] }),
  })
}

async function signIn() {
  pending.value = true
  error.value = ''

  try {
    const response = await submitSessionAction('login', {
      login: login.value,
      password: password.value,
    })
    if (response.status === 401) {
      error.value = 'Неверный логин или пароль.'
    } else if (response.ok) {
      user.value = await response.json()
    } else {
      throw new Error('Login request failed')
    }
  } catch {
    error.value = 'Не удалось войти. Попробуйте ещё раз.'
  } finally {
    password.value = ''
    pending.value = false
  }
}

async function signOut() {
  pending.value = true
  error.value = ''

  try {
    const response = await submitSessionAction('logout')
    if (!response.ok) {
      throw new Error('Logout request failed')
    }
    user.value = null
    login.value = ''
  } catch {
    error.value = 'Не удалось выйти. Попробуйте ещё раз.'
  } finally {
    pending.value = false
  }
}

function sessionExpired() {
  user.value = null
  error.value = 'Сессия завершилась. Войдите снова.'
}

function restoreSession(event: PageTransitionEvent) {
  if (event.persisted) {
    user.value = null
    sessionReady.value = false
    void checkSession()
  }
}

onMounted(() => {
  window.addEventListener('pageshow', restoreSession)
  void checkSession()
})
onUnmounted(() => window.removeEventListener('pageshow', restoreSession))
</script>

<template>
  <main :class="{ 'signed-in': user, 'showing-board': user && boardProjectId }">
    <h1>Stasis Tracker</h1>

    <p v-if="error" role="alert">{{ error }}</p>

    <template v-if="!sessionReady">
      <p v-if="pending" role="status">Проверяем сессию…</p>
      <button v-else type="button" @click="checkSession">Повторить</button>
    </template>

    <template v-else-if="user">
      <div class="account">
        <p>Вы вошли как <strong>{{ user.login }}</strong>.</p>
        <button type="button" :disabled="pending" @click="signOut">Выйти</button>
      </div>
      <BoardPage
        v-if="boardProjectId"
        :key="user.id"
        :user-id="user.id"
        :project-id="boardProjectId"
        @unauthenticated="sessionExpired"
      />
      <ProjectsPage v-else :key="user.id" :user-id="user.id" @unauthenticated="sessionExpired" />
    </template>

    <form v-else @submit.prevent="signIn">
      <label for="login">Логин</label>
      <input id="login" v-model="login" name="login" autocomplete="username" :disabled="pending" required>

      <label for="password">Пароль</label>
      <input
        id="password"
        v-model="password"
        name="password"
        type="password"
        autocomplete="current-password"
        :disabled="pending"
        required
      >

      <button type="submit" :disabled="pending">Войти</button>
    </form>
  </main>
</template>

<style>
:root {
  color-scheme: light dark;
  font-family: system-ui, sans-serif;
}

main {
  max-width: 26rem;
  margin: 4rem auto;
  padding: 0 1rem;
}

main.signed-in {
  max-width: 44rem;
  margin-top: 2rem;
}

main.showing-board {
  max-width: 80rem;
}

.account {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
}

form {
  display: grid;
  gap: 0.75rem;
}

input,
textarea,
button {
  padding: 0.5rem 0.75rem;
  font: inherit;
}

form button {
  justify-self: start;
}
</style>
