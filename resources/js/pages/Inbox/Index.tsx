import { useEffect, useRef, useState, type ChangeEvent, type FormEvent } from 'react';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { AppLayout } from '../../layouts/AppLayout';
import { useInboxPolling } from '../../hooks/useInboxPolling';
import {
    formatWibTime,
    type ChatMessageItem,
    type ConversationSummary,
    type SelectedConversation,
    type SharedProps,
    type WhatsappAccountItem,
} from '../../types';

interface InboxPageProps {
    accounts: WhatsappAccountItem[];
    conversations: ConversationSummary[];
    selectedConversation: SelectedConversation | null;
    messages: ChatMessageItem[];
    filters: {
        account_id: number | null;
        mode: string;
        search: string;
    };
}

const DELIVERY_LABELS: Record<string, string> = {
    pending: 'Mengirim...',
    submitted: '✓',
    server_ack: '✓',
    delivered: '✓✓',
    read: '✓✓ Dibaca',
    failed: 'Gagal',
    needs_review: 'Perlu Diperiksa',
    cancelled: 'Dibatalkan',
};

const SENDER_LABELS: Record<string, string> = {
    customer: 'Pelanggan',
    bot: 'Bot',
    admin: 'Admin',
    campaign: 'Broadcast',
    system_external: 'HP Tertaut',
};

export default function InboxIndex({
    accounts,
    conversations,
    selectedConversation,
    messages,
    filters,
}: InboxPageProps) {
    const { errors: pageErrors } = usePage<SharedProps>().props;
    const [searchText, setSearchText] = useState(filters.search);
    const [replyBody, setReplyBody] = useState('');
    const [selectedImage, setSelectedImage] = useState<File | null>(null);
    const [imagePreviewUrl, setImagePreviewUrl] = useState<string | null>(null);
    const [uploadError, setUploadError] = useState<string | null>(null);
    const [sending, setSending] = useState(false);
    const fileInputRef = useRef<HTMLInputElement | null>(null);
    const messagesEndRef = useRef<HTMLDivElement | null>(null);

    useInboxPolling(['conversations', 'selectedConversation', 'messages'], 4000, sending);

    // Prevent draft text/image leaking across conversations when operator switches chats
    useEffect(() => {
        setReplyBody('');
        setSelectedImage(null);
        setImagePreviewUrl((prev) => {
            if (prev) {
                URL.revokeObjectURL(prev);
            }
            return null;
        });
        setUploadError(null);
        if (fileInputRef.current) {
            fileInputRef.current.value = '';
        }
    }, [selectedConversation?.id]);

    useEffect(() => {
        setSearchText(filters.search);
    }, [filters.search]);

    useEffect(() => {
        messagesEndRef.current?.scrollIntoView({ behavior: 'auto' });
    }, [selectedConversation?.id, messages.length]);

    const buildConversationHref = (conversationId: number): string => {
        const params = new URLSearchParams();
        if (filters.account_id) {
            params.set('account_id', String(filters.account_id));
        }
        if (filters.mode) {
            params.set('mode', filters.mode);
        }
        if (filters.search) {
            params.set('search', filters.search);
        }
        const qs = params.toString();
        return qs ? `/inbox/${conversationId}?${qs}` : `/inbox/${conversationId}`;
    };

    const applyFilter = (next: Partial<typeof filters>) => {
        const merged = { ...filters, ...next };
        router.get(
            selectedConversation ? `/inbox/${selectedConversation.id}` : '/inbox',
            {
                account_id: merged.account_id || undefined,
                mode: merged.mode || undefined,
                search: merged.search || undefined,
            },
            { preserveState: true, preserveScroll: true },
        );
    };

    const handleImagePick = (e: ChangeEvent<HTMLInputElement>) => {
        setUploadError(null);
        const file = e.target.files?.[0] ?? null;
        if (!file) {
            return;
        }
        if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type)) {
            setUploadError('Format gambar wajib JPEG, PNG, atau WebP.');
            e.target.value = '';
            return;
        }
        if (file.size > 5 * 1024 * 1024) {
            setUploadError('Ukuran gambar maksimal 5 MB.');
            e.target.value = '';
            return;
        }
        if (imagePreviewUrl) {
            URL.revokeObjectURL(imagePreviewUrl);
        }
        setSelectedImage(file);
        setImagePreviewUrl(URL.createObjectURL(file));
    };

    const clearImage = () => {
        if (imagePreviewUrl) {
            URL.revokeObjectURL(imagePreviewUrl);
        }
        setSelectedImage(null);
        setImagePreviewUrl(null);
        setUploadError(null);
        if (fileInputRef.current) {
            fileInputRef.current.value = '';
        }
    };

    const submitReply = (e: FormEvent) => {
        e.preventDefault();
        if (!selectedConversation || (!replyBody.trim() && !selectedImage)) {
            return;
        }

        setSending(true);
        router.post(
            `/inbox/${selectedConversation.id}/messages`,
            {
                body: replyBody.trim() || null,
                image: selectedImage,
            },
            {
                forceFormData: true,
                preserveScroll: true,
                onSuccess: () => {
                    setReplyBody('');
                    clearImage();
                },
                onFinish: () => setSending(false),
            },
        );
    };

    return (
        <AppLayout title="Inbox Bersama" fullHeight>
            <Head title="Inbox Bersama" />

            <div className="flex-1 min-h-0 grid grid-cols-12 bg-white border-t border-slate-200">
                {/* Column 1: Filter & Daftar Percakapan */}
                <aside className="col-span-12 md:col-span-4 lg:col-span-3 border-r border-slate-200 flex flex-col min-h-0">
                    <div className="p-3 border-b border-slate-200 space-y-2 bg-slate-50">
                        <div className="grid grid-cols-2 gap-2">
                            <select
                                aria-label="Filter nomor WhatsApp"
                                value={filters.account_id ?? ''}
                                onChange={(e) =>
                                    applyFilter({ account_id: e.target.value ? Number(e.target.value) : null })
                                }
                                className="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs"
                            >
                                <option value="">Semua Nomor</option>
                                {accounts.map((acc) => (
                                    <option key={acc.id} value={acc.id}>
                                        {acc.label}
                                    </option>
                                ))}
                            </select>

                            <select
                                aria-label="Filter mode percakapan"
                                value={filters.mode}
                                onChange={(e) => applyFilter({ mode: e.target.value })}
                                className="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs"
                            >
                                <option value="">Semua Mode</option>
                                <option value="admin">Mode Admin</option>
                                <option value="bot">Mode Bot</option>
                            </select>
                        </div>

                        <form
                            onSubmit={(e) => {
                                e.preventDefault();
                                applyFilter({ search: searchText });
                            }}
                            className="flex gap-1.5"
                        >
                            <input
                                type="search"
                                value={searchText}
                                onChange={(e) => setSearchText(e.target.value)}
                                placeholder="Cari nama / nomor kontak..."
                                className="flex-1 rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs"
                            />
                            <button
                                type="submit"
                                className="px-2.5 py-1.5 rounded-lg bg-slate-800 text-white text-xs font-medium"
                            >
                                Cari
                            </button>
                        </form>
                    </div>

                    <div className="flex-1 overflow-y-auto divide-y divide-slate-100">
                        {conversations.length === 0 ? (
                            <p className="p-6 text-center text-xs text-slate-400">Belum ada percakapan.</p>
                        ) : (
                            conversations.map((conv) => {
                                const isSelected = selectedConversation?.id === conv.id;
                                return (
                                    <Link
                                        key={conv.id}
                                        href={buildConversationHref(conv.id)}
                                        preserveState
                                        className={`block p-3 hover:bg-slate-50 transition-colors ${
                                            isSelected ? 'bg-emerald-50/70 border-l-4 border-l-emerald-600' : ''
                                        }`}
                                    >
                                        <div className="flex items-center justify-between gap-2 mb-1">
                                            <span className="text-xs font-semibold text-slate-900 truncate">
                                                {conv.contact.display_name}
                                            </span>
                                            <span className="text-[11px] text-slate-400 shrink-0">
                                                {formatWibTime(conv.last_message_at)}
                                            </span>
                                        </div>

                                        <p className="text-xs text-slate-600 truncate mb-1.5">
                                            {conv.last_message_preview ?? '-'}
                                        </p>

                                        <div className="flex items-center justify-between gap-1.5">
                                            <div className="flex items-center gap-1 min-w-0">
                                                <span className="px-1.5 py-0.5 rounded bg-slate-100 text-[10px] font-medium text-slate-700 truncate">
                                                    {conv.account_label}
                                                </span>
                                                <span
                                                    className={`px-1.5 py-0.5 rounded text-[10px] font-medium ${
                                                        conv.mode === 'admin'
                                                            ? 'bg-amber-100 text-amber-800'
                                                            : 'bg-sky-100 text-sky-800'
                                                    }`}
                                                >
                                                    {conv.mode === 'admin' ? 'Admin' : 'Bot'}
                                                </span>
                                            </div>
                                            {conv.unread_count > 0 && (
                                                <span className="inline-flex items-center justify-center min-w-5 h-5 px-1.5 rounded-full bg-emerald-600 text-white text-[10px] font-bold">
                                                    {conv.unread_count}
                                                </span>
                                            )}
                                        </div>
                                    </Link>
                                );
                            })
                        )}
                    </div>
                </aside>

                {/* Column 2: Ruang Chat & Composer Teks + Gambar */}
                <section className="col-span-12 md:col-span-8 lg:col-span-6 flex flex-col min-h-0 bg-slate-50">
                    {!selectedConversation ? (
                        <div className="flex-1 flex items-center justify-center text-sm text-slate-400">
                            Pilih percakapan di sebelah kiri untuk melihat riwayat pesan.
                        </div>
                    ) : (
                        <>
                            <div className="px-4 py-3 bg-white border-b border-slate-200 flex items-center justify-between gap-3 shrink-0">
                                <div>
                                    <h2 className="text-sm font-semibold text-slate-900">
                                        {selectedConversation.contact.display_name}
                                    </h2>
                                    <p className="text-xs text-slate-500">
                                        Nomor bisnis: <span className="font-medium text-slate-700">{selectedConversation.account_label}</span>
                                        {selectedConversation.assigned_admin_name && (
                                            <> · Ditangani: {selectedConversation.assigned_admin_name}</>
                                        )}
                                    </p>
                                </div>
                                <span
                                    className={`px-2.5 py-1 rounded-full text-xs font-medium ${
                                        selectedConversation.mode === 'admin'
                                            ? 'bg-amber-100 text-amber-800'
                                            : 'bg-sky-100 text-sky-800'
                                    }`}
                                >
                                    Mode {selectedConversation.mode === 'admin' ? 'Admin' : 'Bot'}
                                </span>
                            </div>

                            <div className="flex-1 overflow-y-auto p-4 space-y-3">
                                {messages.map((msg) => {
                                    const outbound = msg.direction === 'outbound';
                                    return (
                                        <div key={msg.id} className={`flex ${outbound ? 'justify-end' : 'justify-start'}`}>
                                            <div
                                                className={`max-w-[78%] rounded-xl px-3.5 py-2.5 text-sm shadow-xs ${
                                                    outbound
                                                        ? 'bg-emerald-600 text-white'
                                                        : 'bg-white text-slate-900 border border-slate-200'
                                                }`}
                                            >
                                                <div
                                                    className={`text-[10px] font-medium mb-1 ${
                                                        outbound ? 'text-emerald-100' : 'text-slate-400'
                                                    }`}
                                                >
                                                    {SENDER_LABELS[msg.sender_type] ?? msg.sender_type}
                                                    {msg.sender_name ? ` (${msg.sender_name})` : ''}
                                                </div>

                                                {msg.media && (
                                                    <div className="mb-2">
                                                        {msg.media.mime_type.startsWith('image/') ? (
                                                            <a href={msg.media.url} target="_blank" rel="noreferrer">
                                                                <img
                                                                    src={msg.media.url}
                                                                    alt={msg.media.original_filename ?? 'Lampiran gambar'}
                                                                    className="max-h-64 rounded-lg border border-black/10 object-contain bg-black/5"
                                                                />
                                                            </a>
                                                        ) : (
                                                            <a
                                                                href={msg.media.url}
                                                                className="inline-block underline text-xs"
                                                                target="_blank"
                                                                rel="noreferrer"
                                                            >
                                                                Unduh {msg.media.original_filename ?? 'Lampiran PDF'}
                                                            </a>
                                                        )}
                                                    </div>
                                                )}

                                                {msg.media_placeholder && (
                                                    <p className="text-xs italic opacity-80 mb-1">{msg.media_placeholder}</p>
                                                )}

                                                {msg.body && <p className="whitespace-pre-wrap break-words">{msg.body}</p>}

                                                {msg.error_message && (
                                                    <p className="mt-1 text-[11px] bg-rose-700/80 text-white rounded px-2 py-0.5">
                                                        {msg.error_message}
                                                    </p>
                                                )}

                                                <div
                                                    className={`mt-1 text-[10px] flex items-center justify-end gap-1.5 ${
                                                        outbound ? 'text-emerald-100' : 'text-slate-400'
                                                    }`}
                                                >
                                                    <span>{formatWibTime(msg.provider_timestamp)}</span>
                                                    {outbound && (
                                                        <span>{DELIVERY_LABELS[msg.delivery_status] ?? msg.delivery_status}</span>
                                                    )}
                                                </div>
                                            </div>
                                        </div>
                                    );
                                })}
                                <div ref={messagesEndRef} />
                            </div>

                            <form onSubmit={submitReply} className="p-3 bg-white border-t border-slate-200 shrink-0 space-y-2">
                                {!selectedConversation.account_can_send && (
                                    <div className="rounded-lg bg-amber-50 border border-amber-200 px-3 py-2 text-xs text-amber-800">
                                        Pengiriman dinonaktifkan sementara: sesi nomor ini berstatus{' '}
                                        <strong>{selectedConversation.account_status}</strong>
                                        {selectedConversation.account_requires_verification && ' (menunggu verifikasi pemilik)'}.
                                    </div>
                                )}

                                {imagePreviewUrl && selectedImage && (
                                    <div className="flex items-center gap-3 p-2 rounded-lg bg-slate-50 border border-slate-200">
                                        <img
                                            src={imagePreviewUrl}
                                            alt="Pratinjau lampiran"
                                            className="h-14 w-14 rounded object-cover border"
                                        />
                                        <div className="flex-1 min-w-0">
                                            <div className="text-xs font-medium text-slate-800 truncate">{selectedImage.name}</div>
                                            <div className="text-[11px] text-slate-500">
                                                {(selectedImage.size / 1024).toFixed(1)} KB
                                            </div>
                                        </div>
                                        <button
                                            type="button"
                                            onClick={clearImage}
                                            className="text-xs text-rose-600 hover:underline px-2"
                                        >
                                            Hapus
                                        </button>
                                    </div>
                                )}

                                {(uploadError || pageErrors.body || pageErrors.image || pageErrors.session) && (
                                    <div className="rounded-lg bg-rose-50 border border-rose-200 px-3 py-1.5 text-xs text-rose-700 space-y-0.5">
                                        {uploadError && <p>{uploadError}</p>}
                                        {pageErrors.session && <p>{pageErrors.session}</p>}
                                        {pageErrors.body && <p>{pageErrors.body}</p>}
                                        {pageErrors.image && <p>{pageErrors.image}</p>}
                                    </div>
                                )}

                                <div className="flex items-end gap-2">
                                    <input
                                        ref={fileInputRef}
                                        type="file"
                                        accept="image/jpeg,image/png,image/webp"
                                        onChange={handleImagePick}
                                        className="hidden"
                                        id="inbox-image-upload"
                                    />
                                    <label
                                        htmlFor="inbox-image-upload"
                                        className="px-3 py-2 rounded-lg border border-slate-300 text-xs font-medium text-slate-700 hover:bg-slate-100 cursor-pointer shrink-0"
                                    >
                                        + Gambar
                                    </label>
                                    <textarea
                                        rows={2}
                                        value={replyBody}
                                        onChange={(e) => setReplyBody(e.target.value)}
                                        disabled={!selectedConversation.account_can_send || sending}
                                        placeholder={
                                            selectedImage
                                                ? 'Tulis caption gambar (opsional)...'
                                                : 'Tulis balasan dari nomor bisnis terkait...'
                                        }
                                        className="flex-1 rounded-lg border border-slate-300 px-3 py-2 text-sm resize-none focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500 disabled:bg-slate-100"
                                    />
                                    <button
                                        type="submit"
                                        disabled={
                                            !selectedConversation.account_can_send ||
                                            sending ||
                                            (!replyBody.trim() && !selectedImage)
                                        }
                                        className="px-4 py-2 rounded-lg bg-emerald-600 text-white text-sm font-medium hover:bg-emerald-700 disabled:opacity-50 shrink-0"
                                    >
                                        {sending ? 'Mengirim...' : 'Kirim'}
                                    </button>
                                </div>
                            </form>
                        </>
                    )}
                </section>

                {/* Column 3: Info Kontak & Kontrol Bot/Admin */}
                <aside className="hidden lg:flex lg:col-span-3 border-l border-slate-200 flex-col p-4 gap-4 bg-white overflow-y-auto">
                    {!selectedConversation ? (
                        <p className="text-xs text-slate-400">Detail kontak tampil di sini.</p>
                    ) : (
                        <>
                            <div>
                                <h3 className="text-xs font-semibold uppercase tracking-wide text-slate-400 mb-2">
                                    Kontrol Percakapan
                                </h3>
                                <div className="flex flex-col gap-2">
                                    {selectedConversation.mode === 'bot' ? (
                                        <button
                                            type="button"
                                            onClick={() => router.post(`/inbox/${selectedConversation.id}/takeover`)}
                                            className="w-full rounded-lg bg-amber-500 px-3 py-2 text-xs font-semibold text-white hover:bg-amber-600"
                                        >
                                            Ambil Alih dari Bot
                                        </button>
                                    ) : (
                                        <button
                                            type="button"
                                            onClick={() => router.post(`/inbox/${selectedConversation.id}/release`)}
                                            className="w-full rounded-lg bg-sky-600 px-3 py-2 text-xs font-semibold text-white hover:bg-sky-700"
                                        >
                                            Aktifkan Kembali Bot
                                        </button>
                                    )}
                                </div>
                            </div>

                            <div className="border-t border-slate-100 pt-4">
                                <h3 className="text-xs font-semibold uppercase tracking-wide text-slate-400 mb-2">
                                    Informasi Kontak
                                </h3>
                                <dl className="space-y-2 text-xs">
                                    <div>
                                        <dt className="text-slate-400">Nama</dt>
                                        <dd className="font-medium text-slate-900">{selectedConversation.contact.display_name}</dd>
                                    </div>
                                    <div>
                                        <dt className="text-slate-400">Nomor E.164</dt>
                                        <dd className="font-mono text-slate-800">
                                            {selectedConversation.contact.phone_e164 ?? 'Belum teresolusi'}
                                        </dd>
                                    </div>
                                    <div>
                                        <dt className="text-slate-400">Chat ID WAHA</dt>
                                        <dd className="font-mono text-slate-600 break-all">
                                            {selectedConversation.contact.external_chat_id ?? '-'}
                                        </dd>
                                    </div>
                                    <div>
                                        <dt className="text-slate-400">Izin Promosi</dt>
                                        <dd className="mt-1">
                                            <span
                                                className={`inline-block px-2 py-0.5 rounded-full text-[11px] font-medium ${
                                                    selectedConversation.contact.consent_status === 'opted_in'
                                                        ? 'bg-emerald-100 text-emerald-800'
                                                        : selectedConversation.contact.consent_status === 'opted_out'
                                                          ? 'bg-rose-100 text-rose-800'
                                                          : 'bg-slate-100 text-slate-600'
                                                }`}
                                            >
                                                {selectedConversation.contact.consent_status === 'opted_in'
                                                    ? 'Opt-In Aktif'
                                                    : selectedConversation.contact.consent_status === 'opted_out'
                                                      ? 'Opt-Out (Berhenti)'
                                                      : 'Belum Ada Izin'}
                                            </span>
                                        </dd>
                                    </div>
                                </dl>

                                {selectedConversation.contact.identity_needs_review && (
                                    <div className="mt-3 rounded-lg bg-amber-50 border border-amber-200 p-2.5 text-xs text-amber-800">
                                        Perlu Pencocokan Nomor: kontak berasal dari ID @lid yang belum teresolusi.
                                    </div>
                                )}
                            </div>
                        </>
                    )}
                </aside>
            </div>
        </AppLayout>
    );
}
