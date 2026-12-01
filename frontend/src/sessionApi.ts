export type User = { id: number; login: string }

export async function getSession(): Promise<User | null> {
  const response = await fetch('/api/auth/me', { cache: 'no-store' })
  if (response.status === 401) return null
  if (!response.ok) throw new Error('Session check failed')
  return response.json()
}
