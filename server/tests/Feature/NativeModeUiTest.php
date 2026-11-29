<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Native install (XG_NATIVE) offers proxy_only only; the Docker install keeps both modes (DECISIONS #33). */
class NativeModeUiTest extends TestCase
{
    use RefreshDatabase;

    private const GATEWAY = 'name="network_mode" value="gateway"';

    private function wizard(string $mode): array
    {
        return ['name' => 'A', 'email' => 'a@example.test', 'password' => 'long-password-1', 'password_confirmation' => 'long-password-1',
            'lab_name' => 'Lab', 'network_mode' => $mode, 'lab_subnet' => '192.168.10.0/24', 'ccc_ip' => '192.168.10.1',
            'retention_days_raw' => 90, 'retention_days_reports' => 365, 'notice_text' => 'Notice', 'paste_alert_chars' => 800,
            'title_capture_always_on' => 'off', 'title_capture_practice' => 'app_only', 'title_capture_test' => 'app_only'];
    }

    public function test_native_wizard_and_settings_refuse_gateway_mode(): void
    {
        config(['xephyguard.native' => true]);
        $this->get('/setup')->assertOk()->assertDontSee(self::GATEWAY, false)->assertSee('value="proxy_only"', false);
        $this->post('/setup', $this->wizard('gateway'))->assertSessionHasErrors('network_mode');
        $this->assertDatabaseCount('users', 0);
        $this->post('/setup', $this->wizard('proxy_only'))->assertSessionHasNoErrors();
        $this->get('/settings')->assertOk()->assertDontSee(self::GATEWAY, false);
        $this->post('/settings', $this->wizard('gateway'))->assertSessionHasErrors('network_mode');
    }

    public function test_docker_install_still_offers_both_modes(): void
    {
        config(['xephyguard.native' => false]);
        $this->get('/setup')->assertOk()->assertSee(self::GATEWAY, false);
        $this->post('/setup', $this->wizard('gateway'))->assertSessionHasNoErrors();
        $this->get('/settings')->assertOk()->assertSee(self::GATEWAY, false);
    }
}
