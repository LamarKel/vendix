// Agente de impresión de Vendix.
//
// Corre escondido en la PC de la caja (Windows) y escucha SOLO en 127.0.0.1. El navegador, con
// Vendix abierto, le manda los bytes ESC/POS del ticket y el agente los escribe directo a la
// impresora (USB o compartida) sin diálogo de impresión. Solo acepta peticiones de los orígenes
// listados en agente.json (la dirección de tu Vendix), así otra página web no puede imprimir.
package main

import (
	"encoding/base64"
	"encoding/json"
	"fmt"
	"io"
	"log"
	"net"
	"net/http"
	"os"
	"path/filepath"
	"strings"
	"time"
)

const version = "1.0.1"

type Config struct {
	Puerto   int      `json:"puerto"`
	Origenes []string `json:"origenes"`
	// Impresora a usar cuando la petición no trae nombre (vacío = la predeterminada de Windows).
	ImpresoraPorDefecto string `json:"impresora_por_defecto"`
}

var cfg Config

func carpeta() string {
	exe, err := os.Executable()
	if err != nil {
		return "."
	}
	return filepath.Dir(exe)
}

func cargarConfig() {
	ruta := filepath.Join(carpeta(), "agente.json")
	cfg = Config{Puerto: 17777, Origenes: []string{"http://localhost:8088"}}
	b, err := os.ReadFile(ruta)
	if err != nil {
		// Primera vez: se crea el archivo para que el técnico solo cambie la dirección.
		out, _ := json.MarshalIndent(cfg, "", "  ")
		_ = os.WriteFile(ruta, out, 0o644)
		return
	}
	if err := json.Unmarshal(b, &cfg); err != nil {
		log.Printf("agente.json inválido (%v): uso valores por defecto", err)
	}
	if cfg.Puerto == 0 {
		cfg.Puerto = 17777
	}
}

// mismoEquipo trata localhost y 127.0.0.1 como la misma dirección (con el mismo puerto).
func normalizar(o string) string {
	o = strings.TrimRight(strings.ToLower(strings.TrimSpace(o)), "/")
	return strings.Replace(o, "://127.0.0.1", "://localhost", 1)
}

func origenPermitido(origen string) bool {
	origen = normalizar(origen)
	for _, o := range cfg.Origenes {
		if normalizar(o) == origen {
			return true
		}
	}
	return false
}

// cors pone las cabeceras para que el navegador pueda LEER la respuesta (incluido el error de
// "origen no permitido", para que el usuario sepa qué arreglar). Devuelve si el origen puede usar
// el agente. Imprimir sigue exigiendo un origen permitido.
func cors(w http.ResponseWriter, r *http.Request) bool {
	origen := r.Header.Get("Origin")
	if origen == "" {
		// Sin Origin = no viene de una página web (curl, la propia PC): solo lectura de estado.
		return r.Method == http.MethodGet
	}
	w.Header().Set("Access-Control-Allow-Origin", origen)
	w.Header().Set("Vary", "Origin")
	w.Header().Set("Access-Control-Allow-Methods", "GET, POST, OPTIONS")
	w.Header().Set("Access-Control-Allow-Headers", "Content-Type")
	// Chrome pide esto para que una página https llame a la red local (Private Network Access).
	w.Header().Set("Access-Control-Allow-Private-Network", "true")
	return origenPermitido(origen)
}

func responder(w http.ResponseWriter, code int, v any) {
	w.Header().Set("Content-Type", "application/json; charset=utf-8")
	w.WriteHeader(code)
	_ = json.NewEncoder(w).Encode(v)
}

func estado(w http.ResponseWriter, r *http.Request) {
	if !cors(w, r) && r.Header.Get("Origin") != "" {
		responder(w, http.StatusForbidden, map[string]any{"ok": false, "error": "origen no permitido: " + r.Header.Get("Origin")})
		return
	}
	if r.Method == http.MethodOptions {
		w.WriteHeader(http.StatusNoContent)
		return
	}
	lista, err := listarImpresoras()
	pred, _ := impresoraPredeterminada()
	res := map[string]any{"ok": true, "version": version, "impresoras": lista, "predeterminada": pred}
	if err != nil {
		res["error"] = err.Error()
	}
	responder(w, http.StatusOK, res)
}

type pedido struct {
	Impresora string `json:"impresora"`
	Datos     string `json:"datos"` // base64 de los bytes ESC/POS
	Titulo    string `json:"titulo"`
}

func imprimir(w http.ResponseWriter, r *http.Request) {
	permitido := cors(w, r)
	if r.Method == http.MethodOptions {
		w.WriteHeader(http.StatusNoContent)
		return
	}
	if !permitido {
		origen := r.Header.Get("Origin")
		log.Printf("rechazado: origen %q (permitidos: %v)", origen, cfg.Origenes)
		responder(w, http.StatusForbidden, map[string]any{"ok": false,
			"error": fmt.Sprintf("Esta dirección (%s) no está autorizada en el agente. Agrégala en agente.json o reinstala con esa dirección.", origen)})
		return
	}
	if r.Method != http.MethodPost {
		responder(w, http.StatusMethodNotAllowed, map[string]any{"ok": false, "error": "usa POST"})
		return
	}
	cuerpo, err := io.ReadAll(io.LimitReader(r.Body, 4<<20))
	if err != nil {
		responder(w, http.StatusBadRequest, map[string]any{"ok": false, "error": "no se pudo leer"})
		return
	}
	var p pedido
	if err := json.Unmarshal(cuerpo, &p); err != nil {
		responder(w, http.StatusBadRequest, map[string]any{"ok": false, "error": "JSON inválido"})
		return
	}
	datos, err := base64.StdEncoding.DecodeString(p.Datos)
	if err != nil || len(datos) == 0 {
		responder(w, http.StatusBadRequest, map[string]any{"ok": false, "error": "datos vacíos o inválidos"})
		return
	}
	nombre := p.Impresora
	if nombre == "" {
		nombre = cfg.ImpresoraPorDefecto
	}
	if nombre == "" {
		nombre, err = impresoraPredeterminada()
		if err != nil || nombre == "" {
			responder(w, http.StatusInternalServerError, map[string]any{"ok": false, "error": "no hay impresora predeterminada en Windows"})
			return
		}
	}
	titulo := p.Titulo
	if titulo == "" {
		titulo = "Vendix ticket"
	}
	if err := imprimirRaw(nombre, titulo, datos); err != nil {
		log.Printf("error imprimiendo en %q: %v", nombre, err)
		responder(w, http.StatusInternalServerError, map[string]any{"ok": false, "error": fmt.Sprintf("no se pudo imprimir en %q: %v", nombre, err)})
		return
	}
	log.Printf("impreso en %q (%d bytes)", nombre, len(datos))
	responder(w, http.StatusOK, map[string]any{"ok": true, "impresora": nombre})
}

func main() {
	f, err := os.OpenFile(filepath.Join(carpeta(), "agente.log"), os.O_CREATE|os.O_APPEND|os.O_WRONLY, 0o644)
	if err == nil {
		log.SetOutput(f)
	}
	cargarConfig()

	direccion := fmt.Sprintf("127.0.0.1:%d", cfg.Puerto)
	ln, err := net.Listen("tcp", direccion)
	if err != nil {
		// Ya hay otro agente corriendo (o el puerto está ocupado): no se abre dos veces.
		log.Printf("ya hay un agente corriendo en %s (esto es normal si lo abriste dos veces): %v", direccion, err)
		os.Exit(0)
	}

	mux := http.NewServeMux()
	mux.HandleFunc("/estado", estado)
	mux.HandleFunc("/imprimir", imprimir)
	srv := &http.Server{Handler: mux, ReadHeaderTimeout: 5 * time.Second}
	log.Printf("Agente Vendix %s escuchando en %s; orígenes: %v", version, direccion, cfg.Origenes)
	log.Fatal(srv.Serve(ln))
}
