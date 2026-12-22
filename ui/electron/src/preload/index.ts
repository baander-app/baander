import { contextBridge, ipcRenderer } from 'electron';
import { deepLinkBridge } from './bridges/deep-link.bridge';
import { discoveryBridge } from './bridges/discovery.bridge';
import { systemBridge } from './bridges/system.bridge';
import { playbackBridge } from './bridges/playback.bridge';
import { aacBridge } from './bridges/aac.bridge';
import { downloadsBridge } from './bridges/downloads.bridge';
import './bridges/window.bridge';

contextBridge.exposeInMainWorld('electron', {
  deepLink: deepLinkBridge,
  system: systemBridge,
  playback: playbackBridge,
  aac: aacBridge,
});

contextBridge.exposeInMainWorld('BaanderElectron', {
  config: {
    getServerUrl: async (): Promise<string> => {
      return ipcRenderer.invoke('baander:config:get-server-url');
    },
    setServerUrl: async (url: string): Promise<boolean> => {
      return ipcRenderer.invoke('baander:config:set-server-url', url);
    },
    setUser: async (username: string, password: string): Promise<boolean> => {
      return ipcRenderer.invoke('baander:config:set-user', username, password);
    },
    clearUser: async (username: string): Promise<boolean> => {
      return ipcRenderer.invoke('baander:config:clear-user', username);
    },
    finishSetup: async (): Promise<boolean> => {
      return ipcRenderer.invoke('baander:config:finish');
    },
    openSetup: async (): Promise<boolean> => {
      return ipcRenderer.invoke('baander:config:open-setup');
    },
    getThemeMood: async (): Promise<string> => {
      return ipcRenderer.invoke('baander:config:get-theme-mood');
    },
    setThemeMood: async (mood: string): Promise<boolean> => {
      return ipcRenderer.invoke('baander:config:set-theme-mood', mood);
    },
    getHardwareAcceleration: async (): Promise<boolean> => {
      return ipcRenderer.invoke('baander:config:get-hardware-acceleration');
    },
    setHardwareAcceleration: async (enabled: boolean): Promise<boolean> => {
      return ipcRenderer.invoke('baander:config:set-hardware-acceleration', enabled);
    },
  },
  discovery: discoveryBridge,
  downloads: downloadsBridge,
});
