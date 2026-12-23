import type { Readable } from 'node:stream';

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
  const { net } = await import('electron');
  if (signal.aborted) throw abortError(signal);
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
      // The stream's own iterator holds the network back while the consumer writes, and ends when an
      // abort destroys the response, which closes it without an error event.
      const stream = response as unknown as Readable;
      // The response can fail before its body is read.
      stream.on('error', () => undefined);
      const body = (async function* () {
        try {
          for await (const chunk of stream) yield chunk as Uint8Array;
        } catch (error) {
          throw signal.aborted ? abortError(signal) : error;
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
