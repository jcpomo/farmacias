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

export type SessionData = {
  user: { id: number; name: string; last_name: string | null; email: string; is_superadmin: boolean }
  tenant: { id: number; name: string; status: TenantStatus } | null
  roles: string[]
  permissions: string[]
  pharmacies: { id: number; name: string }[]
  billing: SessionBilling | null
}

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

export type StoredFile = {
  id: number
  category: 'document' | 'avatar'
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
