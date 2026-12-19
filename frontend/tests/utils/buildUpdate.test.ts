import { afterEach, beforeEach, expect, mock, spyOn, test } from 'bun:test'

mock.module('#app', () => ({ useRuntimeConfig: () => ({}), useState: () => undefined }))
const { fetchBuildId, startupAssets, warmBuild } = await import('~/utils/buildUpdate')
const page = new URL('https://example.test/panel/nodes/local')
const directory = new URL('/panel/assets/', page)
const entry = '<script type="module" src="assets/entry.js"></script>'
const signal = new AbortController().signal
const originalParser = globalThis.DOMParser

// Bun has HTMLRewriter but no DOMParser. Use its selector engine on the fixture HTML.
class TestParser {
  parseFromString(source: string) {
    function querySelectorAll(selector: string) {
      const nodes: Array<Pick<Element, 'localName' | 'getAttribute'>> = []
      new HTMLRewriter()
        .on(selector, {
          element(element) {
            const attributes = new Map(element.attributes)
            nodes.push({
              localName: element.tagName,
              getAttribute: (key) => attributes.get(key) ?? null,
            })
          },
        })
        .transform(source)
      return nodes
    }
    return { querySelectorAll, querySelector: (selector: string) => querySelectorAll(selector)[0] }
  }
}

beforeEach(() => {
  Object.assign(globalThis, { DOMParser: TestParser })
})

afterEach(() => {
  if (originalParser) {
    globalThis.DOMParser = originalParser
  } else {
    Reflect.deleteProperty(globalThis, 'DOMParser')
  }
})

function html(content: string, build = 'next') {
  return `<base href="/panel/"><meta name="watchstate-build" content="${build}">${content}`
}

function assets(source: string) {
  const document = new DOMParser().parseFromString(source, 'text/html')
  return startupAssets(document, page, directory, 'next')
}

test('checks the latest manifest without caching', async () => {
  using read = spyOn(globalThis, 'fetch').mockResolvedValue(Response.json({ id: 'next' }))
  expect(await fetchBuildId(directory, signal)).toBe('next')
  const [url, options] = read.mock.calls[0]!
  if (!(url instanceof URL)) {
    throw new Error('Expected a manifest URL')
  }
  expect(url.pathname).toBe('/panel/assets/builds/latest.json')
  expect(url.searchParams.has('t')).toBe(true)
  expect(options).toMatchObject({ cache: 'no-store', redirect: 'error', signal })
})

test('rejects invalid manifests', async () => {
  using read = spyOn(globalThis, 'fetch')
  for (const response of [
    Response.json({ id: 'next' }, { status: 503 }),
    new Response('<html>'),
    Response.json(null),
    Response.json({ id: 1 }),
    Response.json({ id: ' ' }),
  ]) {
    read.mockResolvedValueOnce(response)
    await expect(fetchBuildId(directory, signal)).rejects.toThrow()
  }
})

test('resolves unique startup files', () => {
  const source = html(`
    <link rel="modulepreload" href="/panel/assets/entry.js#preload">
    <link rel="modulepreload" href="assets/node.js">
    <link rel="stylesheet" href="assets/entry.css">
    <link rel="preload" as="style" href="assets/node.css">
    <link rel="preload" as="font" href="fonts/body.woff2">
    ${entry}
  `)
  expect(assets(source).map((asset) => asset.href)).toEqual([
    'https://example.test/panel/assets/entry.js',
    'https://example.test/panel/assets/node.js',
    'https://example.test/panel/assets/entry.css',
    'https://example.test/panel/assets/node.css',
  ])
})

test('requires a matching page and module entry', () => {
  for (const source of [entry, html(entry, 'previous'), html('')]) {
    expect(() => assets(source)).toThrow()
  }
})

test('rejects unrelated startup files', () => {
  for (const href of [
    'https://cdn.example.test/panel/assets/file.js',
    '/panel/assets-other/file.js',
    'assets/file.css',
    '',
  ]) {
    expect(() => assets(html(`${entry}<link rel="modulepreload" href="${href}">`))).toThrow()
  }
})

test('bounds unique startup files', () => {
  const links = Array.from(
    { length: 128 },
    (_, index) => `<link rel="modulepreload" href="assets/chunk-${index}.js">`,
  )
  expect(assets(html(entry + links.slice(1).join('')))).toHaveLength(128)
  expect(() => assets(html(entry + links.join('')))).toThrow()
})

const shell = () => new Response(html(entry), { headers: { 'Content-Type': 'text/html' } })

test('retries after an HTML fallback for a missing module', async () => {
  const script = new Response('export {}', { headers: { 'Content-Type': 'text/javascript' } })
  using read = spyOn(globalThis, 'fetch')
  read.mockResolvedValueOnce(shell()).mockResolvedValueOnce(shell())
  await expect(warmBuild(page, directory, 'next', signal)).rejects.toThrow()
  read.mockResolvedValueOnce(shell()).mockResolvedValueOnce(script)
  await warmBuild(page, directory, 'next', signal)
  expect(script.bodyUsed).toBe(true)
})

test('rejects an interrupted download', async () => {
  const stream = new ReadableStream({
    pull(controller) {
      controller.error(new Error('Disconnected'))
    },
  })
  const script = new Response(stream, { headers: { 'Content-Type': 'application/javascript' } })
  using read = spyOn(globalThis, 'fetch')
  read.mockResolvedValueOnce(shell()).mockResolvedValueOnce(script)
  await expect(warmBuild(page, directory, 'next', signal)).rejects.toThrow()
})
