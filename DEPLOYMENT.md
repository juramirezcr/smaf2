# Despliegue de SMAF 2

La aplicación se instala aislada del SMAF existente. Requiere Ubuntu 24.04, acceso `sudo` y salida a Internet.

## Creación de la VM

Ejecute en el host KVM/libvirt, no dentro de una VM:

```bash
ISO_PATH=/var/lib/libvirt/images/ubuntu-24.04-live-server-amd64.iso sudo ./create-vm.sh
```

El script crea `smaf2` con 4 vCPU, 4 GB de RAM, 20 GB de disco y la red `default` de libvirt. Finalice la instalación de Ubuntu desde la consola de Cockpit.

## Instalación de la aplicación

1. Copie el directorio `smaf-v2` a la nueva VM.
2. Ejecute `chmod +x install.sh && ./install.sh`.
3. Cree el primer usuario con `docker compose exec app php artisan tinker` y use el flujo de registro o active temporalmente el registro durante la puesta en marcha.

El instalador crea las contraseñas de MySQL y la clave de Laravel en `.env`; nunca copie las credenciales de la aplicación anterior.

## Publicación por HTTPS

TLS termina en el Nginx del host de virtualización, en el sitio `smaf.rhitcr.com`
(`/etc/nginx/sites-available/smaf.rhitcr.com`), con certificado de Let's Encrypt renovado por
Certbot. El sitio envía a la VM (puerto `8082`) con `X-Forwarded-Proto` y permite
`client_max_body_size 210m`. En `.env` use `APP_URL=https://smaf.rhitcr.com`.

Después de modificar `.env`, ejecute `docker compose up -d` para recrear los contenedores.

## Operación

Los servicios `queue` y `scheduler` procesan archivos y tareas sin bloquear la interfaz. Consulte su estado con `docker compose ps` y los eventos con `docker compose logs -f queue`.

### Actualización desde la interfaz administrativa

En **Actualizaciones**, el botón **Actualizar a `vX.Y.Z`** dispara directamente el workflow
`deploy.yml` mediante la API de GitHub (ya no navega a GitHub) y la misma página muestra el
estado de la ejecución (en cola, en progreso, éxito o fallo) con un enlace al log completo.
Requiere que `GITHUB_TOKEN` tenga permiso de **Actions: Read and write** además de
`Contents: Read` (ver [README.md](README.md#releases)).

Antes de usarlo, configure en el repositorio los siguientes secretos de Actions:

| Secreto | Valor |
| --- | --- |
| `SSH_HOST` | Dirección o nombre DNS de la VM |
| `SSH_USER` | Usuario de la VM que pertenece al grupo `docker` |
| `SSH_PRIVATE_KEY` | Clave privada ED25519 exclusiva para el despliegue |
| `SSH_KNOWN_HOSTS` | Salida de `ssh-keyscan -H <host>` revisada desde un canal confiable |
| `SMAF_DEPLOY_PATH` | Ruta absoluta del clon, por ejemplo `/home/smaf/smaf-v2` |

Agregue la clave pública correspondiente a `~/.ssh/authorized_keys` del usuario de despliegue en
la VM. El workflow:

1. Descarga la revisión elegida (`git fetch` + `git checkout --detach`) y reconstruye la imagen
   con `docker compose build`, sin tocar los contenedores en ejecución.
2. Valida las migraciones en modo de prueba (`php artisan migrate --pretend`, que no escribe en
   la base de datos) antes de aplicar nada.
3. Sólo si lo anterior tuvo éxito, cambia los contenedores (`docker compose up -d`) y aplica las
   migraciones reales con `--force`.
4. Si cualquier paso falla después del checkout, revierte automáticamente a la revisión anterior
   y reconstruye/reinicia los contenedores con ese código conocido para dejar el sistema como
   estaba. El job termina en fallo y el error queda visible en el log de Actions y en la página
   de Actualizaciones.

No modifica `.env` ni los volúmenes de MySQL, Redis o almacenamiento. Si el entorno `production`
del repositorio tiene revisores obligatorios configurados en GitHub, el despliegue queda en pausa
hasta su aprobación antes de tocar la VM.

## Trazas SIP

La sección **Trazas SIP** (solo administradores de plataforma) muestra el estado de la recepción,
busca llamadas y dibuja su diagrama a partir de la señalización del PortaSIP (`/porta_var/psmsc/log/signaling-<IP>.log`). Los archivos
`.log_parser` de porta-billing-web **no** sirven: son logs de tareas internas de PortaBilling.

SMAF guarda los lotes comprimidos y en la base solo indexa las llamadas; los mensajes se leen del
archivo al abrir la traza. Todo se borra a las 24 horas (`SMAF_SIPLOG_RETENTION_HOURS`) y se dejan
de recibir lotes (HTTP 507) si quedan menos de `SMAF_SIPLOG_MIN_FREE_GB` GB libres.

El volumen puede ser de varios GB comprimidos por día: mídalo antes con `--stats` (ver abajo),
reserve disco para eso más el índice y vigile la cola `siplogs` (servicio `queue-siplogs`) los
primeros días.

Para que el índice no llene el disco, `compose.yaml` conserva el binlog de MySQL solo 1 día (el
valor por defecto es 30). Por tanto, el binlog no sirve para recuperar datos de hace más de 24 horas.
Aplicar el cambio recrea el contenedor `db`, con unos segundos de interrupción.

### Direcciones IP, países y bloqueo

- País por IP (tabla local, sin consultas externas). Descargue
  `https://download.db-ip.com/free/dbip-country-lite-AAAA-MM.csv.gz` (CC BY 4.0, atribución a DB-IP en
  la pantalla) y ejecute `php artisan smaf:import-ip-countries <archivo>`. Repetir de vez en cuando.
- Bloqueo automático: `SMAF_SIPLOG_AUTOBLOCK_FAILURES` (10) solicitudes sin autorización en
  `SMAF_SIPLOG_AUTOBLOCK_MINUTES` (60) bloquean la IP `SMAF_SIPLOG_AUTOBLOCK_HOURS` (24) horas.
  Cuentan los rechazos `invalid_account` y `wrong_passwd` y las llamadas que nunca respondieron al
  reto de autenticación; el primer 401 no cuenta. Nunca a cuentas de clientes, IP con alguna
  autorización correcta ni redes de `SMAF_SIPLOG_ALLOWLIST`.
- Reincidencia: el primer bloqueo automático dura 24 h, el segundo 7 días y el tercero es
  permanente. Los bloqueos deshechos a mano no cuentan.
- Las IP de las conexiones de vendors de PortaOne (`smaf:sync-sip-vendor-ips`, cada hora) nunca se
  bloquean.
- Se bloquean también las IP desconocidas que intentan cuentas existentes con credenciales malas.
- Los avisos van al chat de administración y, además, al chat de Telegram de cada cliente de SMAF
  (con su bot propio si lo tiene) cuando afectan cuentas de su entorno; cada uno ve solo las suyas.
- Cada bloqueo automático se avisa por Telegram al chat de administración y suma al contador del menú
  **Trazas SIP** (últimas 24 horas). Las IP válidas (con autorizaciones correctas) que fallan contra
  cuentas existentes no se bloquean: se avisan (`SMAF_SIPLOG_NOTIFY_FAILURES`, como mucho cada 6 horas).
- A mano se puede bloquear cualquier IP ajena con rechazos, incluida la de un cliente (posible
  intrusión); la pantalla pide confirmarlo.
- Los bloqueos solo se aplican si el PortaSIP ejecuta `scripts/portasip-blocklist.py` como root con
  el token `SMAF_BLOCKLIST_TOKEN`. Pruebe antes con `--dry-run`; `--remove` quita regla y conjunto. Usa `ipset` e `iptables` (no `firewalld`):

```cron
* * * * * PYTHONIOENCODING=utf-8 python3 /root/portasip-blocklist.py --url https://smaf.rhitcr.com --token-file /root/.smaf-blocklist-token
```

El contorno del mapa (`resources/js/data/world.json`) deriva de `world-atlas` (Natural Earth).

### En SMAF

1. En `.env`, defina `SMAF_SIPLOG_TOKEN` (por ejemplo, con `openssl rand -hex 32`).
2. Despliegue y compruebe que el servicio `queue-siplogs` está arriba.
3. El Nginx que termina TLS debe permitir `client_max_body_size 210m;`.

### En el PortaSIP

`scripts/portasip-siplog-shipper.py` funciona con el Python 3.4 del servidor, sin dependencias y
con un usuario sin privilegios. Solo lee los logs, oculta las cabeceras `Authorization` antes de
enviar y empieza desde el final (no envía el histórico). Medir sin enviar nada:

```bash
python3 portasip-siplog-shipper.py --stats 20
```

Para el envío, guarde el token en `~/.smaf-token` (permisos `600`) y añada al crontab del usuario:

```cron
* * * * * nice -n 19 python3 $HOME/portasip-siplog-shipper.py --url https://smaf.rhitcr.com --token-file $HOME/.smaf-token
```

## Migración limitada de prefijos

`smaf:import-legacy-prefixes` lee un volcado MySQL **en streaming** y sólo interpreta los
`INSERT` de las tablas heredadas `prefijos` y `destinos_conf`. No ejecuta el SQL, no se conecta
a la base de datos anterior y no importa llamadas, usuarios, credenciales ni secretos. El comando
no muestra valores del volcado.

Requisitos:

- SMAF 2 debe estar desplegado y migrado (`docker compose ps` debe mostrar `app` y `db` sanos).
- Debe conocer el ID del usuario destino de SMAF 2 y el `usuario_id` del sistema heredado.
- Se necesita espacio disponible para el volcado dentro del volumen `app-storage`; el archivo de
  2.1 GB no se carga completo en memoria.
- Transfiera el volcado a la VM **sólo** si va a ejecutar esta importación. No lo añada al repositorio,
  a una imagen Docker, ni a copias de seguridad de código.

En la VM, desde el directorio de `smaf-v2`, copie el archivo al contenedor. Reemplace
`/ruta/segura/rhitcr_smaf.sql` por la ruta local temporal que recibió mediante una transferencia
segura:

```bash
docker compose exec app mkdir -p /var/www/html/storage/app/legacy-import
docker compose cp /ruta/segura/rhitcr_smaf.sql app:/var/www/html/storage/app/legacy-import/rhitcr_smaf.sql
```

Primero ejecute la simulación (no escribe nada). `--user` es el usuario actual de SMAF 2;
`--legacy-user` limita las filas de configuración al usuario heredado indicado. Si se omite
`--legacy-user`, se usa el mismo número de `--user`.

```bash
docker compose exec app php artisan smaf:import-legacy-prefixes \
  /var/www/html/storage/app/legacy-import/rhitcr_smaf.sql \
  --user=42 --legacy-user=7
```

Revise únicamente el resumen de conteos. Para persistir exactamente la misma importación, repita
el comando con `--apply`:

```bash
docker compose exec app php artisan smaf:import-legacy-prefixes \
  /var/www/html/storage/app/legacy-import/rhitcr_smaf.sql \
  --user=42 --legacy-user=7 --apply
```

Las reglas se identifican por usuario destino, alcance `prefix` y prefijo, por lo que repetir
`--apply` no crea duplicados. Las filas de `destinos_conf` tienen prioridad sobre los valores de
catálogo de `prefijos`. Las acciones heredadas `N`, `B`, `I` se convierten respectivamente en
`notify`, `block`, `ignore`; sólo el estado heredado activo (`A`) queda habilitado. Prefijos o
límites inválidos se omiten de forma conservadora. Cuando se usa `--apply`, las escrituras se
confirman como una sola transacción o se revierten por completo.

Después de comprobar el resultado, elimine el archivo de la VM y del volumen del contenedor:

```bash
docker compose exec app rm -f /var/www/html/storage/app/legacy-import/rhitcr_smaf.sql
```

## Migración de clientes y subusuarios

`smaf:import-legacy-clients` importa cada fila de `usuarios` como un cliente y cada fila de
`sub_usuarios` como una cuenta de ese cliente. La partición, el usuario API y la clave API quedan
asociados al cliente; las claves API se cifran al guardarse y las contraseñas de subusuarios se
convierten a hashes. El comando no imprime secretos.

Los usuarios importados inician sesión con su campo legado `usuario` y contraseña. Se permiten
correos repetidos en clientes distintos. Los nombres de usuario deben ser únicos en SMAF 2; ante un
conflicto, la importación se detiene y revierte completamente.

Copie el volcado de forma temporal como en la sección anterior y ejecútelo primero sin `--apply`:

```bash
docker compose exec app php artisan smaf:import-legacy-clients \
  /var/www/html/storage/app/legacy-import/rhitcr_smaf.sql
```

Después de revisar el resumen de conteos, aplique la importación:

```bash
docker compose exec app php artisan smaf:import-legacy-clients \
  /var/www/html/storage/app/legacy-import/rhitcr_smaf.sql --apply
```
