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
