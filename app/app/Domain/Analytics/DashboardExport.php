<?php

namespace App\Domain\Analytics;

use App\Models\Setting;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use ZipArchive;

class DashboardExport
{
    public function zip(string $csv, string $filename): string
    {
        $password = Setting::exportPassword();
        if ($password === null) {
            throw ValidationException::withMessages(['export' => __('analytics.export.not_configured')]);
        }
        abort_unless(class_exists(ZipArchive::class)
            && ZipArchive::isEncryptionMethodSupported(ZipArchive::EM_AES_256), 503, __('analytics.export.zip_unavailable'));
        $path = tempnam(sys_get_temp_dir(), 'analytics-export-');
        if ($path === false) {
            throw new RuntimeException('Cannot create the temporary export archive.');
        }
        $archive = new ZipArchive;
        $opened = false;

        try {
            if ($archive->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Cannot open the export archive.');
            }
            $opened = true;
            // CSV stays in memory; the temporary file contains only the
            // AES-encrypted archive. Never fall back to an unencrypted entry.
            if (! $archive->addFromString($filename, $csv, ZipArchive::FL_ENC_UTF_8)
                || ! $archive->setEncryptionName($filename, ZipArchive::EM_AES_256, $password)) {
                throw new RuntimeException('Cannot encrypt the export archive.');
            }
            if (! $archive->close()) {
                throw new RuntimeException('Cannot finish the export archive.');
            }
            $opened = false;
            $content = file_get_contents($path);
            if ($content === false) {
                throw new RuntimeException('Cannot read the export archive.');
            }

            return $content;
        } finally {
            if ($opened) {
                $archive->unchangeAll();
                $archive->close();
            }
            if (is_file($path)) {
                unlink($path);
            }
        }
    }
}
