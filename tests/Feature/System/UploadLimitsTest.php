<?php

namespace Tests\Feature\System;

use Tests\TestCase;

/**
 * X-11: the web process's PHP limits must let through the largest medical report the app
 * allows (config/medical_reports.php `max_file_mb`), or a phone photo of a lab report fails
 * with "The file failed to upload" before Laravel ever sees it.
 */
class UploadLimitsTest extends TestCase
{
    /** @return array<string, string> */
    private function webIni(): array
    {
        $ini = parse_ini_file(base_path('.php/uploads.ini'), false, INI_SCANNER_RAW);
        $this->assertIsArray($ini, '.php/uploads.ini is loaded by bin/web.sh with the rest of .php/');

        return $ini;
    }

    private function bytes(string $size): int
    {
        $units = ['K' => 1024, 'M' => 1024 ** 2, 'G' => 1024 ** 3];
        $unit = strtoupper(substr($size, -1));

        return isset($units[$unit]) ? (int) substr($size, 0, -1) * $units[$unit] : (int) $size;
    }

    public function test_the_web_limits_let_the_largest_allowed_report_through(): void
    {
        $ini = $this->webIni();
        $largestReport = (int) config('medical_reports.max_file_mb') * 1024 * 1024;

        $this->assertGreaterThan($largestReport, $this->bytes($ini['upload_max_filesize']), 'upload_max_filesize');
        $this->assertGreaterThan($this->bytes($ini['upload_max_filesize']), $this->bytes($ini['post_max_size']), 'post_max_size leaves room for the other form fields');
    }

    public function test_a_php_startup_warning_never_becomes_the_response_body(): void
    {
        $ini = $this->webIni();

        $this->assertSame('Off', $ini['display_errors']);
        $this->assertSame('Off', $ini['display_startup_errors']);
    }

    public function test_a_body_over_the_limit_gets_a_json_413(): void
    {
        $tooLarge = $this->bytes((string) ini_get('post_max_size')) + 1;

        $response = $this->call('POST', '/api/v1/me/reports', server: ['CONTENT_LENGTH' => $tooLarge, 'HTTP_ACCEPT' => 'application/json']);

        $response->assertStatus(413)->assertJsonStructure(['message']);
    }
}
