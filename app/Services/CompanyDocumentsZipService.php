<?php

namespace App\Services;

use App\Models\Company;
use App\Models\CompanyDocument;
use App\Models\CompanyEmployee;
use App\Models\CompanyEmployeeDocument;
use App\Models\CompanyMachinery;
use App\Models\CompanyMachineryDocument;
use App\Models\CompanyTooling;
use App\Models\CompanyToolingDocument;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;
use ZipArchive;

class CompanyDocumentsZipService
{
    private const COMPANY_DOCUMENTS_DIRECTORY = "Documents de l'entreprise";

    private const EMPLOYEE_DOCUMENTS_DIRECTORY = 'Personnel';

    private const MACHINERY_DOCUMENTS_DIRECTORY = 'Engins';

    private const TOOLING_DOCUMENTS_DIRECTORY = 'Outillage';

    public function createArchive(Company $company, bool $forManager): ?string
    {
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('La création d’archives ZIP n’est pas disponible sur ce serveur.');
        }

        if (config('filesystems.disks.documents_private.driver') !== 'local') {
            throw new RuntimeException('Le stockage privé configuré ne permet pas de créer cette archive.');
        }

        $archivePath = tempnam(sys_get_temp_dir(), 'company-documents-');

        if ($archivePath === false) {
            throw new RuntimeException('L’archive temporaire n’a pas pu être créée.');
        }

        $zip = new ZipArchive;
        $zipIsOpen = false;
        $addedFiles = 0;

        try {
            $openResult = $zip->open($archivePath, ZipArchive::CREATE | ZipArchive::OVERWRITE);

            if ($openResult !== true) {
                throw new RuntimeException('L’archive ZIP n’a pas pu être ouverte.');
            }

            $zipIsOpen = true;

            foreach ([
                self::COMPANY_DOCUMENTS_DIRECTORY,
                self::EMPLOYEE_DOCUMENTS_DIRECTORY,
                self::MACHINERY_DOCUMENTS_DIRECTORY,
                self::TOOLING_DOCUMENTS_DIRECTORY,
            ] as $directory) {
                if (! $zip->addEmptyDir($directory)) {
                    throw new RuntimeException('Un dossier de l’archive ZIP n’a pas pu être créé.');
                }
            }

            $documentRelations = [
                'documents.currentVersion',
                'employees.documents.currentVersion',
                'machinery.documents.currentVersion',
                'toolings.documents.currentVersion',
            ];

            if ($forManager) {
                $documentRelations['documents'] = static function (HasMany $query): void {
                    $query->visibleToManager();
                };
                $documentRelations['employees.documents'] = static function (HasMany $query): void {
                    $query->visibleToManager();
                };
                $documentRelations['machinery.documents'] = static function (HasMany $query): void {
                    $query->visibleToManager();
                };
                $documentRelations['toolings.documents'] = static function (HasMany $query): void {
                    $query->visibleToManager();
                };
            }

            $company->load($documentRelations);

            $seenStoragePaths = [];
            $usedArchiveNames = [];

            $this->addDocuments(
                $zip,
                $company->documents,
                self::COMPANY_DOCUMENTS_DIRECTORY,
                $seenStoragePaths,
                $usedArchiveNames,
                $addedFiles,
            );

            foreach ($company->employees as $employee) {
                $this->addResourceDocuments(
                    $zip,
                    $employee,
                    $employee->documents,
                    self::EMPLOYEE_DOCUMENTS_DIRECTORY,
                    trim(($employee->first_name ?? '').' '.($employee->last_name ?? '')),
                    $seenStoragePaths,
                    $usedArchiveNames,
                    $addedFiles,
                );
            }

            foreach ($company->machinery as $machinery) {
                $this->addResourceDocuments(
                    $zip,
                    $machinery,
                    $machinery->documents,
                    self::MACHINERY_DOCUMENTS_DIRECTORY,
                    $machinery->designation ?: $machinery->getAttribute('internal_reference'),
                    $seenStoragePaths,
                    $usedArchiveNames,
                    $addedFiles,
                );
            }

            foreach ($company->toolings as $tooling) {
                $this->addResourceDocuments(
                    $zip,
                    $tooling,
                    $tooling->documents,
                    self::TOOLING_DOCUMENTS_DIRECTORY,
                    $tooling->designation ?: $tooling->getAttribute('internal_reference'),
                    $seenStoragePaths,
                    $usedArchiveNames,
                    $addedFiles,
                );
            }

            if (! $zip->close()) {
                throw new RuntimeException('L’archive ZIP n’a pas pu être finalisée.');
            }

            $zipIsOpen = false;

            if ($addedFiles === 0) {
                $this->removeArchive($archivePath);

                return null;
            }

            return $archivePath;
        } catch (Throwable $exception) {
            if ($zipIsOpen) {
                $zip->close();
            }

            if (is_file($archivePath) && ! unlink($archivePath)) {
                throw new RuntimeException('L’archive temporaire n’a pas pu être nettoyée.', previous: $exception);
            }

            throw $exception;
        }
    }

    public function downloadFileName(Company $company): string
    {
        $companyName = Str::slug($company->name, '_');

        return 'Dossier_Complet_'.($companyName !== '' ? $companyName : 'entreprise_'.$company->getKey()).'.zip';
    }

    /**
     * @param  iterable<int, CompanyDocument|CompanyEmployeeDocument|CompanyMachineryDocument|CompanyToolingDocument>  $documents
     * @param  array<string, true>  $seenStoragePaths
     * @param  array<string, true>  $usedArchiveNames
     */
    private function addDocuments(
        ZipArchive $zip,
        iterable $documents,
        string $archiveDirectory,
        array &$seenStoragePaths,
        array &$usedArchiveNames,
        int &$addedFiles,
    ): void {
        foreach ($documents as $document) {
            $currentVersion = $document->getRelation('currentVersion');

            if ($currentVersion instanceof Model) {
                $storedPath = $currentVersion->getAttribute('file_path');
                $storedFileName = $currentVersion->getAttribute('file_name') ?: $document->file_name;
            } else {
                $storedPath = $document->file_path;
                $storedFileName = $document->file_name;
            }

            if (! is_string($storedPath) || trim($storedPath) === '') {
                continue;
            }

            $absolutePath = $this->resolvePrivateFilePath($storedPath);

            if ($absolutePath === null) {
                continue;
            }

            $storagePathKey = mb_strtolower(str_replace('\\', '/', $absolutePath));

            if (isset($seenStoragePaths[$storagePathKey])) {
                continue;
            }

            $archiveFileName = $this->safeFileName($storedFileName, $storedPath, $document->getKey());
            $archiveEntry = $this->uniqueArchiveEntry(
                $archiveDirectory,
                $archiveFileName,
                $document->getKey(),
                $usedArchiveNames,
            );

            if (! $zip->addFile($absolutePath, $archiveEntry)) {
                throw new RuntimeException('Un document privé n’a pas pu être ajouté à l’archive.');
            }

            $seenStoragePaths[$storagePathKey] = true;
            $usedArchiveNames[$archiveEntry] = true;
            $addedFiles++;
        }
    }

    /**
     * @param  iterable<int, CompanyEmployeeDocument|CompanyMachineryDocument|CompanyToolingDocument>  $documents
     * @param  array<string, true>  $seenStoragePaths
     * @param  array<string, true>  $usedArchiveNames
     */
    private function addResourceDocuments(
        ZipArchive $zip,
        CompanyEmployee|CompanyMachinery|CompanyTooling $resource,
        iterable $documents,
        string $rootDirectory,
        ?string $resourceName,
        array &$seenStoragePaths,
        array &$usedArchiveNames,
        int &$addedFiles,
    ): void {
        $resourceName = trim((string) $resourceName);
        $resourceFolder = $this->safeDirectoryName(
            $resourceName !== '' ? $resourceName : 'Ressource',
            $resource->getKey(),
        );

        if (! $zip->addEmptyDir($rootDirectory.'/'.$resourceFolder)) {
            throw new RuntimeException('Un dossier de ressource n’a pas pu être créé dans l’archive.');
        }

        $this->addDocuments(
            $zip,
            $documents,
            $rootDirectory.'/'.$resourceFolder,
            $seenStoragePaths,
            $usedArchiveNames,
            $addedFiles,
        );
    }

    private function resolvePrivateFilePath(string $storedPath): ?string
    {
        $normalizedPath = str_replace('\\', '/', $storedPath);

        if (
            $normalizedPath === ''
            || str_contains($normalizedPath, "\0")
            || str_starts_with($normalizedPath, '/')
            || preg_match('/\A[A-Za-z]:/', $normalizedPath) === 1
            || in_array('..', explode('/', $normalizedPath), true)
        ) {
            return null;
        }

        $disk = Storage::disk('documents_private');
        $storageRoot = realpath($disk->path(''));
        $absolutePath = realpath($disk->path($storedPath));

        if ($storageRoot === false || $absolutePath === false || ! is_file($absolutePath)) {
            return null;
        }

        if (! is_readable($absolutePath)) {
            throw new RuntimeException('Un document privé n’est pas accessible en lecture.');
        }

        $rootPrefix = mb_strtolower(rtrim(str_replace('\\', '/', $storageRoot), '/').'/');
        $candidatePath = mb_strtolower(str_replace('\\', '/', $absolutePath));

        return str_starts_with($candidatePath, $rootPrefix) ? $absolutePath : null;
    }

    private function safeFileName(?string $fileName, string $storedPath, int $documentId): string
    {
        $fileName = basename(str_replace('\\', '/', (string) $fileName));
        $extension = pathinfo($fileName, PATHINFO_EXTENSION);

        if ($fileName === '') {
            $extension = pathinfo($storedPath, PATHINFO_EXTENSION);
            $fileName = 'document-'.$documentId;
        }

        $extension = preg_replace('/[^A-Za-z0-9]/', '', $extension) ?? '';
        $name = Str::ascii(pathinfo($fileName, PATHINFO_FILENAME));
        $name = preg_replace('/[^A-Za-z0-9._ -]/', '_', $name) ?? '';
        $name = trim(preg_replace('/[ ._-]+/', '_', $name) ?? '', '._-');
        $name = mb_substr($name !== '' ? $name : 'document-'.$documentId, 0, 120);

        return $name.($extension !== '' ? '.'.mb_substr($extension, 0, 10) : '');
    }

    /**
     * @param  array<string, true>  $usedArchiveNames
     */
    private function uniqueArchiveEntry(
        string $directory,
        string $fileName,
        int $documentId,
        array &$usedArchiveNames,
    ): string {
        $entry = $directory.'/'.$fileName;

        if (! isset($usedArchiveNames[$entry])) {
            return $entry;
        }

        $extension = pathinfo($fileName, PATHINFO_EXTENSION);
        $baseName = pathinfo($fileName, PATHINFO_FILENAME);
        $suffix = '-'.$documentId;
        $candidate = $directory.'/'.$baseName.$suffix.($extension !== '' ? '.'.$extension : '');
        $collision = 2;

        while (isset($usedArchiveNames[$candidate])) {
            $candidate = $directory.'/'.$baseName.$suffix.'-'.$collision.($extension !== '' ? '.'.$extension : '');
            $collision++;
        }

        return $candidate;
    }

    private function safeDirectoryName(string $name, int $resourceId): string
    {
        $slug = Str::slug($name, '_');

        return mb_substr($slug !== '' ? $slug : 'ressource', 0, 80).'_'.$resourceId;
    }

    private function removeArchive(string $archivePath): void
    {
        if (is_file($archivePath) && ! unlink($archivePath)) {
            throw new RuntimeException('L’archive temporaire n’a pas pu être nettoyée.');
        }
    }
}
