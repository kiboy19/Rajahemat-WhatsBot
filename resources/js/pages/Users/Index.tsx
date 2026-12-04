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
        <AppLayout
            title="Pengguna & Penugasan Nomor"
            subtitle="Atur peran Pemilik & Admin Inbox serta tentukan nomor WhatsApp mana yang dapat diakses setiap admin."
        >
            <Head title="Pengguna" />

            <section className="royale-card-lg p-5 mb-6">
                <h2 className="font-display text-sm font-bold text-[#14162E] mb-3.5 flex items-center gap-2">
                    <span className="inline-flex h-7 w-7 items-center justify-center rounded-lg bg-indigo-50 text-indigo-600 text-xs">
                        <i className="fa-solid fa-user-plus" aria-hidden="true" />
                    </span>
                    Tambah Pengguna Dashboard
                </h2>
                <form onSubmit={submit} className="grid grid-cols-1 md:grid-cols-5 gap-3 items-end">
                    <div>
                        <label className="block text-xs font-semibold text-[#515678] mb-1">Nama</label>
                        <input
                            type="text"
                            value={form.data.name}
                            onChange={(e) => form.setData('name', e.target.value)}
                            required
                            className="royale-input w-full"
                        />
                    </div>
                    <div>
                        <label className="block text-xs font-semibold text-[#515678] mb-1">Email</label>
                        <input
                            type="email"
                            value={form.data.email}
                            onChange={(e) => form.setData('email', e.target.value)}
                            required
                            className="royale-input w-full"
                        />
                    </div>
                    <div>
                        <label className="block text-xs font-semibold text-[#515678] mb-1">Kata Sandi (min. 8)</label>
                        <input
                            type="password"
                            value={form.data.password}
                            onChange={(e) => form.setData('password', e.target.value)}
                            required
                            minLength={8}
                            className="royale-input w-full"
                        />
                    </div>
                    <div>
                        <label className="block text-xs font-semibold text-[#515678] mb-1">Peran</label>
                        <select
                            value={form.data.role}
                            onChange={(e) => form.setData('role', e.target.value as 'owner' | 'admin')}
                            className="royale-input w-full"
                        >
                            <option value="admin">Admin Inbox</option>
                            <option value="owner">Pemilik</option>
                        </select>
                    </div>
                    <button type="submit" disabled={form.processing} className="royale-btn-primary py-2.5">
                        <i className="fa-solid fa-floppy-disk" aria-hidden="true" />
                        Simpan Pengguna
                    </button>
                </form>
                {(form.errors.name ||
                    form.errors.email ||
                    form.errors.password ||
                    form.errors.role ||
                    pageErrors.is_active) && (
                    <div className="mt-3 rounded-xl bg-rose-50 border border-rose-200 px-3.5 py-2.5 text-xs text-rose-700 space-y-0.5">
                        {form.errors.name && <p>{form.errors.name}</p>}
                        {form.errors.email && <p>{form.errors.email}</p>}
                        {form.errors.password && <p>{form.errors.password}</p>}
                        {form.errors.role && <p>{form.errors.role}</p>}
                        {pageErrors.is_active && <p>{pageErrors.is_active}</p>}
                    </div>
                )}
            </section>

            <div className="royale-card-lg overflow-x-auto">
                <table className="w-full text-xs sm:text-sm text-left">
                    <thead className="bg-[#FAFBFD] border-b border-[#E2E7F5] text-xs text-[#7C82A1] font-bold">
                        <tr>
                            <th className="px-5 py-3.5">Pengguna</th>
                            <th className="px-4 py-3.5">Peran</th>
                            <th className="px-4 py-3.5">Status</th>
                            <th className="px-4 py-3.5">Akses Nomor WhatsApp</th>
                            <th className="px-5 py-3.5 text-right">Aksi</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-[#F1F4FB]">
                        {users.map((u) => (
                            <tr key={u.id} className="hover:bg-[#FAFBFD] transition-colors">
                                <td className="px-5 py-3.5">
                                    <div className="font-bold text-[#14162E]">{u.name}</div>
                                    <div className="text-xs text-[#7C82A1]">{u.email}</div>
                                </td>
                                <td className="px-4 py-3.5">
                                    <span
                                        className={`royale-badge ${
                                            u.role === 'owner'
                                                ? 'bg-amber-50 text-amber-800 border border-amber-200'
                                                : 'bg-indigo-50 text-indigo-700'
                                        }`}
                                    >
                                        <i
                                            className={
                                                u.role === 'owner' ? 'fa-solid fa-crown text-amber-500' : 'fa-solid fa-headset'
                                            }
                                            aria-hidden="true"
                                        />
                                        {u.role === 'owner' ? 'Pemilik' : 'Admin Inbox'}
                                    </span>
                                </td>
                                <td className="px-4 py-3.5">
                                    <span
                                        className={`royale-badge ${
                                            u.is_active ? 'bg-emerald-50 text-emerald-700' : 'bg-rose-50 text-rose-700'
                                        }`}
                                    >
                                        <i
                                            className={
                                                u.is_active ? 'fa-solid fa-circle-check' : 'fa-solid fa-circle-xmark'
                                            }
                                            aria-hidden="true"
                                        />
                                        {u.is_active ? 'Aktif' : 'Nonaktif'}
                                    </span>
                                </td>
                                <td className="px-4 py-3.5">
                                    {u.role === 'owner' ? (
                                        <span className="text-xs text-[#7C82A1] inline-flex items-center gap-1.5">
                                            <i className="fa-solid fa-unlock-keyhole text-indigo-400" aria-hidden="true" />
                                            Semua nomor otomatis
                                        </span>
                                    ) : (
                                        <div className="flex flex-wrap gap-1.5">
                                            {accounts.map((acc) => {
                                                const assigned = u.assigned_account_ids.includes(acc.id);
                                                return (
                                                    <label
                                                        key={acc.id}
                                                        className={`inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full border text-xs font-semibold cursor-pointer transition-colors ${
                                                            assigned
                                                                ? 'bg-indigo-50 border-indigo-300 text-indigo-800'
                                                                : 'bg-white border-[#E2E7F5] text-[#515678] hover:bg-[#F3F5FB]'
                                                        }`}
                                                    >
                                                        <input
                                                            type="checkbox"
                                                            checked={assigned}
                                                            onChange={() => toggleUserAccount(u, acc.id)}
                                                            className="rounded border-slate-300 text-indigo-600"
                                                        />
                                                        {acc.label}
                                                    </label>
                                                );
                                            })}
                                        </div>
                                    )}
                                </td>
                                <td className="px-5 py-3.5 text-right">
                                    <button
                                        type="button"
                                        onClick={() =>
                                            router.patch(
                                                `/users/${u.id}`,
                                                { is_active: !u.is_active },
                                                { preserveScroll: true },
                                            )
                                        }
                                        className={
                                            u.is_active
                                                ? 'royale-btn-danger py-1 px-3 text-xs'
                                                : 'royale-btn-emerald py-1 px-3 text-xs'
                                        }
                                    >
                                        <i
                                            className={u.is_active ? 'fa-solid fa-user-slash' : 'fa-solid fa-user-check'}
                                            aria-hidden="true"
                                        />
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
