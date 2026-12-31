export type BillingCancellationPreviewData = {
  ends_at: string
  refund_cents: number
  currency: string
}
export type BillingContractData = {
  number: string
  kind: string
  billing_interval: string | null
  price_cents: number
  currency: string
  credit_usd_cents: number | null
  is_business: boolean
  concluded_at: string
  withdrawal_ends_at: string | null
  cancelled_at: string | null
  withdrawn_at: string | null
  ends_at: string | null
}
export type BillingCreditTopUpData = {
  net_cents: number
  credit_usd_micros: number
}
export type BillingCreditTransactionData = {
  type: string
  amount_usd_micros: number
  paid_cents: number | null
  paid_currency: string | null
  created_at: string
  expires_at: string | null
}
export type BillingDetailsData = {
  company_name: string | null
  vat_id: string | null
  invoice_name: string
  email: string | null
  address: string | null
  country: string | null
  payment_method: BillingPaymentMethodData | null
}
export type BillingOverviewData = {
  credit_top_ups: BillingCreditTopUpData[]
  credit_transactions: BillingCreditTransactionData[]
  contracts: BillingContractData[]
  plan: string
  subscription_status: string | null
  subscription_ends_at: string | null
  subscription_cancelled: boolean
  payment_failed: boolean
  payment_failed_downgrade_at: string | null
  ai_paused: boolean
  ai_paused_reason: string | null
  credit_low: boolean
  ai_requests_running: boolean
  can_manage: boolean
  has_billing_account: boolean
  billing_company_name: string | null
  billing_vat_id: string | null
  billing_country: string | null
  source_keys_used: number
  source_key_limit: number | null
  free_source_key_limit: number
  credit_balance_usd_micros: number
  free_credit_usd_micros: number
  free_credit_expires_at: string | null
  purchased_credit_usd_micros: number
  starter_credit_usd_micros: number
  starter_credit_valid_days: number
  ai_markup_percent: number
  plan_interval: string | null
  currency: string
  credit_currency: string
  credit_price_cents_per_10000_usd: number
  cloud_monthly_price_cents: number
  cloud_yearly_price_cents: number
  terms_version: string
  terms_url: string
  privacy_url: string
  withdrawal_notice_url: string
  terms_url_de: string
  privacy_url_de: string
  withdrawal_notice_url_de: string
  credit_min_cents: number
  credit_max_cents: number
  withdrawal_days: number
  early_start_consent: string
  early_start_consent_de: string
  plan_contract_number: string | null
  support_email: string
  support_phone: string
}
export type BillingPaymentMethodData = {
  type: string
  brand: string | null
  last4: string | null
  exp_month: number | null
  exp_year: number | null
}
export type BillingRedirectData = {
  url: string
}
export type BillingTaxRateData = {
  country: string
  percent: number | null
}
export type ContractDeclarationIntakeData = {
  type: string
  received_at: string
  receipt_sent: boolean
}
export type ContractDeclarationReceiptData = {
  type: string
  outcome: string
  contract_number: string | null
  cancellation_kind: string | null
  requested_effective_date: string | null
  received_at: string
  effective_at: string | null
  refund_due_cents: number | null
  refunded_cents: number | null
  refund_currency: string | null
  receipt_sent: boolean
}
export type DashboardChartData = {
  days: string[]
  series: DashboardProjectSeriesData[]
}
export type DashboardLanguageStatusData = {
  language: string
  translated_keys: number
  total_keys: number
  missing_keys: number
  is_translating: boolean
  qa_errors: number
  qa_warnings: number
}
export type DashboardNeedsSetupCardData = {
  key: string
  count: number
}
export type DashboardNeedsSetupData = {
  cards: DashboardNeedsSetupCardData[]
  projects: DashboardNeedsSetupProjectData[]
  projects_total: number
  projects_needing_setup: number
}
export type DashboardNeedsSetupProjectData = {
  issues: string[]
  project_id: string
  project_name: string
  project_slug: string
  team_slug: string
}
export type DashboardProjectSeriesData = {
  values: number[]
  project_id: string
  project_name: string
  project_slug: string
  team_slug: string
}
export type DashboardProjectStatusData = {
  project_id: string
  project_name: string
  project_slug: string
  team_slug: string
  team_name: string
  default_language: string
  translated_languages: string[]
  total_keys: number
  missing_translations: number
  is_translating: boolean
  qa_errors: number
  qa_warnings: number
  is_starting: boolean
  needs_setup_issues: string[]
  languages: DashboardLanguageStatusData[]
  ai_translation_blocked_reason: string | null
}
export type GithubConnectionCheckData = {
  key: string
  label: string
  status: string
  message: string
}
export type GithubConnectionTestResponseData = {
  checks: GithubConnectionCheckData[]
  ok: boolean
  mode: string
  summary: string
  token_type: string | null
  token_expires_at: string | null
}
export type GlossaryEntryData = {
  senses: GlossarySenseData[]
  source_language: string
  target_language: string
  term: string
  origin: string
}
export type GlossarySenseData = {
  translation: string
  meaning: string | null
}
export type ProjectData = {
  id: string
  name: string
  slug: string
  created_at: string
}
export type ProjectSettingsData = {
  translated_languages: string[]
  target_language_rules: Record<string, string>
  default_language: string
  translation_rules: string
  translation_context: string
  cdn_output_format: string
  cdn_output_transformer: string
  mode: number
  github_repository: string
  github_base_branch: string
  automatic_pr_creation: string
  github_access_token: string
  github_access_token_preview: string
  github_webhook_secret: string
  github_webhook_secret_preview: string
  cli_translations_dir: string
  cli_parser_file: string
  cli_extensions: string
  pr_output_transformer: string
}
export type StarterCreditStatusData = {
  available: boolean
  email_verified: boolean
  team_slug: string | null
  amount_usd_micros: number
  valid_days: number
}
export type TeamAiModelData = {
  id: string
  label: string
  has_price: boolean
}
export type TeamAiModelListData = {
  status: string
  models: TeamAiModelData[]
}
export type TeamAiProviderKeyData = {
  provider: string
  provider_label: string
  model: string | null
  default_model: string
  key_hint: string
  status: string
  added_by: string | null
  added_at: string
  last_used_at: string | null
  rejected_at: string | null
}
export type TeamAiProviderKeySettingsData = {
  available: boolean
  can_manage: boolean
  entitled: boolean
  encrypted_connection: boolean
  post_quantum_connection: boolean | null
  post_quantum_connection_required: boolean
  key: TeamAiProviderKeyData | null
  providers: {
    id: string
    label: string
  }[]
  vault_public_key: string | null
  vault_team_id: string
  vault_operation: {
    id: string
    status: string
  } | null
}
export type TeamAiUsageDailyData = {
  date: string
  requests: number
  failed_requests: number
  team_key_requests: number
  input_tokens: number
  output_tokens: number
  list_price_usd_micros: number
  billed_usd_micros: number
  charged_usd_micros: number | null
}
export type TeamAiUsageData = {
  models: TeamAiUsageModelData[]
  records: TeamAiUsageRecordData[]
  daily: TeamAiUsageDailyData[]
  projects: TeamAiUsageProjectData[]
  month: string
  billing_enabled: boolean
  markup_percent: number
  totals: TeamAiUsageTotalsData
  page: number
  last_page: number
}
export type TeamAiUsageModelData = {
  provider: string
  model: string
  requests: number
  input_tokens: number
  output_tokens: number
  list_price_usd_micros: number
  billed_usd_micros: number
  charged_usd_micros: number | null
}
export type TeamAiUsageProjectData = {
  project_id: number | null
  project_name: string | null
  project_slug: string | null
  requests: number
  failed_requests: number
  team_key_requests: number
  input_tokens: number
  output_tokens: number
  list_price_usd_micros: number
  billed_usd_micros: number
  charged_usd_micros: number | null
}
export type TeamAiUsageRecordData = {
  id: number
  created_at: string
  project_name: string | null
  translation_key: string | null
  language_code: string | null
  feature: string
  provider: string | null
  model: string | null
  processing_mode: string
  credential_source: string
  status: string
  input_tokens: number
  cached_input_tokens: number
  output_tokens: number
  list_price_usd_micros: number
  billed_usd_micros: number
  charged_usd_micros: number | null
}
export type TeamAiUsageTotalsData = {
  requests: number
  failed_requests: number
  team_key_requests: number
  input_tokens: number
  output_tokens: number
  list_price_usd_micros: number
  billed_usd_micros: number
  charged_usd_micros: number | null
}
export type TeamData = {
  id: string
  name: string
  slug: string
  role: undefined | string
  created_at: string
}
export type TeamGithubWebhookDeliveryData = {
  id: string
  project_name: string
  project_slug: string
  delivery_id: string | null
  event: string
  repository: string
  ref: string | null
  branch: string | null
  commit_sha: string | null
  receipt_status: string
  cli_sync_status: string | null
  reason_code: string | null
  message: string | null
  http_status: number
  sync_run_id: string | null
  sync_run_status: string | null
  pull_request_status: string | null
  pull_request_url: string | null
  received_at: string
  completed_at: string | null
}
export type TeamGithubWebhookLogsResponseData = {
  records: TeamGithubWebhookDeliveryData[]
  page: number
  last_page: number
  total: number
}
export type TeamInvitationData = {
  id: string
  uuid: string
  email: string
  role: string
  invited_by: string
  invited_at: string
}
export type TeamInvitationDecisionData = {
  team_slug: string
}
export type TeamInvitationDetailData = {
  id: string
  uuid: string
  email: string
  role: string
  token: string
  team: TeamInvitationTeamData
  inviter: TeamInvitationInviterData
}
export type TeamInvitationInviterData = {
  id: string
  name: string
  email: string
}
export type TeamInvitationTeamData = {
  id: string
  name: string
  slug: string
}
export type TeamMemberData = {
  id: string
  name: string
  email: string
  role: string
  joined_at: string
}
export type TeamTranslationSyncRunLogData = {
  id: string
  project_name: string
  project_slug: string
  source: string
  trigger: string
  delivery_id: string | null
  status: string
  imported_keys_count: number
  changed_keys_count: number
  queued_batches_count: number
  pending_batch_jobs: number
  automatic_pr_creation: string
  github_repository: string
  github_base_branch: string
  pull_request_status: string
  pull_request_url: string | null
  failure_reason: string | null
  created_at: string
  completed_at: string | null
  failed_at: string | null
}
export type TeamTranslationSyncRunsResponseData = {
  records: TeamTranslationSyncRunLogData[]
  page: number
  last_page: number
  total: number
}
export type TranslationKeyData = {
  languages: string[]
  id: string
  key: string
  languages_count: number
  has_context: boolean
  context: string | null
  created_at: string | null
  qa: TranslationQaCountsData[]
  default_translation: string | null
}
export type TranslationKeyDetailData = {
  languages: string[]
  translations: TranslationLanguageData[]
  id: string
  key: string
  languages_count: number
  has_context: boolean
  context: string | null
  created_at: string | null
}
export type TranslationLanguageData = {
  value_history: TranslationValueHistoryData[]
  qa_findings: TranslationQaFindingData[]
  language_code: string
  language_name: string
  value: string
  latest_version: number
  latest_created_at: string | null
  latest_is_ai_translation: boolean
  updated_at: string | null
}
export type TranslationQaCountsData = {
  language: string | null
  errors: number
  warnings: number
}
export type TranslationQaFindingData = {
  id: string
  check: string
  severity: string
  confidence: string
  message: string
  was_correction_attempted: boolean
  is_dismissed: boolean
  source_version: number
  target_version: number
  glossary_entry: GlossaryEntryData | null
}
export type TranslationQuestionData = {
  suggested_answers: string[]
  keys: TranslationQuestionKeyData[]
  kept_languages: string[]
  id: string
  term: string
  question: string
  status: string
  answer: string | null
  answered_by: string | null
  answered_via: string | null
  answered_at: string | null
  affected_translations: number
}
export type TranslationQuestionKeyData = {
  translations: TranslationQuestionTranslationData[]
  id: string
  key: string
  source_value: string
  context: string | null
}
export type TranslationQuestionTranslationData = {
  language_code: string
  value: string
  is_ai_translation: boolean
  effect: string | null
  previous_value: string | null
  answer_value: string | null
}
export type TranslationValueHistoryData = {
  version: number
  created_at: string | null
  value: string
  is_ai_translation: boolean
}
