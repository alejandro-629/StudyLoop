<?php

declare(strict_types=1);

use App\Support\Logging\LogRedactor;
use Illuminate\Database\QueryException;
use Monolog\Level;
use Monolog\LogRecord;

function redacted(string $message, array $context = [], array $extra = []): LogRecord
{
    return (new LogRedactor)(new LogRecord(new DateTimeImmutable, 'test', Level::Info, $message, $context, $extra));
}

it('masks e-mail addresses and bearer tokens in the message', function (): void {
    $record = redacted('Invitation sent to Ana.Ruiz+x@example.edu with Bearer abc.DEF-123');

    expect($record->message)->toBe('Invitation sent to [email] with Bearer [redacted]');
});

it('drops values under sensitive keys at any depth and keeps ids and codes', function (): void {
    $record = redacted('x', [
        'material_version_id' => 7,
        'reason' => 'no_text',
        'password' => 'hunter2',
        'Normalized-Text' => 'Course content',
        'nested' => ['draft' => ['prompt' => 'What is no-store?', 'accepted_answers' => ['no-store'], 'id' => 3]],
        'note' => null,
    ], ['request_id' => '01jabc', 'headers' => ['Authorization' => 'Bearer x', 'Cookie' => 'a=b']]);

    expect($record->context)->toBe([
        'material_version_id' => 7,
        'reason' => 'no_text',
        'password' => '[redacted]',
        'Normalized-Text' => '[redacted]',
        'nested' => ['draft' => ['prompt' => '[redacted]', 'accepted_answers' => '[redacted]', 'id' => 3]],
        'note' => null,
    ])->and($record->extra)->toBe([
        'request_id' => '01jabc',
        'headers' => ['Authorization' => '[redacted]', 'Cookie' => '[redacted]'],
    ]);
});

it('masks e-mails inside other context strings and list values', function (): void {
    $record = redacted('x', ['users' => ['ana@example.edu', 'ben@example.org'], 'summary' => 'from ana@example.edu']);

    expect($record->context)->toBe(['users' => ['[email]', '[email]'], 'summary' => 'from [email]']);
});

it('reduces exceptions to class, location and a masked short message', function (): void {
    $previous = new InvalidArgumentException('bad input from ana@example.edu');
    $record = redacted('x', ['exception' => new RuntimeException(str_repeat('a', 400), 5, $previous)]);
    $exception = $record->context['exception'];

    expect($exception['class'])->toBe(RuntimeException::class)
        ->and($exception['code'])->toBe(5)
        ->and(mb_strlen($exception['message']))->toBe(300)
        ->and($exception['line'])->toBeInt()
        ->and($exception['previous']['message'])->toBe('bad input from [email]');
});

it('never logs the message of a database error because it quotes the bindings', function (): void {
    $error = new QueryException('sqlite', 'insert into notes (text) values (?)', ['Private learner answer'], new Exception('constraint failed'));
    $record = redacted('x', ['exception' => $error]);

    expect($record->context['exception']['message'])->toBe('[redacted]')
        ->and(json_encode($record->context))->not->toContain('Private learner answer');
});

it('replaces objects by their class name', function (): void {
    $record = redacted('x', ['model' => new ArrayObject(['text' => 'secret'])]);

    expect($record->context)->toBe(['model' => ['class' => ArrayObject::class]]);
});
