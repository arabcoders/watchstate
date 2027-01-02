import { afterEach, beforeEach, describe, expect, it, mock, spyOn } from 'bun:test'
import { fetchEventSource } from '~/utils/fetchEventSource'
import type { FetchEventSourceInit } from '~/types'

let page: EventTarget & { hidden: boolean }
let controller: AbortController
let options: FetchEventSourceInit
const originalDocument = Object.getOwnPropertyDescriptor(globalThis, 'document')

beforeEach(() => {
  page = Object.assign(new EventTarget(), { hidden: false })
  Object.defineProperty(globalThis, 'document', { configurable: true, value: page })
  controller = new AbortController()
  options = {
    headers: { Authorization: 'Token test' },
    signal: controller.signal,
    onmessage: mock(() => {}),
    onclose: mock(() => {}),
    onerror(error) {
      throw error
    },
  }
})

afterEach(() => {
  controller.abort()
  mock.restore()
  if (originalDocument) {
    Object.defineProperty(globalThis, 'document', originalDocument)
  } else {
    Reflect.deleteProperty(globalThis, 'document')
  }
})

function stream(text: string): Response {
  const body = new ReadableStream<Uint8Array>({
    start(source) {
      for (const byte of new TextEncoder().encode(text)) {
        source.enqueue(Uint8Array.of(byte))
      }
      source.close()
    },
  })
  return new Response(body, { headers: { 'Content-Type': 'text/event-stream; charset=UTF-8' } })
}

describe('fetchEventSource', () => {
  it('reads split log batches', async () => {
    spyOn(globalThis, 'fetch').mockResolvedValue(
      stream(': ping\n\nevent: data\r\ndata: café\r\ndata: 二\r\n\r\ndata: incomplete'),
    )
    await fetchEventSource('/logs', options)
    expect(options.onmessage).toHaveBeenCalledTimes(1)
    expect(options.onmessage).toHaveBeenCalledWith({ id: '', event: 'data', data: 'café\n二' })
    expect(options.onclose).toHaveBeenCalledTimes(1)
  })

  it('resumes after the last complete event', async () => {
    const cursors: Array<string | null> = []
    options.headers['Last-Event-ID'] = '3'
    spyOn(globalThis, 'fetch').mockImplementation(async (_url, init) => {
      const headers = new Headers(init?.headers)
      expect(headers.get('Authorization')).toBe('Token test')
      cursors.push(headers.get('Last-Event-ID'))
      return stream(1 === cursors.length ? 'id: 4\nevent: data\ndata: ok\n\nid: 5\n' : 'id: 5\nevent: close\ndata: \n\n')
    })
    options.onclose = () => {
      if (1 === cursors.length) {
        throw new Error('Disconnected')
      }
    }
    options.onerror = (error) => {
      expect(error).toEqual(new Error('Disconnected'))
      return 0
    }
    await fetchEventSource('/console', options)
    expect(cursors).toEqual(['3', '4'])
    expect(options.onmessage).toHaveBeenCalledTimes(2)
  })

  it('propagates fatal errors', async () => {
    const request = spyOn(globalThis, 'fetch').mockResolvedValue(new Response(null, { status: 403 }))
    options.onopen = async (response) => {
      throw new Error(String(response.status))
    }
    await expect(fetchEventSource('/console', options)).rejects.toThrow('403')
    expect(request).toHaveBeenCalledTimes(1)
  })

  it('cancels a pending retry', async () => {
    const request = spyOn(globalThis, 'fetch').mockRejectedValue(new Error('Offline'))
    options.onerror = () => {
      queueMicrotask(() => controller.abort())
      return 60000
    }
    await fetchEventSource('/logs', options)
    expect(request).toHaveBeenCalledTimes(1)
    expect(options.onclose).not.toHaveBeenCalled()
  })

  it('pauses on hidden tabs', async () => {
    const request = spyOn(globalThis, 'fetch')
      .mockImplementationOnce(async (_url, init) => {
        page.hidden = true
        page.dispatchEvent(new Event('visibilitychange'))
        expect(init?.signal?.aborted).toBeTrue()
        return stream('data: stale\n\n')
      })
      .mockResolvedValue(stream('data: current\n\n'))
    const run = fetchEventSource('/logs', options)
    await Bun.sleep(0)
    expect(request).toHaveBeenCalledTimes(1)
    page.hidden = false
    page.dispatchEvent(new Event('visibilitychange'))
    await run
    expect(options.onmessage).toHaveBeenCalledTimes(1)
    expect(options.onmessage).toHaveBeenCalledWith({ id: '', event: '', data: 'current' })
  })
})
