import { isAxiosError } from 'axios';

export interface PasskeyOptionsResponse {
  challengeKey: string;
  options: PublicKeyCredentialCreationOptionsJSON;
}

interface PublicKeyCredentialDescriptorJSON {
  id: string;
  type: string;
  transports?: string[];
}

export interface PublicKeyCredentialCreationOptionsJSON {
  challenge: string;
  rp: { name: string; id?: string };
  user: {
    id: string;
    name: string;
    displayName: string;
  };
  pubKeyCredParams: Array<{ type: string; alg: number }>;
  timeout?: number;
  excludeCredentials?: PublicKeyCredentialDescriptorJSON[];
  authenticatorSelection?: {
    authenticatorAttachment?: string;
    requireResidentKey?: boolean;
    residentKey?: string;
    userVerification?: string;
  };
  attestation?: string;
}

export interface SerializedCredential {
  id: string;
  rawId: string;
  type: string;
  response: {
    attestationObject: string;
    clientDataJSON: string;
  };
}

/** The authentication options answer: the key of the stored challenge and the request options. */
export interface PasskeyRequestOptionsResponse {
  challengeKey: string;
  options: PublicKeyCredentialRequestOptionsJSON;
}

export interface PublicKeyCredentialRequestOptionsJSON {
  challenge: string;
  rpId?: string;
  timeout?: number;
  allowCredentials?: PublicKeyCredentialDescriptorJSON[];
  userVerification?: string;
}

/**
 * An assertion from `navigator.credentials.get()`, as passkey sign-in and step-up post it. A type
 * alias, not an interface, so it fits the request schemas' open `response` object.
 */
export type SerializedAssertion = {
  id: string;
  rawId: string;
  type: string;
  response: {
    clientDataJSON: string;
    authenticatorData: string;
    signature: string;
    userHandle?: string;
  };
};

/** An assertion for the challenge an options answer issued, with that challenge's key. */
export type PasskeyAssertionProof = {
  challengeKey: string;
  response: SerializedAssertion;
};

/**
 * Decodes base64url, the encoding of every binary field in the server's WebAuthn options, padded or
 * not; standard base64 decodes too.
 */
export function base64UrlToArrayBuffer(base64Url: string): ArrayBuffer {
  const base64 = base64Url.replace(/-/g, '+').replace(/_/g, '/');
  const binary = atob(base64.padEnd(Math.ceil(base64.length / 4) * 4, '='));
  const bytes = new Uint8Array(binary.length);
  for (let i = 0; i < binary.length; i++) {
    bytes[i] = binary.charCodeAt(i);
  }
  return bytes.buffer as ArrayBuffer;
}

/** Encodes base64url without padding, the only form the server's WebAuthn decoder accepts. */
export function arrayBufferToBase64Url(buffer: ArrayBuffer): string {
  const bytes = new Uint8Array(buffer);
  let binary = '';
  for (let i = 0; i < bytes.length; i++) {
    binary += String.fromCharCode(bytes[i]);
  }
  return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
}

function descriptorFromJSON(credential: PublicKeyCredentialDescriptorJSON): PublicKeyCredentialDescriptor {
  return {
    ...credential,
    type: credential.type as PublicKeyCredentialType,
    id: base64UrlToArrayBuffer(credential.id),
    transports: credential.transports as AuthenticatorTransport[] | undefined,
  };
}

/** Decodes the base64 fields of the server's registration options for the browser. */
export function creationOptionsFromJSON(options: PublicKeyCredentialCreationOptionsJSON): PublicKeyCredentialCreationOptions {
  return {
    ...options,
    challenge: base64UrlToArrayBuffer(options.challenge),
    user: {
      ...options.user,
      id: base64UrlToArrayBuffer(options.user.id),
    },
    excludeCredentials: options.excludeCredentials?.map(descriptorFromJSON),
  } as PublicKeyCredentialCreationOptions;
}

/** Decodes the base64 fields of the server's authentication options for the browser. */
export function requestOptionsFromJSON(options: PublicKeyCredentialRequestOptionsJSON): PublicKeyCredentialRequestOptions {
  return {
    ...options,
    challenge: base64UrlToArrayBuffer(options.challenge),
    allowCredentials: options.allowCredentials?.map(descriptorFromJSON),
    userVerification: options.userVerification as UserVerificationRequirement | undefined,
  };
}

export function publicKeyCredentialToJSON(cred: PublicKeyCredential): SerializedCredential {
  const response = cred.response as AuthenticatorAttestationResponse;
  return {
    id: cred.id,
    rawId: arrayBufferToBase64Url(cred.rawId),
    type: cred.type,
    response: {
      attestationObject: arrayBufferToBase64Url(response.attestationObject),
      clientDataJSON: arrayBufferToBase64Url(response.clientDataJSON),
    },
  };
}

/** Encodes an assertion for passkey sign-in; a missing user handle is left out. */
export function assertionToJSON(cred: PublicKeyCredential): SerializedAssertion {
  const response = cred.response as AuthenticatorAssertionResponse;
  return {
    id: cred.id,
    rawId: arrayBufferToBase64Url(cred.rawId),
    type: cred.type,
    response: {
      clientDataJSON: arrayBufferToBase64Url(response.clientDataJSON),
      authenticatorData: arrayBufferToBase64Url(response.authenticatorData),
      signature: arrayBufferToBase64Url(response.signature),
      ...(response.userHandle ? { userHandle: arrayBufferToBase64Url(response.userHandle) } : {}),
    },
  };
}

/**
 * Asks the browser for a passkey with the options the server answered and encodes the assertion.
 * Resolves null when the prompt ended without a passkey: closed, timed out, or with none to offer.
 */
export async function getPasskeyAssertion(answer: PasskeyRequestOptionsResponse): Promise<PasskeyAssertionProof | null> {
  let credential: Credential | null;
  try {
    credential = await navigator.credentials.get({ publicKey: requestOptionsFromJSON(answer.options) });
  } catch (err: unknown) {
    if (err instanceof DOMException && err.name === 'NotAllowedError') return null;
    throw err;
  }
  if (!credential) return null;

  return {
    challengeKey: answer.challengeKey,
    response: assertionToJSON(credential as PublicKeyCredential),
  };
}

/**
 * Whether this page can run a passkey ceremony. WebAuthn exists only in a secure context, the
 * desktop app loads the web app from a `file://` origin, where no relying party ID can match, and
 * mock auth has no server to check an assertion.
 */
export function canOfferPasskey(): boolean {
  return typeof window.PublicKeyCredential !== 'undefined'
    && typeof navigator.credentials?.get === 'function'
    && window.BaanderElectron === undefined
    && import.meta.env.VITE_MOCK_AUTH !== 'true';
}

/**
 * A passkey failure that reads the same wherever the ceremony runs: the browser refused this
 * origin, the server's attempt limit answered, or the challenge store was down.
 */
export type PasskeyFailure = 'wrongAddress' | 'limited' | 'unavailable';

export function passkeyFailureOf(err: unknown): PasskeyFailure | null {
  // SecurityError: this origin's host is not the relying party ID or a subdomain of it.
  if (err instanceof DOMException && err.name === 'SecurityError') return 'wrongAddress';
  if (isAxiosError(err) && err.response?.status === 429) return 'limited';
  if (isAxiosError(err) && err.response?.status === 503) return 'unavailable';

  return null;
}
