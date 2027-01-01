"use strict";
(() => {
  // src/features/player/services/auth-stream-worker.ts
  var clientAuth = /* @__PURE__ */ new Map();
  var MAX_CLIENTS = 128;
  var MAX_PENDING_PROOFS = 32;
  var MAX_PENDING_REFRESHES = 32;
  var PROOF_DEADLINE_MS = 3e3;
  var REFRESH_DEADLINE_MS = 35e3;
  var pendingProofs = 0;
  var pendingRefreshes = 0;
  var pendingPulls = /* @__PURE__ */ new Map();
  self.addEventListener("install", (event) => {
    event.waitUntil(self.skipWaiting());
  });
  self.addEventListener("activate", (event) => {
    event.waitUntil(self.clients.claim().then(async () => {
      const clients = await self.clients.matchAll();
      clients.forEach((client) => client.postMessage({ type: "SW_REQUEST_TOKEN" }));
    }));
  });
  function parseAuth(snapshot) {
    if (!snapshot || typeof snapshot !== "object") return null;
    const { apiUrl, token, session, revision } = snapshot;
    if (typeof apiUrl !== "string" || token !== null && (typeof token !== "string" || !token) || typeof session !== "number" || !Number.isSafeInteger(session) || session < 0 || typeof revision !== "number" || !Number.isSafeInteger(revision) || revision < 0 || token !== null && session === 0) return null;
    try {
      const url = new URL(apiUrl);
      if (!["https:", "http:"].includes(url.protocol) || url.username || url.password) return null;
      return { accessToken: token, apiOrigin: url.origin, session, revision, nonce: null };
    } catch {
      return null;
    }
  }
  function applyAuth(clientId, next) {
    const previous = clientAuth.get(clientId);
    if (previous && next.revision <= previous.revision) return;
    if (previous && previous.accessToken === next.accessToken && previous.session === next.session && previous.apiOrigin === next.apiOrigin) {
      previous.revision = next.revision;
      return;
    }
    if (!previous && clientAuth.size >= MAX_CLIENTS) clientAuth.delete(clientAuth.keys().next().value);
    clientAuth.set(clientId, next);
  }
  function isSameOriginClient(client) {
    try {
      return new URL(client.url).origin === self.location.origin;
    } catch {
      return false;
    }
  }
  self.addEventListener("message", (event) => {
    const source = event.source;
    if (!source || !("id" in source) || !("url" in source) || !isSameOriginClient(source)) return;
    if (event.data?.type !== "SW_SET_AUTH") return;
    const next = parseAuth(event.data);
    if (next) applyAuth(source.id, next);
  });
  function buildHtu(url) {
    const parsed = new URL(url);
    return `${parsed.origin}${parsed.pathname}`;
  }
  function requestDpopProof(clientId, method, url, auth) {
    if (pendingProofs >= MAX_PENDING_PROOFS) return Promise.resolve({ proof: null, timedOut: false, overflowed: true });
    pendingProofs++;
    return new Promise((resolve) => {
      const channel = new MessageChannel();
      let finished = false;
      const finish = (proof, timedOut = false) => {
        if (finished) return;
        finished = true;
        clearTimeout(timeout);
        channel.port1.onmessage = null;
        channel.port1.onmessageerror = null;
        channel.port1.close();
        channel.port2.close();
        pendingProofs--;
        resolve({ proof, timedOut, overflowed: false });
      };
      const timeout = setTimeout(() => finish(null, true), PROOF_DEADLINE_MS);
      channel.port1.onmessageerror = () => finish(null);
      channel.port1.onmessage = (event) => {
        if (event.data?.type === "SW_DPOP_PROOF" && typeof event.data.proof === "string" && event.data.proof && clientAuth.get(clientId) === auth) {
          if (typeof event.data.nonce === "string") auth.nonce = event.data.nonce;
          finish(event.data.proof);
        } else finish(null);
      };
      self.clients.get(clientId).then((client) => {
        if (finished) return;
        if (!client || client.id !== clientId || !isSameOriginClient(client) || clientAuth.get(clientId) !== auth) {
          finish(null);
          return;
        }
        client.postMessage({
          type: "SW_SIGN_DPOP",
          method,
          url,
          nonce: auth.nonce ?? void 0,
          token: auth.accessToken,
          session: auth.session
        }, [channel.port2]);
      }).catch(() => finish(null));
    });
  }
  function requestAuthRefresh(clientId, method, url, auth) {
    if (pendingRefreshes >= MAX_PENDING_REFRESHES) return Promise.resolve("overflowed");
    pendingRefreshes++;
    return new Promise((resolve) => {
      const channel = new MessageChannel();
      let finished = false;
      const finish = (outcome) => {
        if (finished) return;
        finished = true;
        clearTimeout(timeout);
        channel.port1.onmessage = null;
        channel.port1.onmessageerror = null;
        channel.port1.close();
        channel.port2.close();
        pendingRefreshes--;
        resolve(outcome);
      };
      const timeout = setTimeout(() => finish("failed"), REFRESH_DEADLINE_MS);
      channel.port1.onmessageerror = () => finish("failed");
      channel.port1.onmessage = (event) => {
        const next = event.data?.type === "SW_AUTH_REFRESHED" ? parseAuth(event.data.auth) : null;
        const current = clientAuth.get(clientId);
        if (!next || !current || next.session !== auth.session || next.apiOrigin !== auth.apiOrigin || current.session !== auth.session || current.apiOrigin !== auth.apiOrigin || !current.accessToken) {
          finish("failed");
          return;
        }
        applyAuth(clientId, next);
        finish("refreshed");
      };
      self.clients.get(clientId).then((client) => {
        if (finished) return;
        const current = clientAuth.get(clientId);
        if (!client || client.id !== clientId || !isSameOriginClient(client) || !current?.accessToken || current.session !== auth.session || current.apiOrigin !== auth.apiOrigin) {
          finish("failed");
          return;
        }
        client.postMessage({ type: "SW_REFRESH_AUTH", method, url, token: auth.accessToken, session: auth.session }, [channel.port2]);
      }).catch(() => finish("failed"));
    });
  }
  function requestAuthPull(clientId) {
    const pending = pendingPulls.get(clientId);
    if (pending) return pending;
    const pull = new Promise((resolve) => {
      const channel = new MessageChannel();
      let finished = false;
      const finish = () => {
        if (finished) return;
        finished = true;
        clearTimeout(timeout);
        channel.port1.onmessage = null;
        channel.port1.onmessageerror = null;
        channel.port1.close();
        channel.port2.close();
        pendingPulls.delete(clientId);
        resolve();
      };
      const timeout = setTimeout(finish, PROOF_DEADLINE_MS);
      channel.port1.onmessageerror = finish;
      channel.port1.onmessage = (event) => {
        const next = event.data?.type === "SW_AUTH_PULLED" ? parseAuth(event.data.auth) : null;
        if (next) applyAuth(clientId, next);
        finish();
      };
      self.clients.get(clientId).then((client) => {
        if (finished) return;
        if (!client || client.id !== clientId || !isSameOriginClient(client)) {
          finish();
          return;
        }
        client.postMessage({ type: "SW_PULL_AUTH" }, [channel.port2]);
      }).catch(finish);
    });
    pendingPulls.set(clientId, pull);
    return pull;
  }
  function authorizedFetch(request, auth, proof) {
    const headers = new Headers(request.headers);
    headers.set("Authorization", `DPoP ${auth.accessToken}`);
    headers.set("DPoP", proof);
    return fetch(request, { headers, mode: "cors", credentials: "omit", redirect: "error" });
  }
  var RETRYABLE_AUDIO_PATHS = /* @__PURE__ */ new Set(["/api/stream/track", "/api/stream/original/track", "/api/stream/original/spoken"]);
  function relayRetryAfter(clientId, url, response) {
    if (response.status !== 503 || !RETRYABLE_AUDIO_PATHS.has(url.pathname)) return;
    const header = response.headers.get("retry-after")?.trim() ?? "";
    if (!/^\d{1,4}$/.test(header)) return;
    self.clients.get(clientId).then((client) => {
      if (client && client.id === clientId && isSameOriginClient(client)) {
        client.postMessage({ type: "SW_STREAM_RETRY_AFTER", url: url.href, seconds: Number(header) });
      }
    }).catch(() => {
    });
  }
  function updateNonce(clientId, auth, response) {
    if (clientAuth.get(clientId) !== auth) return;
    const nonce = response.headers.get("dpop-nonce");
    if (nonce) auth.nonce = nonce;
  }
  function serviceUnavailable(clientId, url) {
    const response = new Response(null, { status: 503, headers: { "Retry-After": "1" } });
    relayRetryAfter(clientId, url, response);
    return response;
  }
  function isCredentialedPath(pathname) {
    return pathname.startsWith("/api/stream/") || pathname.startsWith("/api/images/");
  }
  async function serveAuthorized(event, url, auth) {
    const htu = buildHtu(url.href);
    let requestAuth = auth;
    const initialProof = await requestDpopProof(event.clientId, event.request.method, htu, requestAuth);
    if (initialProof.overflowed) return serviceUnavailable(event.clientId, url);
    let { proof } = initialProof;
    const latest = clientAuth.get(event.clientId);
    if (!initialProof.timedOut && latest?.accessToken && latest.accessToken !== auth.accessToken && latest.session === auth.session && latest.apiOrigin === auth.apiOrigin) {
      requestAuth = latest;
      const secondProof = await requestDpopProof(event.clientId, event.request.method, htu, requestAuth);
      if (secondProof.overflowed) return serviceUnavailable(event.clientId, url);
      ({ proof } = secondProof);
    }
    if (!proof || clientAuth.get(event.clientId) !== requestAuth) return fetch(event.request);
    const response = await authorizedFetch(event.request, requestAuth, proof);
    updateNonce(event.clientId, requestAuth, response);
    if (response.status !== 401) {
      relayRetryAfter(event.clientId, url, response);
      return response;
    }
    const refresh = await requestAuthRefresh(event.clientId, event.request.method, htu, requestAuth);
    if (refresh === "overflowed") {
      response.body?.cancel().catch(() => {
      });
      return serviceUnavailable(event.clientId, url);
    }
    if (refresh === "failed") return response;
    const refreshed = clientAuth.get(event.clientId);
    if (!refreshed?.accessToken || refreshed.session !== auth.session || refreshed.apiOrigin !== auth.apiOrigin) return response;
    const retryProof = await requestDpopProof(event.clientId, event.request.method, htu, refreshed);
    if (retryProof.overflowed) {
      response.body?.cancel().catch(() => {
      });
      return serviceUnavailable(event.clientId, url);
    }
    if (!retryProof.proof || clientAuth.get(event.clientId) !== refreshed) return response;
    response.body?.cancel().catch(() => {
    });
    const retry = await authorizedFetch(event.request, refreshed, retryProof.proof);
    updateNonce(event.clientId, refreshed, retry);
    relayRetryAfter(event.clientId, url, retry);
    return retry;
  }
  async function serveAfterPull(event, url) {
    await requestAuthPull(event.clientId);
    const auth = clientAuth.get(event.clientId);
    if (!auth) return serviceUnavailable(event.clientId, url);
    if (url.origin !== auth.apiOrigin || !auth.accessToken) return fetch(event.request);
    return serveAuthorized(event, url, auth);
  }
  self.addEventListener("fetch", (event) => {
    const url = new URL(event.request.url);
    if (!isCredentialedPath(url.pathname) || !["GET", "HEAD"].includes(event.request.method)) return;
    const auth = clientAuth.get(event.clientId);
    if (auth) {
      if (!auth.accessToken || url.origin !== auth.apiOrigin) return;
      event.respondWith(serveAuthorized(event, url, auth));
      return;
    }
    if (!event.clientId || event.request.mode === "navigate") return;
    event.respondWith(serveAfterPull(event, url));
  });

  // ../shared/crypto/auth-db.ts
  var DB_NAME = "baander-auth";
  var DB_VERSION = 1;
  var STORE_NAME = "auth";
  var RECORD_ID = "current";
  var PENDING_LOGOUTS_ID = "pending-logouts";
  function openDb() {
    return new Promise((resolve, reject) => {
      const request = indexedDB.open(DB_NAME, DB_VERSION);
      request.onupgradeneeded = () => {
        const db = request.result;
        if (!db.objectStoreNames.contains(STORE_NAME)) {
          db.createObjectStore(STORE_NAME, { keyPath: "id" });
        }
      };
      request.onsuccess = () => resolve(request.result);
      request.onerror = () => reject(request.error);
    });
  }
  function hasEpoch(record) {
    return typeof record === "object" && record !== null && typeof record.epoch === "number";
  }
  function recordToAuth(record) {
    if (record.cleared) {
      return { epoch: record.epoch, cleared: true };
    }
    return {
      epoch: record.epoch,
      accessToken: record.accessToken,
      refreshToken: record.refreshToken,
      user: record.user,
      nonce: record.nonce,
      keyPair: {
        publicKey: record.cryptoKeyPair.publicKey,
        privateKey: record.cryptoKeyPair.privateKey,
        jwk: record.publicJwk,
        jkt: record.jkt
      }
    };
  }
  function liveRecord(data, epoch) {
    if (!data.keyPair) {
      throw new Error("Cannot save auth without key pair to IndexedDB");
    }
    return {
      id: RECORD_ID,
      epoch,
      cleared: false,
      cryptoKeyPair: {
        publicKey: data.keyPair.publicKey,
        privateKey: data.keyPair.privateKey
      },
      publicJwk: data.keyPair.jwk,
      jkt: data.keyPair.jkt,
      accessToken: data.accessToken,
      refreshToken: data.refreshToken,
      user: data.user,
      nonce: data.nonce
    };
  }
  function toStoredPendingLogout(entry) {
    return {
      id: entry.id,
      createdAt: entry.createdAt,
      cryptoKeyPair: {
        publicKey: entry.keyPair.publicKey,
        privateKey: entry.keyPair.privateKey
      },
      publicJwk: entry.keyPair.jwk,
      jkt: entry.keyPair.jkt,
      accessToken: entry.accessToken,
      refreshToken: entry.refreshToken,
      accessTokenExpiresAt: entry.accessTokenExpiresAt,
      origin: entry.origin,
      attempts: entry.attempts
    };
  }
  function toPendingLogoutEntry(stored) {
    return {
      id: stored.id,
      createdAt: stored.createdAt,
      keyPair: {
        publicKey: stored.cryptoKeyPair?.publicKey,
        privateKey: stored.cryptoKeyPair?.privateKey,
        jwk: stored.publicJwk,
        jkt: stored.jkt
      },
      accessToken: stored.accessToken,
      refreshToken: stored.refreshToken,
      accessTokenExpiresAt: stored.accessTokenExpiresAt ?? null,
      origin: stored.origin,
      attempts: stored.attempts ?? 0
    };
  }
  function pendingEntries(raw) {
    const entries = raw?.entries;
    if (!Array.isArray(entries)) return [];
    return entries.filter((entry) => typeof entry === "object" && entry !== null && typeof entry.id === "string");
  }
  var IndexedDbAuthStorage = class {
    async load() {
      const raw = await this.read(RECORD_ID);
      if (raw === void 0 || raw === null) return null;
      if (hasEpoch(raw)) return recordToAuth(raw);
      await this.wipe();
      return null;
    }
    async save(data, expectedEpoch) {
      const record = liveRecord(data, (expectedEpoch ?? 0) + 1);
      const db = await openDb();
      return new Promise((resolve, reject) => {
        const tx = db.transaction(STORE_NAME, "readwrite");
        const store = tx.objectStore(STORE_NAME);
        let mismatch;
        const read = store.get(RECORD_ID);
        read.onsuccess = () => {
          const current = read.result;
          const currentEpoch = hasEpoch(current) ? current.epoch : null;
          if (currentEpoch !== expectedEpoch) {
            mismatch = hasEpoch(current) ? recordToAuth(current) : null;
            tx.abort();
            return;
          }
          store.put(record);
        };
        tx.oncomplete = () => {
          db.close();
          resolve({ ok: true, epoch: record.epoch });
        };
        tx.onabort = () => {
          db.close();
          if (mismatch !== void 0) resolve({ ok: false, current: mismatch });
          else reject(tx.error ?? new Error("Auth record write aborted"));
        };
        tx.onerror = () => {
          db.close();
          reject(tx.error);
        };
      });
    }
    async clear() {
      const db = await openDb();
      return new Promise((resolve, reject) => {
        const tx = db.transaction(STORE_NAME, "readwrite");
        const store = tx.objectStore(STORE_NAME);
        let epoch = 0;
        const read = store.get(RECORD_ID);
        read.onsuccess = () => {
          const current = read.result;
          epoch = (hasEpoch(current) ? current.epoch : 0) + 1;
          const tombstone = { id: RECORD_ID, epoch, cleared: true };
          store.put(tombstone);
        };
        tx.oncomplete = () => {
          db.close();
          resolve(epoch);
        };
        tx.onabort = () => {
          db.close();
          reject(tx.error ?? new Error("Auth record clear aborted"));
        };
        tx.onerror = () => {
          db.close();
          reject(tx.error);
        };
      });
    }
    async beginLogout(entry) {
      const stored = toStoredPendingLogout(entry);
      let epoch = 0;
      await this.readwrite((store) => {
        const readCurrent = store.get(RECORD_ID);
        readCurrent.onsuccess = () => {
          epoch = (hasEpoch(readCurrent.result) ? readCurrent.result.epoch : 0) + 1;
        };
        const readList = store.get(PENDING_LOGOUTS_ID);
        readList.onsuccess = () => {
          const entries = pendingEntries(readList.result).filter((existing) => existing.id !== stored.id);
          entries.push(stored);
          store.put({ id: PENDING_LOGOUTS_ID, entries });
          const tombstone = { id: RECORD_ID, epoch, cleared: true };
          store.put(tombstone);
        };
      });
      return epoch;
    }
    async listPendingLogouts() {
      return pendingEntries(await this.read(PENDING_LOGOUTS_ID)).map(toPendingLogoutEntry);
    }
    async updatePendingLogout(id, patch) {
      let found = false;
      await this.readwrite((store) => {
        const read = store.get(PENDING_LOGOUTS_ID);
        read.onsuccess = () => {
          const entries = pendingEntries(read.result);
          const index = entries.findIndex((entry) => entry.id === id);
          if (index === -1) return;
          found = true;
          entries[index] = { ...entries[index], ...patch };
          store.put({ id: PENDING_LOGOUTS_ID, entries });
        };
      });
      return found;
    }
    async removePendingLogout(id) {
      await this.readwrite((store) => {
        const read = store.get(PENDING_LOGOUTS_ID);
        read.onsuccess = () => {
          const entries = pendingEntries(read.result);
          if (!entries.some((entry) => entry.id === id)) return;
          store.put({ id: PENDING_LOGOUTS_ID, entries: entries.filter((entry) => entry.id !== id) });
        };
      });
    }
    /** The record stored under `id`, in one readonly transaction; undefined when there is none. */
    async read(id) {
      const db = await openDb();
      return new Promise((resolve, reject) => {
        const tx = db.transaction(STORE_NAME, "readonly");
        const request = tx.objectStore(STORE_NAME).get(id);
        request.onsuccess = () => resolve(request.result);
        request.onerror = () => {
          db.close();
          reject(request.error);
        };
        tx.oncomplete = () => db.close();
        tx.onerror = () => {
          db.close();
          reject(tx.error);
        };
      });
    }
    /** Runs `work` against the store in one readwrite transaction; resolves once it committed. */
    async readwrite(work) {
      const db = await openDb();
      return new Promise((resolve, reject) => {
        const tx = db.transaction(STORE_NAME, "readwrite");
        work(tx.objectStore(STORE_NAME));
        tx.oncomplete = () => {
          db.close();
          resolve();
        };
        tx.onabort = () => {
          db.close();
          reject(tx.error ?? new Error("Auth store write aborted"));
        };
        tx.onerror = () => {
          db.close();
          reject(tx.error);
        };
      });
    }
    wipe() {
      return this.readwrite((store) => {
        store.delete(RECORD_ID);
      });
    }
  };

  // ../shared/crypto/auth-storage.ts
  function isClearedRecord(record) {
    return "cleared" in record && record.cleared === true;
  }

  // src/shared/crypto/auth-db.ts
  var storage = new IndexedDbAuthStorage();
  function authToLegacy(auth) {
    if (!auth.keyPair) {
      throw new Error("Stored auth record has no key pair");
    }
    return {
      epoch: auth.epoch,
      cryptoKeyPair: {
        publicKey: auth.keyPair.publicKey,
        privateKey: auth.keyPair.privateKey
      },
      publicJwk: auth.keyPair.jwk,
      jkt: auth.keyPair.jkt,
      accessToken: auth.accessToken,
      refreshToken: auth.refreshToken,
      user: auth.user,
      nonce: auth.nonce
    };
  }
  function recordToLegacy(record) {
    if (record === null) return null;
    if (isClearedRecord(record)) return record;
    return authToLegacy(record);
  }
  async function loadStoredAuth() {
    return recordToLegacy(await storage.load());
  }

  // src/shared/utils/time-limit.ts
  var TimeLimitError = class extends Error {
    constructor(ms) {
      super(`No answer within ${ms} ms`);
      this.name = "TimeLimitError";
    }
  };
  function within(ms, work) {
    let timer;
    const limit = new Promise((_, reject) => {
      timer = setTimeout(() => reject(new TimeLimitError(ms)), ms);
    });
    return Promise.race([work, limit]).finally(() => clearTimeout(timer));
  }

  // src/features/notification/push/message-address.ts
  var MESSAGE_PATH = /^\/notifications\/[\w-]+$/;
  function messagePath(address) {
    if (typeof address !== "string") return null;
    let path;
    try {
      path = new URL(address, "https://baander.app").pathname;
    } catch {
      return null;
    }
    return MESSAGE_PATH.test(path) ? path : null;
  }

  // src/features/notification/push/push-lock.ts
  var PUSH_LOCK = "baander-push";

  // src/features/notification/push/subscribed-account.ts
  var DB_NAME2 = "baander-push";
  var DB_VERSION2 = 1;
  var STORE_NAME2 = "push";
  var RECORD_ID2 = "subscribed-account";
  var ANSWER_LIMIT_MS = 3e3;
  function openDb2() {
    return new Promise((resolve, reject) => {
      const request = indexedDB.open(DB_NAME2, DB_VERSION2);
      request.onupgradeneeded = () => {
        request.result.createObjectStore(STORE_NAME2, { keyPath: "id" });
      };
      request.onsuccess = () => resolve(request.result);
      request.onerror = () => reject(request.error);
    });
  }
  async function inStore(mode, work) {
    const db = await openDb2();
    try {
      return await new Promise((resolve, reject) => {
        const transaction = db.transaction(STORE_NAME2, mode);
        const request = work(transaction.objectStore(STORE_NAME2));
        transaction.oncomplete = () => resolve(request.result);
        transaction.onabort = () => reject(transaction.error);
        transaction.onerror = () => reject(transaction.error);
      });
    } finally {
      db.close();
    }
  }
  async function readSubscribedAccount() {
    const record = await within(ANSWER_LIMIT_MS, inStore("readonly", (store) => store.get(RECORD_ID2)));
    return record?.account ?? null;
  }

  // src/features/notification/push/push-worker.ts
  var ICON = "/icons/notification.png";
  var LANGUAGE = "en";
  var TITLE_WITHOUT_TEXT = "New notification in B\xE5nder";
  var READ_LIMIT_MS = 3e3;
  var DROP_LIMIT_MS = 5e3;
  var CONFIRM_LIMIT_MS = 700;
  function readMessage({ data }) {
    try {
      const { title, body, url } = data?.json();
      if (typeof title !== "string" || title === "") return null;
      return {
        title,
        body: typeof body === "string" ? body : "",
        path: messagePath(url)
      };
    } catch {
      return null;
    }
  }
  async function currentReader() {
    try {
      const [signIn, account] = await within(READ_LIMIT_MS, Promise.all([loadStoredAuth(), readSubscribedAccount()]));
      if (signIn === null || isClearedRecord(signIn)) return "somebody-else";
      return signIn.user.publicId === account ? "subscriber" : "somebody-else";
    } catch {
      return "unknown";
    }
  }
  function showMessage(message) {
    if (message === null) {
      return self.registration.showNotification(TITLE_WITHOUT_TEXT, { icon: ICON, lang: LANGUAGE, tag: "baander" });
    }
    const { title, body, path } = message;
    return self.registration.showNotification(title, {
      body,
      icon: ICON,
      lang: LANGUAGE,
      data: { path },
      // A message that arrives twice replaces itself.
      ...path === null ? {} : { tag: path }
    });
  }
  async function dropSubscription() {
    await navigator.locks.request(PUSH_LOCK, { ifAvailable: true }, async (lock) => {
      if (lock === null || await currentReader() !== "somebody-else") return;
      await within(DROP_LIMIT_MS, self.registration.pushManager.getSubscription().then((subscription) => subscription?.unsubscribe()));
    });
  }
  async function receive(event) {
    const reader = await currentReader();
    await showMessage(reader === "subscriber" ? readMessage(event) : null);
    if (reader === "somebody-else") await dropSubscription().catch(() => {
    });
  }
  async function nearestWindow() {
    const windows = await self.clients.matchAll({ type: "window", includeUncontrolled: true });
    const pages = windows.filter(({ frameType }) => frameType !== "nested");
    return pages.find(({ visibilityState }) => visibilityState === "visible") ?? pages[0];
  }
  function opensMessage(page, path) {
    return new Promise((resolve) => {
      const { port1: answers, port2: replyPort } = new MessageChannel();
      const finish = (isOpened) => {
        clearTimeout(timer);
        answers.close();
        resolve(isOpened);
      };
      const timer = setTimeout(() => finish(false), CONFIRM_LIMIT_MS);
      answers.onmessage = ({ data }) => finish(data?.type === "SW_MESSAGE_OPENED");
      const request = { type: "SW_OPEN_MESSAGE", path, until: Date.now() + CONFIRM_LIMIT_MS };
      page.postMessage(request, [replyPort]);
    });
  }
  async function openMessage(path) {
    const page = await nearestWindow();
    if (page && (path === null || await opensMessage(page, path))) {
      await page.focus();
      return;
    }
    await self.clients.openWindow(path ?? "/");
  }
  self.addEventListener("push", (event) => {
    event.waitUntil(receive(event));
  });
  self.addEventListener("notificationclick", (event) => {
    event.notification.close();
    const { path } = event.notification.data ?? {};
    event.waitUntil(openMessage(messagePath(path)));
  });
})();
