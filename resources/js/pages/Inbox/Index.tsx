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

const DELIVERY_META: Record<string, { label: string; icon: string }> = {
    pending: { label: 'Mengirim', icon: 'fa-regular fa-clock' },
    submitted: { label: 'Terkirim', icon: 'fa-solid fa-check' },
    server_ack: { label: 'Server', icon: 'fa-solid fa-check' },
    delivered: { label: 'Terkirim', icon: 'fa-solid fa-check-double' },
    read: { label: 'Dibaca', icon: 'fa-solid fa-check-double text-amber-300' },
    failed: { label: 'Gagal', icon: 'fa-solid fa-circle-exclamation text-rose-300' },
    needs_review: { label: 'Tinjau', icon: 'fa-solid fa-triangle-exclamation text-amber-300' },
    cancelled: { label: 'Batal', icon: 'fa-solid fa-ban' },
};

const SENDER_META: Record<string, { label: string; icon: string }> = {
    customer: { label: 'Pelanggan', icon: 'fa-regular fa-user' },
    bot: { label: 'Bot Rajahemat', icon: 'fa-solid fa-robot' },
    admin: { label: 'Admin CS', icon: 'fa-solid fa-headset' },
    campaign: { label: 'Broadcast', icon: 'fa-solid fa-bullhorn' },
    system_external: { label: 'HP Tertaut', icon: 'fa-solid fa-mobile-screen' },
};

function getInitials(name: string): string {
    return (
        name
            .split(/\s+/)
            .filter(Boolean)
            .slice(0, 2)
            .map((w) => w[0]?.toUpperCase() ?? '')
            .join('') || 'WA'
    );
}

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
        if (filters.account_id) params.set('account_id', String(filters.account_id));
        if (filters.mode) params.set('mode', filters.mode);
        if (filters.search) params.set('search', filters.search);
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
        if (!file) return;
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
        if (imagePreviewUrl) URL.revokeObjectURL(imagePreviewUrl);
        setSelectedImage(file);
        setImagePreviewUrl(URL.createObjectURL(file));
    };

    const clearImage = () => {
        if (imagePreviewUrl) URL.revokeObjectURL(imagePreviewUrl);
        setSelectedImage(null);
        setImagePreviewUrl(null);
        setUploadError(null);
        if (fileInputRef.current) fileInputRef.current.value = '';
    };

    const submitReply = (e: FormEvent) => {
        e.preventDefault();
        if (!selectedConversation || (!replyBody.trim() && !selectedImage)) return;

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

            <div className="flex-1 min-h-0 grid grid-cols-12 bg-white border border-[#E2E7F5] rounded-[22px] shadow-[0_10px_30px_rgba(49,46,129,0.07)] overflow-hidden">
                {/* Column 1: Filter & Daftar Percakapan */}
                <aside className="col-span-12 md:col-span-4 lg:col-span-3 border-r border-[#E2E7F5] flex flex-col min-h-0 bg-white">
                    <div className="p-3.5 border-b border-[#E2E7F5] space-y-2.5 bg-[#FAFBFD]">
                        <div className="grid grid-cols-2 gap-2">
                            <select
                                aria-label="Filter nomor WhatsApp"
                                value={filters.account_id ?? ''}
                                onChange={(e) =>
                                    applyFilter({ account_id: e.target.value ? Number(e.target.value) : null })
                                }
                                className="royale-input px-2.5 py-1.5 text-xs bg-white"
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
                                className="royale-input px-2.5 py-1.5 text-xs bg-white"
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
                            <div className="relative flex-1">
                                <i
                                    className="fa-solid fa-magnifying-glass text-[#7C82A1] text-xs absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none"
                                    aria-hidden="true"
                                />
                                <input
                                    type="search"
                                    value={searchText}
                                    onChange={(e) => setSearchText(e.target.value)}
                                    placeholder="Cari pelanggan / nomor..."
                                    className="royale-input w-full pl-8 pr-2.5 py-1.5 text-xs bg-white"
                                />
                            </div>
                            <button type="submit" className="royale-btn-primary px-3 py-1.5 text-xs">
                                Cari
                            </button>
                        </form>
                    </div>

                    <div className="flex-1 overflow-y-auto divide-y divide-[#F1F4FB]">
                        {conversations.length === 0 ? (
                            <div className="p-8 text-center text-xs text-[#7C82A1] space-y-2">
                                <div className="inline-flex h-10 w-10 items-center justify-center rounded-2xl bg-indigo-50 text-indigo-400">
                                    <i className="fa-regular fa-comments text-base" aria-hidden="true" />
                                </div>
                                <p>Belum ada percakapan masuk.</p>
                            </div>
                        ) : (
                            conversations.map((conv) => {
                                const isSelected = selectedConversation?.id === conv.id;
                                return (
                                    <Link
                                        key={conv.id}
                                        href={buildConversationHref(conv.id)}
                                        preserveState
                                        className={`flex items-start gap-3 p-3.5 transition-colors ${
                                            isSelected
                                                ? 'bg-indigo-50/90 border-l-[3px] border-l-indigo-600'
                                                : 'hover:bg-[#F8FAFF]'
                                        }`}
                                    >
                                        <span
                                            className={`inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-xl font-display font-bold text-xs ${
                                                isSelected
                                                    ? 'bg-indigo-600 text-white'
                                                    : conv.mode === 'admin'
                                                      ? 'bg-amber-100 text-amber-800'
                                                      : 'bg-indigo-50 text-indigo-700'
                                            }`}
                                        >
                                            {getInitials(conv.contact.display_name)}
                                        </span>

                                        <div className="min-w-0 flex-1">
                                            <div className="flex items-center justify-between gap-2 mb-0.5">
                                                <span className="text-xs font-bold text-[#14162E] truncate">
                                                    {conv.contact.display_name}
                                                </span>
                                                <span className="text-[10.5px] text-[#7C82A1] shrink-0">
                                                    {formatWibTime(conv.last_message_at)}
                                                </span>
                                            </div>

                                            <p className="text-xs text-[#515678] truncate mb-1.5">
                                                {conv.last_message_preview ?? '-'}
                                            </p>

                                            <div className="flex items-center justify-between gap-1.5">
                                                <div className="flex items-center gap-1 min-w-0">
                                                    <span className="px-2 py-0.5 rounded-full bg-[#F3F5FB] text-[10px] font-semibold text-[#515678] truncate">
                                                        {conv.account_label}
                                                    </span>
                                                    <span
                                                        className={`inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-bold ${
                                                            conv.mode === 'admin'
                                                                ? 'bg-amber-100 text-amber-800'
                                                                : 'bg-emerald-50 text-emerald-700'
                                                        }`}
                                                    >
                                                        <i
                                                            className={
                                                                conv.mode === 'admin'
                                                                    ? 'fa-solid fa-headset'
                                                                    : 'fa-solid fa-robot'
                                                            }
                                                            aria-hidden="true"
                                                        />
                                                        {conv.mode === 'admin' ? 'Admin' : 'Bot'}
                                                    </span>
                                                </div>
                                                {conv.unread_count > 0 && (
                                                    <span className="inline-flex items-center justify-center min-w-5 h-5 px-1.5 rounded-full bg-indigo-600 text-white text-[10px] font-bold shadow-xs">
                                                        {conv.unread_count}
                                                    </span>
                                                )}
                                            </div>
                                        </div>
                                    </Link>
                                );
                            })
                        )}
                    </div>
                </aside>

                {/* Column 2: Ruang Chat & Composer */}
                <section className="col-span-12 md:col-span-8 lg:col-span-6 flex flex-col min-h-0 bg-[#F8FAFE]">
                    {!selectedConversation ? (
                        <div className="flex-1 flex flex-col items-center justify-center text-center p-8 text-[#7C82A1] gap-3">
                            <span className="inline-flex h-14 w-14 items-center justify-center rounded-2xl bg-indigo-50 text-indigo-600 text-xl">
                                <i className="fa-solid fa-inbox" aria-hidden="true" />
                            </span>
                            <div>
                                <div className="font-display font-bold text-sm text-[#14162E]">
                                    Pilih Percakapan Pelanggan
                                </div>
                                <p className="text-xs mt-0.5">
                                    Klik salah satu percakapan di sebelah kiri untuk membaca dan membalas pesan.
                                </p>
                            </div>
                        </div>
                    ) : (
                        <>
                            <div className="px-4 py-3 bg-white border-b border-[#E2E7F5] flex items-center justify-between gap-3 shrink-0">
                                <div className="flex items-center gap-3 min-w-0">
                                    <span className="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-indigo-50 text-indigo-700 font-display font-bold text-xs">
                                        {getInitials(selectedConversation.contact.display_name)}
                                    </span>
                                    <div className="min-w-0">
                                        <h2 className="font-display text-sm font-bold text-[#14162E] truncate">
                                            {selectedConversation.contact.display_name}
                                        </h2>
                                        <p className="text-[11.5px] text-[#7C82A1] truncate">
                                            <i className="fa-brands fa-whatsapp text-emerald-600 mr-1" aria-hidden="true" />
                                            <span className="font-semibold text-[#515678]">
                                                {selectedConversation.account_label}
                                            </span>
                                            {selectedConversation.assigned_admin_name && (
                                                <> · Ditangani: {selectedConversation.assigned_admin_name}</>
                                            )}
                                        </p>
                                    </div>
                                </div>

                                <span
                                    className={`royale-badge ${
                                        selectedConversation.mode === 'admin'
                                            ? 'bg-amber-100 text-amber-800'
                                            : 'bg-emerald-50 text-emerald-700'
                                    }`}
                                >
                                    <i
                                        className={
                                            selectedConversation.mode === 'admin'
                                                ? 'fa-solid fa-headset'
                                                : 'fa-solid fa-robot'
                                        }
                                        aria-hidden="true"
                                    />
                                    Mode {selectedConversation.mode === 'admin' ? 'Admin' : 'Bot'}
                                </span>
                            </div>

                            <div className="flex-1 overflow-y-auto p-4 sm:p-5 space-y-3">
                                {messages.map((msg) => {
                                    const outbound = msg.direction === 'outbound';
                                    const isBotMsg = outbound && msg.sender_type === 'bot';
                                    const senderInfo = SENDER_META[msg.sender_type] ?? {
                                        label: msg.sender_type,
                                        icon: 'fa-solid fa-comment',
                                    };
                                    const deliveryInfo = DELIVERY_META[msg.delivery_status];

                                    return (
                                        <div key={msg.id} className={`flex ${outbound ? 'justify-end' : 'justify-start'}`}>
                                            <div
                                                className={`max-w-[78%] rounded-2xl px-4 py-2.5 text-sm shadow-xs ${
                                                    isBotMsg
                                                        ? 'bg-emerald-50 text-emerald-950 border border-emerald-200 rounded-br-sm'
                                                        : outbound
                                                          ? 'bg-indigo-700 text-white rounded-br-sm shadow-[0_4px_12px_rgba(67,56,202,0.18)]'
                                                          : 'bg-white text-[#14162E] border border-[#E2E7F5] rounded-bl-sm'
                                                }`}
                                            >
                                                <div
                                                    className={`text-[10.5px] font-bold mb-1 flex items-center gap-1.5 ${
                                                        isBotMsg
                                                            ? 'text-emerald-700'
                                                            : outbound
                                                              ? 'text-indigo-200'
                                                              : 'text-[#7C82A1]'
                                                    }`}
                                                >
                                                    <i className={senderInfo.icon} aria-hidden="true" />
                                                    <span>
                                                        {senderInfo.label}
                                                        {msg.sender_name ? ` (${msg.sender_name})` : ''}
                                                    </span>
                                                </div>

                                                {msg.media && (
                                                    <div className="mb-2">
                                                        {msg.media.mime_type.startsWith('image/') ? (
                                                            <a href={msg.media.url} target="_blank" rel="noreferrer">
                                                                <img
                                                                    src={msg.media.url}
                                                                    alt={msg.media.original_filename ?? 'Lampiran gambar'}
                                                                    className="max-h-64 rounded-xl border border-black/10 object-contain bg-black/5"
                                                                />
                                                            </a>
                                                        ) : (
                                                            <a
                                                                href={msg.media.url}
                                                                className="inline-flex items-center gap-1.5 underline text-xs"
                                                                target="_blank"
                                                                rel="noreferrer"
                                                            >
                                                                <i className="fa-solid fa-file-arrow-down" aria-hidden="true" />
                                                                Unduh {msg.media.original_filename ?? 'Lampiran PDF'}
                                                            </a>
                                                        )}
                                                    </div>
                                                )}

                                                {msg.media_placeholder && (
                                                    <p className="text-xs italic opacity-80 mb-1">{msg.media_placeholder}</p>
                                                )}

                                                {msg.body && <p className="whitespace-pre-wrap break-words leading-relaxed">{msg.body}</p>}

                                                {msg.error_message && (
                                                    <p className="mt-1.5 text-[11px] bg-rose-700 text-white rounded-lg px-2.5 py-1 flex items-center gap-1.5">
                                                        <i className="fa-solid fa-circle-exclamation" aria-hidden="true" />
                                                        {msg.error_message}
                                                    </p>
                                                )}

                                                <div
                                                    className={`mt-1.5 text-[10px] flex items-center justify-end gap-1.5 ${
                                                        isBotMsg
                                                            ? 'text-emerald-700/80'
                                                            : outbound
                                                              ? 'text-indigo-200'
                                                              : 'text-[#7C82A1]'
                                                    }`}
                                                >
                                                    <span>{formatWibTime(msg.provider_timestamp)}</span>
                                                    {outbound && deliveryInfo && (
                                                        <span className="inline-flex items-center gap-1" title={deliveryInfo.label}>
                                                            <i className={deliveryInfo.icon} aria-hidden="true" />
                                                        </span>
                                                    )}
                                                </div>
                                            </div>
                                        </div>
                                    );
                                })}
                                <div ref={messagesEndRef} />
                            </div>

                            <form
                                onSubmit={submitReply}
                                className="p-3.5 bg-white border-t border-[#E2E7F5] shrink-0 space-y-2"
                            >
                                {!selectedConversation.account_can_send && (
                                    <div className="rounded-xl bg-amber-50 border border-amber-200 px-3 py-2 text-xs text-amber-800 flex items-center gap-2">
                                        <i className="fa-solid fa-triangle-exclamation text-amber-600" aria-hidden="true" />
                                        <span>
                                            Pengiriman dinonaktifkan sementara: sesi nomor ini berstatus{' '}
                                            <strong>{selectedConversation.account_status}</strong>
                                            {selectedConversation.account_requires_verification &&
                                                ' (menunggu verifikasi pemilik)'}
                                            .
                                        </span>
                                    </div>
                                )}

                                {imagePreviewUrl && selectedImage && (
                                    <div className="flex items-center gap-3 p-2.5 rounded-xl bg-[#F3F5FB] border border-[#E2E7F5]">
                                        <img
                                            src={imagePreviewUrl}
                                            alt="Pratinjau lampiran"
                                            className="h-14 w-14 rounded-lg object-cover border border-white shadow-xs"
                                        />
                                        <div className="flex-1 min-w-0">
                                            <div className="text-xs font-bold text-[#14162E] truncate">
                                                {selectedImage.name}
                                            </div>
                                            <div className="text-[11px] text-[#7C82A1]">
                                                {(selectedImage.size / 1024).toFixed(1)} KB
                                            </div>
                                        </div>
                                        <button
                                            type="button"
                                            onClick={clearImage}
                                            className="royale-btn-danger py-1 px-2.5 text-xs"
                                        >
                                            <i className="fa-solid fa-trash" aria-hidden="true" />
                                            Hapus
                                        </button>
                                    </div>
                                )}

                                {(uploadError || pageErrors.body || pageErrors.image || pageErrors.session) && (
                                    <div className="rounded-xl bg-rose-50 border border-rose-200 px-3 py-2 text-xs text-rose-700 space-y-0.5">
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
                                        title="Lampirkan gambar (JPEG/PNG/WebP)"
                                        className="royale-btn-soft px-3 py-2.5 cursor-pointer shrink-0"
                                    >
                                        <i className="fa-solid fa-image text-indigo-600" aria-hidden="true" />
                                        <span className="hidden sm:inline">Gambar</span>
                                    </label>
                                    <textarea
                                        rows={2}
                                        value={replyBody}
                                        onChange={(e) => setReplyBody(e.target.value)}
                                        disabled={!selectedConversation.account_can_send || sending}
                                        placeholder={
                                            selectedImage
                                                ? 'Tulis caption gambar (opsional)...'
                                                : 'Tulis balasan ramah untuk pelanggan...'
                                        }
                                        className="royale-input flex-1 resize-none disabled:bg-slate-100"
                                    />
                                    <button
                                        type="submit"
                                        disabled={
                                            !selectedConversation.account_can_send ||
                                            sending ||
                                            (!replyBody.trim() && !selectedImage)
                                        }
                                        className="royale-btn-primary px-4 py-2.5 shrink-0"
                                    >
                                        <i
                                            className={
                                                sending ? 'fa-solid fa-spinner fa-spin' : 'fa-solid fa-paper-plane'
                                            }
                                            aria-hidden="true"
                                        />
                                        <span>{sending ? 'Mengirim...' : 'Kirim'}</span>
                                    </button>
                                </div>
                            </form>
                        </>
                    )}
                </section>

                {/* Column 3: Info Kontak & Kontrol Bot/Admin */}
                <aside className="hidden lg:flex lg:col-span-3 border-l border-[#E2E7F5] flex-col p-4 gap-4 bg-white overflow-y-auto">
                    {!selectedConversation ? (
                        <p className="text-xs text-[#7C82A1] text-center py-10">Detail kontak tampil di sini.</p>
                    ) : (
                        <>
                            <div className="rounded-2xl bg-[#F3F5FB] p-3.5 space-y-2.5">
                                <h3 className="text-xs font-bold text-[#515678] flex items-center gap-1.5">
                                    <i className="fa-solid fa-sliders text-indigo-600" aria-hidden="true" />
                                    Kontrol Percakapan
                                </h3>
                                {selectedConversation.mode === 'bot' ? (
                                    <button
                                        type="button"
                                        onClick={() => router.post(`/inbox/${selectedConversation.id}/takeover`)}
                                        className="royale-btn-gold w-full justify-center py-2.5"
                                    >
                                        <i className="fa-solid fa-hand" aria-hidden="true" />
                                        Ambil Alih dari Bot
                                    </button>
                                ) : (
                                    <button
                                        type="button"
                                        onClick={() => router.post(`/inbox/${selectedConversation.id}/release`)}
                                        className="royale-btn-emerald w-full justify-center py-2.5"
                                    >
                                        <i className="fa-solid fa-robot" aria-hidden="true" />
                                        Aktifkan Kembali Bot
                                    </button>
                                )}
                            </div>

                            <div className="rounded-2xl border border-[#E2E7F5] p-3.5 space-y-3">
                                <h3 className="text-xs font-bold text-[#515678] flex items-center gap-1.5">
                                    <i className="fa-solid fa-circle-user text-indigo-600" aria-hidden="true" />
                                    Informasi Kontak
                                </h3>
                                <dl className="space-y-2.5 text-xs">
                                    <div>
                                        <dt className="text-[#7C82A1]">Nama</dt>
                                        <dd className="font-bold text-[#14162E] mt-0.5">
                                            {selectedConversation.contact.display_name}
                                        </dd>
                                    </div>
                                    <div>
                                        <dt className="text-[#7C82A1]">Nomor E.164</dt>
                                        <dd className="font-mono text-[#14162E] mt-0.5">
                                            {selectedConversation.contact.phone_e164 ?? 'Belum teresolusi'}
                                        </dd>
                                    </div>
                                    <div>
                                        <dt className="text-[#7C82A1]">Chat ID WAHA</dt>
                                        <dd className="font-mono text-[11px] text-[#515678] break-all mt-0.5">
                                            {selectedConversation.contact.external_chat_id ?? '-'}
                                        </dd>
                                    </div>
                                    <div>
                                        <dt className="text-[#7C82A1]">Izin Promosi</dt>
                                        <dd className="mt-1">
                                            <span
                                                className={`royale-badge ${
                                                    selectedConversation.contact.consent_status === 'opted_in'
                                                        ? 'bg-emerald-50 text-emerald-700'
                                                        : selectedConversation.contact.consent_status === 'opted_out'
                                                          ? 'bg-rose-50 text-rose-700'
                                                          : 'bg-slate-100 text-slate-600'
                                                }`}
                                            >
                                                <i
                                                    className={
                                                        selectedConversation.contact.consent_status === 'opted_in'
                                                            ? 'fa-solid fa-circle-check'
                                                            : selectedConversation.contact.consent_status ===
                                                                'opted_out'
                                                              ? 'fa-solid fa-ban'
                                                              : 'fa-regular fa-circle-question'
                                                    }
                                                    aria-hidden="true"
                                                />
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
                                    <div className="rounded-xl bg-amber-50 border border-amber-200 p-2.5 text-[11.5px] text-amber-800 flex items-start gap-2">
                                        <i
                                            className="fa-solid fa-triangle-exclamation text-amber-600 mt-0.5 shrink-0"
                                            aria-hidden="true"
                                        />
                                        <span>
                                            Perlu Pencocokan Nomor: kontak berasal dari ID @lid yang belum teresolusi.
                                        </span>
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
