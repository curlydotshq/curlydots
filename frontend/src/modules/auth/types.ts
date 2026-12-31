export default interface User {
  id: number
  public_id: string
  name: string
  email: string
  avatar?: string
  email_verified_at: string | null
  two_factor_confirmed_at: string | null
  is_superadmin: boolean
  billing_enabled: boolean
  has_password: boolean
  translation_qa_emails: boolean
  created_at: string
  updated_at: string
}
