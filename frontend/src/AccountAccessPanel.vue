<script setup lang="ts">
import { computed, nextTick, onMounted, ref } from 'vue'
import { accountAccess, type AccountLink } from './accountAccessApi'

const props = defineProps<{ link: AccountLink | null }>()
const emit = defineEmits<{ close: [completed: boolean, login?: string] }>()

type Step = 'request' | 'ack' | 'checking' | 'invite' | 'reset' | 'invalid-invite' | 'invalid-reset' | 'registered' | 'changed' | 'check-error'
const step = ref<Step>(props.link ? 'checking' : 'request')
const heading = ref<HTMLElement>()
const loginInput = ref<HTMLInputElement>()
const confirmationInput = ref<HTMLInputElement>()
const address = ref('')
const login = ref('')
const password = ref('')
const confirmation = ref('')
const error = ref('')
const pending = ref(false)

const titles: Record<Step, string> = {
  request: 'Восстановление доступа',
  ack: 'Проверьте почту',
  checking: 'Проверяем ссылку…',
  invite: 'Создать аккаунт',
  reset: 'Новый пароль',
  'invalid-invite': 'Приглашение недействительно',
  'invalid-reset': 'Ссылка недействительна',
  registered: 'Аккаунт создан',
  changed: 'Пароль изменён',
  'check-error': 'Не удалось проверить ссылку',
}

const operatorHelp = 'Если воспользоваться почтой не получается, обратитесь к оператору.'
const isPasswordForm = computed(() => step.value === 'invite' || step.value === 'reset')
const success = computed(() => step.value === 'registered' || step.value === 'changed')
const loginError = computed(() => error.value === 'login_taken' || error.value === 'invalid_login')
const passwordError = computed(() => error.value === 'invalid_password')
const confirmationError = computed(() => error.value === 'password_mismatch')
const emailError = computed(() => error.value === 'invalid_email')

async function show(next: Step) {
  error.value = ''
  step.value = next
  await nextTick()
  heading.value?.focus()
}

async function checkLink() {
  const link = props.link
  if (!link) return
  await show('checking')
  const invitation = link.purpose === 'invite'
  try {
    const result = await accountAccess(invitation ? 'invite/check' : 'recovery/check', { token: link.token })
    if (!result.ok && result.error === 'invalid_link') {
      await show(invitation ? 'invalid-invite' : 'invalid-reset')
    } else if (result.ok && (!invitation || result.email)) {
      if (invitation) address.value = result.email ?? ''
      await show(invitation ? 'invite' : 'reset')
    } else {
      await show('check-error')
    }
  } catch {
    await show('check-error')
  }
}

async function requestLink() {
  if (pending.value) return
  error.value = ''
  pending.value = true
  try {
    const result = await accountAccess('recovery/request', { email: address.value })
    if (result.ok) await show('ack')
    else error.value = result.error === 'invalid_email' ? 'invalid_email' : 'request_failed'
  } catch {
    error.value = 'request_failed'
  } finally {
    pending.value = false
  }
}

async function submitPassword() {
  if (!props.link || pending.value) return
  if (password.value !== confirmation.value) {
    error.value = 'password_mismatch'
    confirmationInput.value?.focus()
    return
  }

  error.value = ''
  pending.value = true
  const invitation = step.value === 'invite'
  const fields: Record<string, string> = {
    token: props.link.token, password: password.value, confirmation: confirmation.value,
  }
  if (invitation) fields.login = login.value
  try {
    const result = await accountAccess(invitation ? 'invite/register' : 'recovery/reset', fields)
    if (result.ok || result.error === 'invalid_link') {
      password.value = ''
      confirmation.value = ''
      await show(result.ok ? (invitation ? 'registered' : 'changed') : (invitation ? 'invalid-invite' : 'invalid-reset'))
    } else {
      error.value = result.error ?? 'request_failed'
      if (loginError.value) {
        pending.value = false
        await nextTick()
        loginInput.value?.focus()
      }
    }
  } catch {
    error.value = 'request_failed'
  } finally {
    pending.value = false
  }
}

onMounted(() => {
  if (props.link) void checkLink()
  else heading.value?.focus()
})
</script>

<template>
  <section class="surface login-panel access-panel" aria-labelledby="access-title">
    <h2 id="access-title" ref="heading" :class="{ 'access-success': success }" tabindex="-1">{{ titles[step] }}</h2>

    <template v-if="step === 'request'">
      <p class="access-copy">Введите почту, которую указали для аккаунта.</p>
      <form class="form-stack" :aria-busy="pending" @submit.prevent="requestLink">
        <div class="access-field">
          <label>
            Электронная почта
            <input v-model="address" type="email" name="email" autocomplete="email" placeholder="Введите адрес"
              maxlength="254" :disabled="pending" :aria-invalid="emailError || undefined"
              :aria-describedby="emailError ? 'access-email-error' : undefined" required>
          </label>
          <span v-if="emailError" id="access-email-error" class="field-error" role="alert">
            Проверьте формат адреса, например имя@example.com.
          </span>
        </div>
        <p v-if="error === 'request_failed'" class="message" role="alert">Не удалось обработать запрос. Попробуйте ещё раз.</p>
        <button class="button button-primary" type="submit" :disabled="pending">Запросить ссылку</button>
      </form>
      <button class="access-link" type="button" :disabled="pending" @click="emit('close', false)">Вернуться ко входу</button>
      <p class="access-note">Если у вас нет доступа к почте или почта не привязана к аккаунту, обратитесь к оператору.</p>
    </template>

    <template v-else-if="step === 'ack'">
      <p class="access-copy">Если этот адрес привязан к аккаунту, мы отправим письмо со ссылкой для смены пароля.</p>
      <p class="access-copy">Если вы ждёте письмо, проверьте папку «Спам».</p>
      <button class="button button-primary access-wide" type="button" @click="emit('close', false)">Ко входу</button>
      <button class="access-link" type="button" @click="show('request')">Указать другой адрес</button>
      <p class="access-note">{{ operatorHelp }}</p>
    </template>

    <template v-else-if="isPasswordForm">
      <p class="access-copy">{{ step === 'invite' ? 'Придумайте логин и пароль для входа в Stasis Tracker.' : 'Задайте новый пароль для входа в Stasis Tracker.' }}</p>
      <form class="form-stack" :aria-busy="pending" @submit.prevent="submitPassword">
        <template v-if="step === 'invite'">
          <div class="access-address">
            <span>Почта из приглашения</span>
            <p>{{ address }}</p>
          </div>
          <div class="access-field">
            <label>
              Логин
              <input ref="loginInput" v-model="login" name="login" autocomplete="username" placeholder="Придумайте логин"
                :disabled="pending" :aria-invalid="loginError || undefined"
                :aria-describedby="loginError ? 'access-login-error' : undefined" required>
            </label>
            <span v-if="loginError" id="access-login-error" class="field-error" role="alert">
              {{ error === 'login_taken' ? 'Этот логин занят. Выберите другой.' : 'Укажите логин до 64 символов без пробелов.' }}
            </span>
          </div>
        </template>
        <div class="access-field">
          <label>
            {{ step === 'invite' ? 'Пароль' : 'Новый пароль' }}
            <input v-model="password" type="password" name="password" autocomplete="new-password"
              :placeholder="step === 'invite' ? 'Придумайте пароль' : 'Введите новый пароль'" :disabled="pending"
              :aria-invalid="passwordError || undefined" :aria-describedby="passwordError ? 'access-password-error' : undefined" required>
          </label>
          <span v-if="passwordError" id="access-password-error" class="field-error" role="alert">Проверьте длину и символы пароля.</span>
        </div>
        <div class="access-field">
          <label>
            Повторите пароль
            <input ref="confirmationInput" v-model="confirmation" type="password" name="confirmation" autocomplete="new-password"
              placeholder="Введите пароль ещё раз" :disabled="pending" :aria-invalid="confirmationError || undefined"
              :aria-describedby="confirmationError ? 'access-confirmation-error' : undefined" required>
          </label>
          <span v-if="confirmationError" id="access-confirmation-error" class="field-error" role="alert">Пароли не совпадают.</span>
        </div>
        <p v-if="error && !loginError && !passwordError && !confirmationError" class="message" role="alert">
          Не удалось обработать запрос. Попробуйте ещё раз.
        </p>
        <button class="button button-primary" type="submit" :disabled="pending">
          {{ step === 'invite' ? 'Создать аккаунт' : 'Сохранить пароль' }}
        </button>
      </form>
      <button class="access-link" type="button" :disabled="pending" @click="emit('close', false)">Вернуться ко входу</button>
    </template>

    <template v-else-if="step === 'invalid-invite'">
      <p class="access-copy">Ссылка истекла или уже использована.</p>
      <p class="access-copy">Если вы ещё не создали аккаунт, попросите оператора прислать новое приглашение.</p>
      <button class="button access-wide" type="button" @click="emit('close', false)">Ко входу</button>
    </template>

    <template v-else-if="step === 'invalid-reset'">
      <p class="access-copy">Ссылка для смены пароля истекла или уже использована.</p>
      <button class="button button-primary access-wide" type="button" @click="show('request')">Запросить новую ссылку</button>
      <button class="access-link" type="button" @click="emit('close', false)">Вернуться ко входу</button>
      <p class="access-note">{{ operatorHelp }}</p>
    </template>

    <template v-else-if="success">
      <p v-if="step === 'registered'" class="access-copy">Войдите с логином {{ login.trim() }} и паролем, который задали.</p>
      <p v-else class="access-copy">Войдите со своим логином и новым паролем.</p>
      <button class="button button-primary access-wide" type="button"
        @click="emit('close', true, step === 'registered' ? login.trim() : undefined)">Перейти ко входу</button>
    </template>

    <template v-else-if="step === 'check-error'">
      <button class="button button-primary access-wide" type="button" @click="checkLink">Повторить</button>
      <button class="access-link" type="button" @click="emit('close', false)">Вернуться ко входу</button>
    </template>
  </section>
</template>

<style scoped>
.access-panel h2 {
  margin-bottom: .65rem;
  overflow-wrap: anywhere;
}

.access-panel h2:focus-visible {
  outline: none;
}

.access-panel .access-success {
  color: var(--color-success);
}

.access-copy {
  margin: 0 0 1.15rem;
  color: var(--color-muted);
  line-height: 1.45;
  overflow-wrap: anywhere;
}

.access-wide {
  width: 100%;
}

.access-address {
  display: grid;
  gap: .35rem;
  font-size: .875rem;
  font-weight: 600;
}

.access-address p {
  padding: .5rem .7rem;
  border: 1px solid var(--color-border);
  border-radius: .45rem;
  background: var(--color-column);
  font-size: 1rem;
  font-weight: 400;
  overflow-wrap: anywhere;
}

.access-field {
  display: grid;
  gap: .35rem;
}

.field-error {
  font-weight: 400;
}

.form-stack input[aria-invalid='true'] {
  border-color: var(--color-danger);
}
</style>

