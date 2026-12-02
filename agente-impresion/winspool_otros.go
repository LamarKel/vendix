//go:build !windows

package main

import (
	"fmt"
	"os"
)

// Fuera de Windows (pruebas en Linux): "imprime" a un archivo si AGENTE_SALIDA está definida.
func imprimirRaw(impresora, titulo string, datos []byte) error {
	if ruta := os.Getenv("AGENTE_SALIDA"); ruta != "" {
		return os.WriteFile(ruta, datos, 0o644)
	}
	return fmt.Errorf("impresión RAW solo en Windows")
}

func listarImpresoras() ([]string, error) { return []string{"Prueba"}, nil }

func impresoraPredeterminada() (string, error) { return "Prueba", nil }
