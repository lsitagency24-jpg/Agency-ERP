import type { Locale } from '@/lib/format';
import bn from './bn';
import en, { type MessageKey } from './en';

export type { MessageKey };

const dictionaries: Record<Locale, Record<MessageKey, string>> = { en, bn };

export function translate(locale: Locale, key: MessageKey, params?: Record<string, string | number>): string {
    let text = dictionaries[locale][key] ?? en[key] ?? key;
    if (params) {
        for (const [name, value] of Object.entries(params)) {
            text = text.replaceAll(`{${name}}`, String(value));
        }
    }
    return text;
}

export { bn, en };
