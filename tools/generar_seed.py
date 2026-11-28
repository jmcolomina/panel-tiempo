#!/usr/bin/env python3
"""Genera app/seed/seed.json (datos de arranque de Mi tiempo).
Uso: python3 tools/generar_seed.py [ruta al estado/panel.json del panel docente]
Con el estado del panel docente se cargan los días de clase de cada materia y los festivos."""
import json, sys, os

docente = sys.argv[1] if len(sys.argv) > 1 else None
d = json.load(open(docente)) if docente and os.path.exists(docente) else {}

horario = {
    "levantarse": {"1": "08:00", "2": "06:15", "3": "08:00", "4": "06:15", "5": "06:15"},
    "levantarse_libre": "08:00",
    "disponible_desde": {"1": "17:00", "2": "17:00", "3": "17:00", "4": "17:00", "5": "17:00"},
    "empezar_libre": "09:30",
    "comida_libre": ["14:00", "16:30"],
    "cena": ["21:00", "21:45"],
    "sueno_min": 450, "acostarse_max": "23:00", "desconexion": 30, "margen": 10, "libre_finde_min": 240,
}

actividades = [
    {"clave": "clases", "nombre": "Preparar clases", "color": "#2f6fb0", "unidad": "horas", "min_semana": 0, "ideal_semana": 0, "duracion": 60, "max_dia": 1,
     "prefs": {"franjas": [["17:00", "20:00"]]}, "orden": 1},
    {"clave": "oposicion", "nombre": "Oposición", "color": "#7a4fb5", "unidad": "horas", "min_semana": 5, "ideal_semana": 10, "duracion": 60, "max_dia": 2,
     "prefs": {"franjas": [["17:00", "21:00"]], "finde_franjas": [["09:30", "13:30"], ["16:30", "20:00"]],
               "partes": {"practica": 60, "temario": 30, "programacion": 10}}, "orden": 2},
    {"clave": "deporte", "nombre": "Deporte", "color": "#2f9e6b", "unidad": "sesiones", "min_semana": 3, "ideal_semana": 5, "duracion": 60, "max_dia": 1,
     "prefs": {"franjas": [["19:00", "21:00"]], "finde_franjas": [["10:00", "13:30"], ["17:00", "20:00"]], "texto": "pesas · bici estática · saco"}, "orden": 3},
    {"clave": "youtube", "nombre": "YouTube", "color": "#d64541", "unidad": "videos", "min_semana": 1, "ideal_semana": 2, "duracion": 90, "max_dia": 1,
     "prefs": {"exterior_min": 150, "interior_min": 90, "editar_min": 60, "publicar_min": 15, "minimo_tipo": "exterior",
               "exterior_franjas": [["09:30", "14:00"], ["15:30", "20:30"]], "interior_franjas": [["19:00", "21:00"], ["17:00", "19:00"]],
               "lluvia_max": 40, "editar_en_dias": 3}, "orden": 4},
    {"clave": "ocio", "nombre": "Ocio", "color": "#d99a1e", "unidad": "horas", "orden": 5},
    {"clave": "obligacion", "nombre": "Obligación", "color": "#6b7280", "unidad": "horas", "orden": 6},
    {"clave": "personal", "nombre": "Personal", "color": "#8a8f98", "unidad": "horas", "orden": 7},
]

# Materias: minutos de preparación y corrección por sesión; días y fin de clases del curso 2026/27
materias = [
    {"codigo": "PSP", "nombre": "Programación de Servicios y Procesos (2º DAM)", "minutos": 60, "fin_clases": "2027-03-17"},
    {"codigo": "SGE", "nombre": "Sistemas de Gestión Empresarial (2º DAM)", "minutos": 60, "fin_clases": "2027-03-17"},
    {"codigo": "AW", "nombre": "Aplicaciones Web (2º SMR)", "minutos": 45, "fin_clases": "2027-06-09"},
    {"codigo": "PI", "nombre": "Proyecto Intermodular (2º SMR)", "minutos": 30, "fin_clases": "2027-04-08"},
    {"codigo": "DIG4", "nombre": "Digitalización (4º ESO)", "minutos": 30, "fin_clases": "2027-06-18"},
    {"codigo": "DB", "nombre": "Digitalización Básica (1º ESO)", "minutos": 30, "fin_clases": "2027-06-18"},
]
dias = {"PSP": "5", "SGE": "2,4", "AW": "1,5", "PI": "4", "DIG4": "1,2,3", "DB": "3,4"}
if d.get("horario") and d.get("materias"):
    cod = {m["id"]: m["codigo"] for m in d["materias"]}
    calc = {}
    for h in d["horario"]:
        if h.get("tipo") == "clase" and h.get("materia_id") in cod:
            calc.setdefault(cod[h["materia_id"]], set()).add(str(h["dia"]))
    dias.update({k: ",".join(sorted(v)) for k, v in calc.items()})
for m in materias:
    m["dias"] = dias.get(m["codigo"], "")

festivos = [{"fecha": f["fecha"], "descripcion": f["descripcion"]} for f in d.get("festivos", [])]

obj_vac = {"oposicion": [10, 15], "deporte": [4, 5], "youtube": [2, 3]}
periodos = [
    {"clave": "navidad-2026", "nombre": "Navidad", "tipo": "vacaciones", "desde": "2026-12-23", "hasta": "2027-01-07", "objetivos": obj_vac},
    {"clave": "semana-santa-2027", "nombre": "Semana Santa", "tipo": "vacaciones", "desde": "2027-03-22", "hasta": "2027-03-29", "objetivos": obj_vac},
    {"clave": "junio-sin-clases-2027", "nombre": "Final de curso (sin clases)", "tipo": "sin_clases", "desde": "2027-06-21", "hasta": "2027-06-30", "objetivos": {}},
    {"clave": "verano-2027", "nombre": "Verano", "tipo": "vacaciones", "desde": "2027-07-01", "hasta": "2027-08-31", "objetivos": {"deporte": [4, 5], "youtube": [2, 3]}},
]

temas = [{"numero": i, "titulo": "", "estado": "pendiente"} for i in range(1, 74)]

seed = {
    "actividades": actividades, "materias": materias, "festivos": festivos, "periodos": periodos, "temas": temas,
    "ajustes": {
        "horario": horario,
        "orden_prioridades": ["oposicion:min", "deporte:min", "youtube:min", "oposicion:ideal", "deporte:ideal", "youtube:ideal"],
        "oposicion_fecha": "2027-06-19",
        "oposicion_nota": "Previsión: junio de 2027 (fecha aproximada; cámbiala cuando salga la convocatoria). Objetivo principal: entrar en las listas de interinos. "
                          "Si se elimina el requisito de aprobar el práctico para entrar en listas, revisar el reparto entre partes (ahora 60 % práctica).",
        "ubicacion": {"nombre": "Cáceres", "lat": 39.4753, "lon": -6.3724},
        "curso_inicio": "2026-09-24", "contrato_fin": "2027-08-31", "plan_auto": "1",
        "remoto_docente_url": "https://panel.ekonomai.com", "remoto_sketching_url": "https://panel.sketchingterapia.com",
    },
}
dest = os.path.join(os.path.dirname(__file__), "..", "app", "seed", "seed.json")
json.dump(seed, open(dest, "w"), ensure_ascii=False, indent=1)
print("seed.json:", {k: len(v) for k, v in seed.items() if isinstance(v, list)}, "dias:", dias)
