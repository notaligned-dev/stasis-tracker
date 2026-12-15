export type AccountLink = { purpose: 'invite' | 'reset'; token: string }

export function readAccountLink(): AccountLink | null {
  const match = window.location.hash.match(/^#(invite|reset)=(.*)$/)
  if (!match) return null

  // Keep the secret in memory only. The fragment was never sent in the URL to the server.
  window.history.replaceState(window.history.state, '', window.location.pathname + window.location.search)
  return { purpose: match[1] === 'invite' ? 'invite' : 'reset', token: match[2] }
}

type AccessAction = 'invite/check' | 'invite/register' | 'recovery/request' | 'recovery/check' | 'recovery/reset'

export async function accountAccess(action: AccessAction, fields: Record<string, string>) {
  const csrf = await fetch('/api/auth/csrf', { cache: 'no-store', referrerPolicy: 'no-referrer' })
  if (!csrf.ok) throw new Error('CSRF token request failed')
  const { accountAccess: token } = await csrf.json()

  const response = await fetch('/api/auth/' + action, {
    method: 'POST',
    body: new URLSearchParams({ ...fields, _csrf_token: token }),
    cache: 'no-store',
    referrerPolicy: 'no-referrer',
  })
  const body: { error?: string; email?: string } = await response.json()
  return { ok: response.ok, ...body }
}

