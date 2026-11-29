<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Lab;
use App\Models\Pc;
use App\Models\Setting;
use App\Models\User;
use App\Services\Audit;
use App\Services\Doctor;
use App\Services\NetworkPolicyWriter;
use App\Services\NoticeText;
use App\Services\PrivacySettings;
use App\Services\ScreenGatewayRevoker;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\Rules\Password;

/** System health, settings, users and the audit log. */
class AdminController extends Controller
{
    public function health(Doctor $doctor)
    {
        $pcs = Pc::query()->active()->with('agent')->get();

        return view('admin.health', [
            'checks' => $doctor->run(),
            'versions' => $pcs->groupBy(fn ($p) => $p->agent?->version ?? 'unknown')->map->count(),
            'attention' => $pcs->filter(fn ($p) => ! $p->online() || $p->isolated || ($p->usage['helpers'] ?? 1) === 0
                || ($p->capabilities['keys'] ?? true) === false),
            'disk' => ['free' => @disk_free_space(storage_path()), 'total' => @disk_total_space(storage_path())],
        ]);
    }

    public function settings()
    {
        $keys = ['lab_name', 'network_mode', 'ccc_ip', 'lab_subnet', 'retention_days_raw', 'retention_days_reports',
            'notice_text', 'paste_alert_chars', 'timezone', 'google_search_url'];
        $values = collect($keys)->mapWithKeys(fn ($k) => [$k => Setting::get($k)])->all();
        $lab = Lab::current();
        $values['lab_name'] ??= $lab->name;
        $values['ccc_ip'] ??= $lab->ccc_ip ?: (filter_var(request()->getHost(), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? request()->getHost() : '127.0.0.1');
        $values['lab_subnet'] ??= $lab->subnet ?: '192.168.10.0/24';
        $values['paste_alert_chars'] ??= 800;
        $values['timezone'] ??= config('app.timezone', 'UTC');
        $values['google_search_url'] ??= 'https://www.google.com/search?q={searchTerms}&udm=14';
        $values['notice_text'] = NoticeText::adminText();
        $values['notice_generated'] = NoticeText::featureSentences();
        $values['screen_cpu_budget_pct'] = Setting::get('screen.cpu_budget_pct', 8);
        foreach (['always_on', 'practice', 'test'] as $m) {
            $values["title_capture_$m"] = PrivacySettings::titleCaptureSetting($m);
        }
        $values['log_urls'] = PrivacySettings::logUrls();
        $values['auto_screenshot'] = PrivacySettings::autoScreenshot();
        $values['inspect_hosts'] = implode("\n", Setting::get('inspect_hosts', NetworkPolicyWriter::DEFAULT_INSPECT_HOSTS));
        $values['google_hide_selectors'] = implode("\n", Setting::get('google_hide_selectors', []));

        return view('admin.settings', ['v' => $values]);
    }

    public function saveSettings(Request $request, NetworkPolicyWriter $net)
    {
        $d = $request->validate([
            'lab_name' => 'required|string|max:100',
            'network_mode' => config('xephyguard.native') ? 'required|in:proxy_only' : 'required|in:gateway,proxy_only',
            'ccc_ip' => 'required|ipv4', 'lab_subnet' => ['required', 'regex:#^\d{1,3}(\.\d{1,3}){3}/\d{1,2}$#'],
            'retention_days_raw' => 'required|integer|min:7|max:1095', 'retention_days_reports' => 'required|integer|min:30|max:3650',
            'notice_text' => 'required|string|max:2000', 'paste_alert_chars' => 'required|integer|min:50|max:100000',
            'timezone' => 'nullable|timezone|max:64', 'google_search_url' => ['nullable', 'string', 'max:500', 'regex:#^https?://\S+$#i'],
            'title_capture_always_on' => 'required|in:off,app_only,full', 'title_capture_practice' => 'required|in:off,app_only,full',
            'title_capture_test' => 'required|in:off,app_only,full', 'log_urls' => 'nullable|boolean', 'log_queries' => 'nullable|boolean',
            'inspect_hosts' => 'nullable|string|max:5000', 'google_hide_selectors' => 'nullable|string|max:5000',
            'screen_cpu_budget_pct' => 'nullable|integer|min:1|max:100',
            'evidence_auto_screenshot' => 'nullable|boolean', 'evidence_min_severity' => 'nullable|in:low,medium,high,critical',
        ]);
        $this->saveAutoScreenshot((bool) ($d['evidence_auto_screenshot'] ?? false), $d['evidence_min_severity'] ?? null);
        foreach (['lab_name', 'network_mode', 'ccc_ip', 'lab_subnet', 'retention_days_raw', 'retention_days_reports', 'notice_text', 'paste_alert_chars'] as $k) {
            Setting::put($k, $d[$k]);
        }
        Setting::put('timezone', ($d['timezone'] ?? '') ?: config('app.timezone', 'UTC'));
        Setting::put('google_search_url', $d['google_search_url'] ?? '');
        if (isset($d['screen_cpu_budget_pct'])) {
            Setting::put('screen.cpu_budget_pct', (int) $d['screen_cpu_budget_pct']);
        }
        foreach (['always_on', 'practice', 'test'] as $m) {
            Setting::put("privacy.title_capture.$m", $d["title_capture_$m"]);
        }
        $logEnabled = (bool) ($d['log_urls'] ?? false);
        Setting::put('privacy.log_urls', ['enabled' => $logEnabled, 'query' => $logEnabled && (bool) ($d['log_queries'] ?? false)]);
        $lines = fn ($s) => array_values(array_filter(array_map('trim', preg_split('/\R/', (string) $s))));
        Setting::put('inspect_hosts', $lines($d['inspect_hosts'] ?? '') ?: NetworkPolicyWriter::DEFAULT_INSPECT_HOSTS);
        Setting::put('google_hide_selectors', $lines($d['google_hide_selectors'] ?? ''));
        Lab::current()->update(['name' => $d['lab_name'], 'ccc_ip' => $d['ccc_ip'], 'subnet' => $d['lab_subnet']]);
        Audit::log('settings.save', null, collect($d)->except('notice_text')->all());
        $net->write();

        return back()->with('status', 'Settings saved.');
    }

    /**
     * F123 auto screenshot on alert (DECISIONS #32): an unchecked box turns it off; a missing severity keeps the
     * stored one. Every change gets its own audit row with old and new values, so it is easy to find.
     */
    private function saveAutoScreenshot(bool $enabled, ?string $minSeverity): void
    {
        $old = PrivacySettings::autoScreenshot();
        $new = ['enabled' => $enabled, 'min_severity' => $minSeverity ?? $old['min_severity']];
        if ($new === $old) {
            return;
        }
        Setting::put('evidence.auto_screenshot', $new['enabled']);
        Setting::put('evidence.min_severity', $new['min_severity']);
        Audit::log('evidence.settings.change', null, ['from' => $old, 'to' => $new]);
    }

    public function users()
    {
        return view('admin.users', ['users' => User::query()->orderBy('name')->get()]);
    }

    public function saveUser(Request $request, ?User $user = null)
    {
        $d = $request->validate([
            'name' => 'required|string|max:100',
            'email' => 'required|email|max:190|unique:users,email'.($user?->exists ? ','.$user->id : ''),
            'role' => 'required|in:'.implode(',', User::ROLES),
            'password' => [$user?->exists ? 'nullable' : 'required', Password::min(10)],
            'active' => 'nullable|boolean',
        ]);
        if ($user?->exists && $user->id === $request->user()->id && ($d['role'] !== 'admin' || ! ($d['active'] ?? true))) {
            abort(422, 'You cannot demote or deactivate yourself.');
        }
        $data = ['name' => $d['name'], 'email' => $d['email'], 'role' => $d['role'], 'active' => (bool) ($d['active'] ?? true)];
        if (! empty($d['password'])) {
            $data['password'] = $d['password'];
        }
        $user = $user?->exists ? tap($user)->update($data) : User::create($data);
        Audit::log('user.save', $user, ['email' => $user->email, 'role' => $user->role, 'active' => $user->active]);
        if (! $user->active || ! $user->hasRole('instructor')) {
            app(ScreenGatewayRevoker::class)->user($user->id);   // lost the right to watch screens
        }

        return $request->expectsJson()
            ? response()->json(['ok' => true])
            : back()->with('status', 'User saved.');
    }

    public function audit(Request $request)
    {
        try {
            $entries = AuditLog::query()->with('user:id,name')
                ->when($request->string('action')->toString(), fn ($q, $a) => $q->where('action', 'like', "$a%"))
                ->latest('id')->paginate(100)->withQueryString();
        } catch (\Throwable) {
            $entries = new LengthAwarePaginator([], 0, 100);
        }

        return view('admin.audit', ['entries' => $entries]);
    }
}
