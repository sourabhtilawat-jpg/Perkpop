package com.perkpop.app;

import android.Manifest;
import android.app.Activity;
import android.content.SharedPreferences;
import android.os.Build;
import android.webkit.JavascriptInterface;
import android.content.Intent;
import android.net.Uri;
import android.os.Bundle;
import android.webkit.ValueCallback;
import android.webkit.WebChromeClient;
import android.webkit.WebSettings;
import android.webkit.WebView;
import android.webkit.WebViewClient;

public class MainActivity extends Activity {
    private WebView web;
    private ValueCallback<Uri[]> picker;

    /** Bridge the Yatii page uses to switch deal alerts on or off. Only our own bundled page can reach it. */
    public class Bridge {
        @JavascriptInterface
        public void setAlerts(boolean on, String url, int latest, String signedIn) {
            SharedPreferences sp = getSharedPreferences("alerts", MODE_PRIVATE);
            if (on && url != null && url.startsWith("https://") && signedIn != null && signedIn.length() > 0) {
                SharedPreferences.Editor e = sp.edit().putString("url", url).putBoolean("on", true);
                if (sp.getInt("seen", 0) < latest) e.putInt("seen", latest);
                e.apply();
                DealJob.schedule(MainActivity.this);
            } else {
                sp.edit().putBoolean("on", false).apply();
                DealJob.cancel(MainActivity.this);
            }
        }
        @JavascriptInterface
        public void setSeen(int id) {
            SharedPreferences sp = getSharedPreferences("alerts", MODE_PRIVATE);
            if (sp.getInt("seen", 0) < id) sp.edit().putInt("seen", id).apply();
        }
        @JavascriptInterface
        public void askPermission() {
            runOnUiThread(new Runnable() { public void run() {
                if (Build.VERSION.SDK_INT >= 33) requestPermissions(new String[]{"android.permission.POST_NOTIFICATIONS"}, 7);
            }});
        }
    }

    @Override
    protected void onCreate(Bundle state) {
        super.onCreate(state);
        web = new WebView(this);
        WebSettings s = web.getSettings();
        s.setJavaScriptEnabled(true);
        s.setDomStorageEnabled(true);
        s.setAllowFileAccessFromFileURLs(false);
        s.setAllowUniversalAccessFromFileURLs(false);
        web.setWebViewClient(new WebViewClient() {
            // Seller links open in the phone's browser or shopping app, never inside Yatii.
            @Override
            @SuppressWarnings("deprecation")
            public boolean shouldOverrideUrlLoading(WebView v, String url) {
                if (url.startsWith("file:///android_asset/")) return false;
                if (url.startsWith("https://") || url.startsWith("http://") || url.startsWith("mailto:")) {
                    try {
                        startActivity(new Intent(Intent.ACTION_VIEW, Uri.parse(url)));
                    } catch (Exception e) {
                        // no app can open this link
                    }
                }
                return true;
            }
        });
        web.setWebChromeClient(new WebChromeClient() {
            @Override
            public boolean onShowFileChooser(WebView v, ValueCallback<Uri[]> cb, FileChooserParams params) {
                if (picker != null) picker.onReceiveValue(null);
                picker = cb;
                try {
                    startActivityForResult(params.createIntent(), 1);
                } catch (Exception e) {
                    picker = null;
                    return false;
                }
                return true;
            }
        });
        web.addJavascriptInterface(new Bridge(), "YatiiApp");
        setContentView(web);
        web.loadUrl("file:///android_asset/index.html");
    }

    @Override
    protected void onActivityResult(int request, int result, Intent data) {
        if (request == 1 && picker != null) {
            picker.onReceiveValue(WebChromeClient.FileChooserParams.parseResult(result, data));
            picker = null;
        }
    }

    @Override
    public void onBackPressed() {
        web.evaluateJavascript("window.appBack()", new ValueCallback<String>() {
            @Override
            public void onReceiveValue(String handled) {
                if (!"true".equals(handled)) finish();
            }
        });
    }
}
