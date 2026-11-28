# Paquetes de actualización de datos

Archivo `parches/AAAA-MM-DD-titulo.json`. Jose lo sube en Ajustes → «Actualizaciones de datos», ve la lista de cambios y decide. Se aplica en una transacción, antes se hace una copia y después se replanifica sola la semana.

```json
{
  "formato": "tiempo-parche",
  "titulo": "Qué hace, en una línea",
  "descripcion": "Opcional",
  "requiere_version": "1.0.0",
  "basado_en": "<ultima_modificacion de estado/panel.json>",
  "operaciones": [ { "op": "…", … } ]
}
```

| op | Campos | Notas |
|---|---|---|
| `fijo_upsert` / `fijo_borrar` | `clave`, categoria (ocio, obligacion, personal), titulo, fecha, fecha_fin, dia_completo (0/1), inicio, fin (HH:MM), notas | Citas fijas de la agenda. Una nueva necesita titulo y fecha. |
| `bloque_crear` | fecha, inicio, fin o duracion (min), actividad (clases, oposicion, youtube, deporte, ocio, obligacion, personal), subtipo, titulo, notas, fijado (1 por defecto) | Bloque manual: el planificador no lo toca. |
| `bloque_mover` | id, fecha, inicio | Solo pendientes. Queda fijado. |
| `bloque_borrar` | id | Solo pendientes. Uno automático queda «cancelado» (no se repone esa semana y su rato queda libre); uno manual se borra. |
| `actividad` | clave (clases, oposicion, deporte, youtube…) + nombre, color, min_semana, ideal_semana, duracion, max_dia, activa, prefs | `prefs` se mezcla con las actuales. Claves de prefs: franjas, finde_franjas ([["HH:MM","HH:MM"],…]); oposición: partes {practica, temario, programacion} en %; deporte: texto; youtube: exterior_min, interior_min, editar_min, publicar_min, minimo_tipo (exterior/interior), exterior_franjas, interior_franjas, lluvia_max, editar_en_dias. |
| `materia_upsert` | codigo (PSP, SGE, AW, PI, DIG4, DB) + nombre, minutos (por sesión), dias ("1,3"), fin_clases, color, activa | |
| `periodo_upsert` / `periodo_borrar` | `clave`, nombre, tipo (vacaciones, sin_clases), desde, hasta, objetivos {"oposicion":[min,ideal], "deporte":[…], "youtube":[…]}, notas | Vacaciones: días libres. Los objetivos mandan si el periodo cubre 4+ días de la semana. |
| `festivo` / `festivo_borrar` | fecha, descripcion | Se suman a los del panel docente. |
| `tema_upsert` | numero + titulo, estado (pendiente, estudiado, repasado, dominado), notas · o `temas`: [{numero, titulo, …}, …] | No cambies el estado de un tema salvo que Jose lo pida. |
| `ajuste` | clave, valor | Claves: horario (se mezcla: levantarse {"1".."5"}, levantarse_libre, disponible_desde {"1".."5"}, empezar_libre, comida_libre, cena, sueno_min, acostarse_max, desconexion, margen, libre_finde_min), orden_prioridades (lista "actividad:min/ideal"), oposicion_fecha, oposicion_nota, ubicacion {nombre, lat, lon}, curso_inicio, contrato_fin, plan_auto ("1"/"0"), remoto_docente_url, remoto_sketching_url. |

Claves: minúsculas, números y guiones (`boda-paloma-luisma`). Los `id` de bloques y las claves existentes están en `estado/panel.json`.
