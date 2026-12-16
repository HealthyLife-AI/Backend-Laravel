<?php

namespace App\Console\Commands\Reports;

use App\Exceptions\Backup\BackupException;
use App\Models\PatientReport;
use App\Services\Backup\BackupCrypto;
use App\Services\Reports\ReportCrypto;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * BE-06: puts the report files sent by `reports:backup` back on the reports disk, after
 * the database has been restored. Each `report-{id}.enc` in the folder is decrypted with
 * BACKUP_PASSPHRASE and written to that report's path, only if the result opens with the
 * current APP_KEY and matches the report's SHA-256. Existing files are kept unless --force.
 */
class RestoreReportFiles extends Command
{
    protected $signature = 'reports:restore {dir : Folder holding the report-{id}.enc files downloaded from the backup chat} {--force : Overwrite a file that is already on the disk}';

    protected $description = 'Restore medical report files from the copies made by reports:backup';

    public function handle(BackupCrypto $backupCrypto, ReportCrypto $reportCrypto): int
    {
        $dir = rtrim((string) $this->argument('dir'), DIRECTORY_SEPARATOR);

        if (! is_dir($dir)) {
            $this->error('Folder not found.');

            return self::FAILURE;
        }

        $passphrase = (string) config('backup.passphrase') ?: (string) $this->secret('Backup passphrase');
        $disk = Storage::disk((string) config('medical_reports.disk'));
        $counts = ['restored' => 0, 'kept' => 0, 'skipped' => 0, 'failed' => 0];

        foreach (glob($dir.DIRECTORY_SEPARATOR.'report-*.enc') ?: [] as $file) {
            $id = (int) preg_replace('/\D/', '', basename($file));
            $report = PatientReport::withTrashed()->find($id);

            if ($report === null || $report->purged_at !== null) {
                $counts['skipped']++;

                continue;
            }

            if ($disk->exists($report->path) && ! $this->option('force')) {
                $counts['kept']++;

                continue;
            }

            try {
                $stored = $backupCrypto->decrypt((string) file_get_contents($file), $passphrase);
                $this->assertMatches($reportCrypto, $stored, $report);
            } catch (Throwable $e) {
                $reason = $e instanceof BackupException ? $e->getMessage() : 'it does not open with this APP_KEY or does not match the report';
                $this->error("Report {$id} not restored: {$reason}.");
                $counts['failed']++;

                continue;
            }

            $disk->put($report->path, $stored);
            $counts['restored']++;
        }

        $this->info("Restored {$counts['restored']}, kept {$counts['kept']} already on disk, skipped {$counts['skipped']} (unknown or purged), failed {$counts['failed']}.");

        return $counts['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function assertMatches(ReportCrypto $crypto, string $stored, PatientReport $report): void
    {
        $in = fopen('php://temp', 'w+b');
        fwrite($in, $stored);
        rewind($in);
        $hash = hash_init('sha256');
        $crypto->decryptStream($in, fn (string $chunk) => hash_update($hash, $chunk));
        fclose($in);

        if (! hash_equals($report->sha256, hash_final($hash))) {
            throw new BackupException('verify', 'its contents do not match the report');
        }
    }
}
