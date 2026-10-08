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
}

export type Role = {
  id: number
  name: string
  protected: boolean
  users_count: number
  /** Si quien pide puede dar este rol a un usuario (rol Titular y techo de privilegios de la API). */
  assignable: boolean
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
