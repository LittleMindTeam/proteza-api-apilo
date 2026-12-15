<?php

declare(strict_types=1);

namespace ProtezaApi\Tests\Ports;

use PHPUnit\Framework\TestCase;
use ProtezaApi\Ports\Settings\ArraySettings;

final class ArraySettingsTest extends TestCase
{
    public function testDotPathsReadNestedValues(): void
    {
        $settings = new ArraySettings([
            'features' => ['document' => false],
            'sms' => ['sender' => 'Apilo'],
        ]);

        self::assertFalse($settings->get('features.document'));
        self::assertSame('Apilo', $settings->get('sms.sender'));
        self::assertSame('fallback', $settings->get('sms.missing', 'fallback'));
    }

    public function testSetCreatesNestedPath(): void
    {
        $settings = new ArraySettings();
        $settings->set('sms.code_pattern', '/kod\s+(\d{6})/iu');

        self::assertTrue($settings->has('sms.code_pattern'));
        self::assertSame('/kod\s+(\d{6})/iu', $settings->get('sms.code_pattern'));
    }

    public function testDeleteRemovesLeaf(): void
    {
        $settings = new ArraySettings(['apilo' => ['panel_base' => 'x', 'keep' => 1]]);
        $settings->delete('apilo.panel_base');

        self::assertFalse($settings->has('apilo.panel_base'));
        self::assertSame(1, $settings->get('apilo.keep'));
    }
}
