import { test, expect, Page } from '@playwright/test';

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

async function expectNoPageOverflow(page: Page) {
    const overflow = await page.evaluate(() => {
        const viewport = document.documentElement.clientWidth;
        window.scrollTo(viewport * 10, window.scrollY);
        return document.documentElement.scrollWidth - viewport;
    });

    expect(overflow).toBeLessThanOrEqual(1);
}

// The self-service area is open to every account, administrators included, so the seeded admin
// is enough to exercise its shell, navigation, and pages.
test('the self-service area renders in its own shell', async ({ page }) => {
    await signIn(page);
    await page.goto('/me', { waitUntil: 'domcontentloaded' });

    await expect(page.getByRole('heading', { level: 1, name: /Profile & security/ })).toBeVisible();
    await expect(page.locator('.rd-navbar__context')).toContainText('My account');
    await expect(page.locator('.rd-sidebar__brand-meta')).toHaveText('My account');

    // Every self-service destination is present, in menu order. Below the off-canvas breakpoint
    // the collapsed sidebar is aria-hidden until opened, so the labels are read by CSS.
    await expect(page.locator('.rd-nav__item-label')).toHaveText([
        'Profile & security',
        'Sessions & sign-ins',
        'My devices',
        'My address books',
        'Install the client',
    ]);

    // Console-only destinations never appear in this sidebar.
    const nav = page.locator('.rd-nav');
    await expect(nav).not.toContainText('Strategies');
    await expect(nav).not.toContainText('Audit logs');
});

test('every self-service page loads cleanly at this viewport', async ({ page }) => {
    await signIn(page);

    for (const path of ['/me', '/me/sessions', '/me/devices', '/me/address-books', '/me/two-factor']) {
        const response = await page.goto(path, { waitUntil: 'domcontentloaded' });

        expect(response?.status(), `${path} did not render`).toBe(200);
        await expect(page.locator('.rd-page-header')).toBeVisible();
        await expect(page.locator('html[data-rd-ready="true"]')).toBeAttached();
        await expectNoPageOverflow(page);
    }
});

test('an address book opens from the list into the peer manager', async ({ page }) => {
    await signIn(page);
    await page.goto('/me/address-books', { waitUntil: 'domcontentloaded' });

    const openLink = page.getByRole('link', { name: /Open/ }).first();
    await expect(openLink).toBeVisible();
    await openLink.click();

    await expect(page.locator('.rd-page-header__title')).toHaveText('My address book');
    await expect(page.getByRole('heading', { name: /Peers/ })).toBeVisible();
    await expect(page.getByRole('heading', { name: /Tags/ })).toBeVisible();
    await expectNoPageOverflow(page);
});

test('the self-service navigation opens off-canvas on a narrow viewport', async ({ page }) => {
    const width = page.viewportSize()?.width ?? 1440;
    test.skip(width > 991, 'the sidebar is always visible above the off-canvas breakpoint');

    await signIn(page);
    await page.goto('/me/devices', { waitUntil: 'domcontentloaded' });

    const sidebar = page.locator('#rdSidebar');
    await expect(sidebar).not.toHaveClass(/is-open/);

    await page.locator('.rd-sidebar__toggle').click();
    await expect(sidebar).toHaveClass(/is-open/);
    await expect(page.locator('.rd-sidebar__toggle')).toHaveAttribute('aria-expanded', 'true');

    await page.keyboard.press('Escape');
    await expect(sidebar).not.toHaveClass(/is-open/);
});
