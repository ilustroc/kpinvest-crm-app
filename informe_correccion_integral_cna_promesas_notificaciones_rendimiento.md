# KP INVEST CRM — Corrección integral de CNA, Promesas, Notificaciones y Rendimiento

Fecha de validación local: 23 de noviembre de 2026

Rama: `codex/cna-formato-monetario`

Base conservada: `8ce2ca524ed98c324fe5dcc62bd7b9ec43fae37a`

## Alcance y garantías

La corrección unifica CNA y Promesas de Pago sin cambiar sus estados internos ni los registros históricos. No se modificaron producción, la base `u480021566_prueba`, CCD, plantillas Word/PDF ni documentos existentes. Tampoco se realizó push o despliegue.

Se conservó el formato monetario CNA de la base indicada y se extendió el mismo criterio visual y de normalización a los importes editables de Promesas.

## Flujo por roles

Se verificó y preservó el flujo existente:

- Asesor: crea en `pendiente`; supervisión puede preaprobar o rechazar; administración decide desde `preaprobada`.
- Supervisor: crea directamente en `preaprobada`; administración decide.
- Administrador: conserva la aprobación automática autorizada existente.
- Los permisos continúan validados por las políticas y Gates del backend.

Los cambios de estado de CNA y Promesas ahora vuelven a consultar y bloquean la fila con `SELECT ... FOR UPDATE` dentro de una transacción. Así, dos solicitudes simultáneas no pueden aprobar, preaprobar o rechazar dos veces la misma entidad. Las notificaciones se emiten después del commit.

## Correos diferenciados

`WorkflowMailer` obtiene el rol del usuario solicitante y muestra una de estas etiquetas, sin inferirla por el nombre:

- Asesor solicitante.
- Supervisor solicitante.
- Administrador solicitante.
- Soporte solicitante, como compatibilidad del rol existente.

Los asuntos, títulos y mensajes se diferenciaron para pendiente de preaprobación, preaprobada, aprobada y rechazada, tanto en CNA como en Promesas. Los mensajes incluyen el tipo e identificador de solicitud, cliente, documento, operaciones, importe, fecha, solicitante y su rol, supervisor y administrador cuando existen, estado y motivo de rechazo.

En CNA aprobada se informa que Word/PDF están disponibles. En Promesas se informa la disponibilidad del acuerdo cuando corresponde. Los destinatarios siguen siendo únicamente usuarios activos y se mantiene el mecanismo centralizado de redirección y auditoría de correo.

En staging deben permanecer obligatoriamente:

```dotenv
MAIL_REDIRECT_ENABLED=true
MAIL_REDIRECT_REQUIRED=true
MAIL_REDIRECT_TO=casilla-controlada@dominio-de-pruebas
```

No se reenviaron mensajes históricos ni se enviaron correos reales durante las pruebas.

## Notificaciones y campana

Se separaron dos conceptos que antes se mezclaban:

- `unread_count`: notificaciones aún no leídas.
- `pending_action_count`: solicitudes que todavía requieren una acción del usuario.

Al preaprobar, aprobar o rechazar una solicitud, las notificaciones de etapas anteriores conservan su historial, pero dejan de ser accionables y cambian su enlace a “Ver estado”. El servicio vuelve a contrastar el estado actual de CNA o Promesa con MySQL antes de contar acciones pendientes; la base de datos es la fuente de verdad.

La campana ahora:

- Actualiza inmediatamente los contadores al leer una o todas las notificaciones.
- Mantiene historial sin borrar filas.
- Deduplica eventos por identificador.
- Separa el almacenamiento local por ID del usuario autenticado.
- No reproduce sonidos por eventos antiguos acumulados.
- Sincroniza contadores entre pestañas del mismo usuario.

## Tiempo real y segundo plano

Se mantuvo Laravel Echo/Reverb y se añadieron controles de reconexión y actualización contra la API. Si el canal en tiempo real no entrega un evento, se realiza una consulta de respaldo cada 60 segundos y otra al volver a la pestaña.

Cuando el usuario concede permiso, el navegador puede mostrar una notificación de escritorio si la pestaña del CRM está abierta pero oculta. El sonido solo se intenta para eventos realmente nuevos y se respeta el bloqueo del navegador; no se promete audio cuando las políticas de reproducción automática lo impiden.

No se incorporó Web Push cerrado con Service Worker porque este entorno no tiene demostrados VAPID, almacenamiento de suscripciones ni un worker persistente. Implementarlo parcialmente habría creado una expectativa falsa de avisos con el navegador cerrado. La solución actual cubre otras pestañas mientras exista una pestaña del CRM abierta y dispone de polling de respaldo.

## Formato monetario de Promesas

Los campos `monto_cancel`, `monto_convenio`, `monto_cuota` y cuotas del cronograma:

- Formatean miles con coma y dos decimales al perder el foco.
- Conservan una edición cómoda y la posición semántica del cursor.
- Normalizan el valor antes de enviarlo (`14,000.00` a `14000.00`).
- Rechazan cero, negativos, texto, agrupaciones incorrectas y más de dos decimales.
- Conservan los valores `old(...)` tras errores.

El backend elimina únicamente separadores de miles válidos antes de aplicar las reglas `numeric`, `min:0.01` y máximo dos decimales. Se conservaron la fecha mínima en zona `America/Lima` para Promesas y el teléfono de nueve dígitos iniciado en 9. CNA continúa admitiendo fechas históricas de pago realizado.

## Rendimiento y confiabilidad

El diagnóstico local confirmó `QUEUE_CONNECTION=sync` y ausencia de migraciones de `jobs`/`failed_jobs`. Por ese motivo no se activó una cola que dependa de un worker permanente no verificado en Hostinger.

Se añadió una alternativa acotada y apagada por defecto:

```dotenv
WORKFLOW_DEFER_MAIL_AFTER_RESPONSE=false
WORKFLOW_PERFORMANCE_LOG_ENABLED=false
WORKFLOW_PERFORMANCE_LOG_CHANNEL=workflow_performance
```

Si se valida en staging, `WORKFLOW_DEFER_MAIL_AFTER_RESPONSE=true` difiere el SMTP hasta después de enviar la respuesta HTTP, sin cambiar la persistencia ni el flujo. Los errores del correo quedan aislados y no revierten ni duplican la solicitud. No ofrece reintentos durables después de terminar el proceso PHP; para eso se requeriría una cola persistente y un cron/worker supervisado.

La instrumentación opcional mide transacción de creación, generación documental, correo y notificación interna/broadcast en `storage/logs/workflow-performance-YYYY-MM-DD.log`. Nunca registra el cuerpo de correos ni información documental completa.

Medición automatizada comparable con `Mail::fake()`:

- Base: 9 pruebas, 108 aserciones, 3.51 s; aproximadamente 0.390 s por prueba.
- Corrección: 11 pruebas, 143 aserciones, 4.27 s; aproximadamente 0.388 s por prueba.

La diferencia local no representa SMTP real. El beneficio de diferir correo debe medirse en staging con idénticas rutas, usuarios y red SMTP antes de mantener la opción activa.

## Procedimiento de medición en staging

1. Mantener la redirección obligatoria hacia una casilla controlada.
2. Activar temporalmente `WORKFLOW_PERFORMANCE_LOG_ENABLED=true` y limpiar la caché de configuración.
3. Medir al menos cinco creaciones y cinco decisiones de cada módulo con el diferimiento desactivado.
4. Activar `WORKFLOW_DEFER_MAIL_AFTER_RESPONSE=true`, limpiar configuración y repetir los mismos casos.
5. Comparar TTFB/tiempo total HTTP y las etapas del log; verificar también la recepción en la casilla de pruebas.
6. Desactivar la telemetría al concluir y conservar o revertir el diferimiento según resultados reales.

## Pruebas ejecutadas

- Pruebas específicas Laravel de CNA, Promesas, correos, notificaciones y broadcast: **27 aprobadas, 272 aserciones**.
- Pruebas JavaScript de formato CNA y Promesas: **8 aprobadas**.
- Suite completa: **261 aprobadas, 2 omitidas, 1,813 aserciones**.
- `npm run build`: aprobado con Vite 5.4.21.
- Laravel Pint sobre los 16 archivos PHP afectados: aprobado.
- `git diff --check`: aprobado.

La suite completa registra 29 fallos exclusivamente en `CcdAqpProductionMigrationV6Test`. Todos ocurren antes de ejecutar el caso porque el usuario local `kprev` no tiene permiso sobre `kp_crm_testing_source` (`SQLSTATE[HY000] [1044]`). Es una limitación preexistente de infraestructura de esa batería CCD y no una regresión de CNA o Promesas. Las demás pruebas CCD que utilizan el entorno disponible pasan.

## Archivos principales modificados

- `app/Support/WorkflowMailer.php`
- `app/Support/WorkflowNotifier.php`
- `app/Support/WorkflowPerformance.php`
- `app/Services/Cna/CnaCreationService.php`
- `app/Services/Cna/CnaWorkflowService.php`
- `app/Services/Promesa/PromesaCreationService.php`
- `app/Services/Promesa/PromesaWorkflowService.php`
- `app/Services/Notification/UserNotificationService.php`
- `app/Http/Controllers/NotificationController.php`
- `app/Http/Requests/StorePromesaRequest.php`
- `resources/js/modules/layout/notifications.js`
- `resources/js/modules/promesas/form.js`
- `resources/js/modules/promesas/money.js`
- `resources/views/components/layout/notifications-bell.blade.php`
- `resources/views/components/promesas/promise-type-fields.blade.php`
- `config/workflow.php`
- `config/logging.php`
- `.env.example`
- Pruebas Feature y JavaScript asociadas.

## Limitaciones pendientes

- Falta la medición HTTP/SMTP real en Hostinger; no se inventaron resultados de red.
- Las notificaciones de escritorio requieren permiso del usuario y una pestaña del CRM abierta.
- Web Push con navegador completamente cerrado requiere una fase independiente con VAPID, suscripciones, Service Worker y estrategia operativa de colas.
- Una cola durable para correos requiere confirmar cron/worker de Hostinger y añadir almacenamiento de jobs y fallos antes de activarla.
