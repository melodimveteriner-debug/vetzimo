// VetZimo masaüstü: merkezi VetZimo sistemini güvenli bir pencerede açar; bildirimler işletim sistemine,
// okunmamış sayısı simgeye (macOS/Linux rozeti, Windows görev çubuğu kaplaması ve tepsi) yansır.
const {app, BrowserWindow, Notification, Tray, Menu, shell, ipcMain, nativeImage, session, systemPreferences, clipboard, dialog} = require("electron");
const updater = require("./updater");
const fs = require("node:fs");
const path = require("node:path");
const SERVER = (process.env.VZ_SERVER || "https://vetzimo.com").replace(/\/$/, "");
const ORIGIN = new URL(SERVER).origin;
let win = null, tray = null, unread = 0, forcedReload = false;
const icon = nativeImage.createFromPath(path.join(__dirname, "build", "icon.png"));

// Yalnız yerel test sunucusu için (VZ_INSECURE_LOCAL=1 ve localhost adresi): kendinden imzalı sertifika kabul edilir.
if (process.env.VZ_INSECURE_LOCAL === "1" && /^https:\/\/(localhost|127\.0\.0\.1)(:|\/|$)/.test(SERVER)) app.commandLine.appendSwitch("ignore-certificate-errors");
if (!app.requestSingleInstanceLock()) app.quit();
app.setAppUserModelId("com.vetzimo.desktop");
app.setAsDefaultProtocolClient("vetzimo");

function openHref(href) {
  if (!win) return;
  const target = typeof href === "string" && href.startsWith("/") ? ORIGIN + href : SERVER + "/app";
  win.show(); win.focus();
  win.webContents.send("vz-open", {href: new URL(target).pathname + new URL(target).search + new URL(target).hash});
}

function createWindow() {
  win = new BrowserWindow({
    width: 1360, height: 880, minWidth: 380, minHeight: 600, title: "VetZimo", icon, backgroundColor: "#f6f3ff", show: false,
    webPreferences: {preload: path.join(__dirname, "preload.js"), contextIsolation: true, nodeIntegration: false, sandbox: true, spellcheck: true},
  });
  win.once("ready-to-show", () => win.show());
  win.loadURL(SERVER + "/app").catch(() => win.loadFile(path.join(__dirname, "offline.html")));
  win.webContents.on("did-fail-load", (_e, code, _d, url, main) => { if (main && code !== -3) win.loadFile(path.join(__dirname, "offline.html")); });
  // Yalnız VetZimo adresi pencerede açılır; diğer bağlantılar varsayılan tarayıcıda.
  win.webContents.setWindowOpenHandler(({url}) => { if (new URL(url).origin !== ORIGIN) shell.openExternal(url); else return {action: "allow"}; return {action: "deny"}; });
  win.webContents.on("will-navigate", (e, url) => { if (!url.startsWith("file:") && new URL(url).origin !== ORIGIN) { e.preventDefault(); shell.openExternal(url); } });
  // Sağ tık menüsü (1.0.1): Geri, İleri, Yenile, Kes, Kopyala, Yapıştır, Tümünü seç, yazım önerileri, bağlantıyı kopyala.
  win.webContents.on("context-menu", (_e, p) => {
    const wc = win.webContents, nav = wc.navigationHistory, f = p.editFlags || {};
    const items = [];
    if (p.misspelledWord) {
      for (const w of (p.dictionarySuggestions || []).slice(0, 5)) items.push({label: w, click: () => wc.replaceMisspelling(w)});
      items.push({label: "Sözlüğe ekle", click: () => wc.session.addWordToSpellCheckerDictionary(p.misspelledWord)}, {type: "separator"});
    }
    items.push(
      {label: "Geri", accelerator: "Alt+Left", enabled: nav.canGoBack(), click: () => nav.goBack()},
      {label: "İleri", accelerator: "Alt+Right", enabled: nav.canGoForward(), click: () => nav.goForward()},
      {label: "Yenile", accelerator: "CmdOrCtrl+R", click: () => wc.reload()},
      {type: "separator"});
    if (p.isEditable) items.push({label: "Geri al", role: "undo", enabled: f.canUndo}, {label: "Yinele", role: "redo", enabled: f.canRedo}, {type: "separator"},
      {label: "Kes", role: "cut", enabled: f.canCut});
    items.push({label: "Kopyala", role: "copy", enabled: f.canCopy});
    if (p.isEditable) items.push({label: "Yapıştır", role: "paste", enabled: f.canPaste});
    items.push({label: "Tümünü seç", role: "selectAll"});
    if (p.linkURL) items.push({type: "separator"}, {label: "Bağlantıyı kopyala", click: () => clipboard.writeText(p.linkURL)},
      {label: "Bağlantıyı tarayıcıda aç", click: () => shell.openExternal(p.linkURL)});
    if (p.mediaType === "image" && p.srcURL) items.push({type: "separator"}, {label: "Resmi kopyala", click: () => wc.copyImageAt(p.x, p.y)},
      {label: "Resmi farklı kaydet…", click: () => wc.downloadURL(p.srcURL)});
    Menu.buildFromTemplate(items).popup({window: win});
  });
  // Faredeki geri/ileri tuşları (Windows/Linux) ve macOS üç parmak kaydırma.
  win.on("app-command", (_e, cmd) => { const nav = win.webContents.navigationHistory; if (cmd === "browser-backward" && nav.canGoBack()) nav.goBack(); if (cmd === "browser-forward" && nav.canGoForward()) nav.goForward(); });
  win.on("swipe", (_e, dir) => { const nav = win.webContents.navigationHistory; if (dir === "right" && nav.canGoBack()) nav.goBack(); if (dir === "left" && nav.canGoForward()) nav.goForward(); });
  // Sayfada bul: sonuç sayısı web sayfasındaki arama çubuğuna iletilir.
  win.webContents.on("found-in-page", (_e, r) => win.webContents.send("vz-find-result", {active: r.activeMatchOrdinal, total: r.matches}));
  // Çökme / donma kurtarma: sayfa çökerse veya yanıt vermezse kullanıcıya yeniden yükleme seçeneği sunulur.
  win.webContents.on("render-process-gone", async (_e, d) => {
    if (d.reason === "clean-exit") return;
    if (forcedReload) { forcedReload = false; win.webContents.reload(); return; }
    const r = await dialog.showMessageBox(win, {type: "error", title: "VetZimo", message: "Sayfa beklenmedik şekilde kapandı.",
      detail: "Kaydedilmemiş bir form varsa yeniden yükledikten sonra kontrol edin. Kayıtlı verileriniz sunucuda güvendedir.", buttons: ["Yeniden yükle", "Kapat"], defaultId: 0, cancelId: 1});
    if (r.response === 0) win.webContents.reload(); else { app.isQuitting = true; app.quit(); }
  });
  let hangAsk = null;
  win.on("unresponsive", () => {
    if (hangAsk) return;
    hangAsk = dialog.showMessageBox(win, {type: "warning", title: "VetZimo", message: "VetZimo yanıt vermiyor.",
      detail: "Büyük bir liste veya rapor hazırlanıyor olabilir. Biraz bekleyebilir ya da sayfayı yeniden yükleyebilirsiniz.", buttons: ["Bekle", "Yeniden yükle"], defaultId: 0, cancelId: 0})
      .then(r => { if (r.response === 1) { forcedReload = true; win.webContents.forcefullyCrashRenderer(); } }).finally(() => { hangAsk = null; });
  });
  win.on("close", e => { if (!app.isQuitting && process.platform !== "linux") { e.preventDefault(); win.hide(); } });
}

function updateTray() {
  if (!tray) return;
  tray.setToolTip(unread ? `VetZimo · ${unread} okunmamış bildirim` : "VetZimo");
  tray.setContextMenu(Menu.buildFromTemplate([
    {label: unread ? `${unread} okunmamış bildirim` : "Okunmamış bildirim yok", click: () => openHref("/clinic#bildirimler")},
    {type: "separator"},
    {label: "VetZimo'yu aç", click: () => { win.show(); win.focus(); }},
    ...(updater.isReady() ? [{label: `Güncelle (${updater.version()}) ve yeniden başlat`, click: () => { updater.install(true); app.isQuitting = true; app.quit(); }}] : []),
    {label: "Oturum açılınca başlat", type: "checkbox", checked: app.getLoginItemSettings().openAtLogin, click: m => app.setLoginItemSettings({openAtLogin: m.checked})},
    {type: "separator"},
    {label: "Çıkış", click: () => { app.isQuitting = true; app.quit(); }},
  ]));
}

ipcMain.handle("vz-notify", (_e, n) => {
  if (!Notification.isSupported()) return false;
  const note = new Notification({title: String(n.title || "VetZimo").slice(0, 120), body: String(n.body || "").slice(0, 300), icon, silent: false});
  note.on("click", () => openHref(n.href));
  note.show();
  return true;
});
ipcMain.handle("vz-badge", (_e, count) => {
  unread = Math.max(0, Number(count) || 0);
  app.setBadgeCount(unread); // macOS ve Linux (Unity) rozet
  if (process.platform === "win32" && win) {
    if (!unread) win.setOverlayIcon(null, "");
    else {
      const label = unread > 99 ? "99+" : String(unread);
      const svg = `<svg xmlns="http://www.w3.org/2000/svg" width="32" height="32"><circle cx="16" cy="16" r="15" fill="#d9304f"/><text x="16" y="21" font-size="${label.length > 2 ? 11 : 15}" font-family="Segoe UI,Arial" font-weight="700" fill="#fff" text-anchor="middle">${label}</text></svg>`;
      win.setOverlayIcon(nativeImage.createFromDataURL("data:image/svg+xml;base64," + Buffer.from(svg).toString("base64")), `${unread} okunmamış`);
    }
  }
  updateTray();
  return true;
});
// Sayfada bul (Ctrl+F)
ipcMain.handle("vz-find", (_e, text, opts) => { const t = String(text || "").slice(0, 200); if (!t) { win.webContents.stopFindInPage("clearSelection"); return 0; } return win.webContents.findInPage(t, {forward: opts?.forward !== false, findNext: !!opts?.next}); });
ipcMain.handle("vz-find-stop", () => { win.webContents.stopFindInPage("keepSelection"); return true; });
// Yazdır ve PDF olarak kaydet
function printPage() { win.webContents.print({silent: false, printBackground: true}, () => {}); }
async function savePdf() {
  const name = (win.webContents.getTitle() || "VetZimo").replace(/[\\/:*?"<>|]+/g, " ").trim().slice(0, 80) || "VetZimo";
  const r = await dialog.showSaveDialog(win, {title: "PDF olarak kaydet", defaultPath: path.join(app.getPath("documents"), name + ".pdf"), filters: [{name: "PDF", extensions: ["pdf"]}]});
  if (r.canceled || !r.filePath) return false;
  const data = await win.webContents.printToPDF({printBackground: true, pageSize: "A4", margins: {marginType: "default"}});
  fs.writeFileSync(r.filePath, data);
  shell.showItemInFolder(r.filePath);
  return true;
}
ipcMain.handle("vz-print", (_e, pdf) => pdf ? savePdf() : (printPage(), true));
// Otomatik güncelleme
updater.onState(st => { if (win && !win.isDestroyed()) win.webContents.send("vz-update", st); if (st.state === "ready") updateTray(); });
ipcMain.handle("vz-update-state", () => updater.isReady() ? {state: "ready", version: updater.version()} : null);
ipcMain.handle("vz-update-install", () => { if (!updater.install(true)) return false; app.isQuitting = true; app.quit(); return true; });
ipcMain.handle("vz-touchid", async (_e, reason) => {
  if (process.platform !== "darwin" || !systemPreferences.canPromptTouchID()) return false;
  await systemPreferences.promptTouchID(String(reason || "VetZimo"));
  return true;
});

app.on("second-instance", (_e, argv) => { const url = argv.find(a => a.startsWith("vetzimo://")); if (url) openHref(new URL(url).searchParams.get("href")); else if (win) { win.show(); win.focus(); } });
app.on("open-url", (e, url) => { e.preventDefault(); openHref(new URL(url).searchParams.get("href")); });
app.whenReady().then(() => {
  // Yalnız gerekli izinler: bildirim, mikrofon (Bas Konuş), kamera (hasta fotoğrafı), konum (evde hizmet) ve yalnız VetZimo kökeninde.
  session.defaultSession.setPermissionRequestHandler((wc, permission, cb) => {
    const ok = new URL(wc.getURL()).origin === ORIGIN && ["notifications", "media", "geolocation", "clipboard-sanitized-write", "fullscreen"].includes(permission);
    cb(ok);
  });
  createWindow();
  // Açılıştan 20 sn sonra ve 6 saatte bir yeni sürüm denetlenir; indirme arka planda yapılır.
  setTimeout(() => updater.check(SERVER), 20000);
  setInterval(() => updater.check(SERVER), 6 * 3600 * 1000);
  tray = new Tray(icon.resize({width: 18, height: 18}));
  tray.on("click", () => { win.isVisible() ? win.focus() : win.show(); });
  updateTray();
  Menu.setApplicationMenu(Menu.buildFromTemplate([
    ...(process.platform === "darwin" ? [{role: "appMenu"}] : []),
    {label: "Gezinme", submenu: [
      {label: "Geri", accelerator: process.platform === "darwin" ? "Cmd+[" : "Alt+Left", click: () => { const n = win.webContents.navigationHistory; if (n.canGoBack()) n.goBack(); }},
      {label: "İleri", accelerator: process.platform === "darwin" ? "Cmd+]" : "Alt+Right", click: () => { const n = win.webContents.navigationHistory; if (n.canGoForward()) n.goForward(); }},
      {label: "Ana sayfa", accelerator: "Alt+Home", click: () => win.loadURL(SERVER + "/app")}]},
    {label: "Dosya", submenu: [{label: "Yenile", accelerator: "CmdOrCtrl+R", click: () => win.reload()}, {type: "separator"},
      {label: "Yazdır…", accelerator: "CmdOrCtrl+P", click: printPage},
      {label: "PDF olarak kaydet…", accelerator: "CmdOrCtrl+Shift+P", click: () => savePdf().catch(() => {})},
      {type: "separator"}, {role: "quit", label: "Çıkış"}]},
    {label: "Düzen", submenu: [{role: "undo", label: "Geri al"}, {role: "redo", label: "Yinele"}, {type: "separator"}, {role: "cut", label: "Kes"}, {role: "copy", label: "Kopyala"}, {role: "paste", label: "Yapıştır"}, {role: "selectAll", label: "Tümünü seç"}, {type: "separator"},
      {label: "Sayfada bul…", accelerator: "CmdOrCtrl+F", click: () => win.webContents.send("vz-find-open")}]},
    {label: "Görünüm", submenu: [{role: "zoomIn", label: "Yakınlaştır"}, {role: "zoomOut", label: "Uzaklaştır"}, {role: "resetZoom", label: "Gerçek boyut"}, {role: "togglefullscreen", label: "Tam ekran"}]},
    {label: "Yardım", submenu: [{label: "VetZimo destek", click: () => shell.openExternal(SERVER + "/platform/iletisim")}, {label: "Gizlilik", click: () => shell.openExternal(SERVER + "/platform/gizlilik")},
      {type: "separator"}, {label: "Güncellemeleri denetle", click: async () => {
        const r = updater.isReady() ? true : await updater.check(SERVER);
        if (r) { const a = await dialog.showMessageBox(win, {type: "info", title: "VetZimo", message: `VetZimo ${updater.version()} kurulmaya hazır.`, buttons: ["Yeniden başlat ve güncelle", "Sonra"], defaultId: 0, cancelId: 1}); if (a.response === 0) { updater.install(true); app.isQuitting = true; app.quit(); } }
        else dialog.showMessageBox(win, {type: "info", title: "VetZimo", message: `VetZimo ${app.getVersion()} güncel.`, buttons: ["Tamam"]});
      }}]},
  ]));
});
app.on("activate", () => { if (win) win.show(); });
// Oturum çerezi diske hemen yazılır: uygulama kapatılıp açılınca yeniden giriş istenmez.
app.on("browser-window-blur", () => session.defaultSession.cookies.flushStore().catch(() => {}));
app.on("before-quit", () => { app.isQuitting = true; session.defaultSession.cookies.flushStore().catch(() => {}); if (updater.isReady() && process.platform === "win32") updater.install(false); });
app.on("window-all-closed", () => { if (process.platform === "linux") app.quit(); });
