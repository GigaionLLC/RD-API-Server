import { test, expect, Page } from '@playwright/test';
import { createHmac, randomBytes } from 'node:crypto';

const USER = process.env.E2E_ADMIN_USER || 'admin';
const PASS = process.env.E2E_ADMIN_PASS || 'admin12345678';

async function signIn(page: Page, username = USER, password = PASS) {
    await page.goto('/admin/login', { waitUntil: 'domcontentloaded' });
    await page.fill('#username', username);
    await page.fill('#password', password);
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
 * Record the raw DOMException from navigator.credentials so a Chromium permissions-policy
 * refusal is visible in the test failure instead of only the page's friendly message.
 */
async function captureWebAuthnErrors(page: Page) {
    await page.addInitScript(() => {
        const errors: Array<{ method: string; name: string; message: string }> = [];
        (window as any).__webauthnErrors = errors;
        for (const method of ['get', 'create'] as const) {
            const original = (navigator.credentials as any)[method];
            if (typeof original !== 'function') {
                continue;
            }
            (navigator.credentials as any)[method] = function (...args: any[]) {
                return original.apply(navigator.credentials, args).catch((error: any) => {
                    errors.push({
                        method,
                        name: String(error?.name ?? ''),
                        message: String(error?.message ?? ''),
                    });
                    throw error;
                });
            };
        }
    });
}

async function lastWebAuthnError(page: Page) {
    return page.evaluate(() => {
        const errors = (window as any).__webauthnErrors;
        return Array.isArray(errors) && errors.length > 0 ? errors[errors.length - 1] : null;
    });
}

async function expectCeremony(page: Page, action: () => Promise<void>, url: RegExp) {
    try {
        await Promise.all([
            page.waitForURL(url, { waitUntil: 'domcontentloaded', timeout: 15_000 }),
            action(),
        ]);
    } catch (error) {
        const browserError = await lastWebAuthnError(page);
        const pageError = (await page.locator('.rd-help--error, .rd-toast--error').first().textContent().catch(() => '')) || '';
        throw new Error(
            `WebAuthn ceremony failed. Browser error: ${JSON.stringify(browserError)}; page error: ${JSON.stringify(pageError.trim())}`,
            { cause: error },
        );
    }
}

/**
 * Install a discoverable platform authenticator through CDP WebAuthn. The same virtual
 * authenticator answers registration and all three sign-in prompts (passwordless, second
 * factor and confirm-it-is-you).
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

async function registerPasskey(page: Page, name: string) {
    await page.goto('/admin/2fa', { waitUntil: 'domcontentloaded' });
    await page.locator('#passkey-new-name').fill(name);
    await expectCeremony(page, () => page.locator('[data-passkey-add]').click(), /\/admin\/2fa$/);
    await expect(passkeyRow(page, name)).toHaveCount(1);
}

function passkeyRow(page: Page, name: string) {
    return page.locator('[data-passkey-row]').filter({
        has: page.locator(`input[name="name"][value="${name}"]`),
    });
}

async function removePasskey(page: Page, name: string) {
    await page.goto('/admin/2fa', { waitUntil: 'domcontentloaded' });
    const row = passkeyRow(page, name);
    await expect(row).toHaveCount(1);
    await row.locator('[data-passkey-remove]').click();
    await expect(page.locator('#rdConfirmDialog')).toBeVisible();
    await Promise.all([
        page.waitForURL(/\/admin\/2fa$/, { waitUntil: 'domcontentloaded' }),
        page.locator('#rdConfirmDialog [data-rd-confirm-accept]').click(),
    ]);
    await expect(passkeyRow(page, name)).toHaveCount(0);
}

function base32Decode(value: string): Buffer {
    const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    const clean = value.toUpperCase().replace(/[^A-Z2-7]/g, '');
    let bits = 0;
    let acc = 0;
    const out: number[] = [];
    for (const ch of clean) {
        acc = (acc << 5) | alphabet.indexOf(ch);
        bits += 5;
        if (bits >= 8) {
            out.push((acc >>> (bits - 8)) & 0xff);
            bits -= 8;
        }
    }
    return Buffer.from(out);
}

function totp(secret: string): string {
    const counter = Math.floor(Date.now() / 1000 / 30);
    const time = Buffer.alloc(8);
    time.writeUInt32BE(Math.floor(counter / 0x100000000), 0);
    time.writeUInt32BE(counter >>> 0, 4);
    const digest = createHmac('sha1', base32Decode(secret)).update(time).digest();
    const offset = digest[digest.length - 1] & 0x0f;
    const code = (digest.readUInt32BE(offset) & 0x7fffffff) % 1_000_000;
    return String(code).padStart(6, '0');
}

test('registering a passkey and signing in with it passwordless works end to end', async ({ page }, testInfo) => {
    await captureWebAuthnErrors(page);
    const { client, authenticatorId } = await addVirtualAuthenticator(page);
    const passkeyName = `E2E passkey ${testInfo.project.name}`;

    try {
        await signIn(page);
        await registerPasskey(page, passkeyName);
        await signOut(page);

        await page.goto('/admin/login', { waitUntil: 'domcontentloaded' });
        const passkeyButton = page.locator('#passkeySignIn');
        await expect(passkeyButton).toBeVisible();
        await expectCeremony(page, () => passkeyButton.click(), /\/admin$/);
        await expect(page.getByRole('heading', { name: 'Dashboard' })).toBeVisible();

        await removePasskey(page, passkeyName);
    } finally {
        await client.send('WebAuthn.removeVirtualAuthenticator', { authenticatorId }).catch(() => undefined);
    }
});

test('confirming a sensitive action with a passkey works end to end', async ({ page }, testInfo) => {
    await captureWebAuthnErrors(page);
    const { client, authenticatorId } = await addVirtualAuthenticator(page);
    const passkeyName = `E2E confirm ${testInfo.project.name}`;

    try {
        await signIn(page);
        await registerPasskey(page, passkeyName);
        await page.goto('/admin/confirm', { waitUntil: 'domcontentloaded' });
        await expect(page.getByRole('heading', { name: /Confirm it's you/ })).toBeVisible();

        const confirmButton = page.locator('#confirmPasskey');
        await expect(confirmButton).toBeVisible();
        await expectCeremony(page, () => confirmButton.click(), /\/admin$/);
        await expect(page.getByRole('heading', { name: 'Dashboard' })).toBeVisible();

        await removePasskey(page, passkeyName);
    } finally {
        await client.send('WebAuthn.removeVirtualAuthenticator', { authenticatorId }).catch(() => undefined);
    }
});

test('a passkey satisfies the second factor after the password', async ({ page }, testInfo) => {
    await captureWebAuthnErrors(page);
    const { client, authenticatorId } = await addVirtualAuthenticator(page);
    const suffix = randomBytes(4).toString('hex');
    const username = `e2e-passkey-2fa-${testInfo.project.name}-${suffix}`;
    const password = 'E2E-Passkey-2fa-2026!';
    const passkeyName = `E2E 2fa ${testInfo.project.name}`;

    try {
        await signIn(page);
        await page.goto('/admin/users/create', { waitUntil: 'domcontentloaded' });
        await page.locator('#username').fill(username);
        await page.locator('#password').fill(password);
        await page.locator('#display_name').fill('E2E passkey second factor');
        await page.locator('#is_admin').selectOption('1');
        await Promise.all([
            page.waitForURL(/\/admin\/users$/, { waitUntil: 'domcontentloaded' }),
            page.getByRole('button', { name: 'Create user' }).click(),
        ]);

        await signOut(page);
        await signIn(page, username, password);
        await registerPasskey(page, passkeyName);

        await Promise.all([
            page.waitForURL(/\/admin\/2fa$/, { waitUntil: 'domcontentloaded' }),
            page.getByRole('button', { name: 'Set up authenticator' }).click(),
        ]);
        const setupKey = await page.locator('#setup-key').inputValue();
        await page.locator('#code').fill(totp(setupKey));
        await Promise.all([
            page.waitForURL(/\/admin\/2fa$/, { waitUntil: 'domcontentloaded' }),
            page.getByRole('button', { name: 'Verify & enable' }).click(),
        ]);
        await expect(page.getByText('Two-factor authentication is on.')).toBeVisible();

        await signOut(page);
        await page.goto('/admin/login', { waitUntil: 'domcontentloaded' });
        await page.fill('#username', username);
        await page.fill('#password', password);
        await Promise.all([
            page.waitForURL(/\/admin\/2fa\/challenge/, { waitUntil: 'domcontentloaded' }),
            page.getByRole('button', { name: 'Sign in', exact: true }).click({ noWaitAfter: true }),
        ]);

        const challengeButton = page.locator('#passkeyChallenge');
        await expect(challengeButton).toBeVisible();
        await expectCeremony(page, () => challengeButton.click(), /\/admin$/);
        await expect(page.getByRole('heading', { name: 'Dashboard' })).toBeVisible();
    } finally {
        await client.send('WebAuthn.removeVirtualAuthenticator', { authenticatorId }).catch(() => undefined);
    }
});
