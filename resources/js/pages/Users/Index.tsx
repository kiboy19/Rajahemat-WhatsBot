import type { FormEvent } from 'react';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import { AppLayout } from '../../layouts/AppLayout';
import type { SharedProps } from '../../types';

interface ManagedUser {
    id: number;
    name: string;
    email: string;
    role: 'owner' | 'admin';
    is_active: boolean;
    assigned_account_ids: number[];
}

interface AccountOption {
    id: number;
    label: string;
    waha_session_name: string;
}

interface UsersPageProps {
    users: ManagedUser[];
    accounts: AccountOption[];
}

export default function UsersIndex({ users, accounts }: UsersPageProps) {
    const { errors: pageErrors } = usePage<SharedProps>().props;
    const form = useForm({
        name: '',
        email: '',
        password: '',
        role: 'admin' as 'owner' | 'admin',
        account_ids: [] as number[],
    });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post('/users', {
            onSuccess: () => form.reset(),
        });
    };

    const toggleUserAccount = (user: ManagedUser, accountId: number) => {
        const next = user.assigned_account_ids.includes(accountId)
            ? user.assigned_account_ids.filter((id) => id !== accountId)
            : [...user.assigned_account_ids, accountId];

        router.put(`/users/${user.id}/accounts`, { account_ids: next }, { preserveScroll: true });
    };

    return (
        <AppLayout title="Pengguna & Penugasan Nomor">
            <Head title="Pengguna" />

            <section className="bg-white rounded-xl border border-slate-200 p-5 mb-6">
                <h2 className="text-sm font-semibold text-slate-800 mb-3">Tambah Pengguna Dashboard</h2>
                <form onSubmit={submit} className="grid grid-cols-1 md:grid-cols-5 gap-3 items-end">
                    <div>
                        <label className="block text-xs font-medium text-slate-600 mb-1">Nama</label>
                        <input
                            type="text"
                            value={form.data.name}
                            onChange={(e) => form.setData('name', e.target.value)}
                            required
                            className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                        />
                    </div>
                    <div>
                        <label className="block text-xs font-medium text-slate-600 mb-1">Email</label>
                        <input
                            type="email"
                            value={form.data.email}
                            onChange={(e) => form.setData('email', e.target.value)}
                            required
                            className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                        />
                    </div>
                    <div>
                        <label className="block text-xs font-medium text-slate-600 mb-1">Kata Sandi (min. 8)</label>
                        <input
                            type="password"
                            value={form.data.password}
                            onChange={(e) => form.setData('password', e.target.value)}
                            required
                            minLength={8}
                            className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                        />
                    </div>
                    <div>
                        <label className="block text-xs font-medium text-slate-600 mb-1">Peran</label>
                        <select
                            value={form.data.role}
                            onChange={(e) => form.setData('role', e.target.value as 'owner' | 'admin')}
                            className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                        >
                            <option value="admin">Admin Inbox</option>
                            <option value="owner">Pemilik</option>
                        </select>
                    </div>
                    <button
                        type="submit"
                        disabled={form.processing}
                        className="rounded-lg bg-emerald-600 px-4 py-2 text-sm font-medium text-white hover:bg-emerald-700 disabled:opacity-60"
                    >
                        Simpan Pengguna
                    </button>
                </form>
                {(form.errors.name || form.errors.email || form.errors.password || form.errors.role || pageErrors.is_active) && (
                    <div className="mt-3 rounded-lg bg-rose-50 border border-rose-200 px-3 py-2 text-xs text-rose-700 space-y-0.5">
                        {form.errors.name && <p>{form.errors.name}</p>}
                        {form.errors.email && <p>{form.errors.email}</p>}
                        {form.errors.password && <p>{form.errors.password}</p>}
                        {form.errors.role && <p>{form.errors.role}</p>}
                        {pageErrors.is_active && <p>{pageErrors.is_active}</p>}
                    </div>
                )}
            </section>

            <div className="bg-white rounded-xl border border-slate-200 overflow-x-auto">
                <table className="w-full text-sm text-left">
                    <thead className="bg-slate-50 border-b border-slate-200 text-xs text-slate-500 uppercase">
                        <tr>
                            <th className="px-4 py-3">Pengguna</th>
                            <th className="px-4 py-3">Peran</th>
                            <th className="px-4 py-3">Status</th>
                            <th className="px-4 py-3">Akses Nomor WhatsApp</th>
                            <th className="px-4 py-3 text-right">Aksi</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100">
                        {users.map((u) => (
                            <tr key={u.id}>
                                <td className="px-4 py-3">
                                    <div className="font-medium text-slate-900">{u.name}</div>
                                    <div className="text-xs text-slate-500">{u.email}</div>
                                </td>
                                <td className="px-4 py-3">
                                    <span className="px-2 py-0.5 rounded text-xs font-medium bg-slate-100 text-slate-700">
                                        {u.role === 'owner' ? 'Pemilik' : 'Admin'}
                                    </span>
                                </td>
                                <td className="px-4 py-3">
                                    <span
                                        className={`px-2 py-0.5 rounded text-xs font-medium ${
                                            u.is_active ? 'bg-emerald-100 text-emerald-800' : 'bg-rose-100 text-rose-800'
                                        }`}
                                    >
                                        {u.is_active ? 'Aktif' : 'Nonaktif'}
                                    </span>
                                </td>
                                <td className="px-4 py-3">
                                    {u.role === 'owner' ? (
                                        <span className="text-xs text-slate-500">Semua nomor otomatis</span>
                                    ) : (
                                        <div className="flex flex-wrap gap-1.5">
                                            {accounts.map((acc) => {
                                                const assigned = u.assigned_account_ids.includes(acc.id);
                                                return (
                                                    <label
                                                        key={acc.id}
                                                        className={`inline-flex items-center gap-1 px-2 py-0.5 rounded border text-xs cursor-pointer ${
                                                            assigned
                                                                ? 'bg-emerald-50 border-emerald-300 text-emerald-800'
                                                                : 'border-slate-200 text-slate-600'
                                                        }`}
                                                    >
                                                        <input
                                                            type="checkbox"
                                                            checked={assigned}
                                                            onChange={() => toggleUserAccount(u, acc.id)}
                                                            className="rounded border-slate-300 text-emerald-600"
                                                        />
                                                        {acc.label}
                                                    </label>
                                                );
                                            })}
                                        </div>
                                    )}
                                </td>
                                <td className="px-4 py-3 text-right">
                                    <button
                                        type="button"
                                        onClick={() =>
                                            router.patch(`/users/${u.id}`, { is_active: !u.is_active }, { preserveScroll: true })
                                        }
                                        className="text-xs font-medium text-slate-600 hover:text-slate-900 underline"
                                    >
                                        {u.is_active ? 'Nonaktifkan' : 'Aktifkan'}
                                    </button>
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </AppLayout>
    );
}
