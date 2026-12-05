// VetZimo masaüstü otomatik güncelleme (ücretsiz, harici servis yok): sunucudaki /download/manifest.json okunur,
// yeni sürüm arka planda indirilir, SHA-256 doğrulanır, kullanıcı "Yeniden başlat ve güncelle" deyince kurulur.
// Windows: sessiz NSIS kurulumu (/S /RUN=1). macOS: .app değiştirilir. Linux AppImage: dosya değiştirilir. .deb: indirme sayfası.
const {app, net} = require("electron");
const fs = require("node:fs");
const path = require("node:path");
const crypto = require("node:crypto");
const {spawn} = require("node:child_process");

const dir = () => path.join(app.getPath("userData"), "updates");
let ready = null, busy = false, listener = () => {};

function newer(a, b) {
  const x = String(a).split(".").map(Number), y = String(b).split(".").map(Number);
  for (let i = 0; i < 3; i++) { if ((x[i] || 0) !== (y[i] || 0)) return (x[i] || 0) > (y[i] || 0); }
  return false;
}
function key() {
  if (process.platform === "win32") return "windows";
  if (process.platform === "darwin") return process.arch === "arm64" ? "macos-arm64" : "macos-x64";
  if (process.platform === "linux" && process.env.APPIMAGE) return "linux";
  return "";
}
function get(url) {
  return new Promise((resolve, reject) => {
    const req = net.request({url, redirect: "follow"});
    req.on("response", res => {
      if (res.statusCode !== 200) { reject(Error("HTTP " + res.statusCode)); return; }
      const parts = []; res.on("data", c => parts.push(c)); res.on("end", () => resolve(Buffer.concat(parts))); res.on("error", reject);
    });
    req.on("error", reject); req.end();
  });
}
function download(url, file, size, onProgress) {
  return new Promise((resolve, reject) => {
    const out = fs.createWriteStream(file), hash = crypto.createHash("sha256");
    let got = 0;
    const req = net.request({url, redirect: "follow"});
    req.on("response", res => {
      if (res.statusCode !== 200) { out.destroy(); reject(Error("HTTP " + res.statusCode)); return; }
      res.on("data", c => { got += c.length; hash.update(c); out.write(c); if (size) onProgress(Math.min(99, Math.round(got * 100 / size))); });
      res.on("end", () => out.end(() => resolve(hash.digest("hex"))));
      res.on("error", e => { out.destroy(); reject(e); });
    });
    req.on("error", e => { out.destroy(); reject(e); }); req.end();
  });
}

async function check(server) {
  const k = key();
  if (busy || ready || !k || !app.isPackaged) return ready;
  busy = true;
  try {
    const files = JSON.parse((await get(server + "/download/manifest.json?v=" + Date.now())).toString("utf8")).files || {};
    const f = files[k];
    if (!f || !f.version || !/^[a-f0-9]{64}$/.test(f.sha256 || "") || !newer(f.version, app.getVersion())) return null;
    fs.mkdirSync(dir(), {recursive: true});
    for (const old of fs.readdirSync(dir())) fs.rmSync(path.join(dir(), old), {recursive: true, force: true});
    const ext = k === "windows" ? ".exe" : k === "linux" ? ".AppImage" : ".zip";
    const file = path.join(dir(), "VetZimo-" + f.version + ext);
    listener({state: "downloading", version: f.version, progress: 0});
    const sum = await download(server + f.url + "?src=app", file, f.size, p => listener({state: "downloading", version: f.version, progress: p}));
    if (sum !== f.sha256) { fs.rmSync(file, {force: true}); throw Error("Güncelleme dosyası doğrulanamadı."); }
    ready = {version: f.version, file};
    listener({state: "ready", version: f.version});
    return ready;
  } catch (e) {
    listener({state: "error", message: String(e.message || e)});
    return null;
  } finally { busy = false; }
}

// Kurulumu başlatır ve uygulamayı kapatır. relaunch=false: yalnız çıkışta sessizce kur (Windows).
function install(relaunch = true) {
  if (!ready) return false;
  const {file} = ready;
  if (process.platform === "win32") {
    spawn(file, ["/S", relaunch ? "/RUN=1" : "/RUN=0"], {detached: true, stdio: "ignore"}).unref();
  } else if (process.platform === "darwin") {
    const bundle = process.execPath.replace(/\/Contents\/MacOS\/[^/]+$/, "");
    const tmp = path.join(dir(), "acilan");
    const script = `sleep 1; rm -rf "${tmp}"; mkdir -p "${tmp}" && /usr/bin/ditto -xk "${file}" "${tmp}" && NEW=$(ls -d "${tmp}"/*.app | head -1) && [ -n "$NEW" ] && rm -rf "${bundle}" && mv "$NEW" "${bundle}" && ${relaunch ? `open "${bundle}"` : "true"}; rm -rf "${tmp}" "${file}"`;
    spawn("/bin/sh", ["-c", script], {detached: true, stdio: "ignore"}).unref();
  } else if (process.env.APPIMAGE) {
    const target = process.env.APPIMAGE;
    const script = `sleep 1; cp -f "${file}" "${target}.yeni" && chmod +x "${target}.yeni" && mv -f "${target}.yeni" "${target}" && rm -f "${file}" ${relaunch ? `&& ("${target}" >/dev/null 2>&1 &)` : ""}`;
    spawn("/bin/sh", ["-c", script], {detached: true, stdio: "ignore"}).unref();
  } else return false;
  ready = null;
  return true;
}

module.exports = {check, install, isReady: () => !!ready, version: () => ready?.version || "", onState: fn => { listener = fn; }, newer};
