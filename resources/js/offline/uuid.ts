/**
 * UUID client utilisé comme clé d'idempotence des ventes hors ligne.
 * `crypto.randomUUID` nécessite un contexte sûr : un repli est prévu pour les
 * origines HTTP utilisées en développement.
 */
export function generateUuid(): string {
    const webCrypto = globalThis.crypto;

    if (webCrypto && typeof webCrypto.randomUUID === 'function') {
        return webCrypto.randomUUID();
    }

    const bytes = new Uint8Array(16);

    if (webCrypto && typeof webCrypto.getRandomValues === 'function') {
        webCrypto.getRandomValues(bytes);
    } else {
        for (let index = 0; index < bytes.length; index += 1) {
            bytes[index] = Math.floor(Math.random() * 256);
        }
    }

    bytes[6] = (bytes[6] ?? 0) & 0x0f;
    bytes[6] = (bytes[6] ?? 0) | 0x40;
    bytes[8] = (bytes[8] ?? 0) & 0x3f;
    bytes[8] = (bytes[8] ?? 0) | 0x80;

    const hex = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');

    return [
        hex.slice(0, 8),
        hex.slice(8, 12),
        hex.slice(12, 16),
        hex.slice(16, 20),
        hex.slice(20),
    ].join('-');
}
