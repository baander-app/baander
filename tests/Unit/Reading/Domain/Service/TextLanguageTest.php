<?php

declare(strict_types=1);

namespace App\Tests\Unit\Reading\Domain\Service;

use App\Reading\Domain\Service\FrequentWords;
use App\Reading\Domain\Service\TextLanguage;
use Normalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TextLanguageTest extends TestCase
{
    private const array TEXTS = [
        'da' => 'Ghita Nørby bor i et gammelt hus ved havnen, og hun har altid haft en have bag det. Nu er æblerne modne, og der er så mange, at hun ikke kan nå at spise dem alle selv. Derfor inviterer hun hvert efterår naboerne til at komme med kurve og stiger. Efter arbejdet får de kaffe, og nogle af dem bliver siddende, til det bliver mørkt. Det er blevet en vane, som ingen vil undvære, hvad enten det regner eller blæser.',
        'no' => 'Hun bor i et gammelt hus ved havnen, og hun har alltid hatt en hage bak det. Nå er eplene modne, og det er så mange av dem at hun ikke kan rekke å spise alle selv. Derfor inviterer hun hver høst naboene til å komme med kurver og stiger. Etter arbeidet får de kaffe, og noen av dem blir sittende til det blir mørkt. Det har blitt en vane som ingen vil være uten, hva enten det regner eller blåser.',
        'sv' => 'Hon bor i ett gammalt hus vid hamnen, och hon har alltid haft en trädgård bakom det. Nu är äpplena mogna, och det finns så många av dem att hon inte kan hinna äta alla själv. Därför bjuder hon varje höst in grannarna som kommer med korgar och stegar. Efter arbetet får de kaffe, och några av dem blir sittande till det blir mörkt. Det har blivit en vana som ingen vill vara utan, vad vädret än gör.',
        'de' => 'Sie wohnt in einem alten Haus am Hafen und hat schon immer einen Garten hinter dem Haus. Jetzt sind die Äpfel reif, und es sind so viele, dass sie nicht alle selbst essen kann. Darum lädt sie in jedem Herbst die Nachbarn ein, die mit Körben und Leitern kommen. Nach der Arbeit gibt es Kaffee, und einige bleiben sitzen, bis es dunkel wird. Das ist eine Gewohnheit, die niemand mehr missen will, auch wenn es regnet.',
        'en' => 'She lives in an old house by the harbour, and she has always had a garden behind it. Now the apples are ripe, and there are so many of them that she cannot eat all of them herself. So every autumn she asks the neighbours to come with their baskets and ladders. After the work they have coffee, and some of them stay until it is dark. It has been a habit for years that no one would want to be without.',
        'nl' => 'Ze woont in een oud huis bij de haven en ze heeft altijd een tuin achter het huis gehad. Nu zijn de appels rijp, en het zijn er zo veel dat ze niet alles zelf kan eten. Daarom vraagt ze elke herfst de buren om te komen met manden en ladders. Na het werk is er koffie, en een paar van hen blijven zitten tot het donker wordt. Het is een gewoonte die niemand meer wil missen, ook als het regent.',
        'fr' => 'Elle habite une vieille maison près du port, et elle a toujours eu un jardin derrière la maison. Les pommes sont mûres, et il y en a tant qu’elle ne peut pas les manger toutes. C’est pour cela que les voisins viennent chaque automne avec des paniers et des échelles. Après le travail, on boit du café, et quelques-uns restent jusqu’à la nuit. C’est une habitude dont personne ne veut se passer, même quand il pleut.',
        'es' => 'Vive en una casa vieja junto al puerto y siempre ha tenido un jardín detrás de la casa. Ahora las manzanas están maduras, y son tantas que no puede comerlas todas ella sola. Por eso cada otoño los vecinos vienen con cestas y escaleras. Después del trabajo hay café, y algunos se quedan hasta que es de noche. Es una costumbre de la que nadie quiere prescindir, aunque llueva o haga mucho viento.',
        'it' => 'Abita in una vecchia casa vicino al porto e ha sempre avuto un giardino dietro la casa. Ora le mele sono mature, e sono così tante che non può mangiarle tutte da sola. Per questo ogni autunno i vicini arrivano con i cesti e con le scale. Dopo il lavoro c’è il caffè, e alcuni di loro restano fino a quando è buio. È un’abitudine della quale nessuno vuole fare a meno, anche se piove sul giardino.',
        'pt' => 'Ela mora numa casa velha junto ao porto e sempre teve um jardim atrás da casa. Agora as maçãs estão maduras, e são tantas que ela não pode comer todas sozinha. Por isso os vizinhos vêm em cada outono com cestos e escadas. Depois do trabalho há café, e alguns ficam até que seja noite. É um costume de que ninguém quer abrir mão, mesmo quando chove ou quando o vento é muito forte.',
        'fi' => 'Hän asuu vanhassa talossa sataman vieressä, ja hänellä on aina ollut puutarha talon takana. Nyt omenat ovat kypsiä, ja niitä on niin paljon, että hän ei voi syödä kaikkia itse. Siksi naapurit tulevat joka syksy, ja heillä on mukana koreja. Kun työ on tehty, juodaan kahvia, ja jotkut jäävät vielä istumaan, kun on jo pimeää. Se on tapa, josta kukaan ei halua luopua, vaikka sataisi, mutta se on myös vain yksi päivä vuodessa.',
        'pl' => 'Mieszka w starym domu przy porcie i zawsze miała ogród za domem. Teraz jabłka są już dojrzałe i jest ich tak dużo, że nie może zjeść wszystkich sama. Dlatego co roku jesienią przychodzą do niej sąsiedzi, którzy mają ze sobą kosze. Po pracy jest kawa, a ci, którzy nie muszą wracać, siedzą do nocy. To jest zwyczaj, z którego nikt nie chce zrezygnować, nawet gdy pada deszcz, bo to tylko jeden dzień.',
        'ru' => 'Она живёт в старом доме у гавани, и за домом у неё всегда был сад. Теперь яблоки созрели, и их так много, что она не может съесть все сама. Поэтому каждую осень к ней приходят соседи, которые берут с собой корзины. После работы они пьют кофе, и кто-то ещё долго сидит, когда уже темно. Это привычка, от которой никто не хочет отказаться, даже если идёт дождь, потому что это только один день в году.',
        'ja' => '彼女は港のそばの古い家に住んでいて、家のうしろにはいつも庭がありました。いまはりんごが熟していて、ひとりではとても食べきれません。だから秋になると、近所の人たちがかごとはしごを持ってやって来ます。仕事のあとはコーヒーを飲み、暗くなるまで話している人もいます。雨が降っても、だれもやめたいとは思わない習慣です。',
        'ko' => '그녀는 항구 옆의 오래된 집에 살고 있고, 집 뒤에는 언제나 정원이 있었다. 이제 사과가 익었는데 너무 많아서 혼자서는 다 먹을 수 없다. 그래서 가을마다 이웃들이 바구니와 사다리를 들고 온다. 일이 끝나면 커피를 마시고, 몇 사람은 어두워질 때까지 앉아 있다.',
        'el' => 'Μένει σε ένα παλιό σπίτι δίπλα στο λιμάνι και πάντα είχε έναν κήπο πίσω από το σπίτι. Τώρα τα μήλα είναι ώριμα, και είναι τόσα πολλά που δεν μπορεί να τα φάει όλα μόνη της. Γι’ αυτό κάθε φθινόπωρο έρχονται οι γείτονες με καλάθια και σκάλες.',
        'he' => 'היא גרה בבית ישן ליד הנמל, ותמיד היה לה גן מאחורי הבית. עכשיו התפוחים בשלים, ויש כל כך הרבה מהם שהיא לא יכולה לאכול את כולם לבד. לכן בכל סתיו באים השכנים עם סלים וסולמות. אחרי העבודה שותים קפה, וכמה מהם נשארים עד שמחשיך.',
        'th' => 'เธออาศัยอยู่ในบ้านเก่าข้างท่าเรือ และมีสวนอยู่หลังบ้านเสมอ ตอนนี้แอปเปิลสุกแล้ว และมีมากจนเธอกินคนเดียวไม่หมด ดังนั้นทุกฤดูใบไม้ร่วงเพื่อนบ้านจึงมาพร้อมตะกร้าและบันได',
    ];

    /** Languages that have no list and share words or letters with one that has. */
    private const array WITHOUT_A_LIST = [
        'Estonian' => 'Linnavalitsus teatas eile, et uus raamatukogu avatakse järgmisel kevadel. Ehitus algas kaks aastat tagasi ja maksis rohkem, kui esialgu arvati. Hoones on lugemissaal, väike kohvik ning ruumid lastele. Juhataja sõnul oodatakse esimesel kuul üle kümne tuhande külastaja. Vana maja müüakse sügisel, sest selle katus vajab remonti.',
        'Ukrainian' => 'Вона живе у старому будинку біля гавані, і за будинком у неї завжди був сад. Тепер яблука дозріли, і їх так багато, що вона не може з’їсти всі сама. Тому щоосені до неї приходять сусіди, які беруть із собою кошики. Після роботи вони п’ють каву, і дехто ще довго сидить, коли вже темно.',
        'Czech' => 'Bydlí ve starém domě u přístavu a za domem měla vždycky zahradu. Teď jsou jablka zralá a je jich tolik, že je nemůže sníst sama. Proto k ní každý podzim chodí sousedé, kteří si nosí košíky. Po práci se pije káva a někteří zůstanou sedět, dokud se nesetmí.',
        'Chinese' => '她住在港口旁边的一座老房子里，房子后面一直有一个花园。现在苹果熟了，多得她一个人吃不完。所以每年秋天邻居们都带着篮子和梯子来。工作结束以后大家喝咖啡，有些人一直坐到天黑。',
    ];

    /** @return iterable<string, array{string, string}> */
    public static function languages(): iterable
    {
        foreach (self::TEXTS as $language => $text) {
            yield $language => [$language, $text];
        }
    }

    #[DataProvider('languages')]
    public function testEachLanguageIsToldByItsWordsOrItsLetters(string $language, string $text): void
    {
        self::assertSame($language, new TextLanguage()->of(self::issue($text)));
    }

    /** @return iterable<string, array{string}> */
    public static function unknownLanguages(): iterable
    {
        foreach (self::WITHOUT_A_LIST as $name => $text) {
            yield $name => [$text];
        }
    }

    #[DataProvider('unknownLanguages')]
    public function testALanguageWithoutAListIsNotTakenForItsNeighbour(string $text): void
    {
        // So many pages that the words of the neighbour pass the least number of hits.
        self::assertNull(new TextLanguage()->of(self::issue($text, 150)));
    }

    public function testEnglishAdvertisementsDoNotHideTheLanguageOfTheArticles(): void
    {
        $pages = [...self::issue(self::TEXTS['da'], 30), ...self::issue(self::TEXTS['en'], 15)];

        self::assertSame('da', new TextLanguage()->of($pages));
    }

    public function testAnEvenMixOfTwoLanguagesIsNotClear(): void
    {
        foreach ([['da', 'en'], ['da', 'no'], ['no', 'sv'], ['da', 'el'], ['en', 'ja']] as [$one, $other]) {
            // As many letters of each, since a text in one language is longer than the same in another.
            $mixed = [self::letters($one), self::letters($other)];

            self::assertNull(new TextLanguage()->of($mixed), "{$one} and {$other}");
        }
    }

    public function testTooFewWordsSayNothing(): void
    {
        self::assertNull(new TextLanguage()->of([]));
        self::assertNull(new TextLanguage()->of(['']));
        self::assertNull(new TextLanguage()->of(self::issue(self::TEXTS['da'], 2)), 'About 100 known words.');
        self::assertNull(new TextLanguage()->of([self::TEXTS['ja']]));
    }

    public function testNumbersAndNamesSayNothing(): void
    {
        $rows = array_map(static fn (int $row): string => "{$row} Ove Sprogøe {$row}.50 kr 20:15 TV", range(1, 2000));

        self::assertNull(new TextLanguage()->of($rows));
    }

    public function testSpacedLettersOfAHeadlineAreNoWords(): void
    {
        self::assertNull(new TextLanguage()->of([str_repeat('D E T E R I A F O G ', 2000)]));
        self::assertSame('da', new TextLanguage()->of([...self::issue(self::TEXTS['da']), str_repeat('N Y H E D E R ', 2000)]));
    }

    public function testTheFormOfTheLettersDoesNotCount(): void
    {
        // Two hyphens that nobody sees, and letters whose marks are characters of their own.
        $text = str_replace(['blive', 'nogle'], ["bli\u{AD}ve", "nog\u{AD}le"], self::TEXTS['da']);

        self::assertSame('da', new TextLanguage()->of(self::issue((string) Normalizer::normalize(mb_strtoupper($text), Normalizer::FORM_D))));
    }

    public function testTheListsHoldWordsAsATextIsCounted(): void
    {
        foreach (FrequentWords::byLanguage() as $language => $words) {
            self::assertGreaterThanOrEqual(80, count($words), $language);
            foreach (array_keys($words) as $word) {
                self::assertMatchesRegularExpression('/^\p{Ll}[\p{Ll}\p{M}]+$/Du', (string) $word, $language);
                self::assertSame(Normalizer::normalize((string) $word, Normalizer::FORM_KC), $word, $language);
            }
        }
    }

    /** @return list<string> as many pages with the text on each */
    private static function issue(string $text, int $pages = 30): array
    {
        return array_fill(0, $pages, $text);
    }

    private static function letters(string $language): string
    {
        return mb_substr(str_repeat(self::TEXTS[$language] . "\n", 60), 0, 9_000);
    }
}
