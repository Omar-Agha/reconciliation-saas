<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Storage;

use App\Modules\Ingestion\Enums\ImportFileFormat;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use ZipArchive;

final class ValidateOriginalUpload
{
    public function execute(UploadedFile $file, int $maxBytes): ImportFileFormat
    {
        if (! $file->isValid()) {
            throw $this->invalid(__('The upload did not complete.'));
        }

        $size = $file->getSize();

        if ($size === false || $size < 1) {
            throw $this->invalid(__('Choose a non-empty financial file.'));
        }

        if ($size > $maxBytes) {
            throw $this->invalid(__('The file exceeds the configured upload size limit.'));
        }

        $name = $file->getClientOriginalName();
        $format = ImportFileFormat::tryFrom(strtolower($file->getClientOriginalExtension()));

        if ($format === null || trim($name) === '' || strlen($name) > 255 || preg_match('/[\x00-\x1f\x7f]/u', $name) !== 0) {
            throw $this->invalid(__('Choose a CSV or XLSX file with a valid filename.'));
        }

        $path = $file->getPathname();

        if ($format === ImportFileFormat::Xlsx) {
            $this->checkWorkbookContainer($path);
        } else {
            $type = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
            $sample = @file_get_contents($path, length: 4096);

            if (! in_array($type, ['text/plain', 'text/csv', 'text/tab-separated-values', 'application/csv'], true)
                || $sample === false || str_contains($sample, "\0")) {
                throw $this->invalid(__('The selected CSV is not a supported text file.'));
            }
        }

        return $format;
    }

    private function checkWorkbookContainer(string $path): void
    {
        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
            throw $this->invalid(__('The file is not a readable XLSX workbook.'));
        }

        try {
            foreach (['[Content_Types].xml', '_rels/.rels', 'xl/workbook.xml'] as $entry) {
                $metadata = $zip->statName($entry);

                if ($metadata === false || $metadata['size'] < 1 || $metadata['encryption_method'] !== 0) {
                    throw $this->invalid(__('The file is missing required XLSX workbook components.'));
                }
            }

            if ($zip->locateName('xl/vbaProject.bin', ZipArchive::FL_NOCASE) !== false) {
                throw $this->invalid(__('Macro-enabled workbooks are not supported.'));
            }
        } finally {
            $zip->close();
        }
    }

    private function invalid(string $message): ValidationException
    {
        return ValidationException::withMessages(['file' => $message]);
    }
}
