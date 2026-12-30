package com.softplez.vendix;

import android.app.Notification;
import android.app.NotificationManager;
import android.app.PendingIntent;
import android.app.Service;
import android.content.Context;
import android.content.Intent;
import android.os.Build;
import android.os.IBinder;

/** Mantiene la impresión andando aunque la app quede detrás de otra o la pantalla se apague. */
public class ServicioImpresion extends Service implements Impresor.Oyente {
    interface Pantalla {
        void aviso(String texto);
    }

    private static final String CANAL = "impresion";
    private static volatile Impresor impresor;
    private static volatile Pantalla pantalla;
    private static volatile String ultimoAviso;

    /** Arranca con la llave guardada; si no hay, no hace nada. */
    static void iniciar(Context contexto) {
        if (new Config(contexto).token().isEmpty()) return;
        try {
            contexto.startService(new Intent(contexto, ServicioImpresion.class));
        } catch (RuntimeException e) {
            // Android no deja arrancarlo con la app en segundo plano: arranca al volver a ella.
        }
    }

    static void reiniciar(Context contexto) {
        contexto.stopService(new Intent(contexto, ServicioImpresion.class));
        ultimoAviso = null;
        iniciar(contexto);
    }

    static void revisar() {
        Impresor i = impresor;
        if (i != null) i.revisar();
    }

    static void mostrarEn(Pantalla p) {
        pantalla = p;
        if (p != null) p.aviso(ultimoAviso);
    }

    @Override
    public int onStartCommand(Intent intent, int flags, int startId) {
        try {
            startForeground(1, notificacion("Lista para imprimir"));
        } catch (RuntimeException e) {
            // Sin primer plano sigue imprimiendo mientras Android la deje.
        }
        Config config = new Config(this);
        if (config.token().isEmpty() || config.servidor().isEmpty()) {
            stopSelf();
            return START_NOT_STICKY;
        }
        if (impresor == null) {
            Impresor nuevo = new Impresor(config.servidor(), config.token(), Config.VERSION, config, this);
            impresor = nuevo;
            new Thread(nuevo, "impresion").start();
        }
        return START_STICKY;
    }

    @Override
    public void onDestroy() {
        Impresor i = impresor;
        impresor = null;
        if (i != null) i.parar();
        super.onDestroy();
    }

    @Override
    public IBinder onBind(Intent intent) {
        return null;
    }

    @Override
    public void aviso(String texto) {
        ultimoAviso = texto;
        Pantalla p = pantalla;
        if (p != null) p.aviso(texto);
        try {
            ((NotificationManager) getSystemService(NOTIFICATION_SERVICE)).notify(1, notificacion(texto == null ? "Lista para imprimir" : texto));
        } catch (RuntimeException e) {
            // La notificación es un extra.
        }
    }

    @Override
    public void desvinculada() {
        new Config(this).token("");
        stopSelf();
    }

    @SuppressWarnings("deprecation")
    private Notification notificacion(String texto) {
        Notification.Builder b = null;
        if (Build.VERSION.SDK_INT >= 26) {
            // Canales: solo desde Android 8, y se compila contra Android 6.
            try {
                Class<?> canal = Class.forName("android.app.NotificationChannel");
                Object c = canal.getConstructor(String.class, CharSequence.class, int.class).newInstance(CANAL, "Impresión", 2);
                NotificationManager.class.getMethod("createNotificationChannel", canal).invoke(getSystemService(NOTIFICATION_SERVICE), c);
                b = Notification.Builder.class.getConstructor(Context.class, String.class).newInstance(this, CANAL);
            } catch (Exception e) {
                b = null;
            }
        }
        if (b == null) b = new Notification.Builder(this);
        Intent abrir = new Intent(this, MainActivity.class);
        return b.setSmallIcon(android.R.drawable.ic_menu_save).setContentTitle("Vendix").setContentText(texto).setOngoing(true)
            .setContentIntent(PendingIntent.getActivity(this, 0, abrir, PendingIntent.FLAG_IMMUTABLE)).build();
    }
}
