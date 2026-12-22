<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyBulkEntryBatch;
use App\Models\CompanyBulkEntryRow;
use App\Models\CompanyDocument;
use App\Models\CompanyDocumentVersion;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\CompanyBulkEntryEmployeeSpreadsheetService;
use App\Services\CompanyBulkEntryRowWorkflowService;
use App\Services\CompanyBulkEntrySchema;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CompanyBulkEntryDocumentWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->seed(PermissionSeeder::class);
        Storage::fake('documents_private');
    }

    public static function supportedDocumentTypes(): array
    {
        return [
            'personnel' => [CompanyDocument::TYPE_LISTE_PERSONNEL],
            'machinery' => [CompanyDocument::TYPE_LISTE_MATERIEL],
            'tooling' => [CompanyDocument::TYPE_LISTE_OUTILLAGE],
        ];
    }

    #[DataProvider('supportedDocumentTypes')]
    public function test_excel_upload_creates_a_version_bound_draft_for_each_module(string $documentType): void
    {
        $provider = $this->makeUser('prestataire');
        $company = $this->makeCompany($provider);
        [$firstRow] = $this->sampleRows($documentType);

        [$document, $version, $batch, $originalContents] = $this->uploadSpreadsheet(
            $provider,
            $company,
            $documentType,
            [$firstRow],
        );

        $row = $batch->rows()->sole();

        $this->assertSame($company->getKey(), $batch->company_id);
        $this->assertSame($document->getKey(), $batch->source_document_id);
        $this->assertSame($version->getKey(), $batch->source_document_version_id);
        $this->assertSame(CompanyBulkEntryBatch::STATUS_DRAFT, $batch->status);
        $this->assertSame(CompanyBulkEntryRow::STATUS_DRAFT, $row->status);
        $this->assertSame(2, $row->source_row_number);
        $this->assertSame(CompanyBulkEntryBatch::SOURCE_EXCEL, $batch->source);
        $this->assertSame($version->file_name, $batch->source_file_name);
        $this->assertSame(1, $document->versions()->count());
        $this->assertSame(CompanyDocument::STATUS_PENDING, $document->status);
        Storage::disk('documents_private')->assertExists($version->file_path);
        $this->assertSame($originalContents, Storage::disk('documents_private')->get($version->file_path));
        $this->assertDatabaseHas('company_bulk_entry_row_histories', [
            'row_id' => $row->getKey(),
            'action' => 'created',
        ]);
        $this->assertSame(0, $company->employees()->count());
        $this->assertSame(0, $company->machinery()->count());
        $this->assertSame(0, $company->toolings()->count());

        $response = $this->actingAs($provider)
            ->get($this->managementUrl($company, $document, $version, $batch));

        $response->assertOk()
            ->assertSee($document->displayLabel())
            ->assertSee($version->file_name)
            ->assertSee('Version '.$version->version)
            ->assertSee('Télécharger le fichier original')
            ->assertSee('Télécharger Excel actualisé')
            ->assertSee('Modifier')
            ->assertSee('Supprimer');

        foreach (app(CompanyBulkEntrySchema::class)->definitionsForDocumentType($documentType) as $definition) {
            $response->assertSee($definition['label']);
        }

        $this->actingAs($provider)
            ->get(route('prestataire.companies.show', $company))
            ->assertOk()
            ->assertSee('Voir les données Excel')
            ->assertDontSee('Listes du personnel')
            ->assertDontSee('Les exports approuvés sont séparés du fichier documentaire.')
            ->assertDontSee('Aucune liste n’est encore liée à ce document.')
            ->assertSee($this->managementUrl($company, $document, $version, $batch), false);
        $this->actingAs($provider)
            ->get(route('prestataire.companies.documents.versions.download', [
                $company,
                $document,
                $version,
            ]))
            ->assertOk()
            ->assertDownload($version->file_name);

        $this->assertSame(1, CompanyBulkEntryBatch::query()
            ->where('source_document_version_id', $version->getKey())
            ->count());
    }

    #[DataProvider('supportedDocumentTypes')]
    public function test_provider_can_edit_add_remove_and_export_rows_without_changing_the_original(
        string $documentType,
    ): void {
        $provider = $this->makeUser('prestataire');
        $company = $this->makeCompany($provider);
        [$firstRow, $secondRow, $updatedRow, $newRow] = $this->sampleRows($documentType);
        [$document, $version, $batch, $originalContents] = $this->uploadSpreadsheet(
            $provider,
            $company,
            $documentType,
            [$firstRow, $secondRow],
        );
        $searchTerm = $secondRow['cin'] ?? $secondRow['serial_number'];
        $excludedTerm = $firstRow['cin'] ?? $firstRow['serial_number'];
        $this->actingAs($provider)
            ->get($this->managementUrl($company, $document, $version, $batch).'?q='.urlencode($searchTerm))
            ->assertOk()
            ->assertSee($searchTerm)
            ->assertDontSee($excludedTerm);

        [$firstBulkRow, $secondBulkRow] = $batch->rows()->orderBy('id')->get();

        if ($documentType === CompanyDocument::TYPE_LISTE_PERSONNEL) {
            $updatedRow['position'] = 'Responsable corrigée';
        } else {
            $updatedRow['designation'] = 'Équipement corrigé';
        }

        $rows = [
            $firstBulkRow->getKey() => ['id' => $firstBulkRow->getKey(), 'delete' => '0'] + $updatedRow,
            $secondBulkRow->getKey() => ['id' => $secondBulkRow->getKey(), 'delete' => '1'] + $secondRow,
        ];
        $saveResponse = $this->actingAs($provider)->put(
            $this->managementUrl($company, $document, $version, $batch),
            [
                'action' => 'save',
                'rows' => $rows,
                'new_rows' => [$newRow],
            ],
        );

        $saveResponse->assertRedirect($this->managementUrl($company, $document, $version, $batch));
        $firstBulkRow->refresh();
        $secondBulkRow->refresh();
        $newBulkRow = $batch->rows()->where('status', CompanyBulkEntryRow::STATUS_DRAFT)->orderByDesc('id')->firstOrFail();

        $fieldChanged = $documentType === CompanyDocument::TYPE_LISTE_PERSONNEL ? 'position' : 'designation';
        $this->assertSame($updatedRow[$fieldChanged], $firstBulkRow->data[$fieldChanged]);
        $this->assertSame(CompanyBulkEntryRow::STATUS_REMOVED, $secondBulkRow->status);
        $this->assertSame($newRow['serial_number'] ?? $newRow['cin'], $newBulkRow->data['serial_number'] ?? $newBulkRow->data['cin']);
        $this->assertDatabaseHas('company_bulk_entry_row_histories', [
            'row_id' => $firstBulkRow->getKey(),
            'action' => 'corrected',
        ]);
        $this->assertDatabaseHas('company_bulk_entry_row_histories', [
            'row_id' => $secondBulkRow->getKey(),
            'action' => 'removed',
        ]);
        $this->assertDatabaseHas('company_bulk_entry_row_histories', [
            'row_id' => $newBulkRow->getKey(),
            'action' => 'created',
        ]);

        $spreadsheetService = app(CompanyBulkEntryEmployeeSpreadsheetService::class);
        $export = $this->get(route('prestataire.companies.documents.excel.export', [
            $company,
            $document,
            $version,
            $batch,
        ]));
        $export->assertOk()
            ->assertDownload($spreadsheetService->exportFileName($batch));

        $temporaryPath = tempnam(sys_get_temp_dir(), 'bulk-entry-export-test-');
        $this->assertIsString($temporaryPath);

        try {
            file_put_contents($temporaryPath, $export->streamedContent());
            $spreadsheet = IOFactory::load($temporaryPath);

            try {
                $definitions = app(CompanyBulkEntrySchema::class)->definitionsForDocumentType($documentType);
                $lastColumn = Coordinate::stringFromColumnIndex(count($definitions));
                $exportedRows = $spreadsheet->getActiveSheet()
                    ->rangeToArray('A1:'.$lastColumn.'3', null, true, true, false);

                $this->assertSame(array_column($definitions, 'label'), $exportedRows[0]);
                $this->assertSame(
                    array_map(fn (string $field): string => (string) ($updatedRow[$field] ?? ''), array_keys($definitions)),
                    $exportedRows[1],
                );
                $this->assertSame(
                    array_map(fn (string $field): string => (string) ($newRow[$field] ?? ''), array_keys($definitions)),
                    $exportedRows[2],
                );
            } finally {
                $spreadsheet->disconnectWorksheets();
            }
        } finally {
            if (file_exists($temporaryPath)) {
                unlink($temporaryPath);
            }
        }

        $this->assertSame(1, $document->versions()->count());
        $this->assertSame(CompanyDocument::STATUS_PENDING, $document->fresh()->status);
        $this->assertSame($version->file_path, $document->fresh()->file_path);
        $this->assertSame($originalContents, Storage::disk('documents_private')->get($version->file_path));
    }

    public function test_provider_row_submission_returns_to_the_same_filtered_excel_page(): void
    {
        $provider = $this->makeUser('prestataire');
        $company = $this->makeCompany($provider);
        [$firstRow, $secondRow] = $this->sampleRows(CompanyDocument::TYPE_LISTE_PERSONNEL);
        [$document, $version, $batch] = $this->uploadSpreadsheet(
            $provider,
            $company,
            CompanyDocument::TYPE_LISTE_PERSONNEL,
            [$firstRow, $secondRow],
        );
        $rows = $batch->rows()->orderBy('id')->get();
        $searchTerm = $secondRow['cin'];
        $pageUrl = $this->managementUrl($company, $document, $version, $batch);

        $this->actingAs($provider)
            ->put($pageUrl, [
                'action' => 'submit',
                'page' => 2,
                'q' => $searchTerm,
                'rows' => [
                    $rows[0]->getKey() => ['id' => $rows[0]->getKey()] + $firstRow,
                    $rows[1]->getKey() => ['id' => $rows[1]->getKey()] + $secondRow,
                ],
            ])
            ->assertRedirect($pageUrl.'?page=2&q='.$searchTerm);

        $this->assertSame(
            [CompanyBulkEntryRow::STATUS_PENDING, CompanyBulkEntryRow::STATUS_PENDING],
            $rows->fresh()->pluck('status')->all(),
        );
    }

    #[DataProvider('supportedDocumentTypes')]
    public function test_manager_can_return_and_approve_submitted_rows_without_validating_the_document(
        string $documentType,
    ): void {
        $provider = $this->makeUser('prestataire');
        $company = $this->makeCompany($provider);
        $manager = $this->makeManager($provider, [
            'entreprises.view',
            'entreprises.download',
            'employees.view',
            'employees.validate',
            'employees.reject',
            'machinery.view',
            'machinery.approve',
            'machinery.reject',
            'toolings.view',
            'toolings.approve',
            'toolings.reject',
        ]);
        [$firstRow, , $updatedRow] = $this->sampleRows($documentType);
        [$document, $version, $batch, $originalContents] = $this->uploadSpreadsheet(
            $provider,
            $company,
            $documentType,
            [$firstRow],
        );
        $row = $batch->rows()->sole();
        $managementUrl = $this->managementUrl($company, $document, $version, $batch);

        $this->actingAs($provider)->put($managementUrl, [
            'action' => 'submit',
            'rows' => [$row->getKey() => ['id' => $row->getKey()] + $firstRow],
        ])->assertRedirect($managementUrl);

        $row->refresh();
        $batch->refresh();
        $this->assertSame(CompanyBulkEntryRow::STATUS_PENDING, $row->status);
        $this->assertSame(CompanyBulkEntryBatch::STATUS_PENDING, $batch->status);
        $this->assertSame(CompanyDocument::STATUS_PENDING, $document->fresh()->status);
        $this->assertSame(1, $document->versions()->count());
        $this->assertSame($version->file_path, $document->fresh()->file_path);
        $this->assertSame($originalContents, Storage::disk('documents_private')->get($version->file_path));

        $reviewUrl = route('gestionnaire.companies.documents.excel.review.show', [$company, $document]);
        $this->actingAs($manager)
            ->get($reviewUrl)
            ->assertOk()
            ->assertSee('Revue Gestionnaire de la liste Excel')
            ->assertSee($firstRow['designation'] ?? $firstRow['last_name'])
            ->assertSee('version '.$version->version)
            ->assertSee(route('gestionnaire.companies.documents.versions.download', [
                $company,
                $document,
                $version,
            ]), false);
        $this->actingAs($manager)
            ->get(route('gestionnaire.companies.documents.versions.download', [
                $company,
                $document,
                $version,
            ]))
            ->assertOk()
            ->assertDownload($version->file_name);

        $rowActions = [
            $company,
            $document,
            $batch,
            $row,
        ];
        $this->post(route('gestionnaire.companies.documents.excel.review.rows.return', $rowActions), [
            'reason' => 'Merci de vérifier les informations.',
        ])->assertRedirect($reviewUrl);

        $this->assertSame(CompanyBulkEntryRow::STATUS_RETURNED, $row->fresh()->status);
        $this->assertSame('Merci de vérifier les informations.', $row->fresh()->return_reason);
        $this->assertSame(CompanyDocument::STATUS_PENDING, $document->fresh()->status);

        if ($documentType === CompanyDocument::TYPE_LISTE_PERSONNEL) {
            $updatedRow['position'] = 'Responsable corrigée';
        } else {
            $updatedRow['designation'] = 'Équipement corrigé';
        }

        $this->actingAs($provider)->put($managementUrl, [
            'action' => 'submit',
            'rows' => [$row->getKey() => ['id' => $row->getKey()] + $updatedRow],
        ])->assertRedirect($managementUrl);

        $this->assertSame(CompanyBulkEntryRow::STATUS_PENDING, $row->fresh()->status);
        $this->actingAs($manager)
            ->post(route('gestionnaire.companies.documents.excel.review.rows.approve', $rowActions))
            ->assertRedirect($reviewUrl);

        $this->assertSame(CompanyBulkEntryRow::STATUS_APPROVED, $row->fresh()->status);
        $this->assertSame(CompanyDocument::STATUS_PENDING, $document->fresh()->status);
        $this->assertDatabaseHas('company_bulk_entry_row_histories', [
            'row_id' => $row->getKey(),
            'action' => 'returned',
            'reason' => 'Merci de vérifier les informations.',
        ]);
        $this->assertDatabaseHas('company_bulk_entry_row_histories', [
            'row_id' => $row->getKey(),
            'action' => 'approved',
        ]);
    }

    #[DataProvider('supportedDocumentTypes')]
    public function test_manager_can_approve_multiple_submitted_rows_for_each_excel_module(string $documentType): void
    {
        $provider = $this->makeUser('prestataire');
        $company = $this->makeCompany($provider);
        $manager = $this->makeManager($provider, [
            'entreprises.view',
            'entreprises.validate',
            'employees.view',
            'employees.validate',
            'employees.reject',
            'machinery.view',
            'machinery.approve',
            'machinery.reject',
            'toolings.view',
            'toolings.approve',
            'toolings.reject',
        ]);
        [$firstRow, $secondRow] = $this->sampleRows($documentType);
        [$document, $version, $batch] = $this->uploadSpreadsheet(
            $provider,
            $company,
            $documentType,
            [$firstRow, $secondRow],
        );
        $rows = $batch->rows()->orderBy('id')->get();
        $this->submitRows($provider, $company, $document, $version, $batch, [$firstRow, $secondRow]);

        $reviewUrl = route('gestionnaire.companies.documents.excel.review.show', [$company, $document]);
        $this->actingAs($manager)
            ->get($reviewUrl)
            ->assertOk()
            ->assertSee('Tout sélectionner')
            ->assertSee('data-select-all', false)
            ->assertSee('data-row-select', false)
            ->assertSee('selectAll.indeterminate', false);

        $this->actingAs($manager)
            ->post(route('gestionnaire.companies.documents.excel.review.rows.approve-selected', [
                $company,
                $document,
            ]), [
                'row_ids' => $rows->modelKeys(),
            ])
            ->assertRedirect($reviewUrl)
            ->assertSessionHas('status', fn (string $status): bool => str_contains($status, '2 ligne(s) approuvée(s).')
                && str_contains($status, 'Le document Excel a également été validé.'));

        $this->assertSame(
            [CompanyBulkEntryRow::STATUS_APPROVED, CompanyBulkEntryRow::STATUS_APPROVED],
            $rows->fresh()->pluck('status')->all(),
        );
        $this->assertSame(CompanyDocument::STATUS_VALIDATED, $document->fresh()->status);
        foreach ($rows as $row) {
            $this->assertDatabaseHas('company_bulk_entry_row_histories', [
                'row_id' => $row->getKey(),
                'action' => 'approved',
            ]);
        }
        $this->assertSame(
            2,
            match ($documentType) {
                CompanyDocument::TYPE_LISTE_PERSONNEL => $company->employees()->count(),
                CompanyDocument::TYPE_LISTE_MATERIEL => $company->machinery()->count(),
                CompanyDocument::TYPE_LISTE_OUTILLAGE => $company->toolings()->count(),
            },
        );
    }

    #[DataProvider('supportedDocumentTypes')]
    public function test_approving_the_last_current_excel_row_automatically_validates_its_document(
        string $documentType,
    ): void {
        $provider = $this->makeUser('prestataire');
        $company = $this->makeCompany($provider);
        $manager = $this->makeManager($provider, [
            'entreprises.view',
            'entreprises.validate',
            'employees.view',
            'employees.validate',
            'machinery.view',
            'machinery.approve',
            'toolings.view',
            'toolings.approve',
        ]);
        [$firstRow, $secondRow] = $this->sampleRows($documentType);
        [$document, $version, $batch] = $this->uploadSpreadsheet(
            $provider,
            $company,
            $documentType,
            [$firstRow, $secondRow],
        );
        $rows = $batch->rows()->orderBy('id')->get();
        $this->submitRows($provider, $company, $document, $version, $batch, [$firstRow, $secondRow]);
        $reviewUrl = route('gestionnaire.companies.documents.excel.review.show', [$company, $document]);

        $this->actingAs($manager)
            ->post(route('gestionnaire.companies.documents.excel.review.rows.approve-selected', [
                $company,
                $document,
            ]), [
                'row_ids' => [$rows[0]->getKey()],
            ])
            ->assertRedirect($reviewUrl);

        $this->assertSame(CompanyDocument::STATUS_PENDING, $document->fresh()->status);
        $this->assertSame(CompanyBulkEntryRow::STATUS_APPROVED, $rows[0]->fresh()->status);
        $this->assertSame(CompanyBulkEntryRow::STATUS_PENDING, $rows[1]->fresh()->status);

        $this->post(route('gestionnaire.companies.documents.excel.review.rows.approve-selected', [
            $company,
            $document,
        ]), [
            'row_ids' => [$rows[1]->getKey()],
            'page' => 2,
        ])
            ->assertRedirect($reviewUrl.'?page=2')
            ->assertSessionHas('status', fn (string $status): bool => str_contains($status, 'Le document Excel a également été validé.'));

        $this->assertSame(CompanyDocument::STATUS_VALIDATED, $document->fresh()->status);
        $this->assertSame($manager->getKey(), $document->fresh()->validated_by);
        $this->assertSame(
            [CompanyBulkEntryRow::STATUS_APPROVED, CompanyBulkEntryRow::STATUS_APPROVED],
            $rows->fresh()->pluck('status')->all(),
        );
        $this->assertDatabaseHas('company_review_histories', [
            'company_id' => $company->getKey(),
            'company_document_id' => $document->getKey(),
            'user_id' => $manager->getKey(),
            'action' => 'document_validated',
            'to_status' => CompanyDocument::STATUS_VALIDATED,
        ]);
        $this->assertSame(1, $company->reviewHistory()
            ->where('company_document_id', $document->getKey())
            ->where('action', 'document_validated')
            ->count());
    }

    public function test_grouped_return_requires_a_reason_and_ignores_already_approved_rows(): void
    {
        $provider = $this->makeUser('prestataire');
        $company = $this->makeCompany($provider);
        $manager = $this->makeManager($provider, [
            'entreprises.view',
            'employees.view',
            'employees.validate',
            'employees.reject',
        ]);
        [$firstRow, $secondRow] = $this->sampleRows(CompanyDocument::TYPE_LISTE_PERSONNEL);
        [$document, $version, $batch] = $this->uploadSpreadsheet(
            $provider,
            $company,
            CompanyDocument::TYPE_LISTE_PERSONNEL,
            [$firstRow, $secondRow],
        );
        $rows = $batch->rows()->orderBy('id')->get();
        $this->submitRows($provider, $company, $document, $version, $batch, [$firstRow, $secondRow]);
        $reviewUrl = route('gestionnaire.companies.documents.excel.review.show', [$company, $document]);
        $this->actingAs($manager)->post(route('gestionnaire.companies.documents.excel.review.rows.approve', [
            $company,
            $document,
            $batch,
            $rows[0],
        ]))->assertRedirect($reviewUrl);

        $this->from($reviewUrl)
            ->post(route('gestionnaire.companies.documents.excel.review.rows.return-selected', [
                $company,
                $document,
            ]), [
                'row_ids' => $rows->modelKeys(),
            ])
            ->assertSessionHasErrors('reason');

        $this->assertSame(CompanyBulkEntryRow::STATUS_PENDING, $rows[1]->fresh()->status);

        $this->actingAs($manager)
            ->post(route('gestionnaire.companies.documents.excel.review.rows.return-selected', [
                $company,
                $document,
            ]), [
                'row_ids' => $rows->modelKeys(),
                'reason' => 'Veuillez corriger les informations.',
            ])
            ->assertRedirect($reviewUrl)
            ->assertSessionHas('status', fn (string $status): bool => str_contains($status, '1 ligne(s) retournée(s). 1 ligne(s) ignorée(s).'));

        $this->assertSame(CompanyBulkEntryRow::STATUS_APPROVED, $rows[0]->fresh()->status);
        $this->assertSame(CompanyBulkEntryRow::STATUS_RETURNED, $rows[1]->fresh()->status);
        $this->assertSame('Veuillez corriger les informations.', $rows[1]->fresh()->return_reason);
        $this->assertSame(CompanyDocument::STATUS_PENDING, $document->fresh()->status);
    }

    #[DataProvider('supportedDocumentTypes')]
    public function test_global_excel_document_approval_approves_all_eligible_current_rows(string $documentType): void
    {
        $provider = $this->makeUser('prestataire');
        $company = $this->makeCompany($provider);
        $manager = $this->makeManager($provider, [
            'entreprises.view',
            'entreprises.validate',
            'employees.view',
            'employees.validate',
            'machinery.view',
            'machinery.approve',
            'toolings.view',
            'toolings.approve',
        ]);
        [$firstRow, $secondRow] = $this->sampleRows($documentType);
        [$document, $version, $batch] = $this->uploadSpreadsheet(
            $provider,
            $company,
            $documentType,
            [$firstRow, $secondRow],
        );
        $rows = $batch->rows()->orderBy('id')->get();
        $this->submitRows($provider, $company, $document, $version, $batch, [$firstRow, $secondRow]);

        $this->actingAs($manager)
            ->post(route('gestionnaire.companies.documents.approve', [$company, $document]))
            ->assertRedirect(route('gestionnaire.companies.show', $company))
            ->assertSessionHas('status', fn (string $status): bool => str_contains($status, '2 ligne(s) de la version Excel courante approuvée(s).'));

        $this->assertSame(CompanyDocument::STATUS_VALIDATED, $document->fresh()->status);
        $this->assertSame(
            [CompanyBulkEntryRow::STATUS_APPROVED, CompanyBulkEntryRow::STATUS_APPROVED],
            $rows->fresh()->pluck('status')->all(),
        );
        $this->assertDatabaseHas('company_review_histories', [
            'company_document_id' => $document->getKey(),
            'action' => 'document_validated',
        ]);

        foreach ($rows as $row) {
            $approvedRow = $row->fresh();
            $this->assertSame($manager->getKey(), $approvedRow->reviewed_by);
            $this->assertNotNull($approvedRow->approved_at);
            $this->assertSame(1, $approvedRow->history()->where('action', 'approved')->count());
            $this->assertDatabaseHas('company_bulk_entry_row_histories', [
                'row_id' => $row->getKey(),
                'user_id' => $manager->getKey(),
                'action' => 'approved',
                'from_status' => CompanyBulkEntryRow::STATUS_PENDING,
                'to_status' => CompanyBulkEntryRow::STATUS_APPROVED,
            ]);
        }

        $this->post(route('gestionnaire.companies.documents.approve', [$company, $document]))
            ->assertStatus(409);

        $this->assertSame(2, $rows->fresh()->filter(
            fn (CompanyBulkEntryRow $row): bool => $row->history()->where('action', 'approved')->count() === 1,
        )->count());
        $this->assertSame(2, match ($documentType) {
            CompanyDocument::TYPE_LISTE_PERSONNEL => $company->employees()->count(),
            CompanyDocument::TYPE_LISTE_MATERIEL => $company->machinery()->count(),
            CompanyDocument::TYPE_LISTE_OUTILLAGE => $company->toolings()->count(),
        });
    }

    #[DataProvider('supportedDocumentTypes')]
    public function test_global_excel_document_approval_leaves_unsubmitted_current_rows_in_draft(string $documentType): void
    {
        $provider = $this->makeUser('prestataire');
        $company = $this->makeCompany($provider);
        $manager = $this->makeManager($provider, [
            'entreprises.view',
            'entreprises.validate',
            'employees.view',
            'employees.validate',
            'machinery.view',
            'machinery.approve',
            'toolings.view',
            'toolings.approve',
        ]);
        [$firstRow, $secondRow] = $this->sampleRows($documentType);
        [$document, , $batch] = $this->uploadSpreadsheet(
            $provider,
            $company,
            $documentType,
            [$firstRow, $secondRow],
        );
        $rows = $batch->rows()->orderBy('id')->get();
        app(CompanyBulkEntryRowWorkflowService::class)->submitRow($rows[0], $provider);

        $this->actingAs($manager)
            ->post(route('gestionnaire.companies.documents.approve', [$company, $document]))
            ->assertRedirect(route('gestionnaire.companies.show', $company));

        $this->assertSame(CompanyDocument::STATUS_VALIDATED, $document->fresh()->status);
        $this->assertSame(
            [CompanyBulkEntryRow::STATUS_APPROVED, CompanyBulkEntryRow::STATUS_DRAFT],
            $rows->fresh()->pluck('status')->all(),
        );
        $this->assertDatabaseMissing('company_bulk_entry_row_histories', [
            'row_id' => $rows[1]->getKey(),
            'action' => 'approved',
        ]);
        $this->assertSame(1, match ($documentType) {
            CompanyDocument::TYPE_LISTE_PERSONNEL => $company->employees()->count(),
            CompanyDocument::TYPE_LISTE_MATERIEL => $company->machinery()->count(),
            CompanyDocument::TYPE_LISTE_OUTILLAGE => $company->toolings()->count(),
        });
    }

    #[DataProvider('supportedDocumentTypes')]
    public function test_global_excel_document_approval_remains_blocked_by_returned_current_rows(string $documentType): void
    {
        $provider = $this->makeUser('prestataire');
        $company = $this->makeCompany($provider);
        $manager = $this->makeManager($provider, [
            'entreprises.view',
            'entreprises.validate',
            'employees.view',
            'employees.validate',
            'employees.reject',
            'machinery.view',
            'machinery.approve',
            'machinery.reject',
            'toolings.view',
            'toolings.approve',
            'toolings.reject',
        ]);
        [$firstRow, $secondRow] = $this->sampleRows($documentType);
        [$document, $version, $batch] = $this->uploadSpreadsheet(
            $provider,
            $company,
            $documentType,
            [$firstRow, $secondRow],
        );
        $rows = $batch->rows()->orderBy('id')->get();
        $this->submitRows($provider, $company, $document, $version, $batch, [$firstRow, $secondRow]);
        $this->actingAs($manager)
            ->post(route('gestionnaire.companies.documents.excel.review.rows.return', [
                $company,
                $document,
                $batch,
                $rows[1],
            ]), [
                'reason' => 'Veuillez corriger cette ligne.',
            ])
            ->assertRedirect(route('gestionnaire.companies.documents.excel.review.show', [
                $company,
                $document,
            ]));

        $this->post(route('gestionnaire.companies.documents.approve', [$company, $document]))
            ->assertSessionHasErrors('excel_rows');

        $this->assertSame(CompanyDocument::STATUS_PENDING, $document->fresh()->status);
        $this->assertSame(
            [CompanyBulkEntryRow::STATUS_PENDING, CompanyBulkEntryRow::STATUS_RETURNED],
            $rows->fresh()->pluck('status')->all(),
        );
        $this->assertSame(0, match ($documentType) {
            CompanyDocument::TYPE_LISTE_PERSONNEL => $company->employees()->count(),
            CompanyDocument::TYPE_LISTE_MATERIEL => $company->machinery()->count(),
            CompanyDocument::TYPE_LISTE_OUTILLAGE => $company->toolings()->count(),
        });
        $this->assertDatabaseMissing('company_bulk_entry_row_histories', [
            'row_id' => $rows[0]->getKey(),
            'action' => 'approved',
        ]);
    }

    public function test_global_document_approval_is_blocked_until_excel_rows_are_submitted(): void
    {
        $provider = $this->makeUser('prestataire');
        $company = $this->makeCompany($provider);
        $manager = $this->makeManager($provider, [
            'entreprises.view',
            'entreprises.validate',
            'employees.view',
            'employees.validate',
        ]);
        [$rowData] = $this->sampleRows(CompanyDocument::TYPE_LISTE_PERSONNEL);
        [$document, , $batch] = $this->uploadSpreadsheet(
            $provider,
            $company,
            CompanyDocument::TYPE_LISTE_PERSONNEL,
            [$rowData],
        );
        $row = $batch->rows()->sole();

        $this->actingAs($manager)
            ->post(route('gestionnaire.companies.documents.approve', [$company, $document]))
            ->assertSessionHasErrors('excel_rows');

        $this->assertSame(CompanyDocument::STATUS_PENDING, $document->fresh()->status);
        $this->assertSame(CompanyBulkEntryRow::STATUS_DRAFT, $row->fresh()->status);
        $this->assertSame(0, $company->employees()->count());
    }

    public function test_global_excel_approval_does_not_approve_rows_from_a_replaced_version(): void
    {
        $provider = $this->makeUser('prestataire');
        $company = $this->makeCompany($provider);
        $manager = $this->makeManager($provider, [
            'entreprises.view',
            'entreprises.validate',
            'employees.view',
            'employees.validate',
        ]);
        [$oldData] = $this->sampleRows(CompanyDocument::TYPE_LISTE_PERSONNEL);
        [$document, $oldVersion, $oldBatch] = $this->uploadSpreadsheet(
            $provider,
            $company,
            CompanyDocument::TYPE_LISTE_PERSONNEL,
            [$oldData],
        );
        $oldRow = $oldBatch->rows()->sole();
        $this->submitRows($provider, $company, $document, $oldVersion, $oldBatch, [$oldData]);

        [$currentVersion, $currentBatch] = $this->replaceSpreadsheet(
            $provider,
            $company,
            $document,
            CompanyDocument::TYPE_LISTE_PERSONNEL,
            [$this->sampleRows(CompanyDocument::TYPE_LISTE_PERSONNEL)[1]],
        );
        $this->actingAs($provider)
            ->put($this->managementUrl($company, $document, $oldVersion, $oldBatch), [
                'action' => 'submit',
                'rows' => [$oldRow->getKey() => ['id' => $oldRow->getKey()] + $oldData],
            ])
            ->assertStatus(409);

        $currentRow = $currentBatch->rows()->sole();
        $this->submitRows(
            $provider,
            $company,
            $document,
            $currentVersion,
            $currentBatch,
            [$this->sampleRows(CompanyDocument::TYPE_LISTE_PERSONNEL)[1]],
        );

        $this->actingAs($manager)
            ->post(route('gestionnaire.companies.documents.approve', [$company, $document]))
            ->assertRedirect(route('gestionnaire.companies.show', $company));

        $this->assertSame(CompanyBulkEntryRow::STATUS_PENDING, $oldRow->fresh()->status);
        $this->assertSame(CompanyBulkEntryRow::STATUS_APPROVED, $currentRow->fresh()->status);
        $this->assertSame(1, $company->employees()->count());
        $this->assertSame('AB1002', $company->employees()->sole()->cin);
    }

    public function test_global_excel_approval_rolls_back_all_rows_when_a_later_row_is_a_duplicate(): void
    {
        $provider = $this->makeUser('prestataire');
        $company = $this->makeCompany($provider);
        $manager = $this->makeManager($provider, [
            'entreprises.view',
            'entreprises.validate',
            'machinery.view',
            'machinery.approve',
        ]);
        [$firstRow, $secondRow] = $this->sampleRows(CompanyDocument::TYPE_LISTE_MATERIEL);
        [$document, $version, $batch] = $this->uploadSpreadsheet(
            $provider,
            $company,
            CompanyDocument::TYPE_LISTE_MATERIEL,
            [$firstRow, $secondRow],
        );
        $rows = $batch->rows()->orderBy('id')->get();
        $this->submitRows($provider, $company, $document, $version, $batch, [$firstRow, $secondRow]);
        $company->machinery()->create([
            'designation' => 'Engin déjà enregistré',
            'category' => 'Transport',
            'serial_number' => $secondRow['serial_number'],
        ]);

        $this->actingAs($manager)
            ->post(route('gestionnaire.companies.documents.approve', [$company, $document]))
            ->assertSessionHasErrors('data.serial_number');

        $this->assertSame(CompanyDocument::STATUS_PENDING, $document->fresh()->status);
        $this->assertSame(
            [CompanyBulkEntryRow::STATUS_PENDING, CompanyBulkEntryRow::STATUS_PENDING],
            $rows->fresh()->pluck('status')->all(),
        );
        $this->assertSame(1, $company->machinery()->count());
        $this->assertDatabaseMissing('company_bulk_entry_row_histories', [
            'row_id' => $rows[0]->getKey(),
            'action' => 'approved',
        ]);
    }

    public function test_global_excel_approval_requires_module_permission_and_an_active_company(): void
    {
        $provider = $this->makeUser('prestataire');
        $company = $this->makeCompany($provider);
        $manager = $this->makeManager($provider, ['entreprises.view', 'entreprises.validate']);
        [$rowData] = $this->sampleRows(CompanyDocument::TYPE_LISTE_PERSONNEL);
        [$document, $version, $batch] = $this->uploadSpreadsheet(
            $provider,
            $company,
            CompanyDocument::TYPE_LISTE_PERSONNEL,
            [$rowData],
        );
        $row = $batch->rows()->sole();
        $this->submitRows($provider, $company, $document, $version, $batch, [$rowData]);

        $this->actingAs($manager)
            ->post(route('gestionnaire.companies.documents.excel.review.rows.approve-selected', [
                $company,
                $document,
            ]), [
                'row_ids' => [$row->getKey()],
            ])
            ->assertForbidden();

        $this->actingAs($manager)
            ->post(route('gestionnaire.companies.documents.approve', [$company, $document]))
            ->assertForbidden();

        $this->assertSame(CompanyDocument::STATUS_PENDING, $document->fresh()->status);
        $this->assertSame(CompanyBulkEntryRow::STATUS_PENDING, $row->fresh()->status);

        $manager->permissions()->attach(Permission::query()->where('name', 'employees.validate')->value('id'));
        $company->update(['is_active' => false]);

        $this->actingAs($manager)
            ->post(route('gestionnaire.companies.documents.excel.review.rows.approve-selected', [
                $company,
                $document,
            ]), [
                'row_ids' => [$row->getKey()],
            ])
            ->assertStatus(409);

        $this->actingAs($manager)
            ->post(route('gestionnaire.companies.documents.approve', [$company, $document]))
            ->assertStatus(409);

        $this->assertSame(CompanyDocument::STATUS_PENDING, $document->fresh()->status);
        $this->assertSame(CompanyBulkEntryRow::STATUS_PENDING, $row->fresh()->status);
        $this->assertSame(0, $company->employees()->count());
    }

    public function test_prestataire_cannot_access_another_companys_version_bound_excel_batch(): void
    {
        $owner = $this->makeUser('prestataire');
        $company = $this->makeCompany($owner);
        [$firstRow] = $this->sampleRows(CompanyDocument::TYPE_LISTE_PERSONNEL);
        [$document, $version, $batch] = $this->uploadSpreadsheet(
            $owner,
            $company,
            CompanyDocument::TYPE_LISTE_PERSONNEL,
            [$firstRow],
        );
        $otherProvider = $this->makeUser('prestataire');

        $this->actingAs($otherProvider)
            ->get($this->managementUrl($company, $document, $version, $batch))
            ->assertNotFound();
    }

    public function test_manager_must_have_module_view_permission_for_the_new_review_interface(): void
    {
        $provider = $this->makeUser('prestataire');
        $company = $this->makeCompany($provider);
        $manager = $this->makeManager($provider, ['entreprises.view']);
        $document = $company->documents()->create([
            'type' => CompanyDocument::TYPE_LISTE_PERSONNEL,
            'label' => CompanyDocument::labelForType(CompanyDocument::TYPE_LISTE_PERSONNEL),
            'status' => CompanyDocument::STATUS_PENDING,
            'file_name' => 'liste-personnel.xlsx',
            'file_path' => 'companies/'.$company->getKey().'/liste-personnel.xlsx',
        ]);

        $this->actingAs($manager)
            ->get(route('gestionnaire.companies.documents.excel.review.show', [$company, $document]))
            ->assertForbidden();
    }

    /**
     * @return array{array<string, mixed>, array<string, mixed>, array<string, mixed>, array<string, mixed>}
     */
    private function sampleRows(string $documentType): array
    {
        return match ($documentType) {
            CompanyDocument::TYPE_LISTE_PERSONNEL => [
                [
                    'last_name' => 'Amrani',
                    'first_name' => 'Salma',
                    'cin' => 'AB1001',
                    'position' => 'Technicienne',
                    'locker_number' => 'CAD-01',
                ],
                [
                    'last_name' => 'Benali',
                    'first_name' => 'Leila',
                    'cin' => 'AB1002',
                    'position' => 'Conductrice',
                    'locker_number' => 'CAD-02',
                ],
                [
                    'last_name' => 'Amrani',
                    'first_name' => 'Salma',
                    'cin' => 'AB1001',
                    'position' => 'Technicienne mise à jour',
                    'locker_number' => 'CAD-01',
                ],
                [
                    'last_name' => 'Idrissi',
                    'first_name' => 'Nora',
                    'cin' => 'AB1003',
                    'position' => 'Responsable',
                    'locker_number' => 'CAD-03',
                ],
            ],
            CompanyDocument::TYPE_LISTE_MATERIEL => [
                [
                    'designation' => 'Chariot élévateur',
                    'category' => 'Engin',
                    'assignment' => 'Dépôt',
                    'brand' => 'Alfa',
                    'model' => 'M1',
                    'serial_number' => 'ENG-001',
                    'registration_number' => 'AB-001',
                    'commissioned_at' => '2024-01-01',
                    'description' => 'Chariot principal',
                ],
                [
                    'designation' => 'Compresseur',
                    'category' => 'Air',
                    'assignment' => 'Atelier',
                    'brand' => 'Beta',
                    'model' => 'C2',
                    'serial_number' => 'ENG-002',
                    'registration_number' => 'AB-002',
                    'commissioned_at' => '2024-02-01',
                    'description' => 'Compresseur secondaire',
                ],
                [
                    'designation' => 'Chariot élévateur mis à jour',
                    'category' => 'Engin',
                    'assignment' => 'Dépôt',
                    'brand' => 'Alfa',
                    'model' => 'M1',
                    'serial_number' => 'ENG-001',
                    'registration_number' => 'AB-001',
                    'commissioned_at' => '2024-01-01',
                    'description' => 'Chariot principal',
                ],
                [
                    'designation' => 'Grue mobile',
                    'category' => 'Levage',
                    'assignment' => 'Chantier',
                    'brand' => 'Gamma',
                    'model' => 'G3',
                    'serial_number' => 'ENG-003',
                    'registration_number' => 'AB-003',
                    'commissioned_at' => '2024-03-01',
                    'description' => 'Grue additionnelle',
                ],
            ],
            CompanyDocument::TYPE_LISTE_OUTILLAGE => [
                [
                    'designation' => 'Perceuse',
                    'category' => 'Électroportatif',
                    'internal_reference' => 'REF-001',
                    'brand' => 'Delta',
                    'model' => 'P1',
                    'serial_number' => 'OUT-001',
                    'quantity' => '2',
                    'physical_condition' => 'good',
                    'acquired_at' => '2024-01-01',
                    'location' => 'Atelier',
                    'description' => 'Perceuse atelier',
                    'observations' => 'Vérifiée',
                ],
                [
                    'designation' => 'Meuleuse',
                    'category' => 'Électroportatif',
                    'internal_reference' => 'REF-002',
                    'brand' => 'Epsilon',
                    'model' => 'M2',
                    'serial_number' => 'OUT-002',
                    'quantity' => '1',
                    'physical_condition' => 'average',
                    'acquired_at' => '2024-02-01',
                    'location' => 'Magasin',
                    'description' => 'Meuleuse mobile',
                    'observations' => 'À contrôler',
                ],
                [
                    'designation' => 'Perceuse mise à jour',
                    'category' => 'Électroportatif',
                    'internal_reference' => 'REF-001',
                    'brand' => 'Delta',
                    'model' => 'P1',
                    'serial_number' => 'OUT-001',
                    'quantity' => '2',
                    'physical_condition' => 'good',
                    'acquired_at' => '2024-01-01',
                    'location' => 'Atelier',
                    'description' => 'Perceuse atelier',
                    'observations' => 'Vérifiée',
                ],
                [
                    'designation' => 'Clé dynamométrique',
                    'category' => 'Clé',
                    'internal_reference' => 'REF-003',
                    'brand' => 'Zeta',
                    'model' => 'K3',
                    'serial_number' => 'OUT-003',
                    'quantity' => '3',
                    'physical_condition' => 'new',
                    'acquired_at' => '2024-03-01',
                    'location' => 'Atelier',
                    'description' => 'Clé de précision',
                    'observations' => 'Nouvel achat',
                ],
            ],
        };
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array{CompanyDocument, CompanyDocumentVersion, CompanyBulkEntryBatch, string}
     */
    private function uploadSpreadsheet(
        User $provider,
        Company $company,
        string $documentType,
        array $rows,
    ): array {
        $file = $this->excelFile($documentType, $rows);
        $originalContents = file_get_contents($file->getPathname());
        try {
            $response = $this->actingAs($provider)->post(
                route('prestataire.companies.documents.store', [
                    $company,
                    $documentType,
                ]),
                ['document' => $file],
            );
            $response->assertRedirect();
        } finally {
            if (file_exists($file->getPathname())) {
                unlink($file->getPathname());
            }
        }

        $document = $company->documents()->where('type', $documentType)->sole();
        $version = $document->currentVersionData();
        $this->assertInstanceOf(CompanyDocumentVersion::class, $version);
        $batch = CompanyBulkEntryBatch::query()
            ->where('source_document_version_id', $version->getKey())
            ->sole();
        $response->assertRedirect($this->managementUrl($company, $document, $version, $batch));

        return [$document, $version, $batch, $originalContents];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rowsData
     */
    private function submitRows(
        User $provider,
        Company $company,
        CompanyDocument $document,
        CompanyDocumentVersion $version,
        CompanyBulkEntryBatch $batch,
        array $rowsData,
    ): void {
        $rows = $batch->rows()
            ->whereIn('status', [CompanyBulkEntryRow::STATUS_DRAFT, CompanyBulkEntryRow::STATUS_RETURNED])
            ->orderBy('id')
            ->get();
        $submittedRows = [];

        foreach ($rows as $index => $row) {
            $submittedRows[$row->getKey()] = ['id' => $row->getKey()] + $rowsData[$index];
        }

        $managementUrl = $this->managementUrl($company, $document, $version, $batch);
        $this->actingAs($provider)
            ->put($managementUrl, [
                'action' => 'submit',
                'rows' => $submittedRows,
            ])
            ->assertRedirect($managementUrl);
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array{CompanyDocumentVersion, CompanyBulkEntryBatch}
     */
    private function replaceSpreadsheet(
        User $provider,
        Company $company,
        CompanyDocument $document,
        string $documentType,
        array $rows,
    ): array {
        $file = $this->excelFile($documentType, $rows);

        try {
            $this->actingAs($provider)
                ->post(route('prestataire.companies.documents.store', [$company, $documentType]), [
                    'document' => $file,
                ])
                ->assertRedirect();
        } finally {
            if (file_exists($file->getPathname())) {
                unlink($file->getPathname());
            }
        }

        $version = $document->fresh()->currentVersionData();
        $this->assertInstanceOf(CompanyDocumentVersion::class, $version);
        $batch = CompanyBulkEntryBatch::query()
            ->where('source_document_version_id', $version->getKey())
            ->sole();

        return [$version, $batch];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function excelFile(string $documentType, array $rows): UploadedFile
    {
        $definitions = app(CompanyBulkEntrySchema::class)->definitionsForDocumentType($documentType);
        $spreadsheet = new Spreadsheet;
        $worksheet = $spreadsheet->getActiveSheet();

        foreach (array_values($definitions) as $index => $definition) {
            $column = Coordinate::stringFromColumnIndex($index + 1);
            $worksheet->setCellValue($column.'1', $definition['label']);
        }

        foreach ($rows as $rowIndex => $row) {
            foreach (array_keys($definitions) as $columnIndex => $field) {
                $column = Coordinate::stringFromColumnIndex($columnIndex + 1);
                $worksheet->setCellValue($column.($rowIndex + 2), $row[$field] ?? '');
            }
        }

        $path = tempnam(sys_get_temp_dir(), 'bulk-entry-document-');
        (new Xlsx($spreadsheet))->save($path);
        $spreadsheet->disconnectWorksheets();

        return new UploadedFile(
            $path,
            'source-'.$documentType.'.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            null,
            true,
        );
    }

    private function makeUser(string $roleName): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::query()->where('name', $roleName)->firstOrFail());

        return $user;
    }

    /**
     * @param  array<int, string>  $permissionNames
     */
    private function makeManager(User $provider, array $permissionNames): User
    {
        $manager = $this->makeUser('gestionnaire');
        $manager->assignedPrestataires()->attach($provider, ['assigned_by' => $manager->getKey()]);
        $manager->permissions()->attach(
            Permission::query()->whereIn('name', $permissionNames)->pluck('id'),
        );

        return $manager;
    }

    private function makeCompany(User $provider): Company
    {
        return $provider->companies()->create([
            'name' => 'Entreprise Excel '.$provider->getKey(),
            'activity' => 'Maintenance',
            'assignment' => 'Site A',
            'status' => Company::STATUS_PENDING,
        ]);
    }

    private function managementUrl(
        Company $company,
        CompanyDocument $document,
        CompanyDocumentVersion $version,
        CompanyBulkEntryBatch $batch,
    ): string {
        return route('prestataire.companies.documents.excel.show', [
            $company,
            $document,
            $version,
            $batch,
        ]);
    }
}
