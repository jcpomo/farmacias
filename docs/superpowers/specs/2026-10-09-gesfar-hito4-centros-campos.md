# Gesfar — Hito 4: catálogo de campos del centro (anexo)

Este documento es el anexo de `2026-10-09-gesfar-hito4-centros-design.md` y la fuente única de las columnas de la tabla `centers`, su validación y sus listas de opciones. La configuración de la API (`config/gesfar/center_options.php`), las reglas de los FormRequest, las migraciones y las etiquetas de la web (`src/i18n/es.ts`) salen de aquí; si algo cambia, se cambia primero aquí. Se porta del asistente de alta de centros de Activadosis (`activadosis_next/src/views/center/create`, esquemas de **alta** `schemas/pasoN`, diccionario `center.step*` de `es.json` y migración `create_centers_table`), con las decisiones y correcciones listadas al final.

**Convenciones de este anexo**

- Los nombres de columna conservan el snake_case en español de Activadosis.
- `Sí/No` = columna `boolean` nullable (`true`/`false`, nunca `'si'`/`'no'`); en la web, radios «Sí» / «No».
- Elección única (radio o select) = columna `string` con el slug; elección múltiple = columna `json` con cast `array` de slugs (sin repetidos, todos de la lista).
- Los slugs son ASCII snake_case estables; las etiquetas son el texto de Activadosis sin el asterisco final (la web marca lo obligatorio por su cuenta).
- Enteros: `unsignedSmallInteger` nullable salvo que se diga otra cosa. Texto corto: `string(255)` salvo que se diga otra cosa. Área de texto: `text`, máx. 5000.
- Todas las columnas son nullable salvo `nombre_centro` y `status` (lo obligatorio lo impone la validación, no la BD, porque los campos ocultos por una condición se guardan como `null`).
- La validación es **la misma** en el alta (cuerpo completo, pasos 1–7) y al editar un paso (solo los campos de ese paso). Las reglas que cruzan pasos usan, al editar un paso suelto, el valor ya guardado del otro paso.
- «Obligatorio: Sí» = `required`; «Condicional» = obligatorio solo si se cumple la condición (ver «Reglas condicionales»); «No» = `nullable`.
- Días: slugs `lunes`, `martes`, `miercoles`, `jueves`, `viernes`, `sabado`, `domingo`.
- Plantas: slugs `planta_baja`, `planta_1` … `planta_10` (etiquetas «Planta Baja», «Planta 1» … «Planta 10»). Las plantas válidas de un centro son `planta_baja` … `planta_{numero_plantas}`.

## Paso 1 — Datos del Centro

| Campo | Tipo BD | Entrada web | Obligatorio | Condición / regla | Opciones |
|---|---|---|---|---|---|
| `nombre_centro` | `string(255)` NOT NULL | Texto — «Nombre de Centro» | Sí | min 2, max 255 | — |
| `status` | `string(20)` NOT NULL, default `active` | Select — «Estado» | Sí | `in:` lista | `estados_centro` |
| `direccion` | `string(255)` | Texto — «Dirección» | No | max 255 | — |
| `ciudad` | `string(255)` | Texto — «Ciudad» | No | max 255 | — |
| `provincia` | `string(255)` | Texto — «Provincia» | No | max 255 | — |
| `zip` | `string(10)` | Texto — «Código Postal» | Sí | min 3, max 10 | — |
| `pais` | `string(255)` | Texto — «País» | No | max 255 | — |
| `tipos_centro` | `json` (array) | Select múltiple — «Tipo de Centro» | Sí | array, min 1 | `tipos_centro` |
| `gestion` | `string(20)` | Radio — «Gestión» | Sí | `in:` lista | `publica_privada` |
| `titularidad` | `string(20)` | Radio — «Titularidad» | Sí | `in:` lista | `publica_privada` |
| `plazas_autorizadas` | `unsignedSmallInteger` | Número — «Nº Plazas autorizadas» | Sí | entero ≥ 0 | — |
| `media_ocupacion` | `unsignedSmallInteger` | Número — «Media de ocupación» | Sí | entero ≥ 0 | — |
| `plazas_ocupadas` | `unsignedSmallInteger` | Número — «Plazas ocupadas actualmente» | Sí | entero ≥ 0 | — |
| `actividad_sanitaria` | `boolean` | Radio Sí/No — «Actividad Sanitaria» (con ayuda: «El centro dispone de autorización sanitaria para la actividad (médica, enfermería y rehabilitación) concedida por la administración sanitaria autonómica») | Sí | boolean | — |
| `deposito_medicamentos` | `boolean` | Radio Sí/No — «Depósito de Medicamentos» (bajo el título «Autorizaciones Sanitarias») | Sí | boolean | — |
| `servicio_farmacia` | `boolean` | Radio Sí/No — «Servicio de Farmacia» (bajo el título «Autorizaciones Sanitarias») | Sí | boolean | — |

Nota: `latitude` y `longitude` (`decimal(10,7)` nullable) existen en la tabla pero no son campos del asistente; se fijan desde el mapa de la ficha. `avatar_path` (logo) se gestiona aparte, con su propio endpoint, y tampoco forma parte del asistente.

**estados_centro**

| valor | etiqueta |
|---|---|
| `active` | Activo |
| `pending` | Pendiente |
| `inactive` | Inactivo |

**tipos_centro**

| valor | etiqueta |
|---|---|
| `residencia` | Residencia |
| `centro_dia` | Centro de Día |
| `centro_sociosanitario` | Centro Sociosanitario |

**publica_privada**

| valor | etiqueta |
|---|---|
| `publica` | Pública |
| `privada` | Privada |

## Paso 2 — Tipología

| Campo | Tipo BD | Entrada web | Obligatorio | Condición / regla | Opciones |
|---|---|---|---|---|---|
| `tipologia` | `json` (array) | Checkboxes — «Tipología del centro:» | Sí | array, min 1 | `tipologias` |
| `tipologia_especificar` | `string(255)` | Texto — «Especificar» (placeholder «Especifique otra tipología») | Condicional | visible y obligatorio si `tipologia` contiene `otros`; max 255 | — |

**tipologias**

| valor | etiqueta |
|---|---|
| `mayores_autonomos` | Personas mayores autónomas |
| `mayores_diversidad_funcional` | Personas mayores con diversidad funcional |
| `dano_cerebral_adquirido` | Personas con daño cerebral adquirido |
| `menores_65_diversidad_funcional` | Personas menores de 65 con diversidad funcional intelectual o DCA |
| `otros` | Otros |

## Paso 3 — Camas y Comedores

| Campo | Tipo BD | Entrada web | Obligatorio | Condición / regla | Opciones |
|---|---|---|---|---|---|
| `numero_plantas` | `unsignedSmallInteger` | Interruptor «Solo planta baja» (ayuda: «Marca esta opción si el centro solo tiene planta baja (sin plantas adicionales)») + Número «Nº de plantas sobre planta baja» (ayuda: «Indica cuántas plantas hay además de la planta baja»), visible si el interruptor está apagado | Sí | entero 0–10; interruptor encendido = 0; apagado exige ≥ 1 | — |
| `camas_por_planta` | `json` (objeto) | Un Número por planta — «Nº camas en {planta}» | Sí | objeto `{planta_slug: entero ≥ 0}` con **exactamente** las claves `planta_baja` … `planta_{numero_plantas}` | `plantas` (claves) |
| `numero_comedores` | `unsignedSmallInteger` | Número — «Nº de comedores» | Sí | entero ≥ 0 | — |
| `ubicacion_comedores` | `json` (array) | Checkboxes — «Ubicación de los comedores:» (una casilla por planta válida) | Condicional | si `numero_comedores` ≥ 1: array min 1, cada valor una planta válida del centro; si es 0: `[]` | `plantas` |

Al reducir `numero_plantas`, la web recorta `camas_por_planta` y quita de `ubicacion_comedores` las plantas que dejan de existir (como Activadosis). La API rechaza (422 en `numero_plantas`) un cambio que deje fuera de rango una planta usada en `ubicacion_farmacia` (paso 6): «Quita antes esa planta de la ubicación de la farmacia».

**plantas** (lista común a los pasos 3 y 6; solo se ofrecen las plantas válidas del centro)

| valor | etiqueta |
|---|---|
| `planta_baja` | Planta Baja |
| `planta_1` | Planta 1 |
| `planta_2` | Planta 2 |
| `planta_3` | Planta 3 |
| `planta_4` | Planta 4 |
| `planta_5` | Planta 5 |
| `planta_6` | Planta 6 |
| `planta_7` | Planta 7 |
| `planta_8` | Planta 8 |
| `planta_9` | Planta 9 |
| `planta_10` | Planta 10 |

## Paso 4 — Equipo

Título del paso en la web: «4. Recursos Humanos y Equipo Interdisciplinar».

| Campo | Tipo BD | Entrada web | Obligatorio | Condición / regla | Opciones |
|---|---|---|---|---|---|
| `director` | `json` (objeto) | Bloque «Figura profesional»: Texto «Nombre y apellidos Director», Texto «Teléfono», Texto «Email» | Sí | objeto `{nombre, telefono, email}`, los tres obligatorios; `nombre` max 255, `telefono` max 30, `email` email RFC max 255 | — |
| `supervisor` | `json` (objeto) | Texto «Nombre y apellidos Supervisor/Coordinador», Texto «Teléfono», Texto «Email» | Sí | igual que `director` | — |
| `miembros_equipo_profesional` | `json` (array) | Checkboxes — «Profesionales del centro» | Sí | array, min 1 | `profesiones_centro` |
| `cantidad_medicos` | `unsignedSmallInteger` | Número — «Cantidad de médicos» | Condicional | visible si `miembros_equipo_profesional` contiene `medico`; entero 0–100 (omitido = 0) | — |
| `medicos` | `json` (array) | Filas «Médico N - Nombre», «Médico N - Teléfono», «Médico N - Email» | Condicional | array de exactamente `cantidad_medicos` filas `{nombre, telefono, email}` (ver regla de filas) | — |
| `cantidad_enfermeros` | `unsignedSmallInteger` | Número — «Cantidad de enfermeros» | Condicional | visible si contiene `enfermero`; entero 0–100 | — |
| `enfermeros` | `json` (array) | Filas «Enfermero N - Nombre/Teléfono/Email» | Condicional | exactamente `cantidad_enfermeros` filas | — |
| `cantidad_fisioterapeutas` | `unsignedSmallInteger` | Número — «Cantidad de fisioterapeutas» | Condicional | visible si contiene `fisioterapeuta`; entero 0–100 | — |
| `fisioterapeutas` | `json` (array) | Filas «Fisioterapeuta N - Nombre/Teléfono/Email» | Condicional | exactamente `cantidad_fisioterapeutas` filas | — |
| `cantidad_terapeutas` | `unsignedSmallInteger` | Número — «Cantidad de terapeutas ocupacionales» | Condicional | visible si contiene `terapeuta_ocupacional`; entero 0–100 | — |
| `terapeutas` | `json` (array) | Filas «Terapeuta Ocupacional N - Nombre/Teléfono/Email» | Condicional | exactamente `cantidad_terapeutas` filas | — |
| `cantidad_trabajadores_sociales` | `unsignedSmallInteger` | Número — «Cantidad de trabajadores sociales» | Condicional | visible si contiene `trabajador_social`; entero 0–100 | — |
| `trabajadores_sociales` | `json` (array) | Filas «Trabajador/a Social N - Nombre/Teléfono/Email» | Condicional | exactamente `cantidad_trabajadores_sociales` filas | — |
| `cantidad_dietistas` | `unsignedSmallInteger` | Número — «Cantidad de dietistas» | Condicional | visible si contiene `dietista`; entero 0–100 | — |
| `dietistas` | `json` (array) | Filas «Dietista N - Nombre/Teléfono/Email» | Condicional | exactamente `cantidad_dietistas` filas | — |
| `cantidad_otros` | `unsignedSmallInteger` | Número — «Cantidad de otros profesionales» | Condicional | visible si contiene `otros`; entero 0–100 | — |
| `otros` | `json` (array) | Filas «Otro N - Nombre/Teléfono/Email» | Condicional | exactamente `cantidad_otros` filas | — |
| `otros_profesionales_descripcion` | `text` | Área de texto — «Especificar otros profesionales» | No | visible si `miembros_equipo_profesional` contiene `otros`; max 5000 | — |
| `miembros_equipo` | `json` (array) | Checkboxes — «Miembros de equipo interdisciplinar:» | Sí | array, min 1 | `miembros_equipo_interdisciplinar` |
| `otros_miembros` | `text` | Área de texto — «Especificar otros miembros» | No | visible si `miembros_equipo` contiene `otros`; max 5000 | — |
| `periodicidad_reuniones` | `string(20)` | Radio — «Periodicidad de las reuniones:» | Sí | `in:` lista | `periodicidades_reunion` |
| `periodicidad_otras` | `string(255)` | Texto — «Especificar periodicidad» | No | visible si `periodicidad_reuniones` = `otras`; max 255 | — |
| `dias_semana` | `json` (array) | Checkboxes — «Día de la semana» | No | visible si `periodicidad_reuniones` ≠ `otras`; array de días laborables | `dias_laborables` |

**Regla de filas de profesionales** (`medicos`, `enfermeros`, `fisioterapeutas`, `terapeutas`, `trabajadores_sociales`, `dietistas`, `otros`): cada fila es `{nombre, telefono, email}`; `nombre` obligatorio (max 255), `telefono` opcional (max 30), `email` opcional (email RFC, max 255). El número de filas debe ser igual a la cantidad correspondiente (con cantidad 0, `[]`).

Correspondencia profesión → columnas: `medico` → `cantidad_medicos`/`medicos`; `enfermero` → `cantidad_enfermeros`/`enfermeros`; `fisioterapeuta` → `cantidad_fisioterapeutas`/`fisioterapeutas`; `terapeuta_ocupacional` → `cantidad_terapeutas`/`terapeutas`; `trabajador_social` → `cantidad_trabajadores_sociales`/`trabajadores_sociales`; `dietista` → `cantidad_dietistas`/`dietistas`; `otros` → `cantidad_otros`/`otros`.

**profesiones_centro**

| valor | etiqueta |
|---|---|
| `medico` | Médico |
| `enfermero` | Enfermero |
| `fisioterapeuta` | Fisioterapeuta |
| `terapeuta_ocupacional` | Terapeuta Ocupacional |
| `trabajador_social` | Trabajador/a Social |
| `dietista` | Dietista |
| `otros` | Otros |

Etiquetas derivadas para la web (plural en «Cantidad de …» y singular en las filas): médicos/Médico, enfermeros/Enfermero, fisioterapeutas/Fisioterapeuta, terapeutas ocupacionales/Terapeuta Ocupacional, trabajadores sociales/Trabajador/a Social, dietistas/Dietista, otros profesionales/Otro.

**miembros_equipo_interdisciplinar**

| valor | etiqueta |
|---|---|
| `medico` | Médico |
| `farmaceutico` | Farmacéutico |
| `enfermero` | Enfermero |
| `psicologo` | Psicólogo |
| `trabajador_social` | Trabajador social |
| `dietista` | Dietista |
| `auxiliar_enfermeria` | Auxiliar de enfermería |
| `fisioterapeuta` | Fisioterapeuta |
| `otros` | Otros |

**periodicidades_reunion**

| valor | etiqueta |
|---|---|
| `semanal` | Semanal |
| `quincenal` | Quincenal |
| `mensual` | Mensual |
| `otras` | Otras |

**dias_laborables**

| valor | etiqueta |
|---|---|
| `lunes` | Lunes |
| `martes` | Martes |
| `miercoles` | Miércoles |
| `jueves` | Jueves |
| `viernes` | Viernes |

## Paso 5 — Atención Médica

Título del paso en la web: «5. Atención Médica y Prestación Farmacéutica».

| Campo | Tipo BD | Entrada web | Obligatorio | Condición / regla | Opciones |
|---|---|---|---|---|---|
| `horario` | `json` (objeto) | Checkboxes de días — «Horario del Médico» + por cada día marcado, Hora «Inicio {Día}» y Hora «Fin {Día}» (bajo «Horario {Día}») | Sí | objeto con al menos 1 clave; claves de `dias_semana`; cada valor `{inicio: "HH:MM", fin: "HH:MM"}` (24 h, `date_format:H:i`), ambos obligatorios y `fin` > `inicio` | `dias_semana` (claves) |
| `sistema_informatico_recetas` | `boolean` | Radio Sí/No — «¿El centro dispone de un sistema informático para emisión de recetas?» | Sí | boolean | — |
| `recetas_centro_salud` | `boolean` | Radio Sí/No — «¿Las recetas se generan por parte de los médicos del centro de salud?» | Sí | boolean | — |
| `nombre_centro_salud` | `string(255)` | Texto — «Nombre del centro de salud» | Condicional | visible y obligatorio si `recetas_centro_salud` = `true`; max 255 | — |
| `nivel_coordinacion` | `string(20)` | Radio — «El nivel de coordinación de la prestación farmacéutica (obtención de recetas) con el centro de salud es:» | Sí | `in:` lista | `niveles_coordinacion` |

Los días con horario son las claves de `horario`; no hay columna de días aparte.

**dias_semana** (lista común a los pasos 5 y 7)

| valor | etiqueta |
|---|---|
| `lunes` | Lunes |
| `martes` | Martes |
| `miercoles` | Miércoles |
| `jueves` | Jueves |
| `viernes` | Viernes |
| `sabado` | Sábado |
| `domingo` | Domingo |

**niveles_coordinacion**

| valor | etiqueta |
|---|---|
| `muy_bueno` | Muy Bueno |
| `bueno` | Bueno |
| `regular` | Regular |
| `malo` | Malo |

## Paso 6 — Farmacia

Título del paso en la web: «6. Recursos disponibles para el servicio de atención farmacéutica».

| Campo | Tipo BD | Entrada web | Obligatorio | Condición / regla | Opciones |
|---|---|---|---|---|---|
| `pharmacy_ids` | — (no es columna: tabla pivote `center_pharmacy`) | Autocompletar múltiple — «Farmacias que atienden al centro» | Sí | array, min 1, sin repetidos; cada id `new TenantExists(Pharmacy::class)` y visible para quien guarda (`Pharmacy::visibleTo`) | farmacias del cliente |
| `tiene_espacio_farmacia` | `boolean` | Radio Sí/No — «El centro dispone de un espacio específico para farmacia» (sección «Espacios») | Sí | boolean | — |
| `ubicacion_farmacia` | `json` (array) | Checkboxes — «Ubicación (planta)» (una casilla por planta válida del paso 3) | Condicional | visible y obligatorio si `tiene_espacio_farmacia` = `true`; array min 1, cada valor una planta válida del centro | `plantas` |
| `superficie_farmacia` | `unsignedSmallInteger` | Número — «Superficie aproximada m²» | No | visible si `tiene_espacio_farmacia` = `true`; entero ≥ 0 | — |
| `acceso_sanitario` | `boolean` | Radio Sí/No — «¿El acceso está limitado al personal sanitario?» | Condicional | visible y obligatorio si `tiene_espacio_farmacia` = `true` | — |
| `senalizado` | `boolean` | Radio Sí/No — «¿Está señalizado?» | Condicional | visible y obligatorio si `tiene_espacio_farmacia` = `true` | — |
| `nevera` | `boolean` | Radio Sí/No — «Nevera» (sección «Equipamiento», subtítulo «Almacén de medicamentos:») | Sí | boolean | — |
| `estanterias` | `boolean` | Radio Sí/No — «Estanterías suficientes para la medicación» | Sí | boolean | — |
| `armario_estupefacientes` | `boolean` | Radio Sí/No — «Armario con seguridad para estupefacientes» | Sí | boolean | — |
| `libro_estupefacientes` | `boolean` | Radio Sí/No — «Libro de contabilidad de estupefacientes» | Sí | boolean | — |
| `termometro_ambiente` | `boolean` | Radio Sí/No — «Termómetro de temperatura ambiente» | Sí | boolean | — |
| `termometro_nevera` | `boolean` | Radio Sí/No — «Termómetro de máximos y mínimos nevera» | Sí | boolean | — |
| `mesa_preparacion` | `boolean` | Radio Sí/No — «Mesa para preparación de medicación» | Sí | boolean | — |
| `ordenador` | `boolean` | Radio Sí/No — «Ordenador» | Sí | boolean | — |
| `carros_medicacion` | `boolean` | Radio Sí/No — «Carros de medicación» | Sí | boolean | — |
| `custodia` | `json` (array) | Checkboxes — «¿Dónde se custodian?» | Sí | array, min 1 | `lugares_custodia` |
| `sistema_distribucion` | `json` (array) | Checkboxes — «Sistema de distribución de medicamentos» | Sí | array, min 1 | `sistemas_distribucion` |
| `otro_almacen` | `boolean` | Radio Sí/No — «¿Existe otro espacio destinado para el almacén de medicación y productos sanitarios?» | Sí | boolean | — |
| `donde_otro_almacen` | `string(255)` | Texto — «¿Dónde?» | No | visible si `otro_almacen` = `true`; max 255 | — |

**lugares_custodia**

| valor | etiqueta |
|---|---|
| `farmacia` | Farmacia |
| `enfermeria` | Enfermería |
| `comedor` | Comedor |
| `en_planta` | En planta |
| `otros` | Otros |

**sistemas_distribucion**

| valor | etiqueta |
|---|---|
| `dosis_unitarias_24h` | Dosis Unitarias c/24 horas |
| `dosis_unitarias_semanal` | Dosis Unitarias semanal |
| `blisters_sellados` | Blisters de medicación sellados (sistema Venalink) |
| `estuches` | Estuches de medicación |
| `bandejas` | Bandejas de medicación |

## Paso 7 — Procedimientos

Título del paso en la web: «7. Procedimientos relacionados con los medicamentos y el material sanitario».

| Campo | Tipo BD | Entrada web | Obligatorio | Condición / regla | Opciones |
|---|---|---|---|---|---|
| **7.1 Obtención** | | | | | |
| `periodicidad_solicitud` | `string(40)` | Radio — «La solicitud de medicamentos a la oficina de farmacia se realiza con periodicidad:» | Sí | `in:` lista | `periodicidades_solicitud` |
| `cada_cuantos_dias` | `unsignedSmallInteger` | Número — «¿Cada cuántos días?» | Condicional | visible y obligatorio si `periodicidad_solicitud` = `cada_cierta_cantidad_dias`; entero 1–365 | — |
| `urgencia_medicacion` | `boolean` | Radio Sí/No — «¿La oficina de farmacia atiende la medicación de urgencia?» | Sí | boolean | — |
| `nombre_responsable_pedidos` | `string(255)` | Texto — «Nombre completo de la persona responsable de la recepción de pedidos» | Sí | max 255 | — |
| `cargo_responsable_pedidos` | `string(255)` | Texto — «Cargo» | Sí | max 255 | — |
| `facturacion_prestacion` | `string(40)` | Radio — «Los medicamentos y material no incluidos en la prestación:» | Sí | `in:` lista | `facturaciones_prestacion` |
| `solicitud_oficina` | `string(40)` | Radio — «La solicitud a la oficina de farmacia:» | Sí | `in:` lista | `medios_solicitud` |
| `especificar_solicitud` | `string(255)` | Texto — «Especificar otros medios» | No | visible si `solicitud_oficina` = `otros_medios`; max 255 | — |
| `entrega_medicamentos` | `string(40)` | Radio — «La entrega de medicamentos en el centro se realiza:» | Sí | `in:` lista | `frecuencias_entrega` |
| `cuantos_dias_entrega` | `unsignedSmallInteger` | Número — «¿Cuántos días?» | No | visible si `entrega_medicamentos` = `varios_dias_semana`; entero 1–7 | — |
| `control_medicacion` | `json` (array) | Checkboxes — «Control de la medicación:» | Sí | array, min 1 | `controles_medicacion` |
| `especificar_control_medicacion` | `string(255)` | Texto — «Especificar otros medios» | Condicional | visible y obligatorio si `control_medicacion` contiene `otros_medios`; max 255 | — |
| `almacenamiento` | `string(40)` | Radio — «El almacenamiento se realiza en base a:» | Sí | `in:` lista | `criterios_almacenamiento` |
| `descripcion_almacenamiento` | `text` | Área de texto — «Describir» | No | visible si `almacenamiento` = `otro`; max 5000 | — |
| **7.2 Distribución** | | | | | |
| `distribucion_descripcion` | `text` | Área de texto — «Describir brevemente el procedimiento de distribución actual de la medicación del centro» | No | max 5000 | — |
| `distribucion_sistema_correcto` | `boolean` | Radio Sí/No — «El sistema de distribución utilizado permite una correcta identificación de los medicamentos» | Sí | boolean | — |
| `medicamentos_identificados` | `boolean` | Radio Sí/No — «Los medicamentos están identificados con el nombre de cada residente» | Sí | boolean | — |
| `medicacion_prepara` | `string(40)` | Radio — «La medicación se prepara:» | Sí | `in:` lista | `frecuencias_preparacion` |
| `dias_especificar` | `json` (array) | Checkboxes — «Especificar días» | Condicional | visible y obligatorio si `medicacion_prepara` ∈ {`semanal`, `varias_veces_semana`}; array min 1 | `dias_semana` |
| `quien_prepara` | `string(40)` | Radio — «La medicación la prepara:» | Sí | `in:` lista | `preparadores_medicacion` |
| `revision_medicacion` | `string(40)` | Radio — «Revisión de la medicación:» | Sí | `in:` lista | `revisiones_medicacion` |
| `sistemas_liquidas` | `boolean` | Radio Sí/No — «¿Existen sistemas de distribución en dosis unitarias para formas orales líquidas?» | Sí | boolean | — |
| **7.3 Administración** | | | | | |
| `admin_realiza` | `json` (array) | Checkboxes — «La administración de medicamentos la realiza:» | Sí | array, min 1 | `administradores_medicacion` |
| `registro_admin` | `boolean` | Radio Sí/No — «¿Existe un registro de la administración del tratamiento farmacológico?» | Sí | boolean | — |
| `especificar_registro_admin` | `string(40)` | Radio — «Especificar tipo de registro» | No | visible si `registro_admin` = `true`; `in:` lista | `tipos_registro_admin` |
| `especificar_registro_admin_valor` | `string(255)` | Texto — «Especificar otros» | No | visible si `registro_admin` = `true` y `especificar_registro_admin` = `otros`; max 255 | — |
| `info_registro_admin` | `json` (array) | Checkboxes — «La información contenida en el registro de la administración es:» | No | visible si `registro_admin` = `true`; array (puede ir vacío) | `info_registro_admin` |
| `auto_admin` | `boolean` | Radio Sí/No — «¿Existen pacientes responsables de la autoadministración de medicamentos?» | Sí | boolean | — |
| `especificar_auto_admin` | `string(40)` | Radio — «Especificar» | Condicional | visible y obligatorio si `auto_admin` = `true`; `in:` lista | `tipos_auto_admin` |
| `especificar_auto_admin_valor` | `string(255)` | Texto — «Especificar otro» | No | visible si `auto_admin` = `true` y `especificar_auto_admin` = `otro`; max 255 | — |
| **7.4 Destrucción** | | | | | |
| `destruccion_medicacion` | `string(40)` | Radio — «La medicación caducada:» | Sí | `in:` lista | `destinos_caducada` |
| **7.5 Archivo** | | | | | |
| `procedimiento` | `string(40)` | Radio — «Procedimiento:» | Sí | `in:` lista | `procedimientos_archivo` |
| `tiempo_meses` | `unsignedSmallInteger` | Número — «Especificar el tiempo en meses» | No | visible si `procedimiento` = `archivan_ordenes_meses`; entero 1–600 | — |
| `doc_archivo` | `json` (array) | Checkboxes — «Especificar cómo se archiva la documentación generada» | Sí | array, min 1 | `documentacion_archivo` |
| `consentimiento` | `boolean` NOT NULL, default `false` | Casilla — «Estoy de acuerdo con la política de privacidad.» (con el texto RGPD) | Condicional | `accepted` (debe ser `true`) solo en el flujo público de invitación; en el asistente interno, `boolean` opcional | — |

**periodicidades_solicitud**

| valor | etiqueta |
|---|---|
| `varias_veces_dia` | Varias veces al día |
| `diaria` | Diaria |
| `semanal` | Semanal |
| `cada_cierta_cantidad_dias` | Cada cierta cantidad de días |

**facturaciones_prestacion**

| valor | etiqueta |
|---|---|
| `al_centro` | Se facturan como tal al centro |
| `a_los_usuarios` | Se facturan como tal a los usuarios |

**medios_solicitud**

| valor | etiqueta |
|---|---|
| `telefono` | Se realiza por teléfono |
| `correo_electronico` | Correo electrónico |
| `sistema_informatico` | Sistema informático |
| `otros_medios` | Otros medios |

**frecuencias_entrega**

| valor | etiqueta |
|---|---|
| `varias_veces_dia` | Varias veces al día |
| `diaria` | Diaria |
| `semanal` | Semanal |
| `varios_dias_semana` | Varios días a la semana |

**controles_medicacion**

| valor | etiqueta |
|---|---|
| `revisa_conforma` | El centro revisa y conforma la medicación recibida |
| `responsable_asignado` | Existe un responsable asignado a la función de revisión y validación de la medicación recibida |
| `registra_incidencias` | Se registran por escrito las incidencias en el proceso de obtención de medicamentos |
| `sistema_archivo` | Existe un sistema de archivo de pedidos emitidos y recibidos con la oficina de farmacia |
| `otros_medios` | Otros medios |

**criterios_almacenamiento**

| valor | etiqueta |
|---|---|
| `especialidades_alfabetico` | Especialidades farmacéuticas, orden alfabético |
| `paciente_alfabetico` | Paciente, por orden alfabético y especialidades farmacéuticas (cajas individuales por paciente) |
| `otro` | Otro |

**frecuencias_preparacion**

| valor | etiqueta |
|---|---|
| `varias_veces_dia` | Varias veces al día |
| `diaria` | Diaria |
| `semanal` | Semanal |
| `varias_veces_semana` | Varias veces a la semana |

**preparadores_medicacion**

| valor | etiqueta |
|---|---|
| `enfermeria` | Enfermería |
| `auxiliar_enfermeria` | Auxiliar de enfermería |
| `tecnico_farmacia` | Técnico en farmacia |

**revisiones_medicacion**

| valor | etiqueta |
|---|---|
| `persona_distinta` | La medicación se revisa previamente a la distribución por una persona distinta a la que la prepara |
| `misma_persona` | La medicación se revisa previamente a la distribución por la misma persona que la prepara |
| `no_se_revisa` | No se revisa la medicación preparada |

**administradores_medicacion**

| valor | etiqueta |
|---|---|
| `enfermeria` | Enfermería |
| `auxiliar_enfermeria` | Auxiliar de enfermería |

**tipos_registro_admin**

| valor | etiqueta |
|---|---|
| `paciente_toma_medicamento` | El registro es por paciente, toma y medicamento |
| `paciente_toma` | El registro es por paciente y toma |
| `general_por_toma` | El registro es general por toma |
| `otros` | Otros |

**info_registro_admin**

| valor | etiqueta |
|---|---|
| `persona` | Persona que la ha realizado |
| `fecha` | Fecha |
| `hora` | Hora de la administración |
| `dosis_no_administradas` | Dosis no administradas |
| `dosis_no_administradas_causa` | Dosis no administradas especificando causa o razón |

**tipos_auto_admin**

| valor | etiqueta |
|---|---|
| `registro` | Existe un registro de pacientes en esta situación |
| `dispositivo` | La medicación se prepara en algún dispositivo especial de dosis unitarias |
| `orden` | El médico indica en la orden esta situación |
| `otro` | Otro |

**destinos_caducada**

| valor | etiqueta |
|---|---|
| `devuelve_farmacia` | Se devuelve a la oficina de farmacia |
| `tira_directamente` | Se tira directamente |
| `procedimientos_destruccion` | Existen procedimientos para la destrucción de medicamentos caducados |
| `empresa_especializada` | El centro tiene contratada con empresa especializada la recogida de residuos sanitarios y medicación caducada |

**procedimientos_archivo**

| valor | etiqueta |
|---|---|
| `no_se_archivan` | No se archivan los registros generados en los procedimientos en relación al medicamento |
| `archivan_ordenes_meses` | Se archivan las órdenes médicas durante cierta cantidad de meses |
| `archiva_documentacion` | Se archiva la documentación generada en los procedimientos de: |

**documentacion_archivo**

| valor | etiqueta |
|---|---|
| `obtencion` | Obtención (hojas de pedido, incidencias, ...) |
| `almacenamiento` | Almacenamiento (gestión de stocks) |
| `distribucion` | Distribución (hojas de elaboración de dosis unitarias, hojas de revisión) |
| `administracion` | Administración (hojas de registro de la administración) |

## Reglas condicionales

Al guardar (alta o edición de un paso), la API **normaliza** los campos ocultos por una condición: un escalar oculto se guarda `null` y una lista oculta se guarda `[]` (array vacío), aunque el cliente envíe un valor. La web los oculta y no los envía. Las condiciones sobre un campo de otro paso usan, al editar un paso suelto, el valor ya guardado.

1. Si `tipologia` contiene `otros` → `tipologia_especificar` obligatorio; si no, `tipologia_especificar` se guarda null.
2. Si `numero_plantas` = `n` → `camas_por_planta` debe tener exactamente las claves `planta_baja` … `planta_n`; `ubicacion_comedores` y `ubicacion_farmacia` solo admiten esas plantas.
3. Si `numero_comedores` ≥ 1 → `ubicacion_comedores` obligatorio (min 1); si no, `ubicacion_comedores` se guarda `[]`.
4. Si `miembros_equipo_profesional` contiene una profesión → su `cantidad_*` admite 0–100 (omitida = 0) y su lista debe tener exactamente esa cantidad de filas (cada `nombre` obligatorio); si no, `cantidad_*` se guarda null y la lista `[]`. Se aplica a: `medico` (`cantidad_medicos`, `medicos`), `enfermero` (`cantidad_enfermeros`, `enfermeros`), `fisioterapeuta` (`cantidad_fisioterapeutas`, `fisioterapeutas`), `terapeuta_ocupacional` (`cantidad_terapeutas`, `terapeutas`), `trabajador_social` (`cantidad_trabajadores_sociales`, `trabajadores_sociales`), `dietista` (`cantidad_dietistas`, `dietistas`), `otros` (`cantidad_otros`, `otros`).
5. Si `miembros_equipo_profesional` contiene `otros` → `otros_profesionales_descripcion` opcional; si no, `otros_profesionales_descripcion` se guarda null.
6. Si `miembros_equipo` contiene `otros` → `otros_miembros` opcional; si no, `otros_miembros` se guarda null.
7. Si `periodicidad_reuniones` = `otras` → `periodicidad_otras` opcional y `dias_semana` se guarda `[]`; si no, `periodicidad_otras` se guarda null y `dias_semana` es opcional (días laborables).
8. Si `recetas_centro_salud` = `true` → `nombre_centro_salud` obligatorio; si no, `nombre_centro_salud` se guarda null.
9. Si `tiene_espacio_farmacia` = `true` → `ubicacion_farmacia` (min 1), `acceso_sanitario` y `senalizado` obligatorios y `superficie_farmacia` opcional; si no, `ubicacion_farmacia` se guarda `[]` y `acceso_sanitario`, `senalizado` y `superficie_farmacia` se guardan null.
10. Si `otro_almacen` = `true` → `donde_otro_almacen` opcional; si no, `donde_otro_almacen` se guarda null.
11. Si `periodicidad_solicitud` = `cada_cierta_cantidad_dias` → `cada_cuantos_dias` obligatorio; si no, `cada_cuantos_dias` se guarda null.
12. Si `solicitud_oficina` = `otros_medios` → `especificar_solicitud` opcional; si no, `especificar_solicitud` se guarda null.
13. Si `entrega_medicamentos` = `varios_dias_semana` → `cuantos_dias_entrega` opcional (1–7); si no, `cuantos_dias_entrega` se guarda null.
14. Si `control_medicacion` contiene `otros_medios` → `especificar_control_medicacion` obligatorio; si no, `especificar_control_medicacion` se guarda null.
15. Si `almacenamiento` = `otro` → `descripcion_almacenamiento` opcional; si no, `descripcion_almacenamiento` se guarda null.
16. Si `medicacion_prepara` ∈ {`semanal`, `varias_veces_semana`} → `dias_especificar` obligatorio (min 1); si no, `dias_especificar` se guarda `[]`.
17. Si `registro_admin` = `true` → `especificar_registro_admin` e `info_registro_admin` opcionales; si no, `especificar_registro_admin` se guarda null e `info_registro_admin` `[]`.
18. Si `registro_admin` = `true` y `especificar_registro_admin` = `otros` → `especificar_registro_admin_valor` opcional; si no, `especificar_registro_admin_valor` se guarda null.
19. Si `auto_admin` = `true` → `especificar_auto_admin` obligatorio; si no, `especificar_auto_admin` se guarda null.
20. Si `auto_admin` = `true` y `especificar_auto_admin` = `otro` → `especificar_auto_admin_valor` opcional; si no, `especificar_auto_admin_valor` se guarda null.
21. Si `procedimiento` = `archivan_ordenes_meses` → `tiempo_meses` opcional (1–600); si no, `tiempo_meses` se guarda null.
22. Si el alta llega por el flujo público de invitación → `consentimiento` obligatorio y `true`; si no (asistente interno), `consentimiento` es opcional y se guarda `false` si no se envía.

## Notas de migración desde Activadosis

**Bugs corregidos**

- `especificarRegistroAdminValor` se enviaba desde la web pero no tenía columna en `centers` y se perdía: ahora existe `especificar_registro_admin_valor` (`string(255)`).
- Los días del médico (`diasMedico`) no tenían columna y se reconstruían con `Object.keys(horario)`: en Gesfar no hay `dias_medico`; los días son las claves de `horario`. Además, `horario` solo validaba el formato `HH:MM`; ahora se exige `fin` > `inicio` y claves de la lista `dias_semana`.
- Los si/no se guardaban mezclados: unas columnas `boolean` (con `default(false)`, que convertía «sin responder» en «No») y otras `enum('si','no')`, y el informe y la precarga los evaluaban por truthiness. Ahora todos son `boolean` nullable (null = sin responder).
- Los contadores `cantidad_*` eran `string`: ahora `unsignedSmallInteger`. `tiempo_meses` era `string`: ahora entero (1–600).
- `descripcion_almacenamiento` era `string` pese a ser un área de texto: ahora `text` (max 5000), igual que `otros_profesionales_descripcion` y `otros_miembros`.
- Las opciones se guardaban como el texto visible en español (algunas con dos puntos finales, p. ej. `Otros medios:`, `Otro:`), y unos radios guardaban un texto distinto de su etiqueta (p. ej. `Por persona distinta`, `Procedimientos de destrucción`, `por paciente y toma`). Ahora todo se guarda con slugs estables y las etiquetas salen de este anexo.
- Los esquemas de edición de Activadosis eran laxos (casi todo opcional): en Gesfar el alta y la edición de un paso aplican las mismas reglas.
- Los campos ocultos por una condición podían quedarse con valores antiguos (p. ej. `periodicidad_otras` tras cambiar a `semanal`): ahora la API los normaliza a null o `[]`.

**Desviaciones respecto a la fuente**

- Eliminados: `group_id`, `zone_id`, `subgroup_id` (y los selects «Grupo», «Zona», «Subgrupo» del paso 1), `private_files` («Documentos Privados»: en Gesfar los documentos van en la tabla `files` desde la ficha), `avatar` (sustituido por `avatar_path`, gestionado aparte).
- Eliminados del paso 7 los campos de texto libre de la oficina de farmacia (`nombre_oficina_farmacia`, `direccion_farmacia`, `ciudad_farmacia`, `zip_farmacia`, `titular_farmacia`): se sustituyen por `pharmacy_ids` (min 1, pivote `center_pharmacy`) y se piden en el paso 6 — Farmacia.
- `status` sigue en el paso 1 (como en Activadosis), con `active` por defecto.
- `camas_por_planta` pasa de array posicional de cadenas a objeto `{planta_slug: entero}`; `ubicacion_comedores` y `ubicacion_farmacia` usan los slugs `planta_*`. En el paso 6 Activadosis ofrecía «Planta Baja»…«Planta 6» si no había plantas definidas; en Gesfar solo se ofrecen las plantas válidas del centro (siempre existe al menos `planta_baja`).
- `numero_plantas` se limita a 0–10 (Activadosis lo limitaba solo en el input de la web).
- `ubicacion_comedores`: Activadosis exigía al menos una ubicación incluso con 0 comedores; en Gesfar solo se exige si `numero_comedores` ≥ 1.
- Obligatoriedad tomada de la etiqueta con asterisco aunque el esquema de alta la dejaba opcional: `ubicacion_farmacia`, `acceso_sanitario`, `senalizado` (si hay espacio de farmacia), `cada_cuantos_dias`, `especificar_control_medicacion`, `dias_especificar`, `especificar_auto_admin` (bajo su condición) y `nombre_responsable_pedidos`, `cargo_responsable_pedidos` (siempre). `nombre_centro_salud` pasa a obligatorio si `recetas_centro_salud` = `true`, como indicaba el comentario del esquema.
- El resto de campos «especificar» sin asterisco ni regla en el esquema de alta siguen opcionales: `otros_profesionales_descripcion`, `otros_miembros`, `periodicidad_otras`, `donde_otro_almacen`, `especificar_solicitud`, `cuantos_dias_entrega`, `descripcion_almacenamiento`, `especificar_registro_admin`, `especificar_registro_admin_valor`, `info_registro_admin`, `especificar_auto_admin_valor`, `tiempo_meses`.
- `director` y `supervisor`: además de obligatorios, `email` se valida como email (Activadosis solo exigía que no estuviera vacío). En las filas de profesionales, el email opcional también se valida como email.
- Profesionales: se añade el tope 0–100 a cada `cantidad_*` y la regla «filas = cantidad», que Activadosis solo imponía desde la web.
- `doc_archivo` sigue siendo obligatorio (min 1) y visible siempre, como en Activadosis, aunque la opción `archiva_documentacion` de `procedimiento` termine en «de:».
- `custodia` incluye `otros` sin campo para especificarlo, como en la fuente.
- `consentimiento`: obligatorio (`true`) solo en el flujo público de invitación; en el asistente interno es opcional (Activadosis lo revisaba a mano al enviar).
- Rangos añadidos donde la fuente no los tenía: `cada_cuantos_dias` 1–365, `cuantos_dias_entrega` 1–7, `tiempo_meses` 1–600, `zip` max 10, teléfonos max 30.
- Erratas corregidas en etiquetas: «Cada cierta cantidad de día» → «Cada cierta cantidad de días»; «Se registra por escrito las incidencias…» → «Se registran por escrito las incidencias…»; «Especificar como se archiva…» → «Especificar cómo se archiva…». Se quitan los asteriscos y los dos puntos finales de opción («Otros medios:», «Otro:»).
