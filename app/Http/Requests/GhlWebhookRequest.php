<?php

namespace App\Http\Requests;

use App\Services\Ghl\GhlEventMapper;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates the webhook body before the controller runs (422 on failure).
 */
class GhlWebhookRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Authenticated by the VerifyGhlWebhook middleware.
        return true;
    }

    /** Normalize the payload before validation. */
    protected function prepareForValidation(): void
    {
        if (is_array($this->input('customData'))) {
            $this->merge($this->input('customData'));
        }

        if (is_string($this->input('direction'))) {
            $this->merge(['direction' => strtolower($this->input('direction'))]);
        }
    }

    public function rules(GhlEventMapper $mapper): array
    {
        return $mapper->rules();
    }
}
