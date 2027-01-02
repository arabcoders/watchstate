import type { FetchEventSourceInit } from '~/types';

async function readEvents(
  body: ReadableStream<Uint8Array>,
  signal: AbortSignal,
  headers: Headers,
  onmessage: FetchEventSourceInit['onmessage'],
): Promise<void> {
  const reader = body.getReader();
  const decoder = new TextDecoder();
  let pending = '';
  let id = '';
  let event = '';
  let data: Array<string> = [];

  try {
    while (!signal.aborted) {
      const { done, value } = await reader.read();
      if (done) {
        return;
      }

      const lines = (pending + decoder.decode(value, { stream: true })).split('\n');
      pending = lines.pop() ?? '';
      for (const raw of lines) {
        signal.throwIfAborted();
        const line = raw.endsWith('\r') ? raw.slice(0, -1) : raw;
        if ('' === line) {
          if (0 < data.length) {
            await onmessage({ id, event, data: data.join('\n') });
            if (id) {
              headers.set('Last-Event-ID', id);
            }
          }
          id = '';
          event = '';
          data = [];
          continue;
        }

        const colon = line.indexOf(':');
        if (0 >= colon) {
          continue;
        }
        const field = line.slice(0, colon);
        const content = line.slice(colon + 1).replace(/^ /, '');
        if ('data' === field) {
          data.push(content);
        } else if ('event' === field) {
          event = content;
        } else if ('id' === field) {
          id = content;
        }
      }
    }
  } finally {
    reader.releaseLock();
  }
}

export async function fetchEventSource(url: string, options: FetchEventSourceInit): Promise<void> {
  const headers = new Headers(options.headers);
  headers.set('Accept', 'text/event-stream');
  const { signal } = options;
  let attempt: AbortController | undefined;
  let resume: (() => void) | undefined;

  const interrupt = (): void => {
    attempt?.abort();
    resume?.();
  };
  document.addEventListener('visibilitychange', interrupt);
  signal.addEventListener('abort', interrupt);
  try {
    while (!signal.aborted) {
      if (document.hidden) {
        await new Promise<void>((resolve) => {
          resume = resolve;
        });
        resume = undefined;
        continue;
      }

      attempt = new AbortController();
      const current = attempt.signal;
      try {
        const response = await fetch(url, { headers, signal: current });
        current.throwIfAborted();
        await options.onopen?.(response);
        if (
          !response.ok ||
          !response.body ||
          !response.headers.get('Content-Type')?.startsWith('text/event-stream')
        ) {
          throw new Error(`Expected an event stream (HTTP ${response.status}).`);
        }

        await readEvents(response.body, current, headers, options.onmessage);
        current.throwIfAborted();
        options.onclose();
        return;
      } catch (error) {
        if (current.aborted) {
          continue;
        }
        const delay = options.onerror?.(error) ?? 1000;
        attempt.abort();
        if (signal.aborted || document.hidden) {
          continue;
        }
        await new Promise<void>((resolve) => {
          const timer = setTimeout(resolve, delay);
          resume = () => {
            clearTimeout(timer);
            resolve();
          };
        });
        resume = undefined;
      } finally {
        attempt.abort();
      }
    }
  } finally {
    document.removeEventListener('visibilitychange', interrupt);
    signal.removeEventListener('abort', interrupt);
  }
}
