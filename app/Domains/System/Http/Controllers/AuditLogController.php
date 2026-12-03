<?php

namespace App\Domains\System\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\WhatsappAccount;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class AuditLogController extends Controller
{
    public function index(Request $request): Response
    {
        abort_unless($request->user()?->isOwner() === true, 403);

        $action = $request->string('action')->trim()->toString();
        $accountId = $request->integer('account_id') ?: null;
        $search = $request->string('search')->trim()->toString();

        $query = AuditLog::query()
            ->with(['actor:id,name,email', 'whatsappAccount:id,label'])
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($action !== '') {
            $query->where('action', $action);
        }

        if ($accountId !== null) {
            $query->where('whatsapp_account_id', $accountId);
        }

        if ($search !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($search));
            $pattern = "%{$escaped}%";
            $query->where(static function ($q) use ($pattern): void {
                $q->whereRaw("LOWER(action) LIKE ? ESCAPE '\\'", [$pattern])
                    ->orWhereRaw("LOWER(COALESCE(ip_address, '')) LIKE ? ESCAPE '\\'", [$pattern])
                    ->orWhereHas('actor', static fn ($aq) => $aq->whereRaw("LOWER(name) LIKE ? ESCAPE '\\'", [$pattern]));
            });
        }

        $logs = $query->limit(200)->get()->map(static fn (AuditLog $log): array => [
            'id' => $log->id,
            'action' => $log->action,
            'actor_name' => $log->actor?->name ?? 'Sistem',
            'account_label' => $log->whatsappAccount?->label,
            'subject_type' => $log->subject_type ? class_basename($log->subject_type) : null,
            'subject_id' => $log->subject_id,
            'metadata' => $log->metadata ?? [],
            'ip_address' => $log->ip_address,
            'created_at' => $log->created_at?->toIso8601String(),
        ]);

        $actions = AuditLog::query()
            ->select('action')
            ->distinct()
            ->orderBy('action')
            ->pluck('action')
            ->all();

        $accounts = WhatsappAccount::query()
            ->orderBy('id')
            ->get(['id', 'label']);

        return Inertia::render('AuditLogs/Index', [
            'logs' => $logs,
            'actions' => $actions,
            'accounts' => $accounts,
            'filters' => [
                'action' => $action,
                'account_id' => $accountId,
                'search' => $search,
            ],
        ]);
    }
}
