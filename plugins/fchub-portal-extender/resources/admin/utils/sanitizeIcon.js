const ALLOWED_SVG_TAGS = new Set([
  'svg',
  'g',
  'defs',
  'title',
  'desc',
  'path',
  'circle',
  'ellipse',
  'rect',
  'line',
  'polyline',
  'polygon',
])

const ALLOWED_SVG_ATTRS = new Set([
  'xmlns',
  'width',
  'height',
  'viewbox',
  'preserveaspectratio',
  'id',
  'class',
  'fill',
  'fill-rule',
  'fill-opacity',
  'clip-rule',
  'stroke',
  'stroke-width',
  'stroke-linecap',
  'stroke-linejoin',
  'stroke-miterlimit',
  'stroke-dasharray',
  'stroke-dashoffset',
  'stroke-opacity',
  'opacity',
  'transform',
  'aria-hidden',
  'focusable',
  'role',
  'd',
  'cx',
  'cy',
  'r',
  'rx',
  'ry',
  'x',
  'y',
  'x1',
  'y1',
  'x2',
  'y2',
  'points',
])

const CANONICAL_ATTRS = {
  viewbox: 'viewBox',
  preserveaspectratio: 'preserveAspectRatio',
}

/**
 * Strip untrusted elements and attributes from raw SVG markup before rendering
 * it inside admin icon previews.
 */
export function sanitizeSvgPreview(raw) {
  if (typeof raw !== 'string' || !raw.trim()) {
    return ''
  }

  const doc = new DOMParser().parseFromString(raw, 'text/html')
  const svg = doc.body.querySelector('svg')
  if (!svg) {
    return ''
  }

  const cleanNode = (node) => {
    if (node.nodeType === Node.TEXT_NODE) {
      return document.createTextNode(node.textContent || '')
    }
    if (node.nodeType !== Node.ELEMENT_NODE) {
      return null
    }
    const tag = node.tagName.toLowerCase()
    if (!ALLOWED_SVG_TAGS.has(tag)) {
      return null
    }

    const el = document.createElementNS('http://www.w3.org/2000/svg', tag)
    for (const attr of Array.from(node.attributes)) {
      const lower = attr.name.toLowerCase()
      if (!ALLOWED_SVG_ATTRS.has(lower)) {
        continue
      }
      el.setAttribute(CANONICAL_ATTRS[lower] || lower, attr.value)
    }

    for (const child of Array.from(node.childNodes)) {
      const cleaned = cleanNode(child)
      if (cleaned) {
        el.appendChild(cleaned)
      }
    }

    return el
  }

  const cleanSvg = cleanNode(svg)
  return cleanSvg ? cleanSvg.outerHTML : ''
}

/**
 * Restrict dashicon classes to valid CSS identifier characters.
 */
export function safeDashiconClass(value) {
  if (typeof value !== 'string') {
    return ''
  }
  return value.replace(/[^A-Za-z0-9_-]/g, '')
}

/**
 * Allow only safe http(s) or relative path URLs for image icon previews.
 */
export function safeIconUrl(value) {
  if (typeof value !== 'string') {
    return ''
  }
  const trimmed = value.trim()
  if (!trimmed) {
    return ''
  }
  if (trimmed.startsWith('/') && !trimmed.startsWith('//')) {
    return trimmed
  }
  try {
    const parsed = new URL(trimmed)
    return parsed.protocol === 'https:' || parsed.protocol === 'http:' ? parsed.href : ''
  } catch {
    return ''
  }
}
