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
