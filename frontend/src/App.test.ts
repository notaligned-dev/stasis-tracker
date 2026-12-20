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
const owner = { ...account, role: 'owner' }
const member = { id: 13, login: 'teammate', role: 'member' }

it('shows an empty project list and adds a project through the session', async () => {
  const fetch = vi.fn()
    .mockResolvedValueOnce(Response.json(account))
    .mockResolvedValueOnce(Response.json([]))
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
  expect(fetch.mock.calls[4]).toEqual([
    '/api/projects',
    {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': 'project-token', 'X-Stasis-Account-Id': String(account.id) },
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
    .mockResolvedValueOnce(Response.json([owner]))
    .mockResolvedValueOnce(Response.json([]))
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
  expect(fetch.mock.calls[5]).toEqual([
    '/api/projects/42',
    {
      method: 'PATCH',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': 'project-token', 'X-Stasis-Account-Id': String(account.id) },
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
    .mockResolvedValueOnce(Response.json([owner]))
    .mockResolvedValueOnce(Response.json([]))
    .mockResolvedValueOnce(Response.json({ projects: 'project-token' }))
    .mockResolvedValueOnce(Response.json(renamed))
  vi.stubGlobal('fetch', fetch)

  const wrapper = mount(App)
  await flushPromises()
  await wrapper.get('input[name="name"]').setValue('  Локальный проект  ')
  await wrapper.get('form').trigger('submit')
  await flushPromises()

  expect(fetch.mock.calls[5][1].method).toBe('PATCH')
  expect(JSON.parse(fetch.mock.calls[5][1].body)).toEqual({ name: renamed.name })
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

it.each(['POST', 'PATCH', 'DELETE'])('refreshes the account after a stale project section write (%s)', async (method) => {
  const sectionsPath = '/api/project-sections'
  const section = { id: 21, name: 'Раздел прежней сессии', ownerId: account.id }
  const writePath = method === 'POST' ? sectionsPath : sectionsPath + '/' + section.id
  let sessionChanged = false
  const fetch = vi.fn(async (path: string, options?: RequestInit) => {
    if (path === writePath && options?.method === method) {
      sessionChanged = true
      return Response.json({ error: 'session_changed' }, { status: 409 })
    }
    if (path === '/api/auth/csrf') return Response.json({ projects: 'current-session-token' })
    if (path === '/api/auth/me') return Response.json(sessionChanged ? member : account)
    if (path === sectionsPath) return Response.json(sessionChanged ? [] : [section])
    if (path === '/api/projects') return Response.json([])
    throw new Error('Unexpected request to ' + path)
  })
  vi.stubGlobal('fetch', fetch)
  const wrapper = mount(App)
  await flushPromises()

  if (method === 'POST') {
    const form = wrapper.get('form[aria-labelledby="project-section-form-title"]')
    await form.get('input').setValue('Новый раздел')
    await form.trigger('submit')
  } else {
    const action = method === 'PATCH' ? 'Переименовать…' : 'Удалить…'
    await wrapper.findAll('.section-actions button').find(button => button.text() === action)!.trigger('click')
    const form = wrapper.get('dialog form')
    if (method === 'PATCH') await form.get('input').setValue('Новое имя')
    await form.trigger('submit')
  }
  await flushPromises()

  expect(fetch).toHaveBeenCalledWith(writePath, expect.objectContaining({
    method,
    headers: expect.objectContaining({
      'X-CSRF-Token': 'current-session-token',
      'X-Stasis-Account-Id': String(account.id),
    }),
  }))
  expect(wrapper.text()).toContain(member.login)
  expect(wrapper.text()).not.toContain(section.name)
  expect(wrapper.find('dialog').exists()).toBe(false)
})

it.each(['POST', 'DELETE'])('refreshes the account after a stale membership write (%s)', async (method) => {
  window.history.replaceState({}, '', '/projects/42')
  const rosterPath = '/api/projects/42/members'
  const writePath = method === 'POST' ? rosterPath : rosterPath + '/' + member.id
  const fetch = vi.fn()
    .mockResolvedValueOnce(Response.json(account))
    .mockResolvedValueOnce(Response.json(project))
    .mockResolvedValueOnce(Response.json([owner, member]))
    .mockResolvedValueOnce(Response.json([]))
    .mockResolvedValueOnce(Response.json({ projects: 'current-session-token' }))
    .mockResolvedValueOnce(Response.json({ error: 'session_changed' }, { status: 409 }))
    .mockResolvedValueOnce(Response.json(member))
    .mockResolvedValueOnce(Response.json(project))
    .mockResolvedValueOnce(Response.json([owner, member]))
  vi.stubGlobal('fetch', fetch)

  const wrapper = mount(App)
  await flushPromises()
  if (method === 'POST') {
    await wrapper.get('input[name="member-login"]').setValue('new-teammate')
    await wrapper.get('.member-form').trigger('submit')
  } else {
    await wrapper.get('[aria-label="Удалить ' + member.login + '"]').trigger('click')
  }
  await flushPromises()

  expect(fetch).toHaveBeenCalledWith(writePath, expect.objectContaining({
    method,
    headers: expect.objectContaining({
      'X-CSRF-Token': 'current-session-token',
      'X-Stasis-Account-Id': String(account.id),
    }),
  }))
  expect(wrapper.get('.account-login').text()).toBe(member.login)
  expect(wrapper.get('.member-list').text()).toContain(member.login)
  expect(wrapper.find('.member-form').exists()).toBe(false)
})

it('clears private data when a page is restored after the session ends', async () => {
  window.history.replaceState({}, '', '/projects/42')
  const fetch = vi.fn()
    .mockResolvedValueOnce(Response.json(account))
    .mockResolvedValueOnce(Response.json(project))
    .mockResolvedValueOnce(Response.json([owner]))
    .mockResolvedValueOnce(Response.json([]))
    .mockResolvedValueOnce(Response.json({ error: 'unauthenticated' }, { status: 401 }))
  vi.stubGlobal('fetch', fetch)

  const wrapper = mount(App)
  await flushPromises()
  expect(wrapper.get('h2').text()).toBe(project.name)
  window.dispatchEvent(Object.assign(new Event('pageshow'), { persisted: true }))
  await flushPromises()

  expect(wrapper.find('.projects').exists()).toBe(false)
  expect(wrapper.get('h2').text()).toBe('Вход')
  expect(wrapper.find('textarea').exists()).toBe(false)
  expect(wrapper.find('input[autocomplete="username"]').exists()).toBe(true)
})

it('hides the old account view during a focus check even without a storage event', async () => {
  window.history.replaceState({}, '', '/projects/42')
  let resolveSession!: (response: Response) => void
  const fetch = vi.fn()
    .mockResolvedValueOnce(Response.json(account))
    .mockResolvedValueOnce(Response.json(project))
    .mockResolvedValueOnce(Response.json([owner, member]))
    .mockResolvedValueOnce(Response.json([]))
    .mockImplementationOnce(() => new Promise<Response>((resolve) => { resolveSession = resolve }))
    .mockResolvedValueOnce(Response.json(project))
    .mockResolvedValueOnce(Response.json([owner, member]))
  vi.stubGlobal('fetch', fetch)

  const wrapper = mount(App, { attachTo: document.body })
  await flushPromises()
  expect(wrapper.get('textarea').isVisible()).toBe(true)
  window.dispatchEvent(new Event('focus'))
  await flushPromises()
  expect(wrapper.get('.session-content').isVisible()).toBe(false)
  expect(wrapper.find('.account-login').exists()).toBe(false)
  resolveSession(Response.json(member))
  await flushPromises()
  expect(wrapper.get('.account-login').text()).toBe(member.login)
  expect(wrapper.find('textarea').exists()).toBe(false)
})

it('shows project details and roster to a member with no edit controls', async () => {
  window.history.replaceState({}, '', '/projects/42')
  const fetch = vi.fn()
    .mockResolvedValueOnce(Response.json(member))
    .mockResolvedValueOnce(Response.json(project))
    .mockResolvedValueOnce(Response.json([owner, member]))
  vi.stubGlobal('fetch', fetch)

  const wrapper = mount(App)
  await flushPromises()
  expect(wrapper.get('h2').text()).toBe(project.name)
  expect(wrapper.text()).toContain(project.description)
  expect(wrapper.text()).toContain('operator — владелец')
  expect(wrapper.text()).toContain('teammate — участник')
  expect(wrapper.find('form').exists()).toBe(false)
  expect(wrapper.find('button[aria-label="Удалить teammate"]').exists()).toBe(false)
})

it('lets the owner add and remove a member with session CSRF', async () => {
  window.history.replaceState({}, '', '/projects/42')
  const fetch = vi.fn()
    .mockResolvedValueOnce(Response.json(account))
    .mockResolvedValueOnce(Response.json(project))
    .mockResolvedValueOnce(Response.json([owner]))
    .mockResolvedValueOnce(Response.json([]))
    .mockResolvedValueOnce(Response.json({ projects: 'project-token' }))
    .mockResolvedValueOnce(Response.json(member))
    .mockResolvedValueOnce(Response.json({ projects: 'project-token' }))
    .mockResolvedValueOnce(Response.json({ id: member.id }))
  vi.stubGlobal('fetch', fetch)

  const wrapper = mount(App)
  await flushPromises()
  const roster = wrapper.get('section[aria-labelledby="project-members-heading"]')
  expect(roster.find('button[aria-label="Удалить operator"]').exists()).toBe(false)
  await roster.get('input[name="member-login"]').setValue(member.login)
  await roster.get('form').trigger('submit')
  await flushPromises()

  expect(roster.text()).toContain('teammate — участник')
  expect(fetch.mock.calls[5]).toEqual([
    '/api/projects/42/members',
    {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': 'project-token', 'X-Stasis-Account-Id': String(account.id) },
      body: JSON.stringify({ login: member.login }),
    },
  ])
  await roster.get('button[aria-label="Удалить teammate"]').trigger('click')
  await flushPromises()

  expect(roster.text()).not.toContain('teammate')
  expect(roster.text()).toContain('operator — владелец')
  expect(fetch.mock.calls[7]).toEqual([
    '/api/projects/42/members/13',
    { method: 'DELETE', headers: { 'X-CSRF-Token': 'project-token', 'X-Stasis-Account-Id': String(account.id) } },
  ])
})

it('conceals project details if access is lost before the roster request', async () => {
  window.history.replaceState({}, '', '/projects/42')
  const fetch = vi.fn()
    .mockResolvedValueOnce(Response.json(member))
    .mockResolvedValueOnce(Response.json(project))
    .mockResolvedValueOnce(Response.json({ error: 'project_not_found' }, { status: 404 }))
  vi.stubGlobal('fetch', fetch)

  const wrapper = mount(App)
  await flushPromises()
  expect(wrapper.get('[role="alert"]').text()).toBe('Проект недоступен.')
  expect(wrapper.text()).not.toContain(project.name)
  expect(wrapper.text()).not.toContain(project.description)
})

it('keeps the roster and input visible after an unknown login', async () => {
  window.history.replaceState({}, '', '/projects/42')
  const fetch = vi.fn()
    .mockResolvedValueOnce(Response.json(account))
    .mockResolvedValueOnce(Response.json(project))
    .mockResolvedValueOnce(Response.json([owner]))
    .mockResolvedValueOnce(Response.json([]))
    .mockResolvedValueOnce(Response.json({ projects: 'project-token' }))
    .mockResolvedValueOnce(Response.json({ error: 'user_not_found' }, { status: 404 }))
  vi.stubGlobal('fetch', fetch)

  const wrapper = mount(App)
  await flushPromises()
  const roster = wrapper.get('section[aria-labelledby="project-members-heading"]')
  const login = roster.get<HTMLInputElement>('input[name="member-login"]')
  await login.setValue('unknown')
  await roster.get('form').trigger('submit')
  await flushPromises()

  expect(roster.get('[role="alert"]').text()).toBe('Пользователь с таким логином не найден.')
  expect(roster.text()).toContain('operator — владелец')
  expect(login.element.value).toBe('unknown')
})
