package app.baander.fonts;

import java.io.ByteArrayInputStream;
import java.io.ByteArrayOutputStream;
import java.io.IOException;
import java.nio.ByteBuffer;
import java.nio.charset.StandardCharsets;
import java.util.ArrayList;
import java.util.Arrays;
import java.util.List;
import java.util.Map;
import java.util.TreeMap;
import org.brotli.dec.BrotliInputStream;

/**
 * Turns a WOFF2 file into the TrueType file that Android loads, as
 * <a href="https://www.w3.org/TR/WOFF2/">WOFF File Format 2.0</a> describes it. The order of the points stays, because
 * the variations in {@code gvar} name them by number.
 */
final class Woff2 {
    /** The tags that a file names by number, each with four characters and a space. */
    private static final String KNOWN_TAGS = "cmap head hhea hmtx maxp name OS/2 post cvt  fpgm glyf loca prep CFF  VORG EBDT "
        + "EBLC gasp hdmx kern LTSH PCLT VDMX vhea vmtx BASE GDEF GPOS GSUB EBSC JSTF MATH CBDT CBLC COLR CPAL SVG  sbix acnt "
        + "avar bdat bloc bsln cvar fdsc feat fmtx fvar gvar hsty just lcar mort morx opbd prop trak Zapf Silf Glat Gloc Feat Sill";
    private static final int UNTRANSFORMED_GLYPHS = 3;

    private static final int ON_CURVE = 0x01;
    private static final int X_SHORT = 0x02;
    private static final int Y_SHORT = 0x04;
    private static final int X_SAME_OR_POSITIVE = 0x10;
    private static final int Y_SAME_OR_POSITIVE = 0x20;
    private static final int OVERLAP_SIMPLE = 0x40;

    private static final int COMPOSITE_WORDS = 0x0001;
    private static final int COMPOSITE_SCALE = 0x0008;
    private static final int COMPOSITE_MORE = 0x0020;
    private static final int COMPOSITE_XY_SCALE = 0x0040;
    private static final int COMPOSITE_MATRIX = 0x0080;
    private static final int COMPOSITE_INSTRUCTIONS = 0x0100;

    private record Table(String tag, boolean transformed, int length) {}

    private Woff2() {}

    static byte[] toTrueType(byte[] woff2) throws IOException {
        ByteBuffer header = ByteBuffer.wrap(woff2);
        if (header.getInt() != 0x774F4632) {
            throw new IOException("This is not a WOFF2 file.");
        }
        int flavor = header.getInt();
        header.getInt();
        int count = header.getShort();
        header.position(20);
        int compressedLength = header.getInt();
        header.position(48);

        List<Table> directory = new ArrayList<>();
        for (int i = 0; i < count; i++) {
            directory.add(readEntry(header));
        }

        ByteBuffer data = ByteBuffer.wrap(decompress(woff2, header.position(), compressedLength));
        Map<String, byte[]> tables = new TreeMap<>();
        for (Table table : directory) {
            byte[] content = new byte[table.length];
            data.get(content);
            if (!table.transformed) {
                tables.put(table.tag, content);
            } else if (table.tag.equals("glyf")) {
                rebuildGlyphs(content, tables);
            } else if (!table.tag.equals("loca")) {
                throw new IOException("The table " + table.tag + " has a transform that this build cannot read.");
            }
        }
        return write(flavor, tables);
    }

    private static Table readEntry(ByteBuffer in) {
        int flags = in.get() & 0xFF;
        int known = flags & 0x3F;
        String tag;
        if (known == 0x3F) {
            byte[] name = new byte[4];
            in.get(name);
            tag = new String(name, StandardCharsets.US_ASCII);
        } else {
            tag = KNOWN_TAGS.substring(5 * known, 5 * known + 4);
        }
        int transform = flags >> 6;
        boolean glyphs = tag.equals("glyf") || tag.equals("loca");
        boolean transformed = glyphs ? transform != UNTRANSFORMED_GLYPHS : transform != 0;
        int length = readBase128(in);
        return new Table(tag, transformed, transformed ? readBase128(in) : length);
    }

    private static byte[] decompress(byte[] file, int offset, int length) throws IOException {
        try (BrotliInputStream in = new BrotliInputStream(new ByteArrayInputStream(file, offset, length))) {
            return in.readAllBytes();
        }
    }

    private static void rebuildGlyphs(byte[] content, Map<String, byte[]> tables) throws IOException {
        ByteBuffer in = ByteBuffer.wrap(content);
        in.getShort();
        boolean hasOverlapBits = (in.getShort() & 1) != 0;
        int count = in.getShort() & 0xFFFF;
        boolean longOffsets = in.getShort() != 0;
        int[] sizes = new int[7];
        for (int i = 0; i < sizes.length; i++) {
            sizes[i] = in.getInt();
        }
        ByteBuffer[] streams = new ByteBuffer[sizes.length];
        int position = in.position();
        for (int i = 0; i < sizes.length; i++) {
            streams[i] = in.slice(position, sizes[i]);
            position += sizes[i];
        }
        ByteBuffer contours = streams[0];
        ByteBuffer points = streams[1];
        ByteBuffer flags = streams[2];
        ByteBuffer coordinates = streams[3];
        ByteBuffer composites = streams[4];
        ByteBuffer instructions = streams[6];
        ByteBuffer boxBits = streams[5].slice(0, 4 * ((count + 31) / 32));
        ByteBuffer boxes = streams[5].slice(boxBits.capacity(), sizes[5] - boxBits.capacity());
        ByteBuffer overlapBits = hasOverlapBits ? in.slice(position, (count + 7) / 8) : null;

        ByteArrayOutputStream glyphs = new ByteArrayOutputStream();
        ByteBuffer offsets = ByteBuffer.allocate((count + 1) * (longOffsets ? 4 : 2));
        for (int glyph = 0; glyph < count; glyph++) {
            writeOffset(offsets, glyphs.size(), longOffsets);
            int contourCount = contours.getShort();
            if (contourCount == 0) {
                continue;
            }
            byte[] box = null;
            if (bit(boxBits, glyph)) {
                box = new byte[8];
                boxes.get(box);
            }
            if (contourCount < 0) {
                writeComposite(glyphs, box, composites, coordinates, instructions);
            } else {
                boolean overlaps = overlapBits != null && bit(overlapBits, glyph);
                writeSimple(glyphs, contourCount, box, overlaps, points, flags, coordinates, instructions);
            }
            while (glyphs.size() % 4 != 0) {
                glyphs.write(0);
            }
        }
        writeOffset(offsets, glyphs.size(), longOffsets);
        tables.put("glyf", glyphs.toByteArray());
        tables.put("loca", offsets.array());
    }

    private static void writeComposite(
        ByteArrayOutputStream out, byte[] box, ByteBuffer composites, ByteBuffer coordinates, ByteBuffer instructions
    ) throws IOException {
        writeShort(out, -1);
        out.write(box);
        int flags;
        boolean instructed = false;
        do {
            flags = composites.getShort() & 0xFFFF;
            instructed |= (flags & COMPOSITE_INSTRUCTIONS) != 0;
            int length = 2 + ((flags & COMPOSITE_WORDS) != 0 ? 4 : 2);
            if ((flags & COMPOSITE_SCALE) != 0) {
                length += 2;
            } else if ((flags & COMPOSITE_XY_SCALE) != 0) {
                length += 4;
            } else if ((flags & COMPOSITE_MATRIX) != 0) {
                length += 8;
            }
            writeShort(out, flags);
            copy(composites, out, length);
        } while ((flags & COMPOSITE_MORE) != 0);
        if (instructed) {
            int length = readShort255(coordinates);
            writeShort(out, length);
            copy(instructions, out, length);
        }
    }

    private static void writeSimple(
        ByteArrayOutputStream out, int contourCount, byte[] box, boolean overlaps,
        ByteBuffer points, ByteBuffer flags, ByteBuffer coordinates, ByteBuffer instructions
    ) throws IOException {
        int[] ends = new int[contourCount];
        int count = 0;
        for (int i = 0; i < contourCount; i++) {
            count += readShort255(points);
            ends[i] = count - 1;
        }

        byte[] outFlags = new byte[count];
        ByteArrayOutputStream xs = new ByteArrayOutputStream();
        ByteArrayOutputStream ys = new ByteArrayOutputStream();
        int x = 0;
        int y = 0;
        int minX = Integer.MAX_VALUE;
        int minY = Integer.MAX_VALUE;
        int maxX = Integer.MIN_VALUE;
        int maxY = Integer.MIN_VALUE;
        for (int i = 0; i < count; i++) {
            int flag = flags.get() & 0xFF;
            int[] delta = readDelta(flag & 0x7F, coordinates);
            x += delta[0];
            y += delta[1];
            minX = Math.min(minX, x);
            maxX = Math.max(maxX, x);
            minY = Math.min(minY, y);
            maxY = Math.max(maxY, y);
            outFlags[i] = (byte) (((flag & 0x80) == 0 ? ON_CURVE : 0)
                | (i == 0 && overlaps ? OVERLAP_SIMPLE : 0)
                | writeCoordinate(xs, delta[0], X_SHORT, X_SAME_OR_POSITIVE)
                | writeCoordinate(ys, delta[1], Y_SHORT, Y_SAME_OR_POSITIVE));
        }

        writeShort(out, contourCount);
        if (box != null) {
            out.write(box);
        } else {
            for (int side : new int[] {minX, minY, maxX, maxY}) {
                writeShort(out, side);
            }
        }
        for (int end : ends) {
            writeShort(out, end);
        }
        int length = readShort255(coordinates);
        writeShort(out, length);
        copy(instructions, out, length);
        out.write(outFlags);
        out.write(xs.toByteArray());
        out.write(ys.toByteArray());
    }

    private static int writeCoordinate(ByteArrayOutputStream out, int delta, int shortFlag, int sameOrPositive) {
        if (delta == 0) {
            return sameOrPositive;
        }
        if (Math.abs(delta) < 256) {
            out.write(Math.abs(delta));
            return delta > 0 ? shortFlag | sameOrPositive : shortFlag;
        }
        writeShort(out, delta);
        return 0;
    }

    /** One of the 128 forms of section 5.2, "Triplet Encoding". */
    private static int[] readDelta(int flag, ByteBuffer in) {
        int first = in.get() & 0xFF;
        if (flag < 10) {
            return new int[] {0, signed(flag, ((flag & 14) << 7) + first)};
        }
        if (flag < 20) {
            return new int[] {signed(flag, (((flag - 10) & 14) << 7) + first), 0};
        }
        if (flag < 84) {
            int form = flag - 20;
            return new int[] {signed(flag, 1 + (form & 0x30) + (first >> 4)), signed(flag >> 1, 1 + ((form & 0x0C) << 2) + (first & 0x0F))};
        }
        int second = in.get() & 0xFF;
        if (flag < 120) {
            int form = flag - 84;
            return new int[] {signed(flag, 1 + ((form / 12) << 8) + first), signed(flag >> 1, 1 + (((form % 12) >> 2) << 8) + second)};
        }
        int third = in.get() & 0xFF;
        if (flag < 124) {
            return new int[] {signed(flag, (first << 4) + (second >> 4)), signed(flag >> 1, ((second & 0x0F) << 8) + third)};
        }
        int fourth = in.get() & 0xFF;
        return new int[] {signed(flag, (first << 8) + second), signed(flag >> 1, (third << 8) + fourth)};
    }

    private static int signed(int flag, int value) {
        return (flag & 1) != 0 ? value : -value;
    }

    private static byte[] write(int flavor, Map<String, byte[]> tables) throws IOException {
        int start = 12 + 16 * tables.size();
        int size = start + tables.values().stream().mapToInt(table -> (table.length + 3) & ~3).sum();
        ByteBuffer out = ByteBuffer.allocate(size);
        int power = Integer.highestOneBit(tables.size());
        out.putInt(flavor).putShort((short) tables.size()).putShort((short) (power * 16));
        out.putShort((short) Integer.numberOfTrailingZeros(power)).putShort((short) ((tables.size() - power) * 16));

        Arrays.fill(tables.get("head"), 8, 12, (byte) 0);
        int offset = start;
        int head = 0;
        for (Map.Entry<String, byte[]> table : tables.entrySet()) {
            byte[] content = table.getValue();
            if (table.getKey().equals("head")) {
                head = offset;
            }
            out.put(offset, content);
            out.put(table.getKey().getBytes(StandardCharsets.US_ASCII));
            out.putInt(sum(out, offset, content.length)).putInt(offset).putInt(content.length);
            offset += (content.length + 3) & ~3;
        }
        out.putInt(head + 8, 0xB1B0AFBA - sum(out, 0, size));
        return out.array();
    }

    private static int sum(ByteBuffer in, int offset, int length) {
        int sum = 0;
        for (int i = 0; i < length; i += 4) {
            sum += in.getInt(offset + i);
        }
        return sum;
    }

    private static void writeOffset(ByteBuffer out, int offset, boolean longOffsets) throws IOException {
        if (longOffsets) {
            out.putInt(offset);
        } else if (offset / 2 <= 0xFFFF) {
            out.putShort((short) (offset / 2));
        } else {
            throw new IOException("The outlines do not fit into the short offsets that the font asks for.");
        }
    }

    private static boolean bit(ByteBuffer bits, int index) {
        return (bits.get(index >> 3) & (0x80 >> (index & 7))) != 0;
    }

    private static int readShort255(ByteBuffer in) {
        int code = in.get() & 0xFF;
        return switch (code) {
            case 253 -> in.getShort() & 0xFFFF;
            case 254 -> 253 * 2 + (in.get() & 0xFF);
            case 255 -> 253 + (in.get() & 0xFF);
            default -> code;
        };
    }

    private static int readBase128(ByteBuffer in) {
        int value = 0;
        int next;
        do {
            next = in.get();
            value = value << 7 | next & 0x7F;
        } while ((next & 0x80) != 0);
        return value;
    }

    private static void writeShort(ByteArrayOutputStream out, int value) {
        out.write(value >> 8);
        out.write(value);
    }

    private static void copy(ByteBuffer in, ByteArrayOutputStream out, int length) throws IOException {
        byte[] bytes = new byte[length];
        in.get(bytes);
        out.write(bytes);
    }
}
