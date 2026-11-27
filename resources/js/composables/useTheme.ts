import { ref } from 'vue';

const isDark = ref(false);
let initialized = false;

function applyTheme(dark: boolean): void {
    isDark.value = dark;

    if (typeof document === 'undefined') {
        return;
    }

    document.documentElement.classList.toggle('dark', dark);
    document.documentElement.style.colorScheme = dark ? 'dark' : 'light';
}

function initialize(): void {
    if (initialized || typeof document === 'undefined') {
        return;
    }

    initialized = true;
    applyTheme(document.documentElement.classList.contains('dark'));
}

export function useTheme() {
    initialize();

    function toggle(): void {
        const next = !isDark.value;
        applyTheme(next);

        try {
            localStorage.setItem('resto-theme', next ? 'dark' : 'light');
        } catch {
            /* Stockage indisponible : le thème reste actif pour la session. */
        }
    }

    return { isDark, toggle };
}
