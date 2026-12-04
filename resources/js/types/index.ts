export interface AuthUser {
    id: number;
    name: string;
    email: string;
    role: 'owner' | 'admin';
    is_active: boolean;
}

export interface SharedProps {
    auth: {
        user: AuthUser | null;
    };
    flash: {
        success: string | null;
        error: string | null;
    };
    errors: Record<string, string>;
    [key: string]: unknown;
}

export interface WhatsappAccountItem {
    id: number;
    label: string;
    waha_session_name: string;
    expected_phone_e164?: string | null;
    connected_phone_e164?: string | null;
    connection_status: string;
    requires_manual_verification: boolean;
    can_send_outbound?: boolean;
    last_seen_at?: string | null;
    assigned_admin_ids?: number[];
    broadcast_delay_min_sec?: number;
    broadcast_delay_max_sec?: number;
    broadcast_batch_size?: number;
    broadcast_batch_cooldown_min_sec?: number;
    broadcast_batch_cooldown_max_sec?: number;
    broadcast_hourly_limit?: number;
    broadcast_daily_limit?: number;
    broadcast_window_start?: string;
    broadcast_window_end?: string;
    broadcast_circuit_breaker_threshold?: number;
}

export interface ContactSummary {
    id: number | null;
    display_name: string;
    phone_e164: string | null;
    external_chat_id: string | null;
    identity_needs_review: boolean;
    tags: string[];
    consent_status?: 'opted_in' | 'opted_out' | 'unknown';
}

export interface ConversationSummary {
    id: number;
    whatsapp_account_id: number;
    account_label: string;
    account_can_send: boolean;
    mode: 'bot' | 'admin';
    assigned_admin_name: string | null;
    unread_count: number;
    last_message_preview: string | null;
    last_message_at: string | null;
    contact: ContactSummary;
}

export interface SelectedConversation {
    id: number;
    whatsapp_account_id: number;
    account_label: string;
    account_status: string | null;
    account_requires_verification: boolean;
    account_can_send: boolean;
    mode: 'bot' | 'admin';
    mode_version: number;
    assigned_admin_name: string | null;
    contact: ContactSummary;
}

export interface ChatMessageItem {
    id: number;
    direction: 'inbound' | 'outbound';
    sender_type: 'customer' | 'bot' | 'admin' | 'campaign' | 'system_external';
    sender_name: string | null;
    body: string | null;
    media: {
        id: number;
        url: string;
        mime_type: string;
        original_filename: string | null;
    } | null;
    media_placeholder: string | null;
    delivery_status: string;
    ack_level: number | null;
    error_message: string | null;
    provider_timestamp: string | null;
}

export function formatWibTime(isoString: string | null | undefined): string {
    if (!isoString) {
        return '-';
    }

    try {
        return new Intl.DateTimeFormat('id-ID', {
            timeZone: 'Asia/Jakarta',
            day: '2-digit',
            month: 'short',
            hour: '2-digit',
            minute: '2-digit',
        }).format(new Date(isoString));
    } catch {
        return isoString;
    }
}
