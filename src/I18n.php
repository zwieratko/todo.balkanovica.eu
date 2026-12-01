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
        'app.title' => 'TODO',
        'app.description' => 'Jednoduchá webová TODO aplikácia.',
        'app.heading' => 'TODO',
        'app.preparing' => 'Aplikácia je nasadená a pripravuje sa.',
        'app.noscript' => 'Pre fungovanie aplikácie je potrebné povoliť JavaScript.',
        'error.not_found' => 'Požadovaný zdroj sa nenašiel.',
        'error.method_not_allowed' => 'Použitá HTTP metóda nie je povolená.',
        'error.bad_request' => 'Neplatná požiadavka.',
        'error.invalid_json' => 'Telo požiadavky neobsahuje platný JSON.',
        'error.invalid_content_type' => 'Očakáva sa požiadavka s hlavičkou Content-Type: application/json.',
        'error.payload_too_large' => 'Požiadavka prekročila povolenú veľkosť.',
        'error.unauthorized' => 'Na túto akciu je potrebné prihlásenie.',
        'error.invalid_credentials' => 'Nesprávne používateľské meno alebo heslo.',
        'error.forbidden' => 'Prístup zamietnutý.',
        'error.csrf_invalid' => 'Neplatný bezpečnostný token. Obnovte stránku a skúste znova.',
        'error.origin_mismatch' => 'Požiadavka z nepovoleného zdroja bola zamietnutá.',
        'error.rate_limited' => 'Príliš veľa neúspešných pokusov o prihlásenie. Skúste to znova neskôr.',
        'error.validation' => 'Zadané údaje nie sú platné.',
        'error.invalid_id' => 'Neplatný identifikátor záznamu.',
        'error.list_not_found' => 'Zoznam sa nenašiel.',
        'error.task_not_found' => 'Položka sa nenašla.',
        'error.list_limit_reached' => 'Dosiahli ste maximálny povolený počet zoznamov.',
        'error.task_limit_reached' => 'Dosiahli ste maximálny povolený počet položiek.',
        'error.invalid_list_name' => 'Názov zoznamu musí mať 1 až {max} znakov.',
        'error.invalid_task_title' => 'Názov položky musí mať 1 až {max} znakov.',
        'error.invalid_task_note' => 'Poznámka môže mať najviac {max} znakov.',
        'error.invalid_due_date' => 'Termín musí byť platný dátum vo formáte RRRR-MM-DD.',
        'error.invalid_position' => 'Neplatná pozícia poradia.',
        'error.parent_list_deleted' => 'Položku nemožno obnoviť, pretože jej zoznam je zmazaný.',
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
