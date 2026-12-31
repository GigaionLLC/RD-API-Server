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

async function signOut(page: Page) {
    await page.evaluate(() => {
        const form = document.querySelector('form[action="/admin/logout"]');
        if (form instanceof HTMLFormElement) {
            form.submit();
        }
    });
    await page.waitForURL(/\/admin\/login/, { waitUntil: 'domcontentloaded' });
}

/**
 * Install a discoverable platform authenticator through CDP WebAuthn. The same virtual
 * authenticator answers the registration prompt and later the passwordless sign-in prompt.
 */
async function addVirtualAuthenticator(page: Page) {
    const client = await page.context().newCDPSession(page);
    await client.send('WebAuthn.enable');
    const { authenticatorId } = await client.send('WebAuthn.addVirtualAuthenticator', {
        options: {
            protocol: 'ctap2',
            transport: 'internal',
            hasResidentKey: true,
            hasUserVerification: true,
            isUserVerified: true,
            automaticPresenceSimulation: true,
        },
    });

    return { client, authenticatorId };
}

test('registering a passkey and signing in with it passwordless works end to end', async ({ page }, testInfo) => {
    const { client, authenticatorId } = await addVirtualAuthenticator(page);
    const passkeyName = `E2E passkey ${testInfo.project.name}`;

    try {
        await signIn(page);
        await page.goto('/admin/2fa', { waitUntil: 'domcontentloaded' });

        await page.locator('#passkey-new-name').fill(passkeyName);
        await Promise.all([
            page.waitForURL(/\/admin\/2fa$/, { waitUntil: 'domcontentloaded' }),
            page.locator('[data-passkey-add]').click(),
        ]);

        const storedRow = page.locator('[data-passkey-row]').filter({
            has: page.locator(`input[name="name"][value="${passkeyName}"]`),
        });
        await expect(storedRow).toHaveCount(1);

        await signOut(page);
        await page.goto('/admin/login', { waitUntil: 'domcontentloaded' });

        await client.send('WebAuthn.setAutomaticPresenceSimulation', { authenticatorId, enabled: true });
        await client.send('WebAuthn.setUserVerified', { authenticatorId, isUserVerified: true });
        const passkeyButton = page.locator('#passkeySignIn');
        await expect(passkeyButton).toBeVisible();
        await Promise.all([
            page.waitForURL(/\/admin$/, { waitUntil: 'domcontentloaded' }),
            passkeyButton.click(),
        ]);
        await expect(page.getByRole('heading', { name: 'Dashboard' })).toBeVisible();

        // Leave the shared seed account without an extra passkey for the next project run.
        await page.goto('/admin/2fa', { waitUntil: 'domcontentloaded' });
        const row = page.locator('[data-passkey-row]').filter({
            has: page.locator(`input[name="name"][value="${passkeyName}"]`),
        });
        await row.locator('[data-passkey-remove]').click();
        await expect(page.locator('#rdConfirmDialog')).toBeVisible();
        await Promise.all([
            page.waitForURL(/\/admin\/2fa$/, { waitUntil: 'domcontentloaded' }),
            page.locator('#rdConfirmDialog [data-rd-confirm-accept]').click(),
        ]);
        await expect(page.locator('[data-passkey-row]').filter({
            has: page.locator(`input[name="name"][value="${passkeyName}"]`),
        })).toHaveCount(0);
    } finally {
        await client.send('WebAuthn.removeVirtualAuthenticator', { authenticatorId });
    }
});
