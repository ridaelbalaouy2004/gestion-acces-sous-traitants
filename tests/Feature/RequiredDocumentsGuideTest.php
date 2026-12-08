<?php

namespace Tests\Feature;

use App\Mail\RequiredDocumentsGuide;
use App\Models\ManagerSettings;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SharedRequiredDocumentsGuide;
use App\Models\User;
use App\Services\SharedRequiredDocumentsGuideService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\PendingMail;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class RequiredDocumentsGuideTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->seed(PermissionSeeder::class);
        Storage::fake(SharedRequiredDocumentsGuideService::STORAGE_DISK);
    }

    public function test_primary_manager_can_upload_and_replace_the_single_private_shared_docx(): void
    {
        $manager = $this->primaryManager();

        $this->actingAs($manager)
            ->get(route('gestionnaire.guides.required-documents.index'))
            ->assertOk()
            ->assertSee('Aucun guide n’a encore été téléversé.')
            ->assertSee('Téléverser le Guide Word')
            ->assertDontSee('Supprimer le Guide');

        $this->uploadGuide($manager, 'Guide initial.docx');
        $this->actingAs($manager)
            ->get(route('gestionnaire.guides.required-documents.index'))
            ->assertOk()
            ->assertSee('Supprimer le Guide')
            ->assertSee('data-confirm="Voulez-vous vraiment supprimer le Guide des documents requis ? Cette action est irréversible."', false);

        $guide = SharedRequiredDocumentsGuide::query()->findOrFail(SharedRequiredDocumentsGuide::SINGLETON_ID);
        $oldPath = $guide->file_path;
        $disk = Storage::disk(SharedRequiredDocumentsGuideService::STORAGE_DISK);

        $disk->assertExists($oldPath);

        $this->actingAs($manager)
            ->get(route('gestionnaire.guides.required-documents.download'))
            ->assertOk()
            ->assertHeader('content-type', SharedRequiredDocumentsGuideService::MIME_TYPE)
            ->assertHeader('content-disposition', 'attachment; filename="Guide initial.docx"');

        $this->uploadGuide($manager, 'Guide actualisé.docx');

        $updatedGuide = SharedRequiredDocumentsGuide::query()->findOrFail(SharedRequiredDocumentsGuide::SINGLETON_ID);
        $this->assertSame('Guide actualisé.docx', $updatedGuide->file_name);
        $this->assertNotSame($oldPath, $updatedGuide->file_path);
        $disk->assertMissing($oldPath);
        $disk->assertExists($updatedGuide->file_path);
        $this->assertCount(1, $disk->allFiles('shared-required-documents-guides'));
    }

    public function test_invalid_extension_mime_and_size_do_not_replace_the_current_guide(): void
    {
        $manager = $this->primaryManager();
        $this->uploadGuide($manager, 'Guide conservé.docx');
        $guide = SharedRequiredDocumentsGuide::query()->findOrFail(SharedRequiredDocumentsGuide::SINGLETON_ID);
        $oldPath = $guide->file_path;

        $invalidFiles = [
            $this->docx('guide.pdf'),
            $this->docx('guide.docx', 'application/pdf'),
            $this->docx('guide-trop-grand.docx', SharedRequiredDocumentsGuideService::MIME_TYPE, 10241),
        ];

        foreach ($invalidFiles as $invalidFile) {
            $this->actingAs($manager)
                ->from(route('gestionnaire.guides.required-documents.index'))
                ->post(route('gestionnaire.guides.required-documents.store'), ['guide' => $invalidFile])
                ->assertRedirect(route('gestionnaire.guides.required-documents.index'))
                ->assertSessionHasErrors('guide');
        }

        $this->assertSame($oldPath, $guide->fresh()->file_path);
        Storage::disk(SharedRequiredDocumentsGuideService::STORAGE_DISK)->assertExists($oldPath);
        $this->assertCount(1, Storage::disk(SharedRequiredDocumentsGuideService::STORAGE_DISK)->allFiles('shared-required-documents-guides'));
    }

    public function test_manager_section_scopes_recipients_and_only_primary_manager_can_upload(): void
    {
        $manager = $this->managerWithGuidePermission();
        $assignedPrestataire = $this->userWithRole('prestataire');
        $unassignedPrestataire = $this->userWithRole('prestataire');
        $this->assign($manager, $assignedPrestataire);
        $this->uploadGuide($this->primaryManager(), 'Guide partagé.docx');

        $this->actingAs($manager)
            ->get(route('gestionnaire.guides.required-documents.index'))
            ->assertOk()
            ->assertSee($assignedPrestataire->email)
            ->assertDontSee($unassignedPrestataire->email)
            ->assertSee('Envoyer le Guide à plusieurs Prestataires')
            ->assertSee('Sélectionner tout')
            ->assertSee('data-guide-selected-count', false)
            ->assertSee('name="prestataire_ids[]"', false)
            ->assertSee('Envoyer le Guide aux Prestataires sélectionnés')
            ->assertSee('Confirmer et envoyer')
            ->assertDontSee('name="guide"', false)
            ->assertDontSee('type="file"', false);

        $this->actingAs($manager)
            ->get(route('gestionnaire.prestataires.index'))
            ->assertOk()
            ->assertDontSee('data-guide-select-all', false)
            ->assertDontSee('data-guide-selected-count', false)
            ->assertDontSee('Envoyer le Guide aux Prestataires sélectionnés');

        $this->actingAs($manager)
            ->delete(route('gestionnaire.guides.required-documents.destroy'))
            ->assertForbidden();

        $this->actingAs($manager)
            ->post(route('gestionnaire.guides.required-documents.store'), ['guide' => $this->docx()])
            ->assertForbidden();
    }

    public function test_primary_manager_can_delete_the_guide_and_prestataires_lose_access(): void
    {
        $manager = $this->primaryManager();
        $firstPrestataire = $this->userWithRole('prestataire');
        $secondPrestataire = $this->userWithRole('prestataire');
        $this->uploadGuide($manager, 'Guide à supprimer.docx');
        $guide = SharedRequiredDocumentsGuide::query()->findOrFail(SharedRequiredDocumentsGuide::SINGLETON_ID);
        $disk = Storage::disk(SharedRequiredDocumentsGuideService::STORAGE_DISK);

        $this->actingAs($manager)
            ->from(route('gestionnaire.guides.required-documents.index'))
            ->delete(route('gestionnaire.guides.required-documents.destroy'))
            ->assertRedirect(route('gestionnaire.guides.required-documents.index'))
            ->assertSessionHas('status', 'Le Guide Word partagé a été supprimé.');

        $this->assertDatabaseMissing('shared_required_documents_guides', ['id' => SharedRequiredDocumentsGuide::SINGLETON_ID]);
        $disk->assertMissing($guide->file_path);

        $this->actingAs($manager)
            ->get(route('gestionnaire.guides.required-documents.index'))
            ->assertOk()
            ->assertSee('Aucun guide n’a encore été téléversé.')
            ->assertDontSee('Supprimer le Guide');

        foreach ([$firstPrestataire, $secondPrestataire] as $prestataire) {
            $this->actingAs($prestataire)
                ->get(route('prestataire.dashboard'))
                ->assertOk()
                ->assertSee("Le Guide des documents requis n'est pas encore disponible.", false)
                ->assertDontSee(route('prestataire.guides.required-documents.download'), false);

            $this->get(route('prestataire.guides.required-documents.download'))
                ->assertNotFound();
        }
    }

    public function test_all_prestataires_download_the_same_shared_file_and_cannot_manage_it(): void
    {
        $this->uploadGuide($this->primaryManager(), 'Guide commun.docx');
        $guide = SharedRequiredDocumentsGuide::query()->findOrFail(SharedRequiredDocumentsGuide::SINGLETON_ID);
        $contents = Storage::disk(SharedRequiredDocumentsGuideService::STORAGE_DISK)->get($guide->file_path);
        $guideService = app(SharedRequiredDocumentsGuideService::class);
        $this->assertSame($guide->getKey(), $guideService->current()?->getKey());
        $this->assertTrue($guideService->exists($guide));
        Storage::disk(SharedRequiredDocumentsGuideService::STORAGE_DISK)->assertExists($guide->file_path);
        $firstPrestataire = $this->userWithRole('prestataire');
        $secondPrestataire = $this->userWithRole('prestataire');

        foreach ([$firstPrestataire, $secondPrestataire] as $prestataire) {
            $this->actingAs($prestataire)
                ->get(route('prestataire.dashboard'))
                ->assertOk()
                ->assertViewHas('requiredDocumentsGuide', fn ($viewGuide): bool => $viewGuide instanceof SharedRequiredDocumentsGuide
                    && $viewGuide->is($guide))
                ->assertViewHas('requiredDocumentsGuideAvailable', true)
                ->assertSee('Guide commun.docx')
                ->assertSee(route('prestataire.guides.required-documents.download'), false)
                ->assertDontSee('Remplacer le Guide')
                ->assertSee('Résumé de mon espace')
                ->assertSee('Mes entreprises');

            $downloadResponse = $this->get(route('prestataire.guides.required-documents.download'))
                ->assertOk();

            $this->assertSame($contents, $downloadResponse->streamedContent());
        }

        $this->actingAs($firstPrestataire)
            ->post(route('prestataire.guides.required-documents.download'))
            ->assertMethodNotAllowed();
    }

    public function test_manager_can_send_custom_email_with_the_shared_attachment_only_after_confirmation(): void
    {
        $manager = $this->managerWithGuidePermission();
        $prestataire = $this->userWithRole('prestataire');
        $this->assign($manager, $prestataire);
        $this->uploadGuide($this->primaryManager(), 'Guide partagé.docx');
        $guide = SharedRequiredDocumentsGuide::query()->findOrFail(SharedRequiredDocumentsGuide::SINGLETON_ID);
        $contents = Storage::disk(SharedRequiredDocumentsGuideService::STORAGE_DISK)->get($guide->file_path);
        $sendToken = Str::random(64);
        Mail::fake();
        $this->configureSmtp();

        $this->actingAs($manager)
            ->get(route('gestionnaire.prestataires.show', $prestataire))
            ->assertOk()
            ->assertSee('data-guide-email-form', false)
            ->assertSee('Adresse récupérée automatiquement depuis le compte Prestataire.')
            ->assertSee('Voulez-vous vraiment envoyer ce Guide au Prestataire sélectionné ?')
            ->assertSee('Confirmer et envoyer');

        $sendRoute = route('gestionnaire.prestataires.guide.send', $prestataire);
        $emailData = [
            'send_token' => $sendToken,
            'subject' => 'Guide personnalisé',
            'message' => 'Bonjour, message personnalisé.',
            'recipient' => 'destinataire-non-autorise@example.test',
        ];

        $this->actingAs($manager)
            ->from(route('gestionnaire.prestataires.show', $prestataire))
            ->post($sendRoute, $emailData)
            ->assertRedirect(route('gestionnaire.prestataires.show', $prestataire))
            ->assertSessionHasErrors('confirmed');

        Mail::assertNothingSent();

        $this->actingAs($manager)
            ->from(route('gestionnaire.prestataires.show', $prestataire))
            ->post($sendRoute, $emailData + ['confirmed' => 'yes'])
            ->assertRedirect(route('gestionnaire.prestataires.show', $prestataire))
            ->assertSessionHas('status', 'Le Guide a été envoyé par e-mail au Prestataire.');

        Mail::assertSent(RequiredDocumentsGuide::class, function (RequiredDocumentsGuide $mail) use ($prestataire, $contents): bool {
            $mail->assertSeeInText('Bonjour, message personnalisé.');

            return $mail->hasTo($prestataire->email)
                && $mail->hasSubject('Guide personnalisé')
                && $mail->fileName === 'Guide partagé.docx'
                && $mail->guideContents === $contents
                && $mail->hasAttachment(
                    Attachment::fromData(
                        fn (): string => $mail->guideContents,
                        'Guide partagé.docx',
                    )->withMime(SharedRequiredDocumentsGuideService::MIME_TYPE),
                );
        });

        $this->actingAs($manager)
            ->from(route('gestionnaire.prestataires.show', $prestataire))
            ->post($sendRoute, $emailData + ['confirmed' => 'yes'])
            ->assertRedirect(route('gestionnaire.prestataires.show', $prestataire))
            ->assertSessionHasErrors('guide');

        Mail::assertSentCount(1);
    }

    public function test_manager_can_send_one_private_guide_email_per_selected_accessible_provider(): void
    {
        $manager = $this->managerWithGuidePermission();
        $firstPrestataire = $this->userWithRole('prestataire');
        $secondPrestataire = $this->userWithRole('prestataire');
        $this->assign($manager, $firstPrestataire);
        $this->assign($manager, $secondPrestataire);
        $this->uploadGuide($this->primaryManager(), 'Guide partagé.docx');
        $guide = SharedRequiredDocumentsGuide::query()->findOrFail(SharedRequiredDocumentsGuide::SINGLETON_ID);
        $contents = Storage::disk(SharedRequiredDocumentsGuideService::STORAGE_DISK)->get($guide->file_path);
        Mail::fake();
        $this->configureSmtp();

        $this->actingAs($manager)
            ->get(route('gestionnaire.guides.required-documents.index'))
            ->assertOk()
            ->assertSee(route('gestionnaire.prestataires.guide.send-bulk'), false)
            ->assertSee('Envoyer le Guide à plusieurs Prestataires')
            ->assertSee('data-guide-select-all', false)
            ->assertSee('data-guide-selected-count', false)
            ->assertSee('name="prestataire_ids[]"', false)
            ->assertSee('Envoyer le Guide aux Prestataires sélectionnés')
            ->assertSee('disabled', false)
            ->assertSee('Confirmer l’opération ?');

        $this->actingAs($manager)
            ->from(route('gestionnaire.guides.required-documents.index'))
            ->followingRedirects()
            ->post(
                route('gestionnaire.prestataires.guide.send-bulk'),
                $this->bulkEmailData([$firstPrestataire->getKey(), $secondPrestataire->getKey()]),
            )
            ->assertOk()
            ->assertSee('Résultat de l’envoi du Guide')
            ->assertSee('2 e-mail(s) envoyé(s)');

        Mail::assertSentTimes(RequiredDocumentsGuide::class, 2);

        $assertIndividualAttachment = function (RequiredDocumentsGuide $mail, string $recipientEmail) use ($contents, $guide): bool {
            $mail->assertSeeInText(RequiredDocumentsGuide::DEFAULT_MESSAGE);
            $this->assertCount(1, $mail->to);
            $this->assertSame([], $mail->cc);
            $this->assertSame([], $mail->bcc);

            return $mail->hasTo($recipientEmail)
                && $mail->hasSubject(RequiredDocumentsGuide::DEFAULT_SUBJECT)
                && $mail->fileName === $guide->file_name
                && $mail->guideContents === $contents
                && $mail->hasAttachment(
                    Attachment::fromData(
                        fn (): string => $mail->guideContents,
                        $guide->file_name,
                    )->withMime(SharedRequiredDocumentsGuideService::MIME_TYPE),
                );
        };

        Mail::assertSent(
            RequiredDocumentsGuide::class,
            fn (RequiredDocumentsGuide $mail): bool => $assertIndividualAttachment($mail, $firstPrestataire->email),
        );
        Mail::assertSent(
            RequiredDocumentsGuide::class,
            fn (RequiredDocumentsGuide $mail): bool => $assertIndividualAttachment($mail, $secondPrestataire->email),
        );
    }

    public function test_bulk_selection_paginates_all_accessible_providers_in_batches_of_fifteen(): void
    {
        $manager = $this->managerWithGuidePermission();
        $prestataires = [];

        for ($index = 1; $index <= 16; $index++) {
            $prestataire = $this->userWithRole('prestataire');
            $prestataire->update(['name' => sprintf('Prestataire %02d', $index)]);
            $this->assign($manager, $prestataire);
            $prestataires[] = $prestataire;
        }

        $this->uploadGuide($this->primaryManager(), 'Guide partagé.docx');

        $firstPage = $this->actingAs($manager)
            ->get(route('gestionnaire.guides.required-documents.index'))
            ->assertOk()
            ->assertSee('guide_page=2', false);

        $this->assertSame(15, substr_count((string) $firstPage->getContent(), 'data-guide-recipient-checkbox'));

        $secondPage = $this->actingAs($manager)
            ->get(route('gestionnaire.guides.required-documents.index', ['guide_page' => 2]))
            ->assertOk()
            ->assertSee($prestataires[15]->name);

        $this->assertSame(1, substr_count((string) $secondPage->getContent(), 'data-guide-recipient-checkbox'));
    }

    public function test_manager_cannot_send_the_bulk_guide_when_the_private_file_is_missing(): void
    {
        $manager = $this->managerWithGuidePermission();
        $prestataire = $this->userWithRole('prestataire');
        $this->assign($manager, $prestataire);
        $this->uploadGuide($this->primaryManager(), 'Guide manquant.docx');
        $guide = SharedRequiredDocumentsGuide::query()->findOrFail(SharedRequiredDocumentsGuide::SINGLETON_ID);
        Storage::disk(SharedRequiredDocumentsGuideService::STORAGE_DISK)->delete($guide->file_path);
        Mail::fake();
        $this->configureSmtp();

        $this->actingAs($manager)
            ->get(route('gestionnaire.guides.required-documents.index'))
            ->assertOk()
            ->assertSee('Le Guide Word est absent ou indisponible dans le stockage privé. Aucun e-mail ne peut être envoyé.')
            ->assertSee('Envoyer le Guide aux Prestataires sélectionnés')
            ->assertSee('disabled', false);

        $this->actingAs($manager)
            ->from(route('gestionnaire.guides.required-documents.index'))
            ->post(
                route('gestionnaire.prestataires.guide.send-bulk'),
                $this->bulkEmailData([$prestataire->getKey()]),
            )
            ->assertRedirect(route('gestionnaire.guides.required-documents.index'))
            ->assertSessionHasErrors('guide');

        Mail::assertNothingSent();
    }

    public function test_bulk_guide_reports_private_storage_errors_without_sending(): void
    {
        $manager = $this->managerWithGuidePermission();
        $prestataire = $this->userWithRole('prestataire');
        $this->assign($manager, $prestataire);
        $this->uploadGuide($this->primaryManager(), 'Guide inaccessible.docx');
        $guide = SharedRequiredDocumentsGuide::query()->findOrFail(SharedRequiredDocumentsGuide::SINGLETON_ID);
        $guideService = Mockery::mock(SharedRequiredDocumentsGuideService::class);
        $guideService->shouldReceive('current')->twice()->andReturn($guide);
        $guideService->shouldReceive('exists')
            ->twice()
            ->with($guide)
            ->andThrow(new RuntimeException('Private storage is unavailable.'));
        $this->app->instance(SharedRequiredDocumentsGuideService::class, $guideService);
        Mail::fake();

        $this->actingAs($manager)
            ->get(route('gestionnaire.guides.required-documents.index'))
            ->assertOk()
            ->assertSee('Le Guide Word est absent ou indisponible dans le stockage privé. Aucun e-mail ne peut être envoyé.');

        $this->actingAs($manager)
            ->from(route('gestionnaire.guides.required-documents.index'))
            ->post(
                route('gestionnaire.prestataires.guide.send-bulk'),
                $this->bulkEmailData([$prestataire->getKey()]),
            )
            ->assertRedirect(route('gestionnaire.guides.required-documents.index'))
            ->assertSessionHasErrors('guide');

        Mail::assertNothingSent();
    }

    public function test_bulk_guide_reports_configuration_failures_without_claiming_an_email_was_sent(): void
    {
        $manager = $this->managerWithGuidePermission();
        $prestataire = $this->userWithRole('prestataire');
        $this->assign($manager, $prestataire);
        $this->uploadGuide($this->primaryManager(), 'Guide partagé.docx');
        Mail::fake();
        config(['mail.default' => 'log']);

        $this->actingAs($manager)
            ->from(route('gestionnaire.guides.required-documents.index'))
            ->followingRedirects()
            ->post(
                route('gestionnaire.prestataires.guide.send-bulk'),
                $this->bulkEmailData([$prestataire->getKey()]),
            )
            ->assertOk()
            ->assertSee('Résultat de l’envoi du Guide')
            ->assertSee('0 e-mail(s) envoyé(s)')
            ->assertSee('1 échec(s)');

        Mail::assertNothingSent();
    }

    public function test_bulk_guide_send_rejects_unassigned_and_invalid_provider_ids_without_sending(): void
    {
        $manager = $this->managerWithGuidePermission();
        $assignedPrestataire = $this->userWithRole('prestataire');
        $unassignedPrestataire = $this->userWithRole('prestataire');
        $this->assign($manager, $assignedPrestataire);
        $this->uploadGuide($this->primaryManager(), 'Guide partagé.docx');
        Mail::fake();
        $this->configureSmtp();

        $this->actingAs($manager)
            ->post(
                route('gestionnaire.prestataires.guide.send-bulk'),
                $this->bulkEmailData([$assignedPrestataire->getKey(), $unassignedPrestataire->getKey()]),
            )
            ->assertNotFound();

        $this->actingAs($manager)
            ->from(route('gestionnaire.guides.required-documents.index'))
            ->post(
                route('gestionnaire.prestataires.guide.send-bulk'),
                $this->bulkEmailData([999999]),
            )
            ->assertRedirect(route('gestionnaire.guides.required-documents.index'))
            ->assertSessionHasErrors('prestataire_ids.0');

        $this->actingAs($manager)
            ->from(route('gestionnaire.guides.required-documents.index'))
            ->post(
                route('gestionnaire.prestataires.guide.send-bulk'),
                $this->bulkEmailData([$assignedPrestataire->getKey(), $assignedPrestataire->getKey()]),
            )
            ->assertRedirect(route('gestionnaire.guides.required-documents.index'))
            ->assertSessionHasErrors('prestataire_ids.1');

        Mail::assertNothingSent();
    }

    public function test_bulk_guide_send_reports_invalid_email_and_continues_with_valid_providers(): void
    {
        $manager = $this->managerWithGuidePermission();
        $validPrestataire = $this->userWithRole('prestataire');
        $invalidPrestataire = $this->userWithRole('prestataire');
        $invalidPrestataire->update(['email' => 'adresse-invalide']);
        $this->assign($manager, $validPrestataire);
        $this->assign($manager, $invalidPrestataire);
        $this->uploadGuide($this->primaryManager(), 'Guide partagé.docx');
        Mail::fake();
        $this->configureSmtp();

        $this->actingAs($manager)
            ->from(route('gestionnaire.guides.required-documents.index'))
            ->followingRedirects()
            ->post(
                route('gestionnaire.prestataires.guide.send-bulk'),
                $this->bulkEmailData([$validPrestataire->getKey(), $invalidPrestataire->getKey()]),
            )
            ->assertOk()
            ->assertSee('1 e-mail(s) envoyé(s)')
            ->assertSee('1 adresse(s) invalide(s)')
            ->assertSee('Prestataires sans adresse e-mail valide')
            ->assertSee($invalidPrestataire->name);

        Mail::assertSentTimes(RequiredDocumentsGuide::class, 1);
        Mail::assertSent(RequiredDocumentsGuide::class, fn (RequiredDocumentsGuide $mail): bool => $mail->hasTo($validPrestataire->email));
        Mail::assertNotSent(RequiredDocumentsGuide::class, fn (RequiredDocumentsGuide $mail): bool => $mail->hasTo('adresse-invalide'));
    }

    public function test_bulk_guide_send_continues_after_an_individual_delivery_failure(): void
    {
        $manager = $this->managerWithGuidePermission();
        $firstPrestataire = $this->userWithRole('prestataire');
        $failedPrestataire = $this->userWithRole('prestataire');
        $lastPrestataire = $this->userWithRole('prestataire');

        foreach ([$firstPrestataire, $failedPrestataire, $lastPrestataire] as $prestataire) {
            $this->assign($manager, $prestataire);
        }

        $this->uploadGuide($this->primaryManager(), 'Guide partagé.docx');
        $this->configureSmtp();

        $successfulPendingMail = Mockery::mock(PendingMail::class);
        $successfulPendingMail->shouldReceive('send')
            ->twice()
            ->with(Mockery::type(RequiredDocumentsGuide::class));
        $failedPendingMail = Mockery::mock(PendingMail::class);
        $failedPendingMail->shouldReceive('send')
            ->once()
            ->with(Mockery::type(RequiredDocumentsGuide::class))
            ->andThrow(new RuntimeException('SMTP secret must not be shown to the manager.'));

        Mail::shouldReceive('to')->once()->with($firstPrestataire->email)->andReturn($successfulPendingMail);
        Mail::shouldReceive('to')->once()->with($failedPrestataire->email)->andReturn($failedPendingMail);
        Mail::shouldReceive('to')->once()->with($lastPrestataire->email)->andReturn($successfulPendingMail);

        $response = $this->actingAs($manager)
            ->from(route('gestionnaire.guides.required-documents.index'))
            ->followingRedirects()
            ->post(
                route('gestionnaire.prestataires.guide.send-bulk'),
                $this->bulkEmailData([
                    $firstPrestataire->getKey(),
                    $failedPrestataire->getKey(),
                    $lastPrestataire->getKey(),
                ]),
            )
            ->assertOk()
            ->assertSee('2 e-mail(s) envoyé(s)')
            ->assertSee('1 échec(s)')
            ->assertSee($failedPrestataire->name);

        $response->assertDontSee('SMTP secret must not be shown to the manager.');
    }

    public function test_bulk_guide_ignores_case_insensitive_duplicate_emails_and_shows_the_summary(): void
    {
        $manager = $this->managerWithGuidePermission();
        $firstPrestataire = $this->userWithRole('prestataire');
        $duplicatePrestataire = $this->userWithRole('prestataire');
        $duplicatePrestataire->update(['email' => mb_strtoupper($firstPrestataire->email)]);
        $this->assign($manager, $firstPrestataire);
        $this->assign($manager, $duplicatePrestataire);
        $this->uploadGuide($this->primaryManager(), 'Guide partagé.docx');
        Mail::fake();
        $this->configureSmtp();

        $this->actingAs($manager)
            ->from(route('gestionnaire.guides.required-documents.index'))
            ->followingRedirects()
            ->post(
                route('gestionnaire.prestataires.guide.send-bulk'),
                $this->bulkEmailData([$firstPrestataire->getKey(), $duplicatePrestataire->getKey()]),
            )
            ->assertOk()
            ->assertSee('1 e-mail(s) envoyé(s)')
            ->assertSee('1 doublon(s) ignoré(s).')
            ->assertSee('Adresses en doublon ignorées')
            ->assertSee($duplicatePrestataire->name)
            ->assertSee('Cette adresse a déjà été retenue pour cette opération.');

        Mail::assertSentTimes(RequiredDocumentsGuide::class, 1);
        Mail::assertSent(
            RequiredDocumentsGuide::class,
            fn (RequiredDocumentsGuide $mail): bool => $mail->hasTo($firstPrestataire->email),
        );
        Mail::assertNotSent(
            RequiredDocumentsGuide::class,
            fn (RequiredDocumentsGuide $mail): bool => $mail->hasTo($duplicatePrestataire->email),
        );
    }

    public function test_primary_manager_can_send_to_unassigned_providers_but_security_role_cannot_use_bulk_route(): void
    {
        $principal = $this->primaryManager();
        $prestataire = $this->userWithRole('prestataire');
        $this->uploadGuide($principal, 'Guide partagé.docx');
        Mail::fake();
        $this->configureSmtp();

        $this->actingAs($principal)
            ->get(route('gestionnaire.guides.required-documents.index'))
            ->assertOk()
            ->assertSee($prestataire->name);

        $this->actingAs($principal)
            ->from(route('gestionnaire.guides.required-documents.index'))
            ->post(
                route('gestionnaire.prestataires.guide.send-bulk'),
                $this->bulkEmailData([$prestataire->getKey()]),
            )
            ->assertRedirect(route('gestionnaire.guides.required-documents.index'))
            ->assertSessionHas('bulkGuideSummary', fn (array $summary): bool => $summary['sentCount'] === 1);

        $responsableSecurite = $this->userWithRole('responsable_securite');

        $this->actingAs($responsableSecurite)
            ->post(
                route('gestionnaire.prestataires.guide.send-bulk'),
                $this->bulkEmailData([$prestataire->getKey()]),
            )
            ->assertForbidden();

        Mail::assertSentTimes(RequiredDocumentsGuide::class, 1);
    }

    public function test_manager_can_send_from_the_standalone_section_to_a_selected_accessible_provider(): void
    {
        $manager = $this->managerWithGuidePermission();
        $prestataire = $this->userWithRole('prestataire');
        $this->assign($manager, $prestataire);
        $this->uploadGuide($this->primaryManager(), 'Guide partagé.docx');
        Mail::fake();
        $this->configureSmtp();

        $this->actingAs($manager)
            ->get(route('gestionnaire.guides.required-documents.index'))
            ->assertOk()
            ->assertSee($prestataire->name.' — '.$prestataire->email)
            ->assertSee(RequiredDocumentsGuide::DEFAULT_SUBJECT)
            ->assertSee('Veuillez trouver en pièce jointe le Guide des documents requis pour préparer votre dossier.');

        $this->actingAs($manager)
            ->post(route('gestionnaire.guides.required-documents.send'), [
                'prestataire_id' => $prestataire->getKey(),
                'subject' => RequiredDocumentsGuide::DEFAULT_SUBJECT,
                'message' => RequiredDocumentsGuide::DEFAULT_MESSAGE,
                'send_token' => Str::random(64),
                'confirmed' => 'yes',
            ])
            ->assertRedirect(route('gestionnaire.guides.required-documents.index'))
            ->assertSessionHas('status');

        Mail::assertSent(RequiredDocumentsGuide::class, fn (RequiredDocumentsGuide $mail): bool => $mail->hasTo($prestataire->email));

        $unassignedPrestataire = $this->userWithRole('prestataire');

        $this->actingAs($manager)
            ->post(route('gestionnaire.guides.required-documents.send'), [
                'prestataire_id' => $unassignedPrestataire->getKey(),
                'subject' => RequiredDocumentsGuide::DEFAULT_SUBJECT,
                'message' => RequiredDocumentsGuide::DEFAULT_MESSAGE,
                'send_token' => Str::random(64),
                'confirmed' => 'yes',
            ])
            ->assertNotFound();

        Mail::assertSentCount(1);
    }

    public function test_users_without_existing_manager_access_cannot_view_upload_or_send_the_guide(): void
    {
        $manager = $this->userWithRole('gestionnaire');
        $prestataire = $this->userWithRole('prestataire');
        $securityManager = $this->userWithRole('responsable_securite');

        $this->actingAs($manager)
            ->get(route('gestionnaire.guides.required-documents.index'))
            ->assertForbidden();

        $this->actingAs($manager)
            ->post(
                route('gestionnaire.prestataires.guide.send-bulk'),
                $this->bulkEmailData([$prestataire->getKey()]),
            )
            ->assertForbidden();

        $this->actingAs($securityManager)
            ->get(route('gestionnaire.guides.required-documents.index'))
            ->assertForbidden();

        $this->actingAs($securityManager)
            ->post(route('gestionnaire.guides.required-documents.store'), ['guide' => $this->docx()])
            ->assertForbidden();

        $this->actingAs($prestataire)
            ->post(route('gestionnaire.prestataires.guide.send', $prestataire), [
                'subject' => RequiredDocumentsGuide::DEFAULT_SUBJECT,
                'message' => RequiredDocumentsGuide::DEFAULT_MESSAGE,
                'send_token' => Str::random(64),
                'confirmed' => 'yes',
            ])
            ->assertForbidden();
    }

    public function test_missing_guide_has_no_download_or_email_action(): void
    {
        $manager = $this->primaryManager();
        $prestataire = $this->userWithRole('prestataire');
        Mail::fake();

        $this->actingAs($manager)
            ->get(route('gestionnaire.guides.required-documents.index'))
            ->assertOk()
            ->assertSee('Aucun guide n’a encore été téléversé.')
            ->assertDontSee(route('gestionnaire.guides.required-documents.download'), false)
            ->assertDontSee('Envoyer par e-mail')
            ->assertSee('Envoyer le Guide à plusieurs Prestataires')
            ->assertSee('Le Guide Word est absent ou indisponible dans le stockage privé. Aucun e-mail ne peut être envoyé.')
            ->assertSee('Envoyer le Guide aux Prestataires sélectionnés')
            ->assertSee('disabled', false);

        $this->actingAs($manager)
            ->from(route('gestionnaire.guides.required-documents.index'))
            ->followingRedirects()
            ->post(
                route('gestionnaire.prestataires.guide.send-bulk'),
                $this->bulkEmailData([$prestataire->getKey()]),
            )
            ->assertOk()
            ->assertSee('Aucun Guide Word disponible ne peut être envoyé.');

        Mail::assertNothingSent();

        $this->actingAs($prestataire)
            ->get(route('prestataire.dashboard'))
            ->assertOk()
            ->assertSee("Le Guide des documents requis n'est pas encore disponible.", false)
            ->assertDontSee(route('prestataire.guides.required-documents.download'), false);

        $this->actingAs($prestataire)
            ->get(route('prestataire.guides.required-documents.download'))
            ->assertNotFound();
    }

    public function test_mailer_and_delivery_failures_never_show_a_success_message(): void
    {
        $manager = $this->managerWithGuidePermission();
        $prestataire = $this->userWithRole('prestataire');
        $this->assign($manager, $prestataire);
        $this->uploadGuide($this->primaryManager(), 'Guide partagé.docx');
        Mail::fake();

        config(['mail.default' => 'log']);

        $this->actingAs($manager)
            ->from(route('gestionnaire.prestataires.show', $prestataire))
            ->post(route('gestionnaire.prestataires.guide.send', $prestataire), [
                'subject' => RequiredDocumentsGuide::DEFAULT_SUBJECT,
                'message' => RequiredDocumentsGuide::DEFAULT_MESSAGE,
                'send_token' => Str::random(64),
                'confirmed' => 'yes',
            ])
            ->assertRedirect(route('gestionnaire.prestataires.show', $prestataire))
            ->assertSessionHasErrors('guide')
            ->assertSessionMissing('status');

        Mail::assertNothingSent();

        $this->configureSmtp();
        Mail::shouldReceive('to')
            ->once()
            ->with($prestataire->email)
            ->andThrow(new RuntimeException('SMTP unavailable'));

        $this->actingAs($manager)
            ->from(route('gestionnaire.prestataires.show', $prestataire))
            ->post(route('gestionnaire.prestataires.guide.send', $prestataire), [
                'subject' => RequiredDocumentsGuide::DEFAULT_SUBJECT,
                'message' => RequiredDocumentsGuide::DEFAULT_MESSAGE,
                'send_token' => Str::random(64),
                'confirmed' => 'yes',
            ])
            ->assertRedirect(route('gestionnaire.prestataires.show', $prestataire))
            ->assertSessionHasErrors('guide')
            ->assertSessionMissing('status');
    }

    private function uploadGuide(User $manager, string $fileName): void
    {
        $this->actingAs($manager)
            ->post(route('gestionnaire.guides.required-documents.store'), ['guide' => $this->docx($fileName)])
            ->assertRedirect(route('gestionnaire.guides.required-documents.index'))
            ->assertSessionHas('status', 'Le Guide Word partagé a été mis à jour.');
    }

    private function docx(
        string $fileName = 'Guide.docx',
        string $mimeType = SharedRequiredDocumentsGuideService::MIME_TYPE,
        int $kilobytes = 100,
    ): UploadedFile {
        return UploadedFile::fake()->create($fileName, $kilobytes, $mimeType);
    }

    /**
     * @param  array<int, int>  $prestataireIds
     * @return array{prestataire_ids: array<int, int>, send_token: string, confirmed: string}
     */
    private function bulkEmailData(array $prestataireIds): array
    {
        return [
            'prestataire_ids' => $prestataireIds,
            'send_token' => Str::random(64),
            'confirmed' => 'yes',
        ];
    }

    private function primaryManager(): User
    {
        $manager = $this->userWithRole('gestionnaire');
        ManagerSettings::query()->whereKey(ManagerSettings::SINGLETON_ID)->update([
            'principal_user_id' => $manager->getKey(),
        ]);

        return $manager;
    }

    private function managerWithGuidePermission(): User
    {
        $manager = $this->userWithRole('gestionnaire');
        $manager->permissions()->attach(Permission::query()->where('name', 'prestataires.view')->firstOrFail());

        return $manager;
    }

    private function assign(User $manager, User $prestataire): void
    {
        $manager->assignedPrestataires()->attach($prestataire, ['assigned_by' => $manager->getKey()]);
    }

    private function userWithRole(string $roleName): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::query()->where('name', $roleName)->firstOrFail());

        return $user;
    }

    private function configureSmtp(): void
    {
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => 'smtp.example.test',
            'mail.from.address' => 'sender@example.test',
        ]);
    }
}
