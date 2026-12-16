-- ============================================================================
-- KP INVEST CRM — Regularización puntual de pagos.gestor (U+00A0 -> U+0020)
-- Incidente confirmado en producción: LUPE BASURTO (diciembre 2026)
-- Registros confirmados esperados:
--   ID 43810 | fecha 2026-12-04 | monto 1300.00 | lote 455
--   ID 43801 | fecha 2026-12-03 | monto 1000.00 | lote 453
--   ID 43772 | fecha 2026-12-01 | monto 1000.00 | lote 451
--
-- ADVERTENCIAS OPERATIVAS:
-- 1. NO ejecutar todo el archivo de forma desatendida.
-- 2. Ejecutar durante una ventana controlada SIN importaciones concurrentes de pagos.
-- 3. Tomar respaldo lógico previo de la tabla `pagos` antes de iniciar.
-- 4. Las Etapas B y C DEBEN ejecutarse en la MISMA sesión SQL.
-- 5. No existe ningún COMMIT automático activo en este archivo; la
--    confirmación es estrictamente manual en la Etapa C.
-- 6. Rollback preferente: Etapa E (reversión puntual de los 3 IDs), NO
--    restauración completa de `pagos` (para no perder pagos legítimos posteriores).
-- 7. No modifica montos, fechas, operaciones, clientes, DNI, lotes ni IDs.
-- ============================================================================

-- ============================================================================
-- ETAPA A: DIAGNÓSTICO (SOLO LECTURA)
-- ============================================================================
SELECT id, fecha, monto_pagado, lote_id, gestor, HEX(gestor) AS gestor_hex
FROM pagos
WHERE id IN (43810, 43801, 43772)
ORDER BY id;

-- Debe devolver exactamente 3 registros con HEX = 4C555045C2A04241535552544F
SELECT COUNT(*) AS candidatos_u00a0,
       COALESCE(ROUND(SUM(monto_pagado), 2), 0) AS monto_candidatos
FROM pagos
WHERE id IN (43810, 43801, 43772)
  AND HEX(gestor) = '4C555045C2A04241535552544F';

-- Totales globales previos de la tabla pagos
SELECT COUNT(*) AS total_pagos_antes,
       COALESCE(ROUND(SUM(monto_pagado), 2), 0) AS total_recaudo_antes
FROM pagos;

-- Referencia previa de LUPE BASURTO en diciembre 2026 (baseline: 8 pagos / 5325.00;
-- puede incluir pagos legítimos adicionales registrados después del diagnóstico)
SELECT HEX(gestor) AS gestor_hex,
       COUNT(*) AS cantidad_pagos,
       COALESCE(ROUND(SUM(monto_pagado), 2), 0) AS recaudo
FROM pagos
WHERE fecha BETWEEN '2026-12-01' AND '2026-12-31'
  AND gestor = 'LUPE BASURTO'
GROUP BY HEX(gestor);

-- ============================================================================
-- ETAPA B: ACTUALIZACIÓN TRANSACCIONAL (EJECUTAR EN LA MISMA SESIÓN QUE ETAPA C)
-- ============================================================================
START TRANSACTION;

-- Bloquear y verificar los 3 registros antes de actualizar
SELECT id, fecha, monto_pagado, lote_id, gestor, HEX(gestor) AS gestor_hex
FROM pagos
WHERE id IN (43810, 43801, 43772)
  AND HEX(gestor) = '4C555045C2A04241535552544F'
ORDER BY id
FOR UPDATE;

-- Actualizar exclusivamente la columna gestor sobre los 3 IDs validados por HEX
UPDATE pagos
SET gestor = 'LUPE BASURTO'
WHERE id IN (43810, 43801, 43772)
  AND HEX(gestor) = '4C555045C2A04241535552544F';

-- Validar que exactamente 3 filas fueron modificadas
SELECT ROW_COUNT() AS filas_actualizadas;

-- Verificar dentro de la transacción que montos, fechas y lotes siguen intactos
SELECT id, fecha, monto_pagado, lote_id, gestor, HEX(gestor) AS gestor_hex
FROM pagos
WHERE id IN (43810, 43801, 43772)
ORDER BY id;

SELECT COUNT(*) AS total_pagos_en_tx,
       COALESCE(ROUND(SUM(monto_pagado), 2), 0) AS total_recaudo_en_tx
FROM pagos;

-- ============================================================================
-- ETAPA C: CONFIRMACIÓN MANUAL (MISMA SESIÓN SQL — ELEGIR SOLO UNO)
-- ============================================================================
-- Si filas_actualizadas = 3, los 3 HEX son 4C555045204241535552544F y los
-- totales globales coinciden exactamente con Etapa A, ejecutar manualmente:
-- COMMIT;

-- Si cualquier validación difiere, revertir inmediatamente ejecutando:
-- ROLLBACK;

-- ============================================================================
-- ETAPA D: VERIFICACIÓN POSTERIOR AL COMMIT (SOLO LECTURA)
-- ============================================================================
SELECT id, fecha, monto_pagado, lote_id, gestor, HEX(gestor) AS gestor_hex
FROM pagos
WHERE id IN (43810, 43801, 43772)
ORDER BY id;

-- Debe devolver 0 registros con U+00A0 para los 3 IDs
SELECT COUNT(*) AS restantes_u00a0
FROM pagos
WHERE id IN (43810, 43801, 43772)
  AND HEX(gestor) = '4C555045C2A04241535552544F';

-- Verificar consolidación de diciembre 2026 para LUPE BASURTO
-- Referencia base: 8 pagos / S/ 5,325.00 (puede variar si ingresaron nuevos pagos legítimos)
SELECT HEX(gestor) AS gestor_hex,
       COUNT(*) AS cantidad_pagos,
       COALESCE(ROUND(SUM(monto_pagado), 2), 0) AS recaudo
FROM pagos
WHERE fecha BETWEEN '2026-12-01' AND '2026-12-31'
  AND gestor = 'LUPE BASURTO'
GROUP BY HEX(gestor);

-- ============================================================================
-- ETAPA E: REVERSIÓN POSTERIOR AL COMMIT (SOLO SI SE REQUIERE ROLLBACK)
-- Ejecutar en una misma sesión SQL y confirmar manualmente al final.
-- ============================================================================
-- START TRANSACTION;
--
-- SELECT id, fecha, monto_pagado, lote_id, gestor, HEX(gestor) AS gestor_hex
-- FROM pagos
-- WHERE id IN (43810, 43801, 43772)
--   AND HEX(gestor) = '4C555045204241535552544F'
-- ORDER BY id
-- FOR UPDATE;
--
-- UPDATE pagos
-- SET gestor = CONVERT(UNHEX('4C555045C2A04241535552544F') USING utf8mb4)
-- WHERE id IN (43810, 43801, 43772)
--   AND HEX(gestor) = '4C555045204241535552544F';
--
-- SELECT ROW_COUNT() AS filas_revertidas; -- Debe ser 3
--
-- Confirmar manualmente solo si filas_revertidas = 3:
-- COMMIT;
-- En caso contrario:
-- ROLLBACK;
