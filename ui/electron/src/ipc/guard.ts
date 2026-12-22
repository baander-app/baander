import { ipcMain, type IpcMainEvent, type IpcMainInvokeEvent } from 'electron';
import { getTrustedWindow } from '../main/security/renderer-trust';

export function handleTrusted(channel: string, handler: (event: IpcMainInvokeEvent, ...args: unknown[]) => unknown) {
  ipcMain.handle(channel, (event, ...args) => {
    if (!getTrustedWindow(event)) throw new Error('Unauthorized IPC sender');
    return handler(event, ...args);
  });
}

/** A synchronous counterpart for a value the renderer reads before its first render. */
export function handleTrustedSync(channel: string, handler: (event: IpcMainEvent, ...args: unknown[]) => unknown) {
  ipcMain.on(channel, (event, ...args) => {
    try {
      if (!getTrustedWindow(event)) throw new Error('Unauthorized IPC sender');
      event.returnValue = { ok: true, value: handler(event, ...args) };
    } catch (error) {
      event.returnValue = { ok: false, error: error instanceof Error ? error.message : String(error) };
    }
  });
}
