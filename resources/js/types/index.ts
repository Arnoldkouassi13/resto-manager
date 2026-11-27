export interface AppInfo {
    name: string;
    product: string;
    version: string;
    environment: string;
    locale: string;
    currency: string;
    currency_symbol: string;
    timezone: string;
}

export interface AuthUser {
    id: number;
    name: string;
    email: string;
    initials: string;
    is_platform_admin: boolean;
    locale: string;
    timezone: string | null;
}

export interface MfaInfo {
    enabled: boolean;
    required: boolean;
    verified: boolean;
    recovery_codes_remaining: number;
}

export interface AuthInfo {
    user: AuthUser;
    permissions: string[];
    mfa: MfaInfo;
}

export interface TenantSummary {
    id: number;
    name: string;
    slug: string;
    status: string;
    status_label: string;
    plan_code: string;
    plan_label: string;
    currency: string;
    timezone: string;
    trial_ends_at: string | null;
    is_owner: boolean;
}

export interface EstablishmentSummary {
    id: number;
    name: string;
    code: string;
    type: string;
    type_label: string;
    timezone: string;
    currency: string;
    is_active: boolean;
}

export interface TenantOption {
    id: number;
    name: string;
    slug: string;
    status: string;
    status_label: string;
    plan_label: string;
}

export interface EstablishmentOption {
    id: number;
    name: string;
    code: string;
    type_label: string;
    is_active: boolean;
}

export interface FlashMessages {
    success?: string | null;
    error?: string | null;
    info?: string | null;
}

export interface HealthCheck {
    key: string;
    label: string;
    status: 'ok' | 'warning' | 'error';
    value: string;
    hint: string;
}

export interface HealthSnapshot {
    status: 'ok' | 'warning' | 'error';
    checks: HealthCheck[];
    versions: Record<string, string>;
    generated_at: string;
}

export interface PaginationLink {
    url: string | null;
    label: string;
    active: boolean;
}

export interface Paginated<T> {
    data: T[];
    current_page: number;
    first_page_url: string;
    from: number | null;
    last_page: number;
    last_page_url: string;
    links: PaginationLink[];
    next_page_url: string | null;
    path: string;
    per_page: number;
    prev_page_url: string | null;
    to: number | null;
    total: number;
}

export interface SharedPageProps {
    [key: string]: unknown;
    app: AppInfo;
    auth: AuthInfo | null;
    tenant: TenantSummary | null;
    establishment: EstablishmentSummary | null;
    tenants: TenantOption[];
    establishments: EstablishmentOption[];
    flash: FlashMessages;
    errors: Record<string, string>;
}
