import { spawnSync } from 'node:child_process'
import { join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { expect, test, type Locator, type Page } from '@playwright/test'
import type { ArchivedTask, BoardSection, BoardTask, Project, ProjectBoard, ProjectMember, ProjectSection, TaskDetails, TaskField, TaskFieldDefinition } from '../src/projectApi'

const stasis = fileURLToPath(new URL('../../cli/stasis', import.meta.url))
const repository = fileURLToPath(new URL('../..', import.meta.url))
const apiUrl = new URL('api', process.env.STASIS_E2E_URL).href

function cliClient(token: string | undefined, url = apiUrl) {
  return function run<T>(...args: (string | number)[]): T {
    const result = spawnSync('php', [stasis, ...args.map(String), '--json', '--no-interaction'], {
      env: { ...process.env, STASIS_API_URL: url, STASIS_TOKEN: token },
      encoding: 'utf8',
      timeout: 15_000,
    })
    if (result.error || result.status !== 0) {
      throw new Error(`stasis ${args[0]} failed: ${result.error?.message ?? result.stderr.trim()}`)
    }

    return JSON.parse(result.stdout) as T
  }
}

const cli = cliClient(process.env.STASIS_E2E_TOKEN)

function standCompose(...args: string[]) {
  const composeArgs = JSON.parse(process.env.STASIS_E2E_COMPOSE_ARGS ?? '[]') as string[]
  if (composeArgs[0] !== '-p' || !/^stasis-(board|placement|order|lookup|mvp)-e2e-[0-9a-f]{8}$/.test(composeArgs[1] ?? '')) {
    throw new Error('Run the restart test through the isolated test stand.')
  }

  const result = spawnSync('docker', ['compose', ...composeArgs, ...args], {
    cwd: repository,
    encoding: 'utf8',
    timeout: 100_000,
  })
  if (result.error || result.status !== 0) {
    throw new Error(`docker compose ${args[0]} failed: ${result.error?.message ?? result.stderr.trim()}`)
  }
  return result.stdout.trim()
}

async function signIn(page: Page, login: string, path = '/') {
  await page.goto(path)
  await page.getByLabel('Логин', { exact: true }).fill(login)
  await page.getByLabel('Пароль', { exact: true }).fill(process.env.STASIS_E2E_PASSWORD!)
  await page.getByRole('button', { name: 'Войти' }).click()
  await expect(page.getByRole('button', { name: 'Выйти' })).toBeVisible()
}

async function openTaskEditor(page: Page, card: Locator) {
  await card.getByRole('heading', { level: 4 }).getByRole('button').click()
  await page.getByRole('complementary').getByRole('button', { name: 'Редактировать', exact: true }).click()
  return page.getByRole('form', { name: 'Редактирование задачи' })
}

async function selectCardAction(card: Locator, name: string) {
  await card.getByRole('button', { name: /Действия задачи/ }).click()
  await card.getByRole('menuitem', { name, exact: true }).click()
}

test('SA-138: создание задачи в непустом поиске обновляет выборку и всю доску', async ({ page }) => {
  const project = cli<Project>('projects:create', 'SA-138 Создание')
  const [section] = cli<ProjectBoard>('projects:board', project.id).sections
  const initial = cli<BoardTask>('tasks:create', project.id, section.id, 'Маяк существующий')
  const match = 'Маяк новый'
  const nonmatch = 'Радар новый'
  const column = page.locator('[aria-labelledby="section-' + section.id + '"]')
  const titles = column.getByRole('heading', { level: 4 })
  const addButton = column.getByRole('button', { name: 'Добавить задачу' })
  const search = page.getByRole('textbox', { name: 'Поиск по названию, описанию или ID' })
  const panel = page.locator('#task-panel')

  async function add(name: string) {
    await addButton.click()
    const form = column.getByRole('form', { name: 'Новая задача' })
    await form.getByLabel('Название задачи').fill(name)
    await form.getByRole('button', { name: 'Создать задачу' }).click()
    await expect(form).toBeHidden()
  }

  await signIn(page, 'board-owner', '/projects/' + project.id + '/board')
  await search.fill('Маяк')
  await expect(titles).toHaveText([initial.name])
  await add(match)
  const card = column.getByRole('button', { name: match, exact: true })
  await expect(card).toBeFocused()
  await card.press('Enter')
  await expect(panel.getByRole('heading', { name: match, exact: true })).toBeVisible()
  await panel.getByRole('button', { name: 'Закрыть', exact: true }).click()
  await expect(card).toBeFocused()
  await add(nonmatch)
  await expect(addButton).toBeFocused()
  await expect(search).toHaveValue('Маяк')
  const filtered = cli<ProjectBoard>('projects:board', project.id, '--query=Маяк')
  await expect(titles).toHaveText(filtered.sections[0].tasks.map(task => task.name))
  await expect(titles).toHaveText([initial.name, match])
  await page.getByLabel('Очистить поиск', { exact: true }).click()
  await expect(titles).toHaveText([initial.name, match, nonmatch])
})

test('SA-138: переименование обновляет порядок и видимость в сохранённом списке', async ({ page }) => {
  const project = cli<Project>('projects:create', 'SA-138 Переименование')
  const path = '/projects/' + project.id + '/board'
  const [section] = cli<ProjectBoard>('projects:board', project.id).sections
  const first = cli<BoardTask>('tasks:create', project.id, section.id, 'Маяк А')
  const second = cli<BoardTask>('tasks:create', project.id, section.id, 'Маяк Б')
  const moved = 'Маяк Я'
  const hidden = 'Радар'
  const viewName = 'Маяки по названию'
  const search = page.getByRole('textbox', { name: 'Поиск по названию, описанию или ID' })
  const list = page.locator('#project-task-list')
  const titles = list.locator('.task-list-title')
  const panel = page.locator('#task-panel')
  const listButton = page.getByRole('button', { name: 'Список', exact: true })
  const filter = page.getByRole('button', { name: 'Убрать условие «' + section.name + '»' })
  const filterArgs = ['--query=Маяк', '--layout=list', '--sort=name-asc', '--filter=section:is:' + section.id]

  async function rename(from: string, to: string) {
    await list.getByRole('button', { name: from, exact: true }).click()
    await expect(panel.getByRole('heading', { name: from, exact: true })).toBeVisible()
    await panel.getByRole('button', { name: 'Редактировать', exact: true }).click()
    const form = panel.getByRole('form', { name: 'Редактирование задачи' })
    await form.getByLabel('Название задачи').fill(to)
    await form.getByRole('button', { name: 'Сохранить задачу', exact: true }).click()
    await expect(panel).toBeHidden()
  }

  await signIn(page, 'board-owner', path)
  await listButton.click()
  await search.fill('Маяк')
  await page.getByRole('button', { name: /^Фильтры/ }).click()
  const filters = page.getByRole('dialog', { name: 'Фильтры и сортировка' })
  await filters.getByRole('button', { name: 'Добавить условие' }).click()
  await filters.getByLabel('Поле условия 1').selectOption('section')
  await filters.getByLabel('Оператор условия 1').selectOption('is')
  await filters.getByLabel('Значение условия 1').selectOption(String(section.id))
  await filters.getByLabel('Сортировка').selectOption('name-asc')
  await filters.getByRole('button', { name: 'Применить' }).click()
  await expect(titles).toHaveText([first.name, second.name])
  await page.getByRole('button', { name: /Сохранить вид/ }).click()
  const save = page.getByRole('dialog', { name: 'Сохранить представление' })
  await save.getByLabel('Название').fill(viewName)
  await save.getByRole('button', { name: 'Сохранить', exact: true }).click()
  const viewButton = page.getByRole('button', { name: viewName, exact: true })
  await expect(viewButton).toBeVisible()

  await rename(first.name, moved)
  await expect(titles).toHaveText([second.name, moved])
  await expect(list.getByRole('button', { name: moved, exact: true })).toBeFocused()
  expect(cli<ProjectBoard>('projects:board', project.id, ...filterArgs).taskOrder).toEqual([second.id, first.id])
  await rename(moved, hidden)
  await expect(titles).toHaveText([second.name])
  await expect(listButton).toBeFocused()
  expect(cli<ProjectBoard>('projects:board', project.id, '--saved-view=' + viewName).taskOrder).toEqual([second.id])
  await expect(search).toHaveValue('Маяк')
  await expect(listButton).toHaveAttribute('aria-pressed', 'true')
  await expect(filter).toBeVisible()
  await expect(viewButton).toBeVisible()
  await page.getByRole('button', { name: 'Сбросить поиск и фильтры', exact: true }).click()
  await expect(titles).toHaveText([hidden, second.name])
})

test('SA-138: добавление и переименование колонки обновляет доску при активном фильтре', async ({ page }) => {
  const project = cli<Project>('projects:create', 'SA-138 Колонки')
  const [section] = cli<ProjectBoard>('projects:board', project.id).sections
  const task = cli<BoardTask>('tasks:create', project.id, section.id, 'Проверить колонку')
  const added = 'Обзор'
  const renamed = 'Проверяем'
  const panel = page.locator('#task-panel')
  const kanban = page.locator('#project-kanban')
  const headings = kanban.getByRole('heading', { level: 3 })
  const column = kanban.locator('[aria-labelledby="section-' + section.id + '"]')

  await signIn(page, 'board-owner', '/projects/' + project.id + '/board')
  await page.getByRole('button', { name: /^Фильтры/ }).click()
  const filters = page.getByRole('dialog', { name: 'Фильтры и сортировка' })
  await filters.getByRole('button', { name: 'Добавить условие' }).click()
  await filters.getByLabel('Поле условия 1').selectOption('section')
  await filters.getByLabel('Оператор условия 1').selectOption('is')
  await filters.getByLabel('Значение условия 1').selectOption(String(section.id))
  await filters.getByRole('button', { name: 'Применить' }).click()
  await expect(kanban.getByRole('heading', { level: 4 })).toHaveText([task.name])

  const renameButton = column.getByRole('button', { name: 'Переименовать колонку' })
  await renameButton.click()
  const editor = column.getByRole('form', { name: 'Переименование колонки' })
  await editor.getByLabel('Название колонки').fill(renamed)
  await editor.getByRole('button', { name: 'Сохранить название колонки' }).click()
  await expect(renameButton).toBeFocused()
  await expect(column.getByRole('heading', { name: renamed, exact: true })).toBeVisible()
  await expect(page.getByRole('button', { name: 'Убрать условие «' + renamed + '»' })).toBeVisible()
  await column.getByRole('button', { name: task.name, exact: true }).click()
  await expect(panel.getByText(renamed, { exact: true })).toBeVisible()
  await panel.getByRole('button', { name: 'Закрыть', exact: true }).click()

  const addButton = page.getByRole('button', { name: 'Добавить колонку' })
  await addButton.click()
  const form = page.getByRole('form', { name: 'Новая колонка' })
  await form.getByLabel('Название колонки').fill(added)
  await form.getByRole('button', { name: 'Создать колонку' }).click()
  await expect(addButton).toBeFocused()
  const filtered = cli<ProjectBoard>('projects:board', project.id, '--filter=section:is:' + section.id)
  await expect(headings).toHaveText(filtered.sections.map(item => item.name))
  await expect(kanban.getByRole('heading', { name: added, exact: true })).toBeVisible()
  await page.getByRole('button', { name: 'Сбросить поиск и фильтры', exact: true }).click()
  await expect(headings).toHaveText(filtered.sections.map(item => item.name))
})

test('поиск, фильтры и именованные представления согласованы в вебе и CLI', async ({ browser, page }) => {
  test.setTimeout(120_000)
  const project = cli<Project>('projects:create', 'Проверка представлений', '--code=SV')
  const other = cli<Project>('projects:create', 'Другая доска представлений', '--code=SVX')
  const path = '/projects/' + project.id + '/board'
  const [todo, working] = cli<ProjectBoard>('projects:board', project.id).sections
  const [otherColumn] = cli<ProjectBoard>('projects:board', other.id).sections
  const reviewer = cli<TaskFieldDefinition>('projects:field-create', project.id, 'text', 'Проверяющий')
  const run = cli<TaskFieldDefinition>('projects:field-create', project.id, 'date', 'Дата прогона')
  const pause = cli<BoardTask>('tasks:create', project.id, working.id, 'Проверить паузу', '--description=Кнопки геймпада')
  const menu = cli<BoardTask>('tasks:create', project.id, working.id, 'Проверить меню', '--description=Навигация геймпадом')
  const early = cli<BoardTask>('tasks:create', project.id, working.id, 'Проверить масштаб', '--description=Интерфейс геймпада')
  const decoy = cli<BoardTask>('tasks:create', project.id, todo.id, 'Черновой билд', '--description=Внутренний номер ' + pause.id)
  cli('tasks:place', project.id, menu.id, other.id, otherColumn.id)
  for (const [task, due, date] of [[pause, '2026-12-23', '2026-12-19'], [menu, '2026-12-20', '2026-12-18'], [early, '2026-12-21', '2026-12-15']] as const) {
    cli('tasks:field-set', task.id, 'deadline', due)
    cli('tasks:field-set', task.id, reviewer.key, 'Илья Серов')
    cli('tasks:field-set', task.id, run.key, date)
  }
  const memberCli = cliClient(process.env.STASIS_E2E_MEMBER_TOKEN)
  const ordinaryBoard = cli<ProjectBoard>('projects:board', project.id)
  const values = cli<TaskField[]>('tasks:fields', menu.id)
  const input = (target: Page) => target.getByRole('textbox', { name: 'Поиск по названию, описанию или ID' })
  const filters = (target: Page) => target.getByRole('button', { name: /^Фильтры/ })
  const dialog = (target: Page, name: string) => target.getByRole('dialog', { name, exact: true })
  const rows = (target: Page) => target.locator('#project-task-list .task-list-title')
  const cliOrder = (...args: string[]) => cli<ProjectBoard>('projects:board', project.id, ...args).taskOrder
  await signIn(page, 'board-owner', path)
  await expect(input(page)).toHaveAttribute('placeholder', 'Название, описание или ID')
  for (const [query, expected] of [[String(pause.id), [pause]], ['sv-' + menu.id, [menu]], ['ГЕЙМП', [pause, menu, early]],
    ['гЕйМп пАуЗ', [pause]], ['МЕНЮ', [menu]]] as const) {
    await input(page).fill(query)
    await expect(page.locator('#project-kanban .task-card h4')).toHaveText(expected.map(task => task.name))
    expect(cliOrder('--query=' + query)).toEqual(expected.map(task => task.id))
  }
  expect(cliOrder('--query=' + pause.id)).not.toContain(decoy.id)
  await page.getByRole('button', { name: 'Список', exact: true }).click()
  await input(page).clear()
  await page.getByRole('button', { name: 'Поля', exact: true }).click()
  const fields = dialog(page, 'Поля в списке')
  await fields.getByRole('button', { name: 'Поднять «Дата прогона»' }).click()
  await fields.getByRole('button', { name: 'Поднять «Дата прогона»' }).click()
  await fields.getByRole('button', { name: 'Поднять «Проверяющий»' }).click()
  await fields.getByRole('button', { name: 'Сохранить', exact: true }).click()
  await expect(fields).toBeHidden()
  await input(page).fill('ГеЙМ ПРОВЕР')
  await expect(input(page)).toHaveValue('ГеЙМ ПРОВЕР')
  await expect(rows(page)).toHaveText([pause.name, menu.name, early.name])
  await filters(page).click()
  const compose = dialog(page, 'Фильтры и сортировка')
  const definition = [
    ['section', 'is', String(working.id)], ['deadline', 'on-or-before', '2026-12-24'],
    [reviewer.key, 'contains', 'ИЛЬ'], [run.key, 'on-or-after', '2026-12-17'],
  ]
  for (const [index, [field, op, value]] of definition.entries()) {
    const position = index + 1
    await compose.getByRole('button', { name: /Добавить условие/ }).click()
    await compose.getByLabel('Поле условия ' + position).selectOption(field)
    await compose.getByLabel('Оператор условия ' + position).selectOption(op)
    const control = compose.getByLabel('Значение условия ' + position)
    if (field === 'section') await control.selectOption(value)
    else await control.fill(value)
  }
  await compose.getByLabel('Сортировка').selectOption('deadline-asc')
  await compose.getByRole('button', { name: 'Применить' }).click()
  await expect(rows(page)).toHaveText([menu.name, pause.name])
  expect(cliOrder('--query=ГеЙМ ПРОВЕР', '--layout=list', '--sort=deadline-asc',
    ...definition.map(items => '--filter=' + items.join(':')))).toEqual([menu.id, pause.id])
  await page.getByRole('button', { name: /Сохранить вид/ }).click()
  const save = dialog(page, 'Сохранить представление')
  await save.getByLabel('Название').fill('Прогон на этой неделе')
  await expect(save.getByRole('checkbox')).not.toBeChecked()
  await save.getByRole('button', { name: 'Сохранить', exact: true }).click()
  await expect(page.getByRole('button', { name: 'Прогон на этой неделе' })).toBeVisible()
  await page.reload()
  await page.getByRole('button', { name: 'Представления', exact: true }).click()
  await dialog(page, 'Представления').getByRole('searchbox').fill('этой неделе')
  await dialog(page, 'Представления').getByRole('button', { name: /Прогон на этой неделе/ }).click()
  await expect(input(page)).toHaveValue('ГеЙМ ПРОВЕР')
  await expect(rows(page)).toHaveText([menu.name, pause.name])
  await expect(page.locator('#project-task-list .task-list-row').first()).toContainText(/Дата прогона.*Проверяющий.*Срок/s)
  expect(cliOrder('--saved-view=Прогон на этой неделе')).toEqual([menu.id, pause.id])

  const narrow = await browser.newContext({ viewport: { width: 390, height: 844 }, colorScheme: 'light', baseURL: process.env.STASIS_E2E_URL })
  const membership = cli<ProjectMember>('projects:members:add', project.id, 'board-member')
  let revoked = false
  try {
    const member = await narrow.newPage()
    await signIn(member, 'board-member', path)
    await member.getByRole('button', { name: 'Представления', exact: true }).click()
    await dialog(member, 'Представления').getByRole('searchbox').fill('Прогон')
    await expect(dialog(member, 'Представления')).toContainText('Представления не найдены')
    expect(() => memberCli('projects:board', project.id, '--saved-view=Прогон на этой неделе')).toThrow('недоступно')
    await dialog(member, 'Представления').getByRole('button', { name: 'Закрыть' }).click()
    await page.getByRole('button', { name: 'Прогон на этой неделе', exact: true }).click()
    await dialog(page, 'Представления').getByRole('button', { name: 'Доступ…', exact: true }).click()
    await dialog(page, 'Доступ к представлению').getByRole('checkbox').check()
    await dialog(page, 'Доступ к представлению').getByRole('button', { name: 'Сохранить', exact: true }).click()
    await expect(dialog(page, 'Доступ к представлению')).toBeHidden()
    await member.getByRole('button', { name: 'Представления', exact: true }).click()
    await dialog(member, 'Представления').getByRole('button', { name: /Прогон на этой неделе/ }).click()
    await expect(rows(member)).toHaveText([menu.name, pause.name])
    expect(memberCli<ProjectBoard>('projects:board', project.id, '--saved-view=Прогон на этой неделе').taskOrder).toEqual([menu.id, pause.id])
    expect(await member.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(390)
    await filters(member).click()
    const mobilePanel = dialog(member, 'Фильтры и сортировка')
    await expect(mobilePanel.getByRole('button', { name: 'Применить' })).toBeInViewport()
    await mobilePanel.getByLabel('Сортировка').selectOption('deadline-desc')
    await mobilePanel.getByRole('button', { name: 'Применить' }).click()
    await expect(rows(member)).toHaveText([pause.name, menu.name])
    await member.getByRole('button', { name: /Сохранить копию/ }).click()
    const copy = dialog(member, 'Сохранить представление')
    await copy.getByLabel('Название').fill('Моя копия')
    await expect(copy.getByRole('checkbox')).not.toBeChecked()
    await copy.getByRole('button', { name: 'Сохранить', exact: true }).click()
    await expect(member.getByRole('button', { name: 'Моя копия' })).toBeVisible()
    expect(memberCli<ProjectBoard>('projects:board', project.id, '--saved-view=Моя копия').taskOrder).toEqual([pause.id, menu.id])
    expect(cliOrder('--saved-view=Прогон на этой неделе')).toEqual([menu.id, pause.id])
    await input(member).fill('неизвестный термин')
    await expect(member.getByRole('heading', { name: 'Задачи не найдены' })).toBeVisible()
    await member.locator('.selection-empty').getByRole('button', { name: 'Сбросить поиск и фильтры' }).click()
    await expect(input(member)).toHaveValue('')
    await expect(rows(member)).toHaveCount(4)
    await member.getByRole('button', { name: 'Моя копия', exact: true }).click()
    await dialog(member, 'Представления').getByRole('button', { name: /Обычный вид/ }).click()
    await expect(member.getByRole('button', { name: 'Доска', exact: true })).toHaveAttribute('aria-pressed', 'true')
    expect(cli<ProjectBoard>('projects:board', project.id)).toEqual(ordinaryBoard)
    expect(cli<TaskField[]>('tasks:fields', menu.id)).toEqual(values)
    expect(cli<ProjectBoard>('projects:board', other.id, '--query=svx-' + menu.id).taskOrder).toEqual([menu.id])
    expect(cli<ProjectBoard>('projects:board', other.id, '--query=sv-' + menu.id).taskOrder).toEqual([])
    cli('projects:members:remove', project.id, membership.id)
    revoked = true
    await member.reload()
    await expect(member.getByText('Проект недоступен.')).toBeVisible()
    expect(() => memberCli('projects:board', project.id, '--saved-view=Моя копия')).toThrow('HTTP 404')
  } finally {
    await narrow.close()
    if (!revoked) cli('projects:members:remove', project.id, membership.id)
  }
})

test('именованный исходный список сохраняет срок отдельно и поля общей задачи', async ({ browser, page }) => {
  test.setTimeout(120_000)
  const project = cli<Project>('projects:create', 'Исходный список представления', '--code=SVL')
  const other = cli<Project>('projects:create', 'Другая доска исходного списка', '--code=SVY')
  const path = '/projects/' + project.id + '/board'
  const [todo] = cli<ProjectBoard>('projects:board', project.id).sections
  const [otherColumn] = cli<ProjectBoard>('projects:board', other.id).sections
  const shared = cli<BoardTask>('tasks:create', project.id, todo.id, 'Общая задача исходного списка')
  const hidden = cli<BoardTask>('tasks:create', other.id, otherColumn.id, 'Задача только на закрытой доске')
  cli('tasks:place', project.id, shared.id, other.id, otherColumn.id)
  const local = cli<TaskFieldDefinition>('projects:field-create', project.id, 'text', 'Проверяющий списка')
  const remote = cli<TaskFieldDefinition>('projects:field-create', other.id, 'text', 'Поле второй доски')
  cli('tasks:field-set', shared.id, 'deadline', '2026-12-24')
  cli('tasks:field-set', shared.id, local.key, 'Анна Волкова')
  cli('tasks:field-set', shared.id, remote.key, 'Значение второй доски')

  const viewName = 'Исходный вид списка'
  const copyName = 'Копия исходного списка'
  const emptyName = 'Список со скрытыми полями'
  const memberCli = cliClient(process.env.STASIS_E2E_MEMBER_TOKEN)
  const list = (target: Page) => target.locator('#project-task-list')
  const row = (target: Page) => list(target).locator('.task-list-row').filter({ hasText: shared.name })
  const chooser = (target: Page) => target.getByRole('dialog', { name: 'Представления', exact: true })
  const save = async (target: Page, name: string, action: string) => {
    await chooser(target).getByRole('button', { name: action, exact: true }).click()
    const form = target.getByRole('dialog', { name: 'Сохранить представление' })
    await form.getByLabel('Название').fill(name)
    await expect(form.getByRole('checkbox')).not.toBeChecked()
    await form.getByRole('button', { name: 'Сохранить', exact: true }).click()
    await expect(target.getByRole('button', { name, exact: true })).toBeVisible()
  }
  const open = async (target: Page, name: RegExp, current = 'Представления') => {
    await target.getByRole('button', { name: current, exact: true }).click()
    await chooser(target).getByRole('button', { name }).click()
    await expect(chooser(target)).toBeHidden()
  }
  const expectDefault = async (target: Page) => {
    await expect(row(target)).toBeVisible()
    await expect(row(target).locator('dt')).toHaveText([local.name, remote.name])
    await expect(row(target).locator('dd')).toHaveText(['Анна Волкова', 'Значение второй доски'])
    await expect(row(target).locator('.task-list-deadline')).toContainText('24.12.2026')
    await expect(list(target).locator('.task-list-title')).toHaveText([shared.name])
  }
  const expectPersonalList = async (target: Page) => {
    await expect(target.getByRole('button', { name: 'Список', exact: true })).toHaveAttribute('aria-pressed', 'true')
    await expect(row(target)).toBeVisible()
    await expect(row(target).locator('dt')).toHaveText([local.name])
    await expect(row(target).locator('.task-list-deadline')).toHaveCount(0)
  }

  await signIn(page, 'board-owner', path)
  await page.getByRole('button', { name: 'Список', exact: true }).click()
  await expectDefault(page)
  await page.getByRole('button', { name: 'Представления', exact: true }).click()
  await save(page, viewName, 'Сохранить как новое…')
  await expectDefault(page)
  await page.reload()
  await open(page, /^Исходный вид списка/)
  await expectDefault(page)
  expect(cli<ProjectBoard>('projects:board', project.id, '--saved-view=' + viewName).taskOrder).toEqual([shared.id])

  const narrow = await browser.newContext({ viewport: { width: 390, height: 844 }, baseURL: process.env.STASIS_E2E_URL })
  const membership = cli<ProjectMember>('projects:members:add', project.id, 'board-member')
  try {
    const member = await narrow.newPage()
    await signIn(member, 'board-member', path)
    await member.getByRole('button', { name: 'Список', exact: true }).click()
    await member.getByRole('button', { name: 'Поля', exact: true }).click()
    const memberFields = member.getByRole('dialog', { name: 'Поля в списке' })
    await memberFields.getByRole('checkbox', { name: 'Срок', exact: true }).uncheck()
    await memberFields.getByRole('button', { name: 'Сохранить', exact: true }).click()
    await expectPersonalList(member)
    expect(() => memberCli('projects:board', project.id, '--saved-view=' + viewName)).toThrow('недоступно')
    expect(() => memberCli('projects:board', other.id)).toThrow('HTTP 404')

    await page.getByRole('button', { name: viewName, exact: true }).click()
    await chooser(page).getByRole('button', { name: 'Доступ…', exact: true }).click()
    const sharing = page.getByRole('dialog', { name: 'Доступ к представлению' })
    await sharing.getByRole('checkbox').check()
    await sharing.getByRole('button', { name: 'Сохранить', exact: true }).click()
    await expect(sharing).toBeHidden()

    await open(member, /^Исходный вид списка/)
    await expectDefault(member)
    expect(memberCli<ProjectBoard>('projects:board', project.id, '--saved-view=' + viewName).taskOrder).toEqual([shared.id])
    await member.getByRole('button', { name: viewName, exact: true }).click()
    await save(member, copyName, 'Сохранить копию…')
    await expectDefault(member)
    await open(member, /^Обычный вид/, copyName)
    await expectPersonalList(member)
    await open(member, /^Копия исходного списка/)
    await expectDefault(member)
    await member.reload()
    await open(member, /^Копия исходного списка/)
    await expectDefault(member)
    expect(memberCli<ProjectBoard>('projects:board', project.id, '--saved-view=' + copyName).taskOrder).toEqual([shared.id])
    expect(() => cli('projects:board', project.id, '--saved-view=' + copyName)).toThrow('недоступно')
    expect(await member.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(390)
    await open(member, /^Обычный вид/, copyName)
    await expectPersonalList(member)

    await member.getByRole('button', { name: 'Доска', exact: true }).click()
    const expectPersonalBoard = async () => {
      await expect(member.getByRole('button', { name: 'Доска', exact: true })).toHaveAttribute('aria-pressed', 'true')
      await expect(member.locator('#project-kanban .task-card').filter({ hasText: shared.name })).toBeVisible()
    }
    await open(member, /^Копия исходного списка/)
    await expectDefault(member)
    await open(member, /^Обычный вид/, copyName)
    await expectPersonalBoard()
    await open(member, /^Копия исходного списка/)
    await expectDefault(member)
    await member.reload()
    await open(member, /^Копия исходного списка/)
    await expectDefault(member)
    await open(member, /^Обычный вид/, copyName)
    await expectPersonalBoard()
    await expectDefault(page)

    await page.getByRole('button', { name: 'Поля', exact: true }).click()
    const fields = page.getByRole('dialog', { name: 'Поля в списке' })
    await fields.getByRole('checkbox', { name: 'Срок', exact: true }).uncheck()
    await fields.getByRole('checkbox', { name: local.name, exact: true }).uncheck()
    await fields.getByRole('button', { name: 'Сохранить', exact: true }).click()
    await expect(row(page).locator('dt')).toHaveCount(0)
    await expect(row(page).locator('.task-list-deadline')).toHaveCount(0)
    await page.getByRole('button', { name: viewName, exact: true }).click()
    await save(page, emptyName, 'Сохранить как новое…')
    await page.reload()
    await open(page, /^Список со скрытыми полями/)
    await expect(row(page).locator('dt')).toHaveCount(0)
    await expect(row(page).locator('.task-list-deadline')).toHaveCount(0)
    expect(cli<ProjectBoard>('projects:board', project.id, '--saved-view=' + emptyName).taskOrder).toEqual([shared.id])
    expect(cli<ProjectBoard>('projects:board', project.id).sections.flatMap(section => section.tasks).map(task => task.id)).not.toContain(hidden.id)
  } finally {
    await narrow.close()
    cli('projects:members:remove', project.id, membership.id)
  }
})

test('поля проекта и общие значения задачи работают в вебе и CLI', async ({ browser, page }) => {
  test.setTimeout(90_000)
  const source = cli<Project>('projects:create', 'Поля задач · проект')
  const target = cli<Project>('projects:create', 'Поля задач · вторая доска')
  const [todo] = cli<ProjectBoard>('projects:board', source.id).sections
  const [, doing] = cli<ProjectBoard>('projects:board', target.id).sections
  const shared = cli<BoardTask>('tasks:create', source.id, todo.id, 'Согласовать общий сценарий')
  const old = cli<BoardTask>('tasks:create', source.id, todo.id, 'Старая задача без значений')
  const another = cli<BoardTask>('tasks:create', source.id, todo.id, 'Обновить подсказки управления')
  const privateTask = cli<BoardTask>('tasks:create', target.id, doing.id, 'Задача закрытой доски')
  cli('tasks:place', source.id, shared.id, target.id, doing.id)
  const sourcePath = '/projects/' + source.id
  const targetPath = '/projects/' + target.id
  const artifacts = process.env.STASIS_SA8_ARTIFACTS
  async function shot(view: Page, name: string) {
    if (artifacts) await view.screenshot({ path: join(artifacts, name + '.png') })
  }
  const taskFields = (id: number) => cli<TaskField[]>('tasks:fields', id)
  const value = (id: number, key: string) => taskFields(id).find(field => field.key === key)?.value

  await page.setViewportSize({ width: 1440, height: 900 })
  await page.emulateMedia({ colorScheme: 'dark' })
  await signIn(page, 'board-owner', sourcePath)
  await expect(page.getByRole('link', { name: 'Открыть доску' })).toBeVisible()
  await page.getByRole('link', { name: 'Поля задач', exact: true }).click()
  await expect(page.getByRole('heading', { name: 'Поля задач', exact: true })).toBeVisible()
  const newField = page.getByRole('form', { name: 'Новое поле' })
  const fieldType = newField.getByRole('combobox', { name: 'Тип', exact: true })
  await page.getByRole('button', { name: 'Добавить поле' }).click()
  await newField.getByLabel('Название').fill('Ревьюер')
  await fieldType.selectOption({ label: 'Текст' })
  await expect(fieldType).toHaveValue('text')
  await newField.getByRole('button', { name: 'Создать', exact: true }).click()
  await expect(page.getByRole('status')).toHaveText('Поле добавлено.')
  const [reviewer] = cli<TaskFieldDefinition[]>('projects:fields', source.id)
  expect(reviewer.type).toBe('text')

  await page.setViewportSize({ width: 390, height: 844 })
  await page.emulateMedia({ colorScheme: 'light' })
  await page.getByRole('button', { name: 'Добавить поле' }).click()
  await newField.getByLabel('Название').fill('Дата прогона')
  await fieldType.selectOption({ label: 'Дата' })
  await expect(fieldType).toHaveValue('date')
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(390)
  await shot(page, 'settings-create-mobile')
  await newField.getByRole('button', { name: 'Создать', exact: true }).click()
  await expect(page.getByRole('row').filter({ hasText: 'Дата прогона' })).toContainText('field_')
  const [, playtest] = cli<TaskFieldDefinition[]>('projects:fields', source.id)
  expect(playtest.type).toBe('date')
  expect(taskFields(old.id).map(field => field.value)).toEqual([null, null, null])
  cli('tasks:field-set', shared.id, 'deadline', '2028-02-29')
  cli('tasks:field-set', shared.id, reviewer.key, 'Анна Волкова')
  cli('tasks:field-set', shared.id, playtest.key, '2028-02-21')

  await page.setViewportSize({ width: 1440, height: 900 })
  await page.emulateMedia({ colorScheme: 'dark' })
  await shot(page, 'settings-list-desktop')
  await page.getByRole('link', { name: 'К проекту', exact: true }).click()
  await page.getByRole('link', { name: 'Открыть доску' }).click()
  await page.getByRole('button', { name: 'Список', exact: true }).click()
  let sharedRow = page.getByRole('row').filter({ hasText: shared.name })
  await expect(sharedRow).toContainText('29.02.2028')
  await expect(sharedRow).toContainText('Анна Волкова')
  await expect(sharedRow).toContainText('21.02.2028')
  await sharedRow.getByRole('button', { name: shared.name, exact: true }).click()
  const panel = page.locator('#task-panel')
  await expect(panel.getByLabel('Срок', { exact: true })).toHaveValue('2028-02-29')
  await expect(panel.getByLabel('Дата прогона', { exact: true })).toHaveValue('2028-02-21')
  await expect(panel.getByRole('button', { name: /Добавить поле|Переименовать/ })).toHaveCount(0)
  await shot(page, 'shared-task-desktop')
  await panel.getByRole('button', { name: 'Закрыть', exact: true }).click()
  await page.getByRole('button', { name: another.name, exact: true }).click()
  await panel.getByLabel('Ревьюер', { exact: true }).fill('Илья Серов')
  await panel.getByLabel('Ревьюер', { exact: true }).press('Tab')
  await expect.poll(() => value(another.id, reviewer.key)).toBe('Илья Серов')
  await panel.getByLabel('Дата прогона', { exact: true }).fill('2028-02-22')
  await expect.poll(() => value(another.id, playtest.key)).toBe('2028-02-22')
  expect(value(shared.id, reviewer.key)).toBe('Анна Волкова')

  await page.goto(sourcePath + '/task-fields')
  await page.getByRole('button', { name: 'Переименовать: Ревьюер', exact: true }).click()
  const rename = page.getByRole('form', { name: 'Переименовать поле' })
  await expect(rename).toContainText(reviewer.key)
  await rename.getByLabel('Название').fill('Проверяющий')
  await rename.getByRole('button', { name: 'Сохранить', exact: true }).click()
  await expect(page.getByRole('row').filter({ hasText: 'Проверяющий' })).toContainText(reviewer.key)
  expect(taskFields(another.id)).toContainEqual({ ...reviewer, name: 'Проверяющий', value: 'Илья Серов' })

  await page.goto(targetPath + '/board')
  await page.emulateMedia({ colorScheme: 'light' })
  await page.getByRole('button', { name: shared.name, exact: true }).click()
  await expect(panel).toContainText(doing.name)
  await expect(panel.getByLabel('Проверяющий', { exact: true })).toHaveValue('Анна Волкова')
  await expect(panel.getByLabel('Срок', { exact: true })).toHaveValue('2028-02-29')
  await shot(page, 'second-placement-desktop')
  await page.goto('/tasks/' + another.id)
  await expect(page.getByLabel('Проверяющий', { exact: true })).toHaveValue('Илья Серов')
  await page.getByRole('button', { name: 'Очистить: Дата прогона', exact: true }).click()
  await expect(page.getByLabel('Дата прогона', { exact: true })).toHaveValue('')
  expect(value(another.id, playtest.key)).toBeNull()
  expect(value(shared.id, playtest.key)).toBe('2028-02-21')
  await page.reload()
  await expect(page.getByLabel('Дата прогона', { exact: true })).toHaveValue('')
  await page.getByRole('tab', { name: 'История' }).click()
  await expect(page.getByRole('heading', { name: 'Изменение поля «Дата прогона»' }).first()).toBeVisible()
  await shot(page, 'permalink-desktop')

  const sharedEmptyField = cli<TaskFieldDefinition>('projects:field-create', target.id, 'text', 'Решение по задаче')
  const narrow = await browser.newContext({ viewport: { width: 390, height: 844 }, colorScheme: 'light' })
  const membership = cli<ProjectMember>('projects:members:add', source.id, 'board-member')
  const memberCli = cliClient(process.env.STASIS_E2E_MEMBER_TOKEN)
  try {
    const member = await narrow.newPage()
    await signIn(member, 'board-member', sourcePath)
    await expect(member.getByRole('link', { name: 'Поля задач', exact: true })).toHaveCount(0)
    await member.goto(sourcePath + '/task-fields')
    await expect(member.getByRole('alert')).toHaveText('Проект недоступен.')
    await member.goto(sourcePath + '/board')
    await member.getByRole('button', { name: 'Список', exact: true }).click()
    sharedRow = member.getByRole('row').filter({ hasText: shared.name })
    await expect(sharedRow).toContainText('29.02.2028')
    await expect(sharedRow).toContainText('Анна Волкова')
    expect(await member.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(390)
    await shot(member, 'task-list-mobile')
    await member.getByRole('button', { name: old.name, exact: true }).click()
    const empty = member.locator('#task-panel')
    for (const name of ['Срок', 'Проверяющий', 'Дата прогона']) {
      await expect(empty.getByLabel(name, { exact: true })).toHaveValue('')
      await expect(empty.getByLabel(name, { exact: true })).toBeInViewport({ ratio: 1 })
    }
    await shot(member, 'empty-task-mobile')
    await member.goto('/tasks/' + shared.id)
    const sharedInput = member.getByLabel(sharedEmptyField.name, { exact: true })
    await expect(sharedInput).toHaveValue('')
    expect(memberCli<TaskField[]>('tasks:fields', shared.id)).toContainEqual({ ...sharedEmptyField, value: null })
    cli('tasks:field-set', shared.id, sharedEmptyField.key, 'Выполнено')
    await member.reload()
    await expect(sharedInput).toHaveValue('Выполнено')
    await member.getByRole('button', { name: 'Очистить: ' + sharedEmptyField.name }).click()
    await expect(sharedInput).toHaveValue('')
    await expect.poll(() => memberCli<TaskField[]>('tasks:fields', shared.id)).toContainEqual({ ...sharedEmptyField, value: null })
    memberCli('tasks:field-set', shared.id, sharedEmptyField.key, 'На проверке')
    await member.goto(sourcePath + '/board')
    await member.getByRole('button', { name: 'Список', exact: true }).click()
    await expect(sharedRow).toContainText('На проверке')
    await member.goto('/tasks/' + shared.id)
    await member.getByLabel('Проверяющий', { exact: true }).fill('Анна Петрова')
    await member.getByLabel('Проверяющий', { exact: true }).press('Tab')
    await expect.poll(() => value(shared.id, reviewer.key)).toBe('Анна Петрова')
    const sharedData = await member.request.get('/api/tasks/' + shared.id)
    expect((await sharedData.json()).placements.map((placement: { projectId: number }) => placement.projectId)).toEqual([source.id])
    expect((await member.request.get('/api' + targetPath + '/task-fields')).status()).toBe(404)
    expect((await member.request.get('/api' + targetPath + '/board?include=fields')).status()).toBe(404)
    expect((await member.request.get('/api/tasks/' + privateTask.id + '/fields')).status()).toBe(404)
  } finally {
    try {
      await narrow.close()
    } finally {
      cli('projects:members:remove', source.id, membership.id)
    }
  }

  await page.goto(targetPath + '/board')
  await page.getByRole('button', { name: shared.name, exact: true }).click()
  await expect(panel.getByLabel('Проверяющий', { exact: true })).toHaveValue('Анна Петрова')
  await expect(panel.getByLabel('Дата прогона', { exact: true })).toHaveValue('2028-02-21')

  const outsiderContext = await browser.newContext()
  try {
    const outsider = await outsiderContext.newPage()
    await signIn(outsider, 'board-outsider', '/tasks/' + shared.id)
    await expect(outsider.getByRole('alert')).toHaveText('Задача недоступна.')
    expect((await outsider.request.get('/api/tasks/' + shared.id + '/fields')).status()).toBe(404)
  } finally {
    await outsiderContext.close()
  }
})

test('показ и порядок полей сохраняются отдельно для пользователя, проекта и вида', async ({ page }) => {
  test.setTimeout(90_000)
  const project = cli<Project>('projects:create', '--code=VIS', 'Видимость полей · два вида')
  const other = cli<Project>('projects:create', '--code=DUE', 'Видимость полей · только срок')
  const [todo] = cli<ProjectBoard>('projects:board', project.id).sections
  const [, doing] = cli<ProjectBoard>('projects:board', other.id).sections
  const shared = cli<BoardTask>('tasks:create', project.id, todo.id, 'Согласовать общий сценарий')
  const firstOnBoard = cli<BoardTask>('tasks:create', project.id, todo.id, 'Задача перед общим сценарием')
  cli('tasks:move', '--before=' + shared.id, project.id, firstOnBoard.id, todo.id)
  cli('tasks:place', project.id, shared.id, other.id, doing.id)
  const reviewer = cli<TaskFieldDefinition>('projects:field-create', project.id, 'text', 'Проверяющий')
  const playtest = cli<TaskFieldDefinition>('projects:field-create', project.id, 'date', 'Дата прогона')
  cli('tasks:field-set', shared.id, 'deadline', '2028-02-29')
  cli('tasks:field-set', shared.id, reviewer.key, 'Анна Волкова')
  cli('tasks:field-set', shared.id, playtest.key, '2028-02-21')

  const originalBoard = cli<ProjectBoard>('projects:board', project.id)
  const originalOther = cli<ProjectBoard>('projects:board', other.id)
  const originalValues = cli<TaskField[]>('tasks:fields', shared.id)
  const originalDefinitions = cli<TaskFieldDefinition[]>('projects:fields', project.id)
  const boardPath = '/projects/' + project.id + '/board'
  const controls = page.getByRole('button', { name: 'Поля', exact: true })
  const board = page.locator('#project-kanban')
  const list = page.locator('#project-task-list')
  const boardCard = board.locator('.task-card').filter({ has: page.getByRole('button', { name: shared.name, exact: true }) })
  const listRow = list.getByRole('row').filter({ has: page.getByRole('button', { name: shared.name, exact: true }) })
  const boardFields = page.getByRole('dialog', { name: 'Поля на доске', exact: true })
  const listFields = page.getByRole('dialog', { name: 'Поля в списке', exact: true })
  const toggle = (dialog: Locator, name: string) => dialog.getByRole('checkbox', { name, exact: true })
  const save = async (dialog: Locator) => {
    await dialog.getByRole('button', { name: 'Сохранить', exact: true }).click()
    await expect(dialog).toBeHidden()
    await expect(controls).toBeFocused()
  }
  const showList = () => page.getByRole('button', { name: 'Список', exact: true }).click()
  const showBoard = () => page.getByRole('button', { name: 'Доска', exact: true }).click()
  const signOut = async () => {
    await page.getByRole('button', { name: 'Выйти', exact: true }).click()
    await expect(page.getByLabel('Логин', { exact: true })).toBeVisible()
  }

  await page.setViewportSize({ width: 1440, height: 900 })
  await signIn(page, 'board-owner', boardPath)
  await expect(boardCard.locator('dt')).toHaveText(['Срок'])
  await expect(board.locator('.task-id')).toHaveText(['VIS-' + firstOnBoard.id, 'VIS-' + shared.id])
  await page.getByRole('button', { name: 'Добавить колонку', exact: true }).click()
  const columnDraft = page.getByRole('form', { name: 'Новая колонка', exact: true })
  const columnName = columnDraft.getByLabel('Название колонки')
  await columnName.fill('Незавершённая колонка')
  await controls.click()
  await expect(boardFields).toBeVisible()
  await page.keyboard.press('Escape')
  await expect(boardFields).toBeHidden()
  await expect(columnName).toHaveValue('Незавершённая колонка')
  await columnDraft.getByRole('button', { name: 'Отмена', exact: true }).click()
  await controls.click()
  await toggle(boardFields, 'Дата прогона').check()
  await boardFields.getByRole('button', { name: 'Отмена', exact: true }).click()
  await expect(controls).toBeFocused()
  await expect(boardCard.locator('dt')).toHaveText(['Срок'])
  await controls.click()
  await expect(toggle(boardFields, 'Дата прогона')).not.toBeChecked()
  await toggle(boardFields, 'Проверяющий').check()
  await save(boardFields)
  await expect(boardCard.locator('dt')).toHaveText(['Срок', 'Проверяющий'])

  await boardCard.getByRole('button', { name: shared.name, exact: true }).click()
  const panel = page.locator('#task-panel')
  await expect(panel.getByLabel('Дата прогона', { exact: true })).toHaveValue('2028-02-21')
  await panel.getByRole('button', { name: 'Закрыть', exact: true }).click()

  await showList()
  await expect(list.getByRole('columnheader', { name: 'Срок', exact: true })).toBeVisible()
  await expect(listRow.locator('dt')).toHaveText(['Проверяющий', 'Дата прогона'])
  await controls.click()
  const raisePlaytest = listFields.getByRole('button', { name: 'Поднять «Дата прогона»', exact: true })
  await raisePlaytest.click()
  await raisePlaytest.click()
  await listFields.getByRole('button', { name: 'Опустить «Срок»', exact: true }).click()
  await save(listFields)
  await expect(listRow.locator('dt')).toHaveText(['Дата прогона', 'Проверяющий', 'Срок'])
  await expect(list.locator('.task-list-key')).toHaveText(['VIS-' + shared.id, 'VIS-' + firstOnBoard.id])
  await showBoard()
  await expect(boardCard.locator('dt')).toHaveText(['Срок', 'Проверяющий'])
  await page.reload()
  await expect(boardCard.locator('dt')).toHaveText(['Срок', 'Проверяющий'])
  await showList()
  await expect(listRow.locator('dt')).toHaveText(['Дата прогона', 'Проверяющий', 'Срок'])

  await page.setViewportSize({ width: 390, height: 844 })
  await controls.click()
  await expect(listFields).toBeInViewport({ ratio: 1 })
  const bounds = await listFields.boundingBox()
  expect(bounds && Math.round(bounds.y + bounds.height)).toBe(844)
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(390)
  await toggle(listFields, 'Срок').uncheck()
  await page.keyboard.press('Escape')
  await expect(listFields).toBeHidden()
  await expect(controls).toBeFocused()
  await expect(listRow.locator('dt')).toHaveText(['Дата прогона', 'Проверяющий', 'Срок'])

  await page.goto('/projects/' + other.id + '/board')
  const otherCard = board.locator('.task-card').filter({ has: page.getByRole('button', { name: shared.name, exact: true }) })
  await expect(otherCard.locator('dt')).toHaveText(['Срок'])
  const addColumn = page.getByRole('button', { name: 'Добавить колонку', exact: true })
  expect(Math.abs((await controls.boundingBox())!.y - (await addColumn.boundingBox())!.y)).toBeLessThan(5)
  await controls.click()
  await expect(boardFields.getByRole('checkbox')).toHaveCount(1)
  await expect(boardFields).toContainText('Встроенное поле')
  await expect(boardFields).toContainText('В проекте ещё нет пользовательских полей.')
  await expect(boardFields.getByRole('button', { name: 'Сохранить', exact: true })).toBeDisabled()
  await toggle(boardFields, 'Срок').uncheck()
  await save(boardFields)
  await expect(otherCard.locator('dt')).toHaveCount(0)
  await page.reload()
  await expect(otherCard).toBeVisible()
  await expect(otherCard.locator('dt')).toHaveCount(0)

  await page.goto('/tasks/' + shared.id)
  await expect(page.getByLabel('Срок', { exact: true })).toHaveValue('2028-02-29')
  await expect(page.getByLabel('Дата прогона', { exact: true })).toHaveValue('2028-02-21')
  await page.goto(boardPath)
  await expect(boardCard.locator('dt')).toHaveText(['Срок', 'Проверяющий'])
  await controls.click()
  await boardFields.getByRole('link', { name: 'Открыть «Поля задач»', exact: true }).click()
  await expect(page).toHaveURL(new RegExp('/projects/' + project.id + '/task-fields$'))
  await expect(page.getByRole('heading', { name: 'Поля задач', exact: true })).toBeVisible()

  const membership = cli<ProjectMember>('projects:members:add', project.id, 'board-member')
  try {
    await signOut()
    await signIn(page, 'board-member', boardPath)
    await expect(boardCard.locator('dt')).toHaveText(['Срок'])
    await controls.click()
    await expect(boardFields.getByRole('link', { name: 'Открыть «Поля задач»', exact: true })).toHaveCount(0)
    await toggle(boardFields, 'Срок').uncheck()
    await toggle(boardFields, 'Дата прогона').check()
    await save(boardFields)
    await page.reload()
    await expect(boardCard.locator('dt')).toHaveText(['Дата прогона'])
  } finally {
    cli('projects:members:remove', project.id, membership.id)
  }
  await signOut()
  await signIn(page, 'board-owner', boardPath)
  await expect(boardCard.locator('dt')).toHaveText(['Срок', 'Проверяющий'])
  expect(cli<ProjectBoard>('projects:board', project.id)).toEqual(originalBoard)
  expect(cli<ProjectBoard>('projects:board', other.id)).toEqual(originalOther)
  expect(cli<TaskField[]>('tasks:fields', shared.id)).toEqual(originalValues)
  expect(cli<TaskFieldDefinition[]>('projects:fields', project.id)).toEqual(originalDefinitions)
})

test('запись значения завершается после закрытия панели и переживает переключение задач', async ({ page }) => {
  const project = cli<Project>('projects:create', 'Проверка сохранения полей')
  const section = cli<ProjectBoard>('projects:board', project.id).sections[0]
  const first = cli<BoardTask>('tasks:create', project.id, section.id, 'Первая задача сохранения')
  const second = cli<BoardTask>('tasks:create', project.id, section.id, 'Вторая задача сохранения')
  const field = cli<TaskFieldDefinition>('projects:field-create', project.id, 'text', 'Ответственный')
  cli('tasks:field-set', first.id, field.key, 'Первое значение')
  cli('tasks:field-set', second.id, field.key, 'Другое значение')

  await page.setViewportSize({ width: 1440, height: 900 })
  await signIn(page, 'board-owner', '/projects/' + project.id + '/board')
  await page.getByRole('button', { name: 'Список', exact: true }).click()
  const panel = page.locator('#task-panel')
  const input = panel.getByLabel(field.name, { exact: true })
  const close = panel.getByRole('button', { name: 'Закрыть', exact: true })
  const open = (task: BoardTask) => page.getByRole('button', { name: task.name, exact: true }).click()
  const row = (task: BoardTask) => page.getByRole('row').filter({ hasText: task.name })
  const fieldUrl = '/api/tasks/' + first.id + '/fields/' + field.key
  const artifacts = process.env.STASIS_SA8_ARTIFACTS

  async function closeAndSwitch(value: string, reject = false) {
    const accepted = Promise.withResolvers<number>()
    const release = Promise.withResolvers<void>()
    await page.route('**' + fieldUrl, async route => {
      try {
        const response = reject ? undefined : await route.fetch()
        accepted.resolve(response?.status() ?? 500)
        await release.promise
        if (response) await route.fulfill({ response })
        else await route.fulfill({ status: 500, json: { error: 'test_failure' } })
      } catch (error) {
        accepted.reject(error)
        throw error
      }
    }, { times: 1 })
    await open(first)
    await input.fill(value)
    const delivered = page.waitForResponse(response => response.url().endsWith(fieldUrl) && response.request().method() === 'PATCH')
    try {
      await close.click()
      await expect(panel).toHaveCount(0)
      await open(second)
      await expect(input).toHaveValue('Другое значение')
      expect(await accepted.promise).toBe(reject ? 500 : 200)
      if (!reject) {
        await open(first)
        await expect(input).toHaveValue(value)
        await expect(input).toHaveAttribute('readonly', '')
        await open(second)
        await expect(input).toHaveValue('Другое значение')
      }
    } finally {
      release.resolve()
    }
    expect((await delivered).status()).toBe(reject ? 500 : 200)
  }

  await closeAndSwitch('Обновлено при закрытии')
  await expect(row(first)).toContainText('Обновлено при закрытии')
  await expect(row(second)).toContainText('Другое значение')
  await expect(input).toHaveValue('Другое значение')
  if (artifacts) await page.screenshot({ path: join(artifacts, 'field-saved-after-close.png') })
  await open(first)
  await expect(input).toHaveValue('Обновлено при закрытии')
  await close.click()

  await closeAndSwitch('Ввод для повторной попытки', true)
  await expect(page.getByRole('alert').filter({ hasText: 'Не удалось сохранить поле' })).toBeVisible()
  await expect(row(first)).toContainText('Обновлено при закрытии')
  expect(cli<TaskField[]>('tasks:fields', first.id)).toContainEqual({ ...field, value: 'Обновлено при закрытии' })
  await open(first)
  await expect(input).toHaveValue('Ввод для повторной попытки')
  if (artifacts) await page.screenshot({ path: join(artifacts, 'field-save-retry.png') })
  await panel.getByRole('button', { name: 'Повторить сохранение' }).click()
  await expect(row(first)).toContainText('Ввод для повторной попытки')
  await expect(panel.getByRole('alert')).toHaveCount(0)
  await input.fill('Сохранено при переключении')
  await open(second)
  await expect(row(first)).toContainText('Сохранено при переключении')
  await expect(input).toHaveValue('Другое значение')
  await open(first)
  await input.fill('Сохранено при закрытии клавишей')
  await input.press('Escape')
  await expect(panel).toHaveCount(0)
  await expect(row(first)).toContainText('Сохранено при закрытии клавишей')
  expect(cli<TaskField[]>('tasks:fields', second.id)).toContainEqual({ ...field, value: 'Другое значение' })
})

for (const [surface, failure] of [
  ['панель с доски', 500],
  ['постоянная страница', 422],
  ['панель связанной задачи', 'connectionreset'],
] as const) {
  test('SA-137: независимые черновики полей — ' + surface, async ({ page }) => {
    test.setTimeout(60_000)
    const project = cli<Project>('projects:create', 'Проверка черновиков полей')
    const section = cli<ProjectBoard>('projects:board', project.id).sections[0]
    const first = cli<BoardTask>('tasks:create', project.id, section.id, 'Задача с черновиком')
    const second = cli<BoardTask>('tasks:create', project.id, section.id, 'Другая задача')
    const a = cli<TaskFieldDefinition>('projects:field-create', project.id, 'number', 'Баллы')
    const b = cli<TaskFieldDefinition>('projects:field-create', project.id, 'text', 'Отметка')
    cli('tasks:relation-add', second.id, first.id, 'waits_for')
    cli('tasks:field-set', first.id, a.key, '1')
    cli('tasks:field-set', first.id, b.key, 'Исходная отметка')
    cli('tasks:field-set', second.id, a.key, '9')

    const boardPath = '/projects/' + project.id + '/board'
    const taskPath = '/tasks/' + first.id
    const initialPath = failure === 422 ? taskPath : boardPath
    const editor = page.getByRole('region', { name: 'Поля задачи', exact: true })
    const inputA = editor.getByLabel(a.name, { exact: true })
    const inputB = editor.getByLabel(b.name, { exact: true })
    const errorA = editor.getByRole('alert').filter({ hasText: '«Баллы»' })
    const errorB = editor.getByRole('alert').filter({ hasText: '«Отметка»' })
    const retry = (field: TaskFieldDefinition) =>
      editor.getByRole('button', { name: 'Повторить сохранение поля «' + field.name + '»' })
    const urlA = '**/api/tasks/' + first.id + '/fields/' + a.key
    const draftA = failure === 422 ? 'не число' : '5'
    const savedB = 'Новая отметка'
    const draftB = failure === 500 ? 'Вторая отметка' : savedB

    async function openFirst() {
      if (failure === 422) await page.goto(taskPath)
      else if (failure === 'connectionreset') await page.locator('#relation-' + first.id).click()
      else await page.locator('#task-title-' + first.id).click()
      await expect(inputA).toBeEditable()
    }

    async function enter(input: Locator, value: string) {
      await input.fill(value)
      await input.press('Enter')
    }

    function savedFields() {
      return Object.fromEntries(cli<TaskField[]>('tasks:fields', first.id).map(field => [field.key, field.value]))
    }

    await signIn(page, 'board-owner', initialPath)
    if (failure === 500) {
      await page.getByRole('textbox', { name: 'Поиск по названию, описанию или ID' }).fill('задача')
      await expect(page.getByRole('button', { name: /Сохранить вид/ })).toBeVisible()
    }
    if (failure === 'connectionreset') await page.locator('#task-title-' + second.id).click()
    if (failure !== 422) await openFirst()
    await expect(inputA).toHaveValue('1')
    if (failure === 500) {
      await page.route(urlA, route => route.fulfill({ status: 500, json: { error: 'test_failure' } }), { times: 1 })
    } else if (failure === 'connectionreset') {
      await page.route(urlA, route => route.abort('connectionreset'), { times: 1 })
    }
    await enter(inputA, draftA)
    await expect(errorA).toHaveText(failure === 422
      ? 'Проверьте значение поля «Баллы».'
      : 'Не удалось сохранить поле «Баллы». Попробуйте ещё раз.')
    await expect(retry(a)).toHaveCount(failure === 422 ? 0 : 1)
    const refreshed = failure === 500
      ? page.waitForResponse(response => response.request().method() === 'GET'
        && new URL(response.url()).pathname === '/api/projects/' + project.id + '/board'
        && new URL(response.url()).searchParams.get('query') === 'задача')
      : undefined
    await enter(inputB, savedB)
    await expect(editor.getByRole('status')).toHaveText('Значение поля «Отметка» сохранено.')
    if (refreshed) expect((await refreshed).ok()).toBe(true)
    await expect(inputA).toBeEditable()
    await expect(inputA).toHaveValue(draftA)
    await expect(errorA).toBeVisible()
    expect(savedFields()).toMatchObject({ [a.key]: '1', [b.key]: savedB })
    if (failure === 500) {
      await page.route('**/api/tasks/' + first.id + '/fields/' + b.key,
        route => route.fulfill({ status: 500, json: { error: 'test_failure' } }), { times: 1 })
      await enter(inputB, draftB)
      await expect(errorB).toBeVisible()
      await expect(errorA).toBeVisible()
    }

    if (failure === 422) await page.goto('/tasks/' + second.id)
    else if (failure === 'connectionreset') await page.locator('#relation-' + second.id).click()
    else await page.locator('#task-title-' + second.id).click()
    await expect(inputA).toHaveValue('9')
    await expect(editor.getByRole('alert')).toHaveCount(0)
    await openFirst()
    await expect(inputA).toHaveValue(draftA)
    await expect(inputB).toHaveValue(draftB)
    await expect(errorA).toBeVisible()

    if (failure === 422) {
      const membership = cli<ProjectMember>('projects:members:add', project.id, 'board-member')
      const loginInput = page.getByLabel('Логин', { exact: true })
      try {
        await page.getByRole('button', { name: 'Выйти' }).click()
        await expect(loginInput).toBeVisible()
        await signIn(page, 'board-member', taskPath)
        await expect(inputA).toHaveValue('1')
        await expect(inputB).toHaveValue(savedB)
        await expect(editor.getByRole('alert')).toHaveCount(0)
        await page.getByRole('button', { name: 'Выйти' }).click()
        await expect(loginInput).toBeVisible()
        await signIn(page, 'board-owner', taskPath)
        await expect(inputA).toHaveValue(draftA)
        await expect(errorA).toBeVisible()
      } finally {
        cli('projects:members:remove', project.id, membership.id)
      }
      await enter(inputA, '5')
    } else {
      await retry(a).click()
    }
    await expect(editor.getByRole('status')).toHaveText('Значение поля «Баллы» сохранено.')
    await expect(inputA).toHaveValue('5')
    await expect(inputB).toHaveValue(draftB)
    expect(savedFields()).toMatchObject({ [a.key]: '5', [b.key]: savedB })
    if (failure === 500) {
      await expect(errorB).toBeVisible()
      await expect(errorA).toHaveCount(0)
      await retry(b).click()
      await expect(editor.getByRole('status')).toHaveText('Значение поля «Отметка» сохранено.')
    }
    await expect(editor.getByRole('alert')).toHaveCount(0)
    expect(savedFields()).toMatchObject({ [a.key]: '5', [b.key]: draftB })
  })
}

test('список сохраняет числовой порядок задач после перестановки, переименования и смены колонки', async ({ page }) => {
  test.setTimeout(60_000)
  const code = 'L' + Date.now().toString(36).slice(-7).toUpperCase()
  const project = cli<Project>('projects:create', 'Проверка списка задач', '--code=' + code)
  const [todo, doing] = cli<ProjectBoard>('projects:board', project.id).sections
  const tasks: BoardTask[] = []
  for (let index = 1; index <= 10; index++) {
    const name = index === 3 ? 'Оченьдлинноеназваниебезпробелов'.repeat(6) : 'Задача списка ' + index
    tasks.push(cli<BoardTask>('tasks:create', project.id, index % 2 ? doing.id : todo.id, name))
  }
  const second = tasks[1]
  const tenth = tasks[9]
  cli('tasks:move', project.id, tenth.id, todo.id, '--before=' + second.id)
  const expectedKeys = tasks.map(({ key }) => key!)
  const boardOrder = () => cli<ProjectBoard>('projects:board', project.id).sections.map(({ tasks }) => tasks.map(({ id }) => id))
  const originalOrder = boardOrder()
  expect(originalOrder[0].slice(0, 2)).toEqual([tenth.id, second.id])

  await page.setViewportSize({ width: 1440, height: 900 })
  await signIn(page, 'board-owner', `/projects/${project.id}/board`)
  const showList = page.getByRole('button', { name: 'Список', exact: true })
  const showBoard = page.getByRole('button', { name: 'Доска', exact: true })
  const list = page.getByRole('table', { name: 'Задачи проекта' })
  const entries = list.getByRole('rowgroup').getByRole('row')
  const keys = () => entries.locator('.task-list-key')
  const column = (id: number) => page.locator(`[aria-labelledby="section-${id}"]`)
  const todoTitles = column(todo.id).locator('.task-card h4')

  await showList.focus()
  await page.keyboard.press('Enter')
  await expect(showList).toBeFocused()
  await expect(keys()).toHaveText(expectedKeys)
  await showBoard.click()
  await expect(todoTitles).toHaveText([tenth, second, tasks[3], tasks[5], tasks[7]].map(({ name }) => name))
  expect(boardOrder()).toEqual(originalOrder)

  // Change the kanban order using its existing move action.
  await selectCardAction(page.locator('.task-card').filter({ has: page.locator('#task-title-' + second.id) }), 'Переместить')
  let move = page.getByRole('form', { name: 'Перемещение задачи' })
  await move.getByLabel('Позиция').selectOption(String(tenth.id))
  await move.getByRole('button', { name: 'Переместить' }).click()
  await expect(todoTitles.first()).toHaveText(second.name)
  await showList.click()
  await expect(keys()).toHaveText(expectedKeys)

  const row = entries.filter({ has: page.getByText(second.key!, { exact: true }) })
  const panel = page.getByRole('complementary', { name: second.name })
  await row.getByRole('button', { name: second.name, exact: true }).focus()
  await page.keyboard.press('Enter')
  await expect(panel.getByRole('heading', { name: second.name })).toBeFocused()
  await panel.getByRole('button', { name: 'Редактировать' }).click()
  const nameInput = panel.getByLabel('Название задачи')
  const renamed = 'Переименовано из списка'
  await nameInput.fill(renamed)
  await showBoard.click()
  await showList.click()
  await expect(nameInput).toHaveValue(renamed)
  await panel.getByRole('button', { name: 'Сохранить задачу' }).click()
  await expect(row.getByRole('button', { name: renamed, exact: true })).toBeFocused()
  await expect(keys()).toHaveText(expectedKeys)

  await page.setViewportSize({ width: 390, height: 844 })
  const wrapsWithoutOverflow = await entries.nth(2).evaluate((element) => {
    const title = element.querySelector<HTMLElement>('.task-list-title')!
    const key = element.querySelector('.task-list-key')!
    return title.scrollWidth <= title.clientWidth && title.getBoundingClientRect().bottom <= key.getBoundingClientRect().top
  })
  expect(wrapsWithoutOverflow).toBe(true)
  const actions = row.getByRole('button', { name: /Действия задачи/ })
  await actions.focus()
  await page.keyboard.press('ArrowDown')
  await expect(row.getByRole('menuitem', { name: 'Переместить' })).toBeFocused()
  await page.keyboard.press('Enter')
  move = page.getByRole('form', { name: 'Перемещение задачи' })
  await expect(move.getByLabel('Колонка')).toBeFocused()
  await move.getByLabel('Колонка').selectOption(String(doing.id))
  await move.getByRole('button', { name: 'Переместить' }).click()
  await expect(row.getByRole('button', { name: renamed, exact: true })).toBeFocused()
  await expect(row.locator('.task-list-section')).toHaveText(doing.name)
  await expect(keys()).toHaveText(expectedKeys)

  await page.reload()
  const movedTitle = column(doing.id).locator('#task-title-' + second.id)
  await expect(movedTitle).toHaveText(renamed)
  await showList.click()
  await expect(keys()).toHaveText(expectedKeys)
  await expect(row.locator('.task-list-section')).toHaveText(doing.name)
  expect(cli<BoardTask>('tasks:show', project.id, second.id)).toMatchObject({
    id: second.id, key: second.key, name: renamed, sectionId: doing.id,
  })
})

test('панель сохраняет геометрию канбана и прокрутку в обеих осях', async ({ page }) => {
  test.setTimeout(75_000)
  const project = cli<Project>('projects:create', 'Панель поверх доски')
  const [first] = cli<ProjectBoard>('projects:board', project.id).sections
  cli('projects:sections:create', project.id, 'Проверка')
  const middle = cli<BoardSection>('projects:sections:create', project.id, 'Ревью')
  const last = cli<BoardSection>('projects:sections:create', project.id, 'Выпуск')
  const desktopNeighbor = cli<BoardTask>('tasks:create', project.id, middle.id, 'Проверить сборку')
  const origin = cli<BoardTask>('tasks:create', project.id, last.id, 'Согласовать сценарий',
    '--description=Сверить сценарий с командой перед выпуском.')
  const mobileNeighbor = cli<BoardTask>('tasks:create', project.id, last.id, 'Обновить инструкцию')
  for (let index = 1; index <= 14; index++) {
    cli('tasks:create', project.id, first.id, `Проверка ${index}`, '--description=Подробности проверки доски.')
  }

  await signIn(page, 'board-owner', `/projects/${project.id}/board`)
  const board = page.getByRole('region', { name: 'Доска проекта' })
  const title = (task: BoardTask) => page.getByRole('button', { name: task.name, exact: true })
  const panel = page.getByRole('complementary')
  const close = panel.getByRole('button', { name: 'Закрыть' })
  const geometry = () => board.evaluate((element) => {
    const rect = (node: Element) => {
      const { x, y, width, height } = node.getBoundingClientRect()
      return { x, y, width, height }
    }
    const columns = element.querySelector<HTMLElement>('.columns')!
    return {
      board: rect(element), columns: rect(columns),
      columnRects: [...columns.children].map(rect),
      scrollLeft: columns.scrollLeft, scrollTop: element.scrollTop,
    }
  })
  const clickTitle = async (task: BoardTask) => {
    const box = (await title(task).boundingBox())!
    await page.mouse.click(box.x + 5, box.y + box.height / 2)
  }

  for (const width of [1440, 1025, 900, 737, 736, 390]) {
    await test.step(`Ширина ${width} px`, async () => {
      const mobile = width <= 736
      const neighbor = mobile ? mobileNeighbor : desktopNeighbor
      await page.setViewportSize({ width, height: 844 })
      await expect(title(origin)).toBeVisible()
      await title(origin).evaluate((element) => {
        const columns = element.closest<HTMLElement>('.columns')!
        const board = columns.closest<HTMLElement>('.board')!
        columns.scrollLeft = columns.scrollWidth
        board.scrollTop += element.getBoundingClientRect().top - board.getBoundingClientRect().top - 35
      })
      const before = await geometry()
      expect(before.scrollLeft).toBeGreaterThan(0)
      expect(before.scrollTop).toBeGreaterThan(0)

      await clickTitle(origin)
      await expect(panel.getByRole('heading', { name: origin.name })).toBeFocused()
      expect(await geometry()).toEqual(before)
      const bounds = (await panel.boundingBox())!
      expect(bounds.x + bounds.width).toBeCloseTo(before.board.x + before.board.width, 0)
      expect(bounds.y + bounds.height).toBeCloseTo(before.board.y + before.board.height, 0)
      if (mobile) {
        expect(bounds.width).toBe(before.board.width)
        expect(bounds.y).toBeGreaterThan(before.board.y)
      } else {
        expect(bounds.height).toBe(before.board.height)
        expect(bounds.x).toBeGreaterThan(before.board.x)
      }

      await panel.getByRole('tab', { name: 'Комментарии' }).click()
      await expect(panel.getByRole('tab', { name: 'Комментарии' })).toHaveAttribute('aria-selected', 'true')
      expect(await geometry()).toEqual(before)
      await panel.getByRole('tab', { name: 'Описание' }).click()

      await clickTitle(neighbor)
      await expect(panel.getByRole('heading', { name: neighbor.name })).toBeFocused()
      expect(await geometry()).toEqual(before)
      await panel.getByRole('button', { name: 'Редактировать' }).click()
      await expect(panel.getByLabel('Название задачи')).toBeFocused()
      await panel.getByLabel('Описание задачи').fill('Локальный черновик проверки.')
      await panel.getByRole('button', { name: 'Отмена' }).click()
      await expect(panel.getByRole('button', { name: 'Редактировать' })).toBeFocused()
      expect(await geometry()).toEqual(before)

      if (width === 390) {
        const projects = page.getByRole('button', { name: 'Проекты', exact: true })
        await projects.click()
        await expect(page.getByRole('navigation', { name: 'Проекты' })
          .getByRole('link', { name: project.name, exact: true })
          .and(page.locator('[aria-current="page"]'))).toBeVisible()
        await expect(panel).toBeVisible()
        await projects.click()
        expect(await geometry()).toEqual(before)

        const card = board.getByRole('article').filter({ has: title(neighbor) })
        const actions = card.getByRole('button', { name: /Действия задачи/ })
        await actions.click({ timeout: 5000 })
        const move = card.getByRole('menuitem', { name: 'Переместить' })
        await expect(move).toBeFocused()
        await move.press('Escape')
        await expect(actions).toBeFocused()
        await expect(panel).toBeVisible()
      }

      // Scroll the exposed board until the origin is out of view, then restore focus without scrolling.
      await page.mouse.move(before.columns.x + 30, before.board.y + 120)
      await page.mouse.wheel(-120, 0)
      await expect.poll(async () => (await geometry()).scrollLeft).toBeLessThan(before.scrollLeft)
      await page.mouse.wheel(0, 420)
      await expect.poll(async () => (await geometry()).scrollTop).toBeGreaterThan(before.scrollTop)
      const scrolled = await geometry()
      await close.press('Escape')
      await expect(panel).toHaveCount(0)
      await expect(title(neighbor)).toBeFocused()
      expect(await geometry()).toEqual(scrolled)

      await title(origin).click()
      const reopened = await geometry()
      await close.click()
      await expect(title(origin)).toBeFocused()
      expect(await geometry()).toEqual(reopened)
    })
  }
})

test('постоянная ссылка открывает отдельную задачу из обеих досок', async ({ browser, page, context }) => {
  const source = cli<Project>('projects:create', 'Доска постоянной ссылки', '--code=GL')
  const target = cli<Project>('projects:create', 'Вторая доска постоянной ссылки', '--code=GR')
  const sourceColumn = cli<ProjectBoard>('projects:board', source.id).sections[0]
  const targetColumn = cli<ProjectBoard>('projects:board', target.id).sections[1]
  const name = 'Задача по постоянной ссылке'
  const description = 'Общее описание задачи на двух досках.'
  const task = cli<BoardTask>('tasks:create', source.id, sourceColumn.id, name, `--description=${description}`)
  cli('tasks:place', source.id, task.id, target.id, targetColumn.id)

  await context.grantPermissions(['clipboard-read', 'clipboard-write'])
  await signIn(page, 'board-owner', `/projects/${source.id}/board`)
  const pathname = `/tasks/${task.id}`
  const permalink = new URL(pathname, page.url()).href
  const command = `php cli/stasis tasks:show ${task.id} --json`
  const agentText = `ID задачи: ${task.id}\n${command}`
  const clipboard = async (tab: Page) => (await tab.evaluate(() => navigator.clipboard.readText())).replaceAll('\r\n', '\n')
  const copy = async (tab: Page, scope: Locator, label: string, value: string) => {
    await scope.getByRole('button', { name: label, exact: true }).click({ timeout: 4000 })
    await expect.poll(() => clipboard(tab)).toBe(value)
  }

  for (const [project, column] of [[source, sourceColumn], [target, targetColumn]] as const) {
    await page.goto(`/projects/${project.id}/board`)
    await page.getByRole('button', { name, exact: true }).click()
    const panel = page.getByRole('complementary', { name })
    await expect(panel.getByText(column.name, { exact: true })).toBeVisible()
    await expect(panel.getByText(`${project.code}-${task.id}`, { exact: true })).toBeVisible()
    await expect(panel.getByRole('button', { name: 'Редактировать' })).toBeVisible()
    await copy(page, panel, 'Скопировать ссылку', permalink)
    await copy(page, panel, 'Скопировать для ИИ', agentText)
    const [php, ...argumentsFromClipboard] = (await clipboard(page)).split('\n')[1].split(' ')
    const result = spawnSync(php, argumentsFromClipboard, {
      cwd: repository,
      env: { ...process.env, STASIS_API_URL: apiUrl, STASIS_TOKEN: process.env.STASIS_E2E_TOKEN },
      encoding: 'utf8',
      timeout: 15_000,
    })
    expect(result.status, result.stderr).toBe(0)
    expect(JSON.parse(result.stdout)).toMatchObject({ id: task.id, name, description, placements: [
      { projectId: source.id }, { projectId: target.id },
    ] })
  }

  const standalone = await context.newPage()
  await standalone.bringToFront()
  await standalone.goto(permalink)
  const assertStandalone = async (tab: Page, visibleProjects: Project[] = [source, target]) => {
    const main = tab.getByRole('main')
    await expect(main.getByRole('heading', { name })).toBeVisible()
    await expect(main.getByText(`ID ${task.id}`, { exact: true })).toBeVisible()
    await expect(main.getByText(description, { exact: true })).toBeVisible()
    const placements = main.getByRole('region', { name: 'Размещения', exact: true })
    await expect(placements.getByRole('link')).toHaveText(visibleProjects.map(project => project.name))
    await expect(main.getByRole('button', { name: 'Редактировать', exact: true })).toBeVisible()
    await expect(tab.getByRole('complementary')).toHaveCount(0)
    await expect(tab).toHaveURL(permalink)
  }
  await assertStandalone(standalone)
  await standalone.setViewportSize({ width: 390, height: 844 })
  await standalone.reload()
  await assertStandalone(standalone)
  await copy(standalone, standalone.getByRole('main'), 'Скопировать ссылку', permalink)
  await copy(standalone, standalone.getByRole('main'), 'Скопировать для ИИ', agentText)
  cli('projects:update', source.id, '--code=GL2')
  await standalone.reload()
  await assertStandalone(standalone)

  const memberContext = await browser.newContext()
  const outsiderContext = await browser.newContext()
  try {
    cli('projects:members:add', source.id, 'board-member')
    const member = await memberContext.newPage()
    await signIn(member, 'board-member', pathname)
    await assertStandalone(member, [source])
    const outsider = await outsiderContext.newPage()
    await signIn(outsider, 'board-outsider', pathname)
    await expect(outsider.getByRole('alert')).toHaveText('Задача недоступна.')
    await expect(outsider.getByRole('heading', { name })).toHaveCount(0)
    await expect(outsider).toHaveURL(permalink)
  } finally {
    await memberContext.close()
    await outsiderContext.close()
    const member = cli<ProjectMember[]>('projects:members:list', source.id).find(({ login }) => login === 'board-member')
    if (member) cli('projects:members:remove', source.id, member.id)
  }
})

test('разделы проектов и ключи общей задачи совпадают в браузере и CLI', async ({ browser, page }) => {
  const studio = 'Студия сквозной проверки'
  const archive = 'Закрытый раздел сквозной проверки'
  const sourceName = 'Общая доска с кодом'
  const targetName = 'Закрытая доска с кодом'
  const taskName = 'Одна задача на двух досках'
  const target = cli<Project>('projects:create', targetName, '--code=UX')
  const targetColumn = cli<ProjectBoard>('projects:board', target.id).sections[1]
  await page.setViewportSize({ width: 390, height: 844 })
  await signIn(page, 'board-owner')

  const sectionForm = page.getByRole('form', { name: 'Новый раздел' })
  const createSection = async (name: string) => {
    await sectionForm.getByLabel('Название раздела').fill(name)
    await sectionForm.getByRole('button', { name: 'Создать раздел' }).click()
  }
  await createSection(studio)
  await expect(page.getByRole('region', { name: studio })).toBeVisible()
  await createSection(studio.toLowerCase())
  await expect(sectionForm.getByRole('alert')).toHaveText('У вас уже есть раздел с таким названием.')
  await createSection(archive)
  await expect(page.getByRole('region', { name: archive })).toBeVisible()
  const ownSections = cli<ProjectSection[]>('project-sections:list')
  const studioId = ownSections.find(({ name }) => name === studio)!.id
  const archiveId = ownSections.find(({ name }) => name === archive)!.id
  cli<Project>('projects:update', target.id, '--project-section=' + archiveId)
  await page.reload()
  await expect(page.getByRole('region', { name: archive }).getByRole('link', { name: targetName })).toBeVisible()

  const newProject = page.getByRole('form', { name: 'Новый проект' })
  await newProject.getByLabel('Название', { exact: true }).fill(sourceName)
  await newProject.getByLabel('Код проекта').fill('ux')
  await newProject.getByLabel('Раздел проекта').selectOption({ label: studio })
  await newProject.getByRole('button', { name: 'Создать проект' }).click()
  await expect(newProject.getByRole('alert')).toHaveText('Этот код проекта уже занят.')
  await newProject.getByLabel('Код проекта').fill('sa')
  await newProject.getByRole('button', { name: 'Создать проект' }).click()
  const sourceLink = () => page.getByRole('link', { name: sourceName })
  await expect(page.getByRole('region', { name: studio }).getByRole('link', { name: sourceName })).toBeVisible()
  const source = cli<Project[]>('projects:list').find(({ name }) => name === sourceName)!
  expect(source).toMatchObject({ code: 'SA', projectSectionId: studioId })
  const sourceColumn = cli<ProjectBoard>('projects:board', source.id).sections[0]
  const task = cli<BoardTask>('tasks:create', source.id, sourceColumn.id, taskName, '--description=Общее описание')
  const targetTask = cli<BoardTask>('tasks:place', source.id, task.id, target.id, targetColumn.id)
  expect(task).toMatchObject({ id: task.id, key: 'SA-' + task.id, sectionId: sourceColumn.id, position: 0 })
  expect(targetTask).toMatchObject({ id: task.id, key: 'UX-' + task.id, sectionId: targetColumn.id, position: 0 })

  const boardLink = page.getByRole('link', { name: 'Открыть доску' })
  const checkCardAndPanel = async (key: string) => {
    const card = page.getByRole('article').filter({ hasText: taskName })
    await expect(card.getByText(key, { exact: true })).toBeVisible()
    await card.getByRole('button', { name: taskName, exact: true }).click()
    await expect(page.getByRole('complementary').getByText(key, { exact: true })).toBeVisible()
  }
  await sourceLink().click()
  await boardLink.click()
  await checkCardAndPanel('SA-' + task.id)
  await page.goto('/projects/' + target.id + '/board')
  await checkCardAndPanel('UX-' + task.id)

  const memberContext = await browser.newContext()
  const member = cli<ProjectMember>('projects:members:add', source.id, 'board-member')
  try {
    const memberPage = await memberContext.newPage()
    await signIn(memberPage, 'board-member')
    await expect(memberPage.getByRole('region', { name: studio }).getByRole('link', { name: sourceName })).toBeVisible()
    await expect(memberPage.getByText(archive, { exact: true })).toHaveCount(0)
    await expect(memberPage.getByText(targetName, { exact: true })).toHaveCount(0)
    const memberCli = cliClient(process.env.STASIS_E2E_MEMBER_TOKEN)
    expect(memberCli<ProjectSection[]>('project-sections:list')).toEqual([ownSections.find(({ id }) => id === studioId)])
    expect(memberCli<BoardTask>('tasks:show', source.id, task.id)).toEqual(task)
    await memberPage.goto('/projects/' + target.id + '/board')
    await expect(memberPage.getByRole('alert')).toHaveText('Проект недоступен.')
  } finally {
    await memberContext.close()
    cli('projects:members:remove', source.id, member.id)
  }

  await page.goto('/projects/' + source.id)
  const edit = page.getByRole('form', { name: 'О проекте' })
  const save = edit.getByRole('button', { name: 'Сохранить изменения' })
  await edit.getByLabel('Код проекта').fill('ST')
  await edit.getByLabel('Раздел проекта').selectOption({ label: archive })
  await save.click()
  await expect(edit.getByRole('status')).toHaveText('Изменения сохранены.')
  await page.getByRole('link', { name: 'К списку проектов' }).click()
  await expect(page.getByRole('region', { name: archive }).getByRole('link', { name: sourceName })).toBeVisible()
  await sourceLink().click()
  await edit.getByLabel('Раздел проекта').selectOption({ label: 'Без раздела' })
  await save.click()
  await expect(edit.getByRole('status')).toHaveText('Изменения сохранены.')
  await page.getByRole('link', { name: 'К списку проектов' }).click()
  await expect(page.getByRole('region', { name: 'Без раздела' }).getByRole('link', { name: sourceName })).toBeVisible()
  await sourceLink().click()
  await boardLink.click()
  await checkCardAndPanel('ST-' + task.id)
  expect(cli<Project>('projects:show', source.id)).not.toHaveProperty('projectSectionId')
  expect(cli<BoardTask>('tasks:show', source.id, task.id)).toEqual({ ...task, key: 'ST-' + task.id })
  expect(cli<BoardTask>('tasks:show', target.id, task.id)).toEqual(targetTask)
})

test('владелец переименовывает и удаляет разделы с сохранением проектов и доступа', async ({ browser, page }) => {
  test.setTimeout(60_000)
  const shared = cli<ProjectSection>('project-sections:create', 'Студия для удаления')
  const empty = cli<ProjectSection>('project-sections:create', 'Пустой раздел для удаления')
  const project = cli<Project>('projects:create', 'Проект из удалённого раздела', '--project-section=' + shared.id)
  const second = cli<Project>('projects:create', 'Второй проект из раздела', '--project-section=' + shared.id)
  const { id: columnId } = cli<ProjectBoard>('projects:board', project.id).sections[0]
  const task = cli<BoardTask>('tasks:create', project.id, columnId, 'Задача остаётся на доске')
  const member = cli<ProjectMember>('projects:members:add', project.id, 'board-member')
  const memberCli = cliClient(process.env.STASIS_E2E_MEMBER_TOKEN)
  const memberContext = await browser.newContext()
  const boardPath = '/projects/' + project.id + '/board'
  const group = (target: Page, name: string) => target.getByRole('region', { name, exact: true })
  const menu = (target: Page, name: string) => target.getByLabel('Действия раздела «' + name + '»', { exact: true })
  async function openAction(name: string, action: string) {
    await menu(page, name).click()
    await group(page, name).getByRole('button', { name: action, exact: true }).click()
    return page.getByRole('dialog')
  }

  try {
    const memberPage = await memberContext.newPage()
    await signIn(memberPage, 'board-member')
    await expect(group(memberPage, shared.name).getByRole('link', { name: project.name, exact: true })).toBeVisible()
    await expect(menu(memberPage, shared.name)).toHaveCount(0)
    expect(() => memberCli('project-sections:rename', shared.id, 'Чужое имя')).toThrow('Раздел проектов недоступен')
    expect(() => memberCli('project-sections:delete', shared.id, '--yes')).toThrow('Раздел проектов недоступен')

    await signIn(page, 'board-owner')
    const boardPage = await page.context().newPage()
    await boardPage.goto(boardPath)
    const sidebar = boardPage.getByRole('navigation', { name: 'Проекты' })
    await expect(sidebar.getByRole('group', { name: shared.name })).toBeVisible()
    await page.bringToFront()

    const rename = await openAction(shared.name, 'Переименовать…')
    const input = rename.getByRole('textbox', { name: 'Название раздела' })
    await expect(input).toBeFocused()
    await input.fill('Отмена переименования')
    await page.keyboard.press('Escape')
    await expect(menu(page, shared.name)).toBeFocused()
    await expect(group(page, shared.name)).toBeVisible()

    await openAction(shared.name, 'Переименовать…')
    await input.fill(empty.name.toLowerCase())
    await rename.getByRole('button', { name: 'Сохранить', exact: true }).click()
    await expect(rename.getByRole('alert')).toHaveText('У вас уже есть раздел с таким названием.')
    const newName = 'Переименованная студия'
    await input.fill(newName)
    await rename.getByRole('button', { name: 'Сохранить', exact: true }).click()
    await expect(group(page, newName).getByRole('link', { name: project.name, exact: true })).toBeVisible()
    await expect(sidebar.getByRole('group', { name: newName })).toBeVisible()

    const deletion = await openAction(newName, 'Удалить…')
    await expect(deletion.getByRole('button', { name: 'Отмена' })).toBeFocused()
    await deletion.getByRole('button', { name: 'Отмена' }).click()
    await expect(group(page, newName)).toBeVisible()
    await openAction(empty.name, 'Удалить…')
    await deletion.getByRole('button', { name: 'Удалить раздел' }).click()
    await expect(group(page, empty.name)).toHaveCount(0)
    await expect(page.getByRole('heading', { name: 'Мои проекты' })).toBeFocused()

    await page.getByLabel('Раздел проекта').selectOption({ label: newName })
    await openAction(newName, 'Удалить…')
    await deletion.getByRole('button', { name: 'Удалить раздел' }).click()
    const ungrouped = group(page, 'Без раздела')
    await expect(ungrouped.getByRole('link', { name: project.name, exact: true })).toHaveAttribute('href', '/projects/' + project.id)
    await expect(ungrouped.getByRole('link', { name: second.name, exact: true })).toBeVisible()
    await expect(page.getByLabel('Раздел проекта').locator('option:checked')).toHaveText('Без раздела')
    await expect(menu(page, 'Без раздела')).toHaveCount(0)
    await page.reload()
    await expect(group(page, newName)).toHaveCount(0)
    await expect(ungrouped.getByRole('link', { name: project.name, exact: true })).toBeVisible()
    await expect(sidebar.getByRole('group', { name: 'Без раздела' }).getByRole('link', { name: project.name, exact: true })).toHaveAttribute('aria-current', 'page')
    await memberPage.reload()
    await expect(group(memberPage, 'Без раздела').getByRole('link', { name: project.name, exact: true })).toBeVisible()
    await expect(memberPage.getByRole('link', { name: second.name, exact: true })).toHaveCount(0)
    await memberPage.goto(boardPath)
    await expect(memberPage.getByRole('button', { name: task.name, exact: true })).toBeVisible()
    expect(memberCli<BoardTask>('tasks:show', project.id, task.id)).toEqual(task)
  } finally {
    await memberContext.close()
    cli('projects:members:remove', project.id, member.id)
  }
})

test('сайдбар группирует проекты и открывает выбранную доску одним переходом', async ({ page }) => {
  const section = cli<ProjectSection>('project-sections:create', 'Навигация — рабочие проекты')
  cli<ProjectSection>('project-sections:create', 'Навигация — пустой раздел')
  const source = cli<Project>('projects:create', 'Навигация A', '--project-section=' + section.id)
  const target = cli<Project>('projects:create', 'Навигация B', '--project-section=' + section.id)
  const ungrouped = cli<Project>('projects:create', 'Навигация без раздела')
  const targetColumn = cli<ProjectBoard>('projects:board', target.id).sections[0]
  cli('tasks:create', target.id, targetColumn.id, 'Карточка на второй доске')

  await page.setViewportSize({ width: 1440, height: 900 })
  await signIn(page, 'board-owner', '/projects/' + source.id + '/board')
  const nav = page.getByRole('navigation', { name: 'Проекты' })
  const group = nav.getByRole('group', { name: section.name })
  const current = nav.locator('[aria-current="page"]')
  await expect(group.getByRole('link', { name: source.name, exact: true })).toBeVisible()
  await expect(current).toHaveText(source.name)
  await expect(nav.getByRole('group', { name: 'Навигация — пустой раздел' })).toHaveCount(0)

  const approvedThemes = {
    dark: { text: 'rgb(232, 240, 240)', selected: 'rgb(35, 61, 67)', accent: 'rgb(120, 200, 207)' },
    light: { text: 'rgb(34, 41, 55)', selected: 'rgb(239, 237, 251)', accent: 'rgb(81, 70, 170)' },
  } as const
  const destination = group.getByRole('link', { name: target.name, exact: true })
  const ungroupedGroup = nav.getByRole('group', { name: 'Без раздела' })
  const ungroupedLink = ungroupedGroup.getByRole('link', { name: ungrouped.name, exact: true })
  const toggle = page.getByRole('button', { name: 'Проекты', exact: true })

  for (const viewport of [{ width: 1440, height: 900 }, { width: 390, height: 844 }]) {
    await page.setViewportSize(viewport)
    if (viewport.width === 390) await toggle.click()
    for (const colorScheme of ['dark', 'light'] as const) {
      await page.emulateMedia({ colorScheme })
      const palette = approvedThemes[colorScheme]
      for (const link of [destination, ungroupedLink]) {
        await link.scrollIntoViewIfNeeded()
        const actual = await link.evaluate(element => {
          const heading = element.closest('[role="group"]')!.querySelector('h3')!
          const textBounds = (label: Element) => {
            const text = [...label.childNodes].find(node => node.nodeType === Node.TEXT_NODE && node.textContent?.trim())
            if (!text) throw new Error('Sidebar label has no text node')
            const range = document.createRange()
            range.selectNodeContents(text)
            return range.getBoundingClientRect()
          }
          const headingText = textBounds(heading)
          const projectText = textBounds(element)
          const hitBox = element.getBoundingClientRect()
          const headingStyle = getComputedStyle(heading)
          const projectStyle = getComputedStyle(element)
          const navBox = element.closest('nav')!.getBoundingClientRect()
          const hit = document.elementFromPoint(hitBox.left + 4, hitBox.top + hitBox.height / 2)
          return {
            heading: [headingStyle.fontSize, headingStyle.fontWeight, headingStyle.color],
            project: [projectStyle.fontSize, projectStyle.fontWeight, projectStyle.color],
            textIndent: projectText.left - headingText.left,
            rowIndent: hitBox.left - headingText.left,
            fullText: projectText.left >= hitBox.left && projectText.right <= hitBox.right
              && projectText.top >= hitBox.top && projectText.bottom <= hitBox.bottom,
            usableRow: hitBox.height >= 38 && hit?.closest('a') === element,
            outlineClearance: Math.min(hitBox.left - navBox.left, navBox.right - hitBox.right),
          }
        })
        expect(actual, viewport.width + ' px / ' + colorScheme + ' / ' + await link.innerText()).toMatchObject({
          heading: ['18px', '700', palette.text],
          project: ['15px', '400', palette.text],
          textIndent: 24,
          rowIndent: 12,
          fullText: true,
          usableRow: true,
        })
        expect(actual.outlineClearance).toBeGreaterThanOrEqual(4)
      }
      await expect(current).toHaveCSS('background-color', palette.selected)
      await expect(current).toHaveCSS('font-weight', '600')
      expect(await current.evaluate(link => {
        const marker = getComputedStyle(link, '::before')
        return [marker.width, marker.backgroundColor]
      })).toEqual(['3px', palette.accent])

      await page.keyboard.press('Tab')
      await destination.focus()
      await expect(destination).toBeFocused()
      await expect(destination).toHaveCSS('outline-style', 'solid')
      await expect(destination).toHaveCSS('outline-width', '2px')
      await expect(destination).toHaveCSS('outline-color', palette.accent)
    }
  }

  await page.setViewportSize({ width: 1440, height: 900 })
  await destination.click()
  await expect(page).toHaveURL('/projects/' + target.id + '/board')
  await expect(page.getByRole('heading', { name: target.name, level: 2 })).toBeVisible()
  const card = page.getByRole('article').filter({ hasText: 'Карточка на второй доске' })
  await expect(card).toBeVisible()
  await expect(current).toHaveText(target.name)
  await page.reload()
  await expect(current).toHaveText(target.name)

  await nav.getByRole('group', { name: 'Без раздела' }).getByRole('link', { name: ungrouped.name, exact: true }).click()
  await expect(page).toHaveURL('/projects/' + ungrouped.id + '/board')
  await expect(current).toHaveText(ungrouped.name)
})

test('на ширине 390 px проекты доступны с клавиатуры, после перехода работает меню задачи', async ({ page }) => {
  const source = cli<Project>('projects:create', 'Мобильная навигация A')
  const target = cli<Project>('projects:create', 'Мобильная навигация B')
  const [todo, doing] = cli<ProjectBoard>('projects:board', target.id).sections
  const task = cli<BoardTask>('tasks:create', target.id, todo.id, 'Карточка мобильной проверки')

  await page.setViewportSize({ width: 390, height: 844 })
  await signIn(page, 'board-owner', '/projects/' + source.id + '/board')
  const toggle = page.getByRole('button', { name: 'Проекты', exact: true })
  const nav = page.getByRole('navigation', { name: 'Проекты' })
  const nextProject = nav.getByRole('link', { name: target.name, exact: true })
  await expect(toggle).toHaveAttribute('aria-expanded', 'false')
  await expect(nav).toBeHidden()

  await toggle.focus()
  await page.keyboard.press('Enter')
  await expect(toggle).toHaveAttribute('aria-expanded', 'true')
  await expect(nav).toBeVisible()
  await nextProject.focus()
  await page.keyboard.press('Escape')
  await expect(nav).toBeHidden()
  await expect(toggle).toHaveAttribute('aria-expanded', 'false')
  await expect(toggle).toBeFocused()

  await toggle.click()
  await expect(nextProject).toBeVisible()
  await toggle.click()
  await expect(nav).toBeHidden()
  await expect(toggle).toBeFocused()

  await page.keyboard.press('Space')
  for (let index = 0; index < await nav.getByRole('link').count(); index++) {
    await page.keyboard.press('Tab')
    if (await nextProject.evaluate(link => link === document.activeElement)) break
  }
  await expect(nextProject).toBeFocused()
  await page.keyboard.press('Enter')
  await expect(page).toHaveURL('/projects/' + target.id + '/board')
  await expect(toggle).toHaveAttribute('aria-expanded', 'false')
  await expect(nav).toBeHidden()
  await expect(page.getByRole('heading', { name: target.name, level: 2 })).toBeVisible()

  const card = page.getByRole('article').filter({ hasText: task.name })
  await selectCardAction(card, 'Переместить')
  const moveForm = page.getByRole('form', { name: 'Перемещение задачи' })
  await moveForm.getByLabel('Колонка').selectOption(String(doing.id))
  await moveForm.getByRole('button', { name: 'Переместить', exact: true }).click()
  const movedCard = page.getByRole('region', { name: doing.name, exact: true })
    .getByRole('article').filter({ hasText: task.name })
  await movedCard.getByRole('heading', { level: 4 }).getByRole('button').click()
  await expect(page.getByRole('complementary').getByRole('heading', { name: task.name })).toBeVisible()

  await page.reload()
  await expect(movedCard).toBeVisible()
  await toggle.click()
  await expect(nav.locator('[aria-current="page"]')).toHaveText(target.name)
})

test('после отзыва участия сайдбар скрывает закрытый проект и его раздел', async ({ page }) => {
  const section = cli<ProjectSection>('project-sections:create', 'Раздел для проверки отзыва в сайдбаре')
  const source = cli<Project>('projects:create', 'Сайдбар — доступная доска')
  const target = cli<Project>('projects:create', 'Сайдбар — доска с отзываемым доступом', '--project-section=' + section.id)
  const member = cli<ProjectMember>('projects:members:add', source.id, 'board-member')
  cli('projects:members:add', target.id, 'board-member')

  try {
    await page.setViewportSize({ width: 1440, height: 900 })
    await signIn(page, 'board-member', '/projects/' + source.id + '/board')
    const nav = page.getByRole('navigation', { name: 'Проекты' })
    const group = nav.getByRole('group', { name: section.name })
    const targetLink = nav.getByRole('link', { name: target.name, exact: true })
    await expect(group.getByRole('link', { name: target.name, exact: true })).toBeVisible()

    cli('projects:members:remove', target.id, member.id)
    await page.reload()
    await expect(nav.locator('[aria-current="page"]')).toHaveText(source.name)
    await expect(targetLink).toHaveCount(0)
    await expect(group).toHaveCount(0)

    await page.goto('/projects/' + target.id + '/board')
    await expect(page.getByRole('alert')).toHaveText('Проект недоступен.')
    const response = await page.request.get('/api/projects/' + target.id + '/board')
    expect(response.status()).toBe(404)
    expect(await response.json()).toEqual({ error: 'project_not_found' })
  } finally {
    cli('projects:members:remove', target.id, member.id)
    cli('projects:members:remove', source.id, member.id)
  }
})

test('владелец создаёт длинную задачу на узком экране, открывает, правит и сверяет позицию с CLI', async ({ page }) => {
  const projectName = 'Сквозной путь задачи'
  cli<Project>('projects:create', projectName)
  const project = cli<Project[]>('projects:list').find(({ name }) => name === projectName)!
  const board = cli<ProjectBoard>('projects:board', project.id)
  expect(board.sections.map(({ name }) => name)).toEqual(['К работе', 'В работе', 'Готово'])
  const section = board.sections.find(({ name }) => name === 'В работе')!
  const [todo, , done] = board.sections
  await page.setViewportSize({ width: 390, height: 844 })

  await signIn(page, 'board-owner')
  await page.getByRole('link', { name: projectName }).click()
  await page.getByRole('link', { name: 'Открыть доску' }).click()
  const columns = page.getByRole('region', { name: 'Колонки доски' })
  const columnsTop = await columns.evaluate((element) => element.offsetTop)
  const column = page.getByRole('region', { name: section.name, exact: true })
  const name = 'Собрать прототип'
  const description = 'Начало описания.\n\n' + 'Подробности сценария. '.repeat(60) + 'Последняя строка.'
  const add = column.getByRole('button', { name: 'Добавить задачу' })
  await add.press('Enter')
  const create = column.getByRole('form', { name: 'Новая задача' })
  await expect(create.getByLabel('Название задачи')).toBeFocused()
  await create.getByLabel('Название задачи').fill(name)
  await create.getByLabel('Описание задачи').fill(description)
  await create.getByRole('button', { name: 'Создать задачу' }).click()
  await expect(column.getByRole('heading', { name, exact: true })).toBeVisible()
  const created = page.getByRole('status').filter({ hasText: 'Задача создана.' })
  await expect(created).toBeVisible()
  expect(await columns.evaluate((element) => element.offsetTop)).toBe(columnsTop)
  const task = cli<ProjectBoard>('projects:board', project.id).sections[1].tasks[0]
  expect(task).toMatchObject({ name, description })
  const card = page.getByRole('article').filter({ has: page.getByText('ID ' + task.id, { exact: true }) })
  const preview = card.getByText(/Начало описания/)
  await expect(preview).toBeVisible()
  expect(await preview.evaluate((element) => element.scrollHeight > element.clientHeight)).toBe(true)
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBe(390)

  await add.click()
  await expect(created).toBeHidden()
  expect(await columns.evaluate((element) => element.offsetTop)).toBe(columnsTop)
  await create.getByLabel('Название задачи').fill('Соседняя задача')
  await create.getByRole('button', { name: 'Создать задачу' }).click()
  await expect(column.getByRole('button', { name: 'Соседняя задача', exact: true })).toBeInViewport()

  const title = card.getByRole('button', { name, exact: true })
  await title.press('Enter')
  const panel = page.getByRole('complementary', { name })
  await expect(panel.getByText(/Последняя строка\./)).toBeVisible()
  expect((await panel.boundingBox())?.width).toBe(390)
  const workArea = page.getByRole('region', { name: 'Доска проекта' })
  expect((await panel.boundingBox())!.y).toBeGreaterThan((await workArea.boundingBox())!.y)
  await panel.getByRole('button', { name: 'Закрыть' }).press('Escape')
  await expect(panel).toHaveCount(0)
  await expect(title).toBeFocused()
  await title.press('Enter')
  await panel.getByRole('button', { name: 'Редактировать', exact: true }).click()
  const form = panel.getByRole('form', { name: 'Редактирование задачи' })
  await expect(form.getByLabel('Описание задачи')).toHaveValue(description)
  const newName = 'Собрать играбельный прототип'
  const newDescription = description + '\nДетали уточнены.'
  await form.getByLabel('Название задачи').fill(newName)
  await form.getByLabel('Описание задачи').fill(newDescription)
  const taskApi = '**/api/projects/' + project.id + '/tasks/' + task.id
  await page.route(taskApi, (route) => route.fulfill({ status: 500 }), { times: 1 })
  const save = form.getByRole('button', { name: 'Сохранить задачу' })
  await save.click()
  await expect(form.getByRole('alert')).toContainText('Не удалось сохранить')
  await expect(form.getByLabel('Название задачи')).toHaveValue(newName)
  await expect(form.getByLabel('Описание задачи')).toHaveValue(newDescription)
  await form.getByRole('button', { name: 'Отмена' }).click()
  await expect(panel.getByText(/Последняя строка\./)).toBeVisible()
  await expect(panel.getByText(/Детали уточнены/)).toHaveCount(0)
  await panel.getByRole('button', { name: 'Редактировать', exact: true }).click()
  await form.getByLabel('Название задачи').fill(newName)
  await form.getByLabel('Описание задачи').fill(newDescription)
  await save.click()
  await expect(card.getByRole('button', { name: newName, exact: true })).toBeFocused()

  await page.setViewportSize({ width: 1280, height: 850 })
  const todoColumn = page.getByRole('region', { name: todo.name, exact: true })
  const doneColumn = page.getByRole('region', { name: done.name, exact: true })
  await card.dragTo(todoColumn.getByRole('heading'), { sourcePosition: { x: 5, y: 5 }, steps: 12 })
  await expect(todoColumn.getByRole('heading', { name: newName })).toBeVisible()
  const menuButton = card.getByRole('button', { name: /Действия задачи/ })
  await menuButton.press('Enter')
  const menu = card.getByRole('menu')
  const move = menu.getByRole('menuitem', { name: 'Переместить' })
  await expect(move).toBeFocused()
  await move.press('ArrowDown')
  const place = menu.getByRole('menuitem', { name: 'Добавить в другой проект' })
  await expect(place).toBeFocused()
  await place.press('Escape')
  await expect(menu).toHaveCount(0)
  await expect(menuButton).toBeFocused()
  await menuButton.press('Enter')
  await move.press('Enter')
  const moveForm = page.getByRole('form', { name: 'Перемещение задачи' })
  const target = moveForm.getByRole('combobox', { name: 'Колонка' })
  await expect(target).toBeFocused()
  await target.press('End')
  await expect(target).toHaveValue(String(done.id))
  await page.keyboard.press('Tab')
  await page.keyboard.press('Tab')
  await page.keyboard.press('Enter')
  await expect(doneColumn.getByRole('heading', { name: newName })).toBeVisible()

  await page.reload()
  await doneColumn.getByRole('button', { name: newName, exact: true }).click()
  await expect(page.getByRole('complementary').getByText(/Детали уточнены\./)).toBeVisible()
  expect(cli<BoardTask>('tasks:show', project.id, task.id)).toEqual({
    ...task, name: newName, description: newDescription, sectionId: done.id, position: 0,
  })
})

test('черновики переживают переключение, закрытие, обновление и ошибку на узком экране', async ({ page }) => {
  test.setTimeout(75_000)
  const source = cli<Project>('projects:create', 'Проверка черновиков')
  const target = cli<Project>('projects:create', 'Второе размещение черновика')
  const [todo, doing] = cli<ProjectBoard>('projects:board', source.id).sections
  const [sharedColumn] = cli<ProjectBoard>('projects:board', target.id).sections
  const first = cli<BoardTask>('tasks:create', source.id, todo.id, 'Задача A', '--description=Текст на сервере')
  // Keep the cards at the top of adjacent columns for switching with the panel open.
  const second = cli<BoardTask>('tasks:create', source.id, doing.id, 'Задача B', '--description=Описание B')
  cli<BoardTask>('tasks:place', source.id, first.id, target.id, sharedColumn.id)
  const path = '/projects/' + source.id + '/board'
  const title = (task: BoardTask) => page.getByRole('button', { name: task.name, exact: true })
  const card = (task: BoardTask) => page.getByRole('article').filter({ has: title(task) })
  const panel = page.getByRole('complementary')
  const edit = panel.getByRole('button', { name: 'Редактировать', exact: true })
  const description = panel.getByLabel('Описание задачи')
  const newName = 'Задача A сохранена'
  const draft = 'Локальный текст A'
  const save = panel.getByRole('button', { name: 'Сохранить задачу' })
  const cancel = panel.getByRole('button', { name: 'Отмена' })
  const close = panel.getByRole('button', { name: 'Закрыть' })
  async function showAbovePanel(task: BoardTask) {
    const panelTop = (await panel.boundingBox())!.y
    await title(task).evaluate((element, top) => {
      const board = element.closest<HTMLElement>('.board')!
      board.scrollTop += Math.max(0, element.getBoundingClientRect().bottom - top + 16)
    }, panelTop)
  }

  await page.setViewportSize({ width: 390, height: 844 })
  await signIn(page, 'board-owner', path)
  await openTaskEditor(page, card(first))
  await panel.getByLabel('Название задачи').fill(newName)
  await description.fill(draft)
  await expect(save).toBeInViewport()
  await close.focus()
  await page.keyboard.press('Shift+Tab')
  await expect(page.locator('.board :focus')).toHaveCount(1)
  await showAbovePanel(second)
  await title(second).click()
  await edit.click()
  await expect(description).toHaveValue(second.description)
  await description.fill('Отдельный черновик B')
  await title(first).press('Enter')
  await edit.click()
  await expect(description).toHaveValue(draft)
  await close.click()
  await openTaskEditor(page, card(first))
  await expect(description).toHaveValue(draft)
  expect(cli<BoardTask>('tasks:show', source.id, first.id)).toEqual(first)
  expect(cli<BoardTask>('tasks:show', source.id, second.id)).toEqual(second)

  await page.goto('/projects/' + target.id + '/board')
  await openTaskEditor(page, card(first))
  await expect(description).toHaveValue(draft)
  await expect(panel.getByLabel('Название задачи')).toHaveValue(newName)
  await page.route('**/api/projects/' + target.id + '/tasks/' + first.id,
    (route) => route.fulfill({ status: 500 }), { times: 1 })
  await save.click()
  await expect(panel.getByRole('alert')).toContainText('Не удалось сохранить')
  await page.reload()
  await openTaskEditor(page, card(first))
  await expect(description).toHaveValue(draft)
  expect(cli<BoardTask>('tasks:show', target.id, first.id).description).toBe(first.description)
  await save.click()
  await expect(title({ ...first, name: newName })).toBeVisible()
  expect(cli<BoardTask>('tasks:show', source.id, first.id)).toMatchObject({ name: newName, description: draft })

  await page.goto(path)
  await openTaskEditor(page, card(second))
  await expect(description).toHaveValue('Отдельный черновик B')
  await cancel.click()
  await edit.click()
  await expect(description).toHaveValue(second.description)
  await showAbovePanel({ ...first, name: newName })
  await title({ ...first, name: newName }).click()
  await edit.click()
  await expect(save).toBeDisabled()
  await expect(description).toHaveValue(draft)
  cli<BoardTask>('tasks:update', source.id, first.id, '--description=Текст после внешнего изменения')
  await page.reload()
  await openTaskEditor(page, card({ ...first, name: newName }))
  await expect(description).toHaveValue('Текст после внешнего изменения')
})

test('локальный черновик изолирован по аккаунту и скрыт после отзыва доступа', async ({ page }) => {
  test.setTimeout(60_000)
  const project = cli<Project>('projects:create', 'Черновики и доступ')
  const member = cli<ProjectMember>('projects:members:add', project.id, 'board-member')
  const [section] = cli<ProjectBoard>('projects:board', project.id).sections
  const task = cli<BoardTask>('tasks:create', project.id, section.id, 'Общая карточка для черновиков', '--description=Общее описание')
  const path = '/projects/' + project.id + '/board'
  const card = page.getByRole('article').filter({ has: page.getByRole('heading', { name: task.name }) })
  const panel = page.getByRole('complementary')
  const description = panel.getByLabel('Описание задачи')
  const logout = page.getByRole('button', { name: 'Выйти' })

  await signIn(page, 'board-owner', path)
  await openTaskEditor(page, card)
  await description.fill('Текст только владельца')
  await logout.click()
  await expect(logout).toHaveCount(0)
  await signIn(page, 'board-member', path)
  await openTaskEditor(page, card)
  await expect(description).toHaveValue(task.description)
  await description.fill('Текст только участника')
  await panel.getByRole('button', { name: 'Закрыть' }).click()
  cli('projects:members:remove', project.id, member.id)
  await openTaskEditor(page, card)
  await expect(page.getByRole('alert')).toHaveText('Проект недоступен.')
  await expect(description).toHaveCount(0)
  await logout.click()
  await expect(logout).toHaveCount(0)
  await signIn(page, 'board-owner', path)
  await openTaskEditor(page, card)
  await expect(description).toHaveValue('Текст только владельца')
  expect(cli<BoardTask>('tasks:show', project.id, task.id)).toEqual(task)
})

test('системная тема обновляет вход, проекты, участников, доску и открытую панель', async ({ page }) => {
  const project = cli<Project>('projects:create', 'Проверка общей темы')
  const [section] = cli<ProjectBoard>('projects:board', project.id).sections
  const task = cli<BoardTask>('tasks:create', project.id, section.id, 'Карточка для тем')
  const expectBothThemes = async (surface: Locator, color: [string, string] = ['rgb(28, 37, 39)', 'rgb(255, 255, 255)']) => {
    await page.emulateMedia({ colorScheme: 'dark' })
    await expect(surface).toHaveCSS('background-color', color[0])
    await page.emulateMedia({ colorScheme: 'light' })
    await expect(surface).toHaveCSS('background-color', color[1])
  }

  await page.goto('/')
  await expectBothThemes(page.getByRole('region', { name: 'Вход', exact: true }))
  await page.getByLabel('Логин', { exact: true }).fill('board-owner')
  await page.getByLabel('Пароль', { exact: true }).fill('incorrect-password')
  await page.getByRole('button', { name: 'Войти' }).click()
  await expect(page.getByRole('alert')).toHaveText('Неверный логин или пароль.')
  await expectBothThemes(page.getByRole('alert'), ['rgb(64, 42, 55)', 'rgb(255, 242, 244)'])
  await signIn(page, 'board-owner')
  await expectBothThemes(page.getByRole('region', { name: 'Новый проект', exact: true }))
  await page.getByRole('link', { name: project.name, exact: true }).click()
  await expectBothThemes(page.getByRole('region', { name: 'Участники', exact: true }))
  await page.getByRole('link', { name: 'Открыть доску' }).click()
  await expectBothThemes(page.getByRole('region', { name: section.name, exact: true }), ['rgb(25, 34, 37)', 'rgb(237, 240, 244)'])
  await page.getByRole('button', { name: task.name, exact: true }).click()
  await expectBothThemes(page.getByRole('complementary', { name: task.name, exact: true }))
})

test('владелец управляет колонками, участник добавляет задачу, отзыв доступа закрывает доску', async ({ browser, page }) => {
  const project = cli<Project>('projects:create', 'Командная доска')
  const member = cli<ProjectMember>('projects:members:add', project.id, 'board-member')
  const path = `/projects/${project.id}/board`
  await signIn(page, 'board-owner', path)
  await page.getByRole('button', { name: 'Добавить колонку' }).click()
  const newSection = page.getByRole('form', { name: 'Новая колонка' })
  await newSection.getByLabel('Название колонки').fill('Проверка')
  await newSection.getByRole('button', { name: 'Создать колонку' }).click()
  const original = page.getByRole('region', { name: 'Проверка' })
  await original.getByRole('button', { name: 'Переименовать колонку' }).click()
  await original.getByLabel('Название колонки').fill('Ревью')
  await original.getByRole('button', { name: 'Сохранить название колонки' }).click()
  await expect(page.getByRole('region', { name: 'Ревью' })).toBeVisible()

  const memberPage = await browser.newPage()
  const outsiderPage = await browser.newPage()
  try {
    await signIn(memberPage, 'board-member', path)
    const column = memberPage.getByRole('region', { name: 'Ревью' })
    await expect(column).toBeVisible()
    await expect(memberPage.getByRole('button', { name: 'Добавить колонку' })).toHaveCount(0)
    await expect(memberPage.getByRole('button', { name: 'Переименовать колонку' })).toHaveCount(0)
    await column.getByRole('button', { name: 'Добавить задачу' }).click()
    const form = column.getByRole('form', { name: 'Новая задача' })
    await form.getByLabel('Название задачи').fill('Проверить описание')
    await form.getByLabel('Описание задачи').fill('Создано участником')
    await form.getByRole('button', { name: 'Создать задачу' }).click()
    await expect(column.getByRole('heading', { name: 'Проверить описание' })).toBeVisible()
    const section = cli<ProjectBoard>('projects:board', project.id).sections.find(({ name }) => name === 'Ревью')!
    const [task] = section.tasks
    expect(task).toMatchObject({ name: 'Проверить описание', description: 'Создано участником', sectionId: section.id })
    const nameWithSpaces = '\u00a0Проверить описание\u00a0'
    cli<BoardTask>('tasks:update', project.id, task.id, '--name=' + nameWithSpaces, '--description=Изменено через CLI')
    await memberPage.reload()
    await expect(column.getByText('Изменено через CLI')).toBeVisible()
    const editForm = await openTaskEditor(memberPage, column.getByRole('article'))
    await editForm.getByLabel('Описание задачи').fill('Добавлена деталь')
    await editForm.getByRole('button', { name: 'Сохранить задачу' }).click()
    await expect(column.getByText('Добавлена деталь')).toBeVisible()
    expect(cli<BoardTask>('tasks:show', project.id, task.id)).toMatchObject({ name: nameWithSpaces, description: 'Добавлена деталь' })

    await signIn(outsiderPage, 'board-outsider', path)
    await expect(outsiderPage.getByRole('alert')).toHaveText('Проект недоступен.')
    cli<{ id: number }>('projects:members:remove', project.id, member.id)
    await memberPage.reload()
    await expect(memberPage.getByRole('alert')).toHaveText('Проект недоступен.')
  } finally {
    await memberPage.close()
    await outsiderPage.close()
  }
})

test('участник размещает одну задачу на двух досках, правит описание и убирает одну карточку', async ({ page }) => {
  const source = cli<Project>('projects:create', 'Исходная доска')
  const target = cli<Project>('projects:create', 'Целевая доска')
  const hidden = cli<Project>('projects:create', 'Закрытая доска')
  const member = cli<ProjectMember>('projects:members:add', source.id, 'board-member')
  cli<ProjectMember>('projects:members:add', target.id, 'board-member')
  const sourceSection = cli<ProjectBoard>('projects:board', source.id).sections[0]
  const targetSection = cli<ProjectBoard>('projects:board', target.id).sections[1]
  const hiddenSection = cli<ProjectBoard>('projects:board', hidden.id).sections[0]
  const task = cli<BoardTask>('tasks:create', source.id, sourceSection.id, 'Общая задача', '--description=Исходное описание')
  const boardPath = (project: Project) => '/projects/' + project.id + '/board'
  const card = page.getByRole('article').filter({ has: page.getByRole('heading', { name: task.name }) })
  const choose = page.getByRole('form', { name: 'Добавление задачи в другой проект' })
  const projectSelect = choose.getByRole('combobox', { name: 'Проект', exact: true })
  const sectionSelect = choose.getByRole('combobox', { name: 'Колонка', exact: true })

  await signIn(page, 'board-member', boardPath(source))
  await expect(card.getByText('ID ' + task.id, { exact: true })).toBeVisible()
  await selectCardAction(card, 'Добавить в другой проект')
  await projectSelect.selectOption(String(target.id))
  await sectionSelect.selectOption(String(targetSection.id))
  await expect(choose.getByRole('option', { name: hidden.name })).toHaveCount(0)
  await expect(choose.getByRole('option', { name: source.name })).toHaveCount(0)
  await choose.getByRole('button', { name: 'Добавить задачу' }).click()
  await expect(page.getByRole('status')).toHaveText('Задача добавлена в другой проект.')
  expect(cli<BoardTask>('tasks:show', target.id, task.id)).toEqual({ ...task, sectionId: targetSection.id })

  await page.goto(boardPath(target))
  await expect(page.getByRole('region', { name: targetSection.name }).getByRole('article')).toContainText(task.name)
  await expect(card.getByText('ID ' + task.id, { exact: true })).toBeVisible()
  const editor = await openTaskEditor(page, card)
  await editor.getByLabel('Описание задачи').fill('Обновлено на второй доске')
  await editor.getByRole('button', { name: 'Сохранить задачу' }).click()
  await expect(card.getByText('Обновлено на второй доске')).toBeVisible()
  await page.goto(boardPath(source))
  await expect(card.getByText('Обновлено на второй доске')).toBeVisible()

  await page.goto(boardPath(target))
  await selectCardAction(card, 'Убрать с доски')
  const remove = page.getByRole('dialog')
  await remove.getByRole('button', { name: 'Убрать с доски', exact: true }).click()
  await expect(card).toHaveCount(0)
  expect(cli<ProjectBoard>('projects:board', target.id).sections.flatMap(({ tasks }) => tasks)).toEqual([])
  await page.goto(boardPath(source))
  await expect(card.getByText('Обновлено на второй доске')).toBeVisible()

  const placement = cli<BoardTask>('tasks:place', source.id, task.id, target.id, targetSection.id)
  expect(placement).toEqual({ ...task, sectionId: targetSection.id, description: 'Обновлено на второй доске' })
  expect(cli<BoardTask>('tasks:place', source.id, task.id, hidden.id, hiddenSection.id).id).toBe(task.id)
  expect(cli<{ id: number }>('tasks:unplace', hidden.id, task.id)).toEqual({ id: task.id })
  expect(cli<BoardTask>('tasks:place', source.id, task.id, hidden.id, hiddenSection.id).id).toBe(task.id)

  await selectCardAction(card, 'Добавить в другой проект')
  await projectSelect.selectOption(String(target.id))
  await sectionSelect.selectOption(String(targetSection.id))
  cli<{ id: number }>('projects:members:remove', target.id, member.id)
  await choose.getByRole('button', { name: 'Добавить задачу' }).click()
  await expect(choose.getByRole('alert')).toContainText('Доска или задача недоступна.')
  await expect(choose.getByText('Нет других доступных проектов.')).toBeVisible()
  await expect(choose.getByRole('option', { name: target.name })).toHaveCount(0)
  await expect(choose.getByRole('option', { name: hidden.name })).toHaveCount(0)
  await choose.getByRole('button', { name: 'Отмена' }).click()
  await selectCardAction(card, 'Убрать с доски')
  await expect(remove.getByRole('alert')).toContainText('Не удалось выполнить действие.')
  await expect(remove).not.toContainText(hidden.name)
  await expect(remove.getByRole('button', { name: 'Архивировать', exact: true })).toHaveCount(0)
  await page.goto(boardPath(target))
  await expect(page.getByRole('alert')).toHaveText('Проект недоступен.')
})

test('SA-103 — архив общей задачи, актуальные права, восстановление на 390 px и активные выборки', async ({ page, browser }) => {
  test.setTimeout(150_000)
  const source = cli<Project>('projects:create', 'Сайт студии SA-103', '--code=ARC')
  const target = cli<Project>('projects:create', 'Закрытая демоверсия SA-103', '--code=ARC2')
  const sourceMembership = cli<ProjectMember>('projects:members:add', source.id, 'board-member')
  const targetMembership = cli<ProjectMember>('projects:members:add', target.id, 'board-member')
  cli('projects:members:add', source.id, 'board-outsider')
  const memberCli = cliClient(process.env.STASIS_E2E_MEMBER_TOKEN)
  const partialCli = cliClient(process.env.STASIS_E2E_OUTSIDER_TOKEN)
  const sourceColumn = cli<ProjectBoard>('projects:board', source.id).sections[0]
  const targetColumn = cli<ProjectBoard>('projects:board', target.id).sections[1]
  const first = cli<BoardTask>('tasks:create', source.id, sourceColumn.id, 'Первый сценарий')
  const shared = cli<BoardTask>('tasks:create', source.id, sourceColumn.id, 'Согласовать общий сценарий SA-103', '--description=Шаги прогона')
  const after = cli<BoardTask>('tasks:create', source.id, sourceColumn.id, 'Последний сценарий')
  cli('tasks:place', source.id, shared.id, target.id, targetColumn.id)
  const customField = cli<TaskFieldDefinition>('projects:field-create', source.id, 'text', 'Проверяющий')
  cli('tasks:field-set', shared.id, customField.key, 'Анна Волкова')
  cli('tasks:field-set', shared.id, 'deadline', '2026-12-22')
  cli('tasks:comment', shared.id, 'Комментарий к общему сценарию')
  const before = cli<TaskDetails>('tasks:show', shared.id)
  const boardPath = (project: Project) => '/projects/' + project.id + '/board'
  const archivePath = (project: Project) => '/projects/' + project.id + '/archive'
  const items = (project: Project) => cli<{ tasks: ArchivedTask[] }>('projects:archived-tasks', project.id).tasks
  const card = page.getByRole('article').filter({ has: page.getByRole('heading', { name: shared.name }) })

  for (const project of [source, target]) {
    const saved = await page.request.post(apiUrl + '/projects/' + project.id + '/views', {
      headers: { Authorization: 'Bearer ' + process.env.STASIS_E2E_TOKEN },
      data: { name: 'Сценарии SA-103', shared: true,
        config: { layout: 'list', query: String(shared.id), sort: 'id-asc', filters: [], fieldKeys: null } },
    })
    expect(saved.status()).toBe(201)
  }

  await signIn(page, 'board-member', boardPath(source))
  await card.getByRole('heading', { name: shared.name }).getByRole('button').click()
  await selectCardAction(page.getByRole('complementary', { name: shared.name }), 'Архивировать задачу')
  const dialog = page.getByRole('dialog')
  await expect(dialog.getByText(target.name, { exact: true })).toBeVisible()
  cli('projects:members:remove', target.id, targetMembership.id)
  await dialog.getByRole('button', { name: 'Архивировать', exact: true }).click()
  await expect(dialog.getByRole('alert')).toContainText('Не удалось выполнить действие.')
  await expect(dialog).not.toContainText(target.name)
  await dialog.getByRole('button', { name: 'Закрыть', exact: true }).last().click()
  expect(() => memberCli('tasks:archive', shared.id)).toThrow('Не удалось выполнить действие')
  expect(items(source)).toEqual([])
  cli('projects:members:add', target.id, 'board-member')

  await selectCardAction(page.getByRole('complementary', { name: shared.name }), 'Архивировать задачу')
  await dialog.getByRole('button', { name: 'Архивировать', exact: true }).click()
  await expect(card).toHaveCount(0)
  await expect(page.getByRole('link', { name: 'Открыть архив' })).toBeVisible()
  for (const [project, section] of [[source, sourceColumn], [target, targetColumn]] as const) {
    for (const options of [[], ['--layout=list'], ['--query=' + shared.id], ['--filter=section:is:' + section.id], ['--saved-view=Сценарии SA-103']]) {
      expect(cli<ProjectBoard>('projects:board', project.id, ...options).sections.flatMap(column => column.tasks).map(task => task.id)).not.toContain(shared.id)
    }
    expect(items(project).map(task => [task.id, task.sectionName])).toEqual([[shared.id, section.name]])
  }
  for (const project of [source, target]) {
    await page.goto(boardPath(project))
    await expect(page.getByRole('heading', { name: project.name, exact: true })).toBeVisible()
    await expect(card).toHaveCount(0)
    await page.getByRole('button', { name: 'Список', exact: true }).click()
    const search = page.getByRole('textbox', { name: 'Поиск по названию, описанию или ID' })
    await search.fill(String(shared.id))
    await expect(page.getByText('Задачи не найдены', { exact: true })).toBeVisible()
    await page.getByRole('button', { name: 'Представления', exact: true }).click()
    await page.getByRole('dialog', { name: 'Представления', exact: true }).getByRole('button', { name: /Сценарии SA-103/ }).click()
    await expect(page.getByText('Задачи не найдены', { exact: true })).toBeVisible()
    await expect(page.locator('#project-task-list')).not.toContainText(shared.name)
  }
  expect(partialCli<TaskDetails>('tasks:show', shared.id).placements.map(placement => placement.projectId)).toEqual([source.id])
  expect(() => partialCli('projects:archived-tasks', target.id)).toThrow('404')
  expect(() => partialCli('tasks:restore', shared.id)).toThrow('Не удалось выполнить действие')
  expect(() => cli('tasks:update', source.id, shared.id, '--name=Попытка правки')).toThrow('404')
  expect(() => cli('tasks:comment', shared.id, 'Запись в архив')).toThrow('404')

  const limited = await browser.newContext()
  const mobile = await browser.newContext({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true })
  try {
    const limitedPage = await limited.newPage()
    await signIn(limitedPage, 'board-outsider', '/tasks/' + shared.id)
    await expect(limitedPage.getByText('В архиве', { exact: true })).toBeVisible()
    await expect(limitedPage.getByText(target.name, { exact: true })).toHaveCount(0)
    await limitedPage.getByRole('button', { name: 'Восстановить', exact: true }).click()
    await expect(limitedPage.getByRole('alert')).toContainText('Не удалось выполнить действие.')
    await expect(limitedPage.getByText(target.name, { exact: true })).toHaveCount(0)

    // Reordering active cards leaves the archived position available for restoration.
    cli('tasks:move', source.id, after.id, sourceColumn.id, '--before=' + first.id)
    const mobilePage = await mobile.newPage()
    await signIn(mobilePage, 'board-member', '/projects/' + target.id)
    await mobilePage.getByRole('link', { name: 'Архив задач' }).click()
    await expect(mobilePage).toHaveURL(archivePath(target))
    await mobilePage.getByRole('link', { name: new RegExp(shared.name) }).click()
    await expect(mobilePage.getByRole('region', { name: 'Поля задачи' }).getByText('Анна Волкова', { exact: true })).toBeVisible()
    await expect(mobilePage.getByText('Задача архивирована', { exact: true })).toBeVisible()
    await mobilePage.getByRole('tab', { name: 'Комментарии' }).click()
    await expect(mobilePage.getByText('Комментарий к общему сценарию')).toBeVisible()
    await expect(mobilePage.getByRole('form', { name: 'Новый комментарий' })).toHaveCount(0)
    expect(await mobilePage.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(390)
    cli('projects:members:remove', source.id, sourceMembership.id)
    await mobilePage.getByRole('button', { name: 'Восстановить', exact: true }).click()
    await expect(mobilePage.getByRole('alert')).toContainText('Не удалось выполнить действие.')
    await expect(mobilePage.getByText(source.name, { exact: true })).toHaveCount(0)
    // Task values remain shared while the account can read the remaining placement.
    await expect(mobilePage.getByRole('region', { name: 'Поля задачи' }).getByText('Анна Волкова', { exact: true })).toBeVisible()
    cli('projects:members:add', source.id, 'board-member')
    await mobilePage.reload()
    await mobilePage.getByRole('button', { name: 'Восстановить', exact: true }).click()
    await expect(mobilePage).toHaveURL(boardPath(target))
    await expect(mobilePage.getByRole('status')).toContainText('Задача восстановлена.')
    expect(cli<TaskDetails>('tasks:show', shared.id)).toEqual(before)
    const restored = cli<ProjectBoard>('projects:board', source.id).sections[0].tasks
    expect(restored.map(task => task.id)).toEqual([after.id, shared.id, first.id])
    expect(items(source)).toEqual([])
    expect(items(target)).toEqual([])
  } finally {
    await Promise.all([limited.close(), mobile.close()])
  }

  expect(cli('tasks:archive', shared.id)).toEqual({ id: shared.id })
  expect(memberCli('tasks:restore', shared.id)).toEqual({ id: shared.id })
  const solo = cli<BoardTask>('tasks:create', source.id, sourceColumn.id, 'Единственное размещение SA-103')
  expect(() => memberCli('tasks:unplace', source.id, solo.id)).toThrow('tasks:archive')
  await page.goto(boardPath(source))
  const soloCard = page.getByRole('article').filter({ has: page.getByRole('heading', { name: solo.name }) })
  await selectCardAction(soloCard, 'Убрать с доски')
  await expect(dialog.getByText(/Это единственная доска/)).toBeVisible()
  await dialog.getByRole('button', { name: 'Отмена' }).click()
  await expect(soloCard).toBeVisible()
  expect(cli<TaskDetails>('tasks:show', solo.id).archivedAt).toBeUndefined()
  await selectCardAction(soloCard, 'Убрать с доски')
  await dialog.getByRole('button', { name: 'Архивировать', exact: true }).click()
  await expect(soloCard).toHaveCount(0)
  expect(items(source).map(task => task.id)).toEqual([solo.id])
})

test('участник меняет порядок мышью и клавиатурой, CLI видит результат, другая доска сохраняет порядок', async ({ page }) => {
  test.setTimeout(60_000)
  const project = cli<Project>('projects:create', 'Порядок карточек')
  const shared = cli<Project>('projects:create', 'Вторая доска для порядка')
  cli<ProjectMember>('projects:members:add', project.id, 'board-member')
  cli<ProjectMember>('projects:members:add', shared.id, 'board-member')
  const [todo, doing, done] = cli<ProjectBoard>('projects:board', project.id).sections
  const sharedColumn = cli<ProjectBoard>('projects:board', shared.id).sections[1]
  const first = cli<BoardTask>('tasks:create', project.id, todo.id, 'Первая', '--description=Описание первой карточки')
  const second = cli<BoardTask>('tasks:create', project.id, todo.id, 'Вторая')
  const third = cli<BoardTask>('tasks:create', project.id, todo.id, 'Третья')
  const other = cli<BoardTask>('tasks:create', shared.id, sharedColumn.id, 'Соседняя')
  const sharedPlacement = cli<BoardTask>('tasks:place', project.id, first.id, shared.id, sharedColumn.id)
  const path = '/projects/' + project.id + '/board'
  const column = (name: string) => page.getByRole('region', { name, exact: true })
  const titles = (name: string) => column(name).getByRole('heading', { level: 4 })
  const card = (task: BoardTask) => page.getByRole('article').filter({
    has: page.getByRole('heading', { name: task.name, exact: true }),
  })
  const form = page.getByRole('form', { name: 'Перемещение задачи' })
  const destination = form.getByRole('combobox', { name: 'Колонка' })
  const position = form.getByRole('combobox', { name: 'Позиция' })
  const submit = form.getByRole('button', { name: 'Переместить', exact: true })

  await page.setViewportSize({ width: 1280, height: 1120 })
  await signIn(page, 'board-member', path)
  const openPanel = page.getByRole('complementary')
  const closePanel = openPanel.getByRole('button', { name: 'Закрыть' })
  const firstTitle = card(first).getByRole('button', { name: first.name, exact: true })
  for (const surface of [card(first).getByText(first.description), card(first).getByText('ID ' + first.id)]) {
    await surface.click()
    await expect(openPanel).toHaveAccessibleName(first.name)
    await closePanel.click()
  }
  await card(first).click({ position: { x: 4, y: 4 } })
  await expect(openPanel).toHaveAccessibleName(first.name)
  await closePanel.click()
  const actions = card(first).getByRole('button', { name: /Действия задачи/ })
  const description = card(first).getByText(first.description)
  const menuBounds = (await actions.boundingBox())!
  const descriptionBounds = (await description.boundingBox())!
  await page.mouse.move(menuBounds.x + menuBounds.width / 2, menuBounds.y + menuBounds.height / 2)
  await page.mouse.down()
  await page.mouse.move(descriptionBounds.x + descriptionBounds.width / 2, descriptionBounds.y + descriptionBounds.height / 2, { steps: 12 })
  await page.mouse.up()
  await expect(openPanel).toHaveCount(0)
  await expect(card(first).getByRole('menu')).toHaveCount(0)
  await firstTitle.press('Enter')
  await expect(openPanel).toHaveAccessibleName(first.name)
  await closePanel.click()
  await description.click()
  await expect(openPanel).toHaveAccessibleName(first.name)
  await closePanel.click()
  const drag = { sourcePosition: { x: 5, y: 5 }, steps: 12 }
  let placementWrites = 0
  page.on('request', (request) => {
    if (request.method() === 'PATCH' && request.url().endsWith('/placement')) placementWrites++
  })
  await actions.dragTo(column(doing.name).getByRole('heading', { level: 3 }), drag)
  await expect(titles(todo.name)).toHaveText([first.name, second.name, third.name])
  await expect(titles(doing.name)).toHaveCount(0)
  await actions.click()
  await expect(card(first).getByRole('menu')).toBeVisible()
  await expect(openPanel).toHaveCount(0)
  await page.keyboard.press('Escape')
  await firstTitle.press('Enter')
  await expect(openPanel).toHaveAccessibleName(first.name)
  expect((await openPanel.boundingBox())!.x).toBeGreaterThan((await column(todo.name).boundingBox())!.x)
  const columns = page.getByRole('region', { name: 'Колонки доски' })
  const columnsTop = (await columns.boundingBox())!.y
  const thirdTitle = card(third).getByRole('button', { name: third.name, exact: true })
  await thirdTitle.dragTo(card(first), { ...drag, targetPosition: { x: 5, y: 5 } })
  await expect.poll(() => placementWrites).toBe(1)
  await expect(titles(todo.name)).toHaveText([third.name, first.name, second.name])
  const moved = page.getByRole('status').filter({ hasText: 'Задача перемещена.' })
  await expect(moved).toBeVisible()
  expect((await columns.boundingBox())!.y).toBe(columnsTop)
  await expect(openPanel).toHaveAccessibleName(first.name)
  const addTask = column(todo.name).getByRole('button', { name: 'Добавить задачу' })
  await addTask.click()
  await expect(moved).toBeHidden()
  expect((await columns.boundingBox())!.y).toBe(columnsTop)
  await column(todo.name).getByRole('button', { name: 'Отмена' }).click()
  await actions.press('Enter')
  await page.keyboard.press('Enter')
  await destination.press('End')
  await expect(destination).toHaveValue(String(done.id))
  await submit.press('Enter')
  await expect(titles(done.name)).toHaveText([first.name])
  await expect(titles(todo.name)).toHaveText([third.name, second.name])

  await page.reload()
  await expect(titles(todo.name)).toHaveText([third.name, second.name])
  await expect(titles(done.name)).toHaveText([first.name])
  expect(cli<BoardTask>('tasks:move', project.id, second.id, done.id, '--before=' + first.id))
    .toMatchObject({ sectionId: done.id, position: 0 })
  await page.reload()
  await expect(titles(done.name)).toHaveText([second.name, first.name])

  await selectCardAction(card(third), 'Переместить')
  await destination.selectOption(String(done.id))
  await position.selectOption(String(first.id))
  cli<BoardTask>('tasks:move', project.id, first.id, doing.id)
  await submit.click()
  await expect(page.getByRole('alert')).toHaveText('Позиция уже недоступна. Выберите другую позицию.')
  await expect(titles(doing.name)).toHaveText([first.name])
  await expect(titles(done.name)).toHaveText([second.name])
  await expect(titles(todo.name)).toHaveText([third.name])

  await card(first).getByText('ID ' + first.id).click()
  await card(third).getByText('ID ' + third.id).dragTo(column(doing.name).getByRole('heading', { level: 3 }), drag)
  await expect(titles(doing.name)).toHaveText([first.name, third.name])
  await expect(openPanel).toHaveAccessibleName(first.name)
  await expect(openPanel.getByText(doing.name, { exact: true })).toBeVisible()
  await page.reload()
  await expect(titles(doing.name)).toHaveText([first.name, third.name])
  expect(cli<BoardTask>('tasks:show', shared.id, first.id)).toEqual(sharedPlacement)
  await page.goto('/projects/' + shared.id + '/board')
  await expect(titles(sharedColumn.name)).toHaveText([other.name, first.name])
})

test.describe('сенсорная доска', () => {
  test.use({ hasTouch: true, isMobile: true, viewport: { width: 390, height: 844 } })

  test('тап открывает карточку, свайп по ней прокручивает колонки', async ({ context, page }) => {
    const project = cli<Project>('projects:create', 'Сенсорная доска')
    const [section] = cli<ProjectBoard>('projects:board', project.id).sections
    const task = cli<BoardTask>('tasks:create', project.id, section.id, 'Сенсорная карточка', '--description=Текст для тапа')
    await signIn(page, 'board-owner', '/projects/' + project.id + '/board')
    const card = page.getByRole('article').filter({ hasText: task.name })
    const panel = page.getByRole('complementary')
    await card.getByText(task.description).tap()
    await expect(panel).toHaveAccessibleName(task.name)
    await panel.getByRole('button', { name: 'Закрыть' }).tap()

    const columns = page.getByRole('region', { name: 'Колонки доски' })
    const { x, y, width, height } = (await card.boundingBox())!
    const startX = Math.round(x + width * 0.75)
    const touchY = Math.round(y + height / 2)
    const cdp = await context.newCDPSession(page)
    await cdp.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x: startX, y: touchY }] })
    for (const distance of [25, 55, 90, 130, 170]) {
      await cdp.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ x: startX - distance, y: touchY }] })
    }
    await cdp.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] })
    await expect.poll(() => columns.evaluate((element) => element.scrollLeft)).toBeGreaterThan(30)
    await expect(panel).toHaveCount(0)
  })
})

test('SA-136 — смена аккаунта закрывает создание, перемещение и размещение задачи', async ({ context, page }) => {
  const source = cli<Project>('projects:create', 'Исходная доска SA-136')
  const target = cli<Project>('projects:create', 'Целевая доска SA-136')
  const sourceBefore = cli<ProjectBoard>('projects:board', source.id)
  const targetBefore = cli<ProjectBoard>('projects:board', target.id)
  const [first, second] = sourceBefore.sections
  const [destination] = targetBefore.sections
  const task = cli<BoardTask>('tasks:create', source.id, first.id, 'Задача для смены аккаунта')
  cli('projects:members:add', source.id, 'board-member')
  cli('projects:members:add', target.id, 'board-member')
  const sourceAfterSetup = cli<ProjectBoard>('projects:board', source.id)
  const path = '/projects/' + source.id + '/board'
  const anotherTab = await context.newPage()
  await signIn(page, 'board-owner', path)
  const card = page.getByRole('article').filter({ hasText: task.name })
  const historyRows = page.getByRole('tabpanel', { name: 'История' }).getByRole('listitem')

  await page.getByRole('button', { name: task.name, exact: true }).click()
  await page.getByRole('tab', { name: 'История' }).click()
  await expect(historyRows).toHaveCount(1)
  const historyBefore = await historyRows.allTextContents()
  await page.getByRole('complementary').getByRole('button', { name: 'Закрыть', exact: true }).click()

  const newTask = page.getByRole('form', { name: 'Новая задача' })
  const move = page.getByRole('form', { name: 'Перемещение задачи' })
  const place = page.getByRole('form', { name: 'Добавление задачи в другой проект' })
  const operations = [
    { form: newTask, prepare: async () => {
      await page.getByRole('region', { name: first.name }).getByRole('button', { name: 'Добавить задачу' }).click()
      await newTask.getByLabel('Название задачи').fill('Незавершённая задача SA-136')
    } },
    { form: move, prepare: async () => {
      await selectCardAction(card, 'Переместить')
      await move.getByLabel('Колонка').selectOption(String(second.id))
    } },
    { form: place, prepare: async () => {
      await selectCardAction(card, 'Добавить в другой проект')
      await place.getByLabel('Проект').selectOption(String(target.id))
      await place.getByLabel('Колонка').selectOption(String(destination.id))
    } },
  ]

  await anotherTab.goto(path)
  let activeLogin = 'board-owner'
  for (const { form, prepare } of operations) {
    await page.bringToFront()
    await expect(page.locator('.account-login')).toHaveText(activeLogin)
    await prepare()
    await expect(form).toBeVisible()

    await anotherTab.bringToFront()
    await anotherTab.getByRole('button', { name: 'Выйти' }).click()
    await expect(anotherTab.getByRole('heading', { name: 'Вход' })).toBeVisible()
    activeLogin = activeLogin === 'board-owner' ? 'board-member' : 'board-owner'
    await signIn(anotherTab, activeLogin, path)

    await page.bringToFront()
    await expect(page.locator('.account-login')).toHaveText(activeLogin)
    await expect(form).toHaveCount(0)
    await expect(card).toBeVisible()
  }

  expect(cli<ProjectBoard>('projects:board', source.id)).toEqual(sourceAfterSetup)
  expect(cli<ProjectBoard>('projects:board', target.id)).toEqual(targetBefore)
  await page.getByRole('button', { name: task.name, exact: true }).click()
  await page.getByRole('tab', { name: 'История' }).click()
  await expect(historyRows).toHaveText(historyBefore)
})

test('смена аккаунта в соседней вкладке скрывает открытый черновик прежнего пользователя', async ({ context, page }) => {
  const project = cli<Project>('projects:create', 'Две вкладки редактора')
  const member = cli<ProjectMember>('projects:members:add', project.id, 'board-member')
  const [section] = cli<ProjectBoard>('projects:board', project.id).sections
  const task = cli<BoardTask>('tasks:create', project.id, section.id, 'Проверка общей сессии', '--description=Серверный текст')
  const path = '/projects/' + project.id + '/board'
  const card = page.getByRole('article').filter({ has: page.getByRole('heading', { name: task.name }) })
  const panel = page.getByRole('complementary')
  const description = panel.getByLabel('Описание задачи')
  const other = await context.newPage()

  await signIn(page, 'board-owner', path)
  await openTaskEditor(page, card)
  await description.fill('Черновик только владельца')
  await other.bringToFront()
  await other.goto(path)
  await other.getByRole('button', { name: 'Выйти' }).click()
  await expect(other.getByRole('heading', { name: 'Вход' })).toBeVisible()
  await signIn(other, member.login, path)

  await page.bringToFront()
  await expect(page.locator('.account-login')).toHaveText(member.login)
  await expect(panel).toHaveCount(0)
  await openTaskEditor(page, card)
  await expect(description).toHaveValue(task.description)
  await other.bringToFront()
  await other.getByRole('button', { name: 'Выйти' }).click()
  await expect(other.getByRole('heading', { name: 'Вход' })).toBeVisible()
  await signIn(other, 'board-owner', path)

  await page.bringToFront()
  await expect(page.locator('.account-login')).toHaveText('board-owner')
  await openTaskEditor(page, card)
  await expect(description).toHaveValue('Черновик только владельца')
  expect(cli<BoardTask>('tasks:show', project.id, task.id)).toEqual(task)
})

test('сохранение из старой вкладки отклоняется даже с действительным CSRF новой сессии', async ({ context, page }) => {
  const project = cli<Project>('projects:create', 'Смена сессии во время сохранения')
  const member = cli<ProjectMember>('projects:members:add', project.id, 'board-member')
  const [section] = cli<ProjectBoard>('projects:board', project.id).sections
  const task = cli<BoardTask>('tasks:create', project.id, section.id, 'Задача с незавершённой записью', '--description=Серверный текст')
  const path = '/projects/' + project.id + '/board'
  const taskApi = '/api/projects/' + project.id + '/tasks/' + task.id
  const card = page.getByRole('article').filter({ has: page.getByRole('heading', { name: task.name }) })
  const panel = page.getByRole('complementary')
  const other = await context.newPage()

  await signIn(page, 'board-owner', path)
  await openTaskEditor(page, card)
  await panel.getByLabel('Описание задачи').fill('Нельзя записать от имени участника')
  const requestedCsrf = Promise.withResolvers<void>()
  const csrfForSave = Promise.withResolvers<Record<string, string>>()
  await page.route('**/api/auth/csrf', async (route) => {
    requestedCsrf.resolve()
    await route.fulfill({ json: await csrfForSave.promise })
  }, { times: 1 })
  const saved = page.waitForResponse((response) =>
    response.url().endsWith(taskApi) && response.request().method() === 'PATCH')
  await panel.getByRole('button', { name: 'Сохранить задачу' }).click()
  await requestedCsrf.promise
  try {
    // Let the pending save acquire a valid token from the newly established browser session.
    await other.goto(path)
    await other.getByRole('button', { name: 'Выйти' }).click()
    await expect(other.getByRole('heading', { name: 'Вход' })).toBeVisible()
    await signIn(other, member.login, path)
    const session = await other.request.get('/api/auth/me')
    expect(await session.json()).toMatchObject({ id: member.id })
    const csrf = await other.request.get('/api/auth/csrf')
    expect(csrf.ok()).toBe(true)
    csrfForSave.resolve(await csrf.json())
  } finally {
    csrfForSave.resolve({})
  }
  const answer = await saved
  expect(answer.status()).toBe(409)
  expect(await answer.json()).toEqual({ error: 'session_changed' })
  expect(cli<BoardTask>('tasks:show', project.id, task.id)).toEqual(task)

  await other.getByRole('button', { name: 'Выйти' }).click()
  await expect(other.getByRole('heading', { name: 'Вход' })).toBeVisible()
  await signIn(other, 'board-owner', path)
  await page.bringToFront()
  await expect(page.locator('.account-login')).toHaveText('board-owner')
  await openTaskEditor(page, card)
  await expect(panel.getByLabel('Описание задачи')).toHaveValue('Нельзя записать от имени участника')
})

// Keep the restart scenario last because Compose assigns a new port to the test stand.
test('общее обсуждение связывает CLI, обе доски и отдельную страницу', async ({ browser, page }) => {
  const source = cli<Project>('projects:create', 'Доска обсуждения', '--code=CA')
  const target = cli<Project>('projects:create', 'Вторая доска обсуждения', '--code=CB')
  const sourceColumn = cli<ProjectBoard>('projects:board', source.id).sections[0]
  const targetColumn = cli<ProjectBoard>('projects:board', target.id).sections[1]
  const task = cli<BoardTask>('tasks:create', source.id, sourceColumn.id, 'Общая проверка обсуждения')
  cli('tasks:place', source.id, task.id, target.id, targetColumn.id)
  const member = cli<ProjectMember>('projects:members:add', source.id, 'board-member')
  const memberCli = cliClient(process.env.STASIS_E2E_MEMBER_TOKEN)

  await signIn(page, 'board-owner', '/tasks/' + task.id)
  await expect(page.getByText('Комментариев пока нет.')).toBeVisible()
  expect(memberCli<unknown[]>('tasks:comments', task.id)).toEqual([])
  memberCli('tasks:comment', task.id, 'Проверка от участника через API')
  cli('tasks:comment', task.id, 'Агент сверил постоянную ссылку', '--source=ai')

  const narrow = await browser.newContext({ viewport: { width: 390, height: 844 }, colorScheme: 'light', baseURL: process.env.STASIS_E2E_URL })
  try {
    const mobile = await narrow.newPage()
    await signIn(mobile, 'board-owner', '/tasks/' + task.id)
    await expect(mobile.getByText('API', { exact: true })).toBeVisible()
    await expect(mobile.getByText('ИИ', { exact: true })).toBeVisible()
    await expect(mobile.getByRole('complementary')).toHaveCount(0)
    const field = mobile.getByRole('textbox', { name: 'Комментарий' })
    const reply = 'На узком экране повторю шаг после обновления страницы и проверю, что длинное описание переносится целиком.'
    await field.fill(reply)
    const endpoint = '**/api/tasks/' + task.id + '/comments'
    await mobile.route(endpoint, route => route.request().method() === 'POST'
      ? route.fulfill({ status: 503 }) : route.continue())
    await mobile.getByRole('button', { name: 'Отправить' }).click()
    await expect(mobile.getByRole('alert')).toContainText('Не удалось отправить')
    await expect(field).toHaveValue(reply)
    await mobile.unroute(endpoint)
    await mobile.getByRole('button', { name: 'Отправить' }).click()
    await expect(mobile.getByText(reply, { exact: true })).toBeVisible()
    await expect(field).toHaveValue('')
    expect(await mobile.evaluate(() => document.documentElement.scrollWidth)).toBe(390)

    for (const project of [source, target]) {
      await page.goto('/projects/' + project.id + '/board')
      await page.getByRole('button', { name: task.name, exact: true }).click()
      const panel = page.getByRole('complementary', { name: task.name })
      await panel.getByRole('tab', { name: 'Комментарии' }).click()
      await expect(panel.getByText('API', { exact: true })).toBeVisible()
      await expect(panel.getByText('ИИ', { exact: true })).toBeVisible()
      await expect(panel.getByText(reply, { exact: true })).toBeVisible()
      await expect(panel.getByRole('button', { name: 'Скопировать ссылку', exact: true })).toBeVisible()
    }
    const saved = memberCli<{ source: string; text: string }[]>('tasks:comments', task.id)
    expect(saved.map(comment => comment.source)).toEqual(['api', 'ai', 'web'])
    expect(saved[2].text).toBe(reply)

    memberCli('tasks:comment', task.id, 'ДлиннаяСтрока'.repeat(90))
    await mobile.goto('/projects/' + source.id + '/board')
    await mobile.getByRole('button', { name: task.name, exact: true }).click()
    const lowerPanel = mobile.getByRole('complementary', { name: task.name })
    await lowerPanel.getByRole('tab', { name: 'Комментарии' }).click()
    await expect(lowerPanel.locator('ol li')).toHaveCount(4)
    const scroll = lowerPanel.locator('.comment-list')
    const submit = lowerPanel.getByRole('button', { name: 'Отправить' })
    await expect(submit).toBeInViewport()
    const submitBefore = await submit.boundingBox()
    const scrolled = await scroll.evaluate(element => {
      element.scrollTop = element.scrollHeight
      return { top: element.scrollTop, width: element.scrollWidth, viewport: element.clientWidth }
    })
    expect(scrolled.top).toBeGreaterThan(0)
    expect(scrolled.width).toBeLessThanOrEqual(scrolled.viewport)
    expect(await submit.boundingBox()).toEqual(submitBefore)

    const participant = await browser.newContext({ baseURL: process.env.STASIS_E2E_URL })
    try {
      const memberPage = await participant.newPage()
      await signIn(memberPage, 'board-member', '/tasks/' + task.id)
      await expect(memberPage.getByText(reply, { exact: true })).toBeVisible()
      await memberPage.goto('/projects/' + source.id + '/board')
      await memberPage.getByRole('button', { name: task.name, exact: true }).click()
      const memberPanel = memberPage.getByRole('complementary', { name: task.name })
      const commentsTab = memberPanel.getByRole('tab', { name: 'Комментарии' })
      const descriptionTab = memberPanel.getByRole('tab', { name: 'Описание' })
      await commentsTab.click()
      await expect(memberPanel.getByText(reply, { exact: true })).toBeVisible()
      const memberDraft = memberPanel.getByRole('textbox', { name: 'Комментарий' })
      await memberDraft.fill('Черновик участника')
      await descriptionTab.click()
      const fresh = 'Реплика из CLI, пока открыто описание'
      cli('tasks:comment', task.id, fresh)
      await commentsTab.click()
      await expect(memberPanel.getByText(fresh, { exact: true })).toBeVisible()
      await expect(memberDraft).toHaveValue('Черновик участника')

      await descriptionTab.click()
      cli('projects:members:remove', source.id, member.id)
      await commentsTab.click()
      await expect(memberPanel.getByRole('alert')).toHaveText('Обсуждение недоступно.')
      await expect(memberPanel.locator('ol li')).toHaveCount(0)
      await expect(memberPanel.getByRole('button', { name: 'Отправить' })).toBeDisabled()
      await memberPage.goto('/tasks/' + task.id)
      await expect(memberPage.getByText('Задача недоступна.', { exact: true })).toBeVisible()
      expect(() => memberCli('tasks:comments', task.id)).toThrow('404')
      expect(() => memberCli('tasks:comment', task.id, 'После отзыва доступа')).toThrow('404')
    } finally {
      await participant.close()
    }
  } finally {
    await narrow.close()
  }
})


test('история показывает правку и перенос на обеих досках и ограничивает видимость проектов', async ({ browser, page }) => {
  const first = cli<Project>('projects:create', 'Проверка общей истории')
  const second = cli<Project>('projects:create', 'Закрытая доска истории')
  const [firstColumn] = cli<ProjectBoard>('projects:board', first.id).sections
  const [before, after] = cli<ProjectBoard>('projects:board', second.id).sections
  const neighbor = cli<BoardTask>('tasks:create', second.id, after.id, 'Соседняя карточка')
  const original = 'Согласовать общий сценарий'
  const updated = 'Проверить постоянную ссылку и сопоставить результаты с обеих досок'
  const task = cli<BoardTask>('tasks:create', first.id, firstColumn.id, original)
  cli('tasks:place', first.id, task.id, second.id, before.id)
  cli('projects:members:add', first.id, 'board-member')

  const firstBoard = '/projects/' + first.id + '/board'
  const secondBoard = '/projects/' + second.id + '/board'
  const permalink = '/tasks/' + task.id
  const tab = (view: Page) => view.getByRole('tab', { name: 'История' })
  const history = (view: Page) => view.getByRole('tabpanel', { name: 'История' })
  const card = (view: Page, name: string) => view.getByRole('article').filter({ has: view.getByRole('heading', { name, exact: true }) })

  await page.setViewportSize({ width: 1440, height: 900 })
  await page.emulateMedia({ colorScheme: 'dark' })
  await signIn(page, 'board-owner', firstBoard)
  const editor = await openTaskEditor(page, card(page, original))
  await editor.getByRole('textbox', { name: 'Название задачи' }).fill(updated)
  await editor.getByRole('button', { name: 'Сохранить задачу' }).click()
  await expect(page.getByRole('button', { name: updated, exact: true })).toBeVisible()

  await page.goto(secondBoard)
  await selectCardAction(card(page, updated), 'Переместить')
  const move = page.getByRole('form', { name: 'Перемещение задачи' })
  await move.getByLabel('Колонка').selectOption(String(after.id))
  await move.getByRole('button', { name: 'Переместить', exact: true }).click()
  await expect(page.getByText('Задача перемещена.', { exact: true })).toBeVisible()

  await page.getByRole('button', { name: updated, exact: true }).click()
  await tab(page).click()
  const liveRows = history(page).getByRole('listitem')
  await expect(liveRows).toHaveCount(4)
  const sharedCard = card(page, updated)
  await sharedCard.dragTo(card(page, neighbor.name), {
    sourcePosition: { x: 5, y: 5 }, targetPosition: { x: 5, y: 5 }, steps: 12,
  })
  await expect(liveRows).toHaveCount(5)
  await expect(liveRows.first()).toContainText('Изменение порядка в колонке')
  await expect(liveRows.first()).toContainText('2-е место')
  await expect(liveRows.first()).toContainText('1-е место')

  async function checkOwnerTimeline(view: Page) {
    await tab(view).click()
    const rows = history(view).getByRole('listitem')
    await expect(rows).toHaveCount(5)
    await expect(rows.nth(1)).toContainText('Перемещение задачи')
    await expect(rows.nth(1)).toContainText(second.name)
    await expect(rows.nth(1)).toContainText(before.name)
    await expect(rows.nth(1)).toContainText(after.name)
    await expect(rows.nth(1)).toContainText('1-е место')
    await expect(rows.nth(2)).toContainText('Изменение названия')
    await expect(rows.nth(2)).toContainText(original)
    await expect(rows.nth(2)).toContainText(updated)
    await expect(rows.nth(2)).toContainText('board-owner')
    await expect(rows.nth(2).locator('time')).toHaveAttribute('datetime', /^\d{4}-\d{2}-\d{2}T/)
  }

  for (const board of [secondBoard, firstBoard]) {
    await page.goto(board)
    await page.getByRole('button', { name: updated, exact: true }).click()
    await checkOwnerTimeline(page)
  }

  const narrow = await browser.newContext({
    viewport: { width: 390, height: 844 }, colorScheme: 'light', baseURL: process.env.STASIS_E2E_URL,
  })
  const member = await browser.newContext({ baseURL: process.env.STASIS_E2E_URL })
  try {
    const mobile = await narrow.newPage()
    await signIn(mobile, 'board-owner', permalink)
    await checkOwnerTimeline(mobile)
    expect(await mobile.evaluate(() => document.documentElement.scrollWidth)).toBe(390)
    await mobile.goto(firstBoard)
    await mobile.getByRole('button', { name: updated, exact: true }).click()
    await checkOwnerTimeline(mobile)
    const panel = mobile.getByRole('complementary', { name: updated })
    const bounds = (await panel.boundingBox())!
    expect(bounds.width).toBe(390)
    expect(bounds.y).toBeGreaterThan(300)
    await expect(panel.getByRole('button', { name: 'Скопировать ссылку', exact: true })).toBeInViewport()

    const restricted = await member.newPage()
    await signIn(restricted, 'board-member', permalink)
    await tab(restricted).click()
    await expect(history(restricted).getByRole('listitem')).toHaveCount(2)
    await expect(history(restricted)).toContainText(updated)
    await expect(history(restricted)).not.toContainText(second.name)
    await expect(history(restricted)).not.toContainText('Перемещение задачи')
  } finally {
    await member.close()
    await narrow.close()
  }
})

test('SA-1: удаление архивной задачи, права, отмена и устаревшее подтверждение', async ({ browser, page }, testInfo) => {
  test.setTimeout(120_000)
  if (new URL(apiUrl).port === '8080') throw new Error('SA-1 requires an isolated E2E instance.')
  await page.setViewportSize({ width: 1440, height: 900 })
  await page.emulateMedia({ colorScheme: 'dark' })
  const memberCli = cliClient(process.env.STASIS_E2E_MEMBER_TOKEN)
  const partialCli = cliClient(process.env.STASIS_E2E_OUTSIDER_TOKEN)
  const source = cli<Project>('projects:create', 'Сайт студии SA-1', '--code=DARC')
  const target = cli<Project>('projects:create', 'Демоверсия SA-1')
  const foreign = partialCli<Project>('projects:create', 'Закрытый проект SA-1')
  const [column] = cli<ProjectBoard>('projects:board', source.id).sections
  const [, targetColumn] = cli<ProjectBoard>('projects:board', target.id).sections
  const [otherColumn] = partialCli<ProjectBoard>('projects:board', foreign.id).sections
  cli('projects:members:add', source.id, 'board-member')
  cli('projects:members:add', target.id, 'board-member')
  partialCli('projects:members:add', foreign.id, 'board-owner')
  const archive = '/projects/' + source.id + '/archive'

  const field = cli<TaskFieldDefinition>('projects:field-create', source.id, 'text', 'Проверяющий')
  const before = cli<BoardTask>('tasks:create', source.id, column.id, 'Первая сохранённая задача SA-1')
  const shared = cli<BoardTask>('tasks:create', source.id, column.id, 'Проверить сборку на чистом профиле')
  const after = cli<BoardTask>('tasks:create', source.id, column.id, 'Вторая сохранённая задача SA-1')
  const stale = cli<BoardTask>('tasks:create', source.id, column.id, 'Устаревшее подтверждение SA-1')
  const mixed = cli<BoardTask>('tasks:create', source.id, column.id, 'Задача проектов разных владельцев SA-1')
  for (const task of [shared, stale]) cli('tasks:place', source.id, task.id, target.id, targetColumn.id)
  cli('tasks:place', source.id, mixed.id, foreign.id, otherColumn.id)
  cli('tasks:field-set', shared.id, field.key, 'Илья Серов')
  cli('tasks:field-set', before.id, field.key, 'Сохранённое значение')
  cli('tasks:comment', shared.id, 'Обсуждение, которое будет удалено')
  for (const task of [shared, stale, mixed]) cli('tasks:archive', task.id)

  const boardBefore = cli<ProjectBoard>('projects:board', source.id)
  expect(boardBefore.sections[0].tasks.map(task => task.id)).toEqual([before.id, after.id])
  const subject = 'DARC-' + shared.id
  const withoutConsent = spawnSync('php', [stasis, 'tasks:delete', subject, '--no-interaction'], {
    env: { ...process.env, STASIS_API_URL: apiUrl, STASIS_TOKEN: process.env.STASIS_E2E_TOKEN },
    encoding: 'utf8',
    timeout: 15_000,
  })
  expect(withoutConsent.status).toBe(2)
  expect(withoutConsent.stderr).toContain('--yes')
  const canceledCli = spawnSync('php', [stasis, 'tasks:delete', subject, '--json'], {
    env: { ...process.env, STASIS_API_URL: apiUrl, STASIS_TOKEN: process.env.STASIS_E2E_TOKEN },
    encoding: 'utf8',
    input: '\n',
    timeout: 15_000,
  })
  expect(canceledCli.status).toBe(1)
  expect(canceledCli.stdout).toBe('')
  expect(canceledCli.stderr).toContain('Удаление отменено.')
  expect(cli<TaskDetails>('tasks:show', subject).archivedAt).toBeDefined()

  const mobile = await browser.newContext({ baseURL: process.env.STASIS_E2E_URL, viewport: { width: 390, height: 844 }, colorScheme: 'dark' })
  const member = await browser.newContext({ baseURL: process.env.STASIS_E2E_URL })
  const partial = await browser.newContext({ baseURL: process.env.STASIS_E2E_URL })
  const trigger = (target: Page) => target.getByRole('button', { name: /Действия задачи/ })
  const dialog = (target: Page) => target.getByRole('dialog', { name: 'Удалить задачу навсегда?' })

  try {
    const phone = await mobile.newPage()
    await signIn(phone, 'board-owner', archive)
    await phone.getByRole('link', { name: new RegExp(shared.name) }).click()
    await expect(phone.getByRole('button', { name: 'Восстановить' })).toBeVisible()
    await trigger(phone).focus()
    await phone.keyboard.press('ArrowDown')
    const action = phone.getByRole('menuitem', { name: 'Удалить навсегда…' })
    await expect(action).toBeFocused()
    const menuBox = await action.boundingBox()
    expect(menuBox).not.toBeNull()
    expect(menuBox!.x).toBeGreaterThanOrEqual(0)
    expect(menuBox!.x + menuBox!.width).toBeLessThanOrEqual(390)
    await phone.keyboard.press('Enter')
    const confirm = dialog(phone)
    await expect(confirm.getByText('Восстановить её будет нельзя.', { exact: false })).toBeVisible()
    await expect(confirm.getByText(target.name, { exact: true })).toBeVisible()
    await expect(confirm.getByRole('button', { name: 'Отмена' })).toBeFocused()
    const bounds = await confirm.boundingBox()
    expect(bounds).not.toBeNull()
    expect(bounds!.x).toBeGreaterThanOrEqual(0)
    expect(bounds!.x + bounds!.width).toBeLessThanOrEqual(390)
    await phone.screenshot({ path: testInfo.outputPath('sa-1-confirm-390.png') })
    await phone.keyboard.press('Escape')
    await expect(confirm).toHaveCount(0)
    await expect(trigger(phone)).toBeFocused()
    expect(cli<TaskDetails>('tasks:show', shared.id).archivedAt).toBeDefined()
    expect(cli<TaskField[]>('tasks:fields', shared.id).some(value => value.key === field.key && value.value === 'Илья Серов')).toBe(true)
    const comments = await phone.request.get('/api/tasks/' + shared.id + '/comments')
    expect(await comments.json()).toEqual([expect.objectContaining({ text: 'Обсуждение, которое будет удалено' })])

    await phone.goto('/tasks/' + shared.id)
    await expect(phone.getByRole('link', { name: '‹ Архив задач' })).toHaveAttribute('href', archive)
    await trigger(phone).click()
    await action.click()
    await confirm.getByRole('button', { name: 'Удалить навсегда', exact: true }).click()
    await expect(phone).toHaveURL(new RegExp(archive + '$'))
    await expect(phone.getByRole('status')).toHaveText('Задача удалена навсегда.')
    await expect(phone.getByRole('link', { name: new RegExp(shared.name) })).toHaveCount(0)
    await phone.screenshot({ path: testInfo.outputPath('sa-1-success-390.png') })
    await phone.goto('/tasks/' + shared.id)
    await expect(phone.getByRole('alert')).toHaveText('Задача недоступна.')
    expect((await phone.request.get('/api/tasks/' + subject)).status()).toBe(404)
    for (const project of [source, target]) {
      const tasks = cli<{ tasks: ArchivedTask[] }>('projects:archived-tasks', project.id).tasks
      expect(tasks.map(task => task.id)).not.toContain(shared.id)
      expect(cli<ProjectBoard>('projects:board', project.id, '--query=' + shared.name).taskOrder).toEqual([])
    }
    expect(cli<ProjectBoard>('projects:board', source.id)).toEqual(boardBefore)

    await signIn(page, 'board-owner', archive + '/' + stale.id)
    await trigger(page).click()
    await page.getByRole('menuitem', { name: 'Удалить навсегда…' }).click()
    await expect(dialog(page).getByRole('button', { name: 'Удалить навсегда', exact: true })).toBeEnabled()
    await page.screenshot({ path: testInfo.outputPath('sa-1-confirm-desktop.png') })
    const participant = await member.newPage()
    await signIn(participant, 'board-member', archive + '/' + stale.id)
    await expect(participant.getByRole('button', { name: 'Восстановить' })).toBeVisible()
    await expect(trigger(participant)).toHaveCount(0)
    memberCli('tasks:restore', stale.id)
    memberCli('tasks:archive', stale.id)
    await dialog(page).getByRole('button', { name: 'Удалить навсегда', exact: true }).click()
    const denial = page.getByRole('dialog', { name: 'Действие недоступно' })
    await expect(denial.getByRole('alert')).toContainText('Не удалось удалить задачу.')
    await expect(denial.getByRole('button', { name: 'Обновить карточку' })).toBeFocused()
    await expect(page.getByText(target.name, { exact: true })).toHaveCount(0)
    await page.screenshot({ path: testInfo.outputPath('sa-1-denied-desktop.png') })
    await denial.getByRole('button', { name: 'Обновить карточку' }).click()
    await expect(page.getByRole('heading', { name: stale.name })).toBeVisible()
    await expect(trigger(page)).toBeVisible()

    await page.goto(archive + '/' + mixed.id)
    const placements = (target: Page) => target.getByRole('region', { name: 'Размещение при архивации' })
    await expect(placements(page).getByText(foreign.name, { exact: true })).toBeVisible()
    await expect(trigger(page)).toHaveCount(0)
    const guest = await partial.newPage()
    await signIn(guest, 'board-outsider', '/tasks/' + mixed.id)
    await expect(placements(guest).getByText(foreign.name, { exact: true })).toBeVisible()
    await expect(guest.getByText(source.name, { exact: true })).toHaveCount(0)
    await expect(trigger(guest)).toHaveCount(0)
    await guest.screenshot({ path: testInfo.outputPath('sa-1-partial-desktop.png') })

    const cliResult = cli<{ id: number }>('tasks:delete', 'DARC-' + stale.id, '--yes')
    expect(cliResult).toEqual({ id: stale.id })
    expect((await page.request.get('/api/tasks/' + stale.id)).status()).toBe(404)
    expect((await page.request.get('/api/tasks/DARC-' + stale.id)).status()).toBe(404)
    const missingCli = spawnSync('php', [stasis, 'tasks:show', String(stale.id), '--no-interaction'], {
      env: { ...process.env, STASIS_API_URL: apiUrl, STASIS_TOKEN: process.env.STASIS_E2E_TOKEN },
      encoding: 'utf8',
      timeout: 15_000,
    })
    expect(missingCli.status).toBe(1)
    expect(missingCli.stderr).toContain('404')
    expect(missingCli.stdout).toBe('')
  } finally {
    await Promise.all([mobile.close(), member.close(), partial.close()])
  }
})

// Run last because recreating Compose can change the loopback port shared by the other tests.
test('два пользователя видят общую задачу и порядок обоих размещений после перезапуска', async ({ browser, page }) => {
  test.setTimeout(180_000)
  const ownerLogin = 'board-owner'
  const memberLogin = 'board-member'
  const memberToken = process.env.STASIS_E2E_MEMBER_TOKEN
  const memberCli = cliClient(memberToken)
  const owner = cli<{ id: number; login: string }>('whoami')
  const member = memberCli<{ id: number; login: string }>('whoami')
  expect([owner.login, member.login]).toEqual([ownerLogin, memberLogin])

  const source = cli<Project>('projects:create', 'MVP — Разработка', '--description=Первая доска')
  cli<ProjectMember>('projects:members:add', source.id, memberLogin)
  await signIn(page, memberLogin)
  const targetName = 'MVP — Проверка'
  await page.getByLabel('Название', { exact: true }).fill(targetName)
  await page.getByLabel('Описание', { exact: true }).fill('Вторая доска')
  await page.getByRole('button', { name: 'Создать проект' }).click()
  await page.getByRole('link', { name: targetName, exact: true }).click()
  await page.getByLabel('Логин пользователя').fill(ownerLogin)
  await page.getByRole('button', { name: 'Добавить участника' }).click()
  await expect(page.getByText(ownerLogin + ' — участник')).toBeVisible()
  const target = memberCli<Project[]>('projects:list').find(({ name }) => name === targetName)!
  expect(target.ownerId).toBe(member.id)

  const boardPath = (project: Project) => '/projects/' + project.id + '/board'
  const [sourceTodo] = cli<ProjectBoard>('projects:board', source.id).sections
  const [targetTodo, targetDoing] = cli<ProjectBoard>('projects:board', target.id).sections
  const sourceNeighbor = cli<BoardTask>('tasks:create', source.id, sourceTodo.id, 'Задача разработки')
  const task = cli<BoardTask>('tasks:create', source.id, sourceTodo.id, 'Общая задача MVP')
  const targetNeighbor = memberCli<BoardTask>('tasks:create', target.id, targetDoing.id, 'Задача проверки')
  cli<BoardTask>('tasks:place', source.id, task.id, target.id, targetTodo.id)
  const reviewer = cli<TaskFieldDefinition>('projects:field-create', source.id, 'text', 'Проверяющий')
  cli('tasks:field-set', task.id, reviewer.key, 'Анна Волкова')
  memberCli('tasks:field-set', task.id, 'deadline', '2028-02-29')
  const fieldsBefore = cli<TaskField[]>('tasks:fields', task.id)
  expect(fieldsBefore.map(field => field.value)).toEqual(['2028-02-29', 'Анна Волкова'])

  await page.getByRole('link', { name: 'Открыть доску' }).click()
  const card = page.getByRole('article').filter({ has: page.getByText('ID ' + task.id, { exact: true }) })
  const editor = await openTaskEditor(page, card)
  const name = 'Общая задача MVP — уточнена'
  const description = 'Обновлено на доске проверки'
  await editor.getByLabel('Название задачи').fill(name)
  await editor.getByLabel('Описание задачи').fill(description)
  await editor.getByRole('button', { name: 'Сохранить задачу' }).click()
  await expect(card.getByRole('heading', { name, exact: true })).toBeVisible()

  await selectCardAction(card, 'Переместить')
  const move = page.getByRole('form', { name: 'Перемещение задачи' })
  await move.getByLabel('Колонка').selectOption(String(targetDoing.id))
  await move.getByLabel('Позиция').selectOption(String(targetNeighbor.id))
  await move.getByRole('button', { name: 'Переместить', exact: true }).click()
  const titles = (view: Page, section: string) => view.getByRole('region', { name: section, exact: true })
    .getByRole('heading', { level: 4 })
  await expect(titles(page, targetDoing.name)).toHaveText([name, targetNeighbor.name])

  const sourceBefore = cli<ProjectBoard>('projects:board', source.id)
  const targetBefore = memberCli<ProjectBoard>('projects:board', target.id)
  expect(sourceBefore.sections[0].tasks).toEqual([sourceNeighbor, { ...task, name, description }])
  expect(targetBefore.sections[0].tasks).toEqual([])
  expect(targetBefore.sections[1].tasks).toEqual([
    { ...task, name, description, sectionId: targetDoing.id, position: 0 },
    { ...targetNeighbor, position: 1 },
  ])
  const sourceMembers = cli<ProjectMember[]>('projects:members:list', source.id)
  const targetMembers = memberCli<ProjectMember[]>('projects:members:list', target.id)
  expect(sourceMembers).toContainEqual({ ...member, role: 'member' })
  expect(targetMembers).toContainEqual({ ...owner, role: 'member' })

  const restartedUrl = await test.step('пересоздаёт контейнеры Compose с сохранением тома', () => {
    standCompose('down')
    standCompose('up', '--detach', '--wait', '--wait-timeout', '90', '--no-build')
    return new URL('http://' + standCompose('port', 'frontend', '80'))
  })

  const restartedApiUrl = new URL('api', restartedUrl).href
  const ownerAfter = cliClient(process.env.STASIS_E2E_TOKEN, restartedApiUrl)
  const memberAfter = cliClient(memberToken, restartedApiUrl)
  expect(ownerAfter('whoami')).toEqual(owner)
  expect(memberAfter('whoami')).toEqual(member)
  expect(ownerAfter('projects:show', source.id)).toEqual(source)
  expect(memberAfter('projects:show', target.id)).toEqual(target)
  expect(ownerAfter('projects:members:list', source.id)).toEqual(sourceMembers)
  expect(memberAfter('projects:members:list', target.id)).toEqual(targetMembers)
  expect(ownerAfter('projects:board', source.id)).toEqual(sourceBefore)
  expect(memberAfter('projects:board', target.id)).toEqual(targetBefore)
  expect(ownerAfter('tasks:fields', task.id)).toEqual(fieldsBefore)
  expect(memberAfter('tasks:fields', task.id)).toEqual(fieldsBefore)

  const reopened = await browser.newPage({ baseURL: restartedUrl.href })
  try {
    await signIn(reopened, ownerLogin, boardPath(source))
    await expect(titles(reopened, sourceTodo.name)).toHaveText([sourceNeighbor.name, name])
    await expect(reopened.getByText(description, { exact: true })).toBeVisible()
    await reopened.goto(boardPath(target))
    await expect(titles(reopened, targetDoing.name)).toHaveText([name, targetNeighbor.name])
    await expect(reopened.getByText(description, { exact: true })).toBeVisible()
  } finally {
    await reopened.close()
  }
})
