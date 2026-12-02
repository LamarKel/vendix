# Agente de impresión de Vendix

Programa pequeño (Go, sin dependencias) que corre escondido en la PC de la caja. El navegador
con Vendix abierto le pasa los bytes ESC/POS del ticket y el agente los manda directo a la
impresora térmica (USB o compartida), **sin diálogo y sin darle a imprimir**.

- Escucha solo en `127.0.0.1:17777` (nadie de la red lo ve).
- Solo acepta peticiones de las direcciones de Vendix listadas en `agente.json` (`origenes`).
- `GET /estado` → versión e impresoras de Windows. `POST /imprimir` `{impresora, datos (base64), titulo}`.
- Log en `agente.log` junto al .exe.

## Instalar en la PC del negocio
1. Copia `VendixImpresora.exe`, `instalar.bat` y `desinstalar.bat` a una carpeta (USB, descargas…).
2. Doble clic a `instalar.bat` y escribe la dirección de Vendix de ese negocio.
3. En Vendix: Configuración → Impresoras → tipo **Agente local**, nombre exacto de la impresora
   (el instalador te los lista) o vacío para la predeterminada. Asígnala al usuario o como
   predeterminada de Facturación, y modo de impresión **Directa**.
4. "Probar impresión" en la lista de impresoras debe sacar un papelito.

## Compilar
```
GOOS=windows GOARCH=amd64 go build -ldflags "-H=windowsgui -s -w" -o VendixImpresora.exe .
```
