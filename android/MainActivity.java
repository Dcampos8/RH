package mx.rh.checador;

import android.Manifest;
import android.app.*;
import android.content.pm.PackageManager;
import android.graphics.Color;
import android.net.Uri;
import android.os.Bundle;
import android.view.*;
import android.webkit.*;
import android.widget.*;

public class MainActivity extends Activity {
    private WebView web;
    private static final String url = "https://checador.transportesvaladez.com/movil.php";
    private PermissionRequest camera;
    private GeolocationPermissions.Callback location;
    private String locationOrigin;
    private LinearLayout root;

    @Override public void onCreate(Bundle state) {
        super.onCreate(state);
        root = new LinearLayout(this);
        root.setOrientation(LinearLayout.VERTICAL);
        root.setBackgroundColor(Color.rgb(7,77,80));
        root.setOnApplyWindowInsetsListener((view,insets) -> {
            view.setPadding(insets.getSystemWindowInsetLeft(),insets.getSystemWindowInsetTop(),
                insets.getSystemWindowInsetRight(),insets.getSystemWindowInsetBottom());
            return insets.consumeSystemWindowInsets();
        });
        setContentView(root);
        open();
    }

    private boolean trusted(String origin) {
        if (origin==null) return false;
        Uri expected = Uri.parse(url), actual = Uri.parse(origin);
        return "https".equals(actual.getScheme()) && expected.getHost().equalsIgnoreCase(actual.getHost())
            && (expected.getPort()<0?443:expected.getPort()) == (actual.getPort()<0?443:actual.getPort());
    }
    private boolean page(Uri u) {
        return trusted(u.toString()) && Uri.parse(url).getEncodedPath().equals(u.getEncodedPath());
    }
    private boolean allowed(String permission) {
        return checkSelfPermission(permission)==PackageManager.PERMISSION_GRANTED;
    }
    private void open() {
        TextView bar = new TextView(this);
        bar.setText("Checador RH   ·   Volver al inicio");
        bar.setTextColor(Color.WHITE);
        bar.setGravity(Gravity.CENTER);
        bar.setMinHeight((int)(44*getResources().getDisplayMetrics().density));
        bar.setOnClickListener(v -> web.loadUrl(url));
        root.addView(bar);
        web = new WebView(this);
        root.addView(web,new LinearLayout.LayoutParams(-1,0,1));
        WebSettings settings = web.getSettings();
        settings.setJavaScriptEnabled(true);
        settings.setGeolocationEnabled(true);
        settings.setAllowFileAccess(false);
        settings.setAllowContentAccess(false);
        settings.setMixedContentMode(WebSettings.MIXED_CONTENT_NEVER_ALLOW);
        CookieManager.getInstance().setAcceptThirdPartyCookies(web,false);
        web.setWebViewClient(new WebViewClient(){
            @Override public boolean shouldOverrideUrlLoading(WebView w,WebResourceRequest r) {
                return !page(r.getUrl());
            }
            @Override public void onReceivedError(WebView w,WebResourceRequest r,WebResourceError e) {
                if (r.isForMainFrame()) Toast.makeText(MainActivity.this,
                    "Revisa tu conexión y pulsa Volver al inicio para reintentar.",Toast.LENGTH_LONG).show();
            }
        });
        web.setWebChromeClient(new WebChromeClient(){
            @Override public void onPermissionRequest(PermissionRequest p) {
                if (!trusted(p.getOrigin().toString()) || camera!=null || p.getResources().length!=1 ||
                    !PermissionRequest.RESOURCE_VIDEO_CAPTURE.equals(p.getResources()[0])) { p.deny(); return; }
                if (allowed(Manifest.permission.CAMERA)) p.grant(p.getResources());
                else {
                    camera=p;
                    requestPermissions(new String[]{Manifest.permission.CAMERA},1);
                }
            }
            @Override public void onPermissionRequestCanceled(PermissionRequest p) {
                if (p==camera) camera=null;
            }
            @Override public void onGeolocationPermissionsShowPrompt(String origin,GeolocationPermissions.Callback cb) {
                if (!trusted(origin) || location!=null) { cb.invoke(origin,false,false); return; }
                if (allowed(Manifest.permission.ACCESS_FINE_LOCATION)) cb.invoke(origin,true,false);
                else {
                    location=cb;
                    locationOrigin=origin;
                    requestPermissions(new String[]{Manifest.permission.ACCESS_FINE_LOCATION,
                        Manifest.permission.ACCESS_COARSE_LOCATION},2);
                }
            }
            @Override public void onGeolocationPermissionsHidePrompt() { location=null; }
        });
        web.loadUrl(url);
    }
    @Override public void onRequestPermissionsResult(int code,String[] permissions,int[] results) {
        super.onRequestPermissionsResult(code,permissions,results);
        if (code==1 && camera!=null) {
            if (allowed(Manifest.permission.CAMERA)) camera.grant(camera.getResources());
            else camera.deny();
            camera=null;
        }
        if (code==2 && location!=null) {
            location.invoke(locationOrigin,allowed(Manifest.permission.ACCESS_FINE_LOCATION),false);
            location=null;
        }
    }
    @Override protected void onPause() {
        if (web!=null) { web.onPause(); CookieManager.getInstance().flush(); }
        super.onPause();
    }
    @Override protected void onResume() { super.onResume(); if (web!=null) web.onResume(); }
    @Override protected void onDestroy() {
        if (web!=null) { root.removeView(web); web.destroy(); }
        super.onDestroy();
    }
}

