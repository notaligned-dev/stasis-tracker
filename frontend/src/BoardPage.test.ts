// @vitest-environment happy-dom

import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { afterEach, expect, it, vi } from 'vitest'
import BoardPage from './BoardPage.vue'
import type { BoardTask } from './projectApi'

enableAutoUnmount(afterEach)
afterEach(() => {
  vi.unstubAllGlobals()
  localStorage.clear()
  window.history.replaceState(null, '')
})

const project = { id: 42, ownerId: 7, name: 'Проект', description: '' }
const first = { id: 11, sectionId: 21, position: 0, name: 'Первая задача', description: '' }
const second = { id: 12, sectionId: 21, position: 1, name: 'Вторая задача', description: '' }

function board(source: BoardTask[], target: BoardTask[] = []) {
  const withFields = (tasks: BoardTask[]) => tasks.map(task => ({
    fields: [{ key: 'deadline', name: 'Срок', type: 'date', value: null }],
    ...task,
  }))
  return { projectId: project.id, sections: [
    { id: 21, name: 'К работе', tasks: withFields(source) },
    { id: 22, name: 'В работе', tasks: withFields(target) },
  ] }
}

it('uses each view’s saved field order and distinguishes hiding everything from the default', async () => {
  const task: BoardTask = { ...first, fields: [
    { key: 'deadline', name: 'Срок', type: 'date', value: '2028-02-29' },
    { key: 'field_1', name: 'Ревьюер', type: 'text', value: 'Анна Волкова' },
    { key: 'field_2', name: 'Дата прогона', type: 'date', value: null },
    { key: 'field_9', name: 'Поле другого проекта', type: 'text', value: 'Общее значение' },
  ] }
  vi.stubGlobal('fetch', vi.fn(async (url: string) => {
    if (url === '/api/projects') return Response.json([project])
    if (url === '/api/project-sections') return Response.json([])
    if (url === '/api/projects/42') return Response.json(project)
    if (url === '/api/projects/42/board?include=fields') return Response.json({
      ...board([task]),
      fieldDisplay: {
        definitions: task.fields!.slice(0, 3).map(({ key, name, type }) => ({ key, name, type })),
        views: { board: ['field_2', 'field_1', 'deadline'], list: [] },
      },
    })
    throw new Error('Unexpected request to ' + url)
  }))
  const wrapper = mount(BoardPage, { props: { projectId: '42', userId: 7 } })
  await flushPromises()

  const card = wrapper.get('.task-card')
  expect(card.findAll('dt').map(field => field.text())).toEqual(['Ревьюер', 'Срок'])
  expect(card.text()).toContain('29.02.2028')
  expect(card.text()).not.toContain('Общее значение')

  await wrapper.get('button[aria-controls="project-task-list"]').trigger('click')
  const list = wrapper.get('#project-task-list')
  expect(list.findAll('dt')).toHaveLength(0)
  expect(list.text()).not.toContain('29.02.2028')
  expect(list.text()).not.toContain('Ревьюер')
  expect(list.text()).toContain(first.name)
})

it('lists the same tasks by numeric ID without rereading or reordering the board', async () => {
  const task10 = { ...first, id: 10, key: 'ST-10' }
  const task2 = { ...second, id: 2, key: 'ST-2' }
  const task7 = { ...second, id: 7, name: 'Задача без ключа', sectionId: 22 }
  const fetch = vi.fn(async (url: string) => {
    if (url === '/api/projects') return Response.json([project])
    if (url === '/api/project-sections') return Response.json([])
    if (url === '/api/projects/42') return Response.json(project)
    if (url === '/api/projects/42/board?include=fields') return Response.json(board([task10, task2], [task7]))
    throw new Error('Unexpected request to ' + url)
  })
  vi.stubGlobal('fetch', fetch)
  const wrapper = mount(BoardPage, { props: { projectId: '42', userId: 7 } })
  await flushPromises()
  fetch.mockClear()

  await wrapper.get('button[aria-controls="project-task-list"]').trigger('click')
  const list = wrapper.get('#project-task-list')
  expect(list.findAll('.task-list-key').map((cell) => cell.text())).toEqual(['ST-2', 'ID 7', 'ST-10'])
  expect(list.findAll('.task-list-section').map((cell) => cell.text())).toEqual(['К работе', 'В работе', 'К работе'])
  await wrapper.get('button[aria-controls="project-kanban"]').trigger('click')
  expect(wrapper.findAll('#project-kanban .task-id').map((key) => key.text())).toEqual(['ST-10', 'ST-2', 'ID 7'])
  expect(fetch).not.toHaveBeenCalled()
})

it('restores the ordinary layout for the same history entry, project and account', async () => {
  const other = { ...project, id: 43 }
  vi.stubGlobal('fetch', vi.fn(async (url: string) => {
    if (url === '/api/projects') return Response.json([project, other])
    if (url === '/api/project-sections') return Response.json([])
    if (url === '/api/projects/42') return Response.json(project)
    if (url === '/api/projects/43') return Response.json(other)
    if (url.endsWith('/board?include=fields')) return Response.json(board([first]))
    throw new Error('Unexpected request to ' + url)
  }))
  const mountBoard = async (projectId: string, userId: number) => {
    const wrapper = mount(BoardPage, { props: { projectId, userId } })
    await flushPromises()
    return wrapper
  }
  const listButton = 'button[aria-controls="project-task-list"]'
  const initial = await mountBoard('42', 7)
  await initial.get(listButton).trigger('click')
  initial.unmount()

  const restored = await mountBoard('42', 7)
  expect(restored.get(listButton).attributes('aria-pressed')).toBe('true')
  for (const [projectId, userId] of [['43', 7], ['42', 13]] as const) {
    const isolated = await mountBoard(projectId, userId)
    expect(isolated.get(listButton).attributes('aria-pressed')).toBe('false')
  }
  window.history.pushState(null, '')
  const freshEntry = await mountBoard('42', 7)
  expect(freshEntry.get(listButton).attributes('aria-pressed')).toBe('false')
})

it('keeps task and column drafts while switching views and restores focus in the current view', async () => {
  vi.stubGlobal('fetch', vi.fn(async (url: string) => {
    if (url === '/api/auth/me') return Response.json({ id: 7 })
    if (url === '/api/projects') return Response.json([project])
    if (url === '/api/project-sections') return Response.json([])
    if (url === '/api/projects/42') return Response.json(project)
    if (url === '/api/projects/42/board?include=fields') return Response.json(board([first]))
    if (url === '/api/projects/42/tasks/11') return Response.json(first)
    throw new Error('Unexpected request to ' + url)
  }))
  const wrapper = mount(BoardPage, { props: { projectId: '42', userId: 7 }, attachTo: document.body })
  await flushPromises()
  await wrapper.get('#add-section').trigger('click')
  const columnName = wrapper.get<HTMLInputElement>('.new-section input')
  await columnName.setValue('Черновик колонки')
  const showList = wrapper.get<HTMLButtonElement>('button[aria-controls="project-task-list"]')
  const showBoard = wrapper.get('button[aria-controls="project-kanban"]')

  showList.element.focus()
  await showList.trigger('click')
  expect(document.activeElement).toBe(showList.element)
  await showList.trigger('keydown', { key: 'Escape' })
  await wrapper.get('#project-task-list .task-list-title').trigger('click')
  await wrapper.get('.task-edit-button').trigger('click')
  await flushPromises()
  await wrapper.get('#task-panel input').setValue('Черновик задачи')

  await showBoard.trigger('click')
  expect(wrapper.get<HTMLInputElement>('#task-panel input').element.value).toBe('Черновик задачи')
  expect(columnName.element.value).toBe('Черновик колонки')
  await wrapper.get('#task-panel button[aria-label="Закрыть"]').trigger('click')
  await flushPromises()
  expect(document.activeElement?.id).toBe('task-title-11')
})

it('explains an empty project in list view', async () => {
  vi.stubGlobal('fetch', vi.fn(async (url: string) => {
    if (url === '/api/projects') return Response.json([project])
    if (url === '/api/project-sections') return Response.json([])
    if (url === '/api/projects/42') return Response.json(project)
    if (url === '/api/projects/42/board?include=fields') return Response.json(board([]))
    throw new Error('Unexpected request to ' + url)
  }))
  const wrapper = mount(BoardPage, { props: { projectId: '42', userId: 7 } })
  await flushPromises()
  await wrapper.get('button[aria-controls="project-task-list"]').trigger('click')
  expect(wrapper.get('#project-task-list').text()).toContain('В проекте пока нет задач.')
})

it('keeps unsaved text per task when the user switches cards in the open pane', async () => {
  vi.stubGlobal('fetch', vi.fn(async (url: string) => {
    if (url === '/api/auth/me') return Response.json({ id: 7 })
    if (url === '/api/projects') return Response.json([project])
    if (url === '/api/project-sections') return Response.json([])
    if (url === '/api/projects/42') return Response.json(project)
    if (url === '/api/projects/42/board?include=fields') return Response.json(board([first, second]))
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

it.each([
  ['creates a task', '#add-task-21', 'Новая задача', 'POST', '/tasks'],
  ['creates a column', '#add-section', 'Новая колонка', 'POST', '/sections'],
  ['renames a column', '#rename-section-21', 'Переименование колонки', 'PATCH', '/sections/21'],
  ['moves a task', 'Переместить', 'Перемещение задачи', 'PATCH', '/tasks/11/placement'],
  ['places a task', 'Добавить в другой проект', 'Добавление задачи в другой проект', 'POST', '/tasks/11/placements'],
  ['drags a task', null, null, 'PATCH', '/tasks/11/placement'],
])('keeps the original account when the user %s', async (_, trigger, formName, method, path) => {
  const target = { ...project, id: 43 }
  const writePath = '/api/projects/42' + path
  const fetch = vi.fn(async (url: string, options?: RequestInit) => {
    if (url === writePath && options?.method === method) {
      return Response.json({ error: 'session_changed' }, { status: 409 })
    }
    if (url === '/api/auth/csrf') return Response.json({ projects: 'current-session-token' })
    if (url === '/api/projects') return Response.json([project, target])
    if (url === '/api/project-sections') return Response.json([])
    if (url === '/api/projects/42') return Response.json(project)
    if (url.endsWith('/board?include=fields')) return Response.json(board([first]))
    throw new Error('Unexpected request to ' + url)
  })
  vi.stubGlobal('fetch', fetch)
  const wrapper = mount(BoardPage, { props: { projectId: '42', userId: 7 }, attachTo: document.body })
  await flushPromises()

  if (trigger === null) {
    const dataTransfer = new DataTransfer()
    await wrapper.get('.task-card').trigger('dragstart', { dataTransfer })
    await wrapper.get('[aria-labelledby="section-22"]').trigger('drop', { dataTransfer })
  } else {
    if (trigger.startsWith('#')) {
      await wrapper.get(trigger).trigger('click')
    } else {
      await wrapper.get('#task-actions-11').trigger('click')
      await wrapper.findAll('[role="menuitem"]').find(item => item.text().includes(trigger))!.trigger('click')
      await flushPromises()
    }
    const form = wrapper.get(`form[aria-label="${formName}"]`)
    if (path.endsWith('/placements')) {
      await form.findAll('select')[0].setValue('43')
      await flushPromises()
      await form.findAll('select')[1].setValue('22')
    } else if (path.endsWith('/placement')) {
      await form.get('select[name="sectionId"]').setValue('22')
    } else {
      await form.get('input').setValue('Устаревший черновик')
    }
    await form.trigger('submit')
  }
  await flushPromises()

  expect(fetch).toHaveBeenCalledWith(writePath, expect.objectContaining({
    method,
    headers: expect.objectContaining({
      'X-CSRF-Token': 'current-session-token',
      'X-Stasis-Account-Id': '7',
    }),
  }))
  expect(wrapper.emitted('session-changed')).toHaveLength(1)
  expect(wrapper.emitted('unauthenticated')).toBeUndefined()
  expect(wrapper.get('[aria-labelledby="section-21"] article').text()).toContain(first.name)
  expect(wrapper.find('[aria-labelledby="section-22"] article').exists()).toBe(false)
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
    if (url === '/api/projects/42/board?include=fields') return Response.json(original)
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
    headers: { 'X-CSRF-Token': 'project-token', 'X-Stasis-Account-Id': '13', 'Content-Type': 'application/json' },
    body: JSON.stringify({ sectionId: 21, beforeTaskId: 11 }),
  })
  vi.stubGlobal('fetch', vi.fn(async (url: string) => {
    if (url === '/api/projects') return Response.json([project])
    if (url === '/api/project-sections') return Response.json([])
    if (url === '/api/projects/42') return Response.json(project)
    if (url === '/api/projects/42/board?include=fields') return Response.json(actual)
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
    if (url === '/api/projects/42/board?include=fields') return Response.json(board([first]))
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
  await wrapper.get('[data-task-tab="comments"]').trigger('click')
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
    if (url === '/api/projects/42/board?include=fields') return Response.json(board([first, second]))
    if (url === '/api/auth/csrf') return Response.json({ projects: 'project-token' })
    const task = [first, second].find(item => url === '/api/tasks/' + item.id)
    if (task) return Response.json({ ...task, placements: [{ projectId: 42 }] })
    if (/^\/api\/tasks\/\d+\/relations$/.test(url)) return Response.json([])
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


it('opens an internal subtask without leaving the board and restores focus on return', async () => {
  const parent = {
    ...first,
    placements: [{ projectId: 42, projectName: project.name, sectionId: 21, sectionName: 'К работе', position: 0 }],
  }
  const child = { id: 33, name: 'Проверить отправку', description: 'Проверить ошибку.', placements: [], parent }
  vi.stubGlobal('fetch', vi.fn(async (url: string) => {
    if (url === '/api/projects') return Response.json([project])
    if (url === '/api/project-sections') return Response.json([])
    if (url === '/api/projects/42') return Response.json(project)
    if (url === '/api/projects/42/board?include=fields') return Response.json(board([first]))
    if (url === '/api/tasks/11') return Response.json({ ...parent, subtasks: [child] })
    if (url === '/api/tasks/33') return Response.json(child)
    if (/^\/api\/tasks\/(11|33)\/relations$/.test(url)) return Response.json([])
    if (url === '/api/tasks/33/fields') return Response.json([{ key: 'deadline', name: 'Срок', type: 'date', value: null }])
    throw new Error('Unexpected request to ' + url)
  }))
  const wrapper = mount(BoardPage, { props: { projectId: '42', userId: 7 }, attachTo: document.body })
  await flushPromises()
  await wrapper.get('#task-title-11').trigger('click')
  await flushPromises()
  const subtask = () => wrapper.get('#subtask-33')
  expect(subtask().attributes('href')).toBe('/tasks/33')
  await subtask().trigger('click')
  await flushPromises()
  expect(wrapper.get('#task-panel h3').text()).toBe(child.name)
  await wrapper.get('#task-panel .parent-link').trigger('click')
  await flushPromises()
  expect(wrapper.get('#task-panel h3').text()).toBe(parent.name)
  expect(document.activeElement).toBe(subtask().element)
})

function historyEdit(name: string) {
  return {
    operation: 'updated',
    author: { id: 7, login: 'Автор задачи' },
    createdAt: '2026-12-02T10:24:00.123456+00:00',
    project: null,
    oldValues: { name: 'Прежнее название' },
    newValues: { name },
  }
}

it('opens history with the keyboard and ignores late history after a task switch', async () => {
  const calls: { url: string; signal?: AbortSignal | null; resolve: (response: Response) => void }[] = []
  const view = mountDiscussion((url, options) => new Promise(resolve => {
    calls.push({ url, signal: options?.signal, resolve })
  }))
  const historyTab = () => view.wrapper.get('[role="tab"][data-task-tab="history"]')
  await flushPromises()
  await view.openTask(first.id)
  await view.wrapper.get('[role="tab"][aria-selected="true"]').trigger('keydown', { key: 'End' })
  await flushPromises()
  expect(historyTab().attributes('aria-selected')).toBe('true')
  expect(historyTab().element).toBe(document.activeElement)
  expect(calls[0].url).toBe('/api/tasks/' + first.id + '/history')

  await view.openTask(second.id)
  await historyTab().trigger('click')
  await flushPromises()
  expect(calls[0].signal?.aborted).toBe(true)
  expect(calls[1].url).toBe('/api/tasks/' + second.id + '/history')
  calls[1].resolve(Response.json({ events: [historyEdit('Запись второй задачи')], nextCursor: null }))
  calls[0].resolve(Response.json({ events: [historyEdit('Устаревшая запись')], nextCursor: null }))
  await flushPromises()
  expect(view.wrapper.text()).toContain('Запись второй задачи')
  expect(view.wrapper.text()).not.toContain('Устаревшая запись')
})

it('preserves visible history while retrying the next page, then reloads on tab reentry', async () => {
  let firstReads = 0
  let nextReads = 0
  const path = '/api/tasks/' + first.id + '/history'
  const view = mountDiscussion((url) => {
    if (url === path) {
      return ++firstReads === 1 ? Response.json({ events: [historyEdit('Последняя правка')], nextCursor: 'next/page' })
        : Response.json({ events: [], nextCursor: null })
    }
    expect(url).toBe(path + '?cursor=next%2Fpage')
    return ++nextReads === 1 ? Response.json({}, { status: 503 })
      : Response.json({ events: [historyEdit('Более ранняя правка')], nextCursor: null })
  })
  const history = () => view.wrapper.get('[data-task-tab="history"]').trigger('click')
  const rows = () => view.wrapper.findAll('.history-event')
  await flushPromises()
  await view.openTask(first.id)
  await history()
  await flushPromises()
  await view.wrapper.get('.history-more').trigger('click')
  await flushPromises()
  expect(rows()).toHaveLength(1)
  expect(view.wrapper.get('[role="alert"]').text()).toContain('более ранние события')
  await view.wrapper.get('.history-more').trigger('click')
  await flushPromises()
  expect(rows()).toHaveLength(2)
  expect(rows()[0].text()).toContain('Последняя правка')
  expect(rows()[1].text()).toContain('Более ранняя правка')
  expect(rows()[1].element).toBe(document.activeElement)
  expect(view.wrapper.find('.history-more').exists()).toBe(false)
  await view.description()
  await history()
  await flushPromises()
  expect(rows()).toHaveLength(0)
  expect(view.wrapper.text()).toContain('Изменений пока нет')
})
