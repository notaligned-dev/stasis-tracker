import { spawnSync } from 'node:child_process'
import { fileURLToPath } from 'node:url'
import { expect, test, type Page } from '@playwright/test'
import type { BoardTask, Project, ProjectBoard, ProjectMember } from '../src/projectApi'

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
  if (composeArgs[0] !== '-p' || !/^stasis-(board|placement|order|mvp)-e2e-[0-9a-f]{8}$/.test(composeArgs[1] ?? '')) {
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

test('находит проект и колонку через CLI, редактирует задачу в браузере и читает её через CLI', async ({ page }) => {
  const projectName = 'Сквозной путь задачи'
  cli<Project>('projects:create', projectName)
  const project = cli<Project[]>('projects:list').find(({ name }) => name === projectName)!
  const board = cli<ProjectBoard>('projects:board', project.id)
  expect(board.sections.map(({ name }) => name)).toEqual(['К работе', 'В работе', 'Готово'])
  const section = board.sections.find(({ name }) => name === 'В работе')!
  const task = cli<BoardTask>('tasks:create', project.id, section.id, 'Собрать прототип', '--description=Черновик сцены')

  await signIn(page, 'board-owner')
  await page.getByRole('link', { name: projectName }).click()
  await page.getByRole('link', { name: 'Открыть доску' }).click()
  const column = page.getByRole('region', { name: section.name, exact: true })
  await expect(column.getByRole('heading', { name: task.name })).toBeVisible()
  await expect(column.getByText(task.description)).toBeVisible()
  await expect(page.getByRole('region', { name: 'К работе' }).getByRole('article')).toHaveCount(0)
  await expect(page.getByRole('region', { name: 'Готово' }).getByRole('article')).toHaveCount(0)
  await column.getByRole('button', { name: `Редактировать задачу «${task.name}»` }).click()
  const form = column.getByRole('form', { name: 'Редактирование задачи' })
  const newName = 'Собрать играбельный прототип'
  await form.getByLabel('Название задачи').fill(newName)
  await form.getByRole('button', { name: 'Сохранить задачу' }).click()
  await expect(column.getByRole('heading', { name: newName })).toBeVisible()

  expect(cli<BoardTask>('tasks:show', project.id, task.id)).toEqual({ ...task, name: newName })
  await page.reload()
  await expect(column.getByRole('heading', { name: newName })).toBeVisible()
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
    await column.getByRole('button', { name: /Редактировать задачу/ }).click()
    const editForm = column.getByRole('form', { name: 'Редактирование задачи' })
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
  await card.getByRole('button', { name: 'Добавить в другой проект' }).click()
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
  await card.getByRole('button', { name: /Редактировать задачу/ }).click()
  await card.getByLabel('Описание задачи').fill('Обновлено на второй доске')
  await card.getByRole('button', { name: 'Сохранить задачу' }).click()
  await expect(card.getByText('Обновлено на второй доске')).toBeVisible()
  await page.goto(boardPath(source))
  await expect(card.getByText('Обновлено на второй доске')).toBeVisible()

  await page.goto(boardPath(target))
  await card.getByRole('button', { name: 'Убрать с доски' }).click()
  await card.getByRole('button', { name: 'Убрать размещение' }).click()
  await expect(card).toHaveCount(0)
  expect(cli<ProjectBoard>('projects:board', target.id).sections.flatMap(({ tasks }) => tasks)).toEqual([])
  await page.goto(boardPath(source))
  await expect(card.getByText('Обновлено на второй доске')).toBeVisible()

  const placement = cli<BoardTask>('tasks:place', source.id, task.id, target.id, targetSection.id)
  expect(placement).toEqual({ ...task, sectionId: targetSection.id, description: 'Обновлено на второй доске' })
  expect(cli<BoardTask>('tasks:place', source.id, task.id, hidden.id, hiddenSection.id).id).toBe(task.id)
  expect(cli<{ id: number }>('tasks:unplace', hidden.id, task.id)).toEqual({ id: task.id })
  expect(cli<BoardTask>('tasks:place', source.id, task.id, hidden.id, hiddenSection.id).id).toBe(task.id)

  await card.getByRole('button', { name: 'Добавить в другой проект' }).click()
  await projectSelect.selectOption(String(target.id))
  await sectionSelect.selectOption(String(targetSection.id))
  cli<{ id: number }>('projects:members:remove', target.id, member.id)
  await choose.getByRole('button', { name: 'Добавить задачу' }).click()
  await expect(card.getByRole('alert')).toContainText('Доска или задача недоступна.')
  await expect(choose.getByText('Нет других доступных проектов.')).toBeVisible()
  await expect(choose.getByRole('option', { name: target.name })).toHaveCount(0)
  await expect(choose.getByRole('option', { name: hidden.name })).toHaveCount(0)
  await choose.getByRole('button', { name: 'Отмена' }).click()
  await card.getByRole('button', { name: 'Убрать с доски' }).click()
  await card.getByRole('button', { name: 'Убрать размещение' }).click()
  await expect(card.getByRole('alert')).toContainText('У вас должна остаться другая доступная доска с этой задачей.')
  await page.goto(boardPath(target))
  await expect(page.getByRole('alert')).toHaveText('Проект недоступен.')
})

test('участник меняет порядок мышью и клавиатурой, CLI видит результат, другая доска сохраняет порядок', async ({ page }) => {
  const project = cli<Project>('projects:create', 'Порядок карточек')
  const shared = cli<Project>('projects:create', 'Вторая доска для порядка')
  cli<ProjectMember>('projects:members:add', project.id, 'board-member')
  cli<ProjectMember>('projects:members:add', shared.id, 'board-member')
  const [todo, doing, done] = cli<ProjectBoard>('projects:board', project.id).sections
  const sharedColumn = cli<ProjectBoard>('projects:board', shared.id).sections[1]
  const first = cli<BoardTask>('tasks:create', project.id, todo.id, 'Первая')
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
  const moveButton = (task: BoardTask) => card(task).getByRole('button', { name: /Переместить задачу/ })
  const form = page.getByRole('form', { name: 'Перемещение задачи' })
  const destination = form.getByRole('combobox', { name: 'Колонка' })
  const position = form.getByRole('combobox', { name: 'Позиция' })
  const submit = form.getByRole('button', { name: 'Переместить', exact: true })

  await page.setViewportSize({ width: 1280, height: 1120 })
  await signIn(page, 'board-member', path)
  const drag = { sourcePosition: { x: 5, y: 5 }, steps: 12 }
  await card(third).dragTo(card(first), { ...drag, targetPosition: { x: 5, y: 5 } })
  await expect(titles(todo.name)).toHaveText([third.name, first.name, second.name])
  await moveButton(first).press('Enter')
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

  await moveButton(third).click()
  await destination.selectOption(String(done.id))
  await position.selectOption(String(first.id))
  cli<BoardTask>('tasks:move', project.id, first.id, doing.id)
  await submit.click()
  await expect(page.getByRole('alert')).toHaveText('Позиция уже недоступна. Выберите другую позицию.')
  await expect(titles(doing.name)).toHaveText([first.name])
  await expect(titles(done.name)).toHaveText([second.name])
  await expect(titles(todo.name)).toHaveText([third.name])

  await card(third).dragTo(column(doing.name).getByRole('heading', { level: 3 }), drag)
  await expect(titles(doing.name)).toHaveText([first.name, third.name])
  await page.reload()
  await expect(titles(doing.name)).toHaveText([first.name, third.name])
  expect(cli<BoardTask>('tasks:show', shared.id, first.id)).toEqual(sharedPlacement)
  await page.goto('/projects/' + shared.id + '/board')
  await expect(titles(sharedColumn.name)).toHaveText([other.name, first.name])
})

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

  await page.getByRole('link', { name: 'Открыть доску' }).click()
  const card = page.getByRole('article').filter({ has: page.getByText('ID ' + task.id, { exact: true }) })
  await card.getByRole('button', { name: /Редактировать задачу/ }).click()
  const name = 'Общая задача MVP — уточнена'
  const description = 'Обновлено на доске проверки'
  await card.getByLabel('Название задачи').fill(name)
  await card.getByLabel('Описание задачи').fill(description)
  await card.getByRole('button', { name: 'Сохранить задачу' }).click()
  await expect(card.getByRole('heading', { name, exact: true })).toBeVisible()

  await card.getByRole('button', { name: /Переместить задачу/ }).click()
  const move = card.getByRole('form', { name: 'Перемещение задачи' })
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
