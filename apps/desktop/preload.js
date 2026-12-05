// Web arayüzüne yalnız gereken masaüstü özellikleri açılır (bağlam yalıtımı açık, Node erişimi yok).
const {contextBridge, ipcRenderer} = require("electron");
contextBridge.exposeInMainWorld("vetzimoDesktop", {
  platform: process.platform === "win32" ? "windows" : process.platform === "darwin" ? "macos" : "linux",
  version: "1.0.1",
  build: 2,
  contextMenu: true, // yerleşik sağ tık menüsü var; web sayfası kendi menüsünü göstermez
  notify: n => ipcRenderer.invoke("vz-notify", n),
  setBadge: count => ipcRenderer.invoke("vz-badge", count),
  touchId: reason => ipcRenderer.invoke("vz-touchid", reason),
  onOpen: fn => ipcRenderer.on("vz-open", (_e, data) => fn(data)),
});
