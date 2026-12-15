<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref } from 'vue'
import AccountAccessPanel from './AccountAccessPanel.vue'
import { readAccountLink } from './accountAccessApi'
import BoardPage from './BoardPage.vue'
import ProjectsPage from './ProjectsPage.vue'
import TaskPage from './TaskPage.vue'
import TaskArchivePage from './TaskArchivePage.vue'
import { getSession, type User } from './sessionApi'
import './app-theme.css'

const user = ref<User | null>(null)
const sessionReady = ref(false)
const pending = ref(false)
const checkingSession = ref(false)
const pageHidden = ref(document.hidden)
const sessionVisible = computed(() => !checkingSession.value && !pageHidden.value)
const login = ref('')
const password = ref('')
const loginHeading = ref<HTMLElement>()
const accountLink = ref(readAccountLink())
const accessOpen = ref(accountLink.value !== null)
const accessNavigation = ref(0)
const error = ref('')
const boardProjectId = window.location.pathname.match(/^\/projects\/([1-9]\d*)\/board\/?$/)?.[1]
const archiveRoute = window.location.pathname.match(/^\/projects\/([1-9]\d*)\/archive(?:\/([1-9]\d*))?\/?$/)
const archiveProjectId = archiveRoute?.[1]
const taskId = archiveRoute?.[2] ?? window.location.pathname.match(/^\/tasks\/(\d+)\/?$/)?.[1]
const sessionChangeKey = 'stasis.session-change'
let sessionCheck = 0
let refreshAfterAction = false

async function checkSession() {
  if (pending.value || checkingSession.value) return
  const check = ++sessionCheck
  checkingSession.value = true
  error.value = ''

  try {
    const current = await getSession()
    if (check !== sessionCheck) return
    user.value = current
    sessionReady.value = true
  } catch {
    if (check === sessionCheck) {
      user.value = null
      sessionReady.value = false
      error.value = 'Не удалось проверить сессию. Попробуйте ещё раз.'
    }
  } finally {
    if (check === sessionCheck) checkingSession.value = false
  }
}

function announceSessionChange() {
  try {
    window.localStorage.setItem(sessionChangeKey, String(Date.now()) + ':' + Math.random())
  } catch {
    // Returning to a tab still checks the session when browser storage is unavailable.
  }
}

function finishSessionAction() {
  pending.value = false
  if (refreshAfterAction) {
    refreshAfterAction = false
    sessionChanged()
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
      announceSessionChange()
    } else {
      throw new Error('Login request failed')
    }
  } catch {
    error.value = 'Не удалось войти. Попробуйте ещё раз.'
  } finally {
    password.value = ''
    finishSessionAction()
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
    announceSessionChange()
  } catch {
    error.value = 'Не удалось выйти. Попробуйте ещё раз.'
  } finally {
    finishSessionAction()
  }
}

function invalidateSession() {
  sessionCheck++
  checkingSession.value = false
  user.value = null
}

function sessionExpired() {
  invalidateSession()
  error.value = 'Сессия завершилась. Войдите снова.'
}

function sessionChanged() {
  invalidateSession()
  sessionReady.value = false
  if (pending.value) {
    refreshAfterAction = true
  } else if (!document.hidden) {
    void checkSession()
  }
}

function refreshVisibleSession() {
  pageHidden.value = document.hidden
  if (!pageHidden.value && (user.value || !sessionReady.value)) void checkSession()
}

function restoreSession(event: PageTransitionEvent) {
  if (event.persisted) sessionChanged()
}

function onStorage(event: StorageEvent) {
  if (event.key === sessionChangeKey) sessionChanged()
}

function openAccountLink() {
  const link = readAccountLink()
  if (!link) return
  accountLink.value = link
  accessNavigation.value++
  accessOpen.value = true
}

function openRecovery() {
  password.value = ''
  error.value = ''
  accessOpen.value = true
}

async function closeAccess(completed: boolean, registeredLogin?: string) {
  if (completed && user.value) await signOut()
  if (registeredLogin) login.value = registeredLogin
  accountLink.value = null
  accessOpen.value = false
  await nextTick()
  loginHeading.value?.focus()
}

onMounted(() => {
  window.addEventListener('hashchange', openAccountLink)
  window.addEventListener('pageshow', restoreSession)
  window.addEventListener('focus', refreshVisibleSession)
  window.addEventListener('storage', onStorage)
  document.addEventListener('visibilitychange', refreshVisibleSession)
  void checkSession()
})
onUnmounted(() => {
  sessionCheck++
  window.removeEventListener('hashchange', openAccountLink)
  window.removeEventListener('pageshow', restoreSession)
  window.removeEventListener('focus', refreshVisibleSession)
  window.removeEventListener('storage', onStorage)
  document.removeEventListener('visibilitychange', refreshVisibleSession)
})
</script>

<template>
  <div class="app-shell" :class="{ 'showing-board': user && boardProjectId && !accessOpen }">
    <header class="app-header">
      <h1 class="app-brand">
        <svg viewBox="0 0 32 32" aria-hidden="true">
          <rect width="32" height="32" rx="8" fill="var(--color-primary)" />
          <path d="M10 10v12m6-12v12m6-12v8" stroke="var(--color-on-primary)" stroke-width="2.6" stroke-linecap="round" />
        </svg>
        Stasis Tracker
      </h1>
      <div v-if="user && sessionVisible && !accessOpen" class="account">
        <span class="account-login" :title="user.login">{{ user.login }}</span>
        <button class="button" type="button" :disabled="pending" @click="signOut">Выйти</button>
      </div>
    </header>

    <main class="app-main">
      <AccountAccessPanel v-if="accessOpen" :key="accessNavigation" :link="accountLink" @close="closeAccess" />
      <section v-else-if="!sessionReady" class="surface login-panel" aria-label="Сессия">
        <p v-if="checkingSession || pending" role="status">Проверяем сессию…</p>
        <template v-else>
          <p v-if="error" class="message" role="alert">{{ error }}</p>
          <button class="button" type="button" @click="checkSession()">Повторить</button>
        </template>
      </section>

      <div v-else-if="user" v-show="sessionVisible" class="session-content">
        <p v-if="error" class="message app-error" role="alert">{{ error }}</p>
        <BoardPage
          v-if="boardProjectId"
          :key="user.id"
          :user-id="user.id"
          :project-id="boardProjectId"
          @unauthenticated="sessionExpired"
          @session-changed="sessionChanged"
        />
        <TaskPage v-else-if="taskId" :key="user.id + ':' + taskId" :task-id="taskId" :account-id="user.id" :archive-project-id="archiveProjectId"
          @unauthenticated="sessionExpired" @session-changed="sessionChanged" />
        <TaskArchivePage v-else-if="archiveProjectId" :key="user.id" :project-id="archiveProjectId" @unauthenticated="sessionExpired" />
        <ProjectsPage v-else :key="user.id" :user-id="user.id"
          @unauthenticated="sessionExpired" @session-changed="sessionChanged" />
      </div>

      <section v-else class="surface login-panel" aria-labelledby="login-title">
        <h2 id="login-title" ref="loginHeading" tabindex="-1">Вход</h2>
        <form class="form-stack" @submit.prevent="signIn">
          <label>
            Логин
            <input v-model="login" name="login" autocomplete="username" placeholder="Введите логин" :disabled="pending" required>
          </label>
          <label>
            Пароль
            <input v-model="password" name="password" type="password" autocomplete="current-password"
              placeholder="Введите пароль" :disabled="pending" required>
          </label>
          <p v-if="error" class="message" role="alert">{{ error }}</p>
          <button class="button button-primary" type="submit" :disabled="pending">{{ pending ? 'Вход…' : 'Войти' }}</button>
        </form>
        <button class="access-link" type="button" :disabled="pending" @click="openRecovery">Забыл пароль</button>
        <p class="access-note">Для регистрации нужна одноразовая ссылка. Если у вас нет приглашения, обратитесь к оператору.</p>
      </section>
    </main>
  </div>
</template>

<style scoped>
.app-error {
  margin: 0.5rem var(--page-gutter);
}

</style>
