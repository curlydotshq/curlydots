<?php

namespace App\Modules\Billing\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Billing\Data\ContractDeclarationIntakeData;
use App\Modules\Billing\Data\ContractDeclarationReceiptData;
use App\Modules\Billing\Enums\ContractDeclarationType;
use App\Modules\Billing\Requests\ContractDeclarationRequest;
use App\Modules\Billing\Services\BillingContracts;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * "Vertrag hier widerrufen" and "Verträge hier kündigen": public, without login,
 * so customers can always reach them. Every submission is recorded and confirmed
 * by email at once, whether or not it matches a contract, and the answer never
 * says which; only the email does. It is carried out once confirmed through the
 * link sent to the contract's email address.
 */
class ApiContractDeclarationController extends Controller
{
    public function __construct(private BillingContracts $contracts) {}

    /**
     * Answers 204 while billing is enabled and 404 otherwise, so logged-out pages
     * know whether to link the forms.
     */
    public function available(): Response
    {
        return response()->noContent();
    }

    public function withdraw(ContractDeclarationRequest $request): ContractDeclarationIntakeData
    {
        return $this->declare(ContractDeclarationType::Withdrawal, $request);
    }

    public function cancel(ContractDeclarationRequest $request): ContractDeclarationIntakeData
    {
        return $this->declare(ContractDeclarationType::Cancellation, $request);
    }

    /**
     * The confirm button on the page the emailed link opens.
     */
    public function confirm(Request $request): ContractDeclarationReceiptData
    {
        $validated = $request->validate([
            'declaration' => ['required', 'integer'],
            'token' => ['required', 'string', 'max:128'],
        ]);

        $declaration = $this->contracts->confirm((int) $validated['declaration'], (string) $validated['token']);
        abort_if($declaration === null, 410, 'This link is invalid, already used or expired.');

        return ContractDeclarationReceiptData::fromModel($declaration);
    }

    private function declare(ContractDeclarationType $type, ContractDeclarationRequest $request): ContractDeclarationIntakeData
    {
        return ContractDeclarationIntakeData::fromModel($this->contracts->declare(
            type: $type,
            contractNumber: $request->contractNumber(),
            name: (string) $request->validated('name'),
            email: (string) $request->validated('email'),
            ipAddress: $request->ip(),
            locale: $request->declarationLocale(),
            cancellationKind: $request->cancellationKind(),
            reason: $request->reason(),
            requestedEffectiveDate: $request->requestedEffectiveDate(),
        ));
    }
}
