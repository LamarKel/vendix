//go:build windows

package main

import (
	"fmt"
	"syscall"
	"unsafe"
)

var (
	winspool              = syscall.NewLazyDLL("winspool.drv")
	procOpenPrinter       = winspool.NewProc("OpenPrinterW")
	procClosePrinter      = winspool.NewProc("ClosePrinter")
	procStartDocPrinter   = winspool.NewProc("StartDocPrinterW")
	procEndDocPrinter     = winspool.NewProc("EndDocPrinter")
	procStartPagePrinter  = winspool.NewProc("StartPagePrinter")
	procEndPagePrinter    = winspool.NewProc("EndPagePrinter")
	procWritePrinter      = winspool.NewProc("WritePrinter")
	procEnumPrinters      = winspool.NewProc("EnumPrintersW")
	procGetDefaultPrinter = winspool.NewProc("GetDefaultPrinterW")
)

type docInfo1 struct {
	DocName    *uint16
	OutputFile *uint16
	Datatype   *uint16
}

type printerInfo4 struct {
	PrinterName *uint16
	ServerName  *uint16
	Attributes  uint32
}

// imprimirRaw manda los bytes tal cual (datatype RAW): la impresora térmica los interpreta como
// ESC/POS. No pasa por el driver gráfico ni abre ningún diálogo.
func imprimirRaw(impresora, titulo string, datos []byte) error {
	nombre, _ := syscall.UTF16PtrFromString(impresora)
	var h syscall.Handle
	if r, _, err := procOpenPrinter.Call(uintptr(unsafe.Pointer(nombre)), uintptr(unsafe.Pointer(&h)), 0); r == 0 {
		return fmt.Errorf("no existe o no se pudo abrir: %v", err)
	}
	defer procClosePrinter.Call(uintptr(h))

	doc, _ := syscall.UTF16PtrFromString(titulo)
	raw, _ := syscall.UTF16PtrFromString("RAW")
	di := docInfo1{DocName: doc, Datatype: raw}
	if r, _, err := procStartDocPrinter.Call(uintptr(h), 1, uintptr(unsafe.Pointer(&di))); r == 0 {
		return fmt.Errorf("StartDocPrinter: %v", err)
	}
	defer procEndDocPrinter.Call(uintptr(h))
	if r, _, err := procStartPagePrinter.Call(uintptr(h)); r == 0 {
		return fmt.Errorf("StartPagePrinter: %v", err)
	}
	defer procEndPagePrinter.Call(uintptr(h))

	var escritos uint32
	if r, _, err := procWritePrinter.Call(uintptr(h), uintptr(unsafe.Pointer(&datos[0])), uintptr(len(datos)), uintptr(unsafe.Pointer(&escritos))); r == 0 {
		return fmt.Errorf("WritePrinter: %v", err)
	}
	if int(escritos) != len(datos) {
		return fmt.Errorf("solo se escribieron %d de %d bytes", escritos, len(datos))
	}
	return nil
}

func listarImpresoras() ([]string, error) {
	const flags = 0x2 | 0x4 // PRINTER_ENUM_LOCAL | PRINTER_ENUM_CONNECTIONS
	var necesarios, cuantas uint32
	procEnumPrinters.Call(flags, 0, 4, 0, 0, uintptr(unsafe.Pointer(&necesarios)), uintptr(unsafe.Pointer(&cuantas)))
	if necesarios == 0 {
		return []string{}, nil
	}
	buf := make([]byte, necesarios)
	if r, _, err := procEnumPrinters.Call(flags, 0, 4, uintptr(unsafe.Pointer(&buf[0])), uintptr(necesarios),
		uintptr(unsafe.Pointer(&necesarios)), uintptr(unsafe.Pointer(&cuantas))); r == 0 {
		return nil, err
	}
	lista := make([]string, 0, cuantas)
	tam := unsafe.Sizeof(printerInfo4{})
	for i := uint32(0); i < cuantas; i++ {
		info := (*printerInfo4)(unsafe.Pointer(&buf[uintptr(i)*tam]))
		lista = append(lista, syscall.UTF16ToString((*[1 << 12]uint16)(unsafe.Pointer(info.PrinterName))[:]))
	}
	return lista, nil
}

func impresoraPredeterminada() (string, error) {
	var n uint32
	procGetDefaultPrinter.Call(0, uintptr(unsafe.Pointer(&n)))
	if n == 0 {
		return "", nil
	}
	buf := make([]uint16, n)
	if r, _, err := procGetDefaultPrinter.Call(uintptr(unsafe.Pointer(&buf[0])), uintptr(unsafe.Pointer(&n))); r == 0 {
		return "", err
	}
	return syscall.UTF16ToString(buf), nil
}
