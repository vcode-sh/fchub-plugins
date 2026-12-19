import { describe, expect, it, vi } from 'vitest'
import type { ApiCapabilities } from '../../src/api/capabilities.js'
import type { FluentCartClient } from '../../src/api/client.js'
import { emailNotificationTools } from '../../src/tools/email-notifications.js'
import { createAllTools } from '../../src/tools/index.js'
import { roleTools } from '../../src/tools/roles.js'
import { taxClassTools } from '../../src/tools/tax-classes.js'

function toolWithResponse(name: string, data: Record<string, unknown>) {
	const client = {
		get: vi.fn().mockResolvedValue({ data, status: 200 }),
	} as unknown as FluentCartClient
	const tool = emailNotificationTools(client).find((candidate) => candidate.name === name)
	if (!tool) throw new Error(`${name} is not registered`)
	return tool
}

describe('email notification read projections', () => {
	it('keeps list status and preview routing without returning every template field', async () => {
		const tool = toolWithResponse('fluentcart_email_list', {
			data: {
				order_paid_admin: {
					event: 'order_paid_done',
					group: 'order',
					group_label: 'Order Actions',
					title: 'Send mail to admin after New Order Paid',
					description: 'Long admin-facing explanation',
					recipient: 'admin',
					smartcode_groups: [],
					template_path: 'order.paid.admin',
					is_async: false,
					pre_header: 'Long pre-header copy',
					settings: {
						active: 'yes',
						subject: 'New sale',
						is_default_body: 'no',
						email_body: '<p>Large custom body</p>',
						attach_pdf_template: 'order_receipt',
					},
					name: 'order_paid_admin',
					manage_toggle: true,
					toggle_label: 'Enabled',
				},
				renewal_created_customer: {
					event: 'renewal_created',
					group: 'manual_subscription',
					group_label: 'Store-Managed Renewals',
					title: 'Send renewal order to customer',
					description: 'Long renewal explanation',
					recipient: 'customer',
					smartcode_groups: [],
					template_path: 'renewal.created.customer',
					is_async: false,
					settings: {
						active: 'no',
						subject: 'Your renewal',
						is_default_body: 'yes',
						email_body: '',
					},
					name: 'renewal_created_customer',
				},
			},
		})

		const result = await tool.handler({})

		expect(JSON.parse(result.content[0]?.text ?? '{}')).toEqual({
			data: {
				order_paid_admin: {
					title: 'Send mail to admin after New Order Paid',
					group: 'order',
					recipient: 'admin',
					event: 'order_paid_done',
					template_path: 'order.paid.admin',
					settings: {
						active: 'yes',
						subject: 'New sale',
					},
				},
				renewal_created_customer: {
					title: 'Send renewal order to customer',
					group: 'manual_subscription',
					recipient: 'customer',
					event: 'renewal_created',
					template_path: 'renewal.created.customer',
					settings: {
						active: 'no',
						subject: 'Your renewal',
					},
				},
			},
		})
	})

	it('returns only the reminder switches and timing values from the store-wide settings payload', async () => {
		const tool = toolWithResponse('fluentcart_email_reminder_settings', {
			settings: {
				reminders_enabled: 'no',
				yearly_renewal_reminders_enabled: 'yes',
				yearly_renewal_reminder_days: '30',
				trial_end_reminders_enabled: 'yes',
				trial_end_reminder_days: '3',
				monthly_renewal_reminders_enabled: 'no',
				monthly_renewal_reminder_days: '7',
				quarterly_renewal_reminders_enabled: 'no',
				quarterly_renewal_reminder_days: '14',
				half_yearly_renewal_reminders_enabled: 'no',
				half_yearly_renewal_reminder_days: '14',
				renewal_reminders_enabled: 'yes',
				renewal_reminder_overdue_days: '1,3,7',
				store_name: 'Unrelated store setting',
				subscription_management_mode: 'store_managed',
				subscription_system_charge: 'yes',
				modules_settings: [],
			},
			fields: {
				reminders: {
					type: 'section',
					schema: {},
				},
			},
		})

		const result = await tool.handler({})

		expect(JSON.parse(result.content[0]?.text ?? '{}')).toEqual({
			settings: {
				reminders_enabled: 'no',
				yearly_renewal_reminders_enabled: 'yes',
				yearly_renewal_reminder_days: '30',
				trial_end_reminders_enabled: 'yes',
				trial_end_reminder_days: '3',
				monthly_renewal_reminders_enabled: 'no',
				monthly_renewal_reminder_days: '7',
				quarterly_renewal_reminders_enabled: 'no',
				quarterly_renewal_reminder_days: '14',
				half_yearly_renewal_reminders_enabled: 'no',
				half_yearly_renewal_reminder_days: '14',
				renewal_reminders_enabled: 'yes',
				renewal_reminder_overdue_days: '1,3,7',
			},
		})
	})
})

describe('path encoding, capability forwarding, and tax class enrichment', () => {
	it('encodes path parameters in fluentcart_email_toggle and fluentcart_role_delete', async () => {
		const post = vi.fn().mockResolvedValue({ data: { ok: true }, status: 200 })
		const del = vi.fn().mockResolvedValue({ data: { ok: true }, status: 200 })
		const client = { post, delete: del } as unknown as FluentCartClient

		const toggle = emailNotificationTools(client).find((t) => t.name === 'fluentcart_email_toggle')
		const deleteRole = roleTools(client).find((t) => t.name === 'fluentcart_role_delete')
		if (!(toggle && deleteRole)) throw new Error('expected tools missing')

		await toggle.handler({ name: '../../../wp/v2/users?foo=1', active: 'yes' })
		expect(post.mock.calls[0]?.[0]).toBe(
			'/email-notification/enable-notification/..%2F..%2F..%2Fwp%2Fv2%2Fusers%3Ffoo%3D1',
		)

		const dotToggle = await toggle.handler({ name: '..', active: 'yes' })
		expect(dotToggle.isError).toBe(true)

		const emptyToggle = await toggle.handler({ name: '', active: 'yes' })
		expect(emptyToggle.isError).toBe(true)
		expect(emptyToggle.content[0]?.text).toContain('Missing required path parameter')

		await deleteRole.handler({ key: '../../../wp/v2/users#x', user_id: 9 })
		expect(del.mock.calls[0]?.[0]).toBe('/roles/..%2F..%2F..%2Fwp%2Fv2%2Fusers%23x')

		const dotRole = await deleteRole.handler({ key: '..', user_id: 9 })
		expect(dotRole.isError).toBe(true)

		const emptyRole = await deleteRole.handler({ key: '', user_id: 9 })
		expect(emptyRole.isError).toBe(true)
		expect(emptyRole.content[0]?.text).toContain('Missing required path parameter')
	})

	it('forwards capabilities from createAllTools to reportCoreTools and emailNotificationTools', () => {
		const client = {} as FluentCartClient
		const legacyOps = new Set([
			'GET /reports/get-unfulfilled-orders',
			'GET /reports/cart-report',
			'POST /email-notification/get-template',
		])
		const legacyCaps: ApiCapabilities = {
			operations: legacyOps,
			source: 'live-rest-index',
			has: (method, path) => legacyOps.has(`${method} ${path}`),
		}

		const legacyTools = createAllTools(client, { capabilities: legacyCaps })
		expect(legacyTools.some((t) => t.name === 'fluentcart_report_unfulfilled_orders')).toBe(true)
		expect(legacyTools.some((t) => t.name === 'fluentcart_report_cart')).toBe(true)
		const preview = legacyTools.find((t) => t.name === 'fluentcart_email_template_preview')
		expect(preview?.routes?.variants).toEqual([
			{ method: 'POST', path: '/email-notification/get-template' },
		])

		const emptyCaps: ApiCapabilities = {
			operations: new Set(),
			source: 'live-rest-index',
			has: () => false,
		}
		const prunedTools = createAllTools(client, { capabilities: emptyCaps })
		expect(prunedTools.some((t) => t.name === 'fluentcart_report_unfulfilled_orders')).toBe(false)
		expect(prunedTools.some((t) => t.name === 'fluentcart_report_cart')).toBe(false)
		expect(prunedTools.some((t) => t.name === 'fluentcart_email_template_preview')).toBe(false)
	})

	it('enriches fluentcart_tax_class_create from either data.classes or data.tax_classes', async () => {
		for (const listBody of [
			{ classes: [{ id: 42, title: 'Digital VAT' }] },
			{ tax_classes: [{ id: 42, title: 'Digital VAT' }] },
		]) {
			const post = vi.fn().mockResolvedValue({ data: { message: 'Created' }, status: 200 })
			const get = vi.fn().mockResolvedValue({ data: listBody, status: 200 })
			const client = { post, get } as unknown as FluentCartClient
			const create = taxClassTools(client).find((t) => t.name === 'fluentcart_tax_class_create')
			if (!create) throw new Error('fluentcart_tax_class_create missing')

			const result = await create.handler({ title: 'Digital VAT' })
			const parsed = JSON.parse(result.content[0]?.text ?? '{}')
			expect(parsed.class_id).toBe(42)
			expect(parsed._enriched).toBe(true)
		}
	})
})
