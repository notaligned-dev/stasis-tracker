import { spawnSync } from 'node:child_process'
import { fileURLToPath } from 'node:url'
import { expect, test, type Page } from '@playwright/test'
import type { BoardTask, Project, ProjectBoard, TaskField, TaskFieldDefinition } from '../src/projectApi'

const compose = JSON.parse(process.env.STASIS_E2E_COMPOSE_ARGS ?? '[]') as string[]
const base = new URL(process.env.STASIS_E2E_URL!)
const isolated = compose[0] === '-p' && /^stasis-fields-e2e-[a-f0-9]{8}$/.test(compose[1] ?? '')
  && base.hostname === '127.0.0.1' && !!base.port && base.port !== '8080'
const cliFile = fileURLToPath(new URL('../../cli/stasis', import.meta.url))
const ownerToken = process.env.STASIS_E2E_TOKEN

function cli<T>(...args: (string | number)[]): T {
  if (!isolated || !/^[0-9a-f]{64}$/.test(ownerToken ?? '')) throw new Error('Требуется изолированный стенд полей')
  const result = spawnSync('php', [cliFile, ...args.map(String), '--json', '--no-interaction'], {
    env: { ...process.env, STASIS_API_URL: new URL('api', base).href, STASIS_TOKEN: ownerToken },
    encoding: 'utf8', timeout: 15_000,
  })
  if (result.error || result.status !== 0) throw new Error('Ошибка ' + args[0] + ': ' + (result.error?.message ?? result.stderr))
  return JSON.parse(result.stdout) as T
}

async function signIn(page: Page, login: string, url: string) {
  await page.goto(url)
  await page.getByLabel('Логин', { exact: true }).fill(login)
  await page.getByLabel('Пароль', { exact: true }).fill(process.env.STASIS_E2E_PASSWORD!)
  await page.getByRole('button', { name: 'Войти', exact: true }).click()
  await expect(page.getByRole('button', { name: 'Выйти' })).toBeVisible()
}

test.skip(!isolated, 'Запускается через tools/board-stand.ps1 -Stand Fields.')

test('Оценки релиза, клавиатура и общие поля с ограниченным исполнителем', async ({ browser, page, request }, info) => {
  test.setTimeout(90_000)
  page.setDefaultTimeout(10_000)
  const project = cli<Project>('projects:create', 'Сайт студии', '--code=UX')
  const other = cli<Project>('projects:create', 'Демоверсия', '--code=DV')
  const sections = (p: Project) => cli<ProjectBoard>('projects:board', p.id).sections
  const [todo, active] = sections(project)
  const [sharedColumn] = sections(other)
  cli('projects:members:add', project.id, 'board-member')
  cli('projects:members:add', other.id, 'board-outsider')
  const setupField = (type: string, name: string, ...args: string[]) =>
    cli<TaskFieldDefinition>('projects:field-create', project.id, type, name, ...args)
  const estimate = setupField('duration', 'Оценка времени')
  const score = setupField('number', 'Баллы')
  const assignee = setupField('member', 'Исполнитель')
  const priority = setupField('choice', 'Приоритет', '--option=Обычный', '--option=Высокий')
  const milestone = setupField('choice', 'Майлстоун', '--option=Релиз 0.3', '--option=Релиз 0.4')
  const create = (column: number, title: string) => cli<BoardTask>('tasks:create', project.id, column, title)
  const done = create(todo.id, 'Сверстать форму')
  const form = create(active.id, 'Проверить отправку')
  const copy = create(todo.id, 'Уточнить состав страницы')
  const pending = create(todo.id, 'Повторить проверку')
  const outside = create(todo.id, 'Вне релиза')
  const set = (task: BoardTask, field: TaskFieldDefinition, value: string) => cli('tasks:field-set', task.id, field.key, value)
  const values = (task: BoardTask) => cli<TaskField[]>('tasks:fields', task.id)
  const currentEstimate = (task: BoardTask) => values(task).find(field => field.key === estimate.key)?.value
  for (const task of [done, form, copy, pending]) set(task, milestone, milestone.options![0]!.id)
  set(outside, milestone, milestone.options![1]!.id)
  set(outside, estimate, '45ч')
  set(done, estimate, '90м')
  set(form, estimate, '2ч')
  set(copy, estimate, '2,5')
  set(form, score, '2,5')
  set(form, priority, priority.options![1]!.id)
  const members = cli<{ id: number; login: string }[]>('projects:members:list', project.id)
  set(form, assignee, String(members.find(member => member.login === 'board-member')!.id))
  cli('tasks:place', project.id, form.id, other.id, sharedColumn.id)
  cli('tasks:complete', done.id)
  const saved = await request.post('/api/projects/' + project.id + '/views', {
    headers: { Authorization: 'Bearer ' + ownerToken },
    data: { name: 'Релиз 0.3', shared: true, config: { layout: 'list', fieldKeys: [estimate.key, assignee.key, priority.key],
      filters: [{ field: milestone.key, op: 'is', value: milestone.options![0]!.id }] } },
  })
  expect(saved.status()).toBe(201)
  const board = '/projects/' + project.id + '/board'

  await page.setViewportSize({ width: 1440, height: 900 })
  await page.emulateMedia({ colorScheme: 'dark' })
  await signIn(page, 'board-owner', board)
  const openRelease = async () => {
    await page.getByRole('button', { name: 'Представления', exact: true }).click()
    await page.getByRole('dialog', { name: 'Представления' }).getByRole('button', { name: /^Релиз 0\.3 / }).click()
    await expect(page.getByText('Майлстоун = Релиз 0.3')).toBeVisible()
    await expect(page.getByText('Вне релиза', { exact: true })).toHaveCount(0)
  }
  await openRelease()
  await expect(page.getByText('Всего 6 ч', { exact: true })).toBeVisible()
  await expect(page.getByText('Открытые 4 ч 30 мин', { exact: true })).toBeVisible()
  await expect(page.getByText('Без оценки 1', { exact: true })).toBeVisible()
  await expect(page.getByText('Вне релиза', { exact: true })).toHaveCount(0)

  const editor = page.locator('.duration-editor')
  const input = editor.getByRole('textbox', { name: 'Оценка времени' })
  await page.locator('#estimate-' + form.id).click()
  await input.fill('1:30')
  await expect(editor.getByText('1 ч 30 мин', { exact: true })).toBeVisible()
  await page.screenshot({ path: info.outputPath('sa-119-duration-list-dark.png') })
  await input.press('Tab')
  await expect(page.locator('#estimate-' + copy.id)).toHaveAttribute('aria-expanded', 'true')
  expect(currentEstimate(form)).toBe('90')

  await input.fill('90')
  await expect(editor.getByText('90 ч', { exact: true })).toBeVisible()
  await expect(editor.getByRole('button', { name: 'Сохранить 90 ч' })).toBeVisible()
  await editor.getByRole('button', { name: 'Выбрать 90 мин (1 ч 30 мин)' }).click()
  await expect(page.locator('#estimate-' + copy.id)).toContainText('1 ч 30 мин')
  expect(currentEstimate(copy)).toBe('90')

  await page.locator('#estimate-' + pending.id).click()
  await input.fill('0')
  await input.press('Enter')
  await expect(page.locator('#estimate-' + pending.id)).toContainText('0 мин')
  await expect(page.getByText('Без оценки 0', { exact: true })).toBeVisible()
  await page.locator('#estimate-' + pending.id).click()
  await input.fill('1:90')
  await input.press('Enter')
  await expect(editor.getByRole('alert')).toBeVisible()
  await input.press('Escape')
  expect(currentEstimate(pending)).toBe('0')
  await page.locator('#estimate-' + pending.id).click()
  await editor.getByRole('button', { name: 'Очистить', exact: true }).click()
  await expect(page.getByText('Без оценки 1', { exact: true })).toBeVisible()
  await page.getByRole('textbox', { name: 'Поиск по названию, описанию или ID' }).fill('Сверстать')
  await expect(page.getByText('Всего 1 ч 30 мин', { exact: true })).toBeVisible()
  await expect(page.getByText('Открытые 0 мин', { exact: true })).toBeVisible()
  await page.getByRole('textbox', { name: 'Поиск по названию, описанию или ID' }).clear()
  await page.reload()
  await expect(page.getByRole('button', { name: 'Представления', exact: true })).toBeVisible()
  await expect(page.getByRole('button', { name: 'Вне релиза', exact: true })).toBeVisible()
  await openRelease()
  await expect(page.locator('#estimate-' + form.id)).toHaveText('1 ч 30 мин')
  await expect(page.locator('#estimate-' + copy.id)).toHaveText('1 ч 30 мин')
  await expect(page.getByText('Всего 4 ч 30 мин', { exact: true })).toBeVisible()
  await expect(page.getByText('Открытые 3 ч', { exact: true })).toBeVisible()
  await expect(page.getByText('Без оценки 1', { exact: true })).toBeVisible()

  const peer = await browser.newContext()
  try {
    const reader = await peer.newPage()
    await signIn(reader, 'board-outsider', '/tasks/' + form.id)
    await expect(reader.getByText('Недоступно', { exact: true })).toBeVisible()
    await expect(reader.getByText('board-member', { exact: true })).toHaveCount(0)
    await reader.getByRole('tab', { name: 'История' }).click()
    await expect(reader.getByText('Изменение поля «Исполнитель»', { exact: true })).toHaveCount(0)
  } finally { await peer.close() }

  await page.emulateMedia({ colorScheme: 'light' })
  await page.setViewportSize({ width: 390, height: 844 })
  await page.goto('/tasks/' + form.id)
  await expect(page.getByText('2,5', { exact: true })).toHaveCount(0)
  await expect(page.locator('input[inputmode=decimal]')).toHaveValue('2,5')
  await page.getByRole('button', { name: 'Оценка времени: 1 ч 30 мин', exact: true }).click()
  await input.fill('1,5')
  await expect(editor.getByText('1 ч 30 мин', { exact: true })).toBeVisible()
  const geometry = await editor.boundingBox()
  expect(geometry?.x).toBeGreaterThanOrEqual(0)
  expect((geometry?.x ?? 0) + (geometry?.width ?? 0)).toBeLessThanOrEqual(390)
  await page.screenshot({ path: info.outputPath('sa-119-task-mobile-light.png') })
  await editor.getByRole('button', { name: '30 мин', exact: true }).click()
  expect(currentEstimate(form)).toBe('30')
})

test('Владелец настраивает варианты, участник ищет логин, неверное число сохраняет прежнее значение', async ({ page }) => {
  test.setTimeout(60_000)
  page.setDefaultTimeout(10_000)
  const project = cli<Project>('projects:create', 'Проверка полей', '--code=FLD')
  const board = cli<ProjectBoard>('projects:board', project.id)
  const task = cli<BoardTask>('tasks:create', project.id, board.sections[0]!.id, 'Уточнить приоритет')
  cli('projects:members:add', project.id, 'board-member')
  const score = cli<TaskFieldDefinition>('projects:field-create', project.id, 'number', 'Баллы')
  const member = cli<TaskFieldDefinition>('projects:field-create', project.id, 'member', 'Исполнитель')
  const settings = '/projects/' + project.id + '/task-fields'
  await signIn(page, 'board-owner', settings)
  await page.getByRole('button', { name: /Добавить поле/ }).click()
  await page.getByRole('textbox', { name: 'Название', exact: true }).fill('Приоритет')
  await page.getByRole('combobox', { name: 'Тип', exact: true }).selectOption('choice')
  await page.getByRole('textbox', { name: 'Вариант 1' }).fill('Обычный')
  await page.getByRole('button', { name: /Добавить вариант/ }).click()
  await page.getByRole('textbox', { name: 'Вариант 2' }).fill('Высокий')
  await page.getByRole('button', { name: 'Создать', exact: true }).click()
  await expect(page.getByRole('button', { name: 'Настроить: Приоритет' })).toBeVisible()

  const permalink = '/tasks/' + task.id
  await page.goto(permalink)
  const number = page.getByRole('textbox', { name: 'Баллы', exact: true })
  await number.fill('2,5')
  await number.press('Tab')
  await number.fill('два')
  await number.press('Tab')
  await expect(page.getByRole('alert')).toContainText('Проверьте значение поля')
  const read = () => cli<TaskField[]>('tasks:fields', task.id)
  expect(read().find(field => field.key === score.key)?.value).toBe('2.5')
  const priority = page.getByRole('combobox', { name: 'Приоритет', exact: true })
  await priority.selectOption({ label: 'Высокий' })
  const chosen = read().find(field => field.name === 'Приоритет')?.value
  expect(chosen).toBeTruthy()

  await page.getByRole('button', { name: 'Исполнитель', exact: true }).click()
  await page.getByRole('combobox', { name: 'Поиск участника' }).fill('board-mem')
  await page.getByRole('option', { name: 'board-member', exact: true }).click()
  await expect(page.getByRole('button', { name: 'Исполнитель', exact: true })).toContainText('board-member')
  expect(read().find(field => field.key === member.key)?.label).toBe('board-member')

  await page.goto(settings)
  await page.getByRole('button', { name: 'Настроить: Приоритет' }).click()
  await page.getByRole('textbox', { name: 'Вариант 2' }).fill('Срочный')
  await page.getByRole('button', { name: 'Сохранить', exact: true }).click()
  await expect(page.getByText('Поле сохранено.', { exact: true })).toBeVisible()
  await page.goto(permalink)
  await expect(page.getByRole('option', { name: 'Срочный', exact: true })).toBeAttached()
  expect(read().find(field => field.name === 'Приоритет')?.value).toBe(chosen)
})

test('Длительность за пределом часов и независимые итоги двух полей', async ({ page }, info) => {
  page.setDefaultTimeout(10_000)
  const project = cli<Project>('projects:create', 'Предел оценки', '--code=LEN')
  const board = cli<ProjectBoard>('projects:board', project.id)
  const hours = cli<TaskFieldDefinition>('projects:field-create', project.id, 'duration', 'Оценка времени')
  const reserve = cli<TaskFieldDefinition>('projects:field-create', project.id, 'duration', 'Резерв времени')
  const first = cli<BoardTask>('tasks:create', project.id, board.sections[0]!.id, 'Оценить макет')
  const second = cli<BoardTask>('tasks:create', project.id, board.sections[0]!.id, 'Оценить вёрстку')
  cli('tasks:field-set', first.id, hours.key, '2ч')
  cli('tasks:field-set', second.id, hours.key, '90м')
  cli('tasks:field-set', first.id, reserve.key, '1ч')
  const current = (task: BoardTask, field: TaskFieldDefinition) =>
    cli<TaskField[]>('tasks:fields', task.id).find(item => item.key === field.key)?.value

  await signIn(page, 'board-owner', '/projects/' + project.id + '/board')
  await page.getByRole('button', { name: 'Список', exact: true }).click()
  const selector = page.getByRole('combobox', { name: 'Поле оценки' })
  await expect(page.getByText('Всего 3 ч 30 мин', { exact: true })).toBeVisible()
  await selector.selectOption(reserve.key)
  await expect(page.getByText('Всего 1 ч', { exact: true })).toBeVisible()
  await expect(page.getByText('Открытые 1 ч', { exact: true })).toBeVisible()
  await expect(page.getByText('Без оценки 1', { exact: true })).toBeVisible()
  await expect(page.locator('#estimate-' + second.id)).toHaveText('+ Оценить')
  await selector.selectOption(hours.key)
  await expect(page.getByText('Всего 3 ч 30 мин', { exact: true })).toBeVisible()

  const firstTrigger = page.locator('#estimate-' + first.id)
  const nextTrigger = page.locator('#estimate-' + second.id)
  await firstTrigger.click()
  const editor = page.locator('.duration-editor')
  const input = editor.getByRole('textbox', { name: 'Оценка времени' })
  await input.fill('40000000')
  await expect(editor.getByRole('button', { name: 'Сохранить 0 мин', exact: true })).toHaveCount(0)
  await expect(editor.getByRole('alert')).toContainText('Слишком много часов')
  await expect(editor.getByRole('button', { name: 'Сохранить', exact: true })).toBeDisabled()
  await expect(editor.getByRole('button', { name: /^Выбрать 40000000 мин/ })).toBeEnabled()
  await page.screenshot({ path: info.outputPath('sa-119-duration-limit.png') })

  for (const key of ['Enter', 'Tab']) {
    await input.press(key)
    await expect(input).toBeFocused()
    await expect(nextTrigger).toHaveAttribute('aria-expanded', 'false')
    expect(current(first, hours)).toBe('120')
  }
  await editor.evaluate((form: HTMLFormElement) => form.requestSubmit())
  await expect(input).toBeFocused()
  expect(current(first, hours)).toBe('120')
  await editor.getByRole('button', { name: /^Выбрать 40000000 мин/ }).click()
  await expect(editor).toHaveCount(0)
  expect(current(first, hours)).toBe('40000000')
  expect(current(first, reserve)).toBe('60')

  await firstTrigger.click()
  await input.fill('2147483647м')
  await input.press('Enter')
  await expect(editor).toHaveCount(0)
  expect(current(first, hours)).toBe('2147483647')
  await firstTrigger.click()
  await input.fill('2147483648м')
  await expect(editor.getByRole('alert')).toContainText('Длительность превышает предел')
  await input.press('Tab')
  await expect(input).toBeFocused()
  expect(current(first, hours)).toBe('2147483647')
  await input.fill('')
  await input.press('Enter')
  await expect(input).toBeFocused()
  expect(current(first, hours)).toBe('2147483647')
  await editor.getByRole('button', { name: 'Очистить', exact: true }).click()
  await expect(firstTrigger).toHaveText('+ Оценить')
  expect(current(first, hours)).toBeNull()

  await selector.selectOption(reserve.key)
  await expect(page.getByText('Всего 1 ч', { exact: true })).toBeVisible()
  await expect(firstTrigger).toHaveText('1 ч')
})
