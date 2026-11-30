# CDC ACK batch v2: instalación aditiva del piloto

Contrato de referencia: Rust `f5d75923eeffbcd03ff6b61f7ff99ad2e32953a1`, archivos
[`crm_sync_ack_batch_v2.sql`](https://github.com/ilustroc/KP-CRM-Sync/blob/f5d75923eeffbcd03ff6b61f7ff99ad2e32953a1/sql/contracts/crm_sync_ack_batch_v2.sql)
y [`rust-opt-01.md`](https://github.com/ilustroc/KP-CRM-Sync/blob/f5d75923eeffbcd03ff6b61f7ff99ad2e32953a1/docs/rust-opt-01.md).
El recurso `resources/sql/cdc/crm_sync_ack_batch_v2.sql` copia el cuerpo de ese contrato;
solo añade el marcador del `DEFINER` explícito que se sustituye por la cuenta
obtenida de `CURRENT_USER()`.
PDO ejecuta el CREATE como una única instrucción, sin `DELIMITER`.

La instalación es **exclusiva para `u480021566_prueba`**. No llama a `crm:cdc install`,
no crea ni recrea triggers, no modifica `crm_sync_dirty`, `crm_sync_state`, el epoch,
`capture_active` ni el baseline. `crm_sync_ack_v1` conserva su definición y permisos.
Si la rutina v2 ya existe, compara cuerpo, `SQL SECURITY DEFINER` y definer. Una
definición distinta detiene la instalación y el rollback; requiere revisión humana.
El administrador usa el mismo `GET_LOCK` que `crm:cdc` y rechaza transacciones abiertas.

## Diagnóstico obligatorio previo

Configurar la conexión Laravel **solo** a la base piloto mediante credenciales
externas (`DB_HOST`, `DB_PORT`, `DB_DATABASE=u480021566_prueba`, `DB_USERNAME`,
`DB_PASSWORD` o el mecanismo de secretos existente). Verificar host y esquema
manualmente antes de ejecutar el comando. Usar un usuario no root cuya identidad
`CURRENT_USER()` sea el definer aprobado. Los comandos no han sido ejecutados en
Hostinger por este cambio:

```bash
php artisan crm:cdc-ack-v2 diagnose
```

El JSON informa versión, cuenta/definer, estado, compatibilidad y permisos faltantes.
En Hostinger deben verificarse directamente `CREATE ROUTINE`, `CREATE TEMPORARY TABLES`,
`SELECT` en state/dirty, `DELETE` en dirty **solo para el definer**, y `ALTER ROUTINE`
para rollback. `CURRENT_USER()` debe ser el definer autorizado; se usa un definer
explícito igual a esa cuenta para no necesitar `SET USER`. Si falta un permiso,
si el proveedor no permite `SQL SECURITY DEFINER`, o si la cuenta efectiva no es la
esperada, detener la instalación. La prueba local de MariaDB no demuestra permisos
de Hostinger. No usar un consumidor con `DELETE` directo.

Una prueba con cuenta limitada en MariaDB 11.8.9 verifica que el definer
explícito puede ser la cuenta autenticada sin `SET USER`. La
[documentación de CREATE PROCEDURE](https://mariadb.com/docs/server/server-usage/stored-routines/stored-procedures/create-procedure)
describe el permiso para asignar otro definer. La comprobación decisiva para
Hostinger sigue siendo `diagnose` con la cuenta real del piloto: el repositorio no
contiene evidencia de sus grants efectivos.

Después de revisar el diagnóstico y con acceso administrativo al esquema piloto:

```bash
php artisan crm:cdc-ack-v2 install --confirm-database=u480021566_prueba
php artisan crm:cdc-ack-v2 diagnose
```

La instalación repetida es una operación de lectura si la definición coincide.
El consumidor necesita `EXECUTE` sobre la rutina v2, además de los permisos de
lectura CDC ya aprobados. El responsable de base debe ejecutar el GRANT puntual:

```sql
GRANT EXECUTE ON PROCEDURE `u480021566_prueba`.`crm_sync_ack_batch_v2`
TO '<consumidor_autorizado>'@'<host_autorizado>';
```

El comando `diagnose` devuelve el GRANT de referencia, sin ejecutarlo. Verificar
`SHOW GRANTS` de la cuenta consumidora y probar `CALL` en el piloto antes de usar el
binario Rust optimizado. La rutina acepta 1..500 identidades por JSON; cada ID es
cadena decimal canónica. Devuelve `contract_version`, `idx`, `epoch`, `tabla`,
`fila_id`, `revision`, `status` y `current_revision`. Los estados son `confirmed`,
`superseded`, `already_absent` y `pending_epoch_check`.

## Rollback limitado

Pausar el uso del consumidor v2 y comprobar que no haya CALL activo. Con la misma
cuenta autorizada, verificar `ALTER ROUTINE` y ejecutar:

```bash
php artisan crm:cdc-ack-v2 rollback --confirm-database=u480021566_prueba
php artisan crm:cdc-ack-v2 diagnose
```

Solo se elimina `crm_sync_ack_batch_v2`. No se revierten ACK ya confirmados: las
filas eliminadas de dirty por una llamada previa siguen consumidas. El binario Rust
optimizado necesita v2 y fallará de forma cerrada tras este rollback; v1 sigue
disponible para consumidores anteriores. Los grants de EXECUTE sobre v2 deben
revisarse explícitamente con el administrador de base.

## Pruebas

`.github/workflows/cdc-ack-v2.yml` ejecuta pruebas PDO contra MariaDB 11.8.9
desechable. También puede reproducirse localmente con `CRM_ACK_V2_TEST_HOST`,
`CRM_ACK_V2_TEST_PORT`, `CRM_ACK_V2_TEST_USER` y `CRM_ACK_V2_TEST_PASSWORD` apuntando
a un contenedor propio. La prueba crea únicamente `kp_crm_cdc_testing`; nunca
usa el nombre de Hostinger. Cubre 1/100/500, matching de identidad, epoch inactivo,
peticiones inválidas, rollback por error SQL, convivencia v1, deriva, idempotencia,
preservación de dirty/state y cuenta consumidora sin DELETE.
