<?php

namespace App\Tests\Link;

use App\Entity\Link;
use App\Entity\Member;
use App\Link\ShortUrl;
use PHPUnit\Framework\TestCase;

class ShortUrlTest extends TestCase
{
    public function testTheAddressComesFromTheConfiguredUri(): void
    {
        $link = new Link('abc2345', 'https://symfony.com', new Member('lea@example.com', 'Léa'), new \DateTimeImmutable());

        $this->assertSame('https://court.test/abc2345', new ShortUrl('https://court.test')->for($link));
        $this->assertSame('https://court.test/abc2345', new ShortUrl('https://court.test/')->for($link), 'Une barre finale ne double pas la barre.');
        $this->assertSame('http://127.0.0.1:8000/abc2345', new ShortUrl('http://127.0.0.1:8000')->for($link));
    }
}
