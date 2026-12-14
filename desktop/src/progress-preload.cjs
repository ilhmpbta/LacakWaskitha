// Sandboxed preload scripts must be CommonJS: renderer sandboxes have no ESM
// context, so `import` fails and this bridge would never reach the page.
const { contextBridge, ipcRenderer } = require('electron');

contextBridge.exposeInMainWorld('lacakwaskithaProgress', {
    onStep: (callback) => {
        ipcRenderer.on('progress:update', (_event, step) => callback(step));
    },
});
