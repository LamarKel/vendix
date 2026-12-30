package com.softplez.vendix;

import java.io.ByteArrayOutputStream;
import java.io.IOException;
import java.io.InputStream;
import java.net.InetAddress;
import java.net.ServerSocket;
import java.net.Socket;

/**
 * Corre el Impresor de verdad en una PC contra un Vendix de verdad y una impresora simulada.
 * Uso: ProbarImpresor SERVIDOR TOKEN IP PUERTO. Por la entrada estándar: ok, sinpapel, tapa, muda, apagada, salir.
 */
public class ProbarImpresor {
    static volatile String modo = "ok";
    static ServerSocket oye;
    static String ids = "";

    public static void main(final String[] a) throws Exception {
        Impresor i = new Impresor(a[0], a[1], "prueba", new Impresor.Memoria() {
            public String leer() { return ids; }
            public void guardar(String s) { ids = s; }
        }, new Impresor.Oyente() {
            public void aviso(String t) { decir("AVISO " + t); }
            public void desvinculada() { decir("DESVINCULADA"); }
        });
        impresora(a[2], Integer.parseInt(a[3]));
        new Thread(i).start();
        java.util.Scanner s = new java.util.Scanner(System.in);
        while (s.hasNextLine()) {
            String l = s.nextLine().trim();
            if (l.equals("salir")) break;
            if (l.equals("revisar")) { i.revisar(); continue; }
            if (l.equals("apagada")) oye.close();
            else if (modo.equals("apagada")) impresora(a[2], Integer.parseInt(a[3]));
            modo = l;
        }
        System.exit(0);
    }

    static synchronized void decir(String t) { System.out.println(System.currentTimeMillis() % 1000000 + " " + t); System.out.flush(); }

    static void impresora(String ip, int puerto) throws IOException {
        final ServerSocket ss = new ServerSocket();
        ss.setReuseAddress(true);
        ss.bind(new java.net.InetSocketAddress(InetAddress.getByName(ip), puerto));
        oye = ss;
        new Thread() { public void run() { while (true) { try { atender(ss.accept()); } catch (IOException e) { return; } } } }.start();
    }

    static void atender(Socket s) throws IOException {
        ByteArrayOutputStream papel = new ByteArrayOutputStream();
        InputStream e = s.getInputStream();
        int b;
        try {
            while ((b = e.read()) >= 0) {
                if (b == 0x1b) { int q = e.read(); if (q == 0x70) { e.read(); e.read(); e.read(); decir("GAVETA ABRE"); continue; } papel.write(b); papel.write(q); continue; }
                if (b == 0x10) {
                    int c = e.read();
                    int n = e.read();
                    if (c == 0x04 && n >= 1 && n <= 4) {
                        if (!modo.equals("muda")) s.getOutputStream().write(0x12 | (n == 2 && modo.equals("tapa") ? 0x04 : 0) | (n == 2 && modo.equals("sinpapel") ? 0x20 : 0));
                        continue;
                    }
                    papel.write(b); papel.write(c); papel.write(n);
                    continue;
                }
                papel.write(b);
            }
        } catch (IOException x) { }
        s.close();
        if (papel.size() > 0) decir("PAPEL " + papel.toString("ISO-8859-1").replaceAll("[\\x00-\\x1f]+.?", " ").replaceAll(" +", " "));
    }
}
