import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';

const authState = vi.hoisted(() => ({
  accessToken: null as string | null,
  refreshToken: null as string | null,
  clearAuth: vi.fn(),
}));

vi.mock('@/features/auth/stores/auth-store', () => ({
  useAuthStore: {
    getState: () => authState,
  },
}));

// A single tab: a refresh runs at once instead of waiting for the origin's auth lock.
vi.mock('@/features/auth/services/auth-coordination', () => ({
  coordinateRefresh: ({ refresh }: { refresh: () => Promise<void> }) => refresh(),
}));

vi.mock('@/shared/crypto/dpop-store', () => ({
  getDpopKeyPair: vi.fn(() => null),
  getDpopNonce: () => null,
  setDpopNonce: vi.fn(),
}));

vi.mock('@/shared/crypto/dpop-proof', () => ({
  createDpopProof: vi.fn(),
}));

import { buildHtu, customInstance, AXIOS_INSTANCE } from '../axios-instance';
import Axios from 'axios';
import MockAdapter from 'axios-mock-adapter';
import { bookOriginalFile, getVideoPlaybackPreview, podcastListSave } from '../gen/endpoints';
import { getDpopKeyPair } from '@/shared/crypto/dpop-store';
import { createDpopProof } from '@/shared/crypto/dpop-proof';
import { advanceAuthorization, bindOwnershipToSignal, captureOwnership, setAuthorityPending, synchronizeOwnership } from '@/shared/live/ownership';

describe('DPoP request URI', () => {
  it.each([
    ['http://baander.app:49153/api/auth/login', 'http://baander.app:49153/api/auth/login'],
    ['https://baander.app:8443/api/auth/login', 'https://baander.app:8443/api/auth/login'],
    ['http://baander.app:49153/api/images/cover/file?preset=thumb#preview', 'http://baander.app:49153/api/images/cover/file'],
    ['https://baander.app:8443/api/images/cover/file?preset=thumb#preview', 'https://baander.app:8443/api/images/cover/file'],
  ])('binds %s to its actual scheme, authority and path', (requestUrl, expectedHtu) => {
    expect(buildHtu(requestUrl)).toBe(expectedHtu);
  });

  it('resolves relative requests against the configured API origin', () => {
    const previousApiUrl = window.__BAANDER_API_URL__;
    window.__BAANDER_API_URL__ = 'http://api.baander.app:49153';
    try {
      expect(buildHtu('/api/auth/login?redirect=movies#form')).toBe('http://api.baander.app:49153/api/auth/login');
    } finally {
      window.__BAANDER_API_URL__ = previousApiUrl;
    }
  });
});

describe('customInstance', () => {
  let mock: MockAdapter;

  beforeEach(() => {
    mock = new MockAdapter(AXIOS_INSTANCE);
  });

  afterEach(() => mock.restore());

  it('requests generated timeline previews as authenticated binary data', async () => {
    const image = new Blob(['preview'], { type: 'image/jpeg' });
    const controller = new AbortController();
    mock.onGet('/api/videos/movie/timeline-preview').reply(config => {
      expect(config.responseType).toBe('blob');
      expect(config.signal).toBe(controller.signal);
      return [200, image, { 'Content-Type': 'image/jpeg' }];
    });

    const result = await getVideoPlaybackPreview('movie', undefined, { signal: controller.signal });

    expect(result).toBe(image);
    expect(result.type).toBe('image/jpeg');
  });

  it.each([
    { what: 'the original of a book', path: '/api/books/book/file', ask: () => bookOriginalFile('book') },
    { what: 'the list of the subscriptions', path: '/api/podcasts/subscriptions/list', ask: () => podcastListSave() },
  ])('answers $what as a file', async ({ path, ask }) => {
    const types: unknown[] = [];
    mock.onGet().reply(config => {
      types.push([config.url, config.responseType]);
      return [200, new Blob(['file'])];
    });

    expect(await ask()).toBeInstanceOf(Blob);
    expect(types).toEqual([[path, 'blob']]);
  });

  it('returns body data without transport metadata', async () => {
    const body = { data: { name: 'test', value: 42 } };
    mock.onGet('/api/test').reply(200, body, { 'X-Baander-Test': 'header-val' });

    const result = await customInstance<Record<string, unknown>>('/api/test', {
      method: 'GET',
    });

    expect(result).toEqual(body);
    expect(result.data).toEqual({ name: 'test', value: 42 });
    expect(result).not.toHaveProperty('headers');
  });

  it('handles backend envelope without double-nesting', async () => {
    const body = { data: { challengeKey: 'abc', options: { rp: 'test' } } };
    mock.onPost('/api/auth/passkey/options').reply(200, body);

    const result = await customInstance<Record<string, unknown>>(
      '/api/auth/passkey/options',
      { method: 'POST' },
    );

    expect(result.data).toEqual({ challengeKey: 'abc', options: { rp: 'test' } });
    expect(result).toEqual(body);
  });

  it('handles paginated response with data array', async () => {
    const body = { data: [{ id: 1 }, { id: 2 }], current_page: 1, last_page: 3 };
    mock.onGet('/api/artists').reply(200, body);

    const result = await customInstance<Record<string, unknown>>('/api/artists', {
      method: 'GET',
    });

    expect(result.data).toEqual([{ id: 1 }, { id: 2 }]);
    expect(result.current_page).toBe(1);
    expect(result.last_page).toBe(3);
    expect(result).toEqual(body);
  });

  it('handles 204 No Content', async () => {
    mock.onDelete('/api/test/1').reply(204, '');

    const result = await customInstance<void>('/api/test/1', {
      method: 'DELETE',
    });

    expect(result).toBeUndefined();
  });

  it('propagates error responses', async () => {
    mock.onPost('/api/test').reply(422, { message: 'Validation failed' });

    await expect(
      customInstance('/api/test', { method: 'POST', body: '{}' }),
    ).rejects.toThrow();
  });

  it('preserves body properties without transport metadata', async () => {
    const body = { token: 'abc123', expires: 3600 };
    mock.onPost('/api/auth/refresh').reply(200, body);

    const result = await customInstance<Record<string, unknown>>('/api/auth/refresh', {
      method: 'POST',
      body: JSON.stringify({ refreshToken: 'rt' }),
    });

    expect(result.token).toBe('abc123');
    expect(result.expires).toBe(3600);
    expect(result).toEqual(body);
    expect(result).not.toHaveProperty('headers');
  });
});


describe('file-based desktop API requests', () => {
  it('signs configured API requests while keeping proofs off foreign requests', async () => {
    const previousBase = AXIOS_INSTANCE.defaults.baseURL;
    const api = 'https://api.baander.app';
    const mock = new MockAdapter(AXIOS_INSTANCE);
    vi.stubGlobal('window', {
      __BAANDER_API_URL__: api,
      location: { origin: 'null', href: 'file:///opt/baander/index.html#/login' },
    });
    AXIOS_INSTANCE.defaults.baseURL = api;
    vi.mocked(getDpopKeyPair).mockReturnValue({} as NonNullable<ReturnType<typeof getDpopKeyPair>>);
    vi.mocked(createDpopProof).mockResolvedValue('signed-proof');
    mock.onGet('/api/test').reply(config => {
      expect(config.headers?.DPoP).toBe('signed-proof');
      return [200, {}];
    });
    mock.onGet('https://foreign.baander.app/data').reply(config => {
      expect(config.headers?.DPoP).toBeUndefined();
      expect(config.headers?.Authorization).toBeUndefined();
      return [200, {}];
    });
    try {
      await AXIOS_INSTANCE.get('/api/test');
      await AXIOS_INSTANCE.get('https://foreign.baander.app/data', {
        headers: { DPoP: 'must-not-leak', Authorization: 'must-not-leak' },
      });
    } finally {
      mock.restore();
      AXIOS_INSTANCE.defaults.baseURL = previousBase;
      vi.mocked(getDpopKeyPair).mockReturnValue(null);
      vi.mocked(createDpopProof).mockReset();
      vi.unstubAllGlobals();
    }
  });
});


describe('API ownership fencing', () => {
  let mock: MockAdapter;

  beforeEach(() => {
    mock = new MockAdapter(AXIOS_INSTANCE);
    synchronizeOwnership('principal-a');
  });

  afterEach(() => {
    mock.restore();
    setAuthorityPending(false);
    synchronizeOwnership(null);
  });

  it('holds resource reads until authority recovery while allowing control requests', async () => {
    setAuthorityPending(true);
    mock.onGet('/api/protected').reply(200, { data: 'permitted' });
    mock.onGet('/api/auth/me').reply(200, { data: 'current-account' });
    mock.onGet('/api/auth/passkey').reply(200, { data: [] });
    mock.onPost('/api/auth/login/passkey').reply(200, {});
    mock.onGet('/api/live/recovery').reply(200, { data: 'authority' });
    mock.onPost('/api/ws/tickets').reply(200, { data: 'ticket' });
    const resource = AXIOS_INSTANCE.get('/api/protected');
    const account = AXIOS_INSTANCE.get('/api/auth/me');
    const passkeys = AXIOS_INSTANCE.get('/api/auth/passkey');

    await expect(AXIOS_INSTANCE.post('/api/auth/login/passkey')).resolves.toHaveProperty('status', 200);
    await expect(AXIOS_INSTANCE.get('/api/live/recovery')).resolves.toHaveProperty('status', 200);
    await expect(AXIOS_INSTANCE.post('/api/ws/tickets')).resolves.toHaveProperty('status', 200);
    expect(mock.history.get.map(config => config.url)).toEqual(['/api/live/recovery']);

    setAuthorityPending(false);
    await expect(resource).resolves.toHaveProperty('data', { data: 'permitted' });
    await expect(account).resolves.toHaveProperty('data', { data: 'current-account' });
    await expect(passkeys).resolves.toHaveProperty('data', { data: [] });
  });

  it('cancels a queued read when its signal aborts during authority recovery', async () => {
    setAuthorityPending(true);
    const controller = new AbortController();
    mock.onGet('/api/protected').reply(200, {});
    const result = AXIOS_INSTANCE.get('/api/protected', { signal: controller.signal }).catch(error => error);
    await Promise.resolve();
    controller.abort();

    expect(await result).toMatchObject({ code: 'ERR_CANCELED' });
    expect(mock.history.get).toHaveLength(0);
  });

  it('rejects a stale query signal before issuing another HTTP attempt', async () => {
    const controller = new AbortController();
    bindOwnershipToSignal(controller.signal, captureOwnership());
    advanceAuthorization();
    mock.onGet('/api/protected').reply(200, {});

    await expect(AXIOS_INSTANCE.get('/api/protected', { signal: controller.signal }))
      .rejects.toMatchObject({ code: 'ERR_CANCELED' });
    expect(mock.history.get).toHaveLength(0);
  });

  it('rejects a successful old-principal response even when its DPoP key is unchanged', async () => {
    let finish!: () => void;
    let started!: () => void;
    const received = new Promise<void>(resolve => { started = resolve; });
    mock.onGet('/api/protected').reply(() => new Promise(resolve => {
      finish = () => resolve([200, { data: 'old-private-data' }]);
      started();
    }));
    const result = AXIOS_INSTANCE.get('/api/protected').then(
      response => response.data,
      error => error,
    );
    await received;
    synchronizeOwnership('principal-b');
    finish();
    expect(await result).toMatchObject({ code: 'ERR_CANCELED' });
  });

  it('rejects successful responses started before same-account access loss', async () => {
    let finish!: () => void;
    let started!: () => void;
    const received = new Promise<void>(resolve => { started = resolve; });
    mock.onGet('/api/protected').reply(() => new Promise(resolve => {
      finish = () => resolve([200, { data: 'removed-access' }]);
      started();
    }));
    const result = AXIOS_INSTANCE.get('/api/protected').then(
      response => response.data,
      error => error,
    );
    await received;
    advanceAuthorization();
    finish();
    expect(await result).toMatchObject({ code: 'ERR_CANCELED' });
  });

  it('fences old errors before nonce retries can issue a replacement request', async () => {
    let finish!: () => void;
    let started!: () => void;
    const received = new Promise<void>(resolve => { started = resolve; });
    mock.onGet('/api/protected').reply(() => new Promise(resolve => {
      finish = () => resolve([400, { error: 'use_dpop_nonce' }, { 'dpop-nonce': 'old-nonce' }]);
      started();
    }));
    const result = AXIOS_INSTANCE.get('/api/protected').catch(error => error);
    await received;
    advanceAuthorization();
    finish();
    expect(await result).toMatchObject({ code: 'ERR_CANCELED' });
    expect(mock.history.get).toHaveLength(1);
  });
});

describe('a refresh the server rejects', () => {
  const origin = 'https://web.baander.app';
  const page = `${origin}/verify-email`;
  const unauthorized = { error: { message: 'Unauthorized.', code: 401 } };
  let api: MockAdapter;
  let refresh: MockAdapter;
  let location: { origin: string; href: string };

  beforeEach(() => {
    api = new MockAdapter(AXIOS_INSTANCE);
    refresh = new MockAdapter(Axios);
    refresh.onPost(`${origin}/api/auth/refresh`).reply(401, unauthorized);
    location = { origin, href: page };
    vi.stubGlobal('window', { location });
    authState.accessToken = 'stale-access-token';
    authState.refreshToken = 'stale-refresh-token';
    authState.clearAuth.mockImplementation(() => {
      authState.accessToken = null;
      authState.refreshToken = null;
    });
    vi.mocked(getDpopKeyPair).mockReturnValue({} as NonNullable<ReturnType<typeof getDpopKeyPair>>);
    vi.mocked(createDpopProof).mockResolvedValue('signed-proof');
  });

  afterEach(() => {
    api.restore();
    refresh.restore();
    vi.unstubAllGlobals();
    authState.accessToken = null;
    authState.refreshToken = null;
    authState.clearAuth.mockReset();
    vi.mocked(getDpopKeyPair).mockReturnValue(null);
    vi.mocked(createDpopProof).mockReset();
  });

  it('signs the tab out and loads the login page', async () => {
    api.onGet('/api/protected').reply(401, unauthorized);

    await expect(customInstance('/api/protected', { method: 'GET' })).rejects.toMatchObject({ response: { status: 401 } });

    expect(authState.clearAuth).toHaveBeenCalledOnce();
    expect(location.href).toBe('/login');
  });

  it('signs the tab out but keeps the page of a request that asked to', async () => {
    api.onPost('/api/auth/email/verify').reply(401, unauthorized);

    const verify = customInstance('/api/auth/email/verify', { method: 'POST', body: '{}', keepPageOnSignOut: true });

    await expect(verify).rejects.toMatchObject({ response: { status: 401 } });
    expect(authState.clearAuth).toHaveBeenCalledOnce();
    expect(location.href).toBe(page);
  });

  it('keeps the page while such a request is in flight and another request ends the session', async () => {
    let answerVerify!: () => void;
    api.onPost('/api/auth/email/verify').reply(() => new Promise(resolve => {
      answerVerify = () => resolve([401, unauthorized]);
    }));
    api.onGet('/api/protected').reply(401, unauthorized);
    const verify = customInstance('/api/auth/email/verify', { method: 'POST', body: '{}', keepPageOnSignOut: true })
      .catch((error: unknown) => error);

    await expect(customInstance('/api/protected', { method: 'GET' })).rejects.toMatchObject({ response: { status: 401 } });
    answerVerify();

    expect(await verify).toMatchObject({ response: { status: 401 } });
    expect(authState.clearAuth).toHaveBeenCalledOnce();
    expect(location.href).toBe(page);
  });
});
