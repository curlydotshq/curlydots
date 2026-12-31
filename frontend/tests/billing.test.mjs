import assert from "node:assert/strict"
import { test } from "node:test"
import PrimeVue from "primevue/config"
import { createServer } from "vite"
import { createSSRApp, h } from "vue"
import { renderToString } from "vue/server-renderer"
import { cancellationQuestion, checkoutNotice, checkoutResult, keyUsageSeverity, purchaseProgress } from "../src/modules/billing/logic/checkout.ts"
import { checkCreditAmount, parseCents } from "../src/modules/billing/logic/creditAmount.ts"
import { formatCents, formatUsdMicros, yearlySavings } from "../src/modules/billing/logic/money.ts"
import { missingCreditMessage } from "../src/modules/billing/logic/starterCredit.ts"
import { keyLabel, languageLabel, recentMonths } from "../src/modules/usage/logic/usage.ts"

await test("dollar credit totals round to cents and preserve refunds", () => {
  assert.equal(formatUsdMicros(3_750_001), "$3.75")
  assert.equal(formatUsdMicros(0), "$0.00")
  assert.equal(formatUsdMicros(-1_250_000), "-$1.25")
})

await test("an empty balance says whether credit was used up, is on its way or never came", () => {
  const never = { credit_transactions: [] }
  const spent = { credit_transactions: [{ type: "starter_grant" }] }
  const offer = { available: true, email_verified: false, team_slug: "first", amount_usd_micros: 5_000_000, valid_days: 90 }
  assert.match(missingCreditMessage(never, "first", offer), /free \$5\.00 .*not arrived yet.*Confirm your email/)
  assert.equal(missingCreditMessage(spent, "first", { ...offer, available: false }), null)
  for (const [team, status] of [["second", offer], ["first", { ...offer, available: false }], ["first", undefined]]) {
    assert.match(missingCreditMessage(never, team, status), /no AI credit yet/)
    assert.doesNotMatch(missingCreditMessage(never, team, status), /used up|\$5/)
  }
})

await test("dollar micros keep sub-cent precision", () => {
  assert.equal(formatUsdMicros(10_000_000), "$10.00")
  assert.equal(formatUsdMicros(3008), "$0.003008")
  assert.equal(formatUsdMicros(1), "$0.000001")
})

await test("cents show whole amounts without decimals", () => {
  assert.equal(formatCents(900, "eur"), "€9")
  assert.equal(formatCents(750, "eur"), "€7.50")
  assert.equal(formatCents(1600, "jpy"), "¥1,600")
  assert.deepEqual(yearlySavings(900, 9000), { perMonthCents: 750, freeMonths: 2 })
})

await test("only known checkout results produce a notice", () => {
  assert.equal(checkoutResult("plan"), "plan")
  assert.equal(checkoutResult(["plan"]), null)
  const billing = { contracts: [], plan: "free", payment_failed: false }
  assert.equal(checkoutNotice(checkoutResult("bogus"), "CD-1", billing), null)
  assert.match(checkoutNotice("cancelled", undefined, billing).text, /Nothing was charged/)
})

await test("the page after paying waits for exactly the purchase it came back from", () => {
  const contract = { number: "CD-1", withdrawn_at: null, ends_at: null, credit_usd_cents: 1000 }
  const free = { contracts: [], plan: "free", payment_failed: false }
  const cloud = { ...free, plan: "cloud" }
  const other = { ...cloud, contracts: [{ ...contract, number: "CD-0" }] }
  assert.equal(purchaseProgress("credit", "CD-1", other), "waiting")
  assert.equal(purchaseProgress("credit", "CD-1", { ...free, contracts: [contract] }), "done")
  assert.match(checkoutNotice("credit", "CD-1", { ...free, contracts: [contract] }).text, /\$10\.00 of AI credit was added/)
  // The contract can arrive before the subscription.
  assert.equal(purchaseProgress("plan", "CD-1", { ...free, contracts: [contract] }), "waiting")
  assert.equal(purchaseProgress("plan", "CD-1", { ...cloud, contracts: [contract] }), "done")
  // A reopened old link must not block buying the plan again.
  assert.equal(purchaseProgress("plan", "CD-1", { ...free, contracts: [{ ...contract, ends_at: "2026-01-01T00:00:00Z" }] }), null)
  assert.equal(purchaseProgress("plan", "CD-1", { ...free, contracts: [{ ...contract, withdrawn_at: "2026-01-01T00:00:00Z" }] }), null)
  assert.equal(purchaseProgress("plan", undefined, free), null)
})

await test("the owner reads the end date and the refund before cancelling", () => {
  const ends_at = "2027-01-27T12:00:00Z"
  const date = new Date(ends_at).toLocaleDateString()
  const plain = cancellationQuestion({ ends_at, refund_cents: 0, currency: "eur" })
  assert.ok(plain.includes(`until ${date}`))
  assert.match(plain, /no refund/)
  const refunded = cancellationQuestion({ ends_at, refund_cents: 7893, currency: "eur" })
  assert.ok(refunded.includes(`ends on ${date}`))
  assert.match(refunded, /refund €78\.93.*cannot be undone/)
  assert.doesNotMatch(cancellationQuestion(null), /until|refund/)
  const consumer = { withdrawn_at: null, ends_at: null, withdrawal_ends_at: new Date(Date.now() + 86_400_000).toISOString() }
  assert.match(cancellationQuestion({ ends_at, refund_cents: 0, currency: "eur" }, consumer), /money back.*“Withdraw”/)
  assert.match(cancellationQuestion({ ends_at, refund_cents: 0, currency: "eur" }, { ...consumer, withdrawal_ends_at: "2026-01-01T00:00:00Z" }), /There is no refund/)
})

await test("usage names the language", () => {
  assert.equal(languageLabel('{"l":"de","f":null}'), "German")
  assert.equal(languageLabel('{"l":"de","f":"formal"}'), "German (Formal)")
  assert.equal(languageLabel("not a tag"), "not a tag")
})

await test("key usage warns from 80% and is full at the limit", () => {
  assert.equal(keyUsageSeverity(5000, null), "ok")
  assert.equal(keyUsageSeverity(799, 1000), "ok")
  assert.equal(keyUsageSeverity(800, 1000), "warn")
  assert.equal(keyUsageSeverity(1000, 1000), "full")
})

await test("usage months count back across the year boundary in UTC", () => {
  const months = recentMonths(new Date("2027-01-31T23:30:00Z"), 3)
  assert.deepEqual(months.map((month) => month.value), ["2027-01", "2026-12", "2026-11"])
  assert.equal(months[1].label, "December 2026")
})

await test("usage identifies requests made with the team's own API key", () => {
  assert.equal(keyLabel("team"), "Your key")
  assert.equal(keyLabel("platform"), "CurlyDots")
})

await test("subscription terms explain the first year and subsequent cancellation notice", async () => {
  const { subscriptionTerms } = await import("../src/modules/billing/logic/checkout.ts")
  assert.match(subscriptionTerms("yearly"), /yearly in advance.*end of year one.*one month’s notice.*pro rata refund/)
  assert.match(subscriptionTerms("monthly"), /monthly in advance until cancelled.*end of your billing month/)
  assert.match(subscriptionTerms("monthly", "de"), /unbefristet.*Ende des Abrechnungsmonats/)
  assert.match(subscriptionTerms("yearly", "de"), /ersten Jahres.*einem Monat Kündigungsfrist/)
})

const topUp = { net_cents: 1000, credit_usd_micros: 10_000_000 }
const german = { country: "DE", percent: 19 }
const consumer = { isBusiness: false, locale: "en", tax: german }

const billingFixture = {
  terms_url: "https://curlydots.com/terms",
  terms_url_de: "https://curlydots.com/de-de/agb",
  ai_markup_percent: 15,
  currency: "eur",
  credit_currency: "eur",
  credit_price_cents_per_10000_usd: 934_990,
  cloud_monthly_price_cents: 900,
  cloud_yearly_price_cents: 9000,
  credit_top_ups: [topUp],
  credit_min_cents: 500,
  credit_max_cents: 50_000,
}

await test("the order review shows the total including VAT and, for credit, the net credit and how usage is charged", async () => {
  const { orderSummary } = await import("../src/modules/billing/logic/checkout.ts")
  const plan = orderSummary(billingFixture, { kind: "plan", interval: "yearly" }, consumer)
  assert.equal(plan.product, "CurlyDots Cloud")
  assert.deepEqual(plan.rows.map((row) => row.label), ["Total", "Includes", "Subscription"])
  assert.match(plan.rows[0].value, /^€107\.10 per year, incl\. 19% tax \(Germany\)/)
  for (const [interval, amount] of [["monthly", "€9"], ["yearly", "€90"]]) {
    const invoice = orderSummary(billingFixture, { kind: "plan", interval }, { ...consumer, isBusiness: true })
    assert.equal(invoice.rows[0].value, `${amount} per ${interval === "monthly" ? "month" : "year"}, plus applicable VAT`)
  }

  const credit = orderSummary(billingFixture, { kind: "credit", netCents: 1000 }, consumer)
  const value = (label) => credit.rows.find((row) => row.label === label).value
  assert.equal(credit.product, "$10 AI credit")
  assert.match(value("Total"), /^€11\.13 once, incl\. 19% tax/)
  assert.match(value("Usage"), /team’s AI translations/)
  assert.equal(credit.rows[1].usageUrl, "https://curlydots.com/terms#ai-credit")
  assert.match(value("Validity"), /refund of unused credit/)
  assert.doesNotMatch(JSON.stringify([credit, plan]), /provider|exchange rate|token|US\$|markup|10%/i)

  const business = orderSummary(billingFixture, { kind: "credit", netCents: 1000 }, { ...consumer, isBusiness: true })
  const businessTotal = business.rows.find((row) => row.label === "Total").value
  assert.equal(businessTotal, "€9.35 once, plus applicable VAT")
  assert.doesNotMatch(businessTotal, /11\.13/)
})

await test("consumer totals include the tax of the chosen country", async () => {
  const { orderSummary } = await import("../src/modules/billing/logic/checkout.ts")
  const total = (order, tax, options) => orderSummary(billingFixture, order, { ...consumer, tax, ...options }).rows[0].value
  const month = { kind: "plan", interval: "monthly" }
  const credit = { kind: "credit", netCents: 1250 }
  assert.match(total(month, { country: "FR", percent: 20 }), /^€10\.80 per month, incl\. 20% tax \(France\)/)
  assert.match(total(month, { country: "FI", percent: 25.5 }), /^€11\.30 per month, incl\. 25\.5% tax \(Finland\)/)
  assert.match(total(credit, { country: "CH", percent: 8.1 }), /^€12\.64 once, incl\. 8\.1% tax \(Switzerland\)/)
  assert.match(total(credit, { country: "BR", percent: 0 }), /^€11\.69 once, no tax \(Brazil\)/)
  assert.match(total(credit, { country: "US", percent: null }), /^€11\.69 once, plus local tax/)
  assert.match(total(credit, { country: "FR", percent: 20 }, { locale: "de" }), /^14,03\s€ einmalig, inkl\. 20\s% USt\. \(Frankreich\)/)
  assert.equal(total(credit, { country: "FR", percent: 20 }, { isBusiness: true }), "€11.69 once, plus applicable VAT")
})

await test("the country is guessed from the time zone and falls back to Germany", async () => {
  const { countryOptions, guessCountry } = await import("../src/modules/billing/logic/tax.ts")
  assert.equal(guessCountry("Europe/Paris"), "FR")
  assert.equal(guessCountry("America/New_York"), "US")
  assert.equal(guessCountry("UTC"), "DE")
  const names = countryOptions().map(({ name }) => name)
  assert.equal(new Set(names).size, names.length)
})

await test("typed dollar amounts become exact cents with a dot or a comma", () => {
  const cases = { "10": 1000, " 12.5 ": 1250, "12,50": 1250, "12.": 1200, "19.99": 1999, "1,15": 115, "0.29": 29, "007": 700 }
  for (const [input, cents] of Object.entries(cases)) {
    assert.equal(parseCents(input), cents, input)
  }
  for (const input of ["", " ", "1,000", "1.000,50", "1 000", "12.345", "-5", "+5", "1e3", "$10", ".5", "ten", "Infinity"]) {
    assert.equal(parseCents(input), null, input)
  }
})

await test("credit amounts must lie within the limits from the API", () => {
  const check = (input) => checkCreditAmount(billingFixture, input)
  assert.deepEqual(check("5"), { netCents: 500, error: null })
  assert.deepEqual(check("500,00"), { netCents: 50_000, error: null })
  for (const input of ["4.99", "500.01", "0", "9".repeat(400)]) {
    assert.deepEqual(check(input), { netCents: null, error: "Enter an amount from $5 to $500." })
  }
  assert.match(check("1,000").error, /no thousands separator/)
})

await test("nothing can be bought while the catalog is unavailable", async () => {
  const { catalogAvailable } = await import("../src/modules/billing/logic/checkout.ts")
  assert.equal(catalogAvailable(billingFixture), true)
  assert.equal(catalogAvailable({ ...billingFixture, credit_top_ups: [] }), true)
  for (const field of ["cloud_monthly_price_cents", "cloud_yearly_price_cents", "credit_max_cents"]) {
    assert.equal(catalogAvailable({ ...billingFixture, [field]: 0 }), false, field)
  }
  assert.equal(checkCreditAmount({ ...billingFixture, credit_min_cents: 0, credit_max_cents: 0 }, "10").netCents, null)
})

await test("without a catalog the page disables purchases and hides zero prices, but keeps cancellation", async (context) => {
  const vite = await createServer({
    server: { middlewareMode: true, hmr: false, watch: null },
    optimizeDeps: { noDiscovery: true },
  })
  context.after(() => vite.close())
  const { default: BillingPlanCards } = await vite.ssrLoadModule("/src/modules/billing/components/BillingPlanCards.vue")
  const { default: BillingCreditPanel } = await vite.ssrLoadModule("/src/modules/billing/components/BillingCreditPanel.vue")
  const render = (component, billing, props) => {
    const app = createSSRApp({ render: () => h(component, { billing, busy: false, isBusiness: false, tax: german, teamSlug: "acme", showsTopUp: true, activating: false, cancelQuestion: null, ...props }) })
    app.use(PrimeVue)
    app.component("RouterLink", { render: () => null })
    return renderToString(app)
  }
  const button = (html, label) => html.match(/<button.*?<\/button>/gis).find((tag) => tag.includes(label))
  const live = {
    ...billingFixture,
    plan: "free",
    can_manage: true,
    free_source_key_limit: 1000,
    source_key_limit: 1000,
    source_keys_used: 1,
    starter_credit_usd_micros: 5_000_000,
    starter_credit_valid_days: 90,
    credit_balance_usd_micros: 0,
    free_credit_expires_at: null,
    credit_transactions: [],
  }
  const unavailable = {
    ...live,
    cloud_monthly_price_cents: 0,
    cloud_yearly_price_cents: 0,
    credit_min_cents: 0,
    credit_max_cents: 0,
    credit_top_ups: [],
  }

  const plans = await render(BillingPlanCards, live)
  assert.match(plans, /€10\.71/)
  assert.doesNotMatch(button(plans, "Upgrade to Cloud"), /\sdisabled[\s=>]/)
  const credit = await render(BillingCreditPanel, live)
  assert.match(credit, /€11\.13.*\$10\.00 AI credit.*From \$5 to \$500/s)
  assert.doesNotMatch(button(credit, "Review order"), /\sdisabled[\s=>]/)

  const plansDown = await render(BillingPlanCards, unavailable)
  assert.match(plansDown, /Price temporarily unavailable/)
  assert.match(button(plansDown, "Upgrade to Cloud"), /\sdisabled[\s=>]/)
  const creditDown = await render(BillingCreditPanel, unavailable)
  assert.match(creditDown, /<input[^>]*\sdisabled[\s=>]/)
  assert.match(button(creditDown, "Review order"), /\sdisabled[\s=>]/)
  const subscribed = await render(BillingPlanCards, { ...unavailable, plan: "cloud" })
  assert.doesNotMatch(button(subscribed, "Cancel subscription"), /\sdisabled[\s=>]/)
  const grace = await render(BillingPlanCards, { ...live, plan: "cloud", subscription_status: "canceled", payment_failed: true })
  assert.doesNotMatch(button(grace, "Restart Cloud"), /\sdisabled[\s=>]/)
  assert.doesNotMatch(grace, /Cancel subscription|Keep the Cloud plan/)

  const yearly = await render(BillingPlanCards, { ...live, plan: "cloud", plan_interval: "yearly" })
  assert.match(yearly, /€107\.10/)
  assert.doesNotMatch(yearly, /Monthly|€10\.71/)
  const activating = await render(BillingPlanCards, live, { activating: true })
  assert.doesNotMatch(activating, /Upgrade to Cloud/)
  assert.match(button(activating, "Activating Cloud"), /\sdisabled[\s=>]/)
  const balanceOnly = await render(BillingCreditPanel, live, { showsTopUp: false })
  assert.match(balanceOnly, /Balance/)
  assert.doesNotMatch(balanceOnly, /Add credit|€/)
})

await test("nobody is taken for an individual or a company before the owner chose", async (context) => {
  const vite = await createServer({
    server: { middlewareMode: true, hmr: false, watch: null },
    optimizeDeps: { noDiscovery: true },
  })
  context.after(() => vite.close())
  const { default: BillingDetailsForm } = await vite.ssrLoadModule("/src/modules/billing/components/BillingDetailsForm.vue")
  const render = async (current, props) => {
    const app = createSSRApp({ render: () => h(BillingDetailsForm, { teamSlug: "acme", current: { company_name: "", vat_id: "", country: null, ...current }, chosen: true, showsCountry: true, disabled: false, ...props }) })
    app.use(PrimeVue)
    const html = await renderToString(app)
    const radios = html.match(/<input[^>]*type="radio"[^>]*>/g) ?? []
    const isChecked = (value) => radios.some((tag) => tag.includes(`value="${value}"`) && /\schecked/.test(tag))
    return { html, checked: ["individual", "company"].filter((value) => isChecked(value)) }
  }

  const unsaved = await render({}, { chosen: false })
  assert.deepEqual(unsaved.checked, [])
  assert.match(unsaved.html, /Save and continue/)
  assert.doesNotMatch(unsaved.html, /Company name/)
  const individual = await render({ country: "AT" })
  assert.deepEqual(individual.checked, ["individual"])
  assert.match(individual.html, /Austria/)
  const company = await render({ company_name: "Acme GmbH" }, { chosen: false })
  assert.deepEqual(company.checked, ["company"])
  assert.match(company.html, /value="Acme GmbH"/)
  const duringPlan = await render({}, { showsCountry: false })
  assert.doesNotMatch(duringPlan.html, /Country/)
})

await test("checkout requests send the reviewed net plan price and the exact net credit", async () => {
  const { orderRequest } = await import("../src/modules/billing/logic/checkout.ts")
  assert.deepEqual(orderRequest(billingFixture, { kind: "plan", interval: "monthly" }), { interval: "monthly", expected_price_cents: 900, currency: "eur" })
  assert.deepEqual(orderRequest(billingFixture, { kind: "plan", interval: "yearly" }), { interval: "yearly", expected_price_cents: 9000, currency: "eur" })
  const dollars = { ...billingFixture, credit_currency: "usd", credit_price_cents_per_10000_usd: 1_100_000 }
  assert.deepEqual(orderRequest(dollars, { kind: "credit", netCents: 1234 }), { net_cents: 1234, expected_price_cents: 1357, currency: "usd" })
})

await test("contracts can be withdrawn only while the withdrawal period runs and the contract has not ended", async () => {
  const { canWithdraw, contractStatus } = await import("../src/modules/billing/logic/checkout.ts")
  const now = new Date("2026-12-10T12:00:00Z")
  const contract = { withdrawal_ends_at: "2026-12-19T12:00:00Z", withdrawn_at: null, ends_at: null }
  assert.equal(canWithdraw(contract, now), true)
  assert.match(contractStatus(contract, now), /^Active · withdrawal possible until/)
  assert.equal(canWithdraw({ ...contract, withdrawal_ends_at: "2026-12-10T11:59:59Z" }, now), false)
  assert.equal(canWithdraw({ ...contract, withdrawal_ends_at: null }, now), false)
  assert.equal(canWithdraw({ ...contract, ends_at: "2026-12-10T11:00:00Z" }, now), false)
  assert.equal(canWithdraw({ ...contract, ends_at: "2026-12-25T12:00:00Z" }, now), true)
  assert.match(contractStatus({ ...contract, withdrawn_at: "2026-12-09T12:00:00Z" }, now), /^Withdrawn on/)
  assert.match(contractStatus({ ...contract, ends_at: "2026-12-25T12:00:00Z" }, now), /^Ends on/)
})

await test("the legal steps use the language from the link, else the first browser language we offer", async () => {
  const { pickLocale } = await import("../src/modules/billing/logic/locale.ts")
  assert.equal(pickLocale("de", ["en-US"]), "de")
  assert.equal(pickLocale("en", ["de-DE"]), "en")
  assert.equal(pickLocale(undefined, ["fr-FR", "de-AT", "en"]), "de")
  assert.equal(pickLocale(["de"], ["en-GB", "de"]), "en")
  assert.equal(pickLocale("fr", []), "en")
})

await test("the German order review and receipt use German wording and number formats", async () => {
  const { declarationReceiptText, orderSummary } = await import("../src/modules/billing/logic/checkout.ts")
  const plan = orderSummary(billingFixture, { kind: "plan", interval: "monthly" }, { ...consumer, locale: "de" })
  assert.deepEqual(plan.rows.map((row) => row.label), ["Gesamtpreis", "Enthalten", "Laufzeit"])
  assert.match(plan.rows[0].value, /^10,71\s€ pro Monat, inkl\. 19\s% USt\. \(Deutschland\)/)
  const yearly = orderSummary(billingFixture, { kind: "plan", interval: "yearly" }, { ...consumer, locale: "de", isBusiness: true })
  assert.match(yearly.rows[0].value, /^90\s€ pro Jahr, zzgl\. ggf\. anfallender USt\.$/)
  const credit = orderSummary(billingFixture, { kind: "credit", netCents: 1000 }, { ...consumer, locale: "de" })
  assert.equal(credit.product.replace(/\s/g, " "), "10 $ KI-Guthaben")
  assert.equal(credit.rows[1].usageUrl, "https://curlydots.com/de-de/agb#ai-credit")
  assert.match(credit.rows[0].value, /^11,13\s€ einmalig, inkl\. 19\s% USt\. \(Deutschland\)/)
  assert.doesNotMatch(JSON.stringify([credit, plan]), /Token|Wechselkurs|US\$|10 %/)

  const receipt = { type: "cancellation", outcome: "processed", effective_at: "2026-12-25T12:00:00Z", refunded_cents: 1232, refund_currency: "eur" }
  assert.match(declarationReceiptText(receipt, "de"), /^Der Vertrag endet am 25\. Dezember 2026\. Wir erstatten 12,32\s€ auf Ihr Zahlungsmittel\.$/)
  const review = { type: "cancellation", outcome: "needs_review", effective_at: null, cancellation_kind: "ordinary", requested_effective_date: "2027-06-30" }
  assert.match(declarationReceiptText(review, "en"), /checks the end date you asked for/)
  assert.match(declarationReceiptText({ ...review, requested_effective_date: null }, "de"), /manuellen Schritt/)
  assert.match(declarationReceiptText({ ...review, cancellation_kind: "extraordinary" }, "de"), /prüft den angegebenen Grund/)
  const pending = { ...receipt, outcome: "refund_pending", refunded_cents: null, refund_due_cents: 1232 }
  assert.match(declarationReceiptText(pending, "en"), /^The contract ends on December 25, 2026\. We started the refund of €12\.32; your payment provider is still processing it\./)
})

await test("the saved payment method and country are shown in words", async () => {
  const { countryName, paymentMethodLabel } = await import("../src/modules/billing/logic/invoiceDetails.ts")
  const card = { type: "card", brand: "visa", last4: "4242", exp_month: 2, exp_year: 2027 }
  assert.equal(paymentMethodLabel(card), "Visa •••• 4242, expires 02/2027")
  assert.equal(paymentMethodLabel({ type: "sepa_debit", brand: null, last4: null, exp_month: null, exp_year: null }), "Sepa debit")
  assert.equal(paymentMethodLabel(null), null)
  assert.equal(countryName("FR"), "France")
  assert.equal(countryName(null), null)
})
