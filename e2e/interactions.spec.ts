import { test, expect, Page, APIRequestContext } from '@playwright/test';
import { randomInt } from 'node:crypto';

const USER = process.env.E2E_ADMIN_USER || 'admin';
const PASS = process.env.E2E_ADMIN_PASS || 'admin12345678';

async function signIn(page: Page) {
    await page.goto('/admin/login', { waitUntil: 'domcontentloaded' });
    await page.fill('#username', USER);
    await page.fill('#password', PASS);
    await Promise.all([
        page.waitForURL(/\/admin$/, { waitUntil: 'domcontentloaded' }),
        page.getByRole('button', { name: 'Sign in', exact: true }).click({ noWaitAfter: true }),
    ]);
}

async function uiReady(page: Page) {
    await page.locator('html[data-rd-ready="true"]').waitFor({ state: 'attached', timeout: 30_000 });
}

async function confirmSensitiveAction(page: Page) {
    await page.goto('/admin/confirm', { waitUntil: 'domcontentloaded' });
    await page.fill('#confirm-password', PASS);
    await Promise.all([
        page.waitForURL(/\/admin$/, { waitUntil: 'domcontentloaded' }),
        page.getByRole('button', { name: /confirm/i }).click({ noWaitAfter: true }),
    ]);
}

async function seedAddressBook(request: APIRequestContext, projectName: string) {
    const login = await request.post('/api/login', {
        data: { username: USER, password: PASS, id: `e2e-interactions-${projectName}`, uuid: `e2e-interactions-${projectName}` },
    });
    expect(login.ok()).toBeTruthy();
    const token = (await login.json()).access_token;
    const headers = { Authorization: `Bearer ${token}`, 'Content-Type': 'application/json' };
    const personal = await request.post('/api/ab/personal', { headers });
    expect(personal.ok()).toBeTruthy();
    const bookId = String((await personal.json()).guid);
    const peerId = `98${Date.now()}${randomInt(100_000_000, 1_000_000_000)}`;
    const addPeer = await request.post(`/api/ab/peer/add/${bookId}`, {
        headers,
        data: { id: peerId, alias: `E2E tag ${projectName}` },
    });
    expect(addPeer.ok()).toBeTruthy();
    return { bookId, peerId };
}

test('dashboard charts render and update when the theme changes', async ({ page }) => {
    const failures: string[] = [];
    page.on('pageerror', (error) => failures.push(`pageerror: ${error.message}`));
    page.on('console', (message) => {
        if (message.type() === 'error') {
            failures.push(`console: ${message.text()}`);
        }
    });

    await signIn(page);
    await uiReady(page);
    const chart = page.locator('#connChart .apexcharts-canvas');
    await expect(chart).toBeVisible();
    await expect(chart.locator('svg').first()).toBeVisible();
    await expect(chart.locator('.apexcharts-series').first()).toBeVisible();
    await expect(page.locator('#connChart .apexcharts-legend-text').first()).toBeVisible();

    const before = await page.locator('html').getAttribute('data-theme');
    await page.locator('[data-theme-toggle]').first().click();
    await expect(page.locator('html')).not.toHaveAttribute('data-theme', before);
    await expect(chart).toBeVisible();
    await expect(chart.locator('svg').first()).toBeVisible();
    await expect(chart.locator('.apexcharts-series').first()).toBeVisible();
    await expect(page.locator('#connChart .apexcharts-legend-text').first()).toBeVisible();
    expect(failures).toEqual([]);
});

test('combobox keyboard navigation chooses an option and Escape closes the list', async ({ page }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop-dark', 'One browser project covers the shared combobox keyboard path.');

    await signIn(page);
    await page.goto('/admin/access-rules/create', { waitUntil: 'domcontentloaded' });
    await uiReady(page);

    const input = page.locator('#subject_user');
    const menu = input.locator('..').locator('.rd-combo__menu');
    await input.click();
    await input.fill('adm');
    await expect(menu).toHaveClass(/is-open/);
    await expect(menu.locator('.rd-combo__item').first()).toBeVisible();

    await page.keyboard.press('ArrowDown');
    await expect(input).toHaveAttribute('aria-activedescendant', /rd-combo-list-\d+-option-0$/);
    await expect(menu.locator('.rd-combo__item').first()).toHaveAttribute('aria-selected', 'true');

    await page.keyboard.press('Enter');
    await expect(menu).not.toHaveClass(/is-open/);
    await expect(input).not.toHaveValue('');
    await expect(page.locator('#subject_user_id')).not.toHaveValue('');
    await expect(input).toHaveAttribute('aria-expanded', 'false');

    await input.fill('adm');
    await expect(menu).toHaveClass(/is-open/);
    await page.keyboard.press('Escape');
    await expect(menu).not.toHaveClass(/is-open/);
    await expect(input).toHaveAttribute('aria-expanded', 'false');
});

test('device group combobox adds and removes multi-value chips', async ({ page }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop-dark', 'One browser project covers the shared multi-value combobox.');

    const stamp = Date.now();
    const groupName = `E2E group ${stamp}`;
    const deviceGroupName = `E2E devices ${stamp}`;

    await signIn(page);
    await page.goto('/admin/groups/create', { waitUntil: 'domcontentloaded' });
    await uiReady(page);
    await page.fill('#name', groupName);
    await page.selectOption('#type', { label: 'Shared' });
    await page.getByRole('button', { name: 'Create group' }).click();
    await page.waitForURL(/\/admin\/groups$/, { waitUntil: 'domcontentloaded' });

    await page.goto('/admin/device-groups/create', { waitUntil: 'domcontentloaded' });
    await uiReady(page);
    await page.fill('#name', deviceGroupName);
    await page.getByRole('button', { name: 'Create device group' }).click();
    await page.waitForURL(/\/admin\/device-groups$/, { waitUntil: 'domcontentloaded' });
    await uiReady(page);
    await page.locator('tbody tr', { hasText: deviceGroupName }).getByRole('link', { name: 'Edit' }).click();
    await page.waitForURL(/\/admin\/device-groups\/\d+\/edit$/, { waitUntil: 'domcontentloaded' });
    await uiReady(page);

    const combo = page.locator('#access_groups').locator('..');
    const input = combo.locator('.rd-combo__input');
    const menu = combo.locator('.rd-combo__menu');
    await input.click();
    await input.fill(groupName);
    await expect(menu).toHaveClass(/is-open/);
    const option = menu.locator('.rd-combo__item', { hasText: groupName }).first();
    await expect(option).toBeVisible();
    await option.click();

    const chip = combo.locator('.rd-combo__chip').first();
    await expect(chip).toBeVisible();
    await expect(chip).toContainText(groupName);
    const hiddenValue = await page.locator('#access_group_ids').inputValue();
    expect(hiddenValue).not.toBe('');
    expect(hiddenValue.split(',')).toContain(String(Number(await chip.getAttribute('data-id'))));

    await chip.locator('.rd-combo__chip-remove').click();
    await expect(combo.locator('.rd-combo__chip')).toHaveCount(0);
    await expect(page.locator('#access_group_ids')).toHaveValue('');

    // Clean up the throwaway group and device group through their own confirmation dialogs.
    await page.goto('/admin/device-groups', { waitUntil: 'domcontentloaded' });
    await uiReady(page);
    await page.getByRole('button', { name: `Delete the ${deviceGroupName} device group` }).click();
    const deviceGroupDialog = page.getByRole('dialog', { name: 'Delete device group' });
    await expect(deviceGroupDialog).toBeVisible();
    // The dialog asks for the group name when it is the default; other tests may already have
    // created a default group in this shared database, so fill it only when it is present.
    const deviceGroupTyped = deviceGroupDialog.getByRole('textbox', { name: /Type .* to confirm/ });
    if (await deviceGroupTyped.count()) {
        await deviceGroupTyped.fill(deviceGroupName);
    }
    await Promise.all([
        page.waitForURL(/\/admin\/device-groups$/, { waitUntil: 'domcontentloaded' }),
        deviceGroupDialog.getByRole('button', { name: 'Delete group' }).click({ noWaitAfter: true }),
    ]);
    await expect(page.locator('tbody tr', { hasText: deviceGroupName })).toHaveCount(0);

    await page.goto('/admin/groups', { waitUntil: 'domcontentloaded' });
    await uiReady(page);
    await page.getByRole('button', { name: `Delete the ${groupName} user group` }).click();
    const userGroupDialog = page.getByRole('dialog', { name: 'Delete user group' });
    await expect(userGroupDialog).toBeVisible();
    const userGroupTyped = userGroupDialog.getByRole('textbox', { name: /Type .* to confirm/ });
    if (await userGroupTyped.count()) {
        await userGroupTyped.fill(groupName);
    }
    await Promise.all([
        page.waitForURL(/\/admin\/groups$/, { waitUntil: 'domcontentloaded' }),
        userGroupDialog.getByRole('button', { name: 'Delete group' }).click({ noWaitAfter: true }),
    ]);
    await expect(page.locator('tbody tr', { hasText: groupName })).toHaveCount(0);
});

test('client settings builder filters rows and turns a value edit into a selection', async ({ page }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop-dark', 'One browser project covers the shared filter script.');

    await signIn(page);
    await page.goto('/admin/client-config/options', { waitUntil: 'domcontentloaded' });
    await uiReady(page);

    const rows = page.locator('[data-option-row]');
    const total = await rows.count();
    expect(total).toBeGreaterThan(10);

    await page.fill('#optionSearch', 'keyboard');
    const visible = page.locator('[data-option-row]:visible');
    const visibleCount = await visible.count();
    expect(visibleCount).toBeGreaterThan(0);
    expect(visibleCount).toBeLessThan(total);
    await expect(page.locator('#optionCount')).toHaveText(`${visibleCount} of ${total} options`);

    await page.fill('#optionSearch', 'zzzz-no-option-matches');
    await expect(page.locator('[data-option-row]:visible')).toHaveCount(0);
    await expect(page.locator('[data-option-empty]')).toBeVisible();

    await page.fill('#optionSearch', '');
    await page.check('#optionDeny');
    const denyVisible = await page.locator('[data-option-row]:visible').count();
    expect(denyVisible).toBeGreaterThan(0);
    expect(denyVisible).toBeLessThan(total);
    await page.uncheck('#optionDeny');

    const valueInput = page.locator('#option-value-enable-keyboard');
    await valueInput.selectOption('Y');
    const row = valueInput.locator('xpath=ancestor::*[@data-option-row]');
    await expect(row.locator('[data-builder-include]')).toBeChecked();
    await expect(page.locator('#builderCount')).not.toHaveText('0 selected');
});

test('shared address book tag modal creates, filters and removes a tag', async ({ page, request }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop-dark', 'One browser project covers the shared modal + confirm path.');

    const { bookId } = await seedAddressBook(request, testInfo.project.name);
    const tagName = `E2E tag ${Date.now()}`;

    await signIn(page);
    await page.goto(`/admin/address-books/${bookId}`, { waitUntil: 'domcontentloaded' });
    await uiReady(page);

    await page.getByRole('button', { name: 'Add tag' }).click();
    const modal = page.locator('#tagModal');
    await expect(modal).toBeVisible();
    await modal.locator('#tagName').fill(tagName);
    await Promise.all([
        page.waitForResponse((response) => response.request().method() === 'POST' && response.url().includes(`/admin/address-books/${bookId}/tags`)),
        modal.getByRole('button', { name: 'Save' }).click(),
    ]);
    await page.waitForLoadState('domcontentloaded');
    await uiReady(page);

    const filter = page.locator('.rd-tag-filter', { hasText: tagName });
    await expect(filter).toBeVisible();
    await filter.click();
    await expect(filter).toHaveAttribute('aria-pressed', 'true');

    const deleteTag = page.getByRole('button', { name: `Delete ${tagName} tag` });
    await deleteTag.click();
    const dialog = page.getByRole('dialog', { name: 'Confirm action' });
    await expect(dialog).toBeVisible();
    await Promise.all([
        page.waitForResponse((response) => response.request().method() === 'POST' && response.url().includes('/admin/address-books/tags/')),
        dialog.getByRole('button', { name: /^confirm$/i }).click({ noWaitAfter: true }),
    ]);
    await page.waitForLoadState('domcontentloaded');
    await uiReady(page);
    await expect(page.locator('.rd-tag-filter', { hasText: tagName })).toHaveCount(0);
});

test('API keys can be created, rotated and revoked through confirmation dialogs', async ({ page }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop-dark', 'One browser project covers the sensitive-action + confirm flow.');

    const keyName = `E2E key ${Date.now()}`;

    await signIn(page);
    await confirmSensitiveAction(page);
    await page.goto('/admin/api-keys', { waitUntil: 'domcontentloaded' });
    await uiReady(page);

    await page.fill('#name', keyName);
    await page.locator('input[name="scopes[]"]').first().check();
    await Promise.all([
        page.waitForURL(/\/admin\/api-keys$/, { waitUntil: 'domcontentloaded' }),
        page.getByRole('button', { name: 'Create key' }).click({ noWaitAfter: true }),
    ]);
    await uiReady(page);
    await expect(page.locator('#newKey')).toBeVisible();
    const row = page.locator('tbody tr', { hasText: keyName });
    await expect(row).toHaveCount(1);

    await row.getByRole('button', { name: `Replace the secret of ${keyName}` }).click();
    const rotateDialog = page.getByRole('dialog', { name: "Replace the key's secret" });
    await expect(rotateDialog).toBeVisible();
    await Promise.all([
        page.waitForURL(/\/admin\/api-keys$/, { waitUntil: 'domcontentloaded' }),
        rotateDialog.getByRole('button', { name: 'Replace secret' }).click({ noWaitAfter: true }),
    ]);
    await uiReady(page);
    await expect(page.locator('#newKey')).toBeVisible();

    const rotatedRow = page.locator('tbody tr', { hasText: keyName });
    await rotatedRow.getByRole('button', { name: `Revoke the ${keyName} API key` }).click();
    const revokeDialog = page.getByRole('dialog', { name: 'Revoke API key' });
    await expect(revokeDialog).toBeVisible();
    await Promise.all([
        page.waitForURL(/\/admin\/api-keys$/, { waitUntil: 'domcontentloaded' }),
        revokeDialog.getByRole('button', { name: 'Revoke key' }).click({ noWaitAfter: true }),
    ]);
    await uiReady(page);
    await expect(page.locator('tbody tr', { hasText: keyName })).toHaveCount(0);
});

test('admin pages load without browser console errors', async ({ page }, testInfo) => {
    test.skip(!testInfo.project.name.startsWith('desktop'), 'Both desktop themes cover the shared admin bundle.');

    const routes = [
        '/admin', '/admin/setup', '/admin/devices', '/admin/devices/pending', '/admin/device-groups',
        '/admin/sessions', '/admin/remote', '/admin/client-config', '/admin/client-config/options',
        '/admin/strategies', '/admin/strategies/create', '/admin/deploy-tokens', '/admin/install-shares',
        '/admin/users', '/admin/users/create', '/admin/groups', '/admin/groups/create',
        '/admin/device-groups/create', '/admin/access-rules', '/admin/access-rules/create',
        '/admin/control-roles', '/admin/control-roles/create', '/admin/address-books', '/admin/roles',
        '/admin/roles/create', '/admin/oauth-providers', '/admin/oauth-providers/create',
        '/admin/ldap', '/admin/sso-role-mappings', '/admin/sso-role-mappings/create',
        '/admin/audit/connections', '/admin/audit/files', '/admin/audit/logins', '/admin/console-audit',
        '/admin/alarms', '/admin/recordings', '/admin/api-keys', '/admin/webhooks', '/admin/settings',
        '/admin/support', '/admin/about', '/admin/logs', '/admin/web-client/diagnostics', '/admin/2fa',
        '/me', '/me/sessions', '/me/devices', '/me/address-books', '/me/two-factor', '/me/install',
    ];
    const failures: string[] = [];

    await signIn(page);
    const firstHref = async (listPath: string, selector: string) => {
        await page.goto(listPath, { waitUntil: 'domcontentloaded' });
        await uiReady(page);
        const locator = page.locator(selector);
        if (await locator.count() === 0) {
            return;
        }
        const href = await locator.first().getAttribute('href', { timeout: 2000 }).catch(() => null);
        if (href) {
            routes.push(new URL(href, page.url()).pathname);
        }
    };
    await firstHref('/admin/strategies', 'a[href*="/edit"]');
    await firstHref('/admin/address-books', 'a[href*="/address-books/"]');
    await firstHref('/admin/users', 'a[href*="/edit"]');
    await firstHref('/admin/devices', 'a[href$="/edit"]');
    await firstHref('/admin/webhooks', 'a[href*="/deliveries"]');

    for (const route of [...new Set(routes)]) {
        failures.length = 0;
        const onError = (error: Error) => failures.push(`pageerror: ${error.message}`);
        const onConsole = (message: { type(): string; text(): string }) => {
            if (message.type() === 'error') {
                failures.push(`console: ${message.text()}`);
            }
        };
        page.on('pageerror', onError);
        page.on('console', onConsole);
        const response = await page.goto(route, { waitUntil: 'domcontentloaded' });
        await uiReady(page).catch(() => failures.push(`ready timeout`));
        page.off('pageerror', onError);
        page.off('console', onConsole);
        expect(response?.status(), `${route} status`).toBeLessThan(400);
        expect(failures, `${route} console`).toEqual([]);
    }
});
