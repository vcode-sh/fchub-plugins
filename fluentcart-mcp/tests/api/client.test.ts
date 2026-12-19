import { createClient } from '../../src/api/client.js'
import { FluentCartApiError } from '../../src/api/errors.js'
import type { ResolvedConfig } from '../../src/config/types.js'

const testConfig: ResolvedConfig = {
	url: 'https://example.com',
	username: 'admin',
	appPassword: 'test-pass',
	adminBase: 'https://example.com/wp-json/fluent-cart/v2',
	publicBase: 'https://example.com/wp-json/fluent-cart-public/v2',
}

const mockFetch = vi.fn()
vi.stubGlobal('fetch', mockFetch)

function mockResponse(overrides: Partial<Response> & { json?: () => Promise<unknown> } = {}) {
	return {
		ok: true,
		status: 200,
		statusText: 'OK',
		json: () => Promise.resolve({ data: 'test' }),
		...overrides,
	}
}

describe('createClient', () => {
	beforeEach(() => {
		mockFetch.mockReset()
		mockFetch.mockResolvedValue(mockResponse())
	})

	it('returns object with get, post, put, delete', () => {
		const client = createClient(testConfig)
		expect(client).toHaveProperty('get')
		expect(client).toHaveProperty('post')
		expect(client).toHaveProperty('put')
		expect(client).toHaveProperty('delete')
		expect(typeof client.get).toBe('function')
		expect(typeof client.post).toBe('function')
		expect(typeof client.put).toBe('function')
		expect(typeof client.delete).toBe('function')
	})

	describe('GET requests', () => {
		it('sends Authorization: Basic header with correct base64 encoding', async () => {
			const client = createClient(testConfig)
			await client.get('/products')

			const expectedCredentials = Buffer.from('admin:test-pass').toString('base64')
			expect(mockFetch).toHaveBeenCalledWith(
				expect.any(String),
				expect.objectContaining({
					headers: expect.objectContaining({
						Authorization: `Basic ${expectedCredentials}`,
					}),
				}),
			)
		})

		it('appends query params to URL', async () => {
			const client = createClient(testConfig)
			await client.get('/products', { page: 1, per_page: 10, search: 'widget' })

			const calledUrl = mockFetch.mock.calls[0][0] as string
			const url = new URL(calledUrl)
			expect(url.searchParams.get('page')).toBe('1')
			expect(url.searchParams.get('per_page')).toBe('10')
			expect(url.searchParams.get('search')).toBe('widget')
		})

		it('uses adminBase URL by default', async () => {
			const client = createClient(testConfig)
			await client.get('/products')

			const calledUrl = mockFetch.mock.calls[0][0] as string
			expect(calledUrl).toContain('https://example.com/wp-json/fluent-cart/v2/products')
		})
	})

	describe('POST requests', () => {
		it('sends JSON body with Content-Type: application/json', async () => {
			const client = createClient(testConfig)
			const body = { title: 'New Product', price: 29.99 }
			await client.post('/products', body)

			expect(mockFetch).toHaveBeenCalledWith(
				expect.any(String),
				expect.objectContaining({
					method: 'POST',
					headers: expect.objectContaining({
						'Content-Type': 'application/json',
					}),
					body: JSON.stringify(body),
				}),
			)
		})
	})

	describe('PUT requests', () => {
		it('sends JSON body', async () => {
			const client = createClient(testConfig)
			const body = { title: 'Updated Product' }
			await client.put('/products/1', body)

			expect(mockFetch).toHaveBeenCalledWith(
				expect.any(String),
				expect.objectContaining({
					method: 'PUT',
					body: JSON.stringify(body),
				}),
			)
		})
	})

	describe('DELETE requests', () => {
		it('works with params', async () => {
			const client = createClient(testConfig)
			await client.delete('/products/1', { force: true })

			const calledUrl = mockFetch.mock.calls[0][0] as string
			expect(calledUrl).toContain('force=true')
			expect(mockFetch).toHaveBeenCalledWith(
				expect.any(String),
				expect.objectContaining({ method: 'DELETE' }),
			)
		})
	})

	describe('error handling', () => {
		it('401 throws FluentCartApiError with AUTH_FAILED code', async () => {
			mockFetch.mockResolvedValue(
				mockResponse({
					ok: false,
					status: 401,
					statusText: 'Unauthorized',
					json: () => Promise.resolve({ message: 'Invalid credentials' }),
				}),
			)

			const client = createClient(testConfig)
			await expect(client.get('/products')).rejects.toThrow(FluentCartApiError)
			await expect(client.get('/products')).rejects.toThrow('Authentication failed')
		})

		it('403 throws FluentCartApiError with FORBIDDEN code', async () => {
			mockFetch.mockResolvedValue(
				mockResponse({
					ok: false,
					status: 403,
					statusText: 'Forbidden',
					json: () => Promise.resolve({ message: 'Forbidden' }),
				}),
			)

			const client = createClient(testConfig)
			await expect(client.get('/products')).rejects.toThrow(FluentCartApiError)
			await expect(client.get('/products')).rejects.toThrow('Permission denied')
		})

		it('404 throws FluentCartApiError with NOT_FOUND code', async () => {
			mockFetch.mockResolvedValue(
				mockResponse({
					ok: false,
					status: 404,
					statusText: 'Not Found',
					json: () => Promise.resolve({ message: 'Product not found' }),
				}),
			)

			const client = createClient(testConfig)
			await expect(client.get('/products/999')).rejects.toThrow(FluentCartApiError)
			await expect(client.get('/products/999')).rejects.toThrow('Resource not found')
		})

		it('422 throws FluentCartApiError with VALIDATION_ERROR code and detail', async () => {
			const validationBody = { message: 'Invalid input', errors: { title: 'required' } }
			mockFetch.mockResolvedValue(
				mockResponse({
					ok: false,
					status: 422,
					statusText: 'Unprocessable Entity',
					json: () => Promise.resolve(validationBody),
				}),
			)

			const client = createClient(testConfig)
			await expect(client.post('/products', {})).rejects.toThrow(FluentCartApiError)
			await expect(client.post('/products', {})).rejects.toThrow('Validation error')
		})

		it('429 throws FluentCartApiError with RATE_LIMITED code', async () => {
			mockFetch.mockResolvedValue(
				mockResponse({
					ok: false,
					status: 429,
					statusText: 'Too Many Requests',
					json: () => Promise.resolve({ message: 'Rate limit exceeded' }),
				}),
			)

			const client = createClient(testConfig)
			await expect(client.get('/products')).rejects.toThrow(FluentCartApiError)
			await expect(client.get('/products')).rejects.toThrow('Rate limited')
		})

		it('timeout throws FluentCartApiError with TIMEOUT code', async () => {
			const abortError = new DOMException('The operation was aborted', 'AbortError')
			mockFetch.mockRejectedValue(abortError)

			const timeoutConfig: ResolvedConfig = { ...testConfig, timeout: 100 }
			const client = createClient(timeoutConfig)
			await expect(client.get('/products')).rejects.toThrow(FluentCartApiError)
			await expect(client.get('/products')).rejects.toThrow('Request timed out after 100ms')
		})

		it('aborts fetch when the caller cancels an in-flight request', async () => {
			let fetchSignal: AbortSignal | undefined
			mockFetch.mockImplementation(
				(_url: string, init: RequestInit) =>
					new Promise((_resolve, reject) => {
						fetchSignal = init.signal ?? undefined
						fetchSignal?.addEventListener(
							'abort',
							() => reject(new DOMException('The operation was aborted', 'AbortError')),
							{ once: true },
						)
					}),
			)
			const controller = new AbortController()
			const client = createClient(testConfig)

			const pending = client.get('/products', undefined, undefined, controller.signal)
			controller.abort(new Error('sandbox ended'))

			await expect(pending).rejects.toThrow('Request cancelled')
			expect(fetchSignal?.aborted).toBe(true)
		})

		it('500 throws FluentCartApiError with SERVER_ERROR code', async () => {
			mockFetch.mockResolvedValue(
				mockResponse({
					ok: false,
					status: 500,
					statusText: 'Internal Server Error',
					json: () => Promise.resolve({ message: 'Server error' }),
				}),
			)

			const client = createClient(testConfig)
			await expect(client.get('/products')).rejects.toThrow(FluentCartApiError)
			await expect(client.get('/products')).rejects.toThrow('Server error')
		})

		it('network error throws FluentCartApiError with CONNECTION_ERROR code', async () => {
			mockFetch.mockRejectedValue(new TypeError('fetch failed'))

			const client = createClient(testConfig)
			await expect(client.get('/products')).rejects.toThrow(FluentCartApiError)
			try {
				await client.get('/products')
			} catch (error) {
				expect((error as FluentCartApiError).code).toBe('CONNECTION_ERROR')
			}
		})
	})

	describe('query param filtering', () => {
		it('excludes null and undefined params from URL query string', async () => {
			const client = createClient(testConfig)
			await client.get('/products', {
				page: 1,
				search: null,
				category: undefined,
				status: 'active',
			})

			const calledUrl = mockFetch.mock.calls[0][0] as string
			const url = new URL(calledUrl)
			expect(url.searchParams.get('page')).toBe('1')
			expect(url.searchParams.get('status')).toBe('active')
			expect(url.searchParams.has('search')).toBe(false)
			expect(url.searchParams.has('category')).toBe(false)
		})

		it('serializes scalar arrays with PHP-compatible repeatable bracket keys', async () => {
			const client = createClient(testConfig)
			await client.get('/orders', {
				payment_statuses: ['paid', 'refunded'],
				productIds: [10, 20],
				'with[]': ['variants', 'detail'],
			})

			const calledUrl = mockFetch.mock.calls[0][0] as string
			const url = new URL(calledUrl)
			expect(url.searchParams.getAll('payment_statuses[]')).toEqual(['paid', 'refunded'])
			expect(url.searchParams.getAll('productIds[]')).toEqual(['10', '20'])
			expect(url.searchParams.getAll('with[]')).toEqual(['variants', 'detail'])
			expect(url.searchParams.has('payment_statuses')).toBe(false)
			expect(url.searchParams.has('productIds')).toBe(false)
		})

		it('serializes arrays of objects and nested records with PHP bracket notation', async () => {
			const client = createClient(testConfig)
			await client.get('/orders/shipping_methods', {
				country_code: 'DE',
				order_items: [
					{ id: 1, quantity: 2 },
					{ id: 3, quantity: 1, meta: { fragile: true, empty: null } },
				],
			})

			const calledUrl = mockFetch.mock.calls[0][0] as string
			const url = new URL(calledUrl)
			expect(url.searchParams.get('country_code')).toBe('DE')
			expect(url.searchParams.get('order_items[0][id]')).toBe('1')
			expect(url.searchParams.get('order_items[0][quantity]')).toBe('2')
			expect(url.searchParams.get('order_items[1][id]')).toBe('3')
			expect(url.searchParams.get('order_items[1][quantity]')).toBe('1')
			expect(url.searchParams.get('order_items[1][meta][fragile]')).toBe('true')
			expect(url.searchParams.has('order_items[1][meta][empty]')).toBe(false)
			expect(calledUrl).not.toContain('object%20Object')
			expect(calledUrl).not.toContain('[object Object]')
		})

		it('handles empty arrays, falsy scalars, Dates, null holes, nested arrays, and mixed arrays', async () => {
			const client = createClient(testConfig)
			const when = new Date('2026-01-15T12:00:00.000Z')
			await client.get('/orders', {
				empty: [],
				zero: 0,
				flag: false,
				blank: '',
				since: when,
				holes: [null, 'kept', undefined, when],
				matrix: [
					[1, 2],
					[3, 4],
				],
				mixed: ['first', { id: 9 }, 'third'],
			})

			const calledUrl = mockFetch.mock.calls[0][0] as string
			const url = new URL(calledUrl)
			expect(url.searchParams.has('empty')).toBe(false)
			expect(url.searchParams.has('empty[]')).toBe(false)
			expect(url.searchParams.get('zero')).toBe('0')
			expect(url.searchParams.get('flag')).toBe('false')
			expect(url.searchParams.get('blank')).toBe('')
			expect(url.searchParams.get('since')).toBe('2026-01-15T12:00:00.000Z')
			expect(url.searchParams.getAll('holes[]')).toEqual(['kept', '2026-01-15T12:00:00.000Z'])
			expect(url.searchParams.getAll('matrix[0][]')).toEqual(['1', '2'])
			expect(url.searchParams.getAll('matrix[1][]')).toEqual(['3', '4'])
			// Mixed array preserves index 0 for 'first' and places the object at index 1 so PHP does not overwrite slot 0.
			expect(url.searchParams.getAll('mixed[]')).toEqual(['first', 'third'])
			expect(url.searchParams.get('mixed[1][id]')).toBe('9')
			expect(url.searchParams.has('mixed[0][id]')).toBe(false)
		})
	})

	describe('X-Request-Id header', () => {
		it('includes X-Request-Id header on GET requests', async () => {
			const client = createClient(testConfig)
			await client.get('/products')

			const calledOptions = mockFetch.mock.calls[0][1] as RequestInit
			const headers = calledOptions.headers as Record<string, string>
			expect(headers).toHaveProperty('X-Request-Id')
			expect(headers['X-Request-Id']).toMatch(
				/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i,
			)
		})

		it('includes X-Request-Id header on POST requests', async () => {
			const client = createClient(testConfig)
			await client.post('/products', { title: 'Test' })

			const calledOptions = mockFetch.mock.calls[0][1] as RequestInit
			const headers = calledOptions.headers as Record<string, string>
			expect(headers['X-Request-Id']).toMatch(
				/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i,
			)
		})

		it('generates a unique X-Request-Id per request', async () => {
			const client = createClient(testConfig)
			await client.get('/products')
			await client.get('/orders')

			const headers1 = (mockFetch.mock.calls[0][1] as RequestInit).headers as Record<string, string>
			const headers2 = (mockFetch.mock.calls[1][1] as RequestInit).headers as Record<string, string>
			expect(headers1['X-Request-Id']).not.toBe(headers2['X-Request-Id'])
		})
	})

	describe('isPublic flag', () => {
		it('uses publicBase URL when isPublic is true', async () => {
			const client = createClient(testConfig)
			await client.get('/products', undefined, true)

			const calledUrl = mockFetch.mock.calls[0][0] as string
			expect(calledUrl).toContain('https://example.com/wp-json/fluent-cart-public/v2/products')
		})

		it('uses adminBase URL when isPublic is false', async () => {
			const client = createClient(testConfig)
			await client.get('/products', undefined, false)

			const calledUrl = mockFetch.mock.calls[0][0] as string
			expect(calledUrl).toContain('https://example.com/wp-json/fluent-cart/v2/products')
		})
	})
})

describe('credential boundary', () => {
	function stubFetch() {
		const calls: Array<{ url: string; init: RequestInit }> = []
		globalThis.fetch = (async (url: string, init: RequestInit) => {
			calls.push({ url: String(url), init })
			return {
				ok: true,
				status: 200,
				text: async () => JSON.stringify({ ok: true }),
			} as unknown as Response
		}) as unknown as typeof fetch
		return calls
	}

	const config: ResolvedConfig = {
		url: 'https://store.example.com',
		username: 'admin',
		appPassword: 'super secret app password',
		adminBase: 'https://store.example.com/wp-json/fluent-cart/v2',
		publicBase: 'https://store.example.com/wp-json/fluent-cart-public/v2',
	}

	it('sends the WordPress Basic header on authenticated requests', async () => {
		const calls = stubFetch()
		await createClient(config).get('/orders')

		const headers = new Headers(calls[0]?.init.headers as HeadersInit)
		expect(headers.get('authorization')).toMatch(/^Basic /)
	})

	it('omits the WordPress Basic header on public requests', async () => {
		const calls = stubFetch()
		await createClient(config).get('/products', undefined, true)

		const headers = new Headers(calls[0]?.init.headers as HeadersInit)
		expect(headers.get('authorization')).toBeNull()
	})

	it('never leaks the application password into a public request at all', async () => {
		const calls = stubFetch()
		await createClient(config).post('/checkout', { qty: 1 }, true)

		const serialised = JSON.stringify(calls[0])
		expect(serialised).not.toContain('super secret app password')
		expect(serialised).not.toContain(
			Buffer.from('admin:super secret app password').toString('base64'),
		)
	})
})
