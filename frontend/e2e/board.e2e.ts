import { spawnSync } from 'node:child_process'
import { fileURLToPath } from 'node:url'
import { expect, test, type Page } from '@playwright/test'
import type { BoardTask, Project, ProjectBoard, ProjectMember } from '../src/projectApi'

const stasis = fileURLToPath(new URL('../../cli/stasis', import.meta.url))
const apiUrl = new URL('api', process.env.STASIS_E2E_URL).href

function cli<T>(...args: (string | number)[]): T {
  const result = spawnSync('php', [stasis, ...args.map(String), '--json', '--no-interaction'], {
    env: { ...process.env, STASIS_API_URL: apiUrl, STASIS_TOKEN: process.env.STASIS_E2E_TOKEN },
    encoding: 'utf8',
    timeout: 15_000,
  })
  if (result.error || result.status !== 0) {
    throw new Error(`stasis ${args[0]} failed: ${result.error?.message ?? result.stderr.trim()}`)
  }

  return JSON.parse(result.stdout) as T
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
