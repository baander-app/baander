export interface TransferHttpResponse {
  status: number;
  headers: {
    etag: string | null;
    contentLength: string | null;
    contentRange: string | null;
  };
  body: AsyncIterable<Uint8Array>;
}

export type TransferRequest = (
  url: string,
  options: { method: 'GET'; headers: Record<string, string>; signal: AbortSignal },
) => Promise<TransferHttpResponse>;

function abortError(signal: AbortSignal): Error {
  return signal.reason instanceof Error ? signal.reason : new DOMException('Aborted', 'AbortError');
}

/**
 * Default transport: Electron's net module on the default session, so HTTPS trusts the same
 * operating-system certificate store and proxy as the renderer. Loopback and test adapters can
 * replace the request function.
 */
export const electronNetRequest: TransferRequest = async (url, { method, headers, signal }) => {
  if (signal.aborted) throw abortError(signal);
  const { net } = await import('electron');
  return new Promise<TransferHttpResponse>((resolve, reject) => {
    const request = net.request({ method, url, redirect: 'follow' });
    request.setHeader('Accept-Encoding', 'identity');
    for (const [name, value] of Object.entries(headers)) request.setHeader(name, value);
    let settled = false;
    const onAbort = () => {
      request.abort();
      if (!settled) {
        settled = true;
        reject(abortError(signal));
      }
    };
    signal.addEventListener('abort', onAbort, { once: true });
    request.on('error', (error) => {
      signal.removeEventListener('abort', onAbort);
      if (!settled) {
        settled = true;
        reject(error);
      }
    });
    request.on('response', (response) => {
      settled = true;
      const header = (name: string): string | null => {
        const value = response.headers[name.toLowerCase()];
        if (Array.isArray(value)) return value[0] ?? null;
        return value ?? null;
      };
      const queue: Uint8Array[] = [];
      let finished = false;
      let failure: unknown = null;
      let wake: (() => void) | null = null;
      const notify = () => {
        const current = wake;
        wake = null;
        current?.();
      };
      response.on('data', (chunk: Uint8Array) => {
        queue.push(chunk instanceof Uint8Array ? chunk : new Uint8Array(chunk));
        notify();
      });
      response.on('end', () => {
        finished = true;
        notify();
      });
      response.on('error', (error: unknown) => {
        failure = error;
        finished = true;
        notify();
      });
      response.on('aborted', () => {
        failure = new Error('The download response was aborted');
        finished = true;
        notify();
      });
      const body = (async function* () {
        try {
          for (;;) {
            if (signal.aborted) throw abortError(signal);
            if (queue.length > 0) {
              yield queue.shift() as Uint8Array;
              continue;
            }
            if (failure !== null) throw failure;
            if (finished) return;
            await new Promise<void>((resolve) => {
              wake = resolve;
            });
          }
        } finally {
          signal.removeEventListener('abort', onAbort);
        }
      })();
      resolve({
        status: response.statusCode,
        headers: {
          etag: header('etag'),
          contentLength: header('content-length'),
          contentRange: header('content-range'),
        },
        body,
      });
    });
    request.end();
  });
};
