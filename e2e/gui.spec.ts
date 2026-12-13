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

// Create a personal address book and peer through the real client API. CI only seeds the admin.
async function seedAddressBook(request: APIRequestContext, projectName: string) {
    const login = await request.post('/api/login', {
        data: { username: USER, password: PASS, id: `e2e-gui-${projectName}`, uuid: `e2e-gui-${projectName}` },
    });
    expect(login.ok()).toBeTruthy();
    const token = (await login.json()).access_token;
    const headers = { Authorization: `Bearer ${token}`, 'Content-Type': 'application/json' };
    const personal = await request.post('/api/ab/personal', { headers });
    expect(personal.ok()).toBeTruthy();
    const bookId = String((await personal.json()).guid);
    const peerId = `99${Date.now()}${randomInt(100_000_000, 1_000_000_000)}`;
    const addPeer = await request.post(`/api/ab/peer/add/${bookId}`, {
        headers,
        data: { id: peerId, alias: `E2E ${projectName}` },
    });
    expect(addPeer.ok()).toBeTruthy();
    expect(await addPeer.text(), 'address-book seed returned a business error').toBe('');

    return { bookId, peerId };
}

async function expectNoPageOverflow(page: Page) {
    const metrics = await page.evaluate(() => {
        const viewport = document.documentElement.clientWidth;
        const overflow = document.documentElement.scrollWidth - viewport;
        const originalX = window.scrollX;
        const originalY = window.scrollY;
        window.scrollTo(viewport * 10, originalY);
        const pageScrollX = window.scrollX;
        window.scrollTo(originalX, originalY);
        return { overflow, pageScrollX, viewport };
    });

    expect(
        metrics.overflow,
        'content extends beyond the root viewport at ' + metrics.viewport + 'px on ' + page.url(),
    ).toBeLessThanOrEqual(1);
    expect(
        metrics.pageScrollX,
        'page-level horizontal scroll at ' + metrics.viewport + 'px on ' + page.url(),
    ).toBeLessThanOrEqual(1);
}

test('strategy editor exposes accessible category tabs and bulk option controls', async ({ page }, testInfo) => {
    await signIn(page);

    await page.goto('/admin/strategies/create', { waitUntil: 'domcontentloaded' });
    await page.fill('#name', `E2E Policy ${testInfo.project.name} ${Date.now()}`);
    await Promise.all([
        page.waitForURL(/\/admin\/strategies$/, { waitUntil: 'domcontentloaded' }),
        page.getByRole('button', { name: 'Create strategy' }).click(),
    ]);
    await page.locator('a[href*="/edit"]').first().click();

    const generalTab = page.getByRole('tab', { name: 'General' });
    const securityTab = page.getByRole('tab', { name: 'Security' });
    await expect(generalTab).toHaveAttribute('aria-selected', 'true');
    await expect(securityTab).toHaveAttribute('aria-selected', 'false');
    await expect(page.locator('.rd-strategy-pane[data-pane="general"]')).toBeVisible();
    await expect(page.locator('.rd-strategy-pane[data-pane="security"]')).toBeHidden();
    await expect(page.locator('select[name="opt[enable-keyboard]"]')).toHaveCount(1);

    await uiReady(page);
    await generalTab.focus();
    await page.keyboard.press('ArrowRight');
    await expect(securityTab).toBeFocused();
    await expect(securityTab).toHaveAttribute('aria-selected', 'true');
    await expect(page.locator('.rd-strategy-pane[data-pane="security"]')).toBeVisible();
    await expect(page.locator('.rd-strategy-section__title', { hasText: 'Permissions' })).toBeVisible();

    await page.locator('.rd-strategy-toolbar [data-setall="Y"]').click();
    await expect(page.locator('select[name="opt[enable-keyboard]"]')).toHaveValue('Y');
    await expectNoPageOverflow(page);
});

test('strategy editor keeps a stored value its control does not offer', async ({ page }, testInfo) => {
    await signIn(page);

    await page.goto('/admin/strategies/create', { waitUntil: 'domcontentloaded' });
    await page.fill('#name', `E2E Precedence ${testInfo.project.name} ${Date.now()}`);
    await Promise.all([
        page.waitForURL(/\/admin\/strategies$/, { waitUntil: 'domcontentloaded' }),
        page.getByRole('button', { name: 'Create strategy' }).click(),
    ]);
    await page.locator('a[href*="/edit"]').first().click();
    await uiReady(page);

    // Set the key by hand as a custom option, the way it happens before a release adds a control.
    await page.getByRole('tab', { name: 'Custom' }).click();
    await page.getByRole('button', { name: 'Add custom option' }).click();
    await page.locator('#optionRows input[name="option_keys[]"]').last().fill('allow-drm-capture');
    await page.locator('#optionRows input[name="option_values[]"]').last().fill('true');
    await page.getByRole('button', { name: 'Save' }).click();

    // The custom row wins over the built-in control, and the save says so instead of staying silent.
    await expect(page.locator('.rd-toast--warning')).toContainText(
        '`allow-drm-capture` is also a built-in control; your custom value was saved and takes precedence.',
    );

    // The catalog control now carries the stored value instead of falling back to "Default".
    await page.reload({ waitUntil: 'domcontentloaded' });
    await uiReady(page);
    const drmToggle = page.locator('select[name="opt[allow-drm-capture]"]');
    await expect(drmToggle).toHaveValue('true');
    await expect(drmToggle.locator('option:checked')).toHaveText('Custom: true');
    await expect(page.getByText('Not a value this control offers; kept exactly as set.')).toHaveCount(1);

    // Saving the strategy again keeps it rather than dropping it with the rest of the form.
    await page.getByRole('button', { name: 'Save' }).click();
    await expect(page.locator('.rd-toast--success')).toContainText('Saved successfully');

    await page.reload({ waitUntil: 'domcontentloaded' });
    await uiReady(page);
    await expect(page.locator('select[name="opt[allow-drm-capture]"]')).toHaveValue('true');
});

test('devices list reveals the bulk assignment workflow after selection', async ({ page, request }, testInfo) => {
    const deviceId = `bulk-${testInfo.project.name}`;
    const heartbeat = await request.post('/api/heartbeat', { data: { id: deviceId, uuid: deviceId, modified_at: 0 } });
    expect(heartbeat.ok()).toBeTruthy();
    await signIn(page);
    await page.goto(`/admin/devices?q=${encodeURIComponent(deviceId)}`, { waitUntil: 'domcontentloaded' });
    await uiReady(page);

    await expect(page.locator('#bulkForm')).toBeHidden();
    const row = page.locator('tbody tr', { hasText: deviceId });
    await expect(row).toHaveCount(1);
    await row.locator('.dev-check').check();
    await expect(page.locator('#bulkForm')).toBeVisible();
    await expect(page.locator('#bulkForm')).toHaveClass(/is-visible/);
    await expect(page.locator('#bulkCount')).toContainText('selected');
    await expect(page.locator('#bulkForm select[name="field"]')).toBeVisible();

    const apply = page.getByRole('button', { name: 'Apply', exact: true });
    await apply.click();
    await expect(page.getByRole('dialog', { name: 'Apply bulk device change' })).toBeVisible();
    await page.getByRole('button', { name: 'Cancel' }).click();
    await expect(apply).toBeFocused();
    await expectNoPageOverflow(page);
});

test('address book manager opens a themed, keyboard-dismissible Add ID dialog', async ({ page, request }, testInfo) => {
    const { bookId } = await seedAddressBook(request, testInfo.project.name);
    await signIn(page);
    await page.goto(`/admin/address-books/${bookId}`, { waitUntil: 'domcontentloaded' });

    const addButton = page.getByRole('button', { name: 'Add ID' }).first();
    await expect(addButton).toBeVisible();
    await expect(page.locator('.rd-address-book')).toBeVisible();

    await uiReady(page);
    await addButton.click();
    await expect(page.locator('#peerModal')).toBeVisible();
    await expect(page.locator('#peerModal input[name="rustdesk_id"]')).toBeVisible();

    const modalBackground = await page.locator('#peerModal .modal-content').evaluate((element) => getComputedStyle(element).backgroundColor);
    expect(modalBackground).not.toBe('rgba(0, 0, 0, 0)');

    await page.keyboard.press('Escape');
    await expect(page.locator('#peerModal')).toBeHidden();
    await expectNoPageOverflow(page);
});

test('address book validation restores the failed dialog and focuses its summary', async ({ page, request }, testInfo) => {
    const { bookId, peerId: duplicateId } = await seedAddressBook(request, `${testInfo.project.name}-validation`);
    await signIn(page);
    await page.goto(`/admin/address-books/${bookId}`, { waitUntil: 'domcontentloaded' });
    await uiReady(page);

    await page.getByRole('button', { name: 'Add ID' }).first().click();
    const dialog = page.locator('#peerModal');
    await dialog.locator('input[name="rustdesk_id"]').fill(duplicateId);
    await dialog.locator('input[name="alias"]').fill('Preserved alias');
    await dialog.getByRole('button', { name: 'Save' }).click();

    await expect(dialog).toBeVisible();
    await expect(dialog.locator('#peer-error-summary')).toBeFocused();
    await expect(dialog.locator('input[name="rustdesk_id"]')).toHaveValue(duplicateId);
    await expect(dialog.locator('input[name="alias"]')).toHaveValue('Preserved alias');
    await expect(dialog).toContainText('already exists in this address book');
});

test('dismissing the collaborator combobox keeps its parent dialog open', async ({ page, request }, testInfo) => {
    const { bookId } = await seedAddressBook(request, `${testInfo.project.name}-combobox`);
    await signIn(page);
    await page.goto(`/admin/address-books/${bookId}`, { waitUntil: 'domcontentloaded' });
    await uiReady(page);

    let markRequestStarted!: () => void;
    let releaseResponse!: () => void;
    let markResponseFinished!: () => void;
    const requestStarted = new Promise<void>((resolve) => { markRequestStarted = resolve; });
    const responseReleased = new Promise<void>((resolve) => { releaseResponse = resolve; });
    const responseFinished = new Promise<void>((resolve) => { markResponseFinished = resolve; });
    await page.route('**/admin/users/search**', async (route) => {
        markRequestStarted();
        await responseReleased;
        await route.fulfill({ json: [{ id: 1, text: 'Delayed result' }] }).catch(() => {});
        markResponseFinished();
    });

    await page.getByRole('button', { name: 'Share' }).click();
    const shareDialog = page.locator('#shareModal');
    const combo = shareDialog.locator('.rd-combo__input');
    await expect(shareDialog).toBeVisible();
    await combo.fill('delayed');
    await requestStarted;
    await page.keyboard.press('Escape');
    releaseResponse();
    await responseFinished;

    await expect(shareDialog).toBeVisible();
    await expect(combo).toHaveAttribute('aria-expanded', 'false');
    await expect(combo).toHaveAttribute('aria-expanded', 'false');
    await expect(shareDialog.locator('.rd-combo__menu')).not.toHaveClass(/is-open/);
});

test('first visit defaults to dark even when the operating system prefers light', async ({ page }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop-light', 'The OS-light project proves the first-visit default.');

    await page.addInitScript(() => localStorage.removeItem('rd_theme'));
    await page.goto('/admin/login', { waitUntil: 'domcontentloaded' });

    await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
    await expect(page.locator('html')).toHaveAttribute('data-bs-theme', 'dark');
    expect(await page.evaluate(() => localStorage.getItem('rd_theme'))).toBeNull();

    await page.emulateMedia({ colorScheme: 'dark' });
    await page.emulateMedia({ colorScheme: 'light' });
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');

    await signIn(page);
    await uiReady(page);
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
});

test('saved theme preference is applied, toggled, and retained across navigation', async ({ page }, testInfo) => {
    const theme = testInfo.project.name.includes('light') ? 'light' : 'dark';
    const nextTheme = theme === 'light' ? 'dark' : 'light';

    await page.goto('/admin/login', { waitUntil: 'domcontentloaded' });
    await page.evaluate((savedTheme) => localStorage.setItem('rd_theme', savedTheme), theme);
    await page.reload({ waitUntil: 'domcontentloaded' });
    await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
    await page.fill('#username', USER);
    await page.fill('#password', PASS);
    await Promise.all([
        page.waitForURL(/\/admin$/, { waitUntil: 'domcontentloaded' }),
        page.getByRole('button', { name: 'Sign in', exact: true }).click({ noWaitAfter: true }),
    ]);
    await uiReady(page);

    await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
    await expect(page.locator('html')).toHaveAttribute('data-bs-theme', theme);
    const toggle = page.locator('[data-theme-toggle]');
    await expect(toggle).toBeVisible();
    await toggle.click();
    await expect(page.locator('html')).toHaveAttribute('data-theme', nextTheme);
    await expect(page.locator('html')).toHaveAttribute('data-bs-theme', nextTheme);
    expect(await page.evaluate(() => localStorage.getItem('rd_theme'))).toBe(nextTheme);

    await page.reload({ waitUntil: 'domcontentloaded' });
    await uiReady(page);
    await expect(page.locator('html')).toHaveAttribute('data-theme', nextTheme);
});

test('closed mobile navigation is inert and restores focus after dismissal', async ({ page }, testInfo) => {
    test.skip(testInfo.project.name !== 'mobile-dark', 'The off-canvas navigation is used below 992px.');

    await signIn(page);
    await uiReady(page);

    const sidebar = page.locator('#rdSidebar');
    const toggle = page.locator('.rd-sidebar__toggle');
    await expect(sidebar).toHaveAttribute('aria-hidden', 'true');
    await expect(sidebar).toHaveAttribute('inert', '');

    await toggle.click();
    await expect(sidebar).toHaveAttribute('aria-hidden', 'false');
    await expect(sidebar).not.toHaveAttribute('inert', '');
    const close = sidebar.getByRole('button', { name: 'Close navigation' });
    await expect(close).toBeFocused();

    await close.click();
    await expect(sidebar).toHaveAttribute('aria-hidden', 'true');
    await expect(toggle).toBeFocused();

    await toggle.click();
    await page.keyboard.press('Escape');
    await expect(sidebar).toHaveAttribute('aria-hidden', 'true');
    await expect(sidebar).toHaveAttribute('inert', '');
    await expect(toggle).toBeFocused();
});

test('a sidebar group collapses and expands with the mouse and the keyboard', async ({ page }, testInfo) => {
    test.skip(!testInfo.project.name.startsWith('desktop'), 'Pointer and keyboard coverage runs on the desktop viewport.');

    await signIn(page);
    await uiReady(page);

    // The dashboard lives in Home, so People starts closed: only the branch you are in is open.
    const people = page.getByRole('button', { name: 'People', exact: true });
    const users = page.getByRole('link', { name: 'Users', exact: true });
    await expect(people).toHaveAttribute('aria-expanded', 'false');
    await expect(users).toBeHidden();

    await people.click();
    await expect(people).toHaveAttribute('aria-expanded', 'true');
    await expect(users).toBeVisible();

    await people.click();
    await expect(people).toHaveAttribute('aria-expanded', 'false');
    await expect(users).toBeHidden();

    // A button responds to Enter and Space natively; nothing is bound to a key handler.
    await people.focus();
    await page.keyboard.press('Enter');
    await expect(people).toHaveAttribute('aria-expanded', 'true');
    await page.keyboard.press('Space');
    await expect(people).toHaveAttribute('aria-expanded', 'false');
});

test('a group choice survives a reload and the current page always opens its group', async ({ page }, testInfo) => {
    test.skip(!testInfo.project.name.startsWith('desktop'), 'Desktop coverage exercises persistent grouped navigation.');

    await signIn(page);
    await uiReady(page);

    const devices = page.getByRole('button', { name: 'Devices', exact: true });
    await expect(devices).toHaveAttribute('aria-expanded', 'false');
    await devices.click();
    await expect(devices).toHaveAttribute('aria-expanded', 'true');

    await page.reload({ waitUntil: 'domcontentloaded' });
    await uiReady(page);
    await expect(page.getByRole('button', { name: 'Devices', exact: true })).toHaveAttribute('aria-expanded', 'true');

    await page.goto('/admin/devices', { waitUntil: 'domcontentloaded' });
    await uiReady(page);
    const activeDevices = page.getByRole('button', { name: 'Devices', exact: true });
    await expect(activeDevices).toHaveAttribute('aria-expanded', 'true');
    await expect(page.locator('.rd-nav__item[aria-current="page"]')).toContainText('All devices');

    // Collapsing the branch you are in is allowed for the session, but a reload reopens it: the
    // menu never hides the page the operator is looking at.
    await activeDevices.click();
    await expect(activeDevices).toHaveAttribute('aria-expanded', 'false');
    await page.reload({ waitUntil: 'domcontentloaded' });
    await uiReady(page);
    await expect(page.getByRole('button', { name: 'Devices', exact: true })).toHaveAttribute('aria-expanded', 'true');
});

test('the sidebar filter finds a page by the name it used to have', async ({ page }, testInfo) => {
    test.skip(!testInfo.project.name.startsWith('desktop'), 'The filter box is a desktop scanning aid.');

    await signIn(page);
    await uiReady(page);

    const filter = page.getByLabel('Find a page');

    // "Strategies" is the RustDesk term for Device policies and is no longer a menu label.
    await filter.fill('strategies');
    await expect(page.locator('.rd-nav__group:not([hidden])')).toHaveCount(1);
    const devicePolicies = page.getByRole('link', { name: /Device policies/ });
    await expect(devicePolicies).toBeVisible();
    await expect(devicePolicies.locator('.rd-nav__item-hint')).toHaveText('Previously: Strategies');
    await expect(devicePolicies.locator('.rd-nav__item-hint')).toBeVisible();

    await filter.fill('zzzz');
    await expect(page.locator('[data-nav-empty]')).toBeVisible();
    await expect(page.locator('.rd-nav__group:not([hidden])')).toHaveCount(0);

    await filter.fill('');
    await expect(page.locator('[data-nav-empty]')).toBeHidden();
    await expect(page.locator('.rd-nav__group[hidden]')).toHaveCount(0);
});

test('the grouped sidebar opens on mobile', async ({ page }, testInfo) => {
    test.skip(testInfo.project.name !== 'mobile-dark', 'The off-canvas navigation is used below 992px.');

    await signIn(page);
    await uiReady(page);

    await page.locator('.rd-sidebar__toggle').click();
    const sidebar = page.locator('#rdSidebar');
    await expect(sidebar).toHaveAttribute('aria-hidden', 'false');
    const devices = sidebar.getByRole('button', { name: 'Devices', exact: true });
    await expect(devices).toBeVisible();
    await devices.click();
    await expect(sidebar.getByRole('link', { name: /All devices/ })).toBeVisible();

    await page.getByLabel('Find a page').fill('policies');
    await expect(sidebar.getByRole('link', { name: /Device policies/ })).toBeVisible();
});

test('implicit form submission still requires the shared confirmation dialog', async ({ page }) => {
    await signIn(page);
    await uiReady(page);

    await page.evaluate(() => {
        const form = document.createElement('form');
        form.method = 'GET';
        form.action = '/admin';
        form.innerHTML = '<input name="confirmation_probe" aria-label="Confirmation probe">' +
            '<button type="submit" data-confirm="Continue with the probe?">Continue</button>';
        document.querySelector('main')?.appendChild(form);
    });

    await page.getByRole('textbox', { name: 'Confirmation probe' }).focus();
    await page.keyboard.press('Enter');
    await expect(page.getByRole('dialog', { name: 'Confirm action' })).toBeVisible();
    await expect(page).not.toHaveURL(/confirmation_probe/);
    await page.getByRole('button', { name: 'Cancel' }).click();
    await expect(page.getByRole('textbox', { name: 'Confirmation probe' })).toBeFocused();
});

test('live forms retain their label and newer edits made while saving', async ({ page }) => {
    let releaseSaveResponse = () => {};
    const saveResponseGate = new Promise<void>((resolve) => {
        releaseSaveResponse = resolve;
    });

    await page.route('**/admin/settings/smtp', async (route) => {
        await saveResponseGate;
        await route.fulfill({ status: 200, contentType: 'application/json', body: '{}' });
    });

    await signIn(page);
    await page.goto('/admin/settings', { waitUntil: 'domcontentloaded' });
    await uiReady(page);

    const form = page.locator('form[data-url$="/admin/settings/smtp"]');
    const save = form.locator('button.rd-btn--save');
    await expect(save).toHaveText('Save SMTP');
    await form.locator('#host').fill('smtp-before-save.example');
    await expect(save).toHaveAttribute('data-state', 'dirty');

    const response = page.waitForResponse((candidate) => candidate.url().endsWith('/admin/settings/smtp'));
    await save.click({ noWaitAfter: true });
    await expect(save).toHaveAttribute('data-state', 'saving');
    await form.locator('#username').fill('edited-during-save');
    releaseSaveResponse();
    await response;

    await expect(save).toHaveAttribute('data-state', 'dirty');
    await expect(save).toHaveText('Save SMTP');
});

test('clipboard fallback returns focus to the copy control', async ({ page }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop-dark', 'One browser project covers the shared clipboard fallback.');

    await signIn(page);
    await uiReady(page);
    await page.evaluate(() => {
        Object.defineProperty(navigator, 'clipboard', { configurable: true, value: undefined });
        document.execCommand = () => true;
        const source = document.createElement('textarea');
        source.id = 'copy-focus-source';
        source.value = 'copy probe';
        const button = document.createElement('button');
        button.type = 'button';
        button.textContent = 'Copy probe';
        button.setAttribute('data-copy', '#copy-focus-source');
        document.querySelector('main')?.append(source, button);
    });

    const copy = page.getByRole('button', { name: 'Copy probe' });
    await copy.click();
    await expect(copy).toBeFocused();
    await expect(page.locator('.rd-toast')).toContainText('Copied to clipboard');
});

test('the setup guide lists the steps in order and leads to the page for one of them', async ({ page }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop-dark', 'A read-only walkthrough; one project is enough.');

    await signIn(page);

    await page.goto('/admin/setup', { waitUntil: 'domcontentloaded' });
    await uiReady(page);
    await expect(page.locator('.rd-page-header__title')).toHaveText('Setup guide');

    const steps = page.locator('ol > li');
    expect(await steps.count()).toBeGreaterThan(4);
    await expect(page.getByRole('heading', { name: 'Server connection details' })).toBeVisible();
    await expect(page.getByText(/\d+ of \d+ required steps done/)).toBeVisible();
    await expectNoPageOverflow(page);

    // The two-factor step is the one target page every console user may open.
    await page.getByRole('link', { name: 'Open two-factor settings' }).click();
    await page.waitForURL(/\/admin\/2fa\?from=setup$/, { waitUntil: 'domcontentloaded' });
    await page.getByRole('link', { name: 'Back to setup guide' }).click();
    await page.waitForURL(/\/admin\/setup$/, { waitUntil: 'domcontentloaded' });
});

test('flagship pages contain wide content without page-level overflow', async ({ page }, testInfo) => {
    await signIn(page);
    for (const path of ['/admin', '/admin/setup', '/admin/devices', '/admin/client-config', '/admin/ldap', '/admin/2fa']) {
        await page.goto(path, { waitUntil: 'domcontentloaded' });
        await expect(page.locator('.rd-page-header')).toBeVisible();
        await expectNoPageOverflow(page);
    }

    if (testInfo.project.name === 'mobile-dark') {
        await page.setViewportSize({ width: 320, height: 800 });
        // The narrowest viewport, and the one where the console bar carries an extra link back
        // to the setup guide.
        for (const path of ['/admin', '/admin/setup', '/admin/devices', '/admin/client-config', '/admin/ldap', '/admin/2fa?from=setup']) {
            await page.goto(path, { waitUntil: 'domcontentloaded' });
            await expect(page.locator('.rd-page-header')).toBeVisible();
            await expectNoPageOverflow(page);
        }
    }
});

test('sso role mapping screen creates a mapping and shows it in the list', async ({ page }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop-dark', 'One project is enough for a CRUD walkthrough.');

    await signIn(page);

    // A mapping needs a role to point at, so create one first.
    const roleName = `E2E Mapping Target ${Date.now()}`;
    await page.goto('/admin/roles/create', { waitUntil: 'domcontentloaded' });
    await uiReady(page);
    await page.fill('#name', roleName);
    // The role form defaults to the global type, which a mapping deliberately cannot target
    // unless the server opts in. Pick a delegated type so this test exercises the normal path.
    await page.selectOption('#type', 'individual');
    await page.getByRole('button', { name: /create role/i }).click();
    await page.waitForURL(/\/admin\/roles$/, { waitUntil: 'domcontentloaded' });

    await page.goto('/admin/sso-role-mappings', { waitUntil: 'domcontentloaded' });
    await uiReady(page);
    await expect(page.locator('.rd-page-header__title')).toHaveText('SSO role mapping');
    await expectNoPageOverflow(page);

    await page.getByRole('link', { name: /new mapping/i }).click();
    await page.waitForURL(/\/admin\/sso-role-mappings\/create$/, { waitUntil: 'domcontentloaded' });
    await uiReady(page);

    const groupDn = `cn=e2e-${Date.now()},cn=groups,dc=example,dc=com`;
    await page.selectOption('#provider_kind', 'ldap');
    await page.fill('#provider_key', 'e2e-directory');
    await page.fill('#group_value', groupDn);
    await page.selectOption('#admin_role_id', { label: roleName });
    await page.getByRole('button', { name: /create mapping/i }).click();

    await page.waitForURL(/\/admin\/sso-role-mappings$/, { waitUntil: 'domcontentloaded' });
    await uiReady(page);
    await expect(page.locator('.rd-table')).toContainText(groupDn);
    await expect(page.locator('.rd-table')).toContainText(roleName);
    await expectNoPageOverflow(page);
});

test('a global role cannot be selected as a mapping target while the opt-in is off', async ({ page }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop-dark', 'Server-configuration dependent; one project suffices.');

    await signIn(page);

    const roleName = `E2E Global ${Date.now()}`;
    await page.goto('/admin/roles/create', { waitUntil: 'domcontentloaded' });
    await uiReady(page);
    await page.fill('#name', roleName);
    await page.selectOption('#type', 'global');
    await page.getByRole('button', { name: /create role/i }).click();
    await page.waitForURL(/\/admin\/roles$/, { waitUntil: 'domcontentloaded' });

    await page.goto('/admin/sso-role-mappings/create', { waitUntil: 'domcontentloaded' });
    await uiReady(page);

    // The default build ships SSO_ROLE_MAPPING_ALLOW_GLOBAL unset, so the option must be inert.
    const globalOption = page.locator('#admin_role_id option', { hasText: roleName });
    await expect(globalOption).toBeDisabled();
});

test('connection rules: pick a subject and device, save, and check the tester', async ({ page, request }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop-dark', 'One project is enough for a CRUD walkthrough.');

    // A device must be known for the rule target and the tester. The e2e environment has
    // auto-registration on, so one heartbeat is enough.
    const deviceId = `e2e-rule-${Date.now()}`;
    const heartbeat = await request.post('/api/heartbeat', {
        data: { id: deviceId, uuid: `${deviceId}-uuid`, modified_at: 0 },
    });
    expect(heartbeat.ok()).toBeTruthy();

    await signIn(page);
    await page.goto('/admin/control-roles/create', { waitUntil: 'domcontentloaded' });
    await uiReady(page);

    const roleName = `E2E Read-only ${Date.now()}`;
    await page.fill('#name', roleName);
    await page.check('input[name="perms[]"][value="clipboard"]');
    await page.getByRole('button', { name: /create control role/i }).click();
    await page.waitForURL(/\/admin\/control-roles$/, { waitUntil: 'domcontentloaded' });
    await uiReady(page);
    await expect(page.locator('.rd-callout--warning')).toContainText('Not enforced yet');

    await page.goto('/admin/access-rules/create', { waitUntil: 'domcontentloaded' });
    await uiReady(page);

    const ruleName = `E2E Rule ${Date.now()}`;
    await page.fill('#name', ruleName);
    await page.fill('#priority', '1');
    await page.fill('#subject_user', 'admin');
    await page.locator('.rd-combo__menu.is-open .rd-combo__item').first().click();
    await expect(page.locator('#subject_user_id')).not.toHaveValue('');

    await page.check('input[name="target_scope"][value="device"]');
    await page.fill('#target_device', deviceId);
    await page.locator('.rd-combo__menu.is-open .rd-combo__item').first().click();
    await expect(page.locator('#target_device_id')).not.toHaveValue('');

    await page.selectOption('#control_role_id', { label: roleName });
    await page.getByRole('button', { name: /create rule/i }).click();
    await page.waitForURL(/\/admin\/access-rules$/, { waitUntil: 'domcontentloaded' });
    await uiReady(page);

    const row = page.locator('.rd-table tbody tr', { hasText: ruleName });
    await expect(row).toContainText('Allow');
    await expect(row).toContainText(roleName);
    await expectNoPageOverflow(page);

    // The tester runs the enforcement evaluator, so this is the decision the server would act on.
    const testerUserCombo = page.locator('[data-access-tester] .rd-combo').nth(0);
    const testerDeviceCombo = page.locator('[data-access-tester] .rd-combo').nth(1);

    await page.fill('#test_user', 'admin');
    await testerUserCombo.locator('.rd-combo__menu.is-open .rd-combo__item').first().click();
    await page.fill('#test_device', deviceId);
    await testerDeviceCombo.locator('.rd-combo__menu.is-open .rd-combo__item').first().click();
    await page.getByRole('button', { name: /check access/i }).click();

    const verdict = page.locator('[data-access-tester-result] .rd-callout');
    await expect(verdict).toContainText('Allowed');
    await expect(verdict).toContainText(ruleName);

    await row.getByRole('button', { name: /delete rule/i }).click();
    await expect(page.getByRole('dialog', { name: 'Confirm action' })).toBeVisible();
    await page.getByRole('button', { name: /^confirm$/i }).click();
    await page.waitForURL(/\/admin\/access-rules$/, { waitUntil: 'domcontentloaded' });
    await expect(page.locator('.rd-table tbody tr', { hasText: ruleName })).toHaveCount(0);
});
