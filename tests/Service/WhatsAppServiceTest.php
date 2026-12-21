<?php

namespace App\Tests\Service;

use App\Service\WhatsAppService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class WhatsAppServiceTest extends TestCase
{
    #[DataProvider('numbers')]
    public function testNormalizeNumber(?string $input, ?string $prefix, ?string $expected): void
    {
        $this->assertSame($expected, WhatsAppService::normalizeNumber($input, $prefix));
    }

    public static function numbers(): iterable
    {
        yield 'international +' => ['+33 6 12 34 56 78', null, '33612345678'];
        yield 'international 00' => ['0033 6 12 34 56 78', null, '33612345678'];
        yield 'local avec indicatif' => ['06 12 34 56 78', '33', '33612345678'];
        yield 'local sans indicatif = ambigu' => ['06 12 34 56 78', null, null];
        yield 'vide' => ['', '33', null];
        yield 'trop court' => ['+12', null, null];
    }
}
