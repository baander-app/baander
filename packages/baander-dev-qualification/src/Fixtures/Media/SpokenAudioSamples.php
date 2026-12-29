<?php

declare(strict_types=1);

namespace Baander\DevQualification\Fixtures\Media;

/**
 * Real audiobooks and podcast episodes, about 1 GB, laid out as two libraries in the folder layouts that a scan has to
 * read. Every licence allows copies for tests.
 */
final class SpokenAudioSamples
{
    /**
     * The licence, the address and the folder of a group of files, then one line for each file: its size, its SHA-256
     * and its name at the address, followed by ` > ` and its name in the folder where the two differ.
     */
    private const array GROUPS = [
        ['CC0 1.0', 'https://archive.org/download/time_machine_ms_librivox/', 'Audiobooks/H. G. Wells/The Time Machine {Mark F. Smith}/', <<<'FILES'
            10420765 a583d6ac46f24d15f5d9fe93de4891923ec028a3dc04962c4060b7b0db2fb08f timemachine_01_wells_64kb.mp3
            6628830 17e4ecabf922e934d80a823a5e19e540f56b2adae3db6a2d46e7cc4aa121a146 timemachine_02_wells_64kb.mp3
            6819002 3f8d93a284bf69f827fc2b2cf82d2461ba41e5bedfe04907922f5d10e2a3463e timemachine_03_wells_64kb.mp3
            12657056 08deef857dec93a4f59516c0bf54a0d506bda33093a8cec178f5ae8acfdcaf2b timemachine_04_wells_64kb.mp3
            21025852 85e35d0f376f5766c69ec962363a03428bf0790ffcb03a74a0d71bb637c827af timemachine_05_wells_64kb.mp3
            6762368 b00adbbda2691ef8a91da343fcacb2b50b796f5b35ae0b01e887c4bda2c07957 timemachine_06_wells_64kb.mp3
            7955433 65055a706a683ab5a170f0aad2ff6dd12373644022d63aa319945f89d5c9e49c timemachine_07_wells_64kb.mp3
            8026068 e7296d406102ad695a57748833b905813071bec3acd0573b83927635b0d2c12b timemachine_08_wells_64kb.mp3
            8077268 f1a3b4aae0a03ab4051c74aa0cd727a1ef915ff81a5c34bb250b42e43d4ef777 timemachine_09_wells_64kb.mp3
            3493509 6d2c27c1f4f1274a9fde82346be902c3e09aa744a8da9c99e59a77f43255ef44 timemachine_10_wells_64kb.mp3
            6203557 5dfa5a44cefbe1bc8c8ad74891579934331f8b4d338ec1e48a4ddc153846c2e7 timemachine_11_wells_64kb.mp3
            7165083 93ef89fa23421c13ea0fce25fccca0a300f872ee04159e3adb7644cfb2e6fcff timemachine_12_wells_64kb.mp3
            FILES],
        ['Public domain', 'https://archive.org/download/timemachine_sjm_librivox/', 'Audiobooks/H. G. Wells/The Time Machine {Mark Nelson}/', <<<'FILES'
            107082944 72043aed3c8d8a5e58d1826d85c7a86f69239988bef3385e56b1468b4242139c TimeMachineV1_64kb_librivox.m4b
            FILES],
        ['Public domain', 'https://archive.org/download/wizard_of_oz/', 'Audiobooks/L. Frank Baum/Oz/1 - The Wonderful Wizard of Oz/', <<<'FILES'
            753080 52882d2be999f391573d40319125c53d3e430601907a07a4b5b6e9e77eb88ae6 wizardofoz_00_baum_64kb.mp3
            3077560 3202d74deec26c853c9b6c611247768a1e01550a3f199429d3372623e39ef1aa wizardofoz_01_baum_64kb.mp3
            5617220 0475cd5832663b48c9ed83c5bc8e6d4ee08a66e2e5972c64a478fd13781a96e6 wizardofoz_02_baum_64kb.mp3
            5457143 06ab2f97d04e170e5096b383b46d7adb391fcabd1a12cbdbdb835d04f923990d wizardofoz_03_baum_64kb.mp3
            3825217 8930bff60b1e304d4d3be4e45ae56afadd61b81ff624349fb2aa6d2e2a392d92 wizardofoz_04_baum_64kb.mp3
            5436243 f6fb50030af97aab8a0d0120684f324d50cd8f16f0f87b98873d8f27f6185704 wizardofoz_05_baum_64kb.mp3
            4217335 ea8c92af38488c8abcef371624c95466a5235181594d990daf3edcb0417c9a44 wizardofoz_06_baum_64kb.mp3
            4865099 f6176de13df88e251c07a4c4a6d6e34929fba0d0ea46fad01ee1621607249971 wizardofoz_07_baum_64kb.mp3
            5245514 2f47a04ec8c5d84c79fa595de3ed2efb156dcebda3411a9e7a5b3334e1d31947 wizardofoz_08_baum_64kb.mp3
            3713204 b3ad7d2a1fd187113a673e9098f3d28ab7b77d6880d9e1490cf682010a0c53cc wizardofoz_09_baum_64kb.mp3
            5249067 efc20adefe8d0ee5f5e71c28c3a7f81c0c8162098bb427b56da59d4bc745bf33 wizardofoz_10_baum_64kb.mp3
            9319780 2c5a6dbea5d51159863d677400d218b062d2d8e32331e4b45422056f3df0d160 wizardofoz_11_baum_64kb.mp3
            9777169 3a6e5451598108228901a28159db22969671834441e49b044aa54d532e3773da wizardofoz_12_baum_64kb.mp3
            3313080 332f1922d38d26188fd48c725724b0105d97a5b159f23cd5951486ec4296dcfa wizardofoz_13_baum_64kb.mp3
            5057015 739dfcad217755f80a98d6a0c67db5de7ec55eecbe012f70343113e5896e84ef wizardofoz_14_baum_64kb.mp3
            7311629 6fe65e76071cc8a60fe68af8936fd472c5b5eed3d6d492d8d53315601127a243 wizardofoz_15_baum_64kb.mp3
            2721184 babb74e5755270329b70762b4c1716356d6e011dab7dfff6ced99560e6cc3a31 wizardofoz_16_baum_64kb.mp3
            3153140 c7b0a0a9e4fa6db387f08fc33790a1d9efc3d0209f645c2091d79342ecf1426c wizardofoz_17_baum_64kb.mp3
            3249132 c3e3b8bd645b3fc5c1911b73ee2951f85175583df572e8e22c055f108e6bdde9 wizardofoz_18_baum_64kb.mp3
            2836747 fad5e7b41102212433c018df878df55bafcb43ea99e0f1bbf31ad06a0a5e8792 wizardofoz_19_baum_64kb.mp3
            4383473 480742a7d3d93a2f68c8138e6e7e3899dfd04275d0d63d161ff00866b692504a wizardofoz_20_baum_64kb.mp3
            2673121 99e4729c9b77706aeb1b00488d7700c39b882900ea938a5fbb34ac7108919437 wizardofoz_21_baum_64kb.mp3
            2769244 76c4a5ad6503196a54332c31a907a536deb5808e01fefb9336caef1a44aaac4b wizardofoz_22_baum_64kb.mp3
            3489194 278b3f67e29e1e8f8cadce13cfc9367af4cf0f490dc04d550bb5bf31161808e6 wizardofoz_23_baum_64kb.mp3
            480989 954a5918203fc98eaf9adf7b103cc9c720dc26afe9f27508e5d1107d3028c82d wizardofoz_24_baum_64kb.mp3
            FILES],
        ['Public domain', 'https://archive.org/download/marvelous_land_of_oz_librivox/', 'Audiobooks/L. Frank Baum/Oz/2 - The Marvelous Land of Oz/', <<<'FILES'
            131274392 e4f32bb53fd6ac60f0ea2dbd74352a81766ea3534d8d8dfdf7fb0ed5814cc462 MarvelousLandOfOz_librivox.m4b
            FILES],
        ['Public domain', 'https://archive.org/download/christmascarol_10_1702_librivox/', 'Audiobooks/Charles Dickens/A Christmas Carol/CD1/', <<<'FILES'
            14380032 3c29c0aa6b0aa41e3e1df2d946543587600e64c43586be73e31bd17c948667de christmascarol10_01_dickens_64kb.mp3
            13204992 538f89d2cd26c20ecae633be066b8e4193f5e5bfdc80dc8ab04e6118780cee4f christmascarol10_02_dickens_64kb.mp3
            17752576 a065cc2164a330cb638282a573da8d2f5fcccc37f0890c239ae8ab16d44f64e0 christmascarol10_03_dickens_64kb.mp3
            FILES],
        ['Public domain', 'https://archive.org/download/christmascarol_10_1702_librivox/', 'Audiobooks/Charles Dickens/A Christmas Carol/CD2/', <<<'FILES'
            11130880 495de29fab192b0e29e4d19007d192604a3f5ed097775b58a7ef831e320734e5 christmascarol10_04_dickens_64kb.mp3
            4667392 fd03780c7f135d1167415cc38cec64143cfc10fc3833d436d03bb453553b975c christmascarol10_05_dickens_64kb.mp3
            FILES],
        ['Public domain', 'https://archive.org/download/heart_of_darkness/', 'Audiobooks/Joseph Conrad/Heart of Darkness/Part 1/', <<<'FILES'
            21204032 0e5fef319f455bdfd3cfb12970f9411ba200abece04852f704877ea3f7fd9679 heart_of_darkness_1a_conrad_64kb.mp3
            22833237 b7311a3fa0c113b4502ebedd8cabeeb377c0f405da185f5c986aeafb628eb67c heart_of_darkness_1b_conrad_64kb.mp3
            FILES],
        ['Public domain', 'https://archive.org/download/heart_of_darkness/', 'Audiobooks/Joseph Conrad/Heart of Darkness/Part 2/', <<<'FILES'
            17705087 e14689207cc2590228518e9dc69f0de337cc55efaa79c4406e51927e57c73635 heart_of_darkness_2a_conrad_64kb.mp3
            20447317 d8d285c942152d6a38bcab3e8ed07f3738361c024207d37ef7053f629c0746e5 heart_of_darkness_2b_conrad_64kb.mp3
            FILES],
        ['Public domain', 'https://archive.org/download/heart_of_darkness/', 'Audiobooks/Joseph Conrad/Heart of Darkness/Part 3/', <<<'FILES'
            14573109 897eb5ba9cb362d9cec14672dbdad7c0bd144a3192056ee7899907f4c0e3ca40 heart_of_darkness_3a_conrad_64kb.mp3
            23353387 a0d72517e4dc383c6eadb1fa6d8599dc509a18692b3d5943c49d466431a3bf1d heart_of_darkness_3b_conrad_64kb.mp3
            FILES],
        ['Public domain', 'https://archive.org/download/metamorphosisv5_2005_librivox/', 'Audiobooks/Franz Kafka/The Metamorphosis/', <<<'FILES'
            37749196 446906af50a5922fccfa94c8a78e3ac304f8c256fbbef3c3647a46fae680f008 metamorphosis_01_kafka.mp3
            37363295 325e4cb4cca0d3a695b2e9130a2e04d3327391ceae68c9d4cbdc593a2d8f5512 metamorphosis_02_kafka.mp3
            36897278 6f86bbf00634fb3d89ec9f9f4e83caec67945d5afb65952d27d917b6b6a5be1e metamorphosis_03_kafka.mp3
            FILES],
        ['CC0 1.0', 'https://archive.org/download/raven/', 'Audiobooks/Edgar Allan Poe/', <<<'FILES'
            9134625 4602da8cd84c94e00784b2288e6f77c01a1049f46ebccaba08d863d57b3dd783 raven_poe.mp3 > The Raven.mp3
            FILES],
        ['Public domain', 'https://archive.org/download/the_raven_and_the_philosophy_of_composition_1711_librivox/', 'Audiobooks/Edgar Allan Poe/', <<<'FILES'
            20732476 6185ea11b678e27944cab4da425080c9abc9157ad8164cd24e4e741d707a8022 RavenPhilosophy_librivox.m4b > The Raven and The Philosophy of Composition.m4b
            FILES],
        ['CC0 1.0', 'https://archive.org/download/ravenandpoemspoe_pc_librivox/', 'Audiobooks/Edgar Allan Poe/The Raven and Other Poems/', <<<'FILES'
            5443277 620cb0caa379795b240969c44886fe115f9f71dcf95483f6e8537f9483512989 ravenandotherpoems_01_poe.ogg
            812068 7f61ab36b891e5692b37ede2d1e4a98f82ebde39c38e14ff0fd91687bdd1e97b ravenandotherpoems_02_poe.ogg
            1827589 01a7f3d15836a9e9a1a9e6d3feeaca615955cbeff38f28e3d8589beda9ef33c1 ravenandotherpoems_03_poe.ogg
            3197092 e9bf32213fac746818d50bef24a76530f0d4852317c62854750188e7c64ec214 ravenandotherpoems_04_poe.ogg
            835080 b36ef311a81b12d7b671aed9670359ed3102c178b4ceb61a01f9eae6a9c410b1 ravenandotherpoems_05_poe.ogg
            1452606 e43e6394aa25b756cebdaa1bbd2f11befe01a5057e59bc1d1cbd1d3f8159728c ravenandotherpoems_06_poe.ogg
            1850299 f830e988da93c7ac1d4024550677edab8cc7804b36f0dc20c2e7de5f488d4ee2 ravenandotherpoems_07_poe.ogg
            703899 48f70d976769af87db4b763c75aede7784db5687036a44bbf959cebd71905f58 ravenandotherpoems_08_poe.ogg
            1607915 a3ea865497ff5bab6a33e5d61555adc734b79551c438f59cff0ee10cfd015047 ravenandotherpoems_09_poe.ogg
            671409 e054dcdbaef734032ae26d61a86175a7ef42f398328d549d98c3edbc2713e002 ravenandotherpoems_10_poe.ogg
            912617 c7d0a4e42e626c13999d021bf853a2ee737372425635a39cb7004439e2d203c1 ravenandotherpoems_11_poe.ogg
            859677 9f756c4cabcb668a2a0baa3196e3cce25e15132f8dc2216dbb2f3323d610efc8 ravenandotherpoems_12_poe.ogg
            FILES],
        ['Public domain', 'https://archive.org/download/aliceinwonderlandinwordsofonesyllable_1604_librivox/', 'Audiobooks/Alice in Wonderland, Retold in Words of One Syllable/', <<<'FILES'
            6476800 db578e8b3a0571fd6a063f59728ee9d0cd333aa194d4081a85fcf01bfe541a38 aliceinwonderlandinwordsofonesyllable_01_gorham.mp3
            8291328 1cd3555f39cf7fd0b87256897482039a0a97939c765216a7063a8adb845553fa aliceinwonderlandinwordsofonesyllable_02_gorham.mp3
            5514240 97d0935ea89e6f449e69e8764f045bf3b1fc0cc2b92daca21611c4aadd2b0548 aliceinwonderlandinwordsofonesyllable_03_gorham.mp3
            11350528 495ddfacdfae2edf602d0e110b0eedf7331f0006b6ed26e03bc8f4f9c0ff6496 aliceinwonderlandinwordsofonesyllable_04_gorham.mp3
            8923136 a3a6edd162405bc3ebfe7ee99e68c00f810db10ecf7b953a0c0e1639ed573df3 aliceinwonderlandinwordsofonesyllable_05_gorham.mp3
            10150912 3364acc82a6d3e16e385288ddc461dd0819c5f56f59c1aee0fbe56f75f8a9817 aliceinwonderlandinwordsofonesyllable_06_gorham.mp3
            8484352 eabc223b2a1b5812b6c1c0a0f2ee3e351526ac73f33fbe70cfb5f38f68155c30 aliceinwonderlandinwordsofonesyllable_07_gorham.mp3
            12118528 a9c6a7e30dbb1f9c711ee4c18fc5fa869992ab1ba5a2b9bf7cf510721b39f49c aliceinwonderlandinwordsofonesyllable_08_gorham.mp3
            8440320 b281ae863e21354fae7050d6d2b69511f610b7e57c7424a13861baa3ec57d6a8 aliceinwonderlandinwordsofonesyllable_09_gorham.mp3
            5841408 061e60a1916a60c1a297a6093a781e37a753b3f7318a975fb7a3940d16164b1d aliceinwonderlandinwordsofonesyllable_10_gorham.mp3
            8915968 fadab488b1ca6420ba1bcedcae86a2d19408b28623331403c1764fdccfe7e1d5 aliceinwonderlandinwordsofonesyllable_11_gorham.mp3
            6959104 e393b9ad093d9839e3cea59ec811f4415ad0feb1c177813a631f6e939f7b05ce aliceinwonderlandinwordsofonesyllable_12_gorham.mp3
            FILES],
        ['Public domain', 'https://archive.org/download/flittlepigrobinson_2601_librivox/', 'Audiobooks/', <<<'FILES'
            33608330 aba26294bf6a60cd5964848f34156308d28ce8e158688e6d86248d065407c025 TaleOfLittlePigRobinson_LibriVox.m4b > The Tale of Little Pig Robinson.m4b
            FILES],
        ['CC0 1.0', 'https://archive.org/download/librivox_community_2012/', 'Podcasts/LibriVox Community Podcast/2012/', <<<'FILES'
            24247982 921de740c48c2ef4a0f56e0bd4d67539ad059f4faee00fee94059c2e0b456a18 librivox_community_podcast_123.mp3
            22406417 f30720e78e252a720f4c0267b5e38719a9fc522accdfa0ad367b05c28a4c4617 librivox_community_podcast_128.mp3
            FILES],
        ['CC0 1.0', 'https://archive.org/download/librivox_community_2013/', 'Podcasts/LibriVox Community Podcast/2018/', <<<'FILES'
            9207167 6adf55c2388f9d7d5bda9d21e61a7c79015356aaf79939398fcd6a673c59bd54 librivox_community_podcast_146_128kb.mp3
            FILES],
        ['CC BY-SA 4.0', 'https://media.metaebene.me/media/forschergeist/episodes/', 'Podcasts/Forschergeist/', <<<'FILES'
            11767518 d56185e18e8f70a971224d0e64995e503a741bc48a7b903fedca2ecaa051d1a3 fg000-forschergeist.mp3
            34588890 91047730c553095855da041f2ad58c32fe4179aba81697e76e5b1c38a6513c11 fg093-solarstrom-fuer-mieter.opus
            FILES],
        ['CC BY-SA 3.0 DE', 'https://download.binaergewitter.de/', 'Podcasts/Binärgewitter/', <<<'FILES'
            30406207 0bed089d76207b43176d71b1c3ae12a7515c798bddd4c79c1d6131602d8a7d79 2023-12-30.Binaergewitter.Talk.328.m4a
            FILES],
    ];

    /** @return array<string, array{licence: string, address: string, size: int, sha256: string}> the files by their path */
    public static function files(): array
    {
        $samples = [];
        foreach (self::GROUPS as [$licence, $address, $folder, $files]) {
            foreach (explode("\n", $files) as $line) {
                [$size, $sha256, $names] = explode(' ', $line, 3);
                [$source, $name] = [...explode(' > ', $names), $names];
                $samples[$folder . $name] = ['licence' => $licence, 'address' => $address . rawurlencode($source), 'size' => (int) $size, 'sha256' => $sha256];
            }
        }

        return $samples;
    }

    /**
     * Downloads one file unless it is there with its size. A file that arrives with another checksum is deleted.
     *
     * @param array{address: string, size: int, sha256: string} $sample
     *
     * @return string|null what went wrong
     */
    public static function fetch(array $sample, string $path): ?string
    {
        if (is_file($path) && filesize($path) === $sample['size']) {
            return null;
        }
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), recursive: true);
        }
        $partial = $path . '.part';
        $problem = self::download($sample['address'], $partial)
            ?? (hash_file('sha256', $partial) !== $sample['sha256'] ? 'the checksum differs from the list' : null);
        if ($problem === null) {
            rename($partial, $path);
        } elseif (is_file($partial)) {
            unlink($partial);
        }

        return $problem;
    }

    /**
     * With curl, because the PHP of the project's images opens no addresses as files.
     *
     * @return string|null what went wrong
     */
    private static function download(string $address, string $path): ?string
    {
        $file = fopen($path, 'wb');
        if ($file === false) {
            return 'the file cannot be written';
        }
        $request = curl_init($address);
        curl_setopt_array($request, [
            CURLOPT_FILE => $file,
            CURLOPT_USERAGENT => 'baander-samples',
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_FAILONERROR => true,
            CURLOPT_CONNECTTIMEOUT => 60,
            CURLOPT_LOW_SPEED_LIMIT => 1,
            CURLOPT_LOW_SPEED_TIME => 60,
        ]);
        $arrived = curl_exec($request);
        fclose($file);

        return $arrived === true ? null : curl_error($request);
    }
}
