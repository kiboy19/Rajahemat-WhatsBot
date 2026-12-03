import { useEffect, useState, type FormEvent } from 'react';
import { Head, router } from '@inertiajs/react';
import { AppLayout } from '../../layouts/AppLayout';
import { formatWibTime } from '../../types';

interface AuditLogRow {
    id: number;
    action: string;
    actor_name: string;
    account_label: string | null;
    subject_type: string | null;
    subject_id: number | null;
    metadata: Record<string, unknown>;
    ip_address: string | null;
    created_at: string | null;
}

interface AuditLogsPageProps {
    logs: AuditLogRow[];
    actions: string[];
    accounts: Array<{ id: number; label: string }>;
    filters: {
        action: string;
        account_id: number | null;
        search: string;
    };
}

export default function AuditLogsIndex({ logs, actions, accounts, filters }: AuditLogsPageProps) {
    const [searchText, setSearchText] = useState(filters.search);

    useEffect(() => {
        setSearchText(filters.search);
    }, [filters.search]);

    const applyFilters = (next: Partial<typeof filters>) => {
        const merged = { ...filters, search: searchText, ...next };
        router.get(
            '/audit-logs',
            {
                action: merged.action || undefined,
                account_id: merged.account_id || undefined,
                search: merged.search || undefined,
            },
            { preserveState: true, replace: true },
        );
    };

    const submitSearch = (e: FormEvent) => {
        e.preventDefault();
        applyFilters({ search: searchText });
    };

    return (
        <AppLayout title="Audit Log Operasional (Permanen)">
            <Head title="Audit Log" />

            <div className="bg-white rounded-xl border border-slate-200 p-4 mb-4 flex flex-wrap items-center gap-3">
                <select
                    value={filters.action}
                    onChange={(e) => applyFilters({ action: e.target.value })}
                    className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs"
                >
                    <option value="">Semua Aksi</option>
                    {actions.map((act) => (
                        <option key={act} value={act}>
                            {act}
                        </option>
                    ))}
                </select>

                <select
                    value={filters.account_id ?? ''}
                    onChange={(e) => applyFilters({ account_id: e.target.value ? Number(e.target.value) : null })}
                    className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs"
                >
                    <option value="">Semua Nomor WA</option>
                    {accounts.map((a) => (
                        <option key={a.id} value={a.id}>
                            {a.label}
                        </option>
                    ))}
                </select>

                <form onSubmit={submitSearch} className="flex gap-1.5 ml-auto">
                    <input
                        type="text"
                        value={searchText}
                        onChange={(e) => setSearchText(e.target.value)}
                        placeholder="Cari aktor, aksi, IP..."
                        className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs w-56"
                    />
                    <button
                        type="submit"
                        className="px-3 py-1.5 rounded-lg bg-slate-900 text-white text-xs font-medium hover:bg-slate-800"
                    >
                        Filter
                    </button>
                </form>
            </div>

            <div className="bg-white rounded-xl border border-slate-200 overflow-x-auto">
                <table className="w-full text-left text-xs">
                    <thead className="bg-slate-50 border-b border-slate-200 text-slate-500 uppercase">
                        <tr>
                            <th className="px-4 py-3">Waktu (WIB)</th>
                            <th className="px-4 py-3">Aktor</th>
                            <th className="px-4 py-3">Aksi</th>
                            <th className="px-4 py-3">Nomor WA</th>
                            <th className="px-4 py-3">Metadata Non-Sensitif</th>
                            <th className="px-4 py-3">IP</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100">
                        {logs.length === 0 ? (
                            <tr>
                                <td colSpan={6} className="px-4 py-8 text-center text-slate-400">
                                    Belum ada catatan audit log sesuai filter.
                                </td>
                            </tr>
                        ) : (
                            logs.map((log) => (
                                <tr key={log.id} className="hover:bg-slate-50/70 align-top">
                                    <td className="px-4 py-3 whitespace-nowrap text-slate-600">
                                        {formatWibTime(log.created_at)} WIB
                                    </td>
                                    <td className="px-4 py-3 font-medium text-slate-900">{log.actor_name}</td>
                                    <td className="px-4 py-3">
                                        <span className="font-mono text-[11px] px-2 py-0.5 rounded bg-slate-100 text-slate-800">
                                            {log.action}
                                        </span>
                                        {log.subject_type && (
                                            <div className="text-[10px] text-slate-400 mt-0.5">
                                                {log.subject_type} #{log.subject_id}
                                            </div>
                                        )}
                                    </td>
                                    <td className="px-4 py-3 text-slate-600">{log.account_label ?? '-'}</td>
                                    <td className="px-4 py-3 font-mono text-[11px] text-slate-600 max-w-md break-all">
                                        {Object.keys(log.metadata).length > 0 ? JSON.stringify(log.metadata) : '-'}
                                    </td>
                                    <td className="px-4 py-3 font-mono text-[11px] text-slate-400 whitespace-nowrap">
                                        {log.ip_address ?? '-'}
                                    </td>
                                </tr>
                            ))
                        )}
                    </tbody>
                </table>
            </div>
        </AppLayout>
    );
}
