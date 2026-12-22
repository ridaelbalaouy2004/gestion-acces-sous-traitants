<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

class FileUploadComponentTest extends TestCase
{
    public function test_file_upload_component_keeps_the_file_input_clickable_and_preserves_its_attributes(): void
    {
        $html = Blade::render(
            '<x-file-upload id="document-file" name="document" accept=".pdf,application/pdf" max-bytes="10485760" required multiple />',
        );
        $labelStart = strpos($html, 'data-file-dropzone-target');
        $inputPosition = strpos($html, 'name="document"');
        $labelEnd = strpos($html, '</label>', $labelStart);

        $this->assertNotFalse($labelStart);
        $this->assertNotFalse($inputPosition);
        $this->assertNotFalse($labelEnd);
        $this->assertLessThan($inputPosition, $labelStart);
        $this->assertLessThan($labelEnd, $inputPosition);
        $this->assertStringContainsString('id="document-file"', $html);
        $this->assertStringContainsString('accept=".pdf,application/pdf"', $html);
        $this->assertStringContainsString('required', $html);
        $this->assertStringContainsString('multiple', $html);
        $this->assertStringContainsString('data-max-bytes="10485760"', $html);
        $this->assertStringContainsString('Déposez votre fichier ici', $html);
        $this->assertStringContainsString('ou cliquez pour le sélectionner', $html);
        $this->assertStringContainsString('data-file-upload-progress-state hidden', $html);
        $this->assertStringContainsString('<progress data-file-upload-progress max="100"', $html);
        $this->assertStringNotContainsString('data-file-upload-progress max="100" value=', $html);
        $this->assertStringContainsString('data-file-dropzone-replace', $html);
        $this->assertStringContainsString('Choisir un autre fichier', $html);
        $this->assertStringContainsString('Retirer le fichier', $html);
        $this->assertStringContainsString(
            'data-file-dropzone-error role="alert" class="min-h-5 text-sm font-medium text-red-700"',
            $html,
        );
        $this->assertStringNotContainsString('data-file-dropzone-error hidden', $html);
        $this->assertStringContainsString(
            'class="absolute inset-0 z-10 flex min-h-32 flex-col gap-3 overflow-y-auto rounded-xl border border-blue-100 bg-blue-50/95 p-3 sm:flex-row sm:items-start sm:justify-between"',
            $html,
        );
        $this->assertStringContainsString(
            'class="absolute inset-0 z-20 flex flex-col justify-center space-y-2 rounded-xl border border-blue-100 bg-blue-50/95 p-3"',
            $html,
        );
        $this->assertStringContainsString(
            'class="w-full min-w-0 flex-1 space-y-2 sm:w-auto"',
            $html,
        );
        $this->assertStringContainsString('class="flex w-full shrink-0 flex-col gap-2 sm:w-auto"', $html);
    }

    public function test_file_upload_component_can_render_actions_below_the_selected_file_card(): void
    {
        $html = Blade::render(
            '<x-file-upload id="employee-document" name="document" :actions-below="true" />',
        );
        $selectionStart = strpos($html, 'data-file-dropzone-selection');
        $selectionEnd = strpos($html, '</div>', $selectionStart);
        $actionsPosition = strpos($html, 'data-file-dropzone-actions');
        $replacePosition = strpos($html, 'data-file-dropzone-replace');
        $removePosition = strpos($html, 'data-file-dropzone-remove');

        $this->assertNotFalse($selectionStart);
        $this->assertNotFalse($selectionEnd);
        $this->assertNotFalse($actionsPosition);
        $this->assertNotFalse($replacePosition);
        $this->assertNotFalse($removePosition);
        $this->assertStringContainsString('data-actions-below="true"', $html);
        $this->assertStringNotContainsString('data-file-dropzone-replace', substr($html, $selectionStart, $selectionEnd - $selectionStart));
        $this->assertStringNotContainsString('data-file-dropzone-remove', substr($html, $selectionStart, $selectionEnd - $selectionStart));
        $this->assertLessThan($replacePosition, $actionsPosition);
        $this->assertLessThan($removePosition, $actionsPosition);
    }
}
