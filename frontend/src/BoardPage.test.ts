// @vitest-environment happy-dom

import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { afterEach, expect, it, vi } from 'vitest'
import BoardPage from './BoardPage.vue'
import type { BoardTask } from './projectApi'

enableAutoUnmount(afterEach)
afterEach(() => {
  vi.unstubAllGlobals()
  localStorage.clear()
})

const project = { id: 42, ownerId: 7, name: 'Проект', description: '' }
const first = { id: 11, sectionId: 21, position: 0, name: 'Первая задача', description: '' }
const second = { id: 12, sectionId: 21, position: 1, name: 'Вторая задача', description: '' }

function board(source: BoardTask[], target: BoardTask[] = []) {
  return { projectId: project.id, sections: [
    { id: 21, name: 'К работе', tasks: source },
    { id: 22, name: 'В работе', tasks: target },
  ] }
}

it('keeps unsaved text per task when the user switches cards in the open pane', async () => {
  vi.stubGlobal('fetch', vi.fn(async (url: string) => {
    if (url === '/api/auth/me') return Response.json({ id: 7 })
    if (url === '/api/projects') return Response.json([project])
    if (url === '/api/project-sections') return Response.json([])
    if (url === '/api/projects/42') return Response.json(project)
    if (url === '/api/projects/42/board') return Response.json(board([first, second]))
    if (url === '/api/projects/42/tasks/11') return Response.json(first)
    if (url === '/api/projects/42/tasks/12') return Response.json(second)
    throw new Error('Unexpected request to ' + url)
  }))

  const wrapper = mount(BoardPage, { props: { projectId: '42', userId: 7 }, attachTo: document.body })
  await flushPromises()
  await wrapper.get('#task-title-11').trigger('click')
  const editButton = () => wrapper.findAll('button').find((button) => button.text() === 'Редактировать')!
  await editButton().trigger('click')
  await flushPromises()
  await wrapper.get('textarea').setValue('Черновик первой задачи')
  await wrapper.get('#task-title-12').trigger('click')
  await editButton().trigger('click')
  await flushPromises()
  expect(wrapper.get<HTMLTextAreaElement>('textarea').element.value).toBe('')

  await wrapper.get('#task-title-11').trigger('click')
  await editButton().trigger('click')
  await flushPromises()
  expect(wrapper.get<HTMLTextAreaElement>('textarea').element.value).toBe('Черновик первой задачи')
})

it.each([true, false])('renders the server order after a move attempt (saved: %s)', async (saved) => {
  const moved = { ...second, position: 0 }
  const original = board([first, second])
  // A different writer transferred the first task before the unsuccessful save.
  const actual = saved ? board([moved, { ...first, position: 1 }]) : board([moved], [{ ...first, sectionId: 22 }])
  let resolveWrite!: (response: Response) => void
  const fetch = vi.fn(async (url: string, options?: RequestInit) => {
    if (url === '/api/projects') return Response.json([project])
    if (url === '/api/project-sections') return Response.json([])
    if (url === '/api/projects/42') return Response.json(project)
    if (url === '/api/projects/42/board') return Response.json(original)
    if (url === '/api/auth/csrf') return Response.json({ projects: 'project-token' })
    if (options?.method === 'PATCH') {
      return new Promise<Response>((resolve) => { resolveWrite = resolve })
    }
    throw new Error('Unexpected request to ' + url)
  })
  vi.stubGlobal('fetch', fetch)

  const wrapper = mount(BoardPage, { props: { projectId: '42', userId: 13 }, attachTo: document.body })
  const titles = (id: number) => wrapper.findAll(`[aria-labelledby="section-${id}"] article h4`).map((title) => title.text())
  await flushPromises()
  await wrapper.get('[aria-label="Действия задачи «Вторая задача»"]').trigger('click')
  const move = wrapper.get('[role="menuitem"]')
  expect(move.text()).toBe('Переместить')
  await move.trigger('click')
  const form = wrapper.get('form[aria-label="Перемещение задачи"]')
  await form.get('select[name="beforeTaskId"]').setValue('11')
  await form.trigger('submit')
  await flushPromises()
  expect(titles(21)).toEqual([first.name, second.name])
  expect(fetch).toHaveBeenCalledWith('/api/projects/42/tasks/12/placement', {
    method: 'PATCH',
    headers: { 'X-CSRF-Token': 'project-token', 'Content-Type': 'application/json' },
    body: JSON.stringify({ sectionId: 21, beforeTaskId: 11 }),
  })
  vi.stubGlobal('fetch', vi.fn(async (url: string) => {
    if (url === '/api/projects') return Response.json([project])
    if (url === '/api/project-sections') return Response.json([])
    if (url === '/api/projects/42') return Response.json(project)
    if (url === '/api/projects/42/board') return Response.json(actual)
    throw new Error('Unexpected request to ' + url)
  }))
  resolveWrite(saved ? Response.json(moved) : Response.json({ error: 'anchor_not_found' }, { status: 404 }))
  await flushPromises()

  expect(titles(21)).toEqual(saved ? [second.name, first.name] : [second.name])
  expect(titles(22)).toEqual(saved ? [] : [first.name])
  expect(wrapper.get(saved ? '[role="status"]' : '[role="alert"]').text()).toBe(saved
    ? 'Задача перемещена.'
    : 'Позиция уже недоступна. Выберите другую позицию.')
})

it('keeps a comment draft on send failure and renders the web, API and AI sources', async () => {
  const author = { id: 7, login: 'Автор задачи' }
  const createdAt = '2026-12-02T10:24:00+00:00'
  const comments = [
    { id: 1, author, createdAt, text: 'Из браузера', source: 'web' },
    { id: 2, author, createdAt, text: 'Проверка через API', source: 'api' },
    { id: 3, author, createdAt, text: 'Проверка агентом', source: 'ai' },
  ]
  const path = '/api/tasks/11/comments'
  let attempts = 0
  const fetch = vi.fn(async (url: string, options?: RequestInit) => {
    if (url === '/api/projects') return Response.json([project])
    if (url === '/api/project-sections') return Response.json([])
    if (url === '/api/projects/42') return Response.json(project)
    if (url === '/api/projects/42/board') return Response.json(board([first]))
    if (url === '/api/auth/csrf') return Response.json({ projects: 'project-token' })
    if (url === path && options?.method !== 'POST') return Response.json(comments)
    if (url === path && ++attempts === 1) return Response.json({ error: 'failure' }, { status: 500 })
    if (url === path) return Response.json({ id: 4, author, createdAt, text: 'Черновик ответа', source: 'web' }, { status: 201 })
    throw new Error('Unexpected request to ' + url)
  })
  vi.stubGlobal('fetch', fetch)

  const wrapper = mount(BoardPage, { props: { projectId: '42', userId: 7 }, attachTo: document.body })
  await flushPromises()
  await wrapper.get('#task-title-11').trigger('click')
  await wrapper.get('[role="tab"][aria-selected="false"]').trigger('click')
  await flushPromises()
  const rows = wrapper.findAll('ol li')
  expect(rows).toHaveLength(3)
  expect(rows[0].text()).not.toContain('API')
  expect(rows[0].text()).not.toContain('ИИ')
  expect(rows[1].get('.comment-source').text()).toBe('API')
  expect(rows[2].get('.comment-source').text()).toBe('ИИ')
  const field = wrapper.get<HTMLTextAreaElement>('textarea')
  await field.setValue('Черновик ответа')
  await wrapper.get('form[aria-label="Новый комментарий"]').trigger('submit')
  await flushPromises()
  expect(wrapper.get('[role="alert"]').text()).toContain('Не удалось отправить')
  expect(field.element.value).toBe('Черновик ответа')

  await wrapper.get('form[aria-label="Новый комментарий"]').trigger('submit')
  await flushPromises()
  expect(field.element.value).toBe('')
  expect(wrapper.findAll('ol li').at(-1)?.text()).toContain('Черновик ответа')
  expect(fetch).toHaveBeenLastCalledWith(path, {
    method: 'POST',
    headers: {
      'X-CSRF-Token': 'project-token', 'X-Stasis-Account-Id': '7', 'Content-Type': 'application/json',
    },
    body: JSON.stringify({ text: 'Черновик ответа' }),
  })
})

const timeline = (id: number, text: string) => ({
  id, text, author: { id: 7, login: 'Автор задачи' }, createdAt: '2026-12-02T10:24:00+00:00', source: 'web',
})

function mountDiscussion(debate: (url: string, options?: RequestInit) => Response | Promise<Response>) {
  vi.stubGlobal('fetch', vi.fn(async (url: string, options?: RequestInit) => {
    if (url === '/api/projects') return Response.json([project])
    if (url === '/api/project-sections') return Response.json([])
    if (url === '/api/projects/42') return Response.json(project)
    if (url === '/api/projects/42/board') return Response.json(board([first, second]))
    if (url === '/api/auth/csrf') return Response.json({ projects: 'project-token' })
    return debate(url, options)
  }))
  const wrapper = mount(BoardPage, { props: { projectId: '42', userId: 7 }, attachTo: document.body })
  const tab = (name: string) => wrapper.findAll('[role="tab"]').find(button => button.text() === name)!
  return {
    wrapper,
    openTask: (id: number) => wrapper.get('#task-title-' + id).trigger('click'),
    comments: () => tab('Комментарии').trigger('click'),
    description: () => tab('Описание').trigger('click'),
    field: () => wrapper.get<HTMLTextAreaElement>('textarea'),
    rows: () => wrapper.findAll('ol li .comment-body').map(row => row.text()),
    submit: () => wrapper.get('form[aria-label="Новый комментарий"] button[type="submit"]'),
  }
}

it('refreshes comments on tab reentry, keeps the draft after failure and clears a revoked timeline', async () => {
  let response = () => Response.json([timeline(1, 'Первая реплика')])
  const view = mountDiscussion(() => response())
  await flushPromises()
  await view.openTask(first.id)
  await view.comments()
  await flushPromises()
  expect(view.rows()).toEqual(['Первая реплика'])
  await view.field().setValue('Черновик')

  await view.description()
  response = () => Response.json([timeline(1, 'Первая реплика'), timeline(2, 'Новая реплика из CLI')])
  await view.comments()
  await flushPromises()
  expect(view.rows()).toEqual(['Первая реплика', 'Новая реплика из CLI'])
  expect(view.field().element.value).toBe('Черновик')

  await view.description()
  response = () => Response.json({}, { status: 503 })
  await view.comments()
  await flushPromises()
  expect(view.rows()).toEqual([])
  expect(view.wrapper.get('[role="alert"]').text()).toBe('Не удалось загрузить комментарии.')
  expect(view.field().element.value).toBe('Черновик')
  expect(view.submit().attributes('disabled')).toBeDefined()

  response = () => Response.json([timeline(2, 'Новая реплика из CLI')])
  await view.wrapper.findAll('button').find(button => button.text() === 'Повторить')!.trigger('click')
  await flushPromises()
  expect(view.rows()).toEqual(['Новая реплика из CLI'])
  expect(view.field().element.value).toBe('Черновик')

  await view.description()
  response = () => Response.json({}, { status: 404 })
  await view.comments()
  await flushPromises()
  expect(view.rows()).toEqual([])
  expect(view.wrapper.get('[role="alert"]').text()).toBe('Обсуждение недоступно.')
  expect(view.submit().attributes('disabled')).toBeDefined()
})

it('refreshes after a pending send and renders each comment once', async () => {
  let finishSend!: (response: Response) => void
  let reads = 0
  const view = mountDiscussion((_, options) => {
    if (options?.method === 'POST') return new Promise(resolve => { finishSend = resolve })
    return Response.json(++reads === 1 ? [timeline(1, 'Первая реплика')]
      : [timeline(1, 'Первая реплика'), timeline(2, 'Внешняя реплика'), timeline(3, 'Ответ')])
  })
  await flushPromises()
  await view.openTask(first.id)
  await view.comments()
  await flushPromises()
  await view.field().setValue('Ответ')
  await view.wrapper.get('form[aria-label="Новый комментарий"]').trigger('submit')
  await flushPromises()
  await view.description()
  await view.comments()
  await flushPromises()
  expect(reads).toBe(1)
  expect(view.rows()).toEqual([])
  finishSend(Response.json(timeline(3, 'Ответ'), { status: 201 }))
  await flushPromises()
  expect(reads).toBe(2)
  expect(view.rows()).toEqual(['Первая реплика', 'Внешняя реплика', 'Ответ'])
  expect(view.field().element.value).toBe('')
})

it('ignores a late response from a hidden tab or another task', async () => {
  const reads: { url: string; signal?: AbortSignal | null; resolve: (response: Response) => void }[] = []
  const view = mountDiscussion((url, options) => new Promise(resolve => {
    reads.push({ url, signal: options?.signal, resolve })
  }))
  await flushPromises()
  await view.openTask(first.id)
  await view.comments()
  await flushPromises()
  await view.description()
  await view.comments()
  await flushPromises()
  expect(reads[0].signal?.aborted).toBe(true)
  reads[1].resolve(Response.json([timeline(2, 'Новый результат')]))
  await flushPromises()
  reads[0].resolve(Response.json([timeline(1, 'Старый результат')]))
  await flushPromises()
  expect(view.rows()).toEqual(['Новый результат'])

  await view.field().setValue('Черновик первой задачи')
  await view.description()
  await view.comments()
  await flushPromises()
  await view.openTask(second.id)
  await view.comments()
  await flushPromises()
  expect(reads[2].signal?.aborted).toBe(true)
  expect(reads[3].url).toBe('/api/tasks/' + second.id + '/comments')
  reads[3].resolve(Response.json([timeline(3, 'Вторая задача')]))
  reads[2].resolve(Response.json([timeline(4, 'Первая задача')]))
  await flushPromises()
  expect(view.rows()).toEqual(['Вторая задача'])
  expect(view.field().element.value).toBe('')
})
