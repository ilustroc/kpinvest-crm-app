# KP INVEST CRM — Correcciones CNA, estados visuales y correos

Fecha de validación local: 23 de noviembre de 2026.

## Integración y alcance

La rama de trabajo es `codex/integracion-cna-correos-pruebas`.

Se comprobó con `git merge-base --is-ancestor` que el commit de promesas `a19ee959` desciende directamente del commit CCD desplegado `82c4a5d`. Por tanto, la rama integra las correcciones anteriores de promesas sin reemplazar ni perder las mejoras CCD presentes en la base desplegada.

No se modificaron migraciones, estructura de base de datos, plantillas Word CNA, controlador/lector CCD, pagos registrados ni datos históricos. No se ejecutó despliegue, `git push`, `git clean`, `git reset --hard` ni escritura en staging o producción.

## Cambios implementados

### Monto pagado CNA

- El modal CNA incorpora `Monto pagado (S/)` como campo numérico obligatorio.
- Se exigen uno o dos decimales opcionales, valor mayor que cero y máximo `999999999.99`.
- Se rechazan ausencia, cero, negativos, texto, notación exponencial y más de dos decimales.
- La validación se aplica tanto en el controlador HTTP como en `CnaCreationService`, para proteger también llamadas directas al servicio.
- El valor se conserva mediante `old('monto_pagado')` cuando otra validación falla.
- La fecha de pago CNA continúa admitiendo fechas históricas; no se aplicó la restricción futura de promesas.
- El importe se persiste en `cna_solicitudes.monto_pagado` sin crear pagos ni inferir valores desde observaciones.

### Autorizaciones y estados visuales

- La columna `PAGO INFORMADO` se muestra como `MONTO PAGADO`.
- Los registros históricos con `monto_pagado = NULL` muestran `—` en la tabla y `No informado` en el detalle, nunca `S/ 0.00` inventado.
- El estado interno `workflow_estado='preaprobada'` se conserva sin cambios.
- En la ficha del cliente ese estado CNA se presenta como un spinner discreto con el texto `En espera`, tooltip accesible y soporte `prefers-reduced-motion`.
- En Autorizaciones, la bandeja CNA muestra `EN ESPERA DE APROBACIÓN`. Las etiquetas y estados de promesas no se modificaron.
- Al aprobar, el flujo existente deja de presentar el estado de espera y conserva las descargas DOCX/PDF.

### Tres comunicaciones CNA

Cuando una supervisora registra una CNA preaprobada:

1. Se genera un correo individual para cada administrador activo y con email válido, sin direcciones duplicadas.
2. Se genera una confirmación para la supervisora solicitante.

Cuando un administrador la aprueba:

3. Se notifica a la supervisora que fue aprobada y que el documento está disponible.

Los correos incluyen número de carta, cliente, documento, operaciones, monto pagado, fecha de pago, supervisora, estado y botón hacia el CRM. El segundo intento de aprobación es rechazado por el estado del workflow y no genera un correo duplicado.

### Redirección segura de correos en pruebas

Se agregó una redirección central en el evento `MessageSending`; por tanto, protege todos los correos Laravel y no solamente CNA.

Variables nuevas, desactivadas por defecto:

```dotenv
MAIL_REDIRECT_ENABLED=false
MAIL_REDIRECT_REQUIRED=false
MAIL_REDIRECT_TO=null
MAIL_REDIRECT_AUDIT_CHANNEL=mail_audit
```

Con la protección activa:

- se capturan los destinatarios originales de `To`, `Cc` y `Bcc`;
- se reemplazan por una única casilla de pruebas;
- se vacían `Cc` y `Bcc`;
- se agrega la cabecera `X-KP-Original-To`;
- se registra destinatario original, destino controlado y asunto en el log privado diario `storage/logs/mail-audit-*.log`;
- si la redirección es obligatoria y está desactivada, o si la casilla es inválida, el mensaje se bloquea.

Antes de habilitar SMTP en staging deben configurarse simultáneamente:

```dotenv
APP_URL=https://pruebas.impulse-go.com
MAIL_MAILER=smtp
MAIL_HOST=smtp.gmail.com
MAIL_PORT=587
MAIL_ENCRYPTION=tls
MAIL_USERNAME=asistente_de_sistemas@kpinvest.pe
MAIL_PASSWORD=<secreto-no-versionado>
MAIL_FROM_ADDRESS=asistente_de_sistemas@kpinvest.pe
MAIL_FROM_NAME="KP INVEST CRM"
MAIL_REDIRECT_ENABLED=true
MAIL_REDIRECT_REQUIRED=true
MAIL_REDIRECT_TO=<casilla-controlada-de-pruebas>
MAIL_REDIRECT_AUDIT_CHANNEL=mail_audit
```

No debe cambiarse `MAIL_MAILER=log` a SMTP hasta validar que `MAIL_REDIRECT_REQUIRED=true`, `MAIL_REDIRECT_ENABLED=true` y `MAIL_REDIRECT_TO` apunta a la casilla controlada.

## Caso CNA 002461

El registro no existe en la base local `kp_crm_testing`, por lo que no se modificó ni se asumió un importe a partir del comentario. En staging debe identificarse primero con una consulta de solo lectura:

```sql
SELECT id, nro_carta, numdoc, titular, operaciones, monto_pagado,
       fecha_pago_realizado, workflow_estado, user_id, observacion
FROM cna_solicitudes
WHERE nro_carta = '002461'
  AND numdoc = '76322572';
```

Antes de corregirlo se debe verificar con evidencia externa el pago real, confirmar que `operaciones` contiene `9096900` y respaldar la fila. El texto `CLIENTE CANCELA CON 7200 SOLES` no constituye por sí solo autorización para escribir `7200.00`.

Si la evidencia es aprobada, la actualización futura debe ejecutarse de forma manual y controlada, dentro de una transacción, condicionada a `monto_pagado IS NULL` y a una sola fila:

```sql
START TRANSACTION;

SELECT id, nro_carta, numdoc, operaciones, monto_pagado, observacion
FROM cna_solicitudes
WHERE id = <ID_VERIFICADO>
  AND nro_carta = '002461'
  AND numdoc = '76322572'
FOR UPDATE;

UPDATE cna_solicitudes
SET monto_pagado = <MONTO_VERIFICADO>, updated_at = NOW()
WHERE id = <ID_VERIFICADO>
  AND nro_carta = '002461'
  AND numdoc = '76322572'
  AND monto_pagado IS NULL;

SELECT ROW_COUNT() AS filas_actualizadas;
```

Solo se debe ejecutar `COMMIT` si la verificación humana confirma todos los datos y `filas_actualizadas = 1`; en cualquier otro caso se debe ejecutar `ROLLBACK`. Esta tarea no ejecutó dicha corrección.

## Validaciones ejecutadas

### Pruebas dirigidas CNA, correo, notificaciones, cliente y autorizaciones

```text
27 pruebas aprobadas
267 aserciones
0 fallos
```

Incluyen monto válido y persistencia, ausencia/cero/negativo/texto/decimales inválidos, fecha histórica, conservación de input, tres comunicaciones, ausencia de duplicados, redirección y bloqueo seguro, estado visual, monto histórico nulo, descarga CNA y permisos.

### Regresión completa Laravel

```text
258 pruebas aprobadas
1,767 aserciones aprobadas
2 pruebas omitidas
29 fallos de infraestructura en CcdAqpProductionMigrationV6Test
```

Los 29 fallos ocurren en el `setUp` de la suite especial CCD V6, antes de ejecutar sus aserciones, con:

```text
SQLSTATE[HY000] [1044] Access denied for user 'kprev'@'%'
to database 'kp_crm_testing_source'
tests/Feature/CcdAqpProductionMigrationV6Test.php:57
```

La base auxiliar `kp_crm_testing_source` no está autorizada para el usuario Docker local. No se cambió ese permiso porque está fuera del alcance y no debe resolverse debilitando la seguridad de bases. El resto de la regresión, incluidos los módulos normales de CCD y promesas, se ejecutó correctamente.

### Frontend y calidad

```text
npm run build: correcto (Vite 5.4.21, 38 módulos)
Laravel Pint: correcto
git diff --check: correcto
```

## Archivos principales

- `.env.example`
- `app/Http/Controllers/CnaController.php`
- `app/Providers/AppServiceProvider.php`
- `app/Services/Cna/CnaCreationService.php`
- `app/Support/Mail/StagingMailRedirector.php`
- `app/Support/WorkflowMailer.php`
- `app/Support/WorkflowNotifier.php`
- `config/logging.php`
- `config/mail.php`
- `resources/js/modules/autorizacion/index.js`
- `resources/js/modules/clientes/show.js`
- `resources/views/autorizacion/index.blade.php`
- `resources/views/clientes/show.blade.php`
- `resources/views/components/cna/create-modal.blade.php`
- `resources/views/components/cna/document-state.blade.php`
- `resources/views/components/cna/waiting-state.blade.php`
- `resources/views/panel/resumen.blade.php`
- pruebas `V3CnaModuleTest`, `V3MailWorkflowTest`, `V3ClienteModuleTest` y `V3AutorizacionModuleTest`.

## Procedimiento de despliegue propuesto a pruebas

El despliegue no fue ejecutado. Después de revisar y publicar la rama de integración:

```bash
cd /home/u480021566/apps/kpinvest-crm-pruebas
git status --short
git fetch origin
git switch pruebas/ccd-aqp-v623-autorizacion
git merge --ff-only origin/codex/integracion-cna-correos-pruebas
```

Si `git status` muestra cambios que se solapan, si el fast-forward falla o si la rama desplegada ya no apunta a la línea de `82c4a5d`, se debe detener el despliegue y revisar; no usar `reset`, `clean`, force-push ni borrar archivos locales.

Luego:

```bash
npm ci
npm run build
php artisan optimize:clear
php artisan config:cache
php artisan view:cache
```

No hay migraciones nuevas. Antes del primer correo SMTP se debe verificar la configuración efectiva sin imprimir secretos, enviar un mensaje controlado y comprobar que solo llegue a `MAIL_REDIRECT_TO` y que el evento aparezca en `storage/logs/mail-audit-*.log`.

El despliegue se limita a pruebas; producción queda fuera de alcance.
