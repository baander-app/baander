# @baander/blurhash

BlurHash encoding/decoding for Baander apps.

## Platform Support

- ✅ Web / Chrome / Firefox / Safari
- ✅ Electron

## Installation

```bash
yarn add @baander/blurhash
```

## Core API (Cross-Platform)

### Encoding

```typescript
import { encode, type PixelData } from '@baander/blurhash';

// Web/Electron: pass image directly
const hash = await encode(imageElement);
const hash = await encode(imageBitmap);
const hash = await encode(canvasElement);

// Any platform: pass raw pixel data
const hash = await encode({
  width: 400,
  height: 300,
  data: new Uint8Array(/* RGBA bytes */),
});

// With options
const hash = await encode(source, {
  componentsX: 4,  // 1-9, default 4 (more detail = longer hash)
  componentsY: 3,  // 1-9, default 3
  maxWidth: 64,    // resize before encoding (default 64)
  maxHeight: 64,
});
```

### Decoding

```typescript
import { decode } from '@baander/blurhash';

// Returns raw RGBA pixel data (works on all platforms)
const { width, height, data } = decode('LFE.?D%LtSR5', {
  width: 400,
  height: 300,
  punch: 1,  // Optional contrast boost (default 1)
});

// data is Uint8ClampedArray: [r, g, b, a, r, g, b, a, ...]
```

## Web/Electron Rendering

For web and Electron, import from `@baander/blurhash/web`:

```typescript
import { drawBlurhash, createImageBitmapFromBlurhash, toDataURL } from '@baander/blurhash/web';

// Draw to canvas
const canvas = document.querySelector('canvas');
drawBlurhash('LFE.?D%LtSR5', canvas);

// Create ImageBitmap
const bitmap = await createImageBitmapFromBlurhash('LFE.?D%LtSR5', {
  width: 400,
  height: 300,
});

// Get data URL (for <img> tags)
const dataUrl = await toDataURL('LFE.?D%LtSR5', {
  width: 400,
  height: 300,
});
img.src = dataUrl;
```
