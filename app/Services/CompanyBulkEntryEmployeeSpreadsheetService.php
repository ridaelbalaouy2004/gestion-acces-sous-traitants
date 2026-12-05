<?php

namespace App\Services;

use App\Models\Company;
use App\Models\CompanyBulkEntryBatch;
use App\Models\CompanyBulkEntryRow;
use App\Models\CompanyDocument;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;

class CompanyBulkEntryEmployeeSpreadsheetService
{
    public function __construct(private CompanyBulkEntrySchema $schema) {}

    public function template(): Spreadsheet
    {
        return $this->buildSpreadsheet(collect());
    }

    public function export(CompanyBulkEntryBatch $batch, bool $approvedOnly = false): Spreadsheet
    {
        $rows = $batch->rows()
            ->whereNotIn('status', [CompanyBulkEntryRow::STATUS_REMOVED])
            ->when(
                $approvedOnly,
                fn ($query) => $query->where('status', CompanyBulkEntryRow::STATUS_APPROVED),
            )
            ->orderBy('id')
            ->get();

        return $this->buildSpreadsheet($rows);
    }

    /**
     * @param  iterable<CompanyBulkEntryRow>  $rows
     */
    public function submission(iterable $rows): Spreadsheet
    {
        return $this->buildSpreadsheet($rows);
    }

    public function documentFileName(Company $company): string
    {
        $name = Str::slug(CompanyDocument::labelForType(CompanyDocument::TYPE_LISTE_PERSONNEL).'-'.$company->name)
            .'-'.now()->format('Ymd');

        return mb_substr($name, 0, 250).'.xlsx';
    }

    public function templateFileName(): string
    {
        return 'modele-liste-personnel.xlsx';
    }

    public function exportFileName(CompanyBulkEntryBatch $batch, bool $approvedOnly = false): string
    {
        $suffix = $approvedOnly ? 'approuvees' : 'revue';

        return 'liste-personnel-lot-'.$batch->getKey().'-'.$suffix.'.xlsx';
    }

    /**
     * @param  iterable<CompanyBulkEntryRow>  $rows
     */
    private function buildSpreadsheet(iterable $rows): Spreadsheet
    {
        $definitions = $this->schema->definitionsForDocumentType(CompanyDocument::TYPE_LISTE_PERSONNEL);
        $spreadsheet = new Spreadsheet;
        $worksheet = $spreadsheet->getActiveSheet();
        $worksheet->setTitle('Mon équipe');

        foreach (array_values($definitions) as $index => $definition) {
            $column = $index + 1;
            $coordinate = $worksheet->getCell([$column, 1])->getCoordinate();
            $worksheet->setCellValueExplicit($coordinate, $definition['label'], DataType::TYPE_STRING);
            $worksheet->getColumnDimensionByColumn($column)->setWidth(24);
        }

        $rowNumber = 2;
        foreach ($rows as $row) {
            foreach (array_keys($definitions) as $index => $field) {
                $value = $row->data[$field] ?? '';
                $coordinate = $worksheet->getCell([$index + 1, $rowNumber])->getCoordinate();
                $worksheet->setCellValueExplicit(
                    $coordinate,
                    is_scalar($value) ? (string) $value : '',
                    DataType::TYPE_STRING,
                );
            }

            $rowNumber++;
        }

        $lastColumn = $worksheet->getHighestColumn();
        $lastRow = max(1, $rowNumber - 1);
        $worksheet->freezePane('A2');
        $worksheet->getStyle('A1:'.$lastColumn.'1')->getFont()->setBold(true);
        $worksheet->getStyle('A1:'.$lastColumn.'1')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $worksheet->setAutoFilter('A1:'.$lastColumn.$lastRow);

        return $spreadsheet;
    }
}
