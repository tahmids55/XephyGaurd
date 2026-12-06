<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** proxy_only is the only network mode (DECISIONS #42): neither install offers a mode choice any more. */
class NativeModeUiTest extends TestCase
{
    use RefreshDatabase;

    private const MODE_FIELD = 'name="network_mode"';

    private function wizard(): array
    {
        return ['name' => 'A', 'email' => 'a@example.test', 'password' => 'long-password-1', 'password_confirmation' => 'long-password-1',
            'lab_name' => 'Lab', 'lab_subnet' => '192.168.10.0/24', 'ccc_ip' => '192.168.10.1',
            'retention_days_raw' => 90, 'retention_days_reports' => 365, 'notice_text' => 'Notice', 'paste_alert_chars' => 800,
            'title_capture_always_on' => 'off', 'title_capture_practice' => 'app_only', 'title_capture_test' => 'app_only'];
    }

    public function test_native_wizard_and_settings_offer_no_network_mode(): void
    {
        config(['xephyguard.native' => true]);
        $this->assertNoModeChoice();
    }

    public function test_docker_wizard_and_settings_offer_no_network_mode(): void
    {
        config(['xephyguard.native' => false]);
        $this->assertNoModeChoice();
    }

    private function assertNoModeChoice(): void
    {
        $this->get('/setup')->assertOk()->assertDontSee(self::MODE_FIELD, false)->assertDontSee('value="gateway"', false);
        $this->post('/setup', $this->wizard() + ['network_mode' => 'gateway'])->assertSessionHasNoErrors();   // an old form field is ignored
        $this->assertDatabaseCount('users', 1);
        $this->get('/settings')->assertOk()->assertDontSee(self::MODE_FIELD, false)->assertDontSee('value="gateway"', false);
        $this->post('/settings', $this->wizard() + ['network_mode' => 'gateway'])->assertSessionHasNoErrors();
    }
}
