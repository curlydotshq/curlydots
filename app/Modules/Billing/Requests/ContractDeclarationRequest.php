<?php

namespace App\Modules\Billing\Requests;

use App\Modules\Billing\Enums\CancellationKind;
use App\Modules\Billing\Models\BillingContract;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * The public withdrawal (§ 356a BGB) and cancellation (§ 312k BGB) forms: who the
 * customer is, where we send the receipt, and optionally the contract number. A
 * cancellation also says whether it is ordinary or extraordinary (with a reason)
 * and when it should take effect. The date must never be mandatory, so leaving the
 * field out ends the contract at the earliest possible date; sending it empty means
 * the customer chose to name a date and did not, so we ask for it.
 */
class ContractDeclarationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * A chosen end date may be yesterday in UTC, because that is still today for
     * customers west of us.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'contract_number' => ['nullable', 'string', 'max:64'],
            'email' => ['required', 'email', 'max:255'],
            'locale' => ['nullable', Rule::in(BillingContract::LOCALES)],
            'cancellation_kind' => ['nullable', Rule::enum(CancellationKind::class)],
            'reason' => ['nullable', 'string', 'max:5000'],
            'requested_effective_date' => ['bail', 'sometimes', 'required', 'date_format:Y-m-d', 'after_or_equal:yesterday'],
        ];
    }

    /**
     * German messages for the German form, because the app has no German validation
     * texts, and what to do about the end date in both languages.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return $this->input('locale') === 'de'
            ? [
                'name.required' => 'Bitte geben Sie Ihren Namen an.',
                'email.required' => 'Bitte geben Sie Ihre E-Mail-Adresse an.',
                'email.email' => 'Bitte geben Sie eine gültige E-Mail-Adresse an.',
                'requested_effective_date.required' => 'Bitte wählen Sie ein Datum oder „Zum nächstmöglichen Zeitpunkt“.',
                'requested_effective_date.date_format' => 'Bitte wählen Sie ein gültiges Datum.',
                'requested_effective_date.after_or_equal' => 'Dieses Datum liegt in der Vergangenheit. Bitte wählen Sie ein späteres Datum oder „Zum nächstmöglichen Zeitpunkt“.',
                'reason.max' => 'Der Grund darf höchstens 5000 Zeichen lang sein.',
            ]
            : [
                'requested_effective_date.required' => 'Please choose a date, or select “At the earliest possible date”.',
                'requested_effective_date.date_format' => 'Please choose a valid date.',
                'requested_effective_date.after_or_equal' => 'This date has passed. Please choose a later date, or select “At the earliest possible date”.',
            ];
    }

    public function contractNumber(): ?string
    {
        $number = trim((string) $this->validated('contract_number'));

        return $number === '' ? null : $number;
    }

    public function declarationLocale(): string
    {
        $locale = $this->validated('locale');

        return is_string($locale) ? $locale : ($this->getPreferredLanguage(BillingContract::LOCALES) ?? BillingContract::LOCALES[0]);
    }

    public function cancellationKind(): CancellationKind
    {
        return CancellationKind::tryFrom((string) $this->validated('cancellation_kind')) ?? CancellationKind::Ordinary;
    }

    public function reason(): ?string
    {
        $reason = trim((string) $this->validated('reason'));

        return $reason === '' ? null : $reason;
    }

    public function requestedEffectiveDate(): ?Carbon
    {
        $date = $this->validated('requested_effective_date');

        return is_string($date) ? Carbon::createFromFormat('!Y-m-d', $date) : null;
    }
}
