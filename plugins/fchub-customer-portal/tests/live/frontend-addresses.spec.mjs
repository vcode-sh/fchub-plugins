import { test, expect, login, openAccount, inspect, expand, submit, addressForm, byId, record } from './helpers.mjs';

async function fillAddress(form, type) {
    for (const [key, value] of Object.entries({
        label: `Live ${type}`, name: 'Address Customer', address_1: '42 Real Persistence Road', address_2: 'Second floor',
        city: 'London', postcode: 'SW1A 1AA', phone: '+442011112222', email: `live-${type}@example.invalid`,
    })) await form.locator(`[name="${key}"]`).fill(value);
    await form.locator('[name="country"]').selectOption('GB');
    await expect(form.locator('button[type="submit"]')).toBeEnabled();
    await form.locator('[name="state"]').fill('London');
}

for (const type of ['billing', 'shipping']) {
    test(`${type} UI address lifecycle preserves ownership, type and historical records`, async ({ live }) => {
        const { page } = live;
        await login(live);
        await openAccount(page, 'profile');
        const before = await inspect();
        const originalId = record[type === 'billing' ? 'billingAddressId' : 'shippingAddressId'];
        const original = byId(before.addresses, originalId);
        expect(original.type).toBe(type);
        expect(String(original.is_primary)).toBe('1');
        const foreignBefore = byId(before.addresses, record.foreignAddressId);
        const creation = addressForm(page, 'address-create', type);
        await expand(creation);
        await fillAddress(creation, type);
        await submit(page, '/create-address', () => creation.getByRole('button', { name: 'Save address' }).click());
        await expect(page.getByRole('heading', { name: `Live ${type}`, exact: true })).toBeVisible();
        let state = await inspect();
        const created = state.addresses.find(row => row.label === `Live ${type}`);
        expect(created).toBeDefined();
        expect(Number(created.customer_id)).toBe(Number(record.customerId));
        expect(created.type).toBe(type);
        expect(created.address_1).toBe('42 Real Persistence Road');
        expect(created.email).toBe(`live-${type}@example.invalid`);
        expect(state.addresses.length).toBe(before.addresses.length + 1);

        const editing = addressForm(page, 'address-edit', type, created.id);
        await expand(editing);
        await editing.locator('[name="address_1"]').fill('84 Updated Persistence Road');
        await submit(page, '/edit-address', () => editing.getByRole('button', { name: 'Save address' }).click());
        await expect(page.locator('.fcp-card').filter({ has: page.getByRole('heading', { name: `Live ${type}`, exact: true }) }))
            .toContainText('84 Updated Persistence Road');
        state = await inspect();
        const edited = byId(state.addresses, created.id);
        expect(edited.address_1).toBe('84 Updated Persistence Road');
        for (const key of ['customer_id', 'type', 'name', 'address_2', 'email', 'country']) expect(edited[key]).toEqual(created[key]);

        const primary = addressForm(page, 'address-primary', type, created.id);
        await submit(page, '/make-primary-address', () => primary.getByRole('button', { name: 'Make primary' }).click());
        await expect(primary).toHaveCount(0);
        state = await inspect();
        expect(String(byId(state.addresses, created.id).is_primary)).toBe('1');
        expect(String(byId(state.addresses, originalId).is_primary)).toBe('0');
        const restore = addressForm(page, 'address-primary', type, originalId);
        await submit(page, '/make-primary-address', () => restore.getByRole('button', { name: 'Make primary' }).click());
        await expect(restore).toHaveCount(0);

        const deletion = addressForm(page, 'address-delete', type, created.id);
        page.once('dialog', dialog => dialog.dismiss());
        await deletion.getByRole('button', { name: 'Delete address' }).click();
        expect(byId((await inspect()).addresses, created.id)).toBeDefined();
        page.once('dialog', dialog => dialog.accept());
        await submit(page, '/delete-address', () => deletion.getByRole('button', { name: 'Delete address' }).click());
        await expect(deletion).toHaveCount(0);
        state = await inspect();
        expect(byId(state.addresses, created.id)).toBeUndefined();
        expect(state.addresses.length).toBe(before.addresses.length);
        expect(String(byId(state.addresses, originalId).is_primary)).toBe('1');
        expect(byId(state.addresses, record.foreignAddressId)).toEqual(foreignBefore);
        expect(state.orderAddresses).toEqual(before.orderAddresses);
        await page.reload();
        await expect(page.getByRole('heading', { name: `Live ${type}`, exact: true })).toHaveCount(0);
    });
}
