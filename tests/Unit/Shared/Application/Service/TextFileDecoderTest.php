<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Application\Service;

use App\Shared\Application\Service\TextFileDecoder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TextFileDecoderTest extends TestCase
{
    private const array LINES = [
        'da' => 'Hvad laver du her? Jeg kører hjem på onsdag – ærligt.',
        'de' => 'Natürlich, ich heiße Jürgen. Können wir später reden?',
        'fr' => 'Où êtes-vous allé hier soir ? Ça va, c’était très agréable.',
        'pl' => 'Gdzie byłeś wczoraj? Zażółć gęślą jaźń, proszę cię.',
        'cs' => 'Příliš žluťoučký kůň úpěl ďábelské ódy.',
        'tr' => 'Dün gece neredeydin? Şimdi eve gidiyorum, sığınak.',
        'lt' => 'Kur buvai vakar vakare? Aš einu namo, ačiū už viską.',
        'ru' => 'Где ты был вчера вечером? Я иду домой.',
        'el' => 'Πού ήσουν χθες το βράδυ; Πάω σπίτι.',
        'he' => 'איפה היית אתמול בלילה? אני הולך הביתה.',
        'ar' => 'أين كنت ليلة أمس؟ أنا ذاهب إلى البيت.',
        'th' => 'เมื่อคืนคุณอยู่ที่ไหน ฉันจะกลับบ้าน',
        'ja' => '昨日の夜はどこにいたの？家に帰ります。',
        'ko' => '어젯밤에 어디 있었어? 집에 갈게요.',
        'zh' => '昨天晚上你在哪里？我要回家了，请给他们前面的情况。',
        'zh-tw' => '昨天晚上你在哪裡？我要回家了，請給他們前面的情況。',
        'sr' => 'Где си био синоћ? Идем кући.',
        'sr-latn' => 'Gde si bio sinoć? Idem kući, žao mi je, đače.',
    ];

    /** @return iterable<string, array{string, string, string}> */
    public static function legacyFiles(): iterable
    {
        $files = [
            'windows-1252' => ['da', 'de', 'fr'], 'windows-1250' => ['pl', 'cs', 'sr-latn'], 'windows-1254' => ['tr'],
            'windows-1257' => ['lt'], 'windows-1251' => ['ru', 'sr'], 'windows-1253' => ['el'], 'windows-1255' => ['he'],
            'windows-1256' => ['ar'], 'windows-874' => ['th'], 'windows-31j' => ['ja'], 'EUC-JP' => ['ja'],
            'windows-949' => ['ko'], 'GB18030' => ['zh', 'zh-tw'], 'Big5' => ['zh-tw'],
        ];
        foreach ($files as $encoding => $languages) {
            foreach ($languages as $language) {
                yield $language . ' in ' . $encoding => [self::subRip($language), $encoding, $language];
            }
        }
        foreach (['windows-1252' => 'da', 'windows-1251' => 'ru', 'windows-31j' => 'ja', 'EUC-JP' => 'ja', 'GB18030' => 'zh', 'Big5' => 'zh-tw'] as $encoding => $language) {
            yield $language . ' in ' . $encoding . ', the language not named' => [self::subRip($language), $encoding, 'und'];
        }
    }

    #[DataProvider('legacyFiles')]
    public function testAFileFromBeforeUnicodeIsReadInTheEncodingOfItsLanguage(string $text, string $encoding, string $language): void
    {
        $file = (string) \UConverter::transcode($text, $encoding, 'UTF-8');
        self::assertNotSame($text, $file);

        self::assertSame($text, TextFileDecoder::utf8($file, $language));
    }

    /** @return iterable<string, array{string}> */
    public static function unicodeFiles(): iterable
    {
        $text = self::subRip('ru');
        yield 'UTF-8' => [$text];
        yield 'UTF-8 with a mark' => ["\xEF\xBB\xBF" . $text];
        foreach (['UTF-16LE' => "\xFF\xFE", 'UTF-16BE' => "\xFE\xFF", 'UTF-32LE' => "\xFF\xFE\0\0", 'UTF-32BE' => "\0\0\xFE\xFF"] as $encoding => $mark) {
            yield $encoding . ' with a mark' => [$mark . mb_convert_encoding($text, $encoding, 'UTF-8')];
        }
        yield 'UTF-16LE without a mark' => [mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')];
        yield 'UTF-16BE without a mark' => [mb_convert_encoding($text, 'UTF-16BE', 'UTF-8')];
    }

    #[DataProvider('unicodeFiles')]
    public function testAUnicodeFileIsReadWhateverItsLanguage(string $file): void
    {
        self::assertSame(self::subRip('ru'), TextFileDecoder::utf8($file, 'da'));
    }

    public function testADamagedFileStillGivesText(): void
    {
        self::assertSame("Første \u{FFFD}", TextFileDecoder::utf8("\xEF\xBB\xBFFørste \xFF"));
        self::assertTrue(mb_check_encoding(TextFileDecoder::utf8("\x81\xFF\xFE\x90 b", 'ja'), 'UTF-8'));
        self::assertSame("Første \u{FFFD} på søen", TextFileDecoder::utf8("Første \xFF på søen"));
        self::assertSame('Første', TextFileDecoder::utf8("F\xF8rste\x1A"));
        self::assertSame('', TextFileDecoder::utf8(''));
    }

    private static function subRip(string $language): string
    {
        return sprintf("1\r\n00:00:01,000 --> 00:00:03,000\r\n<i>%s</i>\r\n", self::LINES[$language]);
    }
}
