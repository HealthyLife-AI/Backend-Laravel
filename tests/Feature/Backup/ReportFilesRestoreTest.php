<?php

namespace Tests\Feature\Backup;

use App\Models\PatientReport;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Backup\BackupCrypto;
use App\Services\Reports\ReportCrypto;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** BE-06: `reports:restore {dir}` puts the files sent by `reports:backup` back on the reports disk. */
class ReportFilesRestoreTest extends TestCase
{
    use RefreshDatabase;

    private const PASSPHRASE = 'correct horse battery staple 42';

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        Storage::fake('reports');
        config(['medical_reports.disk' => 'reports', 'backup.passphrase' => self::PASSPHRASE, 'backup.kdf_iterations' => 200_000]);

        $this->dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'hlrp-test-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir.DIRECTORY_SEPARATOR.'*') ?: []);
        @rmdir($this->dir);

        parent::tearDown();
    }

    /** A report whose file was lost from the disk, and its backup copy in the restore folder. */
    private function lostReport(string $plain = '%PDF-1.4 lab results', array $extra = []): PatientReport
    {
        $nutritionist = User::factory()->nutritionist()->create();
        $client = User::factory()->client($nutritionist)->create();
        $subscriber = Subscriber::factory()->active()->create(['nutritionist_id' => $nutritionist->id, 'user_id' => $client->id]);

        $in = fopen('php://temp', 'w+b');
        fwrite($in, $plain);
        rewind($in);
        $out = fopen('php://temp', 'w+b');
        (new ReportCrypto)->encryptStream($in, $out);
        rewind($out);
        $stored = (string) stream_get_contents($out);

        $report = PatientReport::create($extra + [
            'subscriber_id' => $subscriber->id,
            'uploaded_by' => $client->id,
            'category' => 'lab_test',
            'title' => 'تحليل',
            'mime' => 'application/pdf',
            'size_bytes' => strlen($plain),
            'path' => bin2hex(random_bytes(8)).'.enc',
            'sha256' => hash('sha256', $plain),
        ]);

        file_put_contents($this->dir."/report-{$report->id}.enc", (new BackupCrypto)->encrypt($stored, self::PASSPHRASE));

        return $report;
    }

    private function decryptedFromDisk(PatientReport $report): string
    {
        $plain = '';
        (new ReportCrypto)->decryptStream(Storage::disk('reports')->readStream($report->path), function (string $chunk) use (&$plain) {
            $plain .= $chunk;
        });

        return $plain;
    }

    public function test_a_lost_file_is_written_back_to_its_path(): void
    {
        $report = $this->lostReport('%PDF-1.4 lab results');

        $this->artisan('reports:restore', ['dir' => $this->dir])->assertSuccessful();

        $this->assertSame('%PDF-1.4 lab results', $this->decryptedFromDisk($report));
    }

    public function test_an_existing_file_is_kept_unless_forced(): void
    {
        $report = $this->lostReport();
        Storage::disk('reports')->put($report->path, 'CURRENT');

        $this->artisan('reports:restore', ['dir' => $this->dir])->assertSuccessful();
        $this->assertSame('CURRENT', Storage::disk('reports')->get($report->path));

        $this->artisan('reports:restore', ['dir' => $this->dir, '--force' => true])->assertSuccessful();
        $this->assertSame('%PDF-1.4 lab results', $this->decryptedFromDisk($report));
    }

    public function test_purged_and_unknown_reports_are_skipped(): void
    {
        $purged = $this->lostReport(extra: ['purged_at' => now()]);
        file_put_contents($this->dir.'/report-999999.enc', 'whatever');

        $this->artisan('reports:restore', ['dir' => $this->dir])->assertSuccessful();

        Storage::disk('reports')->assertMissing($purged->path);
    }

    public function test_a_wrong_passphrase_writes_nothing(): void
    {
        $report = $this->lostReport();
        config(['backup.passphrase' => 'a different passphrase of 30 chars']);

        $this->artisan('reports:restore', ['dir' => $this->dir])->assertFailed();

        Storage::disk('reports')->assertMissing($report->path);
    }

    public function test_a_file_that_does_not_match_its_hash_is_not_written(): void
    {
        $report = $this->lostReport(extra: ['sha256' => str_repeat('0', 64)]);

        $this->artisan('reports:restore', ['dir' => $this->dir])->assertFailed();

        Storage::disk('reports')->assertMissing($report->path);
    }
}
