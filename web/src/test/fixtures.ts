import type {
  AppNotification,
  AuditLog,
  Center,
  CenterInvitationWithUrl,
  CenterListItem,
  CenterOptions,
  Dashboard,
  ErrorReport,
  ErrorReportListItem,
  Incident,
  IncidentAbilities,
  IncidentListItem,
  IncidentTimelineEntry,
  OptionItem,
  Pharmacy,
  SessionData,
  Shipment,
  ShipmentAbilities,
  ShipmentListItem,
  StoredFile,
  TenantUser,
} from '@/lib/api/types'

export function makeAccount(overrides: Partial<SessionData> = {}): SessionData {
  return {
    user: { id: 1, name: 'Ana', last_name: 'López', email: 'ana@farmacia.com', is_superadmin: false },
    two_factor: { enabled: false, required: false },
    tenant: { id: 1, name: 'Farmacia Demo', status: 'active' },
    roles: ['Titular'],
    permissions: [],
    pharmacies: [{ id: 10, name: 'Farmacia Centro' }],
    billing: {
      status: 'active',
      trial_ends_at: null,
      purge_scheduled_at: null,
      limits: { pharmacies: 2, centers: 0, users: 5 },
      usage: { pharmacies: 1, centers: 0, users: 1 },
    },
    ...overrides,
  }
}

export function makePharmacy(overrides: Partial<Pharmacy> = {}): Pharmacy {
  return {
    id: 10,
    name: 'Farmacia Centro',
    nif: 'B12345678',
    pharmacy_number: null,
    address: 'Calle Mayor 1',
    city: 'Valencia',
    province: 'Valencia',
    zip_code: '46001',
    country: 'España',
    phone: '960000000',
    website: null,
    iban: null,
    owner_name: 'Ana',
    owner_last_name: 'López',
    professional_college: null,
    collegiate_number: null,
    owner_phone: null,
    owner_email: null,
    order_manager: null,
    order_manager_phone: null,
    order_manager_email: null,
    order_manager_2: null,
    order_manager_2_phone: null,
    order_manager_2_email: null,
    robot_manager: null,
    robot_manager_phone: null,
    robot_manager_email: null,
    robot_manager_2: null,
    robot_manager_2_phone: null,
    robot_manager_2_email: null,
    has_robot: true,
    has_robot_space: false,
    robot_space_area: 12.5,
    num_technicians: 2,
    num_pharmacists: null,
    has_spd_experience: false,
    num_spd_patients: null,
    current_system: null,
    pharmacy_systems: ['Nixfarma'],
    has_center_management_experience: false,
    users_count: 3,
    created_at: '2026-10-01T10:00:00Z',
    updated_at: '2026-10-01T10:00:00Z',
    ...overrides,
  }
}

export function makeUser(overrides: Partial<TenantUser> = {}): TenantUser {
  return {
    id: 2,
    name: 'Luis',
    last_name: 'Pérez',
    email: 'luis@farmacia.com',
    dni: null,
    phone: null,
    address: null,
    city: null,
    province: null,
    zip_code: null,
    role: 'Farmacéutico',
    pharmacies: [{ id: 10, name: 'Farmacia Centro' }],
    active: true,
    last_login_at: null,
    avatar_url: null,
    has_password: true,
    two_factor_enabled: false,
    created_at: '2026-10-01T10:00:00Z',
    ...overrides,
  }
}

export function makeCenter(overrides: Partial<Center> = {}): Center {
  return {
    id: 5,
    nombre_centro: 'Residencia Los Olivos',
    status: 'active',
    direccion: 'Calle Mayor 10',
    ciudad: 'Valencia',
    provincia: 'Valencia',
    zip: '46001',
    pais: 'España',
    tipos_centro: ['residencia'],
    gestion: 'privada',
    titularidad: 'privada',
    plazas_autorizadas: 50,
    media_ocupacion: 45,
    plazas_ocupadas: 40,
    actividad_sanitaria: true,
    deposito_medicamentos: true,
    servicio_farmacia: false,
    tipologia: ['mayores_autonomos'],
    tipologia_especificar: null,
    numero_plantas: 1,
    camas_por_planta: { planta_baja: 20, planta_1: 30 },
    numero_comedores: 1,
    ubicacion_comedores: ['planta_baja'],
    director: { nombre: 'Marta Ruiz', telefono: '960000001', email: 'direccion@olivos.es' },
    supervisor: { nombre: 'Pedro Gil', telefono: '960000002', email: 'supervision@olivos.es' },
    miembros_equipo_profesional: ['medico'],
    cantidad_medicos: 1,
    medicos: [{ nombre: 'Dra. Sanz', telefono: null, email: null }],
    cantidad_enfermeros: null,
    enfermeros: [],
    cantidad_fisioterapeutas: null,
    fisioterapeutas: [],
    cantidad_terapeutas: null,
    terapeutas: [],
    cantidad_trabajadores_sociales: null,
    trabajadores_sociales: [],
    cantidad_dietistas: null,
    dietistas: [],
    cantidad_otros: null,
    otros: [],
    otros_profesionales_descripcion: null,
    miembros_equipo: ['medico', 'farmaceutico'],
    otros_miembros: null,
    periodicidad_reuniones: 'semanal',
    periodicidad_otras: null,
    dias_semana: ['lunes'],
    horario: { lunes: { inicio: '09:00', fin: '14:00' } },
    sistema_informatico_recetas: true,
    recetas_centro_salud: false,
    nombre_centro_salud: null,
    nivel_coordinacion: 'bueno',
    tiene_espacio_farmacia: true,
    ubicacion_farmacia: ['planta_baja'],
    superficie_farmacia: 12,
    acceso_sanitario: true,
    senalizado: false,
    nevera: true,
    estanterias: true,
    armario_estupefacientes: true,
    libro_estupefacientes: true,
    termometro_ambiente: true,
    termometro_nevera: true,
    mesa_preparacion: true,
    ordenador: true,
    carros_medicacion: false,
    custodia: ['farmacia'],
    sistema_distribucion: ['blisters_sellados'],
    otro_almacen: false,
    donde_otro_almacen: null,
    periodicidad_solicitud: 'semanal',
    cada_cuantos_dias: null,
    urgencia_medicacion: true,
    nombre_responsable_pedidos: 'Lucía Martín',
    cargo_responsable_pedidos: 'Enfermera jefe',
    facturacion_prestacion: 'a_los_usuarios',
    solicitud_oficina: 'correo_electronico',
    especificar_solicitud: null,
    entrega_medicamentos: 'diaria',
    cuantos_dias_entrega: null,
    control_medicacion: ['revisa_conforma'],
    especificar_control_medicacion: null,
    almacenamiento: 'paciente_alfabetico',
    descripcion_almacenamiento: null,
    distribucion_descripcion: null,
    distribucion_sistema_correcto: true,
    medicamentos_identificados: true,
    medicacion_prepara: 'semanal',
    dias_especificar: ['lunes'],
    quien_prepara: 'enfermeria',
    revision_medicacion: 'persona_distinta',
    sistemas_liquidas: false,
    admin_realiza: ['enfermeria'],
    registro_admin: true,
    especificar_registro_admin: 'paciente_toma',
    especificar_registro_admin_valor: null,
    info_registro_admin: ['persona', 'fecha'],
    auto_admin: false,
    especificar_auto_admin: null,
    especificar_auto_admin_valor: null,
    destruccion_medicacion: 'devuelve_farmacia',
    procedimiento: 'archiva_documentacion',
    tiempo_meses: null,
    doc_archivo: ['obtencion'],
    consentimiento: false,
    pharmacies: [{ id: 10, name: 'Farmacia Centro' }],
    technicians: [{ id: 3, name: 'Eva Torres', email: 'eva@farmacia.com', removable: true }],
    avatar_url: null,
    latitude: null,
    longitude: null,
    consent_at: null,
    created_at: '2026-10-01T10:00:00Z',
    updated_at: '2026-10-01T10:00:00Z',
    deleted_at: null,
    can: { update: true, delete: true, manage_documents: true, download_report: true },
    ...overrides,
  }
}

export function makeCenterListItem(overrides: Partial<CenterListItem> = {}): CenterListItem {
  return {
    id: 5,
    nombre_centro: 'Residencia Los Olivos',
    ciudad: 'Valencia',
    provincia: 'Valencia',
    status: 'active',
    plazas_autorizadas: 50,
    plazas_ocupadas: 40,
    avatar_url: null,
    pharmacies: [{ id: 10, name: 'Farmacia Centro' }],
    deleted_at: null,
    ...overrides,
  }
}

const list = (...pairs: [string, string][]): OptionItem[] => pairs.map(([value, label]) => ({ value, label }))

const DIAS: [string, string][] = [
  ['lunes', 'Lunes'],
  ['martes', 'Martes'],
  ['miercoles', 'Miércoles'],
  ['jueves', 'Jueves'],
  ['viernes', 'Viernes'],
  ['sabado', 'Sábado'],
  ['domingo', 'Domingo'],
]

/** El catálogo de `GET /centers/options` tal como lo define el anexo. */
export function makeCenterOptions(): CenterOptions {
  return {
    estados_centro: list(['active', 'Activo'], ['pending', 'Pendiente'], ['inactive', 'Inactivo']),
    tipos_centro: list(
      ['residencia', 'Residencia'],
      ['centro_dia', 'Centro de Día'],
      ['centro_sociosanitario', 'Centro Sociosanitario']
    ),
    publica_privada: list(['publica', 'Pública'], ['privada', 'Privada']),
    tipologias: list(
      ['mayores_autonomos', 'Personas mayores autónomas'],
      ['mayores_diversidad_funcional', 'Personas mayores con diversidad funcional'],
      ['dano_cerebral_adquirido', 'Personas con daño cerebral adquirido'],
      ['menores_65_diversidad_funcional', 'Personas menores de 65 con diversidad funcional intelectual o DCA'],
      ['otros', 'Otros']
    ),
    plantas: list(
      ['planta_baja', 'Planta Baja'],
      ...Array.from({ length: 10 }, (_, index): [string, string] => [`planta_${index + 1}`, `Planta ${index + 1}`])
    ),
    profesiones_centro: list(
      ['medico', 'Médico'],
      ['enfermero', 'Enfermero'],
      ['fisioterapeuta', 'Fisioterapeuta'],
      ['terapeuta_ocupacional', 'Terapeuta Ocupacional'],
      ['trabajador_social', 'Trabajador/a Social'],
      ['dietista', 'Dietista'],
      ['otros', 'Otros']
    ),
    miembros_equipo_interdisciplinar: list(
      ['medico', 'Médico'],
      ['farmaceutico', 'Farmacéutico'],
      ['enfermero', 'Enfermero'],
      ['psicologo', 'Psicólogo'],
      ['trabajador_social', 'Trabajador social'],
      ['dietista', 'Dietista'],
      ['auxiliar_enfermeria', 'Auxiliar de enfermería'],
      ['fisioterapeuta', 'Fisioterapeuta'],
      ['otros', 'Otros']
    ),
    periodicidades_reunion: list(
      ['semanal', 'Semanal'],
      ['quincenal', 'Quincenal'],
      ['mensual', 'Mensual'],
      ['otras', 'Otras']
    ),
    dias_laborables: list(...DIAS.slice(0, 5)),
    dias_semana: list(...DIAS),
    niveles_coordinacion: list(
      ['muy_bueno', 'Muy Bueno'],
      ['bueno', 'Bueno'],
      ['regular', 'Regular'],
      ['malo', 'Malo']
    ),
    lugares_custodia: list(
      ['farmacia', 'Farmacia'],
      ['enfermeria', 'Enfermería'],
      ['comedor', 'Comedor'],
      ['en_planta', 'En planta'],
      ['otros', 'Otros']
    ),
    sistemas_distribucion: list(
      ['dosis_unitarias_24h', 'Dosis Unitarias c/24 horas'],
      ['dosis_unitarias_semanal', 'Dosis Unitarias semanal'],
      ['blisters_sellados', 'Blisters de medicación sellados (sistema Venalink)'],
      ['estuches', 'Estuches de medicación'],
      ['bandejas', 'Bandejas de medicación']
    ),
    periodicidades_solicitud: list(
      ['varias_veces_dia', 'Varias veces al día'],
      ['diaria', 'Diaria'],
      ['semanal', 'Semanal'],
      ['cada_cierta_cantidad_dias', 'Cada cierta cantidad de días']
    ),
    facturaciones_prestacion: list(
      ['al_centro', 'Se facturan como tal al centro'],
      ['a_los_usuarios', 'Se facturan como tal a los usuarios']
    ),
    medios_solicitud: list(
      ['telefono', 'Se realiza por teléfono'],
      ['correo_electronico', 'Correo electrónico'],
      ['sistema_informatico', 'Sistema informático'],
      ['otros_medios', 'Otros medios']
    ),
    frecuencias_entrega: list(
      ['varias_veces_dia', 'Varias veces al día'],
      ['diaria', 'Diaria'],
      ['semanal', 'Semanal'],
      ['varios_dias_semana', 'Varios días a la semana']
    ),
    controles_medicacion: list(
      ['revisa_conforma', 'El centro revisa y conforma la medicación recibida'],
      [
        'responsable_asignado',
        'Existe un responsable asignado a la función de revisión y validación de la medicación recibida',
      ],
      ['registra_incidencias', 'Se registran por escrito las incidencias en el proceso de obtención de medicamentos'],
      ['sistema_archivo', 'Existe un sistema de archivo de pedidos emitidos y recibidos con la oficina de farmacia'],
      ['otros_medios', 'Otros medios']
    ),
    criterios_almacenamiento: list(
      ['especialidades_alfabetico', 'Especialidades farmacéuticas, orden alfabético'],
      [
        'paciente_alfabetico',
        'Paciente, por orden alfabético y especialidades farmacéuticas (cajas individuales por paciente)',
      ],
      ['otro', 'Otro']
    ),
    frecuencias_preparacion: list(
      ['varias_veces_dia', 'Varias veces al día'],
      ['diaria', 'Diaria'],
      ['semanal', 'Semanal'],
      ['varias_veces_semana', 'Varias veces a la semana']
    ),
    preparadores_medicacion: list(
      ['enfermeria', 'Enfermería'],
      ['auxiliar_enfermeria', 'Auxiliar de enfermería'],
      ['tecnico_farmacia', 'Técnico en farmacia']
    ),
    revisiones_medicacion: list(
      [
        'persona_distinta',
        'La medicación se revisa previamente a la distribución por una persona distinta a la que la prepara',
      ],
      ['misma_persona', 'La medicación se revisa previamente a la distribución por la misma persona que la prepara'],
      ['no_se_revisa', 'No se revisa la medicación preparada']
    ),
    administradores_medicacion: list(['enfermeria', 'Enfermería'], ['auxiliar_enfermeria', 'Auxiliar de enfermería']),
    tipos_registro_admin: list(
      ['paciente_toma_medicamento', 'El registro es por paciente, toma y medicamento'],
      ['paciente_toma', 'El registro es por paciente y toma'],
      ['general_por_toma', 'El registro es general por toma'],
      ['otros', 'Otros']
    ),
    info_registro_admin: list(
      ['persona', 'Persona que la ha realizado'],
      ['fecha', 'Fecha'],
      ['hora', 'Hora de la administración'],
      ['dosis_no_administradas', 'Dosis no administradas'],
      ['dosis_no_administradas_causa', 'Dosis no administradas especificando causa o razón']
    ),
    tipos_auto_admin: list(
      ['registro', 'Existe un registro de pacientes en esta situación'],
      ['dispositivo', 'La medicación se prepara en algún dispositivo especial de dosis unitarias'],
      ['orden', 'El médico indica en la orden esta situación'],
      ['otro', 'Otro']
    ),
    destinos_caducada: list(
      ['devuelve_farmacia', 'Se devuelve a la oficina de farmacia'],
      ['tira_directamente', 'Se tira directamente'],
      ['procedimientos_destruccion', 'Existen procedimientos para la destrucción de medicamentos caducados'],
      [
        'empresa_especializada',
        'El centro tiene contratada con empresa especializada la recogida de residuos sanitarios y medicación caducada',
      ]
    ),
    procedimientos_archivo: list(
      ['no_se_archivan', 'No se archivan los registros generados en los procedimientos en relación al medicamento'],
      ['archivan_ordenes_meses', 'Se archivan las órdenes médicas durante cierta cantidad de meses'],
      ['archiva_documentacion', 'Se archiva la documentación generada en los procedimientos de:']
    ),
    documentacion_archivo: list(
      ['obtencion', 'Obtención (hojas de pedido, incidencias, ...)'],
      ['almacenamiento', 'Almacenamiento (gestión de stocks)'],
      ['distribucion', 'Distribución (hojas de elaboración de dosis unitarias, hojas de revisión)'],
      ['administracion', 'Administración (hojas de registro de la administración)']
    ),
  }
}

export function makeCenterInvitation(overrides: Partial<CenterInvitationWithUrl> = {}): CenterInvitationWithUrl {
  return {
    id: 3,
    status: 'pending',
    email: 'direccion@resi.es',
    pharmacies: [{ id: 10, name: 'Farmacia Centro' }],
    expires_at: '2026-10-23T10:00:00+00:00',
    used_at: null,
    revoked_at: null,
    created_at: '2026-10-09T10:00:00+00:00',
    created_by: { id: 1, name: 'Ana López' },
    center: null,
    url: `http://localhost:3000/invitacion-centro/${'a'.repeat(64)}`,
    ...overrides,
  }
}

export const NO_SHIPMENT_ABILITIES: ShipmentAbilities = {
  update: false,
  delete: false,
  publish: false,
  depart: false,
  deliver: false,
  fail: false,
  return: false,
  cancel: false,
  add_temperature: false,
  add_photo: false,
  download_pdf: false,
}

/** Un borrador con una línea, nevera ambiente y conductor, como lo devuelve `GET /shipments/{id}`. */
export function makeShipment(overrides: Partial<Shipment> = {}): Shipment {
  return {
    id: 12,
    uuid: '0b6d3c1e-2f7a-4c55-9a51-3c4b8a1d2e70',
    code: 'ALB-2026-0007',
    type: 'residencia',
    status: 'draft',
    pharmacy: { id: 10, name: 'Farmacia Centro' },
    center: { id: 5, name: 'Residencia Los Olivos', address: 'Calle Mayor 10', city: 'Valencia' },
    driver: { id: 7, name: 'Ana Ruiz', email: 'ana@farmacia.com' },
    scheduled_at: '2026-10-10T08:00:00+00:00',
    departed_at: null,
    arrived_at: null,
    completed_at: null,
    num_packages: 2,
    num_containers: 1,
    container_serials: 'C-1',
    has_food_box: false,
    has_diapers: true,
    other_products: null,
    documentation_included: true,
    has_room_cooler: true,
    room_cooler_serial: 'R-9',
    has_cold_chain_cooler: false,
    cold_chain_cooler_serial: null,
    notes: null,
    items: [
      {
        id: 5,
        position: 0,
        name: 'Omeprazol 20 mg',
        national_code: '123456',
        quantity: 2,
        batch: 'L1',
        expiry_date: '2027-01-31',
        requires_cold_chain: false,
        is_returned: false,
        return_reason: null,
        notes: null,
      },
    ],
    temperature_logs: [],
    temperature_ranges: { room: { min: 15, max: 25 }, cold_chain: { min: 2, max: 8 } },
    signature: null,
    photos: [],
    status_history: [
      {
        id: 1,
        from_status: null,
        to_status: 'draft',
        reason: null,
        changed_at: '2026-10-09T09:00:00+00:00',
        changed_by: { id: 1, name: 'Ana López' },
      },
    ],
    abilities: {
      ...NO_SHIPMENT_ABILITIES,
      update: true,
      delete: true,
      publish: true,
      cancel: true,
      add_temperature: true,
      add_photo: true,
      download_pdf: true,
    },
    created_by: { id: 1, name: 'Ana López' },
    created_at: '2026-10-09T09:00:00+00:00',
    updated_at: '2026-10-09T09:00:00+00:00',
    deleted_at: null,
    ...overrides,
  }
}

export function makeShipmentListItem(overrides: Partial<ShipmentListItem> = {}): ShipmentListItem {
  return {
    id: 12,
    uuid: '0b6d3c1e-2f7a-4c55-9a51-3c4b8a1d2e70',
    code: 'ALB-2026-0007',
    type: 'residencia',
    status: 'pending',
    scheduled_at: '2026-10-10T08:00:00+00:00',
    pharmacy: { id: 10, name: 'Farmacia Centro' },
    center: { id: 5, name: 'Residencia Los Olivos' },
    driver: { id: 7, name: 'Ana Ruiz' },
    items_count: 3,
    created_at: '2026-10-09T09:00:00+00:00',
    deleted_at: null,
    ...overrides,
  }
}

export function makeNotification(overrides: Partial<AppNotification> = {}): AppNotification {
  return {
    id: '9f1c2b7e-1d2a-4c3b-8e4f-000000000001',
    kind: 'shipment.failed',
    title: 'Entrega fallida',
    body: 'ALB-2026-0007 · Residencia Los Olivos',
    url: '/albaranes/12',
    actor: { id: 3, name: 'Luis Gómez' },
    read_at: null,
    created_at: '2026-10-10T08:55:00Z',
    ...overrides,
  }
}

export const NO_INCIDENT_ABILITIES: IncidentAbilities = {
  update: false,
  start: false,
  resolve: false,
  reopen: false,
  comment: false,
  delete: false,
}

/** Adjunto de una incidencia o de un comentario (`FileResource`, categoría `attachment`). */
export function makeAttachment(overrides: Partial<StoredFile> = {}): StoredFile {
  return {
    id: 31,
    category: 'attachment',
    original_name: 'parte.pdf',
    mime: 'application/pdf',
    size: 48213,
    uploaded_by: { id: 9, name: 'Ana Ruiz' },
    created_at: '2026-10-12T10:00:00+00:00',
    ...overrides,
  }
}

export function makeIncidentEntry(overrides: Partial<IncidentTimelineEntry> = {}): IncidentTimelineEntry {
  return {
    id: 40,
    type: 'comment',
    author: { id: 7, name: 'Luis Gil' },
    body: '<p>Voy para allá.</p>',
    status_from: null,
    status_to: null,
    edited_at: null,
    created_at: '2026-10-12T10:30:00+00:00',
    attachments: [],
    can_edit: false,
    can_delete: false,
    ...overrides,
  }
}

/** Una incidencia abierta con un adjunto y un comentario, como la devuelve `GET /incidents/{id}` (contrato 6B-1). */
export function makeIncident(overrides: Partial<Incident> = {}): Incident {
  return {
    id: 12,
    code: 'INC-2026-0003',
    title: 'Nevera de la planta 2 sin frío',
    status: 'open',
    incident_date: '2026-10-12',
    description: '<p>No enfría desde <strong>anoche</strong>.</p>',
    resolution_notes: null,
    resolved_at: null,
    resolved_by: null,
    center: { id: 4, name: 'Residencia Los Olivos', visible: true },
    created_by: { id: 9, name: 'Ana Ruiz' },
    attachments: [makeAttachment()],
    timeline: [makeIncidentEntry()],
    abilities: { update: true, start: true, resolve: true, reopen: false, comment: true, delete: true },
    created_at: '2026-10-12T10:00:00+00:00',
    updated_at: '2026-10-12T10:30:00+00:00',
    ...overrides,
  }
}

export function makeIncidentListItem(overrides: Partial<IncidentListItem> = {}): IncidentListItem {
  return {
    id: 12,
    code: 'INC-2026-0003',
    title: 'Nevera de la planta 2 sin frío',
    status: 'open',
    incident_date: '2026-10-12',
    center: { id: 4, name: 'Residencia Los Olivos' },
    created_by: { id: 9, name: 'Ana Ruiz' },
    comments_count: 2,
    created_at: '2026-10-12T10:00:00+00:00',
    ...overrides,
  }
}

const NO_SHIPMENTS = { draft: 0, pending: 0, in_transit: 0, delivered: 0, failed: 0, returned: 0, cancelled: 0 }

/** `GET /dashboard` del Titular: todos los bloques, con un albarán de hoy y una incidencia pendiente. */
export function makeDashboard(overrides: Partial<Dashboard> = {}): Dashboard {
  return {
    shipments: {
      today: { ...NO_SHIPMENTS, pending: 2, in_transit: 1, delivered: 3 },
      week: { ...NO_SHIPMENTS, draft: 1, pending: 5, in_transit: 1, delivered: 9, failed: 1 },
      in_transit_now: 1,
      upcoming: [
        {
          id: 12,
          code: 'ALB-2026-0007',
          status: 'pending',
          center: { id: 5, name: 'Residencia Los Olivos' },
          scheduled_at: '2026-10-13T08:30:00+00:00',
          driver: { id: 7, name: 'Ana Ruiz' },
        },
      ],
    },
    incidents: {
      open: 2,
      in_progress: 1,
      pending: [
        {
          id: 12,
          code: 'INC-2026-0003',
          title: 'Nevera de la planta 2 sin frío',
          status: 'open',
          center: { id: 4, name: 'Residencia Los Pinos' },
          created_at: '2026-10-12T10:00:00+00:00',
        },
      ],
    },
    counts: { centers: 4, pharmacies: 2, users: 6 },
    ...overrides,
  }
}

/** Registro de auditoría: un albarán que pasa de pendiente a en ruta, hecho por Ana Ruiz. */
export function makeAuditLog(overrides: Partial<AuditLog> = {}): AuditLog {
  return {
    id: 30,
    event: 'shipment.departed',
    event_label: 'Albarán en ruta',
    actor: { id: 7, name: 'Ana Ruiz' },
    subject: { type: 'shipment', id: 12, label: 'ALB-2026-0007' },
    changes: [{ field: 'status', label: 'Estado', old: 'Pendiente', new: 'En ruta' }],
    ip: '203.0.113.5',
    created_at: '2026-10-13T08:15:00+00:00',
    ...overrides,
  }
}

/** Error abierto de la web (navegador) visto 3 veces. */
export function makeErrorReportListItem(overrides: Partial<ErrorReportListItem> = {}): ErrorReportListItem {
  return {
    id: 41,
    source: 'web-browser',
    exception_class: 'Error',
    message: 'Cannot read properties of undefined (reading "name")',
    file: 'https://app.gesfar.test/_next/static/chunks/app.js',
    line: null,
    occurrences: 3,
    status: 'open',
    first_seen_at: '2026-12-20T09:00:00+00:00',
    last_seen_at: '2026-12-21T10:30:00+00:00',
    resolved_at: null,
    ...overrides,
  }
}

/** Ficha del error de `makeErrorReportListItem`, con contexto y pila. */
export function makeErrorReport(overrides: Partial<ErrorReport> = {}): ErrorReport {
  return {
    ...makeErrorReportListItem(),
    trace: 'TypeError: Cannot read properties of undefined\n    at render (app.js:10:5)',
    context: {
      method: null,
      path: '/albaranes/12',
      route: null,
      tenant_id: 5,
      user_id: 9,
      release: 'abc1234',
      user_agent: 'Chrome 120 / Windows',
    },
    occurrences_since_alert: 2,
    last_alerted_at: '2026-12-20T09:00:00+00:00',
    ...overrides,
  }
}
