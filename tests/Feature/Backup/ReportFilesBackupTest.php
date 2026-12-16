<?php

namespace Tests\Feature\Backup;

use App\Models\PatientReport;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Backup\BackupCrypto;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** BE-06: `reports:backup` sends each medical report file, encrypted again with BACKUP_PASSPHRASE, to the backup chat. */
class ReportFilesBackupTest extends TestCase
{
    use RefreshDatabase;

    private const PASSPHRASE = 'correct horse battery staple 42';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        Storage::fake('reports');

        config([
            'medical_reports.enabled' => true,
            'medical_reports.disk' => 'reports',
            'backup.passphrase' => self::PASSPHRASE,
            'backup.telegram.bot_token' => '123456:SECRET-BOT-TOKEN',
            'backup.telegram.chat_id' => '-1009988776655',
            'backup.kdf_iterations' => 200_000,
        ]);
    }

    private function report(string $storedBytes, array $extra = []): PatientReport
    {
        $nutritionist = User::factory()->nutritionist()->create();
        $client = User::factory()->client($nutritionist)->create();
        $subscriber = Subscriber::factory()->active()->create(['nutritionist_id' => $nutritionist->id, 'user_id' => $client->id]);
        $path = bin2hex(random_bytes(8)).'.enc';
        Storage::disk('reports')->put($path, $storedBytes);

        return PatientReport::create($extra + [
            'subscriber_id' => $subscriber->id,
            'uploaded_by' => $client->id,
            'category' => 'lab_test',
            'title' => 'تحليل دم سلمى',
            'mime' => 'application/pdf',
            'size_bytes' => strlen($storedBytes),
            'path' => $path,
            'sha256' => hash('sha256', $storedBytes),
        ]);
    }

    private function fakeTelegram(int $status = 200): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => $status === 200], $status)]);
    }

    /** @return list<array{filename: ?string, document: string, caption: string}> */
    private function sentDocuments(): array
    {
        return Http::recorded()->map(function (array $pair) {
            $parts = collect($pair[0]->data())->keyBy('name');

            return ['filename' => $parts['document']['filename'] ?? null, 'document' => (string) $parts['document']['contents'], 'caption' => (string) $parts['caption']['contents']];
        })->values()->all();
    }

    public function test_each_new_report_file_is_sent_encrypted_with_the_passphrase_and_marked(): void
    {
        $this->fakeTelegram();
        $report = $this->report('STORED-CIPHERTEXT-1');

        $this->artisan('reports:backup')->assertSuccessful();

        [$sent] = $this->sentDocuments();
        $this->assertSame("report-{$report->id}.enc", $sent['filename']);
        $this->assertSame('STORED-CIPHERTEXT-1', (new BackupCrypto)->decrypt($sent['document'], self::PASSPHRASE));
        $this->assertStringNotContainsString('سلمى', $sent['caption']);
        $this->assertNotNull($report->fresh()->backed_up_at);
    }

    public function test_backed_up_purged_and_missing_files_are_not_sent(): void
    {
        $this->fakeTelegram();
        $this->report('ALREADY', ['backed_up_at' => now()]);
        $this->report('PURGED', ['purged_at' => now()]);
        Storage::disk('reports')->delete($this->report('GONE')->path);

        $this->artisan('reports:backup')->assertSuccessful();

        $this->assertSame([], $this->sentDocuments());
    }

    public function test_a_refused_upload_leaves_the_report_for_the_next_run(): void
    {
        $this->fakeTelegram(500);
        $report = $this->report('STORED');

        $this->artisan('reports:backup')->assertFailed();

        $this->assertNull($report->fresh()->backed_up_at);
    }

    public function test_it_sends_nothing_without_the_backup_settings(): void
    {
        $this->fakeTelegram();
        config(['backup.telegram.chat_id' => null]);
        $report = $this->report('STORED');

        $this->artisan('reports:backup')->assertFailed();

        Http::assertNothingSent();
        $this->assertNull($report->fresh()->backed_up_at);
    }

    public function test_it_does_nothing_while_medical_reports_are_off(): void
    {
        $this->fakeTelegram();
        config(['medical_reports.enabled' => false, 'backup.passphrase' => null]);

        $this->artisan('reports:backup')->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_it_is_scheduled_daily_after_the_database_backup(): void
    {
        Artisan::call('list');

        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'reports:backup'));

        $this->assertNotNull($event);
        $this->assertSame('45 3 * * *', $event->expression);
        $this->assertSame('Asia/Hebron', $event->timezone);
    }
}
