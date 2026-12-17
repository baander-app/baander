import { protocol } from 'electron';
import { mediaScheme } from './baander-media';
import { wasmScheme } from './resource-protocol';

export { registerWasmProtocol, getWasmUrl, getAudioWorkletUrl } from './resource-protocol';
export { registerMediaProtocol, type DownloadFiles } from './baander-media';

/** Electron takes a single registration, before the app is ready, so every privileged scheme goes into it. */
export function registerPrivilegedSchemes(): void {
  protocol.registerSchemesAsPrivileged([wasmScheme, mediaScheme]);
}
