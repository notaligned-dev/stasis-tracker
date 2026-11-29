// @vitest-environment happy-dom

import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { afterEach, expect, it, vi } from 'vitest'
import App from './App.vue'

enableAutoUnmount(afterEach)

afterEach(() => {
  vi.unstubAllGlobals()
  window.history.replaceState({}, '', '/')
})

it('shows a clear error when the credentials are rejected', async () => {
  const fetch = vi.fn()
    .mockResolvedValueOnce(Response.json({ error: 'unauthenticated' }, { status: 401 }))
    .mockResolvedValueOnce(Response.json({ login: 'login-token', logout: 'logout-token' }))
    .mockResolvedValueOnce(Response.json({ error: 'invalid_credentials' }, { status: 401 }))
  vi.stubGlobal('fetch', fetch)

  const wrapper = mount(App)
  await flushPromises()
  await wrapper.get('input[autocomplete="username"]').setValue('operator')
  await wrapper.get('input[autocomplete="current-password"]').setValue('incorrect-password')
  await wrapper.get('form').trigger('submit')
  await flushPromises()

  expect(wrapper.get('[role="alert"]').text()).toBe('Неверный логин или пароль.')
  expect(wrapper.find('form').exists()).toBe(true)
  expect((wrapper.get('input[type="password"]').element as HTMLInputElement).value).toBe('')
  expect(fetch.mock.calls.map(([url]) => url)).toEqual([
    '/api/auth/me',
    '/api/auth/csrf',
    '/api/auth/login',
  ])
})

const account = { id: 7, login: 'operator' }
const project = { id: 42, name: 'Локальный проект', description: 'Исходное описание', ownerId: account.id }

it('shows an empty project list and adds a project through the session', async () => {
  const fetch = vi.fn()
    .mockResolvedValueOnce(Response.json(account))
    .mockResolvedValueOnce(Response.json([]))
    .mockResolvedValueOnce(Response.json({ projects: 'project-token' }))
    .mockResolvedValueOnce(Response.json(project, { status: 201 }))
  vi.stubGlobal('fetch', fetch)

  const wrapper = mount(App)
  await flushPromises()
  expect(wrapper.text()).toContain('У вас пока нет проектов.')
  await wrapper.get('input[name="name"]').setValue(project.name)
  await wrapper.get('textarea[name="description"]').setValue(project.description)
  await wrapper.get('form').trigger('submit')
  await flushPromises()

  expect(wrapper.get('a[href="/projects/42"]').text()).toBe(project.name)
  expect(wrapper.text()).not.toContain('У вас пока нет проектов.')
  expect(fetch.mock.calls[3]).toEqual([
    '/api/projects',
    {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': 'project-token' },
      body: JSON.stringify({ name: project.name, description: project.description }),
    },
  ])
})

it.each([project.name, '\u00a0Локальный проект\u00a0'])('saves only the description of "%s"', async (name) => {
  window.history.replaceState({}, '', '/projects/42')
  const original = { ...project, name }
  const updated = { ...original, description: 'Изменено в веб-интерфейсе' }
  const fetch = vi.fn()
    .mockResolvedValueOnce(Response.json(account))
    .mockResolvedValueOnce(Response.json(original))
    .mockResolvedValueOnce(Response.json({ projects: 'project-token' }))
    .mockResolvedValueOnce(Response.json(updated))
  vi.stubGlobal('fetch', fetch)

  const wrapper = mount(App)
  await flushPromises()
  const nameInput = wrapper.get<HTMLInputElement>('input[name="name"]')
  const saveButton = wrapper.get<HTMLButtonElement>('button[type="submit"]')
  expect(nameInput.element.value).toBe(original.name)
  const description = wrapper.get<HTMLTextAreaElement>('textarea[name="description"]')
  expect(description.element.value).toBe(project.description)
  await description.setValue(updated.description)
  await wrapper.get('form').trigger('submit')
  await flushPromises()

  expect(wrapper.text()).toContain('Изменения сохранены.')
  expect(fetch.mock.calls[1]).toEqual(['/api/projects/42'])
  expect(fetch.mock.calls[3]).toEqual([
    '/api/projects/42',
    {
      method: 'PATCH',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': 'project-token' },
      body: JSON.stringify({ description: updated.description }),
    },
  ])
  expect(nameInput.element.value).toBe(original.name)
  expect(saveButton.element.disabled).toBe(true)
})

it('sends a new name when the user renames a project', async () => {
  window.history.replaceState({}, '', '/projects/42')
  const original = { ...project, name: '\u00a0Локальный проект\u00a0' }
  const renamed = { ...original, name: 'Локальный проект' }
  const fetch = vi.fn()
    .mockResolvedValueOnce(Response.json(account))
    .mockResolvedValueOnce(Response.json(original))
    .mockResolvedValueOnce(Response.json({ projects: 'project-token' }))
    .mockResolvedValueOnce(Response.json(renamed))
  vi.stubGlobal('fetch', fetch)

  const wrapper = mount(App)
  await flushPromises()
  await wrapper.get('input[name="name"]').setValue('  Локальный проект  ')
  await wrapper.get('form').trigger('submit')
  await flushPromises()

  expect(fetch.mock.calls[3][1].method).toBe('PATCH')
  expect(JSON.parse(fetch.mock.calls[3][1].body)).toEqual({ name: renamed.name })
  expect(wrapper.get('h2').text()).toBe(renamed.name)
})

it('shows the same unavailable project screen for a missing or private project', async () => {
  window.history.replaceState({}, '', '/projects/42')
  const fetch = vi.fn()
    .mockResolvedValueOnce(Response.json(account))
    .mockResolvedValueOnce(Response.json({ error: 'project_not_found' }, { status: 404 }))
  vi.stubGlobal('fetch', fetch)

  const wrapper = mount(App)
  await flushPromises()
  expect(wrapper.get('[role="alert"]').text()).toBe('Проект недоступен.')
  expect(wrapper.find('form').exists()).toBe(false)
  expect(wrapper.find('a[href="/"]').exists()).toBe(true)
})

it('clears private data when a page is restored after the session ends', async () => {
  window.history.replaceState({}, '', '/projects/42')
  const fetch = vi.fn()
    .mockResolvedValueOnce(Response.json(account))
    .mockResolvedValueOnce(Response.json(project))
    .mockResolvedValueOnce(Response.json({ error: 'unauthenticated' }, { status: 401 }))
  vi.stubGlobal('fetch', fetch)

  const wrapper = mount(App)
  await flushPromises()
  expect(wrapper.get('h2').text()).toBe(project.name)
  window.dispatchEvent(Object.assign(new Event('pageshow'), { persisted: true }))
  await flushPromises()

  expect(wrapper.find('h2').exists()).toBe(false)
  expect(wrapper.find('textarea').exists()).toBe(false)
  expect(wrapper.find('input[autocomplete="username"]').exists()).toBe(true)
})
