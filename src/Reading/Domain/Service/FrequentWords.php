<?php

declare(strict_types=1);

namespace App\Reading\Domain\Service;

/**
 * The words that make up much of any text in a language: articles, pronouns, prepositions, conjunctions and the forms
 * of a few verbs.
 *
 * Two lists are compared by the words that stand in only one of them. A word that two languages both use often has to
 * stand in both lists, or it speaks for the wrong one of them. Words of one letter are left out, because a headline
 * with spaces between its letters consists of them. An apostrophe divides a word, as in `l’été` and `dell’arte`.
 */
final class FrequentWords
{
    /** @var array<string, string> the words by the code of their language, with spaces between them */
    private const array OF = [
        'da' => <<<'WORDS'
            af alle allerede anden andet andre at bare blev blevet blive bliver både da de dem den denne der deres derfor det
            dette dig din du efter eller en end er et fik flere for fordi fra før får gik god går gør ham han hans har havde
            hele hende hendes her hos hun hvad hver hvis hvor hvordan ikke ind jeg jo kan kom kommer kun kunne lidt man mange
            med meget mellem men mere mest mig min mod måske ned nogen noget nogle nok nu når og også om op os over på selv ser
            sig sin skal skulle som så sådan til ud uden under var ved vi vil ville være været år
            WORDS,
        'no' => <<<'WORDS'
            alle allerede andre annen annet at av bare ble blir blitt bli både da de dem den denne der deres derfor det
            dette deg din du etter eller en enn er et fikk flere for fordi fra før får gikk god går gjør ham han hans har hadde
            hele henne hennes her hos hun hva hver hvis hvor hvordan ikke inn jeg jo kan kom kommer kun kunne litt man mange
            med meget mellom men mer mest meg min mot kanskje ned mye noen noe nok nå når og også om opp oss over på selv ser
            seg sin skal skulle som så slik til ut uten under var ved vi vil ville være vært år
            WORDS,
        'sv' => <<<'WORDS'
            alla allt andra annan att av bara blev bli blir blivit både de dem den denna deras dess det detta dig din du där
            därför då efter eller en ett finns flera fram från får för före genom god gå går gör han hans har hade hela henne
            hennes hon här hos hur inga ingen inte in jag kan kom kommer kunde lite man med men mer mest mig min mot mycket
            många måste mellan ned ner någon något några nu när och också om oss på redan samt sedan ser sig sin sina ska skulle
            som så till under upp ut utan var varje vad vara varit vi vid vill vilket år än är även över
            WORDS,
        'de' => <<<'WORDS'
            aber alle als also am an auch auf aus bei beim bis bin da damit dann das dass dem den denn der des die dies diese
            dieser doch durch ein eine einem einen einer eines er es für gegen habe haben hat hatte hier ich ihm ihr ihre im
            immer in ins ist ja jetzt kann kein keine können man mehr mein mit muss nach nicht noch nun nur ob oder ohne schon
            sehr sein seine seit sich sie sind so sondern um und uns unter vom von vor war waren was weil wenn werden wie wieder
            wir wird wo wurde zu zum zur zwischen über
            WORDS,
        'en' => <<<'WORDS'
            about after all also an and any are as at back be because been before being but by can could did do for from had has
            have he her his how if in into is it its just like made many may more most much my new no not now of on one only or
            other our out over said she should so some such than that the their them then there these they this those through to
            two up us was we well were what when where which while who will with would you your
            WORDS,
        'nl' => <<<'WORDS'
            aan al alle als altijd andere bij daar dan dat de deze die dit door dus een eerste en er geen goed haar had heb
            hebben heeft heel hem het hij hoe hun ik in is je kan kunnen maar me meer men met mijn moet moeten na naar niet nog
            nu of om omdat onder ons ook op over te tegen ten ter toch tot tussen uit uw van veel voor waar waren was wat we wel
            werd wie wij wil worden wordt zal ze zeer zelf zich zij zijn zo zoals zonder zou
            WORDS,
        'fr' => <<<'WORDS'
            au aussi autre autres aux avait avant avec bien car ce cela ces cette ceux chez comme contre dans de depuis des deux
            dont du elle elles en encore entre est et eux faire fait il ils je la le les leur leurs lors lui là ma mais me moins
            mon même ne non nos notre nous on ont ou où par pas pendant peu peut plus pour quand que qui sa sans se selon ses si
            son sont sous sur tous tout toute toutes très un une vers votre vous été être
            WORDS,
        'es' => <<<'WORDS'
            al algo ante antes así años aunque bien cada casi como con contra cual cuando de del desde donde dos durante el él
            ella ellos en entre era es esa ese eso esta estas este esto estos está están fue fueron ha había han hasta hay la las
            le les lo los me mi mientras mismo mucho muy más nada ni no nos otra otro otros para pero poco por porque puede que
            qué se según ser si sido sin sobre solo son su sus sí también tan tiene tienen todo todos tras un una uno unos ya
            WORDS,
        'it' => <<<'WORDS'
            agli ai al alla alle anche ancora che chi ci come con così cui da dai dal dalla degli dei del dell della delle dello
            di dopo dove due ed era essere fa fino fra gli ha hanno ho il in io la le lei li lo loro lui ma mi molto ne nei nel
            nell nella nelle noi non nostro ogni per perché più poi prima proprio può quale quando quanto quella quello questa
            questo qui se sempre senza si sia sono sta stato su sua sue sui sul sulla suo suoi tra tutti tutto un una uno vi
            WORDS,
        'pt' => <<<'WORDS'
            ainda ao aos apenas as assim até com como da das de depois desde deste do dois dos duas durante ela ele eles em entre
            era essa esse esta este está estão eu foi foram há isso isto já lhe mais mas me menos mesmo meu minha muito na nas
            nem no nos não num numa onde os ou outra outro outros para pela pelas pelo pelos pode por porque quando que quem se
            sem ser seu seus sobre sua suas são só também tem ter todas todo todos tudo têm um uma você às
            WORDS,
        'fi' => <<<'WORDS'
            ehkä ei eivät eli en enemmän ennen esimerkiksi että hyvin hän hänen itse ja jo joiden joka jolloin jonka jos jossa
            jota jotka jälkeen kaikki kanssa kautta koska kuin kuitenkin kun kuten me minä mitä mukaan mutta muun muut myös mikä
            ne niiden niin niitä noin nyt näin nämä oli olisi olivat olla ollut on ovat paljon se sekä sen siellä siihen siinä
            siitä sillä sitten sitä tai tehdä tuli tulee tämä tämän tässä tätä uusi vaan vai vaikka vain voi voidaan vuoden
            vuonna välillä yli
            WORDS,
        'pl' => <<<'WORDS'
            aby ale bardzo bez był była było były być bo by ci co czy czyli dla do gdy gdzie go ich im innych ja jak jako jednak
            jego jej jest jeszcze jeśli już kiedy które którego której który których każdy lat lub ma mają mi między może można
            na nad nam nas nawet nie nich niego niż od ona one oni oraz po pod podczas ponad przed przez przy roku się są ta
            tak także tam te tego tej ten też to tu tych tylko tym we wszystko więc za ze został że żeby
            WORDS,
        'ru' => <<<'WORDS'
            без более будет бы был была были было быть вам вас во вот все всех вы где да даже для до его ее если есть еще ещё же
            за здесь из или им их как когда которая которые который которых кто ли лет между меня мне может можно мы на над нас
            не него нет ни них но ну об один он она они оно от очень по под после потому при про раз сам своей свои свою себя
            сейчас со так также такой там то тогда того тоже только том ты уже уж чем через что чтобы эта эти это этого этой
            этом этот
            WORDS,
    ];

    /** @return array<string, array<string, true>> the words as keys, by the code of their language */
    public static function byLanguage(): array
    {
        static $byLanguage = null;

        return $byLanguage ??= array_map(
            static fn (string $words): array => array_fill_keys(preg_split('/\s+/', $words, flags: PREG_SPLIT_NO_EMPTY) ?: [], true),
            self::OF,
        );
    }
}
