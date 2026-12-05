/*
 * Writes the three Blu-ray backup trees the libbluray rebuild check walks
 * with the public API.
 *
 * The playlist and clip information files are written bytewise to the
 * layouts the parsers in src/libbluray/bdnav/ read: mpls_parse.c seeks to
 * the playlist, mark and extension addresses the header names, and
 * clpi_parse.c seeks to the sequence, program and entry-point addresses
 * its header names. All bit fields are written most-significant-bit first,
 * the order the parsers read them.
 *
 * Three trees:
 *
 *   mark-clip-ref         a playlist with seven play items and a chapter
 *                         mark whose play item reference is 7, one past the
 *                         play item list. Reading the mark list indexes the
 *                         clip list with that reference before checking it.
 *
 *   fine-index-past-table  a clip whose coarse entry-point table holds a
 *                         fine-table index of 4 beside a fine table with
 *                         one entry. Every entry-point lookup reads the
 *                         fine table at that index.
 *
 *   empty-fine-table      a clip whose entry-point map has a coarse table
 *                         but an empty fine table. The first entry-point
 *                         lookup reads the empty table at index 0.
 *
 * The out-of-range values are chosen to land inside the sanitizer's guard
 * zone behind the array they overrun, so the report names the faulting
 * access whatever the heap layout: a far jump could land in an unrelated
 * live allocation or in unmapped memory and go unreported or crash without
 * a trace. The clip list with seven entries is the same idea: the clip
 * reference one past its end falls into the guard zone of a 560-byte
 * allocation instead of past it.
 *
 * The first and third trees carry no stream file: the playlist opens far
 * enough to reach their defects, and a player that cannot open the stream
 * stops before the entry-point lookup by packet that the series does not
 * guard against an empty fine table. The second tree carries a small
 * stream of null packets so a successfully opened playlist can also be
 * seeked and read.
 */

#include <stdint.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <errno.h>
#include <sys/stat.h>

#define BW_BUF_SIZE 512
#define CLPI_SIZE 272
#define M2TS_BLOCKS 64

typedef struct {
    uint8_t buf[BW_BUF_SIZE];
    size_t  byte;
    int     bit;   /* bits consumed of the current byte, most significant first */
} BW;

static void bw_seek(BW *w, size_t byte)
{
    w->byte = byte;
    w->bit = 0;
}

static void bw_put(BW *w, unsigned nbits, uint64_t value)
{
    unsigned i;

    for (i = 0; i < nbits; i++) {
        uint64_t bit = (value >> (nbits - 1 - i)) & 1;
        if (w->bit == 0) {
            w->buf[w->byte] = 0;
        }
        w->buf[w->byte] |= (uint8_t)(bit << (7 - w->bit));
        w->bit++;
        if (w->bit == 8) {
            w->bit = 0;
            w->byte++;
        }
    }
}

static void bw_bytes(BW *w, const char *s, size_t len)
{
    size_t i;

    for (i = 0; i < len; i++) {
        bw_put(w, 8, (uint8_t)s[i]);
    }
}

static void bw_pad_to(BW *w, size_t byte)
{
    if (w->bit != 0) {
        w->bit = 0;
        w->byte++;
    }
    while (w->byte < byte) {
        w->buf[w->byte++] = 0;
    }
}

static void write_file(const char *path, const uint8_t *buf, size_t len)
{
    FILE *f = fopen(path, "wb");

    if (!f) {
        perror(path);
        exit(1);
    }
    if (fwrite(buf, 1, len, f) != len) {
        perror(path);
        exit(1);
    }
    fclose(f);
}

/*
 * Playlist: the caller's number of play items, all referencing clip 00001,
 * and one chapter mark whose play item reference the caller picks.
 *
 * The extension address is zero, so the parser stops after the marks. The
 * mark section address is computed from the play item count.
 */
static void write_mpls(const char *path, unsigned play_item_count, uint16_t mark_play_item_ref)
{
    BW w = {{0}, 0, 0};
    size_t mark_pos = 74 + (size_t)play_item_count * 50;
    size_t total;
    unsigned i;

    if (mark_pos % 4) {
        mark_pos += 4 - mark_pos % 4;
    }
    total = mark_pos + 20;
    if (total % 4) {
        total += 4 - total % 4;
    }

    bw_seek(&w, 0);
    bw_bytes(&w, "MPLS", 4);
    bw_bytes(&w, "0100", 4);
    bw_put(&w, 32, 64);      /* play item list address */
    bw_put(&w, 32, mark_pos);/* playlist mark address */
    bw_put(&w, 32, 0);       /* extension data address: none */
    bw_pad_to(&w, 40);

    /* AppPlayListInfo: length then playback type and masks the parser skips. */
    bw_put(&w, 32, 32);
    bw_put(&w, 8, 0);        /* reserved */
    bw_put(&w, 8, 0);        /* playback type: once */
    bw_put(&w, 16, 0);       /* playback count, reserved for this type */
    bw_put(&w, 64, 0);       /* UO mask table */
    bw_put(&w, 5, 0);        /* playback flags, all clear */
    bw_pad_to(&w, 64);

    /* PlayList: the play items, no sub paths. */
    bw_put(&w, 32, 6 + (uint32_t)play_item_count * 50);
    bw_put(&w, 16, 0);       /* reserved */
    bw_put(&w, 16, play_item_count);
    bw_put(&w, 16, 0);       /* sub path count */

    for (i = 0; i < play_item_count; i++) {
        /*
         * PlayItem: clip 00001, in 0, out 90000 (two seconds), no streams.
         * The length fields count the bytes after the length field itself,
         * because both parsers seek past the section to that offset: the
         * play item holds 48 bytes after its two-byte length, the stream
         * table 14 after its two-byte length.
         */
        bw_put(&w, 16, 48);  /* play item length */
        bw_bytes(&w, "00001", 5);
        bw_bytes(&w, "M2TS", 4);
        bw_put(&w, 11, 0);   /* reserved */
        bw_put(&w, 1, 0);    /* single angle */
        bw_put(&w, 4, 1);    /* connection condition 1 */
        bw_put(&w, 8, 0);    /* STC id */
        bw_put(&w, 32, 0);   /* in time */
        bw_put(&w, 32, 90000); /* out time */
        bw_put(&w, 64, 0);  /* UO mask table */
        bw_put(&w, 1, 0);    /* random access flag */
        bw_put(&w, 7, 0);
        bw_put(&w, 8, 0);    /* still mode off */
        bw_put(&w, 16, 0);   /* still time, reserved for this mode */

        /* Stream table: no streams. */
        bw_put(&w, 16, 14);
        bw_put(&w, 16, 0);   /* reserved */
        bw_put(&w, 64, 0);   /* eight stream counts, all zero */
        bw_put(&w, 32, 0);   /* reserved */
    }
    bw_pad_to(&w, mark_pos);

    /*
     * PlayListMark: one chapter mark. The length field counts the mark
     * count and the mark itself, the 16 bytes after the length field.
     */
    bw_put(&w, 32, 16);
    bw_put(&w, 16, 1);       /* mark count */
    bw_put(&w, 8, 0);        /* reserved */
    bw_put(&w, 8, 1);        /* mark type: chapter entry */
    bw_put(&w, 16, mark_play_item_ref);
    bw_put(&w, 32, 0);       /* mark time */
    bw_put(&w, 16, 0);       /* entry ES pid */
    bw_put(&w, 32, 0);       /* mark duration */
    bw_pad_to(&w, total);

    write_file(path, w.buf, total);
}

/*
 * Clip information: one ATC/STC sequence, no program entries, and an
 * entry-point map for one stream with one coarse entry pointing at a fine
 * table the caller sizes.
 *
 * The coarse entry's fine index and the fine entry count are the values
 * the check varies: an index one past a one-entry table, and any index at
 * all against an empty table.
 */
static void write_clpi(const char *path, uint32_t ref_ep_fine_id, uint32_t num_ep_fine)
{
    BW w = {{0}, 0, 0};

    bw_seek(&w, 0);
    bw_bytes(&w, "HDMV", 4);
    bw_bytes(&w, "0100", 4);
    bw_put(&w, 32, 192);     /* sequence info address */
    bw_put(&w, 32, 224);     /* program info address */
    bw_put(&w, 32, 232);     /* entry-point map address */
    bw_put(&w, 32, 0);       /* clip mark address: none */
    bw_put(&w, 32, 0);       /* extension data address: none */
    bw_pad_to(&w, 40);

    /* ClipInfo: 1024 source packets, no ATC deltas, no TS type info. */
    bw_put(&w, 32, 128);
    bw_put(&w, 16, 0);       /* reserved */
    bw_put(&w, 8, 0);        /* clip stream type */
    bw_put(&w, 8, 0);        /* application type */
    bw_put(&w, 31, 0);       /* reserved */
    bw_put(&w, 1, 0);        /* no ATC deltas */
    bw_put(&w, 32, 0);       /* TS recording rate */
    bw_put(&w, 32, 1024);    /* source packet count */
    bw_pad_to(&w, 188);
    bw_put(&w, 16, 0);       /* TS type info length: none */
    bw_pad_to(&w, 192);

    /* Sequence info: one ATC sequence holding one STC sequence. */
    bw_put(&w, 32, 0);       /* section length, skipped */
    bw_put(&w, 8, 0);        /* reserved */
    bw_put(&w, 8, 1);        /* ATC sequence count */
    bw_put(&w, 32, 0);       /* ATC start packet */
    bw_put(&w, 8, 1);        /* STC sequence count */
    bw_put(&w, 8, 0);        /* STC id offset */
    bw_put(&w, 16, 0x1000);  /* PCR pid */
    bw_put(&w, 32, 0);       /* STC start packet */
    bw_put(&w, 32, 0);       /* presentation start */
    bw_put(&w, 32, 90000);   /* presentation end */
    bw_pad_to(&w, 224);

    /* Program info: no program entries. */
    bw_put(&w, 32, 0);       /* section length, skipped */
    bw_put(&w, 8, 0);        /* reserved */
    bw_put(&w, 8, 0);        /* program count */
    bw_pad_to(&w, 232);

    /* Entry-point map: one stream, one coarse entry. */
    bw_put(&w, 32, 40);      /* section length: nonzero, so the map is parsed */
    bw_put(&w, 12, 0);       /* reserved */
    bw_put(&w, 4, 1);        /* entry-point map type */
    bw_put(&w, 8, 0);        /* reserved */
    bw_put(&w, 8, 1);        /* stream count */

    bw_put(&w, 16, 0x1000);  /* stream pid */
    bw_put(&w, 10, 0);       /* reserved */
    bw_put(&w, 4, 1);        /* entry-point stream type */
    bw_put(&w, 16, 1);       /* coarse entry count */
    bw_put(&w, 18, num_ep_fine);
    bw_put(&w, 32, 14);      /* stream table address, relative to the map */

    /*
     * Coarse entry at the address above, fine table 12 bytes later. The
     * sequence info's STC start packet is 0 and the coarse entry's packet
     * is 0, so the first lookup lands on this entry and reads the fine
     * table at the coarse index.
     */
    bw_put(&w, 32, 12);      /* fine table offset from this position */
    bw_put(&w, 18, ref_ep_fine_id);
    bw_put(&w, 14, 0);       /* entry PTS */
    bw_put(&w, 32, 0);       /* entry packet */
    bw_pad_to(&w, 264);

    if (num_ep_fine) {
        bw_put(&w, 1, 0);    /* not an angle change point */
        bw_put(&w, 3, 0);    /* end position offset */
        bw_put(&w, 11, 0);   /* entry PTS */
        bw_put(&w, 17, 0);   /* entry packet */
    }
    bw_pad_to(&w, CLPI_SIZE);

    write_file(path, w.buf, CLPI_SIZE);
}

/* A stream of null transport packets, so an opened playlist can be seeked and read. */
static void write_m2ts(const char *path)
{
    uint8_t buf[M2TS_BLOCKS * 192];
    size_t i;

    memset(buf, 0, sizeof(buf));
    for (i = 0; i < M2TS_BLOCKS; i++) {
        uint8_t *blk = buf + i * 192;
        blk[4] = 0x47;
        blk[5] = 0x1f;       /* null packet PID 0x1fff */
        blk[6] = 0xff;
        blk[7] = 0x20;       /* adaptation field, no payload */
    }
    write_file(path, buf, sizeof(buf));
}

static void mkdir_one(const char *path)
{
    if (mkdir(path, 0755) != 0 && errno != EEXIST) {
        perror(path);
        exit(1);
    }
}

static char pathbuf[4096];

static const char *pjoin(const char *root, const char *name, const char *rel)
{
    int rc = snprintf(pathbuf, sizeof(pathbuf), "%s/%s/%s", root, name, rel);
    if (rc < 0 || (size_t)rc >= sizeof(pathbuf)) {
        exit(1);
    }
    return pathbuf;
}

/* mkdir -p <root>/<name>/<dir> for each dir. */
static void mkdir_tree(const char *root, const char *name, const char *const *dirs, size_t dir_count)
{
    static const char bdmv[] = "BDMV";
    size_t i;
    int rc;

    rc = snprintf(pathbuf, sizeof(pathbuf), "%s/%s", root, name);
    if (rc < 0 || (size_t)rc >= sizeof(pathbuf)) {
        exit(1);
    }
    mkdir_one(pathbuf);

    rc = snprintf(pathbuf, sizeof(pathbuf), "%s/%s/%s", root, name, bdmv);
    if (rc < 0 || (size_t)rc >= sizeof(pathbuf)) {
        exit(1);
    }
    mkdir_one(pathbuf);

    for (i = 0; i < dir_count; i++) {
        char dir[256];
        char *slash;

        snprintf(dir, sizeof(dir), "%s", dirs[i]);
        for (slash = dir; (slash = strchr(slash, '/')) != NULL; slash++) {
            *slash = '\0';
            rc = snprintf(pathbuf, sizeof(pathbuf), "%s/%s/%s/%s", root, name, bdmv, dir);
            if (rc < 0 || (size_t)rc >= sizeof(pathbuf)) {
                exit(1);
            }
            mkdir_one(pathbuf);
            *slash = '/';
        }
        rc = snprintf(pathbuf, sizeof(pathbuf), "%s/%s/%s/%s", root, name, bdmv, dir);
        if (rc < 0 || (size_t)rc >= sizeof(pathbuf)) {
            exit(1);
        }
        mkdir_one(pathbuf);
    }
}

int main(int argc, char **argv)
{
    static const char *const playlist_dir[] = { "PLAYLIST" };
    static const char *const clipinf_dirs[] = { "PLAYLIST", "CLIPINF" };
    static const char *const stream_dirs[] = { "PLAYLIST", "CLIPINF", "STREAM" };

    if (argc != 2) {
        fprintf(stderr, "usage: %s <output-root>\n", argv[0]);
        return 1;
    }

    /* Playlist mark whose play item reference is one past the play item list. */
    mkdir_tree(argv[1], "mark-clip-ref", playlist_dir, 1);
    write_mpls(pjoin(argv[1], "mark-clip-ref", "BDMV/PLAYLIST/00000.mpls"), 7, 7);

    /* Coarse entry pointing past a one-entry fine table. */
    mkdir_tree(argv[1], "fine-index-past-table", stream_dirs, 3);
    write_mpls(pjoin(argv[1], "fine-index-past-table", "BDMV/PLAYLIST/00000.mpls"), 1, 0);
    write_clpi(pjoin(argv[1], "fine-index-past-table", "BDMV/CLIPINF/00001.clpi"), 4, 1);
    write_m2ts(pjoin(argv[1], "fine-index-past-table", "BDMV/STREAM/00001.m2ts"));

    /* Entry-point map with a coarse table and an empty fine table. */
    mkdir_tree(argv[1], "empty-fine-table", clipinf_dirs, 2);
    write_mpls(pjoin(argv[1], "empty-fine-table", "BDMV/PLAYLIST/00000.mpls"), 1, 0);
    write_clpi(pjoin(argv[1], "empty-fine-table", "BDMV/CLIPINF/00001.clpi"), 0, 0);

    return 0;
}
