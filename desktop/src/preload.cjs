// Sandboxed preload scripts must be CommonJS: renderer sandboxes have no ESM
// context, so `import` fails with "Cannot use import statement outside a
// module" and this bridge would never reach the page.
const { contextBridge, ipcRenderer } = require('electron');

contextBridge.exposeInMainWorld('lacakwaskitha', {
    platform: process.platform,
    getInitialStatus: () => ipcRenderer.invoke('sidecars:status'),
    onStatus: (callback) => {
        const listener = (_event, payload) => callback(payload);

        ipcRenderer.on('sidecars:status', listener);

        return () => ipcRenderer.removeListener('sidecars:status', listener);
    },
});
