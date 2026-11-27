export function cn(...classes: Array<string | false | null | undefined>): string {
    return classes.filter(Boolean).join(' ');
}

export function formatCurrency(
    amount: number | string,
    currency = 'XOF',
    locale = 'fr-FR',
): string {
    const value = typeof amount === 'string' ? Number(amount) : amount;

    if (!Number.isFinite(value)) {
        return '—';
    }

    return new Intl.NumberFormat(locale, {
        style: 'currency',
        currency,
        maximumFractionDigits: currency === 'XOF' ? 0 : 2,
    }).format(value);
}

export function formatNumber(value: number, locale = 'fr-FR'): string {
    return new Intl.NumberFormat(locale).format(value);
}

export function formatDate(value: string | Date | null | undefined, timezone?: string): string {
    if (!value) {
        return '—';
    }

    return new Intl.DateTimeFormat('fr-FR', {
        dateStyle: 'medium',
        timeZone: timezone,
    }).format(new Date(value));
}

export function formatDateTime(value: string | Date | null | undefined, timezone?: string): string {
    if (!value) {
        return '—';
    }

    return new Intl.DateTimeFormat('fr-FR', {
        dateStyle: 'medium',
        timeStyle: 'short',
        timeZone: timezone,
    }).format(new Date(value));
}

export function initials(name: string): string {
    const parts = name.trim().split(/\s+/);

    if (parts.length === 0) {
        return '?';
    }

    const first = parts[0]?.[0] ?? '';
    const last = parts.length > 1 ? parts[parts.length - 1]?.[0] ?? '' : '';

    return `${first}${last}`.toUpperCase();
}
