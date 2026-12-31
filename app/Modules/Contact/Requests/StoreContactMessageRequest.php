<?php

namespace App\Modules\Contact\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;

/**
 * The contact form on the public website. `website` is a honeypot that people never
 * see and `fill_seconds` is how long the form was open before it was sent; bots fill
 * the first or send faster than a person can type.
 */
class StoreContactMessageRequest extends FormRequest
{
    public const MINIMUM_FILL_SECONDS = 3;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string|In>>
     */
    public function rules(): array
    {
        return [
            'name' => ['nullable', 'string', 'max:100'],
            'email' => ['required', 'string', 'email', 'max:254'],
            'message' => ['required', 'string', 'max:5000'],
            'locale' => ['required', Rule::in(['en-US', 'de-DE'])],
            'website' => ['prohibited'],
            'fill_seconds' => ['required', 'numeric', 'min:'.self::MINIMUM_FILL_SECONDS],
        ];
    }
}
