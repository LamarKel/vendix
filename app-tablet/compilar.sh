#!/usr/bin/env bash
# Compila y firma la app de la tablet → public/descargas/vendix.apk
# Ubuntu: sudo apt install aapt apksigner zipalign dalvik-exchange android-sdk-platform-23 default-jdk-headless
# La firma (vendix.keystore) NO está en el repositorio: con otra firma, Android no deja actualizar la app instalada.
set -euo pipefail
cd "$(dirname "$0")"
LLAVE="${VENDIX_KEYSTORE:-vendix.keystore}"
[ -f "$LLAVE" ] || { echo "Falta $LLAVE (la firma de la app). Cópiala aquí antes de compilar."; exit 1; }
: "${VENDIX_KEYSTORE_CLAVE:?Pon la clave de la firma en VENDIX_KEYSTORE_CLAVE}"
SDK=/usr/lib/android-sdk/platforms/android-23/android.jar
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
mkdir -p "$T/gen" "$T/clases" ../public/descargas
aapt package -f -m -0 arsc -J "$T/gen" -M AndroidManifest.xml -S res -I "$SDK" -F "$T/base.apk"
javac -nowarn -Xlint:-options -encoding UTF-8 -source 8 -target 8 -bootclasspath "$SDK" -sourcepath src:stubs \
  -d "$T/clases" src/com/softplez/vendix/*.java "$T"/gen/com/softplez/vendix/R.java
rm -rf "$T/clases/android"   # los stubs no van en la app
dalvik-exchange --dex --min-sdk-version=23 --output="$T/classes.dex" "$T/clases"
(cd "$T" && aapt add base.apk classes.dex >/dev/null)
zipalign -f -p 4 "$T/base.apk" "$T/alineada.apk"
apksigner sign --ks "$LLAVE" --ks-pass env:VENDIX_KEYSTORE_CLAVE --out ../public/descargas/vendix.apk "$T/alineada.apk"
rm -f ../public/descargas/vendix.apk.idsig
apksigner verify --min-sdk-version 23 ../public/descargas/vendix.apk && echo "Lista: public/descargas/vendix.apk"
