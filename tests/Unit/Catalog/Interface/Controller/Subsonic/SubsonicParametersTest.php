<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Interface\Controller\Subsonic;

use App\Catalog\Interface\Controller\Subsonic\SubsonicError;
use App\Catalog\Interface\Controller\Subsonic\SubsonicParameters;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Domain\Model\PublicId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class SubsonicParametersTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function repeatedParameters(): iterable
    {
        yield 'as the protocol repeats them' => ['time=1&time=2&time=3'];
        yield 'as PHP names a list' => ['time[]=1&time[]=2&time%5B%5D=3'];
        yield 'as PHP numbers a list' => ['time[0]=1&time[1]=2&time[2]=3'];
    }

    #[DataProvider('repeatedParameters')]
    public function testEveryValueOfARepeatedParameterIsKept(string $query): void
    {
        self::assertSame(['1', '2', '3'], self::query($query)->all('time'));
        self::assertSame('1', self::query($query)->optional('time'));
    }

    public function testAFormBodyIsReadLikeTheQueryAndGoesBeforeIt(): void
    {
        $request = Request::create(
            '/rest/star?c=one&id=1',
            'POST',
            server: ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'],
            content: 'id=2&id=3&query=caf%C3%A9+au+lait',
        );
        $parameters = SubsonicParameters::fromRequest($request);

        self::assertSame(['2', '3'], $parameters->all('id'));
        self::assertSame(['one', 'café au lait'], [$parameters->optional('c'), $parameters->optional('query')]);
    }

    public function testAMultipartFormIsReadFromItsParsedFields(): void
    {
        $request = Request::create(
            '/rest/star',
            'POST',
            ['id' => ['1', '2'], 'c' => 'one'],
            server: ['CONTENT_TYPE' => 'multipart/form-data; boundary=x'],
            content: "--x\r\nContent-Disposition: form-data; name=\"c\"\r\n\r\none\r\n--x--\r\n",
        );
        $parameters = SubsonicParameters::fromRequest($request);

        self::assertSame([['1', '2'], 'one'], [$parameters->all('id'), $parameters->optional('c')]);
    }

    /** The body is read before the sign-in is checked, so its size bounds what a stranger can make the server hold. */
    #[TestWith(['application/x-www-form-urlencoded'])]
    #[TestWith(['multipart/form-data; boundary=x'])]
    public function testABodyLargerThanAnyRequestNeedsIsRefused(string $type): void
    {
        $request = Request::create('/rest/ping', 'POST', server: ['CONTENT_TYPE' => $type], content: str_repeat('a=&', 21_846));

        $this->expectException(InvalidInputException::class);
        $this->expectExceptionMessage('The request body is larger than 65536 bytes.');
        SubsonicParameters::fromRequest($request);
    }

    public function testAnEmptyParameterCountsAsAbsentButIsKnown(): void
    {
        $parameters = self::query('query=&f');

        self::assertSame([null, null, [], true, false], [
            $parameters->optional('query'), $parameters->optional('f'), $parameters->all('query'), $parameters->has('query'), $parameters->has('u'),
        ]);
        $this->expectException(InvalidInputException::class);
        $this->expectExceptionMessage('Required parameter is missing: query');
        $parameters->required('query');
    }

    public function testNumbersStayWithinTheirRange(): void
    {
        $parameters = self::query('size=900&offset=-3&year=1969&fromYear=0001');

        self::assertSame([500, 0, 10, 1969, 1, null], [
            $parameters->integer('size', 10, maximum: 500), $parameters->integer('offset', 0), $parameters->integer('count', 10),
            $parameters->optionalInteger('year'), $parameters->optionalInteger('fromYear'), $parameters->optionalInteger('toYear'),
        ]);
        $this->expectException(InvalidInputException::class);
        self::query('size=ten')->integer('size', 10);
    }

    public function testAnIdThatNoItemCanHaveIsNotFound(): void
    {
        $id = new PublicId()->toString();
        self::assertSame([$id], array_map(static fn (PublicId $item): string => $item->toString(), self::query('id=' . $id)->ids('id')));

        $this->expectExceptionObject(SubsonicError::notFound());
        self::query('id=1')->id();
    }

    /** @return iterable<string, array{string}> */
    public static function values(): iterable
    {
        yield 'bytes that are not UTF-8' => ['title=%FF'];
        yield 'a null byte, which PostgreSQL refuses' => ['title=a%00b'];
    }

    #[DataProvider('values')]
    public function testAValueThatIsNotTextIsRefused(string $query): void
    {
        $this->expectException(InvalidInputException::class);
        self::query($query)->assertText();
    }

    private static function query(string $query): SubsonicParameters
    {
        return SubsonicParameters::fromRequest(Request::create('/rest/ping?' . $query));
    }
}
