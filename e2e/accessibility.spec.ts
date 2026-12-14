import { test, expect, Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';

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

async function expectNoAxeViolations(page: Page) {
    const results = await new AxeBuilder({ page }).analyze();
    const violations = results.violations.map(({ id, impact, help, nodes }) => ({
        id,
        impact,
        help,
        targets: nodes.map((node) => node.target),
    }));

    expect(violations).toEqual([]);
}

test('login is free of automatically detectable accessibility violations', async ({ page }) => {
    await page.goto('/admin/login', { waitUntil: 'domcontentloaded' });
    await expect(page.getByRole('heading', { level: 1 })).toBeVisible();
    await expectNoAxeViolations(page);
});

test('representative authenticated pages pass automated accessibility checks', async ({ page }) => {
    await signIn(page);
    for (const path of ['/admin', '/admin/setup', '/admin/devices', '/admin/strategies', '/admin/settings', '/admin/2fa', '/admin/client-config/options', '/admin/install-shares', '/me', '/me/sessions', '/me/devices', '/me/address-books', '/me/two-factor', '/me/install']) {
        await page.goto(path, { waitUntil: 'domcontentloaded' });
        await expect(page.locator('.rd-page-header')).toBeVisible();
        await expectNoAxeViolations(page);
    }
});

test('the client config builder output passes automated accessibility checks', async ({ page }) => {
    await signIn(page);
    await page.goto('/admin/client-config/options', { waitUntil: 'domcontentloaded' });

    // Editing a value includes its row, so two controls are enough to build a selection.
    await page.locator('#option-value-enable-keyboard').selectOption('Y');
    await page.locator('#option-value-theme').fill('dark');
    await expect(page.locator('#builderCount')).toHaveText('2 selected');

    await page.getByRole('button', { name: 'Generate commands' }).click();
    await expect(page.getByRole('heading', { name: 'Commands and file edits' })).toBeVisible();
    await expect(page.locator('#builder-output pre').first()).toContainText('--option');

    await expectNoAxeViolations(page);
});

test('the client config compare step shows what the output would change', async ({ page }) => {
    await signIn(page);
    await page.goto('/admin/client-config/options', { waitUntil: 'domcontentloaded' });

    await page.locator('#option-value-enable-keyboard').selectOption('Y');

    // The compare step is a native disclosure: it opens without any script of its own.
    await page.locator('#builderCompare > summary').click();
    await page.locator('#currentConfigFile').selectOption('settings');
    await page.locator('#currentConfig').fill("[options]\nenable-keyboard = 'N'\n");

    await page.getByRole('button', { name: 'Generate commands' }).click();

    await expect(page.getByRole('heading', { name: 'What this would change in RustDesk2.toml' })).toBeVisible();
    await expect(page.locator('[data-diff-row][data-key="enable-keyboard"]')).toContainText('change');
    // The paste is read once and never put back in the form.
    await expect(page.locator('#currentConfig')).toHaveValue('');

    await expectNoAxeViolations(page);
});
