const config = window.fchubMembershipsAdmin || {}
const baseUrl = (config.rest_url || '/wp-json/fchub-memberships/v1/').replace(/\/$/, '')
const nonce = config.nonce || ''

async function request(method, endpoint, { params, body, signal } = {}) {
  let url = `${baseUrl}/${endpoint}`

  if (params) {
    const qs = new URLSearchParams(
      Object.fromEntries(Object.entries(params).filter(([, value]) => value != null && value !== '')),
    ).toString()

    if (qs) {
      url += `?${qs}`
    }
  }

  const options = {
    method,
    headers: { 'X-WP-Nonce': nonce },
  }

  if (signal) {
    options.signal = signal
  }

  if (body !== undefined) {
    options.headers['Content-Type'] = 'application/json'
    options.body = JSON.stringify(body)
  }

  const response = await fetch(url, options)

  if (!response.ok) {
    const error = await response.json().catch(() => ({}))
    throw Object.assign(new Error(error.message || response.statusText), {
      status: response.status,
      data: error,
    })
  }

  if (response.status === 204) {
    return undefined
  }

  return response.json()
}

export const apiClient = {
  get: (endpoint, params, options = {}) => request('GET', endpoint, { params, signal: options.signal }),
  post: (endpoint, data, options = {}) => request('POST', endpoint, { body: data, signal: options.signal }),
  put: (endpoint, data, options = {}) => request('PUT', endpoint, { body: data, signal: options.signal }),
  del: (endpoint, options = {}) => request('DELETE', endpoint, { signal: options.signal }),
}
