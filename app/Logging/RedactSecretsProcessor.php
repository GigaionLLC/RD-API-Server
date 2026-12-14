<?php

namespace App\Logging;

use Monolog\LogRecord;
use Throwable;

/**
 * Monolog processor that runs every record through RedactSecrets.
 *
 * It is installed on every channel by RedactingLogManager, so code that logs a request line, an
 * exception message or a validation body cannot write a credential to disk, to syslog or to a
 * chat webhook by accident.
 *
 * Both the message and the context are processed: `Log::error('...', ['exception' => $e])` keeps
 * the exception's message and trace in the context, and that is exactly where a failing HTTP
 * client leaves a URL with a token in it. An exception is rendered to text here — the same text
 * the line formatter would produce — because a Throwable in the context is formatted by the
 * handler after processors have run, so redacting the object in place is not possible.
 */
final class RedactSecretsProcessor
{
    public function __construct(private readonly RedactSecrets $redactor) {}

    /**
     * @param  array<string, mixed>|LogRecord  $record
     * @return array<string, mixed>|LogRecord
     */
    public function __invoke(array|LogRecord $record): array|LogRecord
    {
        if ($record instanceof LogRecord) {
            return $record->with(
                message: $this->redactor->redact($record->message),
                context: $this->redactContext($record->context),
                extra: $this->redactContext($record->extra),
            );
        }

        $record['message'] = $this->redactor->redact((string) ($record['message'] ?? ''));
        $record['context'] = $this->redactContext((array) ($record['context'] ?? []));
        $record['extra'] = $this->redactContext((array) ($record['extra'] ?? []));

        return $record;
    }

    /**
     * @param  array<array-key, mixed>  $context
     * @return array<array-key, mixed>
     */
    private function redactContext(array $context): array
    {
        foreach ($context as $key => $value) {
            if (is_array($value)) {
                $context[$key] = $this->redactContext($value);

                continue;
            }

            if ($value instanceof Throwable) {
                // "Class: message in file:line" plus the stack trace, which is what the line
                // formatter would have printed for this object anyway.
                $context[$key] = $this->redactor->redact((string) $value);

                continue;
            }

            if (is_string($value)) {
                $context[$key] = $this->redactor->redact($value);
            }
        }

        return $context;
    }
}
