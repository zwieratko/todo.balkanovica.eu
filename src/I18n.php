<?php

declare(strict_types=1);

namespace App;

/**
 * Central repository of Slovak UI and API messages.
 */
final class I18n
{
    /** @var array<string, string> */
    private const array MESSAGES = [
        'app.title' => 'Todo',
        'app.description' => 'Jednoduchá webová TODO aplikácia.',
        'app.heading' => 'Todo',
        'app.preparing' => 'Aplikácia je nasadená a pripravuje sa.',
        'error.not_found' => 'Požadovaný zdroj sa nenašiel.',
        'error.method_not_allowed' => 'Použitá HTTP metóda nie je povolená.',
        'error.bad_request' => 'Neplatná požiadavka.',
        'error.invalid_json' => 'Telo požiadavky neobsahuje platný JSON.',
        'error.payload_too_large' => 'Požiadavka prekročila povolenú veľkosť.',
        'error.service_unavailable' => 'Služba je dočasne nedostupná.',
        'error.internal' => 'Nastala neočakávaná chyba servera.',
    ];

    /**
     * @param array<string, string|int> $params
     */
    public static function t(string $key, array $params = []): string
    {
        $text = self::MESSAGES[$key] ?? $key;
        foreach ($params as $name => $value) {
            $text = str_replace('{' . $name . '}', (string) $value, $text);
        }

        return $text;
    }
}
