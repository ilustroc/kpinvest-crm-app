# Catálogo de cosechas y fondos

## Objetivo

La clasificación utilizada por CNA deja de depender de listas en PHP. Las
tablas `fondos` y `cosechas_fondos` son la fuente única para determinar el
fondo, el nombre legal y el sufijo de numeración asociado a una cosecha.

La migración es aditiva, portable entre MySQL 8 y MariaDB y no modifica CNA,
promesas, pagos ni registros históricos existentes.

## Modelo

### `fondos`

Contiene una fila por fondo. `codigo` es la identidad estable para código y
configuración; `nombre_legal` es el texto que se muestra en reportes y
documentos. `cna_sufijo` puede ser `F`, `F2` o `NULL`. Solo `KP_INVEST` tiene
`es_default = 1`.

### `cosechas_fondos`

Relaciona una cosecha normalizada con un fondo. La cosecha se guarda en
mayúsculas, sin espacios exteriores ni NBSP y con los espacios interiores
colapsados. La restricción UNIQUE impide asignaciones ambiguas.

La FK usa `ON UPDATE CASCADE` y `ON DELETE RESTRICT`: una cosecha no puede
quedar apuntando a un fondo eliminado.

## Resolución

`App\Services\Cartera\CosechaFondoResolver` carga el catálogo una sola vez por
request/comando. Expone resolución por cosecha y por número CNA. Los sufijos se
evalúan por longitud descendente para que `F2` tenga prioridad sobre `F`.

Una cosecha desconocida usa el fondo default y genera un warning estructurado.
No bloquea la creación de una CNA, pero debe revisarse con el comando de
auditoría.

## Registrar una cosecha nueva

No es necesario modificar código. Primero auditar:

```bash
php artisan cartera:auditar-cosechas-fondos --strict
```

Después registrar la cosecha dentro de una transacción, reemplazando los
valores de ejemplo:

```sql
START TRANSACTION;

INSERT INTO cosechas_fondos
    (cosecha, fondo_id, activo, observacion, created_at, updated_at)
SELECT
    'NUEVA_COSECHA', id, 1, 'Alta aprobada', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
FROM fondos
WHERE codigo = 'KP_INVEST' AND activo = 1
ON DUPLICATE KEY UPDATE
    fondo_id = VALUES(fondo_id),
    activo = VALUES(activo),
    observacion = VALUES(observacion),
    updated_at = VALUES(updated_at);

COMMIT;
```

Valores admitidos de `fondos.codigo`: `FONDO_I`, `FONDO_II` y `KP_INVEST`.
Antes de ejecutar SQL, la cosecha debe normalizarse a mayúsculas, reemplazar
NBSP por espacio, colapsar espacios y aplicar `TRIM`.

En procesos persistentes, tests o comandos que hayan cargado el catálogo antes
del alta, ejecutar `flushCache()` en el resolver o reiniciar el worker.

## Auditoría de solo lectura

```bash
php artisan cartera:auditar-cosechas-fondos
php artisan cartera:auditar-cosechas-fondos --strict
```

Sin `--strict`, el comando termina con código 0 y muestra las no clasificadas.
Con `--strict`, devuelve código 1 si encuentra alguna.

## Despliegue

La migración ejecuta el seeder idempotente para evitar entornos con catálogo
vacío. No ejecutar `migrate:fresh`, `migrate:refresh`, `migrate:reset` ni
`migrate:rollback` sobre el baseline V1 → V3.

Procedimiento esperado en staging, después de backup y revisión:

```bash
php artisan migrate --force
php artisan cartera:auditar-cosechas-fondos --strict
php artisan test
```

## CDC v3

Las tablas del catálogo quedan fuera del manifiesto CDC v3. `CaptureV3Schema`
y `SchemaV3Audit` solo inspeccionan las tablas declaradas en
`resources/sql/cdc/manifest-v3.json`, por lo que estas tablas adicionales no
alteran triggers, hash ni proyección actual.

El postflight histórico V1 → V3 las mostrará como tablas adicionales fuera del
estándar base de 14 tablas; esa observación es informativa y no modifica el
contrato CDC. Los comandos preflight/postflight normalizan a minúsculas los
metadatos de `information_schema` para funcionar igual en MySQL y MariaDB.

Para replicarlas en el futuro se requiere una versión coordinada del manifiesto,
triggers y consumidor en KP-CRM-Sync, además del orden de carga por la FK. No se
debe agregar el catálogo unilateralmente al manifiesto actual.

## Rollback

El `down()` elimina primero `cosechas_fondos` y después `fondos`. El rollback es
estructural y elimina el catálogo, por lo que solo debe usarse en un entorno
descartable o dentro de un procedimiento de recuperación aprobado. El guard de
baseline bloquea los comandos destructivos sobre esquemas V1 → V3 protegidos.
