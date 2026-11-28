# Mi tiempo · instrucciones para Claude

Planificador personal de **Jose** (José María Colomina Plasencia): profesor interino de Informática en el IES Augustóbriga (contrato hasta el 31/08/2027), prepara las oposiciones (Informática, previstas en junio de 2027), tiene el canal de YouTube **Sketchingterapia** y quiere hacer deporte y planificar su ocio.
Publicado en **https://tiempo.ekonomai.com** (Hostinger Premium, PHP 8.3, SQLite). Todo en **español**.

## Qué hace

Jose define su horario, sus objetivos semanales (mínimo e ideal) y su agenda; **el planificador coloca solo los bloques** en los huecos libres de esta semana y la siguiente. Él marca cada bloque como hecho o no hecho y puede arrastrarlo (queda fijado). Lo no hecho se recoloca. Se replanifica sola una vez al día y tras cada cambio, de forma estable: los bloques automáticos que siguen siendo válidos no se mueven (`bloques_validos()`); «Reorganizar todo» recoloca desde cero. Borrar un bloque automático lo deja «cancelado»: cuenta para el objetivo de esa semana y su rato queda libre.

Prioridad: preparar clases (víspera de cada día con clase) → mínimos (oposición, deporte, YouTube) → ideales. El orden se cambia en Objetivos.

## Reglas que no se rompen nunca

1. **Ningún dato del alumnado** ni de terceros.
2. **Los datos vivos son de Jose**: bloques hechos o no hechos, bloques fijados, revisiones semanales y estado de los temas. Un paquete no los toca salvo que él lo pida.
3. **Nunca se edita la base de datos de producción a mano.** Datos → paquete (`docs/PARCHES.md`) que Jose revisa y aplica en Ajustes. Software → código en este repositorio.
4. **Probar antes de entregar**, con sus datos (`estado/panel.json`).
5. Explicaciones a Jose: cortas, en español, sin jerga de Linux, con los pasos exactos.
6. La app solo **lee** de sus otros paneles (panel docente: días con clase y festivos; Sketchingterapia: qué vídeo toca). Nunca escribe en ellos.

## Estructura

```
app/                    ← lo que se publica (carpeta del subdominio)
  index.php             enrutador + acciones POST (CSRF en todas)
  install.php           instalador (se borra solo tras instalar)
  estado.php            estado para GitHub (cabecera X-Panel-Token); ejecuta el mantenimiento diario
  nucleo/app.php        núcleo, horas (amin, hm), catálogos. APP_VERSION aquí
  nucleo/schema.php     esquema, TABLAS_DATOS, AJUSTES_DATOS y carga de seed.json
  nucleo/migraciones.php  ESQUEMA_VERSION, migraciones, copias y restaurar
  nucleo/logic.php      tipo de día y franjas libres, clases, objetivos y progreso, citas fijas, conexiones, tiempo, oposición, avisos
  nucleo/planificador.php  planificar(), mantenimiento(), pedir_replan()
  nucleo/parches.php    paquetes (op_*)
  nucleo/estado.php     exportar_datos() y resumen_md()
  nucleo/vistas*.php    vistas (1: plantilla, Hoy, Semana · 2: Agenda, Objetivos, Oposición, Revisión · 3: Ajustes, paquetes)
  seed/seed.json        datos de arranque (tools/generar_seed.py)
tools/                  entorno_pruebas.php, probar_parche.php, planificar.php, generar_seed.py (no se despliegan)
docs/PARCHES.md         formato de los paquetes
parches/                paquetes entregados (AAAA-MM-DD-titulo.json)
estado/                 estado de la app, cada hora (no editar)
```

En el servidor: código en la carpeta del subdominio; datos en `~/domains/ekonomai.com/panel_tiempo_datos/` (panel.sqlite, copias/, sesiones/, parches/, cache_*.json); configuración en `app/nucleo/config.php` (no está en git).

## Modelo

- **Día**: laborable (lun-vie, no festivo, fuera de vacaciones) o libre. Hora de levantarse por día; acostarse = levantarse del día siguiente − sueño (máx. `acostarse_max`); disponible desde `disponible_desde` (laborable) o `empezar_libre`, menos comida (días libres) y cena, hasta acostarse − desconexión.
- `actividades`: objetivo semanal `min_semana`/`ideal_semana` en su unidad (oposición: horas · deporte: sesiones · youtube: vídeos = grabaciones), `duracion`, `max_dia`, `prefs` (JSON).
- `bloques`: lo que sale en el calendario. `origen` auto | manual; `fijado` = 1 → el planificador no lo toca; `estado` pendiente | hecho | no_hecho | cancelado; `para` (fecha de las clases que prepara); `grupo` une grabar → editar → publicar de un vídeo. Pendientes de hace más de 3 días pasan solos a no_hecho.
- `fijos` (agenda: ocio, obligación, personal), `periodos` (vacaciones o sin clases, con objetivos propios), `festivos`, `materias` (minutos por sesión; días si no hay panel docente), `temas` (73), `revisiones` (una por semana), `historial`.
- La semana de instalación cuenta solo la parte que queda (objetivo proporcional).

## Estado actual (léelo SIEMPRE antes de responder o decidir)

`estado/resumen.md` (legible: objetivos de la semana, próximos 14 días bloque a bloque con su id, sin marcar, oposición, avisos, revisiones) y `estado/panel.json` (completo) se actualizan cada hora. Para tenerlo al minuto (GraphQL bloqueado: usa REST):
`gh api -X POST repos/jmcolomina/panel-tiempo/actions/workflows/sincronizar-estado.yml/dispatches -f ref=main`, espera (`gh api "repos/jmcolomina/panel-tiempo/actions/workflows/sincronizar-estado.yml/runs?per_page=1" -q '.workflow_runs[0].status+" "+.workflow_runs[0].conclusion'`) y `git pull`. Si falla, pide a Jose Ajustes → «Descargar copia».

## Cambios de DATOS

1. Actualiza `estado/`. 2. `php tools/entorno_pruebas.php estado/panel.json /tmp/e`; en el paquete, `basado_en` = `ultima_modificacion`.
3. Paquete según `docs/PARCHES.md`. 4. `php tools/probar_parche.php /tmp/e paquete.json`, luego con `--aplicar`, y `php tools/planificar.php /tmp/e` para ver cómo queda la semana.
5. Guárdalo en `parches/`, commit, y envíaselo a Jose con SendUserFile. Él: Ajustes → «Actualizaciones de datos» → subir → revisar → «Aplicar los cambios».

## Cambios de SOFTWARE

1. PHP 8 sin frameworks, SQL con parámetros, `h()` para escapar, CSRF en todo POST, sin JS en línea (CSP), textos en español.
2. Si cambian tablas: `ESQUEMA_VERSION` + paso en `migrar()` (idempotente) + `crear_esquema()`. Tablas nuevas de datos → `TABLAS_DATOS`.
3. Operaciones de paquete nuevas → `docs/PARCHES.md`. Sube `APP_VERSION` y anota en `CHANGELOG.md`.
4. Prueba: `php -l`, entorno con sus datos, `PANEL_SIN_RED=1 PANEL_CONFIG=/tmp/e/config.php php -S 127.0.0.1:8090 -t app` (contraseña `prueba12345`) y capturas con Playwright (Chrome en `/usr/bin/google-chrome`) en escritorio y móvil (390 px). Cuidado con la caché estática de `horario()`, `actividades()` y `dia_info()`: tras guardar datos, usa `pedir_replan()` (replanifica en la página siguiente) en vez de `planificar()` en la misma petición.
5. Push a `main` → «Desplegar Mi tiempo» lo publica por FTP. Los `.htaccess` los crea la app (`asegurar_servidor()`); el FTP de Hostinger no sube archivos con punto ni carpetas llamadas `lib`.
6. Cuéntale a Jose en 2-3 líneas qué cambia y si tiene que hacer algo.

## Ideas pendientes (cuando Jose las pida)

- Registro rápido de horas reales (empezar/terminar) para calibrar duraciones.
- Racha de semanas cumpliendo el mínimo de deporte.
- Avisos en el móvil (notificaciones push) si los quiere.
