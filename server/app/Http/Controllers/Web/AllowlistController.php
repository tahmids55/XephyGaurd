<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\AllowlistEntry;
use App\Models\AllowlistTemplate;
use App\Services\AllowlistService;
use App\Services\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Allowlist template editor (docs/plan/allowlist.md Step 2, F135). Admin only, every change audited in the same
 * transaction. Templates are not enforced yet, so nothing here rewrites the network state (Step 4).
 */
class AllowlistController extends Controller
{
    public function index()
    {
        return view('allowlists.index', [
            'templates' => AllowlistTemplate::query()->withCount(['entries', 'entries as enabled_count' => fn ($q) => $q->where('enabled', true)])
                ->orderByDesc('builtin')->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request, AllowlistService $svc)
    {
        $d = $request->validate([
            'slug' => ['required', 'string', 'regex:'.AllowlistService::SLUG, 'unique:allowlist_templates,slug'],
            'name' => 'required|string|max:96',
            'description' => 'nullable|string|max:1000',
        ], ['slug.regex' => 'The short name may use only a-z, 0-9 and "-" (at most 48, starting with a letter or digit).']);
        $tpl = DB::transaction(function () use ($svc, $d) {
            $tpl = $svc->createTemplate($d['slug'], $d['name'], $d['description'] ?? null);
            Audit::log('allowlist.create', $tpl, ['slug' => $tpl->slug, 'name' => $tpl->name]);

            return $tpl;
        });

        return redirect()->route('allowlists.show', $tpl)->with('status', 'Template created. Add the domains it allows.');
    }

    public function show(AllowlistTemplate $template)
    {
        return view('allowlists.show', [
            'tpl' => $template,
            'entries' => $template->entries()->orderBy('value')->get(),
            'max' => AllowlistService::MAX_ENTRIES,
        ]);
    }

    public function update(Request $request, AllowlistTemplate $template, AllowlistService $svc)
    {
        $d = $request->validate(['name' => 'required|string|max:96', 'description' => 'nullable|string|max:1000']);
        DB::transaction(function () use ($svc, $template, $d) {
            $before = $template->only(['name', 'description']);
            $svc->updateTemplate($template, $d['name'], $d['description'] ?? null);
            Audit::log('allowlist.update', $template, ['slug' => $template->slug, 'before' => $before,
                'after' => $template->only(['name', 'description'])]);
        });

        return back()->with('status', 'Template saved.');
    }

    public function addEntry(Request $request, AllowlistTemplate $template, AllowlistService $svc)
    {
        $d = $request->validate(['value' => 'required|string|max:255', 'note' => 'nullable|string|max:255']);
        try {
            $entry = DB::transaction(function () use ($svc, $template, $d, $request) {
                $entry = $svc->addEntry($template, $d['value'], $request->user()->id, 'manual', $d['note'] ?? null);
                if ($entry->wasRecentlyCreated) {
                    Audit::log('allowlist.add', $entry, ['slug' => $template->slug, 'value' => $entry->value]);
                }

                return $entry;
            });
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['value' => ucfirst($e->getMessage()).'.'])->withInput();
        }
        if (! $entry->wasRecentlyCreated) {
            return back()->withErrors(['value' => "$entry->value is already in this template."])->withInput();
        }

        return back()->with('status', "$entry->value allowed (and its subdomains).");
    }

    public function import(Request $request, AllowlistTemplate $template, AllowlistService $svc)
    {
        $d = $request->validate([
            'file' => 'required_without:text|nullable|file|max:1024',
            'text' => 'required_without:file|nullable|string|max:100000',
        ]);
        $raw = $request->hasFile('file') ? (string) $request->file('file')->get() : (string) ($d['text'] ?? '');
        $res = DB::transaction(function () use ($svc, $template, $raw, $request) {
            $res = $svc->importText($template, $raw, $request->user()->id);
            Audit::log('allowlist.import', $template, ['slug' => $template->slug, 'added' => $res['added'],
                'already' => $res['already'], 'refused' => $res['refused_count']]);

            return $res;
        });

        return back()->with('status', "{$res['added']} added, {$res['already']} already listed, {$res['refused_count']} refused.")
            ->with('refused', $res['refused']);
    }

    public function toggleEntry(Request $request, AllowlistEntry $entry, AllowlistService $svc)
    {
        DB::transaction(function () use ($svc, $entry) {
            $svc->setEnabled($entry, ! $entry->enabled);
            Audit::log('allowlist.toggle', $entry, ['slug' => $entry->template->slug, 'value' => $entry->value, 'enabled' => $entry->enabled]);
        });

        return $request->expectsJson() ? response()->json(['ok' => true, 'enabled' => $entry->enabled]) : back();
    }

    public function deleteEntry(Request $request, AllowlistEntry $entry, AllowlistService $svc)
    {
        DB::transaction(function () use ($svc, $entry) {
            Audit::log('allowlist.delete', $entry, ['slug' => $entry->template->slug, 'value' => $entry->value]);
            $svc->removeEntry($entry);
        });

        return $request->expectsJson() ? response()->json(['ok' => true]) : back()->with('status', "$entry->value removed.");
    }
}
