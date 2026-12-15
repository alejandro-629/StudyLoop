<?php

declare(strict_types=1);

namespace App\Support\Disputes;

use Illuminate\Validation\ValidationException;

/**
 * Notes written by learners and staff on disputes: plain text, line
 * breaks kept, other control and invisible format characters dropped,
 * at most {@see self::MAX} characters. Blade escapes them on output.
 */
final class DisputeText
{
    public const MAX = 1000;

    /**
     * @throws ValidationException when the note is too long
     */
    public static function clean(?string $note, string $field = 'note'): ?string
    {
        if ($note === null) {
            return null;
        }

        $note = mb_scrub($note, 'UTF-8');
        $note = str_replace(["\r\n", "\r"], "\n", $note);
        $note = (string) preg_replace('/[^\P{Cc}\n]|\p{Cf}/u', '', $note);
        $note = trim($note);

        if (mb_strlen($note, 'UTF-8') > self::MAX) {
            throw ValidationException::withMessages([$field => __('The note may have at most :max characters.', ['max' => self::MAX])]);
        }

        return $note === '' ? null : $note;
    }
}
