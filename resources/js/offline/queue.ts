import type { OfflineSale, SyncedSalePayload } from './database';
import { patchSale } from './database';

export interface SyncContext {
    tenant_id: number;
    establishment_id: number;
}

export interface SyncConflict {
    field: string;
    message: string;
    client?: number;
    server?: number;
}

interface SyncResponseBody {
    data?: {
        replayed: boolean;
        status: string;
        sale: SyncedSalePayload;
    };
    message?: string;
    conflicts?: SyncConflict[];
    idempotency_key?: string | null;
}

export interface SyncOutcome {
    idempotency_key: string;
    ok: boolean;
    status: number;
    replayed: boolean;
    message: string;
    sale?: SyncedSalePayload;
    conflicts: SyncConflict[];
}

function csrfToken(): string {
    return document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
}

export function salePayload(sale: OfflineSale): Record<string, unknown> {
    return {
        uuid: sale.uuid,
        idempotency_key: sale.idempotency_key,
        client_created_at: sale.client_created_at,
        lines: sale.lines,
    };
}

/**
 * Envoie une seule vente. Un 409 est un conflit métier tracé côté serveur ;
 * une panne réseau laisse la vente en attente pour une tentative ultérieure.
 */
export async function postSale(sale: OfflineSale, context: SyncContext): Promise<SyncOutcome> {
    const fallback: SyncOutcome = {
        idempotency_key: sale.idempotency_key,
        ok: false,
        status: 0,
        replayed: false,
        message: 'Serveur indisponible.',
        conflicts: [],
    };

    try {
        const response = await fetch('/api/v1/sync/sales', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': csrfToken(),
                'X-Tenant-Id': String(context.tenant_id),
                'X-Establishment-Id': String(context.establishment_id),
            },
            body: JSON.stringify(salePayload(sale)),
        });
        const body = (await response.json().catch(() => ({}))) as SyncResponseBody;

        return {
            idempotency_key: sale.idempotency_key,
            ok: response.ok,
            status: response.status,
            replayed: body.data?.replayed === true,
            message: body.message ?? (response.ok ? 'Vente synchronisée.' : 'Synchronisation refusée.'),
            sale: body.data?.sale,
            conflicts: body.conflicts ?? [],
        };
    } catch {
        return fallback;
    }
}

/**
 * Traite le résultat d'une synchronisation et met à jour l'état local.
 * Une réponse 200 avec `replayed: true` ne crée aucun doublon serveur.
 */
export async function applyOutcome(sale: OfflineSale, outcome: SyncOutcome): Promise<OfflineSale> {
    if (outcome.ok) {
        await patchSale(sale.idempotency_key, {
            status: 'synced',
            last_error: null,
            result: outcome.sale ?? sale.result ?? null,
        });

        return { ...sale, status: 'synced', last_error: null, result: outcome.sale ?? sale.result ?? null };
    }

    const status = outcome.status === 409 ? 'conflict' : 'failed';

    await patchSale(sale.idempotency_key, {
        status,
        last_error: outcome.message,
    });

    return { ...sale, status, last_error: outcome.message };
}

export async function syncSales(
    sales: OfflineSale[],
    context: SyncContext,
): Promise<{ outcomes: SyncOutcome[]; sales: OfflineSale[] }> {
    const outcomes: SyncOutcome[] = [];
    const updated: OfflineSale[] = [];

    for (const sale of sales) {
        const outcome = await postSale(sale, context);
        outcomes.push(outcome);
        updated.push(await applyOutcome(sale, outcome));
    }

    return { outcomes, sales: updated };
}
