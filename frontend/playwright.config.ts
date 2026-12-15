import { defineConfig } from '@playwright/test'

const baseURL = process.env.STASIS_E2E_URL
if (!baseURL || !/^http:\/\/127\.0\.0\.1:\d+\/$/.test(baseURL)) {
  throw new Error('Start the isolated stack with tools/board-stand.ps1 -Action Test.')
}

export default defineConfig({
  testDir: './e2e',
  outputDir: process.env.STASIS_ACCESS_ARTIFACTS || 'test-results',
  testMatch: '**/*.e2e.ts',
  use: { baseURL, channel: process.env.STASIS_BROWSER_CHANNEL || undefined },
})
