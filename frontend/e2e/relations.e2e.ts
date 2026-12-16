import { spawnSync } from 'node:child_process'
import { fileURLToPath } from 'node:url'
import { expect, test, type Page } from '@playwright/test'
import type { BoardTask, Project, ProjectBoard, TaskDetails, TaskRelation } from '../src/projectApi'

const cliFile = fileURLToPath(new URL('../../cli/stasis', import.meta.url))
const compose = JSON.parse(process.env.STASIS_E2E_COMPOSE_ARGS ?? '[]') as string[]
const isolated = compose[0] === '-p' && /^stasis-relations-e2e-[a-f0-9]{8}$/.test(compose[1] ?? '')

function client(token: string | undefined) {
  const base = new URL(process.env.STASIS_E2E_URL!)
  if (!isolated || base.hostname !== '127.0.0.1' || !base.port || base.port === '8080' || !/^[0-9a-f]{64}$/.test(token ?? '')) {
    throw new Error('Для теста связей требуется изолированный стенд и тестовый токен.')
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
  return { json, run }
}

async function signIn(page: Page, login: string, url: string) {
  await page.goto(url)
  await page.getByLabel('Логин', { exact: true }).fill(login)
  await page.getByLabel('Пароль', { exact: true }).fill(process.env.STASIS_E2E_PASSWORD!)
  await page.getByRole('button', { name: 'Войти', exact: true }).click()
  await expect(page.getByRole('button', { name: 'Выйти' })).toBeVisible()
}

test.skip(!isolated, 'Запускается через tools/board-stand.ps1 -Stand Relations.')

test('Связь в одной строке, переходы, права, архив и CLI', async ({ browser, page }, info) => {
  test.setTimeout(120_000)
  const owner = client(process.env.STASIS_E2E_TOKEN)
  const member = client(process.env.STASIS_E2E_MEMBER_TOKEN)
  const memberAccount = member.json<{ id: number; login: string }>('whoami')
  expect(owner.json<{ login: string }>('whoami').login).toBe('board-owner')
  expect(memberAccount.login).toBe('board-member')
  const site = owner.json<Project>('projects:create', 'Сайт студии', '--code=UX')
  const demo = owner.json<Project>('projects:create', 'Демоверсия', '--code=DV')
  owner.json('projects:members:add', site.id, 'board-member')
  owner.json('projects:members:add', demo.id, 'board-member')
  const [, inWork, done] = owner.json<ProjectBoard>('projects:board', site.id).sections
  const [todo] = owner.json<ProjectBoard>('projects:board', demo.id).sections
  const a = owner.json<BoardTask>('tasks:create', site.id, inWork.id, 'Сверстать форму', '--description=Собрать поля формы обратной связи.')
  const b = owner.json<BoardTask>('tasks:create', demo.id, todo.id, 'Проверить отправку', '--description=Проверить успешный ответ и сообщение об ошибке.')
  const d = owner.json<BoardTask>('tasks:create', demo.id, todo.id, 'Проверить отправку после обновления и завершить проверку документации')
  owner.json('tasks:place', site.id, a.id, demo.id, todo.id)
  const c = owner.json<TaskDetails>('tasks:subtask-create', a.id, 'Согласовать текст')
  const detail = (taskId: number) => owner.json<TaskDetails>('tasks:show', taskId)
  const links = (taskId: number) => owner.json<TaskRelation[]>('tasks:relations', taskId)
  const originalA = detail(a.id)
  const originalB = detail(b.id)
  const siteBoard = '/projects/' + site.id + '/board'
  const demoBoard = '/projects/' + demo.id + '/board'
  const panel = page.locator('#task-panel')
  const relations = (p: Page) => p.getByRole('region', { name: 'Связанные задачи', exact: true })
  const form = relations(page)
  const search = form.getByRole('combobox', { name: 'Найти связанную задачу' })
  const link = (taskId: number) => form.locator('#relation-' + taskId)
  const permalink = (taskId: number) => '/tasks/' + taskId

  await page.setViewportSize({ width: 1440, height: 900 })
  await page.emulateMedia({ colorScheme: 'dark' })
  await signIn(page, 'board-owner', siteBoard)
  await page.locator('#task-title-' + a.id).click()
  await expect(form.getByLabel('Тип связи', { exact: true })).toBeVisible()
  await page.screenshot({ path: info.outputPath('sa-107-board.png') })
  await search.fill('DV-' + b.id)
  await expect(form.getByRole('option')).toContainText('DV-' + b.id)
  await search.press('Enter')
  await search.press('Tab')
  expect(links(a.id)).toEqual([])
  await search.focus()
  await expect(form.getByRole('option')).toBeVisible()
  await search.press('ArrowDown')
  await search.press('Enter')
  await expect(form.getByLabel('Очистить выбранную задачу')).toBeVisible()
  expect(links(a.id)).toEqual([])
  await form.getByLabel('Тип связи', { exact: true }).press('ArrowDown')
  await expect(form.getByRole('button', { name: 'Блокирует', exact: true })).toBeFocused()
  await page.screenshot({ path: info.outputPath('sa-107-add.png') })
  await page.keyboard.press('Enter')
  await expect(link(b.id).locator('..')).toContainText('Блокирует')
  await link(b.id).press('Enter')
  await expect(panel.getByRole('heading', { name: b.name, exact: true })).toBeVisible()
  await expect(link(a.id).locator('..')).toContainText('Ждёт')
  await link(a.id).press('Enter')
  await expect(link(b.id)).toBeFocused()
  await expect(page).toHaveURL(new RegExp(siteBoard + '$'))

  await page.goto(demoBoard)
  await page.locator('#task-title-' + a.id).click()
  await expect(link(b.id)).toBeVisible()
  await page.setViewportSize({ width: 390, height: 900 })
  await page.emulateMedia({ colorScheme: 'light' })
  await page.goto(permalink(a.id))
  await expect(link(b.id).locator('..').getByText('Блокирует', { exact: true })).toBeVisible()
  await form.getByLabel('Тип связи', { exact: true }).click()
  await form.getByRole('button', { name: 'Связана с', exact: true }).click()
  await search.fill('Проверить отправку после обновления')
  await expect(form.getByRole('option')).toContainText('DV-' + d.id)
  const typeBox = await form.getByLabel('Тип связи: Связана с').boundingBox()
  const searchBox = await search.boundingBox()
  expect(typeBox?.y).toBe(searchBox?.y)
  expect(typeBox!.x).toBeLessThan(searchBox!.x)
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBe(390)
  const truncated = form.getByRole('option').locator('.relation-name')
  expect(await truncated.evaluate(el => el.scrollWidth > el.clientWidth)).toBe(true)
  await page.screenshot({ path: info.outputPath('sa-107-mobile-390.png'), fullPage: true })
  await search.fill('ID ' + c.id)
  await expect(form.getByRole('option')).toContainText('ID ' + c.id)
  await form.getByRole('option').click()
  await expect(link(c.id).locator('..')).toContainText('Связана с')
  await link(c.id).click()
  await expect(page).toHaveURL(new RegExp(permalink(c.id) + '$'))
  await expect(link(a.id).locator('..')).toContainText('Связана с')
  await link(a.id).click()
  await expect(page).toHaveURL(new RegExp(permalink(a.id) + '$'))
  await link(b.id).click()
  await expect(link(a.id).locator('..')).toContainText('Ждёт')
  await page.setViewportSize({ width: 1440, height: 900 })
  await page.screenshot({ path: info.outputPath('sa-107-permalink.png'), fullPage: true })

  const openRemoval = async () => {
    await form.getByLabel('Действия связи с задачей «' + a.name + '»').click()
    await form.getByRole('button', { name: 'Снять связь…', exact: true }).click()
  }
  await openRemoval()
  const confirmation = page.getByRole('dialog', { name: 'Снять связь?' })
  await expect(confirmation.getByRole('button', { name: 'Отмена' })).toBeFocused()
  await page.keyboard.press('Escape')
  await expect(confirmation).toBeHidden()
  expect(links(b.id)[0]?.type).toBe('waits_for')
  await openRemoval()
  await page.screenshot({ path: info.outputPath('sa-107-remove.png') })
  await confirmation.getByRole('button', { name: 'Снять связь', exact: true }).click()
  await expect(link(a.id)).toHaveCount(0)
  expect(links(b.id)).toEqual([])
  expect(detail(a.id)).toEqual(originalA)
  expect(detail(b.id)).toEqual(originalB)

  const added = owner.json<TaskRelation>('tasks:relation-add', b.id, a.id, 'waits_for')
  expect(links(a.id).find(x => x.id === added.id)?.type).toBe('blocks')
  const memberView = await browser.newContext({ baseURL: process.env.STASIS_E2E_URL })
  try {
    const limited = await memberView.newPage()
    await signIn(limited, 'board-member', permalink(a.id))
    await expect(relations(limited).locator('#relation-' + b.id)).toBeVisible()
    const memberSearch = relations(limited).getByRole('combobox')
    await memberSearch.fill('DV-' + d.id)
    await expect(relations(limited).getByRole('option')).toContainText('DV-' + d.id)
    await relations(limited).getByRole('option').click()
    owner.json('projects:members:remove', demo.id, memberAccount.id)
    await relations(limited).getByLabel('Тип связи', { exact: true }).click()
    await relations(limited).getByRole('button', { name: 'Блокирует', exact: true }).click()
    await expect(relations(limited).getByRole('alert')).toHaveText('Задача больше недоступна. Выберите другую.')
    await expect(relations(limited)).not.toContainText(b.name)
    await expect(relations(limited)).not.toContainText('DV-' + d.id)
    expect(member.json<TaskRelation[]>('tasks:relations', a.id).map(item => item.task.id)).toEqual([c.id])
    await limited.getByRole('tab', { name: 'История' }).click()
    await expect(limited.getByRole('list', { name: 'Лента истории' })).toBeVisible()
    await expect(limited.getByRole('list', { name: 'Лента истории' })).not.toContainText(b.name)
    await limited.screenshot({ path: info.outputPath('sa-107-limited.png'), fullPage: true })
    await limited.goto(permalink(b.id))
    await expect(limited.getByRole('alert')).toHaveText('Задача недоступна.')
  } finally { await memberView.close() }

  owner.json('tasks:move', site.id, a.id, done.id)
  expect(detail(a.id).placements.find(placement => placement.projectId === site.id)?.sectionId).toBe(done.id)
  owner.json('tasks:archive', b.id)
  await page.goto(permalink(b.id))
  await expect(form.locator('#relation-' + a.id)).toBeVisible()
  await expect(form.getByRole('combobox')).toHaveCount(0)
  await expect(form.getByLabel(/Действия связи/)).toHaveCount(0)
  await page.screenshot({ path: info.outputPath('sa-107-archive.png'), fullPage: true })
  owner.json('tasks:restore', b.id)
  expect(links(b.id)[0]?.id).toBe(added.id)
  owner.json('tasks:archive', b.id)
  owner.json('tasks:delete', b.id, '--yes')
  expect(links(a.id).map(item => item.task.id)).toEqual([c.id])
  expect(detail(a.id).subtasks?.map(task => task.id)).toEqual([c.id])
  expect(owner.run('tasks:show', b.id).status).not.toBe(0)
});



test('Поиск сохраняет название, похожее на ключ или ID', async ({ page }) => {
  const owner = client(process.env.STASIS_E2E_TOKEN)
  const project = owner.json<Project>('projects:create', 'Проверка поиска связей', '--code=SR')
  const [section] = owner.json<ProjectBoard>('projects:board', project.id).sections
  const anchor = owner.json<BoardTask>('tasks:create', project.id, section.id, 'Открытая задача')
  const target = owner.json<BoardTask>('tasks:create', project.id, section.id, 'Исходное название')
  const expectedKey = 'SR-' + target.id
  await page.setViewportSize({ width: 390, height: 900 })
  await signIn(page, 'board-owner', '/tasks/' + anchor.id)
  const relationSection = page.getByRole('region', { name: 'Связанные задачи', exact: true })
  const search = relationSection.getByRole('combobox', { name: 'Найти связанную задачу' })
  const pickTarget = relationSection.getByRole('option').filter({
    has: page.getByText(expectedKey, { exact: true }),
  })

  for (const [index, title] of ['404', 'Q-987654', 'ID 987654', '000987654', '0'].entries()) {
    owner.json('tasks:edit', target.id, '--name=' + title)
    await search.fill(title)
    await expect(pickTarget.locator('.relation-name')).toHaveText(title)
    const cliMatches = owner.json<TaskDetails[]>('tasks:relation-find', anchor.id, title)
    expect(cliMatches.map(task => task.id)).toContain(target.id)
    if (index === 0) {
      await search.fill(expectedKey.toLowerCase())
      await expect(pickTarget.locator('.relation-name')).toHaveText(title)
      await search.fill('ID 000' + target.id)
      await expect(pickTarget.locator('.relation-name')).toHaveText(title)
    }
  }
  expect(owner.json<TaskRelation[]>('tasks:relations', anchor.id)).toEqual([])
})
