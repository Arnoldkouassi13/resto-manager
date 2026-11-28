/**
 * Stockage local natif (IndexedDB, aucune dépendance). Les ventes y sont
 * conservées comme brouillons avec leur clé d'idempotence ; aucune écriture ne
 * touche au stock ou aux ventes serveur avant la synchronisation.
 */

const DATABASE_NAME = 'resto-manager-offline';
const DATABASE_VERSION = 2;

export type OfflineSaleStatus = 'pending' | 'synced' | 'conflict' | 'failed';

export interface OfflineSaleLine {
    product_id: number;
    variant_id?: number | null;
    quantity: number;
    unit_price_minor: number | null;
}

export interface SyncedSalePayload {
    id: number;
    number: string;
    status: string;
    total_minor: number;
    currency_code: string;
    source: string;
    client_created_at: string | null;
}

export interface OfflineSale {
    idempotency_key: string;
    uuid: string;
    tenant_id: number;
    establishment_id: number;
    currency_code: string;
    client_created_at: string;
    lines: OfflineSaleLine[];
    status: OfflineSaleStatus;
    created_at: string;
    updated_at: string;
    last_error?: string | null;
    result?: SyncedSalePayload | null;
}

export interface CachedProduct {
    product_id: number;
    name: string;
    sku: string;
    unit_price_minor: number | null;
}

export interface TrialDraftProduct {
    client_id: string;
    name: string;
    price_minor: number;
    unit_code: string;
    is_service: boolean;
    track_stock: boolean;
}

export interface TrialDraft {
    key: 'current';
    company_name: string;
    owner_name: string;
    email: string;
    currency_code: string;
    timezone: string;
    locale: string;
    products: TrialDraftProduct[];
    settings: Record<string, string | boolean>;
    updated_at: string;
}

function openDatabase(): Promise<IDBDatabase> {
    return new Promise((resolve, reject) => {
        const request = indexedDB.open(DATABASE_NAME, DATABASE_VERSION);

        request.onupgradeneeded = () => {
            const database = request.result;

            if (!database.objectStoreNames.contains('sales')) {
                const sales = database.createObjectStore('sales', { keyPath: 'idempotency_key' });
                sales.createIndex('status', 'status', { unique: false });
                sales.createIndex('created_at', 'created_at', { unique: false });
            }

            if (!database.objectStoreNames.contains('catalog')) {
                database.createObjectStore('catalog', { keyPath: 'key' });
            }

            if (!database.objectStoreNames.contains('meta')) {
                database.createObjectStore('meta', { keyPath: 'key' });
            }

            if (!database.objectStoreNames.contains('trial')) {
                database.createObjectStore('trial', { keyPath: 'key' });
            }
        };

        request.onsuccess = () => resolve(request.result);
        request.onerror = () => reject(request.error ?? new Error('Ouverture IndexedDB impossible.'));
    });
}

function closeAfter(transaction: IDBTransaction, database: IDBDatabase): void {
    transaction.oncomplete = () => database.close();
    transaction.onerror = () => database.close();
    transaction.onabort = () => database.close();
}

export async function saveSale(sale: OfflineSale): Promise<void> {
    const database = await openDatabase();

    return new Promise((resolve, reject) => {
        const transaction = database.transaction('sales', 'readwrite');
        transaction.objectStore('sales').put(sale);
        transaction.oncomplete = () => {
            database.close();
            resolve();
        };
        transaction.onerror = () => reject(transaction.error ?? new Error('Enregistrement hors ligne impossible.'));
        transaction.onabort = () => reject(transaction.error ?? new Error('Enregistrement hors ligne annulé.'));
    });
}

export async function listSales(): Promise<OfflineSale[]> {
    const database = await openDatabase();

    return new Promise((resolve, reject) => {
        const transaction = database.transaction('sales', 'readonly');
        const request = transaction.objectStore('sales').getAll();

        request.onsuccess = () => {
            const sales = (request.result as OfflineSale[]).slice().sort((left, right) =>
                right.created_at.localeCompare(left.created_at),
            );
            resolve(sales);
        };
        request.onerror = () => reject(request.error ?? new Error('Lecture des ventes hors ligne impossible.'));
        closeAfter(transaction, database);
    });
}

export async function getSale(idempotencyKey: string): Promise<OfflineSale | undefined> {
    const database = await openDatabase();

    return new Promise((resolve, reject) => {
        const transaction = database.transaction('sales', 'readonly');
        const request = transaction.objectStore('sales').get(idempotencyKey);

        request.onsuccess = () => resolve(request.result as OfflineSale | undefined);
        request.onerror = () => reject(request.error ?? new Error('Lecture de la vente impossible.'));
        closeAfter(transaction, database);
    });
}

export async function patchSale(
    idempotencyKey: string,
    patch: Partial<Pick<OfflineSale, 'status' | 'last_error' | 'result'>>,
): Promise<void> {
    const existing = await getSale(idempotencyKey);

    if (!existing) {
        return;
    }

    await saveSale({
        ...existing,
        ...patch,
        updated_at: new Date().toISOString(),
    });
}

export async function deleteSale(idempotencyKey: string): Promise<void> {
    const database = await openDatabase();

    return new Promise((resolve, reject) => {
        const transaction = database.transaction('sales', 'readwrite');
        transaction.objectStore('sales').delete(idempotencyKey);
        transaction.oncomplete = () => {
            database.close();
            resolve();
        };
        transaction.onerror = () => reject(transaction.error ?? new Error('Suppression impossible.'));
        transaction.onabort = () => reject(transaction.error ?? new Error('Suppression annulée.'));
    });
}

export async function cacheCatalog(key: string, products: CachedProduct[]): Promise<void> {
    const database = await openDatabase();
    const value = products.map((product): CachedProduct => ({
        product_id: product.product_id,
        name: product.name,
        sku: product.sku,
        unit_price_minor: product.unit_price_minor,
    }));

    return new Promise((resolve, reject) => {
        const transaction = database.transaction('catalog', 'readwrite');
        transaction.objectStore('catalog').put({
            key,
            value,
            updated_at: new Date().toISOString(),
        });
        transaction.oncomplete = () => {
            database.close();
            resolve();
        };
        transaction.onerror = () => reject(transaction.error ?? new Error('Mise en cache du catalogue impossible.'));
        transaction.onabort = () => reject(transaction.error ?? new Error('Mise en cache annulée.'));
    });
}

export async function getCachedCatalog(key: string): Promise<CachedProduct[]> {
    const database = await openDatabase();

    return new Promise((resolve, reject) => {
        const transaction = database.transaction('catalog', 'readonly');
        const request = transaction.objectStore('catalog').get(key);

        request.onsuccess = () => {
            const entry = request.result as { value?: CachedProduct[] } | undefined;
            resolve(entry?.value ?? []);
        };
        request.onerror = () => reject(request.error ?? new Error('Lecture du catalogue impossible.'));
        closeAfter(transaction, database);
    });
}

export async function setMeta(key: string, value: unknown): Promise<void> {
    const database = await openDatabase();

    return new Promise((resolve, reject) => {
        const transaction = database.transaction('meta', 'readwrite');
        transaction.objectStore('meta').put({ key, value, updated_at: new Date().toISOString() });
        transaction.oncomplete = () => {
            database.close();
            resolve();
        };
        transaction.onerror = () => reject(transaction.error ?? new Error('Écriture des métadonnées impossible.'));
        transaction.onabort = () => reject(transaction.error ?? new Error('Écriture annulée.'));
    });
}

export async function saveTrialDraft(draft: TrialDraft): Promise<void> {
    const database = await openDatabase();

    return new Promise((resolve, reject) => {
        const transaction = database.transaction('trial', 'readwrite');
        transaction.objectStore('trial').put(draft);
        transaction.oncomplete = () => {
            database.close();
            resolve();
        };
        transaction.onerror = () => reject(transaction.error ?? new Error('Brouillon d’essai non enregistré.'));
        transaction.onabort = () => reject(transaction.error ?? new Error('Brouillon d’essai non enregistré.'));
    });
}

export async function getTrialDraft(): Promise<TrialDraft | undefined> {
    const database = await openDatabase();

    return new Promise((resolve, reject) => {
        const transaction = database.transaction('trial', 'readonly');
        const request = transaction.objectStore('trial').get('current');

        request.onsuccess = () => resolve(request.result as TrialDraft | undefined);
        request.onerror = () => reject(request.error ?? new Error('Brouillon d’essai illisible.'));
        closeAfter(transaction, database);
    });
}

export async function clearTrialDraft(): Promise<void> {
    const database = await openDatabase();

    return new Promise((resolve, reject) => {
        const transaction = database.transaction('trial', 'readwrite');
        transaction.objectStore('trial').delete('current');
        transaction.oncomplete = () => {
            database.close();
            resolve();
        };
        transaction.onerror = () => reject(transaction.error ?? new Error('Brouillon d’essai non supprimé.'));
        transaction.onabort = () => reject(transaction.error ?? new Error('Brouillon d’essai non supprimé.'));
    });
}
