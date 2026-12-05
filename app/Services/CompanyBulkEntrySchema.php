<?php

namespace App\Services;

use App\Models\CompanyBulkEntryBatch;
use App\Models\CompanyDocument;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class CompanyBulkEntrySchema
{
    /**
     * @return array<string, array{label: string, required: bool, aliases: array<int, string>}>
     */
    public function definitionsForDocumentType(string $type): array
    {
        return match ($type) {
            CompanyDocument::TYPE_LISTE_PERSONNEL => [
                'last_name' => [
                    'label' => 'Nom',
                    'required' => true,
                    'aliases' => ['nom', 'last name', 'lastname', 'surname'],
                ],
                'first_name' => [
                    'label' => 'Prénom',
                    'required' => true,
                    'aliases' => ['prenom', 'first name', 'firstname', 'given name'],
                ],
                'cin' => [
                    'label' => 'CIN',
                    'required' => true,
                    'aliases' => ['cin', 'n cin', 'numero cin', 'numero de cin', 'carte nationale identite'],
                ],
                'position' => [
                    'label' => 'Fonction / poste',
                    'required' => true,
                    'aliases' => ['fonction', 'poste', 'fonction poste', 'position', 'job title', 'job'],
                ],
                'locker_number' => [
                    'label' => 'Numéro de cadenas',
                    'required' => false,
                    'aliases' => ['numero cadenas', 'numero de cadenas', 'n cadenas', 'cadenas', 'lock number'],
                ],
            ],
            CompanyDocument::TYPE_LISTE_MATERIEL => [
                'designation' => [
                    'label' => 'Désignation',
                    'required' => true,
                    'aliases' => ['designation', 'nom', 'materiel', 'equipement', 'engin', 'machine'],
                ],
                'category' => [
                    'label' => 'Catégorie',
                    'required' => true,
                    'aliases' => ['categorie', 'category'],
                ],
                'assignment' => [
                    'label' => 'Affectation',
                    'required' => false,
                    'aliases' => ['affectation', 'chantier', 'destination', 'assignment'],
                ],
                'brand' => [
                    'label' => 'Marque',
                    'required' => false,
                    'aliases' => ['marque', 'brand'],
                ],
                'model' => [
                    'label' => 'Modèle',
                    'required' => false,
                    'aliases' => ['modele', 'model'],
                ],
                'serial_number' => [
                    'label' => 'Numéro de série',
                    'required' => true,
                    'aliases' => ['numero serie', 'numero de serie', 'n serie', 'n de serie', 'serial number', 'serial no', 'serial'],
                ],
                'registration_number' => [
                    'label' => 'Numéro d’immatriculation',
                    'required' => false,
                    'aliases' => ['immatriculation', 'numero immatriculation', 'n immatriculation', 'registration number'],
                ],
                'commissioned_at' => [
                    'label' => 'Date de mise en service',
                    'required' => false,
                    'aliases' => ['date mise en service', 'date de mise en service', 'mise en service', 'commissioned at'],
                ],
                'description' => [
                    'label' => 'Description',
                    'required' => false,
                    'aliases' => ['description', 'details'],
                ],
            ],
            CompanyDocument::TYPE_LISTE_OUTILLAGE => [
                'designation' => [
                    'label' => 'Désignation',
                    'required' => true,
                    'aliases' => ['designation', 'nom', 'outillage', 'outil', 'materiel', 'equipement'],
                ],
                'category' => [
                    'label' => 'Catégorie',
                    'required' => true,
                    'aliases' => ['categorie', 'category'],
                ],
                'internal_reference' => [
                    'label' => 'Référence',
                    'required' => false,
                    'aliases' => ['reference', 'ref', 'reference interne', 'code interne', 'code article'],
                ],
                'brand' => [
                    'label' => 'Marque',
                    'required' => false,
                    'aliases' => ['marque', 'brand'],
                ],
                'model' => [
                    'label' => 'Modèle',
                    'required' => false,
                    'aliases' => ['modele', 'model'],
                ],
                'serial_number' => [
                    'label' => 'Numéro de série',
                    'required' => true,
                    'aliases' => ['numero serie', 'numero de serie', 'n serie', 'n de serie', 'serial number', 'serial no', 'serial'],
                ],
                'quantity' => [
                    'label' => 'Quantité',
                    'required' => true,
                    'aliases' => ['quantite', 'qte', 'quantity', 'qty', 'nombre'],
                ],
                'physical_condition' => [
                    'label' => 'État physique',
                    'required' => false,
                    'aliases' => ['etat', 'etat physique', 'condition', 'physical condition'],
                ],
                'acquired_at' => [
                    'label' => 'Date d’acquisition',
                    'required' => false,
                    'aliases' => ['date acquisition', 'date d acquisition', 'acquired at'],
                ],
                'location' => [
                    'label' => 'Emplacement',
                    'required' => false,
                    'aliases' => ['emplacement', 'localisation', 'lieu', 'location'],
                ],
                'description' => [
                    'label' => 'Description',
                    'required' => false,
                    'aliases' => ['description', 'details'],
                ],
                'observations' => [
                    'label' => 'Observations',
                    'required' => false,
                    'aliases' => ['observation', 'observations', 'remarques', 'notes'],
                ],
            ],
            default => [],
        };
    }

    public function moduleForDocumentType(string $type): ?string
    {
        return match ($type) {
            CompanyDocument::TYPE_LISTE_PERSONNEL => CompanyBulkEntryBatch::MODULE_EMPLOYEES,
            CompanyDocument::TYPE_LISTE_MATERIEL => CompanyBulkEntryBatch::MODULE_MACHINERY,
            CompanyDocument::TYPE_LISTE_OUTILLAGE => CompanyBulkEntryBatch::MODULE_TOOLING,
            default => null,
        };
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(string $module): array
    {
        return match ($module) {
            CompanyBulkEntryBatch::MODULE_EMPLOYEES => [
                'last_name' => ['required', 'string', 'max:100'],
                'first_name' => ['required', 'string', 'max:100'],
                'cin' => ['required', 'string', 'max:50'],
                'position' => ['required', 'string', 'max:255'],
                'locker_number' => ['nullable', 'string', 'max:50'],
            ],
            CompanyBulkEntryBatch::MODULE_MACHINERY => [
                'designation' => ['required', 'string', 'max:150'],
                'category' => ['required', 'string', 'max:100'],
                'assignment' => ['nullable', 'string', 'max:255'],
                'brand' => ['nullable', 'string', 'max:100'],
                'model' => ['nullable', 'string', 'max:100'],
                'serial_number' => ['required', 'string', 'max:100'],
                'registration_number' => ['nullable', 'string', 'max:100'],
                'commissioned_at' => ['nullable', 'date'],
                'description' => ['nullable', 'string', 'max:5000'],
            ],
            CompanyBulkEntryBatch::MODULE_TOOLING => [
                'designation' => ['required', 'string', 'max:150'],
                'category' => ['required', 'string', 'max:100'],
                'internal_reference' => ['nullable', 'string', 'max:100'],
                'brand' => ['nullable', 'string', 'max:100'],
                'model' => ['nullable', 'string', 'max:100'],
                'serial_number' => ['required', 'string', 'max:100'],
                'quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
                'physical_condition' => ['nullable', 'in:new,good,average,damaged'],
                'acquired_at' => ['nullable', 'date'],
                'location' => ['nullable', 'string', 'max:255'],
                'description' => ['nullable', 'string', 'max:5000'],
                'observations' => ['nullable', 'string', 'max:5000'],
            ],
            default => throw new \InvalidArgumentException("Unsupported bulk entry module [{$module}]."),
        };
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function normalize(string $module, array $data): array
    {
        $allowedKeys = array_fill_keys(array_keys($this->rules($module)), true);
        $normalized = array_intersect_key($data, $allowedKeys);

        foreach ($normalized as $key => $value) {
            if (is_string($value)) {
                $normalized[$key] = trim($value);
            }
        }

        foreach (['cin', 'serial_number'] as $identifier) {
            if (isset($normalized[$identifier]) && is_string($normalized[$identifier])) {
                $normalized[$identifier] = Str::upper($normalized[$identifier]);
            }
        }

        if (isset($normalized['quantity']) && is_numeric($normalized['quantity'])) {
            $quantity = (float) $normalized['quantity'];

            if (floor($quantity) === $quantity) {
                $normalized['quantity'] = (string) (int) $quantity;
            }
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<int, string>
     */
    public function errors(string $module, array $data): array
    {
        return Validator::make(
            $this->normalize($module, $data),
            $this->rules($module),
            $this->messages(),
        )->errors()->all();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, array<int, string>>
     */
    public function fieldErrors(string $module, array $data): array
    {
        return Validator::make(
            $this->normalize($module, $data),
            $this->rules($module),
            $this->messages(),
        )->errors()->messages();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function validate(string $module, array $data): array
    {
        return Validator::make(
            $this->normalize($module, $data),
            $this->rules($module),
            $this->messages(),
        )->validate();
    }

    /**
     * @return array<string, string>
     */
    private function messages(): array
    {
        return [
            'last_name.required' => 'Le nom est obligatoire.',
            'first_name.required' => 'Le prénom est obligatoire.',
            'cin.required' => 'CIN obligatoire.',
            'position.required' => 'La fonction / le poste est obligatoire.',
            'designation.required' => 'La désignation est obligatoire.',
            'category.required' => 'La catégorie est obligatoire.',
            'serial_number.required' => 'Le numéro de série est obligatoire.',
            'quantity.required' => 'La quantité est obligatoire.',
            'quantity.integer' => 'La quantité doit être un nombre entier.',
            'quantity.min' => 'La quantité doit être supérieure ou égale à 1.',
            'quantity.max' => 'La quantité ne peut pas dépasser 1 000 000.',
            'physical_condition.in' => 'L’état physique doit être new, good, average ou damaged.',
            'commissioned_at.date' => 'La date de mise en service est invalide.',
            'acquired_at.date' => 'La date d’acquisition est invalide.',
        ];
    }
}
