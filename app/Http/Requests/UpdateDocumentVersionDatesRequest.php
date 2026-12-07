<?php

namespace App\Http\Requests;

use App\DocumentExpirationPolicy;
use App\Models\CompanyDocument;
use App\Models\CompanyEmployeeDocument;
use App\Models\CompanyMachineryDocument;
use App\Models\CompanyToolingDocument;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UpdateDocumentVersionDatesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $document = $this->route('document');

        abort_unless($document instanceof CompanyDocument
            || $document instanceof CompanyEmployeeDocument
            || $document instanceof CompanyMachineryDocument
            || $document instanceof CompanyToolingDocument, 404);

        return [
            'issued_at' => ['sometimes', 'nullable', 'date'],
            'expires_at' => DocumentExpirationPolicy::requiresExpirationDate($document::class, $document->type)
                ? ['sometimes', 'nullable', 'date']
                : ['prohibited'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $allowedKeys = ['issued_at', 'expires_at', '_token', '_method'];
        $unexpectedKeys = array_diff(array_keys($this->all()), $allowedKeys);

        if (array_intersect(['issued_at', 'expires_at'], array_keys($this->all())) === []) {
            $validator->after(function (Validator $validator): void {
                $validator->errors()->add(
                    'issued_at',
                    'Indiquez au moins une date à enregistrer.',
                );
            });
        }

        if ($unexpectedKeys !== []) {
            $validator->after(function (Validator $validator) use ($unexpectedKeys): void {
                $validator->errors()->add(
                    (string) reset($unexpectedKeys),
                    'Seules les dates d’émission et d’expiration peuvent être modifiées.',
                );
            });
        }
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'issued_at.date' => 'La date d’émission doit être une date valide.',
            'expires_at.date' => 'La date d’expiration doit être une date valide.',
            'expires_at.prohibited' => 'La date d’expiration ne s’applique pas à ce document.',
        ];
    }
}
