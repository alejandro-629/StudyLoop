<?php

declare(strict_types=1);

namespace App\Support\Logging;

use Illuminate\Database\QueryException;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use Throwable;

/**
 * Removes secrets and course content from log records.
 *
 * - Values under a sensitive key (credentials, or content such as
 *   material text, prompts, answers and notes) become `[redacted]`, at any
 *   depth of `context` and `extra`.
 * - E-mail addresses and bearer tokens are masked in the message and in
 *   every remaining string.
 * - Exceptions are reduced to class, code, file and line plus a masked,
 *   shortened message. Database errors lose their message entirely: it
 *   quotes the SQL bindings, which can be anything a user typed.
 *
 * Ids, counts, status codes and reason codes are kept, so a log line
 * still says what happened to which record.
 */
final class LogRedactor implements ProcessorInterface
{
    public const REDACTED = '[redacted]';

    public const EMAIL = '[email]';

    private const MAX_DEPTH = 8;

    private const MAX_EXCEPTION_MESSAGE = 300;

    /**
     * Keys (compared lowercase, ignoring `-` and `_`) whose values are
     * never logged.
     *
     * @var list<string>
     */
    private const SENSITIVE_KEYS = [
        // Credentials and session data.
        'password', 'passwordconfirmation', 'currentpassword', 'token', 'accesstoken', 'refreshtoken',
        'apikey', 'secret', 'clientsecret', 'authorization', 'cookie', 'setcookie', 'session',
        'remembertoken', 'xcsrftoken', 'xxsrftoken', 'csrftoken', 'signature',
        // Course content, learner answers and reviewer notes.
        'text', 'normalizedtext', 'body', 'content', 'passage', 'quote', 'prompt', 'choices',
        'answer', 'answers', 'acceptedanswers', 'response', 'note', 'notes', 'payload', 'email',
    ];

    private const EMAIL_PATTERN = '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i';

    private const BEARER_PATTERN = '/\bBearer\s+[A-Za-z0-9._~+\/=\-]+/i';

    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(
            message: self::maskString($record->message),
            context: self::redactArray($record->context, 0),
            extra: self::redactArray($record->extra, 0),
        );
    }

    public static function maskString(string $value): string
    {
        $value = (string) preg_replace(self::BEARER_PATTERN, 'Bearer '.self::REDACTED, $value);

        return (string) preg_replace(self::EMAIL_PATTERN, self::EMAIL, $value);
    }

    public static function isSensitiveKey(int|string $key): bool
    {
        if (is_int($key)) {
            return false;
        }

        return in_array(str_replace(['-', '_'], '', strtolower($key)), self::SENSITIVE_KEYS, true);
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private static function redactArray(array $values, int $depth): array
    {
        $clean = [];

        foreach ($values as $key => $value) {
            $clean[$key] = self::isSensitiveKey($key) && $value !== null
                ? self::REDACTED
                : self::redactValue($value, $depth + 1);
        }

        return $clean;
    }

    private static function redactValue(mixed $value, int $depth): mixed
    {
        if ($depth > self::MAX_DEPTH) {
            return self::REDACTED;
        }

        return match (true) {
            is_string($value) => self::maskString($value),
            is_array($value) => self::redactArray($value, $depth),
            $value instanceof Throwable => self::describeException($value, $depth),
            is_object($value) && ! $value instanceof \UnitEnum && ! $value instanceof \DateTimeInterface => ['class' => $value::class],
            default => $value,
        };
    }

    /**
     * @return array<string, mixed>
     */
    private static function describeException(Throwable $exception, int $depth): array
    {
        $message = $exception instanceof QueryException
            ? self::REDACTED
            : mb_substr(self::maskString($exception->getMessage()), 0, self::MAX_EXCEPTION_MESSAGE);

        $described = [
            'class' => $exception::class,
            'code' => $exception->getCode(),
            'message' => $message,
            'file' => $exception->getFile(),
            'line' => $exception->getLine(),
        ];

        if ($exception->getPrevious() !== null && $depth < self::MAX_DEPTH) {
            $described['previous'] = self::describeException($exception->getPrevious(), $depth + 1);
        }

        return $described;
    }
}
