/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Page } from '@playwright/test'

import { login } from '@nextcloud/e2e-test-server/playwright'
import { test as base, expect } from '@playwright/test'

// the test container always has this admin user
const admin = { userId: 'admin', password: 'admin' }

// Every test also fails on an uncaught exception, or on a failing request to one of the app's own routes.
// Errors of other apps on the instance are ignored on purpose.
const test = base.extend<{ appErrors: void }>({
	appErrors: [async ({ page }, use) => {
		const errors: string[] = []
		page.on('pageerror', (error) => errors.push(`uncaught: ${error.message}`))
		page.on('response', (response) => {
			if (response.status() >= 400 && response.url().includes('/integration_onedrive/')) {
				errors.push(`${response.status()} ${response.request().method()} ${response.url()}`)
			}
		})
		await use()
		expect(errors).toEqual([])
	}, { auto: true }],
})

/**
 * Flip a switch of the OneDrive section, check that the new value survives a reload, then flip it back.
 *
 * @param page the page showing the section
 * @param label the text of the switch
 * @param route the app route that stores the value
 */
async function expectSwitchToBeSaved(page: Page, label: string, route: string) {
	const section = page.locator('#onedrive_prefs')
	const toggle = async () => {
		const saved = page.waitForResponse((response) => response.url().includes(route))
		// the switch hides its input, so click the label
		await section.getByText(label, { exact: true }).click()
		expect((await saved).ok()).toBe(true)
	}

	const before = await section.getByLabel(label, { exact: true }).isChecked()
	await toggle()
	try {
		await page.reload()
		await expect(section.getByLabel(label, { exact: true })).toBeChecked({ checked: !before })
	} finally {
		await toggle()
	}
}

test.beforeEach(async ({ page }) => {
	await login(page.request, admin)
})

test.describe('Admin settings', () => {
	test.beforeEach(async ({ page }) => {
		await page.goto('settings/admin/connected-accounts')
	})

	test('show the OneDrive section', async ({ page }) => {
		const section = page.locator('#onedrive_prefs')
		await expect(section.getByRole('heading', { name: /Microsoft OneDrive integration/ })).toBeVisible()
		await expect(section.getByLabel('Client ID', { exact: true })).toBeVisible()
		await expect(section.getByLabel('Client secret', { exact: true })).toBeVisible()
	})

	test('save the popup authentication setting', async ({ page }) => {
		await expectSwitchToBeSaved(page, 'Use a popup to authenticate', '/apps/integration_onedrive/admin-config')
	})
})

test.describe('Personal settings', () => {
	test.beforeEach(async ({ page }) => {
		// the app lists its personal settings under Data migration
		await page.goto('settings/user/migration')
	})

	test('ask for the OneDrive OAuth app to be configured first', async ({ page }) => {
		const section = page.locator('#onedrive_prefs')
		await expect(section.getByRole('heading', { name: /Microsoft OneDrive integration/ })).toBeVisible()
		await expect(section.getByText('Ask your Nextcloud administrator to configure OneDrive OAuth settings in order to use this integration.')).toBeVisible()
	})

	test('save the navigation link setting', async ({ page }) => {
		await expectSwitchToBeSaved(page, 'Enable navigation link', '/apps/integration_onedrive/config')
	})

	test('send the same new state to Nextcloud and to Microsoft with each sign-in', async ({ page }) => {
		// the button is shown when an admin configured the OAuth app. loadState() of @nextcloud/initial-state looks here
		// first, so the test does not depend on how the server puts the values into the page
		await page.addInitScript(() => {
			Object.assign(window, {
				_nc_initial_state: new Map([['#initial-state-integration_onedrive-user-config', {
					token: '',
					client_id: 'the-client',
					client_secret: true,
					use_popup: false,
					navigation_enabled: false,
					user_name: '',
					free_space: 1000000,
					user_quota: 'none',
					onedrive_output_dir: '/OneDrive import',
				}]]),
			})
		})
		await page.route('https://login.live.com/**', (route) => route.fulfill({ body: 'Microsoft' }))

		const states: (string | null)[] = []
		for (let signIn = 0; signIn < 2; signIn++) {
			await page.goto('settings/user/migration')
			const saved = page.waitForRequest((request) => request.method() === 'PUT' && request.url().includes('/apps/integration_onedrive/config'))
			await page.locator('#onedrive_prefs').getByRole('button', { name: 'Connect to OneDrive' }).click()
			await page.waitForURL('https://login.live.com/**')
			const state = new URL(page.url()).searchParams.get('state')
			expect((await saved).postDataJSON().values.oauth_state).toBe(state)
			states.push(state)
		}
		expect(states[0]).toMatch(/^[0-9a-f]{32}$/)
		expect(states[1]).toMatch(/^[0-9a-f]{32}$/)
		expect(states[1]).not.toBe(states[0])
	})

	test('say that the navigation link setting was not saved without a connection', async ({ page }) => {
		await page.route('**/apps/integration_onedrive/config', (route) => route.abort())
		await page.locator('#onedrive_prefs').getByText('Enable navigation link', { exact: true }).click()

		const message = page.locator('.toastify')
		await expect(message).toContainText('Failed to save OneDrive options')
		await expect(message).not.toContainText('undefined')
	})
})
