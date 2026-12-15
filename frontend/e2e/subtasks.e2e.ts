import { spawnSync } from 'node:child_process'
import { fileURLToPath } from 'node:url'
import { expect, test, type Page } from '@playwright/test'
import type { BoardTask, Project, ProjectBoard, TaskDetails } from '../src/projectApi'

const cliFile = fileURLToPath(new URL('../../cli/stasis', import.meta.url))
const compose = JSON.parse(process.env.STASIS_E2E_COMPOSE_ARGS ?? '[]') as string[]
const isolated = compose[0] === '-p' && /^stasis-subtasks-e2e-[a-f0-9]{8}$/.test(compose[1] ?? '')

function client(login: string, token: string | undefined) {
  const base = new URL(process.env.STASIS_E2E_URL!)
  if (!isolated || base.hostname !== '127.0.0.1' || !base.port || base.port === '8080' || !/^[0-9a-f]{64}$/.test(token ?? '')) {
    throw new Error('Для теста подзадач требуется изолированный стенд и тестовый токен.')
  }
  const run = (...args: (string | number)[]) => spawnSync('php', [cliFile, ...args.map(String), '--json', '--no-interaction'], {
    env: { ...process.env, STASIS_API_URL: new URL('api', base).href, STASIS_TOKEN: token },
    encoding: 'utf8',
    timeout: 15_000,
  })
  function json<T>(...args: (string | number)[]): T {
    const result = run(...args)
    if (result.error || result.status !== 0) throw new Error('Ошибка тестовой команды ' + args[0] + ': ' + (result.error?.message ?? result.stderr))
    return JSON.parse(result.stdout) as T
  }
  expect(json<{ login: string }>('whoami').login).toBe(login)
  return { json, run }
}

async function signIn(page: Page, login: string, url: string) {
  await page.goto(url)
  await page.getByLabel('Логин', { exact: true }).fill(login)
  await page.getByLabel('Пароль', { exact: true }).fill(process.env.STASIS_E2E_PASSWORD!)
  await page.getByRole('button', { name: 'Войти' }).click()
  await expect(page.getByRole('button', { name: 'Выйти' })).toBeVisible()
}

test.skip(!isolated, 'Запускается через tools/board-stand.ps1 -Stand Subtasks.')

test('CLI, панель, постоянные ссылки, ограниченный доступ и последствия удаления', async ({ browser, page }, info) => {
  test.setTimeout(120_000)
  await page.setViewportSize({ width: 1440, height: 900 })
  await page.emulateMedia({ colorScheme: 'dark' })
  const owner = client('board-owner', process.env.STASIS_E2E_TOKEN)
  const limited = client('board-member', process.env.STASIS_E2E_MEMBER_TOKEN)
  const site = owner.json<Project>('projects:create', 'Сайт студии', '--code=UX')
  const demo = owner.json<Project>('projects:create', 'Демоверсия', '--code=DV')
  owner.json('projects:members:add', demo.id, 'board-member')
  const [todo, working] = owner.json<ProjectBoard>('projects:board', site.id).sections
  const [demoTodo] = owner.json<ProjectBoard>('projects:board', demo.id).sections
  const parent = owner.json<BoardTask>('tasks:create', site.id, working.id, 'Подготовить форму обратной связи', '--description=Собрать поля формы и проверить отправку на тестовом сайте.')
  owner.json('tasks:place', site.id, parent.id, demo.id, demoTodo.id)
  const first = owner.json<TaskDetails>('tasks:subtask-create', parent.id, 'Сверстать поля формы', '--description=Имя, почта и сообщение')
  const second = owner.json<TaskDetails>('tasks:subtask-create', parent.id, 'Проверить отправку формы')
  const detail = (taskId: number) => owner.json<TaskDetails>('tasks:show', taskId)
  const boardPath = '/projects/' + site.id + '/board'
  const panel = page.locator('#task-panel')
  const subtaskLink = (task: TaskDetails) => panel.getByRole('link', { name: new RegExp(task.name) })
  const parentCard = page.locator('#task-title-' + parent.id)

  expect(owner.json<ProjectBoard>('projects:board', site.id).sections.flatMap(s => s.tasks.map(t => t.id))).toEqual([parent.id])
  expect(limited.json<TaskDetails>('tasks:show', parent.id).subtasks?.map(task => task.id)).toEqual([first.id, second.id])
  await signIn(page, 'board-owner', boardPath)
  await expect(page.locator('#project-kanban .task-card')).toHaveCount(1)
  await page.getByRole('button', { name: 'Список', exact: true }).click()
  await expect(page.locator('#project-task-list .task-list-title')).toHaveCount(1)
  await page.getByRole('button', { name: 'Доска', exact: true }).click()
  await parentCard.click()
  await expect(subtaskLink(second)).toBeVisible()
  await page.screenshot({ path: info.outputPath('sa-6-parent-panel.png') })
  for (const [i, task] of [first, second].entries()) {
    if (i === 0) await subtaskLink(task).click()
    else await subtaskLink(task).press('Enter')
    await expect(panel.getByRole('heading', { name: task.name, exact: true })).toBeVisible()
    await expect(page).toHaveURL(new RegExp(boardPath + '$'))
    await panel.getByRole('link', { name: new RegExp(parent.name) }).press('Enter')
    await expect(subtaskLink(task)).toBeFocused()
  }

  await page.reload()
  expect(detail(parent.id).subtasks?.map(task => task.id)).toEqual([first.id, second.id])
  expect(detail(first.id).parent?.id).toBe(parent.id)
  expect(detail(second.id).parent?.id).toBe(parent.id)
  await page.setViewportSize({ width: 390, height: 900 })
  await page.emulateMedia({ colorScheme: 'light' })
  await page.goto('/tasks/' + parent.id)
  await expect(page.getByRole('link', { name: new RegExp(first.name) })).toBeVisible()
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBe(390)
  await page.screenshot({ path: info.outputPath('sa-6-mobile-parent.png'), fullPage: true })
  await page.getByRole('link', { name: new RegExp(second.name) }).click()
  await expect(page).toHaveURL(new RegExp('/tasks/' + second.id + '$'))
  await expect(page.getByRole('heading', { name: second.name, exact: true })).toBeVisible()
  await page.screenshot({ path: info.outputPath('sa-6-mobile-child.png'), fullPage: true })
  await page.getByRole('link', { name: new RegExp(parent.name) }).click()
  await expect(page.locator('#subtask-' + second.id)).toBeFocused()
  await page.goto('/tasks/' + first.id)
  await page.getByRole('button', { name: 'Добавить на доску', exact: true }).click()
  const placement = page.getByRole('dialog', { name: 'Добавить на доску' })
  await placement.getByRole('combobox', { name: 'Проект', exact: true }).selectOption(String(site.id))
  await placement.getByRole('combobox', { name: 'Колонка', exact: true }).selectOption(String(todo.id))
  await page.screenshot({ path: info.outputPath('sa-6-mobile-placement.png') })
  await placement.getByRole('button', { name: 'Добавить', exact: true }).click()
  await expect(placement).not.toBeVisible()
  expect(detail(first.id).placements[0]?.sectionId).toBe(todo.id)
  expect(detail(first.id).parent?.id).toBe(parent.id)

  const memberContext = await browser.newContext({ baseURL: process.env.STASIS_E2E_URL, viewport: { width: 1440, height: 900 }, colorScheme: 'dark' })
  try {
    const member = await memberContext.newPage()
    await signIn(member, 'board-member', '/projects/' + demo.id + '/board')
    await member.locator('#task-title-' + parent.id).click()
    await expect(member.locator('#task-panel').getByRole('link', { name: new RegExp(second.name) })).toBeVisible()
    await expect(member.locator('#task-panel')).not.toContainText(first.name)
    await expect(member.locator('.relationship-badge')).toHaveText('1')
    expect(limited.json<TaskDetails>('tasks:show', parent.id).subtasks?.map(task => task.id)).toEqual([second.id])
    expect(limited.run('tasks:show', first.id).status).not.toBe(0)
    await member.screenshot({ path: info.outputPath('sa-6-limited-board.png') })
  } finally { await memberContext.close() }

  await page.setViewportSize({ width: 1440, height: 900 })
  await page.emulateMedia({ colorScheme: 'dark' })
  const existing = owner.json<BoardTask>('tasks:create', site.id, todo.id, 'Уточнить текст согласия')
  const oldPlacement = detail(existing.id).placements
  await page.goto('/tasks/' + parent.id)
  await page.getByLabel('Добавить подзадачу').click()
  await page.getByRole('button', { name: 'Привязать задачу…' }).click()
  const linkDialog = page.getByRole('dialog', { name: 'Привязать задачу' })
  await linkDialog.getByLabel('Название, ключ или ID').fill('UX-' + existing.id)
  await linkDialog.getByRole('radio').check()
  await linkDialog.getByRole('button', { name: 'Привязать', exact: true }).click()
  await expect(page.locator('#subtask-' + existing.id)).toBeVisible()
  expect(detail(existing.id).placements).toEqual(oldPlacement)
  await page.getByLabel('Действия подзадачи «' + existing.name + '»').click()
  await page.getByRole('button', { name: 'Отсоединить…', exact: true }).click()
  const detach = page.getByRole('dialog', { name: 'Отсоединить подзадачу?' })
  await expect(detach.getByRole('button', { name: 'Отмена' })).toBeFocused()
  await page.keyboard.press('Escape')
  await expect(detach).toBeHidden()
  expect(detail(existing.id).parent?.id).toBe(parent.id)
  owner.json('tasks:subtask-detach', parent.id, existing.id)
  expect(detail(existing.id).parent).toBeUndefined()
  expect(detail(existing.id).placements).toEqual(oldPlacement)

  await page.getByLabel('Добавить подзадачу').click()
  await page.getByRole('button', { name: 'Создать подзадачу…' }).click()
  const create = page.getByRole('dialog', { name: 'Создать подзадачу' })
  await create.getByRole('button', { name: 'Создать', exact: true }).click()
  await expect(create.getByRole('alert')).toHaveText('Введите название подзадачи.')
  await create.getByLabel('Название', { exact: true }).fill('Подготовить тестовые адреса')
  await create.getByRole('button', { name: 'Создать', exact: true }).click()
  await expect(create).toBeHidden()
  const third = detail(parent.id).subtasks?.find(task => task.name === 'Подготовить тестовые адреса')
  expect(third?.placements).toEqual([])
  await page.getByLabel('Действия подзадачи «Подготовить тестовые адреса»').click()
  await page.getByRole('button', { name: 'Отсоединить…', exact: true }).click()
  const detachInternal = page.getByRole('dialog', { name: 'Отсоединить подзадачу', exact: true })
  await detachInternal.getByRole('combobox', { name: 'Проект', exact: true }).selectOption(String(site.id))
  await detachInternal.getByRole('combobox', { name: 'Колонка', exact: true }).selectOption(String(todo.id))
  await detachInternal.getByRole('button', { name: 'Отсоединить', exact: true }).click()
  await expect(detachInternal).toBeHidden()
  expect(detail(third!.id).parent).toBeUndefined()
  expect(detail(third!.id).placements[0]?.sectionId).toBe(todo.id)

  await page.goto(boardPath)
  await page.locator('#task-actions-' + parent.id).click()
  await page.getByRole('menuitem', { name: 'Архивировать задачу', exact: true }).click()
  const archive = page.getByRole('dialog', { name: 'Архивировать задачу?' })
  await expect(archive).toContainText('Подзадачи без своего размещения уйдут в архив')
  await archive.getByRole('button', { name: 'Архивировать', exact: true }).click()
  await expect(parentCard).toBeHidden()
  expect(detail(second.id).archivedAt).toBeDefined()
  expect(detail(first.id).archivedAt).toBeUndefined()
  owner.json('tasks:restore', parent.id)
  expect(detail(second.id).archivedAt).toBeUndefined()
  owner.json('tasks:archive', parent.id)

  await page.goto('/tasks/' + parent.id)
  await page.getByRole('button', { name: 'Действия задачи «' + parent.name + '»' }).click()
  await page.getByRole('menuitem', { name: 'Удалить навсегда…' }).click()
  const deletion = page.getByRole('dialog', { name: 'Удалить задачу навсегда?' })
  await expect(deletion).toContainText(second.name)
  await expect(deletion).not.toContainText(first.name)
  await page.screenshot({ path: info.outputPath('sa-6-delete-confirm.png') })
  await deletion.getByRole('button', { name: 'Удалить навсегда', exact: true }).click()
  await expect(deletion).toBeHidden()
  expect(owner.run('tasks:show', second.id).status).not.toBe(0)
  expect(detail(first.id).parent).toBeUndefined()
  expect(detail(first.id).placements[0]?.sectionId).toBe(todo.id)
  await page.goto('/tasks/' + second.id)
  await expect(page.getByRole('alert')).toHaveText('Задача недоступна.')

  const cliParent = owner.json<BoardTask>('tasks:create', site.id, working.id, 'Проверка удаления через CLI')
  const cliChild = owner.json<TaskDetails>('tasks:subtask-create', cliParent.id, 'Проверить предупреждение об удалении')
  owner.json('tasks:archive', cliParent.id)
  expect(owner.run('tasks:delete', cliParent.id).status).not.toBe(0)
  expect(detail(cliChild.id).archivedAt).toBeDefined()
  const removed = owner.run('tasks:delete', cliParent.id, '--yes')
  expect(removed.status).toBe(0)
  expect(removed.stderr).toContain('Будет удалена внутренняя подзадача')
  expect(removed.stderr).toContain(cliChild.name)
  expect(owner.run('tasks:show', cliChild.id).status).not.toBe(0)
})
