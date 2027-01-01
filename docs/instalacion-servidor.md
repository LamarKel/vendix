# Instalación en la nube (un servidor para todos los clientes)

Un solo servidor con Vendix; cada cliente es una **empresa** dentro del sistema. Para instalar en
la PC de un negocio (sin internet), ver `instalacion-local.md`.

## 1. Lo que necesita antes

- Un VPS con **Ubuntu 24.04** limpio: 2 vCPU y 4 GB de RAM alcanzan para empezar
  (DigitalOcean, Hetzner, Contabo, Vultr...).
- Un **dominio o subdominio** (p. ej. `app.vendix.do`) con un registro **A** apuntando a la IP del
  servidor. Espere a que resuelva (`ping app.vendix.do`) antes de instalar: el certificado SSL lo
  necesita.
- Acceso al repo. Si es privado, una **deploy key**:

  ```bash
  ssh root@IP
  ssh-keygen -t ed25519 -f ~/.ssh/id_ed25519 -N ""   # en el servidor
  cat ~/.ssh/id_ed25519.pub
  ```

  En GitHub: repo → Settings → Deploy keys → Add deploy key → pegue la clave (solo lectura).
  Luego `ssh -T git@github.com` y acepte la huella.

## 2. Instalar

```bash
scp scripts/instalar-servidor.sh root@IP:/root/
ssh root@IP
DOMINIO=app.vendix.do CORREO=tu@correo.com bash /root/instalar-servidor.sh
```

Tarda unos 10 minutos. Instala PHP 8.3, PostgreSQL 18, Nginx, Node, Composer, el worker de colas
(Supervisor), el programador (cron), el certificado SSL y el firewall; crea la base, el `.env` de
producción y el super-admin. **Al final imprime la contraseña del super-admin: guárdela** y
cámbiela al entrar.

Para probar sin dominio: `SIN_SSL=1 DOMINIO=IP-del-servidor ...`.

## 3. Después de instalar

1. Cree la primera empresa **antes de entrar** (sin ninguna, el panel da 404):
   `cd /var/www/vendix && sudo -u www-data php artisan erp:crear-empresa`. Las demás, desde el panel.
2. Entre a `https://app.vendix.do/admin` con su correo.
3. Respaldo fuera del servidor, antes de la primera venta: sección 7.
4. `sudo -u www-data php artisan erp:verificar-instalacion`: no debe quedar nada en CRÍTICO.

## 4. Un cliente nuevo

Desde el panel, sin tocar el servidor: crear la empresa, cargar sus secuencias NCF, configurar el
e-CF (URL y API key del PAC), sucursales, cajas, impresora, usuarios (PIN a supervisores) e
importar productos (Productos → Importar desde Excel).

## 5. Actualizar

```bash
ssh root@IP
bash /var/www/vendix/scripts/actualizar-servidor.sh
```

Hace respaldo, pone el sistema en mantenimiento unos segundos, baja el código, compila, migra,
agrega permisos nuevos al rol Administrador (sin tocar los roles que cada cliente ajustó) y
reinicia el worker.

## 6. Si algo falla

| Síntoma | Revisar |
|---|---|
| Error 500 | `tail -50 /var/www/vendix/storage/logs/laravel-$(date +%F).log` |
| e-CF se quedan en Pendiente | `supervisorctl status` (worker en RUNNING) |
| No hay respaldos | `crontab -l -u www-data` y `php artisan schedule:list` |
| Certificado | `certbot renew --dry-run` (se renueva solo) |

## 7. Respaldo fuera del servidor (Cloudflare R2)

Cada madrugada (4:30) se sube una copia cifrada de la base y los archivos. Se guardan 30 días.

1. Cloudflare → R2 → **Create bucket** (p. ej. `vendix-respaldos`), privado.
2. R2 → **Manage API tokens** → crear uno con permiso **Object Read & Write** y solo para ese bucket. Copie el
   Access Key ID, el Secret y el Account ID.
3. En el servidor: `bash /var/www/vendix/scripts/configurar-respaldo.sh`. Pregunta esos datos, los prueba y hace
   el primer respaldo. **Guarde la clave que enseña fuera del servidor**: sin ella no se abre ningún respaldo.
4. `bash /var/www/vendix/scripts/probar-respaldo.sh` lo restaura en una base aparte y enseña lo que trae. Repítalo
   una vez al mes.

Si un día no sube, el super-admin lo ve en el Escritorio.

**Se perdió el servidor:** instale uno nuevo (sección 2), corra `configurar-respaldo.sh` con los mismos datos, la
misma carpeta y la clave guardada, y después `restaurar-respaldo.sh`. Se pierde solo lo vendido desde el último respaldo.

## 8. Dejar un servidor de pruebas en cero

`bash /var/www/vendix/scripts/vaciar-servidor.sh` borra todas las empresas, usuarios, ventas y fotos sin reinstalar:
guarda antes una copia en `/root/vendix-antes-de-vaciar`, cambia el dominio si se le da otro (el registro A debe existir
ya), crea un súper administrador con contraseña nueva y la primera empresa. **Nunca en un servidor con un cliente.**
