package com.softplez.vendix;

import android.annotation.SuppressLint;
import android.app.Activity;
import android.app.DownloadManager;
import android.content.Intent;
import android.graphics.Color;
import android.net.Uri;
import android.os.Bundle;
import android.os.Environment;
import android.os.Handler;
import android.os.Looper;
import android.os.Message;
import android.print.PrintAttributes;
import android.print.PrintManager;
import android.text.InputType;
import android.view.Gravity;
import android.view.View;
import android.view.ViewGroup;
import android.view.WindowManager;
import android.webkit.CookieManager;
import android.webkit.DownloadListener;
import android.webkit.JavascriptInterface;
import android.webkit.RenderProcessGoneDetail;
import android.webkit.SslErrorHandler;
import android.net.http.SslError;
import android.webkit.URLUtil;
import android.webkit.ValueCallback;
import android.webkit.WebChromeClient;
import android.webkit.WebResourceError;
import android.webkit.WebResourceRequest;
import android.webkit.WebSettings;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import android.widget.Button;
import android.widget.EditText;
import android.widget.FrameLayout;
import android.widget.LinearLayout;
import android.widget.TextView;
import android.widget.Toast;

/** Vendix a pantalla completa. Los papeles los imprime ServicioImpresion. */
public class MainActivity extends Activity implements ServicioImpresion.Pantalla {
    private static final int ELEGIR_ARCHIVO = 7;
    private static final int VERDE = Color.rgb(11, 110, 79);

    private final Handler mano = new Handler(Looper.getMainLooper());
    private Config config;
    private FrameLayout raiz;
    private TextView barra;
    private WebView web;
    private LinearLayout ventana;
    private WebView webVentana;
    private View error;
    private ValueCallback<Uri[]> archivo;

    @Override
    protected void onCreate(Bundle guardado) {
        super.onCreate(guardado);
        getWindow().addFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON);
        config = new Config(this);
        raiz = new FrameLayout(this);
        raiz.setBackgroundColor(Color.WHITE);
        setContentView(raiz);
        if (config.servidor().isEmpty()) pedirServidor(null);
        else abrirVendix();
    }

    // ---------------------------------------------------------------- Dirección de Vendix

    private void pedirServidor(String problema) {
        cerrarTodo();
        LinearLayout caja = columna();
        caja.addView(texto("Conecta esta tablet con Vendix", 22, Color.BLACK));
        caja.addView(texto("Escribe la dirección con la que entras a Vendix.", 16, Color.DKGRAY));
        final EditText campo = new EditText(this);
        campo.setInputType(InputType.TYPE_CLASS_TEXT | InputType.TYPE_TEXT_VARIATION_URI);
        campo.setSingleLine(true);
        campo.setHint("ejemplo: minegocio.com");
        campo.setText(config.servidor().replaceFirst("^https://", ""));
        caja.addView(campo, new LinearLayout.LayoutParams(dp(420), ViewGroup.LayoutParams.WRAP_CONTENT));
        if (problema != null) caja.addView(texto(problema, 15, Color.rgb(180, 30, 30)));
        caja.addView(boton("Conectar", new View.OnClickListener() {
            @Override
            public void onClick(View v) {
                String url = Config.normalizar(campo.getText().toString());
                if (url == null) {
                    pedirServidor("Esa dirección no es válida. Escríbela como en el navegador, por ejemplo minegocio.com");
                    return;
                }
                config.servidor(url);
                abrirVendix();
            }
        }));
        raiz.addView(caja, llena());
    }

    // ---------------------------------------------------------------- Vendix

    @SuppressLint({"SetJavaScriptEnabled", "AddJavascriptInterface"})
    private void abrirVendix() {
        cerrarTodo();
        LinearLayout todo = new LinearLayout(this);
        todo.setOrientation(LinearLayout.VERTICAL);
        barra = texto("", 16, Color.WHITE);
        barra.setBackgroundColor(Color.rgb(180, 30, 30));
        barra.setPadding(dp(16), dp(10), dp(16), dp(10));
        barra.setVisibility(View.GONE);
        todo.addView(barra, new LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT));
        web = crearWeb();
        web.setWebViewClient(new Cliente(true));
        // Solo la ventana principal, que nunca sale del servidor de Vendix (Cliente.shouldOverrideUrlLoading).
        web.addJavascriptInterface(new Puente(), "VendixApp");
        todo.addView(web, new LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, 0, 1));
        raiz.addView(todo, llena());
        web.loadUrl(config.servidor() + "/admin");
        ServicioImpresion.mostrarEn(this);
        ServicioImpresion.iniciar(this);
    }

    @SuppressLint("SetJavaScriptEnabled")
    private WebView crearWeb() {
        final WebView w = new WebView(this);
        WebSettings s = w.getSettings();
        s.setJavaScriptEnabled(true);
        s.setDomStorageEnabled(true);
        s.setUseWideViewPort(true);
        s.setLoadWithOverviewMode(true);
        s.setSupportMultipleWindows(true);
        s.setJavaScriptCanOpenWindowsAutomatically(true);
        s.setMediaPlaybackRequiresUserGesture(false);
        s.setAllowFileAccess(false);
        s.setAllowContentAccess(false);
        s.setTextZoom(100);
        s.setUserAgentString(s.getUserAgentString() + " VendixApp/" + Config.VERSION);
        CookieManager.getInstance().setAcceptCookie(true);
        w.setWebChromeClient(new Cromo());
        w.setDownloadListener(new DownloadListener() {
            @Override
            public void onDownloadStart(String url, String agente, String disposicion, String tipo, long tamano) {
                bajar(url, agente, disposicion, tipo);
                if (w == webVentana) cerrarVentana();
            }
        });
        return w;
    }

    private void bajar(String url, String agente, String disposicion, String tipo) {
        if (!url.startsWith("http")) {
            Toast.makeText(this, "Ese archivo no se puede bajar en la tablet.", Toast.LENGTH_LONG).show();
            return;
        }
        try {
            DownloadManager.Request r = new DownloadManager.Request(Uri.parse(url));
            String cookies = esDeVendix(Uri.parse(url)) ? CookieManager.getInstance().getCookie(url) : null;
            if (cookies != null) r.addRequestHeader("Cookie", cookies);
            r.addRequestHeader("User-Agent", agente);
            r.setMimeType(tipo);
            r.setNotificationVisibility(DownloadManager.Request.VISIBILITY_VISIBLE_NOTIFY_COMPLETED);
            r.setDestinationInExternalFilesDir(this, Environment.DIRECTORY_DOWNLOADS, URLUtil.guessFileName(url, disposicion, tipo));
            ((DownloadManager) getSystemService(DOWNLOAD_SERVICE)).enqueue(r);
            Toast.makeText(this, "Bajando. Ábrelo desde las notificaciones.", Toast.LENGTH_LONG).show();
        } catch (RuntimeException e) {
            Toast.makeText(this, "No se pudo bajar el archivo.", Toast.LENGTH_LONG).show();
        }
    }

    private boolean esDeVendix(Uri u) {
        Uri mio = Uri.parse(config.servidor());
        return u.getScheme() != null && u.getScheme().equalsIgnoreCase(mio.getScheme())
            && u.getAuthority() != null && u.getAuthority().equalsIgnoreCase(mio.getAuthority());
    }

    private void afuera(Uri u) {
        try {
            startActivity(new Intent(Intent.ACTION_VIEW, u).addCategory(Intent.CATEGORY_BROWSABLE));
        } catch (RuntimeException e) {
            Toast.makeText(this, "No hay una app para abrir ese enlace.", Toast.LENGTH_LONG).show();
        }
    }

    private class Cliente extends WebViewClient {
        private final boolean principal;

        Cliente(boolean principal) {
            this.principal = principal;
        }

        @Override
        @SuppressWarnings("deprecation")
        public boolean shouldOverrideUrlLoading(WebView v, String url) {
            Uri u = Uri.parse(url);
            if (esDeVendix(u) || (!principal && url.startsWith("about:"))) return false;
            afuera(u);
            if (!principal) cerrarVentana();
            return true;
        }

        @Override
        public void onReceivedError(WebView v, WebResourceRequest pedido, WebResourceError e) {
            if (principal && pedido.isForMainFrame()) sinConexion("No se pudo abrir Vendix. Revisa el internet de la tablet.");
        }

        @Override
        public void onReceivedSslError(WebView v, SslErrorHandler h, SslError e) {
            h.cancel();
            if (principal) sinConexion("La conexión con Vendix no es segura. Revisa la dirección y la fecha de la tablet.");
        }

        // Android 8 en adelante: sin esto, si se cae el navegador se cierra la app entera.
        public boolean onRenderProcessGone(WebView v, RenderProcessGoneDetail d) {
            mano.post(new Runnable() {
                @Override
                public void run() {
                    abrirVendix();
                }
            });
            return true;
        }
    }

    private class Cromo extends WebChromeClient {
        /** Tickets y documentos que Vendix abre en otra pestaña: aquí, encima, con su botón de cerrar. */
        @Override
        public boolean onCreateWindow(WebView v, boolean dialogo, boolean tocado, Message respuesta) {
            abrirVentana();
            ((WebView.WebViewTransport) respuesta.obj).setWebView(webVentana);
            respuesta.sendToTarget();
            return true;
        }

        @Override
        public void onCloseWindow(WebView v) {
            if (v == webVentana) cerrarVentana();
        }

        @Override
        public boolean onShowFileChooser(WebView v, ValueCallback<Uri[]> respuesta, FileChooserParams p) {
            if (archivo != null) archivo.onReceiveValue(null);
            archivo = respuesta;
            try {
                startActivityForResult(p.createIntent(), ELEGIR_ARCHIVO);
                return true;
            } catch (RuntimeException e) {
                archivo = null;
                return false;
            }
        }
    }

    @Override
    protected void onActivityResult(int codigo, int resultado, Intent datos) {
        if (codigo == ELEGIR_ARCHIVO && archivo != null) {
            archivo.onReceiveValue(WebChromeClient.FileChooserParams.parseResult(resultado, datos));
            archivo = null;
        }
    }

    private void abrirVentana() {
        cerrarVentana();
        ventana = new LinearLayout(this);
        ventana.setOrientation(LinearLayout.VERTICAL);
        ventana.setBackgroundColor(Color.WHITE);
        LinearLayout arriba = new LinearLayout(this);
        arriba.setGravity(Gravity.END);
        arriba.addView(boton("Imprimir", new View.OnClickListener() {
            @Override
            public void onClick(View v) {
                try {
                    ((PrintManager) getSystemService(PRINT_SERVICE)).print("Vendix", webVentana.createPrintDocumentAdapter("Vendix"), new PrintAttributes.Builder().build());
                } catch (RuntimeException e) {
                    Toast.makeText(MainActivity.this, "Esta tablet no tiene impresión de Android.", Toast.LENGTH_LONG).show();
                }
            }
        }));
        arriba.addView(boton("Cerrar", new View.OnClickListener() {
            @Override
            public void onClick(View v) {
                cerrarVentana();
            }
        }));
        ventana.addView(arriba, new LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT));
        webVentana = crearWeb();
        webVentana.setWebViewClient(new Cliente(false));
        ventana.addView(webVentana, new LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, 0, 1));
        raiz.addView(ventana, llena());
    }

    private void cerrarVentana() {
        if (ventana == null) return;
        final WebView w = webVentana;
        raiz.removeView(ventana);
        ventana = null;
        webVentana = null;
        // Destruirla dentro de uno de sus propios avisos la hace fallar.
        mano.post(new Runnable() {
            @Override
            public void run() {
                w.destroy();
            }
        });
    }

    private void sinConexion(String que) {
        if (error != null) return;
        LinearLayout caja = columna();
        caja.addView(texto(que, 20, Color.BLACK));
        caja.addView(texto(config.servidor(), 15, Color.DKGRAY));
        caja.addView(boton("Reintentar", new View.OnClickListener() {
            @Override
            public void onClick(View v) {
                reintentar();
            }
        }));
        Button cambiar = boton("Cambiar la dirección", new View.OnClickListener() {
            @Override
            public void onClick(View v) {
                pedirServidor(null);
            }
        });
        cambiar.setBackgroundColor(Color.TRANSPARENT);
        cambiar.setTextColor(VERDE);
        caja.addView(cambiar);
        error = caja;
        raiz.addView(caja, llena());
        final View este = caja;
        mano.postDelayed(new Runnable() {
            @Override
            public void run() {
                if (error == este) reintentar();
            }
        }, 10000);
    }

    private void reintentar() {
        if (error != null) raiz.removeView(error);
        error = null;
        if (web != null) web.loadUrl(config.servidor() + "/admin");
    }

    private void cerrarTodo() {
        ServicioImpresion.mostrarEn(null);
        cerrarVentana();
        error = null;
        barra = null;
        raiz.removeAllViews();
        if (web != null) web.destroy();
        web = null;
    }

    /** Lo que Vendix le puede pedir a la app (resources/views/filament/hooks/tablet-impresion.blade.php). */
    private class Puente {
        @JavascriptInterface
        public void revisar() {
            ServicioImpresion.revisar();
        }

        @JavascriptInterface
        public void vincular(final String token) {
            if (token == null || !token.matches("vxt_[A-Za-z0-9]{48}")) return;
            mano.post(new Runnable() {
                @Override
                public void run() {
                    config.token(token);
                    ServicioImpresion.reiniciar(MainActivity.this);
                }
            });
        }
    }

    @Override
    public void aviso(final String texto) {
        mano.post(new Runnable() {
            @Override
            public void run() {
                if (barra == null) return;
                barra.setText(texto == null ? "" : texto);
                barra.setVisibility(texto == null ? View.GONE : View.VISIBLE);
            }
        });
    }

    @Override
    protected void onResume() {
        super.onResume();
        if (web != null) web.onResume();
        ServicioImpresion.iniciar(this);
    }

    @Override
    protected void onPause() {
        CookieManager.getInstance().flush();
        super.onPause();
    }

    @Override
    protected void onDestroy() {
        cerrarTodo();
        super.onDestroy();
    }

    @Override
    public void onBackPressed() {
        if (ventana != null) {
            if (webVentana.canGoBack()) webVentana.goBack();
            else cerrarVentana();
        } else if (web != null && error == null && web.canGoBack()) {
            web.goBack();
        } else {
            moveTaskToBack(true);
        }
    }

    // ---------------------------------------------------------------- Piezas

    private LinearLayout columna() {
        LinearLayout l = new LinearLayout(this);
        l.setOrientation(LinearLayout.VERTICAL);
        l.setGravity(Gravity.CENTER);
        l.setBackgroundColor(Color.WHITE);
        l.setPadding(dp(24), dp(24), dp(24), dp(24));
        return l;
    }

    private TextView texto(String que, int tamano, int color) {
        TextView t = new TextView(this);
        t.setText(que);
        t.setTextSize(tamano);
        t.setTextColor(color);
        t.setGravity(Gravity.CENTER);
        t.setPadding(0, dp(6), 0, dp(6));
        return t;
    }

    private Button boton(String que, View.OnClickListener alTocar) {
        Button b = new Button(this);
        b.setText(que);
        b.setAllCaps(false);
        b.setTextSize(16);
        b.setTextColor(Color.WHITE);
        b.setBackgroundColor(VERDE);
        b.setPadding(dp(24), dp(12), dp(24), dp(12));
        b.setOnClickListener(alTocar);
        LinearLayout.LayoutParams p = new LinearLayout.LayoutParams(ViewGroup.LayoutParams.WRAP_CONTENT, ViewGroup.LayoutParams.WRAP_CONTENT);
        p.setMargins(dp(8), dp(8), dp(8), dp(8));
        b.setLayoutParams(p);
        return b;
    }

    private FrameLayout.LayoutParams llena() {
        return new FrameLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT);
    }

    private int dp(int n) {
        return Math.round(n * getResources().getDisplayMetrics().density);
    }
}
