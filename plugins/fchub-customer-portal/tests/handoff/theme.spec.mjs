import {test, expect} from '@playwright/test';
import {base, finish, mounted, setup} from './harness.mjs';

test.afterEach(async ({page}, info) => finish(page, info.title));

async function outsideBaseline(page) {
    return page.evaluate(() => {
        const sheet = [...document.styleSheets].find(sheet => sheet.href?.includes('/fchub-customer-portal/blocks/dashboard/style.css'));
        if (!sheet) throw Error('The real portal stylesheet was not loaded.');
        sheet.disabled = true;
        try {
            const outside = getComputedStyle(document.querySelector('#outside-sentinel'));
            return {text: outside.color, inputRadius: outside.getPropertyValue('--fct-input-radius').trim(),
                elementRadius: outside.getPropertyValue('--el-border-radius-base').trim(),
                title: outside.getPropertyValue('--fct-customer-dashboard-title-color').trim(),
                semantic: outside.getPropertyValue('--el-color-danger').trim()};
        } finally {
            sheet.disabled = false;
        }
    });
}

async function computed(page) {
    return page.evaluate(() => {
        const wrapper = document.querySelector('.fcp-fluentcart');
        const style = getComputedStyle(wrapper);
        const resolve = value => {
            const probe = document.createElement('span');
            probe.style.color = value;
            wrapper.append(probe);
            const result = getComputedStyle(probe).color;
            probe.remove();
            return result;
        };
        const element = selector => {
            const node = wrapper.querySelector(selector);
            if (!node) return null;
            const css = getComputedStyle(node);
            return {color: css.color, background: css.backgroundColor, border: css.borderTopColor, shadow: css.boxShadow,
                radii: [css.borderTopLeftRadius, css.borderTopRightRadius, css.borderBottomRightRadius, css.borderBottomLeftRadius]};
        };
        const outside = getComputedStyle(document.querySelector('#outside-sentinel'));
        return {text: resolve('var(--fcp-text)'), surface: resolve('var(--fcp-surface)'),
            accent: resolve('var(--fcp-accent)'), onAccent: resolve('var(--fcp-on-accent)'),
            border: resolve('var(--fcp-border)'),
            inputRadius: style.getPropertyValue('--fct-input-radius').trim(),
            elementRadius: style.getPropertyValue('--el-border-radius-base').trim(),
            outside: {text: outside.color, inputRadius: outside.getPropertyValue('--fct-input-radius').trim(),
                elementRadius: outside.getPropertyValue('--el-border-radius-base').trim(),
                title: outside.getPropertyValue('--fct-customer-dashboard-title-color').trim(),
                semantic: outside.getPropertyValue('--el-color-danger').trim()},
            title: element('#subscription-details-title'), card: element('.fct-single-order-box'),
            wrapperBackground: style.backgroundColor, wrapperBorder: style.borderTopColor,
            dashboardBackground: getComputedStyle(wrapper.closest('.fcp-dashboard')).backgroundColor,
            wrapperRadii: [style.borderTopLeftRadius, style.borderTopRightRadius, style.borderBottomRightRadius, style.borderBottomLeftRadius],
            bodyClass: document.body.className,
            profileTitle: element('.form-heading'),
            button: element('.fct-form-footer button'), input: element('.el-input__inner'),
            inputWrapper: element('.el-input__wrapper'),
            semantic: style.getPropertyValue('--el-color-danger').trim()};
    });
}

for (const explicit of [false, true]) {
    test(`real native subscription and profile controls consume ${explicit ? 'explicit block' : 'theme default'} roles`, async ({page}) => {
        await setup(page, {explicit});
        await mounted(page);
        const outside = await outsideBaseline(page);
        expect(await page.locator('[data-fluent-cart-customer-profile-app]').evaluate(node => node.getBoundingClientRect().width)).toBeGreaterThan(400);
        const subscription = await computed(page);
        expect(subscription.outside).toEqual(outside);
        expect(subscription.title.color).toBe(subscription.text);
        expect(subscription.card.background).toBe('rgba(0, 0, 0, 0)');
        expect(subscription.wrapperBackground === 'rgba(0, 0, 0, 0)'
            ? subscription.dashboardBackground : subscription.wrapperBackground).toBe(subscription.surface);
        expect(subscription.wrapperBorder).toBe(subscription.border);
        expect(subscription.inputRadius).toBe(subscription.outside.inputRadius);
        expect(subscription.elementRadius).toBe(subscription.outside.elementRadius);
        expect(subscription.semantic).toBe(outside.semantic);
        if (explicit) {
            expect(subscription.text).toBe('rgb(36, 55, 70)');
            expect(subscription.surface).toBe('rgb(241, 238, 230)');
            expect(subscription.wrapperRadii).toEqual(['3px', '7px', '11px', '15px']);
        }
        await page.goto(base + 'profile');
        await expect(page.locator('.fct-customer-dashboard-user-profile')).toBeVisible();
        await expect(page.locator('#handoff-profile-section')).toHaveText('Request-local profile section');
        const profile = await computed(page);
        expect(profile.profileTitle.color).toBe(profile.text);
        expect(profile.button.background).toBe(profile.accent);
        expect(profile.button.color).toBe(profile.onAccent);
        expect(profile.input.color).toBe(profile.text);
        expect(profile.inputWrapper.background).toBe(profile.surface);
        expect(profile.inputWrapper.border).toBe(profile.border);
        expect(profile.outside).toEqual(outside);
        if (explicit) {
            expect(profile.accent).toBe('rgb(97, 66, 164)');
            expect(profile.button.radii).toEqual(['3px', '7px', '11px', '15px']);
        }
        const input = page.locator('.fcp-fluentcart input:not([disabled])').first();
        await input.focus();
        await expect(input).toBeFocused();
        await page.setViewportSize({width: 600, height: 1000});
        expect(await page.locator('.fcp-fluentcart').evaluate(node => node.scrollWidth <= node.clientWidth + 1)).toBe(true);
    });
}
