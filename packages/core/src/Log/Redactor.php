<?php

declare(strict_types=1);

namespace AppDezigner\ConnectorCore\Log;

/**
 * Removes secrets and personal data before anything reaches the log.
 */
final class Redactor
{
    private const MASK = '***';
    private const SENSITIVE = '/^(api_?key|password|secret|token|authorization|e?mail|login|name|first_?name|last_?name|street2?|address\d?|zip|postcode|city|phone|mobile|vat(_number)?)$/i';

    /** @var list<string> */
    private readonly array $secrets;

    public function __construct(string ...$secrets)
    {
        $this->secrets = array_values(array_filter($secrets, static fn (string $s): bool => '' !== $s));
    }

    public function text(string $text): string
    {
        $text = str_replace($this->secrets, self::MASK, $text);

        return (string) preg_replace('/[^\s"\'<>(),;:=]+@[^\s"\'<>(),;:=]+\.[a-z0-9-]+/iu', self::MASK, $text);
    }

    /**
     * @param array<array-key, mixed> $context
     *
     * @return array<array-key, mixed>
     */
    public function context(array $context): array
    {
        $clean = [];
        foreach ($context as $key => $value) {
            $clean[$key] = match (true) {
                is_string($key) && 1 === preg_match(self::SENSITIVE, $key) => self::MASK,
                is_array($value) => $this->context($value),
                $value instanceof \Throwable => $value::class . ': ' . $this->text($value->getMessage()),
                is_string($value) || $value instanceof \Stringable => $this->text((string) $value),
                null === $value, is_scalar($value) => $value,
                default => get_debug_type($value),
            };
        }

        return $clean;
    }
}
