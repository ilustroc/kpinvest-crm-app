# Normalización de Gestores y Consolidación de Recaudación

## 1. Causa raíz

En producción, el comparativo mensual de asesores del dashboard (`DashboardStatsService::buildComparativoTop`) mostró `S/ 0.00` en diciembre de 2026 para **LUPE BASURTO**, pese a existir 8 pagos registrados por `S/ 5,325.00` (5 pagos con espacio ASCII `0x20` por `S/ 2,025.00` y 3 pagos con espacio no separable Unicode `U+00A0` / `0xC2A0` por `S/ 3,300.00`).

### Comportamiento de la collation SQL (`utf8mb4_unicode_ci`)

La tabla `pagos` y su columna `gestor varchar(120)` utilizan `utf8mb4_unicode_ci`. Bajo esta collation:

- El espacio convencional (`U+0020`, `HEX: 20`) y el espacio no separable (`U+00A0`, `HEX: C2A0`) tienen el mismo peso de ordenación/igualdad.
- En `GROUP BY nombre`, MariaDB/MySQL agrupa los 8 pagos de diciembre en un único grupo por `S/ 5,325.00`, pero puede devolver como cadena representante del grupo la variante `LUPE\u{00A0}BASURTO` (`HEX: 4C555045C2A04241535552544F`).

### Diferencia con las claves de arreglos en PHP

PHP indexa arreglos asociativos por igualdad binaria estricta:

- Octubre y noviembre quedaron indexados bajo `'LUPE BASURTO'` (`4C555045204241535552544F`).
- Diciembre quedó indexado bajo `"LUPE\u{00A0}BASURTO"` (`4C555045C2A04241535552544F`).
- Al cruzar `$bolsas['m2'][$nombre]`, `$bolsas['m1'][$nombre]` y `$bolsas['m0'][$nombre]`, PHP no asoció diciembre con octubre/noviembre y dividió al mismo asesor en dos filas distintas.

Adicionalmente, `PagosImport` solo aplicaba `trim()`, que no elimina ni normaliza espacios Unicode internos (`U+00A0`), permitiendo el ingreso de nuevas variantes en cargas desde Excel/CSV.

---

## 2. Estrategia de normalización

Se centralizó una única regla en `App\Support\GestorNormalizer`:

- **`normalize(?string $value): ?string`**:
  - Elimina BOM UTF-8 (`U+FEFF`) frecuente al importar archivos CSV/Excel.
  - Reemplaza `U+00A0`, cualquier separador Unicode (`\p{Z}`) y espacios/tabulaciones/saltos (`\s`) por un único espacio ASCII (`0x20`).
  - Recorta extremos y devuelve `null` si queda vacío.
  - **Conserva** acentos (`ñ`, `á`, `é`, `í`, `ó`, `ú`), guiones y mayúsculas/minúsculas originales (respetando la convención existente del CRM como `Escall Perú`, `JYC-KPI`, `CECILIA CASTAÑEDA`).
  - Es idempotente y no realiza coincidencias aproximadas.
- **`normalizeForDisplay(?string $value, string $fallback = '—'): string`**: garantiza un texto limpio en tablas y rankings.
- **`key(?string $value): string`**: genera una clave canónica en PHP (espacios normalizados + minúsculas UTF-8) que conserva acentos y evita coincidencias aproximadas. No pretende replicar todas las reglas de `utf8mb4_unicode_ci` (por ejemplo, el plegado de acentos en SQL), sino estabilizar las claves mensuales en memoria sin colisiones entre usuarios distintos (validado: `53/53` usuarios únicos).

---

## 3. Archivos modificados y agregados

| Archivo | Propósito |
|---|---|
| `app/Support/GestorNormalizer.php` | Regla centralizada de normalización, clave canónica y utilidades HEX/diagnóstico. |
| `app/Models/Pago.php` | Mutador `setGestorAttribute()` para normalizar toda escritura Eloquent. |
| `app/Imports/PagosImport.php` | Normalización explícita de la columna `AGENTE` (`gestor`) antes de persistir, sin alterar DNI, operación, cliente, fecha, monto, lote, cosecha, entidad ni cuenta de recaudo. |
| `app/Services/Dashboard/DashboardStatsService.php` | Consolidación mensual acumulativa (`consolidateMonthlyGestorTotals`, suma en lugar de sobrescribir) aplicada **exclusivamente** a `campo === 'gestor'` (sin alterar `entidad`), y deduplicación de opciones en `buildSelects()`. |
| `app/Services/PaymentReportService.php` | Normalización de filtros `gestor` seleccionados y deduplicación de facetas de `gestor` sin alterar `cosecha` ni `entidad`. |
| `app/Exports/PaymentExport.php` | Normalización defensiva de `gestor` en la exportación XLSX para filas históricas aún no regularizadas. |
| `app/Services/Panel/PanelDashboardService.php` | Normalización del nombre del asesor autenticado al consultar KPIs diarios y gráfico mensual. |
| `app/Console/Commands/NormalizarGestoresPagos.php` | Comando `pagos:normalizar-gestores` (simulación por defecto; `--apply` explícito, transaccional, por lotes, detección de colisiones e idempotente). |
| `resources/sql/regularizacion/2026_12_regularizar_gestor_lupe_basurto_u00a0.sql` | Script SQL puntual y reversible para los 3 IDs confirmados en producción (`43810`, `43801`, `43772`). |
| `tests/Unit/GestorNormalizerTest.php` | Pruebas unitarias de normalización, Unicode, acentos, idempotencia y consolidación acumulativa. |
| `tests/Feature/GestorNormalizationRecaudoTest.php` | Pruebas de integración en MariaDB 11.8.9 (reproducción del caso LUPE BASURTO, importación, reportes, exportación, panel, aislamiento de asesores, entidades y comando Artisan). |

---

## 4. Impacto en importaciones, filtros, permisos y rendimiento

- **Importaciones:** Cualquier nuevo CSV/Excel importado mediante `PagosImport` o registro creado/actualizado vía `Pago` almacena `gestor` limpio con `0x20`, evitando la reincidencia del problema.
- **Seguridad y permisos (fail-closed):**
  - `GestorNormalizer::applyAsesorScope()` gobierna el aislamiento por asesor en `DashboardStatsService` y `PanelDashboardService`.
  - Si un usuario con rol `asesor` tiene `name` nulo, vacío o compuesto únicamente por espacios/separadores Unicode, se aplica `WHERE 1 = 0` (**fail-closed**: 0 pagos devueltos, nunca datos globales).
  - La normalización de presentación **nunca** se utiliza para ampliar la autorización de asesores. Si existen dos usuarios distintos cuyos nombres colisionan bajo `utf8mb4_unicode_ci` (incluidos acentos como `JOSE PEREZ` vs `JOSÉ PEREZ`) o bajo clave normalizada (`ASESOR PRUEBA` vs `ASESOR  PRUEBA`), la consulta restringe con comparación binaria estricta (`BINARY gestor = ?`).
- **Coherencia de filtros históricos (solo administrativo):**
  - `GestorNormalizer::resolveHistoricalVariants()` y `resolveHistoricalVariantsContaining()` resuelven las variantes históricas exactas existentes en `pagos.gestor` (espacio ASCII, `U+00A0`, espacios duplicados, tabulaciones, BOM `U+FEFF`, capitalización) desde un caché versionado por `PanelDashboardService::CACHE_VERSION_KEY`, permitiendo ejecutar `WHERE gestor IN (...)` sin envolver la columna en funciones SQL.
  - `ReportePagosController::parseFilters()` normaliza `gestorSel` para mantener compatibilidad con URLs antiguas que contengan `U+00A0`.
- **Rendimiento:** No se aplican funciones SQL sobre `pagos.gestor` en `WHERE` para filtros administrativos ni consultas normales de asesores, preservando índices existentes. La consolidación en PHP opera sobre decenas de filas agregadas por mes.
- **Concurrencia en regularización:** `pagos:normalizar-gestores --apply` bloquea los registros candidatos con `SELECT ... FOR UPDATE`, revalida el valor binario exacto (`BINARY gestor = ?`), exige que las filas actualizadas igualen a los candidatos esperados y verifica la invariancia de totales dentro de `DB::transaction()`. Debe ejecutarse exclusivamente en una ventana controlada sin importaciones concurrentes de pagos.

---

## 5. Resultados antes y después (caso de regresión en MariaDB 11.8.9)

Con datos sintéticos replicando el caso confirmado (39 pagos, 3 de los 8 de diciembre con `U+00A0`):

| Métrica | Antes de la corrección | Después de la corrección |
|---|---:|---:|
| Filas en `comparativoAsesores` para el asesor | 2 (dividido) | **1 (consolidado)** |
| Octubre 2026 (`m2`) | `22,950.00` | **`22,950.00`** |
| Noviembre 2026 (`m1`) | `25,900.00` | **`25,900.00`** |
| Diciembre 2026 (`m0`) en fila principal | `0.00` (perdido en 2da fila) | **`5,325.00`** |
| Total trimestral | `48,850.00` + `5,325.00` separados | **`54,175.00`** |
| Pagos / Recaudo global | 39 / `54,175.00` | **39 / `54,175.00` (invariante)** |

---

## 6. Procedimiento de regularización histórica (producción)

1. Tomar respaldo lógico de la tabla `pagos` antes de cualquier actualización.
2. Ejecutar diagnóstico en modo simulación (sin escritura):
   ```bash
   php artisan pagos:normalizar-gestores
   ```
3. Para la primera regularización en producción, priorizar la actualización puntual de los 3 registros confirmados (`43810`, `43801`, `43772`) ejecutando por etapas (A → B → C manual → D) el script versionado:
   `resources/sql/regularizacion/2026_12_regularizar_gestor_lupe_basurto_u00a0.sql`
   (sin `COMMIT` automático; las Etapas B y C deben ejecutarse en la misma sesión SQL).
4. El comando general `php artisan pagos:normalizar-gestores --apply` (que aborta automáticamente si detecta colisiones de usuarios y revierte ante cualquier discrepancia de totales) solo debe usarse tras revisión adicional del diagnóstico del paso 2.

---

## 7. Plan de despliegue y rollback

### Despliegue
1. Revisar y aprobar PR de `fix/gestor-normalization-recaudo` hacia `main`.
2. Desplegar código en producción (sin migraciones destructivas ni cambios de esquema).
3. Ejecutar `php artisan optimize:clear` y verificar caché de vistas/rutas.
4. Verificar dashboard de diciembre 2026 (ya mostrará `S/ 5,325.00` incluso antes de regularizar la BD).
5. Ejecutar la regularización histórica autorizada (SQL puntual o comando `--apply`) y verificar `php artisan pagos:normalizar-gestores` = `0` pendientes.

### Rollback
- **Código:** `git revert <commit_hash>` o redeploy del release previo + `php artisan optimize:clear`.
- **Datos (solo si se aplicó el SQL puntual):** ejecutar el bloque `ROLLBACK` documentado al final de `resources/sql/regularizacion/2026_12_regularizar_gestor_lupe_basurto_u00a0.sql` que restituye `UNHEX('4C555045C2A04241535552544F')` únicamente sobre los 3 IDs.
