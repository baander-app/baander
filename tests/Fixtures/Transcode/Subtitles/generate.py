#!/usr/bin/env python3
"""Build original eight-second subtitle media using Python stdlib and FFmpeg."""
import argparse
import hashlib
import json
from pathlib import Path
import shutil
import struct
import subprocess

SOURCE = Path(__file__).resolve().parent
WINDOWS = [(1, 3), (5, 7)]
WIDTH, HEIGHT = 640, 360

def run(*args):
    return subprocess.run(args, check=True, capture_output=True).stdout

def segment(kind, payload, seconds):
    return b'PG' + struct.pack('>IIBH', seconds * 90000, 0, kind, len(payload)) + payload

def pgs():
    result = bytearray()
    # White 96x48 asymmetric staircase, positioned at (64, 54).
    rows = [32] * 16 + [64] * 16 + [96] * 16
    bitmap = b''.join(bytes([1]) * count + (bytes([0, 0x40, 96-count]) if count == 32 else bytes([0, 96-count]) if count < 96 else b'') + b'\0\0' for count in rows)
    for index, (start, end) in enumerate(WINDOWS):
        pcs = struct.pack('>HHBHBBBB', WIDTH, HEIGHT, 0x10, index * 2, 0x80, 0, 0, 1)
        pcs += struct.pack('>HBBHH', 0, 0, 0, 64, 54)
        result += segment(0x16, pcs, start)
        result += segment(0x17, struct.pack('>BBHHHH', 1, 0, 64, 54, 96, 48), start)
        result += segment(0x14, bytes([0, 0, 0, 16, 128, 128, 0, 1, 235, 128, 128, 255]), start)
        data = struct.pack('>HH', 96, 48) + bitmap
        result += segment(0x15, struct.pack('>HBB', 0, 0, 0xc0) + (len(data)).to_bytes(3, 'big') + data, start)
        result += segment(0x80, b'', start)
        result += segment(0x16, struct.pack('>HHBHBBBB', WIDTH, HEIGHT, 0x10, index * 2+1, 0, 0, 0, 0), end)
        result += segment(0x80, b'', end)
    return result

def dvd():
    # DVD subtitle RLE encodes each field separately; each scanline ends on a byte.
    def row(count):
        # 8-bit run code for 32 pixels, 12-bit run code for >=64 pixels.
        def code(length, color):
            value = length * 4 + color
            return f'{value:03x}' if length < 64 else f'{value:04x}'
        nibbles = code(count, 1) + (code(96-count, 0) if count < 96 else '')
        return bytes.fromhex(nibbles + ('0' if len(nibbles) % 2 else ''))
    field = b''.join(row(count) for count in [32]*8 + [64]*8 + [96]*8)
    pixels = field + field
    control_offset = 4 + len(pixels)
    # Display area inclusive endpoints, palette entry 1 is opaque white.
    x1, x2, y1, y2 = 64, 159, 54, 101
    coords = ((x1 << 36) | (x2 << 24) | (y1 << 12) | y2).to_bytes(6, 'big')
    commands = b'\x01\x03\x00\x10\x04\x00\xf0\x05' + coords + b'\x06' + struct.pack('>HH', 4, 4+len(field)) + b'\xff'
    stop_offset = control_offset + 4 + len(commands)
    control = struct.pack('>HH', 0, stop_offset) + commands
    control += struct.pack('>HH', round(2*90000/1024), stop_offset) + b'\x02\xff'
    packet = struct.pack('>HH', control_offset+len(control), control_offset) + pixels + control
    output = bytearray()
    positions = []
    for start, _ in WINDOWS:
        positions.append(len(output))
        pts = start*90000
        stamp = bytes([0x21 | ((pts >> 29) & 0x0e), (pts >> 22)&255,
            ((pts >> 14)&0xfe)|1, (pts >> 7)&255, ((pts << 1)&0xfe)|1])
        payload = b'\x80\x80\x05' + stamp + b'\x20' + packet
        # MPEG-2 program-stream pack followed by private_stream_1.
        pack = bytes.fromhex('000001ba4400040004010189c3f8')
        pes = b'\0\0\x01\xbd' + struct.pack('>H', len(payload)) + payload
        block = pack + pes
        padding = 2048-len(block)
        output += block + b'\0\0\x01\xbe' + struct.pack('>H', padding-6) + b'\xff'*(padding-6)
    return output, positions

def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('output', type=Path)
    args = parser.parse_args()
    out = args.output.resolve()
    out.mkdir(parents=True, exist_ok=True)
    shutil.copyfile(SOURCE/'qualification.ttf', out/'qualification.ttf')
    srt = '\n\n'.join(f'{i+1}\n00:00:0{start},000 --> 00:00:0{end},000\nNATIVE MARK {i+1}' for i,(start,end) in enumerate(WINDOWS))+'\n'
    (out/'qualification.en.srt').write_text(srt)
    (out/'qualification.en.forced.vtt').write_text('WEBVTT\n\n'+ '\n\n'.join(f'00:00:0{start}.000 --> 00:00:0{end}.000 line:80%\nWEBVTT MARK {i+1}' for i,(start,end) in enumerate(WINDOWS))+'\n')
    header = '[Script Info]\nScriptType: v4.00+\nPlayResX: 640\nPlayResY: 360\n\n[V4+ Styles]\nFormat: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, ScaleX, ScaleY, Spacing, Angle, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, Encoding\nStyle: Sign,Baander Qualification,60,&H0000FFFF,&H0000FFFF,&H00000000,&H00000000,0,0,0,0,100,100,0,0,1,0,0,7,0,0,0,1\n\n[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n'
    events = ''.join(f'Dialogue: 0,0:00:0{start}.00,0:00:0{end}.00,Sign,,0,0,0,,{{\\pos(64,54)}}\ue000\n' for start,end in WINDOWS)
    (out/'qualification.en.sdh.ass').write_text(header+events)
    ssa_header = '[Script Info]\nScriptType: v4.00\nPlayResX: 640\nPlayResY: 360\n\n[V4 Styles]\nFormat: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, TertiaryColour, BackColour, Bold, Italic, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, AlphaLevel, Encoding\nStyle: Sign,Baander Qualification,60,65280,65280,0,0,0,0,1,0,0,5,0,0,0,0,1\n\n[Events]\nFormat: Marked, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n'
    (out/'qualification.ssa').write_text(ssa_header+events.replace('Dialogue: 0,', 'Dialogue: Marked=0,'))
    (out/'qualification.sup').write_bytes(pgs())
    bitmap, positions = dvd()
    (out/'qualification.sub').write_bytes(bitmap)
    (out/'qualification.idx').write_text('# VobSub index file, v7 (do not modify this line!)\nsize: 640x360\npalette: 000000, 00ffff, 000000, 000000, 000000, 000000, 000000, 000000, 000000, 000000, 000000, 000000, 000000, 000000, 000000, 000000\nid: en, index: 0\n'+''.join(f'timestamp: 00:00:0{start}:000, filepos: {pos:09x}\n' for (start,_),pos in zip(WINDOWS,positions)))
    common = ['ffmpeg','-v','error','-y','-threads','1','-f','lavfi','-i','color=c=0x182838:s=640x360:r=24:d=8','-f','lavfi','-i','anullsrc=r=48000:cl=stereo']
    inputs = ['qualification.en.srt','qualification.en.sdh.ass','qualification.ssa','qualification.en.forced.vtt','qualification.sup','qualification.idx']
    for file in inputs:
        if file.endswith('.sup'):
            common += ['-itsoffset', '1']
        common += ['-i',str(out/file)]
    common += ['-map','0:v','-map','1:a']
    for i in range(len(inputs)):
        common += ['-map',f'{i+2}:s']
    common += ['-c:v','libx264','-preset','ultrafast','-threads:v','1','-pix_fmt','yuv420p','-g','24','-c:a','aac','-c:s','copy','-t','8']
    titles = ['Native SRT','Attached font ASS','Legacy SSA','Forced WebVTT','PGS staircase','VobSub staircase']
    for i,title in enumerate(titles):
        common += [f'-metadata:s:s:{i}','language=eng',f'-metadata:s:s:{i}',f'title={title}',f'-disposition:s:{i}','forced' if i == 3 else 'hearing_impaired' if i == 1 else '0']
    run(*common,'-attach',str(out/'qualification.ttf'),'-metadata:s:t:0','mimetype=application/x-truetype-font','-metadata:s:t:0','filename=qualification.ttf',str(out/'qualification.mkv'))
    run('ffmpeg','-v','error','-y','-i',str(out/'qualification.mkv'),'-map','0:v','-map','0:a','-map','0:s:0','-c:v','copy','-c:a','copy','-c:s','mov_text',str(out/'qualification.mp4'))
    manifest = {'license':'CC0-1.0','canvas':{'width':WIDTH,'height':HEIGHT},'duration':8,'cueWindows':WINDOWS,'nativeMarks':['NATIVE MARK 1','NATIVE MARK 2'],'bitmap':{'x':64,'y':54,'width':96,'height':48,'rowWidths':[32]*16+[64]*16+[96]*16,'pgsColor':'white','vobsubColor':'cyan'},'font':{'family':'Baander Qualification','codepoint':'U+E000','position':[64,54],'size':60,'assColor':'yellow','ssaColor':'green'},'files':{}}
    for file in sorted(out.iterdir()):
        if file.suffix in ['.mkv','.mp4','.sup','.idx']:
            manifest['files'][file.name] = {'sha256':hashlib.sha256(file.read_bytes()).hexdigest(),'probe':json.loads(run('ffprobe','-v','error','-show_streams','-show_format','-of','json',str(file)))}
    for details in manifest['files'].values():
        details['probe']['format']['filename'] = Path(details['probe']['format']['filename']).name
    (out/'inventory.json').write_text(json.dumps(manifest,indent=2)+'\n')

if __name__ == '__main__':
    main()
