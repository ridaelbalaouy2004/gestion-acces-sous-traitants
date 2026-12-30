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

        $archivePath = tempnam(sys_get_temp_dir(), 'company-documents-');

        if ($archivePath === false) {
            throw new RuntimeException('L’archive temporaire n’a pas pu être créée.');
        }

        $zip = new ZipArchive;
        $zipIsOpen = false;
        $addedFiles = 0;
        $temporaryFiles = [];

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
                $temporaryFiles,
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
                    $temporaryFiles,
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
                    $temporaryFiles,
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
                    $temporaryFiles,
                );
            }

            if (! $zip->close()) {
                throw new RuntimeException('L’archive ZIP n’a pas pu être finalisée.');
            }

            $zipIsOpen = false;
            $this->removeTemporaryFiles($temporaryFiles);

            if ($addedFiles === 0) {
                $this->removeArchive($archivePath);

                return null;
            }

            return $archivePath;
        } catch (Throwable $exception) {
            if ($zipIsOpen) {
                $zip->close();
            }

            $cleanupException = null;

            try {
                $this->removeTemporaryFiles($temporaryFiles);
            } catch (Throwable $cleanupFailure) {
                $cleanupException = $cleanupFailure;
            }

            if (is_file($archivePath) && ! unlink($archivePath)) {
                throw new RuntimeException('L’archive temporaire n’a pas pu être nettoyée.', previous: $exception);
            }

            if ($cleanupException !== null) {
                throw new RuntimeException('Les copies temporaires des documents n’ont pas pu être nettoyées.', previous: $cleanupException);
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
     * @param  array<int, string>  $temporaryFiles
     */
    private function addDocuments(
        ZipArchive $zip,
        iterable $documents,
        string $archiveDirectory,
        array &$seenStoragePaths,
        array &$usedArchiveNames,
        int &$addedFiles,
        array &$temporaryFiles,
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

            $resolvedPath = $this->resolvePrivateFilePath($storedPath);

            if ($resolvedPath === null) {
                continue;
            }

            $storagePathKey = mb_strtolower(str_replace('\\', '/', $resolvedPath));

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

            $temporaryPath = $this->copyPrivateFileToTemporaryPath($resolvedPath, $temporaryFiles);

            if (! $zip->addFile($temporaryPath, $archiveEntry)) {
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
     * @param  array<int, string>  $temporaryFiles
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
        array &$temporaryFiles,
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
            $temporaryFiles,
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

        return Storage::disk('documents_private')->exists($storedPath) ? $normalizedPath : null;
    }

    /**
     * @param  array<int, string>  $temporaryFiles
     */
    private function copyPrivateFileToTemporaryPath(string $storedPath, array &$temporaryFiles): string
    {
        $source = Storage::disk('documents_private')->readStream($storedPath);

        if (! is_resource($source)) {
            throw new RuntimeException('Un document privé n’a pas pu être lu.');
        }

        $temporaryPath = tempnam(sys_get_temp_dir(), 'company-document-');

        if ($temporaryPath === false) {
            fclose($source);

            throw new RuntimeException('Une copie temporaire d’un document privé n’a pas pu être créée.');
        }

        $temporaryFiles[] = $temporaryPath;
        $destination = fopen($temporaryPath, 'wb');

        if (! is_resource($destination)) {
            fclose($source);

            throw new RuntimeException('Une copie temporaire d’un document privé n’a pas pu être ouverte.');
        }

        try {
            $copiedBytes = stream_copy_to_stream($source, $destination);
        } finally {
            fclose($source);
            fclose($destination);
        }

        if ($copiedBytes === false) {
            throw new RuntimeException('Un document privé n’a pas pu être copié dans l’archive.');
        }

        return $temporaryPath;
    }

    /**
     * @param  array<int, string>  $temporaryFiles
     */
    private function removeTemporaryFiles(array $temporaryFiles): void
    {
        foreach ($temporaryFiles as $temporaryFile) {
            if (is_file($temporaryFile) && ! unlink($temporaryFile)) {
                throw new RuntimeException('Une copie temporaire d’un document privé n’a pas pu être supprimée.');
            }
        }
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
