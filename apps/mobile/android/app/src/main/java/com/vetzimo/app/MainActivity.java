package com.vetzimo.app;

import android.app.DownloadManager;
import android.content.ContentValues;
import android.content.Context;
import android.content.Intent;
import android.net.Uri;
import android.os.Build;
import android.os.Bundle;
import android.os.Environment;
import android.print.PrintAttributes;
import android.print.PrintDocumentAdapter;
import android.print.PrintManager;
import android.provider.MediaStore;
import android.util.Base64;
import android.webkit.CookieManager;
import android.webkit.JavascriptInterface;
import android.webkit.MimeTypeMap;
import android.webkit.URLUtil;
import android.webkit.WebView;
import android.widget.Toast;

import androidx.core.content.FileProvider;

import com.getcapacitor.BridgeActivity;

import java.io.File;
import java.io.FileOutputStream;
import java.io.OutputStream;

// VetZimo Android 1.1: WebView'in kendiliğinden yapmadığı iki işi ekler.
//  1) Dosya indirme: rapor/Excel/PDF (blob:, data: ve https bağlantıları) "İndirilenler/VetZimo" klasörüne kaydedilir ve açılır.
//  2) Yazdırma: sayfadaki window.print() Android yazdırma ekranını (yazıcı veya PDF olarak kaydet) açar.
// Köprü (window.VZAndroid) yalnız vetzimo.com sayfalarında kullanılır; dış bağlantılar zaten tarayıcıda açılır.
public class MainActivity extends BridgeActivity {

    private WebView printing; // yazdırma bitene kadar çöp toplayıcıdan korunur

    // WebView çerezleri diske gecikmeli yazar; uygulama arka plana atılıp kaydırılarak kapatılınca
    // yeni/yenilenen oturum çerezi kaybolmasın diye her arka plana geçişte diske yazılır.
    @Override
    public void onPause() {
        CookieManager.getInstance().flush();
        super.onPause();
    }

    @Override
    public void onStop() {
        CookieManager.getInstance().flush();
        super.onStop();
    }

    @Override
    public void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);
        WebView web = getBridge().getWebView();
        web.addJavascriptInterface(new Native(), "VZAndroid");
        // Oturum çerezi cihazda kalıcıdır: uygulama arka plandan temizlense de yeniden giriş istenmez.
        CookieManager.getInstance().setAcceptCookie(true);
        CookieManager.getInstance().setAcceptThirdPartyCookies(web, false);
        web.setDownloadListener((url, userAgent, contentDisposition, mimeType, length) -> {
            String name = URLUtil.guessFileName(url, contentDisposition, mimeType);
            if (url.startsWith("blob:")) {
                // blob yalnız sayfanın içinden okunabilir: sayfa dosyayı base64 olarak köprüye verir.
                String js = "(async()=>{try{const b=(window.__vzBlobs&&__vzBlobs.get(" + quote(url) + "))||await (await fetch(" + quote(url) + ")).blob();const r=new FileReader();"
                    + "r.onload=()=>VZAndroid.saveBase64(String(r.result).split(',')[1]||'',b.type||" + quote(mimeType) + "," + quote(name) + ");"
                    + "r.readAsDataURL(b);}catch(e){VZAndroid.failed(String(e))}})()";
                web.post(() -> web.evaluateJavascript(js, null));
            } else if (url.startsWith("data:")) {
                int comma = url.indexOf(',');
                String head = url.substring(5, Math.max(5, comma));
                String mime = head.split(";")[0];
                byte[] data = head.contains(";base64") ? Base64.decode(url.substring(comma + 1), Base64.DEFAULT) : Uri.decode(url.substring(comma + 1)).getBytes();
                save(data, mime.isEmpty() ? mimeType : mime, name);
            } else {
                try {
                    DownloadManager.Request req = new DownloadManager.Request(Uri.parse(url));
                    String cookie = CookieManager.getInstance().getCookie(url);
                    if (cookie != null) req.addRequestHeader("Cookie", cookie);
                    req.addRequestHeader("User-Agent", userAgent);
                    req.setMimeType(mimeType);
                    req.setTitle(name);
                    req.setNotificationVisibility(DownloadManager.Request.VISIBILITY_VISIBLE_NOTIFY_COMPLETED);
                    req.setDestinationInExternalPublicDir(Environment.DIRECTORY_DOWNLOADS, name);
                    ((DownloadManager) getSystemService(Context.DOWNLOAD_SERVICE)).enqueue(req);
                    toast("İndiriliyor: " + name);
                } catch (Exception e) {
                    startActivity(new Intent(Intent.ACTION_VIEW, Uri.parse(url)));
                }
            }
        });
    }

    private static String quote(String s) {
        return "'" + String.valueOf(s == null ? "" : s).replace("\\", "\\\\").replace("'", "\\'").replace("\n", "").replace("\r", "") + "'";
    }

    private void toast(String text) {
        runOnUiThread(() -> Toast.makeText(this, text, Toast.LENGTH_LONG).show());
    }

    private static String safeName(String name, String mime) {
        String n = (name == null ? "" : name).replaceAll("[\\\\/:*?\"<>|\\p{Cntrl}]", "_").trim();
        if (n.isEmpty()) n = "VetZimo-" + System.currentTimeMillis();
        if (!n.contains(".")) {
            String ext = MimeTypeMap.getSingleton().getExtensionFromMimeType(mime);
            if (ext != null) n += "." + ext;
        }
        return n.length() > 120 ? n.substring(n.length() - 120) : n;
    }

    private void save(byte[] data, String mime, String name) {
        String type = (mime == null || mime.isEmpty()) ? "application/octet-stream" : mime;
        String file = safeName(name, type);
        try {
            Uri uri;
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
                ContentValues v = new ContentValues();
                v.put(MediaStore.Downloads.DISPLAY_NAME, file);
                v.put(MediaStore.Downloads.MIME_TYPE, type);
                v.put(MediaStore.Downloads.RELATIVE_PATH, Environment.DIRECTORY_DOWNLOADS + "/VetZimo");
                uri = getContentResolver().insert(MediaStore.Downloads.EXTERNAL_CONTENT_URI, v);
                if (uri == null) throw new IllegalStateException("Kayıt yeri yok");
                try (OutputStream out = getContentResolver().openOutputStream(uri)) { out.write(data); }
            } else {
                File dir = new File(getExternalFilesDir(Environment.DIRECTORY_DOWNLOADS), "VetZimo");
                if (!dir.exists() && !dir.mkdirs()) throw new IllegalStateException("Klasör oluşturulamadı");
                File f = new File(dir, file);
                try (FileOutputStream out = new FileOutputStream(f)) { out.write(data); }
                uri = FileProvider.getUriForFile(this, getPackageName() + ".fileprovider", f);
            }
            toast("Kaydedildi: İndirilenler/VetZimo/" + file);
            final Uri target = uri;
            runOnUiThread(() -> {
                Intent open = new Intent(Intent.ACTION_VIEW).setDataAndType(target, type).addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION);
                try { startActivity(Intent.createChooser(open, file)); } catch (Exception ignored) { }
            });
        } catch (Exception e) {
            toast("Dosya kaydedilemedi: " + e.getMessage());
        }
    }

    private class Native {
        // Firebase (google-services.json) ile derlendiyse true. Değilse anlık bildirim kaydı uygulamayı kapatacağından yapılmaz.
        @JavascriptInterface
        public boolean pushReady() {
            return getResources().getIdentifier("google_app_id", "string", getPackageName()) != 0;
        }

        // Uygulama sürümü ve derleme numarası ("1.1.1 (4)"): sunucu, yeni bildirim seslerini (res/raw) yalnız bu sesleri içeren derlemeye gönderir.
        @JavascriptInterface
        public String appVersion() {
            try {
                android.content.pm.PackageInfo i = getPackageManager().getPackageInfo(getPackageName(), 0);
                long code = android.os.Build.VERSION.SDK_INT >= 28 ? i.getLongVersionCode() : i.versionCode;
                return i.versionName + " (" + code + ")";
            } catch (Exception e) { return ""; }
        }

        // Pakette gömülü bildirim sesi var mı (ör. "vz_bird"). Yoksa kanal sesi atanmaz, sistem sesi çalar.
        @JavascriptInterface
        public boolean hasSound(String name) {
            return name != null && name.matches("[a-z_]{2,24}") && getResources().getIdentifier(name, "raw", getPackageName()) != 0;
        }

        @JavascriptInterface
        public void saveBase64(String base64, String mime, String name) {
            if (base64 == null || base64.length() > 140_000_000) { toast("Dosya çok büyük."); return; }
            save(Base64.decode(base64, Base64.DEFAULT), mime, name);
        }

        @JavascriptInterface
        public void failed(String message) { toast("İndirme başarısız: " + message); }

        @JavascriptInterface
        public void print(String title) {
            runOnUiThread(() -> {
                WebView web = getBridge().getWebView();
                String job = (title == null || title.trim().isEmpty()) ? "VetZimo" : title.trim();
                PrintDocumentAdapter adapter = web.createPrintDocumentAdapter(job);
                ((PrintManager) getSystemService(Context.PRINT_SERVICE)).print(job, adapter, new PrintAttributes.Builder().setMediaSize(PrintAttributes.MediaSize.ISO_A4).build());
            });
        }

        // Gizli çerçevede hazırlanan belgeler (onam, hesap dökümü): ayrı bir WebView'de açılıp yazdırılır.
        @JavascriptInterface
        public void printHtml(String html, String title, String base) {
            if (html == null || html.length() > 30_000_000) return;
            runOnUiThread(() -> {
                String job = (title == null || title.trim().isEmpty()) ? "VetZimo" : title.trim();
                WebView doc = new WebView(MainActivity.this);
                printing = doc;
                doc.getSettings().setJavaScriptEnabled(false);
                doc.setWebViewClient(new android.webkit.WebViewClient() {
                    @Override
                    public void onPageFinished(WebView view, String url) {
                        PrintDocumentAdapter adapter = view.createPrintDocumentAdapter(job);
                        ((PrintManager) getSystemService(Context.PRINT_SERVICE)).print(job, adapter, new PrintAttributes.Builder().setMediaSize(PrintAttributes.MediaSize.ISO_A4).build());
                    }
                });
                String origin = (base != null && base.startsWith("https://")) ? base : "https://vetzimo.com/";
                doc.loadDataWithBaseURL(origin, html, "text/html", "utf-8", null);
            });
        }

        @JavascriptInterface
        public int version() { return 2; }
    }
}
