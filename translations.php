<?php
declare(strict_types=1);

/** Current UI locale. Additional locale catalogs can be added under translations/. */
function appLocale(): string {
    global $config;
    $locale = (string) ($config['locale'] ?? 'de');
    if (preg_match('/^[a-z]{2}(?:-[A-Z]{2})?$/', $locale) !== 1) return 'de';
    if (is_file(__DIR__ . '/translations/' . $locale . '.php')) return $locale;
    $base = explode('-', $locale, 2)[0];
    return is_file(__DIR__ . '/translations/' . $base . '.php') ? $base : 'de';
}

/** Look up a static UI phrase. Phrase keys keep the German source copy easy to find. */
function tr(string $key, mixed ...$args): string {
    static $catalogs = [];
    $locale = appLocale();
    if (!isset($catalogs[$locale])) {
        $path = __DIR__ . '/translations/' . $locale . '.php';
        $catalogs[$locale] = is_file($path) ? require $path : [];
    }
    $value = (string) ($catalogs[$locale][$key] ?? $key);
    return $args ? sprintf($value, ...$args) : $value;
}

/** Translation for HTML text and attributes. */
function th(string $key, mixed ...$args): string {
    return htmlspecialchars(tr($key, ...$args), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Translation for a phrase that wraps markup, e.g. a link inside a sentence. The phrase is escaped;
 * $html arguments are inserted unescaped, so callers must build them from escaped parts (h(), th()).
 */
function thHtml(string $key, string ...$html): string {
    return sprintf(th($key), ...$html);
}
