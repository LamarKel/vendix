package com.softplez.vendix;

import android.content.Context;
import android.content.SharedPreferences;

/** Lo que recuerda la tablet: la dirección de Vendix, su llave y lo último que imprimió. */
final class Config implements Impresor.Memoria {
    static final String VERSION = "1.0";

    private final SharedPreferences datos;

    Config(Context contexto) {
        datos = contexto.getApplicationContext().getSharedPreferences("vendix", Context.MODE_PRIVATE);
    }

    String servidor() {
        return datos.getString("servidor", "");
    }

    void servidor(String url) {
        // Otro servidor no conoce la llave del anterior.
        if (!url.equals(servidor())) datos.edit().remove("token").remove("impresos").commit();
        datos.edit().putString("servidor", url).commit();
    }

    String token() {
        return datos.getString("token", "");
    }

    void token(String token) {
        datos.edit().putString("token", token).commit();
    }

    @Override
    public String leer() {
        return datos.getString("impresos", "");
    }

    @Override
    public void guardar(String ids) {
        datos.edit().putString("impresos", ids).commit();
    }

    /** "prueba.kemenu.app/admin" → "https://prueba.kemenu.app"; null si no sirve. http solo dentro del local. */
    static String normalizar(String texto) {
        String t = texto.trim().toLowerCase();
        boolean http = t.startsWith("http://");
        t = t.replaceFirst("^https?://", "").replaceFirst("[/?#].*$", "");
        if (!t.matches("[a-z0-9]([a-z0-9.-]*[a-z0-9])?(:\\d{1,5})?")) return null;
        String host = t.replaceFirst(":\\d+$", "");
        boolean local = Impresor.esLocal(host);
        if (!local && !host.contains(".")) return null;
        if (local) return (texto.trim().toLowerCase().startsWith("https://") ? "https://" : "http://") + t;
        return http ? null : "https://" + t;
    }
}
