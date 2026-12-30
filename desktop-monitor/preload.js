const { contextBridge, ipcRenderer } = require('electron');

contextBridge.exposeInMainWorld('hrmsMonitor', {
  getState: () => ipcRenderer.invoke('get-state'),
  setServerUrl: (serverUrl) => ipcRenderer.invoke('set-server-url', serverUrl),
  pairDevice: (payload) => ipcRenderer.invoke('pair-device', payload),
  submitConsent: (accepted) => ipcRenderer.invoke('submit-consent', accepted),
  pauseMonitoring: () => ipcRenderer.invoke('pause-monitoring'),
  resumeMonitoring: () => ipcRenderer.invoke('resume-monitoring'),
  unpairDevice: () => ipcRenderer.invoke('unpair-device'),
  onStateUpdate: (cb) => ipcRenderer.on('state-updated', (_e, data) => cb(data)),
});
