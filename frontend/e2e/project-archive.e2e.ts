import { readFileSync } from 'node:fs'
import { expect, test, type Page } from '@playwright/test'

type Account = { login: string; password: string }
type Fixture = {
  set: string; port: number; archive: number; active: number; ordinary: number; shared: number; retired: number
  roles: Record<'owner' | 'member' | 'archive' | 'outsider', Account>
}

const fixturesFile = process.env.STASIS_PROJECT_ARCHIVE_FIXTURES
const fixtures: Fixture[] = fixturesFile ? JSON.parse(readFileSync(fixturesFile, 'utf8')) : []
const fixture = fixtures.find(item => item.set === 'e2e')
test.setTimeout(120_000)

async function signIn(page: Page, account: Account, path = '/') {
  await page.goto(path)
  await page.getByLabel('Логин', { exact: true }).fill(account.login)
  await page.getByLabel('Пароль', { exact: true }).fill(account.password)
  await page.getByRole('button', { name: 'Войти', exact: true }).click()
  await expect(page.getByRole('button', { name: 'Выйти' })).toBeVisible()
}

test('Архив проекта на 390 px, общая карточка, доступ и восстановление', async ({ browser, page, baseURL }, info) => {
  test.skip(!fixture || fixture.port !== 8813 || baseURL !== 'http://127.0.0.1:8813/', 'Требуется временный стенд SA-143 с синтетическими данными.')
  if (!fixture) return
  const project = '/projects/' + fixture.archive
  const board = project + '/board'
  const activeBoard = '/projects/' + fixture.active + '/board'
  const ownerPage = page
  await ownerPage.setViewportSize({ width: 390, height: 844 })
  await signIn(ownerPage, fixture.roles.owner, project)
  const staleContext = await browser.newContext()
  const stalePage = await staleContext.newPage()
  await signIn(stalePage, fixture.roles.owner, board)
  await stalePage.getByRole('button', { name: 'Подготовить каталог', exact: true }).click()
  await stalePage.locator('#task-panel').getByRole('button', { name: 'Редактировать', exact: true }).click()
  await stalePage.locator('#task-panel').getByLabel('Название').fill('Изменение из старой вкладки')
  const staleCommentPage = await staleContext.newPage()
  await staleCommentPage.goto(board)
  await staleCommentPage.getByRole('button', { name: 'Уточнить сроки', exact: true }).click()
  const staleCommentPanel = staleCommentPage.locator('#task-panel')
  await staleCommentPanel.getByRole('tab', { name: 'Комментарии' }).click()
  await staleCommentPanel.getByRole('textbox', { name: 'Комментарий' }).fill('Комментарий из старой вкладки')
  const openDialog = ownerPage.getByRole('button', { name: 'Архивировать проект…' })
  await openDialog.focus()
  await ownerPage.keyboard.press('Enter')
  const dialog = ownerPage.getByRole('dialog', { name: 'Архивировать проект?' })
  await expect(dialog.getByRole('button', { name: 'Отмена' })).toBeFocused()
  await ownerPage.keyboard.press('Escape')
  await expect(dialog).toBeHidden()
  await expect(openDialog).toBeFocused()
  await expect(ownerPage.getByRole('button', { name: 'Сохранить изменения' })).toBeVisible()
  await openDialog.press('Enter')
  await dialog.getByRole('button', { name: 'Архивировать проект', exact: true }).press('Enter')
  await expect(ownerPage).toHaveURL(/\/projects\/archive$/)
  await expect(ownerPage.getByRole('link', { name: 'Каталог студии' })).toBeVisible()
  await stalePage.getByRole('button', { name: 'Сохранить задачу' }).click()
  await expect(stalePage.getByText('Изменения не сохранены. Проект в архиве.')).toBeVisible()
  await expect(stalePage.getByRole('button', { name: 'Подготовить каталог', exact: true })).toBeVisible()
  const [commentResponse] = await Promise.all([
    staleCommentPage.waitForResponse(response => response.request().method() === 'POST'
      && new URL(response.url()).pathname === '/api/tasks/' + fixture.shared + '/comments'),
    staleCommentPanel.getByRole('button', { name: 'Отправить', exact: true }).click(),
  ])
  expect(commentResponse.request().headers()['x-stasis-project-id']).toBe(String(fixture.archive))
  expect(commentResponse.status()).toBe(404)
  expect(await commentResponse.json()).toEqual({ error: 'project_not_found' })
  await staleContext.close()
  await ownerPage.screenshot({ path: info.outputPath('archive-list-390.png') })
  await ownerPage.getByRole('link', { name: 'Активные', exact: true }).click()
  await expect(ownerPage.getByRole('link', { name: 'Каталог студии' })).toHaveCount(0)
  await expect(ownerPage.getByRole('link', { name: 'Запуск сайта' })).toBeVisible()

  await ownerPage.goto(board)
  await expect(ownerPage.getByText('Проект в архиве. Доступен только для чтения.')).toBeVisible()
  await expect(ownerPage.getByRole('button', { name: 'Добавить задачу' })).toHaveCount(0)
  await expect(ownerPage.locator('.project-sidebar').getByRole('link', { name: 'Каталог студии' })).toHaveCount(0)
  expect(await ownerPage.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(390)
  await ownerPage.getByRole('button', { name: 'Представления', exact: true }).click()
  await ownerPage.getByRole('button', { name: /Каталог списком/ }).click()
  await expect(ownerPage.getByRole('button', { name: 'Список', exact: true })).toHaveAttribute('aria-pressed', 'true')
  await ownerPage.getByRole('textbox', { name: 'Поиск по названию, описанию или ID' }).fill('Подготовить каталог')
  await expect(ownerPage.getByRole('button', { name: 'Уточнить сроки', exact: true })).toHaveCount(0)
  await ownerPage.getByRole('button', { name: 'Подготовить каталог', exact: true }).click()
  const panel = ownerPage.locator('#task-panel')
  await expect(panel.getByRole('button', { name: 'Редактировать' })).toHaveCount(0)
  await expect(panel.getByText('Сверить позиции')).toBeVisible()
  await ownerPage.screenshot({ path: info.outputPath('archive-task-390.png') })
  await panel.getByRole('tab', { name: 'Комментарии' }).click()
  await expect(panel.getByText('Сохранённый комментарий для проверки чтения.')).toBeVisible()
  await expect(panel.getByRole('textbox', { name: 'Комментарий' })).toHaveCount(0)

  const memberContext = await browser.newContext()
  const memberPage = await memberContext.newPage()
  await signIn(memberPage, fixture.roles.member, activeBoard)
  await memberPage.getByRole('button', { name: 'Уточнить сроки', exact: true }).click()
  await memberPage.locator('#task-panel').getByRole('button', { name: 'Редактировать', exact: true }).click()
  await memberPage.locator('#task-panel').getByLabel('Название').fill('Сроки согласованы')
  await memberPage.getByRole('button', { name: 'Сохранить задачу' }).click()
  await expect(memberPage.getByRole('status').filter({ hasText: 'Задача сохранена.' })).toBeVisible()
  await expect(memberPage.getByRole('button', { name: 'Сроки согласованы', exact: true })).toBeVisible()
  await memberPage.goto(board)
  await expect(memberPage.getByRole('button', { name: 'Сроки согласованы', exact: true })).toBeVisible()
  await memberPage.goto(project)
  await expect(memberPage.getByRole('button', { name: 'Восстановить проект' })).toHaveCount(0)
  await memberContext.close()

  const archiveContext = await browser.newContext()
  const archivePage = await archiveContext.newPage()
  await signIn(archivePage, fixture.roles.archive, '/tasks/' + fixture.shared)
  await expect(archivePage.getByRole('heading', { name: 'Сроки согласованы' })).toBeVisible()
  await expect(archivePage.getByText('Проект в архиве · Только чтение')).toBeVisible()
  await expect(archivePage.getByRole('button', { name: 'Редактировать', exact: true })).toHaveCount(0)
  await archivePage.goto(project + '/archive/' + fixture.retired)
  await expect(archivePage.getByRole('heading', { name: 'Сверить прошлый каталог' })).toBeVisible()
  await expect(archivePage.getByRole('button', { name: 'Восстановить', exact: true })).toHaveCount(0)
  await archiveContext.close()

  const outsiderContext = await browser.newContext()
  const outsiderPage = await outsiderContext.newPage()
  await signIn(outsiderPage, fixture.roles.outsider, board)
  await expect(outsiderPage.getByText('Проект недоступен.')).toBeVisible()
  await outsiderPage.goto('/projects/archive')
  await expect(outsiderPage.getByText('В архиве пока нет проектов.')).toBeVisible()
  await outsiderContext.close()

  await ownerPage.goto(project)
  await ownerPage.getByRole('button', { name: 'Восстановить проект' }).click()
  await expect(ownerPage.getByRole('region', { name: 'Рабочие проекты' }).getByRole('link', { name: 'Каталог студии' })).toBeVisible()
  await ownerPage.goto(board)
  await expect(ownerPage.getByRole('button', { name: 'Сроки согласованы', exact: true })).toBeVisible()
  await expect(ownerPage.getByRole('button', { name: 'Добавить задачу' }).first()).toBeVisible()
})

for (const fixture of fixtures.filter(item => item.set !== 'e2e')) {
  test('Чистое демо: штатный вход для набора ' + fixture.set, async ({ browser, baseURL }) => {
    test.skip(fixture.port !== 8814 || baseURL !== 'http://127.0.0.1:8814/', 'Требуется приёмочное демо SA-143.')
    for (const [role, account] of Object.entries(fixture.roles)) {
      const context = await browser.newContext()
      const page = await context.newPage()
      await signIn(page, account, '/projects/' + fixture.archive)
      if (role === 'outsider') {
        await expect(page.getByText('Проект недоступен.')).toBeVisible()
      } else {
        await expect(page.getByRole('heading', { name: 'Каталог студии' })).toBeVisible()
        if (role === 'owner') await expect(page.getByRole('button', { name: 'Архивировать проект…' })).toBeVisible()
        else await expect(page.getByRole('button', { name: 'Архивировать проект…' })).toHaveCount(0)
      }
      await context.close()
    }
  })
}
