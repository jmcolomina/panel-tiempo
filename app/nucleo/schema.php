<?php
/** Esquema de la base de datos y carga de los datos iniciales (seed.json). */
declare(strict_types=1);

/** Tablas de datos (las que se copian, exportan y restauran). */
const TABLAS_DATOS = ['actividades', 'materias', 'bloques', 'fijos', 'periodos', 'festivos', 'temas', 'revisiones', 'historial'];

/** Ajustes que forman parte de los datos (se exportan y los puede cambiar un paquete). */
const AJUSTES_DATOS = ['horario', 'orden_prioridades', 'oposicion_fecha', 'oposicion_nota', 'ubicacion', 'curso_inicio', 'curso_fin', 'contrato_fin', 'plan_auto', 'remoto_docente_url', 'remoto_sketching_url'];

function crear_esquema(PDO $pdo): void
{
    $pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS ajustes (clave TEXT PRIMARY KEY, valor TEXT);
CREATE TABLE IF NOT EXISTS login_intentos (ip TEXT, momento INTEGER);
CREATE TABLE IF NOT EXISTS copias (id INTEGER PRIMARY KEY, creado TEXT, motivo TEXT, archivo TEXT);
CREATE TABLE IF NOT EXISTS importaciones (id INTEGER PRIMARY KEY, creado TEXT, titulo TEXT, resumen TEXT, copia_id INTEGER);

-- Actividades que planifica la app, con su objetivo semanal (mínimo e ideal) y preferencias (JSON)
CREATE TABLE IF NOT EXISTS actividades (
  clave TEXT PRIMARY KEY, nombre TEXT NOT NULL, color TEXT DEFAULT '#6b7280', unidad TEXT DEFAULT 'horas',
  min_semana REAL DEFAULT 0, ideal_semana REAL DEFAULT 0, duracion INTEGER DEFAULT 60, max_dia INTEGER DEFAULT 1,
  prefs TEXT DEFAULT '{}', activa INTEGER DEFAULT 1, orden INTEGER DEFAULT 0);

-- Materias: minutos de preparación (y corrección) por sesión; días con clase si no hay conexión con el panel docente
CREATE TABLE IF NOT EXISTS materias (
  codigo TEXT PRIMARY KEY, nombre TEXT NOT NULL, minutos INTEGER DEFAULT 45, dias TEXT DEFAULT '', fin_clases TEXT, color TEXT DEFAULT '', activa INTEGER DEFAULT 1);

-- Bloques del calendario. origen: auto (planificador) | manual. fijado = 1: el planificador no lo mueve.
-- para: fecha a la que sirve (preparar clases del día X). grupo: une los pasos de un mismo vídeo.
CREATE TABLE IF NOT EXISTS bloques (
  id INTEGER PRIMARY KEY, fecha TEXT NOT NULL, inicio TEXT NOT NULL, fin TEXT NOT NULL, actividad TEXT NOT NULL, subtipo TEXT DEFAULT '',
  titulo TEXT NOT NULL, notas TEXT DEFAULT '', estado TEXT DEFAULT 'pendiente', origen TEXT DEFAULT 'auto', fijado INTEGER DEFAULT 0,
  para TEXT, grupo TEXT, hecho_el TEXT, creado TEXT);
CREATE INDEX IF NOT EXISTS ix_bloques_fecha ON bloques(fecha);
CREATE INDEX IF NOT EXISTS ix_bloques_grupo ON bloques(grupo);

-- Citas fijas: ocio, obligaciones (claustros, evaluaciones…) y asuntos personales. Bloquean ese tiempo.
CREATE TABLE IF NOT EXISTS fijos (
  id INTEGER PRIMARY KEY, clave TEXT UNIQUE, categoria TEXT DEFAULT 'ocio', titulo TEXT NOT NULL, fecha TEXT NOT NULL, fecha_fin TEXT,
  dia_completo INTEGER DEFAULT 0, inicio TEXT DEFAULT '', fin TEXT DEFAULT '', notas TEXT DEFAULT '', creado TEXT);
CREATE INDEX IF NOT EXISTS ix_fijos_fecha ON fijos(fecha);

-- Periodos especiales: vacaciones (días libres) o trabajo sin clases. objetivos: JSON {"oposicion":[min,ideal],…}
CREATE TABLE IF NOT EXISTS periodos (
  id INTEGER PRIMARY KEY, clave TEXT UNIQUE, nombre TEXT NOT NULL, tipo TEXT DEFAULT 'vacaciones', desde TEXT NOT NULL, hasta TEXT NOT NULL,
  objetivos TEXT DEFAULT '{}', notas TEXT DEFAULT '');

CREATE TABLE IF NOT EXISTS festivos (fecha TEXT PRIMARY KEY, descripcion TEXT DEFAULT '');

-- Temario de la oposición
CREATE TABLE IF NOT EXISTS temas (
  numero INTEGER PRIMARY KEY, titulo TEXT DEFAULT '', estado TEXT DEFAULT 'pendiente', notas TEXT DEFAULT '', actualizado TEXT);

-- Revisión semanal (una por semana, clave = lunes)
CREATE TABLE IF NOT EXISTS revisiones (
  semana TEXT PRIMARY KEY, valoracion INTEGER, bien TEXT DEFAULT '', mal TEXT DEFAULT '', cambios TEXT DEFAULT '', cerrada_el TEXT);

CREATE TABLE IF NOT EXISTS historial (id INTEGER PRIMARY KEY, creado TEXT, tipo TEXT DEFAULT '', descripcion TEXT);
SQL);
}

/** Carga seed.json: listas de filas por tabla y un objeto «ajustes». */
function cargar_seed(PDO $pdo, array $s): void
{
    $pdo->beginTransaction();
    $ahora = date('Y-m-d H:i');
    foreach (TABLAS_DATOS as $t) {
        foreach ($s[$t] ?? [] as $r) {
            foreach ($r as $k => $v) {
                if (is_array($v)) {
                    $r[$k] = json_encode($v, JSON_UNESCAPED_UNICODE);
                }
            }
            if ($t === 'fijos') {
                $r += ['creado' => $ahora];
            }
            $cols = array_keys($r);
            $st = $pdo->prepare("INSERT OR REPLACE INTO $t (" . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')');
            $st->execute(array_values($r));
        }
    }
    $set = $pdo->prepare('INSERT OR REPLACE INTO ajustes (clave, valor) VALUES (?, ?)');
    foreach ($s['ajustes'] ?? [] as $k => $v) {
        $set->execute([$k, is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : (string)$v]);
    }
    $pdo->commit();
}
