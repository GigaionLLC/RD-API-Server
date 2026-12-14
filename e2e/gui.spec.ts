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

// Console writes that can mint a credential or change who may sign in ask for one factor again.
// Proving it once covers the next ten minutes, which is the whole of one test.
async function confirmSensitiveAction(page: Page) {
    await page.goto('/admin/confirm', { waitUntil: 'domcontentloaded' });
    await page.fill('#confirm-password', PASS);
    await Promise.all([
        page.waitForURL(/\/admin$/, { waitUntil: 'domcontentloaded' }),
        page.getByRole('button', { name: /confirm/i }).click({ noWaitAfter: true }),
    ]);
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
    await expect(page.locator('.rd-strategy-pane[data-pane="security"] .rd-strategy-section__title', { hasText: /^Permissions$/ })).toBeVisible();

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
    await page.getByRole('tab', { name: 'Custom', exact: true }).click();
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

    // Bulk delete is the one irreversible action, so it asks for the word to be typed instead of
    // a yes/no dialog. The button stays disabled until it matches exactly.
    await page.getByRole('button', { name: 'Delete', exact: true }).click();
    const deleteDialog = page.getByRole('dialog', { name: 'Delete devices' });
    await expect(deleteDialog).toBeVisible();
    const runDelete = deleteDialog.getByRole('button', { name: 'Delete devices' });
    await expect(runDelete).toBeDisabled();
    await deleteDialog.locator('#bulkDeleteConfirm').fill('delete');
    await expect(runDelete).toBeDisabled();
    await deleteDialog.locator('#bulkDeleteConfirm').fill('DELETE');
    await expect(runDelete).toBeEnabled();
    await deleteDialog.getByRole('button', { name: 'Cancel' }).click();
    await expect(page.locator('#bulkForm')).toBeVisible();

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

test('deleting a user demands the account name before the dialog will act', async ({ page }, testInfo) => {
    // The created account is deleted by the test itself, so no project leaves rows behind.
    const username = `e2e-confirm-${testInfo.project.name}`;

    await signIn(page);
    await page.goto('/admin/users/create', { waitUntil: 'domcontentloaded' });
    await uiReady(page);
    await page.fill('#username', username);
    // Twelve characters: the field is length-checked in the browser before the form submits.
    await page.fill('#password', 'secret123456');
    await Promise.all([
        page.waitForURL(/\/admin\/users$/, { waitUntil: 'domcontentloaded' }),
        page.getByRole('button', { name: 'Create user' }).click({ noWaitAfter: true }),
    ]);

    await page.getByRole('button', { name: `Delete ${username}` }).click();
    const dialog = page.getByRole('dialog', { name: 'Delete user' });
    await expect(dialog).toBeVisible();

    // The dialog names the object and lists what goes with it, including the count of devices.
    await expect(dialog).toContainText(`Delete the account “${username}”?`);
    await expect(dialog.locator('[data-rd-confirm-effects]')).toContainText('This cannot be undone.');

    const accept = dialog.getByRole('button', { name: 'Delete user' });
    const typed = dialog.getByRole('textbox', { name: /Type .* to confirm/ });
    await expect(typed).toBeVisible();
    await expect(accept).toBeDisabled();

    // A near miss stays blocked: the name is compared exactly.
    await typed.fill(username.toUpperCase());
    await expect(accept).toBeDisabled();
    await typed.fill(username);
    await expect(accept).toBeEnabled();

    await Promise.all([
        page.waitForURL(/\/admin\/users$/, { waitUntil: 'domcontentloaded' }),
        accept.click({ noWaitAfter: true }),
    ]);
    await expect(page.locator('tbody tr', { hasText: username })).toHaveCount(0);
});

test('device filters live in the URL and the slash shortcut reaches the search', async ({ page, request }, testInfo) => {
    // Nine digits, so the grouped display is three groups of three and the two devices cannot
    // collide with a row another project created.
    const mine = String(randomInt(100_000_000, 999_999_999));
    const other = String(randomInt(100_000_000, 999_999_999));
    const grouped = `${mine.slice(0, 3)} ${mine.slice(3, 6)} ${mine.slice(6)}`;

    for (const [id, hostname] of [[mine, `filter-mine-${testInfo.project.name}`], [other, `filter-other-${testInfo.project.name}`]]) {
        // sysinfo is what stores an inventory; the heartbeat alone only marks the device online.
        const inventory = await request.post('/api/sysinfo', {
            data: { id, uuid: id, hostname, os: 'Windows 11', version: '1.4.9' },
        });
        expect(inventory.ok()).toBeTruthy();
        expect(await inventory.text()).toContain('SYSINFO_UPDATED');
    }

    await signIn(page);
    await page.goto('/admin/devices', { waitUntil: 'domcontentloaded' });
    await uiReady(page);

    // `/` focuses the search from the page and leaves no stray slash behind, then gets out of
    // the way of anyone already typing in a field. The heading is the neutral place to start
    // from: a click anywhere else could already be inside a form control.
    await page.locator('.rd-page-header__title').click();
    await expect(page.locator('#deviceSearch')).not.toBeFocused();
    await page.keyboard.press('/');
    await expect(page.locator('#deviceSearch')).toBeFocused();
    await expect(page.locator('#deviceSearch')).toHaveValue('');
    await page.keyboard.type('typed-while-focused');
    await expect(page.locator('#deviceSearch')).toHaveValue('typed-while-focused');
    await page.keyboard.press('/');
    await expect(page.locator('#deviceSearch')).toHaveValue('typed-while-focused/');

    await page.fill('#deviceSearch', mine);
    await Promise.all([
        page.waitForURL(/[?&]q=/, { waitUntil: 'domcontentloaded' }),
        page.keyboard.press('Enter'),
    ]);

    // A toolbar filter comes back as a query parameter, next to the search that is already set.
    await Promise.all([
        page.waitForURL(/os=Windows/, { waitUntil: 'domcontentloaded' }),
        page.selectOption('#deviceOs', 'Windows 11'),
    ]);
    let url = new URL(page.url());
    expect(url.searchParams.get('q')).toBe(mine);
    expect(url.searchParams.get('os')).toBe('Windows 11');

    // The server applied it: the searched device is the only match, the other one is filtered out.
    await expect(page.locator('tbody tr', { hasText: `filter-mine-${testInfo.project.name}` })).toHaveCount(1);
    await expect(page.locator('tbody tr', { hasText: `filter-other-${testInfo.project.name}` })).toHaveCount(0);

    // The ID is shown grouped in threes and copied unbroken.
    await page.context().grantPermissions(['clipboard-read', 'clipboard-write']);
    const row = page.locator('tbody tr', { hasText: `filter-mine-${testInfo.project.name}` }).first();
    await expect(row.locator('.rd-peer-id__value')).toHaveText(grouped);
    await row.locator('.rd-peer-id__copy').click();
    expect(await page.evaluate(() => navigator.clipboard.readText())).toBe(mine);

    // A value the toolbar could not have offered is ignored rather than applied invisibly: the
    // select reads "Any OS" and the summary counts no filter, even though the URL asked for one.
    await page.goto('/admin/devices?os=Plan%209&seen=999d', { waitUntil: 'domcontentloaded' });
    await uiReady(page);
    await expect(page.locator('#deviceOs')).toHaveValue('');
    await expect(page.locator('#deviceSeen')).toHaveValue('');
    await expect(page.locator('.rd-summary__item--warning')).toContainText('None');

    // A filtered miss explains the filters; an unfiltered fleet still offers the setup path.
    await page.goto('/admin/devices?q=no-such-device-at-all', { waitUntil: 'domcontentloaded' });
    await uiReady(page);
    await expect(page.getByText('No devices match these filters')).toBeVisible();
    await expect(page.getByRole('link', { name: 'Reset filters' }).first()).toBeVisible();
    await expectNoPageOverflow(page);
});

test('live forms retain their label and newer edits made while saving', async ({ page }) => {
    let releaseSaveResponse = () => {};
    const saveResponseGate = new Promise<void>((resolve) => {
        releaseSaveResponse = resolve;
    });

    // The save is intercepted, so the seeded administrator is never actually changed.
    await page.route(/\/admin\/users\/\d+$/, async (route) => {
        if (route.request().method() !== 'PUT') {
            await route.continue();
            return;
        }
        await saveResponseGate;
        await route.fulfill({ status: 200, contentType: 'application/json', body: '{}' });
    });

    await signIn(page);
    await page.goto('/admin/users/1/edit', { waitUntil: 'domcontentloaded' });
    await uiReady(page);

    const form = page.locator('form.rd-liveform[data-url*="/admin/users/"]').first();
    const save = form.locator('button.rd-btn--save');
    const label = (await save.innerText()).trim();
    await form.locator('#display_name').fill('Before save');
    await expect(save).toHaveAttribute('data-state', 'dirty');

    const response = page.waitForResponse((candidate) => candidate.request().method() === 'PUT' && /\/admin\/users\/\d+$/.test(candidate.url()));
    await save.click({ noWaitAfter: true });
    await expect(save).toHaveAttribute('data-state', 'saving');
    await form.locator('#note').fill('edited-during-save');
    releaseSaveResponse();
    await response;

    await expect(save).toHaveAttribute('data-state', 'dirty');
    await expect(save).toHaveText(label);
});

test('settings tabs switch in place and the unsaved bar counts, saves and discards', async ({ page }, testInfo) => {
    // Saving the raw grid replaces the whole stored set, so one project owns this test.
    test.skip(testInfo.project.name !== 'desktop-dark', 'The raw key/value save is global state.');

    await signIn(page);
    await page.goto('/admin/settings', { waitUntil: 'domcontentloaded' });
    await uiReady(page);

    const bar = page.locator('[data-rd-savebar]');
    await expect(page.getByRole('tab', { name: 'General' })).toHaveAttribute('aria-selected', 'true');
    await expect(page.getByText('RustDesk connection')).toBeVisible();
    await expect(bar).toBeHidden();

    // Arrow keys move between tabs; the URL hash follows so the tab can be linked.
    await page.getByRole('tab', { name: 'General' }).focus();
    await page.keyboard.press('ArrowRight');
    await expect(page.getByRole('tab', { name: 'E-mail' })).toHaveAttribute('aria-selected', 'true');
    await expect(page).toHaveURL(/#email$/);
    await expect(page.locator('#settings-pane-general')).toBeHidden();

    // Pick a field the environment does not pin in this run (pinned fields are disabled).
    const editable = page.locator('#smtpForm input.rd-input:not([disabled]):not([type="password"])').first();
    await editable.fill('e2e-unsaved@example.com');
    await expect(bar).toBeVisible();
    await expect(bar).toContainText('1 unsaved change');

    await page.getByRole('tab', { name: 'Advanced' }).click();
    await page.getByRole('button', { name: 'Add setting' }).click();
    await page.getByRole('textbox', { name: 'Setting key' }).last().fill('e2e.probe');
    await page.getByRole('textbox', { name: 'Setting value' }).last().fill('on');
    await expect(bar).toContainText('2 unsaved changes');

    await bar.getByRole('button', { name: 'Discard' }).click();
    await expect(bar).toBeHidden();
    await expect(editable).not.toHaveValue('e2e-unsaved@example.com');
    expect(await page.locator('input[name="setting_keys[]"]').evaluateAll(
        (inputs) => inputs.map((input) => (input as HTMLInputElement).value),
    )).not.toContain('e2e.probe');

    await page.getByRole('button', { name: 'Add setting' }).click();
    await page.getByRole('textbox', { name: 'Setting key' }).last().fill('e2e.probe');
    await page.getByRole('textbox', { name: 'Setting value' }).last().fill('on');
    const saved = page.waitForResponse((candidate) => candidate.request().method() === 'PUT' && candidate.url().endsWith('/admin/settings'));
    await bar.getByRole('button', { name: 'Save' }).click();
    expect((await saved).ok()).toBeTruthy();
    await expect(bar).toBeHidden();

    await page.reload({ waitUntil: 'domcontentloaded' });
    await uiReady(page);
    await expect(page.getByRole('tab', { name: 'Advanced' })).toHaveAttribute('aria-selected', 'true');
    expect(await page.locator('input[name="setting_keys[]"]').evaluateAll(
        (inputs) => inputs.map((input) => (input as HTMLInputElement).value),
    )).toContain('e2e.probe');

    // Clean up so parallel projects start from the same state.
    const rows = page.locator('[data-setting-row]').filter({ has: page.locator('input[name="setting_keys[]"]') });
    const count = await rows.count();
    for (let i = count - 1; i >= 0; i--) {
        if ((await rows.nth(i).locator('input[name="setting_keys[]"]').inputValue()) === 'e2e.probe') {
            await rows.nth(i).getByRole('button', { name: 'Remove setting' }).click();
        }
    }
    const cleaned = page.waitForResponse((candidate) => candidate.request().method() === 'PUT' && candidate.url().endsWith('/admin/settings'));
    await bar.getByRole('button', { name: 'Save' }).click();
    expect((await cleaned).ok()).toBeTruthy();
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
    await confirmSensitiveAction(page);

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
    await confirmSensitiveAction(page);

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
