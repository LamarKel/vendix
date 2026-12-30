package com.softplez.vendix;

import java.io.ByteArrayOutputStream;
import java.io.IOException;
import java.io.InputStream;
import java.io.OutputStream;
import java.net.HttpURLConnection;
import java.net.InetSocketAddress;
import java.net.Socket;
import java.net.SocketTimeoutException;
import java.net.URL;
import java.net.URLEncoder;
import java.util.HashSet;
import java.util.LinkedHashSet;
import java.util.Set;

/**
 * Recoge los papeles de la cola de Vendix y se los manda a la impresora de red (ESC/POS, puerto 9100).
 * No usa nada de Android, para poder probarlo en una PC (pruebas/ProbarImpresor.java).
 */
public class Impresor implements Runnable {
    /** Lo que ya salió, para no imprimirlo dos veces si no se pudo avisar al servidor. */
    public interface Memoria {
        String leer();

        void guardar(String ids);
    }

    public interface Oyente {
        /** Qué anda mal, para enseñarlo en la pantalla; null cuando todo está bien. */
        void aviso(String texto);

        /** El servidor ya no reconoce esta tablet. */
        void desvinculada();
    }

    private static final int ESPERA = 3000;
    private static final int RECORDAR = 200;

    private final String servidor;
    private final String token;
    private final String version;
    private final Memoria memoria;
    private final Oyente oyente;
    private final LinkedHashSet<String> impresos = new LinkedHashSet<String>();
    private final Object reloj = new Object();
    private boolean hayQueRevisar;
    private volatile boolean parado;
    private int fallosDeRed;
    private long ultimaFalla;
    private String avisoActual;

    public Impresor(String servidor, String token, String version, Memoria memoria, Oyente oyente) {
        this.servidor = servidor;
        this.token = token;
        this.version = version;
        this.memoria = memoria;
        this.oyente = oyente;
        String guardados = memoria.leer();
        if (guardados != null) {
            for (String id : guardados.split(",")) {
                if (id.length() > 0) impresos.add(id);
            }
        }
    }

    /** Hay un papel nuevo: no esperar la próxima vuelta. */
    public void revisar() {
        synchronized (reloj) {
            hayQueRevisar = true;
            reloj.notifyAll();
        }
    }

    public void parar() {
        parado = true;
        revisar();
    }

    @Override
    public void run() {
        while (!parado) {
            int espera = ESPERA;
            try {
                if (vuelta()) espera = 0;
                fallosDeRed = 0;
                if (ultimaFalla > 0 && ahora() - ultimaFalla > 20000) ultimaFalla = 0;
                if (ultimaFalla == 0) avisar(null);
            } catch (NoAutorizada e) {
                if (!parado) {
                    avisar("Esta tablet ya no está vinculada: no va a imprimir. Vincúlala en Configuración, Impresoras.");
                    oyente.desvinculada();
                }
                return;
            } catch (IOException e) {
                // Un tropiezo suelto no se enseña.
                if (++fallosDeRed >= 3) avisar("Sin conexión con Vendix: los papeles salen cuando vuelva el internet.");
                espera = 5000;
            } catch (RuntimeException e) {
                espera = 5000;
            }
            dormir(espera);
        }
    }

    private void dormir(int ms) {
        synchronized (reloj) {
            long hasta = ahora() + ms;
            while (!hayQueRevisar && !parado) {
                long falta = hasta - ahora();
                if (falta <= 0) break;
                try {
                    reloj.wait(falta);
                } catch (InterruptedException e) {
                    break;
                }
            }
            hayQueRevisar = false;
        }
    }

    /** @return true si había papeles (se vuelve a preguntar enseguida por si quedan más) */
    boolean vuelta() throws IOException {
        String respuesta = pedir("/api/impresion/v1/trabajos", "");
        boolean hubo = false;
        Set<String> caidas = new HashSet<String>();
        for (String linea : respuesta.split("\n")) {
            String[] c = linea.trim().split(" ");
            if (c.length != 5) continue;
            hubo = true;
            String id = c[0];
            if (impresos.contains(id)) {
                contestar(id, null);
                continue;
            }
            String destino = c[1] + ":" + c[2];
            String error;
            if (caidas.contains(destino)) {
                // Ya falló en esta vuelta: no esperar otra vez por cada papel, ni cambiarles el orden.
                error = "La impresora no responde.";
            } else {
                error = imprimir(c[1], Integer.parseInt(c[2]), Base64.decodificar(c[4]));
                if (error == null) {
                    recordar(id);
                    if (caidas.isEmpty()) ultimaFalla = 0;
                } else {
                    caidas.add(destino);
                    ultimaFalla = ahora();
                    avisar("Impresora " + new String(Base64.decodificar(c[3]), "UTF-8") + ": " + error + " Los papeles salen solos cuando se arregle.");
                }
            }
            contestar(id, error);
        }
        return hubo;
    }

    private void contestar(String id, String error) throws IOException {
        pedir("/api/impresion/v1/trabajos/" + id, error == null ? "ok=1" : "ok=0&error=" + URLEncoder.encode(error, "UTF-8"));
    }

    private void recordar(String id) {
        impresos.add(id);
        while (impresos.size() > RECORDAR) impresos.remove(impresos.iterator().next());
        StringBuilder s = new StringBuilder();
        for (String i : impresos) s.append(s.length() == 0 ? "" : ",").append(i);
        memoria.guardar(s.toString());
    }

    private void avisar(String texto) {
        if (texto == null ? avisoActual == null : texto.equals(avisoActual)) return;
        avisoActual = texto;
        oyente.aviso(texto);
    }

    /** @return null si salió, o qué pasó */
    static String imprimir(String ip, int puerto, byte[] datos) {
        if (!esLocal(ip)) return "la IP no es de la red del local.";
        Socket s = new Socket();
        try {
            s.connect(new InetSocketAddress(ip, puerto), 4000);
            s.setSoTimeout(700);
            s.setTcpNoDelay(true);
            OutputStream salida = s.getOutputStream();
            InputStream entrada = s.getInputStream();
            // Estado en tiempo real (DLE EOT). La que no lo soporta no contesta, y se imprime igual.
            int estado = preguntar(salida, entrada, 2);
            boolean contesta = estado >= 0 && (estado & 0x93) == 0x12;
            if (contesta) {
                if ((estado & 0x04) != 0) return "tiene la tapa abierta.";
                if ((estado & 0x20) != 0) return "se quedó sin papel.";
                if ((estado & 0x40) != 0) return "tiene un error. Apágala y enciéndela.";
                int papel = preguntar(salida, entrada, 4);
                if (papel >= 0 && (papel & 0x93) == 0x12 && (papel & 0x60) != 0) return "se quedó sin papel.";
            }
            salida.write(datos);
            salida.flush();
            // Antes de colgar, que haya recibido todo: algunas botan lo pendiente al cerrar.
            if (contesta) {
                s.setSoTimeout(3000);
                preguntar(salida, entrada, 1);
            } else {
                Thread.sleep(400);
            }
            return null;
        } catch (IOException e) {
            return "no responde. Revisa que esté encendida y en la misma red.";
        } catch (InterruptedException e) {
            return null;
        } finally {
            try {
                s.close();
            } catch (IOException e) {
                // ya da igual
            }
        }
    }

    private static int preguntar(OutputStream salida, InputStream entrada, int cual) throws IOException {
        salida.write(new byte[] {0x10, 0x04, (byte) cual});
        salida.flush();
        try {
            return entrada.read();
        } catch (SocketTimeoutException e) {
            return -1;
        }
    }

    /** La tablet solo le habla a equipos de su red. */
    static boolean esLocal(String ip) {
        return ip.matches("(10\\.\\d+|192\\.168|172\\.(1[6-9]|2\\d|3[01]))\\.\\d+\\.\\d+");
    }

    private String pedir(String ruta, String cuerpo) throws IOException {
        HttpURLConnection c = (HttpURLConnection) new URL(servidor + ruta).openConnection();
        try {
            c.setConnectTimeout(8000);
            c.setReadTimeout(12000);
            c.setInstanceFollowRedirects(false);
            c.setRequestMethod("POST");
            c.setDoOutput(true);
            c.setRequestProperty("Authorization", "Bearer " + token);
            c.setRequestProperty("X-Vendix-App", version);
            c.setRequestProperty("Accept", "text/plain");
            c.setRequestProperty("Content-Type", "application/x-www-form-urlencoded");
            byte[] b = cuerpo.getBytes("UTF-8");
            c.setFixedLengthStreamingMode(b.length);
            c.getOutputStream().write(b);
            int codigo = c.getResponseCode();
            if (codigo == 401) throw new NoAutorizada();
            if (codigo != 200) throw new IOException("HTTP " + codigo);
            InputStream entrada = c.getInputStream();
            ByteArrayOutputStream todo = new ByteArrayOutputStream();
            byte[] trozo = new byte[8192];
            int n;
            while ((n = entrada.read(trozo)) > 0) todo.write(trozo, 0, n);
            return todo.toString("UTF-8");
        } finally {
            c.disconnect();
        }
    }

    private static long ahora() {
        return System.nanoTime() / 1000000L;
    }

    static class NoAutorizada extends IOException {
        private static final long serialVersionUID = 1L;
    }

    /** java.util.Base64 no existe antes de Android 8. */
    static class Base64 {
        private static final String LETRAS = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/";

        static byte[] decodificar(String texto) {
            ByteArrayOutputStream salida = new ByteArrayOutputStream(texto.length() * 3 / 4);
            int bits = 0;
            int cuantos = 0;
            for (int i = 0; i < texto.length(); i++) {
                int v = LETRAS.indexOf(texto.charAt(i));
                if (v < 0) continue;
                bits = (bits << 6) | v;
                cuantos += 6;
                if (cuantos >= 8) {
                    cuantos -= 8;
                    salida.write((bits >> cuantos) & 0xFF);
                }
            }
            return salida.toByteArray();
        }
    }
}
