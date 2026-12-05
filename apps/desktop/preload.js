// Web arayüzüne yalnız gereken masaüstü özellikleri açılır (bağlam yalıtımı açık, Node erişimi yok).
const {contextBridge, ipcRenderer} = require("electron");
contextBridge.exposeInMainWorld("vetzimoDesktop", {
  platform: process.platform === "win32" ? "windows" : process.platform === "darwin" ? "macos" : "linux",
  version: "1.1.0",
  build: 3,
  contextMenu: true, // yerleşik sağ tık menüsü var; web sayfası kendi menüsünü göstermez
  notify: n => ipcRenderer.invoke("vz-notify", n),
  setBadge: count => ipcRenderer.invoke("vz-badge", count),
  touchId: reason => ipcRenderer.invoke("vz-touchid", reason),
  onOpen: fn => ipcRenderer.on("vz-open", (_e, data) => fn(data)),
  // 1.1.0: sayfada bul, yazdır/PDF, otomatik güncelleme
  find: (text, opts) => ipcRenderer.invoke("vz-find", text, opts),
  stopFind: () => ipcRenderer.invoke("vz-find-stop"),
  onFindOpen: fn => ipcRenderer.on("vz-find-open", () => fn()),
  onFindResult: fn => ipcRenderer.on("vz-find-result", (_e, r) => fn(r)),
  print: pdf => ipcRenderer.invoke("vz-print", !!pdf),
  autoUpdate: true,
  updateState: () => ipcRenderer.invoke("vz-update-state"),
  onUpdate: fn => ipcRenderer.on("vz-update", (_e, st) => fn(st)),
  installUpdate: () => ipcRenderer.invoke("vz-update-install"),
});
