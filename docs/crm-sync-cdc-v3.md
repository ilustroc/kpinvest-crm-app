# KP INVEST CRM — Piloto CDC de asignaciones

La operación en `u480021566_kpinvest_bd` tiene un procedimiento específico con doble confirmación de DDL. [Activación en producción](crm-sync-cdc-produccion.md)

## Diagnóstico y alcance

Base de código revisada: `7c295f3`, rama `codex/cna-formato-monetario`, sin cambios pendientes al iniciar. No se encontró otra rama CDC o sync en las referencias locales ni en la consulta de ramas de origen. El sincronizador del VPS y los procedimientos de reportes no forman parte de este checkout.

| Ruta auditada | Hallazgo |
| --- | --- |
| `ClienteAssignmentService` / `AsignarCliente` | Solicitud, aprobación y rechazo usan Eloquent y transacciones; el modelo impide borrado físico y restringe ediciones de aprobadas. SQL directo no atraviesa esos eventos. |
| `AsignacionImport` | Vista previa de solo lectura, importación transaccional con Query Builder en grupos de 500; inserta historial lineal. No dispara Observers. |
| `DataReconciliationService` | Inserciones y actualizaciones directas en `clientes_cuentas` dentro de la transacción del archivo. |
| `PagosImport`, servicios de Promesas, usuarios | La importación de pagos escribe por modelo y `ClientePaymentService` borra por conjunto dentro de una transacción. Promesas mezcla Eloquent e inserciones por lote de cuotas y operaciones. Administración actualiza campos y roles directamente en usuarios. |
| `CcdCliente`, migraciones y comandos | CCD sin timestamps Eloquent. Hay cascadas y `SET NULL` fuera del piloto, entre ellas promesa a cuotas/operaciones y CCD a tabla puente. No se halló `TRUNCATE` en el código PHP revisado; no excluye scripts externos o mantenimiento SQL. |
| Migración `2026_11_04_000005` | Cuatro FK `ON DELETE SET NULL` indexadas: cuenta, solicitante, asesor destino y aprobador. El esquema histórico podría diferir; el comando comprueba las reglas antes de instalar. |

Se capturan `asignar_clientes`, `clientes_cuentas` y `users` para cerrar las cuatro dependencias. Solo se replican las proyecciones enumeradas en este contrato. Las otras 13 tablas (pagos, lotes, promesas, cuotas, operaciones, bloqueos, CNA, catálogos y asociaciones CCD, runs CCD, notifications y migrations) siguen fuera del piloto. Para incorporarlas después se debe aprobar la proyección, la PK y las acciones referenciales de cada tabla. La cola y el ACK admiten otros nombres de tabla sin cambiar el formato del contrato.

## Captura y consistencia

- `crm_sync_dirty` es InnoDB. La PK es `(tabla, fila_id)`, y cada escritura capturada genera un `UUID()` nuevo. La fecha UTC con microsegundos sirve para ordenar y medir, no para fijar un cursor. La fila contiene solo metadatos.
- Los triggers son `AFTER INSERT`, `AFTER UPDATE` y `BEFORE DELETE`. Un cambio de PK marca ambos identificadores. Las actualizaciones que no modifican la proyección se omiten; incluso un cambio solo de mayúsculas se detecta. Un cambio de contraseña no modifica la proyección de usuarios.
- En borrados de usuarios o cuentas, el trigger del padre localiza por las cuatro FK las asignaciones que perderán sus referencias. Lee y bloquea esas filas antes de que MariaDB ejecute `SET NULL`. La modificación del padre y las marcas del hijo comparten commit o rollback. Reintentar la transacción completa ante interbloqueos según el mecanismo del escritor.
- La cola consolida estado final. Un borrado seguido de una reinserción se interpreta según la fila actual. Para clasificar INSERT/UPDATE/DELETE se compara la existencia y la proyección en origen y destino. Es un feed de convergencia, no un historial de todos los pasos ni una reproducción de las fronteras de transacciones del origen.
- `crm_sync_state` expone `epoch` y `capture_active` para controlar continuidad. Una reparación que crea objetos faltantes o una reactivación rota la época, conserva pendientes y requiere reconciliación completa antes de retomar ACK. Un `install` sobre una instalación intacta mantiene la época.
- MariaDB no ejecuta triggers de hijos por acciones referenciales y `TRUNCATE` no equivale a recorrer un DELETE con triggers. Tampoco se capturan DDL, intercambio de tablas ni restauraciones externas. No hacer estas operaciones mientras el lector considere válida la época. Mantener una reconciliación periódica independiente aunque el CDC funcione. [Limitaciones de triggers de MariaDB](https://mariadb.com/docs/server/server-usage/triggers-events/triggers/trigger-limitations), [TRUNCATE TABLE de MariaDB](https://mariadb.com/docs/server/reference/sql-statements/table-statements/truncate-table)

## Contrato SQL v1 para Rust

### Lectura

Ejecutar un único consumidor activo por origen. El futuro servicio del VPS debe excluir ejecuciones solapadas (incluidas las manuales) y evitar que Python escriba sobre la misma proyección que Rust. Durante validación, usar tablas sombra de destino independientes. La proyección reducida de cuentas y usuarios no reemplaza sus tablas completas en la réplica existente.

En la misma sesión del origen iniciar un snapshot corto y leer la época, las claves y las proyecciones bajo la misma vista consistente:

```sql
SET SESSION time_zone = '+00:00';
SET TRANSACTION ISOLATION LEVEL REPEATABLE READ;
START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY;
SELECT epoch, capture_active FROM crm_sync_state WHERE id = 1;
SELECT tabla, fila_id, revision, fecha_utc
FROM crm_sync_dirty FORCE INDEX (crm_sync_poll)
ORDER BY fecha_utc, tabla, fila_id
LIMIT 500;

-- Agrupar IDs por tabla. Los IN usan parámetros, uno por ID.
SELECT id, numdoc, operacion, cliente_cuenta_id, name, solicitante_user_id,
       asesor_destino_user_id, fecha_solicitud, motivo, estado, aprobado_por_user_id,
       fecha_aprobacion, observacion_resolucion, origen, created_at, updated_at
FROM asignar_clientes WHERE id IN (?);
SELECT id, numdoc, cuenta, nombre, operacion, entidad, producto, cosecha
FROM clientes_cuentas WHERE id IN (?);
SELECT id, name, role, active FROM users WHERE id IN (?);
COMMIT;
```

- Interrumpir si falta el estado, `capture_active <> 1` o la época difiere del snapshot/reconciliación validado en el VPS. Usar nombres estáticos de tabla y rechazar claves de tablas no reconocidas. La disponibilidad de los triggers debe verificarse con `crm:cdc status` al instalar, tras mantenimiento y en el control operativo.
- Si una clave pendiente no aparece en su consulta de origen **exitosa**, es una baja; un timeout o error de lectura no significa ausencia. Conservar `fila_id` como `u64`, y `numdoc`, `operacion`, `cuenta` como cadenas, incluidos ceros iniciales. Las fechas `DATETIME` del negocio conservan su semántica original; no asumir que son UTC como `fecha_utc` del feed.
- No usar OFFSET ni descartar filas mediante `MAX(id)`, `fecha_utc` o revisiones anteriores. El siguiente lote vuelve a leer los primeros pendientes. Si un lote falla persistentemente, alertar y resolver; nunca avanzar fingiendo confirmación.
- En el entorno local, con cerca de 1,000 entradas, el optimizador elegía ordenar toda la cola sin el `FORCE INDEX`. Con la consulta del contrato, `EXPLAIN` eligió `crm_sync_poll`, estimó 500 filas y evitó `filesort`.

### Aplicación y confirmación

1. En el VPS, comenzar una transacción InnoDB que incluya la réplica piloto y `kp_control`. Leer el estado anterior por PK, comparar con la proyección del origen y aplicar un upsert o un delete. Si la proyección coincide exactamente, no escribir ni registrar otra diferencia.
2. Por cada diferencia real, insertar en `kp_control.crm_sync_cambios` el `run_id`, `tabla`, `fila_id`, acción, alcance anterior/nuevo restringido a claves del reporte (p. ej. documento/operación, cuenta o asesor según corresponda) y hora UTC. No usar la tabla de control para copiar filas completas. Los IDs permanecen como cadenas en JSON si sus consumidores no manejan enteros de 64 bits.
3. Confirmar el commit de destino. Si falla o se desconoce el resultado, resolver mediante replay idempotente comparando el estado en destino. Sin commit confirmado, no enviar confirmaciones de origen. Si el destino se confirmó y se perdió el ACK, el replay no genera otra fila de cambios cuando el estado coincide.
4. Solo tras el commit de destino, llamar en origen, en autocommit, por cada clave procesada:

```sql
CALL crm_sync_ack_v1(?, ?, ?, ?);
-- epoch, tabla, fila_id, revision; consumir todos los result sets del CALL.
```

`confirmed = 1` retira exactamente esa revisión. `0` indica intento repetido, revisión cambiada o época inactiva/distinta. Volver a leer si sigue pendiente. Nunca enviar un ACK con una revisión leída después de aplicar otra versión. El procedimiento usa SQL estático y ejecuta únicamente el DELETE condicional de la cola.

El piloto en sombra debe usar tablas de proyección sin FK físicas, con control de integridad al drenar la cola, pues un lote limitado puede separar padres e hijos. Una réplica física con FK exige resolver padres desde el mismo snapshot antes de aplicar hijos, y diferir borrados de padres hasta resolver hijos afectados. No activar el escritor sobre esas tablas existentes hasta que el consumidor implemente ese orden, maneje referencias indirectas y demuestre paridad. Los reportes deben beber solo del pipeline vigente hasta aprobar la promoción. El piloto no altera systemd, Python ni `kp-refresh-reportes`.

### Permisos mínimos

Usar una cuenta separada sin roles heredados ni privilegios globales, con acceso limitado al túnel y restringido al host autenticado que corresponda. El DBA reemplaza `lector_cdc` y `HOST_TUNEL` por la cuenta/host previamente provisionados. Ejecutar solo en pruebas:

```sql
GRANT SELECT ON u480021566_prueba.crm_sync_dirty TO 'lector_cdc'@'HOST_TUNEL';
GRANT SELECT ON u480021566_prueba.crm_sync_state TO 'lector_cdc'@'HOST_TUNEL';
GRANT SELECT (id, numdoc, operacion, cliente_cuenta_id, name, solicitante_user_id,
    asesor_destino_user_id, fecha_solicitud, motivo, estado, aprobado_por_user_id,
    fecha_aprobacion, observacion_resolucion, origen, created_at, updated_at)
  ON u480021566_prueba.asignar_clientes TO 'lector_cdc'@'HOST_TUNEL';
GRANT SELECT (id, numdoc, cuenta, nombre, operacion, entidad, producto, cosecha)
  ON u480021566_prueba.clientes_cuentas TO 'lector_cdc'@'HOST_TUNEL';
GRANT SELECT (id, name, role, active)
  ON u480021566_prueba.users TO 'lector_cdc'@'HOST_TUNEL';
GRANT EXECUTE ON PROCEDURE u480021566_prueba.crm_sync_ack_v1 TO 'lector_cdc'@'HOST_TUNEL';
```

Validar con `SHOW GRANTS` como DBA. Probar rechazo de `SELECT password FROM users` y de DML directo. No conceder `DELETE` directo sobre pendientes: omitiría la API condicional. La cuenta instaladora debe permanecer válida como DEFINER de rutina y triggers, con los permisos de ejecución necesarios. El usuario de aplicación o consumidor no necesita DDL ni `TRIGGER`.

## Instalación y recuperación en Hostinger de pruebas

1. Autorizar una ventana de pruebas y apuntar la configuración CLI a `u480021566_prueba`. Comprobar `SELECT DATABASE(), VERSION()`, privilegios para `CREATE TABLE`, `TRIGGER`, `CREATE ROUTINE` y visibilidad del esquema/definiciones. Usar una cuenta instaladora/definer separada si el usuario de aplicación carece de privilegios. No cambiar configuración global.
2. Pausar temporalmente **todos** los escritores (web, importaciones, scripts y SQL) y cualquier consumidor CDC. Un advisory lock serializa administradores, pero no detiene escritores. El DDL hace commits implícitos y los nueve triggers solo son íntegros al instalarse juntos.
3. En el checkout autorizado de pruebas:

```bash
php artisan crm:cdc status
php artisan crm:cdc install --confirm-database=u480021566_prueba
php artisan crm:cdc status
```

Antes de instalar, `status` devolverá código distinto de cero si falta algún objeto. Después, esperar `ready: true`, nueve triggers y una época. Si falla a mitad, mantener detenidos los consumidores, guardar el error y consultar `status`. Corregir privilegios y repetir `install` con escrituras pausadas; se crean únicamente objetos faltantes. Las definiciones distintas requieren revisión DBA y retirada selectiva de los objetos conflictivos antes de repetir. Los pendientes se conservan. Si no se puede completar, desactivar el conjunto parcial con el procedimiento de rollback.

4. Conceder acceso mínimo después de verificar la instalación. Reanudar escritores con la captura activa. Mantener el sincronizador Python operativo. Cuando exista el consumidor Rust, inicializar su sombra siguiendo el procedimiento de snapshot antes de permitir ACK.
5. Medir con carga sintética y revisar `EXPLAIN` de la consulta de pendientes y las búsquedas por FK. Vigilar tamaño/antigüedad de la cola, errores de triggers, bloqueos, problemas de DEFINER y duración del importador. Un trigger defectuoso puede impedir una escritura y causar rollback. Si solo se quiere evaluar captura, basta con leer pendientes y desactivar después de la prueba.

### Snapshot inicial, reconciliación y rollback

- Instalar los triggers **antes** del snapshot. Con el consumidor pausado, abrir una transacción de solo lectura `REPEATABLE READ` con snapshot consistente en origen. Exportar las tres proyecciones y la época de esa misma sesión por lotes de PK, sin abrir otro snapshot por página.
- Materializar la sombra en el VPS y validar recuentos y contenido, incluyendo bajas respecto al estado previo. Publicar el baseline y la época juntos tras una carga completa. Mantener todas las claves pendientes durante el snapshot, la carga y la validación. Cambios confirmados después de la vista del snapshot seguirán en la cola; reproducir los pendientes con el contrato anterior al finalizar.
- Mantener auditorías de paridad y reconciliación completa periódicas. Si se detecta un hueco o va a ejecutarse mantenimiento no capturable, pausar y desactivar CDC, hacer la operación, instalar de nuevo bajo ventana y crear un nuevo baseline antes de confirmar. También revalidar tras cambios de esquema o restaurar copias de origen/destino.
- Para rollback, pausar consumidores y escritores; ejecutar `php artisan crm:cdc disable --confirm-database=u480021566_prueba` y verificar que `crm:cdc status` indique cero triggers instalados e inactivo. Se conserva la cola y el procedimiento queda bloqueado por `capture_active=0`. Si se retira el piloto permanentemente, revocar acceso del consumidor y archivar los metadatos antes de que el DBA retire las dos tablas y la rutina. Reanudar el flujo existente. No hay migraciones de tablas transaccionales que revertir.

Si Hostinger no concede `TRIGGER`, este piloto no puede garantizar la captura de SQL externo. Una implementación alternativa en Laravel debe compartir un escritor de outbox invocado **dentro** de la transacción de cada servicio, lote de `AsignacionImport`, `DataReconciliationService`, escritura de usuarios y borrado de padre. Antes del borrado, el servicio debe descubrir y bloquear hijos para marcar cambios por FK. Prohibir o canalizar DML externo por una interfaz controlada. Detectar desviaciones mediante reconciliación de hashes y claves mientras no haya binlog/auditoría administrada. Si faltan permisos para conceder `EXECUTE` o limitar columnas, utilizar un rol de lectura acotado y una cuenta DBA separada para confirmar lotes condicionalmente; no habilitar ACK directo desde el VPS con una cuenta de escritura general.

## Validación local reproducible

Crear `kp_crm_cdc_testing` en un servidor MariaDB de pruebas desechable, sin copiar datos. Aplicar las migraciones normales con `DB_DATABASE=kp_crm_cdc_testing` y la conexión aislada. Ejecutar:

```bash
CRM_CDC_TEST_HOST=servidor-aislado CRM_CDC_TEST_USER=usuario-pruebas \
  php artisan test tests/Feature/AssignmentCaptureTest.php
```

Proporcionar `CRM_CDC_TEST_PASSWORD` por entorno, cuando corresponda. La cuenta del entorno desechable necesita crear y retirar una cuenta consumidora temporal para probar permisos. La suite se omite fuera de esta configuración explícita. Cubre servicios reales de solicitud, resolución y carga CSV, DML directo, ceros iniciales, rollback, FK, concurrencia en conexiones independientes, ACK obsoleto/repetido, snapshot y replay, recuperación parcial, bloqueo de producción y privilegios.

Resultados en Docker MariaDB 11.8.9 con datos sintéticos: **11 pruebas CDC, 84 aserciones**. Regresión de asignaciones, indicadores financieros y correo: **25 pruebas, 328 aserciones** en otra base aislada.

| Medición local | Sin CDC | Con CDC |
| --- | ---: | ---: |
| INSERT Query Builder, mediana de 5 × 1,000 filas | 13.37 ms | 21.56 ms |
| INSERT Query Builder, máximo de 5 × 1,000 filas | 20.19 ms | 25.31 ms |
| Importador CSV del CRM, mediana de 3 × 1,000 filas | 67.16 ms | 82.63 ms |

Cada iteración se revirtió al terminar. La medición CSV incluye parseo, validaciones e inserciones por lote, pero el rollback excluye el costo del commit de negocio. Las cifras no incluyen el túnel SSH ni la actualización de reportes. Quedan por probar privilegios y desempeño en Hostinger y el transporte/transacción de destino contra MySQL 8.0.46 cuando exista Rust.
