<?php

namespace Charchy\Send\Laravel\Tests\Support;

use RuntimeException;

/**
 * Reads the enums the tests need from openapi/openapi.yaml. A targeted
 * reader, not a YAML parser: the contract is hand-written YAML that some
 * strict parsers refuse (an unquoted comma inside a flow mapping).
 */
final class OpenApiContract
{
    private static ?string $yaml = null;

    /** @return list<string> */
    public static function errorCodes(): array
    {
        return self::enumsIn('ErrorCode');
    }

    /** @return list<string> Every webhook event type (`email.sent`, …): the enum values of the three event schemas shaped like one. */
    public static function webhookEventTypes(): array
    {
        $values = array_merge(
            self::enumsIn('EmailWebhookEvent'),
            self::enumsIn('DomainWebhookEvent'),
            self::enumsIn('AccountWebhookEvent'),
        );

        return array_values(array_filter($values, fn (string $value) => preg_match('/^[a-z]+\.[a-z_]+$/', $value) === 1));
    }

    /** @return list<string> The values of every `enum:` in a schema under components.schemas. */
    private static function enumsIn(string $schema): array
    {
        self::$yaml ??= (string) file_get_contents(__DIR__.'/../../openapi/openapi.yaml');
        if (preg_match('/^    '.preg_quote($schema, '/').':\n((?:(?:      .*)?\n)+)/m', self::$yaml, $block) !== 1) {
            throw new RuntimeException("Schema {$schema} not found in openapi/openapi.yaml.");
        }
        $values = [];
        preg_match_all('/enum:\s*\[([^\]]*)\]/', $block[1], $inline);
        foreach ($inline[1] as $list) {
            array_push($values, ...array_map('trim', explode(',', $list)));
        }
        preg_match_all('/enum:\n((?:\s+- .+\n)+)/', $block[1], $lists);
        foreach ($lists[1] as $list) {
            preg_match_all('/- (\S+)/', $list, $items);
            array_push($values, ...$items[1]);
        }
        if ($values === []) {
            throw new RuntimeException("No enum in schema {$schema}.");
        }

        return array_values(array_map(fn (string $value) => trim($value, '"\''), $values));
    }
}
