// @vitest-environment happy-dom

import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, expect, it, vi } from 'vitest'
import App from './App.vue'

afterEach(() => vi.unstubAllGlobals())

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
  wrapper.unmount()
})
