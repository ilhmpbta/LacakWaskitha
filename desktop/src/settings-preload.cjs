// Sandboxed preload scripts must be CommonJS: renderer sandboxes have no ESM
// context, so `import` fails with "Cannot use import statement outside a
// module" and this bridge would never reach the page.
const { contextBridge, ipcRenderer } = require('electron');

contextBridge.exposeInMainWorld('lacakwaskithaSettings', {
    load: () => ipcRenderer.invoke('settings:load'),
    save: (values) => ipcRenderer.invoke('settings:save', values),
    close: () => ipcRenderer.send('settings:close'),
});
