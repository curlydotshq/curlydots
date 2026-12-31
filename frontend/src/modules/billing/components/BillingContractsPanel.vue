<template>
  <div class="contracts">
    <table>
      <thead>
        <tr>
          <th scope="col">Contract</th>
          <th scope="col">Product</th>
          <th scope="col">Bought</th>
          <th scope="col">Status</th>
          <th scope="col"><span class="visually-hidden">Actions</span></th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="contract in billing.contracts" :key="contract.number">
          <td class="number">{{ contract.number }}</td>
          <td>{{ productLabel(contract) }}</td>
          <td>{{ new Date(contract.concluded_at).toLocaleDateString() }}</td>
          <td>{{ contractStatus(contract) }}</td>
          <td>
            <div class="actions">
              <RouterLink v-if="canWithdraw(contract)" :to="{ name: 'contract-withdraw', query: { contract: contract.number } }">
                Withdraw
              </RouterLink>
              <button
                v-if="billing.can_manage"
                type="button"
                class="invoice"
                :disabled="opening !== null"
                :aria-label="`${invoiceLabel(contract)} for ${contract.number}, opens in a new tab`"
                @click="openInvoice(contract)"
              >
                <span>{{ invoiceLabel(contract) }}</span>
                <i :class="opening === contract.number ? 'pi pi-spin pi-spinner' : 'pi pi-external-link'" aria-hidden="true" />
              </button>
            </div>
          </td>
        </tr>
      </tbody>
    </table>
    <Message v-if="invoiceError" severity="error" class="invoice-error">{{ invoiceError }}</Message>
    <p class="links">
      <RouterLink :to="{ name: 'contract-cancel' }">Cancel contracts here</RouterLink>
    </p>
  </div>
</template>

<script setup lang="ts">
import Message from "primevue/message"
import { ref } from "vue"
import type { BillingContractData, BillingOverviewData } from "../../../types/generated"
import { billingErrorMessage, fetchContractInvoice } from "../api/billing"
import { canWithdraw, contractStatus } from "../logic/checkout"
import { formatCents } from "../logic/money"

const props = defineProps<{ billing: BillingOverviewData; teamSlug: string }>()

const productLabel = (contract: BillingContractData): string => {
  const price = formatCents(contract.price_cents, contract.currency)
  return contract.kind === "plan"
    ? `Cloud plan, ${price} / ${contract.billing_interval === "yearly" ? "year" : "month"} + VAT`
    : `AI credit, ${price}`
}

// Each renewal of a plan has its own invoice.
const invoiceLabel = (contract: BillingContractData): string => (contract.kind === "plan" ? "Latest invoice" : "Invoice")

const opening = ref<string | null>(null)
const invoiceError = ref<string | null>(null)

const openInvoice = async (contract: BillingContractData) => {
  opening.value = contract.number
  invoiceError.value = null
  // Browsers block a tab that opens only after the request, so it opens empty first.
  const tab = globalThis.open("", "_blank")
  try {
    const { url } = await fetchContractInvoice(props.teamSlug, contract.number)
    if (tab) {
      tab.opener = null
      tab.location.replace(url)
    } else {
      globalThis.location.assign(url)
    }
  } catch (error) {
    tab?.close()
    invoiceError.value = billingErrorMessage(error, "Could not open the invoice. Please try again.")
  } finally {
    opening.value = null
  }
}
</script>

<style scoped>
table {
  width: 100%;
  border-collapse: collapse;
}
.contracts {
  position: relative;
  overflow-x: auto;
}
th,
td {
  padding: 1rem 1.25rem;
  border-bottom: 1px solid var(--p-content-border-color);
  text-align: left;
}
th {
  color: var(--p-text-muted-color);
  font-family: var(--font-mono);
  font-size: 0.875rem;
  font-weight: 400;
}
th:first-child,
td:first-child {
  padding-left: var(--page-gutter);
}
th:last-child,
td:last-child {
  padding-right: var(--page-gutter);
}
.number {
  white-space: nowrap;
  font-family: var(--font-mono);
}
.actions {
  display: flex;
  gap: 1.5rem;
  justify-content: flex-end;
  white-space: nowrap;
}
a,
.invoice span {
  text-decoration: underline;
  text-underline-offset: 0.25em;
}
.invoice {
  display: inline-flex;
  gap: 0.4rem;
  align-items: center;
  padding: 0;
  border: 0;
  background: none;
  color: inherit;
  font: inherit;
  cursor: pointer;
}
.invoice:disabled {
  cursor: default;
}
.invoice .pi {
  font-size: 0.75rem;
}
.invoice-error {
  margin: 1.25rem var(--page-gutter) 0;
}
.links {
  margin: 0;
  padding: 1.25rem var(--page-gutter);
}
.visually-hidden {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip-path: inset(50%);
}
</style>
