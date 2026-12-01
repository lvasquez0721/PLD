# QA · Despliegue Gestor de Activos

Reporte de pruebas de aceptación ejecutadas en producción el 27/11/2026.

- `Reporte_Pruebas_Produccion_Gestor_Activos.docx` — versión editable.
- `Reporte_Pruebas_Produccion_Gestor_Activos.pdf` — versión para distribución.
- `capturas/` — capturas de pantalla usadas en el reporte.
- `evidencia/` — resultados JSON de las pruebas de RH, TI y tickets.

## Resultado

Los flujos de Recursos Humanos, Tecnologías de la Información, Colaborador y Coordinador TI finalizaron correctamente. Se validaron:

- Autenticación y permisos por rol.
- Expedientes, documentos y catálogo.
- Activos, facturas y actas responsivas.
- Accesos al SITE y bitácora.
- Ciclo completo de ticket: creación, asignación, atención, VoBo, liberación, confirmación y cierre.
- Rechazo de VoBo y cierre por no procede.
- SMTP, SPF, DKIM, DMARC y worker de cola.
- Limpieza de datos temporales y restauración de conteos.

## Consideraciones

- El dominio usa Google Workspace como MX; el buzón de cPanel `activos@tlalocseguros.com` se usa para envío/autenticación, no para recepción local.
- Los usuarios demo conservan la contraseña `password`; deben cambiarse o desactivarse.
- El certificado Let's Encrypt vence el 25/02/2027.
