<?php

declare(strict_types=1);

namespace App;

final class InputValidator
{
    public static function requireJson(Request $request): void
    {
        if (!$request->isJsonContentType()) {
            throw new HttpException(415, 'invalid_content_type', I18n::t('error.invalid_content_type'));
        }
    }

    public static function positiveIntId(mixed $raw): int
    {
        if (is_int($raw)) {
            $id = $raw;
        } elseif (is_string($raw) && preg_match('/^[1-9]\d{0,18}$/', $raw) === 1) {
            $id = (int) $raw;
        } else {
            throw new HttpException(400, 'invalid_id', I18n::t('error.invalid_id'));
        }

        if ($id <= 0) {
            throw new HttpException(400, 'invalid_id', I18n::t('error.invalid_id'));
        }

        return $id;
    }

    public static function requiredSingleLineText(
        mixed $raw,
        int $maxLength,
        string $errorCode,
        string $i18nKey
    ): string {
        if (!is_string($raw)) {
            throw new HttpException(400, $errorCode, I18n::t($i18nKey, ['max' => $maxLength]));
        }

        // Collapse newlines and trim outer whitespace for list names and task titles
        $cleaned = trim(preg_replace('/[\r\n]+/', ' ', $raw) ?? $raw);
        $length = mb_strlen($cleaned, 'UTF-8');
        if ($length < 1 || $length > $maxLength) {
            throw new HttpException(400, $errorCode, I18n::t($i18nKey, ['max' => $maxLength]));
        }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $cleaned) === 1) {
            throw new HttpException(400, $errorCode, I18n::t($i18nKey, ['max' => $maxLength]));
        }

        return $cleaned;
    }

    public static function optionalNote(mixed $raw, int $maxLength): string
    {
        if ($raw === null) {
            return '';
        }
        if (!is_string($raw)) {
            throw new HttpException(400, 'invalid_task_note', I18n::t('error.invalid_task_note', ['max' => $maxLength]));
        }

        $normalized = str_replace("\r\n", "\n", $raw);
        $normalized = str_replace("\r", "\n", $normalized);
        if (mb_strlen($normalized, 'UTF-8') > $maxLength) {
            throw new HttpException(400, 'invalid_task_note', I18n::t('error.invalid_task_note', ['max' => $maxLength]));
        }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $normalized) === 1) {
            throw new HttpException(400, 'invalid_task_note', I18n::t('error.invalid_task_note', ['max' => $maxLength]));
        }

        return $normalized;
    }

    public static function optionalDueDate(mixed $raw): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (!is_string($raw)) {
            throw new HttpException(400, 'invalid_due_date', I18n::t('error.invalid_due_date'));
        }

        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed) !== 1) {
            throw new HttpException(400, 'invalid_due_date', I18n::t('error.invalid_due_date'));
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $trimmed, new \DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d') !== $trimmed) {
            throw new HttpException(400, 'invalid_due_date', I18n::t('error.invalid_due_date'));
        }

        return $trimmed;
    }

    public static function finiteFloat(mixed $raw): float
    {
        if (!is_int($raw) && !is_float($raw)) {
            throw new HttpException(400, 'invalid_position', I18n::t('error.invalid_position'));
        }

        $val = (float) $raw;
        if (!is_finite($val)) {
            throw new HttpException(400, 'invalid_position', I18n::t('error.invalid_position'));
        }

        return $val;
    }

    /**
     * Extract optional reorder instructions from a PATCH body.
     *
     * @param array<string, mixed> $body
     * @return array{has_reorder?: bool, before_id?: int|null, after_id?: int|null, position?: float}
     */
    public static function parseReorderFields(array $body): array
    {
        $hasBefore = array_key_exists('before_id', $body);
        $hasAfter = array_key_exists('after_id', $body);
        $hasPosition = array_key_exists('position', $body);

        if ($hasBefore && $hasAfter && $body['before_id'] !== null && $body['after_id'] !== null) {
            throw new HttpException(400, 'invalid_position', I18n::t('error.invalid_position'));
        }

        if ($hasBefore || $hasAfter) {
            $beforeId = ($hasBefore && $body['before_id'] !== null)
                ? self::positiveIntId($body['before_id'])
                : null;
            $afterId = ($hasAfter && $body['after_id'] !== null)
                ? self::positiveIntId($body['after_id'])
                : null;

            return [
                'has_reorder' => true,
                'before_id' => $beforeId,
                'after_id' => $afterId,
            ];
        }

        if ($hasPosition) {
            return [
                'position' => self::finiteFloat($body['position']),
            ];
        }

        return [];
    }
}
