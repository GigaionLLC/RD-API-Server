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

async function seedAddressBook(request: APIRequestContext, projectName: string) {
    const login = await request.post('/api/login', {
        data: { username: USER, password: PASS, id: `e2e-dialog-${projectName}`, uuid: `e2e-dialog-${projectName}` },
    });
    expect(login.ok()).toBeTruthy();
    const token = (await login.json()).access_token;
    const headers = { Authorization: `Bearer ${token}`, 'Content-Type': 'application/json' };
    const personal = await request.post('/api/ab/personal', { headers });
    expect(personal.ok()).toBeTruthy();
    const bookId = String((await personal.json()).guid);
    const peerId = `97${Date.now()}${randomInt(100_000_000, 1_000_000_000)}`;
    const addPeer = await request.post(`/api/ab/peer/add/${bookId}`, {
        headers,
        data: { id: peerId, alias: `E2E dialog ${projectName}` },
    });
    expect(addPeer.ok()).toBeTruthy();
    return { bookId };
}

for (const [label, selector] of [
    ['Cancel', '.rd-btn[data-bs-dismiss="modal"]'],
    ['the header close button', '.btn-close[data-bs-dismiss="modal"]'],
] as const) {
    test(`confirmation ${label} during the opening transition closes the dialog and resolves false once`, async ({ page }) => {
        await signIn(page);
        await uiReady(page);

        const results = await page.evaluate((dismissSelector) => {
            const results: boolean[] = [];
            const origin = document.createElement('input');
            origin.id = 'race-dismiss-origin';
            origin.value = 'origin';
            document.querySelector('main')?.appendChild(origin);
            origin.focus();

            RD.confirm('Dismiss while opening?', { title: 'Race dismiss', focusOrigin: origin })
                .done((value: boolean) => results.push(value));
            document.querySelector(`#rdConfirmDialog ${dismissSelector}`)?.click();
            return results;
        }, selector);

        expect(results).toEqual([false]);
        await expect(page.locator('#rdConfirmDialog')).toBeHidden();
        await expect(page.locator('#race-dismiss-origin')).toBeFocused();
    });
}

test('accept during the opening transition closes the dialog and runs the in-page action exactly once', async ({ page }) => {
    await signIn(page);
    await uiReady(page);

    const outcome = await page.evaluate(() => {
        const results: boolean[] = [];
        let actions = 0;
        RD.confirm('Run the in-page action?', { title: 'Race accept', action: 'Apply', danger: false })
            .done((value: boolean) => {
                results.push(value);
                if (value) {
                    actions += 1;
                }
            });
        const dialog = document.querySelector('#rdConfirmDialog');
        (window as unknown as { __dialogHidden: boolean }).__dialogHidden = false;
        dialog?.addEventListener('hidden.bs.modal', () => {
            (window as unknown as { __dialogHidden: boolean }).__dialogHidden = true;
        }, { once: true });
        dialog?.querySelector('[data-rd-confirm-accept]')?.click();
        return { results, actions };
    });

    expect(outcome).toEqual({ results: [true], actions: 1 });
    await expect.poll(() => page.evaluate(() => (window as unknown as { __dialogHidden: boolean }).__dialogHidden)).toBe(true);
    await expect(page.locator('#rdConfirmDialog')).toBeHidden();
});

test('a cancelled dialog never resolves true and resolves false exactly once', async ({ page }) => {
    await signIn(page);
    await uiReady(page);

    const results = await page.evaluate(() => {
        const results: boolean[] = [];
        RD.confirm('Cancel wins over accept?', { title: 'Race cancel wins', action: 'Accept', danger: false })
            .done((value: boolean) => results.push(value));
        const dialog = document.querySelector('#rdConfirmDialog');
        dialog?.querySelector('[data-bs-dismiss="modal"]')?.click();
        dialog?.querySelector('[data-rd-confirm-accept]')?.click();
        return results;
    });

    expect(results).toEqual([false]);
    await expect(page.locator('#rdConfirmDialog')).toBeHidden();
});

test('a nested confirmation raised while its parent modal is opening appears after the parent closes and reopens the parent on cancel', async ({ page }) => {
    await signIn(page);
    await uiReady(page);

    await page.evaluate(() => {
        const parent = document.createElement('div');
        parent.className = 'modal fade';
        parent.id = 'raceParentModal';
        parent.setAttribute('tabindex', '-1');
        parent.setAttribute('aria-hidden', 'true');
        parent.innerHTML =
            '<div class="modal-dialog"><div class="modal-content">' +
                '<div class="modal-body"><button type="button" id="raceNestedTrigger" data-confirm="Nested action?">Nested</button></div>' +
            '</div></div>';
        document.body.appendChild(parent);

        const observer = new MutationObserver((records, instance) => {
            if (!parent.classList.contains('show')) {
                return;
            }
            instance.disconnect();
            document.getElementById('raceNestedTrigger')?.click();
        });
        observer.observe(parent, { attributes: true, attributeFilter: ['class'] });
        window.bootstrap.Modal.getOrCreateInstance(parent).show();
    });

    await expect(page.locator('#rdConfirmDialog')).toBeVisible();
    await expect(page.locator('#raceParentModal')).toBeHidden();
    await expect(page.locator('#rdConfirmTitle')).toHaveText('Confirm action');

    await page.locator('#rdConfirmDialog .rd-btn[data-bs-dismiss="modal"]').click();
    await expect(page.locator('#rdConfirmDialog')).toBeHidden();
    await expect(page.locator('#raceParentModal')).toBeVisible();
    await expect(page.locator('#raceNestedTrigger')).toBeFocused();
});

test('an earlier queued dismissal does not close a later dialog that reuses the same element', async ({ page }) => {
    await signIn(page);
    await uiReady(page);

    await page.evaluate(() => {
        window.__raceResults = [];
        const observer = new MutationObserver((records, instance) => {
            const dialog = document.querySelector('#rdConfirmDialog');
            if (!dialog || !dialog.classList.contains('show')) {
                return;
            }
            instance.disconnect();
            document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
            RD.confirm('Second dialog', { title: 'Second dialog' })
                .done((value: boolean) => (window as unknown as { __raceResults: [string, boolean][] }).__raceResults.push(['second', value]));
        });
        observer.observe(document.body, { attributes: true, attributeFilter: ['class'], childList: true, subtree: true });
        RD.confirm('First dialog', { title: 'First dialog' })
            .done((value: boolean) => (window as unknown as { __raceResults: [string, boolean][] }).__raceResults.push(['first', value]));
    });

    await expect(page.locator('#rdConfirmTitle')).toHaveText('Second dialog');
    await expect(page.locator('#rdConfirmDialog')).toBeVisible();
    await expect.poll(() => page.evaluate(() => (window as unknown as { __raceResults: [string, boolean][] }).__raceResults))
        .toEqual([['first', false]]);

    await page.locator('#rdConfirmDialog .rd-btn[data-bs-dismiss="modal"]').click();
    await expect(page.locator('#rdConfirmDialog')).toBeHidden();
    await expect.poll(() => page.evaluate(() => (window as unknown as { __raceResults: [string, boolean][] }).__raceResults))
        .toEqual([['first', false], ['second', false]]);
});

test('a confirmation requested while the previous dialog is closing opens after it finishes', async ({ page }) => {
    await signIn(page);
    await uiReady(page);

    await page.evaluate(() => new Promise<void>((resolve) => {
        window.__raceResults = [];
        const results = (window as unknown as { __raceResults: [string, boolean][] }).__raceResults;
        RD.confirm('First dialog', { title: 'First dialog' }).done((value: boolean) => results.push(['first', value]));
        const dialog = document.querySelector('#rdConfirmDialog');
        $(dialog as Element).one('shown.bs.modal.rdRaceTest', () => {
            document.querySelector('#rdConfirmDialog [data-rd-confirm-accept]')?.click();
            RD.confirm('Second dialog', { title: 'Second dialog' }).done((value: boolean) => results.push(['second', value]));
            resolve();
        });
    }));

    await expect(page.locator('#rdConfirmDialog')).toBeVisible();
    await expect(page.locator('#rdConfirmTitle')).toHaveText('Second dialog');
    expect(await page.evaluate(() => (window as unknown as { __raceResults: [string, boolean][] }).__raceResults))
        .toEqual([['first', true]]);

    await page.locator('#rdConfirmDialog .rd-btn[data-bs-dismiss="modal"]').click();
    await expect(page.locator('#rdConfirmDialog')).toBeHidden();
    await expect.poll(() => page.evaluate(() => (window as unknown as { __raceResults: [string, boolean][] }).__raceResults))
        .toEqual([['first', true], ['second', false]]);
});

test('a console modal that uses data-bs-dismiss also closes when dismissed during its opening transition', async ({ page, request }, testInfo) => {
    const { bookId } = await seedAddressBook(request, testInfo.project.name);
    await signIn(page);
    await page.goto(`/admin/address-books/${bookId}`, { waitUntil: 'domcontentloaded' });
    await uiReady(page);

    await page.evaluate(() => {
        (window as unknown as { __peerShown: boolean }).__peerShown = false;
        document.querySelector('#peerModal')?.addEventListener('shown.bs.modal', () => {
            (window as unknown as { __peerShown: boolean }).__peerShown = true;
        }, { once: true });
        document.querySelector('button[data-bs-toggle="modal"][data-bs-target="#peerModal"]')?.click();
        document.querySelector('#peerModal .rd-btn[data-bs-dismiss="modal"]')?.click();
    });
    await expect.poll(() => page.evaluate(() => (window as unknown as { __peerShown: boolean }).__peerShown)).toBe(true);
    await expect(page.locator('#peerModal')).toBeHidden();

    await page.evaluate(() => {
        (window as unknown as { __peerShown: boolean }).__peerShown = false;
        document.querySelector('#peerModal')?.addEventListener('shown.bs.modal', () => {
            (window as unknown as { __peerShown: boolean }).__peerShown = true;
        }, { once: true });
        document.querySelector('button[data-bs-toggle="modal"][data-bs-target="#peerModal"]')?.click();
        document.querySelector('#peerModal .btn-close[data-bs-dismiss="modal"]')?.click();
    });
    await expect.poll(() => page.evaluate(() => (window as unknown as { __peerShown: boolean }).__peerShown)).toBe(true);
    await expect(page.locator('#peerModal')).toBeHidden();
});

test('dragging from inside a modal to the backdrop does not dismiss it or lose input', async ({ page, request }, testInfo) => {
    const { bookId } = await seedAddressBook(request, testInfo.project.name);
    await signIn(page);
    await page.goto(`/admin/address-books/${bookId}`, { waitUntil: 'domcontentloaded' });
    await uiReady(page);

    const modal = page.locator('#peerModal');
    const shown = page.evaluate(() => new Promise<void>((resolve) => {
        $(document).one('shown.bs.modal.rdRaceShown', () => resolve());
    }));
    await page.getByRole('button', { name: 'Add ID' }).first().click();
    await shown;

    const field = modal.locator('input[name="rustdesk_id"]');
    await field.fill('drag-probe');
    const box = await field.boundingBox();
    expect(box).not.toBeNull();
    await page.mouse.move(box!.x + box!.width / 2, box!.y + box!.height / 2);
    await page.mouse.down();
    await page.mouse.move(5, 5, { steps: 5 });
    await page.mouse.up();

    await expect(modal).toBeVisible();
    await expect(modal).toHaveClass(/\bshow\b/);
    await expect(field).toHaveValue('drag-probe');
});

test('pressing and releasing on the backdrop closes a settled modal', async ({ page, request }, testInfo) => {
    const { bookId } = await seedAddressBook(request, testInfo.project.name);
    await signIn(page);
    await page.goto(`/admin/address-books/${bookId}`, { waitUntil: 'domcontentloaded' });
    await uiReady(page);

    const modal = page.locator('#peerModal');
    const shown = page.evaluate(() => new Promise<void>((resolve) => {
        $(document).one('shown.bs.modal.rdRaceShown', () => resolve());
    }));
    await page.getByRole('button', { name: 'Add ID' }).first().click();
    await shown;

    await page.mouse.move(5, 5);
    await page.mouse.down();
    await page.mouse.up();
    await expect(modal).toBeHidden();
});

test('pressing and releasing on the backdrop during the opening transition still closes the modal', async ({ page, request }, testInfo) => {
    const { bookId } = await seedAddressBook(request, testInfo.project.name);
    await signIn(page);
    await page.goto(`/admin/address-books/${bookId}`, { waitUntil: 'domcontentloaded' });
    await uiReady(page);

    const modal = page.locator('#peerModal');
    await page.addStyleTag({ content: '#peerModal .modal-dialog { transition-duration: 1200ms !important; }' });
    await page.getByRole('button', { name: 'Add ID' }).first().click();
    await expect(modal).toBeVisible();
    await page.mouse.move(5, 5);
    await page.mouse.down();
    await page.mouse.up();
    await expect(modal).toBeHidden({ timeout: 5000 });
});

test('dragging from inside the confirmation dialog to the backdrop keeps it open and unresolved', async ({ page }) => {
    await signIn(page);
    await uiReady(page);

    await page.evaluate(() => new Promise<void>((resolve) => {
        window.__raceResults = [];
        $(document).one('shown.bs.modal.rdRaceConfirmShown', () => resolve());
        RD.confirm('Drag me?', { title: 'Drag confirm', action: 'Accept', danger: false })
            .done((value: boolean) => (window as unknown as { __raceResults: boolean[] }).__raceResults.push(value));
    }));

    const dialog = page.locator('#rdConfirmDialog');
    const box = await dialog.locator('.modal-content').boundingBox();
    expect(box).not.toBeNull();
    await page.mouse.move(box!.x + box!.width / 2, box!.y + box!.height / 2);
    await page.mouse.down();
    await page.mouse.move(5, 5, { steps: 5 });
    await page.mouse.up();

    await expect(dialog).toBeVisible();
    expect(await page.evaluate(() => (window as unknown as { __raceResults: boolean[] }).__raceResults)).toEqual([]);

    await page.locator('#rdConfirmDialog .rd-btn[data-bs-dismiss="modal"]').click();
    await expect(dialog).toBeHidden();
    await expect.poll(() => page.evaluate(() => (window as unknown as { __raceResults: boolean[] }).__raceResults)).toEqual([false]);
});

test('a static backdrop configured on the Bootstrap instance is respected', async ({ page }) => {
    await signIn(page);
    await uiReady(page);

    await page.evaluate(() => new Promise<void>((resolve) => {
        const modal = document.createElement('div');
        modal.className = 'modal fade';
        modal.id = 'raceStaticModal';
        modal.setAttribute('tabindex', '-1');
        modal.setAttribute('aria-hidden', 'true');
        modal.innerHTML = '<div class="modal-dialog"><div class="modal-content"><div class="modal-body">Static backdrop</div></div></div>';
        document.body.appendChild(modal);
        $(modal).one('shown.bs.modal.rdRaceStatic', () => resolve());
        (window as unknown as { __raceStaticModal: { modal: unknown } }).__raceStaticModal = {
            modal: new window.bootstrap.Modal(modal, { backdrop: 'static' }),
        };
        (window as unknown as { __raceStaticModal: { modal: { show: () => void } } }).__raceStaticModal.modal.show();
    }));

    const modal = page.locator('#raceStaticModal');
    await expect(modal).toBeVisible();
    await page.mouse.move(5, 5);
    await page.mouse.down();
    await page.mouse.up();
    await expect(modal).toHaveClass(/\bshow\b/);

    await page.keyboard.press('Escape');
    await expect(modal).toBeHidden();
    await page.evaluate(() => document.getElementById('raceStaticModal')?.remove());
});

test('a confirmation opened from an accept callback stays open and resolves by its own button', async ({ page }) => {
    await signIn(page);
    await uiReady(page);

    await page.evaluate(() => {
        window.__raceChained = [];
        RD.confirm('First action?', { title: 'First chained', action: 'Accept', danger: false })
            .done((value: boolean) => {
                (window as unknown as { __raceChained: [string, boolean][] }).__raceChained.push(['first', value]);
                if (value) {
                    RD.confirm('Second action?', { title: 'Second chained', action: 'Confirm second', danger: false })
                        .done((second: boolean) => (window as unknown as { __raceChained: [string, boolean][] }).__raceChained.push(['second', second]));
                }
            });
        document.querySelector('#rdConfirmDialog [data-rd-confirm-accept]')?.click();
    });

    await expect(page.locator('#rdConfirmTitle')).toHaveText('Second chained');
    await expect(page.locator('#rdConfirmDialog')).toBeVisible();
    await expect.poll(() => page.evaluate(() => (window as unknown as { __raceChained: [string, boolean][] }).__raceChained))
        .toEqual([['first', true]]);

    await page.locator('#rdConfirmDialog [data-rd-confirm-accept]').click();
    await expect(page.locator('#rdConfirmDialog')).toBeHidden();
    await expect.poll(() => page.evaluate(() => (window as unknown as { __raceChained: [string, boolean][] }).__raceChained))
        .toEqual([['first', true], ['second', true]]);
});
