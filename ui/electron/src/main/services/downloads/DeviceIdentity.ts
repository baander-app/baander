import { randomUUID } from 'node:crypto';
import { mkdirSync, readFileSync, renameSync, writeFileSync } from 'node:fs';
import { dirname } from 'node:path';

const ID = /^[0-9A-Za-z_-]{1,128}$/;

/** Keeps the desktop's device identity in userData, adopting the renderer's legacy localStorage id once. */
export class DeviceIdentity {
  constructor(private readonly filePath: string) {}

  claim(legacyId?: unknown): string {
    const stored = this.read();
    if (stored !== null) return stored;
    const adopted = typeof legacyId === 'string' && ID.test(legacyId) ? legacyId : randomUUID();
    this.write(adopted);
    return adopted;
  }

  read(): string | null {
    try {
      const parsed = JSON.parse(readFileSync(this.filePath, 'utf8')) as { deviceId?: unknown };
      return typeof parsed.deviceId === 'string' && ID.test(parsed.deviceId) ? parsed.deviceId : null;
    } catch {
      return null;
    }
  }

  private write(id: string): void {
    mkdirSync(dirname(this.filePath), { recursive: true });
    const temporary = `${this.filePath}.tmp`;
    writeFileSync(temporary, JSON.stringify({ deviceId: id }, null, 2), 'utf8');
    renameSync(temporary, this.filePath);
  }
}
