<?php

/*
| Billing for the hosted (SaaS) version. Stripe owns prices and top-up limits.
| Self-hosted installations keep BILLING_ENABLED=false: no limits, no Stripe.
|
| The AI markup on provider list prices is ai_usage.markup_percent.
*/

return [
    'enabled' => (bool) env('BILLING_ENABLED', false),

    // Keep this independent of APP_KEY rotation for the lifetime of the promotion.
    'starter_claim_key' => env('BILLING_STARTER_CLAIM_KEY'),

    /*
    | Accounts the hosted version creates per day in Germany, in total and per IP address.
    | We email the address below about each new account and at 50, 80 and 100 percent of
    | the total. Behind a proxy, the address is only right when TRUSTED_PROXIES is set.
    */
    'signups' => [
        'daily_limit' => (int) env('BILLING_DAILY_SIGNUP_LIMIT', 100),
        'daily_limit_per_ip' => (int) env('BILLING_DAILY_SIGNUP_LIMIT_PER_IP', 5),
        'notify_email' => env('BILLING_SIGNUP_NOTIFY_EMAIL'),
    ],

    // Per-provider UTC day limits for hosted translations, including all pending holds.
    'daily_limit_usd' => [
        'openai' => (int) env('HOSTED_OPENAI_DAILY_USD', 50),
        'anthropic' => (int) env('HOSTED_ANTHROPIC_DAILY_USD', 50),
        'gemini' => (int) env('HOSTED_GEMINI_DAILY_USD', 50),
    ],

    /*
    | Currency of our base prices, which Stripe holds. The AI credit balance is in US dollars.
    */
    'currency' => 'eur',

    /*
    | The Cloud plan's prices before tax in other currencies, in whole units. Buyers in
    | currencies that are not listed pay in euros. AI credit is not listed: its dollar
    | amount is converted at the central banks' daily rate. Set on 2026-12-27 so that the
    | monthly plan brings in 8.70 to 9.30 euros after Stripe's conversion fee.
    | Check them against the exchange rates from time to time, and whenever the euro prices
    | at Stripe change. A running plan keeps the price it was bought at.
    */
    'local_prices' => [
        'aed' => ['monthly' => 35, 'yearly' => 350],
        'aud' => ['monthly' => 15, 'yearly' => 150],
        'brl' => ['monthly' => 55, 'yearly' => 550],
        'cad' => ['monthly' => 14, 'yearly' => 140],
        'chf' => ['monthly' => 8.5, 'yearly' => 85],
        'czk' => ['monthly' => 225, 'yearly' => 2250],
        'dkk' => ['monthly' => 70, 'yearly' => 700],
        'gbp' => ['monthly' => 7.5, 'yearly' => 75],
        'hkd' => ['monthly' => 75, 'yearly' => 750],
        'huf' => ['monthly' => 3250, 'yearly' => 32500],
        'idr' => ['monthly' => 180000, 'yearly' => 1800000],
        'ils' => ['monthly' => 32.5, 'yearly' => 325],
        'inr' => ['monthly' => 900, 'yearly' => 9000],
        'jpy' => ['monthly' => 1600, 'yearly' => 16000],
        'krw' => ['monthly' => 13000, 'yearly' => 130000],
        'mxn' => ['monthly' => 200, 'yearly' => 2000],
        'myr' => ['monthly' => 40, 'yearly' => 400],
        'nok' => ['monthly' => 100, 'yearly' => 1000],
        'nzd' => ['monthly' => 18, 'yearly' => 180],
        'php' => ['monthly' => 650, 'yearly' => 6500],
        'pln' => ['monthly' => 40, 'yearly' => 400],
        'ron' => ['monthly' => 50, 'yearly' => 500],
        'sar' => ['monthly' => 37.5, 'yearly' => 375],
        'sek' => ['monthly' => 100, 'yearly' => 1000],
        'sgd' => ['monthly' => 13, 'yearly' => 130],
        'thb' => ['monthly' => 325, 'yearly' => 3250],
        'twd' => ['monthly' => 325, 'yearly' => 3250],
        'usd' => ['monthly' => 10, 'yearly' => 100],
        'zar' => ['monthly' => 170, 'yearly' => 1700],
    ],

    'free' => [
        'source_key_limit' => (int) env('BILLING_FREE_SOURCE_KEY_LIMIT', 1000),
    ],

    /*
    | Prepaid AI credit is a US dollar balance, because AI providers price in dollars. A
    | request costs its list price plus ai_usage.markup_percent, with no other fee.
    | The credit price at Stripe holds the top-up limits and presets, read as US cents.
    */
    'credits' => [
        /*
        | Free credit is used before purchased credit and is never refunded. It expires
        | this many days after it is granted (the date is shown to the team).
        */
        'starter_grant_usd_micros' => (int) env('BILLING_STARTER_CREDIT_USD_MICROS', 5_000_000),
        'starter_grant_valid_days' => (int) env('BILLING_STARTER_CREDIT_VALID_DAYS', 90),
        // Below this balance the app warns the team, and we email the owner once.
        'low_balance_usd_micros' => (int) env('BILLING_LOW_CREDIT_USD_MICROS', 1_000_000),
    ],

    /*
    | A failed renewal pauses AI at once; the team keeps the Cloud plan for this many
    | days after we email the owner, then falls back to the free plan.
    */
    'failed_payment_grace_days' => (int) env('BILLING_FAILED_PAYMENT_GRACE_DAYS', 14),

    /*
    | Consumers may withdraw within withdrawal_days of the purchase. A yearly plan
    | runs for a first year; after it, either side may cancel at any time with
    | yearly_notice_months' notice, and the prepaid time after the end is refunded
    | pro rata. Monthly plans end at the end of the current month.
    */
    'withdrawal_days' => 14,
    'yearly_notice_months' => 1,

    /*
    | Linked from the order review, the confirmation email and the receipts. The
    | _de variants are used where the customer reads German.
    */
    'terms_url' => env('BILLING_TERMS_URL', 'https://curlydots.com/terms'),
    'privacy_url' => env('BILLING_PRIVACY_URL', 'https://curlydots.com/privacy'),
    'withdrawal_notice_url' => env('BILLING_WITHDRAWAL_NOTICE_URL', 'https://curlydots.com/terms#withdrawal'),
    'terms_url_de' => env('BILLING_TERMS_URL_DE', 'https://curlydots.com/de-de/agb'),
    'privacy_url_de' => env('BILLING_PRIVACY_URL_DE', 'https://curlydots.com/de-de/datenschutz'),
    'withdrawal_notice_url_de' => env('BILLING_WITHDRAWAL_NOTICE_URL_DE', 'https://curlydots.com/de-de/agb#withdrawal'),

    /*
    | Days the link to confirm a public withdrawal or cancellation works. After
    | that the declaration goes to support, who get an email.
    */
    'declaration_verification_days' => (int) env('BILLING_DECLARATION_VERIFICATION_DAYS', 7),

    /*
    | The terms version new orders accept: a directory in resources/legal/terms
    | made by billing:snapshot-terms. Each contract keeps the version it accepted,
    | and its confirmation email attaches that version in the contract's language.
    */
    'terms_version' => env('BILLING_TERMS_VERSION', '2026-12-29'),

    /*
    | Receives a copy of every withdrawal and cancellation carried out, and an email
    | about each one a person must handle: no contract found, never confirmed, or a
    | reason to judge.
    */
    'support_email' => env('BILLING_SUPPORT_EMAIL'),
    'support_phone' => env('BILLING_SUPPORT_PHONE'),

    'stripe' => [
        'portal_configuration' => env('BILLING_STRIPE_PORTAL_CONFIGURATION'),
        /*
        | Stripe Managed Payments makes Stripe the merchant of record: it collects and
        | remits VAT and sales tax for 3.5% per transaction. The account must pass
        | Stripe's eligibility review and accept its terms in the dashboard first.
        | Every product needs an eligible tax code.
        */
        'managed_payments' => (bool) env('BILLING_STRIPE_MANAGED_PAYMENTS', true),
        /*
        | Managed Payments needs an eligible tax code; Stripe has separate codes for
        | sales to consumers (personal use) and to businesses.
        */
        'tax_codes' => [
            'plan_consumer' => env('BILLING_STRIPE_PLAN_TAX_CODE_CONSUMER', 'txcd_10103000'),
            'plan_business' => env('BILLING_STRIPE_PLAN_TAX_CODE_BUSINESS', 'txcd_10103001'),
            'credit_consumer' => env('BILLING_STRIPE_CREDIT_TAX_CODE_CONSUMER', 'txcd_10105001'),
            'credit_business' => env('BILLING_STRIPE_CREDIT_TAX_CODE_BUSINESS', 'txcd_10105002'),
        ],
        /*
        | Managed Payments adds the buyer's VAT to each net price unless exempt.
        */
        'plan_tax_behavior' => env('BILLING_STRIPE_PLAN_TAX_BEHAVIOR', 'exclusive'),
        'credit_tax_behavior' => env('BILLING_STRIPE_CREDIT_TAX_BEHAVIOR', 'exclusive'),
        /*
        | The label of Stripe's order button for one-time credit purchases (German
        | sandbox: 'pay' shows "Bezahlen"). Stripe rejects submit_type in subscription
        | mode, whose button says "Kostenpflichtig abonnieren"; null sends nothing.
        */
        'payment_submit_type' => env('BILLING_STRIPE_PAYMENT_SUBMIT_TYPE', 'pay'),
        'retry_times' => 3,
        'retry_base_delay_ms' => 250,
    ],
];
