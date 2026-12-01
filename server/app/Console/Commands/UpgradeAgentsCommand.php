<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Pc;
use App\Services\ReleaseService;
use Illuminate\Console\Command;
use RuntimeException;

class UpgradeAgentsCommand extends Command
{
    protected $signature = 'xephyguard:upgrade-agents
        {--release= : Require the staged manifest.json to match this exact semver version}
        {--batch=10 : Number of PCs to dispatch per batch}
        {--delay=0 : Seconds to pause between batches}
        {--pc=* : Target specific PC ID(s) or name(s) (repeatable)}
        {--dry-run : Print the upgrade plan without dispatching commands}';

    protected $description = 'Dispatch signed remote agent upgrade commands to eligible lab PCs';

    public function handle(ReleaseService $releases): int
    {
        $batch = (int) $this->option('batch');
        $delay = (int) $this->option('delay');
        if ($batch < 1) {
            $this->error('--batch must be at least 1.');

            return self::FAILURE;
        }
        if ($delay < 0) {
            $this->error('--delay must be 0 or greater.');

            return self::FAILURE;
        }

        $expectedVersion = $this->option('release');
        $expectedVersion = is_string($expectedVersion) && $expectedVersion !== '' ? $expectedVersion : null;

        $query = Pc::query()->active()->with('agent')->orderBy('id');
        $pcFilters = array_values(array_filter((array) $this->option('pc'), fn ($v) => is_string($v) && trim($v) !== ''));
        if ($pcFilters !== []) {
            $ids = array_map('intval', array_filter($pcFilters, fn (string $v) => ctype_digit($v)));
            $names = array_values(array_filter($pcFilters, fn (string $v) => ! ctype_digit($v)));
            $query->where(function ($q) use ($ids, $names) {
                if ($ids !== []) {
                    $q->whereIn('id', $ids);
                }
                if ($names !== []) {
                    $ids !== [] ? $q->orWhereIn('name', $names) : $q->whereIn('name', $names);
                }
            });
        }

        $pcs = $query->get();

        try {
            if ($this->option('dry-run')) {
                $plan = $releases->plan($pcs, $expectedVersion);
                $this->info("Dry run — target release v{$plan['version']}: ".count($plan['eligible']).' eligible, '.count($plan['skipped']).' skipped.');
                foreach ($plan['eligible'] as $item) {
                    $from = $item['current_version'] ?? 'unknown';
                    $this->line("  [WOULD UPGRADE] #{$item['pc']->id} {$item['pc']->name} ({$from} -> {$plan['version']}, {$item['file']})");
                }
                foreach ($plan['skipped'] as $s) {
                    $from = $s['current_version'] ?? 'unknown';
                    $this->line("  [SKIP: {$s['reason']}] #{$s['pc']->id} {$s['pc']->name} ({$from})");
                }

                return self::SUCCESS;
            }

            $result = $releases->dispatch($pcs, null, $expectedVersion, $batch, $delay);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Dispatched v{$result['version']} upgrade to ".count($result['sent']).' PC(s); skipped '.count($result['skipped']).'.');
        foreach ($result['sent'] as $s) {
            $from = $s['from_version'] ?? 'unknown';
            $this->line("  [SENT cmd #{$s['command_id']}] #{$s['pc_id']} {$s['pc_name']} ({$from} -> {$result['version']}, {$s['file']})");
        }
        foreach ($result['skipped'] as $s) {
            $from = $s['current_version'] ?? 'unknown';
            $this->line("  [SKIP: {$s['reason']}] #{$s['pc_id']} {$s['pc_name']} ({$from})");
        }

        return self::SUCCESS;
    }
}
