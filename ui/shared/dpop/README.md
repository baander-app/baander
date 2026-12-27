# @baander/dpop

DPoP (RFC 9449) implementation for Baander apps.

## Platform Support

- ✅ Web / Chrome / Firefox / Safari
- ✅ Electron

## Installation

```bash
yarn add @baander/dpop
```

## Setup

No setup required - uses Web Crypto API automatically.

## Usage

```typescript
import {
  generateDpopKeyPair,
  createDpopProof,
  getDpopKeyPair,
  setDpopKeyPair,
} from '@baander/dpop';

// Generate a key pair (do this once per user session)
const keyPair = await generateDpopKeyPair();
setDpopKeyPair(keyPair);

// Create a DPoP proof for an API request
const keyPair = getDpopKeyPair();
if (!keyPair) {
  throw new Error('No DPoP key pair - call generateDpopKeyPair() first');
}

const proof = await createDpopProof(
  keyPair,
  'POST',                           // HTTP method
  'https://api.example.com/token',  // URL without query/fragment
  {
    accessToken: '...',  // Optional: include access token hash
    nonce: '...',        // Optional: server-provided nonce
  }
);

// Include in DPoP header
fetch('https://api.example.com/token', {
  headers: {
    'DPoP': proof,
  },
});
```

## Key Pair Persistence

Key pairs should be stored securely and persisted across app sessions:

```typescript
// On app startup
const stored = await secureStore.get('dpopKeyPair');
if (stored) {
  setDpopKeyPair(JSON.parse(stored));
} else {
  const newKeyPair = await generateDpopKeyPair();
  await secureStore.set('dpopKeyPair', JSON.stringify(newKeyPair.jkt));
  setDpopKeyPair(newKeyPair);
}
```

Note: Only store the JWK thumbprint (`jkt`) - the private key cannot be exported.
