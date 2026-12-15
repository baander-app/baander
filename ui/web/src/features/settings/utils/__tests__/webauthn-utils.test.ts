import { beforeEach, describe, it, expect, vi } from 'vitest';
import {
  arrayBufferToBase64Url,
  assertionToJSON,
  base64UrlToArrayBuffer,
  creationOptionsFromJSON,
  getPasskeyAssertion,
  publicKeyCredentialToJSON,
  requestOptionsFromJSON,
} from '../webauthn-utils';

function toBuffer(bytes: number[]): ArrayBuffer {
  const buffer = new ArrayBuffer(bytes.length);
  const view = new Uint8Array(buffer);
  bytes.forEach((b, i) => { view[i] = b; });
  return buffer;
}

describe('base64UrlToArrayBuffer', () => {
  it('decodes base64url without padding', () => {
    expect(new Uint8Array(base64UrlToArrayBuffer('-_8'))).toEqual(new Uint8Array([0xfb, 0xff]));
    expect(new Uint8Array(base64UrlToArrayBuffer('SGVsbG8'))).toEqual(new Uint8Array([72, 101, 108, 108, 111]));
  });

  it('decodes padded and standard base64 too', () => {
    expect(new Uint8Array(base64UrlToArrayBuffer('+/8='))).toEqual(new Uint8Array([0xfb, 0xff]));
    expect(new Uint8Array(base64UrlToArrayBuffer('AA=='))).toEqual(new Uint8Array([0]));
  });

  it('handles an empty string', () => {
    expect(base64UrlToArrayBuffer('').byteLength).toBe(0);
  });
});

describe('arrayBufferToBase64Url', () => {
  it('encodes base64url without padding, as the server decodes it', () => {
    expect(arrayBufferToBase64Url(toBuffer([0xfb, 0xff]))).toBe('-_8');
    expect(arrayBufferToBase64Url(toBuffer([72, 101, 108, 108, 111]))).toBe('SGVsbG8');
    expect(arrayBufferToBase64Url(toBuffer([0]))).toBe('AA');
  });

  it('handles an empty ArrayBuffer', () => {
    expect(arrayBufferToBase64Url(new ArrayBuffer(0))).toBe('');
  });
});

describe('round-trip encoding', () => {
  it('preserves all byte values 0-255', () => {
    const bytes = Array.from({ length: 256 }, (_, i) => i);
    const buffer = toBuffer(bytes);
    const encoded = arrayBufferToBase64Url(buffer);
    expect(encoded).toMatch(/^[A-Za-z0-9_-]+$/);
    expect(new Uint8Array(base64UrlToArrayBuffer(encoded))).toEqual(new Uint8Array(buffer));
  });
});

describe('creationOptionsFromJSON', () => {
  it('decodes the challenge, the user ID and each excluded credential ID, keeping the rest', () => {
    const options = creationOptionsFromJSON({
      challenge: arrayBufferToBase64Url(toBuffer([1, 2, 3])),
      rp: { name: 'Bånder', id: 'baander.app' },
      user: { id: arrayBufferToBase64Url(toBuffer([4, 5])), name: 'guest@baander.app', displayName: 'Guest' },
      pubKeyCredParams: [{ type: 'public-key', alg: -7 }],
      excludeCredentials: [{ id: arrayBufferToBase64Url(toBuffer([6])), type: 'public-key', transports: ['internal'] }],
    });

    expect(new Uint8Array(options.challenge as ArrayBuffer)).toEqual(new Uint8Array([1, 2, 3]));
    expect(new Uint8Array(options.user.id as ArrayBuffer)).toEqual(new Uint8Array([4, 5]));
    expect(options.user.name).toBe('guest@baander.app');
    expect(options.rp).toEqual({ name: 'Bånder', id: 'baander.app' });
    expect(options.pubKeyCredParams).toEqual([{ type: 'public-key', alg: -7 }]);
    expect(new Uint8Array(options.excludeCredentials?.[0].id as ArrayBuffer)).toEqual(new Uint8Array([6]));
    expect(options.excludeCredentials?.[0].transports).toEqual(['internal']);
  });

  it('leaves excludeCredentials out when the server sends none', () => {
    const options = creationOptionsFromJSON({
      challenge: '',
      rp: { name: 'Bånder' },
      user: { id: '', name: 'guest@baander.app', displayName: 'Guest' },
      pubKeyCredParams: [],
    });

    expect(options.excludeCredentials).toBeUndefined();
  });
});

describe('publicKeyCredentialToJSON', () => {
  it('serializes a PublicKeyCredential to a JSON-safe object', () => {
    const rawId = toBuffer([1, 2, 3, 4]);
    const attestationObject = toBuffer([5, 6, 7, 8]);
    const clientDataJSON = toBuffer([9, 10, 11, 12]);

    const credential = {
      id: 'test-cred-id',
      rawId,
      type: 'public-key' as const,
      response: { attestationObject, clientDataJSON } as AuthenticatorAttestationResponse,
    } as unknown as PublicKeyCredential;

    const result = publicKeyCredentialToJSON(credential);

    expect(result.id).toBe('test-cred-id');
    expect(result.type).toBe('public-key');
    expect(result.rawId).toBe(arrayBufferToBase64Url(rawId));
    expect(result.response.attestationObject).toBe(arrayBufferToBase64Url(attestationObject));
    expect(result.response.clientDataJSON).toBe(arrayBufferToBase64Url(clientDataJSON));
  });

  it('produces only string values (no ArrayBuffers)', () => {
    const credential = {
      id: 'id',
      rawId: toBuffer([1]),
      type: 'public-key' as const,
      response: { attestationObject: toBuffer([2]), clientDataJSON: toBuffer([3]) } as AuthenticatorAttestationResponse,
    } as unknown as PublicKeyCredential;

    const result = publicKeyCredentialToJSON(credential);
    const json = JSON.stringify(result);
    expect(() => JSON.parse(json)).not.toThrow();
  });
});

describe('requestOptionsFromJSON', () => {
  it('decodes the challenge and each allowed credential ID, keeping the rest', () => {
    const options = requestOptionsFromJSON({
      challenge: arrayBufferToBase64Url(toBuffer([1, 2, 3])),
      rpId: 'baander.app',
      allowCredentials: [{ id: arrayBufferToBase64Url(toBuffer([4, 5])), type: 'public-key', transports: ['internal'] }],
      userVerification: 'preferred',
      timeout: 300000,
    });

    expect(new Uint8Array(options.challenge as ArrayBuffer)).toEqual(new Uint8Array([1, 2, 3]));
    expect(options.rpId).toBe('baander.app');
    expect(new Uint8Array(options.allowCredentials?.[0].id as ArrayBuffer)).toEqual(new Uint8Array([4, 5]));
    expect(options.allowCredentials?.[0].transports).toEqual(['internal']);
    expect(options.userVerification).toBe('preferred');
    expect(options.timeout).toBe(300000);
  });

  it('round-trips the challenge the server encoded', () => {
    const challenge = Array.from({ length: 32 }, (_, i) => 255 - i);
    const options = requestOptionsFromJSON({ challenge: arrayBufferToBase64Url(toBuffer(challenge)) });

    expect(arrayBufferToBase64Url(options.challenge as ArrayBuffer)).toBe(arrayBufferToBase64Url(toBuffer(challenge)));
    expect(options.allowCredentials).toBeUndefined();
  });

  it('keeps an empty credential list empty, so the authenticator offers its own passkeys', () => {
    const options = requestOptionsFromJSON({ challenge: '', allowCredentials: [] });

    expect(options.allowCredentials).toEqual([]);
  });
});

describe('assertionToJSON', () => {
  function assertion(userHandle: ArrayBuffer | null): PublicKeyCredential {
    return {
      id: 'AQIDBA',
      rawId: toBuffer([1, 2, 3, 4]),
      type: 'public-key',
      response: {
        clientDataJSON: toBuffer([5, 6]),
        authenticatorData: toBuffer([7, 8]),
        signature: toBuffer([0xfb, 0xff]),
        userHandle,
      },
    } as unknown as PublicKeyCredential;
  }

  it('encodes every binary field as unpadded base64url, in the shape the server reads', () => {
    expect(assertionToJSON(assertion(toBuffer([9, 10])))).toEqual({
      id: 'AQIDBA',
      rawId: 'AQIDBA',
      type: 'public-key',
      response: {
        clientDataJSON: 'BQY',
        authenticatorData: 'Bwg',
        signature: '-_8',
        userHandle: 'CQo',
      },
    });
  });

  it('leaves the user handle out when the authenticator returned none', () => {
    const result = assertionToJSON(assertion(null));

    expect(result.response).not.toHaveProperty('userHandle');
    expect(JSON.parse(JSON.stringify(result))).toEqual(result);
  });
});

describe('getPasskeyAssertion', () => {
  const getCredential = vi.fn<(options?: CredentialRequestOptions) => Promise<Credential | null>>();
  const ANSWER = { challengeKey: 'challenge-key', options: { challenge: 'AQID', rpId: 'baander.app' } };

  beforeEach(() => {
    getCredential.mockReset();
    Object.defineProperty(window.navigator, 'credentials', {
      configurable: true,
      value: { get: getCredential },
    });
  });

  it('asks the browser with the decoded options and answers the challenge key with the encoded assertion', async () => {
    getCredential.mockResolvedValue({
      id: 'BA',
      rawId: toBuffer([4]),
      type: 'public-key',
      response: {
        clientDataJSON: toBuffer([5]),
        authenticatorData: toBuffer([6]),
        signature: toBuffer([7]),
        userHandle: null,
      },
    } as unknown as PublicKeyCredential);

    const proof = await getPasskeyAssertion(ANSWER);

    const publicKey = getCredential.mock.calls[0][0]?.publicKey;
    expect(new Uint8Array(publicKey?.challenge as ArrayBuffer)).toEqual(new Uint8Array([1, 2, 3]));
    expect(publicKey?.rpId).toBe('baander.app');
    expect(proof).toEqual({
      challengeKey: 'challenge-key',
      response: {
        id: 'BA',
        rawId: 'BA',
        type: 'public-key',
        response: { clientDataJSON: 'BQ', authenticatorData: 'Bg', signature: 'Bw' },
      },
    });
  });

  it('answers null when the prompt ends without a passkey', async () => {
    getCredential.mockRejectedValueOnce(new DOMException('The operation was cancelled.', 'NotAllowedError'));
    getCredential.mockResolvedValueOnce(null);

    await expect(getPasskeyAssertion(ANSWER)).resolves.toBeNull();
    await expect(getPasskeyAssertion(ANSWER)).resolves.toBeNull();
  });

  it('passes any other failure on', async () => {
    getCredential.mockRejectedValue(new DOMException('Wrong address.', 'SecurityError'));

    await expect(getPasskeyAssertion(ANSWER)).rejects.toMatchObject({ name: 'SecurityError' });
  });
});
