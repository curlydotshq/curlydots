<template>
  <AppPage title="Billing">
    <Message class="page-message" v-if="notice" :severity="notice.severity" closable @close="dismissNotice">{{
      notice.text
    }}</Message>
    <Message class="page-message" v-if="actionError" severity="error" closable @close="actionError = null">{{
      actionError
    }}</Message>

    <div v-if="isPending" class="page-state"><ProgressSpinner /></div>
    <div v-else-if="isError || !billing" class="page-state" role="alert">
      <p>Failed to load billing.</p>
      <Button label="Retry" severity="secondary" icon="pi pi-refresh" @click="refetch()" />
    </div>
    <template v-else>
      <Message
        class="page-message"
        v-if="billing.payment_failed && billing.subscription_status === 'canceled'"
        severity="warn"
      >
        Your subscription ended after a failed payment. AI translation is paused.
        <template v-if="billing.payment_failed_downgrade_at">
          Your team moves to Free on {{ new Date(billing.payment_failed_downgrade_at).toLocaleDateString() }} unless you
          restart Cloud.
        </template>
      </Message>
      <Message class="page-message" v-else-if="billing.payment_failed" severity="warn">
        The last payment for the Cloud plan failed, so AI translation is paused until it goes through. Your published
        translations keep being served.
        <template v-if="billing.payment_failed_downgrade_at">
          If it is still unpaid on {{ new Date(billing.payment_failed_downgrade_at).toLocaleDateString() }}, the team
          moves to the free plan.
        </template>
        <template v-if="billing.can_manage"> Update the payment method under “{{ invoiceTitle }}” below.</template>
      </Message>
      <Message class="page-message" v-else-if="billing.ai_paused_reason === 'key_rejected'" severity="warn">
        The AI provider rejected your team's own key, so new AI translations are paused. Adding credit does not help
        while the key is stored. Your published translations keep being served.
        <template v-if="billing.can_manage">
          <RouterLink :to="{ name: 'team-settings', params: { teamSlug }, query: { section: 'ai-key' } }">Replace or remove the key</RouterLink> to
          continue.
        </template>
      </Message>
      <Message class="page-message" v-else-if="billing.ai_paused_reason === 'plan_required'" severity="warn">
        Your team stored its own AI key, but only the Cloud plan can use it, so new AI translations are paused. Credit
        is not used while the key is stored. Your published translations keep being served.
        <template v-if="billing.can_manage">
          Switch to Cloud, or
          <RouterLink :to="{ name: 'team-settings', params: { teamSlug }, query: { section: 'ai-key' } }">remove the key</RouterLink> to use AI
          credit.
        </template>
      </Message>
      <Message class="page-message" v-else-if="billing.ai_paused_reason === 'spend_paused'" severity="warn">
        New AI translations are paused on our side, not because of your credit. Your published translations keep being
        served.
      </Message>
      <Message class="page-message" v-else-if="billing.credit_low" severity="warn">
        Only {{ formatUsdMicros(billing.credit_balance_usd_micros) }} of AI credit is left. New AI translations pause
        when it is used up.
        <template v-if="billing.can_manage && !needsDetails"> Add credit below to keep them running.</template>
      </Message>
      <Message class="page-message" v-else-if="isPaused && missingCredit" severity="secondary">
        {{ missingCredit }}
        <template v-if="billing.can_manage && !needsDetails && !awaitsCredit"> Add credit below to continue.</template>
        <ResendVerificationButton v-if="awaitsCredit" class="resend" />
      </Message>
      <Message class="page-message" v-else-if="isPaused" severity="warn">
        The AI credit is used up, so new AI translations are paused. Your published translations keep being served.
        <template v-if="billing.can_manage && !needsDetails"> Add credit below to continue.</template>
      </Message>
      <Message class="page-message" v-if="!catalogAvailable(billing)" severity="warn">
        Prices are temporarily unavailable, so plans and credit cannot be bought right now. Existing plans are not
        affected.
      </Message>
      <Message class="page-message" v-if="!billing.can_manage" severity="secondary"
        >Only the team owner can change the plan or buy credit.</Message
      >

      <section v-if="!needsDetails">
        <div class="section-bar"><h2 ref="planHeading" tabindex="-1">Plan</h2></div>
        <BillingPlanCards
          :billing="billing"
          :is-business="isBusiness"
          :tax="tax"
          :busy="busy !== null"
          :has-free-credit="awaitsCredit || billing.free_credit_expires_at !== null"
          :activating="progress === 'waiting' && result === 'plan'"
          :cancel-question="cancelQuestion"
          @upgrade="(interval) => (order = { kind: 'plan', interval })"
          @review-cancel="reviewCancellation"
          @keep="cancelQuestion = null"
          @cancel="changeSubscription(cancelSubscription)"
          @resume="changeSubscription(resumeSubscription)"
        />
      </section>

      <section>
        <div class="section-bar"><h2>AI credit</h2></div>
        <BillingCreditPanel
          :billing="billing"
          :team-slug="teamSlug"
          :busy="busy !== null"
          :is-business="isBusiness"
          :tax="tax"
          :shows-top-up="!needsDetails"
          @top-up="(cents) => (order = { kind: 'credit', netCents: cents })"
        />
      </section>

      <section v-if="billing.can_manage">
        <div class="section-bar"><h2>{{ invoiceTitle }}</h2></div>
        <Message class="page-message" v-if="needsDetails" severity="secondary">
          You only need these details to buy something. Select whether you’re buying as an individual or a company, and
          we show plans and AI credit with the right tax.
        </Message>
        <BillingInvoicePanel
          v-if="billing.has_billing_account"
          :details="invoiceDetails"
          :failed="invoiceDetailsFailed"
          :opening="busy === 'portal'"
          :busy="busy !== null"
          @open="redirect('portal', () => openPortal(teamSlug))"
          @retry="refetchInvoiceDetails()"
        />
        <BillingDetailsForm
          v-if="!billing.has_billing_account || invoiceDetails"
          :key="teamSlug"
          :team-slug="teamSlug"
          :current="details"
          :chosen="!needsDetails"
          :shows-country="!hasRunningPlan"
          :disabled="busy !== null"
          @saved="showSavedDetails"
        />
      </section>

      <section v-if="billing.contracts.length">
        <div class="section-bar"><h2>Contracts</h2></div>
        <BillingContractsPanel :billing="billing" :team-slug="teamSlug" />
      </section>

      <OrderReviewDialog
        :billing="billing"
        :order="order"
        :is-business="isBusiness"
        :tax="tax"
        :busy="busy === 'plan' || busy === 'credit'"
        @close="order = null"
        @confirm="confirmOrder"
      />
    </template>
  </AppPage>
</template>

<script setup lang="ts">
import { useQuery, useQueryClient } from "@tanstack/vue-query"
import Button from "primevue/button"
import Message from "primevue/message"
import ProgressSpinner from "primevue/progressspinner"
import { computed, nextTick, ref, useTemplateRef, watch } from "vue"
import { useRoute, useRouter } from "vue-router"

import AppPage from "../../../components/AppPage.vue"
import type {
  BillingDetailsData,
  BillingOverviewData,
  BillingRedirectData,
  BillingTaxRateData,
} from "../../../types/generated"
import {
  billingErrorMessage,
  cancelSubscription,
  fetchBilling,
  fetchCancellationPreview,
  fetchBillingDetails,
  fetchTaxRate,
  openPortal,
  resumeSubscription,
  startCheckout,
} from "../api/billing"
import type { BuyerDetails } from "../api/billing"
import BillingContractsPanel from "../components/BillingContractsPanel.vue"
import BillingCreditPanel from "../components/BillingCreditPanel.vue"
import BillingDetailsForm from "../components/BillingDetailsForm.vue"
import BillingInvoicePanel from "../components/BillingInvoicePanel.vue"
import BillingPlanCards from "../components/BillingPlanCards.vue"
import OrderReviewDialog from "../components/OrderReviewDialog.vue"
import ResendVerificationButton from "../components/ResendVerificationButton.vue"
import {
  cancellationQuestion,
  catalogAvailable,
  checkoutNotice,
  checkoutResult,
  orderRequest,
  purchaseProgress,
} from "../logic/checkout"
import type { Order } from "../logic/checkout"
import type { Locale } from "../logic/locale"
import { formatUsdMicros } from "../logic/money"
import { awaitsStarterCredit, missingCreditMessage } from "../logic/starterCredit"
import { guessCountry } from "../logic/tax"
import useStarterCredit from "../logic/useStarterCredit"

const route = useRoute()
const router = useRouter()
const queryClient = useQueryClient()
const teamSlug = computed(() => String(route.params.teamSlug))

const result = computed(() => checkoutResult(route.query.checkout))
const openedAt = Date.now()

const billingQuery = useQuery({
  queryKey: computed(() => ["billing", teamSlug.value]),
  queryFn: () => fetchBilling(teamSlug.value),
  // Stripe confirms payments by webhook, so keep refreshing until the purchase arrived.
  refetchInterval: ({ state }) => {
    if (state.data && purchaseProgress(result.value, route.query.order, state.data) === "waiting") {
      return Date.now() < openedAt + 30_000 ? 3000 : 15_000
    }
    return state.data?.ai_requests_running ? 30_000 : false
  },
})
const { data: billing, isPending, isError, refetch } = billingQuery
const progress = computed(() =>
  billing.value ? purchaseProgress(result.value, route.query.order, billing.value) : null,
)
const notice = computed(() => (billing.value ? checkoutNotice(result.value, route.query.order, billing.value) : null))
// Credit that was just bought is not missing.
const isPaused = computed(
  () => billing.value?.ai_paused === true && !(progress.value === "waiting" && result.value === "credit"),
)
const { data: starterCredit } = useStarterCredit()
const awaitsCredit = computed(() => awaitsStarterCredit(teamSlug.value, starterCredit.value))
const missingCredit = computed(() =>
  billing.value ? missingCreditMessage(billing.value, teamSlug.value, starterCredit.value) : null,
)

// Stripe has one buyer per team, so during a plan the details change for all invoices, not per order.
const hasRunningPlan = computed(
  () =>
    billing.value !== undefined &&
    billing.value.subscription_status !== null &&
    billing.value.subscription_status !== "canceled",
)
// Without a plan, the owner first saves who they buy as, which decides the prices and the terms of an order.
const needsDetails = computed(
  () =>
    billing.value !== undefined &&
    billing.value.can_manage &&
    !hasRunningPlan.value &&
    billing.value.billing_country === null,
)
const invoiceTitle = computed(() =>
  billing.value?.has_billing_account ? "Invoices & payment method" : "Invoice details",
)
// A new plan brings its own payment method and buyer, so it gets a fresh answer from Stripe.
const invoiceDetailsKey = computed(() => ["billing-details", teamSlug.value, hasRunningPlan.value])
const {
  data: invoiceDetails,
  isError: invoiceDetailsFailed,
  refetch: refetchInvoiceDetails,
} = useQuery({
  queryKey: invoiceDetailsKey,
  queryFn: () => fetchBillingDetails(teamSlug.value),
  enabled: computed(() => billing.value !== undefined && billing.value.can_manage && billing.value.has_billing_account),
  refetchOnWindowFocus: false,
})
// Stripe's customer decides what invoices say. Only the country is the saved one until a plan brings an address.
const details = computed<BuyerDetails>(() => {
  const stripe = invoiceDetails.value
  const saved = billing.value
  return {
    company_name: (stripe ? stripe.company_name : saved?.billing_company_name) ?? "",
    vat_id: (stripe ? stripe.vat_id : saved?.billing_vat_id) ?? "",
    country: (hasRunningPlan.value ? stripe?.country : null) ?? saved?.billing_country ?? stripe?.country ?? null,
  }
})
const isBusiness = computed(() => details.value.company_name !== "" || details.value.vat_id !== "")

const planHeading = useTemplateRef<HTMLElement>("planHeading")
const showSavedDetails = async (saved: BillingDetailsData) => {
  const isFirstChoice = needsDetails.value
  queryClient.setQueryData(invoiceDetailsKey.value, saved)
  await refetch()
  if (isFirstChoice) {
    // The plans appear above the form, so take the owner there.
    await nextTick()
    planHeading.value?.focus()
  }
}

const country = computed(() => details.value.country ?? guessCountry())
const { data: taxRate } = useQuery({
  queryKey: computed(() => ["billing-tax-rate", teamSlug.value, country.value]),
  queryFn: () => fetchTaxRate(teamSlug.value, country.value),
  enabled: computed(() => billing.value !== undefined && !needsDetails.value),
  staleTime: Infinity,
})
const tax = computed<BillingTaxRateData>(() => taxRate.value ?? { country: country.value, percent: null })

const busy = ref<"plan" | "credit" | "portal" | "subscription" | null>(null)
const actionError = ref<string | null>(null)

const redirect = async (action: "plan" | "credit" | "portal", request: () => Promise<BillingRedirectData>) => {
  busy.value = action
  actionError.value = null
  try {
    const { url } = await request()
    globalThis.location.assign(url)
  } catch (error) {
    actionError.value = billingErrorMessage(error, "Could not open the payment page. Please try again.")
    busy.value = null
  }
}

const order = ref<Order | null>(null)
watch(billing, (current) => {
  // A refresh can lose the prices while the review is open; never review a zero price.
  if (current && !catalogAvailable(current)) {
    order.value = null
  }
})

const confirmOrder = async (earlyStartConsent: boolean, locale: Locale) => {
  const current = order.value
  const reviewed = billing.value
  if (!current || !reviewed) {
    return
  }
  const request = {
    ...orderRequest(reviewed, current),
    company_name: details.value.company_name,
    vat_id: details.value.vat_id,
    early_start_consent: earlyStartConsent,
    locale,
    terms_version: reviewed.terms_version,
  }
  await redirect(current.kind, () => startCheckout(teamSlug.value, current.kind, request))
  if (busy.value === null) {
    order.value = null
    // The API rejects outdated prices and terms, so the next review needs current ones.
    void refetch()
  }
}

const cancelQuestion = ref<string | null>(null)
watch(teamSlug, () => {
  cancelQuestion.value = null
})
const reviewCancellation = async () => {
  const slug = teamSlug.value
  busy.value = "subscription"
  const preview = await fetchCancellationPreview(slug).catch(() => null)
  busy.value = null
  if (slug === teamSlug.value) {
    cancelQuestion.value = cancellationQuestion(
      preview,
      billing.value?.contracts.find(({ number }) => number === billing.value?.plan_contract_number),
    )
  }
}

const changeSubscription = async (request: (slug: string) => Promise<BillingOverviewData>) => {
  busy.value = "subscription"
  actionError.value = null
  try {
    queryClient.setQueryData(["billing", teamSlug.value], await request(teamSlug.value))
  } catch (error) {
    actionError.value = billingErrorMessage(error, "Could not change the subscription. Please try again.")
  } finally {
    busy.value = null
    cancelQuestion.value = null
  }
}

const dismissNotice = () => {
  void router.replace({ query: {} })
}
</script>

<style scoped>
.resend {
  margin-top: 0.75rem;
}
.page-message a {
  text-decoration: underline;
  text-underline-offset: 0.25em;
}
</style>
