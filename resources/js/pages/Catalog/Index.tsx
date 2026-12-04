import { useState, type FormEvent } from 'react';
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

function getCategoryIcon(category: string): { icon: string; tile: string } {
    const c = category.toLowerCase();
    if (c.includes('instagram') || c.includes('ig')) {
        return { icon: 'fa-brands fa-instagram', tile: 'bg-rose-50 text-rose-600' };
    }
    if (c.includes('tiktok')) {
        return { icon: 'fa-brands fa-tiktok', tile: 'bg-slate-900 text-white' };
    }
    if (c.includes('youtube')) {
        return { icon: 'fa-brands fa-youtube', tile: 'bg-rose-50 text-rose-600' };
    }
    if (c.includes('facebook') || c.includes('fb')) {
        return { icon: 'fa-brands fa-facebook', tile: 'bg-sky-50 text-sky-600' };
    }
    if (c.includes('chatgpt') || c.includes('ai') || c.includes('premium') || c.includes('aplikasi')) {
        return { icon: 'fa-solid fa-crown', tile: 'bg-amber-50 text-amber-600' };
    }
    return { icon: 'fa-solid fa-box-open', tile: 'bg-indigo-50 text-indigo-600' };
}

export default function CatalogIndex(props: CatalogPageProps) {
    return <CatalogIndexContent key={props.account.id} {...props} />;
}

function CatalogIndexContent({ account, items }: CatalogPageProps) {
    const [editingId, setEditingId] = useState<number | null>(null);

    const form = useForm({
        category: '',
        name: '',
        short_description: '',
        product_url: '',
        sort_order: 0,
    });

    const startEdit = (item: CatalogItemRow) => {
        setEditingId(item.id);
        form.setData({
            category: item.category,
            name: item.name,
            short_description: item.short_description,
            product_url: item.product_url ?? '',
            sort_order: item.sort_order,
        });
    };

    const cancelEdit = () => {
        setEditingId(null);
        form.reset();
    };

    const submit = (e: FormEvent) => {
        e.preventDefault();
        if (editingId !== null) {
            form.patch(`/accounts/${account.id}/catalog/${editingId}`, {
                onSuccess: () => {
                    setEditingId(null);
                    form.reset();
                },
            });
            return;
        }
        form.post(`/accounts/${account.id}/catalog`, {
            onSuccess: () => form.reset(),
        });
    };

    return (
        <AppLayout
            title={`Katalog Produk Live — ${account.label}`}
            subtitle="Perubahan item katalog langsung aktif dan dapat dikirim otomatis oleh bot WhatsApp."
        >
            <Head title={`Katalog — ${account.label}`} />

            <div className="mb-4 flex flex-wrap items-center justify-between gap-2 text-xs">
                <Link
                    href={`/accounts/${account.id}/bot-config`}
                    className="royale-btn-soft py-1.5 px-3 text-xs"
                >
                    <i className="fa-solid fa-arrow-left" aria-hidden="true" />
                    Kembali ke Konfigurasi Bot
                </Link>
                <span className="royale-badge bg-emerald-50 text-emerald-700 border border-emerald-200 px-3 py-1">
                    <i className="fa-solid fa-bolt" aria-hidden="true" />
                    {items.filter((i) => i.is_active).length} dari {items.length} produk aktif live di bot
                </span>
            </div>

            <form onSubmit={submit} className="royale-card-lg p-5 mb-6 space-y-3.5">
                <div className="flex items-center justify-between">
                    <h2 className="font-display text-sm font-bold text-[#14162E] flex items-center gap-2">
                        <span className="inline-flex h-7 w-7 items-center justify-center rounded-lg bg-indigo-50 text-indigo-600 text-xs">
                            <i className={editingId !== null ? 'fa-solid fa-pen' : 'fa-solid fa-plus'} aria-hidden="true" />
                        </span>
                        {editingId !== null ? `Edit Produk #${editingId}` : 'Tambah Produk ke Katalog'}
                    </h2>
                    {editingId !== null && (
                        <button type="button" onClick={cancelEdit} className="royale-btn-soft py-1 px-2.5 text-xs">
                            Batal Edit
                        </button>
                    )}
                </div>

                <div className="grid grid-cols-1 md:grid-cols-4 gap-3">
                    <div>
                        <label className="block text-xs font-semibold text-[#515678] mb-1">Kategori</label>
                        <input
                            type="text"
                            required
                            value={form.data.category}
                            onChange={(e) => form.setData('category', e.target.value)}
                            placeholder="Contoh: Aplikasi Premium"
                            className="royale-input w-full"
                        />
                        {form.errors.category && <p className="text-xs text-rose-600 mt-1">{form.errors.category}</p>}
                    </div>
                    <div>
                        <label className="block text-xs font-semibold text-[#515678] mb-1">Nama Produk</label>
                        <input
                            type="text"
                            required
                            value={form.data.name}
                            onChange={(e) => form.setData('name', e.target.value)}
                            className="royale-input w-full"
                        />
                        {form.errors.name && <p className="text-xs text-rose-600 mt-1">{form.errors.name}</p>}
                    </div>
                    <div>
                        <label className="block text-xs font-semibold text-[#515678] mb-1">
                            Tautan Produk (Opsional https://)
                        </label>
                        <input
                            type="url"
                            value={form.data.product_url}
                            onChange={(e) => form.setData('product_url', e.target.value)}
                            placeholder="https://rajahemat.id/..."
                            className="royale-input w-full"
                        />
                        {form.errors.product_url && (
                            <p className="text-xs text-rose-600 mt-1">{form.errors.product_url}</p>
                        )}
                    </div>
                    <div>
                        <label className="block text-xs font-semibold text-[#515678] mb-1">Urutan Tampil</label>
                        <input
                            type="number"
                            min={0}
                            value={form.data.sort_order}
                            onChange={(e) => form.setData('sort_order', Number(e.target.value))}
                            className="royale-input w-full"
                        />
                    </div>
                </div>

                <div>
                    <label className="block text-xs font-semibold text-[#515678] mb-1">Deskripsi Singkat</label>
                    <textarea
                        rows={2}
                        required
                        value={form.data.short_description}
                        onChange={(e) => form.setData('short_description', e.target.value)}
                        className="royale-input w-full"
                    />
                    {form.errors.short_description && (
                        <p className="text-xs text-rose-600 mt-1">{form.errors.short_description}</p>
                    )}
                </div>

                <button type="submit" disabled={form.processing} className="royale-btn-primary">
                    <i className="fa-solid fa-floppy-disk" aria-hidden="true" />
                    <span>{editingId !== null ? 'Simpan Perubahan Produk' : 'Simpan Produk'}</span>
                </button>
            </form>

            {items.length === 0 ? (
                <div className="royale-card-lg p-10 text-center text-xs text-[#7C82A1] space-y-2">
                    <span className="inline-flex h-12 w-12 items-center justify-center rounded-2xl bg-indigo-50 text-indigo-500 text-lg">
                        <i className="fa-solid fa-store" aria-hidden="true" />
                    </span>
                    <p>Belum ada produk katalog untuk nomor ini.</p>
                </div>
            ) : (
                <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
                    {items.map((item) => {
                        const catVisual = getCategoryIcon(item.category);
                        return (
                            <div
                                key={item.id}
                                className="royale-card-lg p-5 flex flex-col justify-between gap-4 hover:border-indigo-200 transition-colors"
                            >
                                <div className="space-y-2.5">
                                    <div className="flex items-center justify-between gap-2">
                                        <span className={`royale-icon-tile ${catVisual.tile}`}>
                                            <i className={catVisual.icon} aria-hidden="true" />
                                        </span>
                                        <div className="flex items-center gap-1.5 flex-wrap justify-end">
                                            <span className="royale-badge bg-indigo-50 text-indigo-700">
                                                {item.category}
                                            </span>
                                            <span
                                                className={`royale-badge ${
                                                    item.is_active
                                                        ? 'bg-emerald-50 text-emerald-700'
                                                        : 'bg-slate-100 text-slate-600'
                                                }`}
                                            >
                                                {item.is_active ? 'Aktif' : 'Nonaktif'}
                                            </span>
                                        </div>
                                    </div>

                                    <div>
                                        <h3 className="font-display text-sm font-bold text-[#14162E]">{item.name}</h3>
                                        <p className="text-xs text-[#515678] mt-1 whitespace-pre-line leading-relaxed">
                                            {item.short_description}
                                        </p>
                                        {item.product_url && (
                                            <a
                                                href={item.product_url}
                                                target="_blank"
                                                rel="noreferrer"
                                                className="inline-flex items-center gap-1 text-xs font-semibold text-indigo-600 hover:underline mt-2 break-all"
                                            >
                                                <i className="fa-solid fa-link" aria-hidden="true" />
                                                {item.product_url}
                                            </a>
                                        )}
                                    </div>
                                </div>

                                <div className="flex items-center justify-between gap-2 pt-3 border-t border-[#E2E7F5] text-xs">
                                    <span className="text-[11px] text-[#7C82A1] font-mono">Urutan #{item.sort_order}</span>
                                    <div className="flex items-center gap-1.5">
                                        <button
                                            type="button"
                                            onClick={() => startEdit(item)}
                                            className="royale-btn-soft py-1 px-2.5 text-xs"
                                            title="Edit produk"
                                        >
                                            <i className="fa-solid fa-pen text-indigo-600" aria-hidden="true" />
                                            Edit
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() =>
                                                router.patch(
                                                    `/accounts/${account.id}/catalog/${item.id}`,
                                                    { is_active: !item.is_active },
                                                    { preserveScroll: true },
                                                )
                                            }
                                            className="royale-btn-soft py-1 px-2.5 text-xs"
                                        >
                                            <i
                                                className={
                                                    item.is_active
                                                        ? 'fa-solid fa-eye-slash text-amber-600'
                                                        : 'fa-solid fa-eye text-emerald-600'
                                                }
                                                aria-hidden="true"
                                            />
                                            {item.is_active ? 'Nonaktifkan' : 'Aktifkan'}
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => router.delete(`/accounts/${account.id}/catalog/${item.id}`)}
                                            className="royale-btn-danger py-1 px-2.5 text-xs"
                                            title="Hapus produk"
                                        >
                                            <i className="fa-solid fa-trash" aria-hidden="true" />
                                        </button>
                                    </div>
                                </div>
                            </div>
                        );
                    })}
                </div>
            )}
        </AppLayout>
    );
}
