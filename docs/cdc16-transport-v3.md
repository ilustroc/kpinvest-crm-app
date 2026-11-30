# CDC-16 · Contrato de transporte v3

Este contrato define el origen Laravel/MariaDB y la interfaz para Antigravity. El manifiesto compartido fija las 194 columnas autorizadas, los tipos de ambos extremos, las PK y las 16 FK físicas. Sus tablas están en orden topológico de inserción. [Manifiesto v3](../resources/sql/cdc/manifest-v3.json)

Se cruzaron `KP_RUST16_Contrato.md`, `KP_ORIGEN_ESTRUCTURA.sql` y `KP_REPLICA_ESTRUCTURA.sql`; los hashes de ambos dumps coinciden con el contrato y constan en el manifiesto. El SHA-256 del Markdown de entrada es `d4663645b8e42f59b6e0d1493d2a79dbfb0014bc82d9abcdcc500b0f725920ac`. Las fixtures contienen el DDL derivado para las 16 tablas y filas sintéticas separadas. [Fixtures](../tests/Fixtures/Cdc16/)

El origen declara 10 SET NULL, 3 CASCADE y 3 RESTRICT/NO ACTION; ON UPDATE es RESTRICT/NO ACTION. El destino aprobado carece de FK y UNIQUE secundarios. Las referencias lógicas y polimórficas quedan fuera del grafo físico. La auditoría compara tipos, nulabilidad, collations, PK, InnoDB y grafo; en réplica exige la proyección exacta y detecta UNIQUE secundarios. Defaults, anchos de presentación y AUTO_INCREMENT difieren entre motores. La validez de filas históricas requiere reconciliación.

## Captura e identidad

Los 48 triggers v3 son aditivos: AFTER INSERT, AFTER UPDATE y BEFORE DELETE por tabla. UPDATE compara byte a byte con igualdad null-safe todas las columnas permitidas, incluida la PK, aunque `updated_at` conserve su valor. El padre marca hijos con lecturas de bloqueo antes de SET NULL/CASCADE y recurre por ramas CASCADE. RESTRICT lo ejecuta el motor y el error revierte las marcas de la sentencia. [Limitaciones de triggers de MariaDB](https://mariadb.com/docs/server/server-usage/triggers-events/triggers/trigger-limitations)

- `crm_sync_dirty_v3` guarda `tabla`, `tipo_clave`, `fila_id`, `revision` y `fecha_utc`. PK `(tabla,tipo_clave,fila_id)`; índice `crm_sync_poll_v3(fecha_utc,tabla,tipo_clave,fila_id)`. Cada marca asigna UUID nuevo y fecha UTC con microsegundos. La cola converge al estado final y consolida estados intermedios. Los nombres de tabla y tipo usan ASCII binario.
- `uint` es cadena decimal canónica de 0 a 4294967295 en `migrations`, y hasta 18446744073709551615 en las otras 14 tablas numéricas. Sin signo, espacios ni ceros iniciales. Los campos de negocio `numdoc` y `operacion` conservan sus ceros.
- `text` es exclusivo de `notifications`. Transporta el texto devuelto por la PK `CHAR(36) utf8mb4_unicode_ci`, sin interpretación UUID, minúsculas ni normalización de acentos. Con `PAD_CHAR_TO_FULL_LENGTH` desactivado, MariaDB quita espacios de relleno de CHAR. La cola usa `VARCHAR(36)` con la misma collation para que alias equivalentes ocupen una única identidad lógica. Un cambio de grafía reemplaza bytes y revisión; un cambio a otra identidad lógica marca ambas PK. El ACK exige bytes y revisión exactos.
- `crm_sync_state_v3` guarda `id=1`, `epoch`, `capture_active` y `manifest_sha256` (SHA-256 del manifiesto UTF-8 versionado con LF). Reparar o reactivar rota la época y conserva pendientes. Instalar sobre un conjunto sano mantiene la época. Una época nueva requiere un nuevo baseline antes de confirmar.

`TRUNCATE`, DDL, restauraciones fuera de ventana y escrituras con FK desactivadas quedan fuera del protocolo. Coordinar parada, desactivación, reinstalación y nuevo baseline. El espacio v1/v2 queda independiente, incluidos sus nueve triggers, ACK, cola y época. [TRUNCATE en MariaDB](https://mariadb.com/docs/server/reference/sql-statements/table-statements/truncate-table)

## Lectura y aplicación en Rust

Una sola instancia consumidora por par origen/candidata. La exclusión cubre operaciones manuales, snapshots, reconciliación y replay. Usar réplica y control candidatos independientes del piloto y de Python V2.1. Validar diagnóstico, manifiesto y esquema de destino antes de escribir y después del mantenimiento. Otorgar al consumidor SELECT por columna desde el manifiesto, SELECT sobre las dos tablas v3 y EXECUTE solo sobre el ACK v3. Sin DML, SELECT general, DDL ni CREATE TEMPORARY TABLES.

```sql
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET SESSION time_zone = '+00:00';
SET TRANSACTION ISOLATION LEVEL REPEATABLE READ;
START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY;
SELECT epoch, capture_active, manifest_sha256 FROM crm_sync_state_v3 WHERE id = 1;
SELECT tabla, tipo_clave, fila_id, revision, fecha_utc
FROM crm_sync_dirty_v3 FORCE INDEX (crm_sync_poll_v3)
ORDER BY fecha_utc, tabla, tipo_clave, fila_id LIMIT ?;
-- Consultar las proyecciones y dependencias en la misma sesión y snapshot.
COMMIT;
```

Leer 1..500 claves iniciales y volver al principio después de cada lote. La fecha, la revisión, MAX(id) y OFFSET no son cursores. Generar identificadores SQL exclusivamente desde el manifiesto local y enlazar valores en consultas agrupadas por tabla. Para `uint`, enlazar el entero unsigned exacto o usar `CAST(? AS UNSIGNED)` tras validar la cadena; la coerción implícita de texto/BIGINT puede perder precisión. Para `text`, consultar por igualdad de la collation de la PK y conservar la grafía real devuelta. Ausencia tras una consulta completa y exitosa significa baja. Timeout, lectura parcial o identidad inesperada abortan el lote.

1. **Cerrar dependencias.** Para upserts con FK no nula, añadir los padres ausentes en destino a partir del mismo snapshot. Ante baja de padre, buscar los hijos por las FK **anteriores en destino** y consultar su estado en la misma vista de origen. Aplicar NULL o la nueva relación solo si origen lo confirma. Para CASCADE, comprobar la ausencia del hijo. Si un hijo RESTRICT sigue apuntando a un padre ausente, detener por deriva. Repetir hasta cerrar el grafo y recoger también las revisiones pendientes de las claves añadidas bajo ese snapshot. El contexto sin revisión no recibe un ACK.
2. **Transacción MySQL.** Aplicar altas y cambios en orden topológico, bajas en orden inverso y verificar las relaciones afectadas antes del COMMIT. Un upsert de `notifications` sobre un alias equivalente actualiza explícitamente `id` con el valor de origen. El cierre físico es una sola transacción de destino aunque la lectura haya empezado con batch=1. Si el fanout no cabe en el presupuesto, usar staging local acotado o detener y diagnosticar sin aplicar/confirmar parcialmente. El feed consolidado no reconstruye transacciones de negocio ajenas al cierre.
3. **Control local.** En la misma transacción persistir diferencias autorizadas anterior/nuevo, scopes de reportes y un recibo durable para cada revisión procesada, incluido NO_OP. La llave de recepción es `(origen,epoch,tabla,tipo,id_bytes,revision)`, con ID binario de hasta 144 bytes y sin truncar. Guardar el payload exacto, hash de manifiesto y estado de ACK. No escribir datos excluidos. Suspender ante cambio de época; el administrador debe pausar al consumidor antes de hacer DDL. Resolver un commit de resultado desconocido consultando recibos en destino.

## ACK batch v3

Después del COMMIT MySQL, usar otra conexión MariaDB en autocommit y sin transacción abierta.

```sql
CALL crm_sync_ack_batch_v3(?, ?);
```

Parámetro 1, epoch UUID ASCII de 36 bytes con hex minúsculo. Parámetro 2, JSON UTF-8 con 1..500 objetos y exactamente cuatro campos string `tabla`, `tipo_clave`, `fila_id`, `revision`. La revisión comparte el formato UUID del epoch. Límite JSON 524288 bytes. Payload inválido o duplicado lógico rechaza el lote entero.

La respuesta, posterior al COMMIT MariaDB, trae `contract_version=3`, `idx` desde 1 en orden de entrada, `epoch`, `tabla`, `tipo_clave`, `fila_id`, `revision`, `status`, `current_revision`, `current_fila_id`. Validar ecos, cantidad, índices y estados, y drenar todos los result sets. El ACK bloquea el estado compartido y las claves encontradas por PK; ejecuta a lo sumo 500 borrados exactos dentro de una sola transacción y llamada.

| Estado | Resultado | Recibo de destino |
| --- | --- | --- |
| `confirmed` | Quitó la revisión exacta. Campos current con identidad/revisión comparadas. | Cerrar. |
| `already_absent` | Sin pendiente en la época activa. Campos current NULL. | Cerrar esa revisión sin deducir una baja de negocio. |
| `superseded` | Cambió la revisión o los bytes. Campos current contienen lo observado bajo lock. | Cerrar el recibo antiguo. Releer la cola; no confirmar los valores current directamente. |
| `pending_epoch_check` | Época distinta/ausente o captura inactiva. Campos current NULL. | Mantener pendiente y detener hasta verificar baseline. |

Si cae la conexión, falta parte de la respuesta o hay un error transitorio 1205/1213, descartar esa conexión y reintentar con backoff acotado desde los recibos intactos. Ante error de validación, corregir antes de reintentar. Un cierre con más de 500 recibos usa varios CALL tras el **mismo** COMMIT MySQL. Caída antes del commit implica cero ACK. Caída entre commit y ACK deja recibos pendientes. Caída después del ACK permite repetir la confirmación sin volver a aplicar una proyección antigua.

## Baseline y reconciliación

1. Instalar v3 primero y acumular pendientes sin ACK. Preparar schemas candidatos para réplica y control. Acordar presupuesto de CPU, I/O, duración y undo. Si Hostinger no permite sostener el snapshot, usar una copia consistente de las 16 proyecciones tomada en una ventana acordada después de activar captura, o abortar. Snapshots independientes por tabla no forman un corte válido.
2. Fijar época y hash bajo una sola vista consistente. Recorrer la PK con keyset y memoria acotada: orden numérico para enteros y bytes de CHAR para texto. Cargar explícitamente todas las filas y guardar conteos y hashes de esa misma vista. Si falla una página, descartar la carga parcial o reiniciar desde la misma exportación consistente.
3. Comparar conteos exactos, SHA-256 por tabla/rango/PK e identificar faltantes, sobrantes y diferencias mediante merge streaming. Codificación de fila en orden del manifiesto: `0x00` para NULL; para valor, `0x01` + longitud unsigned big-endian de 8 bytes + bytes del campo. El digest de tabla es SHA-256 de digests binarios de fila concatenados en orden de PK. Enteros decimales canónicos, DECIMAL de escala fija, DATE YYYY-MM-DD, TIMESTAMP UTC y DATETIME civil con YYYY-MM-DD HH:MM:SS y precisión declarada. ENUM, JSON almacenado como texto y demás texto conservan bytes UTF-8. No convertir importes a f64 ni reserializar JSON. Valores no representables detienen el baseline.
4. Validar el grafo y los importes de cuentas/pagos/promesas. Publicar en control local el marcador de baseline con época y hash aprobados. Reproducir pendientes, incluyendo inserciones, cambios, bajas y movimientos de PK ocurridos después del corte. Si la candidata ya coincide, persistir NO_OP antes del ACK. Reconciliar periódicamente con cortes comparables y ejecutar reportes solo cuando se autorice su integración. Los conteos estimados de los dumps no prueban paridad.

## Instalación y rollback en ventana autorizada

Respaldar la estructura y el estado v1/v2. Pausar escritores de origen y consumidores v3. El lock del comando serializa administradores CDC; la pausa de escrituras es operativa. Revisar `SHOW GRANTS` y visibilidad de definiciones. DDL usa CREATE, TRIGGER y CREATE ROUTINE. El DEFINER estable debe poder leer las columnas FK, escribir en la cola, leer estado y usar CREATE TEMPORARY TABLES para ACK. Revisar privilegios efectivos con el operador del hosting.

```bash
php artisan crm:cdc-v3 diagnose
php artisan crm:cdc-v3 install --confirm-database=u480021566_prueba
php artisan crm:cdc-v3 diagnose
```

Antes, exigir `schema_errors=[]` y `drift=[]`; objetos nuevos ausentes son esperados. Después, exigir `ready=true`, 48 triggers y nueva época, más integridad de v1/v2. Install crea estructuras v3 sin backfill. Tras un DDL parcial, mantener la pausa, corregir permisos y repetir para completar faltantes. Ante una definición divergente, revisar con el DBA; el comando no reemplaza objetos divergentes.

```bash
php artisan crm:cdc-v3 disable --confirm-database=u480021566_prueba
php artisan crm:cdc-v3 diagnose
```

Verificar `capture_active=0`, cero triggers v3 y colas preservadas. Un trigger divergente que quede instalado requiere intervención y el comando devuelve fallo. Estado y ACK v3 quedan disponibles, con `pending_epoch_check` mientras esté inactivo. Reactivar exige nuevo baseline. Una futura operación productiva requiere autorización y `--confirm-database=u480021566_kpinvest_bd` más `--confirm-production=install` o `--confirm-production=disable`, respectivamente.

## Validación y límites

La suite cruza MariaDB 11.8.9 y MySQL 8.0.46. Prueba CRUD de las 16 tablas, round-trip de 194 columnas, las 16 FK, cambios de PK, rollback, concurrencia, recuperación de ACK, collation, permisos y un cierre observado con lote inicial de una clave. El benchmark sintético mide escrituras en origen y ACK local; quedan la implementación y validación de Rust, el verificador integral de baseline y las mediciones SSH/Hostinger con distribución real. [Pruebas Laravel](../tests/Feature/CaptureV3Test.php) · [GitHub Actions](../.github/workflows/cdc16.yml)

La prueba de referencia con ambos juegos de triggers activos midió 4.48, 17.45, 32.35 y 356.67 ms para INSERT de 100, 500, 1,000 y 10,000 asignaciones, respectivamente; 192.08 ms para 10,000 CCD; 12.00 ms para fanout de 1,000 pagos; y 760.52 ms para un ACK de 500. Pico de PHP: 32 MiB durante la suite. Son muestras locales de un servidor desechable, sin latencia SSH, carga histórica, commit de negocio ni refresco de reportes. No establecen un SLA.
