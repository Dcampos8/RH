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
import java.net.URI;

public class MainActivity extends Activity {
    private WebView web;
    private String url;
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
        url = getPreferences(0).getString("portal","");
        if (url.isEmpty()) configure();
        else open();
    }

    private void configure() {
        EditText field = new EditText(this);
        field.setHint("https://servidor/RH/movil.php");
        field.setText(url);
        field.setSingleLine();
        field.setInputType(android.text.InputType.TYPE_CLASS_TEXT | android.text.InputType.TYPE_TEXT_VARIATION_URI);
        AlertDialog dialog = new AlertDialog.Builder(this).setTitle("Conectar a RH")
            .setMessage("Usa únicamente la dirección HTTPS de la carpeta del portal o de movil.php que te proporcionó RH.")
            .setView(field).setPositiveButton("Conectar",null)
            .setNegativeButton("Cancelar",(d,w) -> { if (web == null) finish(); }).create();
        dialog.setOnCancelListener(d -> { if (web == null) finish(); });
        dialog.show();
        dialog.getButton(-1).setOnClickListener(v -> {
            try {
                URI u = new URI(field.getText().toString().trim()).normalize();
                if (!"https".equals(u.getScheme()) || u.getHost()==null || u.getUserInfo()!=null ||
                    u.getFragment()!=null || u.getQuery()!=null || u.getPort()>65535 || u.getPort()==0)
                    throw new IllegalArgumentException();
                String path = u.getPath();
                if (path.endsWith(".php") && !path.endsWith("/movil.php")) throw new IllegalArgumentException();
                String next = u.toASCIIString();
                if (!path.endsWith("/movil.php")) next += (path.endsWith("/")?"":"/")+"movil.php";
                getPreferences(0).edit().putString("portal",next).apply();
                dialog.dismiss();
                if (web!=null) recreate();
                else { url=next; open(); }
            } catch (Exception e) { field.setError("Revisa la dirección HTTPS del checador."); }
        });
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
        bar.setText("  "+Uri.parse(url).getAuthority()+"   ▾  ");
        bar.setTextColor(Color.WHITE);
        bar.setGravity(Gravity.CENTER);
        bar.setMinHeight((int)(44*getResources().getDisplayMetrics().density));
        bar.setOnClickListener(v -> new AlertDialog.Builder(this).setTitle("Checador RH")
            .setItems(new String[]{"Volver al inicio","Cambiar servidor"},(d,i)-> {
                if (i==0) web.loadUrl(url); else configure();
            }).show());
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
                    "Revisa la conexión y el servidor en la barra superior.",Toast.LENGTH_LONG).show();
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
