export type Paginated<T> = {
  data: T[]
  meta: { current_page: number; per_page: number; total: number; last_page: number }
}

export type TenantStatus = 'active' | 'suspended' | 'cancelled'

export type BillingStatus = 'trialing' | 'active' | 'past_due' | 'expired' | 'complimentary'

export type PlanQuantities = { pharmacies: number; centers: number; users: number }

export type Pricing = {
  currency: string
  tax_percent: number
  unit_amounts: PlanQuantities
  limits: Record<keyof PlanQuantities, { min: number; max: number }>
}

export type BillingSummary = {
  status: BillingStatus
  trial_ends_at: string | null
  billing_blocked_at: string | null
  purge_scheduled_at: string | null
  limits: PlanQuantities
  usage: PlanQuantities
  has_subscription: boolean
  can_checkout: boolean
  can_change_plan: boolean
  card: { brand: string; last4: string } | null
  upcoming_invoice: { amount: number; currency: string; date: string } | null
}

export type SessionBilling = {
  status: BillingStatus
  trial_ends_at: string | null
  purge_scheduled_at: string | null
  limits: PlanQuantities
  /** Uso actual del plan (4A): `centers` cuenta solo los centros activos de todo el cliente. */
  usage: PlanQuantities
}

/**
 * Verificación en dos pasos de la sesión (hito 7, contrato 7A-1). Con `required && !enabled` el token de la sesión es
 * de solo configuración: la API responde 403 `TWO_FACTOR_REQUIRED` a todo salvo `/auth/me`, `/auth/logout` y
 * `/me/two-factor*`.
 */
export type SessionTwoFactor = { enabled: boolean; required: boolean }

export type SessionData = {
  user: { id: number; name: string; last_name: string | null; email: string; is_superadmin: boolean }
  two_factor: SessionTwoFactor
  tenant: { id: number; name: string; status: TenantStatus } | null
  roles: string[]
  permissions: string[]
  pharmacies: { id: number; name: string }[]
  billing: SessionBilling | null
}

/** `POST /me/two-factor`: secreto base32 (para escribirlo a mano) y URI `otpauth://` del QR. */
export type TwoFactorSetup = { secret: string; otpauth_url: string }

/** `POST /me/two-factor/confirm`. `token` solo si se confirmó con el token de solo configuración (la API lo borra). */
export type TwoFactorConfirmation = { recovery_codes: string[]; token: string | null }

export type Tenant = {
  id: number
  name: string
  cif: string | null
  contact_email: string
  contact_phone: string | null
  status: TenantStatus
  notes: string | null
  suspended_at: string | null
  cancelled_at: string | null
  created_at: string
  pharmacies_count: number
  users_count: number
  billing_status: BillingStatus
  trial_ends_at: string | null
  billing_blocked_at: string | null
  purge_scheduled_at: string | null
  limits: PlanQuantities
  has_stripe_customer: boolean
  stripe_customer_url: string | null
}

export type DemoRequestStatus = 'new' | 'contacted' | 'converted' | 'discarded'

export type DemoRequest = {
  id: number
  contact_name: string
  pharmacy_name: string
  email: string
  phone: string
  province: string | null
  num_pharmacies: number | null
  message: string | null
  status: DemoRequestStatus
  internal_notes: string | null
  tenant_id: number | null
  created_at: string
}

export type ErrorReportSource = 'api' | 'web-browser' | 'web-server'

export type ErrorReportStatus = 'open' | 'resolved'

/** Fila del panel «Errores» de plataforma (`GET /platform/error-reports`). */
export type ErrorReportListItem = {
  id: number
  source: ErrorReportSource
  /** `Error` para la web y `Message` para los avisos sin excepción (tareas programadas). */
  exception_class: string
  message: string
  file: string | null
  line: number | null
  occurrences: number
  status: ErrorReportStatus
  first_seen_at: string
  last_seen_at: string
  resolved_at: string | null
}

/** Contexto de la última vez; puede traer claves propias (p. ej. `last_heartbeat_at` del aviso del scheduler). */
export type ErrorReportContext = {
  method?: string | null
  path?: string | null
  route?: string | null
  tenant_id?: number | null
  user_id?: number | null
  release?: string | null
  user_agent?: string | null
  [key: string]: string | number | boolean | null | undefined
}

/** Ficha (`GET`/`PATCH /platform/error-reports/{id}`). */
export type ErrorReport = ErrorReportListItem & {
  trace: string | null
  context: ErrorReportContext | null
  occurrences_since_alert: number
  last_alerted_at: string | null
}

export type StoredFile = {
  id: number
  /** `attachment`: adjuntos de incidencias y de sus comentarios (hito 6B). */
  category: 'document' | 'avatar' | 'attachment'
  original_name: string
  mime: string
  size: number
  uploaded_by: { id: number; name: string } | null
  created_at: string
}

export type Pharmacy = {
  id: number
  name: string
  nif: string | null
  pharmacy_number: string | null
  address: string | null
  city: string | null
  province: string | null
  zip_code: string | null
  country: string | null
  phone: string | null
  website: string | null
  iban: string | null
  owner_name: string | null
  owner_last_name: string | null
  professional_college: string | null
  collegiate_number: string | null
  owner_phone: string | null
  owner_email: string | null
  order_manager: string | null
  order_manager_phone: string | null
  order_manager_email: string | null
  order_manager_2: string | null
  order_manager_2_phone: string | null
  order_manager_2_email: string | null
  robot_manager: string | null
  robot_manager_phone: string | null
  robot_manager_email: string | null
  robot_manager_2: string | null
  robot_manager_2_phone: string | null
  robot_manager_2_email: string | null
  has_robot: boolean
  has_robot_space: boolean
  /** La API lo envía como número (`12.5`). */
  robot_space_area: number | null
  num_technicians: number | null
  num_pharmacists: number | null
  has_spd_experience: boolean
  num_spd_patients: number | null
  current_system: string | null
  pharmacy_systems: string[]
  has_center_management_experience: boolean
  users_count: number
  created_at: string
  updated_at: string
}

export type PharmacyPayload = Omit<Pharmacy, 'id' | 'users_count' | 'created_at' | 'updated_at'>

export type TenantUser = {
  id: number
  name: string
  last_name: string | null
  email: string
  dni: string | null
  phone: string | null
  address: string | null
  city: string | null
  province: string | null
  zip_code: string | null
  /** Nombre del rol (uno por usuario). */
  role: string | null
  pharmacies: { id: number; name: string }[]
  active: boolean
  last_login_at: string | null
  avatar_url: string | null
  /** Si ya creó su contraseña (si no, se le puede reenviar la invitación). */
  has_password: boolean
  /** Verificación en dos pasos activada (hito 7): la trae todo `UserResource` (`/users`, `/users/{id}`, `/me`). */
  two_factor_enabled: boolean
  /** Centros asignados (`center_user`) que ve quien consulta (`[]` sin `centers.view`). En `/users` (listado, ficha, alta y edición); `/auth/me` no la trae. */
  centers?: { id: number; nombre_centro: string }[]
  created_at: string
}

export type UserPayload = {
  name: string
  last_name: string | null
  email: string
  dni: string | null
  phone: string | null
  address: string | null
  city: string | null
  province: string | null
  zip_code: string | null
  role: string
  pharmacy_ids: number[]
  /** Solo si el rol elegido tiene `centers.view_assigned_only`; si no se envía, la API conserva la lista. */
  center_ids?: number[]
}

export type Role = {
  id: number
  name: string
  protected: boolean
  users_count: number
  /** Si quien pide puede dar este rol a un usuario (rol Titular y techo de privilegios de la API). */
  assignable: boolean
  /** Si el rol tiene `centers.view_assigned_only` (técnicos). Viene también sin `roles.manage`. */
  centers_assigned_only: boolean
  /** Ausente si quien pide no tiene `roles.manage`. */
  permissions?: string[]
}

export type PermissionModule = {
  module: string
  label: string
  /** `restriction` es `true` en los permisos `*_assigned_only` («Solo asignados»). */
  permissions: { name: string; label: string; restriction: boolean }[]
}

export type ProfilePayload = {
  name: string
  last_name: string | null
  dni: string | null
  phone: string | null
  address: string | null
  city: string | null
  province: string | null
  zip_code: string | null
}

export type PasswordChangePayload = { current_password: string; password: string; password_confirmation: string }

export type CenterStatus = 'active' | 'pending' | 'inactive'

export type OptionItem = { value: string; label: string }

/** Listas de `config/gesfar/center_options.php` (anexo de la spec del hito 4). */
export type CenterOptionList =
  | 'estados_centro'
  | 'tipos_centro'
  | 'publica_privada'
  | 'tipologias'
  | 'plantas'
  | 'profesiones_centro'
  | 'miembros_equipo_interdisciplinar'
  | 'periodicidades_reunion'
  | 'dias_laborables'
  | 'dias_semana'
  | 'niveles_coordinacion'
  | 'lugares_custodia'
  | 'sistemas_distribucion'
  | 'periodicidades_solicitud'
  | 'facturaciones_prestacion'
  | 'medios_solicitud'
  | 'frecuencias_entrega'
  | 'controles_medicacion'
  | 'criterios_almacenamiento'
  | 'frecuencias_preparacion'
  | 'preparadores_medicacion'
  | 'revisiones_medicacion'
  | 'administradores_medicacion'
  | 'tipos_registro_admin'
  | 'info_registro_admin'
  | 'tipos_auto_admin'
  | 'destinos_caducada'
  | 'procedimientos_archivo'
  | 'documentacion_archivo'

export type CenterOptions = Record<CenterOptionList, OptionItem[]>

export type CenterContact = { nombre: string; telefono: string; email: string }

export type CenterProfessional = { nombre: string; telefono: string | null; email: string | null }

/** Claves: slugs de `dias_semana`; valores en 24 h (`HH:MM`). */
export type CenterSchedule = Partial<Record<string, { inicio: string; fin: string }>>

/** Columnas del anexo. Los si/no son booleanos (null = sin responder) y las opciones, slugs. Las listas llegan siempre como array (`[]` si no aplican). */
export type CenterFields = {
  // Paso 1
  nombre_centro: string
  status: CenterStatus
  direccion: string | null
  ciudad: string | null
  provincia: string | null
  zip: string | null
  pais: string | null
  tipos_centro: string[]
  gestion: string | null
  titularidad: string | null
  plazas_autorizadas: number | null
  media_ocupacion: number | null
  plazas_ocupadas: number | null
  actividad_sanitaria: boolean | null
  deposito_medicamentos: boolean | null
  servicio_farmacia: boolean | null
  // Paso 2
  tipologia: string[]
  tipologia_especificar: string | null
  // Paso 3
  numero_plantas: number | null
  camas_por_planta: Partial<Record<string, number>> | null
  numero_comedores: number | null
  ubicacion_comedores: string[]
  // Paso 4
  director: CenterContact | null
  supervisor: CenterContact | null
  miembros_equipo_profesional: string[]
  cantidad_medicos: number | null
  medicos: CenterProfessional[]
  cantidad_enfermeros: number | null
  enfermeros: CenterProfessional[]
  cantidad_fisioterapeutas: number | null
  fisioterapeutas: CenterProfessional[]
  cantidad_terapeutas: number | null
  terapeutas: CenterProfessional[]
  cantidad_trabajadores_sociales: number | null
  trabajadores_sociales: CenterProfessional[]
  cantidad_dietistas: number | null
  dietistas: CenterProfessional[]
  cantidad_otros: number | null
  otros: CenterProfessional[]
  otros_profesionales_descripcion: string | null
  miembros_equipo: string[]
  otros_miembros: string | null
  periodicidad_reuniones: string | null
  periodicidad_otras: string | null
  dias_semana: string[]
  // Paso 5
  horario: CenterSchedule | null
  sistema_informatico_recetas: boolean | null
  recetas_centro_salud: boolean | null
  nombre_centro_salud: string | null
  nivel_coordinacion: string | null
  // Paso 6
  tiene_espacio_farmacia: boolean | null
  ubicacion_farmacia: string[]
  superficie_farmacia: number | null
  acceso_sanitario: boolean | null
  senalizado: boolean | null
  nevera: boolean | null
  estanterias: boolean | null
  armario_estupefacientes: boolean | null
  libro_estupefacientes: boolean | null
  termometro_ambiente: boolean | null
  termometro_nevera: boolean | null
  mesa_preparacion: boolean | null
  ordenador: boolean | null
  carros_medicacion: boolean | null
  custodia: string[]
  sistema_distribucion: string[]
  otro_almacen: boolean | null
  donde_otro_almacen: string | null
  // Paso 7
  periodicidad_solicitud: string | null
  cada_cuantos_dias: number | null
  urgencia_medicacion: boolean | null
  nombre_responsable_pedidos: string | null
  cargo_responsable_pedidos: string | null
  facturacion_prestacion: string | null
  solicitud_oficina: string | null
  especificar_solicitud: string | null
  entrega_medicamentos: string | null
  cuantos_dias_entrega: number | null
  control_medicacion: string[]
  especificar_control_medicacion: string | null
  almacenamiento: string | null
  descripcion_almacenamiento: string | null
  distribucion_descripcion: string | null
  distribucion_sistema_correcto: boolean | null
  medicamentos_identificados: boolean | null
  medicacion_prepara: string | null
  dias_especificar: string[]
  quien_prepara: string | null
  revision_medicacion: string | null
  sistemas_liquidas: boolean | null
  admin_realiza: string[]
  registro_admin: boolean | null
  especificar_registro_admin: string | null
  especificar_registro_admin_valor: string | null
  info_registro_admin: string[]
  auto_admin: boolean | null
  especificar_auto_admin: string | null
  especificar_auto_admin_valor: string | null
  destruccion_medicacion: string | null
  procedimiento: string | null
  tiempo_meses: number | null
  doc_archivo: string[]
  consentimiento: boolean
}

export type CenterAbilities = { update: boolean; delete: boolean; manage_documents: boolean; download_report: boolean }

export type Center = CenterFields & {
  id: number
  pharmacies: { id: number; name: string }[]
  /** `[]` si quien consulta no tiene `users.view`. `removable`: quien consulta puede quitarlo (si es `false`, la API lo conserva). */
  technicians: { id: number; name: string; email: string; removable: boolean }[]
  avatar_url: string | null
  latitude: number | null
  longitude: number | null
  /** Lo rellena el flujo público (4C). */
  consent_at: string | null
  created_at: string
  updated_at: string
  deleted_at: string | null
  can: CenterAbilities
}

export type CenterListItem = {
  id: number
  nombre_centro: string
  ciudad: string | null
  provincia: string | null
  status: CenterStatus
  plazas_autorizadas: number | null
  plazas_ocupadas: number | null
  avatar_url: string | null
  pharmacies: { id: number; name: string }[]
  deleted_at: string | null
}

/** Cuerpo de `POST /centers` (todos los pasos) o de `PUT /centers/{id}/steps/{n}` (los campos del paso). */
export type CenterStepPayload = Partial<CenterFields> & { pharmacy_ids?: number[] }

export type GeocodeResult = { label: string; latitude: number; longitude: number }

export type CenterInvitationStatus = 'pending' | 'used' | 'expired' | 'revoked'

export type CenterInvitation = {
  id: number
  status: CenterInvitationStatus
  email: string | null
  pharmacies: { id: number; name: string }[]
  expires_at: string
  used_at: string | null
  revoked_at: string | null
  created_at: string
  created_by: { id: number; name: string } | null
  center: { id: number; nombre_centro: string } | null
}

/** Solo al crear o reenviar: la URL con el token no se vuelve a mostrar. */
export type CenterInvitationWithUrl = CenterInvitation & { url: string }

export type CenterInvitationPayload = { pharmacy_ids: number[]; email: string | null }

export type PublicCenterInvitation = {
  tenant_name: string
  pharmacies: { name: string; city: string | null }[]
  expires_at: string
  options: CenterOptions
}

export type ShipmentType = 'residencia' | 'clinica' | 'domicilio'

export type ShipmentStatus = 'draft' | 'pending' | 'in_transit' | 'delivered' | 'failed' | 'cancelled' | 'returned'

export type CoolerType = 'room' | 'cold_chain'

/** Referencia a otro registro en las respuestas de albaranes (`name` de un usuario = nombre y apellidos). */
export type NamedRef = { id: number; name: string }

export type ShipmentListItem = {
  id: number
  uuid: string
  code: string
  type: ShipmentType
  status: ShipmentStatus
  scheduled_at: string | null
  pharmacy: NamedRef
  /** `null` solo en `domicilio`, que la API aún no admite. */
  center: NamedRef | null
  driver: NamedRef | null
  items_count: number
  created_at: string
  deleted_at: string | null
}

export type ShipmentItem = {
  id: number
  position: number
  name: string
  national_code: string | null
  quantity: number
  batch: string | null
  /** `YYYY-MM-DD`. */
  expiry_date: string | null
  requires_cold_chain: boolean
  is_returned: boolean
  return_reason: string | null
  notes: string | null
}

export type ShipmentTemperatureLog = {
  id: number
  cooler_type: CoolerType
  temp_celsius: number
  recorded_at: string
  /** Calculado por la API al guardar con el rango de entonces. */
  is_out_of_range: boolean
  source: 'manual' | 'sensor'
  recorded_by: NamedRef | null
  notes: string | null
}

export type TemperatureRange = { min: number; max: number }

export type ShipmentSignature = {
  signer_name: string
  signer_id_document: string | null
  signed_at: string
  /** La imagen se pide con `GET /files/{file_id}/url`. */
  file_id: number
}

export type ShipmentPhoto = {
  id: number
  file_id: number
  original_name: string
  created_at: string
  uploaded_by: NamedRef | null
}

export type ShipmentStatusChange = {
  id: number
  /** `null` en la creación. */
  from_status: ShipmentStatus | null
  to_status: ShipmentStatus
  reason: string | null
  changed_at: string
  changed_by: NamedRef | null
}

export type ShipmentAbility =
  | 'update'
  | 'delete'
  | 'publish'
  | 'depart'
  | 'deliver'
  | 'fail'
  | 'return'
  | 'cancel'
  | 'add_temperature'
  | 'add_photo'
  | 'download_pdf'

/** Lo que puede hacer quien consulta: permiso + estado + no borrado (contrato 5A). */
export type ShipmentAbilities = Record<ShipmentAbility, boolean>

export type Shipment = {
  id: number
  uuid: string
  code: string
  type: ShipmentType
  status: ShipmentStatus
  pharmacy: NamedRef
  center: (NamedRef & { address: string | null; city: string | null }) | null
  /** `email` solo llega si quien consulta tiene `users.view`. */
  driver: (NamedRef & { email?: string | null }) | null
  scheduled_at: string | null
  departed_at: string | null
  arrived_at: string | null
  completed_at: string | null
  num_packages: number
  num_containers: number
  container_serials: string | null
  has_food_box: boolean
  has_diapers: boolean
  other_products: string | null
  documentation_included: boolean
  has_room_cooler: boolean
  room_cooler_serial: string | null
  has_cold_chain_cooler: boolean
  cold_chain_cooler_serial: string | null
  notes: string | null
  items: ShipmentItem[]
  temperature_logs: ShipmentTemperatureLog[]
  temperature_ranges: Record<CoolerType, TemperatureRange>
  signature: ShipmentSignature | null
  photos: ShipmentPhoto[]
  status_history: ShipmentStatusChange[]
  abilities: ShipmentAbilities
  created_by: NamedRef | null
  created_at: string
  updated_at: string
  deleted_at: string | null
}

export type ShipmentItemPayload = {
  /** Con `id` se actualiza la línea; sin él se crea. Las que no se envían se borran. */
  id?: number
  name: string
  national_code: string | null
  quantity: number
  batch: string | null
  expiry_date: string | null
  requires_cold_chain: boolean
  notes: string | null
}

/** Cuerpo completo de `POST /shipments` y `PUT /shipments/{id}` (no hay actualización parcial). */
export type ShipmentPayload = {
  type: 'residencia' | 'clinica'
  pharmacy_id: number
  center_id: number
  driver_id: number | null
  scheduled_at: string | null
  num_packages: number
  num_containers: number
  container_serials: string | null
  has_food_box: boolean
  has_diapers: boolean
  other_products: string | null
  documentation_included: boolean
  has_room_cooler: boolean
  room_cooler_serial: string | null
  has_cold_chain_cooler: boolean
  cold_chain_cooler_serial: string | null
  notes: string | null
  items: ShipmentItemPayload[]
  publish: boolean
}

/**
 * Aviso de la campana (hito 6A, spec §4.2). `id` es un uuid. `url` es una ruta interna de la web; aun así se comprueba
 * con `internalPath` antes de navegar. Título y texto llegan ya en español.
 */
export type AppNotification = {
  id: string
  kind: string
  title: string
  body: string
  url: string | null
  actor: NamedRef | null
  read_at: string | null
  created_at: string
}

/**
 * Grupos de email (spec 6A §2 y 6B §5). `billing` es `null` si quien consulta no es Titular e `incidents` es `null` si no
 * tiene `incidents.view` (no aplica).
 */
export type NotificationPreferences = { shipments: boolean; billing: boolean | null; incidents: boolean | null }

/** Cuerpo de `PUT /me/notification-preferences`: `billing` e `incidents` solo se envían si la API los ofrece. */
export type NotificationPreferencesPayload = { shipments: boolean; billing?: boolean; incidents?: boolean }

export type IncidentStatus = 'open' | 'in_progress' | 'resolved'

/** Fila de `GET /incidents` (contrato 6B-1). `incident_date` en `YYYY-MM-DD`. */
export type IncidentListItem = {
  id: number
  code: string
  title: string
  status: IncidentStatus
  incident_date: string
  center: NamedRef
  created_by: NamedRef
  /** Solo las entradas `comment` de la línea de tiempo. */
  comments_count: number
  created_at: string
}

export type IncidentEntryType = 'comment' | 'status_changed' | 'resolved' | 'reopened'

/**
 * Entrada de la línea de tiempo. Todas llevan las mismas claves: `body` solo en `comment` y `resolved` (sus notas);
 * `attachments`, `can_edit` y `can_delete` solo tienen contenido en `comment`.
 */
export type IncidentTimelineEntry = {
  id: number
  type: IncidentEntryType
  author: NamedRef
  body: string | null
  status_from: IncidentStatus | null
  status_to: IncidentStatus | null
  edited_at: string | null
  created_at: string
  attachments: StoredFile[]
  can_edit: boolean
  can_delete: boolean
}

export type IncidentAbility = 'update' | 'start' | 'resolve' | 'reopen' | 'comment' | 'delete'

/** Lo que puede hacer quien consulta: permiso + autoría + estado (contrato 6B-1). */
export type IncidentAbilities = Record<IncidentAbility, boolean>

/** Ficha (`GET /incidents/{id}` y respuesta de las acciones). El HTML llega ya saneado por la API. */
export type Incident = {
  id: number
  code: string
  title: string
  status: IncidentStatus
  incident_date: string
  description: string
  resolution_notes: string | null
  resolved_at: string | null
  resolved_by: NamedRef | null
  /** `visible`: quien consulta puede abrir la ficha del centro (enlace). */
  center: NamedRef & { visible: boolean }
  created_by: NamedRef
  attachments: StoredFile[]
  /** De la más antigua a la más reciente. */
  timeline: IncidentTimelineEntry[]
  abilities: IncidentAbilities
  created_at: string
  updated_at: string
}

/** Cuerpo de `PUT /incidents/{id}`; el alta añade `center_id` y `attachments[]` (multipart). */
export type IncidentPayload = { incident_date: string; title: string; description: string }

export type NewIncidentPayload = IncidentPayload & { center_id: number; attachments: File[] }

/** Recuento por estado de `GET /dashboard` (spec 6C §4): todas las claves, también las que valen 0. */
export type ShipmentStatusCounts = Record<ShipmentStatus, number>

/** Albarán de «Albaranes de hoy»: pendiente o en ruta con `scheduled_at` hoy. `center` es `null` si ya no existe. */
export type DashboardShipment = {
  id: number
  code: string
  status: ShipmentStatus
  center: NamedRef | null
  scheduled_at: string
  driver: NamedRef | null
}

export type DashboardShipments = {
  today: ShipmentStatusCounts
  week: ShipmentStatusCounts
  in_transit_now: number
  /** Hasta 5, por hora ascendente. */
  upcoming: DashboardShipment[]
}

export type DashboardIncident = {
  id: number
  code: string
  title: string
  status: IncidentStatus
  center: NamedRef
  created_at: string
}

export type DashboardIncidents = {
  open: number
  in_progress: number
  /** Hasta 5 sin resolver, de la más antigua a la más nueva. */
  pending: DashboardIncident[]
}

/** Cada recuento es `null` sin el permiso de ver ese listado. */
export type DashboardCounts = { centers: number | null; pharmacies: number | null; users: number | null }

/** `GET /dashboard` (spec 6C §4 y plan 6C-2): `shipments` e `incidents` son `null` sin su permiso; `counts` nunca. */
export type Dashboard = {
  shipments: DashboardShipments | null
  incidents: DashboardIncidents | null
  counts: DashboardCounts
}

/** Tipos de ficha de la auditoría (spec 6C §3.1). `auth`: accesos (logins); `tenant`: el propio cliente (hito 7). */
export type AuditSubjectType = 'pharmacy' | 'user' | 'role' | 'center' | 'shipment' | 'incident' | 'auth' | 'tenant'

/** Valor de un cambio: texto, número, sí/no, lista de etiquetas (opciones múltiples) o fecha ISO en UTC. */
export type AuditValue = string | number | boolean | string[] | null

/**
 * Cambio de un registro (spec 6C §3.4): valor anterior y nuevo; un campo sensible que cambió (`redacted`, sin valor); o
 * una lista con lo añadido y lo quitado (nombres).
 */
export type AuditChange =
  | { field: string; label: string; old: AuditValue; new: AuditValue }
  | { field: string; label: string; redacted: true }
  | { field: string; label: string; added: string[]; removed: string[] }

/**
 * Elemento de `GET /audit-logs` (plan 6C-1). `actor` siempre llega: sin usuario, `id: null` y `name` «Invitación
 * pública» o «Desconocido». Los eventos `auth.*` llevan `subject.type = 'auth'` con el id y el nombre del usuario.
 */
export type AuditLog = {
  id: number
  event: string
  event_label: string
  actor: { id: number | null; name: string }
  subject: { type: AuditSubjectType; id: number | null; label: string }
  changes: AuditChange[]
  ip: string | null
  created_at: string
}

/** Elemento de `GET /audit-logs/actors`: autores del cliente, también los borrados. */
export type AuditActor = { id: number; name: string; deleted: boolean }
