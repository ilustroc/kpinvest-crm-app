# Activación de captura CDC en producción

La evidencia aportada de Hostinger corresponde a `u480021566_prueba`, PHP 8.3.37, Laravel 10.50.0 y MariaDB 11.8.9. Allí se verificaron los nueve triggers, cambios de asignación, ACK por revisión, `SET NULL` y rollback. Este procedimiento activa el conjunto v1 en `u480021566_kpinvest_bd`. Python V2.1, su temporizador, el túnel y el refresco de reportes conservan su configuración y su responsabilidad. La cola crecerá mientras no exista un consumidor autorizado para confirmar revisiones.

## Preparación del paquete

Usar la rama `feature/crm-sync-cdc-v3`. El commit de código probado es `fa3a037a18b7954e34ac8d216a51d137bc305893`. El paquete selectivo permite instalar sobre el checkout de Hostinger y conservar sus adaptaciones locales. Incluye únicamente los tres archivos PHP de CDC.

En PowerShell local, sustituir el alias por el acceso SSH de producción ya verificado. Guardar la ruta privada que devuelve `mktemp` y comparar el SHA-256 en ambos extremos.

```powershell
$cdcCommit = 'fa3a037a18b7954e34ac8d216a51d137bc305893'
$cdcSsh = '<alias SSH de Hostinger producción>'
$cdcBundle = Join-Path ([System.IO.Path]::GetTempPath()) "kp-crm-cdc-$cdcCommit.tar"
git archive --format=tar --output="$cdcBundle" $cdcCommit app/Console/Commands/ManageAssignmentCapture.php app/Services/Cdc/AssignmentCapture.php app/Services/Cdc/AssignmentCaptureSchema.php
if ($LASTEXITCODE -ne 0) { throw 'No se pudo construir el paquete CDC.' }
Get-FileHash -Algorithm SHA256 -LiteralPath $cdcBundle
$cdcRemote = ssh $cdcSsh 'umask 077; mktemp -d /home/u480021566/private/crm-cdc.XXXXXXXX'
if ($LASTEXITCODE -ne 0 -or $cdcRemote -notmatch '^/home/u480021566/private/crm-cdc\.[A-Za-z0-9]+$') { throw 'Ruta remota inválida.' }
scp "$cdcBundle" "${cdcSsh}:${cdcRemote}/release.tar"
if ($LASTEXITCODE -ne 0) { throw 'No se pudo copiar el paquete CDC.' }
ssh $cdcSsh "sha256sum '${cdcRemote}/release.tar'"
```

## Ventana y respaldo

1. Confirmar el directorio efectivo de producción. El script operativo del repositorio usa `/home/u480021566/domains/impulse-go.com/public_html/plataforma-crm`. Verificar PHP CLI 8.3, el entorno Laravel y el host de la base. La base que debe devolver `SELECT DATABASE()` es exactamente `u480021566_kpinvest_bd`.
2. Preparar una cuenta instaladora estable. Comprobar `SHOW GRANTS`, visibilidad de definiciones en `information_schema`, permisos `CREATE`, `TRIGGER`, `CREATE ROUTINE` y DML sobre las dos tablas de control. El `DEFINER` debe seguir disponible con permisos para leer las claves y marcar pendientes desde los triggers y ejecutar el ACK. Cuando Hostinger limite privilegios por binlog o no permita ver definiciones, resolverlo con el proveedor antes de instalar. El comando también puede ejecutarse con credenciales CLI autorizadas diferentes a las de la web, verificando la configuración efectiva si existe caché de Laravel.
3. Acordar una ventana. Poner Laravel en mantenimiento, pausar importaciones, tareas, scripts, sesiones con escritura SQL y cualquier otro escritor; esperar que terminen las transacciones abiertas. El lock del instalador serializa comandos CDC, pero no pausa sesiones externas. Python sigue como sincronizador y lee del origen. Coordinar el DDL entre dos lecturas de Python para evitar esperas por metadata locks.
4. Obtener un backup privado verificable de la base y de los archivos que se van a sustituir. Tener disponible una restauración comprobada en un entorno aislado. Las credenciales del cliente MariaDB deben estar en un archivo protegido (modo `0600`) fuera del webroot. Si `mariadb-dump` no tiene acceso a rutinas/eventos, usar un respaldo completo de Hostinger verificado antes de continuar.

Comandos en Hostinger, únicamente durante la ventana aprobada. Sustituir las dos rutas de entrada por las verificadas en esa sesión:

```bash
set -eu
umask 077
APP=/home/u480021566/domains/impulse-go.com/public_html/plataforma-crm
WORK=/home/u480021566/private/crm-cdc.REEMPLAZAR
DB_CNF=/home/u480021566/private/produccion-cliente.cnf
DB_NAME=u480021566_kpinvest_bd
cd "$APP"
php -v
php artisan --version
tar -tf "$WORK/release.tar"
sha256sum "$WORK/release.tar"
mariadb --defaults-extra-file="$DB_CNF" "$DB_NAME" \
  -e 'SELECT DATABASE(), VERSION(), CURRENT_USER(); SHOW GRANTS;'
php artisan down --retry=60
# Pausar el resto de escritores y verificar que ya no hay transacciones abiertas.
mariadb-dump --defaults-extra-file="$DB_CNF" --single-transaction --quick \
  --routines --triggers --events --hex-blob --databases "$DB_NAME" > "$WORK/produccion.sql"
test -s "$WORK/produccion.sql"
sha256sum "$WORK/produccion.sql" > "$WORK/produccion.sql.sha256"
sha256sum -c "$WORK/produccion.sql.sha256"
```

## Despliegue e instalación

Con escritores detenidos y el respaldo listo, extraer el paquete en el espacio privado y revisar diferencias con cualquier archivo CDC preexistente, especialmente definiciones de triggers, antes de ejecutar la copia.

```bash
mkdir -p "$WORK/release" "$WORK/previous"
tar -xf "$WORK/release.tar" -C "$WORK/release"
for file in app/Console/Commands/ManageAssignmentCapture.php \
  app/Services/Cdc/AssignmentCapture.php app/Services/Cdc/AssignmentCaptureSchema.php
do
  if [ -f "$APP/$file" ]; then
    install -D -m 0600 "$APP/$file" "$WORK/previous/$file"
  fi
  install -D -m 0644 "$WORK/release/$file" "$APP/$file"
done
cd "$APP"
php artisan help crm:cdc
# status puede devolver 1 antes de instalar: inspeccionar el JSON y schema_error.
php artisan crm:cdc status || test "$?" -eq 1
```

Verificar que `database` sea `u480021566_kpinvest_bd`, `drift` sea `[]` y `schema_error` sea `null`. En una base nueva habrá objetos `missing`. El diagnóstico revisa motores InnoDB, columnas de las proyecciones, claves primarias, índices CDC y las cuatro FK `ON DELETE SET NULL`. Si ya existe cola, registrar su tamaño antes del cambio.

```bash
php artisan crm:cdc install \
  --confirm-database=u480021566_kpinvest_bd --confirm-production=install
php artisan crm:cdc status
mariadb --defaults-extra-file="$DB_CNF" "$DB_NAME" \
  -e 'SELECT epoch, capture_active FROM crm_sync_state WHERE id = 1; SELECT COUNT(*) AS pendientes FROM crm_sync_dirty;'
```

Esperar `ready: true`, nueve triggers, `missing: []`, `drift: []`, `schema_error: null` y `capture_active = 1`. Una instalación nueva debe mostrar cero pendientes mientras estén pausados los escritores. Al reparar o reactivar, conserva los pendientes previos. La instalación registra únicamente la época, crea los objetos CDC y deja que los cambios posteriores alimenten la cola. No hay migración ni backfill, y el snapshot futuro será una etapa aparte.

Reanudar el tráfico con `php artisan up` y reponer los demás escritores pausados cuando los controles pasen. Observar una operación legítima posterior y verificar que aparezca su clave en la cola. Verificar el siguiente ciclo normal de Python V2.1 y el refresco de reportes en el VPS. En esta fase se observa la cola sin llamar al ACK. El consumidor Rust permanece pendiente de validación.

## Fallo parcial y rollback

Si falla el DDL, mantener la ventana y guardar el error. Ejecutar `php artisan crm:cdc status` y revisar objetos faltantes, definiciones distintas, permisos y locks. MariaDB confirma el DDL por sentencia. Tras corregir la causa, repetir `install` con las dos confirmaciones para completar los objetos faltantes. El procedimiento conserva la cola, y una reparación o reactivación rota la época. Si hay drift, revisar la definición y el `DEFINER` con el DBA antes de reemplazar un objeto identificado. No borrar la cola para desbloquear la instalación.

Para revertir, volver a pausar todos los escritores y ejecutar en el mismo directorio de producción:

```bash
php artisan crm:cdc disable \
  --confirm-database=u480021566_kpinvest_bd --confirm-production=disable
php artisan crm:cdc status || test "$?" -eq 1
mariadb --defaults-extra-file="$DB_CNF" "$DB_NAME" \
  -e 'SELECT epoch, capture_active FROM crm_sync_state WHERE id = 1; SELECT COUNT(*) AS pendientes FROM crm_sync_dirty;'
```

Verificar `ready: false`, cero triggers CDC instalados y `capture_active = 0` si existe el estado. Conservar `crm_sync_dirty`, `crm_sync_state` y `crm_sync_ack_v1` para diagnóstico. Si las tablas de control nunca se crearon en el intento fallido, verificar su ausencia en `information_schema` en lugar de consultarlas directamente. El rollback habitual desactiva la captura sin restaurar el dump. Restaurar tablas de negocio desde una copia podría perder cambios legítimos posteriores y pertenece a un procedimiento de recuperación separado. Reabrir el CRM cuando se haya verificado la retirada de los triggers.

## Consultas de monitoreo

Desde una sesión autorizada en `u480021566_kpinvest_bd`. Usar el conteo exacto con frecuencia moderada porque el conteo recorre un índice de la cola. La antigüedad se refiere a la revisión más antigua pendiente, y una modificación posterior puede renovar su fecha. Durante la coexistencia con Python, una cola creciente es esperada. Registrar su crecimiento y espacio para planificar la retención y la futura reconciliación.

```sql
SELECT COUNT(*) AS pendientes FROM crm_sync_dirty;
SELECT fecha_utc AS revision_mas_antigua,
       TIMESTAMPDIFF(SECOND, fecha_utc, UTC_TIMESTAMP(6)) AS antiguedad_segundos
FROM crm_sync_dirty FORCE INDEX (crm_sync_poll)
ORDER BY fecha_utc, tabla, fila_id LIMIT 1;
SELECT tabla, COUNT(*) AS pendientes, MIN(fecha_utc) AS revision_mas_antigua
FROM crm_sync_dirty GROUP BY tabla;
SELECT DATA_LENGTH, INDEX_LENGTH FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'crm_sync_dirty';

-- Esperas de filas. Requiere PROCESS; usar una cuenta operativa autorizada.
SELECT l.lock_table, l.lock_index, waiting.trx_mysql_thread_id AS espera,
       blocker.trx_mysql_thread_id AS bloquea, waiting.trx_wait_started
FROM information_schema.INNODB_LOCK_WAITS w
JOIN information_schema.INNODB_LOCKS l ON l.lock_id = w.requested_lock_id
JOIN information_schema.INNODB_TRX waiting ON waiting.trx_id = w.requesting_trx_id
JOIN information_schema.INNODB_TRX blocker ON blocker.trx_id = w.blocking_trx_id
WHERE l.lock_table LIKE CONCAT('%', DATABASE(), '%');

-- Esperas de metadatos, si la instrumentación ya está disponible.
SELECT OBJECT_TYPE, OBJECT_NAME, LOCK_TYPE, LOCK_STATUS, OWNER_THREAD_ID
FROM performance_schema.metadata_locks
WHERE OBJECT_SCHEMA = DATABASE() AND LOCK_STATUS = 'PENDING';
SHOW GLOBAL STATUS LIKE 'Innodb_row_lock%';
SHOW GLOBAL STATUS LIKE 'Innodb_deadlocks';
```

Si el proveedor limita estas vistas, pedir diagnóstico al DBA y usar `information_schema.PROCESSLIST` con las sesiones visibles. Los contadores globales sirven para comparar tendencias del servidor, no para atribuir cada espera a CDC. Revisar los errores SQLSTATE, timeouts, deadlocks y problemas de `DEFINER` en el canal normal de Laravel y en el registro MariaDB/Hostinger. Si Laravel usa archivos, una búsqueda operativa privada es:

```bash
grep -Ein 'crm_sync_|SQLSTATE.*(1205|1213|1449)' storage/logs/laravel*.log
```

Referencias operativas de MariaDB. [INNODB_LOCK_WAITS](https://mariadb.com/docs/server/reference/system-tables/information-schema/information-schema-tables/information-schema-innodb-tables/innodb_lock_waits-table) · [metadata_locks](https://mariadb.com/docs/server/reference/system-tables/performance-schema/performance-schema-tables/metadata_locks-table)

## Pruebas de esta etapa

En MariaDB 11.8.9 desechable pasaron 12 pruebas CDC con 116 aserciones y se ejecutaron las consultas de monitoreo anteriores. La prueba de nombre productivo requiere `CRM_CDC_TEST_PRODUCTION_SCHEMA=1` y dos esquemas recién migrados en el servidor sintético indicado por `CRM_CDC_TEST_HOST`: `kp_crm_cdc_testing` y `u480021566_kpinvest_bd`. Crear la tabla de marca solo en el esquema sintético de nombre productivo con `CREATE TABLE crm_cdc_isolated_fixture (id INT PRIMARY KEY)`. Ejecutar `php artisan test tests/Feature/AssignmentCaptureTest.php` con las credenciales del contenedor desechable. En un ambiente sin el opt-in se omite esa prueba. Las protecciones se probaron con confirmaciones faltantes, incorrectas y válidas, instalación sin pendientes históricos, diagnóstico de solo lectura y desactivación con pendientes preservados.
