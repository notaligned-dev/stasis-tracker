import { execFileSync } from 'node:child_process'
import { join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { expect, request, test, type Page } from '@playwright/test'

const appUrl = process.env.STASIS_E2E_URL
const mailboxUrl = process.env.STASIS_ACCESS_MAIL_URL
const demoPassword = process.env.STASIS_E2E_PASSWORD ?? ''
const artifacts = process.env.STASIS_ACCESS_ARTIFACTS
const inviteSubject = 'Приглашение в Stasis Tracker'
const resetSubject = 'Восстановление доступа к Stasis Tracker'

test.skip(!mailboxUrl, 'Run tools/account-stand.ps1 to prepare the isolated mailbox.')

function checkLocalConfiguration() {
  const local = /^http:\/\/127\.0\.0\.1:\d+\/$/
  if (!appUrl || !mailboxUrl || !local.test(appUrl) || !local.test(mailboxUrl)
    || appUrl === 'http://127.0.0.1:8080/' || !demoPassword) {
    throw new Error('The account E2E suite requires an isolated application and SMTP inbox.')
  }
}

async function latestMailId(recipient: string, subject: string) {
  const list = await fetch(new URL('api/v1/messages', mailboxUrl))
  if (!list.ok) throw new Error('The local inbox did not return a message list.')
  const { messages } = await list.json() as { messages: { ID: string; Subject: string; To: { Address: string }[] }[] }
  return messages.find(message => message.Subject === subject && message.To.some(person => person.Address === recipient))?.ID
}

async function mailLink(recipient: string, purpose: 'invite' | 'reset') {
  const subject = purpose === 'invite' ? inviteSubject : resetSubject
  await expect.poll(async () => Boolean(await latestMailId(recipient, subject)), { timeout: 15_000 }).toBe(true)
  const id = await latestMailId(recipient, subject)
  const response = await fetch(new URL('api/v1/message/' + id, mailboxUrl))
  if (!response.ok) throw new Error('The local SMTP message could not be opened.')
  const { Text, HTML } = await response.json() as { Text: string; HTML: string }
  const link = Text.match(/http:\/\/127\.0\.0\.1:\d+\/#(?:invite|reset)=[a-f0-9]{64}/)?.[0]
  if (!link || !HTML.includes(link) || !link.startsWith(appUrl + '#' + purpose + '=')) {
    throw new Error('The mail did not contain a matching action for the trusted application.')
  }
  return link
}

async function openLink(page: Page, link: string) {
  await page.goto(link).catch(() => { throw new Error('Could not open the link from the local message.') })
  await expect.poll(() => Boolean(new URL(page.url()).hash)).toBe(false)
}

async function signIn(page: Page, login: string, password: string) {
  await page.getByLabel('Логин', { exact: true }).fill(login)
  await page.getByLabel('Пароль', { exact: true }).fill(password)
  await page.getByRole('button', { name: 'Войти', exact: true }).click()
}

async function capture(page: Page, name: string) {
  if (artifacts) await page.screenshot({ path: join(artifacts, 'sa-3-runtime-' + name + '.png') })
}

async function emailRecovery(page: Page, email: string) {
  await page.getByLabel('Электронная почта').fill(email)
  await page.getByRole('button', { name: 'Запросить ссылку' }).click()
  await expect(page.getByRole('heading', { name: 'Проверьте почту' })).toBeVisible()
  return page.getByRole('region', { name: 'Проверьте почту' }).innerText()
}

function syntheticCompose(args: string[], input?: string) {
  const compose = JSON.parse(process.env.STASIS_ACCESS_COMPOSE_ARGS ?? '[]') as string[]
  if (compose[0] !== '-p' || !/^stasis-sa3-e2e-[a-f0-9]{8}$/.test(compose[1] ?? '')
    || !compose.includes('compose.account-stand.yaml')) throw new Error('Invalid E2E Compose project.')
  return execFileSync('docker', ['compose', ...compose, ...args], {
    cwd: fileURLToPath(new URL('../..', import.meta.url)), input, stdio: ['pipe', 'pipe', 'ignore'], encoding: 'utf8',
  }).trim()
}

function syntheticCommand(args: string[], input?: string) {
  syntheticCompose(['exec', '-T', 'backend', 'php', 'bin/console', ...args], input)
}

function syntheticDatabase(sql: string) {
  return syntheticCompose(['exec', '-T', 'postgres', 'psql', '-U', 'stasis_access', '-d', 'stasis_access',
    '-v', 'ON_ERROR_STOP=1', '-At', '-c', sql])
}

async function race(path: string, token: string, fields: [Record<string, string>, Record<string, string>]) {
  const clients = await Promise.all(fields.map(() => request.newContext({ baseURL: appUrl })))
  try {
    const results = await Promise.all(clients.map(async (client, index) => {
      const csrf = await (await client.get('/api/auth/csrf')).json()
      return (await client.post('/api/auth/' + path, { form: { ...fields[index], token, _csrf_token: csrf.accountAccess } })).status()
    }))
    return results.sort((a, b) => a - b)
  } finally {
    await Promise.all(clients.map(client => client.dispose()))
  }
}

test('регистрация на 390 px, валидная и недействительная ссылки, ошибки полей и вход', async ({ page }) => {
  checkLocalConfiguration()
  await page.setViewportSize({ width: 390, height: 844 })
  await page.emulateMedia({ colorScheme: 'dark' })
  await page.goto('/')
  await expect(page.getByRole('heading', { name: 'Вход', exact: true })).toBeVisible()
  await capture(page, 'mobile-login')

  await openLink(page, await mailLink('sa3-e2e-old-invite@example.com', 'invite'))
  await expect(page.getByRole('heading', { name: 'Приглашение недействительно' })).toBeVisible()
  await expect(page.getByText('попросите оператора', { exact: false })).toBeVisible()

  const link = await mailLink('sa3-e2e-invite@example.com', 'invite')
  await openLink(page, link)
  await expect(page.getByText('sa3-e2e-invite@example.com', { exact: true })).toBeVisible()
  await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth)).toBe(390)
  await capture(page, 'mobile-registration')
  await page.getByLabel('Логин', { exact: true }).fill('sa3-e2e-legacy')
  await page.getByLabel('Пароль', { exact: true }).fill('synthetic registration password')
  await page.getByLabel('Повторите пароль').fill('wrong confirmation')
  await page.getByRole('button', { name: 'Создать аккаунт' }).click()
  await expect(page.getByText('Пароли не совпадают.')).toBeVisible()
  await expect(page.getByLabel('Повторите пароль')).toBeFocused()
  await page.getByLabel('Повторите пароль').fill('synthetic registration password')
  await page.getByRole('button', { name: 'Создать аккаунт' }).click()
  await expect(page.getByText('Этот логин занят. Выберите другой.')).toBeVisible()
  await page.getByLabel('Логин', { exact: true }).fill('sa3-e2e-new')
  await page.getByRole('button', { name: 'Создать аккаунт' }).click()
  await expect(page.getByRole('heading', { name: 'Аккаунт создан' })).toBeVisible()
  await capture(page, 'mobile-account-created')
  await page.getByRole('button', { name: 'Перейти ко входу' }).click()
  await expect(page.getByRole('heading', { name: 'Вход', exact: true })).toBeFocused()
  await signIn(page, 'sa3-e2e-new', 'synthetic registration password')
  await expect(page.getByRole('heading', { name: 'Проекты', exact: true })).toBeVisible()
  await expect(page.getByText('У вас пока нет проектов.')).toBeVisible()

  await openLink(page, link)
  await expect(page.getByRole('heading', { name: 'Приглашение недействительно' })).toBeVisible()
})

test('нейтральный ответ, восстановление из письма и завершение старого сеанса', async ({ page, browser }) => {
  checkLocalConfiguration()
  await page.setViewportSize({ width: 1440, height: 900 })
  await page.emulateMedia({ colorScheme: 'light' })
  const legacySession = await browser.newContext()
  try {
    const previous = await legacySession.newPage()
    await previous.goto(appUrl!)
    await signIn(previous, 'sa3-e2e-legacy', demoPassword)
    await expect(previous.getByRole('button', { name: 'Выйти' })).toBeVisible()
    await page.goto('/')
    await page.getByRole('button', { name: 'Забыл пароль' }).click()
    await expect(page.getByRole('heading', { name: 'Восстановление доступа' })).toBeFocused()
    await capture(page, 'desktop-recovery-request')
    const unknown = await emailRecovery(page, 'sa3-e2e-unknown@example.com')
    await page.getByRole('button', { name: 'Указать другой адрес' }).click()
    const known = await emailRecovery(page, 'sa3-e2e-legacy@example.com')
    expect(known).toBe(unknown)
    const link = await mailLink('sa3-e2e-legacy@example.com', 'reset')
    expect(Boolean(await latestMailId('sa3-e2e-unknown@example.com', resetSubject))).toBe(false)
    await openLink(page, link)
    await expect(page.getByRole('heading', { name: 'Новый пароль' })).toBeVisible()
    await capture(page, 'desktop-new-password')
    await page.locator('input[name="password"]').fill('synthetic recovered password')
    await page.getByLabel('Повторите пароль').fill('synthetic recovered password')
    await page.getByRole('button', { name: 'Сохранить пароль' }).click()
    await expect(page.getByRole('heading', { name: 'Пароль изменён' })).toBeVisible()
    expect((await legacySession.request.get(new URL('api/auth/me', appUrl).href)).status()).toBe(401)
    await page.getByRole('button', { name: 'Перейти ко входу' }).click()
    await signIn(page, 'sa3-e2e-legacy', demoPassword)
    await expect(page.getByRole('alert')).toHaveText('Неверный логин или пароль.')
    await signIn(page, 'sa3-e2e-legacy', 'synthetic recovered password')
    await expect(page.getByRole('button', { name: 'Выйти' })).toBeVisible()
    await openLink(page, link)
    await expect(page.getByRole('heading', { name: 'Ссылка недействительна' })).toBeVisible()
  } finally {
    await legacySession.close()
  }
})

test('повторный запрос с истёкшей ссылки и атомарность двух одновременных запросов', async ({ page }) => {
  checkLocalConfiguration()
  const expired = await mailLink('sa3-e2e-old-reset@example.com', 'reset')
  await openLink(page, expired)
  await expect(page.getByRole('heading', { name: 'Ссылка недействительна' })).toBeVisible()
  await page.getByRole('button', { name: 'Запросить новую ссылку' }).click()
  const recipient = 'sa3-e2e-old-reset@example.com'
  const firstId = await latestMailId(recipient, resetSubject)
  await emailRecovery(page, recipient)
  await expect.poll(async () => (await latestMailId(recipient, resetSubject)) !== firstId).toBe(true)
  const reset = new URL(await mailLink(recipient, 'reset')).hash.slice('#reset='.length)
  const credentials = { password: 'race recovery password', confirmation: 'race recovery password' }
  expect(await race('recovery/reset', reset, [credentials, credentials])).toEqual([200, 404])

  syntheticCommand(['stasis:user:invite', 'sa3-e2e-race@example.com', '--no-interaction'])
  const invite = new URL(await mailLink('sa3-e2e-race@example.com', 'invite')).hash.slice('#invite='.length)
  expect(await race('invite/register', invite, [
    { ...credentials, login: 'sa3-e2e-racing-one' }, { ...credentials, login: 'sa3-e2e-racing-two' },
  ])).toEqual([201, 404])
})

test('оператор восстанавливает прежнюю запись без почты и привязывает адрес один раз', async ({ page }) => {
  checkLocalConfiguration()
  const login = 'sa3-e2e-manual'
  await page.goto('/')
  await signIn(page, login, demoPassword)
  await expect(page.getByRole('button', { name: 'Выйти' })).toBeVisible()
  syntheticCommand(['stasis:user:reset-password', login], 'synthetic operator password\nsynthetic operator password\n')
  await page.reload()
  await expect(page.getByRole('heading', { name: 'Вход', exact: true })).toBeVisible()
  await signIn(page, login, 'synthetic operator password')
  await expect(page.getByRole('button', { name: 'Выйти' })).toBeVisible()
  syntheticCommand(['stasis:user:bind-email', login, login + '@example.com'], 'yes\n')
  expect(() => syntheticCommand(['stasis:user:bind-email', login, 'sa3-e2e-change@example.com'], 'yes\n')).toThrow()
  await page.getByRole('button', { name: 'Выйти' }).click()
  await page.getByRole('button', { name: 'Забыл пароль' }).click()
  await emailRecovery(page, login + '@example.com')
  await openLink(page, await mailLink(login + '@example.com', 'reset'))
  await expect(page.getByRole('heading', { name: 'Новый пароль' })).toBeVisible()
})


test('пауза обработчика, уборка просроченной очереди и доставка свежего письма', async ({ page }) => {
  checkLocalConfiguration()
  test.setTimeout(60_000)
  const logins = ['sa3-e2e-paused-web', 'sa3-e2e-paused-worker', 'sa3-e2e-paused-fresh']
  for (const login of logins) {
    syntheticCommand(['stasis:user:create', login], demoPassword + '\n' + demoPassword + '\n')
    syntheticCommand(['stasis:user:bind-email', login, login + '@example.com'], 'yes\n')
  }
  const [httpCleanup, workerCleanup, fresh] = logins.map(login => login + '@example.com')
  const queued = (email: string) => Number(syntheticDatabase("SELECT count(*) FROM account_recovery_job WHERE email = '" + email + "'"))
  const expire = (email: string) => syntheticDatabase("UPDATE account_recovery_job SET requested_at = clock_timestamp() - interval '16 minutes' WHERE email = '" + email + "'")

  syntheticCompose(['stop', 'mail-worker'])
  try {
    await page.goto('/')
    await page.getByRole('button', { name: 'Забыл пароль' }).click()
    await emailRecovery(page, httpCleanup)
    expect(queued(httpCleanup)).toBe(1)
    expire(httpCleanup)

    await page.getByRole('button', { name: 'Указать другой адрес' }).click()
    await emailRecovery(page, workerCleanup)
    expect(queued(httpCleanup)).toBe(0)
    expect(queued(workerCleanup)).toBe(1)

    await page.getByRole('button', { name: 'Указать другой адрес' }).click()
    await emailRecovery(page, fresh)
    expect(queued(fresh)).toBe(1)
    expire(workerCleanup)
    expect(queued(workerCleanup)).toBe(1)
  } finally {
    syntheticCompose(['start', 'mail-worker'])
  }

  await openLink(page, await mailLink(fresh, 'reset'))
  await expect(page.getByRole('heading', { name: 'Новый пароль' })).toBeVisible()
  expect(queued(workerCleanup)).toBe(0)
  expect(queued(fresh)).toBe(0)
  expect(Boolean(await latestMailId(httpCleanup, resetSubject))).toBe(false)
  expect(Boolean(await latestMailId(workerCleanup, resetSubject))).toBe(false)
})

