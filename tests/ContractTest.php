<?php

namespace Charchy\Send\Laravel\Tests;

use Charchy\Send\Laravel\Exceptions\CharchySendException;
use Charchy\Send\Laravel\Tests\Support\OpenApiContract;
use Charchy\Send\Laravel\Webhooks\WebhookEvents;
use PHPUnit\Framework\TestCase as BaseTestCase;

/**
 * The package against openapi/openapi.yaml, a copy of
 * https://charchy.krd/docs/openapi.yaml kept in step by
 * .github/workflows/sync-openapi.yml. When the contract gains an error code
 * or an event type, this fails until the package knows it.
 */
class ContractTest extends BaseTestCase
{
    public function test_the_error_code_constants_are_exactly_the_apis_codes(): void
    {
        $contract = OpenApiContract::errorCodes();

        $this->assertContains('plan_required', $contract);

        $this->assertEqualsCanonicalizing($contract, CharchySendException::API_CODES);

        $constants = (new \ReflectionClass(CharchySendException::class))->getConstants();
        foreach ($contract as $code) {
            $this->assertSame($code, $constants[strtoupper($code)] ?? null, 'CharchySendException::'.strtoupper($code).' is missing.');
        }
        $this->assertSame([], array_intersect(CharchySendException::API_CODES, CharchySendException::PACKAGE_CODES));
    }

    public function test_every_webhook_event_type_has_an_event_class(): void
    {
        $types = OpenApiContract::webhookEventTypes();

        $this->assertCount(14, $types);
        $this->assertEqualsCanonicalizing($types, array_keys(WebhookEvents::CLASSES));
    }
}
