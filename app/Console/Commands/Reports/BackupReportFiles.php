<?php

namespace App\Console\Commands\Reports;

use App\Exceptions\Backup\BackupException;
use App\Models\PatientReport;
use App\Services\Backup\BackupCrypto;
use App\Services\Backup\TelegramUploader;
use App\Services\Scheduling\SelfScheduler;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * BE-06: off-site copy of the medical report files, which `db:backup` does not include.
 *
 * Each file not yet backed up is sent once, as stored (already encrypted with APP_KEY),
 * encrypted again with BACKUP_PASSPHRASE, as `report-{id}.enc`. Restoring one therefore
 * needs both secrets. The caption carries only the id and a hash: no title, no patient.
 */
class BackupReportFiles extends Command
{
    protected $signature = 'reports:backup';

    protected $description = 'Send each medical report file not yet backed up, encrypted with BACKUP_PASSPHRASE, to the backup Telegram chat';

    public function handle(BackupCrypto $crypto, TelegramUploader $uploader, SelfScheduler $scheduler): int
    {
        if (! config('medical_reports.enabled')) {
            $this->info('Medical reports are off: nothing to back up.');

            return self::SUCCESS;
        }

        $passphrase = (string) config('backup.passphrase');
        $token = (string) config('backup.telegram.bot_token');
        $chatId = (string) config('backup.telegram.chat_id');

        if ($passphrase === '' || $token === '' || $chatId === '' || mb_strlen($passphrase) < (int) config('backup.min_passphrase_length')) {
            $this->error('Report backup not run: set BACKUP_PASSPHRASE (at least '.config('backup.min_passphrase_length').' characters), BACKUP_TELEGRAM_BOT_TOKEN and BACKUP_TELEGRAM_CHAT_ID. Nothing was sent.');

            return self::FAILURE;
        }

        $disk = Storage::disk((string) config('medical_reports.disk'));
        $sent = 0;
        $missing = 0;

        try {
            foreach (PatientReport::withTrashed()->whereNull('backed_up_at')->whereNull('purged_at')->orderBy('id')->cursor() as $report) {
                if (! $disk->exists($report->path)) {
                    $missing++;

                    continue;
                }

                $tmp = tempnam(config('backup.temp_dir') ?: sys_get_temp_dir(), 'hlrp');

                if ($tmp === false) {
                    throw new BackupException('prepare', 'A temporary file could not be created.');
                }

                try {
                    file_put_contents($tmp, $crypto->encrypt((string) $disk->get($report->path), $passphrase));
                    $uploader->send($tmp, "report-{$report->id}.enc", "HealthyLife report file {$report->id}\nSHA-256: ".hash_file('sha256', $tmp), $token, $chatId);
                } finally {
                    @unlink($tmp);
                }

                $report->forceFill(['backed_up_at' => now()])->saveQuietly();
                $sent++;
            }
        } catch (Throwable $e) {
            $safe = $e instanceof BackupException ? $e : new BackupException('unexpected', 'Unexpected failure ('.class_basename($e).').');

            report($safe);
            $scheduler->recordResult('reports_backup', ['ok' => 0, 'sent' => $sent, 'failed_stage' => $safe->stage]);
            $this->error("Report backup failed at {$safe->stage} after {$sent} file(s): {$safe->getMessage()}");

            return self::FAILURE;
        }

        $scheduler->markRan('reports_backup');
        $scheduler->recordResult('reports_backup', ['ok' => 1, 'sent' => $sent, 'missing' => $missing]);
        $this->info("{$sent} report file(s) backed up".($missing > 0 ? ", {$missing} missing on disk" : '').'.');

        return self::SUCCESS;
    }
}
