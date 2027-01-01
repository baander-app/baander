<?php

declare(strict_types=1);

namespace App\Tests\Unit\SpokenAudio;

use App\SpokenAudio\Domain\Service\WebAddress;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class WebAddressTest extends TestCase
{
    private const string FEED = 'https://media.baander.app/rss/havnesnak?auth=Hem4meligNoegle99&id=7';

    #[TestWith(['Om skibe: https://media.baander.app/rss/havnesnak?auth=Hem4meligNoegle99&id=7 og kaffe', 'Om skibe:  og kaffe'])]
    #[TestWith(['FEED://MEDIA.baander.app/rss/havnesnak?auth=Hem4meligNoegle99&amp;id=7', null])]
    #[TestWith(['Del: https://baander.app/del?u=https%3A%2F%2Fmedia.baander.app%2Frss%2Fhavnesnak%3Fauth%3DHem4meligNoegle99%26id%3D7 nu', 'Del: https://baander.app/del?u= nu'])]
    #[TestWith(['Her: https://media.baander.app:443/rss/havnesnak/?id=7&auth=Hem4meligNoegle99 nu', 'Her:  nu'])]
    #[TestWith(['Se https://media.baander.app/afsnit/12 og rss', 'Se https://media.baander.app/afsnit/12 og rss'])]
    public function testTheAddressOfAFeedLeavesATextInEachSpelling(string $text, ?string $left): void
    {
        $clean = WebAddress::withoutFeed($text, self::FEED);

        self::assertStringNotContainsString('Hem4', (string) $clean);
        self::assertSame($left, $clean);
    }

    public function testAKeyInThePathCountsAndANameDoesNot(): void
    {
        self::assertSame('Her  nu', WebAddress::withoutFeed('Her https://b.baander.app/x/a81bc81b9dead4e5dabff90865d1e13b1 nu', 'https://media.baander.app/a81bc81b9dead4e5dabff90865d1e13b1/rss'));
        self::assertSame('Se https://baander.app/2026-12-31-den-gamle-mole', WebAddress::withoutFeed('Se https://baander.app/2026-12-31-den-gamle-mole', 'https://media.baander.app/2026-12-31-den-gamle-mole/a.mp3'));
    }
}
