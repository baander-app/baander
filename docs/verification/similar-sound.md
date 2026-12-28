# Similar sound measurement

Bånder describes a song's timbre and rhythm by sixteen numbers and calls two songs
similar when the numbers lie close together. On 1,600 clips by artists the measure had
not learned from, 28.6 % of the 15 nearest clips by other artists shared the genre of the
clip asked about. Chance gives 12.5 %.

## The measure

FFmpeg draws up to four half-minutes of a song, from the 30th second, as a spectrogram
with 512 columns per half-minute and 40 pitch bands from 40 Hz to 11 kHz. PHP reads 124
features from it: the mean, the deviation and the mean step of the first 20 cepstral
coefficients, and the strength of 16 ranges of modulation between 0.03 and 6.7 Hz in four
pitch ranges. Fixed weights reduce them to 16 numbers.

The weights come from linear discriminant analysis: they are the directions along which 37
genres lie furthest apart, measured against the spread inside each genre. A direction that
tells genres apart poorly counts less.

## The music

[FMA](https://github.com/mdeff/fma) small holds 8,000 clips of 30 seconds, 1,000 for each
of eight genres. The dataset's authors split it so that no artist is in two parts. The
weights were learned from the 6,397 clips of the training part that could be decoded, with
every genre label a clip has, when at least 80 clips have it. They were tried on the 1,600
clips of the validation and test parts. Clips by the artist asked about never count, because
one artist's recordings often sound alike for reasons of the studio.

Measured on 28 December 2026 with FFmpeg 8.1.4:

| Genre asked about | Same genre among the 15 nearest |
| --- | --- |
| Hip-Hop | 51.5 % |
| Rock | 49.4 % |
| Electronic | 26.4 % |
| International | 24.9 % |
| Folk | 23.7 % |
| Instrumental | 18.5 % |
| Pop | 17.6 % |
| Experimental | 16.8 % |
| All | 28.6 % |

When the 15 nearest clips vote, the most frequent genre is the right one for 37.9 % of the
clips. The genres do not all name a sound: Pop, International, Instrumental and
Experimental hold music of many kinds.

## The limit

Songs further apart than 2.0 are not called similar.

| Distance | Pairs | Same genre |
| --- | --- | --- |
| under 1.0 | 12 | 50.0 % |
| 1.0 to 1.5 | 1,280 | 29.7 % |
| 1.5 to 2.0 | 20,818 | 25.3 % |
| 2.0 to 2.5 | 105,322 | 20.9 % |
| 2.5 to 3.0 | 257,010 | 17.2 % |
| 3.0 to 3.5 | 400,676 | 14.2 % |
| 3.5 to 4.0 | 466,806 | 11.8 % |

Among the 1,600 clips, the median distance to the nearest one is 1.68. In a private library
of 77 songs from five albums it is 1.16: 76 songs had a neighbour within the limit, and 52
had one from another album. Measuring one of these songs took 0.70 s in the median.

## Measures that did worse

These were tried on the same clips, with the 15 nearest by other artists among the 1,600:

| Measure | Same genre | Vote right |
| --- | --- | --- |
| 16 statistics of FFmpeg's `aspectralstats` | 22.5 % | 29.2 % |
| 124 features, each scaled to the same spread | 25.2 % | 32.2 % |
| 60 cepstral features with learned weights | 27.8 % | 38.0 % |

Correlations between the coefficients (78 more features) added less than one percentage
point. On the private library, two minutes from the 30th second gave the same share of
neighbours from the same album as whole songs did.

## Repeat it

Download `fma_small.zip` and `fma_metadata.zip` from the dataset's page and unpack both.
Then measure the clips with the FFmpeg of the worker image, in as many processes as you
like, and learn:

```sh
php scripts/sound/learn.php features /path/to/fma_small 0 1 > features.jsonl
php -d memory_limit=6G scripts/sound/learn.php weights /path/to/fma_metadata/tracks.csv features.jsonl
```

The second command writes `src/Recommendation/Domain/Sound/SoundWeights.php` and prints the
figures above. The same features give the same weights. Raise `SoundMeasure::VERSION` when
the weights change, so that every song is measured again.
