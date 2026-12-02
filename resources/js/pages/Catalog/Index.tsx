import type { FormEvent } from 'react';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { AppLayout } from '../../layouts/AppLayout';

interface CatalogItemRow {
    id: number;
    category: string;
    name: string;
    short_description: string;
    product_url: string | null;
    sort_order: number;
    is_active: boolean;
}

interface CatalogPageProps {
    account: {
        id: number;
        label: string;
        waha_session_name: string;
    };
    items: CatalogItemRow[];
}

export default function CatalogIndex({ account, items }: CatalogPageProps) {
    const form = useForm({
        category: '',
        name: '',
        short_description: '',
        product_url: '',
        sort_order: 0,
    });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(`/accounts/${account.id}/catalog`, {
            onSuccess: () => form.reset(),
        });
    };

    return (
        <AppLayout title={`Katalog Produk (Live) — ${account.label}`}>
            <Head title={`Katalog — ${account.label}`} />

            <div className="mb-4 flex items-center justify-between text-xs">
                <Link href={`/accounts/${account.id}/bot-config`} className="text-slate-600 hover:text-slate-900 underline">
                    &larr; Kembali ke Konfigurasi Bot
                </Link>
                <span className="text-emerald-700 bg-emerald-50 border border-emerald-200 px-2.5 py-1 rounded-full">
                    Perubahan status aktif produk langsung berlaku live di bot
                </span>
            </div>

            <form onSubmit={submit} className="bg-white rounded-xl border border-slate-200 p-5 mb-6 space-y-3">
                <h2 className="text-sm font-semibold text-slate-900">Tambah Produk ke Katalog</h2>
                <div className="grid grid-cols-1 md:grid-cols-3 gap-3">
                    <div>
                        <label className="block text-xs font-medium text-slate-600 mb-1">Kategori</label>
                        <input
                            type="text"
                            required
                            value={form.data.category}
                            onChange={(e) => form.setData('category', e.target.value)}
                            placeholder="Contoh: Paket Hemat"
                            className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                        />
                    </div>
                    <div>
                        <label className="block text-xs font-medium text-slate-600 mb-1">Nama Produk</label>
                        <input
                            type="text"
                            required
                            value={form.data.name}
                            onChange={(e) => form.setData('name', e.target.value)}
                            className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                        />
                    </div>
                    <div>
                        <label className="block text-xs font-medium text-slate-600 mb-1">Tautan Produk (Opsional https://)</label>
                        <input
                            type="url"
                            value={form.data.product_url}
                            onChange={(e) => form.setData('product_url', e.target.value)}
                            placeholder="https://rajahemat.id/..."
                            className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                        />
                        {form.errors.product_url && <p className="text-xs text-rose-600 mt-1">{form.errors.product_url}</p>}
                    </div>
                </div>

                <div>
                    <label className="block text-xs font-medium text-slate-600 mb-1">Deskripsi Singkat</label>
                    <textarea
                        rows={2}
                        required
                        value={form.data.short_description}
                        onChange={(e) => form.setData('short_description', e.target.value)}
                        className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                    />
                </div>

                <button
                    type="submit"
                    disabled={form.processing}
                    className="px-4 py-2 rounded-lg bg-emerald-600 text-white text-xs font-semibold hover:bg-emerald-700 disabled:opacity-50"
                >
                    Simpan Produk
                </button>
            </form>

            <div className="bg-white rounded-xl border border-slate-200 divide-y divide-slate-100">
                {items.length === 0 ? (
                    <p className="p-6 text-center text-xs text-slate-400">Belum ada produk katalog untuk nomor ini.</p>
                ) : (
                    items.map((item) => (
                        <div key={item.id} className="p-4 flex items-start justify-between gap-4">
                            <div>
                                <div className="flex items-center gap-2">
                                    <span className="px-2 py-0.5 rounded bg-slate-100 text-[11px] font-medium text-slate-700">
                                        {item.category}
                                    </span>
                                    <h3 className="text-sm font-semibold text-slate-900">{item.name}</h3>
                                    <span
                                        className={`px-2 py-0.5 rounded text-[10px] font-medium ${
                                            item.is_active ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-200 text-slate-600'
                                        }`}
                                    >
                                        {item.is_active ? 'Aktif' : 'Nonaktif'}
                                    </span>
                                </div>
                                <p className="text-xs text-slate-600 mt-1">{item.short_description}</p>
                                {item.product_url && (
                                    <a
                                        href={item.product_url}
                                        target="_blank"
                                        rel="noreferrer"
                                        className="text-xs text-emerald-700 underline mt-1 inline-block"
                                    >
                                        {item.product_url}
                                    </a>
                                )}
                            </div>
                            <div className="flex items-center gap-3 shrink-0">
                                <button
                                    type="button"
                                    onClick={() =>
                                        router.patch(
                                            `/accounts/${account.id}/catalog/${item.id}`,
                                            { is_active: !item.is_active },
                                            { preserveScroll: true },
                                        )
                                    }
                                    className="text-xs text-slate-700 hover:text-slate-900 underline"
                                >
                                    {item.is_active ? 'Nonaktifkan' : 'Aktifkan'}
                                </button>
                                <button
                                    type="button"
                                    onClick={() => router.delete(`/accounts/${account.id}/catalog/${item.id}`)}
                                    className="text-xs text-rose-600 hover:underline"
                                >
                                    Hapus
                                </button>
                            </div>
                        </div>
                    ))
                )}
            </div>
        </AppLayout>
    );
}
