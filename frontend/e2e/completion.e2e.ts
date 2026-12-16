import { spawnSync } from 'node:child_process'
import { fileURLToPath } from 'node:url'
import { expect, test, type Page } from '@playwright/test'
import type { BoardTask, Project, ProjectBoard, TaskDetails, TaskRelation } from '../src/projectApi'

const cliFile = fileURLToPath(new URL('../../cli/stasis', import.meta.url))
const compose = JSON.parse(process.env.STASIS_E2E_COMPOSE_ARGS ?? '[]') as string[]
const isolated = compose[0] === '-p' && /^stasis-completion-e2e-[a-f0-9]{8}$/.test(compose[1] ?? '')

function client(token: string | undefined) {
  const base = new URL(process.env.STASIS_E2E_URL!)
  if (!isolated || base.hostname !== '127.0.0.1' || !base.port || base.port === '8080' || !/^[0-9a-f]{64}$/.test(token ?? '')) {
    throw new Error('Для теста выполнения требуется изолированный стенд и тестовый токен.')
  }
  const run = (...args: (string | number)[]) => spawnSync('php', [cliFile, ...args.map(String), '--json', '--no-interaction'], {
    env: { ...process.env, STASIS_API_URL: new URL('api', base).href, STASIS_TOKEN: token },
    encoding: 'utf8',
    timeout: 15_000,
  })
  function json<T>(...args: (string | number)[]): T {
    const result = run(...args)
    if (result.error || result.status !== 0) throw new Error('Ошибка ' + args[0] + ': ' + (result.error?.message ?? result.stderr))
    return JSON.parse(result.stdout) as T
  }
  return { json, run }
}

async function signIn(page: Page, login: string, url: string) {
  await page.goto(url)
  await page.getByLabel('Логин', { exact: true }).fill(login)
  await page.getByLabel('Пароль', { exact: true }).fill(process.env.STASIS_E2E_PASSWORD!)
  await page.getByRole('button', { name: 'Войти', exact: true }).click()
  await expect(page.getByRole('button', { name: 'Выйти' })).toBeVisible()
}

test.skip(!isolated, 'Запускается через tools/board-stand.ps1 -Stand Completion.')

test('Выполнение на двух досках, подзадачи, фильтр, права и временное исключение архива', async ({ browser, page }, info) => {
  test.setTimeout(120_000)
  const owner = client(process.env.STASIS_E2E_TOKEN)
  const member = client(process.env.STASIS_E2E_MEMBER_TOKEN)
  const site = owner.json<Project>('projects:create', 'Сайт студии', '--code=UX')
  const demo = owner.json<Project>('projects:create', 'Демоверсия', '--code=DV')
  const privateProject = owner.json<Project>('projects:create', 'Внутренние данные', '--code=PX')
  owner.json('projects:members:add', site.id, 'board-member')
  owner.json('projects:members:add', demo.id, 'board-member')
  const sections = (project: Project) => owner.json<ProjectBoard>('projects:board', project.id).sections
  const [todo, active, done] = sections(site)
  const [demoTodo, demoActive] = sections(demo)
  const [privateTodo] = sections(privateProject)
  const create = (project: Project, column: number, title: string) => owner.json<BoardTask>('tasks:create', project.id, column, title)
  const form = create(site, active.id, 'Сверстать форму')
  const target = create(site, todo.id, 'Проверить отправку формы обратной связи после повторной попытки')
  const data = create(privateProject, privateTodo.id, 'Подготовить тестовые данные')
  const other = create(site, done.id, 'Проверить открытую задачу в колонке Готово')
  const peer = create(site, todo.id, 'Согласовать формулировку')
  create(demo, demoActive.id, 'Подготовить демоверсию')
  owner.json('tasks:place', site.id, target.id, demo.id, demoActive.id)
  owner.json('tasks:relation-add', target.id, form.id, 'waits_for')
  owner.json('tasks:relation-add', data.id, target.id, 'blocks')
  owner.json('tasks:relation-add', target.id, other.id, 'blocks')
  owner.json('tasks:relation-add', target.id, peer.id, 'related')
  const first = owner.json<TaskDetails>('tasks:subtask-create', target.id, 'Проверить сообщение об ошибке')
  const second = owner.json<TaskDetails>('tasks:subtask-create', target.id, 'Проверить успешный ответ')
  owner.json('tasks:subtask-place', second.id, '--project=' + demo.id, '--section=' + demoTodo.id)
  const detail = (taskId: number) => owner.json<TaskDetails>('tasks:show', taskId)
  const placements = detail(target.id).placements
  const links = () => owner.json<TaskRelation[]>('tasks:relations', target.id).map(item => [item.id, item.type, item.task.id])
  const originalLinks = links()
  const checkDone = (taskId: number) => expect(detail(taskId).completed).toBe(true)
  const finish = (taskId: number) => owner.json('tasks:complete', taskId)
  const reopen = (taskId: number) => owner.json('tasks:reopen', taskId)
  const board = '/projects/' + site.id + '/board'
  const otherBoard = '/projects/' + demo.id + '/board'
  const permalink = '/tasks/' + target.id
  const panel = page.locator('#task-panel')
  const blocked = () => panel.getByRole('alert').filter({ hasText: 'Не удалось завершить задачу' })

  await page.setViewportSize({ width: 1440, height: 900 })
  await page.emulateMedia({ colorScheme: 'dark' })
  await signIn(page, 'board-owner', board)
  await page.locator('#task-title-' + target.id).click()
  const finishButton = panel.getByRole('button', { name: 'Готово', exact: true })
  const before = await finishButton.boundingBox()
  await finishButton.click()
  await expect(blocked().getByRole('link')).toHaveCount(2)
  await page.screenshot({ path: info.outputPath('sa-120-blocked.png') })
  finish(form.id)
  await finishButton.click()
  await expect(blocked().getByRole('link', { name: /Подготовить тестовые данные/ })).toBeVisible()
  await expect(blocked().getByRole('link')).toHaveCount(1)
  expect(detail(target.id).completed).toBeFalsy()

  const memberContext = await browser.newContext()
  try {
    const view = await memberContext.newPage()
    await signIn(view, 'board-member', permalink)
    await view.getByRole('button', { name: 'Готово', exact: true }).click()
    const alert = view.getByRole('alert').filter({ hasText: 'Не удалось завершить задачу' })
    await expect(alert).toContainText('Сначала должны быть выполнены зависимости.')
    await expect(alert.getByRole('link')).toHaveCount(0)
    await expect(alert).not.toContainText(/PX-|Подготовить тестовые данные/)
    const rejected = member.run('tasks:complete', target.id)
    expect(rejected.status).not.toBe(0)
    expect(rejected.stderr + rejected.stdout).toContain('Сначала должны быть выполнены зависимости.')
    expect(rejected.stderr + rejected.stdout).not.toMatch(/PX-|Подготовить тестовые данные/)
  } finally { await memberContext.close() }

  owner.json('tasks:archive', data.id)
  expect(detail(data.id).completed).toBeFalsy()
  await page.goto('/tasks/' + data.id)
  await expect(page.getByText('Не выполнена', { exact: true })).toBeVisible()
  await expect(page.getByRole('button', { name: 'Готово', exact: true })).toHaveCount(0)
  await expect(page.locator('#relation-' + target.id)).toBeVisible()
  await page.screenshot({ path: info.outputPath('sa-120-archive.png'), fullPage: true })
  await page.goto(board)
  await page.locator('#task-title-' + target.id).click()
  await expect(panel.getByRole('region', { name: 'Связанные задачи' })).toBeVisible()
  await page.screenshot({ path: info.outputPath('sa-120-panel-open.png') })
  await finishButton.click()
  const reopenButton = panel.getByRole('button', { name: 'Вернуть в работу', exact: true })
  await expect(reopenButton).toBeVisible()
  expect((await reopenButton.boundingBox())?.width).toBe(before?.width)
  await page.screenshot({ path: info.outputPath('sa-120-panel-completed.png') })
  await page.setViewportSize({ width: 390, height: 840 })
  await expect(reopenButton).toBeVisible()
  const mobilePanelButton = await reopenButton.boundingBox()
  expect(mobilePanelButton!.x + mobilePanelButton!.width).toBeLessThan(390)
  await page.screenshot({ path: info.outputPath('sa-120-panel-mobile.png') })
  await page.setViewportSize({ width: 1440, height: 900 })
  owner.json('tasks:restore', data.id)
  checkDone(target.id)
  expect(detail(target.id).placements).toEqual(placements)
  expect(links()).toEqual(originalLinks)

  await page.goto(otherBoard)
  const targetToggle = page.getByRole('button', { name: 'Вернуть в работу «' + target.name + '»', exact: true })
  await expect(targetToggle).toBeVisible()
  await page.reload()
  await expect(targetToggle).toBeVisible()
  await targetToggle.focus()
  await page.keyboard.press('Space')
  await expect(page.getByRole('button', { name: 'Отметить выполненной «' + target.name + '»' })).toBeVisible()
  await expect(panel).toHaveCount(0)
  expect(detail(target.id).completed).toBeFalsy()
  expect(owner.run('tasks:complete', target.id).status).not.toBe(0)
  finish(data.id)
  await page.goto(permalink)
  await page.setViewportSize({ width: 390, height: 840 })
  await page.emulateMedia({ colorScheme: 'light' })
  const mobileDone = page.getByRole('button', { name: 'Готово', exact: true })
  const mobileReopen = page.getByRole('button', { name: 'Вернуть в работу', exact: true })
  const openWidth = (await mobileDone.boundingBox())?.width
  await page.screenshot({ path: info.outputPath('sa-120-mobile-open.png'), fullPage: true })
  await mobileDone.click()
  await expect(mobileReopen).toBeVisible()
  expect((await mobileReopen.boundingBox())?.width).toBe(openWidth)
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBe(390)
  expect(await mobileReopen.evaluate(el => el.scrollWidth <= el.clientWidth)).toBe(true)
  await page.screenshot({ path: info.outputPath('sa-120-mobile-completed.png'), fullPage: true })
  reopen(form.id)
  checkDone(target.id)
  await mobileReopen.click()
  await mobileDone.click()
  await expect(page.getByRole('alert').getByRole('link', { name: /Сверстать форму/ })).toBeVisible()
  finish(form.id)

  await page.getByRole('button', { name: 'Отметить выполненной «Проверить сообщение об ошибке»' }).click()
  await expect(page.getByText('1 из 2 выполнена')).toBeVisible()
  await expect(page).toHaveURL(new RegExp(permalink + '$'))
  await page.getByRole('link', { name: /Проверить сообщение об ошибке/ }).click()
  await expect(mobileReopen).toBeVisible()
  expect(detail(first.id).placements).toEqual([])
  finish(second.id)
  await page.goto(permalink)
  await expect(page.getByText('2 из 2 выполнены')).toBeVisible()
  await expect(mobileDone).toBeVisible()
  await expect(page.locator('#relation-' + form.id)).toBeVisible()
  await page.screenshot({ path: info.outputPath('sa-120-subtasks.png'), fullPage: true })
  await mobileDone.click()
  await expect(mobileReopen).toBeVisible()

  await page.setViewportSize({ width: 1440, height: 900 })
  await page.emulateMedia({ colorScheme: 'dark' })
  await page.goto(board)
  await page.getByRole('button', { name: 'Список', exact: true }).click()
  await page.getByLabel('Поиск по названию, описанию или ID').fill('Проверить')
  await page.getByRole('button', { name: 'Фильтры', exact: true }).click()
  await page.getByRole('radio', { name: 'Выполненные', exact: true }).check()
  await page.screenshot({ path: info.outputPath('sa-120-filters.png') })
  await page.getByRole('button', { name: 'Применить' }).click()
  const list = page.getByRole('table', { name: 'Задачи проекта' })
  await expect(list.getByRole('button', { name: target.name, exact: true })).toBeVisible()
  await expect(list.getByRole('button', { name: other.name, exact: true })).toHaveCount(0)
  expect(owner.json<ProjectBoard>('projects:board', site.id, '--filter=completion:is:open', '--filter=section:is:' + done.id)
    .sections.flatMap(section => section.tasks.map(task => task.id))).toEqual([other.id])
  await page.screenshot({ path: info.outputPath('sa-120-list.png') })
  await page.getByRole('button', { name: /Сохранить вид/ }).click()
  const save = page.getByRole('dialog')
  await save.locator('input:not([type=checkbox])').fill('Выполненные проверки')
  await save.getByRole('button', { name: 'Сохранить', exact: true }).click()
  await expect(save).not.toBeVisible()
  const saved = owner.json<ProjectBoard>('projects:board', site.id, '--saved-view=Выполненные проверки')
  expect(saved.sections.flatMap(section => section.tasks.map(task => task.id))).toEqual([target.id])
  await list.getByRole('button', { name: 'Вернуть в работу «' + target.name + '»', exact: true }).click()
  await expect(list.getByRole('button', { name: target.name, exact: true })).toHaveCount(0)
  expect(detail(target.id).placements).toEqual(placements)
  expect(links()).toEqual(originalLinks)
})


test('Связанная панель и карточка используют один подтверждённый статус', async ({ page }) => {
  const owner = client(process.env.STASIS_E2E_TOKEN)
  const project = owner.json<Project>('projects:create', 'Проверка синхронизации', '--code=SYNC')
  const [column] = owner.json<ProjectBoard>('projects:board', project.id).sections
  const parent = owner.json<BoardTask>('tasks:create', project.id, column.id, 'Проверить отправку')
  const blocker = owner.json<BoardTask>('tasks:create', project.id, column.id, 'Сверстать форму')
  owner.json('tasks:relation-add', parent.id, blocker.id, 'waits_for')
  const child = owner.json<TaskDetails>('tasks:subtask-create', parent.id, 'Проверить ответ')
  owner.json('tasks:subtask-place', child.id, '--project=' + project.id, '--section=' + column.id)

  await page.setViewportSize({ width: 1440, height: 900 })
  const board = '/projects/' + project.id + '/board'
  await signIn(page, 'board-owner', board)
  const panel = page.locator('#task-panel')
  const card = (name: string) => page.locator('#project-kanban .task-card').filter({ hasText: name })
  const panelDone = panel.getByRole('button', { name: 'Готово', exact: true })
  const panelReopen = panel.getByRole('button', { name: 'Вернуть в работу', exact: true })
  const selectTask = (id: number) => page.locator('#task-title-' + id).click()

  async function write(id: number, completed: boolean, action: () => Promise<void>) {
    const response = page.waitForResponse(item =>
      item.url().endsWith('/api/tasks/' + id + '/completion') && item.request().method() === 'PUT')
    await action()
    const result = await response
    expect(result.request().postDataJSON()).toEqual({ completed })
    return result
  }

  await selectTask(parent.id)
  await panel.locator('#relation-' + blocker.id).click()
  await expect(panel.getByRole('heading', { name: blocker.name, exact: true })).toBeVisible()
  await expect(panelDone).toBeVisible()
  await panel.getByRole('tab', { name: 'Комментарии' }).click()
  const draft = panel.getByRole('textbox', { name: 'Комментарий' })
  await draft.fill('Черновик, который должен сохраниться')
  const completeCard = card(blocker.name).getByRole('button', { name: 'Отметить выполненной «' + blocker.name + '»' })
  const reopenCard = card(blocker.name).getByRole('button', { name: 'Вернуть в работу «' + blocker.name + '»' })
  const completed = await write(blocker.id, true, () => completeCard.click())
  expect(completed.status()).toBe(200)
  await expect(reopenCard).toBeVisible()
  expect(owner.json<TaskDetails>('tasks:show', blocker.id).completed).toBe(true)
  await expect(panelReopen).toBeVisible()
  await expect(draft).toHaveValue('Черновик, который должен сохраниться')
  expect((await write(blocker.id, false, () => panelReopen.click())).status()).toBe(200)
  await expect(panelDone).toBeVisible()
  await expect(completeCard).toBeVisible()
  await expect(draft).toHaveValue('Черновик, который должен сохраниться')
  expect(owner.json<TaskDetails>('tasks:show', blocker.id).completed).toBeFalsy()

  await panel.getByRole('tab', { name: 'Описание' }).click()
  await panel.locator('#relation-' + parent.id).click()
  await expect(panel.locator('#relation-' + blocker.id)).toBeFocused()
  await expect(page).toHaveURL(new RegExp(board + '$'))
  expect((await write(parent.id, true, () => panelDone.click())).status()).toBe(409)
  await expect(panel.getByRole('alert').getByRole('link', { name: /Сверстать форму/ })).toBeVisible()
  await expect(panelDone).toBeVisible()

  await panel.locator('#subtask-' + child.id).click()
  await expect(panel.getByRole('heading', { name: child.name, exact: true })).toBeVisible()
  const completeChild = card(child.name).getByRole('button', { name: 'Отметить выполненной «' + child.name + '»' })
  expect((await write(child.id, true, () => completeChild.click())).status()).toBe(200)
  await expect(panelReopen).toBeVisible()
  await panel.getByRole('link', { name: /Проверить отправку/ }).click()
  await expect(panel.locator('#subtask-' + child.id)).toBeFocused()
  await expect(panel.getByText('1 из 1 выполнена')).toBeVisible()
  const reopenChild = panel.getByRole('button', { name: 'Вернуть в работу «' + child.name + '»' })
  expect((await write(child.id, false, () => reopenChild.click())).status()).toBe(200)
  await expect(panel.getByText('0 из 1 выполнены')).toBeVisible()
  await expect(completeChild).toBeVisible()
  expect(owner.json<TaskDetails>('tasks:show', child.id).completed).toBeFalsy()
})


test('Клавиатурный фокус остаётся на кнопке выполнения после PUT', async ({ page }) => {
  const owner = client(process.env.STASIS_E2E_TOKEN)
  const project = owner.json<Project>('projects:create', 'Проверка клавиатуры', '--code=KEY')
  const [column] = owner.json<ProjectBoard>('projects:board', project.id).sections
  const task = owner.json<BoardTask>('tasks:create', project.id, column.id, 'Проверить клавиатуру')
  await signIn(page, 'board-owner', '/tasks/' + task.id)
  const done = page.getByRole('button', { name: 'Готово', exact: true })
  const reopen = page.getByRole('button', { name: 'Вернуть в работу', exact: true })
  const completionPath = '/api/tasks/' + task.id + '/completion'
  const isWrite = (request: { url(): string; method(): string }) => request.url().endsWith(completionPath) && request.method() === 'PUT'
  const bodies: { completed: boolean }[] = []
  page.on('request', request => { if (isWrite(request)) bodies.push(request.postDataJSON()) })

  let unblock!: () => void
  const waiting = new Promise<void>(resolve => { unblock = resolve })
  await page.route('**' + completionPath, async route => {
    await waiting
    await route.continue()
  }, { times: 1 })
  const firstRequest = page.waitForRequest(isWrite)
  const firstResponse = page.waitForResponse(response => isWrite(response.request()))
  try {
    await done.focus()
    await page.keyboard.press('Space')
    await firstRequest
    await page.keyboard.press('Space')
  } finally {
    unblock()
  }
  expect((await firstResponse).status()).toBe(200)
  await expect(reopen).toBeFocused()
  expect(bodies).toEqual([{ completed: true }])

  const secondResponse = page.waitForResponse(response => isWrite(response.request()))
  await page.keyboard.press('Space')
  expect((await secondResponse).status()).toBe(200)
  await expect(done).toBeFocused()
  expect(bodies).toEqual([{ completed: true }, { completed: false }])
  expect(owner.json<TaskDetails>('tasks:show', task.id).completed).toBeFalsy()

  let allowMoved!: () => void
  const moved = new Promise<void>(resolve => { allowMoved = resolve })
  await page.route('**' + completionPath, async route => {
    await moved
    await route.continue()
  }, { times: 1 })
  const thirdRequest = page.waitForRequest(isWrite)
  const thirdResponse = page.waitForResponse(response => isWrite(response.request()))
  const edit = page.getByRole('button', { name: 'Редактировать', exact: true })
  try {
    await page.keyboard.press('Space')
    await thirdRequest
    // Simulate the user moving focus while the write is still pending.
    await edit.focus()
  } finally {
    allowMoved()
  }
  expect((await thirdResponse).status()).toBe(200)
  await expect(reopen).toBeVisible()
  await expect(edit).toBeFocused()
})


for (const view of ['Доска', 'Список'] as const) {
  test('Фокус после поиска и записи · ' + view, async ({ page }) => {
    const owner = client(process.env.STASIS_E2E_TOKEN)
    const project = owner.json<Project>('projects:create', 'Проверка поиска · ' + view, view === 'Доска' ? '--code=FOCB' : '--code=FOCL')
    const [column] = owner.json<ProjectBoard>('projects:board', project.id).sections
    const task = owner.json<BoardTask>('tasks:create', project.id, column.id, 'Сверстать форму')
    owner.json('tasks:create', project.id, column.id, 'Лишняя задача')
    await page.setViewportSize({ width: 1440, height: 900 })
    await signIn(page, 'board-owner', '/projects/' + project.id + '/board')
    await page.getByRole('button', { name: view, exact: true }).click()
    const search = page.getByRole('textbox', { name: 'Поиск по названию, описанию или ID' })
    await search.fill(task.name)
    const result = page.locator(view === 'Доска' ? '#project-kanban' : '#project-task-list')
    const done = result.getByRole('button', { name: 'Отметить выполненной «Сверстать форму»', exact: true })
    const reopen = result.getByRole('button', { name: 'Вернуть в работу «Сверстать форму»', exact: true })
    await expect(page.getByText('1 задача', { exact: true })).toBeVisible()
    await expect(done).toBeVisible()
    await expect(result.getByText('Лишняя задача', { exact: true })).toHaveCount(0)

    const matchSearch = (url: URL) => url.pathname === '/api/projects/' + project.id + '/board' && url.searchParams.get('query') === task.name
    async function space(completed: boolean, moveFocus = false) {
      let release!: () => void
      const wait = new Promise<void>(resolve => { release = resolve })
      await page.route(matchSearch, async route => {
        await wait
        await route.continue()
      }, { times: 1 })
      const refreshStarted = page.waitForRequest(request => matchSearch(new URL(request.url())))
      const refreshFinished = page.waitForResponse(response => matchSearch(new URL(response.url())))
      const write = page.waitForResponse(response => response.url().endsWith('/api/tasks/' + task.id + '/completion') && response.request().method() === 'PUT')
      const next = completed ? reopen : done
      try {
        await page.keyboard.press('Space')
        const response = await write
        expect(response.status()).toBe(200)
        expect(response.request().postDataJSON()).toEqual({ completed })
        await refreshStarted
        await expect(next).toBeFocused()
        if (moveFocus) await search.focus()
      } finally {
        release()
      }
      expect((await refreshFinished).status()).toBe(200)
      await expect(page.getByText('1 задача', { exact: true })).toBeVisible()
      await expect(moveFocus ? search : next).toBeFocused()
    }
    await done.focus()
    await space(true)
    await space(false)
    expect(owner.json<TaskDetails>('tasks:show', task.id).completed).toBeFalsy()
    await space(true, true)
    expect(owner.json<TaskDetails>('tasks:show', task.id).completed).toBe(true)
    for (const completed of [false, true]) {
      const write = page.waitForResponse(response => response.url().endsWith('/api/tasks/' + task.id + '/completion') && response.request().method() === 'PUT')
      await (completed ? done : reopen).click()
      const response = await write
      expect(response.status()).toBe(200)
      expect(response.request().postDataJSON()).toEqual({ completed })
      await expect(completed ? reopen : done).toBeVisible()
    }
  })
}

test('Сохранённое представление обновляет поиск, условия и подзадачу без потери фокуса', async ({ page }) => {
  const owner = client(process.env.STASIS_E2E_TOKEN)
  const project = owner.json<Project>('projects:create', 'Проверка представления', '--code=FVIEW')
  const [todo, active] = owner.json<ProjectBoard>('projects:board', project.id).sections
  const parent = owner.json<BoardTask>('tasks:create', project.id, todo.id, 'Проверить форму')
  const child = owner.json<TaskDetails>('tasks:subtask-create', parent.id, 'Проверить ответ')
  owner.json('tasks:subtask-place', child.id, '--project=' + project.id, '--section=' + todo.id)
  owner.json('tasks:create', project.id, active.id, 'Проверить постороннее')
  const url = '/projects/' + project.id + '/board'
  await signIn(page, 'board-owner', url)
  const search = page.getByRole('textbox', { name: 'Поиск по названию, описанию или ID' })
  await search.fill('Проверить')
  await page.getByRole('button', { name: 'Фильтры', exact: true }).click()
  await page.getByRole('button', { name: /Добавить условие/ }).click()
  await page.getByRole('combobox', { name: 'Значение условия 1' }).selectOption(String(todo.id))
  await page.getByRole('button', { name: 'Применить' }).click()
  await expect(page.getByText('2 задачи', { exact: true })).toBeVisible()
  await page.getByRole('button', { name: /Сохранить вид/ }).click()
  const save = page.getByRole('dialog')
  await save.getByLabel('Название', { exact: true }).fill('Проверки в очереди')
  await save.getByRole('button', { name: 'Сохранить', exact: true }).click()
  await expect(save).not.toBeVisible()
  await page.reload()
  await page.getByRole('button', { name: /Представления/ }).click()
  await page.getByRole('button', { name: /Проверки в очереди/ }).click()
  await expect(search).toHaveValue('Проверить')
  await expect(page.getByText('2 задачи', { exact: true })).toBeVisible()
  const board = page.locator('#project-kanban')
  await expect(board.getByText('Проверить постороннее', { exact: true })).toHaveCount(0)

  const panel = page.locator('#task-panel')
  await board.getByRole('button', { name: parent.name, exact: true }).click()
  const childDone = panel.getByRole('button', { name: 'Отметить выполненной «Проверить ответ»', exact: true })
  const childReopen = panel.getByRole('button', { name: 'Вернуть в работу «Проверить ответ»', exact: true })
  await expect(childDone).toBeVisible()
  const thisQuery = (url: URL) => url.pathname === '/api/projects/' + project.id + '/board' && url.searchParams.get('query') === 'Проверить'
  let resumeOld!: () => void
  const blocked = new Promise<void>(resolve => { resumeOld = resolve })
  let oldSnapshot!: () => void
  const oldReady = new Promise<void>(resolve => { oldSnapshot = resolve })
  await page.route(thisQuery, async route => {
    const response = await route.fetch()
    oldSnapshot()
    await blocked
    await route.fulfill({ response }).catch(() => undefined)
  }, { times: 1 })
  try {
    await childDone.click()
    await oldReady
    await expect(panel.getByText('1 из 1 выполнена')).toBeVisible()
    await expect(board.getByRole('button', { name: 'Вернуть в работу «Проверить ответ»' })).toBeVisible()
    const newest = page.waitForResponse(response => thisQuery(new URL(response.url())))
    await childReopen.click()
    expect((await newest).status()).toBe(200)
    await expect(childDone).toBeFocused()
    await expect(panel.getByText('0 из 1 выполнены')).toBeVisible()
  } finally {
    resumeOld()
  }
  await expect(board.getByRole('button', { name: 'Отметить выполненной «Проверить ответ»' })).toBeVisible()
  expect(owner.json<TaskDetails>('tasks:show', child.id).completed).toBeFalsy()

  await page.getByRole('button', { name: /Фильтры/ }).click()
  await page.getByRole('radio', { name: 'Открытые', exact: true }).check()
  await page.getByRole('button', { name: 'Применить' }).click()
  await expect(page.getByText('2 задачи', { exact: true })).toBeVisible()
  await board.getByRole('button', { name: 'Отметить выполненной «Проверить форму»', exact: true }).click()
  await expect(board.getByRole('button', { name: parent.name, exact: true })).toHaveCount(0)
  await expect(page.getByText('1 задача', { exact: true })).toBeVisible()

  await page.route(thisQuery, route => route.fulfill({ status: 503, json: { error: 'unavailable' } }), { times: 1 })
  await board.getByRole('button', { name: 'Отметить выполненной «Проверить ответ»', exact: true }).click()
  await expect(page.getByRole('alert').getByText('Не удалось получить результаты поиска.')).toBeVisible()
  await expect(board.getByRole('button', { name: child.name, exact: true })).toHaveCount(0)
  await page.getByRole('button', { name: 'Повторить', exact: true }).click()
  await expect(page.getByRole('heading', { name: 'Задачи не найдены' })).toBeVisible()
})


test('После отзыва доступа результат поиска не остаётся на экране', async ({ page }) => {
  const owner = client(process.env.STASIS_E2E_TOKEN)
  const member = client(process.env.STASIS_E2E_MEMBER_TOKEN)
  const { id: memberId } = member.json<{ id: number }>('whoami')
  const project = owner.json<Project>('projects:create', 'Проверка прав поиска', '--code=FACL')
  const [column] = owner.json<ProjectBoard>('projects:board', project.id).sections
  const task = owner.json<BoardTask>('tasks:create', project.id, column.id, 'Закрываем видимость')
  owner.json('projects:members:add', project.id, 'board-member')
  await signIn(page, 'board-member', '/projects/' + project.id + '/board')
  await page.getByRole('textbox', { name: 'Поиск по названию, описанию или ID' }).fill(task.name)
  const board = page.locator('#project-kanban')
  const done = board.getByRole('button', { name: 'Отметить выполненной «Закрываем видимость»', exact: true })
  await expect(done).toBeVisible()
  const matching = (url: URL) => url.pathname === '/api/projects/' + project.id + '/board' && url.searchParams.get('query') === task.name
  await page.route(matching, async route => {
    owner.json('projects:members:remove', project.id, memberId)
    await route.continue()
  }, { times: 1 })
  const denied = page.waitForResponse(response => matching(new URL(response.url())))
  await done.click()
  expect((await denied).status()).toBe(404)
  await expect(page.getByRole('alert').getByText('Проект недоступен.')).toBeVisible()
  await expect(page.getByText(task.name, { exact: true })).toHaveCount(0)
})

