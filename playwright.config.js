// @ts-check
import { defineConfig } from '@playwright/test';
import { readFileSync, existsSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

/** Load tests/e2e/.env into process.env when present (does not override existing). */
function loadE2eDotEnv() {
  const envPath = join(dirname(fileURLToPath(import.meta.url)), 'tests', 'e2e', '.env');
  if (!existsSync(envPath)) {
    return;
  }
  const raw = readFileSync(envPath, 'utf8');
  for (const line of raw.split(/\r?\n/)) {
    const trimmed = line.trim();
    if (trimmed === '' || trimmed.startsWith('#')) {
      continue;
    }
    const eq = trimmed.indexOf('=');
    if (eq <= 0) {
      continue;
    }
    const key = trimmed.slice(0, eq).trim();
    let value = trimmed.slice(eq + 1).trim();
    if (
      (value.startsWith('"') && value.endsWith('"'))
      || (value.startsWith("'") && value.endsWith("'"))
    ) {
      value = value.slice(1, -1);
    }
    if (process.env[key] === undefined) {
      process.env[key] = value;
    }
  }
}

loadE2eDotEnv();

const authState = process.env.E2E_STORAGE_STATE
  || join(dirname(fileURLToPath(import.meta.url)), 'tests', 'e2e', '.auth', 'admin.json');

// Specs that flip the shared ADMIN fixture user's theme through theming OCS
// (PUT …/theme/{id}/enable). Any parallel spec rendering theme-scoped CSS as
// the same user would observe the flip, so these run serialized behind the
// default project even if the worker count is ever raised (budgetcheck recipe).
const STATEFUL_SPECS = [
  /atlas-token-render-proof\.spec\.js/,
  /ds-chrome-capture\.spec\.js/,
  /personal-mail-sales-inbox\.spec\.js/,
  /theme-matrix\.spec\.js/,
];

export default defineConfig({
  testDir: '.',
  testMatch: ['e2e/**/*.spec.js', 'tests/e2e/**/*.spec.js'],
  globalTeardown: './tests/e2e/global-teardown.mjs',

  globalSetup: './tests/e2e/global-setup.js',
  timeout: 60000,
  retries: 1,
  workers: 1,
  fullyParallel: false,
  projects: [
    {
      name: 'chromium',
      testIgnore: STATEFUL_SPECS,
    },
    ...STATEFUL_SPECS.map((match, i) => ({
      name: `stateful-${i}`,
      testMatch: match,
      dependencies: [i === 0 ? 'chromium' : `stateful-${i - 1}`],
    })),
  ],
  use: {
    // Prefer 127.0.0.1 over localhost — Chromium CSP form-action 'self' rejects
	// absolute http://localhost when overwritehost is the emulator alias 10.0.2.2.
	baseURL: process.env.NC_BASE_URL || 'http://127.0.0.1:8081',
    trace: 'on-first-retry',
    // Path is created by globalSetup before any test context starts.
    ...(process.env.NC_ADMIN_USER ? { storageState: authState } : {}),
  },
});
